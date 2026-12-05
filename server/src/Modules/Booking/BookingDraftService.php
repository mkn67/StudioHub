<?php

declare(strict_types=1);

namespace App\Modules\Booking;

use App\Core\Db;
use App\Exceptions\ApiException;
use DateTimeImmutable;
use PDO;

/**
 * Persisted Chat-to-Checkout booking drafts.
 * Drafts validate availability and compute an authoritative quote WITHOUT holding room inventory,
 * confirming bookings, initiating payments, crediting Host balances, or awarding loyalty points.
 */
final class BookingDraftService
{
    private const DRAFT_TTL_HOURS = 2;

    private PDO $pdo;
    private AvailabilityService $availabilityService;
    private BookingDraftRepository $draftRepo;

    public function __construct(
        ?PDO $pdo = null,
        ?AvailabilityService $availabilityService = null,
        ?BookingDraftRepository $draftRepo = null
    ) {
        $this->pdo = $pdo ?? Db::getConnection();
        $this->availabilityService = $availabilityService ?? new AvailabilityService($this->pdo);
        $this->draftRepo = $draftRepo ?? new BookingDraftRepository($this->pdo);
    }

    public function createDraft(array $input, array $authUser): array
    {
        $customerId = (int) ($authUser['user_id'] ?? 0);
        if ($customerId <= 0 || ($authUser['role'] ?? '') !== 'customer') {
            throw new ApiException(403, 'forbidden', 'Chỉ khách hàng đã đăng nhập mới có thể tạo bản nháp đặt phòng');
        }

        // Strict no-voucher enforcement
        if (array_key_exists('voucher_code', $input) || array_key_exists('voucher_id', $input)) {
            throw new ApiException(400, 'voucher_not_supported', 'Hệ thống không hỗ trợ mã giảm giá/voucher; chỉ hỗ trợ ưu đãi hạng thành viên hoặc khách quen của Host.');
        }

        $benefitType = isset($input['benefit_type']) ? trim((string) $input['benefit_type']) : 'none';
        if (!in_array($benefitType, ['none', 'membership', 'host_loyalty'], true)) {
            throw new ApiException(400, 'invalid_benefit_type', 'Loại ưu đãi không hợp lệ (chỉ hỗ trợ: none, membership, host_loyalty)');
        }

        $roomId = (int) ($input['room_id'] ?? 0);
        $rateId = (int) ($input['rate_id'] ?? 0);
        $startTime = trim((string) ($input['start_time'] ?? ''));
        $endTime = trim((string) ($input['end_time'] ?? ''));
        $partySize = isset($input['party_size']) && is_numeric($input['party_size']) ? (int) $input['party_size'] : 1;
        $equipments = is_array($input['equipments'] ?? null) ? array_values($input['equipments']) : [];
        $hostLoyaltyPolicyId = isset($input['host_loyalty_policy_id']) && is_numeric($input['host_loyalty_policy_id']) && (int) $input['host_loyalty_policy_id'] > 0
            ? (int) $input['host_loyalty_policy_id']
            : null;

        if ($roomId <= 0 || $rateId <= 0 || $startTime === '' || $endTime === '' || $partySize <= 0) {
            throw new ApiException(400, 'validation_error', 'Thiếu thông tin phòng, bảng giá, thời gian hoặc số người để tạo bản nháp');
        }

        $evalInput = [
            'room_id'      => $roomId,
            'rate_id'      => $rateId,
            'start_time'   => $startTime,
            'end_time'     => $endTime,
            'party_size'   => $partySize,
            'equipments'   => $equipments,
            'benefit_type' => $benefitType,
            ...($hostLoyaltyPolicyId !== null ? ['host_loyalty_policy_id' => $hostLoyaltyPolicyId] : []),
        ];

        // Server-authoritative availability & pricing validation (locking=false: does NOT hold inventory)
        $eval = $this->availabilityService->evaluate($evalInput, false, $this->pdo, $customerId);
        $pricing = $eval['pricing'];

        $normalizedEq = [];
        foreach ($pricing['equipments'] as $eq) {
            $normalizedEq[] = [
                'equipment_id'   => (int) $eq['equipment_id'],
                'name'           => (string) ($eq['name'] ?? ''),
                'quantity'       => (int) $eq['quantity'],
                'pricing_unit'   => (string) $eq['pricing_unit'],
                'unit_price'     => (int) $eq['unit_price'],
                'subtotal'       => (int) $eq['subtotal'],
            ];
        }
        usort($normalizedEq, static fn(array $a, array $b): int => $a['equipment_id'] <=> $b['equipment_id']);

        $resolvedBenefit = $pricing['discount_type'] ?? 'none';
        if (!in_array($resolvedBenefit, ['none', 'membership', 'host_loyalty'], true)) {
            $resolvedBenefit = 'none';
        }
        $resolvedPolicyId = isset($pricing['host_loyalty_policy_id']) ? (int) $pricing['host_loyalty_policy_id'] : null;

        $quoteSnapshot = [
            'room_amount'             => (int) $pricing['room_amount'],
            'equipment_amount'        => (int) $pricing['equipment_amount'],
            'original_amount'         => (int) ($pricing['original_amount'] ?? $pricing['total_amount']),
            'discount_amount'         => (int) ($pricing['discount_amount'] ?? 0),
            'discount_type'           => $pricing['discount_type'] ?? null,
            'discount_funding_source' => $pricing['discount_funding_source'] ?? null,
            'discount_label'          => $pricing['discount_label'] ?? null,
            'membership_tier'         => $pricing['membership_tier'] ?? null,
            'host_loyalty_policy_id'  => $resolvedPolicyId,
            'total_amount'            => (int) $pricing['total_amount'],
            'deposit_amount'          => (int) $pricing['deposit_amount'],
            'remaining_amount'        => max(0, (int) $pricing['total_amount'] - (int) $pricing['deposit_amount']),
            'rental_units'            => $pricing['rental_units'],
            'rate_unit'               => (string) $pricing['rate_unit'],
        ];

        $fingerprintPayload = [
            'customer_id'            => $customerId,
            'room_id'                => (int) $eval['room']['room_id'],
            'rate_id'                => (int) $eval['rate']['rate_id'],
            'start_time'             => $eval['start_time'],
            'end_time'               => $eval['end_time'],
            'party_size'             => $partySize,
            'equipments'             => array_map(static fn(array $e): array => ['equipment_id' => $e['equipment_id'], 'quantity' => $e['quantity']], $normalizedEq),
            'benefit_type'           => $resolvedBenefit,
            'host_loyalty_policy_id' => $resolvedPolicyId,
        ];
        $fingerprint = hash('sha256', json_encode($fingerprintPayload, JSON_THROW_ON_ERROR));

        $this->pdo->beginTransaction();
        try {
            $userLock = $this->pdo->prepare('SELECT user_id FROM users WHERE user_id = ? FOR UPDATE');
            $userLock->execute([$customerId]);

            $existing = $this->draftRepo->findActiveByFingerprint($customerId, $fingerprint, $this->pdo);
            if ($existing !== null) {
                $this->pdo->commit();
                return $this->formatDraftResponse($existing, $eval, true);
            }

            $draftId = bin2hex(random_bytes(24));
            $expiresAt = (new DateTimeImmutable('now'))->modify('+' . self::DRAFT_TTL_HOURS . ' hours')->format('Y-m-d H:i:s');

            $this->draftRepo->insert([
                'draft_id'               => $draftId,
                'customer_id'            => $customerId,
                'room_id'                => (int) $eval['room']['room_id'],
                'rate_id'                => (int) $eval['rate']['rate_id'],
                'start_time'             => $eval['start_time'],
                'end_time'               => $eval['end_time'],
                'party_size'             => $partySize,
                'equipments_json'        => json_encode($normalizedEq, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR),
                'benefit_type'           => $resolvedBenefit,
                'host_loyalty_policy_id' => $resolvedPolicyId,
                'quote_snapshot'         => json_encode($quoteSnapshot, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR),
                'status'                 => 'active',
                'request_fingerprint'    => $fingerprint,
                'expires_at'             => $expiresAt,
            ], $this->pdo);

            $row = $this->draftRepo->findById($draftId, $this->pdo);
            $this->pdo->commit();
            return $this->formatDraftResponse($row, $eval, false);
        } catch (\Throwable $e) {
            if ($this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            throw $e;
        }
    }

    public function getDraftForCheckout(string $draftId, array $authUser): array
    {
        $draftId = trim($draftId);
        if (!preg_match('/^[a-f0-9]{32,64}$/', $draftId)) {
            throw new ApiException(404, 'draft_not_found', 'Không tìm thấy bản nháp đặt phòng');
        }

        $draft = $this->draftRepo->findById($draftId, $this->pdo);
        if (!$draft) {
            throw new ApiException(404, 'draft_not_found', 'Không tìm thấy bản nháp đặt phòng');
        }

        $customerId = (int) ($authUser['user_id'] ?? 0);
        if ((int) $draft['customer_id'] !== $customerId) {
            throw new ApiException(403, 'forbidden', 'Bạn không có quyền truy cập bản nháp đặt phòng của tài khoản khác');
        }

        if ($draft['status'] === 'converted') {
            throw new ApiException(
                409,
                'draft_already_converted',
                'Bản nháp này đã được chuyển thành đơn đặt phòng trước đó',
                [['field' => 'draft_id', 'code' => 'draft_already_converted', 'message' => 'Mã đơn #' . (int) ($draft['converted_booking_id'] ?? 0)]]
            );
        }

        if ($draft['status'] !== 'active' || strtotime((string) $draft['expires_at']) <= time()) {
            $this->draftRepo->markExpired($draftId, $this->pdo);
            throw new ApiException(410, 'draft_expired', 'Bản nháp đặt phòng đã hết hạn; vui lòng chọn khung giờ hoặc tạo lại đề xuất mới.');
        }

        $storedEquipments = $draft['equipments_json'] ? (json_decode((string) $draft['equipments_json'], true) ?: []) : [];
        $previousQuote = json_decode((string) $draft['quote_snapshot'], true) ?: [];

        $roomMetaStmt = $this->pdo->prepare(
            'SELECT r.room_id, r.name AS room_name, r.status AS room_status, r.review_status, '
            . 's.studio_id, s.name AS studio_name, s.district, s.city, s.status AS studio_status '
            . 'FROM rooms r JOIN studios s ON s.studio_id = r.studio_id WHERE r.room_id = ?'
        );
        $roomMetaStmt->execute([(int) $draft['room_id']]);
        $roomMeta = $roomMetaStmt->fetch(PDO::FETCH_ASSOC);

        if (!$roomMeta || $roomMeta['room_status'] !== 'active' || $roomMeta['review_status'] !== 'approved' || $roomMeta['studio_status'] !== 'active') {
            throw new ApiException(409, 'room_unavailable', 'Phòng thuộc bản nháp hiện không còn mở cho thuê công khai');
        }

        $evalInput = [
            'room_id'      => (int) $draft['room_id'],
            'rate_id'      => (int) $draft['rate_id'],
            'start_time'   => (string) $draft['start_time'],
            'end_time'     => (string) $draft['end_time'],
            'party_size'   => (int) $draft['party_size'],
            'equipments'   => array_map(static fn(array $eq): array => [
                'equipment_id' => (int) $eq['equipment_id'],
                'quantity'     => (int) $eq['quantity'],
            ], $storedEquipments),
            'benefit_type' => (string) $draft['benefit_type'],
            ...($draft['host_loyalty_policy_id'] !== null ? ['host_loyalty_policy_id' => (int) $draft['host_loyalty_policy_id']] : []),
        ];

        $liveAvailable = true;
        $unavailabilityReason = null;
        $currentQuote = $previousQuote;
        $eligibleBenefits = null;
        $priceChanged = false;
        $alternatives = [];

        try {
            $eval = $this->availabilityService->evaluate($evalInput, false, $this->pdo, $customerId);
            $p = $eval['pricing'];
            $eligibleBenefits = $eval['eligible_benefits'] ?? null;
            $currentQuote = [
                'room_amount'             => (int) $p['room_amount'],
                'equipment_amount'        => (int) $p['equipment_amount'],
                'original_amount'         => (int) ($p['original_amount'] ?? $p['total_amount']),
                'discount_amount'         => (int) ($p['discount_amount'] ?? 0),
                'discount_type'           => $p['discount_type'] ?? null,
                'discount_funding_source' => $p['discount_funding_source'] ?? null,
                'discount_label'          => $p['discount_label'] ?? null,
                'membership_tier'         => $p['membership_tier'] ?? null,
                'host_loyalty_policy_id'  => isset($p['host_loyalty_policy_id']) ? (int) $p['host_loyalty_policy_id'] : null,
                'total_amount'            => (int) $p['total_amount'],
                'deposit_amount'          => (int) $p['deposit_amount'],
                'remaining_amount'        => max(0, (int) $p['total_amount'] - (int) $p['deposit_amount']),
                'rental_units'            => $p['rental_units'],
                'rate_unit'               => (string) $p['rate_unit'],
            ];
            $priceChanged = ((int) ($previousQuote['total_amount'] ?? -1) !== (int) $currentQuote['total_amount'])
                || ((int) ($previousQuote['deposit_amount'] ?? -1) !== (int) $currentQuote['deposit_amount'])
                || ((int) ($previousQuote['discount_amount'] ?? -1) !== (int) $currentQuote['discount_amount']);
        } catch (ApiException $e) {
            $liveAvailable = false;
            $unavailabilityReason = $e->getMessage();
            $alternatives = $this->findAlternativeStartTimes(
                (int) $draft['room_id'],
                (string) $draft['start_time'],
                (string) $draft['end_time']
            );
        }

        return [
            'draft_id'              => $draftId,
            'status'                => 'active',
            'room_id'               => (int) $draft['room_id'],
            'room_name'             => (string) $roomMeta['room_name'],
            'studio_id'             => (int) $roomMeta['studio_id'],
            'studio_name'           => (string) $roomMeta['studio_name'],
            'district'              => (string) ($roomMeta['district'] ?? ''),
            'rate_id'               => (int) $draft['rate_id'],
            'start_time'            => (string) $draft['start_time'],
            'end_time'              => (string) $draft['end_time'],
            'party_size'            => (int) $draft['party_size'],
            'equipments'            => $storedEquipments,
            'benefit_type'          => (string) $draft['benefit_type'],
            'host_loyalty_policy_id' => $draft['host_loyalty_policy_id'] !== null ? (int) $draft['host_loyalty_policy_id'] : null,
            'previous_quote'        => $previousQuote,
            'current_quote'         => $currentQuote,
            'price_changed'         => $priceChanged,
            'live_available'        => $liveAvailable,
            'unavailability_reason' => $unavailabilityReason,
            'alternatives'          => $alternatives,
            'eligible_benefits'     => $eligibleBenefits,
            'holds_inventory'       => false,
            'availability_notice'   => 'Bản nháp không giữ chỗ trước; lịch trống và giá vừa được kiểm tra lại trực tiếp.',
            'expires_at'            => (string) $draft['expires_at'],
            'deep_link'             => "/rooms/" . (int) $draft['room_id'] . "/book?draftId={$draftId}",
        ];
    }

    private function findAlternativeStartTimes(int $roomId, string $startTime, string $endTime): array
    {
        $startDt = new DateTimeImmutable($startTime);
        $endDt = new DateTimeImmutable($endTime);
        $durationSeconds = max(3600, $endDt->getTimestamp() - $startDt->getTimestamp());
        $date = $startDt->format('Y-m-d');

        $policyStmt = $this->pdo->prepare(
            'SELECT COALESCE(sp.open_hour, 8) AS open_hour, COALESCE(sp.close_hour, 22) AS close_hour, COALESCE(sp.buffer_minutes, 30) AS buffer_minutes '
            . 'FROM rooms r LEFT JOIN studio_policies sp ON sp.studio_id = r.studio_id WHERE r.room_id = ?'
        );
        $policyStmt->execute([$roomId]);
        $pol = $policyStmt->fetch(PDO::FETCH_ASSOC) ?: [];
        $openHour = (int) ($pol['open_hour'] ?? 8);
        $closeHour = (int) ($pol['close_hour'] ?? 22);
        $bufferMin = (int) ($pol['buffer_minutes'] ?? 30);

        $busyStmt = $this->pdo->prepare(
            "SELECT busy_start, busy_end FROM bookings WHERE room_id = ? "
            . "AND (status IN ('confirmed', 'checked_in') OR (status = 'pending' AND expires_at > NOW())) "
            . "AND busy_end > ? AND busy_start < DATE_ADD(?, INTERVAL 2 DAY)"
        );
        $busyStmt->execute([$roomId, $date . ' 00:00:00', $date . ' 00:00:00']);
        $busySlots = $busyStmt->fetchAll(PDO::FETCH_ASSOC);

        $suggestions = [];
        for ($dayOffset = 0; $dayOffset <= 2 && count($suggestions) < 3; $dayOffset++) {
            $dayBase = (new DateTimeImmutable($date . ' 00:00:00'))->modify("+{$dayOffset} days");
            for ($h = $openHour; $h < $closeHour && count($suggestions) < 3; $h++) {
                $candStart = $dayBase->setTime($h, 0);
                $candEnd = $candStart->modify("+{$durationSeconds} seconds");
                $candClose = $dayBase->setTime($closeHour, 0);
                if ($candStart <= new DateTimeImmutable('now') || $candEnd > $candClose) {
                    continue;
                }
                $candBusyEnd = $candEnd->modify("+{$bufferMin} minutes");
                $overlap = false;
                foreach ($busySlots as $slot) {
                    if ($slot['busy_start'] < $candBusyEnd->format('Y-m-d H:i:s') && $slot['busy_end'] > $candStart->format('Y-m-d H:i:s')) {
                        $overlap = true;
                        break;
                    }
                }
                if (!$overlap && $candStart->format('Y-m-d H:i:s') !== $startTime) {
                    $suggestions[] = [
                        'date'       => $candStart->format('Y-m-d'),
                        'start_time' => $candStart->format('Y-m-d H:i:s'),
                        'end_time'   => $candEnd->format('Y-m-d H:i:s'),
                    ];
                }
            }
        }
        return $suggestions;
    }

    private function formatDraftResponse(array $row, array $eval, bool $replayed): array
    {
        $quote = json_decode((string) $row['quote_snapshot'], true) ?: [];
        $equipments = $row['equipments_json'] ? (json_decode((string) $row['equipments_json'], true) ?: []) : [];
        $roomId = (int) $row['room_id'];
        $draftId = (string) $row['draft_id'];

        return [
            'draft_id'               => $draftId,
            'status'                 => (string) $row['status'],
            'idempotent_replay'      => $replayed,
            'room_id'                => $roomId,
            'room_name'              => (string) $eval['room']['name'],
            'studio_id'              => (int) $eval['room']['studio_id'],
            'rate_id'                => (int) $row['rate_id'],
            'start_time'             => (string) $row['start_time'],
            'end_time'               => (string) $row['end_time'],
            'party_size'             => (int) $row['party_size'],
            'equipments'             => $equipments,
            'benefit_type'           => (string) $row['benefit_type'],
            'host_loyalty_policy_id' => $row['host_loyalty_policy_id'] !== null ? (int) $row['host_loyalty_policy_id'] : null,
            'quote'                  => $quote,
            'holds_inventory'        => false,
            'availability_notice'    => 'Bản nháp chưa giữ lịch phòng; hệ thống sẽ kiểm tra lại tình trạng trống và giá thực tế khi bạn xác nhận đặt phòng.',
            'expires_at'             => (string) $row['expires_at'],
            'deep_link'              => "/rooms/{$roomId}/book?draftId={$draftId}",
        ];
    }
}
