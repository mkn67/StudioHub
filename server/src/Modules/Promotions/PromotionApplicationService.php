<?php

declare(strict_types=1);

namespace App\Modules\Promotions;

use App\Core\Db;
use App\Exceptions\ApiException;
use App\Modules\Booking\PricingService;
use PDO;

/**
 * Coordinates single-benefit promotion evaluation (Membership Tier OR Host Returning Customer Policy)
 * without duplicating PricingService discount math. Strictly voucher-free.
 */
class PromotionApplicationService
{
    private LoyaltyService $loyaltyService;
    private LoyaltyRepository $loyaltyRepo;
    private HostLoyaltyService $hostLoyaltyService;
    private PDO $pdo;

    public function __construct(
        ?LoyaltyService $loyaltyService = null,
        ?HostLoyaltyService $hostLoyaltyService = null,
        ?LoyaltyRepository $loyaltyRepo = null,
        ?PDO $pdo = null
    ) {
        $this->pdo = $pdo ?? Db::getConnection();
        $this->loyaltyRepo = $loyaltyRepo ?? new LoyaltyRepository($this->pdo);
        $this->loyaltyService = $loyaltyService ?? new LoyaltyService($this->loyaltyRepo, $this->pdo);
        $this->hostLoyaltyService = $hostLoyaltyService ?? new HostLoyaltyService(null, $this->pdo);
    }

    /**
     * Evaluate promotion selection and apply centralized PricingService discount rules.
     *
     * @return array{pricing: array<string, mixed>, eligible_benefits: array<string, mixed>|null}
     */
    public function applyForBooking(
        array $request,
        int $roomId,
        int $studioId,
        int $hostId,
        array $basePricing,
        float $depositRate,
        ?int $customerId,
        bool $locking,
        PDO $pdo
    ): array {
        // Never trust client-supplied discount or final amount overrides
        foreach (['discount_amount', 'final_amount', 'final_total_amount'] as $forbiddenField) {
            if (array_key_exists($forbiddenField, $request) && $request[$forbiddenField] !== null && $request[$forbiddenField] !== '') {
                throw new ApiException(400, 'untrusted_discount_amount', 'Không chấp nhận số tiền giảm giá hoặc tổng tiền cuối từ trình khách');
            }
        }

        $settings = $this->loyaltyRepo->getSettings($pdo);
        $minPayable = (int) ($settings['min_payable_amount'] ?? 10000);
        $allowStacking = !empty($settings['allow_stacking']);

        $applyMembership = !empty($request['apply_membership']);
        $hostPolicyId = isset($request['host_loyalty_policy_id']) && is_numeric($request['host_loyalty_policy_id'])
            ? (int) $request['host_loyalty_policy_id']
            : null;
        $benefitType = isset($request['benefit_type']) ? trim((string) $request['benefit_type']) : '';

        if ($benefitType !== '' && !in_array($benefitType, ['none', 'membership', 'host_loyalty'], true)) {
            throw new ApiException(400, 'invalid_benefit_type', 'Loại ưu đãi không hợp lệ');
        }

        $selectedKinds = [];
        if ($applyMembership || $benefitType === 'membership') {
            $selectedKinds[] = 'membership';
        }
        if ($hostPolicyId !== null || $benefitType === 'host_loyalty') {
            $selectedKinds[] = 'host_loyalty';
        }

        if (!$allowStacking && count(array_unique($selectedKinds)) > 1) {
            throw new ApiException(
                400,
                'discount_stacking_not_allowed',
                'Mỗi đơn đặt phòng chỉ áp dụng tối đa một loại ưu đãi (không cộng dồn hạng thành viên và ưu đãi khách quen).'
            );
        }

        $spec = null;
        if (in_array('membership', $selectedKinds, true)) {
            if ($customerId === null || $customerId <= 0) {
                throw new ApiException(401, 'unauthorized', 'Cần đăng nhập tài khoản khách hàng để áp dụng ưu đãi hạng thành viên');
            }
            $spec = $this->loyaltyService->evaluateMembershipBenefit($customerId, $pdo);
            if ($spec === null) {
                throw new ApiException(400, 'membership_no_discount', 'Hạng thành viên hiện tại của bạn chưa có mức giảm giá');
            }
        } elseif (in_array('host_loyalty', $selectedKinds, true)) {
            if ($customerId === null || $customerId <= 0) {
                throw new ApiException(401, 'unauthorized', 'Cần đăng nhập tài khoản khách hàng để áp dụng ưu đãi khách quen Studio');
            }
            $eval = $this->hostLoyaltyService->evaluateEligibility(
                $customerId,
                $hostId,
                $studioId,
                $roomId,
                (int) $basePricing['room_amount'],
                $hostPolicyId,
                true,
                $pdo
            );
            $spec = $eval['spec'];
        }

        $pricing = PricingService::applyDiscount($basePricing, $spec, $depositRate, $minPayable);

        $eligibleBenefits = null;
        if (!$locking) {
            $eligibleBenefits = $this->describeEligibleBenefits(
                $customerId,
                $hostId,
                $studioId,
                $roomId,
                $basePricing,
                $depositRate,
                $minPayable,
                $allowStacking,
                $pdo
            );
        }

        return [
            'pricing'           => $pricing,
            'eligible_benefits' => $eligibleBenefits,
        ];
    }

    private function describeEligibleBenefits(
        ?int $customerId,
        int $hostId,
        int $studioId,
        int $roomId,
        array $basePricing,
        float $depositRate,
        int $minPayable,
        bool $allowStacking,
        PDO $pdo
    ): array {
        $membershipInfo = null;
        $hostLoyaltyInfo = null;

        if ($customerId !== null && $customerId > 0) {
            $mSpec = $this->loyaltyService->evaluateMembershipBenefit($customerId, $pdo);
            if ($mSpec !== null) {
                $mQuoted = PricingService::applyDiscount($basePricing, $mSpec, $depositRate, $minPayable);
                $membershipInfo = [
                    'tier_code'       => $mSpec['membership_tier'],
                    'label'           => $mSpec['label'],
                    'discount_amount' => (int) $mQuoted['discount_amount'],
                ];
            }

            $hlEval = $this->hostLoyaltyService->evaluateEligibility(
                $customerId,
                $hostId,
                $studioId,
                $roomId,
                (int) $basePricing['room_amount'],
                null,
                false,
                $pdo
            );
            if (!empty($hlEval['eligible']) && $hlEval['spec'] !== null) {
                $hQuoted = PricingService::applyDiscount($basePricing, $hlEval['spec'], $depositRate, $minPayable);
                $hostLoyaltyInfo = [
                    'policy_id'          => (int) $hlEval['policy']['policy_id'],
                    'label'              => $hlEval['spec']['label'],
                    'discount_amount'    => (int) $hQuoted['discount_amount'],
                    'completed_bookings' => (int) $hlEval['history']['completed_bookings'],
                ];
            }
        }

        return [
            'allow_stacking' => $allowStacking,
            'membership'     => $membershipInfo,
            'host_loyalty'   => $hostLoyaltyInfo,
        ];
    }
}
