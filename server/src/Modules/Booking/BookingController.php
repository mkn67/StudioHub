<?php

declare(strict_types=1);

namespace App\Modules\Booking;

use App\Core\ApiResponse;
use App\Core\Db;
use App\Core\Request;
use App\Modules\Auth\JwtService;
use App\Modules\Auth\TokenRevocationRepository;
use App\Modules\Booking\AvailabilityService;
use App\Modules\Booking\BookingService;
use App\Modules\Booking\PaymentService;

class BookingController
{
    private AvailabilityService $availabilityService;
    private BookingService $bookingService;
    private PaymentService $paymentService;

    public function __construct(
        ?AvailabilityService $availabilityService = null,
        ?BookingService $bookingService = null,
        ?PaymentService $paymentService = null
    ) {
        $this->availabilityService = $availabilityService ?? new AvailabilityService();
        $this->bookingService = $bookingService ?? new BookingService();
        $this->paymentService = $paymentService ?? new PaymentService();
    }

    /**
     * POST /api/bookings/check-availability
     * Public endpoint to check room & equipment availability and preview pricing
     */
    public function checkAvailability(Request $request): void
    {
        $body = $request->json();
        $optionalCustomerId = $this->resolveOptionalCustomerId($request);
        $result = $this->availabilityService->evaluate($body, false, null, $optionalCustomerId);

        ApiResponse::ok([
            'available'  => true,
            'room'       => [
                'room_id'   => (int) $result['room']['room_id'],
                'name'      => $result['room']['name'],
                'capacity'  => (int) $result['room']['capacity'],
            ],
            'start_time' => $result['start_time'],
            'end_time'   => $result['end_time'],
            'busy_start' => $result['busy_start'],
            'busy_end'   => $result['busy_end'],
            'policy'     => [
                'open_hour' => (int) $result['policy']['open_hour'],
                'close_hour' => (int) $result['policy']['close_hour'],
                'buffer_minutes' => (int) $result['policy']['buffer_minutes'],
                'minimum_advance_minutes' => (int) $result['policy']['minimum_advance_minutes'],
                'deposit_percent' => (float) $result['policy']['deposit_percent'],
                'cancel_hours' => (int) $result['policy']['cancel_hours'],
                'change_hours' => (int) $result['policy']['change_hours'],
                'overtime_per_30m' => (int) $result['policy']['overtime_per_30m'],
                'refund_tiers' => array_values($result['policy']['refund_tiers']),
            ],
            'pricing'           => $result['pricing'],
            'eligible_benefits' => $result['eligible_benefits'] ?? null,
        ], 'Phòng và thiết bị khả dụng');
    }

    private function resolveOptionalCustomerId(Request $request): ?int
    {
        $token = $request->bearerToken();
        if ($token === null || trim($token) === '') {
            return null;
        }
        try {
            $claims = (new JwtService())->verify($token);
            $userId = (int) ($claims['sub'] ?? 0);
            $jti = $claims['jti'] ?? '';
            if ($userId <= 0 || !is_string($jti) || $jti === '' || (new TokenRevocationRepository())->isRevoked($jti)) {
                return null;
            }
            $stmt = Db::getConnection()->prepare("SELECT u.user_id FROM users u JOIN roles r ON r.role_id = u.role_id WHERE u.user_id = ? AND u.status = 'active' AND r.role_name = 'customer'");
            $stmt->execute([$userId]);
            $id = $stmt->fetchColumn();
            return $id !== false ? (int) $id : null;
        } catch (\Throwable) {
            return null;
        }
    }

    /**
     * POST /api/bookings
     * Customer authenticated endpoint to create a booking
     */
    public function create(Request $request): void
    {
        $body = $request->json();
        $user = $request->getAttribute('user');

        $result = $this->bookingService->create($body, $user, $request->header('idempotency-key'));

        if (!empty($result['idempotent_replay'])) {
            ApiResponse::ok($result, 'Đơn đặt phòng đã được tạo trước đó');
            return;
        }

        ApiResponse::created($result, 'Đặt phòng thành công');
    }

    /**
     * GET /api/bookings
     * Authenticated endpoint (customer or host) to list bookings
     */
    public function index(Request $request): void
    {
        $query = $request->query();
        $user = $request->getAttribute('user');

        $result = $this->bookingService->listBookings($query, $user);

        ApiResponse::ok($result, 'Lấy danh sách đơn đặt phòng thành công');
    }

    /**
     * GET /api/bookings/{id}
     * Authenticated endpoint to view a single booking's details
     */
    public function show(Request $request, array $vars = []): void
    {
        $id = (int) ($vars['id'] ?? $request->param('id') ?? 0);
        $user = $request->getAttribute('user');

        $result = $this->bookingService->getBookingDetail($id, $user);

        ApiResponse::ok($result, 'Lấy chi tiết đơn đặt phòng thành công');
    }

    /**
     * PATCH /api/bookings/{id}/status
     * Host authenticated endpoint to change booking status
     */
    public function updateStatus(Request $request, array $vars = []): void
    {
        $id = (int) ($vars['id'] ?? $request->param('id') ?? 0);
        $body = $request->json();
        $user = $request->getAttribute('user');

        $status = trim((string) ($body['status'] ?? ''));
        $overtimeMinutes = (int) ($body['overtime_minutes'] ?? 0);
        $result = $this->bookingService->updateStatus($id, $status, $user, $overtimeMinutes);

        ApiResponse::ok($result, 'Cập nhật trạng thái đơn đặt phòng thành công');
    }

    /**
     * POST /api/bookings/{id}/reschedule
     * Customer authenticated endpoint to reschedule booking once before deadline
     */
    public function reschedule(Request $request, array $vars = []): void
    {
        $id = (int) ($vars['id'] ?? $request->param('id') ?? 0);
        $body = $request->json();
        $user = $request->getAttribute('user');

        $result = $this->bookingService->reschedule($id, $body, $user);

        ApiResponse::ok($result, 'Đổi lịch đơn đặt phòng thành công');
    }

    /**
     * POST /api/bookings/{id}/cancel
     * Customer authenticated endpoint to cancel booking
     */
    public function cancel(Request $request, array $vars = []): void
    {
        $id = (int) ($vars['id'] ?? $request->param('id') ?? 0);
        $user = $request->getAttribute('user');

        $result = $this->bookingService->cancelByCustomer($id, $user);

        ApiResponse::ok($result, 'Hủy đơn đặt phòng thành công');
    }

    /**
     * POST /api/bookings/{id}/payments
     * Customer authenticated endpoint to simulate payment
     */
    public function pay(Request $request, array $vars = []): void
    {
        $id = (int) ($vars['id'] ?? $request->param('id') ?? 0);
        $body = $request->json();
        $user = $request->getAttribute('user');
        $idempotencyKey = $request->header('idempotency-key');

        $result = $this->paymentService->processSandboxPayment($id, $body, $user, $idempotencyKey);

        if (!empty($result['idempotent_replay'])) {
            ApiResponse::ok($result, 'Giao dịch thanh toán đã được ghi nhận trước đó');
            return;
        }

        $message = ($result['status'] ?? '') === 'pending'
            ? 'Giao dịch thanh toán đang chờ xác nhận'
            : (($result['status'] ?? '') === 'failed' ? 'Thanh toán mô phỏng thất bại' : 'Thanh toán thành công');
        ApiResponse::created($result, $message);
    }

    /**
     * POST /api/bookings/{id}/refunds
     * Host/Admin manual full or partial refund simulation
     */
    public function refund(Request $request, array $vars = []): void
    {
        $id = (int) ($vars['id'] ?? $request->param('id') ?? 0);
        $body = $request->json();
        $user = $request->getAttribute('user');
        $idempotencyKey = $request->header('idempotency-key');

        $result = $this->bookingService->manualRefund($id, $body, $user, $idempotencyKey);

        if (!empty($result['idempotent_replay'])) {
            ApiResponse::ok($result, 'Giao dịch hoàn tiền đã được xử lý trước đó');
            return;
        }

        ApiResponse::created($result, 'Hoàn tiền thành công');
    }

    /**
     * POST /api/payments/sandbox/callback
     * Sandbox webhook/callback endpoint with idempotency & late-payment recovery
     */
    public function sandboxCallback(Request $request): void
    {
        $body = $request->json();
        $signature = $request->header('x-payment-signature');
        $idempotencyKey = $request->header('idempotency-key');

        $result = $this->paymentService->handleSandboxCallback($body, $signature, $idempotencyKey);
        ApiResponse::ok($result, !empty($result['idempotent_replay']) ? 'Callback đã được xử lý trước đó' : 'Đã xử lý callback thanh toán');
    }
}
