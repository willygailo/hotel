<?php
require_once __DIR__ . '/../../backend/core/config.php';
require_once __DIR__ . '/../../backend/core/db.php';
require_once __DIR__ . '/../../backend/core/session.php';
require_once __DIR__ . '/../../backend/core/functions.php';
require_once __DIR__ . '/../../backend/core/report-export.php';

requireRole('staff');
releaseReadOnlySession();

throttleStaleBookingSweep(24, 15);
ensureBookingPricingAndExtrasSchema();

$staffId = currentUserId();
$staff   = dbRow("SELECT * FROM users WHERE id = ?", [$staffId]);
$staffName = $staff ? formatFullName($staff) : 'Frontdesk Staff';
$hotelName = getSetting('hotel_name', 'Marvelous Hotel and Dormitory');

// Active report tab: booking | book_in | check_out | revenue
$tab = strtolower(trim((string)($_GET['tab'] ?? 'book_in')));
if (!in_array($tab, ['booking', 'book_in', 'check_out', 'revenue'], true)) {
    $tab = 'book_in';
}

// Export mode: '' | 'csv' (active tab) | 'monthly_csv' (full monthly revenue & bookings report)
$exportMode = strtolower(trim((string)($_GET['export'] ?? '')));
if (!in_array($exportMode, ['', 'csv', 'monthly_csv'], true)) {
    $exportMode = '';
}
$isExport = ($exportMode !== '');

// Period preset: all | today | week | month | picked_month | custom
$filterInfo    = resolveReportPeriodFilter($_GET);
$period        = $filterInfo['period'];
$selectedMonth = $filterInfo['selected_month'];
$fromDate      = $filterInfo['from'];
$toDate        = $filterInfo['to'];
$hasDateRange  = $filterInfo['has_range'];
$periodLabel   = $filterInfo['label'];

// Sidebar badge counts
$GLOBALS['pendingBookings'] = (int)(dbRow("SELECT COUNT(*) AS cnt FROM bookings WHERE status = 'pending'")['cnt'] ?? 0);
$GLOBALS['pendingPayments'] = (int)(dbRow("SELECT COUNT(*) AS cnt FROM payments WHERE status = 'pending'")['cnt'] ?? 0);

// Global Hotel Revenue KPIs (Kita ng Hotel)
$revKpis = dbRow("
    SELECT
        COALESCE(SUM(CASE WHEN status = 'verified' THEN amount ELSE 0 END), 0) AS total_revenue,
        COALESCE(SUM(CASE WHEN status = 'verified' AND DATE(COALESCE(verified_at, created_at)) = CURDATE() THEN amount ELSE 0 END), 0) AS today_revenue,
        COALESCE(SUM(CASE WHEN status = 'verified' AND YEAR(COALESCE(verified_at, created_at)) = YEAR(CURDATE()) AND MONTH(COALESCE(verified_at, created_at)) = MONTH(CURDATE()) THEN amount ELSE 0 END), 0) AS month_revenue,
        COALESCE(SUM(CASE WHEN status = 'verified' AND method = 'maya' THEN amount ELSE 0 END), 0) AS maya_revenue,
        COALESCE(SUM(CASE WHEN status = 'verified' AND method = 'gcash' THEN amount ELSE 0 END), 0) AS gcash_revenue,
        COALESCE(SUM(CASE WHEN status = 'verified' AND method = 'cash' THEN amount ELSE 0 END), 0) AS cash_revenue,
        SUM(CASE WHEN status = 'verified' THEN 1 ELSE 0 END) AS verified_tx_count
    FROM payments
") ?: [];

$bookingKpis = dbRow("
    SELECT
        COUNT(*) AS total_bookings,
        SUM(CASE WHEN status IN ('checked_in', 'checked_out') OR checked_in_at IS NOT NULL THEN 1 ELSE 0 END) AS total_book_in,
        SUM(CASE WHEN status = 'checked_out' OR checked_out_at IS NOT NULL THEN 1 ELSE 0 END) AS total_check_out,
        SUM(CASE WHEN status = 'checked_in' THEN 1 ELSE 0 END) AS active_inhouse,
        COALESCE(SUM(CASE WHEN status IN ('confirmed', 'checked_in', 'checked_out') THEN (COALESCE(extra_person_fee, 0) + COALESCE(extra_bed_fee, 0)) ELSE 0 END), 0) AS extras_revenue
    FROM bookings
") ?: [];

$rowLimit300 = $isExport ? '' : ' LIMIT 300';
$rowLimit500 = $isExport ? '' : ' LIMIT 500';

// 1. Booking Report Rows
$bkWhere = ["1=1"];
$bkParams = [];
if ($hasDateRange) {
    $bkWhere[] = "DATE(b.created_at) BETWEEN ? AND ?";
    $bkParams[] = $fromDate;
    $bkParams[] = $toDate;
}
$bookingReportRows = dbRows("
    SELECT b.*,
           u.first_name, u.middle_name, u.last_name, u.suffix, u.phone, u.email,
           r.room_number, r.name AS room_name,
           COALESCE(ps.paid_amt, 0) AS verified_paid
    FROM bookings b
    JOIN users u ON b.user_id = u.id
    JOIN rooms r ON b.room_id = r.id
    LEFT JOIN (
        SELECT booking_id, SUM(CASE WHEN status = 'verified' THEN amount ELSE 0 END) AS paid_amt
        FROM payments
        GROUP BY booking_id
    ) ps ON ps.booking_id = b.id
    WHERE " . implode(' AND ', $bkWhere) . "
    ORDER BY b.id DESC" . $rowLimit300 . "
", $bkParams);

// 2. Book In (Check-in) Report Rows
$inWhere = ["(b.status IN ('checked_in', 'checked_out') OR b.checked_in_at IS NOT NULL)"];
$inParams = [];
if ($hasDateRange) {
    $inWhere[] = "DATE(COALESCE(b.checked_in_at, b.check_in)) BETWEEN ? AND ?";
    $inParams[] = $fromDate;
    $inParams[] = $toDate;
}
$bookInReportRows = dbRows("
    SELECT b.*,
           u.first_name, u.middle_name, u.last_name, u.suffix, u.phone, u.email,
           r.room_number, r.name AS room_name,
           COALESCE(ps.paid_amt, 0) AS verified_paid
    FROM bookings b
    JOIN users u ON b.user_id = u.id
    JOIN rooms r ON b.room_id = r.id
    LEFT JOIN (
        SELECT booking_id, SUM(CASE WHEN status = 'verified' THEN amount ELSE 0 END) AS paid_amt
        FROM payments
        GROUP BY booking_id
    ) ps ON ps.booking_id = b.id
    WHERE " . implode(' AND ', $inWhere) . "
    ORDER BY COALESCE(b.checked_in_at, b.updated_at) DESC, b.id DESC" . $rowLimit300 . "
", $inParams);

// 3. Book Check Out Report Rows
$outWhere = ["(b.status = 'checked_out' OR b.checked_out_at IS NOT NULL)"];
$outParams = [];
if ($hasDateRange) {
    $outWhere[] = "DATE(COALESCE(b.checked_out_at, b.check_out)) BETWEEN ? AND ?";
    $outParams[] = $fromDate;
    $outParams[] = $toDate;
}
$checkOutReportRows = dbRows("
    SELECT b.*,
           u.first_name, u.middle_name, u.last_name, u.suffix, u.phone, u.email,
           r.room_number, r.name AS room_name,
           COALESCE(ps.paid_amt, 0) AS verified_paid
    FROM bookings b
    JOIN users u ON b.user_id = u.id
    JOIN rooms r ON b.room_id = r.id
    LEFT JOIN (
        SELECT booking_id, SUM(CASE WHEN status = 'verified' THEN amount ELSE 0 END) AS paid_amt
        FROM payments
        GROUP BY booking_id
    ) ps ON ps.booking_id = b.id
    WHERE " . implode(' AND ', $outWhere) . "
    ORDER BY COALESCE(b.checked_out_at, b.updated_at) DESC, b.id DESC" . $rowLimit300 . "
", $outParams);

// 4. Revenue Report Rows (Verified Payments + Complete Booking Stay Details + Monthly Breakdown)
$revWhere = ["p.status = 'verified'"];
$revParams = [];
if ($hasDateRange) {
    $revWhere[] = "DATE(COALESCE(p.verified_at, p.created_at)) BETWEEN ? AND ?";
    $revParams[] = $fromDate;
    $revParams[] = $toDate;
}
$allPeriodRevenueRows = dbRows("
    SELECT p.*,
           b.booking_code, b.created_at AS booked_at,
           b.check_in, b.check_out, b.checked_in_at, b.checked_out_at,
           b.nights, b.num_guests,
           b.extra_persons, b.extra_beds, b.extra_person_fee, b.extra_bed_fee,
           b.subtotal AS room_subtotal, b.total_amount AS booking_total,
           b.status AS booking_status,
           u.first_name, u.middle_name, u.last_name, u.suffix, u.phone, u.email,
           r.room_number, r.name AS room_name,
           v.first_name AS verifier_fn, v.last_name AS verifier_ln, v.role AS verifier_role
    FROM payments p
    JOIN bookings b ON p.booking_id = b.id
    JOIN users u ON p.user_id = u.id
    JOIN rooms r ON b.room_id = r.id
    LEFT JOIN users v ON p.verified_by = v.id
    WHERE " . implode(' AND ', $revWhere) . "
    ORDER BY COALESCE(p.verified_at, p.created_at) DESC, p.id DESC
", $revParams);

$monthlyRevenueRows = aggregateMonthlyRevenueRows($allPeriodRevenueRows);
$revenueLedgerRows  = $isExport ? $allPeriodRevenueRows : array_slice($allPeriodRevenueRows, 0, 500);

$periodRevenueTotal = 0.0;
$periodMayaTotal    = 0.0;
$periodGcashTotal   = 0.0;
$periodCashTotal    = 0.0;
foreach ($monthlyRevenueRows as $mRow) {
    $periodRevenueTotal += (float)$mRow['total_revenue'];
    $periodMayaTotal    += (float)$mRow['maya_revenue'];
    $periodGcashTotal   += (float)$mRow['gcash_revenue'];
    $periodCashTotal    += (float)$mRow['cash_revenue'];
}

$roomRevenueSummary = dbRows("
    SELECT r.room_number, r.name AS room_name,
           COUNT(DISTINCT p.id) AS tx_count,
           COUNT(DISTINCT b.id) AS booking_count,
           COALESCE(SUM(p.amount), 0) AS room_revenue
    FROM rooms r
    LEFT JOIN bookings b ON b.room_id = r.id
    LEFT JOIN payments p ON p.booking_id = b.id AND p.status = 'verified'"
    . ($hasDateRange ? " AND DATE(COALESCE(p.verified_at, p.created_at)) BETWEEN ? AND ?" : "") . "
    WHERE r.status != 'maintenance'
    GROUP BY r.id, r.room_number, r.name
    ORDER BY room_revenue DESC, r.room_number ASC
", $hasDateRange ? [$fromDate, $toDate] : []);

// Optional CSV Export (Active Tab CSV or Official Monthly Revenue CSV)
if ($isExport) {
    $effectiveExportType = ($exportMode === 'monthly_csv') ? 'monthly_csv' : $tab;
    $monthSlug = ($selectedMonth !== '') ? ('_' . str_replace('-', '', $selectedMonth)) : '';
    $filenamePrefix = ($effectiveExportType === 'monthly_csv')
        ? 'marvelous_hotel_monthly_revenue_report'
        : ('marvelous_hotel_' . $tab . '_report');
    $filename = $filenamePrefix . $monthSlug . '_' . date('Ymd_His') . '.csv';

    $exportRows = match ($effectiveExportType) {
        'booking'   => $bookingReportRows,
        'book_in'   => $bookInReportRows,
        'check_out' => $checkOutReportRows,
        default     => $allPeriodRevenueRows,
    };

    $csvPayload = buildStaffReportCsvString(
        $effectiveExportType,
        [
            'hotel_name'   => $hotelName,
            'period_label' => $periodLabel,
            'staff_name'   => $staffName,
            'generated_at' => date('Y-m-d H:i:s'),
        ],
        $exportRows,
        $monthlyRevenueRows
    );

    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename="' . $filename . '"');
    echo $csvPayload;
    exit;
}

$buildReportUrl = function (array $overrides = []) use ($tab, $period, $selectedMonth, $fromDate, $toDate): string {
    $usePeriod = $overrides['period'] ?? $period;
    $q = [
        'tab'    => $overrides['tab'] ?? $tab,
        'period' => $usePeriod,
    ];
    if ($usePeriod === 'picked_month') {
        $m = $overrides['month'] ?? $selectedMonth;
        if ($m !== '') {
            $q['month'] = $m;
        }
    } elseif ($usePeriod === 'custom') {
        $f = $overrides['from'] ?? $fromDate;
        $t = $overrides['to'] ?? $toDate;
        if ($f !== '') $q['from'] = $f;
        if ($t !== '') $q['to'] = $t;
    }
    if (!empty($overrides['export'])) {
        $q['export'] = $overrides['export'];
    }
    return 'reports.php?' . http_build_query($q);
};
?>
<!DOCTYPE html>
<html lang="en">
<head>
  <meta charset="UTF-8">
  <meta name="viewport" content="width=device-width, initial-scale=1.0">
  <title>Staff Reports &amp; Hotel Revenue — <?= h($hotelName) ?></title>
  <?php require_once __DIR__ . '/../components/page-head.php'; renderPerformanceHeadLinks(false); ?>
  <link rel="stylesheet" href="<?= h(assetUrl('css/base.css')) ?>">
  <link rel="stylesheet" href="<?= h(assetUrl('css/staff.css')) ?>">
  <style>
    .print-only-header { display: none; }
    .report-nav-tabs {
      display: grid;
      grid-template-columns: repeat(auto-fit, minmax(200px, 1fr));
      gap: 12px;
      margin-bottom: 20px;
    }
    .report-nav-card {
      display: flex;
      align-items: center;
      gap: 12px;
      padding: 14px 16px;
      border-radius: 12px;
      background: rgba(255, 255, 255, 0.03);
      border: 1px solid rgba(78, 154, 241, 0.22);
      color: var(--text-main);
      text-decoration: none;
      transition: all 0.2s ease;
    }
    .report-nav-card:hover {
      background: rgba(78, 154, 241, 0.12);
      border-color: var(--accent);
      color: #fff;
      transform: translateY(-2px);
    }
    .report-nav-card.active {
      background: linear-gradient(135deg, rgba(201, 168, 76, 0.22), rgba(78, 154, 241, 0.18));
      border-color: var(--gold);
      color: #fff;
      box-shadow: 0 6px 20px rgba(0, 0, 0, 0.35);
    }
    .report-nav-icon {
      width: 40px;
      height: 40px;
      border-radius: 10px;
      display: flex;
      align-items: center;
      justify-content: center;
      font-size: 1.1rem;
      flex-shrink: 0;
    }
    @media print {
      body { background: #fff !important; color: #0f172a !important; }
      .sidebar, .topbar, .no-print, .desktop-only-guard { display: none !important; }
      .dashboard-main { margin-left: 0 !important; width: 100% !important; }
      .page-content { padding: 0 !important; }
      .print-only-header {
        display: block !important;
        border-bottom: 2px solid #0f172a;
        padding-bottom: 12px;
        margin-bottom: 18px;
      }
      .card, .stat-card {
        background: #fff !important;
        border: 1px solid #cbd5e1 !important;
        box-shadow: none !important;
        color: #0f172a !important;
      }
      .stat-value, .card-title, .table td, .table th, strong { color: #0f172a !important; }
      .table th { background: #f1f5f9 !important; }
    }
  </style>
</head>
<body style="background:var(--navy);">

<div class="dashboard-layout">
<?php require_once __DIR__ . '/../components/sidebar.php';
  renderSidebar('staff'); ?>
  <main class="dashboard-main">
    <header class="topbar no-print">
      <div style="display:flex;align-items:center;gap:12px;">
        <button type="button" class="sidebar-collapse-btn" data-sidebar-collapse title="Toggle Compact Sidebar" aria-label="Toggle Compact Sidebar" aria-expanded="true"><i class="fa-solid fa-bars-staggered"></i></button>
        <div class="topbar-title">Staff Reports &amp; Hotel Revenue</div>
      </div>
      <div class="topbar-actions" style="display:flex;align-items:center;gap:8px;flex-wrap:wrap;">
        <a href="<?= h($buildReportUrl(['export' => 'csv'])) ?>" class="btn btn-ghost btn-sm" style="border:1px solid rgba(78,154,241,0.45);color:#93c5fd;" title="Export the currently active tab with Month, Day, Date, Check-In, Check-Out, Days & Totals">
          <i class="fa-solid fa-file-csv"></i> Export Tab CSV
        </a>
        <a href="<?= h($buildReportUrl(['export' => 'monthly_csv'])) ?>" class="btn btn-ghost btn-sm" style="border:1px solid rgba(34,197,94,0.55);background:rgba(34,197,94,0.12);color:#86efac;font-weight:700;" title="Export complete Monthly Revenue Summary + Guest Bookings, Check-In/Check-Out, Days & Revenue CSV">
          <i class="fa-solid fa-calendar-check"></i> Export Monthly Revenue CSV
        </a>
        <button type="button" onclick="window.print()" class="btn btn-gold btn-sm">
          <i class="fa-solid fa-print"></i> Print Report
        </button>
      </div>
    </header>

    <div class="page-content">
      <?= renderFlash() ?>

      <!-- Printable Header -->
      <div class="print-only-header">
        <h2 style="margin:0;font-size:1.35rem;"><?= h($hotelName) ?> — Official Operational &amp; Revenue Report</h2>
        <div style="font-size:0.85rem;margin-top:4px;">
          Report Type: <strong><?= h(strtoupper(str_replace('_', ' ', $tab))) ?></strong> &bull;
          Period: <strong><?= h($periodLabel) ?></strong> &bull;
          Prepared by: <strong><?= h($staffName) ?></strong> &bull;
          Generated: <strong><?= date('M d, Y h:i A') ?></strong>
        </div>
      </div>

      <div class="page-header no-print" style="display:flex;justify-content:space-between;align-items:flex-start;flex-wrap:wrap;gap:14px;">
        <div>
          <h1 class="page-header-title">Operational Reports &amp; Hotel Revenue (Kita ng Hotel)</h1>
          <div class="page-header-sub">Monitor Bookings, Book In (Check-in), Book Check Out, and verified Hotel Earnings in real time.</div>
        </div>
        <span class="badge badge-gold" style="padding:6px 12px;font-size:0.76rem;">
          <i class="fa-solid fa-calendar-range"></i> Showing: <?= h($periodLabel) ?>
        </span>
      </div>

      <!-- Hotel Revenue & Operational KPI Summary Cards -->
      <div style="display:grid;grid-template-columns:repeat(auto-fit, minmax(205px, 1fr));gap:14px;margin-bottom:22px;">
        <div class="stat-card" style="border-color:rgba(201,168,76,0.45);">
          <div class="stat-icon gold"><i class="fa-solid fa-sack-dollar"></i></div>
          <div class="stat-info">
            <div class="stat-value" style="color:var(--gold);"><?= formatCurrency((float)($revKpis['total_revenue'] ?? 0)) ?></div>
            <div class="stat-label">Total Hotel Revenue (Verified)</div>
          </div>
        </div>
        <div class="stat-card">
          <div class="stat-icon green"><i class="fa-solid fa-coins"></i></div>
          <div class="stat-info">
            <div class="stat-value" style="color:#4ade80;"><?= formatCurrency((float)($revKpis['today_revenue'] ?? 0)) ?></div>
            <div class="stat-label">Kita Ngayong Araw (Today)</div>
          </div>
        </div>
        <div class="stat-card">
          <div class="stat-icon blue"><i class="fa-solid fa-chart-line"></i></div>
          <div class="stat-info">
            <div class="stat-value"><?= formatCurrency((float)($revKpis['month_revenue'] ?? 0)) ?></div>
            <div class="stat-label">Kita Ngayong Buwan (<?= date('M Y') ?>)</div>
          </div>
        </div>
        <div class="stat-card">
          <div class="stat-icon" style="background:rgba(168,85,247,0.16);color:#c084fc;"><i class="fa-solid fa-bed"></i></div>
          <div class="stat-info">
            <div class="stat-value" style="color:#e9d5ff;"><?= formatCurrency((float)($bookingKpis['extras_revenue'] ?? 0)) ?></div>
            <div class="stat-label">Extra Pax &amp; Extra Bed Charges</div>
          </div>
        </div>
      </div>

      <!-- 4 Report Selector Cards (Booking, Book In, Book Check Out, Revenue) -->
      <div class="report-nav-tabs no-print">
        <a href="<?= h($buildReportUrl(['tab' => 'booking'])) ?>" class="report-nav-card <?= $tab === 'booking' ? 'active' : '' ?>">
          <div class="report-nav-icon" style="background:rgba(78,154,241,0.18);color:#60a5fa;"><i class="fa-solid fa-calendar-days"></i></div>
          <div>
            <div style="font-weight:700;font-size:0.9rem;">1. Booking Report</div>
            <div style="font-size:0.75rem;color:var(--text-muted);"><?= count($bookingReportRows) ?> reservation record(s)</div>
          </div>
        </a>
        <a href="<?= h($buildReportUrl(['tab' => 'book_in'])) ?>" class="report-nav-card <?= $tab === 'book_in' ? 'active' : '' ?>">
          <div class="report-nav-icon" style="background:rgba(34,197,94,0.18);color:#4ade80;"><i class="fa-solid fa-key"></i></div>
          <div>
            <div style="font-weight:700;font-size:0.9rem;">2. Book In (Check-In)</div>
            <div style="font-size:0.75rem;color:var(--text-muted);"><?= count($bookInReportRows) ?> checked-in record(s)</div>
          </div>
        </a>
        <a href="<?= h($buildReportUrl(['tab' => 'check_out'])) ?>" class="report-nav-card <?= $tab === 'check_out' ? 'active' : '' ?>">
          <div class="report-nav-icon" style="background:rgba(245,158,11,0.18);color:#fbbf24;"><i class="fa-solid fa-door-closed"></i></div>
          <div>
            <div style="font-weight:700;font-size:0.9rem;">3. Book Check Out</div>
            <div style="font-size:0.75rem;color:var(--text-muted);"><?= count($checkOutReportRows) ?> checked-out stay(s)</div>
          </div>
        </a>
        <a href="<?= h($buildReportUrl(['tab' => 'revenue'])) ?>" class="report-nav-card <?= $tab === 'revenue' ? 'active' : '' ?>">
          <div class="report-nav-icon" style="background:rgba(201,168,76,0.2);color:var(--gold);"><i class="fa-solid fa-peso-sign"></i></div>
          <div>
            <div style="font-weight:700;font-size:0.9rem;">4. Revenue (Kita ng Hotel)</div>
            <div style="font-size:0.75rem;color:var(--gold);font-weight:600;"><?= formatCurrency($periodRevenueTotal) ?> in view</div>
          </div>
        </a>
      </div>

      <!-- Date Range, Month Picker & Search Filter Toolbar -->
      <div class="card no-print" style="padding:14px 18px;margin-bottom:20px;">
        <div style="display:flex;justify-content:space-between;align-items:center;flex-wrap:wrap;gap:12px;">
          <div class="staff-filter-pills">
            <a href="<?= h($buildReportUrl(['period' => 'all'])) ?>" class="staff-filter-pill <?= $period === 'all' ? 'active' : '' ?>">All Time</a>
            <a href="<?= h($buildReportUrl(['period' => 'today'])) ?>" class="staff-filter-pill <?= $period === 'today' ? 'active' : '' ?>">Today</a>
            <a href="<?= h($buildReportUrl(['period' => 'week'])) ?>" class="staff-filter-pill <?= $period === 'week' ? 'active' : '' ?>">Last 7 Days</a>
            <a href="<?= h($buildReportUrl(['period' => 'month'])) ?>" class="staff-filter-pill <?= $period === 'month' ? 'active' : '' ?>">This Month</a>
          </div>

          <form action="reports.php" method="GET" style="display:flex;align-items:center;gap:6px;flex-wrap:wrap;" title="Select a specific Month for Monthly Operational & Revenue Report">
            <input type="hidden" name="tab" value="<?= h($tab) ?>">
            <input type="hidden" name="period" value="picked_month">
            <label style="font-size:0.78rem;color:var(--gold);font-weight:700;"><i class="fa-regular fa-calendar"></i> Month:</label>
            <input type="month" name="month" value="<?= h($selectedMonth !== '' ? $selectedMonth : date('Y-m')) ?>" onchange="this.form.submit()" class="form-control" style="width:155px;padding:6px 10px;font-size:0.8rem;<?= $period === 'picked_month' ? 'border-color:var(--gold);' : '' ?>">
            <button type="submit" class="btn btn-gold btn-sm" style="padding:6px 10px;"><i class="fa-solid fa-calendar-days"></i> View Month</button>
          </form>

          <form action="reports.php" method="GET" style="display:flex;align-items:center;gap:8px;flex-wrap:wrap;">
            <input type="hidden" name="tab" value="<?= h($tab) ?>">
            <input type="hidden" name="period" value="custom">
            <input type="date" name="from" value="<?= h($fromDate) ?>" class="form-control" style="width:142px;padding:6px 10px;font-size:0.8rem;" title="From Date">
            <span style="color:var(--text-muted);font-size:0.8rem;">to</span>
            <input type="date" name="to" value="<?= h($toDate) ?>" class="form-control" style="width:142px;padding:6px 10px;font-size:0.8rem;" title="To Date">
            <button type="submit" class="btn btn-primary btn-sm"><i class="fa-solid fa-filter"></i> Filter Dates</button>
          </form>

          <div style="min-width:210px;">
            <input type="text" data-table-search data-table-target="#activeReportTable" class="form-control" placeholder="Search customer, booking #, room..." style="padding:7px 12px;font-size:0.82rem;background:rgba(255,255,255,0.05);">
          </div>
        </div>
      </div>

      <?php if ($tab === 'booking'): ?>
        <!-- ==================== TAB 1: BOOKING REPORT ==================== -->
        <div class="card">
          <div class="card-header">
            <h2 class="card-title" style="margin:0;"><i class="fa-solid fa-calendar-days" style="color:#60a5fa;margin-right:8px;"></i> Booking Report (<?= count($bookingReportRows) ?>)</h2>
            <span style="font-size:0.78rem;color:var(--text-muted);">Period: <?= h($periodLabel) ?></span>
          </div>
          <div class="card-body" style="padding:0;">
            <div class="table-wrap">
              <table class="table" id="activeReportTable">
                <thead>
                  <tr>
                    <th>Booking ID</th>
                    <th>Date Booked</th>
                    <th>Customer &amp; Contact</th>
                    <th>Room</th>
                    <th>Stay Dates</th>
                    <th>Guests &amp; Extras</th>
                    <th class="col-amount">Total Amount</th>
                    <th>Status</th>
                  </tr>
                </thead>
                <tbody>
                  <?php if (empty($bookingReportRows)): ?>
                    <tr data-empty-row><td colspan="8" class="text-center" style="padding:30px;color:var(--text-muted);">No booking records found for the selected period.</td></tr>
                  <?php else: ?>
                    <?php foreach ($bookingReportRows as $r):
                      $bkDateInfo = formatReportDateParts((string)$r['created_at']);
                      $bkStayInfo = formatStayDurationDays((int)$r['nights'], (string)$r['check_in'], (string)$r['check_out']);
                    ?>
                      <tr>
                        <td class="col-nowrap"><strong>#<?= h($r['booking_code']) ?></strong></td>
                        <td class="col-nowrap">
                          <div><?= formatDate($r['created_at'], 'M d, Y h:i A') ?></div>
                          <div style="font-size:0.7rem;color:var(--text-muted);"><?= h($bkDateInfo['month_label']) ?> &middot; <?= h($bkDateInfo['day_name']) ?></div>
                        </td>
                        <td>
                          <strong><?= h(formatFullName($r)) ?></strong>
                          <div style="font-size:0.74rem;color:var(--text-muted);"><?= h($r['phone'] ?: $r['email']) ?></div>
                        </td>
                        <td class="col-nowrap">Room #<?= h($r['room_number']) ?><br><small style="color:var(--text-muted);"><?= h($r['room_name']) ?></small></td>
                        <td class="col-nowrap">
                          <div><?= formatDate($r['check_in']) ?> &rarr; <?= formatDate($r['check_out']) ?></div>
                          <div style="font-size:0.72rem;color:var(--gold);font-weight:600;"><?= h($bkStayInfo['label']) ?></div>
                        </td>
                        <td class="col-nowrap">
                          <?= (int)$r['num_guests'] ?> Pax
                          <?php if ((int)($r['extra_persons'] ?? 0) > 0): ?>
                            <span class="badge badge-gold" style="font-size:0.65rem;">+<?= (int)$r['extra_persons'] ?> Pax</span>
                          <?php endif; ?>
                          <?php if ((int)($r['extra_beds'] ?? 0) > 0): ?>
                            <span class="badge badge-info" style="font-size:0.65rem;">+<?= (int)$r['extra_beds'] ?> Bed</span>
                          <?php endif; ?>
                        </td>
                        <td class="col-amount"><?= formatCurrency((float)$r['total_amount']) ?></td>
                        <td class="col-nowrap"><?= statusBadge($r['status']) ?></td>
                      </tr>
                    <?php endforeach; ?>
                  <?php endif; ?>
                </tbody>
              </table>
            </div>
          </div>
        </div>

      <?php elseif ($tab === 'book_in'): ?>
        <!-- ==================== TAB 2: BOOK IN (CHECK-IN) REPORT ==================== -->
        <div class="card">
          <div class="card-header">
            <h2 class="card-title" style="margin:0;"><i class="fa-solid fa-key" style="color:#4ade80;margin-right:8px;"></i> Book In — Guest Check-In Report (<?= count($bookInReportRows) ?>)</h2>
            <span style="font-size:0.78rem;color:var(--text-muted);">Period: <?= h($periodLabel) ?></span>
          </div>
          <div class="card-body" style="padding:0;">
            <div class="table-wrap">
              <table class="table" id="activeReportTable">
                <thead>
                  <tr>
                    <th>Booking ID</th>
                    <th>Check-In Date &amp; Time</th>
                    <th>Customer &amp; Contact</th>
                    <th>Room</th>
                    <th>Scheduled Stay</th>
                    <th>Pax &amp; Extras</th>
                    <th class="col-amount">Total / Paid</th>
                    <th>Stay Status</th>
                  </tr>
                </thead>
                <tbody>
                  <?php if (empty($bookInReportRows)): ?>
                    <tr data-empty-row><td colspan="8" class="text-center" style="padding:30px;color:var(--text-muted);">No check-in records found for the selected period.</td></tr>
                  <?php else: ?>
                    <?php foreach ($bookInReportRows as $r):
                      $inAnchorParts = formatReportDateParts(!empty($r['checked_in_at']) ? (string)$r['checked_in_at'] : (string)$r['check_in']);
                      $inStayInfo    = formatStayDurationDays((int)$r['nights'], (string)$r['check_in'], (string)$r['check_out']);
                    ?>
                      <tr>
                        <td class="col-nowrap">
                          <strong>#<?= h($r['booking_code']) ?></strong>
                          <div style="font-size:0.7rem;color:var(--text-muted);">Booked: <?= formatDate($r['created_at']) ?></div>
                        </td>
                        <td class="col-nowrap" style="color:#86efac;font-weight:600;">
                          <?= !empty($r['checked_in_at']) ? formatDate($r['checked_in_at'], 'M d, Y h:i A') : formatDate($r['check_in'], 'M d, Y') ?>
                          <div style="font-size:0.7rem;color:var(--text-muted);font-weight:400;"><?= h($inAnchorParts['month_label']) ?> &middot; <?= h($inAnchorParts['day_name']) ?></div>
                        </td>
                        <td>
                          <strong><?= h(formatFullName($r)) ?></strong>
                          <div style="font-size:0.74rem;color:var(--text-muted);"><i class="fa-solid fa-phone"></i> <?= h($r['phone'] ?: 'N/A') ?></div>
                        </td>
                        <td class="col-nowrap">Room #<?= h($r['room_number']) ?><br><small style="color:var(--text-muted);"><?= h($r['room_name']) ?></small></td>
                        <td class="col-nowrap">
                          <div><?= formatDate($r['check_in']) ?> &rarr; <?= formatDate($r['check_out']) ?></div>
                          <div style="font-size:0.72rem;color:var(--gold);font-weight:600;"><?= h($inStayInfo['label']) ?></div>
                        </td>
                        <td class="col-nowrap">
                          <?= (int)$r['num_guests'] ?> Pax
                          <?php if ((int)($r['extra_persons'] ?? 0) > 0): ?>
                            <span class="badge badge-gold" style="font-size:0.65rem;">+<?= (int)$r['extra_persons'] ?> Pax</span>
                          <?php endif; ?>
                          <?php if ((int)($r['extra_beds'] ?? 0) > 0): ?>
                            <span class="badge badge-info" style="font-size:0.65rem;">+<?= (int)$r['extra_beds'] ?> Bed</span>
                          <?php endif; ?>
                        </td>
                        <td class="col-amount">
                          <div><?= formatCurrency((float)$r['total_amount']) ?></div>
                          <div style="font-size:0.7rem;color:#4ade80;font-weight:500;">Paid: <?= formatCurrency((float)$r['verified_paid']) ?></div>
                        </td>
                        <td class="col-nowrap"><?= statusBadge($r['status']) ?></td>
                      </tr>
                    <?php endforeach; ?>
                  <?php endif; ?>
                </tbody>
              </table>
            </div>
          </div>
        </div>

      <?php elseif ($tab === 'check_out'): ?>
        <!-- ==================== TAB 3: BOOK CHECK OUT REPORT ==================== -->
        <div class="card">
          <div class="card-header">
            <h2 class="card-title" style="margin:0;"><i class="fa-solid fa-door-closed" style="color:#fbbf24;margin-right:8px;"></i> Book Check Out — Departures Report (<?= count($checkOutReportRows) ?>)</h2>
            <span style="font-size:0.78rem;color:var(--text-muted);">Period: <?= h($periodLabel) ?></span>
          </div>
          <div class="card-body" style="padding:0;">
            <div class="table-wrap">
              <table class="table" id="activeReportTable">
                <thead>
                  <tr>
                    <th>Booking ID</th>
                    <th>Customer &amp; Contact</th>
                    <th>Room</th>
                    <th>Checked-In At</th>
                    <th>Checked-Out At</th>
                    <th>Nights &amp; Extras</th>
                    <th class="col-amount">Total Billed</th>
                    <th class="col-amount">Verified Paid</th>
                  </tr>
                </thead>
                <tbody>
                  <?php if (empty($checkOutReportRows)): ?>
                    <tr data-empty-row><td colspan="8" class="text-center" style="padding:30px;color:var(--text-muted);">No check-out records found for the selected period.</td></tr>
                  <?php else: ?>
                    <?php foreach ($checkOutReportRows as $r):
                      $outDateInfo = formatReportDateParts(!empty($r['checked_out_at']) ? (string)$r['checked_out_at'] : (string)$r['check_out']);
                      $outStayInfo = formatStayDurationDays((int)$r['nights'], (string)$r['check_in'], (string)$r['check_out']);
                    ?>
                      <tr>
                        <td class="col-nowrap">
                          <strong>#<?= h($r['booking_code']) ?></strong>
                          <div style="font-size:0.7rem;color:var(--text-muted);">Booked: <?= formatDate($r['created_at']) ?></div>
                        </td>
                        <td>
                          <strong><?= h(formatFullName($r)) ?></strong>
                          <div style="font-size:0.74rem;color:var(--text-muted);"><i class="fa-solid fa-phone"></i> <?= h($r['phone'] ?: 'N/A') ?></div>
                        </td>
                        <td class="col-nowrap">Room #<?= h($r['room_number']) ?><br><small style="color:var(--text-muted);"><?= h($r['room_name']) ?></small></td>
                        <td class="col-nowrap"><?= !empty($r['checked_in_at']) ? formatDate($r['checked_in_at'], 'M d, Y h:i A') : formatDate($r['check_in'], 'M d, Y') ?></td>
                        <td class="col-nowrap" style="color:#fde047;font-weight:600;">
                          <div><?= !empty($r['checked_out_at']) ? formatDate($r['checked_out_at'], 'M d, Y h:i A') : formatDate($r['check_out'], 'M d, Y') ?></div>
                          <div style="font-size:0.7rem;color:var(--text-muted);font-weight:400;"><?= h($outDateInfo['month_label']) ?> &middot; <?= h($outDateInfo['day_name']) ?></div>
                        </td>
                        <td class="col-nowrap">
                          <div style="font-weight:600;color:var(--gold);font-size:0.78rem;"><?= h($outStayInfo['label']) ?></div>
                          <div style="font-size:0.74rem;"><?= (int)$r['num_guests'] ?> Pax</div>
                          <?php if ((int)($r['extra_persons'] ?? 0) > 0 || (int)($r['extra_beds'] ?? 0) > 0): ?>
                            <div style="font-size:0.7rem;color:#facc15;">+<?= (int)($r['extra_persons'] ?? 0) ?> Pax / +<?= (int)($r['extra_beds'] ?? 0) ?> Bed</div>
                          <?php endif; ?>
                        </td>
                        <td class="col-amount"><?= formatCurrency((float)$r['total_amount']) ?></td>
                        <td class="col-amount" style="color:#4ade80;"><?= formatCurrency((float)$r['verified_paid']) ?></td>
                      </tr>
                    <?php endforeach; ?>
                  <?php endif; ?>
                </tbody>
              </table>
            </div>
          </div>
        </div>

      <?php else: ?>
        <!-- ==================== TAB 4: HOTEL REVENUE REPORT (KITA NG HOTEL) ==================== -->
        <div style="display:grid;grid-template-columns:repeat(auto-fit, minmax(190px, 1fr));gap:12px;margin-bottom:20px;">
          <div class="card" style="padding:14px 16px;">
            <div style="font-size:0.74rem;color:var(--text-muted);text-transform:uppercase;">PayMaya (Maya) in Period</div>
            <div style="font-size:1.2rem;font-weight:800;color:#00e074;margin-top:4px;"><?= formatCurrency($periodMayaTotal) ?></div>
          </div>
          <div class="card" style="padding:14px 16px;">
            <div style="font-size:0.74rem;color:var(--text-muted);text-transform:uppercase;">GCash in Period</div>
            <div style="font-size:1.2rem;font-weight:800;color:#60a5fa;margin-top:4px;"><?= formatCurrency($periodGcashTotal) ?></div>
          </div>
          <div class="card" style="padding:14px 16px;">
            <div style="font-size:0.74rem;color:var(--text-muted);text-transform:uppercase;">Frontdesk Cash in Period</div>
            <div style="font-size:1.2rem;font-weight:800;color:#facc15;margin-top:4px;"><?= formatCurrency($periodCashTotal) ?></div>
          </div>
          <div class="card" style="padding:14px 16px;border-color:rgba(201,168,76,0.45);">
            <div style="font-size:0.74rem;color:var(--gold);text-transform:uppercase;font-weight:700;">Selected Period Revenue</div>
            <div style="font-size:1.25rem;font-weight:800;color:#fff;margin-top:4px;"><?= formatCurrency($periodRevenueTotal) ?></div>
          </div>
        </div>

        <!-- Monthly Revenue Summary Breakdown (Buwanang Kita ng Hotel) -->
        <div class="card" style="margin-bottom:22px;border-color:rgba(34,197,94,0.35);">
          <div class="card-header" style="display:flex;justify-content:space-between;align-items:center;flex-wrap:wrap;gap:10px;">
            <h2 class="card-title" style="margin:0;"><i class="fa-solid fa-calendar-check" style="color:#4ade80;margin-right:8px;"></i> Monthly Revenue Summary (Buwanang Kita ng Hotel)</h2>
            <span style="font-size:0.78rem;color:var(--text-muted);">Period: <?= h($periodLabel) ?></span>
          </div>
          <div class="card-body" style="padding:0;">
            <div class="table-wrap">
              <table class="table">
                <thead>
                  <tr>
                    <th>Month</th>
                    <th>Bookings</th>
                    <th>Stay Duration (Nights / Days)</th>
                    <th class="col-amount">PayMaya</th>
                    <th class="col-amount">GCash</th>
                    <th class="col-amount">Cash</th>
                    <th class="col-amount">Extra Fees</th>
                    <th class="col-amount">Monthly Revenue (Kita)</th>
                    <th class="no-print">Export Month</th>
                  </tr>
                </thead>
                <tbody>
                  <?php if (empty($monthlyRevenueRows)): ?>
                    <tr><td colspan="9" class="text-center" style="padding:24px;color:var(--text-muted);">No verified monthly revenue records found for this period.</td></tr>
                  <?php else: ?>
                    <?php foreach ($monthlyRevenueRows as $mRev): ?>
                      <tr>
                        <td class="col-nowrap"><strong><?= h($mRev['month_label']) ?></strong></td>
                        <td class="col-nowrap"><?= (int)$mRev['booking_count'] ?> booking(s) <small style="color:var(--text-muted);">(<?= (int)$mRev['tx_count'] ?> tx)</small></td>
                        <td class="col-nowrap"><?= (int)$mRev['total_nights'] ?> Night(s) / <?= (int)$mRev['total_days'] ?> Days</td>
                        <td class="col-amount"><?= formatCurrency((float)$mRev['maya_revenue']) ?></td>
                        <td class="col-amount"><?= formatCurrency((float)$mRev['gcash_revenue']) ?></td>
                        <td class="col-amount"><?= formatCurrency((float)$mRev['cash_revenue']) ?></td>
                        <td class="col-amount" style="color:#e9d5ff;"><?= formatCurrency((float)$mRev['extras_revenue']) ?></td>
                        <td class="col-amount" style="color:#4ade80;font-weight:800;"><?= formatCurrency((float)$mRev['total_revenue']) ?></td>
                        <td class="col-nowrap no-print">
                          <a href="<?= h($buildReportUrl(['period' => 'picked_month', 'month' => $mRev['month_key'], 'export' => 'monthly_csv'])) ?>" class="btn btn-ghost btn-sm" style="padding:4px 9px;font-size:0.74rem;border:1px solid rgba(34,197,94,0.4);color:#86efac;" title="Download CSV Report for <?= h($mRev['month_label']) ?>">
                            <i class="fa-solid fa-download"></i> CSV
                          </a>
                        </td>
                      </tr>
                    <?php endforeach; ?>
                  <?php endif; ?>
                </tbody>
              </table>
            </div>
          </div>
        </div>

        <!-- Per-Room Revenue Summary -->
        <div class="card" style="margin-bottom:22px;">
          <div class="card-header">
            <h2 class="card-title" style="margin:0;"><i class="fa-solid fa-door-open" style="color:var(--gold);margin-right:8px;"></i> Revenue Breakdown per Room</h2>
            <span style="font-size:0.78rem;color:var(--text-muted);"><?= h($periodLabel) ?></span>
          </div>
          <div class="card-body" style="padding:0;">
            <div class="table-wrap">
              <table class="table">
                <thead>
                  <tr>
                    <th>Room #</th>
                    <th>Room Name</th>
                    <th>Bookings Count</th>
                    <th>Verified Payments</th>
                    <th class="col-amount">Revenue Earned (Kita)</th>
                  </tr>
                </thead>
                <tbody>
                  <?php foreach ($roomRevenueSummary as $rmRev): ?>
                    <tr>
                      <td class="col-nowrap"><strong>#<?= h($rmRev['room_number']) ?></strong></td>
                      <td><?= h($rmRev['room_name']) ?></td>
                      <td class="col-nowrap"><?= (int)$rmRev['booking_count'] ?></td>
                      <td class="col-nowrap"><?= (int)$rmRev['tx_count'] ?></td>
                      <td class="col-amount" style="color:#4ade80;"><?= formatCurrency((float)$rmRev['room_revenue']) ?></td>
                    </tr>
                  <?php endforeach; ?>
                </tbody>
              </table>
            </div>
          </div>
        </div>

        <!-- Verified Revenue Ledger -->
        <div class="card">
          <div class="card-header">
            <h2 class="card-title" style="margin:0;"><i class="fa-solid fa-sack-dollar" style="color:#4ade80;margin-right:8px;"></i> Verified Revenue Transactions Ledger (<?= count($allPeriodRevenueRows) ?>)</h2>
            <span style="font-size:0.82rem;color:var(--gold);font-weight:700;">Total: <?= formatCurrency($periodRevenueTotal) ?></span>
          </div>
          <div class="card-body" style="padding:0;">
            <div class="table-wrap">
              <table class="table" id="activeReportTable">
                <thead>
                  <tr>
                    <th>Month / Day / Verified</th>
                    <th>Booking ID</th>
                    <th>Guest (Nag-book)</th>
                    <th>Room &amp; Check-In / Check-Out</th>
                    <th>Channel &amp; Ref #</th>
                    <th>Base vs. Extras</th>
                    <th>Verified By</th>
                    <th class="col-amount">Amount Collected</th>
                  </tr>
                </thead>
                <tbody>
                  <?php if (empty($revenueLedgerRows)): ?>
                    <tr data-empty-row><td colspan="8" class="text-center" style="padding:30px;color:var(--text-muted);">No verified revenue transactions recorded in this period.</td></tr>
                  <?php else: ?>
                    <?php foreach ($revenueLedgerRows as $rl):
                      $extrasFee   = (float)($rl['extra_person_fee'] ?? 0) + (float)($rl['extra_bed_fee'] ?? 0);
                      $vName       = trim(($rl['verifier_fn'] ?? '') . ' ' . ($rl['verifier_ln'] ?? '')) ?: 'Staff/Admin';
                      $revDateInfo = formatReportDateParts(!empty($rl['verified_at']) ? (string)$rl['verified_at'] : (string)$rl['created_at']);
                      $revStayInfo = formatStayDurationDays((int)($rl['nights'] ?? 1), (string)($rl['check_in'] ?? ''), (string)($rl['check_out'] ?? ''));
                    ?>
                      <tr>
                        <td class="col-nowrap">
                          <div style="font-weight:600;"><?= formatDate($rl['verified_at'] ?: $rl['created_at'], 'M d, Y h:i A') ?></div>
                          <div style="font-size:0.72rem;color:var(--text-muted);"><?= h($revDateInfo['month_label']) ?> &middot; <?= h($revDateInfo['day_name']) ?></div>
                        </td>
                        <td class="col-nowrap">
                          <strong>#<?= h($rl['booking_code']) ?></strong>
                          <?php if (!empty($rl['booked_at'])): ?>
                            <div style="font-size:0.7rem;color:var(--text-muted);">Booked: <?= formatDate($rl['booked_at']) ?></div>
                          <?php endif; ?>
                        </td>
                        <td>
                          <strong><?= h(formatFullName($rl)) ?></strong>
                          <div style="font-size:0.72rem;color:var(--text-muted);"><?= h(!empty($rl['phone']) ? $rl['phone'] : 'N/A') ?></div>
                        </td>
                        <td class="col-nowrap">
                          <div><strong>Room #<?= h($rl['room_number']) ?></strong> <small style="color:var(--text-muted);"><?= h($rl['room_name']) ?></small></div>
                          <div style="font-size:0.74rem;color:#93c5fd;"><?= formatDate($rl['check_in']) ?> &rarr; <?= formatDate($rl['check_out']) ?></div>
                          <div style="font-size:0.7rem;color:var(--gold);font-weight:600;"><?= h($revStayInfo['label']) ?></div>
                        </td>
                        <td class="col-nowrap">
                          <span style="text-transform:uppercase;font-weight:700;color:#60a5fa;"><?= h($rl['method']) ?></span>
                          <div style="font-size:0.72rem;color:var(--text-muted);"><code><?= h($rl['reference_number'] ?: 'N/A') ?></code></div>
                        </td>
                        <td class="col-nowrap" style="font-size:0.76rem;">
                          Room: <?= formatCurrency((float)$rl['room_subtotal']) ?>
                          <?php if ($extrasFee > 0): ?>
                            <div style="color:#facc15;">+ Extras: <?= formatCurrency($extrasFee) ?></div>
                          <?php endif; ?>
                        </td>
                        <td class="col-nowrap" style="font-size:0.78rem;color:#cbd5e1;"><?= h($vName) ?></td>
                        <td class="col-amount" style="color:#4ade80;"><?= formatCurrency((float)$rl['amount']) ?></td>
                      </tr>
                    <?php endforeach; ?>
                  <?php endif; ?>
                </tbody>
              </table>
            </div>
          </div>
        </div>
      <?php endif; ?>

    </div>
  </main>
</div>

<script defer src="<?= h(assetUrl('js/core.js')) ?>"></script>
<script defer src="<?= h(assetUrl('js/staff.js')) ?>"></script>
</body>
</html>
