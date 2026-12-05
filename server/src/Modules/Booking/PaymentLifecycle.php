<?php

declare(strict_types=1);

namespace App\Modules\Booking;

use App\Exceptions\ApiException;

class PaymentLifecycle
{
    public const STATUS_UNPAID = 'unpaid';
    public const STATUS_PENDING = 'pending';
    public const STATUS_DEPOSIT_PAID = 'deposit_paid';
    public const STATUS_PARTIALLY_PAID = 'partially_paid';
    public const STATUS_PAID = 'paid';
    public const STATUS_FAILED = 'failed';
    public const STATUS_REFUND_PENDING = 'refund_pending';
    public const STATUS_PARTIALLY_REFUNDED = 'partially_refunded';
    public const STATUS_REFUNDED = 'refunded';

    public const RECORD_PENDING = 'pending';
    public const RECORD_SUCCESS = 'success';
    public const RECORD_FAILED = 'failed';

    public const REFUND_PENDING = 'pending';
    public const REFUND_SUCCESS = 'success';
    public const REFUND_FAILED = 'failed';

    private const PAYMENT_TRANSITIONS = [
        self::RECORD_PENDING => [
            self::RECORD_SUCCESS,
            self::RECORD_FAILED,
        ],
        self::RECORD_SUCCESS => [],
        self::RECORD_FAILED => [],
    ];

    private const REFUND_TRANSITIONS = [
        self::REFUND_PENDING => [
            self::REFUND_SUCCESS,
            self::REFUND_FAILED,
        ],
        self::REFUND_FAILED => [
            self::REFUND_SUCCESS,
            self::REFUND_FAILED,
        ],
        self::REFUND_SUCCESS => [],
    ];

    public static function canTransitionPayment(string $from, string $to): bool
    {
        $allowed = self::PAYMENT_TRANSITIONS[$from] ?? null;
        return $allowed !== null && in_array($to, $allowed, true);
    }

    public static function assertCanTransitionPayment(string $from, string $to): void
    {
        if (!self::canTransitionPayment($from, $to)) {
            throw new ApiException(
                400,
                'invalid_payment_transition',
                "Không thể chuyển trạng thái thanh toán từ '{$from}' sang '{$to}'",
                [[
                    'field' => 'payment_status',
                    'code' => 'invalid_transition',
                    'message' => "Payment transition from '{$from}' to '{$to}' is not allowed",
                ]]
            );
        }
    }

    public static function canTransitionRefund(string $from, string $to): bool
    {
        $allowed = self::REFUND_TRANSITIONS[$from] ?? null;
        return $allowed !== null && in_array($to, $allowed, true);
    }

    public static function assertCanTransitionRefund(string $from, string $to): void
    {
        if (!self::canTransitionRefund($from, $to)) {
            throw new ApiException(
                409,
                'invalid_refund_transition',
                "Không thể chuyển trạng thái hoàn tiền từ '{$from}' sang '{$to}'"
            );
        }
    }

    /**
     * Authoritative derivation of a booking's payment_status from its payment and refund records.
     * Aligns partial initial settlement with canonical 'deposit_paid' used across origin/main.
     *
     * @param int $totalAmount
     * @param array<int, array<string, mixed>> $payments
     * @param array<int, array<string, mixed>> $refunds
     */
    public static function deriveBookingPaymentStatus(int $totalAmount, array $payments, array $refunds): string
    {
        $paidTotal = 0;
        $hasPendingPayment = false;
        $hasFailedPayment = false;

        foreach ($payments as $payment) {
            $status = (string) ($payment['status'] ?? '');
            $amount = (int) round((float) ($payment['amount'] ?? 0));
            if ($status === self::RECORD_SUCCESS) {
                $paidTotal += $amount;
            } elseif ($status === self::RECORD_PENDING) {
                $hasPendingPayment = true;
            } elseif ($status === self::RECORD_FAILED) {
                $hasFailedPayment = true;
            }
        }

        $refundedTotal = 0;
        $hasPendingRefund = false;
        foreach ($refunds as $refund) {
            $status = (string) ($refund['status'] ?? '');
            $amount = (int) round((float) ($refund['amount'] ?? 0));
            if ($status === self::REFUND_SUCCESS) {
                $refundedTotal += $amount;
            } elseif ($status === self::REFUND_PENDING) {
                $hasPendingRefund = true;
            }
        }

        if ($paidTotal > 0) {
            if ($hasPendingRefund) {
                return self::STATUS_REFUND_PENDING;
            }
            if ($refundedTotal >= $paidTotal) {
                return self::STATUS_REFUNDED;
            }
            if ($refundedTotal > 0) {
                return self::STATUS_PARTIALLY_REFUNDED;
            }
            if ($paidTotal >= $totalAmount) {
                return self::STATUS_PAID;
            }
            return self::STATUS_DEPOSIT_PAID;
        }

        if ($hasPendingPayment) {
            return self::STATUS_PENDING;
        }
        if ($hasFailedPayment) {
            return self::STATUS_FAILED;
        }

        return self::STATUS_UNPAID;
    }

    /**
     * Evaluate refund percentage from studio policy tiers sorted descending by hours before start.
     *
     * @param array<int, array<string, mixed>> $tiers
     */
    public static function computeRefundPercentFromTiers(
        array $tiers,
        float $hoursUntilStart,
        bool $defaultFullWhenNoTiers = true
    ): int {
        if ($tiers === []) {
            return $defaultFullWhenNoTiers ? 100 : 0;
        }

        $sorted = $tiers;
        usort($sorted, static function (array $a, array $b): int {
            return ((float) ($b['hours'] ?? 0)) <=> ((float) ($a['hours'] ?? 0));
        });

        foreach ($sorted as $tier) {
            $threshold = (float) ($tier['hours'] ?? PHP_INT_MAX);
            if ($hoursUntilStart >= $threshold) {
                return max(0, min(100, (int) round((float) ($tier['percent'] ?? 0))));
            }
        }

        return 0;
    }
}
