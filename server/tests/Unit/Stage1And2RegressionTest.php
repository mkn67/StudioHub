<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Exceptions\ApiException;
use App\Modules\Auth\AuthService;
use App\Modules\Auth\JwtService;
use App\Modules\Auth\TokenRevocationRepository;
use App\Modules\Auth\UserRepository;
use App\Modules\Booking\BookingRepository;
use App\Modules\Booking\BookingService;
use App\Modules\Refunds\RefundExceptionService;
use App\Modules\Rooms\RoomRepository;
use PDO;
use PDOStatement;
use PHPUnit\Framework\TestCase;
use ReflectionMethod;

final class Stage1And2RegressionTest extends TestCase
{
    public function testGetRoomBusySlotsMatchesAvailabilityStatuses(): void
    {
        $capturedSql = [];
        $stmt = $this->createMock(PDOStatement::class);
        $stmt->method('execute')->willReturn(true);
        $stmt->method('fetchAll')->willReturn([]);

        $pdo = $this->createMock(PDO::class);
        $pdo->method('prepare')->willReturnCallback(static function (string $sql) use (&$capturedSql, $stmt): PDOStatement {
            $capturedSql[] = $sql;
            return $stmt;
        });

        $repo = new RoomRepository($pdo);
        $slots = $repo->getRoomBusySlots(10, '2026-12-01 08:00:00', '2026-12-01 20:00:00');

        $this->assertSame([], $slots);
        $this->assertNotEmpty($capturedSql);
        $this->assertStringNotContainsString('awaiting_payment', $capturedSql[0]);
        $this->assertStringContainsString("status IN ('confirmed', 'checked_in')", $capturedSql[0]);
        $this->assertStringContainsString("status = 'pending' AND expires_at > NOW()", $capturedSql[0]);
    }

    public function testUpdateRoomRejectsUnknownSpaceTypeIdsBeforeTransaction(): void
    {
        $stmt = $this->createMock(PDOStatement::class);
        $stmt->method('execute')->willReturn(true);
        $stmt->method('fetchAll')->willReturn([]);

        $pdo = $this->createMock(PDO::class);
        $pdo->expects($this->never())->method('beginTransaction');
        $pdo->method('prepare')->willReturn($stmt);

        $repo = new RoomRepository($pdo);

        $this->expectException(ApiException::class);
        $this->expectExceptionMessage('Một hoặc nhiều loại hình không gian không tồn tại');
        $repo->updateRoom(5, ['description' => 'Updated'], [999]);
    }

    public function testUpdateRoomKeepsApprovedOnMinorDescriptionEditAndAudits(): void
    {
        $executedSql = [];
        $selectStmt = $this->createMock(PDOStatement::class);
        $selectStmt->method('execute')->willReturn(true);
        $selectStmt->method('fetch')->willReturn([
            'studio_id' => 1,
            'review_status' => 'approved',
            'name' => 'Alpha Room',
            'rules' => 'No smoking',
            'room_type_id' => 2,
        ]);

        $writeStmt = $this->createMock(PDOStatement::class);
        $writeStmt->method('execute')->willReturn(true);

        $pdo = $this->createMock(PDO::class);
        $pdo->method('beginTransaction')->willReturn(true);
        $pdo->method('commit')->willReturn(true);
        $pdo->method('inTransaction')->willReturn(false);
        $pdo->method('prepare')->willReturnCallback(static function (string $sql) use (&$executedSql, $selectStmt, $writeStmt): PDOStatement {
            $executedSql[] = $sql;
            if (str_contains($sql, 'SELECT studio_id, review_status')) {
                return $selectStmt;
            }
            return $writeStmt;
        });

        $repo = new RoomRepository($pdo);
        $ok = $repo->updateRoom(5, ['description' => 'Updated minor text'], null, null, 42);

        $this->assertTrue($ok);
        $updateSql = array_values(array_filter($executedSql, static fn(string $sql): bool => str_starts_with($sql, 'UPDATE rooms')));
        $auditSql = array_values(array_filter($executedSql, static fn(string $sql): bool => str_contains($sql, 'INSERT INTO audit_logs')));
        $this->assertCount(1, $updateSql);
        $this->assertStringNotContainsString("review_status = 'pending_review'", $updateSql[0]);
        $this->assertCount(1, $auditSql);
    }

    public function testUpdateRoomResetsPendingReviewWhenNameChanges(): void
    {
        $executedSql = [];
        $selectStmt = $this->createMock(PDOStatement::class);
        $selectStmt->method('execute')->willReturn(true);
        $selectStmt->method('fetch')->willReturn([
            'studio_id' => 1,
            'review_status' => 'approved',
            'name' => 'Alpha Room',
            'rules' => 'No smoking',
            'room_type_id' => 2,
        ]);

        $writeStmt = $this->createMock(PDOStatement::class);
        $writeStmt->method('execute')->willReturn(true);

        $pdo = $this->createMock(PDO::class);
        $pdo->method('beginTransaction')->willReturn(true);
        $pdo->method('commit')->willReturn(true);
        $pdo->method('inTransaction')->willReturn(false);
        $pdo->method('prepare')->willReturnCallback(static function (string $sql) use (&$executedSql, $selectStmt, $writeStmt): PDOStatement {
            $executedSql[] = $sql;
            return str_contains($sql, 'SELECT studio_id, review_status') ? $selectStmt : $writeStmt;
        });

        $repo = new RoomRepository($pdo);
        $ok = $repo->updateRoom(5, ['name' => 'Beta Room'], null, null, 42);

        $this->assertTrue($ok);
        $updateSql = array_values(array_filter($executedSql, static fn(string $sql): bool => str_starts_with($sql, 'UPDATE rooms')));
        $this->assertCount(1, $updateSql);
        $this->assertStringContainsString("review_status = 'pending_review'", $updateSql[0]);
    }

    public function testSandboxRefundRecordsPendingInDevWhenMarkerPresent(): void
    {
        $prevEnv = $_ENV['APP_ENV'] ?? null;
        $_ENV['APP_ENV'] = 'dev';

        try {
            $insertedParams = [];
            $bookingStmt = $this->createMock(PDOStatement::class);
            $bookingStmt->method('execute')->willReturn(true);
            $bookingStmt->method('fetch')->willReturn([
                'start_time' => date('Y-m-d H:i:s', time() + 86400 * 5),
                'policy_snapshot' => null,
                'note' => 'Please cancel [SIMULATE_REFUND_PENDING]',
            ]);

            $existingStmt = $this->createMock(PDOStatement::class);
            $existingStmt->method('execute')->willReturn(true);
            $existingStmt->method('fetchColumn')->willReturn(false);

            $insertStmt = $this->createMock(PDOStatement::class);
            $insertStmt->method('execute')->willReturnCallback(static function (array $params) use (&$insertedParams): bool {
                $insertedParams[] = $params;
                return true;
            });

            $pdo = $this->createMock(PDO::class);
            $pdo->method('prepare')->willReturnCallback(static function (string $sql) use ($bookingStmt, $existingStmt, $insertStmt): PDOStatement {
                if (str_contains($sql, 'FROM bookings')) {
                    return $bookingStmt;
                }
                if (str_contains($sql, 'FROM booking_refunds')) {
                    return $existingStmt;
                }
                return $insertStmt;
            });

            $repo = $this->createMock(BookingRepository::class);
            $repo->method('getSuccessfulPayments')->willReturn([
                ['payment_id' => 91, 'amount' => 300000],
            ]);
            $repo->expects($this->once())
                ->method('updatePaymentStatus')
                ->with(12, 'refund_pending', $pdo);

            $service = new BookingService(null, $repo, $pdo);
            $method = new ReflectionMethod(BookingService::class, 'recordSandboxRefunds');
            $method->setAccessible(true);
            $total = $method->invoke($service, 12, 'customer_cancelled', $pdo);

            $this->assertSame(300000, $total);
            $this->assertCount(1, $insertedParams);
            $this->assertSame('pending', $insertedParams[0][3]);
        } finally {
            if ($prevEnv === null) {
                unset($_ENV['APP_ENV']);
            } else {
                $_ENV['APP_ENV'] = $prevEnv;
            }
        }
    }

    public function testRefundExceptionConfirmSyncsBookingPaymentStatus(): void
    {
        $executedSql = [];
        $selectRowStmt = $this->createMock(PDOStatement::class);
        $selectRowStmt->method('execute')->willReturn(true);
        $selectRowStmt->method('fetch')->willReturn(['status' => 'pending', 'booking_id' => 45]);

        $countZeroStmt = $this->createMock(PDOStatement::class);
        $countZeroStmt->method('execute')->willReturn(true);
        $countZeroStmt->method('fetchColumn')->willReturn(0);

        $sumStmt = $this->createMock(PDOStatement::class);
        $sumStmt->method('execute')->willReturn(true);
        $sumStmt->method('fetchColumn')->willReturn(300000);

        $showStmt = $this->createMock(PDOStatement::class);
        $showStmt->method('execute')->willReturn(true);
        $showStmt->method('fetch')->willReturn(['case_id' => 1, 'refund_kind' => 'booking', 'status' => 'success']);
        $showStmt->method('fetchAll')->willReturn([]);

        $writeStmt = $this->createMock(PDOStatement::class);
        $writeStmt->method('execute')->willReturn(true);

        $pdo = $this->createMock(PDO::class);
        $pdo->method('beginTransaction')->willReturn(true);
        $pdo->method('commit')->willReturn(true);
        $pdo->method('inTransaction')->willReturn(false);
        $pdo->method('prepare')->willReturnCallback(static function (string $sql) use (&$executedSql, $selectRowStmt, $countZeroStmt, $sumStmt, $showStmt, $writeStmt): PDOStatement {
            $executedSql[] = $sql;
            if (str_contains($sql, 'FOR UPDATE')) return $selectRowStmt;
            if (str_contains($sql, "status IN ('pending', 'failed')")) return $countZeroStmt;
            if (str_contains($sql, 'COALESCE(SUM(amount), 0)')) return $sumStmt;
            if (str_contains($sql, 'refund_kind') && str_starts_with($sql, 'SELECT')) return $showStmt;
            return $writeStmt;
        });

        $service = new RefundExceptionService($pdo);
        $res = $service->act(1, 9, ['action' => 'confirm_succeeded', 'evidence_reference' => 'TX-REF-99']);

        $this->assertSame('success', $res['status']);
        $syncUpdates = array_values(array_filter($executedSql, static fn(string $sql): bool => str_contains($sql, 'UPDATE bookings SET payment_status')));
        $this->assertCount(1, $syncUpdates);
    }

    public function testForgotPasswordReturnsSandboxCodeInDevEnvironment(): void
    {
        $prevEnv = $_ENV['APP_ENV'] ?? null;
        $_ENV['APP_ENV'] = 'dev';
        try {
            $userRepo = $this->createMock(UserRepository::class);
            $userRepo->method('findByEmail')->willReturn([
                'user_id' => 8,
                'email' => 'sandbox@studio.local',
                'status' => 'active',
                'password_hash' => 'x',
                'role' => 'customer',
            ]);
            $stmt = $this->createMock(PDOStatement::class);
            $stmt->method('execute')->willReturn(true);
            $pdo = $this->createMock(PDO::class);
            $pdo->method('prepare')->willReturn($stmt);

            $service = new AuthService(
                $userRepo,
                $this->createMock(JwtService::class),
                new TokenRevocationRepository($pdo),
                $pdo
            );
            $res = $service->forgotPassword(['email' => 'sandbox@studio.local']);

            $this->assertSame('sandbox', $res['delivery']);
            $this->assertMatchesRegularExpression('/^\d{6}$/', $res['development_code']);
        } finally {
            if ($prevEnv === null) unset($_ENV['APP_ENV']); else $_ENV['APP_ENV'] = $prevEnv;
        }
    }

    public function testUpdateStatusRejectsOutOfBoundsOvertimeMinutes(): void
    {
        $service = new BookingService(null, $this->createMock(BookingRepository::class), $this->createMock(PDO::class));
        $this->expectException(ApiException::class);
        $this->expectExceptionMessage('Số phút quá giờ phải nằm trong khoảng 0 đến 480 phút');
        $service->updateStatus(10, 'completed', ['user_id' => 2, 'role' => 'host'], 600);
    }
}
