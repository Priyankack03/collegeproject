<?php

declare(strict_types=1);

namespace App\Services;

use App\Config\Database;
use App\Utils\DateUtils;
use DateTimeImmutable;

final class FuelAnalyticsService
{
    /**
     * Normalized SQL UNION combining submitted fuel_records with confirmed
     * bunk_scanned_bills (DISPENSED) that do not yet have a matching fuel_records row,
     * preventing double-counting while ensuring bunk-dispensed fuel shows immediately.
     */
    public static function unifiedSourceSql(): string
    {
        return "
            SELECT
                r.id,
                r.reference_code,
                r.ticket_id,
                r.bus_id,
                r.driver_id,
                r.fuel_litres,
                r.rate_per_litre,
                r.total_cost,
                r.odometer_reading,
                r.fuel_station_name,
                r.fuel_type,
                r.bill_date,
                r.status,
                r.created_at,
                r.calculated_kmpl,
                r.distance_travelled_km,
                r.is_mileage_reliable,
                u.full_name AS driver_name,
                u.username AS driver_username,
                b.bus_number,
                b.registration_number,
                b.model_name,
                b.fuel_type AS bus_fuel_type
            FROM fuel_records r
            LEFT JOIN users u ON r.driver_id = u.id
            LEFT JOIN buses b ON r.bus_id = b.id
            UNION ALL
            SELECT
                sb.id,
                sb.bill_number AS reference_code,
                sb.ticket_id,
                sb.bus_id,
                sb.driver_id,
                sb.fuel_quantity AS fuel_litres,
                sb.rate_per_litre,
                sb.fuel_amount AS total_cost,
                COALESCE(t.odometer_reading, b.current_odometer, 0) AS odometer_reading,
                sb.fuel_station_name,
                sb.fuel_type,
                COALESCE(t.dispensed_at, sb.scanned_at) AS bill_date,
                'APPROVED' AS status,
                COALESCE(t.dispensed_at, sb.scanned_at) AS created_at,
                NULL AS calculated_kmpl,
                NULL AS distance_travelled_km,
                0 AS is_mileage_reliable,
                COALESCE(u.full_name, sb.driver_name) AS driver_name,
                u.username AS driver_username,
                COALESCE(b.bus_number, sb.bus_number) AS bus_number,
                b.registration_number,
                b.model_name,
                b.fuel_type AS bus_fuel_type
            FROM bunk_scanned_bills sb
            LEFT JOIN fuel_tickets t ON sb.ticket_id = t.id
            LEFT JOIN users u ON sb.driver_id = u.id
            LEFT JOIN buses b ON sb.bus_id = b.id
            WHERE UPPER(sb.status) = 'DISPENSED'
              AND NOT EXISTS (
                  SELECT 1 FROM fuel_records fr WHERE fr.ticket_id = sb.ticket_id
              )
        ";
    }

    public static function latestEventDate(): DateTimeImmutable
    {
        $src = self::unifiedSourceSql();
        $row = Database::queryOne("SELECT bill_date FROM ({$src}) AS unified ORDER BY bill_date DESC LIMIT 1");
        return DateUtils::parseDate($row['bill_date'] ?? null) ?? DateUtils::nowUtc();
    }

    /** @return list<array<string, mixed>> */
    public static function fetchInRange(DateTimeImmutable $startUtc, DateTimeImmutable $endUtc): array
    {
        $src = self::unifiedSourceSql();
        return Database::queryRows(
            "SELECT * FROM ({$src}) AS unified WHERE bill_date >= :s AND bill_date <= :e ORDER BY bill_date DESC, id DESC",
            ['s' => DateUtils::sqlUtc($startUtc), 'e' => DateUtils::sqlUtc($endUtc)]
        );
    }
}
