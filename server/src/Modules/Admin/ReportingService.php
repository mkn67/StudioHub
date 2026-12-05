<?php

declare(strict_types=1);

namespace App\Modules\Admin;

use App\Core\Db;
use App\Exceptions\ApiException;
use App\Modules\Finance\HostFinanceRepository;
use App\Modules\Finance\HostFinanceService;
use PDO;

/**
 * Centralized financial & operational reporting service used consistently by
 * Host/Admin Overview, Reports, Printable Revenue Reports, and Phase 5 AI Analytics.
 */
final class ReportingService
{
    private PDO $pdo;
    private StatsService $statsService;
    private HostFinanceRepository $financeRepo;
    private HostFinanceService $financeService;

    public function __construct(
        ?PDO $pdo = null,
        ?StatsService $statsService = null,
        ?HostFinanceRepository $financeRepo = null,
        ?HostFinanceService $financeService = null
    ) {
        $this->pdo = $pdo ?? Db::getConnection();
        $this->statsService = $statsService ?? new StatsService($this->pdo);
        $this->financeRepo = $financeRepo ?? new HostFinanceRepository($this->pdo);
        $this->financeService = $financeService ?? new HostFinanceService($this->financeRepo, $this->pdo);
    }

    /**
     * Resolve authoritative period, supporting preset names in Asia/Ho_Chi_Minh as well as from/to dates.
     */
    public function resolvePeriod(array $query): array
    {
        $preset = isset($query['preset']) ? trim((string) $query['preset']) : '';
        if ($preset !== '' && !isset($query['from']) && !isset($query['to'])) {
            $today = date('Y-m-d');
            [$from, $to] = match ($preset) {
                'today' => [$today, date('Y-m-d', strtotime($today . ' +1 day'))],
                '7d', '7' => [date('Y-m-d', strtotime($today . ' -6 days')), date('Y-m-d', strtotime($today . ' +1 day'))],
                '30d', '30' => [date('Y-m-d', strtotime($today . ' -29 days')), date('Y-m-d', strtotime($today . ' +1 day'))],
                'this_month', 'month' => [date('Y-m-01'), date('Y-m-01', strtotime(date('Y-m-01') . ' +1 month'))],
                'last_month' => [date('Y-m-01', strtotime(date('Y-m-01') . ' -1 month')), date('Y-m-01')],
                'this_week', 'week' => [
                    date('Y-m-d', strtotime('monday this week')),
                    date('Y-m-d', strtotime('monday this week +7 days')),
                ],
                default => throw new ApiException(400, 'invalid_preset', 'Kỳ báo cáo gợi ý không hợp lệ'),
            };
            return $this->statsService->resolvePeriod(['from' => $from, 'to' => $to]);
        }

        return $this->statsService->resolvePeriod($query);
    }

    /**
     * Host operational overview: "What is happening now and what requires attention?"
     */
    public function getHostOverview(int $hostId): array
    {
        $today = date('Y-m-d');
        $todayStart = $today . ' 00:00:00';
        $tomorrowStart = date('Y-m-d', strtotime($today . ' +1 day')) . ' 00:00:00';
        $monthFrom = date('Y-m-01');
        $monthTo = date('Y-m-01', strtotime($monthFrom . ' +1 month'));

        $statistics = $this->statsService->getHostStatistics($hostId, ['from' => $monthFrom, 'to' => $monthTo]);

        $countsStmt = $this->pdo->prepare(
            "SELECT "
            . "SUM(CASE WHEN b.start_time >= ? AND b.start_time < ? AND b.status IN ('pending', 'confirmed', 'checked_in', 'completed') THEN 1 ELSE 0 END) AS today_bookings_count, "
            . "SUM(CASE WHEN (b.status = 'pending' AND (b.expires_at IS NULL OR b.expires_at > NOW())) THEN 1 ELSE 0 END) AS awaiting_confirmation_count, "
            . "SUM(CASE WHEN b.status = 'confirmed' AND b.start_time >= ? THEN 1 ELSE 0 END) AS awaiting_checkin_count, "
            . "SUM(CASE WHEN b.status = 'checked_in' THEN 1 ELSE 0 END) AS checked_in_count, "
            . "SUM(CASE WHEN b.start_time >= NOW() AND (b.status IN ('confirmed', 'checked_in') OR (b.status = 'pending' AND b.expires_at > NOW())) THEN 1 ELSE 0 END) AS upcoming_bookings_count "
            . "FROM bookings b "
            . "JOIN rooms r ON r.room_id = b.room_id "
            . "JOIN studios s ON s.studio_id = r.studio_id "
            . "WHERE s.host_id = ?"
        );
        $countsStmt->execute([$todayStart, $tomorrowStart, $todayStart, $hostId]);
        $ops = $countsStmt->fetch(PDO::FETCH_ASSOC) ?: [];

        $roomCountsStmt = $this->pdo->prepare(
            "SELECT "
            . "COUNT(DISTINCT CASE WHEN s.status = 'active' THEN s.studio_id END) AS active_studios, "
            . "COUNT(DISTINCT CASE WHEN s.status = 'active' AND r.status = 'active' THEN r.room_id END) AS active_rooms, "
            . "COUNT(DISTINCT CASE WHEN s.status = 'active' AND r.status = 'active' AND r.review_status = 'approved' THEN r.room_id END) AS published_rooms, "
            . "COUNT(DISTINCT CASE WHEN r.review_status = 'pending_review' THEN r.room_id END) AS pending_review_rooms "
            . "FROM studios s LEFT JOIN rooms r ON r.studio_id = s.studio_id "
            . "WHERE s.host_id = ?"
        );
        $roomCountsStmt->execute([$hostId]);
        $roomOps = $roomCountsStmt->fetch(PDO::FETCH_ASSOC) ?: [];

        $todayStmt = $this->pdo->prepare(
            "SELECT b.booking_id, b.booking_code, b.room_id, r.name AS room_name, s.name AS studio_name, "
            . "b.customer_name, b.start_time, b.end_time, b.status, b.payment_status, CAST(ROUND(b.total_amount) AS SIGNED) AS total_amount "
            . "FROM bookings b "
            . "JOIN rooms r ON r.room_id = b.room_id "
            . "JOIN studios s ON s.studio_id = r.studio_id "
            . "WHERE s.host_id = ? AND b.start_time >= ? AND b.start_time < ? "
            . "AND ((b.status = 'pending' AND b.expires_at > NOW()) OR b.status IN ('confirmed', 'checked_in', 'completed')) "
            . "ORDER BY b.start_time ASC LIMIT 10"
        );
        $todayStmt->execute([$hostId, $todayStart, $tomorrowStart]);
        $todayBookings = $todayStmt->fetchAll(PDO::FETCH_ASSOC);

        $upcomingStmt = $this->pdo->prepare(
            "SELECT b.booking_id, b.booking_code, b.room_id, r.name AS room_name, s.name AS studio_name, "
            . "b.customer_name, b.start_time, b.end_time, b.status, b.payment_status, CAST(ROUND(b.total_amount) AS SIGNED) AS total_amount "
            . "FROM bookings b "
            . "JOIN rooms r ON r.room_id = b.room_id "
            . "JOIN studios s ON s.studio_id = r.studio_id "
            . "WHERE s.host_id = ? AND ((b.status = 'pending' AND b.expires_at > NOW()) OR b.status IN ('confirmed','checked_in')) "
            . "AND b.start_time >= NOW() ORDER BY b.start_time ASC LIMIT 10"
        );
        $upcomingStmt->execute([$hostId]);
        $upcomingBookings = $upcomingStmt->fetchAll(PDO::FETCH_ASSOC);

        $attentionStmt = $this->pdo->prepare(
            "SELECT b.booking_id, b.booking_code, b.room_id, r.name AS room_name, b.start_time, b.end_time, "
            . "b.status, b.payment_status, CAST(ROUND(b.total_amount) AS SIGNED) AS total_amount "
            . "FROM bookings b "
            . "JOIN rooms r ON r.room_id = b.room_id "
            . "JOIN studios s ON s.studio_id = r.studio_id "
            . "WHERE s.host_id = ? AND ((b.status = 'pending' AND b.expires_at > NOW()) OR b.status = 'checked_in') "
            . "ORDER BY b.start_time ASC LIMIT 10"
        );
        $attentionStmt->execute([$hostId]);
        $attentionBookings = $attentionStmt->fetchAll(PDO::FETCH_ASSOC);

        $recentStmt = $this->pdo->prepare(
            "SELECT b.booking_id, b.booking_code, r.name AS room_name, b.status, b.payment_status, "
            . "b.start_time, b.updated_at, CAST(ROUND(b.total_amount) AS SIGNED) AS total_amount "
            . "FROM bookings b "
            . "JOIN rooms r ON r.room_id = b.room_id "
            . "JOIN studios s ON s.studio_id = r.studio_id "
            . "WHERE s.host_id = ? ORDER BY b.updated_at DESC, b.booking_id DESC LIMIT 8"
        );
        $recentStmt->execute([$hostId]);
        $recentActivity = $recentStmt->fetchAll(PDO::FETCH_ASSOC);

        $financeSummary = $this->financeService->getHostSummary($hostId);
        $monthReport = $this->getFinancialReport($hostId, ['from' => $monthFrom, 'to' => $monthTo]);

        return [
            'as_of'                     => date('Y-m-d H:i:s'),
            'timezone'                  => 'Asia/Ho_Chi_Minh',
            'today_bookings_count'      => (int) ($ops['today_bookings_count'] ?? 0),
            'upcoming_bookings_count'   => (int) ($ops['upcoming_bookings_count'] ?? 0),
            'awaiting_confirmation_count' => (int) ($ops['awaiting_confirmation_count'] ?? 0),
            'awaiting_checkin_count'    => (int) ($ops['awaiting_checkin_count'] ?? 0),
            'checked_in_count'          => (int) ($ops['checked_in_count'] ?? 0),
            'active_studios'            => (int) ($roomOps['active_studios'] ?? 0),
            'active_rooms'              => (int) ($roomOps['active_rooms'] ?? 0),
            'published_rooms'           => (int) ($roomOps['published_rooms'] ?? 0),
            'pending_review_rooms'      => (int) ($roomOps['pending_review_rooms'] ?? 0),
            'pending_settlement'        => (int) $financeSummary['pending_balance'],
            'available_balance'         => (int) $financeSummary['available_balance'],
            'unresolved_bookings_count' => count($financeSummary['unresolved_bookings'] ?? []),
            'current_period'            => [
                'from'                  => $monthFrom,
                'to'                    => $monthTo,
                'total_bookings'        => $monthReport['bookings']['total'],
                'successful_payments'   => $monthReport['financials']['successful_payments'],
                'successful_refunds'    => $monthReport['financials']['successful_refunds'],
                'net_customer_payments' => $monthReport['financials']['net_customer_payments'],
                'host_realized_revenue' => $monthReport['financials']['host_realized_revenue'],
            ],
            'today_bookings'            => $todayBookings,
            'upcoming_bookings'         => $upcomingBookings,
            'attention_bookings'        => $attentionBookings,
            'recent_activity'           => $recentActivity,
            'statistics'                => $statistics,
        ];
    }

    /**
     * Admin operational overview: platform health, pending moderation/reconciliation queues & recent activity.
     */
    public function getAdminOverview(): array
    {
        $today = date('Y-m-d');
        $todayStart = $today . ' 00:00:00';
        $tomorrowStart = date('Y-m-d', strtotime($today . ' +1 day')) . ' 00:00:00';
        $monthFrom = date('Y-m-01');
        $monthTo = date('Y-m-01', strtotime($monthFrom . ' +1 month'));

        $usersRow = $this->pdo->query(
            "SELECT "
            . "SUM(CASE WHEN r.role_name = 'customer' AND u.status = 'active' THEN 1 ELSE 0 END) AS active_customers, "
            . "SUM(CASE WHEN r.role_name = 'host' AND u.status = 'active' THEN 1 ELSE 0 END) AS active_hosts, "
            . "SUM(CASE WHEN u.status = 'locked' THEN 1 ELSE 0 END) AS locked_accounts, "
            . "SUM(CASE WHEN u.status = 'deactivated' THEN 1 ELSE 0 END) AS deactivated_accounts "
            . "FROM users u JOIN roles r ON r.role_id = u.role_id"
        )->fetch(PDO::FETCH_ASSOC) ?: [];

        $catalogRow = $this->pdo->query(
            "SELECT "
            . "(SELECT COUNT(*) FROM studios WHERE status = 'active') AS published_studios, "
            . "(SELECT COUNT(*) FROM rooms r JOIN studios s ON s.studio_id = r.studio_id WHERE s.status = 'active' AND r.status = 'active' AND r.review_status = 'approved') AS published_rooms, "
            . "(SELECT COUNT(*) FROM rooms WHERE review_status = 'pending_review') AS pending_room_reviews"
        )->fetch(PDO::FETCH_ASSOC) ?: [];

        $todayBookingsStmt = $this->pdo->prepare(
            "SELECT COUNT(*) FROM bookings WHERE start_time >= ? AND start_time < ? AND status <> 'expired'"
        );
        $todayBookingsStmt->execute([$todayStart, $tomorrowStart]);
        $todayBookingsCount = (int) $todayBookingsStmt->fetchColumn();

        $pendingApps = (int) $this->pdo->query("SELECT COUNT(*) FROM host_applications WHERE status = 'pending'")->fetchColumn();
        $pendingRefundExceptions = (int) $this->pdo->query("SELECT COUNT(*) FROM booking_refunds WHERE status IN ('pending', 'failed')")->fetchColumn();
        $pendingIdVerifications = (int) $this->pdo->query("SELECT COUNT(*) FROM identity_verifications WHERE status = 'pending'")->fetchColumn();
        $pendingLegalProfiles = (int) $this->pdo->query("SELECT COUNT(*) FROM host_legal_profiles WHERE status IN ('pending', 'submitted')")->fetchColumn();

        $auditStmt = $this->pdo->query(
            "SELECT a.log_id, a.action, a.entity_type, a.entity_id, a.created_at, u.full_name AS actor_name "
            . "FROM audit_logs a LEFT JOIN users u ON u.user_id = a.user_id "
            . "ORDER BY a.log_id DESC LIMIT 8"
        );
        $recentActivity = $auditStmt->fetchAll(PDO::FETCH_ASSOC);

        $monthReport = $this->getFinancialReport(null, ['from' => $monthFrom, 'to' => $monthTo]);

        return [
            'as_of'                => date('Y-m-d H:i:s'),
            'timezone'             => 'Asia/Ho_Chi_Minh',
            'active_customers'     => (int) ($usersRow['active_customers'] ?? 0),
            'active_hosts'         => (int) ($usersRow['active_hosts'] ?? 0),
            'locked_accounts'      => (int) ($usersRow['locked_accounts'] ?? 0),
            'deactivated_accounts' => (int) ($usersRow['deactivated_accounts'] ?? 0),
            'published_studios'    => (int) ($catalogRow['published_studios'] ?? 0),
            'published_rooms'      => (int) ($catalogRow['published_rooms'] ?? 0),
            'today_bookings_count' => $todayBookingsCount,
            'pending_actions'      => [
                'host_applications'      => $pendingApps,
                'room_reviews'           => (int) ($catalogRow['pending_room_reviews'] ?? 0),
                'refund_exceptions'      => $pendingRefundExceptions,
                'identity_verifications' => $pendingIdVerifications,
                'legal_profiles'         => $pendingLegalProfiles,
                'total'                  => $pendingApps + (int) ($catalogRow['pending_room_reviews'] ?? 0) + $pendingRefundExceptions + $pendingIdVerifications + $pendingLegalProfiles,
            ],
            'current_period'       => [
                'from'                  => $monthFrom,
                'to'                    => $monthTo,
                'total_bookings'        => $monthReport['bookings']['total'],
                'completed_bookings'    => $monthReport['bookings']['completed'],
                'successful_payments'   => $monthReport['financials']['successful_payments'],
                'successful_refunds'    => $monthReport['financials']['successful_refunds'],
                'net_customer_payments' => $monthReport['financials']['net_customer_payments'],
                'host_realized_revenue' => $monthReport['financials']['host_realized_revenue'],
                'pending_settlement'    => $monthReport['financials']['pending_settlement'],
            ],
            'recent_activity'      => $recentActivity,
        ];
    }

    /**
     * Authoritative financial & operational report across a selected period [from, to) in Asia/Ho_Chi_Minh.
     *
     * @param int|null $hostId Non-null enforces strict Host ownership scope.
     */
    public function getFinancialReport(?int $hostId, array $query): array
    {
        $period = $this->resolvePeriod($query);
        $scope = $this->resolveScope($hostId, $query);

        $current = $this->computeWindowMetrics($period['from_dt'], $period['to_dt'], $period['days'], $scope);

        $prevTo = $period['from'];
        $prevFrom = date('Y-m-d', strtotime($period['from'] . ' -' . $period['days'] . ' days'));
        $previous = $this->computeWindowMetrics($prevFrom . ' 00:00:00', $prevTo . ' 00:00:00', $period['days'], $scope);

        $accountSnapshot = $this->fetchFinancialAccountSnapshot($scope);
        $current['financials']['pending_settlement'] = $accountSnapshot['pending_settlement'];
        $current['financials']['available_balance'] = $accountSnapshot['available_balance'];
        $current['financials']['account_total_revenue'] = $accountSnapshot['account_total_revenue'];
        $current['financials']['account_total_refunded'] = $accountSnapshot['account_total_refunded'];
        $current['financials']['unresolved_bookings_count'] = $accountSnapshot['unresolved_bookings_count'];

        $dailySeries = $this->fetchDailySeries($period['from_dt'], $period['to_dt'], $scope);
        $roomPerformance = $this->fetchRoomPerformance($period['from_dt'], $period['to_dt'], $period['days'], $scope);
        $studioPerformance = $this->fetchStudioPerformance($period['from_dt'], $period['to_dt'], $scope);
        $hostPerformance = $scope['is_admin']
            ? $this->fetchHostPerformance($period['from_dt'], $period['to_dt'], $scope)
            : [];

        return [
            'timezone'              => 'Asia/Ho_Chi_Minh',
            'generated_at'          => date('Y-m-d H:i:s'),
            'scope'                 => [
                'role'        => $scope['is_admin'] ? 'admin' : 'host',
                'host_id'     => $scope['filter_host_id'],
                'studio_id'   => $scope['filter_studio_id'],
                'host_name'   => $scope['host_name'],
                'studio_name' => $scope['studio_name'],
                'label'       => $scope['label'],
            ],
            'period'                => [
                'from' => $period['from'],
                'to'   => $period['to'],
                'days' => $period['days'],
            ],
            'previous_period'       => [
                'from' => $prevFrom,
                'to'   => $prevTo,
                'days' => $period['days'],
            ],
            'timestamp_definitions' => [
                'bookings'          => 'Tính theo thời gian bắt đầu ca thuê (bookings.start_time), loại trừ trạng thái expired cho tổng đơn đặt.',
                'completed_revenue' => 'Tính theo thời điểm hoàn tất đơn (bookings.completed_at) của đơn có trạng thái completed.',
                'payments'          => 'Tính theo thời điểm giao dịch thanh toán thành công (COALESCE(payments.paid_at, payments.created_at)).',
                'refunds'           => 'Tính theo thời điểm tạo giao dịch hoàn tiền thành công (booking_refunds.created_at).',
                'settlement'        => 'Tính theo thời điểm ghi sổ cái tài chính Host (host_financial_transactions.created_at).',
            ],
            'bookings'              => $current['bookings'],
            'financials'            => $current['financials'],
            'occupancy'             => $current['occupancy'],
            'comparison'            => [
                'previous'              => [
                    'total_bookings'        => $previous['bookings']['total'],
                    'completed_bookings'    => $previous['bookings']['completed'],
                    'successful_payments'   => $previous['financials']['successful_payments'],
                    'successful_refunds'    => $previous['financials']['successful_refunds'],
                    'net_customer_payments' => $previous['financials']['net_customer_payments'],
                    'host_realized_revenue' => $previous['financials']['host_realized_revenue'],
                ],
                'bookings_change_pct'   => self::percentageChange($current['bookings']['total'], $previous['bookings']['total']),
                'completed_change_pct'  => self::percentageChange($current['bookings']['completed'], $previous['bookings']['completed']),
                'payments_change_pct'   => self::percentageChange($current['financials']['successful_payments'], $previous['financials']['successful_payments']),
                'net_cash_change_pct'   => self::percentageChange($current['financials']['net_customer_payments'], $previous['financials']['net_customer_payments']),
                'realized_change_pct'   => self::percentageChange($current['financials']['host_realized_revenue'], $previous['financials']['host_realized_revenue']),
            ],
            'daily_series'          => $dailySeries,
            'room_performance'      => $roomPerformance,
            'studio_performance'    => $studioPerformance,
            'host_performance'      => $hostPerformance,
        ];
    }

    public function getDailySeriesForEndpoint(?int $hostId, array $query): array
    {
        $period = $this->resolvePeriod($query);
        $scope = $this->resolveScope($hostId, $query);
        $series = $this->fetchDailySeries($period['from_dt'], $period['to_dt'], $scope);

        return [
            'period' => ['from' => $period['from'], 'to' => $period['to']],
            'series' => $series,
        ];
    }

    /**
     * Pure percentage comparison helper: NEVER fabricates percentage growth when previous period is 0.
     */
    public static function percentageChange(int|float $current, int|float $previous): ?float
    {
        if ((float) $previous <= 0.0) {
            return null;
        }
        return round((((float) $current - (float) $previous) / (float) $previous) * 100, 1);
    }

    private function resolveScope(?int $hostId, array $query): array
    {
        $requestedStudioId = isset($query['studio_id']) && trim((string) $query['studio_id']) !== ''
            ? (int) $query['studio_id']
            : null;
        $requestedHostId = isset($query['host_id']) && trim((string) $query['host_id']) !== ''
            ? (int) $query['host_id']
            : null;

        $isAdmin = ($hostId === null);
        $filterHostId = $isAdmin ? $requestedHostId : $hostId;
        $filterStudioId = $requestedStudioId !== null && $requestedStudioId > 0 ? $requestedStudioId : null;

        if ($requestedStudioId !== null && $requestedStudioId <= 0) {
            throw new ApiException(400, 'invalid_studio_id', 'studio_id không hợp lệ');
        }
        if ($isAdmin && $requestedHostId !== null && $requestedHostId <= 0) {
            throw new ApiException(400, 'invalid_host_id', 'host_id không hợp lệ');
        }

        $studioName = null;
        $hostName = null;

        if ($filterStudioId !== null) {
            $stmt = $this->pdo->prepare(
                'SELECT s.studio_id, s.host_id, s.name AS studio_name, u.full_name AS host_name '
                . 'FROM studios s JOIN users u ON u.user_id = s.host_id WHERE s.studio_id = ?'
            );
            $stmt->execute([$filterStudioId]);
            $studio = $stmt->fetch(PDO::FETCH_ASSOC);
            if (!$studio) {
                throw new ApiException(404, 'studio_not_found', 'Không tìm thấy Studio yêu cầu');
            }
            if (!$isAdmin && (int) $studio['host_id'] !== $hostId) {
                throw new ApiException(403, 'forbidden', 'Bạn không có quyền xem báo cáo của Studio này');
            }
            if ($isAdmin && $filterHostId !== null && (int) $studio['host_id'] !== $filterHostId) {
                throw new ApiException(400, 'studio_host_mismatch', 'Studio được chọn không thuộc Chủ Studio đang lọc');
            }
            $studioName = (string) $studio['studio_name'];
            $hostName = (string) $studio['host_name'];
            $filterHostId = (int) $studio['host_id'];
        } elseif ($filterHostId !== null) {
            $stmt = $this->pdo->prepare('SELECT full_name FROM users WHERE user_id = ?');
            $stmt->execute([$filterHostId]);
            $row = $stmt->fetch(PDO::FETCH_ASSOC);
            if ($row) {
                $hostName = (string) $row['full_name'];
            }
        }

        $label = $studioName
            ?? ($hostName ? "Chủ Studio: {$hostName}" : ($isAdmin ? 'Toàn hệ thống StudioHub' : 'Tất cả Studio của bạn'));

        $whereParts = [];
        $params = [];
        if ($filterHostId !== null) {
            $whereParts[] = 's.host_id = ?';
            $params[] = $filterHostId;
        }
        if ($filterStudioId !== null) {
            $whereParts[] = 's.studio_id = ?';
            $params[] = $filterStudioId;
        }

        return [
            'is_admin'         => $isAdmin,
            'filter_host_id'   => $filterHostId,
            'filter_studio_id' => $filterStudioId,
            'host_name'        => $hostName,
            'studio_name'      => $studioName,
            'label'            => $label,
            'sql_condition'    => $whereParts ? (' AND ' . implode(' AND ', $whereParts)) : '',
            'sql_params'       => $params,
        ];
    }

    private function computeWindowMetrics(string $fromDt, string $toDt, int $days, array $scope): array
    {
        $cond = $scope['sql_condition'];
        $scopeParams = $scope['sql_params'];

        $bkStmt = $this->pdo->prepare(
            "SELECT "
            . "SUM(CASE WHEN b.status <> 'expired' THEN 1 ELSE 0 END) AS non_expired_total, "
            . "SUM(CASE WHEN b.status = 'completed' THEN 1 ELSE 0 END) AS completed_count, "
            . "SUM(CASE WHEN b.status = 'cancelled' THEN 1 ELSE 0 END) AS cancelled_count, "
            . "SUM(CASE WHEN b.status = 'pending' THEN 1 ELSE 0 END) AS pending_count, "
            . "SUM(CASE WHEN b.status = 'confirmed' THEN 1 ELSE 0 END) AS confirmed_count, "
            . "SUM(CASE WHEN b.status = 'checked_in' THEN 1 ELSE 0 END) AS checked_in_count, "
            . "SUM(CASE WHEN b.status = 'rejected' THEN 1 ELSE 0 END) AS rejected_count, "
            . "SUM(CASE WHEN b.status = 'expired' THEN 1 ELSE 0 END) AS expired_count, "
            . "COALESCE(SUM(CASE WHEN b.status NOT IN ('expired', 'rejected') THEN CASE WHEN b.original_amount > 0 THEN b.original_amount ELSE CAST(ROUND(b.total_amount + b.discount_amount) AS SIGNED) END ELSE 0 END), 0) AS original_booking_value, "
            . "COALESCE(SUM(CASE WHEN b.status NOT IN ('expired', 'rejected') AND b.discount_type = 'membership' THEN b.discount_amount ELSE 0 END), 0) AS membership_discount, "
            . "COALESCE(SUM(CASE WHEN b.status NOT IN ('expired', 'rejected') AND b.discount_type = 'host_loyalty' THEN b.discount_amount ELSE 0 END), 0) AS host_loyalty_discount, "
            . "COALESCE(SUM(CASE WHEN b.status NOT IN ('expired', 'rejected') THEN b.discount_amount ELSE 0 END), 0) AS total_discounts, "
            . "COALESCE(SUM(CASE WHEN b.status NOT IN ('expired', 'rejected') THEN CAST(ROUND(b.total_amount) AS SIGNED) ELSE 0 END), 0) AS customer_payable_amount, "
            . "COALESCE(SUM(CASE WHEN b.status <> 'expired' THEN TIMESTAMPDIFF(MINUTE, b.start_time, b.end_time) ELSE 0 END), 0) AS total_minutes "
            . "FROM bookings b "
            . "JOIN rooms r ON r.room_id = b.room_id "
            . "JOIN studios s ON s.studio_id = r.studio_id "
            . "WHERE b.start_time >= ? AND b.start_time < ?{$cond}"
        );
        $bkStmt->execute([$fromDt, $toDt, ...$scopeParams]);
        $bk = $bkStmt->fetch(PDO::FETCH_ASSOC) ?: [];

        $totalBookings = (int) ($bk['non_expired_total'] ?? 0);
        $completedCount = (int) ($bk['completed_count'] ?? 0);
        $cancelledCount = (int) ($bk['cancelled_count'] ?? 0);
        $customerPayable = (int) ($bk['customer_payable_amount'] ?? 0);
        $validValueCount = $totalBookings - (int) ($bk['rejected_count'] ?? 0);

        $compRevStmt = $this->pdo->prepare(
            "SELECT COALESCE(SUM(CAST(ROUND(b.total_amount) AS SIGNED)), 0) "
            . "FROM bookings b JOIN rooms r ON r.room_id = b.room_id JOIN studios s ON s.studio_id = r.studio_id "
            . "WHERE b.status = 'completed' AND b.completed_at >= ? AND b.completed_at < ?{$cond}"
        );
        $compRevStmt->execute([$fromDt, $toDt, ...$scopeParams]);
        $completedBookingRevenue = (int) $compRevStmt->fetchColumn();

        // Payments by payment event timestamp
        $payStmt = $this->pdo->prepare(
            "SELECT COALESCE(SUM(CAST(ROUND(p.amount) AS SIGNED)), 0) AS paid_total "
            . "FROM payments p "
            . "JOIN bookings b ON b.booking_id = p.booking_id "
            . "JOIN rooms r ON r.room_id = b.room_id "
            . "JOIN studios s ON s.studio_id = r.studio_id "
            . "WHERE p.status = 'success' AND COALESCE(p.paid_at, p.created_at) >= ? AND COALESCE(p.paid_at, p.created_at) < ?{$cond}"
        );
        $payStmt->execute([$fromDt, $toDt, ...$scopeParams]);
        $successfulPayments = (int) $payStmt->fetchColumn();

        // Refunds by refund event timestamp (never double-counted)
        $refStmt = $this->pdo->prepare(
            "SELECT "
            . "COALESCE(SUM(CASE WHEN br.status = 'success' THEN CAST(ROUND(br.amount) AS SIGNED) ELSE 0 END), 0) AS refunded_total, "
            . "SUM(CASE WHEN br.status = 'success' THEN 1 ELSE 0 END) AS refund_success_count, "
            . "SUM(CASE WHEN br.status = 'pending' THEN 1 ELSE 0 END) AS refund_pending_count, "
            . "SUM(CASE WHEN br.status = 'failed' THEN 1 ELSE 0 END) AS refund_failed_count "
            . "FROM booking_refunds br "
            . "JOIN bookings b ON b.booking_id = br.booking_id "
            . "JOIN rooms r ON r.room_id = b.room_id "
            . "JOIN studios s ON s.studio_id = r.studio_id "
            . "WHERE br.created_at >= ? AND br.created_at < ?{$cond}"
        );
        $refStmt->execute([$fromDt, $toDt, ...$scopeParams]);
        $refRow = $refStmt->fetch(PDO::FETCH_ASSOC) ?: [];
        $successfulRefunds = (int) ($refRow['refunded_total'] ?? 0);

        // Ledger realized revenue aligned strictly with HostFinanceRepository formulas
        $ledgerWhere = [];
        $ledgerParams = [$fromDt, $toDt];
        if ($scope['filter_host_id'] !== null) {
            $ledgerWhere[] = 't.host_id = ?';
            $ledgerParams[] = $scope['filter_host_id'];
        }
        if ($scope['filter_studio_id'] !== null) {
            $ledgerWhere[] = 't.studio_id = ?';
            $ledgerParams[] = $scope['filter_studio_id'];
        }
        $ledgerCond = $ledgerWhere ? (' AND ' . implode(' AND ', $ledgerWhere)) : '';

        $ledgerStmt = $this->pdo->prepare(
            "SELECT "
            . "COALESCE(SUM(CASE WHEN t.transaction_type = 'settlement' THEN t.amount ELSE 0 END), 0) AS settled_cash, "
            . "COALESCE(SUM(CASE WHEN t.transaction_type = 'platform_subsidy' THEN t.amount ELSE 0 END), 0) "
            . " - COALESCE(SUM(CASE WHEN t.transaction_type = 'subsidy_reversal' THEN t.amount ELSE 0 END), 0) AS net_subsidies "
            . "FROM host_financial_transactions t "
            . "WHERE t.status = 'posted' AND t.created_at >= ? AND t.created_at < ?{$ledgerCond}"
        );
        $ledgerStmt->execute($ledgerParams);
        $ledgerRow = $ledgerStmt->fetch(PDO::FETCH_ASSOC) ?: [];
        $settledCash = (int) ($ledgerRow['settled_cash'] ?? 0);
        $netSubsidies = (int) ($ledgerRow['net_subsidies'] ?? 0);
        $hostRealizedRevenue = $settledCash + $netSubsidies;

        $occupancy = $this->computeScopeOccupancy($fromDt, $toDt, $days, $scope);

        return [
            'bookings'   => [
                'total'                  => $totalBookings,
                'completed'              => $completedCount,
                'cancelled'              => $cancelledCount,
                'pending'                => (int) ($bk['pending_count'] ?? 0),
                'confirmed'              => (int) ($bk['confirmed_count'] ?? 0),
                'checked_in'             => (int) ($bk['checked_in_count'] ?? 0),
                'rejected'               => (int) ($bk['rejected_count'] ?? 0),
                'expired'                => (int) ($bk['expired_count'] ?? 0),
                'cancellation_rate'      => $totalBookings > 0 ? round(($cancelledCount / $totalBookings) * 100, 1) : null,
                'average_booking_value'  => $validValueCount > 0 ? (int) round($customerPayable / $validValueCount) : 0,
                'average_duration_hours' => $totalBookings > 0 ? round(((int) ($bk['total_minutes'] ?? 0) / 60) / $totalBookings, 2) : 0.0,
            ],
            'financials' => [
                'original_booking_value'    => (int) ($bk['original_booking_value'] ?? 0),
                'membership_discount'       => (int) ($bk['membership_discount'] ?? 0),
                'host_loyalty_discount'     => (int) ($bk['host_loyalty_discount'] ?? 0),
                'total_discounts'           => (int) ($bk['total_discounts'] ?? 0),
                'customer_payable_amount'   => $customerPayable,
                'successful_payments'       => $successfulPayments,
                'successful_refunds'        => $successfulRefunds,
                'net_customer_payments'     => $successfulPayments - $successfulRefunds,
                'platform_subsidies'        => $netSubsidies,
                'settled_cash_revenue'      => $settledCash,
                'host_realized_revenue'     => $hostRealizedRevenue,
                'completed_booking_revenue' => $completedBookingRevenue,
                'refund_count'              => (int) ($refRow['refund_success_count'] ?? 0),
                'pending_refund_count'      => (int) ($refRow['refund_pending_count'] ?? 0),
                'failed_refund_count'       => (int) ($refRow['refund_failed_count'] ?? 0),
            ],
            'occupancy'  => $occupancy,
        ];
    }

    private function computeScopeOccupancy(string $fromDt, string $toDt, int $days, array $scope): array
    {
        $cond = $scope['sql_condition'];
        $scopeParams = $scope['sql_params'];
        $defaultOperatingHours = max(1, (int) ($_ENV['OPERATING_HOURS'] ?? 12));

        $roomsStmt = $this->pdo->prepare(
            "SELECT r.room_id, s.studio_id, COALESCE(sp.close_hour - sp.open_hour, ?) AS daily_hours "
            . "FROM rooms r "
            . "JOIN studios s ON s.studio_id = r.studio_id "
            . "LEFT JOIN studio_policies sp ON sp.studio_id = s.studio_id "
            . "WHERE r.status = 'active' AND s.status = 'active'{$cond}"
        );
        $roomsStmt->execute([$defaultOperatingHours, ...$scopeParams]);
        $activeRoomRows = $roomsStmt->fetchAll(PDO::FETCH_ASSOC);

        $studioStmt = $this->pdo->prepare(
            "SELECT COUNT(*) FROM studios s WHERE s.status = 'active'{$cond}"
        );
        $studioStmt->execute($scopeParams);
        $activeStudios = (int) $studioStmt->fetchColumn();

        $activeRooms = count($activeRoomRows);
        $dailyCapacityHours = 0.0;
        foreach ($activeRoomRows as $row) {
            $dh = (int) ($row['daily_hours'] ?? $defaultOperatingHours);
            $dailyCapacityHours += ($dh > 0 && $dh <= 24) ? $dh : $defaultOperatingHours;
        }
        $totalCapacityHours = round($dailyCapacityHours * $days, 2);

        $occStmt = $this->pdo->prepare(
            "SELECT b.start_time, b.end_time "
            . "FROM bookings b "
            . "JOIN rooms r ON r.room_id = b.room_id "
            . "JOIN studios s ON s.studio_id = r.studio_id "
            . "WHERE b.status IN ('confirmed', 'checked_in', 'completed') "
            . "AND r.status = 'active' AND s.status = 'active' "
            . "AND b.start_time < ? AND b.end_time > ?{$cond}"
        );
        $occStmt->execute([$toDt, $fromDt, ...$scopeParams]);
        $usedHours = 0.0;
        foreach ($occStmt->fetchAll(PDO::FETCH_ASSOC) as $b) {
            $usedHours += StatsService::calculateOverlapHours((string) $b['start_time'], (string) $b['end_time'], $fromDt, $toDt);
        }
        $usedHours = round($usedHours, 2);

        if ($activeRooms <= 0 || $totalCapacityHours <= 0.0) {
            return [
                'status'         => 'unavailable',
                'rate'           => null,
                'used_hours'     => $usedHours,
                'capacity_hours' => $totalCapacityHours,
                'active_rooms'   => $activeRooms,
                'active_studios' => $activeStudios,
            ];
        }

        return [
            'status'         => 'available',
            'rate'           => round(($usedHours / $totalCapacityHours) * 100, 1),
            'used_hours'     => $usedHours,
            'capacity_hours' => $totalCapacityHours,
            'active_rooms'   => $activeRooms,
            'active_studios' => $activeStudios,
        ];
    }

    private function fetchFinancialAccountSnapshot(array $scope): array
    {
        if ($scope['filter_studio_id'] !== null && $scope['filter_host_id'] !== null) {
            $stmt = $this->pdo->prepare(
                "SELECT COALESCE(SUM(pending_delta), 0) AS pending_balance "
                . "FROM host_financial_transactions WHERE studio_id = ? AND status = 'posted'"
            );
            $stmt->execute([$scope['filter_studio_id']]);
            $pendingStudio = (int) $stmt->fetchColumn();

            $summary = $this->financeService->getHostSummary((int) $scope['filter_host_id']);
            return [
                'pending_settlement'        => $pendingStudio,
                'available_balance'         => (int) $summary['available_balance'],
                'account_total_revenue'     => (int) $summary['total_revenue'],
                'account_total_refunded'    => (int) $summary['total_refunded'],
                'unresolved_bookings_count' => count($summary['unresolved_bookings'] ?? []),
            ];
        }

        if ($scope['filter_host_id'] !== null) {
            $summary = $this->financeService->getHostSummary((int) $scope['filter_host_id']);
            return [
                'pending_settlement'        => (int) $summary['pending_balance'],
                'available_balance'         => (int) $summary['available_balance'],
                'account_total_revenue'     => (int) $summary['total_revenue'],
                'account_total_refunded'    => (int) $summary['total_refunded'],
                'unresolved_bookings_count' => count($summary['unresolved_bookings'] ?? []),
            ];
        }

        $row = $this->pdo->query(
            'SELECT COALESCE(SUM(pending_balance), 0) AS pending_balance, '
            . 'COALESCE(SUM(available_balance), 0) AS available_balance, '
            . 'COALESCE(SUM(total_revenue), 0) AS total_revenue, '
            . 'COALESCE(SUM(total_refunded), 0) AS total_refunded '
            . 'FROM host_financial_accounts'
        )->fetch(PDO::FETCH_ASSOC) ?: [];

        $unresolvedCount = (int) $this->pdo->query(
            "SELECT COUNT(*) FROM bookings b "
            . "WHERE b.status IN ('rejected', 'expired') "
            . "AND COALESCE((SELECT SUM(p.amount) FROM payments p WHERE p.booking_id = b.booking_id AND p.status = 'success'), 0) "
            . " > COALESCE((SELECT SUM(br.amount) FROM booking_refunds br WHERE br.booking_id = b.booking_id AND br.status = 'success'), 0)"
        )->fetchColumn();

        return [
            'pending_settlement'        => (int) ($row['pending_balance'] ?? 0),
            'available_balance'         => (int) ($row['available_balance'] ?? 0),
            'account_total_revenue'     => (int) ($row['total_revenue'] ?? 0),
            'account_total_refunded'    => (int) ($row['total_refunded'] ?? 0),
            'unresolved_bookings_count' => $unresolvedCount,
        ];
    }

    private function fetchDailySeries(string $fromDt, string $toDt, array $scope): array
    {
        $cond = $scope['sql_condition'];
        $scopeParams = $scope['sql_params'];
        $series = [];

        $blankDay = static fn(string $date): array => [
            'date'                  => $date,
            'bookings'              => 0,
            'completed_bookings'    => 0,
            'cancelled_bookings'    => 0,
            'revenue'               => 0,
            'successful_payments'   => 0,
            'successful_refunds'    => 0,
            'net_customer_payments' => 0,
            'host_realized_revenue' => 0,
        ];

        $bkStmt = $this->pdo->prepare(
            "SELECT DATE(b.start_time) AS d, "
            . "SUM(CASE WHEN b.status <> 'expired' THEN 1 ELSE 0 END) AS bookings_count, "
            . "SUM(CASE WHEN b.status = 'completed' THEN 1 ELSE 0 END) AS completed_count, "
            . "SUM(CASE WHEN b.status = 'cancelled' THEN 1 ELSE 0 END) AS cancelled_count "
            . "FROM bookings b JOIN rooms r ON r.room_id = b.room_id JOIN studios s ON s.studio_id = r.studio_id "
            . "WHERE b.start_time >= ? AND b.start_time < ?{$cond} GROUP BY DATE(b.start_time)"
        );
        $bkStmt->execute([$fromDt, $toDt, ...$scopeParams]);
        foreach ($bkStmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $d = (string) $row['d'];
            $series[$d] ??= $blankDay($d);
            $series[$d]['bookings'] = (int) $row['bookings_count'];
            $series[$d]['completed_bookings'] = (int) $row['completed_count'];
            $series[$d]['cancelled_bookings'] = (int) $row['cancelled_count'];
        }

        $compStmt = $this->pdo->prepare(
            "SELECT DATE(b.completed_at) AS d, COALESCE(SUM(CAST(ROUND(b.total_amount) AS SIGNED)), 0) AS total "
            . "FROM bookings b JOIN rooms r ON r.room_id = b.room_id JOIN studios s ON s.studio_id = r.studio_id "
            . "WHERE b.status = 'completed' AND b.completed_at >= ? AND b.completed_at < ?{$cond} GROUP BY DATE(b.completed_at)"
        );
        $compStmt->execute([$fromDt, $toDt, ...$scopeParams]);
        foreach ($compStmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $d = (string) $row['d'];
            $series[$d] ??= $blankDay($d);
            $series[$d]['revenue'] = (int) $row['total'];
        }

        $payStmt = $this->pdo->prepare(
            "SELECT DATE(COALESCE(p.paid_at, p.created_at)) AS d, COALESCE(SUM(CAST(ROUND(p.amount) AS SIGNED)), 0) AS total "
            . "FROM payments p JOIN bookings b ON b.booking_id = p.booking_id JOIN rooms r ON r.room_id = b.room_id JOIN studios s ON s.studio_id = r.studio_id "
            . "WHERE p.status = 'success' AND COALESCE(p.paid_at, p.created_at) >= ? AND COALESCE(p.paid_at, p.created_at) < ?{$cond} "
            . "GROUP BY DATE(COALESCE(p.paid_at, p.created_at))"
        );
        $payStmt->execute([$fromDt, $toDt, ...$scopeParams]);
        foreach ($payStmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $d = (string) $row['d'];
            $series[$d] ??= $blankDay($d);
            $series[$d]['successful_payments'] = (int) $row['total'];
        }

        $refStmt = $this->pdo->prepare(
            "SELECT DATE(br.created_at) AS d, COALESCE(SUM(CAST(ROUND(br.amount) AS SIGNED)), 0) AS total "
            . "FROM booking_refunds br JOIN bookings b ON b.booking_id = br.booking_id JOIN rooms r ON r.room_id = b.room_id JOIN studios s ON s.studio_id = r.studio_id "
            . "WHERE br.status = 'success' AND br.created_at >= ? AND br.created_at < ?{$cond} "
            . "GROUP BY DATE(br.created_at)"
        );
        $refStmt->execute([$fromDt, $toDt, ...$scopeParams]);
        foreach ($refStmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $d = (string) $row['d'];
            $series[$d] ??= $blankDay($d);
            $series[$d]['successful_refunds'] = (int) $row['total'];
        }

        $ledgerWhere = [];
        $ledgerParams = [$fromDt, $toDt];
        if ($scope['filter_host_id'] !== null) {
            $ledgerWhere[] = 't.host_id = ?';
            $ledgerParams[] = $scope['filter_host_id'];
        }
        if ($scope['filter_studio_id'] !== null) {
            $ledgerWhere[] = 't.studio_id = ?';
            $ledgerParams[] = $scope['filter_studio_id'];
        }
        $ledgerCond = $ledgerWhere ? (' AND ' . implode(' AND ', $ledgerWhere)) : '';

        $ledStmt = $this->pdo->prepare(
            "SELECT DATE(t.created_at) AS d, "
            . "COALESCE(SUM(CASE WHEN t.transaction_type = 'settlement' THEN t.amount ELSE 0 END), 0) "
            . " + COALESCE(SUM(CASE WHEN t.transaction_type = 'platform_subsidy' THEN t.amount ELSE 0 END), 0) "
            . " - COALESCE(SUM(CASE WHEN t.transaction_type = 'subsidy_reversal' THEN t.amount ELSE 0 END), 0) AS realized "
            . "FROM host_financial_transactions t "
            . "WHERE t.status = 'posted' AND t.created_at >= ? AND t.created_at < ?{$ledgerCond} "
            . "GROUP BY DATE(t.created_at)"
        );
        $ledStmt->execute($ledgerParams);
        foreach ($ledStmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $d = (string) $row['d'];
            $series[$d] ??= $blankDay($d);
            $series[$d]['host_realized_revenue'] = (int) $row['realized'];
        }

        foreach ($series as &$item) {
            $item['net_customer_payments'] = $item['successful_payments'] - $item['successful_refunds'];
        }
        unset($item);

        ksort($series);
        return array_values($series);
    }

    private function fetchRoomPerformance(string $fromDt, string $toDt, int $days, array $scope): array
    {
        $cond = $scope['sql_condition'];
        $scopeParams = $scope['sql_params'];
        $defaultHours = max(1, (int) ($_ENV['OPERATING_HOURS'] ?? 12));

        $roomsStmt = $this->pdo->prepare(
            "SELECT r.room_id, r.name AS room_name, r.status, s.studio_id, s.name AS studio_name, "
            . "COALESCE(sp.close_hour - sp.open_hour, ?) AS daily_hours "
            . "FROM rooms r "
            . "JOIN studios s ON s.studio_id = r.studio_id "
            . "LEFT JOIN studio_policies sp ON sp.studio_id = s.studio_id "
            . "WHERE 1=1{$cond} "
            . "ORDER BY r.room_id ASC"
        );
        $roomsStmt->execute([$defaultHours, ...$scopeParams]);
        $rooms = [];
        foreach ($roomsStmt->fetchAll(PDO::FETCH_ASSOC) as $r) {
            $dh = (int) ($r['daily_hours'] ?? $defaultHours);
            $dh = ($dh > 0 && $dh <= 24) ? $dh : $defaultHours;
            $rooms[(int) $r['room_id']] = [
                'room_id'               => (int) $r['room_id'],
                'room_name'             => (string) $r['room_name'],
                'studio_id'             => (int) $r['studio_id'],
                'studio_name'           => (string) $r['studio_name'],
                'status'                => (string) $r['status'],
                'bookings'              => 0,
                'completed_bookings'    => 0,
                'cancelled_bookings'    => 0,
                'successful_payments'   => 0,
                'successful_refunds'    => 0,
                'net_customer_payments' => 0,
                'host_realized_revenue' => 0,
                'completed_revenue'     => 0,
                'used_hours'            => 0.0,
                'capacity_hours'        => round($dh * $days, 2),
                'occupancy_rate'        => 0.0,
            ];
        }

        if ($rooms === []) {
            return [];
        }

        $bkStmt = $this->pdo->prepare(
            "SELECT b.room_id, "
            . "SUM(CASE WHEN b.status <> 'expired' THEN 1 ELSE 0 END) AS bookings_count, "
            . "SUM(CASE WHEN b.status = 'completed' THEN 1 ELSE 0 END) AS completed_count, "
            . "SUM(CASE WHEN b.status = 'cancelled' THEN 1 ELSE 0 END) AS cancelled_count "
            . "FROM bookings b JOIN rooms r ON r.room_id = b.room_id JOIN studios s ON s.studio_id = r.studio_id "
            . "WHERE b.start_time >= ? AND b.start_time < ?{$cond} GROUP BY b.room_id"
        );
        $bkStmt->execute([$fromDt, $toDt, ...$scopeParams]);
        foreach ($bkStmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $rid = (int) $row['room_id'];
            if (isset($rooms[$rid])) {
                $rooms[$rid]['bookings'] = (int) $row['bookings_count'];
                $rooms[$rid]['completed_bookings'] = (int) $row['completed_count'];
                $rooms[$rid]['cancelled_bookings'] = (int) $row['cancelled_count'];
            }
        }

        $compStmt = $this->pdo->prepare(
            "SELECT b.room_id, COALESCE(SUM(CAST(ROUND(b.total_amount) AS SIGNED)), 0) AS total "
            . "FROM bookings b JOIN rooms r ON r.room_id = b.room_id JOIN studios s ON s.studio_id = r.studio_id "
            . "WHERE b.status = 'completed' AND b.completed_at >= ? AND b.completed_at < ?{$cond} GROUP BY b.room_id"
        );
        $compStmt->execute([$fromDt, $toDt, ...$scopeParams]);
        foreach ($compStmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $rid = (int) $row['room_id'];
            if (isset($rooms[$rid])) {
                $rooms[$rid]['completed_revenue'] = (int) $row['total'];
            }
        }

        $payStmt = $this->pdo->prepare(
            "SELECT b.room_id, COALESCE(SUM(CAST(ROUND(p.amount) AS SIGNED)), 0) AS total "
            . "FROM payments p JOIN bookings b ON b.booking_id = p.booking_id JOIN rooms r ON r.room_id = b.room_id JOIN studios s ON s.studio_id = r.studio_id "
            . "WHERE p.status = 'success' AND COALESCE(p.paid_at, p.created_at) >= ? AND COALESCE(p.paid_at, p.created_at) < ?{$cond} GROUP BY b.room_id"
        );
        $payStmt->execute([$fromDt, $toDt, ...$scopeParams]);
        foreach ($payStmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $rid = (int) $row['room_id'];
            if (isset($rooms[$rid])) {
                $rooms[$rid]['successful_payments'] = (int) $row['total'];
            }
        }

        $refStmt = $this->pdo->prepare(
            "SELECT b.room_id, COALESCE(SUM(CAST(ROUND(br.amount) AS SIGNED)), 0) AS total "
            . "FROM booking_refunds br JOIN bookings b ON b.booking_id = br.booking_id JOIN rooms r ON r.room_id = b.room_id JOIN studios s ON s.studio_id = r.studio_id "
            . "WHERE br.status = 'success' AND br.created_at >= ? AND br.created_at < ?{$cond} GROUP BY b.room_id"
        );
        $refStmt->execute([$fromDt, $toDt, ...$scopeParams]);
        foreach ($refStmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $rid = (int) $row['room_id'];
            if (isset($rooms[$rid])) {
                $rooms[$rid]['successful_refunds'] = (int) $row['total'];
            }
        }

        $ledStmt = $this->pdo->prepare(
            "SELECT b.room_id, "
            . "COALESCE(SUM(CASE WHEN t.transaction_type = 'settlement' THEN t.amount ELSE 0 END), 0) "
            . " + COALESCE(SUM(CASE WHEN t.transaction_type = 'platform_subsidy' THEN t.amount ELSE 0 END), 0) "
            . " - COALESCE(SUM(CASE WHEN t.transaction_type = 'subsidy_reversal' THEN t.amount ELSE 0 END), 0) AS realized "
            . "FROM host_financial_transactions t "
            . "JOIN bookings b ON b.booking_id = t.booking_id "
            . "JOIN rooms r ON r.room_id = b.room_id "
            . "JOIN studios s ON s.studio_id = r.studio_id "
            . "WHERE t.status = 'posted' AND t.created_at >= ? AND t.created_at < ?{$cond} "
            . "GROUP BY b.room_id"
        );
        $ledStmt->execute([$fromDt, $toDt, ...$scopeParams]);
        foreach ($ledStmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $rid = (int) $row['room_id'];
            if (isset($rooms[$rid])) {
                $rooms[$rid]['host_realized_revenue'] = (int) $row['realized'];
            }
        }

        $occStmt = $this->pdo->prepare(
            "SELECT b.room_id, b.start_time, b.end_time "
            . "FROM bookings b JOIN rooms r ON r.room_id = b.room_id JOIN studios s ON s.studio_id = r.studio_id "
            . "WHERE b.status IN ('confirmed', 'checked_in', 'completed') AND b.start_time < ? AND b.end_time > ?{$cond}"
        );
        $occStmt->execute([$toDt, $fromDt, ...$scopeParams]);
        foreach ($occStmt->fetchAll(PDO::FETCH_ASSOC) as $b) {
            $rid = (int) $b['room_id'];
            if (isset($rooms[$rid])) {
                $rooms[$rid]['used_hours'] += StatsService::calculateOverlapHours((string) $b['start_time'], (string) $b['end_time'], $fromDt, $toDt);
            }
        }

        foreach ($rooms as &$room) {
            $room['used_hours'] = round($room['used_hours'], 2);
            $room['net_customer_payments'] = $room['successful_payments'] - $room['successful_refunds'];
            $room['occupancy_rate'] = $room['capacity_hours'] > 0
                ? round(($room['used_hours'] / $room['capacity_hours']) * 100, 1)
                : 0.0;
        }
        unset($room);

        usort($rooms, static fn(array $a, array $b): int =>
            [$b['host_realized_revenue'], $b['net_customer_payments'], $b['bookings'], $a['room_id']]
            <=> [$a['host_realized_revenue'], $a['net_customer_payments'], $a['bookings'], $b['room_id']]
        );

        return array_values($rooms);
    }

    private function fetchStudioPerformance(string $fromDt, string $toDt, array $scope): array
    {
        $cond = $scope['sql_condition'];
        $scopeParams = $scope['sql_params'];

        $stStmt = $this->pdo->prepare(
            "SELECT s.studio_id, s.name AS studio_name, s.host_id, u.full_name AS host_name, s.status "
            . "FROM studios s JOIN users u ON u.user_id = s.host_id WHERE 1=1{$cond} ORDER BY s.studio_id ASC"
        );
        $stStmt->execute($scopeParams);
        $studios = [];
        foreach ($stStmt->fetchAll(PDO::FETCH_ASSOC) as $s) {
            $studios[(int) $s['studio_id']] = [
                'studio_id'             => (int) $s['studio_id'],
                'studio_name'           => (string) $s['studio_name'],
                'host_id'               => (int) $s['host_id'],
                'host_name'             => (string) $s['host_name'],
                'status'                => (string) $s['status'],
                'bookings'              => 0,
                'completed_bookings'    => 0,
                'cancelled_bookings'    => 0,
                'successful_payments'   => 0,
                'successful_refunds'    => 0,
                'net_customer_payments' => 0,
                'host_realized_revenue' => 0,
            ];
        }
        if ($studios === []) {
            return [];
        }

        $bkStmt = $this->pdo->prepare(
            "SELECT s.studio_id, "
            . "SUM(CASE WHEN b.status <> 'expired' THEN 1 ELSE 0 END) AS bookings_count, "
            . "SUM(CASE WHEN b.status = 'completed' THEN 1 ELSE 0 END) AS completed_count, "
            . "SUM(CASE WHEN b.status = 'cancelled' THEN 1 ELSE 0 END) AS cancelled_count "
            . "FROM bookings b JOIN rooms r ON r.room_id = b.room_id JOIN studios s ON s.studio_id = r.studio_id "
            . "WHERE b.start_time >= ? AND b.start_time < ?{$cond} GROUP BY s.studio_id"
        );
        $bkStmt->execute([$fromDt, $toDt, ...$scopeParams]);
        foreach ($bkStmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $sid = (int) $row['studio_id'];
            if (isset($studios[$sid])) {
                $studios[$sid]['bookings'] = (int) $row['bookings_count'];
                $studios[$sid]['completed_bookings'] = (int) $row['completed_count'];
                $studios[$sid]['cancelled_bookings'] = (int) $row['cancelled_count'];
            }
        }

        $payStmt = $this->pdo->prepare(
            "SELECT s.studio_id, COALESCE(SUM(CAST(ROUND(p.amount) AS SIGNED)), 0) AS total "
            . "FROM payments p JOIN bookings b ON b.booking_id = p.booking_id JOIN rooms r ON r.room_id = b.room_id JOIN studios s ON s.studio_id = r.studio_id "
            . "WHERE p.status = 'success' AND COALESCE(p.paid_at, p.created_at) >= ? AND COALESCE(p.paid_at, p.created_at) < ?{$cond} GROUP BY s.studio_id"
        );
        $payStmt->execute([$fromDt, $toDt, ...$scopeParams]);
        foreach ($payStmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $sid = (int) $row['studio_id'];
            if (isset($studios[$sid])) {
                $studios[$sid]['successful_payments'] = (int) $row['total'];
            }
        }

        $refStmt = $this->pdo->prepare(
            "SELECT s.studio_id, COALESCE(SUM(CAST(ROUND(br.amount) AS SIGNED)), 0) AS total "
            . "FROM booking_refunds br JOIN bookings b ON b.booking_id = br.booking_id JOIN rooms r ON r.room_id = b.room_id JOIN studios s ON s.studio_id = r.studio_id "
            . "WHERE br.status = 'success' AND br.created_at >= ? AND br.created_at < ?{$cond} GROUP BY s.studio_id"
        );
        $refStmt->execute([$fromDt, $toDt, ...$scopeParams]);
        foreach ($refStmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $sid = (int) $row['studio_id'];
            if (isset($studios[$sid])) {
                $studios[$sid]['successful_refunds'] = (int) $row['total'];
            }
        }

        $ledStmt = $this->pdo->prepare(
            "SELECT t.studio_id, "
            . "COALESCE(SUM(CASE WHEN t.transaction_type = 'settlement' THEN t.amount ELSE 0 END), 0) "
            . " + COALESCE(SUM(CASE WHEN t.transaction_type = 'platform_subsidy' THEN t.amount ELSE 0 END), 0) "
            . " - COALESCE(SUM(CASE WHEN t.transaction_type = 'subsidy_reversal' THEN t.amount ELSE 0 END), 0) AS realized "
            . "FROM host_financial_transactions t JOIN studios s ON s.studio_id = t.studio_id "
            . "WHERE t.status = 'posted' AND t.created_at >= ? AND t.created_at < ?{$cond} GROUP BY t.studio_id"
        );
        $ledStmt->execute([$fromDt, $toDt, ...$scopeParams]);
        foreach ($ledStmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $sid = (int) $row['studio_id'];
            if (isset($studios[$sid])) {
                $studios[$sid]['host_realized_revenue'] = (int) $row['realized'];
            }
        }

        foreach ($studios as &$st) {
            $st['net_customer_payments'] = $st['successful_payments'] - $st['successful_refunds'];
        }
        unset($st);

        usort($studios, static fn(array $a, array $b): int =>
            [$b['host_realized_revenue'], $b['net_customer_payments'], $b['bookings']]
            <=> [$a['host_realized_revenue'], $a['net_customer_payments'], $a['bookings']]
        );

        return array_values($studios);
    }

    private function fetchHostPerformance(string $fromDt, string $toDt, array $scope): array
    {
        $byHost = [];
        foreach ($this->fetchStudioPerformance($fromDt, $toDt, $scope) as $studio) {
            $hid = (int) $studio['host_id'];
            if (!isset($byHost[$hid])) {
                $acc = $this->financeRepo->findAccount($hid);
                $byHost[$hid] = [
                    'host_id'               => $hid,
                    'host_name'             => $studio['host_name'],
                    'studio_count'          => 0,
                    'bookings'              => 0,
                    'completed_bookings'    => 0,
                    'cancelled_bookings'    => 0,
                    'successful_payments'   => 0,
                    'successful_refunds'    => 0,
                    'net_customer_payments' => 0,
                    'host_realized_revenue' => 0,
                    'pending_balance'       => (int) $acc['pending_balance'],
                    'available_balance'     => (int) $acc['available_balance'],
                ];
            }
            $byHost[$hid]['studio_count']++;
            $byHost[$hid]['bookings'] += $studio['bookings'];
            $byHost[$hid]['completed_bookings'] += $studio['completed_bookings'];
            $byHost[$hid]['cancelled_bookings'] += $studio['cancelled_bookings'];
            $byHost[$hid]['successful_payments'] += $studio['successful_payments'];
            $byHost[$hid]['successful_refunds'] += $studio['successful_refunds'];
            $byHost[$hid]['net_customer_payments'] += $studio['net_customer_payments'];
            $byHost[$hid]['host_realized_revenue'] += $studio['host_realized_revenue'];
        }

        usort($byHost, static fn(array $a, array $b): int =>
            [$b['host_realized_revenue'], $b['net_customer_payments'], $b['bookings']]
            <=> [$a['host_realized_revenue'], $a['net_customer_payments'], $a['bookings']]
        );

        return array_values($byHost);
    }
}
