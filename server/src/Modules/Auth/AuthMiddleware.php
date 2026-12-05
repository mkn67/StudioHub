<?php

declare(strict_types=1);

namespace App\Modules\Auth;

use App\Core\Db;
use App\Core\Request;
use App\Exceptions\ApiException;
use App\Modules\Auth\JwtService;
use PDO;

class AuthMiddleware
{
    private JwtService $jwtService;
    private TokenRevocationRepository $revocations;

    public function __construct(?JwtService $jwtService = null, ?TokenRevocationRepository $revocations = null)
    {
        $this->jwtService = $jwtService ?? new JwtService();
        $this->revocations = $revocations ?? new TokenRevocationRepository();
    }

    /**
     * Handle incoming request: authenticate token and reload live user state from DB
     *
     * @param Request $request
     * @param callable $next
     * @return mixed
     * @throws ApiException
     */
    public function handle(Request $request, callable $next): mixed
    {
        $token = $request->bearerToken();

        if ($token === null || trim($token) === '') {
            throw new ApiException(
                401,
                'unauthorized',
                'Yêu cầu mã token xác thực Bearer',
                [
                    [
                        'field'   => 'authorization',
                        'code'    => 'token_missing',
                        'message' => 'Header Authorization Bearer token không tồn tại',
                    ]
                ]
            );
        }

        // Verify token signature and expiration
        $claims = $this->jwtService->verify($token);
        $userId = (int) ($claims['sub'] ?? 0);
        $jti = $claims['jti'] ?? null;

        if ($userId <= 0 || !is_string($jti) || !preg_match('/^[a-f0-9]{64}$/', $jti)) {
            throw new ApiException(
                401,
                'unauthorized',
                'Token thiếu claim định danh hợp lệ',
                [
                    [
                        'field'   => 'token',
                        'code'    => 'invalid_claims',
                        'message' => 'Token cần claim sub và jti hợp lệ',
                    ]
                ]
            );
        }

        if ($this->revocations->isRevoked($jti)) {
            throw new ApiException(401, 'unauthorized', 'Token đã bị thu hồi', [
                ['field' => 'token', 'code' => 'token_revoked', 'message' => 'Đăng nhập lại để tiếp tục'],
            ]);
        }

        // CRITICAL REQUIREMENT (Section 1 & 5.8):
        // Always reload user from DB on every protected request to enforce current status & role
        $pdo = Db::getConnection();
        $stmt = $pdo->prepare('
            SELECT u.user_id, u.role_id, r.role_name AS role, u.full_name, u.email, u.phone, u.status, u.token_valid_after
            FROM users u
            JOIN roles r ON u.role_id = r.role_id
            WHERE u.user_id = ?
            LIMIT 1
        ');
        $stmt->execute([$userId]);
        $user = $stmt->fetch(PDO::FETCH_ASSOC);

        if (!$user) {
            throw new ApiException(
                401,
                'unauthorized',
                'Tài khoản không tồn tại trên hệ thống',
                [
                    [
                        'field'   => 'user',
                        'code'    => 'user_not_found',
                        'message' => 'Người dùng tương ứng với token không tồn tại',
                    ]
                ]
            );
        }

        if ($user['status'] === 'deactivated') {
            throw new ApiException(
                403,
                'account_deactivated',
                'Tài khoản này đã bị vô hiệu hóa',
                [
                    [
                        'field'   => 'status',
                        'code'    => 'account_deactivated',
                        'message' => 'Tài khoản đã bị quản trị viên vô hiệu hóa và thu hồi phiên đăng nhập',
                    ]
                ]
            );
        }

        if ($user['status'] === 'locked') {
            throw new ApiException(
                403,
                'account_locked',
                'Tài khoản của bạn đã bị khóa',
                [
                    [
                        'field'   => 'status',
                        'code'    => 'account_locked',
                        'message' => 'Tài khoản đã bị quản trị viên khóa',
                    ]
                ]
            );
        }

        if (!empty($user['token_valid_after'])) {
            $validAfter = strtotime((string) $user['token_valid_after']);
            $iat = isset($claims['iat']) ? (int) $claims['iat'] : 0;
            if ($validAfter !== false && $iat <= $validAfter) {
                throw new ApiException(401, 'unauthorized', 'Phiên đăng nhập đã bị thu hồi', [
                    ['field' => 'token', 'code' => 'token_revoked', 'message' => 'Đăng nhập lại để tiếp tục'],
                ]);
            }
        }
        unset($user['token_valid_after']);

        // Attach live user to request attributes
        $request->setAttribute('user', $user);
        $request->setAttribute('jwt_claims', $claims);

        return $next($request);
    }
}

