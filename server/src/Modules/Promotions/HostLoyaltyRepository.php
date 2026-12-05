<?php

declare(strict_types=1);

namespace App\Modules\Promotions;

use App\Core\Db;
use PDO;

class HostLoyaltyRepository
{
    private PDO $pdo;

    public function __construct(?PDO $pdo = null)
    {
        $this->pdo = $pdo ?? Db::getConnection();
    }

    public function findById(int $policyId, ?PDO $pdo = null): ?array
    {
        $db = $pdo ?? $this->pdo;
        $stmt = $db->prepare('SELECT * FROM host_loyalty_policies WHERE policy_id = ?');
        $stmt->execute([$policyId]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        return $row ?: null;
    }

    public function listByHost(int $hostId, ?PDO $pdo = null): array
    {
        $db = $pdo ?? $this->pdo;
        $stmt = $db->prepare(
            "SELECT hlp.*, s.name AS studio_name, r.name AS room_name,
                    (SELECT COUNT(*) FROM bookings b WHERE b.host_loyalty_policy_id = hlp.policy_id AND b.status IN ('pending', 'confirmed', 'checked_in', 'completed')) AS used_bookings_count,
                    (SELECT COALESCE(SUM(b.discount_amount), 0) FROM bookings b WHERE b.host_loyalty_policy_id = hlp.policy_id AND b.status IN ('confirmed', 'checked_in', 'completed')) AS total_discount_impact
             FROM host_loyalty_policies hlp
             LEFT JOIN studios s ON s.studio_id = hlp.studio_id
             LEFT JOIN rooms r ON r.room_id = hlp.room_id
             WHERE hlp.host_id = ?
             ORDER BY hlp.created_at DESC, hlp.policy_id DESC"
        );
        $stmt->execute([$hostId]);
        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }

    public function listActiveForScope(int $hostId, int $studioId, int $roomId, ?PDO $pdo = null): array
    {
        $db = $pdo ?? $this->pdo;
        $stmt = $db->prepare(
            "SELECT * FROM host_loyalty_policies
             WHERE host_id = ?
               AND status = 'active'
               AND (studio_id IS NULL OR studio_id = ?)
               AND (room_id IS NULL OR room_id = ?)
               AND (starts_at IS NULL OR starts_at <= NOW())
               AND (expires_at IS NULL OR expires_at >= NOW())
             ORDER BY min_completed_bookings DESC, discount_value DESC, policy_id ASC"
        );
        $stmt->execute([$hostId, $studioId, $roomId]);
        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }

    /**
     * Count ONLY previous qualifying completed bookings of this customer with THIS specific host.
     * Excludes unpaid, failed, pending, cancelled, rejected, and expired bookings.
     *
     * @return array{completed_bookings: int, net_spending: int}
     */
    public function getCustomerHistoryWithHost(int $customerId, int $hostId, ?int $excludeBookingId, PDO $pdo): array
    {
        $sql = "SELECT b.booking_id, "
            . "COALESCE((SELECT SUM(p.amount) FROM payments p WHERE p.booking_id = b.booking_id AND p.status = 'success'), 0) AS paid_cash, "
            . "COALESCE((SELECT SUM(br.amount) FROM booking_refunds br WHERE br.booking_id = b.booking_id AND br.status = 'success'), 0) AS refunded_cash "
            . "FROM bookings b "
            . "JOIN rooms r ON r.room_id = b.room_id "
            . "JOIN studios s ON s.studio_id = r.studio_id "
            . "WHERE b.customer_id = ? AND s.host_id = ? AND b.status = 'completed'";
        $params = [$customerId, $hostId];
        if ($excludeBookingId !== null) {
            $sql .= ' AND b.booking_id <> ?';
            $params[] = $excludeBookingId;
        }

        $stmt = $pdo->prepare($sql);
        $stmt->execute($params);

        $completedCount = 0;
        $netSpending = 0;
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $net = (int) round((float) $row['paid_cash']) - (int) round((float) $row['refunded_cash']);
            if ($net > 0) {
                $completedCount++;
                $netSpending += $net;
            }
        }

        return [
            'completed_bookings' => $completedCount,
            'net_spending'       => $netSpending,
        ];
    }

    public function insertPolicy(array $data, ?PDO $pdo = null): int
    {
        $db = $pdo ?? $this->pdo;
        $stmt = $db->prepare(
            'INSERT INTO host_loyalty_policies ('
            . 'host_id, studio_id, room_id, name, description, min_completed_bookings, min_host_spending, '
            . 'discount_type, discount_value, max_discount_amount, starts_at, expires_at, status'
            . ') VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)'
        );
        $stmt->execute([
            $data['host_id'],
            $data['studio_id'] ?? null,
            $data['room_id'] ?? null,
            $data['name'],
            $data['description'] ?? null,
            $data['min_completed_bookings'],
            $data['min_host_spending'],
            $data['discount_type'],
            $data['discount_value'],
            $data['max_discount_amount'] ?? null,
            $data['starts_at'] ?? null,
            $data['expires_at'] ?? null,
            $data['status'] ?? 'active',
        ]);
        return (int) $db->lastInsertId();
    }

    public function updatePolicy(int $policyId, array $fields, ?PDO $pdo = null): void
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
        $params[] = $policyId;
        $stmt = $db->prepare('UPDATE host_loyalty_policies SET ' . implode(', ', $sets) . ' WHERE policy_id = ?');
        $stmt->execute($params);
    }

    public function getHostDiscountImpact(int $hostId, ?PDO $pdo = null): array
    {
        $db = $pdo ?? $this->pdo;
        $stmt = $db->prepare(
            "SELECT
                COUNT(CASE WHEN b.discount_amount > 0 THEN 1 END) AS discounted_bookings,
                COALESCE(SUM(CASE WHEN b.discount_funding_source = 'host' THEN b.discount_amount ELSE 0 END), 0) AS host_funded_discounts,
                COALESCE(SUM(CASE WHEN b.discount_funding_source = 'platform' THEN b.discount_amount ELSE 0 END), 0) AS platform_subsidized_discounts,
                COALESCE(SUM(CASE WHEN b.discount_type = 'host_loyalty' THEN b.discount_amount ELSE 0 END), 0) AS returning_customer_discounts
             FROM bookings b
             JOIN rooms r ON r.room_id = b.room_id
             JOIN studios s ON s.studio_id = r.studio_id
             WHERE s.host_id = ? AND b.status IN ('pending', 'confirmed', 'checked_in', 'completed')"
        );
        $stmt->execute([$hostId]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC) ?: [];
        return [
            'discounted_bookings'          => (int) ($row['discounted_bookings'] ?? 0),
            'host_funded_discounts'        => (int) round((float) ($row['host_funded_discounts'] ?? 0)),
            'platform_subsidized_discounts'=> (int) round((float) ($row['platform_subsidized_discounts'] ?? 0)),
            'returning_customer_discounts' => (int) round((float) ($row['returning_customer_discounts'] ?? 0)),
        ];
    }
}
