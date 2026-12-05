<?php

declare(strict_types=1);

namespace App\Modules\Admin;

use App\Core\Db;
use App\Exceptions\ApiException;
use App\Modules\Booking\BookingRepository;
use App\Modules\Auth\UserRepository;
use PDO;

class AdminService
{
    private UserRepository $userRepo;
    private BookingRepository $bookingRepo;
    private PDO $pdo;

    public function __construct(
        ?UserRepository $userRepo = null,
        ?BookingRepository $bookingRepo = null,
        ?PDO $pdo = null
    ) {
        $this->pdo = $pdo ?? Db::getConnection();
        $this->userRepo = $userRepo ?? new UserRepository($this->pdo);
        $this->bookingRepo = $bookingRepo ?? new BookingRepository($this->pdo);
    }

    /**
     * List users with optional filter by role, status, search, and pagination
     *
     * @param array $query
     * @return array
     */
    public function listUsers(array $query): array
    {
        $page = max(1, (int) ($query['page'] ?? 1));
        $limit = min(50, max(1, (int) ($query['limit'] ?? 12)));

        $filters = [];
        if (!empty($query['role'])) {
            $filters['role'] = trim((string) $query['role']);
        }
        if (!empty($query['status'])) {
            $filters['status'] = trim((string) $query['status']);
        }
        if (!empty($query['search'])) {
            $filters['search'] = trim((string) $query['search']);
        }

        return $this->userRepo->listUsers($filters, $page, $limit);
    }

    /**
     * Update user status (active / locked)
     * Admin cannot lock own account.
     *
     * @param int $userId
     * @param string $status
     * @param array $adminUser
     * @return array
     * @throws ApiException
     */
    public function updateUserStatus(int $userId, string $status, array $adminUser): array
    {
        $targetUser = $this->userRepo->findById($userId);
        if (!$targetUser) {
            throw new ApiException(404, 'user_not_found', 'Tài khoản người dùng không tồn tại');
        }

        if ($userId === (int) $adminUser['user_id']) {
            throw new ApiException(400, 'cannot_lock_self', 'Không thể tự khóa tài khoản của chính mình');
        }

        if (($targetUser['status'] ?? '') === 'deactivated') {
            throw new ApiException(409, 'user_already_deactivated', 'Tài khoản đã bị vô hiệu hóa; không thể thay đổi trạng thái khóa/mở');
        }

        if (!in_array($status, ['active', 'locked'], true)) {
            throw new ApiException(400, 'invalid_status', "Trạng thái '{$status}' không hợp lệ (hỗ trợ: active, locked)");
        }

        $updatePayload = ['status' => $status];
        if ($status === 'locked') {
            $updatePayload['token_valid_after'] = date('Y-m-d H:i:s');
        }
        $this->userRepo->update($userId, $updatePayload);

        $this->bookingRepo->insertAuditLog(
            (int) $adminUser['user_id'],
            'user_status_updated',
            'users',
            $userId,
            [
                'previous_status' => $targetUser['status'],
                'new_status'      => $status,
                'target_email'    => $targetUser['email'],
            ],
            $this->pdo
        );

        $updated = $this->userRepo->findById($userId);
        unset($updated['password_hash']);
        return $updated;
    }

    /**
     * Update user role (host / customer)
     * Admin cannot change own role and cannot grant admin role via API.
     *
     * @param int $userId
     * @param string $role
     * @param array $adminUser
     * @return array
     * @throws ApiException
     */
    public function updateUserRole(int $userId, string $role, array $adminUser): array
    {
        $targetUser = $this->userRepo->findById($userId);
        if (!$targetUser) {
            throw new ApiException(404, 'user_not_found', 'Tài khoản người dùng không tồn tại');
        }

        if ($userId === (int) $adminUser['user_id']) {
            throw new ApiException(400, 'cannot_change_own_role', 'Không thể tự thay đổi vai trò của chính mình');
        }

        if (($targetUser['status'] ?? '') === 'deactivated') {
            throw new ApiException(409, 'user_already_deactivated', 'Tài khoản đã bị vô hiệu hóa; không thể đổi vai trò');
        }

        if (!in_array($role, ['host', 'customer'], true)) {
            throw new ApiException(
                400,
                'invalid_role',
                "Vai trò '{$role}' không hợp lệ (chỉ có thể gán host hoặc customer qua API)"
            );
        }

        $roleId = $this->userRepo->findRoleIdByName($role);
        if ($roleId === null) {
            throw new ApiException(400, 'role_not_found', "Vai trò '{$role}' không tồn tại trong hệ thống");
        }

        $this->userRepo->update($userId, ['role_id' => $roleId]);

        $this->bookingRepo->insertAuditLog(
            (int) $adminUser['user_id'],
            'user_role_updated',
            'users',
            $userId,
            [
                'previous_role' => $targetUser['role'],
                'new_role'      => $role,
                'target_email'  => $targetUser['email'],
            ],
            $this->pdo
        );

        $updated = $this->userRepo->findById($userId);
        unset($updated['password_hash']);
        return $updated;
    }

    /**
     * Safely deactivate ("Xóa tài khoản") a user account while preserving all historical bookings,
     * payments, refunds, and Host financial ledger records.
     */
    public function deactivateUser(int $userId, array $adminUser, ?string $reason = null): array
    {
        if ($userId <= 0) {
            throw new ApiException(400, 'invalid_user_id', 'Mã tài khoản không hợp lệ');
        }

        if ($userId === (int) $adminUser['user_id']) {
            throw new ApiException(400, 'cannot_delete_self', 'Không thể tự xóa tài khoản quản trị đang đăng nhập');
        }

        $cleanReason = $reason !== null ? trim($reason) : '';
        if (mb_strlen($cleanReason) > 500) {
            throw new ApiException(400, 'invalid_reason', 'Lý do vô hiệu hóa không được vượt quá 500 ký tự');
        }
        $reasonValue = $cleanReason !== '' ? $cleanReason : null;

        $this->pdo->beginTransaction();
        try {
            $lockStmt = $this->pdo->prepare(
                'SELECT u.user_id, u.role_id, r.role_name AS role, u.full_name, u.email, u.status, u.deactivated_at, u.deactivated_by, u.deactivation_reason '
                . 'FROM users u JOIN roles r ON r.role_id = u.role_id WHERE u.user_id = ? FOR UPDATE'
            );
            $lockStmt->execute([$userId]);
            $targetUser = $lockStmt->fetch(PDO::FETCH_ASSOC);

            if (!$targetUser) {
                throw new ApiException(404, 'user_not_found', 'Tài khoản người dùng không tồn tại');
            }

            if ($targetUser['status'] === 'deactivated') {
                $this->pdo->commit();
                $existing = $this->userRepo->findById($userId);
                unset($existing['password_hash']);
                return [
                    'user'                => $existing,
                    'mode'                => 'soft_deactivated',
                    'already_deactivated' => true,
                    'records_preserved'   => true,
                ];
            }

            if ($targetUser['role'] === 'admin') {
                $adminCountStmt = $this->pdo->query(
                    "SELECT COUNT(*) FROM users u JOIN roles r ON r.role_id = u.role_id "
                    . "WHERE r.role_name = 'admin' AND u.status = 'active'"
                );
                $activeAdminCount = (int) $adminCountStmt->fetchColumn();
                if ($activeAdminCount <= 1 && $targetUser['status'] === 'active') {
                    throw new ApiException(
                        409,
                        'cannot_delete_last_admin',
                        'Không thể vô hiệu hóa tài khoản Quản trị viên hoạt động cuối cùng của hệ thống'
                    );
                }
            }

            // Check customer active bookings & unresolved refunds (never auto-cancel or auto-refund)
            $custActiveStmt = $this->pdo->prepare(
                "SELECT COUNT(*) FROM bookings WHERE customer_id = ? "
                . "AND (status IN ('confirmed', 'checked_in') OR (status = 'pending' AND expires_at > NOW()))"
            );
            $custActiveStmt->execute([$userId]);
            if ((int) $custActiveStmt->fetchColumn() > 0) {
                throw new ApiException(
                    409,
                    'account_has_active_obligations',
                    'Tài khoản đang có đơn đặt phòng chưa kết thúc; hãy xử lý hoặc hoàn tất đơn trước khi vô hiệu hóa tài khoản.'
                );
            }

            $custRefundStmt = $this->pdo->prepare(
                "SELECT COUNT(*) FROM booking_refunds br "
                . "JOIN bookings b ON b.booking_id = br.booking_id "
                . "WHERE b.customer_id = ? AND br.status IN ('pending', 'failed')"
            );
            $custRefundStmt->execute([$userId]);
            if ((int) $custRefundStmt->fetchColumn() > 0) {
                throw new ApiException(
                    409,
                    'account_has_active_obligations',
                    'Tài khoản đang có giao dịch hoàn tiền chờ xử lý hoặc cần đối soát; không thể vô hiệu hóa.'
                );
            }

            if ($targetUser['role'] === 'host') {
                $hostBookingStmt = $this->pdo->prepare(
                    "SELECT COUNT(*) FROM bookings b "
                    . "JOIN rooms r ON r.room_id = b.room_id "
                    . "JOIN studios s ON s.studio_id = r.studio_id "
                    . "WHERE s.host_id = ? "
                    . "AND (b.status IN ('confirmed', 'checked_in') OR (b.status = 'pending' AND b.expires_at > NOW()))"
                );
                $hostBookingStmt->execute([$userId]);
                if ((int) $hostBookingStmt->fetchColumn() > 0) {
                    throw new ApiException(
                        409,
                        'account_has_active_obligations',
                        'Chủ Studio đang có đơn đặt phòng chưa kết thúc; không thể vô hiệu hóa tài khoản.'
                    );
                }

                $hostRefundStmt = $this->pdo->prepare(
                    "SELECT COUNT(*) FROM booking_refunds br "
                    . "JOIN bookings b ON b.booking_id = br.booking_id "
                    . "JOIN rooms r ON r.room_id = b.room_id "
                    . "JOIN studios s ON s.studio_id = r.studio_id "
                    . "WHERE s.host_id = ? AND br.status IN ('pending', 'failed')"
                );
                $hostRefundStmt->execute([$userId]);
                if ((int) $hostRefundStmt->fetchColumn() > 0) {
                    throw new ApiException(
                        409,
                        'account_has_active_obligations',
                        'Chủ Studio đang có khoản hoàn tiền chờ đối soát; không thể vô hiệu hóa.'
                    );
                }

                $finStmt = $this->pdo->prepare(
                    'SELECT available_balance, pending_balance FROM host_financial_accounts WHERE host_id = ?'
                );
                $finStmt->execute([$userId]);
                $fin = $finStmt->fetch(PDO::FETCH_ASSOC);
                if ($fin && ((int) $fin['available_balance'] > 0 || (int) $fin['pending_balance'] > 0)) {
                    throw new ApiException(
                        409,
                        'account_has_active_obligations',
                        'Tài khoản Chủ Studio còn số dư khả dụng hoặc tiền chờ quyết toán chưa tất toán; không thể vô hiệu hóa.'
                    );
                }

                $hideStudios = $this->pdo->prepare(
                    "UPDATE studios SET status = 'inactive', updated_at = NOW() WHERE host_id = ? AND status <> 'inactive'"
                );
                $hideStudios->execute([$userId]);
            }

            $now = date('Y-m-d H:i:s');
            $updStmt = $this->pdo->prepare(
                "UPDATE users SET status = 'deactivated', deactivated_at = ?, deactivated_by = ?, "
                . "deactivation_reason = ?, token_valid_after = ?, updated_at = NOW() WHERE user_id = ?"
            );
            $updStmt->execute([$now, (int) $adminUser['user_id'], $reasonValue, $now, $userId]);

            $this->bookingRepo->insertAuditLog(
                (int) $adminUser['user_id'],
                'user_deactivated',
                'users',
                $userId,
                [
                    'previous_status' => $targetUser['status'],
                    'new_status'      => 'deactivated',
                    'target_role'     => $targetUser['role'],
                    'target_email'    => $targetUser['email'],
                    'reason'          => $reasonValue,
                    'records_preserved' => true,
                ],
                $this->pdo
            );

            $this->pdo->commit();
        } catch (\Throwable $e) {
            if ($this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            throw $e;
        }

        $updated = $this->userRepo->findById($userId);
        unset($updated['password_hash']);
        return [
            'user'                => $updated,
            'mode'                => 'soft_deactivated',
            'already_deactivated' => false,
            'records_preserved'   => true,
        ];
    }
}

