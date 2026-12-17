<?php

declare(strict_types=1);

namespace App\Models;

use App\Utils\DateUtils;

final class UserModel
{
    public function __construct(
        public readonly int $id,
        public readonly string $username,
        public readonly string $email,
        public readonly string $fullName,
        public readonly ?string $phoneNumber,
        public readonly string $role,
        public readonly bool $isActive,
        public readonly mixed $createdAt,
        public readonly mixed $updatedAt
    ) {
    }

    /** @param array<string, mixed> $m */
    public static function fromMap(array $m): self
    {
        $isAct = $m['is_active'] ?? 1;
        return new self(
            id: (int) $m['id'],
            username: (string) ($m['username'] ?? ''),
            email: (string) ($m['email'] ?? ''),
            fullName: (string) ($m['full_name'] ?? ''),
            phoneNumber: isset($m['phone_number']) ? (string) $m['phone_number'] : null,
            role: strtoupper((string) ($m['role'] ?? '')),
            isActive: $isAct === 1 || $isAct === true || (string) $isAct === '1' || strtolower((string) $isAct) === 'true',
            createdAt: $m['created_at'] ?? null,
            updatedAt: $m['updated_at'] ?? null
        );
    }

    /** @return array<string, mixed> */
    public function toDict(): array
    {
        return [
            'id' => $this->id,
            'username' => $this->username,
            'email' => $this->email,
            'full_name' => $this->fullName,
            'phone_number' => $this->phoneNumber ?? '',
            'role' => $this->role,
            'is_active' => $this->isActive,
            'created_at' => DateUtils::formatIsoUtc($this->createdAt),
            'created_at_ist' => DateUtils::formatIstDateTime($this->createdAt),
            'updated_at' => DateUtils::formatIsoUtc($this->updatedAt),
        ];
    }
}
