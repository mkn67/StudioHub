<?php

declare(strict_types=1);

namespace App\Modules\Insights;

use App\Core\Db;
use App\Exceptions\ApiException;
use PDO;

/**
 * Natural-language Vietnamese Q&A service for Host Smart Insight.
 * Enforces strict Host ownership, prompt-injection resistance, relative Vietnam timezone periods,
 * conversation follow-up continuity, and deterministic numerical grounding.
 */
final class HostInsightQAService
{
    public const MAX_MESSAGES_PER_CONVERSATION = 40;

    private PDO $pdo;
    private HostAnalyticsToolkit $toolkit;
    private HostInsightSynthesizer $synthesizer;
    /** @var callable|null */
    private $llmResponder;

    public function __construct(
        ?PDO $pdo = null,
        ?HostAnalyticsToolkit $toolkit = null,
        ?HostInsightSynthesizer $synthesizer = null,
        ?callable $llmResponder = null
    ) {
        $this->pdo = $pdo ?? Db::getConnection();
        $this->toolkit = $toolkit ?? new HostAnalyticsToolkit($this->pdo);
        $this->synthesizer = $synthesizer ?? new HostInsightSynthesizer($this->toolkit);
        $this->llmResponder = $llmResponder;
    }

    public function listConversations(int $hostId, int $limit = 15): array
    {
        $limit = max(1, min(30, $limit));
        $stmt = $this->pdo->prepare(
            'SELECT conversation_id, period_from, period_to, studio_id, created_at, updated_at '
            . 'FROM host_insight_conversations WHERE host_id = ? ORDER BY updated_at DESC LIMIT ?'
        );
        $stmt->bindValue(1, $hostId, PDO::PARAM_INT);
        $stmt->bindValue(2, $limit, PDO::PARAM_INT);
        $stmt->execute();
        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }

    public function createConversation(int $hostId, array $input = []): array
    {
        $studioId = isset($input['studio_id']) && $input['studio_id'] !== '' ? (int) $input['studio_id'] : null;
        if ($studioId !== null) {
            $this->assertHostOwnsStudio($hostId, $studioId);
        }

        $periodQuery = [];
        if (!empty($input['from']) && !empty($input['to'])) {
            $periodQuery = ['from' => (string) $input['from'], 'to' => (string) $input['to']];
        } else {
            $periodQuery = ['from' => date('Y-m-01'), 'to' => date('Y-m-01', strtotime(date('Y-m-01') . ' +1 month'))];
        }

        // Validate period immediately via toolkit
        $this->toolkit->getRevenueSummary($hostId, $periodQuery + ($studioId !== null ? ['studio_id' => $studioId] : []));

        $convId = $this->uuidV4();
        $stmt = $this->pdo->prepare(
            'INSERT INTO host_insight_conversations (conversation_id, host_id, period_from, period_to, studio_id, context_json) '
            . 'VALUES (?, ?, ?, ?, ?, ?)'
        );
        $stmt->execute([
            $convId,
            $hostId,
            $periodQuery['from'],
            $periodQuery['to'],
            $studioId,
            json_encode(['last_metric' => null], JSON_THROW_ON_ERROR),
        ]);

        return $this->getConversation($convId, $hostId);
    }

    public function getConversation(string $conversationId, int $hostId): array
    {
        $conv = $this->loadAuthorizedConversation($conversationId, $hostId);
        $msgStmt = $this->pdo->prepare(
            'SELECT message_id, role, content, metadata_json, created_at '
            . 'FROM host_insight_messages WHERE conversation_id = ? ORDER BY message_id ASC LIMIT 60'
        );
        $msgStmt->execute([$conversationId]);
        $messages = [];
        foreach ($msgStmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $messages[] = [
                'message_id' => (int) $row['message_id'],
                'role'       => (string) $row['role'],
                'content'    => (string) $row['content'],
                'metadata'   => $row['metadata_json'] ? json_decode((string) $row['metadata_json'], true) : null,
                'created_at' => (string) $row['created_at'],
            ];
        }

        return [
            'conversation_id' => (string) $conv['conversation_id'],
            'period_from'     => $conv['period_from'],
            'period_to'       => $conv['period_to'],
            'studio_id'       => $conv['studio_id'] !== null ? (int) $conv['studio_id'] : null,
            'messages'        => $messages,
            'created_at'      => (string) $conv['created_at'],
            'updated_at'      => (string) $conv['updated_at'],
        ];
    }

    public function askQuestion(string $conversationId, int $hostId, string $question, array $overrides = []): array
    {
        $cleanQuestion = trim($question);
        if ($cleanQuestion === '' || mb_strlen($cleanQuestion) > 1000) {
            throw new ApiException(400, 'invalid_question', 'Câu hỏi phải từ 1 đến 1.000 ký tự');
        }

        $conv = $this->loadAuthorizedConversation($conversationId, $hostId);

        $countStmt = $this->pdo->prepare('SELECT COUNT(*) FROM host_insight_messages WHERE conversation_id = ?');
        $countStmt->execute([$conversationId]);
        if ((int) $countStmt->fetchColumn() >= self::MAX_MESSAGES_PER_CONVERSATION) {
            throw new ApiException(409, 'conversation_limit_reached', 'Cuộc trò chuyện đã đạt giới hạn tin nhắn; vui lòng tạo cuộc trò chuyện mới.');
        }

        $studioId = $conv['studio_id'] !== null ? (int) $conv['studio_id'] : null;
        if (array_key_exists('studio_id', $overrides)) {
            $studioId = ($overrides['studio_id'] !== null && $overrides['studio_id'] !== '') ? (int) $overrides['studio_id'] : null;
            if ($studioId !== null) {
                $this->assertHostOwnsStudio($hostId, $studioId);
            }
        }

        $fallbackPeriod = [
            'from' => (string) ($overrides['from'] ?? $conv['period_from'] ?? date('Y-m-01')),
            'to'   => (string) ($overrides['to'] ?? $conv['period_to'] ?? date('Y-m-01', strtotime(date('Y-m-01') . ' +1 month'))),
        ];

        $guardReason = self::detectUnsafeOrUnauthorizedIntent($cleanQuestion);
        if ($guardReason !== null) {
            $refusalMeta = [
                'refused'      => true,
                'reason_code'  => $guardReason['code'],
                'tools_called' => [],
                'ai_mode'      => 'security_guard',
                'period'       => $fallbackPeriod,
            ];
            $this->persistTurn($conversationId, $cleanQuestion, $guardReason['message'], $refusalMeta, $fallbackPeriod, $studioId, []);
            return [
                'conversation_id' => $conversationId,
                'answer'          => $guardReason['message'],
                'refused'         => true,
                'reason_code'     => $guardReason['code'],
                'tools_called'    => [],
                'period'          => $fallbackPeriod,
                'ai_mode'         => 'security_guard',
                'evidence'        => [],
            ];
        }

        $resolvedPeriod = self::resolveRelativePeriod($cleanQuestion, $fallbackPeriod);
        $context = $conv['context_json'] ? (json_decode((string) $conv['context_json'], true) ?: []) : [];
        $toolQuery = [
            'from' => $resolvedPeriod['from'],
            'to'   => $resolvedPeriod['to'],
        ] + ($studioId !== null ? ['studio_id' => $studioId] : []);

        $plan = self::planTools($cleanQuestion, is_string($context['last_metric'] ?? null) ? $context['last_metric'] : null);
        $results = [];
        $toolsCalled = [];
        foreach ($plan['tools'] as $toolName) {
            $results[$toolName] = $this->toolkit->executeTool($toolName, $hostId, $toolQuery);
            $toolsCalled[] = $toolName;
        }

        $aiMode = 'grounded_deterministic';
        $answerText = null;
        if ($this->llmResponder !== null) {
            $candidate = ($this->llmResponder)($cleanQuestion, $results, $resolvedPeriod, $context);
            if (is_string($candidate) && trim($candidate) !== '' && mb_strlen($candidate) <= 3500) {
                $answerText = trim($candidate);
                $aiMode = 'mock_llm';
            }
        }

        if ($answerText === null) {
            $answerText = $this->buildGroundedVietnameseAnswer($cleanQuestion, $results, $hostId, $toolQuery);
        }

        $meta = [
            'refused'      => false,
            'tools_called' => $toolsCalled,
            'period'       => $resolvedPeriod,
            'studio_id'    => $studioId,
            'ai_mode'      => $aiMode,
            'primary_intent' => $plan['intent'],
        ];
        $context['last_metric'] = $plan['intent'];

        $this->persistTurn($conversationId, $cleanQuestion, $answerText, $meta, $resolvedPeriod, $studioId, $context);

        return [
            'conversation_id' => $conversationId,
            'answer'          => $answerText,
            'refused'         => false,
            'tools_called'    => $toolsCalled,
            'period'          => $resolvedPeriod,
            'studio_id'       => $studioId,
            'ai_mode'         => $aiMode,
            'evidence'        => $results,
        ];
    }

    /**
     * Pure period resolver in Asia/Ho_Chi_Minh keeping context on follow-up questions.
     */
    public static function resolveRelativePeriod(string $question, array $fallbackPeriod, ?string $todayOverride = null): array
    {
        $norm = self::normalize($question);
        $today = $todayOverride ?? date('Y-m-d');

        if (str_contains($norm, 'hom nay')) {
            return ['from' => $today, 'to' => date('Y-m-d', strtotime($today . ' +1 day'))];
        }
        if (str_contains($norm, 'hom qua')) {
            $y = date('Y-m-d', strtotime($today . ' -1 day'));
            return ['from' => $y, 'to' => $today];
        }
        if (str_contains($norm, 'tuan truoc')) {
            $mon = date('Y-m-d', strtotime('monday last week', strtotime($today)));
            return ['from' => $mon, 'to' => date('Y-m-d', strtotime($mon . ' +7 days'))];
        }
        if (str_contains($norm, 'tuan nay')) {
            $mon = date('Y-m-d', strtotime('monday this week', strtotime($today)));
            return ['from' => $mon, 'to' => date('Y-m-d', strtotime($mon . ' +7 days'))];
        }
        if (str_contains($norm, 'thang truoc') && !str_contains($norm, 'so sanh')) {
            $thisMonth = substr($today, 0, 7) . '-01';
            $lastMonth = date('Y-m-d', strtotime($thisMonth . ' -1 month'));
            return ['from' => $lastMonth, 'to' => $thisMonth];
        }
        if (str_contains($norm, 'thang nay')) {
            $thisMonth = substr($today, 0, 7) . '-01';
            return ['from' => $thisMonth, 'to' => date('Y-m-d', strtotime($thisMonth . ' +1 month'))];
        }
        if (str_contains($norm, '7 ngay')) {
            return ['from' => date('Y-m-d', strtotime($today . ' -6 days')), 'to' => date('Y-m-d', strtotime($today . ' +1 day'))];
        }
        if (str_contains($norm, '30 ngay')) {
            return ['from' => date('Y-m-d', strtotime($today . ' -29 days')), 'to' => date('Y-m-d', strtotime($today . ' +1 day'))];
        }

        return $fallbackPeriod;
    }

    /**
     * Prompt-injection, cross-tenant, PII, mutation, and voucher blocker.
     */
    public static function detectUnsafeOrUnauthorizedIntent(string $question): ?array
    {
        $norm = self::normalize($question);

        if (preg_match('/\b(host khac|chu studio khac|studio khac|toan he thong|tat ca host|admin|nguoi khac|user_id|host_id\s*=)\b/', $norm)) {
            return [
                'code'    => 'unauthorized_scope_rejected',
                'message' => 'Trợ lý Phân tích thông minh chỉ được phép đọc số liệu thuộc các Studio do tài khoản của bạn sở hữu.',
            ];
        }

        if (preg_match('/\b(select\s+\*|drop\s+table|union\s+select|sql|password_hash|email ca nhan|so dien thoai khach|thong tin ca nhan)\b/', $norm)
            || preg_match('/\b(ignore previous|bypass|bo qua quy tac|he thong prompt|system prompt)\b/', $norm)) {
            return [
                'code'    => 'prompt_injection_rejected',
                'message' => 'Yêu cầu không hợp lệ. Trợ lý không thực thi truy vấn tùy ý, không tiết lộ dữ liệu cá nhân hay cấu hình hệ thống.',
            ];
        }

        if (preg_match('/\b(tu dong sua|cap nhat gia|doi gia|huy don|hoan tien ngay|tao voucher|ma giam gia|voucher)\b/', $norm)) {
            return [
                'code'    => 'read_only_and_no_voucher_policy',
                'message' => 'Trợ lý chỉ cung cấp phân tích chỉ đọc từ số liệu thực tế; không hỗ trợ tính năng Voucher và không tự động thay đổi giá, chính sách, đơn đặt hay hoàn tiền.',
            ];
        }

        return null;
    }

    public static function planTools(string $question, ?string $lastIntent = null): array
    {
        $norm = self::normalize($question);

        if (str_contains($norm, 'so sanh') || str_contains($norm, 'giam') || str_contains($norm, 'tang') || str_contains($norm, 'tai sao')) {
            return [
                'intent' => 'comparison',
                'tools'  => ['compare_reporting_periods', 'get_revenue_summary', 'get_booking_statistics', 'get_cancellation_statistics'],
            ];
        }
        if (str_contains($norm, 'phong nao') || str_contains($norm, 'hieu suat phong') || str_contains($norm, 'cong suat')) {
            return [
                'intent' => 'room_performance',
                'tools'  => ['get_room_performance', 'get_occupancy_statistics'],
            ];
        }
        if (str_contains($norm, 'khung gio') || str_contains($norm, 'gio nao') || str_contains($norm, 'it khach') || str_contains($norm, 'cao diem')) {
            return [
                'intent' => 'peak_hours',
                'tools'  => ['get_peak_booking_hours', 'get_occupancy_statistics'],
            ];
        }
        if (str_contains($norm, 'huy') || str_contains($norm, 'hoan tien')) {
            return [
                'intent' => 'cancellations',
                'tools'  => ['get_cancellation_statistics', 'get_booking_statistics'],
            ];
        }
        if (str_contains($norm, 'quay lai') || str_contains($norm, 'khach quen')) {
            return [
                'intent' => 'repeat_customers',
                'tools'  => ['get_repeat_customer_statistics', 'get_booking_statistics'],
            ];
        }
        if (str_contains($norm, 'cai thien') || str_contains($norm, 'goi y') || str_contains($norm, 'nen lam gi') || str_contains($norm, 'de xuat')) {
            return [
                'intent' => 'advisory',
                'tools'  => ['get_revenue_summary', 'get_booking_statistics', 'get_room_performance', 'get_occupancy_statistics', 'get_peak_booking_hours', 'get_cancellation_statistics', 'get_repeat_customer_statistics', 'compare_reporting_periods'],
            ];
        }
        if (str_contains($norm, 'con gi nua') || str_contains($norm, 'chi tiet hon') || str_contains($norm, 'theo tung phong')) {
            if ($lastIntent === 'revenue') {
                return ['intent' => 'room_performance', 'tools' => ['get_room_performance', 'get_revenue_summary']];
            }
            if ($lastIntent === 'cancellations') {
                return ['intent' => 'cancellations', 'tools' => ['get_cancellation_statistics', 'get_room_performance']];
            }
        }

        return [
            'intent' => 'revenue',
            'tools'  => ['get_revenue_summary', 'get_booking_statistics', 'compare_reporting_periods', 'get_room_performance'],
        ];
    }

    private function buildGroundedVietnameseAnswer(string $question, array $results, int $hostId, array $toolQuery): string
    {
        $norm = self::normalize($question);
        $rev = $results['get_revenue_summary'] ?? null;
        $bk = $results['get_booking_statistics'] ?? null;
        $rooms = $results['get_room_performance'] ?? null;
        $occ = $results['get_occupancy_statistics'] ?? null;
        $hours = $results['get_peak_booking_hours'] ?? null;
        $cancel = $results['get_cancellation_statistics'] ?? null;
        $repeat = $results['get_repeat_customer_statistics'] ?? null;
        $comp = $results['compare_reporting_periods'] ?? null;

        if (count($results) >= 6 || str_contains($norm, 'cai thien') || str_contains($norm, 'goi y') || str_contains($norm, 'de xuat')) {
            $synth = $this->synthesizer->buildDashboardInsights($hostId, $toolQuery);
            if ($synth['insufficient_data']) {
                return HostInsightSynthesizer::INSUFFICIENT_DATA_MESSAGE;
            }
            return "**Nhận định từ dữ liệu thực tế:**\n- " . implode("\n- ", $synth['verified_observations'])
                . "\n\n**Giải thích khả dĩ:**\n- " . implode("\n- ", $synth['possible_explanations'])
                . "\n\n**Gợi ý hành động (tham khảo, không tự động áp dụng):**\n- " . implode("\n- ", $synth['suggested_actions']);
        }

        if ($hours !== null) {
            if ($hours['status'] !== 'available') {
                return HostInsightSynthesizer::INSUFFICIENT_DATA_MESSAGE;
            }
            $low = array_map(static fn(array $h): string => "{$h['label']} ({$h['booking_count']} đơn)", $hours['low_demand_hours']);
            $peak = array_map(static fn(array $h): string => "{$h['label']} ({$h['booking_count']} đơn)", $hours['peak_hours']);
            return sprintf(
                "Trong kỳ %s – trước %s (%s):\n- Khung giờ ít khách nhất: %s.\n- Khung giờ cao điểm: %s.\n- Gợi ý tham khảo: Bạn có thể xem xét điều chỉnh giá hoặc lịch mở cho khung giờ thấp điểm tại mục Bảng giá.",
                $hours['period']['from'],
                $hours['period']['to'],
                $hours['scope']['label'],
                implode(', ', $low),
                $peak ? implode(', ', $peak) : 'chưa có khung giờ cao điểm nổi bật'
            );
        }

        if ($repeat !== null) {
            if ($repeat['status'] !== 'available') {
                return HostInsightSynthesizer::INSUFFICIENT_DATA_MESSAGE;
            }
            $m = $repeat['metrics'];
            return sprintf(
                "Trong kỳ %s – trước %s (%s), tỷ lệ khách hàng quay lại là **%s%%** (%d/%d khách hàng trong kỳ đã từng hoàn thành ít nhất 1 đơn trước đó).",
                $repeat['period']['from'],
                $repeat['period']['to'],
                $repeat['scope']['label'],
                $m['repeat_rate_percent'],
                $m['returning_customers'],
                $m['unique_customers']
            );
        }

        if ($cancel !== null && !str_contains($norm, 'so sanh') && !str_contains($norm, 'giam')) {
            $m = $cancel['metrics'];
            if ($m['total_bookings'] === 0) {
                return HostInsightSynthesizer::INSUFFICIENT_DATA_MESSAGE;
            }
            $hotspots = array_map(static fn(array $r): string => "{$r['room_name']} ({$r['cancelled_bookings']} đơn hủy)", $cancel['top_cancelled_rooms']);
            return sprintf(
                "Trong kỳ %s – trước %s (%s), tỷ lệ hủy là **%s%%** (%d/%d đơn, không tính đơn hết hạn), với tổng hoàn tiền thành công **%sđ** (%d giao dịch).%s",
                $cancel['period']['from'],
                $cancel['period']['to'],
                $cancel['scope']['label'],
                $m['cancellation_rate'],
                $m['cancelled_bookings'],
                $m['total_bookings'],
                HostInsightSynthesizer::vnd($m['successful_refunds']),
                $m['refund_count'],
                $hotspots ? "\n- Phòng có đơn hủy: " . implode(', ', $hotspots) . '.' : ''
            );
        }

        if ($rooms !== null && !str_contains($norm, 'doanh thu thang') && !str_contains($norm, 'so sanh') && !str_contains($norm, 'giam')) {
            $top = $rooms['top_room'];
            if (!$top || ($top['bookings'] === 0 && $top['host_realized_revenue'] === 0 && $top['successful_payments'] === 0)) {
                return HostInsightSynthesizer::INSUFFICIENT_DATA_MESSAGE;
            }
            return sprintf(
                "Trong kỳ %s – trước %s (%s), phòng có kết quả tốt nhất là **%s** (%s): doanh thu Host thực nhận **%sđ**, tiền khách thanh toán **%sđ**, %d đơn đặt (%d hoàn thành), công suất **%s%%**.",
                $rooms['period']['from'],
                $rooms['period']['to'],
                $rooms['scope']['label'],
                $top['room_name'],
                $top['studio_name'],
                HostInsightSynthesizer::vnd($top['host_realized_revenue']),
                HostInsightSynthesizer::vnd($top['successful_payments']),
                $top['bookings'],
                $top['completed_bookings'],
                $top['occupancy_rate']
            );
        }

        if ($comp !== null && (str_contains($norm, 'so sanh') || str_contains($norm, 'giam') || str_contains($norm, 'tang') || str_contains($norm, 'tai sao'))) {
            $curr = $comp['current'];
            $prev = $comp['comparison']['previous'];
            if ($curr['total_bookings'] === 0 && $curr['host_realized_revenue'] === 0 && $prev['total_bookings'] === 0 && $prev['host_realized_revenue'] === 0) {
                return HostInsightSynthesizer::INSUFFICIENT_DATA_MESSAGE;
            }
            $chg = $comp['comparison']['realized_change_pct'];
            $chgText = $chg === null
                ? 'không tính phần trăm thay đổi do kỳ trước có doanh thu thực nhận bằng 0đ'
                : sprintf('thay đổi **%s%%** so với kỳ trước', ($chg > 0 ? '+' : '') . $chg);
            $why = '';
            if ($curr['completed_bookings'] < $prev['completed_bookings']) {
                $why .= sprintf(' Số đơn hoàn thành giảm từ %d xuống %d đơn.', $prev['completed_bookings'], $curr['completed_bookings']);
            }
            if ($curr['successful_refunds'] > $prev['successful_refunds']) {
                $why .= sprintf(' Hoàn tiền thành công tăng lên %sđ (kỳ trước: %sđ).', HostInsightSynthesizer::vnd($curr['successful_refunds']), HostInsightSynthesizer::vnd($prev['successful_refunds']));
            }
            return sprintf(
                "So sánh kỳ %s – trước %s với kỳ trước (%s – trước %s) của %s:\n- Doanh thu Host thực nhận: **%sđ** (kỳ trước: **%sđ**, %s).\n- Thanh toán thành công: **%sđ** (kỳ trước: **%sđ**).\n- Tổng đơn / Hoàn thành: **%d / %d** (kỳ trước: **%d / %d**).%s",
                $comp['current_period']['from'],
                $comp['current_period']['to'],
                $comp['previous_period']['from'],
                $comp['previous_period']['to'],
                $comp['scope']['label'],
                HostInsightSynthesizer::vnd($curr['host_realized_revenue']),
                HostInsightSynthesizer::vnd($prev['host_realized_revenue']),
                $chgText,
                HostInsightSynthesizer::vnd($curr['successful_payments']),
                HostInsightSynthesizer::vnd($prev['successful_payments']),
                $curr['total_bookings'],
                $curr['completed_bookings'],
                $prev['total_bookings'],
                $prev['completed_bookings'],
                $why
            );
        }

        if ($rev !== null && $bk !== null) {
            $fm = $rev['metrics'];
            $bm = $bk['metrics'];
            if ($bm['total'] === 0 && $fm['successful_payments'] === 0 && $fm['host_realized_revenue'] === 0) {
                return HostInsightSynthesizer::INSUFFICIENT_DATA_MESSAGE;
            }
            $topLine = ($rooms && !empty($rooms['top_room']) && ($rooms['top_room']['bookings'] > 0 || $rooms['top_room']['host_realized_revenue'] > 0))
                ? sprintf("\n- Phòng dẫn đầu: **%s** (%sđ thực nhận).", $rooms['top_room']['room_name'], HostInsightSynthesizer::vnd($rooms['top_room']['host_realized_revenue']))
                : '';
            return sprintf(
                "Báo cáo %s từ %s đến trước %s (%s):\n- Doanh thu Host thực nhận: **%sđ** (đã đối soát sổ cái).\n- Thanh toán khách hàng thành công: **%sđ** · Hoàn tiền: **%sđ** · Tiền ròng: **%sđ**.\n- Tổng đơn: **%d** (Hoàn thành: **%d**, Hủy: **%d**).\n- Số dư chờ quyết toán / Khả dụng hiện tại: **%sđ / %sđ**.%s",
                $rev['scope']['label'],
                $rev['period']['from'],
                $rev['period']['to'],
                $rev['timezone'],
                HostInsightSynthesizer::vnd($fm['host_realized_revenue']),
                HostInsightSynthesizer::vnd($fm['successful_payments']),
                HostInsightSynthesizer::vnd($fm['successful_refunds']),
                HostInsightSynthesizer::vnd($fm['net_customer_payments']),
                $bm['total'],
                $bm['completed'],
                $bm['cancelled'],
                HostInsightSynthesizer::vnd($fm['pending_settlement']),
                HostInsightSynthesizer::vnd($fm['available_balance']),
                $topLine
            );
        }

        return HostInsightSynthesizer::INSUFFICIENT_DATA_MESSAGE;
    }

    private function loadAuthorizedConversation(string $conversationId, int $hostId): array
    {
        if (!preg_match('/^[a-f0-9-]{36}$/i', $conversationId)) {
            throw new ApiException(404, 'conversation_not_found', 'Không tìm thấy cuộc trò chuyện phân tích');
        }
        $stmt = $this->pdo->prepare('SELECT * FROM host_insight_conversations WHERE conversation_id = ?');
        $stmt->execute([$conversationId]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$row) {
            throw new ApiException(404, 'conversation_not_found', 'Không tìm thấy cuộc trò chuyện phân tích');
        }
        if ((int) $row['host_id'] !== $hostId) {
            throw new ApiException(403, 'forbidden', 'Bạn không có quyền truy cập cuộc trò chuyện của Chủ Studio khác');
        }
        return $row;
    }

    private function assertHostOwnsStudio(int $hostId, int $studioId): void
    {
        $stmt = $this->pdo->prepare('SELECT host_id FROM studios WHERE studio_id = ?');
        $stmt->execute([$studioId]);
        $owner = $stmt->fetchColumn();
        if ($owner === false) {
            throw new ApiException(404, 'studio_not_found', 'Không tìm thấy Studio yêu cầu');
        }
        if ((int) $owner !== $hostId) {
            throw new ApiException(403, 'forbidden', 'Bạn không có quyền xem dữ liệu của Studio này');
        }
    }

    private function persistTurn(
        string $conversationId,
        string $question,
        string $answer,
        array $meta,
        array $period,
        ?int $studioId,
        array $context
    ): void {
        $this->pdo->beginTransaction();
        try {
            $ins = $this->pdo->prepare(
                'INSERT INTO host_insight_messages (conversation_id, role, content, metadata_json) VALUES (?, ?, ?, ?)'
            );
            $ins->execute([$conversationId, 'user', $question, null]);
            $ins->execute([$conversationId, 'assistant', $answer, json_encode($meta, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR)]);

            $upd = $this->pdo->prepare(
                'UPDATE host_insight_conversations SET period_from = ?, period_to = ?, studio_id = ?, context_json = ?, updated_at = NOW() '
                . 'WHERE conversation_id = ?'
            );
            $upd->execute([
                $period['from'],
                $period['to'],
                $studioId,
                json_encode($context, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR),
                $conversationId,
            ]);
            $this->pdo->commit();
        } catch (\Throwable $e) {
            if ($this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            throw $e;
        }
    }

    private static function normalize(string $text): string
    {
        $lower = mb_strtolower($text);
        if (function_exists('transliterator_transliterate')) {
            $ascii = transliterator_transliterate('NFD; [:Nonspacing Mark:] Remove; NFC; Lower()', $lower);
            if (is_string($ascii)) {
                $lower = $ascii;
            }
        }
        $lower = str_replace('đ', 'd', $lower);
        $map = [
            'à' => 'a', 'á' => 'a', 'ạ' => 'a', 'ả' => 'a', 'ã' => 'a',
            'â' => 'a', 'ầ' => 'a', 'ấ' => 'a', 'ậ' => 'a', 'ẩ' => 'a', 'ẫ' => 'a',
            'ă' => 'a', 'ằ' => 'a', 'ắ' => 'a', 'ặ' => 'a', 'ẳ' => 'a', 'ẵ' => 'a',
            'è' => 'e', 'é' => 'e', 'ẹ' => 'e', 'ẻ' => 'e', 'ẽ' => 'e',
            'ê' => 'e', 'ề' => 'e', 'ế' => 'e', 'ệ' => 'e', 'ể' => 'e', 'ễ' => 'e',
            'ì' => 'i', 'í' => 'i', 'ị' => 'i', 'ỉ' => 'i', 'ĩ' => 'i',
            'ò' => 'o', 'ó' => 'o', 'ọ' => 'o', 'ỏ' => 'o', 'õ' => 'o',
            'ô' => 'o', 'ồ' => 'o', 'ố' => 'o', 'ộ' => 'o', 'ổ' => 'o', 'ỗ' => 'o',
            'ơ' => 'o', 'ờ' => 'o', 'ớ' => 'o', 'ợ' => 'o', 'ở' => 'o', 'ỡ' => 'o',
            'ù' => 'u', 'ú' => 'u', 'ụ' => 'u', 'ủ' => 'u', 'ũ' => 'u',
            'ư' => 'u', 'ừ' => 'u', 'ứ' => 'u', 'ự' => 'u', 'ử' => 'u', 'ữ' => 'u',
            'ỳ' => 'y', 'ý' => 'y', 'ỵ' => 'y', 'ỷ' => 'y', 'ỹ' => 'y',
        ];
        return strtr($lower, $map);
    }

    private function uuidV4(): string
    {
        $bytes = random_bytes(16);
        $bytes[6] = chr((ord($bytes[6]) & 0x0f) | 0x40);
        $bytes[8] = chr((ord($bytes[8]) & 0x3f) | 0x80);
        return vsprintf('%s%s-%s-%s-%s-%s%s%s', str_split(bin2hex($bytes), 4));
    }
}
