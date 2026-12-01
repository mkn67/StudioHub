<?php

declare(strict_types=1);

namespace App\Modules\Equipment;

use App\Core\ApiResponse;
use App\Core\Request;
use App\Modules\Equipment\EquipmentService;

class EquipmentController
{
    private EquipmentService $equipmentService;

    public function __construct(?EquipmentService $equipmentService = null)
    {
        $this->equipmentService = $equipmentService ?? new EquipmentService();
    }

    /**
     * GET /api/equipments?studio_id=&category_id=
     */
    public function index(Request $request): void
    {
        $equipments = $this->equipmentService->getEquipments($request->query());
        ApiResponse::success($equipments, 'Lấy danh sách thiết bị thành công', 200);
    }

    /**
     * POST /api/equipments
     * Create equipment (Host only)
     */
    public function create(Request $request): void
    {
        $user = $request->user();
        $body = $request->body();

        \App\Core\Validator::assertValid($body, [
            'studio_id'      => 'required|int|min:1',
            'category_id'    => 'required|int|min:1',
            'name'           => 'required|min:2|max:150',
            'unit_price'     => 'required|numeric|min:0',
            'pricing_unit'   => 'required|in:session,hour',
            'total_quantity' => 'required|int|min:1',
        ]);

        \App\Modules\Shared\OwnershipGuard::assertOwnsStudio((int) $user['user_id'], (int) $body['studio_id']);
        $body['category_id'] = $this->assertCategoryInStudio((int) $user['user_id'], $body['category_id'], (int) $body['studio_id']);

        $res = $this->equipmentService->createEquipment($body);
        ApiResponse::created($res, 'Tạo thiết bị thành công');
    }

    /**
     * PATCH /api/equipments/{id}
     * Update equipment (Host only)
     */
    public function update(Request $request, array $vars): void
    {
        $user = $request->user();
        $equipmentId = (int) ($vars['id'] ?? 0);

        $equipment = \App\Modules\Shared\OwnershipGuard::assertOwnsEquipment((int) $user['user_id'], $equipmentId);

        $body = $request->body();
        if (empty($body)) {
            throw new \App\Exceptions\ApiException(400, 'empty_payload', 'Không có dữ liệu cập nhật');
        }

        if (array_key_exists('studio_id', $body)) {
            throw new \App\Exceptions\ApiException(400, 'cannot_change_studio', 'Không được phép thay đổi studio của thiết bị');
        }

        if (array_key_exists('category_id', $body)) {
            $body['category_id'] = $this->assertCategoryInStudio((int) $user['user_id'], $body['category_id'], (int) $equipment['studio_id']);
        }

        $res = $this->equipmentService->updateEquipment($equipmentId, $body);
        ApiResponse::success($res, 'Cập nhật thiết bị thành công');
    }

    private function assertCategoryInStudio(int $hostId, mixed $rawCategoryId, int $studioId): int
    {
        $categoryId = filter_var($rawCategoryId, FILTER_VALIDATE_INT);
        if ($categoryId === false || $categoryId < 1) {
            throw new \App\Exceptions\ApiException(400, 'invalid_category_id', 'category_id phải là số nguyên dương');
        }
        $category = \App\Modules\Shared\OwnershipGuard::assertOwnsCategory($hostId, (int) $categoryId);
        if ((int) $category['studio_id'] !== $studioId) {
            throw new \App\Exceptions\ApiException(400, 'category_studio_mismatch', 'Danh mục thiết bị không thuộc studio này');
        }
        return (int) $categoryId;
    }

    public function uploadImage(Request $request, array $vars): void
    {
        $userId = (int) $request->user()['user_id'];
        $equipmentId = (int) $vars['id'];
        \App\Modules\Shared\OwnershipGuard::assertOwnsEquipment($userId, $equipmentId);
        $file = $_FILES['image'] ?? [];
        if (!$file) throw new \App\Exceptions\ApiException(400, 'missing_file', 'Vui lòng gửi ảnh trong trường image');
        $isPrimary = filter_var($request->body('is_primary', false), FILTER_VALIDATE_BOOLEAN);
        $url = \App\Modules\Rooms\UploadService::uploadImage($file, 'equipments');
        try {
            $result = $this->equipmentService->uploadImage($equipmentId, $url, (bool) $isPrimary);
        } catch (\Throwable $error) {
            $path = dirname(__DIR__, 3) . '/public' . $url;
            if (is_file($path)) @unlink($path);
            throw $error;
        }
        ApiResponse::created($result, 'Tải ảnh thiết bị thành công');
    }

    public function delete(Request $request, array $vars): void
    {
        $userId = (int) $request->user()['user_id'];
        $equipmentId = (int) $vars['id'];
        \App\Modules\Shared\OwnershipGuard::assertOwnsEquipment($userId, $equipmentId);
        $this->equipmentService->deleteEquipment($equipmentId, $userId);
        ApiResponse::ok(['equipment_id' => $equipmentId, 'deleted' => true], 'Xóa thiết bị vĩnh viễn thành công');
    }
}

