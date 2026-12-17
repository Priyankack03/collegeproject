<?php

declare(strict_types=1);

namespace App\Routes;

use App\Config\Database;
use App\Middleware\AuthMiddleware;
use App\Models\UserModel;
use App\Utils\AuthHelpers;
use App\Utils\DateUtils;
use App\Utils\ResponseUtils;

final class UserRoutes
{
    public static function dispatch(string $method, string $subPath): void
    {
        if ($method === 'GET' && ($subPath === '' || $subPath === '/')) {
            AuthMiddleware::requireRole(['ADMIN']);

            $where = '1=1';
            $params = [];

            $role = $_GET['role'] ?? null;
            if (is_string($role) && $role !== '') {
                $where .= ' AND role = :r';
                $params['r'] = strtoupper($role);
            }

            $isActive = $_GET['is_active'] ?? null;
            if (is_string($isActive) && $isActive !== '') {
                $where .= ' AND is_active = :act';
                $params['act'] = (strtolower($isActive) === 'true' || $isActive === '1') ? 1 : 0;
            }

            $rows = Database::queryRows("SELECT * FROM users WHERE {$where} ORDER BY id ASC", $params);
            $users = array_map(static fn (array $r): array => UserModel::fromMap($r)->toDict(), $rows);
            ResponseUtils::json(['users' => $users]);
        }

        if ($method === 'POST' && ($subPath === '' || $subPath === '/')) {
            $admin = AuthMiddleware::requireRole(['ADMIN']);
            $data = ResponseUtils::readJsonBody(true);

            $username = trim((string) ($data['username'] ?? ''));
            $email = strtolower(trim((string) ($data['email'] ?? '')));
            $fullName = trim((string) ($data['full_name'] ?? ''));
            $phoneNumber = trim((string) ($data['phone_number'] ?? ''));
            $role = strtoupper(trim((string) ($data['role'] ?? 'DRIVER')));
            $password = (string) ($data['password'] ?? '');

            if (!in_array($role, ['DRIVER', 'PETROL_BUNK', 'STUDENT'], true)) {
                ResponseUtils::error('Invalid role permission. Must be DRIVER, PETROL_BUNK, or STUDENT.');
            }
            if ($username === '' || $email === '' || $fullName === '' || $password === '') {
                ResponseUtils::error('Username, email, full name, and initial password are required.');
            }
            if (strlen($password) < 8) {
                ResponseUtils::error('Password must be at least 8 characters long.');
            }

            if (Database::queryOne('SELECT id FROM users WHERE username = :u', ['u' => $username]) !== null) {
                ResponseUtils::error('Username is already taken.');
            }
            if (Database::queryOne('SELECT id FROM users WHERE email = :e', ['e' => $email]) !== null) {
                ResponseUtils::error('Email address is already in use.');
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
                    'r' => $role,
                    'ca' => $nowStr,
                    'ua' => $nowStr,
                ]
            );

            $inserted = Database::queryOne('SELECT * FROM users WHERE username = :u', ['u' => $username]);
            $userModel = UserModel::fromMap($inserted);

            if ($role === 'STUDENT') {
                Database::execute(
                    'INSERT IGNORE INTO student_profiles (user_id, selected_stop_name) VALUES (:uid, NULL)',
                    ['uid' => $userModel->id]
                );
            }

            AuthHelpers::logAuditAction(
                userId: $admin->id,
                action: 'USER_CREATED',
                entityType: 'USER',
                entityId: $userModel->id,
                userRole: $admin->role,
                moduleName: 'User Accounts',
                details: "Created {$role} account: {$username} ({$fullName})",
                previousState: null,
                newState: [
                    'username' => $username,
                    'full_name' => $fullName,
                    'role' => $role,
                    'is_active' => true,
                ]
            );

            ResponseUtils::json([
                'message' => "User {$username} created successfully with role {$role}.",
                'user' => $userModel->toDict(),
            ], 201);
        }

        if ($method === 'PUT' && preg_match('#^/(\d+)$#', $subPath, $m) === 1) {
            $admin = AuthMiddleware::requireRole(['ADMIN']);
            $targetId = (int) $m[1];

            $userRow = Database::queryOne('SELECT * FROM users WHERE id = :id', ['id' => $targetId]);
            if ($userRow === null) {
                ResponseUtils::error('User not found', 404);
            }
            $oldUser = UserModel::fromMap($userRow);

            $data = ResponseUtils::readJsonBody(true);
            $fullName = array_key_exists('full_name', $data) ? trim((string) $data['full_name']) : $oldUser->fullName;
            $email = array_key_exists('email', $data) ? strtolower(trim((string) $data['email'])) : $oldUser->email;
            $phone = array_key_exists('phone_number', $data) ? trim((string) $data['phone_number']) : ($oldUser->phoneNumber ?? '');
            $requestedRole = array_key_exists('role', $data) ? strtoupper(trim((string) $data['role'])) : $oldUser->role;

            if ($fullName === '' || $email === '') {
                ResponseUtils::error('Full name and email are required.');
            }
            if ($oldUser->role !== 'ADMIN' && !in_array($requestedRole, ['DRIVER', 'PETROL_BUNK', 'STUDENT'], true)) {
                ResponseUtils::error('Invalid role permission. Must be DRIVER, PETROL_BUNK, or STUDENT.');
            }

            $effectiveRole = $oldUser->role === 'ADMIN' ? 'ADMIN' : $requestedRole;

            $existingEmail = Database::queryOne(
                'SELECT id FROM users WHERE email = :e AND id != :id',
                ['e' => $email, 'id' => $targetId]
            );
            if ($existingEmail !== null) {
                ResponseUtils::error('Email address is already in use by another account.');
            }

            Database::execute(
                'UPDATE users SET full_name = :fn, email = :e, phone_number = :pn, role = :r, updated_at = NOW() WHERE id = :id',
                ['fn' => $fullName, 'e' => $email, 'pn' => $phone, 'r' => $effectiveRole, 'id' => $targetId]
            );

            $updatedRow = Database::queryOne('SELECT * FROM users WHERE id = :id', ['id' => $targetId]);
            $updatedUser = UserModel::fromMap($updatedRow);
            $roleChanged = $oldUser->role !== $updatedUser->role;

            AuthHelpers::logAuditAction(
                userId: $admin->id,
                action: $roleChanged ? 'USER_ROLE_CHANGED' : 'USER_UPDATED',
                entityType: 'USER',
                entityId: $targetId,
                userRole: $admin->role,
                moduleName: 'User Accounts',
                details: $roleChanged
                    ? "Changed role permission for {$updatedUser->username} from {$oldUser->role} to {$updatedUser->role}"
                    : "Updated account details for {$updatedUser->username} ({$fullName})",
                previousState: [
                    'full_name' => $oldUser->fullName,
                    'email' => $oldUser->email,
                    'role' => $oldUser->role,
                ],
                newState: [
                    'full_name' => $updatedUser->fullName,
                    'email' => $updatedUser->email,
                    'role' => $updatedUser->role,
                ]
            );

            ResponseUtils::json([
                'message' => "Account {$updatedUser->username} updated successfully.",
                'user' => $updatedUser->toDict(),
            ]);
        }

        if ($method === 'DELETE' && preg_match('#^/(\d+)$#', $subPath, $m) === 1) {
            $admin = AuthMiddleware::requireRole(['ADMIN']);
            $targetId = (int) $m[1];

            if ($targetId === $admin->id) {
                ResponseUtils::error('You cannot delete your own administrative account.', 400);
            }

            $userRow = Database::queryOne('SELECT * FROM users WHERE id = :id', ['id' => $targetId]);
            if ($userRow === null) {
                ResponseUtils::error('User not found', 404);
            }
            $oldUser = UserModel::fromMap($userRow);

            $ticketRef = Database::queryOne(
                'SELECT COUNT(*) as cnt FROM fuel_tickets WHERE driver_id = :id1 OR bunk_user_id = :id2 OR reviewed_by = :id3',
                ['id1' => $targetId, 'id2' => $targetId, 'id3' => $targetId]
            );
            $recRef = Database::queryOne(
                'SELECT COUNT(*) as cnt FROM fuel_records WHERE driver_id = :id1 OR reviewed_by = :id2',
                ['id1' => $targetId, 'id2' => $targetId]
            );
            $billRef = Database::queryOne(
                'SELECT COUNT(*) as cnt FROM bunk_scanned_bills WHERE driver_id = :id1 OR bunk_user_id = :id2',
                ['id1' => $targetId, 'id2' => $targetId]
            );

            $hasHistory = ((int) ($ticketRef['cnt'] ?? 0)) > 0
                || ((int) ($recRef['cnt'] ?? 0)) > 0
                || ((int) ($billRef['cnt'] ?? 0)) > 0;

            if ($hasHistory) {
                ResponseUtils::error(
                    "Cannot delete {$oldUser->username} because fuel tickets or scanned bills reference this account. Deactivate the account instead.",
                    409
                );
            }

            $uBus = Database::queryOne('SELECT bus_route FROM buses WHERE assigned_driver_id = :id LIMIT 1', ['id' => $targetId]);
            Database::execute('UPDATE buses SET assigned_driver_id = NULL WHERE assigned_driver_id = :id', ['id' => $targetId]);
            Database::execute('DELETE FROM users WHERE id = :id', ['id' => $targetId]);

            AuthHelpers::logAuditAction(
                userId: $admin->id,
                action: 'USER_DELETED',
                entityType: 'USER',
                entityId: $targetId,
                userRole: $admin->role,
                moduleName: 'User Accounts',
                busRoute: isset($uBus['bus_route']) ? (string) $uBus['bus_route'] : null,
                details: "Deleted user account {$oldUser->username} ({$oldUser->fullName}, {$oldUser->role})",
                previousState: [
                    'username' => $oldUser->username,
                    'full_name' => $oldUser->fullName,
                    'role' => $oldUser->role,
                ],
                newState: null
            );

            ResponseUtils::json(['message' => "Account {$oldUser->username} deleted successfully."]);
        }

        if ($method === 'PUT' && preg_match('#^/(\d+)/status$#', $subPath, $m) === 1) {
            $admin = AuthMiddleware::requireRole(['ADMIN']);
            $targetId = (int) $m[1];

            if ($targetId === $admin->id) {
                ResponseUtils::error('You cannot deactivate your own administrative account.', 400);
            }

            $userRow = Database::queryOne('SELECT * FROM users WHERE id = :id', ['id' => $targetId]);
            if ($userRow === null) {
                ResponseUtils::error('User not found', 404);
            }
            $oldUser = UserModel::fromMap($userRow);

            $data = ResponseUtils::readJsonBody(false);
            if (array_key_exists('is_active', $data)) {
                $newStatus = $data['is_active'] === true || $data['is_active'] === 1 || (string) $data['is_active'] === '1';
            } else {
                $newStatus = !$oldUser->isActive;
            }

            Database::execute(
                'UPDATE users SET is_active = :act, updated_at = NOW() WHERE id = :id',
                ['act' => $newStatus ? 1 : 0, 'id' => $targetId]
            );

            $updatedRow = Database::queryOne('SELECT * FROM users WHERE id = :id', ['id' => $targetId]);
            $userModel = UserModel::fromMap($updatedRow);
            $statusLabel = $userModel->isActive ? 'Active' : 'Inactive';

            AuthHelpers::logAuditAction(
                userId: $admin->id,
                action: 'USER_STATUS_UPDATED',
                entityType: 'USER',
                entityId: $targetId,
                userRole: $admin->role,
                moduleName: 'User Accounts',
                details: "Set user {$userModel->username} active status to {$statusLabel}",
                previousState: ['is_active' => $oldUser->isActive],
                newState: ['is_active' => $userModel->isActive]
            );

            ResponseUtils::json([
                'message' => "User {$userModel->username} status updated to {$statusLabel}.",
                'user' => $userModel->toDict(),
            ]);
        }

        if ($method === 'PUT' && preg_match('#^/(\d+)/reset-password$#', $subPath, $m) === 1) {
            $admin = AuthMiddleware::requireRole(['ADMIN']);
            $targetId = (int) $m[1];

            $userRow = Database::queryOne('SELECT * FROM users WHERE id = :id', ['id' => $targetId]);
            if ($userRow === null) {
                ResponseUtils::error('User not found', 404);
            }

            $data = ResponseUtils::readJsonBody(true);
            $newPassword = (string) ($data['new_password'] ?? '');
            if (strlen($newPassword) < 8) {
                ResponseUtils::error('New password must be at least 8 characters long.', 400);
            }

            $newHash = AuthHelpers::hashPassword($newPassword);
            Database::execute(
                'UPDATE users SET password_hash = :h, updated_at = NOW() WHERE id = :id',
                ['h' => $newHash, 'id' => $targetId]
            );

            AuthHelpers::logAuditAction(
                userId: $admin->id,
                action: 'ADMIN_PASSWORD_RESET',
                entityType: 'USER',
                entityId: $targetId,
                userRole: $admin->role,
                moduleName: 'User Accounts',
                details: "Admin {$admin->username} reset password for user {$userRow['username']}",
                previousState: ['password' => '***'],
                newState: ['password' => 'Reset by Admin']
            );

            ResponseUtils::json(['message' => "Password for user {$userRow['username']} successfully reset."]);
        }

        ResponseUtils::error('Endpoint not found.', 404);
    }
}
