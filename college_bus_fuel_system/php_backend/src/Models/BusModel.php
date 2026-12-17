<?php

declare(strict_types=1);

namespace App\Models;

use App\Constants\BusRouteCatalog;
use App\Utils\DateUtils;

final class BusModel
{
    public function __construct(
        public readonly int $id,
        public readonly string $busNumber,
        public readonly string $registrationNumber,
        public readonly ?string $modelName,
        public readonly float $fuelTankCapacity,
        public readonly string $fuelType,
        public readonly float $currentOdometer,
        public readonly string $status,
        public readonly ?int $assignedDriverId,
        public readonly ?string $assignedDriverName,
        public readonly ?int $routeId,
        public readonly ?string $busRoute,
        public readonly mixed $createdAt,
        public readonly mixed $updatedAt
    ) {
    }

    /** @param array<string, mixed> $m */
    public static function fromMap(array $m): self
    {
        $rawRoute = isset($m['bus_route']) ? (string) $m['bus_route'] : null;
        $normRoute = BusRouteCatalog::normalizeRoute($rawRoute) ?? $rawRoute;

        return new self(
            id: (int) $m['id'],
            busNumber: (string) ($m['bus_number'] ?? ''),
            registrationNumber: (string) ($m['registration_number'] ?? ''),
            modelName: isset($m['model_name']) ? (string) $m['model_name'] : null,
            fuelTankCapacity: isset($m['fuel_tank_capacity']) ? (float) $m['fuel_tank_capacity'] : 150.0,
            fuelType: (string) ($m['fuel_type'] ?? 'DIESEL'),
            currentOdometer: isset($m['current_odometer']) ? (float) $m['current_odometer'] : 0.0,
            status: (string) ($m['status'] ?? 'ACTIVE'),
            assignedDriverId: isset($m['assigned_driver_id']) ? (int) $m['assigned_driver_id'] : null,
            assignedDriverName: isset($m['assigned_driver_name']) ? (string) $m['assigned_driver_name'] : null,
            routeId: isset($m['route_id']) ? (int) $m['route_id'] : null,
            busRoute: $normRoute,
            createdAt: $m['created_at'] ?? null,
            updatedAt: $m['updated_at'] ?? null
        );
    }

    /** @return array<string, mixed> */
    public function toDict(): array
    {
        return [
            'id' => $this->id,
            'bus_number' => $this->busNumber,
            'registration_number' => $this->registrationNumber,
            'model_name' => $this->modelName,
            'fuel_tank_capacity' => $this->fuelTankCapacity,
            'fuel_type' => $this->fuelType,
            'current_odometer' => $this->currentOdometer,
            'status' => $this->status,
            'assigned_driver_id' => $this->assignedDriverId,
            'assigned_driver_name' => $this->assignedDriverName,
            'route_id' => $this->routeId,
            'bus_route' => $this->busRoute,
            'bus_route_stops' => BusRouteCatalog::stopsFor($this->busRoute),
            'created_at' => DateUtils::formatIsoUtc($this->createdAt),
            'created_at_ist' => DateUtils::formatIstDateTime($this->createdAt),
            'updated_at' => DateUtils::formatIsoUtc($this->updatedAt),
        ];
    }
}
