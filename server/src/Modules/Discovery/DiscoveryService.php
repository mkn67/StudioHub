<?php

declare(strict_types=1);

namespace App\Modules\Discovery;

use App\Exceptions\ApiException;

class DiscoveryService
{
    private DiscoveryRepository $repo;

    public function __construct(?DiscoveryRepository $repo = null)
    {
        $this->repo = $repo ?? new DiscoveryRepository();
    }

    public function getLocations(): array
    {
        $raw = $this->repo->fetchActiveLocations();
        $items = array_map(static function (array $row): array {
            $district = (string) $row['district'];
            $city = (string) ($row['city'] ?? '');
            return [
                'key'          => mb_strtolower($district . '|' . $city),
                'district'     => $district,
                'city'         => $city,
                'label'        => $city !== '' ? "{$district}, {$city}" : $district,
                'value'        => $district,
                'room_count'   => (int) $row['room_count'],
                'studio_count' => (int) $row['studio_count'],
            ];
        }, $raw['districts']);

        $cities = array_map(static fn(array $row): array => [
            'city'         => (string) $row['city'],
            'room_count'   => (int) $row['room_count'],
            'studio_count' => (int) $row['studio_count'],
        ], $raw['cities']);

        return [
            'items'  => $items,
            'cities' => $cities,
        ];
    }

    public function getPublicRecommendations(array $query): array
    {
        $limit = isset($query['limit']) && is_numeric($query['limit'])
            ? max(1, min(12, (int) $query['limit']))
            : 6;
        $rateUnit = !empty($query['rate_unit']) ? (string) $query['rate_unit'] : 'hour';
        $district = mb_strtolower(trim((string) ($query['district'] ?? '')));
        $category = mb_strtolower(trim((string) ($query['category'] ?? '')));
        $spaceTypeId = isset($query['space_type_id']) && is_numeric($query['space_type_id'])
            ? (int) $query['space_type_id']
            : null;
        $keyword = mb_strtolower(trim((string) ($query['keyword'] ?? '')));
        $maxPrice = isset($query['max_price']) && is_numeric($query['max_price']) ? (float) $query['max_price'] : null;
        $minArea = isset($query['min_area']) && is_numeric($query['min_area']) ? (float) $query['min_area'] : null;
        $minCapacity = isset($query['min_capacity']) && is_numeric($query['min_capacity']) ? (int) $query['min_capacity'] : null;

        $candidates = $this->repo->fetchActiveRoomCandidates($rateUnit, 80);
        $popularity = $this->repo->fetchRoomBookingPopularityCounts();

        $scored = [];
        foreach ($candidates as $item) {
            $score = 0.0;
            $reasons = [];

            $itemDistrict = mb_strtolower((string) ($item['studio']['district'] ?? ''));
            $itemCategory = mb_strtolower((string) ($item['primary_space_type']['category'] ?? ''));
            $itemTypeId = (int) ($item['primary_space_type']['space_type_id'] ?? 0);
            $itemPrice = $item['display_rate']['unit_price'] ?? null;
            $itemRating = (float) ($item['review_summary']['average_rating'] ?? 0);
            $itemBookings = (int) ($popularity[$item['room_id']] ?? 0);

            if ($district !== '' && $itemDistrict !== '' && str_contains($itemDistrict, $district)) {
                $score += 35;
                $reasons[] = "Nằm tại {$item['studio']['district']}";
            }
            if ($spaceTypeId !== null && $spaceTypeId > 0 && $itemTypeId === $spaceTypeId) {
                $score += 32;
                $reasons[] = "Đúng loại không gian {$item['primary_space_type']['name']}";
            } elseif ($category !== '' && $itemCategory === $category) {
                $score += 24;
                $reasons[] = 'Cùng nhóm nhu cầu sáng tạo';
            }
            if ($keyword !== '') {
                $haystack = mb_strtolower($item['name'] . ' ' . ($item['description'] ?? '') . ' ' . ($item['studio']['name'] ?? ''));
                if (str_contains($haystack, $keyword)) {
                    $score += 25;
                    $reasons[] = 'Liên quan từ khóa tìm kiếm';
                }
            }
            if ($minCapacity !== null && $minCapacity > 0) {
                $diff = abs((int) $item['capacity'] - $minCapacity);
                if ((int) $item['capacity'] >= $minCapacity) {
                    $score += 18;
                    $reasons[] = "Sức chứa {$item['capacity']} người";
                } elseif ($diff <= 5) {
                    $score += 8;
                    $reasons[] = "Sức chứa gần nhu cầu ({$item['capacity']} người)";
                }
            }
            if ($minArea !== null && $minArea > 0 && (float) $item['area'] >= $minArea * 0.75) {
                $score += 12;
                $reasons[] = "Diện tích {$item['area']} m²";
            }
            if ($maxPrice !== null && $maxPrice > 0 && $itemPrice !== null && $itemPrice <= $maxPrice * 1.25) {
                $score += 15;
                $reasons[] = 'Mức giá tiệm cận ngân sách';
            }

            if ($itemRating >= 4.0) {
                $score += $itemRating * 3;
                $reasons[] = "Đánh giá {$itemRating} sao";
            }
            if ($itemBookings > 0) {
                $score += min(15, $itemBookings * 3);
                if ($reasons === []) {
                    $reasons[] = 'Được nhiều khách tin chọn';
                }
            }
            if (!empty($item['thumbnail_url'])) {
                $score += 4;
            }
            if ($reasons === []) {
                $reasons[] = 'Gợi ý phổ biến trên StudioHub';
            }

            $item['recommendation_reasons'] = array_values(array_unique(array_slice($reasons, 0, 2)));
            $scored[] = ['score' => $score, 'item' => $item];
        }

        usort($scored, static function (array $a, array $b): int {
            $cmp = $b['score'] <=> $a['score'];
            if ($cmp !== 0) {
                return $cmp;
            }
            return ($a['item']['room_id'] ?? 0) <=> ($b['item']['room_id'] ?? 0);
        });

        $items = array_map(static fn(array $row): array => $row['item'], array_slice($scored, 0, $limit));

        return [
            'items' => $items,
            'relaxed_filters' => array_values(array_filter([
                $district !== '' ? 'district' : null,
                $maxPrice !== null ? 'max_price' : null,
                $minArea !== null ? 'min_area' : null,
                $minCapacity !== null ? 'min_capacity' : null,
                $keyword !== '' ? 'keyword' : null,
            ])),
        ];
    }

    public function compareRooms(string|array $rawIds): array
    {
        $tokens = is_array($rawIds) ? $rawIds : explode(',', $rawIds);
        $ids = [];
        foreach ($tokens as $tok) {
            $trim = trim((string) $tok);
            if ($trim === '') {
                continue;
            }
            if (!ctype_digit($trim) || (int) $trim <= 0) {
                throw new ApiException(400, 'invalid_compare_ids', 'Danh sách ID phòng so sánh không hợp lệ');
            }
            $id = (int) $trim;
            if (!in_array($id, $ids, true)) {
                $ids[] = $id;
            }
        }

        if ($ids === []) {
            throw new ApiException(400, 'invalid_compare_ids', 'Vui lòng chọn ít nhất 1 phòng để so sánh');
        }
        if (count($ids) > 4) {
            throw new ApiException(400, 'compare_limit_exceeded', 'Chỉ có thể so sánh tối đa 4 phòng cùng lúc');
        }

        $roomRepo = $this->repo->getRoomRepo();
        $items = [];
        $unavailableIds = [];

        foreach ($ids as $roomId) {
            $detail = $roomRepo->findActiveRoomById($roomId);
            if ($detail === null) {
                $unavailableIds[] = $roomId;
                continue;
            }
            $equipments = $this->repo->fetchActiveEquipmentsByStudio((int) $detail['studio_id']);
            $rates = $detail['rates'] ?? [];
            $hourRate = null;
            $lowestRate = null;
            foreach ($rates as $r) {
                if (($r['rate_unit'] ?? '') === 'hour' && ($hourRate === null || $r['unit_price'] < $hourRate['unit_price'])) {
                    $hourRate = $r;
                }
                if ($lowestRate === null || $r['unit_price'] < $lowestRate['unit_price']) {
                    $lowestRate = $r;
                }
            }
            $displayRate = $hourRate ?? $lowestRate;
            $primaryImg = null;
            foreach (($detail['images'] ?? []) as $img) {
                if (!empty($img['is_primary'])) {
                    $primaryImg = $img['image_url'];
                    break;
                }
            }
            if ($primaryImg === null && !empty($detail['images'][0]['image_url'])) {
                $primaryImg = $detail['images'][0]['image_url'];
            }

            $detail['thumbnail_url'] = $primaryImg;
            $detail['display_rate'] = $displayRate ? [
                'rate_unit'    => $displayRate['rate_unit'],
                'unit_price'   => (int) $displayRate['unit_price'],
                'unit_minutes' => (int) $displayRate['unit_minutes'],
            ] : null;
            $detail['equipments'] = $equipments;
            $detail['equipments_count'] = count($equipments);
            $items[] = $detail;
        }

        return [
            'items'           => $items,
            'count'           => count($items),
            'unavailable_ids' => $unavailableIds,
        ];
    }

    public function listFavorites(int $customerId): array
    {
        $items = $this->repo->fetchFavoritesWithDetails($customerId);
        return [
            'items'    => $items,
            'room_ids' => array_map(static fn(array $r): int => (int) $r['room_id'], $items),
            'total'    => count($items),
        ];
    }

    public function addFavorite(int $customerId, int $roomId): array
    {
        if ($roomId <= 0 || !$this->repo->findActiveRoomExists($roomId)) {
            throw new ApiException(404, 'room_not_found', 'Không tìm thấy phòng Studio đang hoạt động');
        }
        $this->repo->insertFavorite($customerId, $roomId);
        $roomIds = $this->repo->fetchFavoriteRoomIds($customerId);
        return [
            'room_id'   => $roomId,
            'favorited' => true,
            'room_ids'  => $roomIds,
            'total'     => count($roomIds),
        ];
    }

    public function removeFavorite(int $customerId, int $roomId): array
    {
        $this->repo->deleteFavorite($customerId, $roomId);
        $roomIds = $this->repo->fetchFavoriteRoomIds($customerId);
        return [
            'room_id'   => $roomId,
            'favorited' => false,
            'room_ids'  => $roomIds,
            'total'     => count($roomIds),
        ];
    }

    public function listPreviouslyBookedRooms(int $customerId, int $limit = 8): array
    {
        $items = $this->repo->fetchPreviouslyBookedRooms($customerId, $limit);
        return [
            'items' => $items,
            'total' => count($items),
        ];
    }

    public function getPersonalizedRecommendations(int $customerId, int $limit = 6): array
    {
        $favorites = $this->repo->fetchFavoritesWithDetails($customerId);
        $booked = $this->repo->fetchPreviouslyBookedRooms($customerId, 12);
        $candidates = $this->repo->fetchActiveRoomCandidates('hour', 80);
        $popularity = $this->repo->fetchRoomBookingPopularityCounts();

        $prefDistricts = [];
        $prefCategories = [];
        $prefTypeIds = [];
        $favIds = [];
        $bookedIds = [];

        foreach ($favorites as $f) {
            $favIds[(int) $f['room_id']] = true;
            $d = (string) ($f['studio']['district'] ?? '');
            $c = (string) ($f['primary_space_type']['category'] ?? '');
            $tid = (int) ($f['primary_space_type']['space_type_id'] ?? 0);
            if ($d !== '') {
                $prefDistricts[$d] = ($prefDistricts[$d] ?? 0) + 2;
            }
            if ($c !== '') {
                $prefCategories[$c] = ($prefCategories[$c] ?? 0) + 2;
            }
            if ($tid > 0) {
                $prefTypeIds[$tid] = ($prefTypeIds[$tid] ?? 0) + 2;
            }
        }
        foreach ($booked as $b) {
            $bookedIds[(int) $b['room_id']] = true;
            $d = (string) ($b['studio']['district'] ?? '');
            $c = (string) ($b['primary_space_type']['category'] ?? '');
            $tid = (int) ($b['primary_space_type']['space_type_id'] ?? 0);
            if ($d !== '') {
                $prefDistricts[$d] = ($prefDistricts[$d] ?? 0) + 3;
            }
            if ($c !== '') {
                $prefCategories[$c] = ($prefCategories[$c] ?? 0) + 3;
            }
            if ($tid > 0) {
                $prefTypeIds[$tid] = ($prefTypeIds[$tid] ?? 0) + 3;
            }
        }

        $scored = [];
        foreach ($candidates as $item) {
            $rid = (int) $item['room_id'];
            $score = 0.0;
            $reasons = [];

            $d = (string) ($item['studio']['district'] ?? '');
            $c = (string) ($item['primary_space_type']['category'] ?? '');
            $tid = (int) ($item['primary_space_type']['space_type_id'] ?? 0);

            if (isset($prefTypeIds[$tid])) {
                $score += 24 + $prefTypeIds[$tid] * 4;
                $reasons[] = "Hợp gu {$item['primary_space_type']['name']} bạn từng chọn";
            } elseif (isset($prefCategories[$c])) {
                $score += 18 + $prefCategories[$c] * 3;
                $reasons[] = 'Cùng nhóm không gian bạn quan tâm';
            }
            if (isset($prefDistricts[$d])) {
                $score += 16 + $prefDistricts[$d] * 3;
                $reasons[] = "Gần khu vực {$d} quen thuộc";
            }
            if (isset($favIds[$rid])) {
                $score += 6;
                $reasons[] = 'Đang nằm trong danh sách yêu thích';
            } elseif (!isset($bookedIds[$rid]) && ($prefCategories !== [] || $prefDistricts !== [])) {
                $score += 8; // Light novelty boost to help discover complementary rooms
            }

            $rating = (float) ($item['review_summary']['average_rating'] ?? 0);
            if ($rating >= 4.0) {
                $score += $rating * 2.5;
            }
            $score += min(12, ((int) ($popularity[$rid] ?? 0)) * 2);
            if ($reasons === []) {
                $reasons[] = $rating >= 4.0 ? "Được đánh giá {$rating} sao" : 'Phòng nổi bật trên StudioHub';
            }

            $item['recommendation_reasons'] = array_values(array_unique(array_slice($reasons, 0, 2)));
            $scored[] = ['score' => $score, 'item' => $item];
        }

        usort($scored, static function (array $a, array $b): int {
            $cmp = $b['score'] <=> $a['score'];
            return $cmp !== 0 ? $cmp : (($a['item']['room_id'] ?? 0) <=> ($b['item']['room_id'] ?? 0));
        });

        return [
            'items' => array_map(static fn(array $r): array => $r['item'], array_slice($scored, 0, max(1, min(12, $limit)))),
            'source_summary' => [
                'based_on_favorites' => count($favorites),
                'based_on_bookings'  => count($booked),
            ],
        ];
    }
}
