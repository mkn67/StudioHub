<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Exceptions\ApiException;
use App\Modules\Booking\PaymentLifecycle;
use PHPUnit\Framework\TestCase;

final class PaymentLifecycleTest extends TestCase
{
    public function testPaymentRecordTransitions(): void
    {
        $this->assertTrue(PaymentLifecycle::canTransitionPayment('pending', 'success'));
        $this->assertTrue(PaymentLifecycle::canTransitionPayment('pending', 'failed'));
        $this->assertFalse(PaymentLifecycle::canTransitionPayment('success', 'failed'));
        $this->assertFalse(PaymentLifecycle::canTransitionPayment('success', 'pending'));
        $this->assertFalse(PaymentLifecycle::canTransitionPayment('failed', 'success'));

        $this->expectException(ApiException::class);
        PaymentLifecycle::assertCanTransitionPayment('success', 'failed');
    }

    public function testRefundTransitions(): void
    {
        $this->assertTrue(PaymentLifecycle::canTransitionRefund('pending', 'success'));
        $this->assertTrue(PaymentLifecycle::canTransitionRefund('pending', 'failed'));
        $this->assertTrue(PaymentLifecycle::canTransitionRefund('failed', 'success'));
        $this->assertFalse(PaymentLifecycle::canTransitionRefund('success', 'failed'));
        $this->assertFalse(PaymentLifecycle::canTransitionRefund('success', 'pending'));
    }

    public function testDeriveBookingPaymentStatusCoversAllStates(): void
    {
        $this->assertSame('unpaid', PaymentLifecycle::deriveBookingPaymentStatus(100000, [], []));
        $this->assertSame('pending', PaymentLifecycle::deriveBookingPaymentStatus(100000, [
            ['status' => 'pending', 'amount' => 30000],
        ], []));
        $this->assertSame('failed', PaymentLifecycle::deriveBookingPaymentStatus(100000, [
            ['status' => 'failed', 'amount' => 30000],
        ], []));
        $this->assertSame('deposit_paid', PaymentLifecycle::deriveBookingPaymentStatus(100000, [
            ['status' => 'success', 'amount' => 30000],
        ], []));
        $this->assertSame('paid', PaymentLifecycle::deriveBookingPaymentStatus(100000, [
            ['status' => 'success', 'amount' => 30000],
            ['status' => 'success', 'amount' => 70000],
        ], []));
        $this->assertSame('refund_pending', PaymentLifecycle::deriveBookingPaymentStatus(100000, [
            ['status' => 'success', 'amount' => 30000],
        ], [
            ['status' => 'pending', 'amount' => 30000],
        ]));
        $this->assertSame('partially_refunded', PaymentLifecycle::deriveBookingPaymentStatus(100000, [
            ['status' => 'success', 'amount' => 100000],
        ], [
            ['status' => 'success', 'amount' => 40000],
        ]));
        $this->assertSame('refunded', PaymentLifecycle::deriveBookingPaymentStatus(100000, [
            ['status' => 'success', 'amount' => 100000],
        ], [
            ['status' => 'success', 'amount' => 40000],
            ['status' => 'success', 'amount' => 60000],
        ]));
    }

    public function testComputeRefundPercentFromUnsortedTiersAndBoundaries(): void
    {
        $tiers = [
            ['hours' => 12, 'percent' => 50],
            ['hours' => 48, 'percent' => 100],
            ['hours' => 24, 'percent' => 75],
        ];

        $this->assertSame(100, PaymentLifecycle::computeRefundPercentFromTiers($tiers, 48.0));
        $this->assertSame(75, PaymentLifecycle::computeRefundPercentFromTiers($tiers, 30.0));
        $this->assertSame(50, PaymentLifecycle::computeRefundPercentFromTiers($tiers, 12.0));
        $this->assertSame(0, PaymentLifecycle::computeRefundPercentFromTiers($tiers, 11.9));
        $this->assertSame(100, PaymentLifecycle::computeRefundPercentFromTiers([], 5.0, true));
        $this->assertSame(0, PaymentLifecycle::computeRefundPercentFromTiers([], 5.0, false));
    }
}
