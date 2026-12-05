<?php

declare(strict_types=1);

namespace Tests\Integration;

use App\Core\Db;
use App\Exceptions\ApiException;
use App\Modules\Booking\AvailabilityService;
use App\Modules\Booking\BookingRepository;
use App\Modules\Booking\BookingService;
use App\Modules\Booking\PaymentService;
use App\Modules\Finance\HostFinanceService;
use App\Modules\Promotions\HostLoyaltyService;
use App\Modules\Promotions\LoyaltyService;
use PDO;
use PHPUnit\Framework\TestCase;

final class Phase2LoyaltyHostFinanceTest extends TestCase
{
    private PDO $pdo;
    private AvailabilityService $availabilityService;
    private BookingService $bookingService;
    private PaymentService $paymentService;
    private HostFinanceService $financeService;
    private LoyaltyService $loyaltyService;
    private HostLoyaltyService $hostLoyaltyService;
    private BookingRepository $bookingRepo;
    private int $dayCursor = 0;

    protected function setUp(): void
    {
        parent::setUp();
        if (($_ENV['DB_NAME'] ?? getenv('DB_NAME')) !== 'studio_backend_test') {
            $this->markTestSkipped('Run against the isolated studio_backend_test database.');
        }

        $this->pdo = Db::getConnection();
        $this->financeService = new HostFinanceService(null, $this->pdo);
        $this->financeService->reconcileHistoricalLedger(2, $this->pdo, false);
        $this->financeService->reconcileHistoricalLedger(3, $this->pdo, false);

        $this->bookingRepo = new BookingRepository($this->pdo);
        $this->availabilityService = new AvailabilityService($this->pdo);
        $this->loyaltyService = new LoyaltyService(null, $this->pdo);
        $this->hostLoyaltyService = new HostLoyaltyService(null, $this->pdo);
        $this->bookingService = new BookingService(
            $this->availabilityService,
            $this->bookingRepo,
            $this->pdo,
            $this->financeService
        );
        $this->paymentService = new PaymentService(
            $this->bookingRepo,
            $this->bookingService,
            $this->pdo,
            $this->financeService
        );
    }

    private function user(int $id): array
    {
        $stmt = $this->pdo->prepare('SELECT u.user_id, u.full_name AS name, u.email, u.phone, r.role_name AS role FROM users u JOIN roles r USING(role_id) WHERE u.user_id = ?');
        $stmt->execute([$id]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        self::assertIsArray($row);
        $row['user_id'] = (int) $row['user_id'];
        return $row;
    }

    private function createFreshCustomer(string $prefix): array
    {
        $email = "{$prefix}." . bin2hex(random_bytes(4)) . '@studio.local';
        $roleId = (int) $this->pdo->query("SELECT role_id FROM roles WHERE role_name = 'customer'")->fetchColumn();
        $ins = $this->pdo->prepare("INSERT INTO users (role_id, full_name, email, phone, password_hash, status) VALUES (?, ?, ?, '0911222333', 'hash', 'active')");
        $ins->execute([$roleId, "Test {$prefix}", $email]);
        $uid = (int) $this->pdo->lastInsertId();
        return $this->user($uid);
    }

    private function nextFreeWindow(int $roomId = 1, int $startHour = 9, int $durationHours = 2): array
    {
        $this->dayCursor++;
        $baseDay = (new \DateTimeImmutable('2029-01-01'))->modify('+' . ($this->dayCursor * 2 + random_int(1, 300)) . ' days');
        while (true) {
            $start = $baseDay->setTime($startHour, 0)->format('Y-m-d H:i:s');
            $end = $baseDay->setTime($startHour + $durationHours, 0)->format('Y-m-d H:i:s');
            $busyEnd = $baseDay->setTime($startHour + $durationHours, 30)->format('Y-m-d H:i:s');
            if (!$this->bookingRepo->hasRoomOverlap($roomId, $start, $busyEnd, 0, $this->pdo)) {
                return [$start, $end];
            }
            $baseDay = $baseDay->modify('+1 day');
        }
    }

    public function test01MembershipTierSubsidyDepositCapAndPartialRefundAdjustment(): void
    {
        $customer = $this->createFreshCustomer('memb');
        $hostBefore = $this->financeService->getHostSummary(2);

        // Booking 1: 4h * 350,000 = 1,400,000 VND -> upgrades customer to SILVER (>= 1,000,000 -> 3% tier discount)
        [$s1, $e1] = $this->nextFreeWindow(1, 9, 4);
        $bk1 = $this->bookingService->create(['room_id' => 1, 'rate_id' => 1, 'start_time' => $s1, 'end_time' => $e1], $customer);
        $id1 = (int) $bk1['booking_id'];
        $this->paymentService->processSandboxPayment($id1, ['payment_type' => 'full'], $customer);
        $this->bookingService->updateStatus($id1, 'confirmed', $this->user(2));
        $this->bookingService->updateStatus($id1, 'checked_in', $this->user(2));
        $this->bookingService->updateStatus($id1, 'completed', $this->user(2));

        $sum1 = $this->loyaltyService->getCustomerSummary((int) $customer['user_id']);
        $this->assertSame('SILVER', $sum1['tier_code']);
        $this->assertSame(1400000, $sum1['lifetime_eligible_spending']);
        $this->assertSame(140, $sum1['points_balance']);

        $hostAfterBk1 = $this->financeService->getHostSummary(2);
        $this->assertSame($hostBefore['available_balance'] + 1400000, $hostAfterBk1['available_balance']);

        // Booking 2 with SILVER membership benefit: 3h * 350,000 = 1,050,000 -> 2% = 21,000 discount -> 1,029,000 payable (platform-funded!)
        [$s2, $e2] = $this->nextFreeWindow(1, 9, 3);
        $bk2 = $this->bookingService->create([
            'room_id'      => 1,
            'rate_id'      => 1,
            'start_time'   => $s2,
            'end_time'     => $e2,
            'benefit_type' => 'membership',
        ], $customer);
        $id2 = (int) $bk2['booking_id'];
        $this->assertSame(1050000, (int) $bk2['original_amount']);
        $this->assertSame(21000, (int) $bk2['discount_amount']);
        $this->assertSame(1029000, (int) $bk2['total_amount']);
        $this->assertSame('platform', $bk2['discount_funding_source']);

        // Mismatched client expected amount rejected; actual deposit 30% of 1,029,000 = 308,700 succeeds
        try {
            $this->paymentService->processSandboxPayment($id2, ['payment_type' => 'deposit', 'expected_amount' => 315000], $customer);
            $this->fail('Deposit must match discounted 308,700 VND');
        } catch (ApiException $e) {
            $this->assertSame('payment_amount_mismatch', $e->getErrorCode());
        }

        $dep = $this->paymentService->processSandboxPayment($id2, ['payment_type' => 'deposit'], $customer);
        $this->assertSame(308700, (int) $dep['amount']);
        $this->bookingService->updateStatus($id2, 'confirmed', $this->user(2));
        $this->bookingService->updateStatus($id2, 'checked_in', $this->user(2));
        $this->paymentService->processSandboxPayment($id2, ['payment_type' => 'remaining'], $customer);
        $this->bookingService->updateStatus($id2, 'completed', $this->user(2));

        // Host receives 1,029,000 paid + 21,000 platform subsidy = +1,050,000 available after bk2!
        $hostAfterBk2 = $this->financeService->getHostSummary(2);
        $this->assertSame($hostAfterBk1['available_balance'] + 1050000, $hostAfterBk2['available_balance']);
        $this->assertTrue($hostAfterBk2['reconciled']);

        // Refund cannot exceed actual cash paid (1,029,000)
        try {
            $this->bookingService->manualRefund($id2, ['amount' => 1029001, 'reason' => 'over_cash'], $this->user(2), 'ov-' . bin2hex(random_bytes(6)));
            $this->fail('Refund cannot exceed actual paid cash 1,029,000');
        } catch (ApiException $e) {
            $this->assertSame('refund_amount_exceeded', $e->getErrorCode());
        }

        // Full refund on bk2 reverses platform subsidy (-21,000) & downgrades loyalty spending/points back to bk1 (1,400,000 / 140 pts)
        $this->bookingService->manualRefund($id2, ['amount' => 1029000, 'reason' => 'full_refund_bk2'], $this->user(2), 'fr-' . bin2hex(random_bytes(6)));
        $hostAfterRefund = $this->financeService->getHostSummary(2);
        $this->assertSame($hostAfterBk1['available_balance'], $hostAfterRefund['available_balance']);
        $this->assertTrue($hostAfterRefund['reconciled']);

        $loyAfter = $this->loyaltyService->getCustomerSummary((int) $customer['user_id']);
        $this->assertSame(1400000, $loyAfter['lifetime_eligible_spending']);
        $this->assertSame(140, $loyAfter['points_balance']);
    }

    public function test02HostReturningCustomerPolicyIsolationSingleBenefitAndClawback(): void
    {
        $customer = $this->createFreshCustomer('hostloy');

        // Host 1 (user 2) creates returning-customer policy (min 1 completed booking, min 100k spending, 5% off)
        $polHost1 = $this->hostLoyaltyService->createPolicyForHost(2, [
            'name'                   => 'Khách quen Artemis 5%',
            'min_completed_bookings' => 1,
            'min_host_spending'      => 100000,
            'discount_type'          => 'percentage',
            'discount_value'         => 5,
            'max_discount_amount'    => 100000,
        ]);

        // Cross-host modification blocked
        try {
            $this->hostLoyaltyService->updatePolicyForHost(3, (int) $polHost1['policy_id'], ['status' => 'inactive']);
            $this->fail('Host 2 modifying Host 1 policy must fail with 403');
        } catch (ApiException $e) {
            $this->assertSame(403, $e->getStatusCode());
        }

        // Complete 1st booking (4h * 350,000 = 1,400,000 -> upgrades customer to SILVER + qualifies for Host 1 policy!)
        [$s1, $e1] = $this->nextFreeWindow(1, 9, 4);
        $bk1 = $this->bookingService->create(['room_id' => 1, 'rate_id' => 1, 'start_time' => $s1, 'end_time' => $e1], $customer);
        $id1 = (int) $bk1['booking_id'];
        $this->paymentService->processSandboxPayment($id1, ['payment_type' => 'full'], $customer);
        $this->bookingService->updateStatus($id1, 'confirmed', $this->user(2));
        $this->bookingService->updateStatus($id1, 'checked_in', $this->user(2));
        $this->bookingService->updateStatus($id1, 'completed', $this->user(2));

        // Eligible benefits in AvailabilityService::evaluate should show BOTH membership & host_loyalty with allow_stacking=false
        [$sQuote, $eQuote] = $this->nextFreeWindow(1, 9, 2);
        $quote = $this->availabilityService->evaluate([
            'room_id' => 1, 'rate_id' => 1, 'start_time' => $sQuote, 'end_time' => $eQuote,
        ], false, $this->pdo, (int) $customer['user_id']);
        $this->assertFalse($quote['eligible_benefits']['allow_stacking']);
        $this->assertNotNull($quote['eligible_benefits']['membership']);
        $this->assertNotNull($quote['eligible_benefits']['host_loyalty']);

        // Stacking membership + host_loyalty together rejected with 400 discount_stacking_not_allowed
        try {
            $this->bookingService->create([
                'room_id'                => 1,
                'rate_id'                => 1,
                'start_time'             => $sQuote,
                'end_time'               => $eQuote,
                'apply_membership'       => true,
                'host_loyalty_policy_id' => (int) $polHost1['policy_id'],
            ], $customer);
            $this->fail('Stacking membership and host_loyalty must be rejected');
        } catch (ApiException $e) {
            $this->assertSame('discount_stacking_not_allowed', $e->getErrorCode());
        }

        // Choosing host_loyalty only succeeds (5% of 700,000 = 35,000 -> 665,000 total, host-funded)
        $bkHostLoyalty = $this->bookingService->create([
            'room_id'                => 1,
            'rate_id'                => 1,
            'start_time'             => $sQuote,
            'end_time'               => $eQuote,
            'benefit_type'           => 'host_loyalty',
            'host_loyalty_policy_id' => (int) $polHost1['policy_id'],
        ], $customer);
        $this->assertSame(35000, (int) $bkHostLoyalty['discount_amount']);
        $this->assertSame(665000, (int) $bkHostLoyalty['total_amount']);
        $this->assertSame('host', $bkHostLoyalty['discount_funding_source']);

        // Host 2 remains completely isolated (0 completed bookings for customer with Host 2)
        $zenithRoom = $this->pdo->query("SELECT r.room_id, r.studio_id FROM rooms r JOIN studios s USING(studio_id) WHERE s.host_id = 3 LIMIT 1")->fetch(PDO::FETCH_ASSOC);
        self::assertIsArray($zenithRoom);
        $host2Eval = $this->hostLoyaltyService->evaluateEligibility(
            (int) $customer['user_id'],
            3,
            (int) $zenithRoom['studio_id'],
            (int) $zenithRoom['room_id'],
            700000,
            null,
            false,
            $this->pdo
        );
        $this->assertFalse($host2Eval['eligible']);

        // Full refund of bk1 downgrades tier back to MEMBER and points back to 0
        $this->bookingService->manualRefund($id1, ['amount' => 1400000, 'reason' => 'full_clawback'], $this->user(2), 'cb-' . bin2hex(random_bytes(6)));
        $sumDowngraded = $this->loyaltyService->getCustomerSummary((int) $customer['user_id']);
        $this->assertSame('MEMBER', $sumDowngraded['tier_code']);
        $this->assertSame(0, $sumDowngraded['lifetime_eligible_spending']);
        $this->assertSame(0, $sumDowngraded['points_balance']);
        $this->assertTrue($this->financeService->getHostSummary(2)['reconciled']);
    }
}
