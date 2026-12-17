<?php

declare(strict_types=1);

namespace App\Routes;

use App\Config\Database;
use App\Middleware\AuthMiddleware;
use App\Services\FuelAnalyticsService;
use App\Services\PdfReportService;
use App\Utils\DateUtils;
use App\Utils\ResponseUtils;
use DateInterval;
use DateTimeImmutable;

final class ReportRoutes
{
    public static function dispatch(string $method, string $subPath): void
    {
        if ($method === 'GET' && $subPath === '/fuel-pdf') {
            $actor = AuthMiddleware::requireRole(['ADMIN']);

            $period = strtolower((string) ($_GET['period'] ?? 'monthly'));
            $offset = isset($_GET['offset']) ? (int) $_GET['offset'] : 0;
            $startDateStr = $_GET['start_date'] ?? null;
            $endDateStr = $_GET['end_date'] ?? null;

            $anchorDate = FuelAnalyticsService::latestEventDate();

            $monthNames = ['', 'January', 'February', 'March', 'April', 'May', 'June', 'July', 'August', 'September', 'October', 'November', 'December'];
            $monthAbbr = ['', 'Jan', 'Feb', 'Mar', 'Apr', 'May', 'Jun', 'Jul', 'Aug', 'Sep', 'Oct', 'Nov', 'Dec'];
            $fmtCalDate = static fn (DateTimeImmutable $dt): string =>
                sprintf('%02d %s %d', (int) $dt->format('j'), $monthAbbr[(int) $dt->format('n')], (int) $dt->format('Y'));

            if (is_string($startDateStr) && is_string($endDateStr) && $startDateStr !== '' && $endDateStr !== '') {
                $s = DateUtils::parseDate($startDateStr);
                $e = DateUtils::parseDate($endDateStr);
                if ($s !== null && $e !== null) {
                    $startDt = $s->setTime(0, 0, 0);
                    $endDt = $e->setTime(23, 59, 59);
                    $periodLabel = 'Custom Period (' . $fmtCalDate($startDt) . ' - ' . $fmtCalDate($endDt) . ')';
                    $filePeriod = 'Custom';
                } else {
                    $y = (int) $anchorDate->format('Y');
                    $m = (int) $anchorDate->format('n');
                    $lastDay = (int) (new DateTimeImmutable(sprintf('%04d-%02d-01', $y, $m), DateUtils::utcTz()))->format('t');
                    $startDt = new DateTimeImmutable(sprintf('%04d-%02d-01 00:00:00', $y, $m), DateUtils::utcTz());
                    $endDt = new DateTimeImmutable(sprintf('%04d-%02d-%02d 23:59:59', $y, $m, $lastDay), DateUtils::utcTz());
                    $periodLabel = "Monthly Report ({$monthNames[$m]} {$y})";
                    $filePeriod = 'Monthly';
                }
            } elseif ($period === 'weekly') {
                $daysShift = 7 * $offset;
                $targetDate = $daysShift >= 0
                    ? $anchorDate->add(new DateInterval("P{$daysShift}D"))
                    : $anchorDate->sub(new DateInterval('P' . abs($daysShift) . 'D'));
                $weekday = (int) $targetDate->format('N');
                $startOfWeek = $targetDate->sub(new DateInterval('P' . ($weekday - 1) . 'D'));
                $startDt = $startOfWeek->setTime(0, 0, 0);
                $endDt = $startDt->add(new DateInterval('P6DT23H59M59S'));
                $periodLabel = 'Weekly Report (' . $fmtCalDate($startDt) . ' - ' . $fmtCalDate($endDt) . ')';
                $filePeriod = 'Weekly_' . $startDt->format('Ymd');
            } elseif ($period === 'yearly') {
                $y = (int) $anchorDate->format('Y') + $offset;
                $startDt = new DateTimeImmutable("{$y}-01-01 00:00:00", DateUtils::utcTz());
                $endDt = new DateTimeImmutable("{$y}-12-31 23:59:59", DateUtils::utcTz());
                $periodLabel = "Yearly Report (Calendar Year {$y})";
                $filePeriod = "Yearly_{$y}";
            } else {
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
                $periodLabel = "Monthly Report ({$monthNames[$m]} {$y})";
                $filePeriod = sprintf('Monthly_%d_%02d', $y, $m);
            }

            $records = FuelAnalyticsService::fetchInRange($startDt, $endDt);

            $totalSpend = 0.0;
            $totalLitres = 0.0;
            $approvedSpend = 0.0;
            $approvedLitres = 0.0;
            $approvedCount = 0;
            $pendingCount = 0;
            $rejectedCount = 0;
            $busIds = [];
            $busMap = [];

            foreach ($records as $r) {
                $cost = (float) ($r['total_cost'] ?? 0.0);
                $lit = (float) ($r['fuel_litres'] ?? 0.0);
                $st = strtoupper((string) ($r['status'] ?? ''));
                $totalSpend += $cost;
                $totalLitres += $lit;
                if (isset($r['bus_id'])) {
                    $busIds[(string) $r['bus_id']] = true;
                }
                if ($st === 'APPROVED') {
                    $approvedCount++;
                    $approvedSpend += $cost;
                    $approvedLitres += $lit;
                } elseif ($st === 'PENDING') {
                    $pendingCount++;
                } elseif ($st === 'REJECTED') {
                    $rejectedCount++;
                }

                $busNum = (string) ($r['bus_number'] ?? 'Unassigned');
                $regNum = (string) ($r['registration_number'] ?? '');
                if (!isset($busMap[$busNum])) {
                    $busMap[$busNum] = [
                        'bus_number' => $busNum,
                        'registration_number' => $regNum,
                        'logs' => 0,
                        'litres' => 0.0,
                        'spend' => 0.0,
                    ];
                }
                $busMap[$busNum]['logs'] += 1;
                $busMap[$busNum]['litres'] += $lit;
                $busMap[$busNum]['spend'] += $cost;
            }

            $avgRate = $totalLitres > 0.0 ? ($totalSpend / $totalLitres) : 0.0;
            $busSummary = array_values($busMap);
            usort($busSummary, static fn (array $a, array $b): int => $b['spend'] <=> $a['spend']);

            $summary = [
                'total_spend' => $totalSpend,
                'total_litres' => $totalLitres,
                'approved_spend' => $approvedSpend,
                'approved_litres' => $approvedLitres,
                'approved_count' => $approvedCount,
                'pending_count' => $pendingCount,
                'rejected_count' => $rejectedCount,
                'average_rate' => $avgRate,
                'total_records' => count($records),
                'buses_count' => count($busIds),
                'bus_summary' => $busSummary,
            ];

            $pdfBytes = PdfReportService::generateFuelReportPdf(
                periodLabel: $periodLabel,
                filePeriod: $filePeriod,
                records: $records,
                summary: $summary,
                generatedBy: "{$actor->fullName} ({$actor->role})"
            );

            $nowIst = DateUtils::nowIst();
            $downloadFilename = 'GMU_Fuel_Report_' . $filePeriod . '_' . $nowIst->format('Ymd_His') . '.pdf';

            http_response_code(200);
            header('Content-Type: application/pdf');
            header("Content-Disposition: attachment; filename=\"{$downloadFilename}\"");
            header('Cache-Control: no-cache');
            header('Content-Length: ' . strlen($pdfBytes));
            echo $pdfBytes;
            exit;
        }

        ResponseUtils::error('Endpoint not found.', 404);
    }
}
