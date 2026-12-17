<?php

declare(strict_types=1);

namespace App\Services;

use App\Config\Database;

final class MileageService
{
    public static function calculateRecordMileage(int $recordId): void
    {
        $record = Database::queryOne('SELECT * FROM fuel_records WHERE id = :id', ['id' => $recordId]);
        if ($record === null) {
            return;
        }

        $fuelType = strtoupper((string) ($record['fuel_type'] ?? 'DIESEL'));
        if ($fuelType !== 'DIESEL') {
            Database::execute(
                'UPDATE fuel_records SET distance_travelled_km = NULL, calculated_kmpl = NULL, is_mileage_reliable = 0 WHERE id = :id',
                ['id' => $recordId]
            );
            return;
        }

        $busId = (int) $record['bus_id'];
        $currOdo = isset($record['odometer_reading']) ? (float) $record['odometer_reading'] : 0.0;
        $fuelLitres = isset($record['fuel_litres']) ? (float) $record['fuel_litres'] : 0.0;
        $billDate = (string) ($record['bill_date'] ?? '');

        $prevRow = Database::queryOne(
            "SELECT odometer_reading FROM fuel_records "
            . "WHERE bus_id = :bid AND id != :id AND status = 'APPROVED' AND fuel_type = 'DIESEL' AND bill_date <= :bdate "
            . "ORDER BY bill_date DESC, id DESC LIMIT 1",
            [
                'bid' => $busId,
                'id' => $recordId,
                'bdate' => $billDate,
            ]
        );

        if ($prevRow !== null && $prevRow['odometer_reading'] !== null) {
            $prevOdo = (float) $prevRow['odometer_reading'];
            $distance = $currOdo - $prevOdo;

            if ($distance > 0.0 && $fuelLitres > 0.0) {
                $kmpl = round($distance / $fuelLitres, 2);
                $isReliable = ($kmpl >= 2.0 && $kmpl <= 9.0) ? 1 : 0;
                Database::execute(
                    'UPDATE fuel_records SET distance_travelled_km = :dist, calculated_kmpl = :kmpl, is_mileage_reliable = :rel WHERE id = :id',
                    [
                        'dist' => $distance,
                        'kmpl' => $kmpl,
                        'rel' => $isReliable,
                        'id' => $recordId,
                    ]
                );
            } else {
                Database::execute(
                    'UPDATE fuel_records SET distance_travelled_km = :dist, calculated_kmpl = NULL, is_mileage_reliable = 0 WHERE id = :id',
                    [
                        'dist' => $distance > 0.0 ? $distance : 0.0,
                        'id' => $recordId,
                    ]
                );
            }
        } else {
            Database::execute(
                'UPDATE fuel_records SET distance_travelled_km = NULL, calculated_kmpl = NULL, is_mileage_reliable = 0 WHERE id = :id',
                ['id' => $recordId]
            );
        }
    }
}
