<?php

declare(strict_types=1);

namespace App\Modules\Finance;

use App\Core\ApiResponse;
use App\Core\Request;

class HostFinanceController
{
    private HostFinanceService $financeService;

    public function __construct(?HostFinanceService $financeService = null)
    {
        $this->financeService = $financeService ?? new HostFinanceService();
    }

    /**
     * GET /api/host/finance/summary
     */
    public function summary(Request $request): void
    {
        $hostId = (int) $request->user()['user_id'];
        ApiResponse::ok($this->financeService->getHostSummary($hostId), 'Lấy thông tin số dư mô phỏng của Host thành công');
    }

    /**
     * GET /api/host/finance/transactions
     */
    public function transactions(Request $request): void
    {
        $hostId = (int) $request->user()['user_id'];
        $result = $this->financeService->listHostTransactions($hostId, $request->query());
        ApiResponse::ok($result, 'Lấy lịch sử giao dịch tài chính Host thành công');
    }

    /**
     * GET /api/host/finance/transactions/{id}
     */
    public function transactionDetail(Request $request, array $vars = []): void
    {
        $hostId = (int) $request->user()['user_id'];
        $txId = (int) ($vars['id'] ?? $request->param('id') ?? 0);
        $result = $this->financeService->getHostTransactionDetail($hostId, $txId);
        ApiResponse::ok($result, 'Lấy chi tiết giao dịch tài chính Host thành công');
    }

    /**
     * GET /api/host/finance/refunds
     */
    public function refunds(Request $request): void
    {
        $hostId = (int) $request->user()['user_id'];
        $result = $this->financeService->listHostRefunds($hostId, $request->query());
        ApiResponse::ok($result, 'Lấy lịch sử hoàn tiền của Host thành công');
    }
}
