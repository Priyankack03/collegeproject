<?php

declare(strict_types=1);

namespace App\Models;

use App\Constants\BusRouteCatalog;
use App\Utils\DateUtils;
use DateTimeImmutable;

final class TicketModel
{
    public function __construct(
        public readonly int $id,
        public readonly string $ticketNumber,
        public readonly int $driverId,
        public readonly ?string $driverName,
        public readonly ?string $driverUsername,
        public readonly int $busId,
        public readonly ?string $busNumber,
        public readonly ?string $busRegistration,
        public readonly ?string $busRoute,
        public readonly ?float $fuelTankCapacity,
        public readonly string $fuelType,
        public readonly float $requestedLitres,
        public readonly string $reason,
        public readonly float $odometerReading,
        public readonly string $status,
        public readonly ?int $reviewedBy,
        public readonly ?string $reviewerName,
        public readonly mixed $reviewedAt,
        public readonly ?string $rejectionReason,
        public readonly ?string $qrToken,
        public readonly mixed $qrExpiresAt,
        public readonly ?int $bunkUserId,
        public readonly ?string $bunkName,
        public readonly bool $isScanned,
        public readonly mixed $scannedAt,
        public readonly ?float $dispensedLitres,
        public readonly mixed $dispensedAt,
        public readonly string $dispenseStatus,
        public readonly mixed $createdAt,
        public readonly mixed $updatedAt
    ) {
    }

    /** @param array<string, mixed> $m */
    public static function fromMap(array $m): self
    {
        $dispSt = (string) ($m['dispense_status'] ?? 'NOT_DISPENSED');
        $scannedRaw = $m['effective_is_scanned'] ?? ($m['is_scanned'] ?? 0);
        $scannedBool = $scannedRaw === 1
            || $scannedRaw === true
            || (string) $scannedRaw === '1'
            || strtolower((string) $scannedRaw) === 'true'
            || strtoupper($dispSt) === 'DISPENSED';

        $rawRoute = isset($m['bus_route']) ? (string) $m['bus_route'] : null;
        $normRoute = BusRouteCatalog::normalizeRoute($rawRoute) ?? $rawRoute;

        return new self(
            id: (int) $m['id'],
            ticketNumber: (string) ($m['ticket_number'] ?? ''),
            driverId: (int) $m['driver_id'],
            driverName: isset($m['driver_name']) ? (string) $m['driver_name'] : null,
            driverUsername: isset($m['driver_username']) ? (string) $m['driver_username'] : null,
            busId: (int) $m['bus_id'],
            busNumber: isset($m['bus_number']) ? (string) $m['bus_number'] : null,
            busRegistration: isset($m['bus_registration'])
                ? (string) $m['bus_registration']
                : (isset($m['registration_number']) ? (string) $m['registration_number'] : null),
            busRoute: $normRoute,
            fuelTankCapacity: isset($m['fuel_tank_capacity']) ? (float) $m['fuel_tank_capacity'] : null,
            fuelType: (string) ($m['fuel_type'] ?? 'DIESEL'),
            requestedLitres: isset($m['requested_litres']) ? (float) $m['requested_litres'] : 0.0,
            reason: (string) ($m['reason'] ?? ''),
            odometerReading: isset($m['odometer_reading']) ? (float) $m['odometer_reading'] : 0.0,
            status: (string) ($m['status'] ?? 'PENDING'),
            reviewedBy: isset($m['reviewed_by']) ? (int) $m['reviewed_by'] : null,
            reviewerName: isset($m['reviewer_name']) ? (string) $m['reviewer_name'] : null,
            reviewedAt: $m['reviewed_at'] ?? null,
            rejectionReason: isset($m['rejection_reason']) ? (string) $m['rejection_reason'] : null,
            qrToken: isset($m['qr_token']) ? (string) $m['qr_token'] : null,
            qrExpiresAt: $m['qr_expires_at'] ?? null,
            bunkUserId: isset($m['bunk_user_id']) ? (int) $m['bunk_user_id'] : null,
            bunkName: isset($m['bunk_name'])
                ? (string) $m['bunk_name']
                : (isset($m['bunk_full_name']) ? (string) $m['bunk_full_name'] : null),
            isScanned: $scannedBool,
            scannedAt: $m['effective_scanned_at'] ?? ($m['scanned_at'] ?? ($m['dispensed_at'] ?? null)),
            dispensedLitres: isset($m['dispensed_litres']) ? (float) $m['dispensed_litres'] : null,
            dispensedAt: $m['dispensed_at'] ?? null,
            dispenseStatus: $dispSt,
            createdAt: $m['created_at'] ?? null,
            updatedAt: $m['updated_at'] ?? null
        );
    }

    public function effectiveQrExpiresAt(): ?DateTimeImmutable
    {
        $explicit = DateUtils::parseDate($this->qrExpiresAt);
        if ($explicit !== null) {
            return $explicit;
        }
        if (strtoupper($this->status) === 'APPROVED' && trim($this->qrToken ?? '') !== '') {
            $base = DateUtils::parseDate($this->reviewedAt) ?? DateUtils::parseDate($this->createdAt);
            return $base !== null ? DateUtils::addHours($base, 48) : null;
        }
        return null;
    }

    public function isExpired(): bool
    {
        if (strtoupper($this->status) !== 'APPROVED') {
            return false;
        }
        if (strtoupper($this->dispenseStatus) === 'DISPENSED') {
            return false;
        }
        $exp = $this->effectiveQrExpiresAt();
        if ($exp === null) {
            return false;
        }
        return DateUtils::nowUtc() >= $exp;
    }

    /** @return array<string, mixed> */
    public function toDict(): array
    {
        $exp = $this->effectiveQrExpiresAt();
        $expired = $this->isExpired();
        $isProcessed = $this->isScanned
            || strtoupper($this->dispenseStatus) === 'DISPENSED'
            || strtoupper($this->status) === 'BILL_SUBMITTED';

        return [
            'id' => $this->id,
            'ticket_number' => $this->ticketNumber,
            'driver_id' => $this->driverId,
            'driver_name' => $this->driverName,
            'driver_username' => $this->driverUsername,
            'bus_id' => $this->busId,
            'bus_number' => $this->busNumber,
            'bus_registration' => $this->busRegistration,
            'bus_route' => $this->busRoute,
            'fuel_tank_capacity' => $this->fuelTankCapacity,
            'fuel_type' => $this->fuelType,
            'requested_litres' => $this->requestedLitres,
            'reason' => $this->reason,
            'odometer_reading' => $this->odometerReading,
            'status' => $this->status,
            'reviewed_by' => $this->reviewedBy,
            'reviewer_name' => $this->reviewerName,
            'reviewed_at' => DateUtils::formatIsoUtc($this->reviewedAt),
            'reviewed_at_ist' => DateUtils::formatIstDateTime($this->reviewedAt),
            'rejection_reason' => $this->rejectionReason,
            'qr_token' => ($isProcessed || $expired) ? null : $this->qrToken,
            'is_expired' => $expired,
            'qr_expires_at' => DateUtils::formatIsoUtc($exp),
            'qr_expires_at_ist' => DateUtils::formatIstDateTime($exp),
            'bunk_user_id' => $this->bunkUserId,
            'bunk_name' => $this->bunkName,
            'is_scanned' => $this->isScanned,
            'scan_status' => $this->isScanned ? 'Scanned' : 'Not Scanned',
            'scanned_at' => DateUtils::formatIsoUtc($this->scannedAt),
            'scanned_at_ist' => $this->scannedAt !== null ? DateUtils::formatIstDateTime($this->scannedAt) : null,
            'dispensed_litres' => $this->dispensedLitres,
            'dispensed_at' => DateUtils::formatIsoUtc($this->dispensedAt),
            'dispensed_at_ist' => DateUtils::formatIstDateTime($this->dispensedAt),
            'dispense_status' => $this->dispenseStatus,
            'created_at' => DateUtils::formatIsoUtc($this->createdAt),
            'created_at_ist' => DateUtils::formatIstDateTime($this->createdAt),
            'updated_at' => DateUtils::formatIsoUtc($this->updatedAt),
            'formatted_date' => DateUtils::formatIstDate($this->createdAt),
            'formatted_time' => DateUtils::formatIstTime($this->createdAt),
            'formatted_datetime' => DateUtils::formatIstDateTime($this->createdAt),
        ];
    }
}
