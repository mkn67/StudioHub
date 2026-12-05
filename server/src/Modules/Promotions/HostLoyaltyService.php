<?php

declare(strict_types=1);

namespace App\Modules\Promotions;

use App\Core\Db;
use App\Exceptions\ApiException;
use App\Modules\Booking\PricingService;
use App\Modules\Shared\OwnershipGuard;
use DateTimeImmutable;
use PDO;

class HostLoyaltyService
{
    private HostLoyaltyRepository $repo;
    private PDO $pdo;

    public function __construct(?HostLoyaltyRepository $repo = null, ?PDO $pdo = null)
    {
        $this->pdo = $pdo ?? Db::getConnection();
        $this->repo = $repo ?? new HostLoyaltyRepository($this->pdo);
    }

    /**
     * Evaluate customer eligibility for Host-specific returning-customer discount.
     *
     * @return array{eligible: bool, policy: array<string, mixed>|null, spec: array<string, mixed>|null, history: array{completed_bookings: int, net_spending: int}}
     */
    public function evaluateEligibility(
        int $customerId,
        int $hostId,
        int $studioId,
        int $roomId,
        int $roomSubtotal,
        ?int $requestedPolicyId = null,
        bool $strictWhenRequested = false,
        ?PDO $pdo = null
    ): array {
        $db = $pdo ?? $this->pdo;
        $history = $this->repo->getCustomerHistoryWithHost($customerId, $hostId, null, $db);
        $policies = $this->repo->listActiveForScope($hostId, $studioId, $roomId, $db);

        if ($requestedPolicyId !== null) {
            $chosen = $this->repo->findById($requestedPolicyId, $db);
            if (!$chosen || (int) $chosen['host_id'] !== $hostId || $chosen['status'] !== 'active') {
                if ($strictWhenRequested) {
                    throw new ApiException(400, 'host_loyalty_policy_invalid', 'Chính sách ưu đãi khách quen không tồn tại hoặc không thuộc Studio này');
                }
                return ['eligible' => false, 'policy' => null, 'spec' => null, 'history' => $history];
            }
            if ((!empty($chosen['studio_id']) && (int) $chosen['studio_id'] !== $studioId)
                || (!empty($chosen['room_id']) && (int) $chosen['room_id'] !== $roomId)) {
                if ($strictWhenRequested) {
                    throw new ApiException(400, 'host_loyalty_scope_mismatch', 'Chính sách ưu đãi khách quen không áp dụng cho phòng đã chọn');
                }
                return ['eligible' => false, 'policy' => null, 'spec' => null, 'history' => $history];
            }
            $now = new DateTimeImmutable('now');
            if ((!empty($chosen['starts_at']) && $now < new DateTimeImmutable((string) $chosen['starts_at']))
                || (!empty($chosen['expires_at']) && $now > new DateTimeImmutable((string) $chosen['expires_at']))) {
                if ($strictWhenRequested) {
                    throw new ApiException(400, 'host_loyalty_expired', 'Chính sách ưu đãi khách quen không trong thời gian hiệu lực');
                }
                return ['eligible' => false, 'policy' => null, 'spec' => null, 'history' => $history];
            }
            if (!$this->meetsCriteria($history, $chosen)) {
                if ($strictWhenRequested) {
                    throw new ApiException(
                        403,
                        'host_loyalty_not_eligible',
                        "Bạn cần tối thiểu {$chosen['min_completed_bookings']} đơn hoàn thành với Host này để hưởng ưu đãi khách quen."
                    );
                }
                return ['eligible' => false, 'policy' => null, 'spec' => null, 'history' => $history];
            }
            return [
                'eligible' => true,
                'policy'   => $chosen,
                'spec'     => $this->buildSpec($chosen),
                'history'  => $history,
            ];
        }

        // Auto-select best qualifying policy for this Host
        $bestPolicy = null;
        $bestEstimatedDiscount = -1;
        foreach ($policies as $policy) {
            if (!$this->meetsCriteria($history, $policy)) {
                continue;
            }
            $spec = $this->buildSpec($policy);
            $simulated = PricingService::applyDiscount(
                ['room_amount' => $roomSubtotal, 'original_amount' => $roomSubtotal, 'total_amount' => $roomSubtotal],
                $spec,
                0.30,
                0
            );
            $disc = (int) $simulated['discount_amount'];
            if ($disc > $bestEstimatedDiscount) {
                $bestEstimatedDiscount = $disc;
                $bestPolicy = $policy;
            }
        }

        if ($bestPolicy === null) {
            if ($strictWhenRequested) {
                throw new ApiException(
                    403,
                    'host_loyalty_not_eligible',
                    'Bạn chưa đủ điều kiện hưởng ưu đãi khách quen của Host này.'
                );
            }
            return ['eligible' => false, 'policy' => null, 'spec' => null, 'history' => $history];
        }

        return [
            'eligible' => true,
            'policy'   => $bestPolicy,
            'spec'     => $this->buildSpec($bestPolicy),
            'history'  => $history,
        ];
    }

    public function listPoliciesForHost(int $hostId): array
    {
        return array_map(static fn(array $r): array => [
            'policy_id'              => (int) $r['policy_id'],
            'host_id'                => (int) $r['host_id'],
            'studio_id'              => $r['studio_id'] !== null ? (int) $r['studio_id'] : null,
            'studio_name'            => $r['studio_name'] ?? null,
            'room_id'                => $r['room_id'] !== null ? (int) $r['room_id'] : null,
            'room_name'              => $r['room_name'] ?? null,
            'name'                   => (string) $r['name'],
            'description'            => $r['description'] ?? null,
            'min_completed_bookings' => (int) $r['min_completed_bookings'],
            'min_host_spending'      => (int) $r['min_host_spending'],
            'discount_type'          => (string) $r['discount_type'],
            'discount_value'         => (int) $r['discount_value'],
            'max_discount_amount'    => $r['max_discount_amount'] !== null ? (int) $r['max_discount_amount'] : null,
            'starts_at'              => $r['starts_at'],
            'expires_at'             => $r['expires_at'],
            'status'                 => (string) $r['status'],
            'used_bookings_count'    => (int) ($r['used_bookings_count'] ?? 0),
            'total_discount_impact'  => (int) round((float) ($r['total_discount_impact'] ?? 0)),
        ], $this->repo->listByHost($hostId, $this->pdo));
    }

    public function getHostDiscountImpact(int $hostId): array
    {
        return $this->repo->getHostDiscountImpact($hostId, $this->pdo);
    }

    public function createPolicyForHost(int $hostId, array $input): array
    {
        $studioId = isset($input['studio_id']) && $input['studio_id'] !== '' && $input['studio_id'] !== null
            ? (int) $input['studio_id']
            : null;
        $roomId = isset($input['room_id']) && $input['room_id'] !== '' && $input['room_id'] !== null
            ? (int) $input['room_id']
            : null;
        if ($studioId !== null) {
            OwnershipGuard::assertOwnsStudio($hostId, $studioId);
        }
        if ($roomId !== null) {
            OwnershipGuard::assertOwnsRoom($hostId, $roomId);
        }

        $name = trim((string) ($input['name'] ?? ''));
        if (mb_strlen($name) < 3 || mb_strlen($name) > 150) {
            throw new ApiException(400, 'invalid_policy_name', 'Tên chính sách từ 3 đến 150 ký tự');
        }
        $minBookings = max(1, (int) ($input['min_completed_bookings'] ?? 1));
        $minSpending = max(0, (int) ($input['min_host_spending'] ?? 0));
        $discountType = trim((string) ($input['discount_type'] ?? 'percentage'));
        if (!in_array($discountType, ['percentage', 'fixed'], true)) {
            throw new ApiException(400, 'invalid_discount_type', 'Loại giảm giá phải là percentage hoặc fixed');
        }
        $discountValue = (int) ($input['discount_value'] ?? 0);
        if ($discountValue <= 0 || ($discountType === 'percentage' && $discountValue > 100)) {
            throw new ApiException(400, 'invalid_discount_value', 'Giá trị ưu đãi không hợp lệ');
        }
        $maxDiscount = !empty($input['max_discount_amount']) ? max(1, (int) $input['max_discount_amount']) : null;

        $policyId = $this->repo->insertPolicy([
            'host_id'                => $hostId,
            'studio_id'              => $studioId,
            'room_id'                => $roomId,
            'name'                   => $name,
            'description'            => $input['description'] ?? null,
            'min_completed_bookings' => $minBookings,
            'min_host_spending'      => $minSpending,
            'discount_type'          => $discountType,
            'discount_value'         => $discountValue,
            'max_discount_amount'    => $maxDiscount,
            'starts_at'              => !empty($input['starts_at']) ? str_replace('T', ' ', (string) $input['starts_at']) : null,
            'expires_at'             => !empty($input['expires_at']) ? str_replace('T', ' ', (string) $input['expires_at']) : null,
            'status'                 => in_array($input['status'] ?? 'active', ['active', 'inactive'], true) ? ($input['status'] ?? 'active') : 'active',
        ], $this->pdo);

        return $this->repo->findById($policyId, $this->pdo) ?? [];
    }

    public function updatePolicyForHost(int $hostId, int $policyId, array $input): array
    {
        $existing = $this->repo->findById($policyId, $this->pdo);
        if (!$existing) {
            throw new ApiException(404, 'policy_not_found', 'Chính sách ưu đãi không tồn tại');
        }
        if ((int) $existing['host_id'] !== $hostId) {
            throw new ApiException(403, 'forbidden', 'Bạn không có quyền chỉnh sửa chính sách ưu đãi của Host khác');
        }

        $fields = [];
        if (array_key_exists('status', $input) && in_array($input['status'], ['active', 'inactive'], true)) {
            $fields['status'] = $input['status'];
        }
        if (array_key_exists('min_completed_bookings', $input)) {
            $fields['min_completed_bookings'] = max(1, (int) $input['min_completed_bookings']);
        }
        if (array_key_exists('min_host_spending', $input)) {
            $fields['min_host_spending'] = max(0, (int) $input['min_host_spending']);
        }
        if (array_key_exists('discount_value', $input)) {
            $val = (int) $input['discount_value'];
            if ($val <= 0 || ($existing['discount_type'] === 'percentage' && $val > 100)) {
                throw new ApiException(400, 'invalid_discount_value', 'Giá trị ưu đãi không hợp lệ');
            }
            $fields['discount_value'] = $val;
        }
        $this->repo->updatePolicy($policyId, $fields, $this->pdo);
        return $this->repo->findById($policyId, $this->pdo) ?? [];
    }

    private function meetsCriteria(array $history, array $policy): bool
    {
        return $history['completed_bookings'] >= (int) $policy['min_completed_bookings']
            && $history['net_spending'] >= (int) $policy['min_host_spending'];
    }

    private function buildSpec(array $policy): array
    {
        return [
            'discount_type'          => 'host_loyalty',
            'calc_type'              => (string) $policy['discount_type'],
            'discount_value'         => (int) $policy['discount_value'],
            'max_discount_amount'    => $policy['max_discount_amount'] !== null ? (int) $policy['max_discount_amount'] : null,
            'funding_source'         => 'host',
            'voucher_id'             => null,
            'voucher_code'           => null,
            'membership_tier'        => null,
            'host_loyalty_policy_id' => (int) $policy['policy_id'],
            'label'                  => (string) $policy['name'],
        ];
    }
}
