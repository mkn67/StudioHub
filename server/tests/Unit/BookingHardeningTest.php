<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Exceptions\ApiException;
use App\Modules\Booking\AvailabilityService;
use App\Modules\Booking\BookingRepository;
use App\Modules\Booking\BookingService;
use App\Modules\Booking\PaymentService;
use App\Modules\Finance\HostFinanceService;
use App\Modules\Promotions\LoyaltyService;
use PDO;
use PDOStatement;
use PHPUnit\Framework\TestCase;
use ReflectionMethod;

final class BookingHardeningTest extends TestCase
{
    public function testAssertSandboxEnabledRespectsExplicitFlag(): void
    {
        $bookingRepo = $this->createMock(BookingRepository::class);
        $bookingService = $this->createMock(BookingService::class);
        $paymentService = new PaymentService(
            $bookingRepo,
            $bookingService,
            new HardeningFakePdo(),
            $this->createMock(HostFinanceService::class)
        );

        $method = new ReflectionMethod(PaymentService::class, 'assertSandboxEnabled');
        $method->setAccessible(true);

        $this->withEnv([
            'APP_ENV'                 => 'production',
            'PAYMENT_SANDBOX_ENABLED' => 'true',
        ], function () use ($method, $paymentService): void {
            $method->invoke($paymentService);
            $this->assertTrue(true);
        });

        $this->withEnv([
            'APP_ENV'                 => 'dev',
            'PAYMENT_SANDBOX_ENABLED' => null,
        ], function () use ($method, $paymentService): void {
            $method->invoke($paymentService);
            $this->assertTrue(true);
        });

        $this->withEnv([
            'APP_ENV'                 => 'dev',
            'PAYMENT_SANDBOX_ENABLED' => 'false',
        ], function () use ($method, $paymentService): void {
            try {
                $method->invoke($paymentService);
                $this->fail('Expected PAYMENT_SANDBOX_ENABLED=false to block sandbox payments');
            } catch (ApiException $e) {
                $this->assertSame(503, $e->getStatusCode());
                $this->assertSame('payment_gateway_unavailable', $e->getErrorCode());
            }
        });

        $this->withEnv([
            'APP_ENV'                 => 'production',
            'PAYMENT_SANDBOX_ENABLED' => null,
        ], function () use ($method, $paymentService): void {
            try {
                $method->invoke($paymentService);
                $this->fail('Expected APP_ENV=production without PAYMENT_SANDBOX_ENABLED to block sandbox payments');
            } catch (ApiException $e) {
                $this->assertSame(503, $e->getStatusCode());
                $this->assertSame('payment_gateway_unavailable', $e->getErrorCode());
            }
        });
    }

    public function testVerifyWebhookSignatureRequiresSecretInProduction(): void
    {
        $paymentService = new PaymentService(
            $this->createMock(BookingRepository::class),
            $this->createMock(BookingService::class),
            new HardeningFakePdo(),
            $this->createMock(HostFinanceService::class)
        );
        $method = new ReflectionMethod(PaymentService::class, 'verifyOptionalWebhookSignature');
        $method->setAccessible(true);
        $payload = ['event_id' => 'evt-1', 'outcome' => 'success'];

        $this->withEnv([
            'APP_ENV'                => 'production',
            'PAYMENT_WEBHOOK_SECRET' => null,
        ], function () use ($method, $paymentService, $payload): void {
            try {
                $method->invoke($paymentService, $payload, null);
                $this->fail('Production callback without secret must fail closed');
            } catch (ApiException $e) {
                $this->assertSame(503, $e->getStatusCode());
                $this->assertSame('webhook_not_configured', $e->getErrorCode());
            }
        });

        $this->withEnv([
            'APP_ENV'                => 'production',
            'PAYMENT_WEBHOOK_SECRET' => 'staging-secret',
        ], function () use ($method, $paymentService, $payload): void {
            $sig = hash_hmac('sha256', (string) json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), 'staging-secret');
            $method->invoke($paymentService, $payload, $sig);
            $this->assertTrue(true);

            try {
                $method->invoke($paymentService, $payload, 'bad-sig');
                $this->fail('Invalid signature must return 401');
            } catch (ApiException $e) {
                $this->assertSame(401, $e->getStatusCode());
                $this->assertSame('invalid_signature', $e->getErrorCode());
            }
        });

        $this->withEnv([
            'APP_ENV'                => 'dev',
            'PAYMENT_WEBHOOK_SECRET' => null,
        ], function () use ($method, $paymentService, $payload): void {
            $method->invoke($paymentService, $payload, null);
            $this->assertTrue(true);
        });
    }

    public function testCreateEnforcesPendingHoldCapAndThrows429(): void
    {
        $pdo = new HardeningFakePdo(function (string $sql, bool $inTx, array $params): PDOStatement {
            $stmt = $this->createMock(PDOStatement::class);
            $stmt->method('execute')->willReturn(true);
            if (str_contains($sql, 'SELECT COUNT(*) FROM bookings')) {
                $stmt->method('fetchColumn')->willReturn(3);
            }
            return $stmt;
        });

        $service = new BookingService(
            $this->createMock(AvailabilityService::class),
            $this->createMock(BookingRepository::class),
            $pdo,
            $this->createMock(HostFinanceService::class)
        );

        $this->withEnv(['MAX_ACTIVE_PENDING_BOOKINGS' => '3'], function () use ($service, $pdo): void {
            try {
                $service->create([
                    'room_id'    => 1,
                    'rate_id'    => 1,
                    'start_time' => '2028-05-01 10:00:00',
                    'end_time'   => '2028-05-01 12:00:00',
                    'party_size' => 2,
                ], [
                    'user_id' => 4,
                    'role'    => 'customer',
                    'name'    => 'Test User',
                    'email'   => 'test@example.com',
                    'phone'   => '0900000001',
                ]);
                $this->fail('Expected 429 too_many_pending_bookings');
            } catch (ApiException $e) {
                $this->assertSame(429, $e->getStatusCode());
                $this->assertSame('too_many_pending_bookings', $e->getErrorCode());
            }
            $this->assertTrue($pdo->rolledBack);
        });
    }

    public function testCreateRollsBackBeforeMarkingExpiredDraft(): void
    {
        $txLog = [];
        $expiredDraftId = str_repeat('a', 32);
        $pdo = new HardeningFakePdo(function (string $sql, bool $inTx, array $params) use (&$txLog, $expiredDraftId): PDOStatement {
            $txLog[] = ['sql' => $sql, 'in_tx' => $inTx];
            $stmt = $this->createMock(PDOStatement::class);
            $stmt->method('execute')->willReturn(true);
            if (str_contains($sql, 'SELECT COUNT(*) FROM bookings')) {
                $stmt->method('fetchColumn')->willReturn(0);
            } elseif (str_contains($sql, 'FROM booking_drafts') && str_contains($sql, 'FOR UPDATE')) {
                $stmt->method('fetch')->willReturn([
                    'draft_id'    => $expiredDraftId,
                    'customer_id' => 4,
                    'status'      => 'active',
                    'expires_at'  => '2020-01-01 00:00:00',
                ]);
            }
            return $stmt;
        });

        $service = new BookingService(
            $this->createMock(AvailabilityService::class),
            $this->createMock(BookingRepository::class),
            $pdo,
            $this->createMock(HostFinanceService::class)
        );

        try {
            $service->create([
                'draft_id'   => $expiredDraftId,
                'room_id'    => 1,
                'rate_id'    => 1,
                'start_time' => '2028-05-01 10:00:00',
                'end_time'   => '2028-05-01 12:00:00',
                'party_size' => 2,
            ], [
                'user_id' => 4,
                'role'    => 'customer',
                'name'    => 'Test User',
                'email'   => 'test@example.com',
                'phone'   => '0900000001',
            ]);
            $this->fail('Expected 410 draft_expired');
        } catch (ApiException $e) {
            $this->assertSame(410, $e->getStatusCode());
            $this->assertSame('draft_expired', $e->getErrorCode());
        }

        $expiredUpdates = array_values(array_filter(
            $txLog,
            static fn(array $entry): bool => str_contains($entry['sql'], 'UPDATE booking_drafts') && str_contains($entry['sql'], "status = 'expired'")
        ));
        $this->assertCount(1, $expiredUpdates);
        $this->assertFalse($expiredUpdates[0]['in_tx']);
        $this->assertTrue($pdo->rolledBack);
    }

    public function testCancelByCustomerRespectsRefundTiersAndBlocksWithoutLowerTier(): void
    {
        $startTime = date('Y-m-d H:i:s', time() + 15 * 3600);
        $tieredPolicy = json_encode([
            'cancel_hours' => 24,
            'refund_tiers' => [
                ['hours' => 48, 'percent' => 100],
                ['hours' => 12, 'percent' => 50],
            ],
        ]);

        $insertedRefunds = [];
        $pdo = new HardeningFakePdo(function (string $sql, bool $inTx, array $params) use (&$insertedRefunds, $startTime, $tieredPolicy): PDOStatement {
            $stmt = $this->createMock(PDOStatement::class);
            $stmt->method('execute')->willReturnCallback(static function (array $execParams = []) use ($sql, &$insertedRefunds): bool {
                if (str_contains($sql, 'INSERT INTO booking_refunds')) {
                    $insertedRefunds[] = $execParams;
                }
                return true;
            });
            if (str_contains($sql, 'FROM bookings b LEFT JOIN rooms')) {
                $stmt->method('fetch')->willReturn([
                    'booking_id'              => 55,
                    'customer_id'             => 4,
                    'start_time'              => $startTime,
                    'policy_snapshot'         => $tieredPolicy,
                    'note'                    => null,
                    'discount_amount'         => 0,
                    'discount_funding_source' => null,
                    'studio_id'               => 1,
                    'host_id'                 => 2,
                ]);
            } elseif (str_contains($sql, 'FROM booking_refunds')) {
                $stmt->method('fetchAll')->willReturn([]);
            } elseif (str_contains($sql, 'FROM point_transactions')) {
                $stmt->method('fetchAll')->willReturn([]);
            }
            return $stmt;
        });

        $repo = $this->createMock(BookingRepository::class);
        $repo->method('findBookingByIdForUpdate')->willReturn([
            'booking_id'      => 55,
            'booking_code'    => 'BK-TIER',
            'customer_id'     => 4,
            'host_id'         => 2,
            'studio_id'       => 1,
            'room_name'       => 'Room A',
            'status'          => 'confirmed',
            'start_time'      => $startTime,
            'total_amount'    => 500000,
            'discount_amount' => 0,
            'policy_snapshot' => $tieredPolicy,
        ]);
        $repo->method('getSuccessfulPayments')->willReturn([
            ['payment_id' => 91, 'payment_type' => 'deposit', 'amount' => 200000, 'transaction_code' => 'TX-91'],
        ]);
        $repo->method('getAllPayments')->willReturn([
            ['payment_id' => 91, 'payment_type' => 'deposit', 'amount' => 200000, 'status' => 'success'],
        ]);
        $repo->method('getRefundsForBooking')->willReturn([
            ['refund_id' => 501, 'amount' => 100000, 'status' => 'success'],
        ]);
        $repo->method('findBookingById')->willReturn([
            'booking_id'      => 55,
            'booking_code'    => 'BK-TIER',
            'customer_id'     => 4,
            'host_id'         => 2,
            'studio_id'       => 1,
            'room_name'       => 'Room A',
            'status'          => 'cancelled',
            'payment_status'  => 'partially_refunded',
            'start_time'      => $startTime,
            'original_amount' => 500000,
            'total_amount'    => 500000,
            'deposit_amount'  => 200000,
            'discount_amount' => 0,
            'expires_at'      => null,
            'policy_snapshot' => $tieredPolicy,
        ]);
        $repo->method('getBookingDetails')->willReturn([]);

        $finance = $this->createMock(HostFinanceService::class);
        $finance->expects($this->once())->method('recordRefund');
        $finance->expects($this->once())->method('settleForfeitedCancellation');

        $loyalty = $this->createMock(LoyaltyService::class);
        $loyalty->expects($this->once())->method('adjustForRefund');

        $service = new BookingService(null, $repo, $pdo, $finance, $loyalty);
        $result = $service->cancelByCustomer(55, ['user_id' => 4, 'role' => 'customer']);

        $this->assertSame('cancelled', $result['status']);
        $this->assertCount(1, $insertedRefunds);
        $this->assertSame(100000, $insertedRefunds[0][2]);
        $this->assertTrue($pdo->committed);

        // Now verify booking without refund_tiers below cancel_hours is still blocked at 15h < 24h
        $noTierRepo = $this->createMock(BookingRepository::class);
        $noTierRepo->method('findBookingByIdForUpdate')->willReturn([
            'booking_id'      => 56,
            'customer_id'     => 4,
            'status'          => 'confirmed',
            'start_time'      => $startTime,
            'total_amount'    => 500000,
            'policy_snapshot' => json_encode(['cancel_hours' => 24]),
        ]);
        $noTierRepo->method('getSuccessfulPayments')->willReturn([
            ['payment_id' => 92, 'payment_type' => 'deposit', 'amount' => 200000, 'transaction_code' => 'TX-92'],
        ]);

        $blockedService = new BookingService(null, $noTierRepo, new HardeningFakePdo(), $this->createMock(HostFinanceService::class));
        try {
            $blockedService->cancelByCustomer(56, ['user_id' => 4, 'role' => 'customer']);
            $this->fail('Expected cancellation_deadline_passed when no lower tier exists');
        } catch (ApiException $e) {
            $this->assertSame(409, $e->getStatusCode());
            $this->assertSame('cancellation_deadline_passed', $e->getErrorCode());
        }
    }

    public function testRemainingPaymentAllowedForCompletedOvertimeAndSettlesFinance(): void
    {
        $pdo = new HardeningFakePdo();
        $overtimeBooking = [
            'booking_id'     => 77,
            'booking_code'   => 'BK-OT',
            'room_id'        => 1,
            'customer_id'    => 4,
            'host_id'        => 2,
            'studio_id'      => 1,
            'status'         => 'completed',
            'total_amount'   => 350000,
            'deposit_amount' => 100000,
            'expires_at'     => '2028-05-01 12:00:00',
            'start_time'     => '2028-05-01 10:00:00',
        ];
        $repo = $this->createMock(BookingRepository::class);
        $repo->method('findBookingById')->willReturn($overtimeBooking);
        $repo->method('findBookingByIdForUpdate')->willReturn($overtimeBooking);
        $repo->method('getAllPayments')->willReturn([
            ['payment_id' => 10, 'payment_type' => 'deposit', 'amount' => 100000, 'status' => 'success'],
            ['payment_id' => 11, 'payment_type' => 'remaining', 'amount' => 200000, 'status' => 'success'],
        ]);
        $repo->method('insertPayment')->willReturn(12);

        $bookingService = $this->createMock(BookingService::class);
        $bookingService->method('syncBookingPaymentStatus')->willReturn('paid');

        $finance = $this->createMock(HostFinanceService::class);
        $finance->expects($this->once())
            ->method('recordBookingPayment')
            ->with(2, 1, 77, 12, 50000, 'remaining', 4, $pdo);
        $finance->expects($this->once())
            ->method('settleAdditionalCompletedPayment')
            ->with(2, 1, 77, 12, 4, $pdo);

        $paymentService = new PaymentService($repo, $bookingService, $pdo, $finance);

        $this->withEnv(['APP_ENV' => 'test', 'PAYMENT_SANDBOX_ENABLED' => null], function () use ($paymentService): void {
            $res = $paymentService->processSandboxPayment(
                77,
                ['payment_type' => 'remaining', 'simulate_outcome' => 'success'],
                ['user_id' => 4, 'role' => 'customer']
            );
            $this->assertSame(50000, $res['amount']);
            $this->assertSame('paid', $res['payment_status']);
        });

        // When no overtime/remaining due exists on completed booking, must reject as duplicate
        $settledBooking = [
            'booking_id'     => 78,
            'booking_code'   => 'BK-DONE',
            'room_id'        => 1,
            'customer_id'    => 4,
            'host_id'        => 2,
            'studio_id'      => 1,
            'status'         => 'completed',
            'total_amount'   => 300000,
            'deposit_amount' => 100000,
            'expires_at'     => '2028-05-01 12:00:00',
            'start_time'     => '2028-05-01 10:00:00',
        ];
        $settledRepo = $this->createMock(BookingRepository::class);
        $settledRepo->method('findBookingById')->willReturn($settledBooking);
        $settledRepo->method('findBookingByIdForUpdate')->willReturn($settledBooking);
        $settledRepo->method('getAllPayments')->willReturn([
            ['payment_id' => 13, 'payment_type' => 'full', 'amount' => 300000, 'status' => 'success'],
        ]);

        $dupService = new PaymentService($settledRepo, $bookingService, new HardeningFakePdo(), $this->createMock(HostFinanceService::class));
        $this->withEnv(['APP_ENV' => 'test', 'PAYMENT_SANDBOX_ENABLED' => null], function () use ($dupService): void {
            try {
                $dupService->processSandboxPayment(78, ['payment_type' => 'remaining'], ['user_id' => 4, 'role' => 'customer']);
                $this->fail('Expected payment_duplicate when remaining balance is 0');
            } catch (ApiException $e) {
                $this->assertSame(409, $e->getStatusCode());
                $this->assertSame('payment_duplicate', $e->getErrorCode());
            }
        });
    }

    /**
     * @param array<string, string|null> $vars
     */
    private function withEnv(array $vars, callable $fn): void
    {
        $prevEnv = [];
        $prevGet = [];
        foreach ($vars as $key => $val) {
            $prevEnv[$key] = array_key_exists($key, $_ENV) ? $_ENV[$key] : null;
            $prevGet[$key] = getenv($key);
            if ($val === null) {
                unset($_ENV[$key]);
                putenv($key);
            } else {
                $_ENV[$key] = $val;
                putenv("{$key}={$val}");
            }
        }
        try {
            $fn();
        } finally {
            foreach ($vars as $key => $_) {
                if ($prevEnv[$key] === null) {
                    unset($_ENV[$key]);
                } else {
                    $_ENV[$key] = $prevEnv[$key];
                }
                if ($prevGet[$key] === false) {
                    putenv($key);
                } else {
                    putenv("{$key}={$prevGet[$key]}");
                }
            }
        }
    }
}

final class HardeningFakePdo extends PDO
{
    public bool $active = false;
    public bool $committed = false;
    public bool $rolledBack = false;
    /** @var null|callable(string, bool, array): PDOStatement */
    private $prepareCallback;

    /**
     * @param null|callable(string, bool, array): PDOStatement $prepareCallback
     */
    public function __construct(?callable $prepareCallback = null)
    {
        $this->prepareCallback = $prepareCallback;
    }

    public function inTransaction(): bool
    {
        return $this->active;
    }

    public function beginTransaction(): bool
    {
        $this->active = true;
        return true;
    }

    public function commit(): bool
    {
        $this->active = false;
        $this->committed = true;
        return true;
    }

    public function rollBack(): bool
    {
        $this->active = false;
        $this->rolledBack = true;
        return true;
    }

    public function exec(string $statement): int|false
    {
        return 0;
    }

    public function lastInsertId(?string $name = null): string|false
    {
        return '501';
    }

    public function query(string $query, ?int $fetchMode = null, mixed ...$fetchModeArgs): PDOStatement|false
    {
        return $this->prepare($query);
    }

    public function prepare(string $query, array $options = []): PDOStatement|false
    {
        if ($this->prepareCallback !== null) {
            return ($this->prepareCallback)($query, $this->active, $options);
        }
        return new class extends PDOStatement {
            public function execute(?array $params = null): bool
            {
                return true;
            }
        };
    }
}
