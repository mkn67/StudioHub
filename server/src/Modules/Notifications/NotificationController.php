<?php

declare(strict_types=1);

namespace App\Modules\Notifications;

use App\Core\ApiResponse;
use App\Core\Request;

class NotificationController
{
    private NotificationService $service;

    public function __construct(?NotificationService $service = null)
    {
        $this->service = $service ?? new NotificationService();
    }

    public function index(Request $request): void
    {
        $user = $request->user();
        $limit = (int) ($request->query()['limit'] ?? 20);
        $result = $this->service->listForUser((int) $user['user_id'], $limit);
        ApiResponse::ok($result, 'Lấy danh sách thông báo thành công');
    }

    public function markRead(Request $request, array $vars = []): void
    {
        $user = $request->user();
        $id = (int) ($vars['id'] ?? 0);
        $result = $this->service->markRead($id, (int) $user['user_id']);
        ApiResponse::ok($result, 'Đã đánh dấu đã đọc');
    }

    public function markAllRead(Request $request): void
    {
        $user = $request->user();
        $result = $this->service->markAllRead((int) $user['user_id']);
        ApiResponse::ok($result, 'Đã đánh dấu tất cả thông báo là đã đọc');
    }
}
