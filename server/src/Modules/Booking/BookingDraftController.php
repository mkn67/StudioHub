<?php

declare(strict_types=1);

namespace App\Modules\Booking;

use App\Core\ApiResponse;
use App\Core\Request;

final class BookingDraftController
{
    private BookingDraftService $draftService;

    public function __construct(?BookingDraftService $draftService = null)
    {
        $this->draftService = $draftService ?? new BookingDraftService();
    }

    public function create(Request $request): void
    {
        $result = $this->draftService->createDraft($request->json(), $request->user());
        if (!empty($result['idempotent_replay'])) {
            ApiResponse::ok($result, 'Đã dùng lại bản nháp đặt phòng còn hiệu lực');
            return;
        }
        ApiResponse::created($result, 'Đã tạo bản nháp đặt phòng');
    }

    public function show(Request $request, array $vars): void
    {
        $draftId = (string) ($vars['draft_id'] ?? '');
        $result = $this->draftService->getDraftForCheckout($draftId, $request->user());
        ApiResponse::ok($result, 'Lấy thông tin bản nháp đặt phòng thành công');
    }
}
