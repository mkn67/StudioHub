<?php

declare(strict_types=1);

namespace App\Modules\Insights;

use App\Core\ApiResponse;
use App\Core\Db;
use App\Core\Request;
use PDO;

final class HostInsightController
{
    private HostInsightSynthesizer $synthesizer;
    private HostInsightQAService $qaService;

    public function __construct(
        ?HostInsightSynthesizer $synthesizer = null,
        ?HostInsightQAService $qaService = null,
        ?PDO $pdo = null
    ) {
        $db = $pdo ?? Db::getConnection();
        $toolkit = new HostAnalyticsToolkit($db);
        $this->synthesizer = $synthesizer ?? new HostInsightSynthesizer($toolkit);
        $this->qaService = $qaService ?? new HostInsightQAService($db, $toolkit, $this->synthesizer);
    }

    public function summary(Request $request): void
    {
        $hostId = (int) $request->user()['user_id'];
        $result = $this->synthesizer->buildDashboardInsights($hostId, $request->query());
        ApiResponse::ok($result, 'Lấy phân tích thông minh thành công');
    }

    public function listConversations(Request $request): void
    {
        $hostId = (int) $request->user()['user_id'];
        $items = $this->qaService->listConversations($hostId);
        ApiResponse::ok(['items' => $items], 'Lấy danh sách hội thoại phân tích thành công');
    }

    public function createConversation(Request $request): void
    {
        $hostId = (int) $request->user()['user_id'];
        $conv = $this->qaService->createConversation($hostId, $request->body());
        ApiResponse::created($conv, 'Đã tạo cuộc trò chuyện phân tích mới');
    }

    public function showConversation(Request $request, array $vars): void
    {
        $hostId = (int) $request->user()['user_id'];
        $conv = $this->qaService->getConversation((string) ($vars['id'] ?? ''), $hostId);
        ApiResponse::ok($conv, 'Lấy lịch sử hội thoại phân tích thành công');
    }

    public function askQuestion(Request $request, array $vars): void
    {
        $hostId = (int) $request->user()['user_id'];
        $body = $request->body();
        $question = (string) ($body['question'] ?? '');
        $result = $this->qaService->askQuestion((string) ($vars['id'] ?? ''), $hostId, $question, $body);
        ApiResponse::ok($result, 'Đã phản hồi câu hỏi phân tích');
    }
}
