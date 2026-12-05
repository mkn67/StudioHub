<?php

declare(strict_types=1);

namespace App\Modules\Promotions;

use App\Core\Db;
use PDO;

class LoyaltyRepository
{
    private PDO $pdo;

    public function __construct(?PDO $pdo = null)
    {
        $this->pdo = $pdo ?? Db::getConnection();
    }

    public function getSettings(?PDO $pdo = null): array
    {
        $db = $pdo ?? $this->pdo;
        $row = $db->query('SELECT * FROM loyalty_settings WHERE setting_id = 1')->fetch(PDO::FETCH_ASSOC);
        return $row ?: [
            'setting_id'         => 1,
            'vnd_per_point'      => 10000,
            'min_payable_amount' => 10000,
            'allow_stacking'     => 0,
        ];
    }

    public function updateSettings(array $data, int $actorId, ?PDO $pdo = null): void
    {
        $db = $pdo ?? $this->pdo;
        $db->exec('INSERT IGNORE INTO loyalty_settings (setting_id) VALUES (1)');
        $stmt = $db->prepare(
            'UPDATE loyalty_settings SET vnd_per_point = ?, min_payable_amount = ?, allow_stacking = ?, updated_by = ? WHERE setting_id = 1'
        );
        $stmt->execute([
            (int) $data['vnd_per_point'],
            (int) $data['min_payable_amount'],
            !empty($data['allow_stacking']) ? 1 : 0,
            $actorId,
        ]);
    }

    public function listTiers(bool $activeOnly = false, ?PDO $pdo = null): array
    {
        $db = $pdo ?? $this->pdo;
        $sql = 'SELECT * FROM membership_tiers'
            . ($activeOnly ? " WHERE status = 'active'" : '')
            . ' ORDER BY sort_order ASC, min_spending ASC';
        return $db->query($sql)->fetchAll(PDO::FETCH_ASSOC);
    }

    public function findTier(string $tierCode, ?PDO $pdo = null): ?array
    {
        $db = $pdo ?? $this->pdo;
        $stmt = $db->prepare('SELECT * FROM membership_tiers WHERE tier_code = ?');
        $stmt->execute([strtoupper(trim($tierCode))]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        return $row ?: null;
    }

    public function updateTier(string $tierCode, array $fields, ?PDO $pdo = null): void
    {
        $db = $pdo ?? $this->pdo;
        $sets = [];
        $params = [];
        foreach ($fields as $col => $val) {
            $sets[] = "{$col} = ?";
            $params[] = $val;
        }
        if ($sets === []) {
            return;
        }
        $params[] = strtoupper(trim($tierCode));
        $stmt = $db->prepare('UPDATE membership_tiers SET ' . implode(', ', $sets) . ' WHERE tier_code = ?');
        $stmt->execute($params);
    }

    public function ensureAndLockAccount(int $customerId, PDO $pdo): array
    {
        $init = $pdo->prepare('INSERT IGNORE INTO customer_loyalty_accounts (customer_id, tier_code) VALUES (?, ?)');
        $init->execute([$customerId, 'MEMBER']);

        $stmt = $pdo->prepare('SELECT * FROM customer_loyalty_accounts WHERE customer_id = ? FOR UPDATE');
        $stmt->execute([$customerId]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        return $row ?: [
            'customer_id'                => $customerId,
            'tier_code'                  => 'MEMBER',
            'lifetime_eligible_spending' => 0,
            'points_balance'             => 0,
            'total_points_earned'        => 0,
            'total_points_redeemed'      => 0,
            'updated_at'                 => date('Y-m-d H:i:s'),
        ];
    }

    public function getAccount(int $customerId, ?PDO $pdo = null): array
    {
        $db = $pdo ?? $this->pdo;
        $init = $db->prepare('INSERT IGNORE INTO customer_loyalty_accounts (customer_id, tier_code) VALUES (?, ?)');
        $init->execute([$customerId, 'MEMBER']);

        $stmt = $db->prepare('SELECT * FROM customer_loyalty_accounts WHERE customer_id = ?');
        $stmt->execute([$customerId]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        return $row ?: [
            'customer_id'                => $customerId,
            'tier_code'                  => 'MEMBER',
            'lifetime_eligible_spending' => 0,
            'points_balance'             => 0,
            'total_points_earned'        => 0,
            'total_points_redeemed'      => 0,
            'updated_at'                 => date('Y-m-d H:i:s'),
        ];
    }

    public function updateAccount(
        int $customerId,
        string $tierCode,
        int $spending,
        int $pointsBalance,
        int $totalEarned,
        int $totalRedeemed,
        PDO $pdo
    ): void {
        $stmt = $pdo->prepare(
            'UPDATE customer_loyalty_accounts '
            . 'SET tier_code = ?, lifetime_eligible_spending = ?, points_balance = ?, total_points_earned = ?, total_points_redeemed = ? '
            . 'WHERE customer_id = ?'
        );
        $stmt->execute([$tierCode, $spending, $pointsBalance, $totalEarned, $totalRedeemed, $customerId]);
    }

    public function findTransactionByIdempotencyKey(string $key, PDO $pdo): ?array
    {
        $stmt = $pdo->prepare('SELECT * FROM loyalty_point_transactions WHERE idempotency_key = ?');
        $stmt->execute([$key]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        return $row ?: null;
    }

    public function insertTransaction(array $data, PDO $pdo): int
    {
        $stmt = $pdo->prepare(
            'INSERT INTO loyalty_point_transactions ('
            . 'customer_id, transaction_type, points_delta, balance_after, booking_id, refund_id, '
            . 'eligible_amount, idempotency_key, description, metadata, created_by'
            . ') VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)'
        );
        $stmt->execute([
            $data['customer_id'],
            $data['transaction_type'],
            $data['points_delta'],
            $data['balance_after'],
            $data['booking_id'] ?? null,
            $data['refund_id'] ?? null,
            $data['eligible_amount'] ?? 0,
            $data['idempotency_key'],
            $data['description'],
            isset($data['metadata']) ? json_encode($data['metadata'], JSON_UNESCAPED_UNICODE) : null,
            $data['created_by'] ?? null,
        ]);
        return (int) $pdo->lastInsertId();
    }

    public function sumBookingNetPoints(int $bookingId, PDO $pdo): int
    {
        $stmt = $pdo->prepare(
            "SELECT COALESCE(SUM(points_delta), 0) FROM loyalty_point_transactions WHERE booking_id = ? AND transaction_type IN ('EARN', 'REFUND_ADJUSTMENT')"
        );
        $stmt->execute([$bookingId]);
        return (int) $stmt->fetchColumn();
    }

    public function hasBookingEarnedPoints(int $bookingId, PDO $pdo): bool
    {
        $stmt = $pdo->prepare(
            "SELECT 1 FROM loyalty_point_transactions WHERE booking_id = ? AND transaction_type = 'EARN' LIMIT 1"
        );
        $stmt->execute([$bookingId]);
        return $stmt->fetchColumn() !== false;
    }

    public function computeBookingNetCashPaid(int $bookingId, PDO $pdo): int
    {
        $payStmt = $pdo->prepare("SELECT COALESCE(SUM(amount), 0) FROM payments WHERE booking_id = ? AND status = 'success'");
        $payStmt->execute([$bookingId]);
        $paid = (int) round((float) $payStmt->fetchColumn());

        $refStmt = $pdo->prepare("SELECT COALESCE(SUM(amount), 0) FROM booking_refunds WHERE booking_id = ? AND status = 'success'");
        $refStmt->execute([$bookingId]);
        $refunded = (int) round((float) $refStmt->fetchColumn());

        return max(0, $paid - $refunded);
    }

    public function computeCustomerNetEligibleSpending(int $customerId, PDO $pdo): int
    {
        $stmt = $pdo->prepare(
            "SELECT b.booking_id, "
            . "COALESCE((SELECT SUM(p.amount) FROM payments p WHERE p.booking_id = b.booking_id AND p.status = 'success'), 0) AS paid_cash, "
            . "COALESCE((SELECT SUM(br.amount) FROM booking_refunds br WHERE br.booking_id = b.booking_id AND br.status = 'success'), 0) AS refunded_cash "
            . "FROM bookings b "
            . "WHERE b.customer_id = ? AND b.status = 'completed' AND b.payment_status IN ('paid', 'partially_refunded', 'refunded')"
        );
        $stmt->execute([$customerId]);
        $total = 0;
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $total += max(0, (int) round((float) $row['paid_cash']) - (int) round((float) $row['refunded_cash']));
        }
        return $total;
    }

    public function listTransactions(int $customerId, int $limit = 30, ?PDO $pdo = null): array
    {
        $db = $pdo ?? $this->pdo;
        $stmt = $db->prepare(
            'SELECT lpt.*, b.booking_code '
            . 'FROM loyalty_point_transactions lpt '
            . 'LEFT JOIN bookings b ON b.booking_id = lpt.booking_id '
            . 'WHERE lpt.customer_id = ? '
            . 'ORDER BY lpt.created_at DESC, lpt.transaction_id DESC '
            . 'LIMIT ?'
        );
        $stmt->bindValue(1, $customerId, PDO::PARAM_INT);
        $stmt->bindValue(2, $limit, PDO::PARAM_INT);
        $stmt->execute();
        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }

    public function listAllTransactionsForAdmin(int $limit = 50, ?PDO $pdo = null): array
    {
        $db = $pdo ?? $this->pdo;
        $stmt = $db->prepare(
            'SELECT lpt.*, u.email AS customer_email, u.full_name AS customer_name, b.booking_code '
            . 'FROM loyalty_point_transactions lpt '
            . 'JOIN users u ON u.user_id = lpt.customer_id '
            . 'LEFT JOIN bookings b ON b.booking_id = lpt.booking_id '
            . 'ORDER BY lpt.created_at DESC, lpt.transaction_id DESC LIMIT ?'
        );
        $stmt->bindValue(1, $limit, PDO::PARAM_INT);
        $stmt->execute();
        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }
}
