<?php

declare(strict_types=1);

namespace App\Modules\Promotions;

use App\Core\Db;
use App\Exceptions\ApiException;
use PDO;

class LoyaltyService
{
    private LoyaltyRepository $repo;
    private PDO $pdo;

    public function __construct(?LoyaltyRepository $repo = null, ?PDO $pdo = null)
    {
        $this->pdo = $pdo ?? Db::getConnection();
        $this->repo = $repo ?? new LoyaltyRepository($this->pdo);
    }

    public static function resolveTierFromSpending(int $spending, array $tiers): array
    {
        $chosen = $tiers[0] ?? [
            'tier_code'           => 'MEMBER',
            'display_name'        => 'Thành viên',
            'min_spending'        => 0,
            'discount_percent'    => 0,
            'max_discount_amount' => null,
        ];
        foreach ($tiers as $tier) {
            if (($tier['status'] ?? 'active') !== 'active') {
                continue;
            }
            if ($spending >= (int) $tier['min_spending']) {
                $chosen = $tier;
            }
        }
        return $chosen;
    }

    public function getCustomerSummary(int $customerId): array
    {
        $settings = $this->repo->getSettings($this->pdo);
        $tiers = $this->repo->listTiers(true, $this->pdo);
        $account = $this->repo->getAccount($customerId, $this->pdo);

        $spending = (int) $account['lifetime_eligible_spending'];
        $currentTier = $this->findTierOrResolve((string) $account['tier_code'], $spending, $tiers);

        $nextTier = null;
        foreach ($tiers as $t) {
            if ((int) $t['min_spending'] > (int) $currentTier['min_spending']) {
                $nextTier = $t;
                break;
            }
        }

        $pointsBalance = (int) $account['points_balance'];
        $remainingToNext = $nextTier !== null ? max(0, (int) $nextTier['min_spending'] - $spending) : 0;
        $progressPercent = 100;
        if ($nextTier !== null) {
            $span = max(1, (int) $nextTier['min_spending'] - (int) $currentTier['min_spending']);
            $progressPercent = (int) min(100, max(0, round((($spending - (int) $currentTier['min_spending']) / $span) * 100)));
        }

        return [
            'customer_id'                => $customerId,
            'tier_code'                  => (string) $currentTier['tier_code'],
            'tier_name'                  => (string) $currentTier['display_name'],
            'tier_discount_percent'      => (float) $currentTier['discount_percent'],
            'tier_max_discount_amount'   => $currentTier['max_discount_amount'] !== null ? (int) $currentTier['max_discount_amount'] : null,
            'lifetime_eligible_spending' => $spending,
            'points_balance'             => $pointsBalance,
            'available_points'           => max(0, $pointsBalance),
            'points_deficit'             => max(0, -$pointsBalance),
            'total_points_earned'        => (int) $account['total_points_earned'],
            'total_points_redeemed'      => (int) $account['total_points_redeemed'],
            'next_tier'                  => $nextTier ? [
                'tier_code'          => (string) $nextTier['tier_code'],
                'display_name'       => (string) $nextTier['display_name'],
                'min_spending'       => (int) $nextTier['min_spending'],
                'discount_percent'   => (float) $nextTier['discount_percent'],
                'remaining_spending' => $remainingToNext,
            ] : null,
            'progress_percent'           => $progressPercent,
            'vnd_per_point'              => (int) $settings['vnd_per_point'],
            'tiers'                      => array_map(static fn(array $t): array => [
                'tier_code'           => (string) $t['tier_code'],
                'display_name'        => (string) $t['display_name'],
                'min_spending'        => (int) $t['min_spending'],
                'discount_percent'    => (float) $t['discount_percent'],
                'max_discount_amount' => $t['max_discount_amount'] !== null ? (int) $t['max_discount_amount'] : null,
            ], $tiers),
            'transactions'               => $this->repo->listTransactions($customerId, 30, $this->pdo),
        ];
    }

    public function evaluateMembershipBenefit(int $customerId, ?PDO $pdo = null): ?array
    {
        $db = $pdo ?? $this->pdo;
        $tiers = $this->repo->listTiers(true, $db);
        $account = $this->repo->getAccount($customerId, $db);
        $tier = $this->findTierOrResolve((string) $account['tier_code'], (int) $account['lifetime_eligible_spending'], $tiers);
        $percent = (float) ($tier['discount_percent'] ?? 0);
        if ($percent <= 0) {
            return null;
        }

        return [
            'discount_type'          => 'membership_tier',
            'calc_type'              => 'percentage',
            'discount_value'         => $percent,
            'max_discount_amount'    => $tier['max_discount_amount'] !== null ? (int) $tier['max_discount_amount'] : null,
            'funding_source'         => 'platform',
            'membership_tier'        => (string) $tier['tier_code'],
            'host_loyalty_policy_id' => null,
            'label'                  => "Ưu đãi hạng {$tier['display_name']} ({$percent}%)",
        ];
    }

    public function recordCompletedBookingEarning(int $bookingId, int $customerId, ?int $actorId, PDO $pdo): ?array
    {
        $idempotencyKey = "loyalty-earn-booking-{$bookingId}";
        $existing = $this->repo->findTransactionByIdempotencyKey($idempotencyKey, $pdo);
        if ($existing !== null) {
            return $existing;
        }

        $settings = $this->repo->getSettings($pdo);
        $vndPerPoint = max(1000, (int) $settings['vnd_per_point']);
        $netCashPaid = $this->repo->computeBookingNetCashPaid($bookingId, $pdo);
        $earnedPoints = intdiv($netCashPaid, $vndPerPoint);

        $account = $this->repo->ensureAndLockAccount($customerId, $pdo);
        $tiers = $this->repo->listTiers(true, $pdo);
        $newSpending = $this->repo->computeCustomerNetEligibleSpending($customerId, $pdo);
        $resolvedTier = self::resolveTierFromSpending($newSpending, $tiers);

        $newBalance = (int) $account['points_balance'] + $earnedPoints;
        $newTotalEarned = (int) $account['total_points_earned'] + $earnedPoints;

        $this->repo->updateAccount(
            $customerId,
            (string) $resolvedTier['tier_code'],
            $newSpending,
            $newBalance,
            $newTotalEarned,
            (int) $account['total_points_redeemed'],
            $pdo
        );

        if ($earnedPoints <= 0) {
            return null;
        }

        $txId = $this->repo->insertTransaction([
            'customer_id'      => $customerId,
            'transaction_type' => 'EARN',
            'points_delta'     => $earnedPoints,
            'balance_after'    => $newBalance,
            'booking_id'       => $bookingId,
            'eligible_amount'  => $netCashPaid,
            'idempotency_key'  => $idempotencyKey,
            'description'      => "Tích {$earnedPoints} điểm từ đơn hoàn thành #{$bookingId}",
            'metadata'         => ['eligible_net_cash' => $netCashPaid, 'vnd_per_point' => $vndPerPoint],
            'created_by'       => $actorId,
        ], $pdo);

        return $this->repo->findTransactionByIdempotencyKey($idempotencyKey, $pdo) ?: ['transaction_id' => $txId];
    }

    public function adjustForRefund(int $bookingId, int $customerId, int $refundId, ?int $actorId, PDO $pdo): ?array
    {
        $idempotencyKey = "loyalty-refadj-{$refundId}";
        $existing = $this->repo->findTransactionByIdempotencyKey($idempotencyKey, $pdo);
        if ($existing !== null) {
            return $existing;
        }

        $account = $this->repo->ensureAndLockAccount($customerId, $pdo);
        $tiers = $this->repo->listTiers(true, $pdo);
        $newSpending = $this->repo->computeCustomerNetEligibleSpending($customerId, $pdo);
        $resolvedTier = self::resolveTierFromSpending($newSpending, $tiers);

        $delta = 0;
        if ($this->repo->hasBookingEarnedPoints($bookingId, $pdo)) {
            $settings = $this->repo->getSettings($pdo);
            $vndPerPoint = max(1000, (int) $settings['vnd_per_point']);
            $newNetCash = $this->repo->computeBookingNetCashPaid($bookingId, $pdo);
            $targetPoints = intdiv($newNetCash, $vndPerPoint);
            $currentBookingNetPoints = $this->repo->sumBookingNetPoints($bookingId, $pdo);
            $delta = $targetPoints - $currentBookingNetPoints;
        }

        $newBalance = (int) $account['points_balance'] + $delta;
        $newTotalEarned = max(0, (int) $account['total_points_earned'] + ($delta < 0 ? 0 : $delta));

        $this->repo->updateAccount(
            $customerId,
            (string) $resolvedTier['tier_code'],
            $newSpending,
            $newBalance,
            $newTotalEarned,
            (int) $account['total_points_redeemed'],
            $pdo
        );

        if ($delta === 0) {
            return null;
        }

        $this->repo->insertTransaction([
            'customer_id'      => $customerId,
            'transaction_type' => 'REFUND_ADJUSTMENT',
            'points_delta'     => $delta,
            'balance_after'    => $newBalance,
            'booking_id'       => $bookingId,
            'refund_id'        => $refundId,
            'eligible_amount'  => 0,
            'idempotency_key'  => $idempotencyKey,
            'description'      => "Điều chỉnh điểm sau hoàn tiền ({$delta} điểm)",
            'metadata'         => ['refund_id' => $refundId, 'deficit' => max(0, -$newBalance)],
            'created_by'       => $actorId,
        ], $pdo);

        return $this->repo->findTransactionByIdempotencyKey($idempotencyKey, $pdo);
    }

    public function getAdminLoyaltyOverview(): array
    {
        return [
            'settings'     => $this->repo->getSettings($this->pdo),
            'tiers'        => $this->repo->listTiers(false, $this->pdo),
            'transactions' => $this->repo->listAllTransactionsForAdmin(50, $this->pdo),
        ];
    }

    public function updateAdminSettings(array $input, int $adminId): array
    {
        $current = $this->repo->getSettings($this->pdo);
        $next = [
            'vnd_per_point'      => max(1000, (int) ($input['vnd_per_point'] ?? $current['vnd_per_point'])),
            'min_payable_amount' => max(0, (int) ($input['min_payable_amount'] ?? $current['min_payable_amount'])),
            'allow_stacking'     => array_key_exists('allow_stacking', $input) ? (bool) $input['allow_stacking'] : (bool) $current['allow_stacking'],
        ];
        $this->repo->updateSettings($next, $adminId, $this->pdo);
        return $this->repo->getSettings($this->pdo);
    }

    public function updateAdminTier(string $tierCode, array $input): array
    {
        $existing = $this->repo->findTier($tierCode, $this->pdo);
        if (!$existing) {
            throw new ApiException(404, 'tier_not_found', 'Hạng thành viên không tồn tại');
        }
        $fields = [];
        if (array_key_exists('display_name', $input)) {
            $fields['display_name'] = trim((string) $input['display_name']);
        }
        if (array_key_exists('min_spending', $input)) {
            $fields['min_spending'] = max(0, (int) $input['min_spending']);
        }
        if (array_key_exists('discount_percent', $input)) {
            $pct = (float) $input['discount_percent'];
            if ($pct < 0 || $pct > 100) {
                throw new ApiException(400, 'invalid_discount_percent', 'Phần trăm giảm giá phải từ 0 đến 100');
            }
            $fields['discount_percent'] = $pct;
        }
        if (array_key_exists('max_discount_amount', $input)) {
            $fields['max_discount_amount'] = $input['max_discount_amount'] === null || $input['max_discount_amount'] === ''
                ? null
                : max(1, (int) $input['max_discount_amount']);
        }
        if (array_key_exists('status', $input) && in_array($input['status'], ['active', 'inactive'], true)) {
            $fields['status'] = $input['status'];
        }
        $this->repo->updateTier($tierCode, $fields, $this->pdo);
        return $this->repo->findTier($tierCode, $this->pdo) ?? [];
    }

    private function findTierOrResolve(string $tierCode, int $spending, array $tiers): array
    {
        foreach ($tiers as $t) {
            if ($t['tier_code'] === $tierCode) {
                return $t;
            }
        }
        return self::resolveTierFromSpending($spending, $tiers);
    }
}
