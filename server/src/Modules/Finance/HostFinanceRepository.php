<?php

declare(strict_types=1);

namespace App\Modules\Finance;

use App\Core\Db;
use PDO;

class HostFinanceRepository
{
    private PDO $pdo;

    public function __construct(?PDO $pdo = null)
    {
        $this->pdo = $pdo ?? Db::getConnection();
    }

    public function ensureAndLockAccount(int $hostId, PDO $pdo): array
    {
        $init = $pdo->prepare('INSERT IGNORE INTO host_financial_accounts (host_id) VALUES (?)');
        $init->execute([$hostId]);

        $stmt = $pdo->prepare('SELECT * FROM host_financial_accounts WHERE host_id = ? FOR UPDATE');
        $stmt->execute([$hostId]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);

        return $row ?: [
            'host_id' => $hostId,
            'available_balance' => 0,
            'pending_balance' => 0,
            'total_revenue' => 0,
            'total_refunded' => 0,
            'updated_at' => date('Y-m-d H:i:s'),
        ];
    }

    public function findAccount(int $hostId, ?PDO $pdo = null): array
    {
        $db = $pdo ?? $this->pdo;
        $stmt = $db->prepare('SELECT * FROM host_financial_accounts WHERE host_id = ?');
        $stmt->execute([$hostId]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);

        return $row ?: [
            'host_id' => $hostId,
            'available_balance' => 0,
            'pending_balance' => 0,
            'total_revenue' => 0,
            'total_refunded' => 0,
            'updated_at' => null,
        ];
    }

    public function updateAccountBalances(
        int $hostId,
        int $availableBalance,
        int $pendingBalance,
        int $totalRevenue,
        int $totalRefunded,
        PDO $pdo
    ): void {
        $stmt = $pdo->prepare(
            'UPDATE host_financial_accounts '
            . 'SET available_balance = ?, pending_balance = ?, total_revenue = ?, total_refunded = ? '
            . 'WHERE host_id = ?'
        );
        $stmt->execute([$availableBalance, $pendingBalance, $totalRevenue, $totalRefunded, $hostId]);
    }

    public function findTransactionByIdempotencyKey(string $idempotencyKey, PDO $pdo): ?array
    {
        $stmt = $pdo->prepare('SELECT * FROM host_financial_transactions WHERE idempotency_key = ?');
        $stmt->execute([$idempotencyKey]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        return $row ?: null;
    }

    public function insertTransaction(array $data, PDO $pdo): int
    {
        $stmt = $pdo->prepare(
            'INSERT INTO host_financial_transactions ('
            . 'host_id, studio_id, booking_id, payment_id, refund_id, '
            . 'transaction_type, amount, pending_delta, available_delta, '
            . 'pending_balance_after, available_balance_after, status, '
            . 'idempotency_key, description, metadata, created_by'
            . ') VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)'
        );
        $stmt->execute([
            $data['host_id'],
            $data['studio_id'] ?? null,
            $data['booking_id'] ?? null,
            $data['payment_id'] ?? null,
            $data['refund_id'] ?? null,
            $data['transaction_type'],
            $data['amount'],
            $data['pending_delta'],
            $data['available_delta'],
            $data['pending_balance_after'],
            $data['available_balance_after'],
            $data['status'] ?? 'posted',
            $data['idempotency_key'],
            $data['description'],
            isset($data['metadata']) ? json_encode($data['metadata'], JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR) : null,
            $data['created_by'] ?? null,
        ]);

        return (int) $pdo->lastInsertId();
    }

    public function getBookingLedgerNetPending(int $bookingId, PDO $pdo): int
    {
        $stmt = $pdo->prepare(
            "SELECT COALESCE(SUM(pending_delta), 0) "
            . "FROM host_financial_transactions "
            . "WHERE booking_id = ? AND status = 'posted'"
        );
        $stmt->execute([$bookingId]);
        return (int) $stmt->fetchColumn();
    }

    public function getLedgerReconciliationTotals(int $hostId, ?PDO $pdo = null): array
    {
        $db = $pdo ?? $this->pdo;
        $stmt = $db->prepare(
            "SELECT "
            . "COALESCE(SUM(pending_delta), 0) AS pending_sum, "
            . "COALESCE(SUM(available_delta), 0) AS available_sum, "
            . "COALESCE(SUM(CASE WHEN transaction_type = 'booking_payment' THEN amount ELSE 0 END), 0) AS gross_payments, "
            . "COALESCE(SUM(CASE WHEN transaction_type = 'settlement' THEN amount ELSE 0 END), 0) AS settled_cash_revenue, "
            . "COALESCE(SUM(CASE WHEN transaction_type = 'platform_subsidy' THEN amount ELSE 0 END), 0) "
            . " - COALESCE(SUM(CASE WHEN transaction_type = 'subsidy_reversal' THEN amount ELSE 0 END), 0) AS net_subsidies, "
            . "COALESCE(SUM(CASE WHEN transaction_type = 'refund' THEN amount ELSE 0 END), 0) "
            . " - COALESCE(SUM(CASE WHEN transaction_type = 'refund_reversal' THEN amount ELSE 0 END), 0) AS net_refunded "
            . "FROM host_financial_transactions "
            . "WHERE host_id = ? AND status = 'posted'"
        );
        $stmt->execute([$hostId]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC) ?: [];

        $settledCash = (int) ($row['settled_cash_revenue'] ?? 0);
        $netSubsidies = (int) ($row['net_subsidies'] ?? 0);

        return [
            'pending_sum' => (int) ($row['pending_sum'] ?? 0),
            'available_sum' => (int) ($row['available_sum'] ?? 0),
            'gross_payments' => (int) ($row['gross_payments'] ?? 0),
            'settled_revenue' => $settledCash + $netSubsidies,
            'net_subsidies' => $netSubsidies,
            'net_refunded' => (int) ($row['net_refunded'] ?? 0),
        ];
    }

    public function getSourceFinancialTotals(int $hostId, ?PDO $pdo = null): array
    {
        $db = $pdo ?? $this->pdo;

        $payStmt = $db->prepare(
            "SELECT COALESCE(SUM(p.amount), 0) AS gross_payments, "
            . "SUM(CASE WHEN p.amount > 0 AND t.transaction_id IS NULL THEN 1 ELSE 0 END) AS missing_payment_entries "
            . "FROM payments p "
            . "JOIN bookings b ON b.booking_id = p.booking_id "
            . "JOIN rooms r ON r.room_id = b.room_id "
            . "JOIN studios s ON s.studio_id = r.studio_id "
            . "LEFT JOIN host_financial_transactions t "
            . "  ON t.idempotency_key = CONCAT('fin-pay-', p.payment_id) AND t.status = 'posted' "
            . "WHERE s.host_id = ? AND p.status = 'success'"
        );
        $payStmt->execute([$hostId]);
        $payRow = $payStmt->fetch(PDO::FETCH_ASSOC) ?: [];

        $refStmt = $db->prepare(
            "SELECT COALESCE(SUM(br.amount), 0) AS total_refunded, "
            . "SUM(CASE WHEN br.amount > 0 AND t.transaction_id IS NULL THEN 1 ELSE 0 END) AS missing_refund_entries "
            . "FROM booking_refunds br "
            . "JOIN bookings b ON b.booking_id = br.booking_id "
            . "JOIN rooms r ON r.room_id = b.room_id "
            . "JOIN studios s ON s.studio_id = r.studio_id "
            . "LEFT JOIN host_financial_transactions t "
            . "  ON t.idempotency_key = CONCAT('fin-refund-', br.refund_id) AND t.status = 'posted' "
            . "WHERE s.host_id = ? AND br.status = 'success'"
        );
        $refStmt->execute([$hostId]);
        $refRow = $refStmt->fetch(PDO::FETCH_ASSOC) ?: [];

        $unsettledStmt = $db->prepare(
            "SELECT COUNT(*) FROM bookings b "
            . "JOIN rooms r ON r.room_id = b.room_id "
            . "JOIN studios s ON s.studio_id = r.studio_id "
            . "WHERE s.host_id = ? AND b.status = 'completed' "
            . "  AND COALESCE((SELECT SUM(t.pending_delta) FROM host_financial_transactions t WHERE t.booking_id = b.booking_id AND t.status = 'posted'), 0) > 0"
        );
        $unsettledStmt->execute([$hostId]);
        $unsettledCompleted = (int) $unsettledStmt->fetchColumn();

        $unresolvedStmt = $db->prepare(
            "SELECT b.booking_id FROM bookings b "
            . "JOIN rooms r ON r.room_id = b.room_id "
            . "JOIN studios s ON s.studio_id = r.studio_id "
            . "WHERE s.host_id = ? AND b.status IN ('rejected', 'expired') "
            . "  AND COALESCE((SELECT SUM(p.amount) FROM payments p WHERE p.booking_id = b.booking_id AND p.status = 'success'), 0) "
            . "    > COALESCE((SELECT SUM(br.amount) FROM booking_refunds br WHERE br.booking_id = b.booking_id AND br.status = 'success'), 0) "
            . "ORDER BY b.booking_id ASC"
        );
        $unresolvedStmt->execute([$hostId]);
        $unresolvedIds = array_map('intval', $unresolvedStmt->fetchAll(PDO::FETCH_COLUMN));

        $subStmt = $db->prepare(
            "SELECT b.booking_id, b.discount_amount, "
            . "COALESCE((SELECT SUM(p.amount) FROM payments p WHERE p.booking_id = b.booking_id AND p.status = 'success'), 0) AS paid_cash, "
            . "COALESCE((SELECT SUM(br.amount) FROM booking_refunds br WHERE br.booking_id = b.booking_id AND br.status = 'success'), 0) AS refunded_cash, "
            . "EXISTS (SELECT 1 FROM host_financial_transactions t WHERE t.idempotency_key = CONCAT('fin-subsidy-booking-', b.booking_id) AND t.status = 'posted') AS has_subsidy_tx "
            . "FROM bookings b "
            . "JOIN rooms r ON r.room_id = b.room_id "
            . "JOIN studios s ON s.studio_id = r.studio_id "
            . "WHERE s.host_id = ? AND b.status = 'completed' AND b.discount_funding_source IN ('platform', 'reward') AND b.discount_amount > 0"
        );
        $subStmt->execute([$hostId]);
        $expectedSubsidies = 0;
        $missingSubsidies = 0;
        foreach ($subStmt->fetchAll(PDO::FETCH_ASSOC) as $srow) {
            $disc = (int) round((float) $srow['discount_amount']);
            $paidCash = (int) round((float) $srow['paid_cash']);
            $refCash = (int) round((float) $srow['refunded_cash']);
            if ($paidCash > 0) {
                $expectedSubsidies += $refCash === 0
                    ? $disc
                    : (int) floor(($disc * max(0, $paidCash - $refCash)) / $paidCash);
            }
            if ((int) ($srow['has_subsidy_tx'] ?? 0) !== 1) {
                $missingSubsidies++;
            }
        }

        return [
            'gross_payments' => (int) round((float) ($payRow['gross_payments'] ?? 0)),
            'total_refunded' => (int) round((float) ($refRow['total_refunded'] ?? 0)),
            'net_subsidies' => $expectedSubsidies,
            'missing_payment_entries' => (int) ($payRow['missing_payment_entries'] ?? 0),
            'missing_refund_entries' => (int) ($refRow['missing_refund_entries'] ?? 0),
            'missing_subsidy_entries' => $missingSubsidies,
            'unsettled_completed_bookings' => $unsettledCompleted,
            'unresolved_terminated_bookings' => $unresolvedIds,
        ];
    }

    public function listTransactions(int $hostId, array $filters, int $page, int $limit, ?PDO $pdo = null): array
    {
        $db = $pdo ?? $this->pdo;
        $where = ['t.host_id = :host_id'];
        $params = ['host_id' => $hostId];

        if (!empty($filters['transaction_type'])) {
            $where[] = 't.transaction_type = :transaction_type';
            $params['transaction_type'] = $filters['transaction_type'];
        }
        if (!empty($filters['booking_id'])) {
            $where[] = 't.booking_id = :booking_id';
            $params['booking_id'] = (int) $filters['booking_id'];
        }

        $whereSql = implode(' AND ', $where);
        $countStmt = $db->prepare("SELECT COUNT(*) FROM host_financial_transactions t WHERE {$whereSql}");
        $countStmt->execute($params);
        $totalItems = (int) $countStmt->fetchColumn();

        $offset = ($page - 1) * $limit;
        $totalPages = $totalItems > 0 ? (int) ceil($totalItems / $limit) : 1;

        $stmt = $db->prepare(
            "SELECT t.*, b.booking_code, s.name AS studio_name, "
            . "p.transaction_code AS payment_transaction_code, p.payment_type, "
            . "br.transaction_code AS refund_transaction_code, br.reason AS refund_reason "
            . "FROM host_financial_transactions t "
            . "LEFT JOIN bookings b ON b.booking_id = t.booking_id "
            . "LEFT JOIN studios s ON s.studio_id = t.studio_id "
            . "LEFT JOIN payments p ON p.payment_id = t.payment_id "
            . "LEFT JOIN booking_refunds br ON br.refund_id = t.refund_id "
            . "WHERE {$whereSql} "
            . "ORDER BY t.created_at DESC, t.transaction_id DESC "
            . "LIMIT :limit OFFSET :offset"
        );
        foreach ($params as $key => $value) {
            $stmt->bindValue(':' . $key, $value, is_int($value) ? PDO::PARAM_INT : PDO::PARAM_STR);
        }
        $stmt->bindValue(':limit', $limit, PDO::PARAM_INT);
        $stmt->bindValue(':offset', $offset, PDO::PARAM_INT);
        $stmt->execute();

        $items = $stmt->fetchAll(PDO::FETCH_ASSOC);
        foreach ($items as &$item) {
            $item['transaction_id'] = (int) $item['transaction_id'];
            $item['host_id'] = (int) $item['host_id'];
            $item['booking_id'] = $item['booking_id'] !== null ? (int) $item['booking_id'] : null;
            $item['payment_id'] = $item['payment_id'] !== null ? (int) $item['payment_id'] : null;
            $item['refund_id'] = $item['refund_id'] !== null ? (int) $item['refund_id'] : null;
            $item['amount'] = (int) $item['amount'];
            $item['pending_delta'] = (int) $item['pending_delta'];
            $item['available_delta'] = (int) $item['available_delta'];
            $item['pending_balance_after'] = (int) $item['pending_balance_after'];
            $item['available_balance_after'] = (int) $item['available_balance_after'];
            $item['metadata'] = is_string($item['metadata']) ? (json_decode($item['metadata'], true) ?: null) : $item['metadata'];
        }
        unset($item);

        return [
            'items' => $items,
            'total_items' => $totalItems,
            'total_pages' => $totalPages,
            'page' => $page,
            'limit' => $limit,
        ];
    }

    public function findTransactionById(int $transactionId, ?PDO $pdo = null): ?array
    {
        $db = $pdo ?? $this->pdo;
        $stmt = $db->prepare(
            "SELECT t.*, b.booking_code, b.status AS booking_status, b.payment_status AS booking_payment_status, "
            . "s.name AS studio_name, p.transaction_code AS payment_transaction_code, p.payment_type, "
            . "br.transaction_code AS refund_transaction_code, br.reason AS refund_reason, br.refund_type "
            . "FROM host_financial_transactions t "
            . "LEFT JOIN bookings b ON b.booking_id = t.booking_id "
            . "LEFT JOIN studios s ON s.studio_id = t.studio_id "
            . "LEFT JOIN payments p ON p.payment_id = t.payment_id "
            . "LEFT JOIN booking_refunds br ON br.refund_id = t.refund_id "
            . "WHERE t.transaction_id = ?"
        );
        $stmt->execute([$transactionId]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$row) {
            return null;
        }
        $row['transaction_id'] = (int) $row['transaction_id'];
        $row['host_id'] = (int) $row['host_id'];
        $row['booking_id'] = $row['booking_id'] !== null ? (int) $row['booking_id'] : null;
        $row['payment_id'] = $row['payment_id'] !== null ? (int) $row['payment_id'] : null;
        $row['refund_id'] = $row['refund_id'] !== null ? (int) $row['refund_id'] : null;
        $row['amount'] = (int) $row['amount'];
        $row['pending_delta'] = (int) $row['pending_delta'];
        $row['available_delta'] = (int) $row['available_delta'];
        $row['pending_balance_after'] = (int) $row['pending_balance_after'];
        $row['available_balance_after'] = (int) $row['available_balance_after'];
        $row['metadata'] = is_string($row['metadata']) ? (json_decode($row['metadata'], true) ?: null) : $row['metadata'];

        return $row;
    }

    public function listRefundsForHost(int $hostId, array $filters, int $page, int $limit, ?PDO $pdo = null): array
    {
        $db = $pdo ?? $this->pdo;
        $where = ['s.host_id = :host_id'];
        $params = ['host_id' => $hostId];

        if (!empty($filters['status'])) {
            $where[] = 'br.status = :status';
            $params['status'] = $filters['status'];
        }
        if (!empty($filters['booking_id'])) {
            $where[] = 'br.booking_id = :booking_id';
            $params['booking_id'] = (int) $filters['booking_id'];
        }

        $whereSql = implode(' AND ', $where);
        $countStmt = $db->prepare(
            "SELECT COUNT(*) FROM booking_refunds br "
            . "JOIN bookings b ON b.booking_id = br.booking_id "
            . "JOIN rooms r ON r.room_id = b.room_id "
            . "JOIN studios s ON s.studio_id = r.studio_id "
            . "WHERE {$whereSql}"
        );
        $countStmt->execute($params);
        $totalItems = (int) $countStmt->fetchColumn();

        $offset = ($page - 1) * $limit;
        $totalPages = $totalItems > 0 ? (int) ceil($totalItems / $limit) : 1;

        $stmt = $db->prepare(
            "SELECT br.*, b.booking_code, b.status AS booking_status, b.payment_status AS booking_payment_status, "
            . "r.name AS room_name, s.studio_id, s.name AS studio_name, "
            . "p.payment_type, p.amount AS payment_amount, p.transaction_code AS payment_transaction_code "
            . "FROM booking_refunds br "
            . "JOIN bookings b ON b.booking_id = br.booking_id "
            . "JOIN rooms r ON r.room_id = b.room_id "
            . "JOIN studios s ON s.studio_id = r.studio_id "
            . "JOIN payments p ON p.payment_id = br.payment_id "
            . "WHERE {$whereSql} "
            . "ORDER BY br.created_at DESC, br.refund_id DESC "
            . "LIMIT :limit OFFSET :offset"
        );
        foreach ($params as $key => $value) {
            $stmt->bindValue(':' . $key, $value, is_int($value) ? PDO::PARAM_INT : PDO::PARAM_STR);
        }
        $stmt->bindValue(':limit', $limit, PDO::PARAM_INT);
        $stmt->bindValue(':offset', $offset, PDO::PARAM_INT);
        $stmt->execute();

        $items = $stmt->fetchAll(PDO::FETCH_ASSOC);
        foreach ($items as &$item) {
            $item['refund_id'] = (int) $item['refund_id'];
            $item['booking_id'] = (int) $item['booking_id'];
            $item['payment_id'] = (int) $item['payment_id'];
            $item['amount'] = (int) round((float) $item['amount']);
            $item['payment_amount'] = (int) round((float) $item['payment_amount']);
        }
        unset($item);

        return [
            'items' => $items,
            'total_items' => $totalItems,
            'total_pages' => $totalPages,
            'page' => $page,
            'limit' => $limit,
        ];
    }
}
