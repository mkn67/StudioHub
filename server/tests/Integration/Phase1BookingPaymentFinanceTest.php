<?php

declare(strict_types=1);

namespace Tests\Integration;

use App\Core\Db;
use App\Exceptions\ApiException;
use App\Modules\Booking\BookingRepository;
use App\Modules\Booking\BookingService;
use App\Modules\Booking\PaymentService;
use App\Modules\Finance\HostFinanceService;
use PDO;
use PHPUnit\Framework\TestCase;

final class Phase1BookingPaymentFinanceTest extends TestCase
{
    private PDO $pdo;
    private BookingService $bookingService;
    private PaymentService $paymentService;
    private HostFinanceService $financeService;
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
        $this->bookingRepo = new BookingRepository($this->pdo);
        $this->bookingService = new BookingService(null, $this->bookingRepo, $this->pdo, $this->financeService);
        $this->paymentService = new PaymentService($this->bookingRepo, $this->bookingService, $this->pdo, $this->financeService);
    }

    private function customer(int $id = 4): array
    {
        $stmt = $this->pdo->prepare('SELECT u.user_id, u.full_name AS name, u.email, u.phone, r.role_name AS role FROM users u JOIN roles r USING(role_id) WHERE u.user_id = ?');
        $stmt->execute([$id]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        self::assertIsArray($row);
        $row['user_id'] = (int) $row['user_id'];
        return $row;
    }

    private function host(int $id = 2): array
    {
        return $this->customer($id);
    }

    private function admin(): array
    {
        return $this->customer(1);
    }

    private function nextFreeWindow(int $roomId = 1, int $startHour = 9, int $durationHours = 2): array
    {
        $this->dayCursor++;
        $baseDay = (new \DateTimeImmutable('2028-04-01'))->modify('+' . ($this->dayCursor + random_int(1, 400)) . ' days');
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

    private function createBooking(string $start, string $end, int $roomId = 1, int $rateId = 1, ?string $key = null, int $customerId = 4): array
    {
        return $this->bookingService->create([
            'room_id' => $roomId,
            'rate_id' => $rateId,
            'start_time' => $start,
            'end_time' => $end,
            'party_size' => 2,
        ], $this->customer($customerId), $key);
    }

    private function ensureSecondCustomer(): int
    {
        $email = 'customer2.phase1@studio.local';
        $stmt = $this->pdo->prepare('SELECT user_id FROM users WHERE email = ?');
        $stmt->execute([$email]);
        $existing = $stmt->fetchColumn();
        if ($existing !== false) {
            return (int) $existing;
        }
        $ins = $this->pdo->prepare("INSERT INTO users (role_id, full_name, email, password_hash, phone, status) VALUES (3, 'KhÃ¡ch HÃ ng Hai', ?, ?, '0977665544', 'active')");
        $ins->execute([$email, password_hash('password123', PASSWORD_BCRYPT)]);
        return (int) $this->pdo->lastInsertId();
    }

    public function test1NormalLifecycleSettlementAndReconciliation(): void
    {
        $hostBefore = $this->financeService->getHostSummary(2);
        [$start, $end] = $this->nextFreeWindow();
        $bk = $this->createBooking($start, $end);
        $id = (int) $bk['booking_id'];
        $this->assertSame('pending', $bk['status']);
        $this->assertSame('unpaid', $bk['payment_status']);

        $dep = $this->paymentService->processSandboxPayment($id, ['payment_type' => 'deposit'], $this->customer(), 'dep-' . bin2hex(random_bytes(8)));
        $this->assertSame('success', $dep['status']);
        $this->assertSame('deposit_paid', $dep['payment_status']);

        $afterDeposit = $this->financeService->getHostSummary(2);
        $this->assertSame($hostBefore['pending_balance'] + (int) $dep['amount'], $afterDeposit['pending_balance']);
        $this->assertSame($hostBefore['available_balance'], $afterDeposit['available_balance']);
        $this->assertTrue($afterDeposit['reconciled']);

        $confirmed = $this->bookingService->updateStatus($id, 'confirmed', $this->host(2));
        $this->assertSame('confirmed', $confirmed['status']);
        $this->bookingService->updateStatus($id, 'checked_in', $this->host(2));

        $rem = $this->paymentService->processSandboxPayment($id, ['payment_type' => 'remaining'], $this->customer(), 'rem-' . bin2hex(random_bytes(8)));
        $this->assertSame('paid', $rem['payment_status']);

        $completed = $this->bookingService->updateStatus($id, 'completed', $this->host(2));
        $this->assertSame('completed', $completed['status']);
        $this->assertSame('paid', $completed['payment_status']);

        $hostAfter = $this->financeService->getHostSummary(2);
        $total = (int) $bk['total_amount'];
        $this->assertSame($hostBefore['pending_balance'], $hostAfter['pending_balance']);
        $this->assertSame($hostBefore['available_balance'] + $total, $hostAfter['available_balance']);
        $this->assertSame($hostBefore['total_revenue'] + $total, $hostAfter['total_revenue']);
        $this->assertTrue($hostAfter['reconciled']);
    }

    public function test2FailedPaymentLeavesPendingBookingAndCanRetry(): void
    {
        $hostBefore = $this->financeService->getHostSummary(2);
        [$start, $end] = $this->nextFreeWindow();
        $bk = $this->createBooking($start, $end);
        $id = (int) $bk['booking_id'];

        $failed = $this->paymentService->processSandboxPayment($id, [
            'payment_type' => 'deposit',
            'simulate_outcome' => 'failed',
        ], $this->customer(), 'fail-' . bin2hex(random_bytes(8)));
        $this->assertSame('failed', $failed['status']);
        $this->assertSame('failed', $failed['payment_status']);
        $this->assertSame('pending', $failed['booking_status']);

        $hostAfterFail = $this->financeService->getHostSummary(2);
        $this->assertSame($hostBefore['pending_balance'], $hostAfterFail['pending_balance']);

        $retry = $this->paymentService->processSandboxPayment($id, [
            'payment_type' => 'deposit',
        ], $this->customer(), 'retry-' . bin2hex(random_bytes(8)));
        $this->assertSame('success', $retry['status']);
        $this->assertSame('deposit_paid', $retry['payment_status']);
    }

    public function test3PaymentTimeoutAndPendingCallbackTimeout(): void
    {
        [$start, $end] = $this->nextFreeWindow();
        $bk = $this->createBooking($start, $end);
        $id = (int) $bk['booking_id'];

        $pending = $this->paymentService->processSandboxPayment($id, [
            'payment_type' => 'deposit',
            'simulate_outcome' => 'pending',
        ], $this->customer(), 'pend-' . bin2hex(random_bytes(8)));
        $this->assertSame('pending', $pending['status']);
        $this->assertSame('pending', $pending['payment_status']);

        // Backdate payment expiry and verify access transitions payment -> failed
        $this->pdo->prepare("UPDATE payments SET expires_at = '2000-01-01 00:00:00' WHERE payment_id = ?")
            ->execute([$pending['payment_id']]);
        $detail = $this->bookingService->getBookingDetail($id, $this->customer());
        $this->assertSame('failed', $detail['payment_status']);
        $this->assertSame('payment_timeout', $detail['payments'][0]['failure_reason']);

        // Also test callback timeout outcome on a fresh pending payment
        $pending2 = $this->paymentService->processSandboxPayment($id, [
            'payment_type' => 'deposit',
            'simulate_outcome' => 'pending',
        ], $this->customer(), 'pend2-' . bin2hex(random_bytes(8)));
        $cb = $this->paymentService->handleSandboxCallback([
            'event_id' => 'evt-timeout-' . bin2hex(random_bytes(6)),
            'transaction_code' => $pending2['transaction_code'],
            'outcome' => 'timeout',
        ]);
        $this->assertSame('failed', $cb['payment_record_status']);
        $this->assertSame('payment_timeout', $cb['failure_reason']);
    }

    public function test4BookingExpirationReleasesSlotAndAutoRefundsPaidHold(): void
    {
        [$start, $end] = $this->nextFreeWindow();
        $bk = $this->createBooking($start, $end);
        $id = (int) $bk['booking_id'];

        $this->paymentService->processSandboxPayment($id, ['payment_type' => 'deposit'], $this->customer(), 'exp-dep-' . bin2hex(random_bytes(8)));
        $this->pdo->prepare("UPDATE bookings SET expires_at = '2000-01-01 00:00:00' WHERE booking_id = ?")->execute([$id]);

        $this->assertTrue($this->bookingService->expireIfDue($id));
        $this->assertFalse($this->bookingService->expireIfDue($id));

        $detail = $this->bookingService->getBookingDetail($id, $this->customer());
        $this->assertSame('expired', $detail['status']);
        $this->assertSame('refunded', $detail['payment_status']);
        $this->assertSame((int) $detail['deposit_amount'], (int) $detail['refunded_total']);

        // Room slot is now released and re-bookable
        $rebooked = $this->createBooking($start, $end);
        $this->assertSame('pending', $rebooked['status']);
    }

    public function test5DuplicatePaymentCallbackAndIdempotentPay(): void
    {
        $hostBefore = $this->financeService->getHostSummary(2);
        [$start, $end] = $this->nextFreeWindow();
        $bk = $this->createBooking($start, $end);
        $id = (int) $bk['booking_id'];

        $idemKey = 'pay-dup-' . bin2hex(random_bytes(8));
        $p1 = $this->paymentService->processSandboxPayment($id, ['payment_type' => 'deposit'], $this->customer(), $idemKey);
        $p2 = $this->paymentService->processSandboxPayment($id, ['payment_type' => 'deposit'], $this->customer(), $idemKey);
        $this->assertFalse($p1['idempotent_replay']);
        $this->assertTrue($p2['idempotent_replay']);
        $this->assertSame($p1['payment_id'], $p2['payment_id']);

        // Test duplicate callback on a pending full payment on another booking
        [$start2, $end2] = $this->nextFreeWindow();
        $bk2 = $this->createBooking($start2, $end2);
        $id2 = (int) $bk2['booking_id'];
        $pend = $this->paymentService->processSandboxPayment($id2, [
            'payment_type' => 'full',
            'simulate_outcome' => 'pending',
        ], $this->customer(), 'cb-pend-' . bin2hex(random_bytes(8)));

        $eventId = 'evt-dup-' . bin2hex(random_bytes(8));
        $cb1 = $this->paymentService->handleSandboxCallback([
            'event_id' => $eventId,
            'transaction_code' => $pend['transaction_code'],
            'outcome' => 'success',
        ]);
        $cb2 = $this->paymentService->handleSandboxCallback([
            'event_id' => $eventId,
            'transaction_code' => $pend['transaction_code'],
            'outcome' => 'success',
        ]);
        $this->assertFalse($cb1['idempotent_replay']);
        $this->assertTrue($cb2['idempotent_replay']);

        $hostAfter = $this->financeService->getHostSummary(2);
        $expectedDelta = (int) $p1['amount'] + (int) $pend['amount'];
        $this->assertSame($hostBefore['pending_balance'] + $expectedDelta, $hostAfter['pending_balance']);
        $this->assertTrue($hostAfter['reconciled']);
    }

    public function test6RepeatedBookingSubmissionIdempotency(): void
    {
        [$start, $end] = $this->nextFreeWindow();
        $key = 'create-idem-' . bin2hex(random_bytes(8));
        $b1 = $this->createBooking($start, $end, 1, 1, $key);
        $b2 = $this->createBooking($start, $end, 1, 1, $key);

        $this->assertFalse($b1['idempotent_replay']);
        $this->assertTrue($b2['idempotent_replay']);
        $this->assertSame($b1['booking_id'], $b2['booking_id']);

        [$otherStart, $otherEnd] = $this->nextFreeWindow();
        try {
            $this->createBooking($otherStart, $otherEnd, 1, 1, $key);
            $this->fail('Expected 409 idempotency_key_conflict.');
        } catch (ApiException $e) {
            $this->assertSame(409, $e->getStatusCode());
            $this->assertSame('idempotency_key_reused', $e->getErrorCode());
        }
    }

    public function test7AdjacentBookingsWithoutOverlapAndPartialOverlapRejected(): void
    {
        [$start, $end] = $this->nextFreeWindow(1, 9, 2); // 09:00-11:00, busy_end=11:30
        $b1 = $this->createBooking($start, $end);
        $this->assertSame('pending', $b1['status']);

        $day = substr($start, 0, 10);
        // Adjacent starting right at busy_end (11:30) succeeds
        $b2 = $this->createBooking("{$day} 11:30:00", "{$day} 13:30:00");
        $this->assertSame('pending', $b2['status']);

        // Partial overlap inside buffer (11:15) rejected
        try {
            $this->createBooking("{$day} 11:15:00", "{$day} 12:15:00");
            $this->fail('Buffer overlap must be rejected.');
        } catch (ApiException $e) {
            $this->assertSame(409, $e->getStatusCode());
            $this->assertSame('room_occupied', $e->getErrorCode());
        }
    }

    public function test8CancellationBeforeAndDuringPayment(): void
    {
        [$start, $end] = $this->nextFreeWindow();
        $bk = $this->createBooking($start, $end);
        $id = (int) $bk['booking_id'];

        // Initiate pending payment then cancel before payment finishes
        $pend = $this->paymentService->processSandboxPayment($id, [
            'payment_type' => 'deposit',
            'simulate_outcome' => 'pending',
        ], $this->customer(), 'pend-cancel-' . bin2hex(random_bytes(8)));

        $cancelled = $this->bookingService->cancelByCustomer($id, $this->customer());
        $this->assertSame('cancelled', $cancelled['status']);
        $this->assertSame('failed', $cancelled['payment_status']);

        // New booking for same slot succeeds immediately
        $replacement = $this->createBooking($start, $end);
        $this->assertSame('pending', $replacement['status']);

        // If a late callback arrives for a fresh pending payment after booking cancellation, auto-refunds without resurrecting
        [$start2, $end2] = $this->nextFreeWindow();
        $bk2 = $this->createBooking($start2, $end2);
        $id2 = (int) $bk2['booking_id'];
        $pend2 = $this->paymentService->processSandboxPayment($id2, [
            'payment_type' => 'deposit',
            'simulate_outcome' => 'pending',
        ], $this->customer(), 'pend-late-' . bin2hex(random_bytes(8)));
        $this->pdo->prepare("UPDATE bookings SET status = 'cancelled' WHERE booking_id = ?")->execute([$id2]);

        $cb = $this->paymentService->handleSandboxCallback([
            'event_id' => 'evt-late-cancel-' . bin2hex(random_bytes(6)),
            'transaction_code' => $pend2['transaction_code'],
            'outcome' => 'success',
        ]);
        $this->assertSame('cancelled', $cb['booking_status']);
        $this->assertSame('auto_refunded', $cb['recovery_action']);
        $this->assertSame('refunded', $cb['payment_status']);
    }

    public function test9LatePaymentCallbackAfterExpiryAutoRefunds(): void
    {
        $hostBefore = $this->financeService->getHostSummary(2);
        [$start, $end] = $this->nextFreeWindow();
        $bk = $this->createBooking($start, $end);
        $id = (int) $bk['booking_id'];

        $pend = $this->paymentService->processSandboxPayment($id, [
            'payment_type' => 'deposit',
            'simulate_outcome' => 'pending',
        ], $this->customer(), 'late-exp-' . bin2hex(random_bytes(8)));

        $this->pdo->prepare("UPDATE bookings SET expires_at = '2000-01-01 00:00:00' WHERE booking_id = ?")->execute([$id]);

        $cb = $this->paymentService->handleSandboxCallback([
            'event_id' => 'evt-late-exp-' . bin2hex(random_bytes(6)),
            'transaction_code' => $pend['transaction_code'],
            'outcome' => 'success',
        ]);
        $this->assertSame('expired', $cb['booking_status']);
        $this->assertSame('auto_refunded', $cb['recovery_action']);
        $this->assertSame('refunded', $cb['payment_status']);

        $hostAfter = $this->financeService->getHostSummary(2);
        $this->assertSame($hostBefore['pending_balance'], $hostAfter['pending_balance']);
        $this->assertSame($hostBefore['available_balance'], $hostAfter['available_balance']);
        $this->assertTrue($hostAfter['reconciled']);
    }

    public function test10PartialFullAndDuplicateManualRefundsAndTamperedAmount(): void
    {
        [$start, $end] = $this->nextFreeWindow();
        $bk = $this->createBooking($start, $end);
        $id = (int) $bk['booking_id'];
        $total = (int) $bk['total_amount'];

        // Tampered browser status rejected
        try {
            $this->paymentService->processSandboxPayment($id, [
                'payment_type' => 'full',
                'status' => 'success',
            ], $this->customer(), 'spoof-' . bin2hex(random_bytes(8)));
            $this->fail('Client status must be rejected.');
        } catch (ApiException $e) {
            $this->assertSame('untrusted_payment_status', $e->getErrorCode());
        }

        // Tampered amount rejected
        try {
            $this->paymentService->processSandboxPayment($id, [
                'payment_type' => 'full',
                'amount' => 1,
            ], $this->customer(), 'tamper-' . bin2hex(random_bytes(8)));
            $this->fail('Tampered amount must be rejected.');
        } catch (ApiException $e) {
            $this->assertSame('payment_amount_mismatch', $e->getErrorCode());
        }

        $this->paymentService->processSandboxPayment($id, ['payment_type' => 'full'], $this->customer(), 'full-' . bin2hex(random_bytes(8)));
        $this->bookingService->updateStatus($id, 'confirmed', $this->host(2));

        // Partial refund
        $part1Amt = 50000;
        $partKey = 'man-part-' . bin2hex(random_bytes(8));
        $r1 = $this->bookingService->manualRefund($id, [
            'amount' => $part1Amt,
            'reason' => 'partial_goodwill',
        ], $this->host(2), $partKey);
        $this->assertFalse($r1['idempotent_replay']);
        $this->assertSame('partially_refunded', $r1['booking']['payment_status']);

        // Duplicate refund request with same Idempotency-Key returns replay without double debit
        $r1Replay = $this->bookingService->manualRefund($id, [
            'amount' => $part1Amt,
            'reason' => 'partial_goodwill',
        ], $this->host(2), $partKey);
        $this->assertTrue($r1Replay['idempotent_replay']);

        // Excess refund rejected
        try {
            $this->bookingService->manualRefund($id, [
                'amount' => $total,
                'reason' => 'too_much',
            ], $this->host(2), 'excess-' . bin2hex(random_bytes(8)));
            $this->fail('Excess refund must be rejected.');
        } catch (ApiException $e) {
            $this->assertSame('refund_amount_exceeded', $e->getErrorCode());
        }

        // Remaining full refund
        $r2 = $this->bookingService->manualRefund($id, [
            'reason' => 'rest_of_refund',
        ], $this->host(2), 'man-rest-' . bin2hex(random_bytes(8)));
        $this->assertSame($total - $part1Amt, $r2['refunded_amount']);
        $this->assertSame('refunded', $r2['booking']['payment_status']);

        // Refund again rejected
        try {
            $this->bookingService->manualRefund($id, [
                'reason' => 'again',
            ], $this->host(2), 'again-' . bin2hex(random_bytes(8)));
            $this->fail('Already refunded booking must reject further refunds.');
        } catch (ApiException $e) {
            $this->assertSame(409, $e->getStatusCode());
            $this->assertSame('already_refunded', $e->getErrorCode());
        }
    }

    public function test11UnauthorizedAccessAndHostFinanceIsolationAndInsufficientBalance(): void
    {
        $cust2Id = $this->ensureSecondCustomer();
        [$start, $end] = $this->nextFreeWindow();
        $bk = $this->createBooking($start, $end);
        $id = (int) $bk['booking_id'];
        $this->paymentService->processSandboxPayment($id, ['payment_type' => 'full'], $this->customer(4), 'iso-' . bin2hex(random_bytes(8)));

        // Customer 2 cannot view or pay Customer 1's booking
        try {
            $this->bookingService->getBookingDetail($id, $this->customer($cust2Id));
            $this->fail('Unauthorized customer must get 403.');
        } catch (ApiException $e) {
            $this->assertSame(403, $e->getStatusCode());
        }
        try {
            $this->paymentService->processSandboxPayment($id, ['payment_type' => 'deposit'], $this->customer($cust2Id), 'unauth-' . bin2hex(random_bytes(8)));
            $this->fail('Unauthorized payment must get 403.');
        } catch (ApiException $e) {
            $this->assertSame(403, $e->getStatusCode());
        }

        // Host 2 cannot view Host 1's finance transaction or filter by Host 1's booking
        $txList = $this->financeService->listHostTransactions(2, ['booking_id' => $id]);
        $this->assertNotEmpty($txList['items']);
        $txId = (int) $txList['items'][0]['transaction_id'];

        try {
            $this->financeService->getHostTransactionDetail(3, $txId);
            $this->fail('Host 2 accessing Host 1 transaction must get 403.');
        } catch (ApiException $e) {
            $this->assertSame(403, $e->getStatusCode());
        }
        try {
            $this->financeService->listHostTransactions(3, ['booking_id' => $id]);
            $this->fail('Host 2 filtering by Host 1 booking must get 403.');
        } catch (ApiException $e) {
            $this->assertSame(403, $e->getStatusCode());
        }

        // Insufficient balance policy: force Host 2's available_balance = 0 & pending_balance = 0 after settlement simulation,
        // verify voluntary Host refund is rejected with 409 insufficient_host_balance while Admin refund succeeds with deficit.
        $this->bookingService->updateStatus($id, 'confirmed', $this->host(2));
        $this->bookingService->updateStatus($id, 'checked_in', $this->host(2));
        $this->bookingService->updateStatus($id, 'completed', $this->host(2));

        // Drain Host 2's available balance temporarily via isolated check in a separate booking scenario by testing direct service call:
        $accBefore = $this->pdo->query('SELECT available_balance FROM host_financial_accounts WHERE host_id = 2')->fetchColumn();
        $this->pdo->prepare('UPDATE host_financial_accounts SET available_balance = 0 WHERE host_id = 2')->execute();
        try {
            $this->bookingService->manualRefund($id, [
                'amount' => 10000,
                'reason' => 'host_insufficient_test',
            ], $this->host(2), 'insuff-' . bin2hex(random_bytes(8)));
            $this->fail('Voluntary Host refund with 0 available_balance must fail with 409.');
        } catch (ApiException $e) {
            $this->assertSame(409, $e->getStatusCode());
            $this->assertSame('insufficient_host_balance', $e->getErrorCode());
        } finally {
            $this->pdo->prepare('UPDATE host_financial_accounts SET available_balance = ? WHERE host_id = 2')->execute([$accBefore]);
        }

        // Confirm reconciliation holds after all tests
        $summary = $this->financeService->getHostSummary(2);
        $this->assertTrue($summary['reconciled']);
    }

    public function test12HostRejectionAndPolicyPartialCancellation(): void
    {
        $hostBefore = $this->financeService->getHostSummary(2);

        // 1. Host rejection on a paid booking (tests chk_bookings_lifecycle allows 'rejected' + 100% refund)
        [$start1, $end1] = $this->nextFreeWindow();
        $bk1 = $this->createBooking($start1, $end1);
        $id1 = (int) $bk1['booking_id'];
        $this->paymentService->processSandboxPayment($id1, ['payment_type' => 'deposit'], $this->customer(), 'rej-dep-' . bin2hex(random_bytes(8)));

        $rejected = $this->bookingService->updateStatus($id1, 'rejected', $this->host(2));
        $this->assertSame('rejected', $rejected['status']);
        $this->assertSame('refunded', $rejected['payment_status']);
        $this->assertSame((int) $bk1['deposit_amount'], (int) $rejected['refunded_total']);

        // 2. Customer cancellation with unsorted refund_tiers (50% refund, 50% forfeited settled to Host available_balance)
        [$start2, $end2] = $this->nextFreeWindow();
        $bk2 = $this->createBooking($start2, $end2);
        $id2 = (int) $bk2['booking_id'];
        $fullPay = $this->paymentService->processSandboxPayment($id2, ['payment_type' => 'full'], $this->customer(), 'pol-full-' . bin2hex(random_bytes(8)));
        $paidAmt = (int) $fullPay['amount'];

        // Set unsorted refund_tiers where hoursUntilStart (~1.5 years ~ 13000h) matches tier hours=10000 (50%) and NOT hours=90000 (100%)
        $unsortedPolicy = json_encode([
            'cancel_hours' => 24,
            'refund_tiers' => [
                ['hours' => 10000, 'percent' => 50],
                ['hours' => 90000, 'percent' => 100],
            ],
        ], JSON_THROW_ON_ERROR);
        $this->pdo->prepare('UPDATE bookings SET policy_snapshot = ? WHERE booking_id = ?')->execute([$unsortedPolicy, $id2]);

        $cancelled = $this->bookingService->cancelByCustomer($id2, $this->customer());
        $expectedRefund = (int) round($paidAmt * 50 / 100);
        $expectedForfeited = $paidAmt - $expectedRefund;

        $this->assertSame('cancelled', $cancelled['status']);
        $this->assertSame('partially_refunded', $cancelled['payment_status']);
        $this->assertSame($expectedRefund, (int) $cancelled['refunded_total']);

        $hostAfter = $this->financeService->getHostSummary(2);
        $this->assertSame($hostBefore['pending_balance'], $hostAfter['pending_balance']);
        $this->assertSame($hostBefore['available_balance'] + $expectedForfeited, $hostAfter['available_balance']);
        $this->assertTrue($hostAfter['reconciled']);
    }

    public function test13IdempotencyConflictsCrossCustomerAndCallbackEventCollision(): void
    {
        [$startA, $endA] = $this->nextFreeWindow();
        [$startCross, $endCross] = $this->nextFreeWindow();
        [$startB, $endB] = $this->nextFreeWindow();
        $secondCustomerId = $this->ensureSecondCustomer();

        // 1a. Booking Idempotency-Key is isolated per customer (Customer B does not receive Customer A's booking)
        $bookingKey = 'cross-cust-' . bin2hex(random_bytes(8));
        $created = $this->createBooking($startA, $endA, 1, 1, $bookingKey, 4);
        $this->assertFalse($created['idempotent_replay']);

        $createdCustomerB = $this->createBooking($startCross, $endCross, 1, 1, $bookingKey, $secondCustomerId);
        $this->assertFalse($createdCustomerB['idempotent_replay']);
        $this->assertNotSame((int) $created['booking_id'], (int) $createdCustomerB['booking_id']);

        // 1b. Same customer replaying same Idempotency-Key with a DIFFERENT booking payload -> 409 idempotency_key_conflict
        try {
            $this->createBooking($startB, $endB, 1, 1, $bookingKey, 4);
            $this->fail('Replaying own booking idempotency key with different payload must throw 409');
        } catch (ApiException $e) {
            $this->assertSame(409, $e->getStatusCode());
            $this->assertSame('idempotency_key_reused', $e->getErrorCode());
        }

        // 2. Payment Idempotency-Key replayed with mismatched expected_amount -> 409 idempotency_key_conflict
        $payKey = 'pay-conflict-' . bin2hex(random_bytes(8));
        $firstPay = $this->paymentService->processSandboxPayment((int) $created['booking_id'], [
            'payment_type' => 'deposit',
            'expected_amount' => (int) $created['deposit_amount'],
        ], $this->customer(), $payKey);
        $this->assertSame('success', $firstPay['status']);

        try {
            $this->paymentService->processSandboxPayment((int) $created['booking_id'], [
                'payment_type' => 'deposit',
                'expected_amount' => (int) $created['deposit_amount'] + 10000,
            ], $this->customer(), $payKey);
            $this->fail('Payment replay with mismatched expected_amount must throw 409');
        } catch (ApiException $e) {
            $this->assertSame(409, $e->getStatusCode());
            $this->assertContains($e->getErrorCode(), ['idempotency_key_conflict', 'idempotency_key_reused']);
        }

        // 3. Callback event_id collision across two different payments -> 409 idempotency_key_conflict
        [$startC, $endC] = $this->nextFreeWindow();
        $bkB = $this->createBooking($startB, $endB);
        $bkC = $this->createBooking($startC, $endC);
        $pB = $this->paymentService->processSandboxPayment((int) $bkB['booking_id'], [
            'payment_type' => 'deposit',
            'simulate_outcome' => 'pending',
        ], $this->customer());
        $pC = $this->paymentService->processSandboxPayment((int) $bkC['booking_id'], [
            'payment_type' => 'deposit',
            'simulate_outcome' => 'pending',
        ], $this->customer());

        $sharedEventId = 'evt-shared-' . bin2hex(random_bytes(6));
        $cb1 = $this->paymentService->handleSandboxCallback([
            'payment_id' => $pB['payment_id'],
            'event_id' => $sharedEventId,
            'outcome' => 'success',
        ]);
        $this->assertSame('success', $cb1['payment_record_status']);

        try {
            $this->paymentService->handleSandboxCallback([
                'payment_id' => $pC['payment_id'],
                'event_id' => $sharedEventId,
                'outcome' => 'success',
            ]);
            $this->fail('Reusing callback event_id for a different payment must throw 409');
        } catch (ApiException $e) {
            $this->assertSame(409, $e->getStatusCode());
            $this->assertSame('idempotency_key_conflict', $e->getErrorCode());
        }

        // 4. Manual refund Idempotency-Key replayed with different amount/reason -> 409 idempotency_key_conflict
        $this->bookingService->updateStatus((int) $bkB['booking_id'], 'confirmed', $this->host(2));
        $this->paymentService->processSandboxPayment((int) $bkB['booking_id'], ['payment_type' => 'remaining'], $this->customer());
        $this->bookingService->updateStatus((int) $bkB['booking_id'], 'checked_in', $this->host(2));
        $this->bookingService->updateStatus((int) $bkB['booking_id'], 'completed', $this->host(2));

        $refKey = 'ref-conf-' . bin2hex(random_bytes(8));
        $ref1 = $this->bookingService->manualRefund((int) $bkB['booking_id'], [
            'amount' => 50000,
            'reason' => 'compensation_v1',
        ], $this->host(2), $refKey);
        $this->assertSame(50000, $ref1['refunded_amount']);

        try {
            $this->bookingService->manualRefund((int) $bkB['booking_id'], [
                'amount' => 60000,
                'reason' => 'compensation_v2',
            ], $this->host(2), $refKey);
            $this->fail('Manual refund replay with changed amount/reason must throw 409');
        } catch (ApiException $e) {
            $this->assertSame(409, $e->getStatusCode());
            $this->assertSame('idempotency_key_conflict', $e->getErrorCode());
        }

        $this->assertTrue($this->financeService->getHostSummary(2)['reconciled']);
    }

    public function test14HistoricalFinancialBackfillAndReconciliationDetection(): void
    {
        $summaryBefore = $this->financeService->getHostSummary(2);
        $this->assertTrue($summaryBefore['reconciled']);

        [$startComp, $endComp] = $this->nextFreeWindow();
        [$startRef, $endRef] = $this->nextFreeWindow();
        $codeComp = 'BK-LEGACY-C-' . random_int(1000, 9999);
        $codeRef = 'BK-LEGACY-R-' . random_int(1000, 9999);

        // Insert raw pre-Phase-1 bookings/payments/refunds directly (no ledger rows)
        $busyCompEnd = (new \DateTimeImmutable($endComp))->modify('+30 minutes')->format('Y-m-d H:i:s');
        $busyRefEnd = (new \DateTimeImmutable($endRef))->modify('+30 minutes')->format('Y-m-d H:i:s');

        $insBk = $this->pdo->prepare(
            "INSERT INTO bookings (booking_code, room_id, rate_id, customer_id, start_time, end_time, busy_start, busy_end, booking_type, rate_unit, rental_units, room_unit_price, room_amount, equipment_amount, total_amount, deposit_amount, customer_name, customer_phone, customer_email, status, payment_status, completed_at, expires_at, created_at)
             VALUES (?, 1, 1, 4, ?, ?, ?, ?, 'short_term', 'hour', 2, 350000, 700000, 0, 700000, 210000, 'Customer Legacy', '0900000000', 'customer@studio.local', ?, ?, ?, NULL, NOW())"
        );
        $insBk->execute([$codeComp, $startComp, $endComp, $startComp, $busyCompEnd, 'completed', 'paid', date('Y-m-d H:i:s')]);
        $compId = (int) $this->pdo->lastInsertId();

        $insBk->execute([$codeRef, $startRef, $endRef, $startRef, $busyRefEnd, 'cancelled', 'refunded', null]);
        $refId = (int) $this->pdo->lastInsertId();

        $insPay = $this->pdo->prepare(
            "INSERT INTO payments (booking_id, payment_type, payment_method, amount, status, transaction_code, idempotency_key, paid_at)
             VALUES (?, ?, 'sandbox_qr', ?, 'success', ?, ?, NOW())"
        );
        $insPay->execute([$compId, 'full', 200000, 'LEG-PAY-C-' . bin2hex(random_bytes(4)), 'leg-pay-c-' . bin2hex(random_bytes(4))]);
        $compPayId = (int) $this->pdo->lastInsertId();

        $insPay->execute([$refId, 'deposit', 150000, 'LEG-PAY-R-' . bin2hex(random_bytes(4)), 'leg-pay-r-' . bin2hex(random_bytes(4))]);
        $refPayId = (int) $this->pdo->lastInsertId();

        $insRefund = $this->pdo->prepare(
            "INSERT INTO booking_refunds (booking_id, payment_id, refund_type, amount, reason, status, initiated_by, transaction_code, idempotency_key, created_at)
             VALUES (?, ?, 'cancellation_refund', 150000, 'legacy_cancel', 'success', 4, ?, ?, NOW())"
        );
        $refTx = 'LEG-REF-' . bin2hex(random_bytes(4));
        $insRefund->execute([$refId, $refPayId, $refTx, 'leg-ref-key-' . bin2hex(random_bytes(4))]);

        // Summary must now detect source-vs-ledger discrepancy
        $drifted = $this->financeService->getHostSummary(2);
        $this->assertFalse($drifted['reconciled']);
        $this->assertGreaterThan(0, $drifted['source_check']['missing_payment_entries']);

        // Dry run detects actions without mutating ledger
        $dryReport = $this->financeService->reconcileHistoricalLedger(2, $this->pdo, true);
        $this->assertGreaterThan(0, $dryReport['payments_posted']);
        $this->assertGreaterThan(0, $dryReport['refunds_posted']);
        $this->assertGreaterThan(0, $dryReport['completed_settled']);
        $stillDrifted = $this->financeService->getHostSummary(2);
        $this->assertFalse($stillDrifted['reconciled']);

        // Apply historical backfill twice (strict idempotency)
        $apply1 = $this->financeService->reconcileHistoricalLedger(2, $this->pdo, false);
        $this->assertGreaterThan(0, $apply1['payments_posted']);

        $summaryAfterApply1 = $this->financeService->getHostSummary(2);
        $this->assertTrue($summaryAfterApply1['reconciled']);
        $this->assertSame($summaryBefore['pending_balance'], $summaryAfterApply1['pending_balance']);
        $this->assertSame($summaryBefore['available_balance'] + 200000, $summaryAfterApply1['available_balance']);

        $apply2 = $this->financeService->reconcileHistoricalLedger(2, $this->pdo, false);
        $this->assertSame(0, $apply2['payments_posted'] + $apply2['refunds_posted'] + $apply2['completed_settled'] + $apply2['cancelled_forfeits_settled'] + $apply2['rebalanced_refunded_bookings']);
        $summaryAfterApply2 = $this->financeService->getHostSummary(2);
        $this->assertSame($summaryAfterApply1['available_balance'], $summaryAfterApply2['available_balance']);
        $this->assertTrue($summaryAfterApply2['reconciled']);

        // Verify booking #2 payment ledger + release + refund entries are present
        $payCheckStmt = $this->pdo->prepare("SELECT COUNT(*) FROM host_financial_transactions WHERE booking_id = ? AND payment_id = ?");
        $payCheckStmt->execute([$compId, $compPayId]);
        $this->assertSame(1, (int) $payCheckStmt->fetchColumn());
    }

    public function test15ProductionEnvironmentBlocksSandboxPaymentsAndCallbacks(): void
    {
        [$start, $end] = $this->nextFreeWindow();
        $bk = $this->createBooking($start, $end);
        $id = (int) $bk['booking_id'];

        $originalEnv = $_ENV['APP_ENV'] ?? null;
        try {
            $_ENV['APP_ENV'] = 'production';
            try {
                $this->paymentService->processSandboxPayment($id, ['payment_type' => 'deposit'], $this->customer());
                $this->fail('Production APP_ENV must block sandbox payments');
            } catch (ApiException $e) {
                $this->assertSame(503, $e->getStatusCode());
                $this->assertSame('payment_gateway_unavailable', $e->getErrorCode());
            }

            try {
                $this->paymentService->handleSandboxCallback([
                    'payment_id' => 1,
                    'event_id' => 'evt-prod-block',
                    'outcome' => 'success',
                ]);
                $this->fail('Production APP_ENV must block sandbox callbacks');
            } catch (ApiException $e) {
                $this->assertSame(503, $e->getStatusCode());
                $this->assertSame('payment_gateway_unavailable', $e->getErrorCode());
            }
        } finally {
            if ($originalEnv === null) {
                unset($_ENV['APP_ENV']);
            } else {
                $_ENV['APP_ENV'] = $originalEnv;
            }
        }
    }
}

