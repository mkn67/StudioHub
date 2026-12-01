<?php

declare(strict_types=1);

namespace App\Modules\Booking;

use App\Core\Db;
use App\Exceptions\ApiException;
use App\Modules\Booking\BookingRepository;
use App\Modules\Notifications\NotificationService;
use DateTimeImmutable;
use PDO;
use PDOException;
use Throwable;

class BookingService
{
    private AvailabilityService $availabilityService;
    private BookingRepository $bookingRepo;
    private PDO $pdo;

    public function __construct(
        ?AvailabilityService $availabilityService = null,
        ?BookingRepository $bookingRepo = null,
        ?PDO $pdo = null
    ) {
        $this->pdo = $pdo ?? Db::getConnection();
        $this->availabilityService = $availabilityService ?? new AvailabilityService($this->pdo);
        $this->bookingRepo = $bookingRepo ?? new BookingRepository($this->pdo);
    }

    /**
     * Create a booking implementing the 10 sequential steps in Section 5.3
     *
     * @param array $request
     * @param array{user_id: int, name: string, email: string, phone: string|null, role: string} $authUser
     * @return array
     * @throws ApiException
     */
    public function create(array $request, array $authUser, ?string $idempotencyKey = null): array
    {
        $idempotencyKey = $idempotencyKey !== null ? trim($idempotencyKey) : null;
        if ($idempotencyKey !== null && ($idempotencyKey === '' || strlen($idempotencyKey) > 100 || !preg_match('/^[A-Za-z0-9_-]+$/', $idempotencyKey))) {
            throw new ApiException(400, 'invalid_idempotency_key', 'Mã yêu cầu đặt phòng không hợp lệ');
        }
        // Step 1: Validate input fields
        $roomId = (int) ($request['room_id'] ?? 0);
        $rateId = (int) ($request['rate_id'] ?? 0);
        $startTime = trim((string) ($request['start_time'] ?? ''));
        $endTime = trim((string) ($request['end_time'] ?? ''));

        if ($roomId <= 0 || $rateId <= 0 || $startTime === '' || $endTime === '') {
            throw new ApiException(400, 'validation_error', 'Vui lòng cung cấp đầy đủ thông tin phòng, bảng giá và thời gian', [
                ['field' => 'general', 'code' => 'missing_fields', 'message' => 'room_id, rate_id, start_time and end_time are required']
            ]);
        }

        $customerName = trim((string) ($request['customer_name'] ?? ''));
        if ($customerName === '') {
            $customerName = $authUser['name'];
        }

        $customerEmail = trim((string) ($request['customer_email'] ?? ''));
        if ($customerEmail === '') {
            $customerEmail = $authUser['email'];
        }

        $customerPhone = trim((string) ($request['customer_phone'] ?? ''));
        if ($customerPhone === '') {
            $customerPhone = (string) ($authUser['phone'] ?? '');
        }

        if ($customerName === '' || $customerEmail === '' || $customerPhone === '') {
            throw new ApiException(400, 'validation_error', 'Thông tin liên hệ (họ tên, email, số điện thoại) không được để trống', [
                ['field' => 'customer_info', 'code' => 'required', 'message' => 'customer_name, customer_email, and customer_phone are required']
            ]);
        }

        if (!filter_var($customerEmail, FILTER_VALIDATE_EMAIL)) {
            throw new ApiException(400, 'invalid_email', 'Email khách hàng không hợp lệ', [
                ['field' => 'customer_email', 'code' => 'invalid_format', 'message' => 'Invalid email format']
            ]);
        }

        $note = isset($request['note']) ? trim((string) $request['note']) : null;
        $partySize = isset($request['party_size']) && is_numeric($request['party_size'])
            ? (int) $request['party_size']
            : 1;

        // Step 2-10: Execute in transaction with READ COMMITTED and deadlock retry (max 2 attempts)
        $attempts = 0;
        $maxAttempts = 2;

        while (true) {
            $attempts++;
            try {
                $this->pdo->exec("SET TRANSACTION ISOLATION LEVEL READ COMMITTED");
                $this->pdo->beginTransaction();

                $requestHash = null;
                if ($idempotencyKey !== null) {
                    // Serialize same-user idempotency checks so two concurrent retries
                    // cannot both pass the lookup before either insert commits.
                    $userLock = $this->pdo->prepare('SELECT user_id FROM users WHERE user_id=? FOR UPDATE');
                    $userLock->execute([(int) $authUser['user_id']]);
                    $canonical = $request;
                    $sort = static function (&$value) use (&$sort): void {
                        if (!is_array($value)) return;
                        if (array_is_list($value)) { foreach ($value as &$item) $sort($item); unset($item); return; }
                        ksort($value);
                        foreach ($value as &$item) $sort($item);
                        unset($item);
                    };
                    $sort($canonical);
                    $requestHash = hash('sha256', json_encode($canonical, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
                    $existing = $this->pdo->prepare('SELECT booking_id, request_hash FROM bookings WHERE customer_id=? AND request_key=? LIMIT 1');
                    $existing->execute([(int) $authUser['user_id'], $idempotencyKey]);
                    $previous = $existing->fetch(PDO::FETCH_ASSOC);
                    if ($previous) {
                        if (!hash_equals((string) $previous['request_hash'], $requestHash)) {
                            throw new ApiException(409, 'idempotency_key_reused', 'Mã yêu cầu này đã được dùng cho một nội dung đặt phòng khác');
                        }
                        $this->pdo->commit();
                        return $this->getBookingDetail((int) $previous['booking_id'], $authUser);
                    }
                }

                // Steps 3 to 7: Evaluate booking with locking=true
                $eval = $this->availabilityService->evaluate($request, true, $this->pdo);

                $pricing = $eval['pricing'];
                $startDt = new DateTimeImmutable($eval['start_time']);
                $nowDt = new DateTimeImmutable('now');

                // Step 8: Determine expires_at = LEAST(created_at + HOLD_MINUTES, start_time)
                $holdMinutes = (int) ($eval['policy']['payment_minutes'] ?? ($_ENV['HOLD_MINUTES'] ?? 15));
                $holdExpiry = $nowDt->modify("+{$holdMinutes} minutes");
                $finalExpiry = $holdExpiry < $startDt ? $holdExpiry : $startDt;
                $expiresAt = $finalExpiry->format('Y-m-d H:i:s');

                // Generate temporary unique booking code: 'TMP-' + 24 hex chars (28 chars total)
                $tmpBookingCode = 'TMP-' . bin2hex(random_bytes(12));

                $bookingData = [
                    'booking_code'     => $tmpBookingCode,
                    'room_id'          => $eval['room']['room_id'],
                    'customer_id'      => $authUser['user_id'],
                    'rate_id'          => $eval['rate']['rate_id'],
                    'booking_type'     => $pricing['booking_type'],
                    'start_time'       => $eval['start_time'],
                    'end_time'         => $eval['end_time'],
                    'busy_start'       => $eval['busy_start'],
                    'busy_end'         => $eval['busy_end'],
                    'party_size'       => $partySize,
                    'rate_unit'        => $pricing['rate_unit'],
                    'rental_units'     => $pricing['rental_units'],
                    'room_unit_price'  => $pricing['room_unit_price'],
                    'room_amount'      => $pricing['room_amount'],
                    'equipment_amount' => $pricing['equipment_amount'],
                    'total_amount'     => $pricing['total_amount'],
                    'deposit_amount'   => $pricing['deposit_amount'],
                    'customer_name'    => $customerName,
                    'customer_phone'   => $customerPhone,
                    'customer_email'   => $customerEmail,
                    'note'             => $note,
                    'status'           => 'pending',
                    'expires_at'       => $expiresAt,
                    'policy_snapshot' => json_encode($eval['policy'], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE),
                    'request_key'      => $idempotencyKey,
                    'request_hash'     => $requestHash,
                ];

                // Insert bookings
                $bookingId = $this->bookingRepo->insertBooking($bookingData, $this->pdo);

                // Insert booking_details
                $detailsInserted = [];
                foreach ($pricing['equipments'] as $eqItem) {
                    $detailData = [
                        'booking_id'      => $bookingId,
                        'equipment_id'    => $eqItem['equipment_id'],
                        'quantity'        => $eqItem['quantity'],
                        'pricing_unit'    => $eqItem['pricing_unit'],
                        'unit_price'      => $eqItem['unit_price'],
                        'equipment_hours' => $eqItem['equipment_hours'],
                        'subtotal'        => $eqItem['subtotal'],
                    ];
                    $detailId = $this->bookingRepo->insertBookingDetail($detailData, $this->pdo);
                    $detailsInserted[] = array_merge(['detail_id' => $detailId], $detailData, [
                        'equipment_name' => $eqItem['name'] ?? null,
                    ]);
                }

                // Update booking_code = 'BK-YYYYMMDD-' + booking_id (padded to 4 digits)
                $datePart = date('Ymd', strtotime($eval['start_time']));
                $finalBookingCode = 'BK-' . $datePart . '-' . str_pad((string) $bookingId, 4, '0', STR_PAD_LEFT);
                $this->bookingRepo->updateBookingCode($bookingId, $finalBookingCode, $this->pdo);

                // Step 9: Write audit_logs
                $auditMetadata = [
                    'booking_id'       => $bookingId,
                    'booking_code'     => $finalBookingCode,
                    'room_id'          => $eval['room']['room_id'],
                    'room_name'        => $eval['room']['name'],
                    'customer_id'      => $authUser['user_id'],
                    'start_time'       => $eval['start_time'],
                    'end_time'         => $eval['end_time'],
                    'busy_start'       => $eval['busy_start'],
                    'busy_end'         => $eval['busy_end'],
                    'total_amount'     => $pricing['total_amount'],
                    'deposit_amount'   => $pricing['deposit_amount'],
                    'status'           => 'pending',
                    'expires_at'       => $expiresAt,
                    'equipments_count' => count($detailsInserted),
                ];

                $this->bookingRepo->insertAuditLog(
                    $authUser['user_id'],
                    'booking_created',
                    'bookings',
                    $bookingId,
                    $auditMetadata,
                    $this->pdo
                );

                try {
                    $hostStmt = $this->pdo->prepare('SELECT host_id FROM studios WHERE studio_id = ?');
                    $hostStmt->execute([(int) $eval['room']['studio_id']]);
                    $hostId = (int) $hostStmt->fetchColumn();
                    NotificationService::notifySafe(
                        $this->pdo,
                        $hostId,
                        'booking_created',
                        'Có đơn đặt phòng mới',
                        "Đơn {$finalBookingCode} tại {$eval['room']['name']} vừa được tạo.",
                        "/host/bookings/{$bookingId}"
                    );
                } catch (\Throwable) {
                }

                // Commit transaction
                $this->pdo->commit();

                // Prepare and return response data
                $createdAt = (new DateTimeImmutable('now'))->format('Y-m-d H:i:s');

                return [
                    'booking_id'       => $bookingId,
                    'booking_code'     => $finalBookingCode,
                    'room_id'          => $eval['room']['room_id'],
                    'room_name'        => $eval['room']['name'],
                    'studio_id'        => (int) $eval['room']['studio_id'],
                    'customer_id'      => $authUser['user_id'],
                    'customer_name'    => $customerName,
                    'customer_phone'   => $customerPhone,
                    'customer_email'   => $customerEmail,
                    'party_size'       => $partySize,
                    'rate_id'          => $eval['rate']['rate_id'],
                    'booking_type'     => $pricing['booking_type'],
                    'rate_unit'        => $pricing['rate_unit'],
                    'rental_units'     => $pricing['rental_units'],
                    'room_unit_price'  => $pricing['room_unit_price'],
                    'room_amount'      => $pricing['room_amount'],
                    'equipment_amount' => $pricing['equipment_amount'],
                    'total_amount'     => $pricing['total_amount'],
                    'deposit_amount'   => $pricing['deposit_amount'],
                    'start_time'       => $eval['start_time'],
                    'end_time'         => $eval['end_time'],
                    'busy_start'       => $eval['busy_start'],
                    'busy_end'         => $eval['busy_end'],
                    'note'             => $note,
                    'status'           => 'pending',
                    'expires_at'       => $expiresAt,
                    'created_at'       => $createdAt,
                    'equipments'       => $detailsInserted,
                ];
            } catch (ApiException $e) {
                if ($this->pdo->inTransaction()) {
                    $this->pdo->rollBack();
                }
                throw $e;
            } catch (PDOException $e) {
                if ($this->pdo->inTransaction()) {
                    $this->pdo->rollBack();
                }

                $errCode = $e->errorInfo[1] ?? (int) $e->getCode();

                if (in_array($errCode, [1205, 1213], true) && $attempts < $maxAttempts) {
                    usleep(50000);
                    continue;
                }

                if (in_array($errCode, [1205, 1213], true)) {
                    throw new ApiException(500, 'concurrency_timeout', 'Không thể hoàn tất đặt phòng do xung đột tài nguyên, vui lòng thử lại');
                }

                if (($e->errorInfo[0] ?? '') === '45000' || str_contains($e->getMessage(), 'ROOM_OCCUPIED')) {
                    throw new ApiException(
                        409,
                        'room_occupied',
                        'Phòng đã có người đặt trong khoảng thời gian này',
                        [
                            [
                                'field'   => 'time',
                                'code'    => 'room_occupied',
                                'message' => 'Khung giờ này đã bị chiếm dụng',
                            ]
                        ]
                    );
                }

                error_log("[BookingService] DB Error: " . $e->getMessage());
                throw new ApiException(500, 'server_error', 'Đã xảy ra lỗi hệ thống khi tạo đơn');
            } catch (Throwable $e) {
                if ($this->pdo->inTransaction()) {
                    $this->pdo->rollBack();
                }
                error_log("[BookingService] Unexpected Error: " . $e->getMessage());
                throw new ApiException(500, 'server_error', 'Đã xảy ra lỗi hệ thống khi tạo đơn');
            }
        }

    }

    /**
     * Expire a booking if it is pending and past expires_at (Section 5.5)
     * Handles single-booking transaction and records refund_due in audit_logs.
     *
     * @param int $bookingId
     * @param PDO|null $pdo
     * @return bool True if expired, false if not due or already non-pending
     */
    public function expireIfDue(int $bookingId, ?PDO $pdo = null): bool
    {
        $ownTx = false;
        $db = $pdo ?? $this->pdo;

        if (!$db->inTransaction()) {
            $db->exec("SET TRANSACTION ISOLATION LEVEL READ COMMITTED");
            $db->beginTransaction();
            $ownTx = true;
        }

        try {
            $booking = $this->bookingRepo->findBookingByIdForUpdate($bookingId, $db);
            if (!$booking) {
                if ($ownTx) {
                    $db->commit();
                }
                return false;
            }

            if ($booking['status'] !== 'pending') {
                if ($ownTx) {
                    $db->commit();
                }
                return false;
            }

            $expiresAt = $booking['expires_at'];
            if ($expiresAt === null || strtotime($expiresAt) > time()) {
                if ($ownTx) {
                    $db->commit();
                }
                return false;
            }

            // Booking is past expires_at -> expire it
            $payments = $this->bookingRepo->getSuccessfulPayments($bookingId, $db);
            $paidTotal = 0;
            $paymentRecords = [];

            foreach ($payments as $p) {
                $amt = (int) $p['amount'];
                $paidTotal += $amt;
                $paymentRecords[] = [
                    'payment_id'       => (int) $p['payment_id'],
                    'payment_type'     => $p['payment_type'],
                    'amount'           => $amt,
                    'transaction_code' => $p['transaction_code'],
                ];
            }

            $reason = $paidTotal > 0 ? 'host_no_response' : 'unpaid_hold_timeout';
            $this->bookingRepo->updateBookingStatus($bookingId, 'expired', null, null, $db);
            $releaseReservations = $db->prepare("UPDATE inventory_reservations SET status = 'released' WHERE booking_id = ? AND status = 'reserved'");
            $releaseReservations->execute([$bookingId]);
            $refundTotal = $this->recordSandboxRefunds($bookingId, 'booking_expired', $db);

            $this->bookingRepo->insertAuditLog(
                null,
                'booking_expired',
                'bookings',
                $bookingId,
                [
                    'from'          => 'pending',
                    'to'            => 'expired',
                    'reason'        => $reason,
                    'paid_total'    => $paidTotal,
                    'refund_due'    => 0,
                    'refunded_total' => $refundTotal,
                    'refund_status' => 'sandbox_success',
                    'payments'      => $paymentRecords,
                ],
                $db
            );

            if ($ownTx) {
                $db->commit();
            }

            return true;
        } catch (Throwable $e) {
            if ($ownTx && $db->inTransaction()) {
                $db->rollBack();
            }
            error_log("[BookingService::expireIfDue] Error expiring booking {$bookingId}: " . $e->getMessage());
            // A storage/transaction failure is not the same as "not due". Callers
            // must stop the payment/status operation instead of proceeding.
            throw new ApiException(
                500,
                'booking_expiration_failed',
                'Không thể xác nhận trạng thái hết hạn của đơn. Vui lòng thử lại.',
                [],
                $e
            );
        }
    }

    /**
     * Update booking status by Host (Section 5.4, 5.5)
     *
     * @param int $bookingId
     * @param string $newStatus
     * @param array $authUser
     * @return array
     * @throws ApiException
     */
    public function updateStatus(int $bookingId, string $newStatus, array $authUser, int $overtimeMinutes = 0): array
    {
        $allowedHostStatuses = ['confirmed', 'rejected', 'checked_in', 'completed', 'cancelled'];
        if (!in_array($newStatus, $allowedHostStatuses, true)) {
            throw new ApiException(
                400,
                'invalid_status',
                "Trạng thái '{$newStatus}' không hợp lệ cho thao tác của host"
            );
        }
        if ($overtimeMinutes < 0 || $overtimeMinutes > 480) {
            throw new ApiException(400, 'invalid_overtime_minutes', 'Số phút quá giờ phải nằm trong khoảng 0 đến 480 phút');
        }

        $this->pdo->exec("SET TRANSACTION ISOLATION LEVEL READ COMMITTED");
        $this->pdo->beginTransaction();

        try {
            $booking = $this->bookingRepo->findBookingByIdForUpdate($bookingId, $this->pdo);
            if (!$booking) {
                throw new ApiException(404, 'booking_not_found', 'Đơn đặt phòng không tồn tại');
            }

            // Ownership check: must belong to host's studio
            if ((int) $booking['host_id'] !== (int) $authUser['user_id']) {
                throw new ApiException(403, 'forbidden', 'Bạn không có quyền quản lý đơn đặt phòng này');
            }

            // Expire on access check
            if ($booking['status'] === 'pending') {
                $didExpire = $this->expireIfDue($bookingId, $this->pdo);
                if ($didExpire) {
                    $this->pdo->commit();
                    throw new ApiException(400, 'booking_expired', 'Đơn đặt phòng đã hết hạn');
                }
                $booking = $this->bookingRepo->findBookingByIdForUpdate($bookingId, $this->pdo);
            }

            // State machine validation
            BookingStateMachine::assertCanTransition($booking['status'], $newStatus);

            $completedAt = null;
            $payments = $this->bookingRepo->getSuccessfulPayments($bookingId, $this->pdo);
            $paidTotal = 0;
            $paymentRecords = [];

            foreach ($payments as $p) {
                $amt = (int) $p['amount'];
                $paidTotal += $amt;
                $paymentRecords[] = [
                    'payment_id'       => (int) $p['payment_id'],
                    'payment_type'     => $p['payment_type'],
                    'amount'           => $amt,
                    'transaction_code' => $p['transaction_code'],
                ];
            }

            // Specific requirements per target status
            if ($newStatus === 'confirmed') {
                $hasValidPayment = false;
                foreach ($payments as $p) {
                    if (in_array($p['payment_type'], ['deposit', 'full'], true)) {
                        $hasValidPayment = true;
                        break;
                    }
                }

                if (!$hasValidPayment) {
                    throw new ApiException(400, 'deposit_required', 'Đơn đặt phòng chưa được thanh toán cọc hoặc trả đủ');
                }

                if ($booking['expires_at'] && strtotime($booking['expires_at']) <= time()) {
                    throw new ApiException(400, 'booking_expired', 'Đơn đặt phòng đã hết hạn giữ chỗ');
                }
            } elseif ($newStatus === 'completed') {
                $totalAmount = (int) $booking['total_amount'];
                if ($paidTotal < $totalAmount) {
                    throw new ApiException(400, 'payment_incomplete', 'Đơn đặt phòng chưa thanh toán đủ tổng tiền thuê');
                }
                $completedAt = date('Y-m-d H:i:s');
            }

            // Update status in DB
            $this->bookingRepo->updateBookingStatus($bookingId, $newStatus, $completedAt, null, $this->pdo);

            $overtimeAmount = 0;
            if ($newStatus === 'completed' && $overtimeMinutes > 0) {
                $policy = is_string($booking['policy_snapshot'] ?? null)
                    ? (json_decode((string) $booking['policy_snapshot'], true) ?: [])
                    : (is_array($booking['policy_snapshot'] ?? null) ? $booking['policy_snapshot'] : []);
                $overtimePer30m = (int) ($policy['overtime_per_30m'] ?? 0);
                if ($overtimePer30m === 0 && isset($booking['studio_id'])) {
                    $otStmt = $this->pdo->prepare('SELECT overtime_per_30m FROM studio_policies WHERE studio_id = ?');
                    $otStmt->execute([(int) $booking['studio_id']]);
                    $overtimePer30m = max(0, (int) $otStmt->fetchColumn());
                }
                $blocks = (int) ceil($overtimeMinutes / 30);
                $overtimeAmount = $blocks * $overtimePer30m;
                $otUpdate = $this->pdo->prepare('UPDATE bookings SET overtime_minutes = ?, overtime_amount = ?, total_amount = total_amount + ?, updated_at = NOW() WHERE booking_id = ?');
                $otUpdate->execute([$overtimeMinutes, $overtimeAmount, $overtimeAmount, $bookingId]);
            }

            $refundTotal = 0;
            if (in_array($newStatus, ['rejected', 'cancelled'], true)) {
                $releaseReservations = $this->pdo->prepare("UPDATE inventory_reservations SET status = 'released' WHERE booking_id = ? AND status = 'reserved'");
                $releaseReservations->execute([$bookingId]);
                $refundTotal = $this->recordSandboxRefunds($bookingId, $newStatus === 'rejected' ? 'host_rejected' : 'host_cancelled', $this->pdo);
            }

            // Audit log
            if (in_array($newStatus, ['rejected', 'cancelled'], true) && $paidTotal > 0) {
                $auditMeta = [
                    'from'          => $booking['status'],
                    'to'            => $newStatus,
                    'reason'        => $newStatus === 'rejected' ? 'host_rejected' : 'host_cancelled',
                    'paid_total'    => $paidTotal,
                    'refund_due'    => 0,
                    'refunded_total' => $refundTotal,
                    'refund_status' => 'sandbox_success',
                    'payments'      => $paymentRecords,
                ];
            } else {
                $auditMeta = [
                    'from'         => $booking['status'],
                    'to'           => $newStatus,
                    'booking_code' => $booking['booking_code'],
                ];
                if ($completedAt !== null) {
                    $auditMeta['completed_at'] = $completedAt;
                    if ($overtimeMinutes > 0) {
                        $auditMeta['overtime_minutes'] = $overtimeMinutes;
                        $auditMeta['overtime_amount'] = $overtimeAmount;
                    }
                }
            }

            $this->bookingRepo->insertAuditLog(
                (int) $authUser['user_id'],
                'booking_status_updated',
                'bookings',
                $bookingId,
                $auditMeta,
                $this->pdo
            );

            $statusMessages = [
                'confirmed'  => 'Đơn đặt phòng đã được xác nhận',
                'rejected'   => 'Đơn đặt phòng đã bị từ chối',
                'checked_in' => 'Studio đã xác nhận check-in',
                'completed'  => 'Đơn đặt phòng đã hoàn thành',
                'cancelled'  => 'Studio đã hủy đơn đặt phòng',
            ];
            NotificationService::notifySafe(
                $this->pdo,
                (int) $booking['customer_id'],
                'booking_' . $newStatus,
                $statusMessages[$newStatus],
                "Đơn {$booking['booking_code']} tại {$booking['room_name']} chuyển sang trạng thái {$newStatus}.",
                "/my-bookings/{$bookingId}"
            );

            $this->pdo->commit();

            return $this->getBookingDetail($bookingId, $authUser);
        } catch (Throwable $e) {
            if ($this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            throw $e;
        }
    }

    /**
     * Cancel booking by Customer (Section 5.4, 5.5)
     *
     * @param int $bookingId
     * @param array $authUser
     * @return array
     * @throws ApiException
     */
    public function cancelByCustomer(int $bookingId, array $authUser): array
    {
        $this->pdo->exec("SET TRANSACTION ISOLATION LEVEL READ COMMITTED");
        $this->pdo->beginTransaction();

        try {
            $booking = $this->bookingRepo->findBookingByIdForUpdate($bookingId, $this->pdo);
            if (!$booking) {
                throw new ApiException(404, 'booking_not_found', 'Đơn đặt phòng không tồn tại');
            }

            if ((int) $booking['customer_id'] !== (int) $authUser['user_id']) {
                throw new ApiException(403, 'forbidden', 'Bạn không có quyền hủy đơn đặt phòng của người khác');
            }

            if ($booking['status'] === 'pending') {
                $didExpire = $this->expireIfDue($bookingId, $this->pdo);
                if ($didExpire) {
                    $this->pdo->commit();
                    throw new ApiException(400, 'booking_expired', 'Đơn đặt phòng đã hết hạn');
                }
                $booking = $this->bookingRepo->findBookingByIdForUpdate($bookingId, $this->pdo);
            }

            BookingStateMachine::assertCanTransition($booking['status'], 'cancelled');

            $payments = $this->bookingRepo->getSuccessfulPayments($bookingId, $this->pdo);
            $paidTotal = 0;
            $paymentRecords = [];

            foreach ($payments as $p) {
                $amt = (int) $p['amount'];
                $paidTotal += $amt;
                $paymentRecords[] = [
                    'payment_id'       => (int) $p['payment_id'],
                    'payment_type'     => $p['payment_type'],
                    'amount'           => $amt,
                    'transaction_code' => $p['transaction_code'],
                ];
            }

            $policy = is_string($booking['policy_snapshot'] ?? null)
                ? (json_decode((string) $booking['policy_snapshot'], true) ?: [])
                : (is_array($booking['policy_snapshot'] ?? null) ? $booking['policy_snapshot'] : []);
            if ($paidTotal > 0 && isset($policy['cancel_hours'])) {
                $hoursUntilStart = (strtotime((string) $booking['start_time']) - time()) / 3600;
                if ($hoursUntilStart < (int) $policy['cancel_hours']) {
                    throw new ApiException(409, 'cancellation_deadline_passed', 'Đã quá hạn hủy theo chính sách của Studio');
                }
            }

            $this->bookingRepo->updateBookingStatus($bookingId, 'cancelled', null, null, $this->pdo);
            $releaseReservations = $this->pdo->prepare("UPDATE inventory_reservations SET status = 'released' WHERE booking_id = ? AND status = 'reserved'");
            $releaseReservations->execute([$bookingId]);
            $refundTotal = $this->recordSandboxRefunds($bookingId, 'customer_cancelled', $this->pdo);

            $this->bookingRepo->insertAuditLog(
                (int) $authUser['user_id'],
                'booking_cancelled',
                'bookings',
                $bookingId,
                [
                    'from'          => $booking['status'],
                    'to'            => 'cancelled',
                    'reason'        => 'customer_cancelled',
                    'paid_total'    => $paidTotal,
                    'refund_due'    => 0,
                    'refunded_total' => $refundTotal,
                    'refund_status' => 'sandbox_success',
                    'payments'      => $paymentRecords,
                ],
                $this->pdo
            );

            NotificationService::notifySafe(
                $this->pdo,
                (int) $booking['host_id'],
                'booking_cancelled',
                'Khách hàng đã hủy đơn',
                "Đơn {$booking['booking_code']} tại {$booking['room_name']} đã bị khách hủy.",
                "/host/bookings/{$bookingId}"
            );

            $this->pdo->commit();

            return $this->getBookingDetail($bookingId, $authUser);
        } catch (Throwable $e) {
            if ($this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            throw $e;
        }
    }

    /**
     * Reschedule a pending or confirmed booking once before change_hours deadline.
     */
    public function reschedule(int $bookingId, array $input, array $authUser): array
    {
        $newStartStr = trim((string) ($input['start_time'] ?? ''));
        if ($newStartStr === '') {
            throw new ApiException(400, 'validation_error', 'Vui lòng cung cấp thời gian bắt đầu mới (start_time)');
        }
        $newStartDt = DateTimeImmutable::createFromFormat('!Y-m-d H:i:s', $newStartStr);
        if (!$newStartDt || $newStartDt->format('Y-m-d H:i:s') !== $newStartStr) {
            throw new ApiException(400, 'invalid_time_format', 'Thời gian bắt đầu mới phải đúng định dạng YYYY-MM-DD HH:mm:ss');
        }

        $this->pdo->exec("SET TRANSACTION ISOLATION LEVEL READ COMMITTED");
        $this->pdo->beginTransaction();

        try {
            $booking = $this->bookingRepo->findBookingByIdForUpdate($bookingId, $this->pdo);
            if (!$booking) {
                throw new ApiException(404, 'booking_not_found', 'Đơn đặt phòng không tồn tại');
            }
            if ((int) $booking['customer_id'] !== (int) $authUser['user_id']) {
                throw new ApiException(403, 'forbidden', 'Bạn không có quyền đổi lịch đơn của người khác');
            }
            if ($booking['status'] === 'pending') {
                $didExpire = $this->expireIfDue($bookingId, $this->pdo);
                if ($didExpire) {
                    $this->pdo->commit();
                    throw new ApiException(400, 'booking_expired', 'Đơn đặt phòng đã hết hạn');
                }
                $booking = $this->bookingRepo->findBookingByIdForUpdate($bookingId, $this->pdo);
            }
            if (!in_array($booking['status'], ['pending', 'confirmed'], true)) {
                throw new ApiException(409, 'reschedule_not_allowed', 'Chỉ đơn đang xử lý hoặc đã xác nhận mới được đổi lịch');
            }
            if ((int) ($booking['reschedule_count'] ?? 0) >= 1) {
                throw new ApiException(409, 'reschedule_limit_reached', 'Mỗi đơn đặt phòng chỉ được đổi lịch tối đa 1 lần');
            }

            $policy = is_string($booking['policy_snapshot'] ?? null)
                ? (json_decode((string) $booking['policy_snapshot'], true) ?: [])
                : (is_array($booking['policy_snapshot'] ?? null) ? $booking['policy_snapshot'] : []);
            $changeHours = isset($policy['change_hours']) ? (int) $policy['change_hours'] : 24;
            $hoursUntilStart = (strtotime((string) $booking['start_time']) - time()) / 3600;
            if ($hoursUntilStart < $changeHours) {
                throw new ApiException(409, 'reschedule_deadline_passed', "Chỉ được đổi lịch trước giờ thuê ít nhất {$changeHours} giờ");
            }

            $durationSeconds = strtotime((string) $booking['end_time']) - strtotime((string) $booking['start_time']);
            if ($durationSeconds <= 0) {
                throw new ApiException(400, 'invalid_booking_duration', 'Thời lượng đơn hiện tại không hợp lệ');
            }
            $newEndDt = $newStartDt->modify('+' . $durationSeconds . ' seconds');
            $newEndStr = $newEndDt->format('Y-m-d H:i:s');
            if (!empty($input['end_time']) && trim((string) $input['end_time']) !== $newEndStr) {
                throw new ApiException(400, 'duration_mismatch', 'Đổi lịch phải giữ nguyên thời lượng thuê ban đầu');
            }

            $details = $this->bookingRepo->getBookingDetails($bookingId, $this->pdo);
            $equipments = array_map(static fn(array $d): array => [
                'equipment_id' => (int) $d['equipment_id'],
                'quantity'     => (int) $d['quantity'],
            ], $details);

            $eval = $this->availabilityService->evaluate([
                'room_id'            => (int) $booking['room_id'],
                'rate_id'            => (int) $booking['rate_id'],
                'start_time'         => $newStartStr,
                'end_time'           => $newEndStr,
                'party_size'         => (int) ($booking['party_size'] ?? 1),
                'equipments'         => $equipments,
                'exclude_booking_id' => $bookingId,
            ], true, $this->pdo);

            $upd = $this->pdo->prepare('
                UPDATE bookings
                SET start_time = ?, end_time = ?, busy_start = ?, busy_end = ?, reschedule_count = reschedule_count + 1, updated_at = NOW()
                WHERE booking_id = ?
            ');
            $upd->execute([$eval['start_time'], $eval['end_time'], $eval['busy_start'], $eval['busy_end'], $bookingId]);

            $resUpd = $this->pdo->prepare("UPDATE inventory_reservations SET reserved_from = ?, reserved_until = ? WHERE booking_id = ? AND status = 'reserved'");
            $resUpd->execute([$eval['busy_start'], $eval['busy_end'], $bookingId]);

            $this->bookingRepo->insertAuditLog(
                (int) $authUser['user_id'],
                'booking_rescheduled',
                'bookings',
                $bookingId,
                [
                    'old_start_time' => $booking['start_time'],
                    'old_end_time'   => $booking['end_time'],
                    'new_start_time' => $eval['start_time'],
                    'new_end_time'   => $eval['end_time'],
                ],
                $this->pdo
            );

            NotificationService::notifySafe(
                $this->pdo,
                (int) $booking['host_id'],
                'booking_rescheduled',
                'Khách hàng vừa đổi lịch thuê',
                "Đơn {$booking['booking_code']} đổi sang {$eval['start_time']} – {$eval['end_time']}.",
                "/host/bookings/{$bookingId}"
            );

            $this->pdo->commit();
            return $this->getBookingDetail($bookingId, $authUser);
        } catch (Throwable $e) {
            if ($this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            throw $e;
        }
    }

    /**
     * List bookings with role scoping and status filtering
     *
     * @param array $query
     * @param array $authUser
     * @return array
     */
    public function listBookings(array $query, array $authUser): array
    {
        $role = $authUser['role'] ?? 'customer';
        $page = max(1, (int) ($query['page'] ?? 1));
        $limit = min(50, max(1, (int) ($query['limit'] ?? 12)));

        $filters = [];
        if ($role === 'customer') {
            $filters['customer_id'] = (int) $authUser['user_id'];
        } elseif ($role === 'host') {
            $filters['host_id'] = (int) $authUser['user_id'];
        }

        if (!empty($query['status'])) {
            $filters['status'] = trim((string) $query['status']);
        }

        $result = $this->bookingRepo->listBookings($filters, $page, $limit, $this->pdo);
        foreach ($result['items'] as &$booking) unset($booking['policy_snapshot']);
        unset($booking);
        return $result;
    }

    /**
     * Get booking detail with permission check and expire on access
     *
     * @param int $bookingId
     * @param array $authUser
     * @return array
     * @throws ApiException
     */
    public function getBookingDetail(int $bookingId, array $authUser): array
    {
        $booking = $this->bookingRepo->findBookingById($bookingId, $this->pdo);
        if (!$booking) {
            throw new ApiException(404, 'booking_not_found', 'Đơn đặt phòng không tồn tại');
        }

        $role = $authUser['role'] ?? 'customer';
        $userId = (int) $authUser['user_id'];

        if ($role === 'customer' && (int) $booking['customer_id'] !== $userId) {
            throw new ApiException(403, 'forbidden', 'Bạn không có quyền xem đơn đặt phòng của người khác');
        }

        if ($role === 'host' && (int) $booking['host_id'] !== $userId) {
            throw new ApiException(403, 'forbidden', 'Bạn không có quyền xem đơn đặt phòng của studio khác');
        }

        // Expire on access if pending and expired
        if ($booking['status'] === 'pending' && $booking['expires_at'] && strtotime($booking['expires_at']) <= time()) {
            $this->expireIfDue($bookingId, $this->pdo);
            $booking = $this->bookingRepo->findBookingById($bookingId, $this->pdo);
        }

        $equipments = $this->bookingRepo->getBookingDetails($bookingId, $this->pdo);
        $payments = $this->bookingRepo->getAllPayments($bookingId, $this->pdo);
        $policySnapshot = is_string($booking['policy_snapshot'] ?? null)
            ? (json_decode((string) $booking['policy_snapshot'], true) ?: [])
            : (is_array($booking['policy_snapshot'] ?? null) ? $booking['policy_snapshot'] : []);
        unset($booking['policy_snapshot']);

        return array_merge($booking, [
            'reschedule_count' => (int) ($booking['reschedule_count'] ?? 0),
            'overtime_minutes' => (int) ($booking['overtime_minutes'] ?? 0),
            'overtime_amount'  => (float) ($booking['overtime_amount'] ?? 0),
            'change_hours'     => isset($policySnapshot['change_hours']) ? (int) $policySnapshot['change_hours'] : 24,
            'overtime_per_30m' => isset($policySnapshot['overtime_per_30m']) ? (int) $policySnapshot['overtime_per_30m'] : 0,
            'equipments' => $equipments,
            'payments'   => $payments,
        ]);
    }

    private function recordSandboxRefunds(int $bookingId, string $reason, PDO $pdo): int
    {
        $payments = $this->bookingRepo->getSuccessfulPayments($bookingId, $pdo);
        $refundTotal = 0;
        $paidTotal = array_sum(array_map(static fn(array $payment): int => (int) $payment['amount'], $payments));
        $refundPercent = 100;
        $booking = [];
        if ($paidTotal > 0) {
            $bookingStmt = $pdo->prepare('SELECT start_time, policy_snapshot, note FROM bookings WHERE booking_id = ?');
            $bookingStmt->execute([$bookingId]);
            $booking = $bookingStmt->fetch(PDO::FETCH_ASSOC) ?: [];
        }
        if ($reason === 'customer_cancelled' && $paidTotal > 0) {
            $snapshot = is_string($booking['policy_snapshot'] ?? null) ? (json_decode((string) $booking['policy_snapshot'], true) ?: []) : [];
            $tiers = $snapshot['refund_tiers'] ?? [];
            if (is_array($tiers) && $tiers !== []) {
                $hoursUntilStart = (strtotime((string) ($booking['start_time'] ?? 'now')) - time()) / 3600;
                $refundPercent = 0;
                foreach ($tiers as $tier) {
                    if ($hoursUntilStart >= (float) ($tier['hours'] ?? PHP_INT_MAX)) {
                        $refundPercent = max(0, min(100, (int) ($tier['percent'] ?? 0)));
                        break;
                    }
                }
            }
        }
        $targetRefund = (int) round($paidTotal * $refundPercent / 100);
        $existingTotal = 0;
        $existingByPayment = [];
        foreach ($payments as $payment) {
            $check = $pdo->prepare('SELECT amount FROM booking_refunds WHERE payment_id = ?');
            $check->execute([(int) $payment['payment_id']]);
            $existing = $check->fetchColumn();
            if ($existing !== false) {
                $existingByPayment[(int) $payment['payment_id']] = (int) $existing;
                $existingTotal += (int) $existing;
            }
        }
        $environment = strtolower((string) ($_ENV['APP_ENV'] ?? getenv('APP_ENV') ?: 'production'));
        $isSandboxReviewEnv = in_array($environment, ['dev', 'test', 'local'], true);
        $reviewThreshold = (int) ($_ENV['SANDBOX_REFUND_REVIEW_THRESHOLD'] ?? getenv('SANDBOX_REFUND_REVIEW_THRESHOLD') ?: 0);
        $forcePendingNote = str_contains((string) ($booking['note'] ?? ''), '[SIMULATE_REFUND_PENDING]');
        $hasPendingRefund = false;
        $remainingBudget = max(0, $targetRefund - $existingTotal);
        foreach ($payments as $payment) {
            $amount = (int) $payment['amount'];
            if ($amount <= 0) continue;
            $paymentId = (int) $payment['payment_id'];
            if (isset($existingByPayment[$paymentId])) {
                $refundTotal += $existingByPayment[$paymentId];
                continue;
            }
            $refundAmount = min($amount, $remainingBudget);
            if ($refundAmount <= 0) continue;
            $refundStatus = ($isSandboxReviewEnv && ($forcePendingNote || ($reviewThreshold > 0 && $refundAmount >= $reviewThreshold)))
                ? 'pending'
                : 'success';
            if ($refundStatus === 'pending') {
                $hasPendingRefund = true;
            }
            $key = "booking-refund-{$bookingId}-{$paymentId}";
            $transactionCode = 'BRF-' . bin2hex(random_bytes(12));
            $insert = $pdo->prepare('INSERT INTO booking_refunds (payment_id, booking_id, amount, status, reason, transaction_code, idempotency_key) VALUES (?, ?, ?, ?, ?, ?, ?)');
            $insert->execute([$paymentId, $bookingId, $refundAmount, $refundStatus, $reason, $transactionCode, $key]);
            $refundTotal += $refundAmount;
            $remainingBudget -= $refundAmount;
        }
        if ($refundTotal > 0 && $paidTotal > 0) {
            $paymentStatus = $hasPendingRefund
                ? 'refund_pending'
                : ($refundTotal >= $paidTotal ? 'refunded' : 'partially_refunded');
            $this->bookingRepo->updatePaymentStatus($bookingId, $paymentStatus, $pdo);
        }
        return $refundTotal;
    }
}
