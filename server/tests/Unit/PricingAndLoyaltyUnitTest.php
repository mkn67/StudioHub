<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Modules\Booking\PricingService;
use App\Modules\Promotions\LoyaltyService;
use PHPUnit\Framework\TestCase;

final class PricingAndLoyaltyUnitTest extends TestCase
{
    public function testApplyDiscountUsesIntegerVndRoundingCapAndMinPayableFloor(): void
    {
        $rate = [
            'rate_unit'     => 'hour',
            'unit_price'    => 350000,
            'unit_minutes'  => 60,
            'minimum_units' => 1,
        ];
        $base = PricingService::calculate($rate, 120, [], 0.30);
        $this->assertSame(700000, $base['total_amount']);

        // Membership 5% -> 35,000 off -> total 665,000, deposit 199,500
        $discounted = PricingService::applyDiscount($base, [
            'discount_type'       => 'membership_tier',
            'calc_type'           => 'percentage',
            'discount_value'      => 5,
            'max_discount_amount' => 200000,
            'funding_source'      => 'platform',
            'membership_tier'     => 'GOLD',
            'label'               => 'Ưu đãi hạng Vàng (5%)',
        ], 0.30, 10000);

        $this->assertSame(700000, $discounted['original_amount']);
        $this->assertSame(35000, $discounted['discount_amount']);
        $this->assertSame(665000, $discounted['total_amount']);
        $this->assertSame(199500, $discounted['deposit_amount']);
        $this->assertSame(465500, $discounted['remaining_amount']);
        $this->assertSame('GOLD', $discounted['membership_tier']);
    }

    public function testApplyDiscountEnforcesMaxCapAndMinPayableFloor(): void
    {
        $base = PricingService::calculate([
            'rate_unit'     => 'hour',
            'unit_price'    => 50000,
            'unit_minutes'  => 60,
            'minimum_units' => 1,
        ], 60, [], 0.30);

        // Fixed discount of 50,000 cannot push payable below 10,000 floor
        $floored = PricingService::applyDiscount($base, [
            'discount_type'          => 'host_loyalty',
            'calc_type'              => 'fixed',
            'discount_value'         => 50000,
            'funding_source'         => 'host',
            'host_loyalty_policy_id' => 9,
            'label'                  => 'Ưu đãi khách quen',
        ], 0.30, 10000);

        $this->assertSame(40000, $floored['discount_amount']);
        $this->assertSame(10000, $floored['total_amount']);
        $this->assertSame(3000, $floored['deposit_amount']);
        $this->assertSame(7000, $floored['remaining_amount']);

        // Percentage cap honored with floor() rounding on integer VND
        $bigBase = PricingService::calculate([
            'rate_unit'     => 'hour',
            'unit_price'    => 350003,
            'unit_minutes'  => 60,
            'minimum_units' => 1,
        ], 240, [], 0.30);
        $capped = PricingService::applyDiscount($bigBase, [
            'discount_type'          => 'host_loyalty',
            'calc_type'              => 'percentage',
            'discount_value'         => 10,
            'max_discount_amount'    => 100000,
            'funding_source'         => 'host',
            'host_loyalty_policy_id' => 12,
        ], 0.30, 10000);

        $this->assertSame(100000, $capped['discount_amount']);
        $this->assertSame(1300012, $capped['total_amount']);
    }

    public function testResolveTierFromSpendingBoundaries(): void
    {
        $tiers = [
            ['tier_code' => 'MEMBER', 'display_name' => 'Thành viên', 'min_spending' => 0, 'status' => 'active'],
            ['tier_code' => 'SILVER', 'display_name' => 'Bạc', 'min_spending' => 1000000, 'status' => 'active'],
            ['tier_code' => 'GOLD', 'display_name' => 'Vàng', 'min_spending' => 3000000, 'status' => 'active'],
            ['tier_code' => 'PLATINUM', 'display_name' => 'Bạch kim', 'min_spending' => 5000000, 'status' => 'active'],
            ['tier_code' => 'DIAMOND', 'display_name' => 'Kim cương', 'min_spending' => 10000000, 'status' => 'active'],
        ];

        $this->assertSame('MEMBER', LoyaltyService::resolveTierFromSpending(999999, $tiers)['tier_code']);
        $this->assertSame('SILVER', LoyaltyService::resolveTierFromSpending(1000000, $tiers)['tier_code']);
        $this->assertSame('GOLD', LoyaltyService::resolveTierFromSpending(3000000, $tiers)['tier_code']);
        $this->assertSame('PLATINUM', LoyaltyService::resolveTierFromSpending(9999999, $tiers)['tier_code']);
        $this->assertSame('DIAMOND', LoyaltyService::resolveTierFromSpending(10000000, $tiers)['tier_code']);
    }
}
