<?php

declare(strict_types=1);

namespace App\Modules\Booking;

use App\Core\Db;
use App\Exceptions\ApiException;
use App\Modules\Finance\HostFinanceService;
use DateTimeImmutable;
use PDO;
use PDOException;
use Throwable;

class PaymentService
{
    private BookingRepository $bookingRepo;
    private BookingService $bookingService;
    private HostFinanceService $hostFinanceService;
    private PDO $pdo;

    public function __construct(
        ?BookingRepository $bookingRepo = null,
        ?BookingService $bookingService = null,
        ?PDO $pdo = null,
        ?HostFinanceService $hostFinanceService = null
    ) {
        $this->pdo = $pdo ?? Db::getConnection();
        $this->hostFinanceService = $hostFinanceService ?? new HostFinanceService(null, $this->pdo);
        $this->bookingRepo = $bookingRepo ?? new BookingRepository($this->pdo);
        $this->bookingService = $bookingService ?? new BookingService(null, $this->bookingRepo, $this->pdo, $this->hostFinanceService);
    }

    /**
     * Initiate or execute a simulated sandbox payment.
     */
    public function processSandboxPayment(
        int $bookingId,
        array $request,
        array $authUser,
        ?string $headerIdempotencyKey = null
    ): array {
        $this->assertSandboxEnabled();

        if (array_key_exists('status', $request) && $request['status'] !== null && $request['status'] !== '') {
            throw new ApiException(
                400,
                'untrusted_payment_status',
                'Không chấp nhận trạng thái thanh toán do trình khách gửi trực tiếp'
            );
        }

        $paymentType = trim((string) ($request['payment_type'] ?? ''));
        if (!in_array($paymentType, ['deposit', 'remaining', 'full'], true)) {
            throw new ApiException(
                400,
                'invalid_payment_type',
                "Loại thanh toán '{$paymentType}' không hợp lệ (hỗ trợ: deposit, remaining, full)",
                [['field' => 'payment_type', 'code' => 'invalid_value', 'message' => 'Must be deposit, remaining, or full']]
            );
        }

        $paymentMethod = trim((string) ($request['payment_method'] ?? 'sandbox_qr'));
        if ($paymentMethod === '') {
            $paymentMethod = 'sandbox_qr';
        }
        if ($paymentMethod !== 'sandbox_qr') {
            throw new ApiException(400, 'invalid_payment_method', 'Hiện chỉ hỗ trợ phương thức thanh toán mô phỏng sandbox_qr');
        }

        $simulateOutcome = trim((string) ($request['simulate_outcome'] ?? 'success'));
        if (!in_array($simulateOutcome, ['success', 'failed', 'pending', 'timeout'], true)) {
            throw new ApiException(400, 'invalid_simulate_outcome', 'simulate_outcome phải là success, failed, pending hoặc timeout');
        }

        $idempotencyKey = $this->normalizeOptionalIdempotencyKey(
            $headerIdempotencyKey ?? (isset($request['idempotency_key']) ? (string) $request['idempotency_key'] : null)
        );

        $lookup = $this->bookingRepo->findBookingById($bookingId, $this->pdo);
        if (!$lookup) {
            throw new ApiException(404, 'booking_not_found', 'Đơn đặt phòng không tồn tại');
        }

        return $this->runWithDeadlockRetry(function () use (
            $bookingId,
            $lookup,
            $request,
            $authUser,
            $paymentType,
            $paymentMethod,
            $simulateOutcome,
            $idempotencyKey
        ): array {
            $this->pdo->exec("SET TRANSACTION ISOLATION LEVEL READ COMMITTED");
            $this->pdo->beginTransaction();

            try {
                // Lock order: rooms -> bookings -> payments -> host_financial_accounts
                $this->bookingRepo->lockRoomForUpdate((int) $lookup['room_id'], $this->pdo);
                $booking = $this->bookingRepo->findBookingByIdForUpdate($bookingId, $this->pdo);
                if (!$booking) {
                    throw new ApiException(404, 'booking_not_found', 'Đơn đặt phòng không tồn tại');
                }

                if ((int) $booking['customer_id'] !== (int) $authUser['user_id']) {
                    throw new ApiException(403, 'forbidden', 'Bạn không có quyền thanh toán cho đơn đặt phòng của người khác');
                }

                if ($idempotencyKey !== null) {
                    $existingByKey = $this->bookingRepo->findPaymentByIdempotencyKey($idempotencyKey, $this->pdo);
                    if ($existingByKey !== null) {
                        if ((int) $existingByKey['booking_id'] !== $bookingId || $existingByKey['payment_type'] !== $paymentType) {
                            throw new ApiException(409, 'idempotency_key_conflict', 'Idempotency-Key đã được dùng cho giao dịch thanh toán khác');
                        }
                        $existingAmount = (int) round((float) $existingByKey['amount']);
                        foreach (['amount', 'expected_amount'] as $amountKey) {
                            if (array_key_exists($amountKey, $request) && $request[$amountKey] !== null && $request[$amountKey] !== '') {
                                $clientAmount = filter_var($request[$amountKey], FILTER_VALIDATE_INT);
                                if ($clientAmount === false || (int) $clientAmount !== $existingAmount) {
                                    throw new ApiException(409, 'idempotency_key_conflict', 'Idempotency-Key đã được dùng cho số tiền thanh toán khác');
                                }
                            }
                        }
                        $this->pdo->commit();
                        return $this->formatPaymentResponse($existingByKey, $booking, true);
                    }
                }

                if ($booking['status'] === BookingStateMachine::STATUS_PENDING) {
                    $didExpire = $this->bookingService->expireIfDue($bookingId, $this->pdo);
                    if ($didExpire) {
                        $this->pdo->commit();
                        throw new ApiException(400, 'booking_expired', 'Đơn đặt phòng đã hết hạn giữ chỗ');
                    }
                    $booking = $this->bookingRepo->findBookingByIdForUpdate($bookingId, $this->pdo);
                }

                $this->bookingRepo->expireDuePendingPayments($bookingId, $this->pdo);

                $allPayments = $this->bookingRepo->getAllPayments($bookingId, $this->pdo);
                $existingPayments = array_values(array_filter(
                    $allPayments,
                    static fn(array $p): bool => $p['status'] === PaymentLifecycle::RECORD_SUCCESS
                ));
                $pendingPayments = array_values(array_filter(
                    $allPayments,
                    static fn(array $p): bool => $p['status'] === PaymentLifecycle::RECORD_PENDING
                ));

                $amount = 0;
                $newExpiresAt = null;
                $paidAt = date('Y-m-d H:i:s');

                if ($paymentType === 'deposit') {
                    if ($booking['status'] !== BookingStateMachine::STATUS_PENDING) {
                        throw new ApiException(400, 'invalid_booking_status', 'Chỉ có thể đặt cọc cho đơn đang ở trạng thái pending');
                    }
                    foreach ($existingPayments as $p) {
                        if (in_array($p['payment_type'], ['deposit', 'full'], true)) {
                            throw new ApiException(409, 'payment_duplicate', 'Đơn đặt phòng đã được thanh toán cọc hoặc trả đủ');
                        }
                    }
                    $amount = (int) round((float) $booking['deposit_amount']);
                } elseif ($paymentType === 'full') {
                    if ($booking['status'] !== BookingStateMachine::STATUS_PENDING) {
                        throw new ApiException(400, 'invalid_booking_status', 'Chỉ có thể thanh toán toàn bộ cho đơn đang ở trạng thái pending');
                    }
                    if (count($existingPayments) > 0) {
                        throw new ApiException(409, 'payment_duplicate', 'Đơn đặt phòng đã có giao dịch thanh toán thành công trước đó');
                    }
                    $amount = (int) round((float) $booking['total_amount']);
                } elseif ($paymentType === 'remaining') {
                    if (!in_array($booking['status'], [
                        BookingStateMachine::STATUS_CONFIRMED,
                        BookingStateMachine::STATUS_CHECKED_IN,
                        BookingStateMachine::STATUS_COMPLETED,
                    ], true)) {
                        throw new ApiException(
                            400,
                            'invalid_booking_status',
                            'Chỉ có thể thanh toán phần còn lại khi đơn đã xác nhận, đang sử dụng hoặc còn phụ thu sau hoàn thành'
                        );
                    }

                    $hasInitialPayment = false;
                    $paidTotal = 0;
                    foreach ($existingPayments as $p) {
                        if (in_array($p['payment_type'], ['deposit', 'full'], true)) {
                            $hasInitialPayment = true;
                        }
                        $paidTotal += (int) round((float) $p['amount']);
                    }

                    if (!$hasInitialPayment) {
                        throw new ApiException(400, 'deposit_required', 'Đơn đặt phòng chưa thanh toán tiền cọc');
                    }

                    $totalAmount = (int) round((float) $booking['total_amount']);
                    $amount = max(0, $totalAmount - $paidTotal);
                    if ($amount <= 0) {
                        throw new ApiException(409, 'payment_duplicate', 'Phần tiền còn lại của đơn đặt phòng đã được thanh toán trước đó');
                    }
                }

                foreach (['amount', 'expected_amount'] as $amountKey) {
                    if (array_key_exists($amountKey, $request) && $request[$amountKey] !== null && $request[$amountKey] !== '') {
                        $clientAmount = filter_var($request[$amountKey], FILTER_VALIDATE_INT);
                        if ($clientAmount === false || (int) $clientAmount !== $amount) {
                            throw new ApiException(
                                400,
                                'payment_amount_mismatch',
                                "Số tiền thanh toán không khớp với máy chủ (yêu cầu {$amount} VND)",
                                [[
                                    'field'   => $amountKey,
                                    'code'    => 'amount_mismatch',
                                    'message' => "Expected {$amount} VND",
                                ]]
                            );
                        }
                    }
                }

                if (count($pendingPayments) > 0) {
                    throw new ApiException(
                        409,
                        'payment_in_progress',
                        'Đơn đặt phòng đang có một giao dịch thanh toán chờ xử lý'
                    );
                }

                $txCode = 'SBX-' . date('YmdHis') . '-' . bin2hex(random_bytes(4));
                $effectiveKey = $idempotencyKey ?? ('pay-' . $txCode);

                $recordStatus = match ($simulateOutcome) {
                    'success'           => PaymentLifecycle::RECORD_SUCCESS,
                    'pending'           => PaymentLifecycle::RECORD_PENDING,
                    'failed', 'timeout' => PaymentLifecycle::RECORD_FAILED,
                };
                $failureReason = match ($simulateOutcome) {
                    'failed'  => 'sandbox_declined',
                    'timeout' => 'payment_timeout',
                    default   => null,
                };
                $paymentExpiresAt = null;
                if ($recordStatus === PaymentLifecycle::RECORD_PENDING) {
                    $tenMin = (new DateTimeImmutable($paidAt))->modify('+10 minutes');
                    $bookingExp = $booking['expires_at'] ? new DateTimeImmutable((string) $booking['expires_at']) : $tenMin;
                    $paymentExpiresAt = ($tenMin < $bookingExp ? $tenMin : $bookingExp)->format('Y-m-d H:i:s');
                }

                if ($recordStatus === PaymentLifecycle::RECORD_SUCCESS && in_array($paymentType, ['deposit', 'full'], true)) {
                    $hostHours = (int) ($_ENV['HOST_RESPONSE_HOURS'] ?? 24);
                    $paidDt = new DateTimeImmutable($paidAt);
                    $hostExpiry = $paidDt->modify("+{$hostHours} hours");
                    $startDt = new DateTimeImmutable((string) $booking['start_time']);
                    $finalExpiry = $hostExpiry < $startDt ? $hostExpiry : $startDt;
                    $newExpiresAt = $finalExpiry->format('Y-m-d H:i:s');
                    $this->bookingRepo->updateBookingExpiresAt($bookingId, $newExpiresAt, $this->pdo);
                    $booking['expires_at'] = $newExpiresAt;
                }

                $paymentId = $this->bookingRepo->insertPayment([
                    'booking_id'       => $bookingId,
                    'payment_type'     => $paymentType,
                    'payment_method'   => $paymentMethod,
                    'amount'           => $amount,
                    'status'           => $recordStatus,
                    'transaction_code' => $txCode,
                    'idempotency_key'  => $effectiveKey,
                    'failure_reason'   => $failureReason,
                    'expires_at'       => $paymentExpiresAt,
                    'paid_at'          => $paidAt,
                ], $this->pdo);

                if ($recordStatus === PaymentLifecycle::RECORD_SUCCESS) {
                    $this->hostFinanceService->recordBookingPayment(
                        (int) $booking['host_id'],
                        (int) $booking['studio_id'],
                        $bookingId,
                        $paymentId,
                        $amount,
                        $paymentType,
                        (int) $authUser['user_id'],
                        $this->pdo
                    );
                    if ($booking['status'] === BookingStateMachine::STATUS_COMPLETED) {
                        $this->hostFinanceService->settleAdditionalCompletedPayment(
                            (int) $booking['host_id'],
                            (int) $booking['studio_id'],
                            $bookingId,
                            $paymentId,
                            (int) $authUser['user_id'],
                            $this->pdo
                        );
                    }
                }

                $paymentStatus = $this->bookingService->syncBookingPaymentStatus(
                    $bookingId,
                    (int) round((float) $booking['total_amount']),
                    $this->pdo
                );
                $booking['payment_status'] = $paymentStatus;

                $this->bookingRepo->insertAuditLog(
                    (int) $authUser['user_id'],
                    $recordStatus === PaymentLifecycle::RECORD_SUCCESS ? 'payment_created' : 'payment_attempt_recorded',
                    'payments',
                    $paymentId,
                    [
                        'booking_id'       => $bookingId,
                        'booking_code'     => $booking['booking_code'],
                        'payment_type'     => $paymentType,
                        'payment_method'   => $paymentMethod,
                        'amount'           => $amount,
                        'status'           => $recordStatus,
                        'failure_reason'   => $failureReason,
                        'payment_status'   => $paymentStatus,
                        'transaction_code' => $txCode,
                        'expires_at'       => $newExpiresAt ?? $booking['expires_at'],
                    ],
                    $this->pdo
                );

                $this->pdo->commit();

                $createdPayment = [
                    'payment_id'       => $paymentId,
                    'booking_id'       => $bookingId,
                    'payment_type'     => $paymentType,
                    'payment_method'   => $paymentMethod,
                    'amount'           => $amount,
                    'status'           => $recordStatus,
                    'failure_reason'   => $failureReason,
                    'transaction_code' => $txCode,
                    'paid_at'          => $paidAt,
                    'expires_at'       => $paymentExpiresAt,
                ];

                return $this->formatPaymentResponse($createdPayment, $booking, false);
            } catch (PDOException $e) {
                if ($this->pdo->inTransaction()) {
                    $this->pdo->rollBack();
                }
                if ((int) ($e->errorInfo[1] ?? 0) === 1062 && $idempotencyKey !== null) {
                    $existingByKey = $this->bookingRepo->findPaymentByIdempotencyKey($idempotencyKey, $this->pdo);
                    if ($existingByKey !== null && (int) $existingByKey['booking_id'] === $bookingId && $existingByKey['payment_type'] === $paymentType) {
                        $booking = $this->bookingRepo->findBookingById($bookingId, $this->pdo);
                        return $this->formatPaymentResponse($existingByKey, $booking ?? $lookup, true);
                    }
                }
                throw $e;
            } catch (Throwable $e) {
                if ($this->pdo->inTransaction()) {
                    $this->pdo->rollBack();
                }
                throw $e;
            }
        });
    }

    /**
     * Handle idempotent server-side sandbox payment callback/webhook.
     */
    public function handleSandboxCallback(
        array $payload,
        ?string $signatureHeader = null,
        ?string $headerIdempotencyKey = null
    ): array {
        $this->assertSandboxEnabled();
        $this->verifyOptionalWebhookSignature($payload, $signatureHeader);

        $eventId = trim((string) ($payload['event_id'] ?? $headerIdempotencyKey ?? ''));
        if ($eventId === '' || strlen($eventId) > 100) {
            throw new ApiException(400, 'invalid_event_id', 'event_id (hoặc Idempotency-Key) hợp lệ là bắt buộc');
        }

        $outcome = trim((string) ($payload['outcome'] ?? ''));
        if (!in_array($outcome, ['success', 'failed', 'timeout'], true)) {
            throw new ApiException(400, 'invalid_callback_outcome', 'outcome phải là success, failed hoặc timeout');
        }

        $paymentIdInput = isset($payload['payment_id']) && is_numeric($payload['payment_id']) ? (int) $payload['payment_id'] : null;
        $txCodeInput = isset($payload['transaction_code']) ? trim((string) $payload['transaction_code']) : null;
        if (($paymentIdInput === null || $paymentIdInput <= 0) && ($txCodeInput === null || $txCodeInput === '')) {
            throw new ApiException(400, 'payment_identifier_required', 'Cần transaction_code hoặc payment_id');
        }

        $lookup = $this->bookingRepo->findPaymentByLookup($paymentIdInput, $txCodeInput, $this->pdo);
        if (!$lookup) {
            throw new ApiException(404, 'payment_not_found', 'Giao dịch thanh toán không tồn tại');
        }

        return $this->runWithDeadlockRetry(function () use ($lookup, $payload, $eventId, $outcome): array {
            $this->pdo->exec("SET TRANSACTION ISOLATION LEVEL READ COMMITTED");
            $this->pdo->beginTransaction();

            try {
                $this->bookingRepo->lockRoomForUpdate((int) $lookup['room_id'], $this->pdo);
                $booking = $this->bookingRepo->findBookingByIdForUpdate((int) $lookup['booking_id'], $this->pdo);
                $payment = $this->bookingRepo->findPaymentByIdForUpdate((int) $lookup['payment_id'], $this->pdo);
                if (!$booking || !$payment) {
                    throw new ApiException(404, 'payment_not_found', 'Giao dịch hoặc đơn đặt phòng không tồn tại');
                }

                $bookingId = (int) $booking['booking_id'];
                $paymentId = (int) $payment['payment_id'];
                $storedAmount = (int) round((float) $payment['amount']);

                if (array_key_exists('amount', $payload) && $payload['amount'] !== null && $payload['amount'] !== '') {
                    $cbAmount = filter_var($payload['amount'], FILTER_VALIDATE_INT);
                    if ($cbAmount === false || (int) $cbAmount !== $storedAmount) {
                        throw new ApiException(400, 'payment_amount_mismatch', 'Số tiền trong callback không khớp với giao dịch gốc');
                    }
                }

                $existingByEvent = $this->bookingRepo->findPaymentByCallbackEventId($eventId, $this->pdo);
                if ($existingByEvent !== null && (int) $existingByEvent['payment_id'] !== $paymentId) {
                    throw new ApiException(409, 'idempotency_key_conflict', 'event_id đã được sử dụng cho giao dịch thanh toán khác');
                }

                if ($existingByEvent !== null || $payment['status'] !== PaymentLifecycle::RECORD_PENDING) {
                    $this->pdo->commit();
                    return $this->formatCallbackResponse($payment, $booking, true, null, 0);
                }

                $nowStr = date('Y-m-d H:i:s');

                if ($outcome === 'failed' || $outcome === 'timeout') {
                    $failureReason = $outcome === 'timeout' ? 'payment_timeout' : 'provider_failed';
                    PaymentLifecycle::assertCanTransitionPayment((string) $payment['status'], PaymentLifecycle::RECORD_FAILED);
                    $this->bookingRepo->updatePaymentResult($paymentId, PaymentLifecycle::RECORD_FAILED, $failureReason, $eventId, null, $this->pdo);

                    if ($booking['status'] === BookingStateMachine::STATUS_PENDING) {
                        $this->bookingService->expireIfDue($bookingId, $this->pdo);
                        $booking = $this->bookingRepo->findBookingByIdForUpdate($bookingId, $this->pdo);
                    }

                    $paymentStatus = $this->bookingService->syncBookingPaymentStatus($bookingId, (int) round((float) $booking['total_amount']), $this->pdo);
                    $booking['payment_status'] = $paymentStatus;
                    $payment['status'] = PaymentLifecycle::RECORD_FAILED;
                    $payment['failure_reason'] = $failureReason;

                    $this->bookingRepo->insertAuditLog(
                        null,
                        'payment_callback_failed',
                        'payments',
                        $paymentId,
                        [
                            'booking_id'     => $bookingId,
                            'event_id'       => $eventId,
                            'outcome'        => $outcome,
                            'failure_reason' => $failureReason,
                            'payment_status' => $paymentStatus,
                        ],
                        $this->pdo
                    );

                    $this->pdo->commit();
                    return $this->formatCallbackResponse($payment, $booking, false, null, 0);
                }

                PaymentLifecycle::assertCanTransitionPayment((string) $payment['status'], PaymentLifecycle::RECORD_SUCCESS);

                $isBookingTerminated = in_array($booking['status'], [
                    BookingStateMachine::STATUS_CANCELLED,
                    BookingStateMachine::STATUS_REJECTED,
                    BookingStateMachine::STATUS_EXPIRED,
                ], true);
                $isBookingExpiredDue = $booking['status'] === BookingStateMachine::STATUS_PENDING
                    && $booking['expires_at'] !== null
                    && strtotime((string) $booking['expires_at']) <= time();
                $hasSlotConflict = $booking['status'] === BookingStateMachine::STATUS_PENDING
                    && $this->bookingRepo->hasRoomOverlap(
                        (int) $booking['room_id'],
                        (string) $booking['busy_start'],
                        (string) $booking['busy_end'],
                        $bookingId,
                        $this->pdo
                    );

                $this->bookingRepo->updatePaymentResult($paymentId, PaymentLifecycle::RECORD_SUCCESS, null, $eventId, $nowStr, $this->pdo);
                $payment['status'] = PaymentLifecycle::RECORD_SUCCESS;
                $payment['paid_at'] = $nowStr;
                $payment['callback_event_id'] = $eventId;

                $this->hostFinanceService->recordBookingPayment(
                    (int) $booking['host_id'],
                    (int) $booking['studio_id'],
                    $bookingId,
                    $paymentId,
                    $storedAmount,
                    (string) $payment['payment_type'],
                    null,
                    $this->pdo
                );

                if ($isBookingTerminated || $isBookingExpiredDue || $hasSlotConflict) {
                    if ($isBookingExpiredDue) {
                        $this->bookingRepo->updateBookingStatus($bookingId, BookingStateMachine::STATUS_EXPIRED, null, null, $this->pdo);
                        $releaseReservations = $this->pdo->prepare("UPDATE inventory_reservations SET status = 'released' WHERE booking_id = ? AND status = 'reserved'");
                        $releaseReservations->execute([$bookingId]);
                        $booking['status'] = BookingStateMachine::STATUS_EXPIRED;
                    }

                    $refundReason = $booking['status'] === BookingStateMachine::STATUS_CANCELLED
                        ? 'late_payment_cancelled_booking'
                        : ($hasSlotConflict ? 'late_payment_slot_conflict' : 'late_payment_after_expiry');

                    $refundAmount = 0;
                    if ($storedAmount > 0) {
                        $refundTxCode = 'BRF-' . bin2hex(random_bytes(12));
                        $refundId = $this->bookingRepo->insertRefund([
                            'payment_id'       => $paymentId,
                            'booking_id'       => $bookingId,
                            'amount'           => $storedAmount,
                            'status'           => 'success',
                            'refund_type'      => 'full',
                            'reason'           => $refundReason,
                            'initiated_by'     => null,
                            'notes'            => "Auto-refunded late callback {$eventId}",
                            'transaction_code' => $refundTxCode,
                            'idempotency_key'  => "late-cb-refund-{$paymentId}",
                        ], $this->pdo);

                        $this->hostFinanceService->recordRefund(
                            (int) $booking['host_id'],
                            (int) $booking['studio_id'],
                            $bookingId,
                            $paymentId,
                            $refundId,
                            $storedAmount,
                            $refundReason,
                            null,
                            true,
                            $this->pdo
                        );
                        $refundAmount = $storedAmount;
                    }

                    $paymentStatus = $this->bookingService->syncBookingPaymentStatus($bookingId, (int) round((float) $booking['total_amount']), $this->pdo);
                    $booking['payment_status'] = $paymentStatus;

                    $this->bookingRepo->insertAuditLog(
                        null,
                        'late_payment_auto_refunded',
                        'payments',
                        $paymentId,
                        [
                            'booking_id'     => $bookingId,
                            'booking_status' => $booking['status'],
                            'event_id'       => $eventId,
                            'reason'         => $refundReason,
                            'refund_amount'  => $refundAmount,
                            'payment_status' => $paymentStatus,
                        ],
                        $this->pdo
                    );

                    $this->pdo->commit();
                    return $this->formatCallbackResponse($payment, $booking, false, 'auto_refunded', $refundAmount);
                }

                if (in_array($payment['payment_type'], ['deposit', 'full'], true)
                    && $booking['status'] === BookingStateMachine::STATUS_PENDING) {
                    $hostHours = (int) ($_ENV['HOST_RESPONSE_HOURS'] ?? 24);
                    $paidDt = new DateTimeImmutable($nowStr);
                    $hostExpiry = $paidDt->modify("+{$hostHours} hours");
                    $startDt = new DateTimeImmutable((string) $booking['start_time']);
                    $finalExpiry = $hostExpiry < $startDt ? $hostExpiry : $startDt;
                    $newExpiresAt = $finalExpiry->format('Y-m-d H:i:s');
                    $this->bookingRepo->updateBookingExpiresAt($bookingId, $newExpiresAt, $this->pdo);
                    $booking['expires_at'] = $newExpiresAt;
                }

                $paymentStatus = $this->bookingService->syncBookingPaymentStatus($bookingId, (int) round((float) $booking['total_amount']), $this->pdo);
                $booking['payment_status'] = $paymentStatus;
                if ($booking['status'] === BookingStateMachine::STATUS_COMPLETED) {
                    $this->hostFinanceService->settleAdditionalCompletedPayment(
                        (int) $booking['host_id'],
                        (int) $booking['studio_id'],
                        $bookingId,
                        $paymentId,
                        null,
                        $this->pdo
                    );
                }

                $this->bookingRepo->insertAuditLog(
                    null,
                    'payment_callback_succeeded',
                    'payments',
                    $paymentId,
                    [
                        'booking_id'     => $bookingId,
                        'event_id'       => $eventId,
                        'amount'         => $storedAmount,
                        'payment_status' => $paymentStatus,
                    ],
                    $this->pdo
                );

                $this->pdo->commit();
                return $this->formatCallbackResponse($payment, $booking, false, 'settled_to_pending_balance', 0);
            } catch (Throwable $e) {
                if ($this->pdo->inTransaction()) {
                    $this->pdo->rollBack();
                }
                throw $e;
            }
        });
    }

    /**
     * @template T
     * @param callable(): T $operation
     * @return T
     */
    private function runWithDeadlockRetry(callable $operation): mixed
    {
        $attempts = 0;
        $maxAttempts = 2;
        while (true) {
            $attempts++;
            try {
                return $operation();
            } catch (PDOException $e) {
                if ($this->pdo->inTransaction()) {
                    $this->pdo->rollBack();
                }
                $errCode = (int) ($e->errorInfo[1] ?? $e->getCode());
                if (in_array($errCode, [1205, 1213], true) && $attempts < $maxAttempts) {
                    usleep(50000);
                    continue;
                }
                if (in_array($errCode, [1205, 1213], true)) {
                    throw new ApiException(500, 'concurrency_timeout', 'Không thể hoàn tất thanh toán do xung đột tài nguyên, vui lòng thử lại');
                }
                throw $e;
            }
        }
    }

    private function formatPaymentResponse(array $payment, array $booking, bool $idempotentReplay): array
    {
        $bookingId = (int) $booking['booking_id'];
        $totalAmount = (int) round((float) $booking['total_amount']);
        $paidTotal = 0;
        foreach ($this->bookingRepo->getSuccessfulPayments($bookingId, $this->pdo) as $row) {
            $paidTotal += (int) round((float) $row['amount']);
        }

        return [
            'payment_id'         => (int) $payment['payment_id'],
            'booking_id'         => $bookingId,
            'booking_code'       => $booking['booking_code'],
            'booking_status'     => $booking['status'],
            'payment_status'     => $booking['payment_status'] ?? PaymentLifecycle::STATUS_UNPAID,
            'payment_type'       => $payment['payment_type'],
            'payment_method'     => $payment['payment_method'],
            'amount'             => (int) round((float) $payment['amount']),
            'paid_total'         => $paidTotal,
            'remaining_amount'   => max(0, $totalAmount - $paidTotal),
            'status'             => $payment['status'],
            'failure_reason'     => $payment['failure_reason'] ?? null,
            'transaction_code'   => $payment['transaction_code'],
            'paid_at'            => $payment['paid_at'],
            'expires_at'         => $booking['expires_at'] ?? null,
            'payment_expires_at' => $payment['expires_at'] ?? null,
            'idempotent_replay'  => $idempotentReplay,
        ];
    }

    private function formatCallbackResponse(
        array $payment,
        array $booking,
        bool $idempotentReplay,
        ?string $recoveryAction,
        int $refundAmount
    ): array {
        return [
            'payment_id'            => (int) $payment['payment_id'],
            'transaction_code'      => $payment['transaction_code'],
            'payment_record_status' => $payment['status'],
            'failure_reason'        => $payment['failure_reason'] ?? null,
            'booking_id'            => (int) $booking['booking_id'],
            'booking_code'          => $booking['booking_code'],
            'booking_status'        => $booking['status'],
            'payment_status'        => $booking['payment_status'] ?? PaymentLifecycle::STATUS_UNPAID,
            'recovery_action'       => $recoveryAction,
            'refund_amount'         => $refundAmount,
            'idempotent_replay'     => $idempotentReplay,
        ];
    }

    private function assertSandboxEnabled(): void
    {
        $flag = $_ENV['PAYMENT_SANDBOX_ENABLED'] ?? getenv('PAYMENT_SANDBOX_ENABLED');
        if (is_string($flag) && trim($flag) !== '') {
            if (in_array(strtolower(trim($flag)), ['1', 'true', 'yes', 'on'], true)) {
                return;
            }
            throw new ApiException(503, 'payment_gateway_unavailable', 'Cổng thanh toán thực chưa được kích hoạt trên môi trường này');
        }
        $env = $_ENV['APP_ENV'] ?? getenv('APP_ENV') ?: 'dev';
        if (!in_array($env, ['dev', 'test', 'local'], true)) {
            throw new ApiException(503, 'payment_gateway_unavailable', 'Cổng thanh toán thực chưa được kích hoạt trên môi trường này');
        }
    }

    private function verifyOptionalWebhookSignature(array $payload, ?string $signatureHeader): void
    {
        $secret = $_ENV['PAYMENT_WEBHOOK_SECRET'] ?? getenv('PAYMENT_WEBHOOK_SECRET') ?: '';
        $env = $_ENV['APP_ENV'] ?? getenv('APP_ENV') ?: 'dev';
        if ($secret === '') {
            if ($env === 'production') {
                throw new ApiException(503, 'webhook_not_configured', 'PAYMENT_WEBHOOK_SECRET chưa được cấu hình cho callback thanh toán');
            }
            return;
        }
        $expected = hash_hmac('sha256', json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), $secret);
        if ($signatureHeader === null || !hash_equals($expected, trim($signatureHeader))) {
            throw new ApiException(401, 'invalid_signature', 'Chữ ký callback thanh toán không hợp lệ');
        }
    }

    private function normalizeOptionalIdempotencyKey(?string $raw): ?string
    {
        if ($raw === null) {
            return null;
        }
        $trimmed = trim($raw);
        if ($trimmed === '') {
            return null;
        }
        if (preg_match('/^[A-Za-z0-9_.:-]{8,100}$/', $trimmed) !== 1) {
            throw new ApiException(400, 'invalid_idempotency_key', 'Idempotency-Key phải gồm 8-100 ký tự hợp lệ');
        }
        return $trimmed;
    }
}
