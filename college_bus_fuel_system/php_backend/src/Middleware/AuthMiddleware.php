<?php

declare(strict_types=1);

namespace App\Middleware;

use App\Config\Database;
use App\Utils\AuthHelpers;
use App\Utils\ResponseUtils;

final class UserContext
{
    public function __construct(
        public readonly int $id,
        public readonly string $username,
        public readonly string $email,
        public readonly string $fullName,
        public readonly string $role,
        public readonly ?string $phoneNumber,
        public readonly bool $isActive
    ) {
    }

    /** @param array<string, mixed> $row */
    public static function fromRow(array $row): self
    {
        $isAct = $row['is_active'] ?? 1;
        return new self(
            id: (int) $row['id'],
            username: (string) ($row['username'] ?? ''),
            email: (string) ($row['email'] ?? ''),
            fullName: (string) ($row['full_name'] ?? ''),
            role: strtoupper((string) ($row['role'] ?? '')),
            phoneNumber: isset($row['phone_number']) ? (string) $row['phone_number'] : null,
            isActive: $isAct === 1 || $isAct === true || (string) $isAct === '1' || strtolower((string) $isAct) === 'true'
        );
    }
}

final class AuthMiddleware
{
    private static ?UserContext $currentUser = null;
    private static bool $resolved = false;

    public static function getCurrentUser(): ?UserContext
    {
        if (self::$resolved) {
            return self::$currentUser;
        }
        self::$resolved = true;

        $token = self::extractToken();
        if ($token === null || $token === '') {
            return null;
        }

        $payload = AuthHelpers::verifyToken($token);
        if ($payload === null || !isset($payload['user_id'])) {
            return null;
        }

        $userId = (int) $payload['user_id'];
        if ($userId <= 0) {
            return null;
        }

        $userRow = Database::queryOne(
            'SELECT * FROM users WHERE id = :id AND is_active = 1',
            ['id' => $userId]
        );
        if ($userRow === null) {
            return null;
        }

        self::$currentUser = UserContext::fromRow($userRow);
        return self::$currentUser;
    }

    /** @param list<string> $allowedRoles */
    public static function requireRole(array $allowedRoles): UserContext
    {
        $user = self::getCurrentUser();
        if ($user === null) {
            ResponseUtils::error('Authentication required. Missing or expired session token.', 401);
        }

        $normalized = array_map(static fn (string $r): string => strtoupper($r), $allowedRoles);
        if (!in_array($user->role, $normalized, true)) {
            ResponseUtils::error('Forbidden. You do not have permission to access this resource.', 403);
        }

        return $user;
    }

    private static function extractToken(): ?string
    {
        $authHeader = $_SERVER['HTTP_AUTHORIZATION']
            ?? $_SERVER['REDIRECT_HTTP_AUTHORIZATION']
            ?? null;

        if ($authHeader === null && function_exists('getallheaders')) {
            $headers = getallheaders();
            if (is_array($headers)) {
                foreach ($headers as $name => $value) {
                    if (strtolower((string) $name) === 'authorization') {
                        $authHeader = (string) $value;
                        break;
                    }
                }
            }
        }

        if (is_string($authHeader) && str_starts_with(strtolower($authHeader), 'bearer ')) {
            return trim(substr($authHeader, 7));
        }

        if (isset($_GET['token']) && is_string($_GET['token']) && $_GET['token'] !== '') {
            return trim($_GET['token']);
        }

        return null;
    }
}
