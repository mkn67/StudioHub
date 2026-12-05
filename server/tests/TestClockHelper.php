<?php

declare(strict_types=1);

namespace Tests;

use DateTimeImmutable;
use DateTimeZone;
use PDO;
use RuntimeException;

/**
 * Shared test clock and deterministic catalog fixture helper for integration tests.
 * Uses Asia/Ho_Chi_Minh so relative future windows remain valid regardless of calendar date.
 */
final class TestClockHelper
{
    public const TIMEZONE = 'Asia/Ho_Chi_Minh';

    public static function timezone(): DateTimeZone
    {
        return new DateTimeZone(self::TIMEZONE);
    }

    public static function now(): DateTimeImmutable
    {
        return new DateTimeImmutable('now', self::timezone());
    }

    public static function futureDate(int $daysAhead): string
    {
        return self::now()->modify("+{$daysAhead} days")->format('Y-m-d');
    }

    public static function futureDateTime(int $daysAhead, int $hour, int $minute = 0): string
    {
        return self::now()
            ->modify("+{$daysAhead} days")
            ->setTime($hour, $minute, 0)
            ->format('Y-m-d H:i:s');
    }

    /**
     * Find a future YYYY-MM-DD day where all given rooms are free from $startHour to $endHour.
     *
     * @param int[] $roomIds
     */
    public static function findFreeFutureDay(
        PDO $pdo,
        array $roomIds,
        int $minDaysAhead = 2,
        int $startHour = 8,
        int $endHour = 22
    ): string {
        $day = self::now()->modify("+{$minDaysAhead} days");
        for ($i = 0; $i < 730; $i++) {
            $date = $day->format('Y-m-d');
            if (!self::hasOverlapInRange($pdo, $roomIds, "{$date} " . sprintf('%02d:00:00', $startHour), "{$date} " . sprintf('%02d:00:00', $endHour))) {
                return $date;
            }
            $day = $day->modify('+1 day');
        }

        throw new RuntimeException('Unable to locate a free future day within 730 days.');
    }

    /**
     * Find a contiguous range of $durationDays future days where all given rooms have zero active bookings.
     *
     * @param int[] $roomIds
     */
    public static function findFreeFutureRange(
        PDO $pdo,
        array $roomIds,
        int $durationDays,
        int $minDaysAhead = 20
    ): string {
        $day = self::now()->modify("+{$minDaysAhead} days");
        for ($i = 0; $i < 730; $i++) {
            $startDate = $day->format('Y-m-d');
            $endDate = $day->modify("+{$durationDays} days")->format('Y-m-d');
            if (!self::hasOverlapInRange($pdo, $roomIds, "{$startDate} 00:00:00", "{$endDate} 23:59:59")) {
                return $startDate;
            }
            $day = $day->modify('+7 days');
        }

        throw new RuntimeException('Unable to locate a free future date range within 730 days.');
    }

    /**
     * Resolve seeded Host 1 / Host 2 studios, active rooms, active rates, and equipments dynamically.
     * Optionally provisions deterministic Studio 1 test equipments only inside isolated *_test databases.
     *
     * @return array<string, mixed>
     */
    public static function resolveCatalogFixtures(PDO $pdo, bool $ensurePrimaryStudioEquipment = false): array
    {
        $host1Id = (int) ($pdo->query("SELECT user_id FROM users WHERE email = 'host1@studio.local' LIMIT 1")->fetchColumn() ?: 0);
        $host2Id = (int) ($pdo->query("SELECT user_id FROM users WHERE email = 'host2@studio.local' LIMIT 1")->fetchColumn() ?: 0);

        $studioA = self::fetchActiveStudioWithHourlyRooms($pdo, $host1Id);
        if ($studioA === null) {
            throw new RuntimeException('No active primary studio with at least 2 hourly rooms found for host1.');
        }
        $studioAId = (int) $studioA['studio_id'];

        $studioBStmt = $pdo->prepare(
            "SELECT studio_id FROM studios WHERE status = 'active' AND studio_id <> ? ORDER BY CASE WHEN host_id = ? THEN 0 ELSE 1 END, studio_id LIMIT 1"
        );
        $studioBStmt->execute([$studioAId, $host2Id]);
        $studioBId = (int) $studioBStmt->fetchColumn();
        if ($studioBId <= 0) {
            throw new RuntimeException('No secondary active studio found.');
        }

        $roomsA = self::fetchHourlyRoomsForStudio($pdo, $studioAId);
        if (count($roomsA) < 2) {
            throw new RuntimeException("Studio {$studioAId} requires at least 2 active rooms with active hour rates.");
        }

        $monthRateStmt = $pdo->prepare(
            "SELECT r.room_id, rr.rate_id, rr.unit_price
             FROM rooms r
             JOIN room_rates rr ON rr.room_id = r.room_id
             WHERE r.studio_id = ? AND r.status = 'active' AND rr.status = 'active' AND rr.rate_unit = 'month'
             ORDER BY CASE WHEN r.room_id = ? THEN 0 ELSE 1 END, rr.rate_id
             LIMIT 1"
        );
        $monthRateStmt->execute([$studioAId, (int) $roomsA[0]['room_id']]);
        $monthRate = $monthRateStmt->fetch(PDO::FETCH_ASSOC) ?: null;

        $roomsB = self::fetchHourlyRoomsForStudio($pdo, $studioBId);
        if ($roomsB === []) {
            throw new RuntimeException("Secondary studio {$studioBId} requires at least 1 active room with an active rate.");
        }

        $crossRateStmt = $pdo->prepare(
            "SELECT rr.rate_id, rr.room_id
             FROM room_rates rr
             JOIN rooms r ON r.room_id = rr.room_id
             WHERE rr.room_id <> ? AND rr.status = 'active' AND r.status = 'active'
             ORDER BY rr.room_id, rr.rate_id
             LIMIT 1"
        );
        $crossRateStmt->execute([(int) $roomsA[0]['room_id']]);
        $crossRoomRate = $crossRateStmt->fetch(PDO::FETCH_ASSOC) ?: null;

        if ($ensurePrimaryStudioEquipment) {
            self::ensureTestEquipmentsForStudio($pdo, $studioAId);
        }

        $equipA = self::fetchEquipmentsForStudio($pdo, $studioAId);
        $equipB = self::fetchEquipmentsForStudio($pdo, $studioBId);

        $hourEquipA = null;
        $sessionEquipA = null;
        foreach ($equipA as $eq) {
            if ($hourEquipA === null && $eq['pricing_unit'] === 'hour' && (int) $eq['total_quantity'] >= 4) {
                $hourEquipA = $eq;
            }
            if ($sessionEquipA === null && $eq['pricing_unit'] === 'session' && (int) $eq['total_quantity'] >= 2) {
                $sessionEquipA = $eq;
            }
        }
        $hourEquipA ??= ($equipA[0] ?? null);
        $sessionEquipA ??= ($equipA[1] ?? $hourEquipA);

        $crossStudioEq = $equipB[0] ?? null;

        return [
            'studio_a_id'       => $studioAId,
            'studio_b_id'       => $studioBId,
            'room_a1'           => $roomsA[0],
            'room_a2'           => $roomsA[1],
            'month_rate_a'      => $monthRate,
            'room_b1'           => $roomsB[0],
            'cross_room_rate'   => $crossRoomRate,
            'hour_equip_a'      => $hourEquipA,
            'session_equip_a'   => $sessionEquipA,
            'cross_studio_eq'   => $crossStudioEq,
        ];
    }

    /**
     * @param int[] $roomIds
     */
    private static function hasOverlapInRange(PDO $pdo, array $roomIds, string $start, string $end): bool
    {
        if ($roomIds === []) {
            return false;
        }
        $placeholders = implode(',', array_fill(0, count($roomIds), '?'));
        $sql = "SELECT 1 FROM bookings
                WHERE room_id IN ({$placeholders})
                  AND (
                    status IN ('confirmed', 'checked_in')
                    OR (status = 'pending' AND (expires_at IS NULL OR expires_at > NOW()))
                  )
                  AND busy_start < ?
                  AND busy_end > ?
                LIMIT 1";
        $stmt = $pdo->prepare($sql);
        $stmt->execute([...$roomIds, $end, $start]);
        return $stmt->fetchColumn() !== false;
    }

    /**
     * @return array<string, mixed>|null
     */
    private static function fetchActiveStudioWithHourlyRooms(PDO $pdo, int $preferredHostId): ?array
    {
        $sql = "SELECT s.studio_id, s.host_id
                FROM studios s
                JOIN rooms r ON r.studio_id = s.studio_id AND r.status = 'active'
                JOIN room_rates rr ON rr.room_id = r.room_id AND rr.status = 'active' AND rr.rate_unit = 'hour'
                WHERE s.status = 'active'
                GROUP BY s.studio_id, s.host_id
                HAVING COUNT(DISTINCT r.room_id) >= 2
                ORDER BY CASE WHEN s.host_id = ? THEN 0 ELSE 1 END, s.studio_id
                LIMIT 1";
        $stmt = $pdo->prepare($sql);
        $stmt->execute([$preferredHostId]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        return $row ?: null;
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    private static function fetchHourlyRoomsForStudio(PDO $pdo, int $studioId): array
    {
        $sql = "SELECT r.room_id, r.name AS room_name, r.capacity,
                       rr.rate_id, rr.unit_price, rr.minimum_units, rr.maximum_units
                FROM rooms r
                JOIN room_rates rr ON rr.room_id = r.room_id
                WHERE r.studio_id = ?
                  AND r.status = 'active'
                  AND rr.status = 'active'
                  AND rr.rate_unit = 'hour'
                  AND rr.effective_from <= CURDATE()
                  AND (rr.effective_to IS NULL OR rr.effective_to >= CURDATE())
                ORDER BY r.room_id, rr.rate_id";
        $stmt = $pdo->prepare($sql);
        $stmt->execute([$studioId]);
        $byRoom = [];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $rid = (int) $row['room_id'];
            if (!isset($byRoom[$rid])) {
                $byRoom[$rid] = [
                    'room_id'       => $rid,
                    'room_name'     => (string) $row['room_name'],
                    'capacity'      => (int) $row['capacity'],
                    'rate_id'       => (int) $row['rate_id'],
                    'unit_price'    => (int) $row['unit_price'],
                    'minimum_units' => (int) $row['minimum_units'],
                    'maximum_units' => (int) $row['maximum_units'],
                ];
            }
        }
        return array_values($byRoom);
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    private static function fetchEquipmentsForStudio(PDO $pdo, int $studioId): array
    {
        $stmt = $pdo->prepare(
            "SELECT equipment_id, studio_id, name, unit_price, pricing_unit, total_quantity
             FROM equipments
             WHERE studio_id = ? AND status = 'active'
             ORDER BY equipment_id"
        );
        $stmt->execute([$studioId]);
        return array_map(static fn (array $r): array => [
            'equipment_id'   => (int) $r['equipment_id'],
            'studio_id'      => (int) $r['studio_id'],
            'name'           => (string) $r['name'],
            'unit_price'     => (int) $r['unit_price'],
            'pricing_unit'   => (string) $r['pricing_unit'],
            'total_quantity' => (int) $r['total_quantity'],
        ], $stmt->fetchAll(PDO::FETCH_ASSOC));
    }

    private static function ensureTestEquipmentsForStudio(PDO $pdo, int $studioId): void
    {
        $dbName = (string) $pdo->query('SELECT DATABASE()')->fetchColumn();
        if (!preg_match('/_(dev|test)$/', $dbName)) {
            throw new RuntimeException("Refusing to seed fixture equipments in non-dev/test database '{$dbName}'.");
        }

        $existing = self::fetchEquipmentsForStudio($pdo, $studioId);
        $hasHour4 = false;
        $hasSession2 = false;
        foreach ($existing as $eq) {
            if ($eq['pricing_unit'] === 'hour' && $eq['total_quantity'] >= 4) {
                $hasHour4 = true;
            }
            if ($eq['pricing_unit'] === 'session' && $eq['total_quantity'] >= 2) {
                $hasSession2 = true;
            }
        }
        if ($hasHour4 && $hasSession2) {
            return;
        }

        $catStmt = $pdo->prepare('SELECT category_id FROM equipment_categories WHERE studio_id = ? ORDER BY category_id LIMIT 1');
        $catStmt->execute([$studioId]);
        $catId = (int) ($catStmt->fetchColumn() ?: 0);
        if ($catId <= 0) {
            $insCat = $pdo->prepare('INSERT INTO equipment_categories (studio_id, name) VALUES (?, ?)');
            $insCat->execute([$studioId, 'Fixture Studio Lighting']);
            $catId = (int) $pdo->lastInsertId();
        }

        if (!$hasHour4) {
            $insEq = $pdo->prepare(
                "INSERT INTO equipments (studio_id, category_id, name, brand, unit_price, pricing_unit, total_quantity, status)
                 VALUES (?, ?, ?, ?, ?, 'hour', 4, 'active')"
            );
            $insEq->execute([$studioId, $catId, 'Đèn LED Studio 300W (Fixture)', 'Godox', 50000]);
        }

        if (!$hasSession2) {
            $insEq = $pdo->prepare(
                "INSERT INTO equipments (studio_id, category_id, name, brand, unit_price, pricing_unit, total_quantity, status)
                 VALUES (?, ?, ?, ?, ?, 'session', 4, 'active')"
            );
            $insEq->execute([$studioId, $catId, 'Bộ Softbox Parabolic 120cm (Fixture)', 'Aputure', 80000]);
        }
    }
}
