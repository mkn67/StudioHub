<?php

declare(strict_types=1);

namespace Tests\Integration;

use App\Core\Db;
use App\Core\Request;
use App\Exceptions\ApiException;
use App\Modules\Admin\AdminController;
use App\Modules\Admin\AdminService;
use App\Modules\Admin\ReportingService;
use App\Modules\Auth\AuthMiddleware;
use App\Modules\Auth\AuthService;
use App\Modules\Auth\JwtService;
use App\Modules\Booking\BookingRepository;
use App\Modules\Booking\BookingService;
use App\Modules\Booking\PaymentService;
use App\Modules\Equipment\EquipmentService;
use App\Modules\Finance\HostFinanceService;
use App\Modules\Shared\OwnershipGuard;
use PDO;
use PHPUnit\Framework\TestCase;

final class Phase4DashboardAdminHostTest extends TestCase
{
    private PDO $pdo;
    private ReportingService $reporting;
    private AdminService $adminService;
    private AuthService $authService;
    private BookingService $bookingService;
    private PaymentService $paymentService;
    private HostFinanceService $financeService;

    protected function setUp(): void
    {
        parent::setUp();
        if (($_ENV['DB_NAME'] ?? getenv('DB_NAME')) !== 'studio_backend_test') {
            $this->markTestSkipped('Run against the isolated studio_backend_test database.');
        }

        $this->pdo = Db::getConnection();
        $this->financeService = new HostFinanceService(null, $this->pdo);
        $this->financeService->reconcileHistoricalLedger(2, $this->pdo, false);
        $this->reporting = new ReportingService($this->pdo, null, null, $this->financeService);
        $this->adminService = new AdminService(null, new BookingRepository($this->pdo), $this->pdo);
        $this->authService = new AuthService(null, new JwtService(), null, $this->pdo);
        $this->bookingService = new BookingService(null, new BookingRepository($this->pdo), $this->pdo, $this->financeService);
        $this->paymentService = new PaymentService(new BookingRepository($this->pdo), $this->bookingService, $this->pdo, $this->financeService);
    }

    private function userRow(int $userId): array
    {
        $stmt = $this->pdo->prepare(
            'SELECT u.user_id, u.full_name, u.full_name AS name, u.email, u.phone, u.status, r.role_name AS role '
            . 'FROM users u JOIN roles r USING(role_id) WHERE u.user_id = ?'
        );
        $stmt->execute([$userId]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        self::assertIsArray($row);
        $row['user_id'] = (int) $row['user_id'];
        return $row;
    }

    public function testEquipmentMutationsRestrictedToOwningHost(): void
    {
        $host1Studio = OwnershipGuard::assertOwnsStudio(2, 1);
        self::assertSame(1, (int) $host1Studio['studio_id']);

        // Cross-host mutation blocked
        try {
            OwnershipGuard::assertOwnsStudio(3, 1);
            self::fail('Expected cross-host studio ownership denial');
        } catch (ApiException $e) {
            self::assertSame(403, $e->getStatusCode());
        }

        // Admin equipment mutation endpoint strictly returns 403
        $adminCtrl = new AdminController($this->adminService, null, $this->pdo);
        $req = new Request('PATCH', '/api/admin/equipments/1', [], ['name' => 'Tampered'], []);
        try {
            $adminCtrl->updateEquipment($req, ['id' => '1']);
            self::fail('Expected Admin equipment mutation to be rejected');
        } catch (ApiException $e) {
            self::assertSame(403, $e->getStatusCode());
            self::assertSame('equipment_management_host_only', $e->getErrorCode());
        }

        // Host can create, update, and delete unused equipment in own studio; customer can list
        $eqService = new EquipmentService();
        $created = $eqService->createEquipment([
            'studio_id' => 1,
            'category_id' => 1,
            'name' => 'Phase4 Test Softbox',
            'unit_price' => 45000,
            'pricing_unit' => 'session',
            'total_quantity' => 3,
        ]);
        $eqId = (int) $created['equipment_id'];
        self::assertGreaterThan(0, $eqId);

        $eqService->updateEquipment($eqId, ['unit_price' => 55000]);
        $publicList = $eqService->getEquipments(['studio_id' => 1]);
        $found = array_values(array_filter($publicList, static fn(array $item): bool => (int) $item['equipment_id'] === $eqId));
        self::assertCount(1, $found);
        self::assertSame(55000.0, (float) $found[0]['unit_price']);

        $eqService->deleteEquipment($eqId, 2);
    }

    public function testOverviewVsReportsSeparationConsistencyAndHostIsolation(): void
    {
        $hostOverview = $this->reporting->getHostOverview(2);
        self::assertArrayHasKey('today_bookings_count', $hostOverview);
        self::assertArrayHasKey('awaiting_confirmation_count', $hostOverview);
        self::assertArrayHasKey('awaiting_checkin_count', $hostOverview);
        self::assertArrayHasKey('pending_settlement', $hostOverview);
        self::assertArrayHasKey('available_balance', $hostOverview);
        self::assertArrayHasKey('current_period', $hostOverview);

        $adminOverview = $this->reporting->getAdminOverview();
        self::assertArrayHasKey('active_customers', $adminOverview);
        self::assertArrayHasKey('active_hosts', $adminOverview);
        self::assertArrayHasKey('published_studios', $adminOverview);
        self::assertArrayHasKey('pending_actions', $adminOverview);
        self::assertArrayHasKey('recent_activity', $adminOverview);

        // Full lifetime financial report for Host 2 must match HostFinanceSummary ledger totals cleanly
        $fullReport = $this->reporting->getFinancialReport(2, ['from' => '2026-01-01', 'to' => '2026-12-31']);
        $futureReport = $this->reporting->getFinancialReport(2, ['from' => '1999-01-01', 'to' => '1999-02-01']);

        // Empty reporting period returns zeros and null percentages (never fabricated %)
        self::assertSame(0, $futureReport['bookings']['total']);
        self::assertSame(0, $futureReport['financials']['successful_payments']);
        self::assertNull($futureReport['comparison']['bookings_change_pct']);
        self::assertNull($futureReport['comparison']['realized_change_pct']);
        self::assertNull($futureReport['bookings']['cancellation_rate']);

        // Refunds are never double-counted: net_customer_payments === successful_payments - successful_refunds
        self::assertSame(
            $fullReport['financials']['successful_payments'] - $fullReport['financials']['successful_refunds'],
            $fullReport['financials']['net_customer_payments']
        );

        // Host 1 cannot filter Host 2's studio
        try {
            $host2StudioStmt = $this->pdo->query('SELECT studio_id FROM studios WHERE host_id = 3 LIMIT 1');
            $host2StudioId = (int) $host2StudioStmt->fetchColumn();
            if ($host2StudioId > 0) {
                $this->reporting->getFinancialReport(2, ['from' => '2026-01-01', 'to' => '2026-12-31', 'studio_id' => $host2StudioId]);
                self::fail('Expected cross-host studio_id filter to fail');
            }
        } catch (ApiException $e) {
            self::assertSame(403, $e->getStatusCode());
        }

        // Admin can filter by Host 2 specifically and get matching financial report
        $adminScoped = $this->reporting->getFinancialReport(null, ['from' => '2026-01-01', 'to' => '2026-12-31', 'host_id' => 2]);
        self::assertSame(
            $fullReport['financials']['host_realized_revenue'],
            $adminScoped['financials']['host_realized_revenue']
        );
        self::assertSame(
            $fullReport['financials']['successful_refunds'],
            $adminScoped['financials']['successful_refunds']
        );
        // Zero voucher keys anywhere in report payload
        $json = json_encode($fullReport, JSON_THROW_ON_ERROR);
        self::assertStringNotContainsString('voucher', strtolower($json));
    }

    public function testAdminSafeAccountDeactivationAndGuards(): void
    {
        $admin = $this->userRow(1);

        // 1. Self-deactivation blocked
        try {
            $this->adminService->deactivateUser(1, $admin, 'Self test');
            self::fail('Expected self-deletion rejection');
        } catch (ApiException $e) {
            self::assertSame(400, $e->getStatusCode());
            self::assertSame('cannot_delete_self', $e->getErrorCode());
        }

        // 2. Last active admin protection (acting via a synthetic second admin caller to test target=1)
        try {
            $this->adminService->deactivateUser(1, ['user_id' => 999999, 'role' => 'admin'], 'Last admin');
            self::fail('Expected last active admin protection');
        } catch (ApiException $e) {
            self::assertSame(409, $e->getStatusCode());
            self::assertSame('cannot_delete_last_admin', $e->getErrorCode());
        }

        // 3. Create throwaway customer with completed historical booking -> can be safely deactivated while keeping booking intact
        $email = 'p4.idle.customer.' . bin2hex(random_bytes(3)) . '@studio.local';
        $reg = $this->authService->register([
            'full_name' => 'Phase4 Idle Customer',
            'email' => $email,
            'password' => 'SecretPass123!',
            'phone' => '0901234567',
        ]);
        $custId = (int) $reg['user']['user_id'];
        $custToken = $reg['token'];

        // Verify token works initially via AuthMiddleware
        $mw = new AuthMiddleware();
        $probeReq = new Request('GET', '/api/test/me', [], null, ['authorization' => 'Bearer ' . $custToken]);
        $mwRes = $mw->handle($probeReq, static fn(Request $r): int => (int) $r->user()['user_id']);
        self::assertSame($custId, $mwRes);

        // Create a completed historical booking for this customer to prove preservation
        $bookingRepo = new BookingRepository($this->pdo);
        $day = (new \DateTimeImmutable('2029-05-01'))->modify('+' . random_int(1, 200) . ' days');
        $start = $day->setTime(9, 0)->format('Y-m-d H:i:s');
        $end = $day->setTime(11, 0)->format('Y-m-d H:i:s');
        while ($bookingRepo->hasRoomOverlap(1, $start, $day->setTime(11, 30)->format('Y-m-d H:i:s'), 0, $this->pdo)) {
            $day = $day->modify('+1 day');
            $start = $day->setTime(9, 0)->format('Y-m-d H:i:s');
            $end = $day->setTime(11, 0)->format('Y-m-d H:i:s');
        }
        $custActor = $this->userRow($custId);
        $bk = $this->bookingService->create([
            'room_id' => 1,
            'rate_id' => 1,
            'start_time' => $start,
            'end_time' => $end,
            'party_size' => 1,
        ], $custActor, 'p4-deact-' . bin2hex(random_bytes(6)));
        $bookingId = (int) $bk['booking_id'];

        // Active pending booking blocks deactivation
        try {
            $this->adminService->deactivateUser($custId, $admin, 'Should block');
            self::fail('Expected active booking obligation rejection');
        } catch (ApiException $e) {
            self::assertSame(409, $e->getStatusCode());
            self::assertSame('account_has_active_obligations', $e->getErrorCode());
        }

        // Complete the booking lifecycle via cancel (or expire) so obligation is resolved and history exists
        $this->pdo->prepare("UPDATE bookings SET status = 'completed', completed_at = NOW() WHERE booking_id = ?")->execute([$bookingId]);

        // Now deactivation succeeds
        $deactivated = $this->adminService->deactivateUser($custId, $admin, 'Tài khoản ngừng sử dụng');
        self::assertSame('soft_deactivated', $deactivated['mode']);
        self::assertFalse($deactivated['already_deactivated']);
        self::assertSame('deactivated', $deactivated['user']['status']);

        // Historical booking MUST still exist
        $checkBk = $this->pdo->prepare('SELECT status FROM bookings WHERE booking_id = ?');
        $checkBk->execute([$bookingId]);
        self::assertSame('completed', $checkBk->fetchColumn());

        // Existing token is immediately rejected
        try {
            $mw->handle(new Request('GET', '/api/test/me', [], null, ['authorization' => 'Bearer ' . $custToken]), static fn() => true);
            self::fail('Expected deactivated token rejection');
        } catch (ApiException $e) {
            self::assertSame(403, $e->getStatusCode());
            self::assertSame('account_deactivated', $e->getErrorCode());
        }

        // Subsequent login is rejected
        try {
            $this->authService->login(['email' => $email, 'password' => 'SecretPass123!']);
            self::fail('Expected deactivated login rejection');
        } catch (ApiException $e) {
            self::assertSame(403, $e->getStatusCode());
            self::assertSame('account_deactivated', $e->getErrorCode());
        }

        // Repeated DELETE is idempotent
        $repeat = $this->adminService->deactivateUser($custId, $admin, 'Repeat');
        self::assertTrue($repeat['already_deactivated']);
        self::assertTrue($repeat['records_preserved']);
    }
}
