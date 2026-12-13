<?php
declare(strict_types=1);

use PHPUnit\Framework\TestCase;

final class ReportExportTest extends TestCase
{
    public function testFormatReportDatePartsExtractsMonthDayAndDates(): void
    {
        $parts = formatReportDateParts('2026-11-29 09:45:00');

        $this->assertSame('2026-11', $parts['month_key']);
        $this->assertSame('November 2026', $parts['month_label']);
        $this->assertSame('Sunday', $parts['day_name']);
        $this->assertSame('2026-11-29', $parts['date_iso']);
        $this->assertSame('Nov 29, 2026', $parts['date_display']);
        $this->assertSame('Nov 29, 2026 09:45 AM', $parts['datetime_display']);
    }

    public function testFormatReportDatePartsHandlesEmptyOrDateOnlyValues(): void
    {
        $dateOnly = formatReportDateParts('2026-12-01');
        $this->assertSame('December 2026', $dateOnly['month_label']);
        $this->assertSame('Tuesday', $dateOnly['day_name']);
        $this->assertSame('Nov 30, 2026' === $dateOnly['date_display'], false);
        $this->assertSame('Dec 01, 2026', $dateOnly['date_display']);
        $this->assertSame('Dec 01, 2026', $dateOnly['datetime_display']);

        $empty = formatReportDateParts(null);
        $this->assertSame('N/A', $empty['month_label']);
        $this->assertSame('N/A', $empty['day_name']);
        $this->assertSame('N/A', $empty['date_iso']);
    }

    public function testFormatStayDurationDaysComputesNightsAndCalendarDays(): void
    {
        $stay = formatStayDurationDays(1, '2026-11-29', '2026-11-30');
        $this->assertSame(1, $stay['nights']);
        $this->assertSame(2, $stay['days']);
        $this->assertSame('1 Night / 2 Days', $stay['label']);

        $multi = formatStayDurationDays(3, '2026-12-10', '2026-12-13');
        $this->assertSame(3, $multi['nights']);
        $this->assertSame(4, $multi['days']);
        $this->assertSame('3 Nights / 4 Days', $multi['label']);
    }

    public function testSanitizeCsvCellEscapesFormulaInjectionButPreservesNumbers(): void
    {
        $this->assertSame("'=CMD|' /C calc'!A0", sanitizeCsvCell("=CMD|' /C calc'!A0"));
        $this->assertSame("'+639090912345", sanitizeCsvCell("+639090912345"));
        $this->assertSame("'@admin", sanitizeCsvCell("@admin"));
        $this->assertSame('14300.00', sanitizeCsvCell('14300.00'));
        $this->assertSame('-250.50', sanitizeCsvCell('-250.50'));
        $this->assertSame("'-malicious", sanitizeCsvCell('-malicious'));
    }

    public function testResolveReportPeriodFilterSupportsPickedMonth(): void
    {
        $resolved = resolveReportPeriodFilter(['month' => '2026-11'], '2026-12-13');

        $this->assertSame('picked_month', $resolved['period']);
        $this->assertSame('2026-11', $resolved['selected_month']);
        $this->assertSame('2026-11-01', $resolved['from']);
        $this->assertSame('2026-11-30', $resolved['to']);
        $this->assertTrue($resolved['has_range']);
        $this->assertStringContainsString('November 2026', $resolved['label']);
    }

    public function testAggregateMonthlyRevenueRowsGroupsByMonthWithoutDoubleCountingSplitPayments(): void
    {
        $ledgerRows = [
            [
                'id' => 10,
                'booking_id' => 101,
                'amount' => '1500.00',
                'method' => 'maya',
                'verified_at' => '2026-11-29 09:32:00',
                'created_at' => '2026-11-29 09:00:00',
                'nights' => 2,
                'extra_person_fee' => '300.00',
                'extra_bed_fee' => '0.00',
            ],
            [
                'id' => 11,
                'booking_id' => 101, // second payment on same booking 101
                'amount' => '1800.00',
                'method' => 'cash',
                'verified_at' => '2026-11-30 11:00:00',
                'created_at' => '2026-11-30 11:00:00',
                'nights' => 2,
                'extra_person_fee' => '300.00',
                'extra_bed_fee' => '0.00',
            ],
            [
                'id' => 12,
                'booking_id' => 102,
                'amount' => '3800.00',
                'method' => 'gcash',
                'verified_at' => '2026-12-05 14:15:00',
                'created_at' => '2026-12-05 14:00:00',
                'nights' => 1,
                'extra_person_fee' => '0.00',
                'extra_bed_fee' => '500.00',
            ],
        ];

        $monthly = aggregateMonthlyRevenueRows($ledgerRows);

        $this->assertCount(2, $monthly);
        // Sorted newest month first: December 2026 then November 2026
        $this->assertSame('2026-12', $monthly[0]['month_key']);
        $this->assertSame('December 2026', $monthly[0]['month_label']);
        $this->assertSame(1, $monthly[0]['tx_count']);
        $this->assertSame(1, $monthly[0]['booking_count']);
        $this->assertSame(1, $monthly[0]['total_nights']);
        $this->assertSame(2, $monthly[0]['total_days']);
        $this->assertEqualsWithDelta(3800.00, $monthly[0]['total_revenue'], 0.001);
        $this->assertEqualsWithDelta(3800.00, $monthly[0]['gcash_revenue'], 0.001);
        $this->assertEqualsWithDelta(500.00, $monthly[0]['extras_revenue'], 0.001);

        $this->assertSame('2026-11', $monthly[1]['month_key']);
        $this->assertSame('November 2026', $monthly[1]['month_label']);
        $this->assertSame(2, $monthly[1]['tx_count']);
        $this->assertSame(1, $monthly[1]['booking_count']);
        $this->assertSame(2, $monthly[1]['total_nights']); // Not doubled to 4!
        $this->assertSame(3, $monthly[1]['total_days']);
        $this->assertEqualsWithDelta(3300.00, $monthly[1]['total_revenue'], 0.001);
        $this->assertEqualsWithDelta(1500.00, $monthly[1]['maya_revenue'], 0.001);
        $this->assertEqualsWithDelta(1800.00, $monthly[1]['cash_revenue'], 0.001);
        $this->assertEqualsWithDelta(300.00, $monthly[1]['extras_revenue'], 0.001); // Not doubled to 600!
    }

    public function testBuildStaffReportCsvIncludesMonthsDaysDatesCheckInCheckOutAndMonthlyRevenue(): void
    {
        $meta = [
            'hotel_name' => 'Marvelous Hotel and Dormitory',
            'period_label' => 'Month of November 2026',
            'staff_name' => 'Maria Santos',
            'generated_at' => '2026-12-13 12:00:00',
        ];

        $sampleLedgerRows = [
            [
                'id' => 25,
                'booking_id' => 7,
                'booking_code' => 'MH-4F496533',
                'booked_at' => '2026-11-28 19:10:00',
                'check_in' => '2026-11-29',
                'check_out' => '2026-11-30',
                'checked_in_at' => '2026-11-29 09:32:00',
                'checked_out_at' => '2026-11-30 11:45:00',
                'nights' => 1,
                'num_guests' => 4,
                'extra_persons' => 1,
                'extra_beds' => 0,
                'room_subtotal' => '2700.00',
                'extra_person_fee' => '300.00',
                'extra_bed_fee' => '0.00',
                'booking_total' => '3000.00',
                'amount' => '3000.00',
                'method' => 'maya',
                'reference_number' => 'MYA-998877',
                'verified_at' => '2026-11-29 09:30:00',
                'created_at' => '2026-11-29 09:20:00',
                'first_name' => 'den',
                'middle_name' => 'g',
                'last_name' => 'gallo',
                'suffix' => 'Jr.',
                'phone' => '09098060501',
                'room_number' => '301',
                'room_name' => 'Executive Suite 301',
                'verifier_fn' => 'Maria',
                'verifier_ln' => 'Santos',
                'booking_status' => 'checked_out',
            ],
        ];

        $monthlySummary = aggregateMonthlyRevenueRows($sampleLedgerRows);
        $csv = buildStaffReportCsvString('monthly_csv', $meta, $sampleLedgerRows, $monthlySummary);

        // UTF-8 BOM present for Excel compatibility
        $this->assertStringStartsWith("\xEF\xBB\xBF", $csv);
        // Metadata header & Monthly Revenue Summary section
        $this->assertStringContainsString('Marvelous Hotel and Dormitory', $csv);
        $this->assertStringContainsString('MONTHLY REVENUE SUMMARY', $csv);
        $this->assertStringContainsString('November 2026', $csv);
        // Guest booking details: Month, Day, Date, Check-In, Check-Out, Nights, Days, Guest, Revenue
        $this->assertStringContainsString('Sunday', $csv);
        $this->assertStringContainsString('MH-4F496533', $csv);
        $this->assertStringContainsString('den g gallo Jr.', $csv);
        $this->assertStringContainsString('09098060501', $csv);
        $this->assertStringContainsString('2026-11-29', $csv);
        $this->assertStringContainsString('2026-11-30', $csv);
        $this->assertStringContainsString('3000.00', $csv);
        $this->assertStringContainsString('GRAND TOTAL', $csv);

        // Also verify Book-In tab CSV includes Month, Day, Date Booked, Check-In, Check-Out, Nights, Days, Revenue Paid
        $bookInRows = [
            [
                'booking_code' => 'MH-D0FED7C8',
                'created_at' => '2026-11-28 15:00:00',
                'check_in' => '2026-11-29',
                'check_out' => '2026-11-30',
                'checked_in_at' => '2026-11-29 09:45:00',
                'checked_out_at' => '2026-11-30 11:30:00',
                'nights' => 1,
                'num_guests' => 2,
                'extra_persons' => 0,
                'extra_beds' => 0,
                'subtotal' => '950.00',
                'extra_person_fee' => '0.00',
                'extra_bed_fee' => '0.00',
                'total_amount' => '950.00',
                'verified_paid' => '950.00',
                'status' => 'checked_out',
                'first_name' => 'Ian',
                'middle_name' => 'lin',
                'last_name' => 'lun',
                'suffix' => 'Sr.',
                'phone' => '09090912345',
                'room_number' => '102',
                'room_name' => 'Standard Room 102',
            ],
        ];
        $bookInCsv = buildStaffReportCsvString('book_in', $meta, $bookInRows);
        $this->assertStringContainsString('November 2026', $bookInCsv);
        $this->assertStringContainsString('Sunday', $bookInCsv);
        $this->assertStringContainsString('2026-11-28', $bookInCsv);
        $this->assertStringContainsString('2026-11-29', $bookInCsv);
        $this->assertStringContainsString('2026-11-30', $bookInCsv);
        $this->assertStringContainsString('Ian lin lun Sr.', $bookInCsv);
        $this->assertStringContainsString('950.00', $bookInCsv);
        $this->assertStringContainsString('GRAND TOTAL', $bookInCsv);
    }
}
