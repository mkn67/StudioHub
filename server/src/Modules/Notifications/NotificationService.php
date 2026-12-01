<?php

declare(strict_types=1);

namespace App\Modules\Notifications;

use App\Core\Db;
use App\Exceptions\ApiException;
use PDO;

class NotificationService
{
    private PDO $pdo;

    public function __construct(?PDO $pdo = null)
    {
        $this->pdo = $pdo ?? Db::getConnection();
    }

    /**
     * Insert an in-app notification cleanly inside an active connection without breaking caller mocks.
     */
    public static function notifySafe(
        PDO $pdo,
        int $userId,
        string $type,
        string $title,
        string $body,
        ?string $link = null
    ): void {
        if ($userId <= 0) {
            return;
        }
        try {
            $stmt = $pdo->prepare(
                'INSERT INTO notifications (user_id, type, title, body, link) VALUES (?, ?, ?, ?, ?)'
            );
            $stmt->execute([$userId, $type, $title, $body, $link]);
        } catch (\Throwable) {
            // Best-effort notification insert: never fail primary business transactions or mock PDO unit tests.
        }
    }

    public function listForUser(int $userId, int $limit = 20): array
    {
        $limit = min(50, max(1, $limit));
        $stmt = $this->pdo->prepare(
            'SELECT notification_id, type, title, body, link, is_read, created_at '
            . 'FROM notifications WHERE user_id = ? ORDER BY created_at DESC, notification_id DESC LIMIT ?'
        );
        $stmt->bindValue(1, $userId, PDO::PARAM_INT);
        $stmt->bindValue(2, $limit, PDO::PARAM_INT);
        $stmt->execute();
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);

        $unreadStmt = $this->pdo->prepare('SELECT COUNT(*) FROM notifications WHERE user_id = ? AND is_read = 0');
        $unreadStmt->execute([$userId]);
        $unreadCount = (int) $unreadStmt->fetchColumn();

        $items = array_map(static fn(array $row): array => [
            'notification_id' => (int) $row['notification_id'],
            'type'            => (string) $row['type'],
            'title'           => (string) $row['title'],
            'body'            => (string) $row['body'],
            'link'            => $row['link'] !== null ? (string) $row['link'] : null,
            'is_read'         => (bool) $row['is_read'],
            'created_at'      => (string) $row['created_at'],
        ], $rows);

        return [
            'items'        => $items,
            'unread_count' => $unreadCount,
        ];
    }

    public function markRead(int $notificationId, int $userId): array
    {
        $stmt = $this->pdo->prepare('SELECT notification_id, user_id FROM notifications WHERE notification_id = ?');
        $stmt->execute([$notificationId]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$row) {
            throw new ApiException(404, 'notification_not_found', 'Không tìm thấy thông báo');
        }
        if ((int) $row['user_id'] !== $userId) {
            throw new ApiException(403, 'forbidden', 'Bạn không có quyền cập nhật thông báo này');
        }

        $upd = $this->pdo->prepare('UPDATE notifications SET is_read = 1 WHERE notification_id = ? AND user_id = ?');
        $upd->execute([$notificationId, $userId]);

        return $this->listForUser($userId);
    }

    public function markAllRead(int $userId): array
    {
        $upd = $this->pdo->prepare('UPDATE notifications SET is_read = 1 WHERE user_id = ? AND is_read = 0');
        $upd->execute([$userId]);

        return $this->listForUser($userId);
    }
}
