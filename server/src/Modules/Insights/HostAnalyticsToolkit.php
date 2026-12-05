<?php

declare(strict_types=1);

namespace App\Modules\Insights;

use App\Core\Db;
use App\Exceptions\ApiException;
use App\Modules\Admin\ReportingService;
use PDO;

/**
 * Strictly read-only, Host-scoped analytics tools backed by authoritative ReportingService.
 * Authenticated $hostId is always injected by backend AuthMiddleware; never trusted from client or LLM.
 */
final class HostAnalyticsToolkit
{
    public const ALLOWED_TOOLS = [
        'get_revenue_summary',
        'get_booking_statistics',
        'get_room_performance',
        'get_occupancy_statistics',
        'get_peak_booking_hours',
        'get_cancellation_statistics',
        'get_repeat_customer_statistics',
        'compare_reporting_periods',
    ];

    private PDO $pdo;
    private ReportingService $reporting;

    public function __construct(?PDO $pdo = null, ?ReportingService $reporting = null)
    {
        $this->pdo = $pdo ?? Db::getConnection();
        $this->reporting = $reporting ?? new ReportingService($this->pdo);
    }

    public function executeTool(string $toolName, int $hostId, array $query = []): array
    {
        if (!in_array($toolName, self::ALLOWED_TOOLS, true)) {
            throw new ApiException(400, 'invalid_analytics_tool', 'Công cụ phân tích không hợp lệ');
        }

        return match ($toolName) {
            'get_revenue_summary' => $this->getRevenueSummary($hostId, $query),
            'get_booking_statistics' => $this->getBookingStatistics($hostId, $query),
            'get_room_performance' => $this->getRoomPerformance($hostId, $query),
            'get_occupancy_statistics' => $this->getOccupancyStatistics($hostId, $query),
            'get_peak_booking_hours' => $this->getPeakBookingHours($hostId, $query),
            'get_cancellation_statistics' => $this->getCancellationStatistics($hostId, $query),
            'get_repeat_customer_statistics' => $this->getRepeatCustomerStatistics($hostId, $query),
            'compare_reporting_periods' => $this->compareReportingPeriods($hostId, $query),
        };
    }

    public function getRevenueSummary(int $hostId, array $query = []): array
    {
        $report = $this->reporting->getFinancialReport($hostId, $query);
        $fin = $report['financials'];

        return [
            'tool'        => 'get_revenue_summary',
            'scope'       => $report['scope'],
            'period'      => $report['period'],
            'timezone'    => $report['timezone'],
            'status'      => ($fin['successful_payments'] === 0 && $fin['host_realized_revenue'] === 0 && $report['bookings']['total'] === 0)
                ? 'empty'
                : 'available',
            'metrics'     => [
                'original_booking_value'    => $fin['original_booking_value'],
                'membership_discount'       => $fin['membership_discount'],
                'host_loyalty_discount'     => $fin['host_loyalty_discount'],
                'customer_payable_amount'   => $fin['customer_payable_amount'],
                'successful_payments'       => $fin['successful_payments'],
                'successful_refunds'        => $fin['successful_refunds'],
                'net_customer_payments'     => $fin['net_customer_payments'],
                'platform_subsidies'        => $fin['platform_subsidies'],
                'host_realized_revenue'     => $fin['host_realized_revenue'],
                'completed_booking_revenue' => $fin['completed_booking_revenue'],
                'pending_settlement'        => $fin['pending_settlement'],
                'available_balance'         => $fin['available_balance'],
                'unresolved_bookings_count' => $fin['unresolved_bookings_count'],
            ],
            'daily_series' => $report['daily_series'],
        ];
    }

    public function getBookingStatistics(int $hostId, array $query = []): array
    {
        $report = $this->reporting->getFinancialReport($hostId, $query);
        $bk = $report['bookings'];

        return [
            'tool'        => 'get_booking_statistics',
            'scope'       => $report['scope'],
            'period'      => $report['period'],
            'status'      => $bk['total'] > 0 ? 'available' : 'empty',
            'metrics'     => $bk,
        ];
    }

    public function getRoomPerformance(int $hostId, array $query = []): array
    {
        $report = $this->reporting->getFinancialReport($hostId, $query);
        $rooms = $report['room_performance'];

        $withActivity = array_values(array_filter($rooms, static fn(array $r): bool => $r['bookings'] > 0 || $r['host_realized_revenue'] > 0 || $r['successful_payments'] > 0));
        $topRoom = $withActivity[0] ?? ($rooms[0] ?? null);
        $lowestRooms = $rooms;
        usort($lowestRooms, static fn(array $a, array $b): int =>
            [$a['bookings'], $a['host_realized_revenue'], $a['room_id']]
            <=> [$b['bookings'], $b['host_realized_revenue'], $b['room_id']]
        );

        return [
            'tool'           => 'get_room_performance',
            'scope'          => $report['scope'],
            'period'         => $report['period'],
            'status'         => $rooms !== [] ? 'available' : 'empty',
            'top_room'       => $topRoom,
            'lowest_rooms'   => array_slice($lowestRooms, 0, 3),
            'rooms'          => $rooms,
        ];
    }

    public function getOccupancyStatistics(int $hostId, array $query = []): array
    {
        $report = $this->reporting->getFinancialReport($hostId, $query);
        return [
            'tool'      => 'get_occupancy_statistics',
            'scope'     => $report['scope'],
            'period'    => $report['period'],
            'occupancy' => $report['occupancy'],
            'formula'   => 'used_hours / (SUM(room_daily_open_hours) * days), dùng giờ mở/đóng cửa thực tế trong studio_policies.',
        ];
    }

    public function getPeakBookingHours(int $hostId, array $query = []): array
    {
        $report = $this->reporting->getFinancialReport($hostId, $query);
        $fromDt = $report['period']['from'] . ' 00:00:00';
        $toDt = $report['period']['to'] . ' 00:00:00';
        $studioId = $report['scope']['studio_id'];

        $sql = "SELECT HOUR(b.start_time) AS hour_of_day, COUNT(*) AS booking_count "
            . "FROM bookings b "
            . "JOIN rooms r ON r.room_id = b.room_id "
            . "JOIN studios s ON s.studio_id = r.studio_id "
            . "WHERE s.host_id = ? "
            . ($studioId !== null ? 'AND s.studio_id = ? ' : '')
            . "AND b.start_time >= ? AND b.start_time < ? "
            . "AND b.status NOT IN ('expired', 'rejected') "
            . "GROUP BY HOUR(b.start_time) ORDER BY hour_of_day ASC";
        $params = $studioId !== null ? [$hostId, $studioId, $fromDt, $toDt] : [$hostId, $fromDt, $toDt];
        $stmt = $this->pdo->prepare($sql);
        $stmt->execute($params);
        $countsByHour = [];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $countsByHour[(int) $row['hour_of_day']] = (int) $row['booking_count'];
        }

        // Bounded operating window from policies (default 08..21)
        $openHour = 8;
        $closeHour = 22;
        $polSql = "SELECT MIN(open_hour) AS min_open, MAX(close_hour) AS max_close FROM studio_policies sp JOIN studios s ON s.studio_id = sp.studio_id WHERE s.host_id = ?"
            . ($studioId !== null ? ' AND s.studio_id = ?' : '');
        $polStmt = $this->pdo->prepare($polSql);
        $polStmt->execute($studioId !== null ? [$hostId, $studioId] : [$hostId]);
        $pol = $polStmt->fetch(PDO::FETCH_ASSOC) ?: [];
        if (isset($pol['min_open']) && $pol['min_open'] !== null) {
            $openHour = max(0, min(22, (int) $pol['min_open']));
        }
        if (isset($pol['max_close']) && $pol['max_close'] !== null) {
            $closeHour = max($openHour + 1, min(24, (int) $pol['max_close']));
        }

        $distribution = [];
        for ($h = $openHour; $h < $closeHour; $h++) {
            $distribution[] = [
                'hour'          => $h,
                'label'         => sprintf('%02d:00–%02d:00', $h, $h + 1),
                'booking_count' => $countsByHour[$h] ?? 0,
            ];
        }

        $totalBooked = array_sum(array_column($distribution, 'booking_count'));
        if ($totalBooked === 0) {
            return [
                'tool'                 => 'get_peak_booking_hours',
                'scope'                => $report['scope'],
                'period'               => $report['period'],
                'status'               => 'unavailable',
                'peak_hours'           => [],
                'low_demand_hours'     => [],
                'hourly_distribution'  => $distribution,
            ];
        }

        $sortedDesc = $distribution;
        usort($sortedDesc, static fn(array $a, array $b): int => [$b['booking_count'], $a['hour']] <=> [$a['booking_count'], $b['hour']]);
        $sortedAsc = $distribution;
        usort($sortedAsc, static fn(array $a, array $b): int => [$a['booking_count'], $a['hour']] <=> [$b['booking_count'], $b['hour']]);

        return [
            'tool'                => 'get_peak_booking_hours',
            'scope'               => $report['scope'],
            'period'              => $report['period'],
            'status'              => 'available',
            'peak_hours'          => array_values(array_filter(array_slice($sortedDesc, 0, 3), static fn(array $h): bool => $h['booking_count'] > 0)),
            'low_demand_hours'    => array_slice($sortedAsc, 0, 3),
            'hourly_distribution' => $distribution,
        ];
    }

    public function getCancellationStatistics(int $hostId, array $query = []): array
    {
        $report = $this->reporting->getFinancialReport($hostId, $query);
        $bk = $report['bookings'];
        $fin = $report['financials'];
        $cancelledRooms = array_values(array_filter(
            $report['room_performance'],
            static fn(array $r): bool => $r['cancelled_bookings'] > 0
        ));
        usort($cancelledRooms, static fn(array $a, array $b): int => $b['cancelled_bookings'] <=> $a['cancelled_bookings']);

        return [
            'tool'        => 'get_cancellation_statistics',
            'scope'       => $report['scope'],
            'period'      => $report['period'],
            'status'      => $bk['total'] > 0 ? 'available' : 'empty',
            'denominator' => 'total_non_expired_bookings_in_period',
            'metrics'     => [
                'total_bookings'       => $bk['total'],
                'cancelled_bookings'   => $bk['cancelled'],
                'cancellation_rate'    => $bk['cancellation_rate'],
                'successful_refunds'   => $fin['successful_refunds'],
                'refund_count'         => $fin['refund_count'],
                'pending_refund_count' => $fin['pending_refund_count'],
                'failed_refund_count'  => $fin['failed_refund_count'],
            ],
            'top_cancelled_rooms' => array_slice($cancelledRooms, 0, 3),
        ];
    }

    public function getRepeatCustomerStatistics(int $hostId, array $query = []): array
    {
        $report = $this->reporting->getFinancialReport($hostId, $query);
        $fromDt = $report['period']['from'] . ' 00:00:00';
        $toDt = $report['period']['to'] . ' 00:00:00';
        $studioId = $report['scope']['studio_id'];

        $sql = "SELECT COUNT(DISTINCT b.customer_id) AS unique_customers, "
            . "COUNT(DISTINCT CASE WHEN prior.prev_count >= 1 THEN b.customer_id END) AS returning_customers "
            . "FROM bookings b "
            . "JOIN rooms r ON r.room_id = b.room_id "
            . "JOIN studios s ON s.studio_id = r.studio_id "
            . "LEFT JOIN ("
            . "  SELECT b2.customer_id, COUNT(*) AS prev_count "
            . "  FROM bookings b2 JOIN rooms r2 ON r2.room_id = b2.room_id JOIN studios s2 ON s2.studio_id = r2.studio_id "
            . "  WHERE s2.host_id = ? AND b2.status = 'completed' AND b2.start_time < ? "
            . "  GROUP BY b2.customer_id"
            . ") prior ON prior.customer_id = b.customer_id "
            . "WHERE s.host_id = ? "
            . ($studioId !== null ? 'AND s.studio_id = ? ' : '')
            . "AND b.start_time >= ? AND b.start_time < ? AND b.status NOT IN ('expired', 'rejected')";

        $params = [$hostId, $fromDt, $hostId];
        if ($studioId !== null) {
            $params[] = $studioId;
        }
        $params[] = $fromDt;
        $params[] = $toDt;

        $stmt = $this->pdo->prepare($sql);
        $stmt->execute($params);
        $row = $stmt->fetch(PDO::FETCH_ASSOC) ?: [];
        $unique = (int) ($row['unique_customers'] ?? 0);
        $returning = (int) ($row['returning_customers'] ?? 0);

        return [
            'tool'        => 'get_repeat_customer_statistics',
            'scope'       => $report['scope'],
            'period'      => $report['period'],
            'status'      => $unique > 0 ? 'available' : 'unavailable',
            'denominator' => 'unique_customers_with_valid_booking_in_period',
            'metrics'     => [
                'unique_customers'    => $unique,
                'returning_customers' => $returning,
                'repeat_rate_percent' => $unique > 0 ? round(($returning / $unique) * 100, 1) : null,
            ],
        ];
    }

    public function compareReportingPeriods(int $hostId, array $query = []): array
    {
        $report = $this->reporting->getFinancialReport($hostId, $query);
        return [
            'tool'            => 'compare_reporting_periods',
            'scope'           => $report['scope'],
            'current_period'  => $report['period'],
            'previous_period' => $report['previous_period'],
            'current'         => [
                'total_bookings'        => $report['bookings']['total'],
                'completed_bookings'    => $report['bookings']['completed'],
                'successful_payments'   => $report['financials']['successful_payments'],
                'successful_refunds'    => $report['financials']['successful_refunds'],
                'net_customer_payments' => $report['financials']['net_customer_payments'],
                'host_realized_revenue' => $report['financials']['host_realized_revenue'],
            ],
            'comparison'      => $report['comparison'],
        ];
    }
}
