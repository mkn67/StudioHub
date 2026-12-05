<?php

declare(strict_types=1);

namespace App\Modules\Auth;

use App\Core\Db;
use App\Core\Validator;
use App\Exceptions\ApiException;
use App\Modules\Auth\UserRepository;
use PDO;

class AuthService
{
    private UserRepository $userRepository;
    private JwtService $jwtService;
    private TokenRevocationRepository $tokenRevocations;
    private ?PDO $pdo;

    public function __construct(?UserRepository $userRepository = null, ?JwtService $jwtService = null, ?TokenRevocationRepository $tokenRevocations = null, ?PDO $pdo = null)
    {
        $this->userRepository = $userRepository ?? new UserRepository();
        $this->jwtService = $jwtService ?? new JwtService();
        $this->tokenRevocations = $tokenRevocations ?? new TokenRevocationRepository();
        $this->pdo = $pdo;
    }

    /**
     * Register a new customer account.
     * Rule: Always ignores client 'role' and assigns 'customer' (role_id = 3).
     *
     * @param array $input
     * @return array{token: string, user: array}
     * @throws ApiException
     */
    public function register(array $input): array
    {
        $this->validateStrings($input);
        // 1. Validate input
        Validator::assertValid($input, [
            'full_name' => 'required|min:2|max:100',
            'email'     => 'required|email|max:150',
            'password'  => 'required|min:8',
            'phone'     => 'max:20',
        ]);

        $email = strtolower(trim($input['email']));

        // 2. Check email uniqueness
        if ($this->userRepository->isEmailTaken($email)) {
            throw new ApiException(
                409,
                'email_already_exists',
                'Email này đã được sử dụng trên hệ thống',
                [
                    [
                        'field'   => 'email',
                        'code'    => 'email_exists',
                        'message' => 'Địa chỉ email đã tồn tại',
                    ]
                ]
            );
        }

        // 3. Hash password and persist user (always customer role_id = 3)
        $passwordHash = password_hash($input['password'], PASSWORD_BCRYPT);

        $userId = $this->userRepository->create([
            'role_id'       => 3, // Always customer
            'full_name'     => trim($input['full_name']),
            'email'         => $email,
            'password_hash' => $passwordHash,
            'phone'         => isset($input['phone']) && trim($input['phone']) !== '' ? trim($input['phone']) : null,
            'avatar_url'    => null,
            'status'        => 'active',
        ]);

        // 4. Generate JWT token
        $token = $this->jwtService->generate($userId, ['role' => 'customer']);

        return [
            'token' => $token,
            'user'  => [
                'user_id'    => $userId,
                'full_name'  => trim($input['full_name']),
                'email'      => $email,
                'phone'      => $input['phone'] ?? null,
                'avatar_url' => null,
                'role'       => 'customer',
            ],
        ];
    }

    /**
     * Authenticate user credentials and return JWT token.
     *
     * @param array $input
     * @return array{token: string, user: array}
     * @throws ApiException
     */
    public function login(array $input): array
    {
        $this->validateStrings($input);
        Validator::assertValid($input, [
            'email'    => 'required|email',
            'password' => 'required',
        ]);

        $email = strtolower(trim($input['email']));
        $user = $this->userRepository->findByEmail($email);

        // Same error for non-existent email and wrong password to prevent user enumeration
        if (!$user || !password_verify($input['password'], $user['password_hash'])) {
            throw new ApiException(
                401,
                'invalid_credentials',
                'Email hoặc mật khẩu không chính xác',
                [
                    [
                        'field'   => 'credentials',
                        'code'    => 'invalid_credentials',
                        'message' => 'Thông tin đăng nhập không hợp lệ',
                    ]
                ]
            );
        }

        // Account status checks
        if ($user['status'] === 'deactivated') {
            throw new ApiException(
                403,
                'account_deactivated',
                'Tài khoản này đã bị vô hiệu hóa và không thể đăng nhập',
                [
                    [
                        'field'   => 'status',
                        'code'    => 'account_deactivated',
                        'message' => 'Tài khoản đã bị quản trị viên vô hiệu hóa',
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
                        'message' => 'Vui lòng liên hệ quản trị viên để mở khóa tài khoản',
                    ]
                ]
            );
        }

        $token = $this->jwtService->generate((int) $user['user_id'], ['role' => $user['role']]);

        return [
            'token' => $token,
            'user'  => [
                'user_id'    => (int) $user['user_id'],
                'full_name'  => $user['full_name'],
                'email'      => $user['email'],
                'phone'      => $user['phone'],
                'avatar_url' => $user['avatar_url'],
                'role'       => $user['role'],
            ],
        ];
    }

    /** Revoke the authenticated JWT until its original expiry. */
    public function logout(array $claims): void
    {
        $jti = $claims['jti'] ?? null;
        $expiresAt = filter_var($claims['exp'] ?? null, FILTER_VALIDATE_INT);
        if (!is_string($jti) || !preg_match('/^[a-f0-9]{64}$/', $jti) || $expiresAt === false || $expiresAt <= time()) {
            throw new ApiException(401, 'unauthorized', 'Token không hợp lệ hoặc đã hết hạn');
        }
        $this->tokenRevocations->revoke($jti, $expiresAt);
    }

    /**
     * Retrieve the profile of an authenticated user.
     *
     * @param int $userId
     * @return array
     * @throws ApiException
     */
    public function getProfile(int $userId): array
    {
        $user = $this->userRepository->findById($userId);

        if (!$user) {
            throw new ApiException(404, 'user_not_found', 'Người dùng không tồn tại');
        }

        if ($user['status'] === 'deactivated') {
            throw new ApiException(403, 'account_deactivated', 'Tài khoản này đã bị vô hiệu hóa');
        }

        if ($user['status'] === 'locked') {
            throw new ApiException(403, 'account_locked', 'Tài khoản của bạn đã bị khóa');
        }

        unset($user['password_hash']);

        return $user;
    }

    /**
     * Update user profile and optionally change password.
     *
     * @param int $userId
     * @param array $input
     * @return array
     * @throws ApiException
     */
    public function updateProfile(int $userId, array $input): array
    {
        $this->validateStrings($input);
        $user = $this->userRepository->findById($userId);

        if (!$user) {
            throw new ApiException(404, 'user_not_found', 'Người dùng không tồn tại');
        }

        // Validate basic fields if provided
        Validator::assertValid($input, [
            'full_name'  => 'min:2|max:100',
            'phone'      => 'max:20',
            'avatar_url' => 'max:255',
        ]);

        $updateData = [];

        if (array_key_exists('full_name', $input) && trim((string) $input['full_name']) !== '') {
            $updateData['full_name'] = trim((string) $input['full_name']);
        }

        if (array_key_exists('phone', $input)) {
            $updateData['phone'] = trim((string) $input['phone']) !== '' ? trim((string) $input['phone']) : null;
        }

        if (array_key_exists('address', $input)) {
            $address = trim((string) $input['address']);
            $addressLength = preg_match_all('/./us', $address, $matches);
            if ($addressLength === false || $addressLength > 255) {
                throw new ApiException(400, 'invalid_address', 'Địa chỉ không được vượt quá 255 ký tự');
            }
            $updateData['address'] = $address !== '' ? $address : null;
        }

        if (array_key_exists('date_of_birth', $input)) {
            $dateOfBirth = trim((string) $input['date_of_birth']);
            if ($dateOfBirth === '') {
                $updateData['date_of_birth'] = null;
            } else {
                $parsed = \DateTimeImmutable::createFromFormat('!Y-m-d', $dateOfBirth);
                $dateErrors = \DateTimeImmutable::getLastErrors();
                if ($parsed === false || ($dateErrors !== false && ($dateErrors['warning_count'] > 0 || $dateErrors['error_count'] > 0)) || $parsed->format('Y-m-d') !== $dateOfBirth || $parsed > new \DateTimeImmutable('today')) {
                    throw new ApiException(400, 'invalid_date_of_birth', 'Ngày sinh phải có định dạng YYYY-MM-DD và không ở tương lai');
                }
                $updateData['date_of_birth'] = $dateOfBirth;
            }
        }

        if (array_key_exists('avatar_url', $input)) {
            $updateData['avatar_url'] = trim((string) $input['avatar_url']) !== '' ? trim((string) $input['avatar_url']) : null;
        }

        // Password change logic
        if (!empty($input['new_password'])) {
            if (empty($input['current_password'])) {
                throw new ApiException(
                    400,
                    'current_password_required',
                    'Vui lòng nhập mật khẩu hiện tại để đổi mật khẩu',
                    [
                        [
                            'field'   => 'current_password',
                            'code'    => 'required',
                            'message' => 'Mật khẩu hiện tại là bắt buộc',
                        ]
                    ]
                );
            }

            if (!password_verify((string) $input['current_password'], $user['password_hash'])) {
                throw new ApiException(
                    400,
                    'invalid_current_password',
                    'Mật khẩu hiện tại không chính xác',
                    [
                        [
                            'field'   => 'current_password',
                            'code'    => 'invalid_password',
                            'message' => 'Mật khẩu hiện tại không khớp',
                        ]
                    ]
                );
            }

            if (mb_strlen((string) $input['new_password']) < 8) {
                throw new ApiException(
                    400,
                    'password_too_short',
                    'Mật khẩu mới phải có ít nhất 8 ký tự',
                    [
                        [
                            'field'   => 'new_password',
                            'code'    => 'min_length',
                            'message' => 'Mật khẩu mới phải có tối thiểu 8 ký tự',
                        ]
                    ]
                );
            }

            $updateData['password_hash'] = password_hash((string) $input['new_password'], PASSWORD_BCRYPT);
        }

        if (!empty($updateData)) {
            $this->userRepository->update($userId, $updateData);
        }

        return $this->getProfile($userId);
    }

    /**
     * Request a sandbox password-reset verification code (no SMTP required).
     */
    public function forgotPassword(array $input): array
    {
        $this->validateStrings($input);
        Validator::assertValid($input, [
            'email' => 'required|email|max:150',
        ]);

        $email = strtolower(trim((string) $input['email']));
        $user = $this->userRepository->findByEmail($email);

        $environment = strtolower((string) ($_ENV['APP_ENV'] ?? getenv('APP_ENV') ?: 'production'));
        $isSandbox = in_array($environment, ['dev', 'test', 'local'], true);

        $payload = [
            'delivery'           => $isSandbox ? 'sandbox' : 'unavailable',
            'expires_in_seconds' => 900,
        ];

        if ($user && ($user['status'] ?? 'active') === 'active') {
            $pdo = $this->pdo ?? Db::getConnection();
            $code = str_pad((string) random_int(0, 999999), 6, '0', STR_PAD_LEFT);
            $codeHash = hash('sha256', $code);
            $expiresAt = date('Y-m-d H:i:s', time() + 900);

            $invalidate = $pdo->prepare('UPDATE password_reset_requests SET used_at = NOW() WHERE user_id = ? AND used_at IS NULL');
            $invalidate->execute([(int) $user['user_id']]);

            $insert = $pdo->prepare('INSERT INTO password_reset_requests (user_id, code_hash, expires_at) VALUES (?, ?, ?)');
            $insert->execute([(int) $user['user_id'], $codeHash, $expiresAt]);

            if ($isSandbox) {
                $payload['development_code'] = $code;
            }
        }

        return $payload;
    }

    /**
     * Reset password using sandbox verification code.
     */
    public function resetPassword(array $input): array
    {
        $this->validateStrings($input);
        Validator::assertValid($input, [
            'email'        => 'required|email|max:150',
            'code'         => 'required|min:6|max:12',
            'new_password' => 'required|min:8',
        ]);

        $email = strtolower(trim((string) $input['email']));
        $code = trim((string) $input['code']);
        $newPassword = (string) $input['new_password'];

        $user = $this->userRepository->findByEmail($email);
        if (!$user || ($user['status'] ?? 'active') !== 'active') {
            throw new ApiException(400, 'invalid_reset_code', 'Mã khôi phục không hợp lệ hoặc đã hết hạn');
        }

        $pdo = $this->pdo ?? Db::getConnection();
        $pdo->beginTransaction();
        try {
            $stmt = $pdo->prepare('
                SELECT reset_id, code_hash
                FROM password_reset_requests
                WHERE user_id = ? AND used_at IS NULL AND expires_at > NOW()
                ORDER BY reset_id DESC
                LIMIT 1
                FOR UPDATE
            ');
            $stmt->execute([(int) $user['user_id']]);
            $row = $stmt->fetch(PDO::FETCH_ASSOC);

            if (!$row || !hash_equals((string) $row['code_hash'], hash('sha256', $code))) {
                throw new ApiException(400, 'invalid_reset_code', 'Mã khôi phục không hợp lệ hoặc đã hết hạn');
            }

            $mark = $pdo->prepare('UPDATE password_reset_requests SET used_at = NOW() WHERE reset_id = ?');
            $mark->execute([(int) $row['reset_id']]);

            $pwdUpd = $pdo->prepare('UPDATE users SET password_hash = ?, updated_at = NOW() WHERE user_id = ?');
            $pwdUpd->execute([password_hash($newPassword, PASSWORD_BCRYPT), (int) $user['user_id']]);

            $audit = $pdo->prepare("INSERT INTO audit_logs (user_id, action, entity_type, entity_id, metadata) VALUES (?, 'password_reset_completed', 'users', ?, JSON_OBJECT('mode', 'sandbox'))");
            $audit->execute([(int) $user['user_id'], (int) $user['user_id']]);

            $pdo->commit();
            return ['reset' => true];
        } catch (\Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw $e;
        }
    }

    private function validateStrings(array $input): void
    {
        foreach(['full_name','email','password','phone','avatar_url','new_password','current_password','code'] as $field) {
            if(isset($input[$field]) && !is_string($input[$field])) throw new ApiException(422,'validation_failed','Thông tin phải là chuỗi.',[['field'=>$field,'code'=>'invalid_type','message'=>'Thông tin phải là chuỗi.']]);
        }
        foreach(['password','new_password'] as $field) if(isset($input[$field]) && strlen($input[$field])>72) throw new ApiException(422,'validation_failed','Mật khẩu tối đa 72 byte.',[['field'=>$field,'code'=>'too_long','message'=>'Mật khẩu tối đa 72 byte.']]);
    }
}

