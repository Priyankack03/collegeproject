<?php

declare(strict_types=1);

namespace App\Models;

use App\Utils\DateUtils;

final class FuelRecordModel
{
    public function __construct(
        public readonly int $id,
        public readonly string $referenceCode,
        public readonly ?int $ticketId,
        public readonly ?string $ticketNumber,
        public readonly int $busId,
        public readonly ?string $busNumber,
        public readonly ?string $busRegistration,
        public readonly ?string $busFuelType,
        public readonly int $driverId,
        public readonly ?string $driverName,
        public readonly float $fuelLitres,
        public readonly float $ratePerLitre,
        public readonly float $totalCost,
        public readonly float $odometerReading,
        public readonly ?float $previousOdometer,
        public readonly ?float $distanceTravelledKm,
        public readonly ?float $calculatedKmpl,
        public readonly bool $isMileageReliable,
        public readonly string $fuelStationName,
        public readonly string $fuelType,
        public readonly mixed $billDate,
        public readonly string $billImageFilename,
        public readonly string $status,
        public readonly ?string $adminRemarks,
        public readonly ?string $correctionNotes,
        public readonly ?int $reviewedBy,
        public readonly ?string $reviewerName,
        public readonly mixed $reviewedAt,
        public readonly mixed $createdAt,
        public readonly mixed $updatedAt,
        public readonly bool $fuelMismatch,
        public readonly ?float $ticketRequestedLitres,
        public readonly ?float $bunkDispensedLitres,
        public readonly ?string $bunkStationName
    ) {
    }

    /** @param array<string, mixed> $m */
    public static function fromMap(array $m): self
    {
        $busFuel = isset($m['bus_fuel_type']) ? (string) $m['bus_fuel_type'] : null;
        $fType = (string) ($m['fuel_type'] ?? 'DIESEL');
        $mismatch = $busFuel !== null && strtoupper($fType) !== strtoupper($busFuel);

        $odo = isset($m['odometer_reading']) ? (float) $m['odometer_reading'] : 0.0;
        $dist = isset($m['distance_travelled_km']) ? (float) $m['distance_travelled_km'] : null;
        $prevOdo = ($dist !== null && $odo > 0.0) ? ($odo - $dist) : null;

        $rel = $m['is_mileage_reliable'] ?? 0;

        return new self(
            id: (int) $m['id'],
            referenceCode: (string) ($m['reference_code'] ?? ''),
            ticketId: isset($m['ticket_id']) ? (int) $m['ticket_id'] : null,
            ticketNumber: isset($m['ticket_number']) ? (string) $m['ticket_number'] : null,
            busId: (int) $m['bus_id'],
            busNumber: isset($m['bus_number']) ? (string) $m['bus_number'] : null,
            busRegistration: isset($m['bus_registration'])
                ? (string) $m['bus_registration']
                : (isset($m['registration_number']) ? (string) $m['registration_number'] : null),
            busFuelType: $busFuel,
            driverId: (int) $m['driver_id'],
            driverName: isset($m['driver_name'])
                ? (string) $m['driver_name']
                : (isset($m['driver_full_name']) ? (string) $m['driver_full_name'] : null),
            fuelLitres: isset($m['fuel_litres']) ? (float) $m['fuel_litres'] : 0.0,
            ratePerLitre: isset($m['rate_per_litre']) ? (float) $m['rate_per_litre'] : 0.0,
            totalCost: isset($m['total_cost']) ? (float) $m['total_cost'] : 0.0,
            odometerReading: $odo,
            previousOdometer: $prevOdo,
            distanceTravelledKm: $dist,
            calculatedKmpl: isset($m['calculated_kmpl']) ? (float) $m['calculated_kmpl'] : null,
            isMileageReliable: $rel === 1 || $rel === true || (string) $rel === '1',
            fuelStationName: (string) ($m['fuel_station_name'] ?? ''),
            fuelType: $fType,
            billDate: $m['bill_date'] ?? null,
            billImageFilename: (string) ($m['bill_image_filename'] ?? ''),
            status: (string) ($m['status'] ?? 'PENDING'),
            adminRemarks: isset($m['admin_remarks']) ? (string) $m['admin_remarks'] : null,
            correctionNotes: isset($m['correction_notes']) ? (string) $m['correction_notes'] : null,
            reviewedBy: isset($m['reviewed_by']) ? (int) $m['reviewed_by'] : null,
            reviewerName: isset($m['reviewer_name']) ? (string) $m['reviewer_name'] : null,
            reviewedAt: $m['reviewed_at'] ?? null,
            createdAt: $m['created_at'] ?? null,
            updatedAt: $m['updated_at'] ?? null,
            fuelMismatch: $mismatch,
            ticketRequestedLitres: isset($m['ticket_requested_litres']) ? (float) $m['ticket_requested_litres'] : null,
            bunkDispensedLitres: isset($m['bunk_dispensed_litres']) ? (float) $m['bunk_dispensed_litres'] : null,
            bunkStationName: isset($m['bunk_station_name']) ? (string) $m['bunk_station_name'] : null
        );
    }

    /** @return array<string, mixed> */
    public function toDict(): array
    {
        return [
            'id' => $this->id,
            'reference_code' => $this->referenceCode,
            'ticket_id' => $this->ticketId,
            'ticket_number' => $this->ticketNumber,
            'bus_id' => $this->busId,
            'bus_number' => $this->busNumber,
            'bus_registration' => $this->busRegistration,
            'bus_fuel_type' => $this->busFuelType,
            'driver_id' => $this->driverId,
            'driver_name' => $this->driverName,
            'fuel_litres' => $this->fuelLitres,
            'rate_per_litre' => $this->ratePerLitre,
            'total_cost' => $this->totalCost,
            'odometer_reading' => $this->odometerReading,
            'previous_odometer' => $this->previousOdometer,
            'distance_travelled_km' => $this->distanceTravelledKm,
            'calculated_kmpl' => $this->calculatedKmpl,
            'mileage_kmpl' => $this->calculatedKmpl,
            'is_mileage_reliable' => $this->isMileageReliable,
            'fuel_station_name' => $this->fuelStationName,
            'fuel_type' => $this->fuelType,
            'bill_date' => DateUtils::formatIsoUtc($this->billDate),
            'bill_date_ist' => DateUtils::formatIstDateTime($this->billDate),
            'bill_image_filename' => $this->billImageFilename,
            'bill_image_url' => '/api/bills/' . $this->billImageFilename,
            'status' => $this->status,
            'admin_remarks' => $this->adminRemarks,
            'correction_notes' => $this->correctionNotes,
            'reviewed_by' => $this->reviewedBy,
            'reviewer_name' => $this->reviewerName,
            'reviewed_at' => DateUtils::formatIsoUtc($this->reviewedAt),
            'reviewed_at_ist' => DateUtils::formatIstDateTime($this->reviewedAt),
            'created_at' => DateUtils::formatIsoUtc($this->createdAt),
            'created_at_ist' => DateUtils::formatIstDateTime($this->createdAt),
            'updated_at' => DateUtils::formatIsoUtc($this->updatedAt),
            'formatted_date' => DateUtils::formatIstDate($this->createdAt),
            'formatted_time' => DateUtils::formatIstTime($this->createdAt),
            'formatted_datetime' => DateUtils::formatIstDateTime($this->createdAt),
            'fuel_mismatch' => $this->fuelMismatch,
            'ticket_requested_litres' => $this->ticketRequestedLitres,
            'bunk_dispensed_litres' => $this->bunkDispensedLitres,
            'bunk_station_name' => $this->bunkStationName,
        ];
    }
}
