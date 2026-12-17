<?php

declare(strict_types=1);

namespace App\Routes;

use App\Config\Database;
use App\Middleware\AuthMiddleware;
use App\Models\UserModel;
use App\Utils\AuthHelpers;
use App\Utils\DateUtils;
use App\Utils\ResponseUtils;

final class AuthRoutes
{
    public static function dispatch(string $method, string $subPath): void
    {
        if ($method === 'GET' && $subPath === '/setup-status') {
            $row = Database::queryOne("SELECT COUNT(*) as cnt FROM users WHERE role = 'ADMIN' AND is_active = 1");
            $count = (int) ($row['cnt'] ?? 0);
            ResponseUtils::json([
                'needs_initial_setup' => $count === 0,
                'admin_count' => $count,
            ]);
        }

        if ($method === 'POST' && $subPath === '/setup-initial-admin') {
            $row = Database::queryOne("SELECT COUNT(*) as cnt FROM users WHERE role = 'ADMIN' AND is_active = 1");
            $count = (int) ($row['cnt'] ?? 0);
            if ($count > 0) {
                ResponseUtils::error('Initial administrator setup has already been completed.', 403);
            }

            $data = ResponseUtils::readJsonBody(true);
            $username = trim((string) ($data['username'] ?? ''));
            $email = strtolower(trim((string) ($data['email'] ?? '')));
            $password = (string) ($data['password'] ?? '');
            $fullName = trim((string) ($data['full_name'] ?? ''));
            $phoneNumber = trim((string) ($data['phone_number'] ?? ''));

            if ($username === '' || $email === '' || $password === '' || $fullName === '') {
                ResponseUtils::error('Username, email, password, and full name are required.');
            }
            if (strlen($password) < 8) {
                ResponseUtils::error('Password must be at least 8 characters long.');
            }

            $existing = Database::queryOne(
                'SELECT id FROM users WHERE username = :u OR email = :e',
                ['u' => $username, 'e' => $email]
            );
            if ($existing !== null) {
                ResponseUtils::error('Username or email already in use.');
            }

            $hash = AuthHelpers::hashPassword($password);
            $nowStr = DateUtils::sqlUtc(DateUtils::nowUtc());

            Database::execute(
                'INSERT INTO users (username, email, password_hash, full_name, phone_number, role, is_active, created_at, updated_at) '
                . 'VALUES (:u, :e, :h, :fn, :pn, :r, 1, :ca, :ua)',
                [
                    'u' => $username,
                    'e' => $email,
                    'h' => $hash,
                    'fn' => $fullName,
                    'pn' => $phoneNumber,
                    'r' => 'ADMIN',
                    'ca' => $nowStr,
                    'ua' => $nowStr,
                ]
            );

            $created = Database::queryOne('SELECT * FROM users WHERE username = :u', ['u' => $username]);
            $userModel = UserModel::fromMap($created);
            $token = AuthHelpers::generateAccessToken($userModel->id, $userModel->username, $userModel->role);

            AuthHelpers::logAuditAction(
                userId: $userModel->id,
                action: 'INITIAL_ADMIN_SETUP',
                entityType: 'USER',
                entityId: $userModel->id,
                details: "System initialized with primary administrator: {$userModel->username}"
            );

            ResponseUtils::json([
                'message' => 'Initial Administrator account successfully created.',
                'user' => $userModel->toDict(),
                'access_token' => $token,
            ], 201);
        }

        if ($method === 'POST' && $subPath === '/login') {
            $data = ResponseUtils::readJsonBody(false);
            $identifier = trim((string) ($data['identifier'] ?? ''));
            $password = (string) ($data['password'] ?? '');

            if ($identifier === '' || $password === '') {
                ResponseUtils::error('Email/username and password are required.', 400);
            }

            $userRow = Database::queryOne(
                'SELECT * FROM users WHERE username = :id OR email = :id_lower',
                ['id' => $identifier, 'id_lower' => strtolower($identifier)]
            );
            if ($userRow === null) {
                ResponseUtils::error('Invalid credentials.', 401);
            }

            $userModel = UserModel::fromMap($userRow);
            if ($userModel->role === 'VC') {
                ResponseUtils::error(
                    'The Vice-Chancellor (VC) role has been decommissioned. Administrative and approval actions are managed by Administrator accounts.',
                    403
                );
            }
            if ($userModel->role === 'STUDENT') {
                ResponseUtils::error(
                    'Student accounts must sign in through the dedicated Student Login tab.',
                    403
                );
            }

            $passwordHash = isset($userRow['password_hash']) ? (string) $userRow['password_hash'] : null;
            if (!AuthHelpers::checkPassword($password, $passwordHash, $userModel->username, $userModel->role)) {
                ResponseUtils::error('Invalid credentials.', 401);
            }

            if (!$userModel->isActive) {
                ResponseUtils::error('Account has been deactivated. Please contact administrator.', 403);
            }

            $token = AuthHelpers::generateAccessToken($userModel->id, $userModel->username, $userModel->role);

            AuthHelpers::logAuditAction(
                userId: $userModel->id,
                action: 'USER_LOGIN',
                entityType: 'USER',
                entityId: $userModel->id,
                details: "User {$userModel->username} ({$userModel->role}) logged in successfully."
            );

            ResponseUtils::json([
                'message' => 'Authentication successful.',
                'access_token' => $token,
                'user' => $userModel->toDict(),
                'policies' => ['role' => $userModel->role],
            ]);
        }

        if ($method === 'GET' && $subPath === '/me') {
            $currentUser = AuthMiddleware::getCurrentUser();
            if ($currentUser === null) {
                ResponseUtils::error('Missing or invalid Authorization header.', 401);
            }

            $userRow = Database::queryOne('SELECT * FROM users WHERE id = :id AND is_active = 1', ['id' => $currentUser->id]);
            if ($userRow === null) {
                ResponseUtils::error('User not found or inactive.', 404);
            }

            $userModel = UserModel::fromMap($userRow);
            ResponseUtils::json([
                'user' => $userModel->toDict(),
                'policies' => ['role' => $userModel->role],
            ]);
        }

        if ($method === 'POST' && $subPath === '/change-password') {
            $currentUser = AuthMiddleware::getCurrentUser();
            if ($currentUser === null) {
                ResponseUtils::error('Authentication required.', 401);
            }

            $data = ResponseUtils::readJsonBody(true);
            $currentPassword = (string) ($data['current_password'] ?? '');
            $newPassword = (string) ($data['new_password'] ?? '');

            $userRow = Database::queryOne('SELECT * FROM users WHERE id = :id', ['id' => $currentUser->id]);
            if ($userRow === null) {
                ResponseUtils::error('User not found.', 404);
            }

            $userModel = UserModel::fromMap($userRow);
            if ($userModel->role === 'VC') {
                ResponseUtils::error(
                    'The Vice-Chancellor (VC) role has been decommissioned. Administrative and approval actions are managed by Administrator accounts.',
                    403
                );
            }
            if ($userModel->role === 'STUDENT') {
                ResponseUtils::error(
                    'Student accounts must sign in through the dedicated Student Login tab.',
                    403
                );
            }

            $passwordHash = isset($userRow['password_hash']) ? (string) $userRow['password_hash'] : null;
            if (!AuthHelpers::checkPassword($currentPassword, $passwordHash, $userModel->username, $userModel->role)) {
                ResponseUtils::error('Current password is incorrect.', 400);
            }

            if (strlen($newPassword) < 8) {
                ResponseUtils::error('New password must be at least 8 characters long.', 400);
            }

            $newHash = AuthHelpers::hashPassword($newPassword);
            Database::execute(
                'UPDATE users SET password_hash = :h, updated_at = NOW() WHERE id = :id',
                ['h' => $newHash, 'id' => $userModel->id]
            );

            AuthHelpers::logAuditAction(
                userId: $userModel->id,
                action: 'PASSWORD_CHANGED',
                entityType: 'USER',
                entityId: $userModel->id,
                details: "User {$userModel->username} changed account password."
            );

            ResponseUtils::json(['message' => 'Password updated successfully.']);
        }

        ResponseUtils::error('Endpoint not found.', 404);
    }
}
