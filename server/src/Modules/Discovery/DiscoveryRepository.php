<?php

declare(strict_types=1);

namespace App\Modules\Discovery;

use App\Core\Db;
use App\Modules\Rooms\RoomRepository;
use PDO;

class DiscoveryRepository
{
    private PDO $pdo;
    private RoomRepository $roomRepo;

    public function __construct(?PDO $pdo = null, ?RoomRepository $roomRepo = null)
    {
        $this->pdo = $pdo ?? Db::getConnection();
        $this->roomRepo = $roomRepo ?? new RoomRepository($this->pdo);
    }

    public function getPdo(): PDO
    {
        return $this->pdo;
    }

    public function getRoomRepo(): RoomRepository
    {
        return $this->roomRepo;
    }

    /**
     * Distinct active cities/districts with room & studio counts from live catalog.
     */
    public function fetchActiveLocations(): array
    {
        $districtStmt = $this->pdo->query(
            "SELECT TRIM(s.district) AS district, TRIM(s.city) AS city, "
            . "COUNT(DISTINCT r.room_id) AS room_count, COUNT(DISTINCT s.studio_id) AS studio_count "
            . "FROM rooms r "
            . "JOIN studios s ON s.studio_id = r.studio_id "
            . "WHERE r.status = 'active' AND s.status = 'active' "
            . "AND s.district IS NOT NULL AND TRIM(s.district) <> '' "
            . "GROUP BY TRIM(s.district), TRIM(s.city) "
            . "ORDER BY room_count DESC, district ASC"
        );
        $districts = $districtStmt->fetchAll(PDO::FETCH_ASSOC);

        $cityStmt = $this->pdo->query(
            "SELECT TRIM(s.city) AS city, "
            . "COUNT(DISTINCT r.room_id) AS room_count, COUNT(DISTINCT s.studio_id) AS studio_count "
            . "FROM rooms r "
            . "JOIN studios s ON s.studio_id = r.studio_id "
            . "WHERE r.status = 'active' AND s.status = 'active' "
            . "AND s.city IS NOT NULL AND TRIM(s.city) <> '' "
            . "GROUP BY TRIM(s.city) "
            . "ORDER BY room_count DESC, city ASC"
        );
        $cities = $cityStmt->fetchAll(PDO::FETCH_ASSOC);

        return [
            'districts' => $districts,
            'cities'    => $cities,
        ];
    }

    /**
     * Fetch active candidate room rows joined with active studios, hydrated consistently.
     */
    public function fetchActiveRoomCandidates(string $rateUnit = 'hour', int $limit = 60): array
    {
        $stmt = $this->pdo->prepare(
            "SELECT r.room_id, r.studio_id, r.name, r.description, r.area, r.ceiling_height, "
            . "r.capacity, r.soundproof_level, r.status, r.created_at, "
            . "s.name AS studio_name, s.address AS studio_address, s.district AS studio_district, s.city AS studio_city "
            . "FROM rooms r "
            . "JOIN studios s ON s.studio_id = r.studio_id "
            . "WHERE r.status = 'active' AND s.status = 'active' "
            . "ORDER BY r.created_at DESC, r.room_id ASC "
            . "LIMIT :lim"
        );
        $stmt->bindValue(':lim', max(1, min(100, $limit)), PDO::PARAM_INT);
        $stmt->execute();
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);

        $hydrated = $this->roomRepo->hydrateRoomSummaries($rows, $rateUnit);
        $createdMap = [];
        foreach ($rows as $row) {
            $createdMap[(int) $row['room_id']] = (string) ($row['created_at'] ?? '');
        }
        foreach ($hydrated as &$item) {
            $item['created_at'] = $createdMap[$item['room_id']] ?? null;
        }
        unset($item);

        return $hydrated;
    }

    public function fetchRoomBookingPopularityCounts(): array
    {
        $stmt = $this->pdo->query(
            "SELECT room_id, COUNT(*) AS booking_count "
            . "FROM bookings "
            . "WHERE status IN ('confirmed', 'checked_in', 'completed') "
            . "GROUP BY room_id"
        );
        $map = [];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $map[(int) $row['room_id']] = (int) $row['booking_count'];
        }
        return $map;
    }

    public function fetchActiveEquipmentsByStudio(int $studioId): array
    {
        $stmt = $this->pdo->prepare(
            "SELECT e.equipment_id, e.name, COALESCE(ec.name, '') AS category, e.unit_price, e.pricing_unit, e.total_quantity, e.status "
            . "FROM equipments e "
            . "LEFT JOIN equipment_categories ec ON ec.category_id = e.category_id "
            . "WHERE e.studio_id = ? AND e.status IN ('available', 'active') "
            . "ORDER BY e.equipment_id ASC LIMIT 12"
        );
        $stmt->execute([$studioId]);
        return array_map(static fn(array $r): array => [
            'equipment_id'   => (int) $r['equipment_id'],
            'name'           => (string) $r['name'],
            'category'       => (string) ($r['category'] ?? ''),
            'unit_price'     => (int) round((float) $r['unit_price']),
            'pricing_unit'   => (string) $r['pricing_unit'],
            'total_quantity' => (int) $r['total_quantity'],
        ], $stmt->fetchAll(PDO::FETCH_ASSOC));
    }

    public function findActiveRoomExists(int $roomId): bool
    {
        $stmt = $this->pdo->prepare(
            "SELECT 1 FROM rooms r JOIN studios s ON s.studio_id = r.studio_id "
            . "WHERE r.room_id = ? AND r.status = 'active' AND s.status = 'active' LIMIT 1"
        );
        $stmt->execute([$roomId]);
        return (bool) $stmt->fetchColumn();
    }

    public function insertFavorite(int $customerId, int $roomId): void
    {
        $stmt = $this->pdo->prepare(
            'INSERT IGNORE INTO customer_favorites (customer_id, room_id) VALUES (?, ?)'
        );
        $stmt->execute([$customerId, $roomId]);
    }

    public function deleteFavorite(int $customerId, int $roomId): void
    {
        $stmt = $this->pdo->prepare(
            'DELETE FROM customer_favorites WHERE customer_id = ? AND room_id = ?'
        );
        $stmt->execute([$customerId, $roomId]);
    }

    public function fetchFavoriteRoomIds(int $customerId): array
    {
        $stmt = $this->pdo->prepare(
            "SELECT cf.room_id FROM customer_favorites cf "
            . "JOIN rooms r ON r.room_id = cf.room_id "
            . "JOIN studios s ON s.studio_id = r.studio_id "
            . "WHERE cf.customer_id = ? AND r.status = 'active' AND s.status = 'active' "
            . "ORDER BY cf.created_at DESC, cf.favorite_id DESC"
        );
        $stmt->execute([$customerId]);
        return array_map('intval', $stmt->fetchAll(PDO::FETCH_COLUMN));
    }

    public function fetchFavoritesWithDetails(int $customerId, string $rateUnit = 'hour'): array
    {
        $stmt = $this->pdo->prepare(
            "SELECT r.room_id, r.studio_id, r.name, r.description, r.area, r.ceiling_height, "
            . "r.capacity, r.soundproof_level, r.status, cf.created_at AS favorited_at, "
            . "s.name AS studio_name, s.address AS studio_address, s.district AS studio_district, s.city AS studio_city "
            . "FROM customer_favorites cf "
            . "JOIN rooms r ON r.room_id = cf.room_id "
            . "JOIN studios s ON s.studio_id = r.studio_id "
            . "WHERE cf.customer_id = ? AND r.status = 'active' AND s.status = 'active' "
            . "ORDER BY cf.created_at DESC, cf.favorite_id DESC"
        );
        $stmt->execute([$customerId]);
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
        $hydrated = $this->roomRepo->hydrateRoomSummaries($rows, $rateUnit);

        $favDateMap = [];
        foreach ($rows as $r) {
            $favDateMap[(int) $r['room_id']] = (string) $r['favorited_at'];
        }
        foreach ($hydrated as &$item) {
            $item['favorited_at'] = $favDateMap[$item['room_id']] ?? null;
        }
        unset($item);

        return $hydrated;
    }

    public function fetchPreviouslyBookedRooms(int $customerId, int $limit = 8, string $rateUnit = 'hour'): array
    {
        $stmt = $this->pdo->prepare(
            "SELECT r.room_id, r.studio_id, r.name, r.description, r.area, r.ceiling_height, "
            . "r.capacity, r.soundproof_level, r.status, "
            . "s.name AS studio_name, s.address AS studio_address, s.district AS studio_district, s.city AS studio_city, "
            . "COUNT(b.booking_id) AS bookings_count, "
            . "MAX(b.created_at) AS last_booked_at "
            . "FROM bookings b "
            . "JOIN rooms r ON r.room_id = b.room_id "
            . "JOIN studios s ON s.studio_id = r.studio_id "
            . "WHERE b.customer_id = ? AND r.status = 'active' AND s.status = 'active' "
            . "AND b.status IN ('completed', 'checked_in', 'confirmed', 'pending') "
            . "GROUP BY r.room_id, r.studio_id, r.name, r.description, r.area, r.ceiling_height, "
            . "r.capacity, r.soundproof_level, r.status, s.name, s.address, s.district, s.city "
            . "ORDER BY last_booked_at DESC, bookings_count DESC "
            . "LIMIT ?"
        );
        $stmt->bindValue(1, $customerId, PDO::PARAM_INT);
        $stmt->bindValue(2, max(1, min(20, $limit)), PDO::PARAM_INT);
        $stmt->execute();
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
        if ($rows === []) {
            return [];
        }

        $roomIds = array_map(static fn(array $r): int => (int) $r['room_id'], $rows);
        $placeholders = implode(',', array_fill(0, count($roomIds), '?'));
        $latestStmt = $this->pdo->prepare(
            "SELECT b.room_id, b.booking_id, b.booking_code, b.status, b.created_at "
            . "FROM bookings b "
            . "WHERE b.customer_id = ? AND b.room_id IN ({$placeholders}) "
            . "AND b.status IN ('completed', 'checked_in', 'confirmed', 'pending') "
            . "ORDER BY b.created_at DESC, b.booking_id DESC"
        );
        $latestStmt->execute([$customerId, ...$roomIds]);
        $latestMap = [];
        foreach ($latestStmt->fetchAll(PDO::FETCH_ASSOC) as $bRow) {
            $rid = (int) $bRow['room_id'];
            if (!isset($latestMap[$rid])) {
                $latestMap[$rid] = $bRow;
            }
        }

        $metaMap = [];
        foreach ($rows as $row) {
            $rid = (int) $row['room_id'];
            $latest = $latestMap[$rid] ?? null;
            $metaMap[$rid] = [
                'bookings_count'      => (int) $row['bookings_count'],
                'last_booked_at'      => (string) $row['last_booked_at'],
                'last_booking_id'     => $latest ? (int) $latest['booking_id'] : null,
                'last_booking_code'   => $latest ? (string) $latest['booking_code'] : null,
                'last_booking_status' => $latest ? (string) $latest['status'] : null,
            ];
        }

        $hydrated = $this->roomRepo->hydrateRoomSummaries($rows, $rateUnit);
        foreach ($hydrated as &$item) {
            $meta = $metaMap[$item['room_id']] ?? [];
            $item['booking_history'] = $meta;
        }
        unset($item);

        return $hydrated;
    }
}
