<?php

declare(strict_types=1);

namespace App\Modules\Promotions;

use App\Core\ApiResponse;
use App\Core\Request;

class PromotionController
{
    private LoyaltyService $loyaltyService;
    private HostLoyaltyService $hostLoyaltyService;

    public function __construct(
        ?LoyaltyService $loyaltyService = null,
        ?HostLoyaltyService $hostLoyaltyService = null
    ) {
        $this->loyaltyService = $loyaltyService ?? new LoyaltyService();
        $this->hostLoyaltyService = $hostLoyaltyService ?? new HostLoyaltyService();
    }

    // --- Customer Loyalty ---

    public function customerLoyaltySummary(Request $request): void
    {
        $user = $request->getAttribute('user');
        ApiResponse::ok(
            $this->loyaltyService->getCustomerSummary((int) $user['user_id']),
            'Lấy thông tin hạng thành viên và điểm thưởng thành công'
        );
    }

    // --- Host Returning Customer Loyalty Policies ---

    public function hostLoyaltyIndex(Request $request): void
    {
        $user = $request->getAttribute('user');
        $hostId = (int) $user['user_id'];
        ApiResponse::ok([
            'loyalty_policies' => $this->hostLoyaltyService->listPoliciesForHost($hostId),
            'discount_impact'  => $this->hostLoyaltyService->getHostDiscountImpact($hostId),
        ], 'Lấy chính sách ưu đãi khách quen của Host thành công');
    }

    public function hostCreateLoyaltyPolicy(Request $request): void
    {
        $user = $request->getAttribute('user');
        $created = $this->hostLoyaltyService->createPolicyForHost((int) $user['user_id'], $request->json());
        ApiResponse::created($created, 'Tạo chính sách khách quen thành công');
    }

    public function hostUpdateLoyaltyPolicy(Request $request, array $vars = []): void
    {
        $user = $request->getAttribute('user');
        $policyId = (int) ($vars['id'] ?? 0);
        $updated = $this->hostLoyaltyService->updatePolicyForHost((int) $user['user_id'], $policyId, $request->json());
        ApiResponse::ok($updated, 'Cập nhật chính sách khách quen thành công');
    }

    // --- Admin Loyalty Configuration & Ledger ---

    public function adminLoyaltyOverview(Request $request): void
    {
        ApiResponse::ok([
            'loyalty' => $this->loyaltyService->getAdminLoyaltyOverview(),
        ], 'Lấy tổng quan hạng thành viên và tích điểm thành công');
    }

    public function adminUpdateSettings(Request $request): void
    {
        $user = $request->getAttribute('user');
        $updated = $this->loyaltyService->updateAdminSettings($request->json(), (int) $user['user_id']);
        ApiResponse::ok($updated, 'Cập nhật cấu hình tích điểm thành công');
    }

    public function adminUpdateTier(Request $request, array $vars = []): void
    {
        $tierCode = (string) ($vars['code'] ?? '');
        $updated = $this->loyaltyService->updateAdminTier($tierCode, $request->json());
        ApiResponse::ok($updated, 'Cập nhật hạng thành viên thành công');
    }
}
