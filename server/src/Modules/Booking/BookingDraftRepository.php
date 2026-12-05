<?php

declare(strict_types=1);

namespace App\Modules\Booking;

use App\Core\Db;
use PDO;

final class BookingDraftRepository
{
    private PDO $pdo;

    public function __construct(?PDO $pdo = null)
    {
        $this->pdo = $pdo ?? Db::getConnection();
    }

    public function findById(string $draftId, ?PDO $pdo = null): ?array
    {
        $db = $pdo ?? $this->pdo;
        $stmt = $db->prepare('SELECT * FROM booking_drafts WHERE draft_id = ? LIMIT 1');
        $stmt->execute([$draftId]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        return $row ?: null;
    }

    public function findAndLockById(string $draftId, PDO $pdo): ?array
    {
        $stmt = $pdo->prepare('SELECT * FROM booking_drafts WHERE draft_id = ? FOR UPDATE');
        $stmt->execute([$draftId]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        return $row ?: null;
    }

    public function findActiveByFingerprint(int $customerId, string $fingerprint, PDO $pdo): ?array
    {
        $stmt = $pdo->prepare(
            "SELECT * FROM booking_drafts WHERE customer_id = ? AND request_fingerprint = ? "
            . "AND status = 'active' AND expires_at > NOW() ORDER BY created_at DESC LIMIT 1"
        );
        $stmt->execute([$customerId, $fingerprint]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        return $row ?: null;
    }

    public function insert(array $data, PDO $pdo): void
    {
        $stmt = $pdo->prepare(
            'INSERT INTO booking_drafts ('
            . 'draft_id, customer_id, room_id, rate_id, start_time, end_time, party_size, '
            . 'equipments_json, benefit_type, host_loyalty_policy_id, quote_snapshot, '
            . 'status, request_fingerprint, expires_at'
            . ') VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)'
        );
        $stmt->execute([
            $data['draft_id'],
            $data['customer_id'],
            $data['room_id'],
            $data['rate_id'],
            $data['start_time'],
            $data['end_time'],
            $data['party_size'],
            $data['equipments_json'],
            $data['benefit_type'],
            $data['host_loyalty_policy_id'],
            $data['quote_snapshot'],
            $data['status'] ?? 'active',
            $data['request_fingerprint'],
            $data['expires_at'],
        ]);
    }

    public function markExpired(string $draftId, PDO $pdo): void
    {
        $stmt = $pdo->prepare("UPDATE booking_drafts SET status = 'expired', updated_at = NOW() WHERE draft_id = ? AND status = 'active'");
        $stmt->execute([$draftId]);
    }

    public function markConverted(string $draftId, int $bookingId, PDO $pdo): bool
    {
        $stmt = $pdo->prepare(
            "UPDATE booking_drafts SET status = 'converted', converted_booking_id = ?, updated_at = NOW() "
            . "WHERE draft_id = ? AND status = 'active'"
        );
        $stmt->execute([$bookingId, $draftId]);
        return $stmt->rowCount() === 1;
    }
}
