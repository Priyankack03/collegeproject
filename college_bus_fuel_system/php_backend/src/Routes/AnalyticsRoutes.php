<?php

declare(strict_types=1);

namespace App\Routes;

use App\Config\Database;
use App\Middleware\AuthMiddleware;
use App\Services\FuelAnalyticsService;
use App\Utils\DateUtils;
use App\Utils\ResponseUtils;
use DateInterval;
use DateTimeImmutable;

final class AnalyticsRoutes
{
    public static function dispatch(string $method, string $subPath): void
    {
        if ($method === 'GET' && $subPath === '/overview') {
            AuthMiddleware::requireRole(['ADMIN']);

            $unifiedSql = FuelAnalyticsService::unifiedSourceSql();

            $appRow = Database::queryOne(
                "SELECT COALESCE(SUM(total_cost), 0) as spend, COALESCE(SUM(fuel_litres), 0) as litres "
                . "FROM ({$unifiedSql}) AS u WHERE status = 'APPROVED' AND fuel_type = 'DIESEL'"
            );
            $approvedSpend = (float) ($appRow['spend'] ?? 0.0);
            $approvedLitres = (float) ($appRow['litres'] ?? 0.0);

            $nowIst = DateUtils::nowIst();
            $y = (int) $nowIst->format('Y');
            $m = (int) $nowIst->format('n');
            $startOfMonthStr = sprintf('%04d-%02d-01 00:00:00', $y, $m);
            $nextMonth = $m === 12 ? 1 : $m + 1;
            $nextYear = $m === 12 ? $y + 1 : $y;
            $startOfNextMonthStr = sprintf('%04d-%02d-01 00:00:00', $nextYear, $nextMonth);

            $monthRow = Database::queryOne(
                "SELECT COALESCE(SUM(total_cost), 0) as spend, COALESCE(SUM(fuel_litres), 0) as litres "
                . "FROM ({$unifiedSql}) AS u WHERE status = 'APPROVED' AND fuel_type = 'DIESEL' AND bill_date >= :sm AND bill_date < :snm",
                ['sm' => $startOfMonthStr, 'snm' => $startOfNextMonthStr]
            );
            $monthSpend = (float) ($monthRow['spend'] ?? 0.0);
            $monthLitres = (float) ($monthRow['litres'] ?? 0.0);

            $pendingRow = Database::queryOne(
                "SELECT COUNT(*) as cnt, COALESCE(SUM(total_cost), 0) as spend FROM fuel_records WHERE status = 'PENDING'"
            );
            $pendingCount = (int) ($pendingRow['cnt'] ?? 0);
            $pendingSpend = (float) ($pendingRow['spend'] ?? 0.0);

            $totalBusesRow = Database::queryOne('SELECT COUNT(*) as cnt FROM buses');
            $totalBuses = (int) ($totalBusesRow['cnt'] ?? 0);
            $activeDieselRow = Database::queryOne("SELECT COUNT(*) as cnt FROM buses WHERE status = 'ACTIVE' AND fuel_type = 'DIESEL'");
            $activeDieselBuses = (int) ($activeDieselRow['cnt'] ?? 0);

            $statusCounts = [];
            foreach (['APPROVED', 'PENDING', 'REJECTED', 'CORRECTION_REQUIRED'] as $st) {
                $sRow = Database::queryOne(
                    "SELECT COUNT(*) as cnt, COALESCE(SUM(total_cost), 0) as spend FROM ({$unifiedSql}) AS u WHERE status = :st",
                    ['st' => $st]
                );
                $sp = (float) ($sRow['spend'] ?? 0.0);
                $statusCounts[$st] = [
                    'count' => (int) ($sRow['cnt'] ?? 0),
                    'spend' => $sp,
                    'total_cost' => $sp,
                ];
            }

            $buses = Database::queryRows('SELECT * FROM buses ORDER BY id ASC');
            $busEfficiency = [];
            $totalKmplSum = 0.0;
            $totalKmplCount = 0;

            foreach ($buses as $bus) {
                $bid = (int) $bus['id'];
                $bRecRow = Database::queryOne(
                    "SELECT COALESCE(SUM(fuel_litres), 0) as lit, COALESCE(SUM(total_cost), 0) as sp "
                    . "FROM ({$unifiedSql}) AS u WHERE bus_id = :bid AND status = 'APPROVED' AND fuel_type = 'DIESEL'",
                    ['bid' => $bid]
                );
                $bLitres = (float) ($bRecRow['lit'] ?? 0.0);
                $bSpend = (float) ($bRecRow['sp'] ?? 0.0);

                $reliableRows = Database::queryRows(
                    "SELECT calculated_kmpl, distance_travelled_km FROM fuel_records "
                    . "WHERE bus_id = :bid AND status = 'APPROVED' AND fuel_type = 'DIESEL' AND is_mileage_reliable = 1",
                    ['bid' => $bid]
                );

                $avgKmpl = null;
                $distKm = 0.0;
                if ($reliableRows !== []) {
                    $sumKmpl = 0.0;
                    $sumDist = 0.0;
                    foreach ($reliableRows as $rr) {
                        $sumKmpl += (float) ($rr['calculated_kmpl'] ?? 0.0);
                        $sumDist += (float) ($rr['distance_travelled_km'] ?? 0.0);
                    }
                    $avgKmpl = round($sumKmpl / count($reliableRows), 2);
                    $distKm = round($sumDist, 2);

                    $totalKmplSum += $sumKmpl;
                    $totalKmplCount += count($reliableRows);
                }

                $busEfficiency[] = [
                    'bus_id' => $bid,
                    'bus_number' => $bus['bus_number'],
                    'registration_number' => $bus['registration_number'],
                    'fuel_type' => $bus['fuel_type'] ?? 'DIESEL',
                    'current_odometer' => (float) ($bus['current_odometer'] ?? 0.0),
                    'total_diesel_litres' => round($bLitres, 2),
                    'total_diesel_spend' => round($bSpend, 2),
                    'total_litres' => round($bLitres, 2),
                    'total_spend' => round($bSpend, 2),
                    'reliable_avg_kmpl' => $avgKmpl,
                    'reliable_distance_km' => $distKm,
                    'reliable_samples_count' => count($reliableRows),
                ];
            }

            $avgFleetKmpl = $totalKmplCount > 0 ? round($totalKmplSum / $totalKmplCount, 2) : null;

            $recentRows = Database::queryRows(
                "SELECT id, reference_code, bus_number, driver_name, fuel_litres, total_cost, status, bill_date, created_at "
                . "FROM ({$unifiedSql}) AS u ORDER BY created_at DESC LIMIT 5"
            );
            $recent = array_map(static fn (array $r): array => [
                'id' => (int) $r['id'],
                'reference_code' => $r['reference_code'],
                'bus_number' => $r['bus_number'],
                'driver_name' => $r['driver_name'],
                'fuel_litres' => (float) ($r['fuel_litres'] ?? 0.0),
                'total_cost' => (float) ($r['total_cost'] ?? 0.0),
                'status' => $r['status'],
                'bill_date' => DateUtils::formatIsoUtc($r['bill_date'] ?? null),
                'created_at' => DateUtils::formatIsoUtc($r['created_at'] ?? null),
                'created_at_ist' => DateUtils::formatIstDateTime($r['created_at'] ?? null),
            ], $recentRows);

            ResponseUtils::json([
                'total_spend' => round($approvedSpend, 2),
                'total_diesel_spend' => round($approvedSpend, 2),
                'total_litres' => round($approvedLitres, 2),
                'total_diesel_litres' => round($approvedLitres, 2),
                'current_month_diesel_spend' => round($monthSpend, 2),
                'current_month_diesel_litres' => round($monthLitres, 2),
                'current_month_label' => DateUtils::formatIstDate($nowIst),
                'pending_review_count' => $pendingCount,
                'pending_review_spend' => round($pendingSpend, 2),
                'active_buses' => $activeDieselBuses,
                'total_buses' => $totalBuses,
                'average_fleet_kmpl' => $avgFleetKmpl,
                'average_diesel_kmpl' => $avgFleetKmpl,
                'status_distribution' => $statusCounts,
                'bus_efficiency' => $busEfficiency,
                'recent_submissions' => $recent,
            ]);
        }

        if ($method === 'GET' && $subPath === '/monthly-trends') {
            AuthMiddleware::requireRole(['ADMIN']);

            $unifiedSql = FuelAnalyticsService::unifiedSourceSql();
            $rows = Database::queryRows(
                "SELECT * FROM ({$unifiedSql}) AS u WHERE status IN ('APPROVED', 'PENDING', 'REJECTED') ORDER BY bill_date ASC"
            );

            $monthlyMap = [];
            foreach ($rows as $r) {
                $billDate = DateUtils::parseDate($r['bill_date'] ?? null) ?? DateUtils::nowUtc();
                $monthKey = $billDate->format('Y-m');

                if (!isset($monthlyMap[$monthKey])) {
                    $monthlyMap[$monthKey] = [
                        'month' => $monthKey,
                        'month_label' => DateUtils::formatIstDate($billDate),
                        'approved_cost' => 0.0,
                        'approved_litres' => 0.0,
                        'approved_count' => 0,
                        'pending_cost' => 0.0,
                        'pending_litres' => 0.0,
                        'pending_count' => 0,
                        'rejected_count' => 0,
                        'diesel_litres' => 0.0,
                    ];
                }

                $cost = (float) ($r['total_cost'] ?? 0.0);
                $lit = (float) ($r['fuel_litres'] ?? 0.0);
                $ftype = strtoupper((string) ($r['fuel_type'] ?? 'DIESEL'));
                $st = (string) ($r['status'] ?? '');

                if ($st === 'APPROVED' && $ftype === 'DIESEL') {
                    $monthlyMap[$monthKey]['approved_cost'] += $cost;
                    $monthlyMap[$monthKey]['approved_litres'] += $lit;
                    $monthlyMap[$monthKey]['approved_count'] += 1;
                    $monthlyMap[$monthKey]['diesel_litres'] += $lit;
                } elseif ($st === 'PENDING') {
                    $monthlyMap[$monthKey]['pending_cost'] += $cost;
                    $monthlyMap[$monthKey]['pending_litres'] += $lit;
                    $monthlyMap[$monthKey]['pending_count'] += 1;
                } elseif ($st === 'REJECTED') {
                    $monthlyMap[$monthKey]['rejected_count'] += 1;
                }
            }

            ksort($monthlyMap);
            $results = [];
            foreach ($monthlyMap as $item) {
                $item['approved_cost'] = round($item['approved_cost'], 2);
                $item['approved_litres'] = round($item['approved_litres'], 2);
                $item['pending_cost'] = round($item['pending_cost'], 2);
                $item['pending_litres'] = round($item['pending_litres'], 2);
                $item['diesel_litres'] = round($item['diesel_litres'], 2);
                $item['total_cost'] = $item['approved_cost'];
                $item['litres'] = $item['approved_litres'];
                $item['avg_rate'] = $item['approved_litres'] > 0.0
                    ? round($item['approved_cost'] / $item['approved_litres'], 2)
                    : 0.0;
                $results[] = $item;
            }

            ResponseUtils::json(['monthly_trends' => $results]);
        }

        if ($method === 'GET' && $subPath === '/bus-efficiency') {
            AuthMiddleware::requireRole(['ADMIN']);

            $unifiedSql = FuelAnalyticsService::unifiedSourceSql();
            $buses = Database::queryRows('SELECT * FROM buses ORDER BY id ASC');
            $busStats = [];

            foreach ($buses as $bus) {
                $bid = (int) $bus['id'];
                $bRecRow = Database::queryOne(
                    "SELECT COALESCE(SUM(fuel_litres), 0) as lit, COALESCE(SUM(total_cost), 0) as sp "
                    . "FROM ({$unifiedSql}) AS u WHERE bus_id = :bid AND status = 'APPROVED' AND fuel_type = 'DIESEL'",
                    ['bid' => $bid]
                );
                $bLitres = (float) ($bRecRow['lit'] ?? 0.0);
                $bSpend = (float) ($bRecRow['sp'] ?? 0.0);

                $reliableRows = Database::queryRows(
                    "SELECT calculated_kmpl, distance_travelled_km FROM fuel_records "
                    . "WHERE bus_id = :bid AND status = 'APPROVED' AND fuel_type = 'DIESEL' AND is_mileage_reliable = 1",
                    ['bid' => $bid]
                );

                $avgKmpl = null;
                $distKm = 0.0;
                if ($reliableRows !== []) {
                    $sumKmpl = 0.0;
                    $sumDist = 0.0;
                    foreach ($reliableRows as $rr) {
                        $sumKmpl += (float) ($rr['calculated_kmpl'] ?? 0.0);
                        $sumDist += (float) ($rr['distance_travelled_km'] ?? 0.0);
                    }
                    $avgKmpl = round($sumKmpl / count($reliableRows), 2);
                    $distKm = round($sumDist, 2);
                }

                $busStats[] = [
                    'bus_id' => $bid,
                    'bus_number' => $bus['bus_number'],
                    'registration_number' => $bus['registration_number'],
                    'model_name' => $bus['model_name'],
                    'fuel_type' => $bus['fuel_type'] ?? 'DIESEL',
                    'current_odometer' => (float) ($bus['current_odometer'] ?? 0.0),
                    'total_litres' => round($bLitres, 2),
                    'total_diesel_litres' => round($bLitres, 2),
                    'total_spend' => round($bSpend, 2),
                    'total_diesel_spend' => round($bSpend, 2),
                    'reliable_avg_kmpl' => $avgKmpl,
                    'reliable_distance_km' => $distKm,
                    'reliable_samples_count' => count($reliableRows),
                ];
            }

            ResponseUtils::json(['bus_efficiency' => $busStats]);
        }

        if ($method === 'GET' && $subPath === '/periodic-report') {
            AuthMiddleware::requireRole(['ADMIN']);

            $period = strtolower((string) ($_GET['period'] ?? 'monthly'));
            $offset = isset($_GET['offset']) ? (int) $_GET['offset'] : 0;
            $startDateStr = $_GET['start_date'] ?? null;
            $endDateStr = $_GET['end_date'] ?? null;

            $anchorDate = FuelAnalyticsService::latestEventDate();
            $unifiedSql = FuelAnalyticsService::unifiedSourceSql();

            $monthNames = ['', 'January', 'February', 'March', 'April', 'May', 'June', 'July', 'August', 'September', 'October', 'November', 'December'];
            $monthAbbr = ['', 'Jan', 'Feb', 'Mar', 'Apr', 'May', 'Jun', 'Jul', 'Aug', 'Sep', 'Oct', 'Nov', 'Dec'];
            $dayAbbr = ['', 'Mon', 'Tue', 'Wed', 'Thu', 'Fri', 'Sat', 'Sun'];
            $fmtCalDate = static fn (DateTimeImmutable $dt): string =>
                sprintf('%02d %s %d', (int) $dt->format('j'), $monthAbbr[(int) $dt->format('n')], (int) $dt->format('Y'));

            $queryBucketTotals = static function (DateTimeImmutable $bStart, DateTimeImmutable $bEnd) use ($unifiedSql): array {
                $rows = Database::queryRows(
                    "SELECT status, fuel_litres, total_cost FROM ({$unifiedSql}) AS u WHERE bill_date >= :s AND bill_date <= :e",
                    ['s' => DateUtils::sqlUtc($bStart), 'e' => DateUtils::sqlUtc($bEnd)]
                );
                $totCost = 0.0;
                $apprCost = 0.0;
                $totLit = 0.0;
                $apprLit = 0.0;
                foreach ($rows as $r) {
                    $c = (float) ($r['total_cost'] ?? 0.0);
                    $l = (float) ($r['fuel_litres'] ?? 0.0);
                    $totCost += $c;
                    $totLit += $l;
                    if (($r['status'] ?? '') === 'APPROVED') {
                        $apprCost += $c;
                        $apprLit += $l;
                    }
                }
                return [
                    'totCost' => round($totCost, 2),
                    'apprCost' => round($apprCost, 2),
                    'totLit' => round($totLit, 2),
                    'apprLit' => round($apprLit, 2),
                    'count' => count($rows),
                ];
            };

            $timeSeries = [];
            $startDt = $anchorDate;
            $endDt = $anchorDate;
            $rangeLabel = '';

            if (is_string($startDateStr) && is_string($endDateStr) && $startDateStr !== '' && $endDateStr !== '') {
                $s = DateUtils::parseDate($startDateStr);
                $e = DateUtils::parseDate($endDateStr);
                if ($s !== null && $e !== null) {
                    $period = 'custom';
                    $startDt = $s->setTime(0, 0, 0);
                    $endDt = $e->setTime(23, 59, 59);
                    $rangeLabel = $fmtCalDate($startDt) . ' – ' . $fmtCalDate($endDt);

                    $cursor = $startDt;
                    $daysCount = 0;
                    while ($cursor <= $endDt && $daysCount < 60) {
                        $dEnd = $cursor->setTime(23, 59, 59);
                        $b = $queryBucketTotals($cursor, $dEnd);
                        $spend = $b['apprCost'] > 0.0 ? $b['apprCost'] : $b['totCost'];
                        $lit = $b['apprLit'] > 0.0 ? $b['apprLit'] : $b['totLit'];
                        $wd = (int) $cursor->format('N');
                        $mo = (int) $cursor->format('n');
                        $dy = (int) $cursor->format('j');
                        $timeSeries[] = [
                            'label' => "{$dayAbbr[$wd]}, {$monthAbbr[$mo]} {$dy}",
                            'short_label' => "{$dy} {$monthAbbr[$mo]}",
                            'date' => $cursor->format('Y-m-d'),
                            'spend' => $spend,
                            'litres' => $lit,
                            'total_cost' => $b['totCost'],
                            'approved_cost' => $b['apprCost'],
                            'fuel_litres' => $b['totLit'],
                            'approved_litres' => $b['apprLit'],
                            'requests_count' => $b['count'],
                        ];
                        $cursor = $cursor->add(new DateInterval('P1D'));
                        $daysCount++;
                    }
                }
            }

            if ($period === 'weekly') {
                $daysShift = 7 * $offset;
                $target = $daysShift >= 0
                    ? $anchorDate->add(new DateInterval("P{$daysShift}D"))
                    : $anchorDate->sub(new DateInterval('P' . abs($daysShift) . 'D'));
                $weekday = (int) $target->format('N');
                $monday = $target->sub(new DateInterval('P' . ($weekday - 1) . 'D'));
                $startDt = $monday->setTime(0, 0, 0);
                $endDt = $startDt->add(new DateInterval('P6DT23H59M59S'));
                $rangeLabel = 'Week of ' . $fmtCalDate($startDt) . ' - ' . $fmtCalDate($endDt);

                for ($d = 0; $d < 7; $d++) {
                    $dStart = $startDt->add(new DateInterval("P{$d}D"));
                    $dEnd = $dStart->setTime(23, 59, 59);
                    $b = $queryBucketTotals($dStart, $dEnd);
                    $spend = $b['apprCost'] > 0.0 ? $b['apprCost'] : $b['totCost'];
                    $lit = $b['apprLit'] > 0.0 ? $b['apprLit'] : $b['totLit'];
                    $wd = (int) $dStart->format('N');
                    $mo = (int) $dStart->format('n');
                    $dy = (int) $dStart->format('j');
                    $timeSeries[] = [
                        'label' => "{$dayAbbr[$wd]}, {$monthAbbr[$mo]} {$dy}",
                        'short_label' => "{$dayAbbr[$wd]} {$dy}",
                        'date' => $dStart->format('Y-m-d'),
                        'spend' => $spend,
                        'litres' => $lit,
                        'total_cost' => $b['totCost'],
                        'approved_cost' => $b['apprCost'],
                        'fuel_litres' => $b['totLit'],
                        'approved_litres' => $b['apprLit'],
                        'requests_count' => $b['count'],
                    ];
                }
            } elseif ($period === 'yearly') {
                $y = (int) $anchorDate->format('Y') + $offset;
                $startDt = new DateTimeImmutable("{$y}-01-01 00:00:00", DateUtils::utcTz());
                $endDt = new DateTimeImmutable("{$y}-12-31 23:59:59", DateUtils::utcTz());
                $rangeLabel = "Calendar Year {$y}";

                for ($mo = 1; $mo <= 12; $mo++) {
                    $lastDay = (int) (new DateTimeImmutable(sprintf('%04d-%02d-01', $y, $mo), DateUtils::utcTz()))->format('t');
                    $mStart = new DateTimeImmutable(sprintf('%04d-%02d-01 00:00:00', $y, $mo), DateUtils::utcTz());
                    $mEnd = new DateTimeImmutable(sprintf('%04d-%02d-%02d 23:59:59', $y, $mo, $lastDay), DateUtils::utcTz());
                    $b = $queryBucketTotals($mStart, $mEnd);
                    $spend = $b['apprCost'] > 0.0 ? $b['apprCost'] : $b['totCost'];
                    $lit = $b['apprLit'] > 0.0 ? $b['apprLit'] : $b['totLit'];
                    $timeSeries[] = [
                        'label' => $monthNames[$mo],
                        'short_label' => $monthAbbr[$mo],
                        'date' => sprintf('%04d-%02d', $y, $mo),
                        'spend' => $spend,
                        'litres' => $lit,
                        'total_cost' => $b['totCost'],
                        'approved_cost' => $b['apprCost'],
                        'fuel_litres' => $b['totLit'],
                        'approved_litres' => $b['apprLit'],
                        'requests_count' => $b['count'],
                    ];
                }
            } elseif ($period !== 'custom') {
                $y = (int) $anchorDate->format('Y');
                $m = (int) $anchorDate->format('n') + $offset;
                while ($m > 12) {
                    $m -= 12;
                    $y += 1;
                }
                while ($m < 1) {
                    $m += 12;
                    $y -= 1;
                }
                $lastDay = (int) (new DateTimeImmutable(sprintf('%04d-%02d-01', $y, $m), DateUtils::utcTz()))->format('t');
                $startDt = new DateTimeImmutable(sprintf('%04d-%02d-01 00:00:00', $y, $m), DateUtils::utcTz());
                $endDt = new DateTimeImmutable(sprintf('%04d-%02d-%02d 23:59:59', $y, $m, $lastDay), DateUtils::utcTz());
                $rangeLabel = "{$monthNames[$m]} {$y}";

                $slices = [
                    [1, min($lastDay, 7), 'Week 1'],
                    [8, min($lastDay, 14), 'Week 2'],
                    [15, min($lastDay, 21), 'Week 3'],
                    [22, min($lastDay, 28), 'Week 4'],
                ];
                if ($lastDay > 28) {
                    $slices[] = [29, $lastDay, 'Week 5'];
                }

                foreach ($slices as $slice) {
                    $wStart = new DateTimeImmutable(sprintf('%04d-%02d-%02d 00:00:00', $y, $m, $slice[0]), DateUtils::utcTz());
                    $wEnd = new DateTimeImmutable(sprintf('%04d-%02d-%02d 23:59:59', $y, $m, $slice[1]), DateUtils::utcTz());
                    $b = $queryBucketTotals($wStart, $wEnd);
                    $spend = $b['apprCost'] > 0.0 ? $b['apprCost'] : $b['totCost'];
                    $lit = $b['apprLit'] > 0.0 ? $b['apprLit'] : $b['totLit'];
                    $timeSeries[] = [
                        'label' => "{$slice[2]} ({$m}/{$slice[0]} - {$m}/{$slice[1]})",
                        'short_label' => "{$slice[2]} ({$slice[0]}-{$slice[1]})",
                        'date' => sprintf('%04d-%02d-%02d', $y, $m, $slice[0]),
                        'spend' => $spend,
                        'litres' => $lit,
                        'total_cost' => $b['totCost'],
                        'approved_cost' => $b['apprCost'],
                        'fuel_litres' => $b['totLit'],
                        'approved_litres' => $b['apprLit'],
                        'requests_count' => $b['count'],
                    ];
                }
            }

            $periodRecords = FuelAnalyticsService::fetchInRange($startDt, $endDt);

            $totalFuelIssued = 0.0;
            $totalSpendAll = 0.0;
            $approvedFuel = 0.0;
            $approvedSpend = 0.0;
            $pendingSpend = 0.0;
            $approvedCount = 0;
            $pendingCount = 0;
            $rejectedCount = 0;
            $correctionCount = 0;
            $distinctBuses = [];
            $distinctDrivers = [];
            $busMap = [];

            foreach ($periodRecords as $r) {
                $lit = (float) ($r['fuel_litres'] ?? 0);
                $cost = (float) ($r['total_cost'] ?? 0);
                $odo = (float) ($r['odometer_reading'] ?? 0);
                $st = strtoupper((string) ($r['status'] ?? ''));
                $bid = (int) ($r['bus_id'] ?? 0);
                $did = (int) ($r['driver_id'] ?? 0);

                $totalFuelIssued += $lit;
                $totalSpendAll += $cost;
                if ($bid > 0) $distinctBuses[$bid] = true;
                if ($did > 0) $distinctDrivers[$did] = true;

                if ($st === 'APPROVED') {
                    $approvedCount++;
                    $approvedFuel += $lit;
                    $approvedSpend += $cost;
                } elseif ($st === 'PENDING') {
                    $pendingCount++;
                    $pendingSpend += $cost;
                } elseif ($st === 'REJECTED') {
                    $rejectedCount++;
                } elseif ($st === 'CORRECTION_REQUIRED') {
                    $correctionCount++;
                }

                if (!isset($busMap[$bid])) {
                    $busMap[$bid] = [
                        'bus_id' => $bid,
                        'bus_number' => $r['bus_number'] ?? "Bus #{$bid}",
                        'registration_number' => $r['registration_number'] ?? '',
                        'model_name' => $r['model_name'] ?? 'Heavy Bus',
                        'fuel_type' => $r['fuel_type'] ?? ($r['bus_fuel_type'] ?? 'DIESEL'),
                        'total_litres' => 0.0,
                        'approved_litres' => 0.0,
                        'total_cost' => 0.0,
                        'approved_cost' => 0.0,
                        'requests_count' => 0,
                        'approved_count' => 0,
                        'odo_min' => $odo,
                        'odo_max' => $odo,
                    ];
                }
                $busMap[$bid]['total_litres'] += $lit;
                $busMap[$bid]['total_cost'] += $cost;
                $busMap[$bid]['requests_count'] += 1;
                if ($odo < $busMap[$bid]['odo_min']) $busMap[$bid]['odo_min'] = $odo;
                if ($odo > $busMap[$bid]['odo_max']) $busMap[$bid]['odo_max'] = $odo;
                if ($st === 'APPROVED') {
                    $busMap[$bid]['approved_litres'] += $lit;
                    $busMap[$bid]['approved_cost'] += $cost;
                    $busMap[$bid]['approved_count'] += 1;
                }
            }

            $busWise = [];
            foreach ($busMap as $bm) {
                $dist = max(0.0, (float) $bm['odo_max'] - (float) $bm['odo_min']);
                $appLit = (float) $bm['approved_litres'];
                $avgKmpl = ($appLit > 0.0 && $dist > 0.0) ? round($dist / $appLit, 2) : null;
                $busWise[] = [
                    'bus_id' => $bm['bus_id'],
                    'bus_number' => $bm['bus_number'],
                    'registration_number' => $bm['registration_number'],
                    'model_name' => $bm['model_name'],
                    'fuel_type' => $bm['fuel_type'],
                    'total_litres' => round((float) $bm['total_litres'], 2),
                    'approved_litres' => round($appLit, 2),
                    'total_cost' => round((float) $bm['total_cost'], 2),
                    'total_spend' => round((float) $bm['total_cost'], 2),
                    'approved_cost' => round((float) $bm['approved_cost'], 2),
                    'requests_count' => $bm['requests_count'],
                    'approved_count' => $bm['approved_count'],
                    'distance_km' => round($dist, 2),
                    'average_kmpl' => $avgKmpl,
                ];
            }
            usort($busWise, static fn (array $a, array $b): int => $b['total_cost'] <=> $a['total_cost']);

            $avgRate = $totalFuelIssued > 0.0 ? round($totalSpendAll / $totalFuelIssued, 2) : 0.0;

            ResponseUtils::json([
                'period' => $period,
                'offset' => $offset,
                'range_label' => $rangeLabel,
                'start_date' => $startDt->format('Y-m-d'),
                'end_date' => $endDt->format('Y-m-d'),
                'summary' => [
                    'total_requests' => count($periodRecords),
                    'total_fuel_issued' => round($totalFuelIssued, 2),
                    'total_fuel_consumption' => round($approvedFuel, 2),
                    'total_expenditure' => round($approvedSpend, 2),
                    'total_spend_all' => round($totalSpendAll, 2),
                    'pending_expenditure' => round($pendingSpend, 2),
                    'buses_served' => count($distinctBuses),
                    'drivers_active' => count($distinctDrivers),
                    'average_rate' => $avgRate,
                    'approved_count' => $approvedCount,
                    'pending_count' => $pendingCount,
                    'rejected_count' => $rejectedCount,
                    'correction_count' => $correctionCount,
                ],
                'time_series' => $timeSeries,
                'bus_wise' => $busWise,
            ]);
        }

        ResponseUtils::error('Endpoint not found.', 404);
    }
}
