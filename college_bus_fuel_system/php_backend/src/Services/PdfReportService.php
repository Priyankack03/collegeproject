<?php

declare(strict_types=1);

namespace App\Services;

use App\Utils\DateUtils;

final class PdfReportService
{
    public static function fmtNum(float|int $value, int $decimals = 2): string
    {
        $fixed = number_format((float) $value, $decimals, '.', '');
        $parts = explode('.', $fixed);
        $intPart = $parts[0];
        $neg = str_starts_with($intPart, '-');
        $digits = $neg ? substr($intPart, 1) : $intPart;

        if (strlen($digits) <= 3) {
            $grouped = $digits;
        } else {
            $last3 = substr($digits, -3);
            $rest = substr($digits, 0, -3);
            $buf = '';
            $restLen = strlen($rest);
            for ($i = 0; $i < $restLen; $i++) {
                $buf .= $rest[$i];
                $rem = $restLen - 1 - $i;
                if ($rem > 0 && $rem % 2 === 0) {
                    $buf .= ',';
                }
            }
            $grouped = $buf . ',' . $last3;
        }

        $sign = $neg ? '-' : '';
        return $decimals > 0 ? "{$sign}{$grouped}.{$parts[1]}" : "{$sign}{$grouped}";
    }

    /**
     * @param list<array<string, mixed>> $records
     * @param array<string, mixed> $summary
     */
    public static function generateFuelReportPdf(
        string $periodLabel,
        string $filePeriod,
        array $records,
        array $summary,
        string $generatedBy
    ): string {
        $nowIst = DateUtils::nowIst();
        $generatedTs = DateUtils::formatIstDate($nowIst) . ' ' . DateUtils::formatIstTime($nowIst, true) . ' IST';

        $pdf = new SimpleLandscapePdf(
            onHeader: static function (SimpleLandscapePdf $doc) use ($periodLabel, $generatedTs, $generatedBy): void {
                $doc->text(28, 34, 'GM UNIVERSITY', 15, true, [84, 16, 25]);
                $doc->text(28, 49, 'Department of Transportation & Fleet Management - Official Bus Fuel Audit Report', 9.5, false, [71, 85, 105]);
                $doc->text(28, 61, 'Authorized Petrol Bunk: IOC DEALERS, DSS FUEL SOUK', 8.5, false, [100, 116, 139]);

                $badgeText = strtoupper($doc->sanitize($periodLabel));
                $badgeW = max(130.0, strlen($badgeText) * 5.2 + 20.0);
                $badgeX = 764.0 - $badgeW;
                $doc->roundedRect($badgeX, 24, $badgeW, 18, [84, 16, 25]);
                $doc->text($badgeX + 10, 36, $badgeText, 8.2, true, [255, 255, 255]);

                $doc->textRight(764, 52, 'Generated: ' . $generatedTs, 8, false, [71, 85, 105]);
                $doc->textRight(764, 62, 'Reviewer: ' . $generatedBy, 8, false, [71, 85, 105]);
                $doc->line(28, 70, 764, 70, [84, 16, 25], 1.2);
            },
            onFooter: static function (SimpleLandscapePdf $doc, int $pageNum, int $totalPages): void {
                $doc->line(28, 578, 764, 578, [203, 213, 225], 0.6);
                $doc->text(28, 591, 'GM University - College Bus Fuel Management System - Institutional Audit Record', 8, false, [100, 116, 139]);
                $doc->textRight(764, 591, "Page {$pageNum} of {$totalPages}", 8, true, [100, 116, 139]);
            },
            contentTop: 82.0,
            contentBottom: 568.0
        );

        $totalSpend = (float) ($summary['total_spend'] ?? 0.0);
        $totalLitres = (float) ($summary['total_litres'] ?? 0.0);
        $approvedSpend = (float) ($summary['approved_spend'] ?? 0.0);
        $approvedLitres = (float) ($summary['approved_litres'] ?? 0.0);
        $avgRate = (float) ($summary['average_rate'] ?? 0.0);
        $count = (int) ($summary['total_records'] ?? count($records));
        $approvedCount = (int) ($summary['approved_count'] ?? 0);
        $pendingCount = (int) ($summary['pending_count'] ?? 0);
        $busesCount = (int) ($summary['buses_count'] ?? 0);
        /** @var list<array<string, mixed>> $busSummary */
        $busSummary = is_array($summary['bus_summary'] ?? null) ? $summary['bus_summary'] : [];

        $cards = [
            ['APPROVED DIESEL SPEND', 'Rs. ' . self::fmtNum($approvedSpend), "{$approvedCount} approved bills", [240, 253, 244]],
            ['APPROVED VOLUME', self::fmtNum($approvedLitres, 1) . ' L', 'Verified diesel issued', [240, 253, 244]],
            ['TOTAL SUBMISSIONS', "{$count} bills", "{$pendingCount} pending review", [248, 250, 252]],
            ['GROSS BILLED / AVG RATE', 'Rs. ' . self::fmtNum($totalSpend), 'Avg Rs. ' . number_format($avgRate, 2) . '/L (' . self::fmtNum($totalLitres, 1) . ' L)', [248, 250, 252]],
            ['ACTIVE BUSES', "{$busesCount} buses", 'Served in this period', [248, 250, 252]],
        ];

        $pdf->drawMetricCardsRow($cards);
        $pdf->advanceY(14);

        if ($busSummary !== []) {
            $pdf->ensureSpace(64);
            $pdf->text(28, $pdf->y, 'Bus Fleet Consumption Summary', 10, true, [30, 41, 59]);
            $pdf->advanceY(8);

            $busCols = [
                ['label' => 'Bus Label', 'width' => 110.0, 'align' => 'L'],
                ['label' => 'Registration #', 'width' => 170.0, 'align' => 'L'],
                ['label' => 'Logs Count', 'width' => 95.0, 'align' => 'R'],
                ['label' => 'Total Fuel (L)', 'width' => 160.0, 'align' => 'R'],
                ['label' => 'Total Spend (Rs.)', 'width' => 201.0, 'align' => 'R'],
            ];
            $busRows = [];
            foreach ($busSummary as $b) {
                $reg = (string) ($b['registration_number'] ?? '');
                $busRows[] = [
                    (string) ($b['bus_number'] ?? '-'),
                    $reg !== '' ? $reg : '-',
                    (string) ((int) ($b['logs'] ?? 0)),
                    self::fmtNum((float) ($b['litres'] ?? 0), 2) . ' L',
                    'Rs. ' . self::fmtNum((float) ($b['spend'] ?? 0)),
                ];
            }
            $pdf->drawTable($busCols, $busRows, [84, 16, 25]);
            $pdf->advanceY(14);
        }

        $pdf->ensureSpace(54);
        $pdf->text(28, $pdf->y, 'Detailed Fuel Transaction Log', 10, true, [30, 41, 59]);
        $pdf->advanceY(8);

        if ($records === []) {
            $pdf->drawEmptyBox("No fuel transactions were recorded for the selected reporting period ({$periodLabel}).");
        } else {
            $cols = [
                ['label' => 'Date (IST)', 'width' => 64.0, 'align' => 'L'],
                ['label' => 'Ref Code', 'width' => 76.0, 'align' => 'L'],
                ['label' => 'Bus #', 'width' => 50.0, 'align' => 'L'],
                ['label' => 'Driver', 'width' => 78.0, 'align' => 'L'],
                ['label' => 'Fuel', 'width' => 42.0, 'align' => 'C'],
                ['label' => 'Litres', 'width' => 54.0, 'align' => 'R'],
                ['label' => 'Rate', 'width' => 54.0, 'align' => 'R'],
                ['label' => 'Total Cost', 'width' => 68.0, 'align' => 'R'],
                ['label' => 'Odometer', 'width' => 60.0, 'align' => 'R'],
                ['label' => 'Station', 'width' => 124.0, 'align' => 'L'],
                ['label' => 'Status', 'width' => 66.0, 'align' => 'C'],
            ];
            $rows = [];
            foreach ($records as $r) {
                $station = (string) ($r['fuel_station_name'] ?? '-');
                if (strlen($station) > 24) {
                    $station = substr($station, 0, 21) . '...';
                }
                $rows[] = [
                    DateUtils::formatIstDate($r['bill_date'] ?? null) ?? '-',
                    (string) ($r['reference_code'] ?? '-'),
                    (string) ($r['bus_number'] ?? '-'),
                    (string) ($r['driver_name'] ?? '-'),
                    (string) ($r['fuel_type'] ?? 'DIESEL'),
                    number_format((float) ($r['fuel_litres'] ?? 0), 2) . ' L',
                    'Rs. ' . number_format((float) ($r['rate_per_litre'] ?? 0), 2),
                    'Rs. ' . self::fmtNum((float) ($r['total_cost'] ?? 0)),
                    self::fmtNum((float) ($r['odometer_reading'] ?? 0), 0) . ' km',
                    $station,
                    (string) ($r['status'] ?? 'PENDING'),
                ];
            }
            $pdf->drawTable($cols, $rows, [15, 23, 42], 7.0);
        }

        return $pdf->output();
    }

    /**
     * @param array<string, mixed> $summary
     * @param list<array<string, mixed>> $timeSeries
     * @param list<array<string, mixed>> $fuelTypeStats
     * @param list<array<string, mixed>> $records
     */
    public static function generateBunkReportPdf(
        string $periodLabel,
        string $chartTitle,
        string $stationName,
        string $generatedBy,
        array $summary,
        array $timeSeries,
        array $fuelTypeStats,
        array $records
    ): string {
        $nowIst = DateUtils::nowIst();
        $generatedTs = DateUtils::formatIstDate($nowIst) . ' ' . DateUtils::formatIstTime($nowIst, true) . ' IST';

        $pdf = new SimpleLandscapePdf(
            onHeader: static function (SimpleLandscapePdf $doc) use ($periodLabel, $stationName, $generatedTs, $generatedBy): void {
                $doc->text(28, 34, 'GM UNIVERSITY - FUEL STATION ANALYTICS REPORT', 14.5, true, [84, 16, 25]);
                $doc->text(28, 49, "Petrol Bunk Dispensing & Scanned Bills Summary ({$stationName})", 9.5, false, [71, 85, 105]);

                $badgeText = strtoupper($doc->sanitize($periodLabel));
                $badgeW = max(130.0, strlen($badgeText) * 5.2 + 20.0);
                $badgeX = 764.0 - $badgeW;
                $doc->roundedRect($badgeX, 24, $badgeW, 18, [84, 16, 25]);
                $doc->text($badgeX + 10, 36, $badgeText, 8.2, true, [255, 255, 255]);

                $doc->textRight(764, 52, 'Generated: ' . $generatedTs, 7.8, false, [71, 85, 105]);
                $doc->textRight(764, 62, 'Operator: ' . $generatedBy, 7.8, false, [71, 85, 105]);
                $doc->line(28, 70, 764, 70, [84, 16, 25], 1.2);
            },
            onFooter: static function (SimpleLandscapePdf $doc, int $pageNum, int $totalPages): void {
                $doc->line(28, 578, 764, 578, [203, 213, 225], 0.6);
                $doc->text(28, 591, 'GM University - Fuel Station (Bunk) Portal - Official Dispensing Record', 7.8, false, [100, 116, 139]);
                $doc->textRight(764, 591, "Page {$pageNum} of {$totalPages}", 7.8, true, [100, 116, 139]);
            },
            contentTop: 82.0,
            contentBottom: 568.0
        );

        $driversServed = (int) ($summary['total_drivers_served'] ?? 0);
        $ticketsScanned = (int) ($summary['total_tickets_scanned'] ?? 0);
        $totalQty = (float) ($summary['total_fuel_quantity'] ?? 0.0);
        $totalAmt = (float) ($summary['total_fuel_amount'] ?? 0.0);
        $avgRate = (float) ($summary['average_rate'] ?? 0.0);
        $avgQty = (float) ($summary['average_quantity'] ?? 0.0);
        $busesFueled = (int) ($summary['buses_fueled'] ?? 0);

        $cards = [
            ['DRIVERS SERVED', "{$driversServed} Drivers", "{$busesFueled} distinct buses", [248, 250, 252]],
            ['TICKETS SCANNED', "{$ticketsScanned} Tickets", 'Unique QR transactions', [248, 250, 252]],
            ['TOTAL FUEL QUANTITY', self::fmtNum($totalQty, 2) . ' L', 'Avg ' . number_format($avgQty, 1) . ' L / ticket', [240, 253, 244]],
            ['TOTAL FUEL AMOUNT', 'Rs. ' . self::fmtNum($totalAmt), 'Avg Rs. ' . number_format($avgRate, 2) . ' / L', [240, 253, 244]],
        ];

        $pdf->drawMetricCardsRow($cards);
        $pdf->advanceY(12);

        $pdf->ensureSpace(140);
        $pdf->text(28, $pdf->y, "Visual Analytics - {$chartTitle}", 9.5, true, [30, 41, 59]);
        $pdf->advanceY(8);

        $pdf->drawDualBarCharts($timeSeries);
        $pdf->advanceY(14);

        $pdf->ensureSpace(54);
        $pdf->text(28, $pdf->y, "Scanned Bills Log ({$periodLabel})", 9.5, true, [30, 41, 59]);
        $pdf->advanceY(8);

        if ($records === []) {
            $pdf->drawEmptyBox("No scanned fuel bills were recorded for {$periodLabel}.");
        } else {
            $cols = [
                ['label' => 'Scanned Date (IST)', 'width' => 104.0, 'align' => 'L'],
                ['label' => 'Bill #', 'width' => 76.0, 'align' => 'L'],
                ['label' => 'Ticket ID', 'width' => 76.0, 'align' => 'L'],
                ['label' => 'Driver Name', 'width' => 98.0, 'align' => 'L'],
                ['label' => 'Driver ID', 'width' => 52.0, 'align' => 'C'],
                ['label' => 'Bus #', 'width' => 56.0, 'align' => 'L'],
                ['label' => 'Fuel', 'width' => 52.0, 'align' => 'C'],
                ['label' => 'Quantity', 'width' => 68.0, 'align' => 'R'],
                ['label' => 'Amount', 'width' => 86.0, 'align' => 'R'],
                ['label' => 'Status', 'width' => 68.0, 'align' => 'C'],
            ];
            $rows = [];
            foreach ($records as $r) {
                $rows[] = [
                    (string) ($r['scanned_at_ist'] ?? '-'),
                    (string) ($r['bill_number'] ?? '-'),
                    (string) ($r['ticket_number'] ?? '-'),
                    (string) ($r['driver_name'] ?? '-'),
                    '#' . (string) ($r['driver_id'] ?? '-'),
                    (string) ($r['bus_number'] ?? '-'),
                    (string) ($r['fuel_type'] ?? 'DIESEL'),
                    self::fmtNum((float) ($r['fuel_quantity'] ?? 0), 2) . ' L',
                    'Rs. ' . self::fmtNum((float) ($r['fuel_amount'] ?? 0)),
                    (string) ($r['status'] ?? 'SCANNED'),
                ];
            }
            $pdf->drawTable($cols, $rows, [15, 23, 42], 7.0);
        }

        return $pdf->output();
    }
}

/**
 * Self-contained pure PHP 1.4 Landscape Letter (792 x 612 pt) PDF builder.
 * Uses top-down Y coordinates (0 at top, 612 at bottom) internally converted to PDF bottom-up coords.
 */
final class SimpleLandscapePdf
{
    public const PAGE_W = 792.0;
    public const PAGE_H = 612.0;

    /** @var list<string> */
    private array $pages = [];
    private string $stream = '';
    public float $y = 0.0;

    /** @var callable */
    private $onHeader;
    /** @var callable */
    private $onFooter;

    public function __construct(
        callable $onHeader,
        callable $onFooter,
        private readonly float $contentTop = 82.0,
        private readonly float $contentBottom = 568.0
    ) {
        $this->onHeader = $onHeader;
        $this->onFooter = $onFooter;
        $this->startPage();
    }

    public function sanitize(string $text): string
    {
        $replaced = str_replace(
            ['•', '–', '—', '→', '₹', '“', '”', '‘', '’'],
            ['-', '-', '-', '->', 'Rs.', '"', '"', "'", "'"],
            $text
        );
        return preg_replace('/[^\x20-\x7E]/', ' ', $replaced) ?? '';
    }

    private function escape(string $text): string
    {
        $clean = $this->sanitize($text);
        return str_replace(['\\', '(', ')'], ['\\\\', '\\(', '\\)'], $clean);
    }

    private function py(float $topY): float
    {
        return self::PAGE_H - $topY;
    }

    /** @param array{0:int,1:int,2:int} $rgb */
    private function rgbFill(array $rgb): string
    {
        return sprintf('%.3f %.3f %.3f rg', $rgb[0] / 255.0, $rgb[1] / 255.0, $rgb[2] / 255.0);
    }

    /** @param array{0:int,1:int,2:int} $rgb */
    private function rgbStroke(array $rgb): string
    {
        return sprintf('%.3f %.3f %.3f RG', $rgb[0] / 255.0, $rgb[1] / 255.0, $rgb[2] / 255.0);
    }

    public function startPage(): void
    {
        if ($this->stream !== '') {
            $this->pages[] = $this->stream;
        }
        $this->stream = '';
        ($this->onHeader)($this);
        $this->y = $this->contentTop;
    }

    public function ensureSpace(float $neededHeight): void
    {
        if ($this->y + $neededHeight > $this->contentBottom) {
            $this->startPage();
        }
    }

    public function advanceY(float $delta): void
    {
        $this->y += $delta;
    }

    /** @param array{0:int,1:int,2:int} $color */
    public function text(float $x, float $yTop, string $text, float $size = 9.0, bool $bold = false, array $color = [30, 41, 59]): void
    {
        $font = $bold ? 'F2' : 'F1';
        $esc = $this->escape($text);
        $py = $this->py($yTop);
        $this->stream .= sprintf("BT /%s %.2f Tf %s 1 0 0 1 %.2f %.2f Tm (%s) Tj ET\n", $font, $size, $this->rgbFill($color), $x, $py, $esc);
    }

    /** @param array{0:int,1:int,2:int} $color */
    public function textRight(float $rightX, float $yTop, string $text, float $size = 9.0, bool $bold = false, array $color = [30, 41, 59]): void
    {
        $clean = $this->sanitize($text);
        $approxW = strlen($clean) * $size * ($bold ? 0.54 : 0.50);
        $this->text(max(28.0, $rightX - $approxW), $yTop, $clean, $size, $bold, $color);
    }

    /** @param array{0:int,1:int,2:int} $color */
    public function line(float $x1, float $y1Top, float $x2, float $y2Top, array $color = [203, 213, 225], float $width = 0.7): void
    {
        $this->stream .= sprintf(
            "q %.2f w %s %.2f %.2f m %.2f %.2f l S Q\n",
            $width,
            $this->rgbStroke($color),
            $x1,
            $this->py($y1Top),
            $x2,
            $this->py($y2Top)
        );
    }

    /**
     * @param array{0:int,1:int,2:int}|null $fill
     * @param array{0:int,1:int,2:int}|null $stroke
     */
    public function rect(float $x, float $yTop, float $w, float $h, ?array $fill = null, ?array $stroke = null, float $strokeWidth = 0.6): void
    {
        $yBottom = $this->py($yTop + $h);
        $op = ($fill !== null && $stroke !== null) ? 'B' : ($fill !== null ? 'f' : 'S');
        $parts = ['q'];
        if ($fill !== null) {
            $parts[] = $this->rgbFill($fill);
        }
        if ($stroke !== null) {
            $parts[] = sprintf('%.2f w %s', $strokeWidth, $this->rgbStroke($stroke));
        }
        $parts[] = sprintf('%.2f %.2f %.2f %.2f re %s Q', $x, $yBottom, $w, $h, $op);
        $this->stream .= implode(' ', $parts) . "\n";
    }

    /** @param array{0:int,1:int,2:int} $fill */
    public function roundedRect(float $x, float $yTop, float $w, float $h, array $fill): void
    {
        $this->rect($x, $yTop, $w, $h, $fill, null);
    }

    /** @param list<array{0:string,1:string,2:string,3:array{0:int,1:int,2:int}}> $cards */
    public function drawMetricCardsRow(array $cards): void
    {
        $n = count($cards);
        if ($n === 0) {
            return;
        }
        $gap = 8.0;
        $totalW = 736.0;
        $cardW = ($totalW - $gap * ($n - 1)) / $n;
        $cardH = 44.0;
        $this->ensureSpace($cardH);

        foreach ($cards as $idx => $c) {
            $cx = 28.0 + $idx * ($cardW + $gap);
            $this->rect($cx, $this->y, $cardW, $cardH, $c[3], [203, 213, 225], 0.6);
            $this->text($cx + 8, $this->y + 12, $c[0], 6.6, true, [100, 116, 139]);
            $this->text($cx + 8, $this->y + 25, $c[1], 10.5, true, [15, 23, 42]);
            $this->text($cx + 8, $this->y + 37, $c[2], 6.6, false, [71, 85, 105]);
        }

        $this->y += $cardH;
    }

    /** @param list<array<string, mixed>> $series */
    public function drawDualBarCharts(array $series): void
    {
        $cardW = 363.0;
        $cardH = 118.0;
        $this->ensureSpace($cardH);

        $charts = [
            ['x' => 28.0, 'title' => 'Fuel Consumption (Litres)', 'unit' => 'Litres (L)', 'color' => [84, 16, 25], 'key' => 'quantity'],
            ['x' => 401.0, 'title' => 'Fuel Amount (Rs.)', 'unit' => 'Amount (INR)', 'color' => [180, 83, 9], 'key' => 'amount'],
        ];

        foreach ($charts as $ch) {
            $cx = (float) $ch['x'];
            $this->rect($cx, $this->y, $cardW, $cardH, [255, 255, 255], [203, 213, 225], 0.7);
            $this->rect($cx + 10, $this->y + 10, 6, 6, $ch['color'], null);
            $this->text($cx + 20, $this->y + 15.5, (string) $ch['title'], 8.5, true, [15, 23, 42]);
            $this->textRight($cx + $cardW - 10, $this->y + 15.5, (string) $ch['unit'], 7.0, false, [100, 116, 139]);

            if ($series === []) {
                $this->text($cx + 135, $this->y + 68, 'No data recorded', 8.0, false, [100, 116, 139]);
                continue;
            }

            $maxVal = 0.0;
            foreach ($series as $item) {
                $v = (float) ($item[$ch['key']] ?? 0.0);
                if ($v > $maxVal) {
                    $maxVal = $v;
                }
            }
            $safeMax = $maxVal <= 0.0 ? 1.0 : $maxVal * 1.15;

            $plotX = $cx + 10.0;
            $plotW = $cardW - 20.0;
            $slotW = $plotW / max(1, count($series));
            $barW = min(22.0, max(6.0, $slotW * 0.56));
            $baseTopY = $this->y + 98.0;
            $maxBarH = 62.0;

            foreach ($series as $i => $item) {
                $v = (float) ($item[$ch['key']] ?? 0.0);
                $ratio = min(1.0, max(0.0, $v / $safeMax));
                $barH = $v <= 0.0 ? 2.0 : max(4.0, $ratio * $maxBarH);
                $bx = $plotX + $i * $slotW + ($slotW - $barW) / 2.0;
                $barColor = $v > 0.0 ? $ch['color'] : [203, 213, 225];
                $this->rect($bx, $baseTopY - $barH, $barW, $barH, $barColor, null);

                $valStr = $v <= 0.0
                    ? '0'
                    : ($v >= 1000.0 ? number_format($v / 1000.0, 1) . 'k' : number_format($v, 0));
                $this->text($bx, $baseTopY - $barH - 3.0, $valStr, 5.8, true, $v > 0.0 ? [30, 41, 59] : [100, 116, 139]);

                $lbl = (string) ($item['short_label'] ?? ($item['label'] ?? ''));
                if (strlen($lbl) > 7) {
                    $lbl = substr($lbl, 0, 7);
                }
                $this->text($bx, $baseTopY + 10.0, $lbl, 6.0, false, [71, 85, 105]);
            }
        }

        $this->y += $cardH;
    }

    public function drawEmptyBox(string $message): void
    {
        $h = 44.0;
        $this->ensureSpace($h);
        $this->rect(28, $this->y, 736, $h, [248, 250, 252], [203, 213, 225], 0.6);
        $this->text(44, $this->y + 25, $message, 8.8, false, [71, 85, 105]);
        $this->y += $h;
    }

    /**
     * @param list<array{label:string,width:float,align:string}> $cols
     * @param list<list<string>> $rows
     * @param array{0:int,1:int,2:int} $headerFill
     */
    public function drawTable(array $cols, array $rows, array $headerFill, float $fontSize = 7.6): void
    {
        $headerH = 21.0;
        $rowH = 19.0;

        $drawHeader = function () use ($cols, $headerFill, $headerH): void {
            $x = 28.0;
            foreach ($cols as $c) {
                $w = $c['width'];
                $this->rect($x, $this->y, $w, $headerH, $headerFill, [203, 213, 225], 0.5);
                if ($c['align'] === 'R') {
                    $this->textRight($x + $w - 4.0, $this->y + 13.5, $c['label'], 7.4, true, [255, 255, 255]);
                } else {
                    $this->text($x + 4.0, $this->y + 13.5, $c['label'], 7.4, true, [255, 255, 255]);
                }
                $x += $w;
            }
            $this->y += $headerH;
        };

        $this->ensureSpace($headerH + $rowH);
        $drawHeader();

        foreach ($rows as $rIdx => $row) {
            if ($this->y + $rowH > $this->contentBottom) {
                $this->startPage();
                $drawHeader();
            }
            $bg = ($rIdx % 2 === 1) ? [248, 250, 252] : [255, 255, 255];
            $x = 28.0;
            foreach ($cols as $cIdx => $c) {
                $w = $c['width'];
                $val = (string) ($row[$cIdx] ?? '');
                $maxChars = max(4, (int) floor(($w - 8.0) / ($fontSize * 0.52)));
                if (strlen($val) > $maxChars) {
                    $val = substr($val, 0, max(1, $maxChars - 2)) . '..';
                }
                $this->rect($x, $this->y, $w, $rowH, $bg, [203, 213, 225], 0.4);
                if ($c['align'] === 'R') {
                    $this->textRight($x + $w - 4.0, $this->y + 12.5, $val, $fontSize, false, [30, 41, 59]);
                } else {
                    $this->text($x + 4.0, $this->y + 12.5, $val, $fontSize, false, [30, 41, 59]);
                }
                $x += $w;
            }
            $this->y += $rowH;
        }
    }

    public function output(): string
    {
        $allStreams = $this->pages;
        if ($this->stream !== '') {
            $allStreams[] = $this->stream;
        }
        $totalPages = count($allStreams);

        // Append page footers now that totalPages is known
        for ($i = 0; $i < $totalPages; $i++) {
            $this->stream = $allStreams[$i];
            ($this->onFooter)($this, $i + 1, $totalPages);
            $allStreams[$i] = $this->stream;
        }

        $objects = [];
        // 1: Catalog, 2: Pages, 3: Helvetica, 4: Helvetica-Bold
        $objects[3] = '<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica /Encoding /WinAnsiEncoding >>';
        $objects[4] = '<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica-Bold /Encoding /WinAnsiEncoding >>';

        $pageObjIds = [];
        $nextId = 5;
        foreach ($allStreams as $pageContent) {
            $pageId = $nextId++;
            $contentId = $nextId++;
            $pageObjIds[] = $pageId;

            $len = strlen($pageContent);
            $objects[$contentId] = "<< /Length {$len} >>\nstream\n{$pageContent}endstream";
            $objects[$pageId] = sprintf(
                '<< /Type /Page /Parent 2 0 R /MediaBox [0 0 %.0f %.0f] /Resources << /Font << /F1 3 0 R /F2 4 0 R >> >> /Contents %d 0 R >>',
                self::PAGE_W,
                self::PAGE_H,
                $contentId
            );
        }

        $kids = implode(' ', array_map(static fn (int $id): string => "{$id} 0 R", $pageObjIds));
        $objects[1] = '<< /Type /Catalog /Pages 2 0 R >>';
        $objects[2] = sprintf('<< /Type /Pages /Kids [%s] /Count %d >>', $kids, count($pageObjIds));

        ksort($objects);
        $pdf = "%PDF-1.4\n";
        $offsets = [0];
        foreach ($objects as $id => $body) {
            $offsets[$id] = strlen($pdf);
            $pdf .= "{$id} 0 obj\n{$body}\nendobj\n";
        }

        $xrefOffset = strlen($pdf);
        $maxId = max(array_keys($objects));
        $pdf .= "xref\n0 " . ($maxId + 1) . "\n";
        $pdf .= "0000000000 65535 f \n";
        for ($i = 1; $i <= $maxId; $i++) {
            $pdf .= sprintf("%010d 00000 n \n", $offsets[$i] ?? 0);
        }
        $pdf .= "trailer\n<< /Size " . ($maxId + 1) . " /Root 1 0 R >>\nstartxref\n{$xrefOffset}\n%%EOF\n";

        return $pdf;
    }
}
