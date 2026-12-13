<?php
// ============================================================
// MARVELOUS HOTEL — Staff Operational & Monthly Revenue Export Helper
// backend/core/report-export.php
// ============================================================

require_once __DIR__ . '/functions.php';

/**
 * Escape string cells starting with spreadsheet formula characters (=, +, -, @, tab, CR)
 * while preserving numeric values (including negative decimals) so Excel SUM() works natively.
 *
 * @param mixed $value
 * @return string|int|float
 */
function sanitizeCsvCell($value) {
    if ($value === null) {
        return '';
    }
    if (is_int($value) || is_float($value)) {
        return $value;
    }
    $str = (string)$value;
    if ($str === '') {
        return '';
    }
    // Keep pure integer/decimal numbers unprefixed so spreadsheets treat them as numbers
    if (preg_match('/^-?\d+(\.\d+)?$/', $str)) {
        return $str;
    }
    $first = $str[0];
    if ($first === '=' || $first === '+' || $first === '-' || $first === '@' || $first === "\t" || $first === "\r") {
        return "'" . $str;
    }
    return $str;
}

/**
 * Write a sanitized CSV row compatible across PHP 8.0–8.4+.
 *
 * @param resource $out
 * @param array<int, mixed> $row
 */
function writeReportCsvRow($out, array $row): void {
    $sanitized = [];
    foreach ($row as $cell) {
        $sanitized[] = sanitizeCsvCell($cell);
    }
    fputcsv($out, $sanitized, ',', '"', '\\');
}

/**
 * Extract standardized Month, Day of Week, ISO Date, and Readable Date/Time parts.
 *
 * @return array{month_key:string, month_label:string, day_name:string, date_iso:string, date_display:string, datetime_display:string}
 */
function formatReportDateParts(?string $dateOrDateTime): array {
    $raw = trim((string)($dateOrDateTime ?? ''));
    if ($raw === '' || $raw === '0000-00-00' || $raw === '0000-00-00 00:00:00') {
        return [
            'month_key'        => 'N/A',
            'month_label'      => 'N/A',
            'day_name'         => 'N/A',
            'date_iso'         => 'N/A',
            'date_display'     => 'N/A',
            'datetime_display' => 'N/A',
        ];
    }

    $ts = strtotime($raw);
    if ($ts === false) {
        return [
            'month_key'        => 'N/A',
            'month_label'      => 'N/A',
            'day_name'         => 'N/A',
            'date_iso'         => 'N/A',
            'date_display'     => 'N/A',
            'datetime_display' => 'N/A',
        ];
    }

    $hasTime = (bool)preg_match('/\d{1,2}:\d{2}/', $raw);

    return [
        'month_key'        => date('Y-m', $ts),
        'month_label'      => date('F Y', $ts),
        'day_name'         => date('l', $ts),
        'date_iso'         => date('Y-m-d', $ts),
        'date_display'     => date('M d, Y', $ts),
        'datetime_display' => $hasTime ? date('M d, Y h:i A', $ts) : date('M d, Y', $ts),
    ];
}

/**
 * Compute stay nights and calendar days covered (e.g. Nov 29 to Nov 30 = 1 Night / 2 Days).
 *
 * @return array{nights:int, days:int, label:string}
 */
function formatStayDurationDays(int $nights, ?string $checkIn = null, ?string $checkOut = null): array {
    $resolvedNights = $nights;
    if ($resolvedNights <= 0 && !empty($checkIn) && !empty($checkOut)) {
        $resolvedNights = calculateNights($checkIn, $checkOut);
    }
    $resolvedNights = max(1, $resolvedNights);
    $calendarDays   = $resolvedNights + 1;
    $nightWord      = $resolvedNights === 1 ? 'Night' : 'Nights';

    return [
        'nights' => $resolvedNights,
        'days'   => $calendarDays,
        'label'  => $resolvedNights . ' ' . $nightWord . ' / ' . $calendarDays . ' Days',
    ];
}

/**
 * Resolve Staff Report filter parameters (preset pills, Month Picker YYYY-MM, or Custom Date Range).
 *
 * @param array<string, mixed> $query
 * @return array{period:string, selected_month:string, from:string, to:string, has_range:bool, label:string}
 */
function resolveReportPeriodFilter(array $query, ?string $todayYmd = null): array {
    $today = ($todayYmd !== null && preg_match('/^\d{4}-\d{2}-\d{2}$/', $todayYmd))
        ? $todayYmd
        : date('Y-m-d');
    $todayTs = strtotime($today) ?: time();

    $pickedMonth = trim((string)($query['month'] ?? ''));
    $period = strtolower(trim((string)($query['period'] ?? 'all')));
    if (!in_array($period, ['all', 'today', 'week', 'month', 'picked_month', 'custom'], true)) {
        $period = 'all';
    }

    $fromDate = preg_match('/^\d{4}-\d{2}-\d{2}$/', (string)($query['from'] ?? '')) ? (string)$query['from'] : '';
    $toDate   = preg_match('/^\d{4}-\d{2}-\d{2}$/', (string)($query['to'] ?? '')) ? (string)$query['to'] : '';
    $selectedMonth = '';

    if (preg_match('/^\d{4}-(0[1-9]|1[0-2])$/', $pickedMonth)) {
        $monthTs = strtotime($pickedMonth . '-01');
        if ($monthTs !== false) {
            $period        = 'picked_month';
            $selectedMonth = $pickedMonth;
            $fromDate      = date('Y-m-01', $monthTs);
            $toDate        = date('Y-m-t', $monthTs);
        }
    } elseif ($fromDate !== '' || $toDate !== '') {
        $period = 'custom';
        if ($fromDate === '') {
            $fromDate = $toDate;
        }
        if ($toDate === '') {
            $toDate = $fromDate;
        }
        if ($fromDate > $toDate) {
            $tmp      = $fromDate;
            $fromDate = $toDate;
            $toDate   = $tmp;
        }
    } elseif ($period === 'today') {
        $fromDate = $today;
        $toDate   = $today;
    } elseif ($period === 'week') {
        $fromDate = date('Y-m-d', strtotime('-6 days', $todayTs));
        $toDate   = $today;
    } elseif ($period === 'month') {
        $selectedMonth = date('Y-m', $todayTs);
        $fromDate      = date('Y-m-01', $todayTs);
        $toDate        = date('Y-m-t', $todayTs);
    }

    $hasRange = ($fromDate !== '' && $toDate !== '');

    switch ($period) {
        case 'today':
            $label = 'Today (' . formatDate($today) . ')';
            break;
        case 'week':
            $label = 'Last 7 Days (' . formatDate($fromDate) . ' – ' . formatDate($toDate) . ')';
            break;
        case 'month':
            $label = 'This Month (' . date('F Y', $todayTs) . ')';
            break;
        case 'picked_month':
            $mTs   = strtotime($selectedMonth . '-01') ?: $todayTs;
            $label = 'Month of ' . date('F Y', $mTs) . ' (' . formatDate($fromDate) . ' – ' . formatDate($toDate) . ')';
            break;
        case 'custom':
            $label = formatDate($fromDate) . ' – ' . formatDate($toDate);
            break;
        default:
            $label = 'All Recorded History';
            break;
    }

    return [
        'period'         => $period,
        'selected_month' => $selectedMonth,
        'from'           => $fromDate,
        'to'             => $toDate,
        'has_range'      => $hasRange,
        'label'          => $label,
    ];
}

/**
 * Aggregate verified payment ledger rows into Month-by-Month Revenue Summary rows
 * while deduplicating booking-level stay nights/days and extra fees across split payments.
 *
 * @param array<int, array<string, mixed>> $revenueLedgerRows
 * @return array<int, array<string, mixed>>
 */
function aggregateMonthlyRevenueRows(array $revenueLedgerRows): array {
    $buckets = [];

    foreach ($revenueLedgerRows as $r) {
        $effectiveDate = !empty($r['verified_at']) ? (string)$r['verified_at'] : (string)($r['created_at'] ?? '');
        $parts = formatReportDateParts($effectiveDate);
        $mKey  = $parts['month_key'];
        if ($mKey === 'N/A') {
            continue;
        }

        if (!isset($buckets[$mKey])) {
            $buckets[$mKey] = [
                'month_key'      => $mKey,
                'month_label'    => $parts['month_label'],
                'tx_count'       => 0,
                'booking_count'  => 0,
                'total_nights'   => 0,
                'total_days'     => 0,
                'maya_revenue'   => 0.0,
                'gcash_revenue'  => 0.0,
                'cash_revenue'   => 0.0,
                'other_revenue'  => 0.0,
                'extras_revenue' => 0.0,
                'total_revenue'  => 0.0,
                '_seen_bookings' => [],
            ];
        }

        $amt    = (float)($r['amount'] ?? 0);
        $method = strtolower(trim((string)($r['method'] ?? '')));

        $buckets[$mKey]['tx_count']++;
        $buckets[$mKey]['total_revenue'] += $amt;

        if ($method === 'maya') {
            $buckets[$mKey]['maya_revenue'] += $amt;
        } elseif ($method === 'gcash') {
            $buckets[$mKey]['gcash_revenue'] += $amt;
        } elseif ($method === 'cash') {
            $buckets[$mKey]['cash_revenue'] += $amt;
        } else {
            $buckets[$mKey]['other_revenue'] += $amt;
        }

        $bookingId = (int)($r['booking_id'] ?? 0);
        $bookingKey = $bookingId > 0 ? (string)$bookingId : ((string)($r['booking_code'] ?? '') ?: ('tx_' . (int)($r['id'] ?? 0)));

        if (!isset($buckets[$mKey]['_seen_bookings'][$bookingKey])) {
            $buckets[$mKey]['_seen_bookings'][$bookingKey] = true;
            $stay = formatStayDurationDays(
                (int)($r['nights'] ?? 1),
                isset($r['check_in']) ? (string)$r['check_in'] : null,
                isset($r['check_out']) ? (string)$r['check_out'] : null
            );
            $extras = (float)($r['extra_person_fee'] ?? 0) + (float)($r['extra_bed_fee'] ?? 0);

            $buckets[$mKey]['booking_count']++;
            $buckets[$mKey]['total_nights']   += $stay['nights'];
            $buckets[$mKey]['total_days']     += $stay['days'];
            $buckets[$mKey]['extras_revenue'] += $extras;
        }
    }

    krsort($buckets);

    $result = [];
    foreach ($buckets as $b) {
        unset($b['_seen_bookings']);
        $result[] = $b;
    }

    return $result;
}

/**
 * Build a complete Excel-ready CSV string (with UTF-8 BOM, Report Header, Monthly Summary,
 * complete Month/Day/Date/Guest/Check-In/Check-Out/Stay Days/Revenue columns, and Grand Totals).
 *
 * @param string $exportType 'booking' | 'book_in' | 'check_out' | 'revenue' | 'monthly_csv'
 * @param array<string, mixed> $meta
 * @param array<int, array<string, mixed>> $rows
 * @param array<int, array<string, mixed>> $monthlySummary
 */
function buildStaffReportCsvString(string $exportType, array $meta, array $rows, array $monthlySummary = []): string {
    $out = fopen('php://temp', 'r+');
    fwrite($out, "\xEF\xBB\xBF"); // UTF-8 BOM for Microsoft Excel

    $hotelName   = (string)($meta['hotel_name'] ?? 'Marvelous Hotel and Dormitory');
    $periodLabel = (string)($meta['period_label'] ?? 'All Recorded History');
    $staffName   = (string)($meta['staff_name'] ?? 'Frontdesk Staff');
    $genParts    = formatReportDateParts((string)($meta['generated_at'] ?? date('Y-m-d H:i:s')));

    $titles = [
        'booking'     => 'BOOKING RESERVATIONS REPORT',
        'book_in'     => 'BOOK IN (GUEST CHECK-IN) REPORT',
        'check_out'   => 'BOOK CHECK OUT (GUEST DEPARTURES) REPORT',
        'revenue'     => 'HOTEL REVENUE & VERIFIED PAYMENTS REPORT (KITA NG HOTEL)',
        'monthly_csv' => 'OFFICIAL MONTHLY HOTEL REVENUE & GUEST BOOKINGS REPORT',
    ];
    $reportTitle = $titles[$exportType] ?? 'STAFF OPERATIONAL & REVENUE REPORT';

    // 1. Report Header Metadata Block
    writeReportCsvRow($out, [$hotelName . ' — ' . $reportTitle]);
    writeReportCsvRow($out, ['Covered Period', $periodLabel]);
    writeReportCsvRow($out, ['Prepared By', $staffName]);
    writeReportCsvRow($out, ['Generated On', $genParts['datetime_display']]);
    writeReportCsvRow($out, []);

    $isRevenueExport = ($exportType === 'revenue' || $exportType === 'monthly_csv');

    if ($isRevenueExport) {
        $summaryRows = !empty($monthlySummary) ? $monthlySummary : aggregateMonthlyRevenueRows($rows);

        // 2. Monthly Revenue Summary Block
        writeReportCsvRow($out, ['MONTHLY REVENUE SUMMARY (BUWANANG KITA NG HOTEL)']);
        writeReportCsvRow($out, [
            'Month',
            'Verified Payments',
            'Unique Bookings',
            'Total Nights Stayed',
            'Total Stay Days',
            'PayMaya Collected (PHP)',
            'GCash Collected (PHP)',
            'Cash Collected (PHP)',
            'Extra Pax & Bed Fees (PHP)',
            'Monthly Verified Revenue (PHP)',
        ]);

        if (empty($summaryRows)) {
            writeReportCsvRow($out, ['No verified revenue recorded for selected period', 0, 0, 0, 0, '0.00', '0.00', '0.00', '0.00', '0.00']);
        } else {
            $sumTx       = 0;
            $sumBookings = 0;
            $sumNights   = 0;
            $sumDays     = 0;
            $sumMaya     = 0.0;
            $sumGcash    = 0.0;
            $sumCash     = 0.0;
            $sumExtras   = 0.0;
            $sumRevenue  = 0.0;

            foreach ($summaryRows as $m) {
                $sumTx       += (int)$m['tx_count'];
                $sumBookings += (int)$m['booking_count'];
                $sumNights   += (int)$m['total_nights'];
                $sumDays     += (int)$m['total_days'];
                $sumMaya     += (float)$m['maya_revenue'];
                $sumGcash    += (float)$m['gcash_revenue'];
                $sumCash     += (float)$m['cash_revenue'];
                $sumExtras   += (float)$m['extras_revenue'];
                $sumRevenue  += (float)$m['total_revenue'];

                writeReportCsvRow($out, [
                    $m['month_label'],
                    (int)$m['tx_count'],
                    (int)$m['booking_count'],
                    (int)$m['total_nights'],
                    (int)$m['total_days'],
                    number_format((float)$m['maya_revenue'], 2, '.', ''),
                    number_format((float)$m['gcash_revenue'], 2, '.', ''),
                    number_format((float)$m['cash_revenue'], 2, '.', ''),
                    number_format((float)$m['extras_revenue'], 2, '.', ''),
                    number_format((float)$m['total_revenue'], 2, '.', ''),
                ]);
            }

            writeReportCsvRow($out, [
                'MONTHLY SUMMARY TOTAL',
                $sumTx,
                $sumBookings,
                $sumNights,
                $sumDays,
                number_format($sumMaya, 2, '.', ''),
                number_format($sumGcash, 2, '.', ''),
                number_format($sumCash, 2, '.', ''),
                number_format($sumExtras, 2, '.', ''),
                number_format($sumRevenue, 2, '.', ''),
            ]);
        }

        writeReportCsvRow($out, []);

        // 3. Detailed Revenue & Guest Booking Ledger
        writeReportCsvRow($out, ['DETAILED GUEST BOOKINGS & VERIFIED REVENUE LEDGER']);
        writeReportCsvRow($out, [
            'Payment ID',
            'Month',
            'Day',
            'Date Verified',
            'Time Verified',
            'Booking Code',
            'Guest Name (Booked By)',
            'Contact Number',
            'Room',
            'Date Booked',
            'Check-In Date',
            'Actual Check-In',
            'Check-Out Date',
            'Actual Check-Out',
            'Nights Stayed',
            'Days Covered',
            'Base Pax',
            'Extra Pax',
            'Extra Beds',
            'Payment Method',
            'Reference #',
            'Room Subtotal (PHP)',
            'Extra Fees (PHP)',
            'Total Booking Amount (PHP)',
            'Verified Revenue Collected (PHP)',
            'Verified By',
            'Booking Status',
        ]);

        $totNights     = 0;
        $totDays       = 0;
        $totBasePax    = 0;
        $totExtraPax   = 0;
        $totExtraBeds  = 0;
        $totSubtotal   = 0.0;
        $totExtras     = 0.0;
        $totBookingAmt = 0.0;
        $totCollected  = 0.0;
        $seenBookings  = [];

        foreach ($rows as $r) {
            $verifiedRaw = !empty($r['verified_at']) ? (string)$r['verified_at'] : (string)($r['created_at'] ?? '');
            $vParts      = formatReportDateParts($verifiedRaw);
            $vTs         = strtotime($verifiedRaw);
            $vTimeStr    = ($vTs !== false && preg_match('/\d{1,2}:\d{2}/', $verifiedRaw)) ? date('h:i A', $vTs) : 'N/A';

            $bookedParts   = formatReportDateParts((string)($r['booked_at'] ?? ''));
            $checkInParts  = formatReportDateParts((string)($r['check_in'] ?? ''));
            $checkOutParts = formatReportDateParts((string)($r['check_out'] ?? ''));
            $actualInParts = formatReportDateParts((string)($r['checked_in_at'] ?? ''));
            $actualOutParts = formatReportDateParts((string)($r['checked_out_at'] ?? ''));

            $stay = formatStayDurationDays(
                (int)($r['nights'] ?? 1),
                isset($r['check_in']) ? (string)$r['check_in'] : null,
                isset($r['check_out']) ? (string)$r['check_out'] : null
            );

            $roomSubtotal = (float)($r['room_subtotal'] ?? $r['subtotal'] ?? 0);
            $extrasAmt    = (float)($r['extra_person_fee'] ?? 0) + (float)($r['extra_bed_fee'] ?? 0);
            $bookingTotal = (float)($r['booking_total'] ?? $r['total_amount'] ?? ($roomSubtotal + $extrasAmt));
            $collectedAmt = (float)($r['amount'] ?? 0);

            $verifierName = trim((string)($r['verifier_fn'] ?? '') . ' ' . (string)($r['verifier_ln'] ?? ''));
            if ($verifierName === '') {
                $verifierName = 'Staff/Admin';
            }

            $bKey = (string)($r['booking_id'] ?? $r['booking_code'] ?? ('tx_' . ($r['id'] ?? '')));
            if (!isset($seenBookings[$bKey])) {
                $seenBookings[$bKey] = true;
                $totNights     += $stay['nights'];
                $totDays       += $stay['days'];
                $totBasePax    += (int)($r['num_guests'] ?? 0);
                $totExtraPax   += (int)($r['extra_persons'] ?? 0);
                $totExtraBeds  += (int)($r['extra_beds'] ?? 0);
                $totSubtotal   += $roomSubtotal;
                $totExtras     += $extrasAmt;
                $totBookingAmt += $bookingTotal;
            }
            $totCollected += $collectedAmt;

            writeReportCsvRow($out, [
                (int)($r['id'] ?? 0),
                $vParts['month_label'],
                $vParts['day_name'],
                $vParts['date_iso'],
                $vTimeStr,
                (string)($r['booking_code'] ?? ''),
                formatFullName($r),
                !empty($r['phone']) ? (string)$r['phone'] : 'N/A',
                'Room #' . ($r['room_number'] ?? '') . ' - ' . ($r['room_name'] ?? ''),
                $bookedParts['date_iso'],
                $checkInParts['date_iso'],
                $actualInParts['datetime_display'],
                $checkOutParts['date_iso'],
                $actualOutParts['datetime_display'],
                $stay['nights'],
                $stay['days'],
                (int)($r['num_guests'] ?? 0),
                (int)($r['extra_persons'] ?? 0),
                (int)($r['extra_beds'] ?? 0),
                strtoupper((string)($r['method'] ?? '')),
                !empty($r['reference_number']) ? (string)$r['reference_number'] : 'N/A',
                number_format($roomSubtotal, 2, '.', ''),
                number_format($extrasAmt, 2, '.', ''),
                number_format($bookingTotal, 2, '.', ''),
                number_format($collectedAmt, 2, '.', ''),
                $verifierName,
                strtoupper((string)($r['booking_status'] ?? 'verified')),
            ]);
        }

        writeReportCsvRow($out, [
            'GRAND TOTAL',
            count($rows) . ' Payment(s)',
            count($seenBookings) . ' Booking(s)',
            '',
            '',
            '',
            '',
            '',
            '',
            '',
            '',
            '',
            '',
            '',
            $totNights,
            $totDays,
            $totBasePax,
            $totExtraPax,
            $totExtraBeds,
            '',
            '',
            number_format($totSubtotal, 2, '.', ''),
            number_format($totExtras, 2, '.', ''),
            number_format($totBookingAmt, 2, '.', ''),
            number_format($totCollected, 2, '.', ''),
            '',
            '',
        ]);
    } else {
        // Operational Tabs: booking | book_in | check_out
        $primaryDateHeader = 'Date Booked';
        if ($exportType === 'book_in') {
            $primaryDateHeader = 'Check-In Date';
        } elseif ($exportType === 'check_out') {
            $primaryDateHeader = 'Check-Out Date';
        }

        writeReportCsvRow($out, [
            'Month',
            'Day',
            $primaryDateHeader,
            'Booking Code',
            'Guest Name (Booked By)',
            'Contact Number',
            'Room',
            'Date Booked',
            'Scheduled Check-In',
            'Actual Check-In',
            'Scheduled Check-Out',
            'Actual Check-Out',
            'Nights Stayed',
            'Days Covered',
            'Base Pax',
            'Extra Pax',
            'Extra Beds',
            'Room Subtotal (PHP)',
            'Extra Fees (PHP)',
            'Total Booking Amount (PHP)',
            'Verified Revenue Paid (PHP)',
            'Balance Due (PHP)',
            'Booking Status',
        ]);

        $totNights       = 0;
        $totDays         = 0;
        $totBasePax      = 0;
        $totExtraPax     = 0;
        $totExtraBeds    = 0;
        $totSubtotal     = 0.0;
        $totExtras       = 0.0;
        $totBilled       = 0.0;
        $totVerifiedPaid = 0.0;
        $totBalance      = 0.0;

        foreach ($rows as $r) {
            if ($exportType === 'book_in') {
                $anchorRaw = !empty($r['checked_in_at']) ? (string)$r['checked_in_at'] : (string)($r['check_in'] ?? '');
            } elseif ($exportType === 'check_out') {
                $anchorRaw = !empty($r['checked_out_at']) ? (string)$r['checked_out_at'] : (string)($r['check_out'] ?? '');
            } else {
                $anchorRaw = (string)($r['created_at'] ?? $r['check_in'] ?? '');
            }

            $anchorParts    = formatReportDateParts($anchorRaw);
            $bookedParts    = formatReportDateParts((string)($r['created_at'] ?? ''));
            $checkInParts   = formatReportDateParts((string)($r['check_in'] ?? ''));
            $checkOutParts  = formatReportDateParts((string)($r['check_out'] ?? ''));
            $actualInParts  = formatReportDateParts((string)($r['checked_in_at'] ?? ''));
            $actualOutParts = formatReportDateParts((string)($r['checked_out_at'] ?? ''));

            $stay = formatStayDurationDays(
                (int)($r['nights'] ?? 1),
                isset($r['check_in']) ? (string)$r['check_in'] : null,
                isset($r['check_out']) ? (string)$r['check_out'] : null
            );

            $extrasAmt    = (float)($r['extra_person_fee'] ?? 0) + (float)($r['extra_bed_fee'] ?? 0);
            $totalBilled  = (float)($r['total_amount'] ?? 0);
            $roomSubtotal = isset($r['subtotal']) ? (float)$r['subtotal'] : max(0.0, $totalBilled - $extrasAmt);
            $verifiedPaid = (float)($r['verified_paid'] ?? 0);
            $statusLower  = strtolower((string)($r['status'] ?? ''));
            $balanceDue   = in_array($statusLower, ['cancelled', 'rejected'], true)
                ? 0.0
                : max(0.0, $totalBilled - $verifiedPaid);

            $totNights       += $stay['nights'];
            $totDays         += $stay['days'];
            $totBasePax      += (int)($r['num_guests'] ?? 0);
            $totExtraPax     += (int)($r['extra_persons'] ?? 0);
            $totExtraBeds    += (int)($r['extra_beds'] ?? 0);
            $totSubtotal     += $roomSubtotal;
            $totExtras       += $extrasAmt;
            $totBilled       += $totalBilled;
            $totVerifiedPaid += $verifiedPaid;
            $totBalance      += $balanceDue;

            writeReportCsvRow($out, [
                $anchorParts['month_label'],
                $anchorParts['day_name'],
                $anchorParts['date_iso'],
                (string)($r['booking_code'] ?? ''),
                formatFullName($r),
                !empty($r['phone']) ? (string)$r['phone'] : (!empty($r['email']) ? (string)$r['email'] : 'N/A'),
                'Room #' . ($r['room_number'] ?? '') . ' - ' . ($r['room_name'] ?? ''),
                $bookedParts['date_iso'],
                $checkInParts['date_iso'],
                $actualInParts['datetime_display'],
                $checkOutParts['date_iso'],
                $actualOutParts['datetime_display'],
                $stay['nights'],
                $stay['days'],
                (int)($r['num_guests'] ?? 0),
                (int)($r['extra_persons'] ?? 0),
                (int)($r['extra_beds'] ?? 0),
                number_format($roomSubtotal, 2, '.', ''),
                number_format($extrasAmt, 2, '.', ''),
                number_format($totalBilled, 2, '.', ''),
                number_format($verifiedPaid, 2, '.', ''),
                number_format($balanceDue, 2, '.', ''),
                strtoupper((string)($r['status'] ?? '')),
            ]);
        }

        writeReportCsvRow($out, [
            'GRAND TOTAL',
            count($rows) . ' Record(s)',
            '',
            '',
            '',
            '',
            '',
            '',
            '',
            '',
            '',
            '',
            $totNights,
            $totDays,
            $totBasePax,
            $totExtraPax,
            $totExtraBeds,
            number_format($totSubtotal, 2, '.', ''),
            number_format($totExtras, 2, '.', ''),
            number_format($totBilled, 2, '.', ''),
            number_format($totVerifiedPaid, 2, '.', ''),
            number_format($totBalance, 2, '.', ''),
            '',
        ]);
    }

    rewind($out);
    $csv = (string)stream_get_contents($out);
    fclose($out);
    return $csv;
}
