<?php

declare(strict_types=1);

namespace App\Modules\Discovery;

use App\Core\ApiResponse;
use App\Core\Request;

class DiscoveryController
{
    private DiscoveryService $service;

    public function __construct(?DiscoveryService $service = null)
    {
        $this->service = $service ?? new DiscoveryService();
    }

    public function locations(Request $request): void
    {
        ApiResponse::ok($this->service->getLocations(), 'Lấy danh sách khu vực thành công');
    }

    public function publicRecommendations(Request $request): void
    {
        ApiResponse::ok(
            $this->service->getPublicRecommendations($request->query()),
            'Lấy gợi ý phòng phù hợp thành công'
        );
    }

    public function compare(Request $request): void
    {
        $ids = $request->query('ids') ?? '';
        ApiResponse::ok(
            $this->service->compareRooms($ids),
            'Lấy dữ liệu so sánh phòng thành công'
        );
    }

    public function listFavorites(Request $request): void
    {
        $user = $request->user();
        ApiResponse::ok(
            $this->service->listFavorites((int) $user['user_id']),
            'Lấy danh sách phòng yêu thích thành công'
        );
    }

    public function addFavorite(Request $request, array $vars): void
    {
        $user = $request->user();
        $roomId = (int) ($vars['room_id'] ?? 0);
        ApiResponse::ok(
            $this->service->addFavorite((int) $user['user_id'], $roomId),
            'Đã lưu phòng vào danh sách yêu thích'
        );
    }

    public function removeFavorite(Request $request, array $vars): void
    {
        $user = $request->user();
        $roomId = (int) ($vars['room_id'] ?? 0);
        ApiResponse::ok(
            $this->service->removeFavorite((int) $user['user_id'], $roomId),
            'Đã xóa phòng khỏi danh sách yêu thích'
        );
    }

    public function previouslyBookedRooms(Request $request): void
    {
        $user = $request->user();
        $limit = isset($request->query()['limit']) && is_numeric($request->query()['limit'])
            ? (int) $request->query()['limit']
            : 8;
        ApiResponse::ok(
            $this->service->listPreviouslyBookedRooms((int) $user['user_id'], $limit),
            'Lấy danh sách phòng đã từng đặt thành công'
        );
    }

    public function personalizedRecommendations(Request $request): void
    {
        $user = $request->user();
        $limit = isset($request->query()['limit']) && is_numeric($request->query()['limit'])
            ? (int) $request->query()['limit']
            : 6;
        ApiResponse::ok(
            $this->service->getPersonalizedRecommendations((int) $user['user_id'], $limit),
            'Lấy gợi ý cá nhân hóa thành công'
        );
    }
}
