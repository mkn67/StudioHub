<?php

declare(strict_types=1);

namespace App\Modules\Finance;

use App\Core\Db;
use App\Exceptions\ApiException;
use PDO;

class HostFinanceService
{
    public const INSUFFICIENT_BALANCE_POLICY = 'Hoàn tiền ưu tiên trừ từ số dư chờ quyết toán của chính đơn đặt phòng, sau đó trừ từ số dư khả dụng của Host. Hoàn tiền chủ động do Host khởi tạo bị chặn nếu số dư khả dụng không đủ; hoàn tiền bắt buộc theo chính sách (hủy đơn, từ chối, hết hạn, thanh toán muộn hoặc xử lý từ Admin) vẫn được ghi nhận cho khách và chuyển phần thiếu hụt thành công nợ âm trên sổ cái của Host.';

    private HostFinanceRepository $repo;
    private PDO $pdo;

    public function __construct(?HostFinanceRepository $repo = null, ?PDO $pdo = null)
    {
        $this->pdo = $pdo ?? Db::getConnection();
        $this->repo = $repo ?? new HostFinanceRepository($this->pdo);
    }

    public function recordBookingPayment(
        int $hostId,
        int $studioId,
        int $bookingId,
        int $paymentId,
        int $amount,
        string $paymentType,
        ?int $actorId,
        PDO $pdo
    ): ?array {
        if ($amount <= 0) {
            return null;
        }

        $idempotencyKey = "fin-pay-{$paymentId}";
        $existing = $this->repo->findTransactionByIdempotencyKey($idempotencyKey, $pdo);
        if ($existing !== null) {
            return $existing;
        }

        $account = $this->repo->ensureAndLockAccount($hostId, $pdo);
        $newPending = (int) $account['pending_balance'] + $amount;
        $newAvailable = (int) $account['available_balance'];
        $totalRevenue = (int) $account['total_revenue'];
        $totalRefunded = (int) $account['total_refunded'];

        $this->repo->updateAccountBalances($hostId, $newAvailable, $newPending, $totalRevenue, $totalRefunded, $pdo);

        $txId = $this->repo->insertTransaction([
            'host_id' => $hostId,
            'studio_id' => $studioId,
            'booking_id' => $bookingId,
            'payment_id' => $paymentId,
            'transaction_type' => 'booking_payment',
            'amount' => $amount,
            'pending_delta' => $amount,
            'available_delta' => 0,
            'pending_balance_after' => $newPending,
            'available_balance_after' => $newAvailable,
            'status' => 'posted',
            'idempotency_key' => $idempotencyKey,
            'description' => "Ghi nhận thanh toán ({$paymentType}) vào số dư chờ quyết toán",
            'metadata' => [
                'payment_type' => $paymentType,
                'simulation' => true,
            ],
            'created_by' => $actorId,
        ], $pdo);

        return $this->repo->findTransactionById($txId, $pdo);
    }

    public function settleCompletedBooking(
        int $hostId,
        int $studioId,
        int $bookingId,
        ?int $actorId,
        PDO $pdo
    ): ?array {
        return $this->settleBookingPending(
            $hostId,
            $studioId,
            $bookingId,
            "fin-settle-booking-{$bookingId}",
            'Quyết toán doanh thu đơn hoàn thành sang số dư khả dụng',
            $actorId,
            $pdo
        );
    }

    public function settleAdditionalCompletedPayment(
        int $hostId,
        int $studioId,
        int $bookingId,
        int $paymentId,
        ?int $actorId,
        PDO $pdo
    ): ?array {
        return $this->settleBookingPending(
            $hostId,
            $studioId,
            $bookingId,
            "fin-settle-payment-{$paymentId}",
            'Quyết toán khoản thanh toán bổ sung (phụ thu quá giờ) sang số dư khả dụng',
            $actorId,
            $pdo
        );
    }

    public function settleForfeitedCancellation(
        int $hostId,
        int $studioId,
        int $bookingId,
        ?int $actorId,
        PDO $pdo
    ): ?array {
        return $this->settleBookingPending(
            $hostId,
            $studioId,
            $bookingId,
            "fin-forfeit-settle-{$bookingId}",
            'Quyết toán khoản giữ lại theo chính sách hủy đơn',
            $actorId,
            $pdo
        );
    }

    private function settleBookingPending(
        int $hostId,
        int $studioId,
        int $bookingId,
        string $idempotencyKey,
        string $description,
        ?int $actorId,
        PDO $pdo
    ): ?array {
        $existing = $this->repo->findTransactionByIdempotencyKey($idempotencyKey, $pdo);
        if ($existing !== null) {
            return $existing;
        }

        $unsettledPending = $this->repo->getBookingLedgerNetPending($bookingId, $pdo);
        if ($unsettledPending <= 0) {
            return null;
        }

        $account = $this->repo->ensureAndLockAccount($hostId, $pdo);
        $newPending = (int) $account['pending_balance'] - $unsettledPending;
        $newAvailable = (int) $account['available_balance'] + $unsettledPending;
        $newRevenue = (int) $account['total_revenue'] + $unsettledPending;
        $totalRefunded = (int) $account['total_refunded'];

        $this->repo->updateAccountBalances($hostId, $newAvailable, $newPending, $newRevenue, $totalRefunded, $pdo);

        $txId = $this->repo->insertTransaction([
            'host_id' => $hostId,
            'studio_id' => $studioId,
            'booking_id' => $bookingId,
            'transaction_type' => 'settlement',
            'amount' => $unsettledPending,
            'pending_delta' => -$unsettledPending,
            'available_delta' => $unsettledPending,
            'pending_balance_after' => $newPending,
            'available_balance_after' => $newAvailable,
            'status' => 'posted',
            'idempotency_key' => $idempotencyKey,
            'description' => $description,
            'metadata' => ['simulation' => true],
            'created_by' => $actorId,
        ], $pdo);

        return $this->repo->findTransactionById($txId, $pdo);
    }

    public function recordPlatformSubsidy(
        int $hostId,
        int $studioId,
        int $bookingId,
        int $subsidyAmount,
        string $fundingSource,
        ?int $actorId,
        PDO $pdo
    ): ?array {
        if ($subsidyAmount <= 0 || !in_array($fundingSource, ['platform', 'reward'], true)) {
            return null;
        }

        $idempotencyKey = "fin-subsidy-booking-{$bookingId}";
        $existing = $this->repo->findTransactionByIdempotencyKey($idempotencyKey, $pdo);
        if ($existing !== null) {
            return $existing;
        }

        $account = $this->repo->ensureAndLockAccount($hostId, $pdo);
        $newPending = (int) $account['pending_balance'];
        $newAvailable = (int) $account['available_balance'] + $subsidyAmount;
        $newRevenue = (int) $account['total_revenue'] + $subsidyAmount;
        $totalRefunded = (int) $account['total_refunded'];

        $this->repo->updateAccountBalances($hostId, $newAvailable, $newPending, $newRevenue, $totalRefunded, $pdo);

        $txId = $this->repo->insertTransaction([
            'host_id' => $hostId,
            'studio_id' => $studioId,
            'booking_id' => $bookingId,
            'transaction_type' => 'platform_subsidy',
            'amount' => $subsidyAmount,
            'pending_delta' => 0,
            'available_delta' => $subsidyAmount,
            'pending_balance_after' => $newPending,
            'available_balance_after' => $newAvailable,
            'status' => 'posted',
            'idempotency_key' => $idempotencyKey,
            'description' => "Ghi nhận trợ giá ({$fundingSource}) cho đơn hoàn thành #{$bookingId}",
            'metadata' => [
                'funding_source' => $fundingSource,
                'reimbursement_status' => 'accrued_obligation',
                'simulation' => true,
            ],
            'created_by' => $actorId,
        ], $pdo);

        return $this->repo->findTransactionById($txId, $pdo);
    }

    public function recordSubsidyReversalForRefund(
        int $hostId,
        int $studioId,
        int $bookingId,
        int $refundId,
        int $originalSubsidy,
        string $fundingSource,
        ?int $actorId,
        PDO $pdo
    ): ?array {
        if ($originalSubsidy <= 0 || !in_array($fundingSource, ['platform', 'reward'], true)) {
            return null;
        }
        $subsidyTx = $this->repo->findTransactionByIdempotencyKey("fin-subsidy-booking-{$bookingId}", $pdo);
        if ($subsidyTx === null) {
            return null;
        }

        $idempotencyKey = "fin-subsidy-rev-{$refundId}";
        $existing = $this->repo->findTransactionByIdempotencyKey($idempotencyKey, $pdo);
        if ($existing !== null) {
            return $existing;
        }

        $payStmt = $pdo->prepare("SELECT COALESCE(SUM(amount), 0) FROM payments WHERE booking_id = ? AND status = 'success'");
        $payStmt->execute([$bookingId]);
        $paidCash = (int) round((float) $payStmt->fetchColumn());

        $refStmt = $pdo->prepare("SELECT COALESCE(SUM(amount), 0) FROM booking_refunds WHERE booking_id = ? AND status = 'success'");
        $refStmt->execute([$bookingId]);
        $refundedCash = (int) round((float) $refStmt->fetchColumn());

        $expectedRemaining = $paidCash > 0
            ? (int) floor(($originalSubsidy * max(0, $paidCash - $refundedCash)) / $paidCash)
            : 0;

        $postedSubStmt = $pdo->prepare(
            "SELECT COALESCE(SUM(available_delta), 0) FROM host_financial_transactions "
            . "WHERE booking_id = ? AND transaction_type IN ('platform_subsidy', 'subsidy_reversal') AND status = 'posted'"
        );
        $postedSubStmt->execute([$bookingId]);
        $currentNetSubsidy = (int) $postedSubStmt->fetchColumn();

        $delta = $expectedRemaining - $currentNetSubsidy;
        if ($delta >= 0) {
            return null;
        }
        $reversalAmount = abs($delta);

        $account = $this->repo->ensureAndLockAccount($hostId, $pdo);
        $newPending = (int) $account['pending_balance'];
        $newAvailable = (int) $account['available_balance'] - $reversalAmount;
        $newRevenue = max(0, (int) $account['total_revenue'] - $reversalAmount);
        $totalRefunded = (int) $account['total_refunded'];

        $this->repo->updateAccountBalances($hostId, $newAvailable, $newPending, $newRevenue, $totalRefunded, $pdo);

        $txId = $this->repo->insertTransaction([
            'host_id' => $hostId,
            'studio_id' => $studioId,
            'booking_id' => $bookingId,
            'refund_id' => $refundId,
            'transaction_type' => 'subsidy_reversal',
            'amount' => $reversalAmount,
            'pending_delta' => 0,
            'available_delta' => -$reversalAmount,
            'pending_balance_after' => $newPending,
            'available_balance_after' => $newAvailable,
            'status' => 'posted',
            'idempotency_key' => $idempotencyKey,
            'description' => "Điều chỉnh khoản trợ giá ({$fundingSource}) sau hoàn tiền",
            'metadata' => [
                'funding_source' => $fundingSource,
                'refund_id' => $refundId,
                'simulation' => true,
            ],
            'created_by' => $actorId,
        ], $pdo);

        return $this->repo->findTransactionById($txId, $pdo);
    }

    public function recordRefund(
        int $hostId,
        int $studioId,
        int $bookingId,
        int $paymentId,
        int $refundId,
        int $amount,
        string $reason,
        ?int $actorId,
        bool $allowNegative,
        PDO $pdo
    ): ?array {
        if ($amount <= 0) {
            return null;
        }

        $idempotencyKey = "fin-refund-{$refundId}";
        $existing = $this->repo->findTransactionByIdempotencyKey($idempotencyKey, $pdo);
        if ($existing !== null) {
            return $existing;
        }

        $account = $this->repo->ensureAndLockAccount($hostId, $pdo);
        $bookingPending = max(0, $this->repo->getBookingLedgerNetPending($bookingId, $pdo));
        $currentPending = (int) $account['pending_balance'];
        $currentAvailable = (int) $account['available_balance'];

        $fromPending = min($amount, $bookingPending, max(0, $currentPending));
        $fromAvailable = $amount - $fromPending;

        if ($fromAvailable > 0 && !$allowNegative && ($currentAvailable - $fromAvailable) < 0) {
            throw new ApiException(
                409,
                'insufficient_host_balance',
                'Số dư khả dụng của Host không đủ để thực hiện khoản hoàn tiền này',
                [[
                    'field' => 'amount',
                    'code' => 'insufficient_host_balance',
                    'message' => "Cần {$fromAvailable} VND từ số dư khả dụng nhưng hiện chỉ có {$currentAvailable} VND",
                ]]
            );
        }

        $newPending = $currentPending - $fromPending;
        $newAvailable = $currentAvailable - $fromAvailable;
        $totalRevenue = (int) $account['total_revenue'];
        $newTotalRefunded = (int) $account['total_refunded'] + $amount;

        $this->repo->updateAccountBalances($hostId, $newAvailable, $newPending, $totalRevenue, $newTotalRefunded, $pdo);

        $txId = $this->repo->insertTransaction([
            'host_id' => $hostId,
            'studio_id' => $studioId,
            'booking_id' => $bookingId,
            'payment_id' => $paymentId,
            'refund_id' => $refundId,
            'transaction_type' => 'refund',
            'amount' => $amount,
            'pending_delta' => -$fromPending,
            'available_delta' => -$fromAvailable,
            'pending_balance_after' => $newPending,
            'available_balance_after' => $newAvailable,
            'status' => 'posted',
            'idempotency_key' => $idempotencyKey,
            'description' => "Hoàn tiền mô phỏng cho đơn thuê ({$reason})",
            'metadata' => [
                'reason' => $reason,
                'from_pending' => $fromPending,
                'from_available' => $fromAvailable,
                'balance_deficit' => $newAvailable < 0,
                'simulation' => true,
            ],
            'created_by' => $actorId,
        ], $pdo);

        return $this->repo->findTransactionById($txId, $pdo);
    }

    public function recordRefundReversal(
        int $hostId,
        int $studioId,
        int $bookingId,
        int $paymentId,
        int $refundId,
        string $reason,
        ?int $actorId,
        PDO $pdo
    ): ?array {
        $origTx = $this->repo->findTransactionByIdempotencyKey("fin-refund-{$refundId}", $pdo);
        if ($origTx === null) {
            return null;
        }

        $idempotencyKey = "fin-refund-rev-{$refundId}";
        $existing = $this->repo->findTransactionByIdempotencyKey($idempotencyKey, $pdo);
        if ($existing !== null) {
            return $existing;
        }

        $account = $this->repo->ensureAndLockAccount($hostId, $pdo);
        $pendingDelta = -((int) $origTx['pending_delta']);
        $availableDelta = -((int) $origTx['available_delta']);
        $amount = (int) $origTx['amount'];

        $newPending = (int) $account['pending_balance'] + $pendingDelta;
        $newAvailable = (int) $account['available_balance'] + $availableDelta;
        $totalRevenue = (int) $account['total_revenue'];
        $newTotalRefunded = max(0, (int) $account['total_refunded'] - $amount);

        $this->repo->updateAccountBalances($hostId, $newAvailable, $newPending, $totalRevenue, $newTotalRefunded, $pdo);

        $txId = $this->repo->insertTransaction([
            'host_id' => $hostId,
            'studio_id' => $studioId,
            'booking_id' => $bookingId,
            'payment_id' => $paymentId,
            'refund_id' => $refundId,
            'transaction_type' => 'refund_reversal',
            'amount' => $amount,
            'pending_delta' => $pendingDelta,
            'available_delta' => $availableDelta,
            'pending_balance_after' => $newPending,
            'available_balance_after' => $newAvailable,
            'status' => 'posted',
            'idempotency_key' => $idempotencyKey,
            'description' => "Đảo giao dịch hoàn tiền ({$reason})",
            'metadata' => [
                'reason' => $reason,
                'reversed_transaction_id' => (int) $origTx['transaction_id'],
                'simulation' => true,
            ],
            'created_by' => $actorId,
        ], $pdo);

        return $this->repo->findTransactionById($txId, $pdo);
    }

    public function getHostSummary(int $hostId): array
    {
        $account = $this->repo->findAccount($hostId, $this->pdo);
        $ledger = $this->repo->getLedgerReconciliationTotals($hostId, $this->pdo);
        $source = $this->repo->getSourceFinancialTotals($hostId, $this->pdo);

        $availableBalance = (int) $account['available_balance'];
        $pendingBalance = (int) $account['pending_balance'];
        $totalRevenue = (int) $account['total_revenue'];
        $totalRefunded = (int) $account['total_refunded'];

        $reconciled = $availableBalance === $ledger['available_sum']
            && $pendingBalance === $ledger['pending_sum']
            && $totalRevenue === $ledger['settled_revenue']
            && $totalRefunded === $ledger['net_refunded']
            && ($ledger['gross_payments'] - $ledger['net_refunded'] + ($ledger['net_subsidies'] ?? 0)) === ($availableBalance + $pendingBalance)
            && $ledger['gross_payments'] === $source['gross_payments']
            && $ledger['net_refunded'] === $source['total_refunded']
            && ($ledger['net_subsidies'] ?? 0) === ($source['net_subsidies'] ?? 0)
            && $source['missing_payment_entries'] === 0
            && $source['missing_refund_entries'] === 0
            && ($source['missing_subsidy_entries'] ?? 0) === 0
            && $source['unsettled_completed_bookings'] === 0
            && count($source['unresolved_terminated_bookings']) === 0;

        return [
            'host_id' => $hostId,
            'available_balance' => $availableBalance,
            'pending_balance' => $pendingBalance,
            'total_revenue' => $totalRevenue,
            'total_gross_payments' => $ledger['gross_payments'],
            'total_refunded' => $totalRefunded,
            'reconciled' => $reconciled,
            'ledger_check' => $ledger,
            'source_check' => $source,
            'unresolved_bookings' => $source['unresolved_terminated_bookings'],
            'is_simulation' => true,
            'insufficient_balance_policy' => self::INSUFFICIENT_BALANCE_POLICY,
            'updated_at' => $account['updated_at'],
        ];
    }

    /**
     * Deterministically backfill missing historical payments, refunds, and settlements
     * into host_financial_accounts & host_financial_transactions without duplicating entries.
     */
    public function reconcileHistoricalLedger(?int $hostId = null, ?PDO $pdo = null, bool $dryRun = false): array
    {
        $db = $pdo ?? $this->pdo;
        $hostSql = $hostId !== null
            ? 'SELECT DISTINCT s.host_id FROM studios s WHERE s.host_id = ? ORDER BY s.host_id ASC'
            : 'SELECT DISTINCT s.host_id FROM studios s ORDER BY s.host_id ASC';
        $hostStmt = $db->prepare($hostSql);
        $hostStmt->execute($hostId !== null ? [$hostId] : []);
        $hostIds = array_map('intval', $hostStmt->fetchAll(PDO::FETCH_COLUMN));

        $report = [
            'dry_run' => $dryRun,
            'hosts_processed' => 0,
            'payments_posted' => 0,
            'refunds_posted' => 0,
            'completed_settled' => 0,
            'cancelled_forfeits_settled' => 0,
            'rebalanced_refunded_bookings' => 0,
            'unresolved_bookings' => [],
        ];

        foreach ($hostIds as $targetHostId) {
            $ownTx = false;
            if (!$dryRun && !$db->inTransaction()) {
                $db->beginTransaction();
                $ownTx = true;
            }

            try {
                $hostDelta = [
                    'payments_posted' => 0,
                    'refunds_posted' => 0,
                    'completed_settled' => 0,
                    'cancelled_forfeits_settled' => 0,
                    'rebalanced_refunded_bookings' => 0,
                ];

                $payStmt = $db->prepare(
                    "SELECT p.payment_id, p.booking_id, p.payment_type, p.amount, p.paid_at, r.studio_id "
                    . "FROM payments p "
                    . "JOIN bookings b ON b.booking_id = p.booking_id "
                    . "JOIN rooms r ON r.room_id = b.room_id "
                    . "JOIN studios s ON s.studio_id = r.studio_id "
                    . "WHERE s.host_id = ? AND p.status = 'success' AND p.amount > 0 "
                    . "ORDER BY p.paid_at ASC, p.payment_id ASC"
                );
                $payStmt->execute([$targetHostId]);
                foreach ($payStmt->fetchAll(PDO::FETCH_ASSOC) as $p) {
                    $paymentId = (int) $p['payment_id'];
                    if ($this->repo->findTransactionByIdempotencyKey("fin-pay-{$paymentId}", $db) !== null) {
                        continue;
                    }
                    $hostDelta['payments_posted']++;
                    if (!$dryRun) {
                        $this->recordBookingPayment(
                            $targetHostId,
                            (int) $p['studio_id'],
                            (int) $p['booking_id'],
                            $paymentId,
                            (int) round((float) $p['amount']),
                            (string) $p['payment_type'],
                            null,
                            $db
                        );
                    }
                }

                $refStmt = $db->prepare(
                    "SELECT br.refund_id, br.payment_id, br.booking_id, br.amount, br.reason, br.initiated_by, r.studio_id "
                    . "FROM booking_refunds br "
                    . "JOIN bookings b ON b.booking_id = br.booking_id "
                    . "JOIN rooms r ON r.room_id = b.room_id "
                    . "JOIN studios s ON s.studio_id = r.studio_id "
                    . "WHERE s.host_id = ? AND br.status = 'success' AND br.amount > 0 "
                    . "ORDER BY br.created_at ASC, br.refund_id ASC"
                );
                $refStmt->execute([$targetHostId]);
                foreach ($refStmt->fetchAll(PDO::FETCH_ASSOC) as $ref) {
                    $refundId = (int) $ref['refund_id'];
                    if ($this->repo->findTransactionByIdempotencyKey("fin-refund-{$refundId}", $db) !== null) {
                        continue;
                    }
                    $hostDelta['refunds_posted']++;
                    if (!$dryRun) {
                        $this->recordRefund(
                            $targetHostId,
                            (int) $ref['studio_id'],
                            (int) $ref['booking_id'],
                            (int) $ref['payment_id'],
                            $refundId,
                            (int) round((float) $ref['amount']),
                            (string) $ref['reason'],
                            $ref['initiated_by'] !== null ? (int) $ref['initiated_by'] : null,
                            true,
                            $db
                        );
                    }
                }

                $bookingStmt = $db->prepare(
                    "SELECT b.booking_id, b.status, r.studio_id, "
                    . "COALESCE((SELECT SUM(p.amount) FROM payments p WHERE p.booking_id = b.booking_id AND p.status = 'success'), 0) AS paid_total, "
                    . "COALESCE((SELECT SUM(br.amount) FROM booking_refunds br WHERE br.booking_id = b.booking_id AND br.status = 'success'), 0) AS refunded_total, "
                    . "COALESCE((SELECT COUNT(*) FROM booking_refunds br WHERE br.booking_id = b.booking_id AND br.status IN ('pending', 'failed')), 0) AS pending_refunds "
                    . "FROM bookings b "
                    . "JOIN rooms r ON r.room_id = b.room_id "
                    . "JOIN studios s ON s.studio_id = r.studio_id "
                    . "WHERE s.host_id = ? "
                    . "ORDER BY b.booking_id ASC"
                );
                $bookingStmt->execute([$targetHostId]);
                foreach ($bookingStmt->fetchAll(PDO::FETCH_ASSOC) as $bk) {
                    $bookingId = (int) $bk['booking_id'];
                    $studioId = (int) $bk['studio_id'];
                    $status = (string) $bk['status'];
                    $paidTotal = (int) round((float) $bk['paid_total']);
                    $refundedTotal = (int) round((float) $bk['refunded_total']);
                    $pendingRefunds = (int) $bk['pending_refunds'];
                    $netPending = $this->repo->getBookingLedgerNetPending($bookingId, $db);

                    if ($status === 'completed' && ($netPending > 0 || ($dryRun && $paidTotal > $refundedTotal && $this->repo->findTransactionByIdempotencyKey("fin-settle-booking-{$bookingId}", $db) === null))) {
                        $hostDelta['completed_settled']++;
                        if (!$dryRun && $netPending > 0) {
                            $this->settleCompletedBooking($targetHostId, $studioId, $bookingId, null, $db);
                        }
                    } elseif ($status === 'cancelled' && $pendingRefunds === 0 && ($netPending > 0 || ($dryRun && $paidTotal > $refundedTotal && $this->repo->findTransactionByIdempotencyKey("fin-forfeit-settle-{$bookingId}", $db) === null))) {
                        if ($paidTotal > $refundedTotal) {
                            $hostDelta['cancelled_forfeits_settled']++;
                            if (!$dryRun && $netPending > 0) {
                                $this->settleForfeitedCancellation($targetHostId, $studioId, $bookingId, null, $db);
                            }
                        } elseif ($netPending > 0) {
                            $hostDelta['rebalanced_refunded_bookings']++;
                            if (!$dryRun) {
                                $this->rebalanceFullyRefundedPending($targetHostId, $studioId, $bookingId, $netPending, $db);
                            }
                        }
                    } elseif (in_array($status, ['rejected', 'expired'], true)) {
                        if ($paidTotal > $refundedTotal) {
                            $report['unresolved_bookings'][] = [
                                'host_id' => $targetHostId,
                                'booking_id' => $bookingId,
                                'status' => $status,
                                'paid_total' => $paidTotal,
                                'refunded_total' => $refundedTotal,
                                'unrefunded_amount' => $paidTotal - $refundedTotal,
                            ];
                        } elseif ($netPending > 0 && $pendingRefunds === 0) {
                            $hostDelta['rebalanced_refunded_bookings']++;
                            if (!$dryRun) {
                                $this->rebalanceFullyRefundedPending($targetHostId, $studioId, $bookingId, $netPending, $db);
                            }
                        }
                    }
                }

                $anyChange = ($hostDelta['payments_posted']
                    + $hostDelta['refunds_posted']
                    + $hostDelta['completed_settled']
                    + $hostDelta['cancelled_forfeits_settled']
                    + $hostDelta['rebalanced_refunded_bookings']) > 0;

                if (!$dryRun && $anyChange) {
                    $auditStmt = $db->prepare(
                        "INSERT INTO audit_logs (user_id, action, entity_type, entity_id, metadata) "
                        . "VALUES (NULL, 'host_finance_historical_backfill', 'host_financial_accounts', ?, ?)"
                    );
                    $auditStmt->execute([
                        $targetHostId,
                        json_encode($hostDelta, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR),
                    ]);
                }

                if ($ownTx) {
                    $db->commit();
                }

                $report['hosts_processed']++;
                $report['payments_posted'] += $hostDelta['payments_posted'];
                $report['refunds_posted'] += $hostDelta['refunds_posted'];
                $report['completed_settled'] += $hostDelta['completed_settled'];
                $report['cancelled_forfeits_settled'] += $hostDelta['cancelled_forfeits_settled'];
                $report['rebalanced_refunded_bookings'] += $hostDelta['rebalanced_refunded_bookings'];
            } catch (\Throwable $e) {
                if ($ownTx && $db->inTransaction()) {
                    $db->rollBack();
                }
                throw $e;
            }
        }

        return $report;
    }

    private function rebalanceFullyRefundedPending(
        int $hostId,
        int $studioId,
        int $bookingId,
        int $netPending,
        PDO $pdo
    ): void {
        if ($netPending <= 0) {
            return;
        }
        $key = "fin-rebal-refunded-{$bookingId}";
        if ($this->repo->findTransactionByIdempotencyKey($key, $pdo) !== null) {
            return;
        }
        $account = $this->repo->ensureAndLockAccount($hostId, $pdo);
        $newPending = (int) $account['pending_balance'] - $netPending;
        $newAvailable = (int) $account['available_balance'] + $netPending;
        $this->repo->updateAccountBalances(
            $hostId,
            $newAvailable,
            $newPending,
            (int) $account['total_revenue'],
            (int) $account['total_refunded'],
            $pdo
        );
        $this->repo->insertTransaction([
            'host_id' => $hostId,
            'studio_id' => $studioId,
            'booking_id' => $bookingId,
            'transaction_type' => 'adjustment',
            'amount' => $netPending,
            'pending_delta' => -$netPending,
            'available_delta' => $netPending,
            'pending_balance_after' => $newPending,
            'available_balance_after' => $newAvailable,
            'status' => 'posted',
            'idempotency_key' => $key,
            'description' => 'Điều chỉnh cân đối pending sang available cho đơn đã hoàn đủ tiền',
            'metadata' => ['simulation' => true, 'rebalance' => true],
            'created_by' => null,
        ], $pdo);
    }

    public function listHostTransactions(int $hostId, array $query): array
    {
        $page = max(1, (int) ($query['page'] ?? 1));
        $limit = min(50, max(1, (int) ($query['limit'] ?? 15)));
        $filters = [];

        if (!empty($query['transaction_type'])) {
            $type = trim((string) $query['transaction_type']);
            if (!in_array($type, ['booking_payment', 'settlement', 'refund', 'refund_reversal', 'adjustment', 'platform_subsidy', 'subsidy_reversal'], true)) {
                throw new ApiException(400, 'invalid_transaction_type', 'Loại giao dịch không hợp lệ');
            }
            $filters['transaction_type'] = $type;
        }

        if (!empty($query['booking_id'])) {
            $bookingId = (int) $query['booking_id'];
            $ownStmt = $this->pdo->prepare(
                'SELECT s.host_id FROM bookings b JOIN rooms r ON r.room_id = b.room_id JOIN studios s ON s.studio_id = r.studio_id WHERE b.booking_id = ?'
            );
            $ownStmt->execute([$bookingId]);
            $owner = $ownStmt->fetchColumn();
            if ($owner === false) {
                throw new ApiException(404, 'booking_not_found', 'Đơn đặt phòng không tồn tại');
            }
            if ((int) $owner !== $hostId) {
                throw new ApiException(403, 'forbidden', 'Bạn không có quyền xem giao dịch tài chính của đơn đặt phòng thuộc Host khác');
            }
            $filters['booking_id'] = $bookingId;
        }

        return $this->repo->listTransactions($hostId, $filters, $page, $limit, $this->pdo);
    }

    public function getHostTransactionDetail(int $hostId, int $transactionId): array
    {
        $tx = $this->repo->findTransactionById($transactionId, $this->pdo);
        if ($tx === null) {
            throw new ApiException(404, 'transaction_not_found', 'Giao dịch tài chính không tồn tại');
        }
        if ((int) $tx['host_id'] !== $hostId) {
            throw new ApiException(403, 'forbidden', 'Bạn không có quyền truy cập dữ liệu tài chính của Host khác');
        }

        return $tx;
    }

    public function listHostRefunds(int $hostId, array $query): array
    {
        $page = max(1, (int) ($query['page'] ?? 1));
        $limit = min(50, max(1, (int) ($query['limit'] ?? 15)));
        $filters = [];

        if (!empty($query['status'])) {
            $status = trim((string) $query['status']);
            if (!in_array($status, ['pending', 'success', 'failed'], true)) {
                throw new ApiException(400, 'invalid_status', 'Trạng thái hoàn tiền không hợp lệ');
            }
            $filters['status'] = $status;
        }

        if (!empty($query['booking_id'])) {
            $bookingId = (int) $query['booking_id'];
            $ownStmt = $this->pdo->prepare(
                'SELECT s.host_id FROM bookings b JOIN rooms r ON r.room_id = b.room_id JOIN studios s ON s.studio_id = r.studio_id WHERE b.booking_id = ?'
            );
            $ownStmt->execute([$bookingId]);
            $owner = $ownStmt->fetchColumn();
            if ($owner === false) {
                throw new ApiException(404, 'booking_not_found', 'Đơn đặt phòng không tồn tại');
            }
            if ((int) $owner !== $hostId) {
                throw new ApiException(403, 'forbidden', 'Bạn không có quyền xem hoàn tiền của Host khác');
            }
            $filters['booking_id'] = $bookingId;
        }

        return $this->repo->listRefundsForHost($hostId, $filters, $page, $limit, $this->pdo);
    }
}
