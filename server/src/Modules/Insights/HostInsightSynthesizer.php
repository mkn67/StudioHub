<?php

declare(strict_types=1);

namespace App\Modules\Insights;

use App\Modules\Admin\ReportingService;

/**
 * Generates strictly data-grounded Vietnamese observations, possible evidence-supported explanations,
 * and advisory-only actions (no vouchers, no automatic pricing/policy/booking mutations).
 */
final class HostInsightSynthesizer
{
    public const INSUFFICIENT_DATA_MESSAGE = 'Hiện chưa có đủ dữ liệu để đưa ra nhận định chính xác.';

    public function __construct(private HostAnalyticsToolkit $toolkit)
    {
    }

    public function buildDashboardInsights(int $hostId, array $query = []): array
    {
        $revenue = $this->toolkit->getRevenueSummary($hostId, $query);
        $bookings = $this->toolkit->getBookingStatistics($hostId, $query);
        $rooms = $this->toolkit->getRoomPerformance($hostId, $query);
        $occupancy = $this->toolkit->getOccupancyStatistics($hostId, $query);
        $peakHours = $this->toolkit->getPeakBookingHours($hostId, $query);
        $cancellations = $this->toolkit->getCancellationStatistics($hostId, $query);
        $repeatCustomers = $this->toolkit->getRepeatCustomerStatistics($hostId, $query);
        $comparison = $this->toolkit->compareReportingPeriods($hostId, $query);

        $revMetrics = $revenue['metrics'];
        $bkMetrics = $bookings['metrics'];
        $occData = $occupancy['occupancy'];
        $compData = $comparison['comparison'];

        $hasData = ($bkMetrics['total'] > 0)
            || ($revMetrics['successful_payments'] > 0)
            || ($revMetrics['host_realized_revenue'] > 0);

        $observations = [];
        $possibleExplanations = [];
        $suggestedActions = [];

        if (!$hasData) {
            return [
                'insufficient_data'     => true,
                'summary_message'       => self::INSUFFICIENT_DATA_MESSAGE,
                'scope'                 => $revenue['scope'],
                'period'                => $revenue['period'],
                'revenue_summary'       => $revMetrics,
                'booking_summary'       => $bkMetrics,
                'occupancy'             => $occData,
                'comparison'            => $compData,
                'room_performance'      => $rooms['rooms'],
                'peak_hours'            => $peakHours,
                'cancellation_summary'  => $cancellations['metrics'],
                'repeat_customers'      => $repeatCustomers['metrics'],
                'verified_observations' => [self::INSUFFICIENT_DATA_MESSAGE],
                'possible_explanations' => [],
                'suggested_actions'     => [],
            ];
        }

        // 1. Verified numerical observations (zero fabrication)
        $observations[] = sprintf(
            'Trong kỳ %s – trước %s (%s), hệ thống ghi nhận %d đơn đặt (%d hoàn thành, %d đã hủy), thanh toán thành công %sđ, hoàn tiền %sđ và doanh thu Host thực nhận %sđ.',
            $revenue['period']['from'],
            $revenue['period']['to'],
            $revenue['scope']['label'],
            $bkMetrics['total'],
            $bkMetrics['completed'],
            $bkMetrics['cancelled'],
            self::vnd($revMetrics['successful_payments']),
            self::vnd($revMetrics['successful_refunds']),
            self::vnd($revMetrics['host_realized_revenue'])
        );

        if ($compData['realized_change_pct'] !== null) {
            $observations[] = sprintf(
                'Doanh thu thực nhận Host thay đổi %s%% so với kỳ trước (%sđ -> %sđ).',
                ($compData['realized_change_pct'] > 0 ? '+' : '') . $compData['realized_change_pct'],
                self::vnd($compData['previous']['host_realized_revenue']),
                self::vnd($revMetrics['host_realized_revenue'])
            );
        } elseif ($compData['payments_change_pct'] !== null) {
            $observations[] = sprintf(
                'Thanh toán thành công thay đổi %s%% so với kỳ trước (%sđ -> %sđ).',
                ($compData['payments_change_pct'] > 0 ? '+' : '') . $compData['payments_change_pct'],
                self::vnd($compData['previous']['successful_payments']),
                self::vnd($revMetrics['successful_payments'])
            );
        }

        if ($rooms['top_room'] !== null && ($rooms['top_room']['bookings'] > 0 || $rooms['top_room']['host_realized_revenue'] > 0)) {
            $top = $rooms['top_room'];
            $observations[] = sprintf(
                'Phòng nổi bật nhất là "%s" (%s) với %d đơn đặt và doanh thu thực nhận %sđ (công suất %s%%).',
                $top['room_name'],
                $top['studio_name'],
                $top['bookings'],
                self::vnd($top['host_realized_revenue']),
                $top['occupancy_rate']
            );
        }

        if ($occData['status'] === 'available' && $occData['rate'] !== null) {
            $observations[] = sprintf(
                'Công suất sử dụng đạt %s%% (%s / %s giờ mở cửa khả dụng trên %d phòng hoạt động).',
                $occData['rate'],
                $occData['used_hours'],
                $occData['capacity_hours'],
                $occData['active_rooms']
            );
        }

        if ($repeatCustomers['status'] === 'available' && $repeatCustomers['metrics']['repeat_rate_percent'] !== null) {
            $rc = $repeatCustomers['metrics'];
            $observations[] = sprintf(
                'Tỷ lệ khách quay lại đạt %s%% (%d / %d khách đặt trong kỳ đã từng hoàn thành đơn trước đó).',
                $rc['repeat_rate_percent'],
                $rc['returning_customers'],
                $rc['unique_customers']
            );
        }

        // 2. Possible explanations strictly supported by retrieved numbers (never market/competitor guesses)
        if ($compData['realized_change_pct'] !== null && $compData['realized_change_pct'] < 0) {
            $prevCompleted = $compData['previous']['completed_bookings'];
            $currCompleted = $bkMetrics['completed'];
            if ($currCompleted < $prevCompleted) {
                $possibleExplanations[] = sprintf(
                    'Số đơn hoàn thành giảm từ %d xuống %d đơn có thể là nguyên nhân trực tiếp làm giảm doanh thu kết toán kỳ này.',
                    $prevCompleted,
                    $currCompleted
                );
            }
            if ($revMetrics['successful_refunds'] > $compData['previous']['successful_refunds']) {
                $possibleExplanations[] = sprintf(
                    'Giá trị hoàn tiền tăng lên mức %sđ (kỳ trước: %sđ), làm giảm tiền khách ròng thu được.',
                    self::vnd($revMetrics['successful_refunds']),
                    self::vnd($compData['previous']['successful_refunds'])
                );
            }
        }

        if ($bkMetrics['cancellation_rate'] !== null && $bkMetrics['cancellation_rate'] >= 20.0) {
            $possibleExplanations[] = sprintf(
                'Tỷ lệ hủy đang ở mức %s%% (%d/%d đơn), làm hụt tỷ lệ chuyển đổi sang đơn hoàn thành.',
                $bkMetrics['cancellation_rate'],
                $bkMetrics['cancelled'],
                $bkMetrics['total']
            );
        }

        if ($possibleExplanations === []) {
            $possibleExplanations[] = 'Các biến động doanh thu hiện phản ánh đúng số đơn hoàn thành và giao dịch thanh toán/hoàn tiền được ghi nhận trong sổ cái kỳ đã chọn.';
        }

        // 3. Advisory actions only (strictly Host-approved, ZERO vouchers, ZERO auto-changes)
        foreach ($rooms['lowest_rooms'] as $lowRoom) {
            if ($lowRoom['bookings'] === 0 || ($occData['rate'] !== null && $lowRoom['occupancy_rate'] < 15.0)) {
                $suggestedActions[] = sprintf(
                    'Kiểm tra lại mô tả, hình ảnh và lịch trống của phòng "%s" (hiện %d đơn, công suất %s%%) để tối ưu tỷ lệ lấp đầy.',
                    $lowRoom['room_name'],
                    $lowRoom['bookings'],
                    $lowRoom['occupancy_rate']
                );
                break;
            }
        }

        if ($peakHours['status'] === 'available' && !empty($peakHours['low_demand_hours'])) {
            $quietLabels = array_map(static fn(array $h): string => $h['label'], array_slice($peakHours['low_demand_hours'], 0, 2));
            $suggestedActions[] = sprintf(
                'Các khung giờ thấp điểm (%s) hiện ít đơn; bạn có thể cân nhắc điều chỉnh bảng giá thuê theo giờ/buổi trong mục Bảng giá để kích cầu.',
                implode(', ', $quietLabels)
            );
        }

        if ($bkMetrics['cancellation_rate'] !== null && $bkMetrics['cancellation_rate'] >= 15.0) {
            $suggestedActions[] = 'Xem lại chính sách đặt cọc và thời hạn hủy/đổi lịch tại mục Chính sách, đồng thời kiểm tra các phòng có tỷ lệ hủy cao.';
        }

        if ($repeatCustomers['status'] === 'available' && ($repeatCustomers['metrics']['repeat_rate_percent'] ?? 0) < 30.0) {
            $suggestedActions[] = 'Cân nhắc thiết lập hoặc tinh chỉnh chính sách ưu đãi khách quen của Host trong mục Ưu đãi khách quen để khuyến khích khách quay lại.';
        }

        if ($suggestedActions === []) {
            $suggestedActions[] = 'Duy trì chất lượng vận hành trong các khung giờ cao điểm và theo dõi định kỳ tại Báo cáo doanh thu & Số dư hoàn tiền.';
        }

        return [
            'insufficient_data'     => false,
            'summary_message'       => $observations[0],
            'scope'                 => $revenue['scope'],
            'period'                => $revenue['period'],
            'revenue_summary'       => $revMetrics,
            'booking_summary'       => $bkMetrics,
            'occupancy'             => $occData,
            'comparison'            => $compData,
            'room_performance'      => $rooms['rooms'],
            'peak_hours'            => $peakHours,
            'cancellation_summary'  => $cancellations['metrics'],
            'repeat_customers'      => $repeatCustomers['metrics'],
            'verified_observations' => $observations,
            'possible_explanations' => $possibleExplanations,
            'suggested_actions'     => $suggestedActions,
            'advisory_notice'       => 'Mọi gợi ý chỉ mang tính tham khảo; trợ lý không tự động thay đổi giá, chính sách, đơn đặt hay giao dịch tài chính.',
        ];
    }

    public static function vnd(int|float $amount): string
    {
        return number_format((int) round((float) $amount), 0, ',', '.');
    }
}
