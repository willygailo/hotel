<?php
require_once __DIR__ . '/../../backend/core/config.php';
require_once __DIR__ . '/../../backend/core/db.php';
require_once __DIR__ . '/../../backend/core/session.php';
require_once __DIR__ . '/../../backend/core/functions.php';

requireRole('staff');
releaseReadOnlySession();

throttleStaleBookingSweep(24, 15);
ensureBookingPricingAndExtrasSchema();

$extraPersonRate = getExtraPersonRate();
$extraBedRate    = getExtraBedRate();

$staffId = currentUserId();
$tab = $_GET['tab'] ?? 'all';
if (!in_array($tab, ['all', 'arrivals', 'inhouse'], true)) {
    $tab = 'all';
}
$page = max(1, (int)($_GET['page'] ?? 1));
$perPage = 25;

// Build clean query string helper for preserving tab & page on redirects
$buildQs = function () use ($tab, $page): string {
    $p = [];
    if ($tab !== 'all') $p['tab'] = $tab;
    if ($page > 1) $p['page'] = $page;
    return !empty($p) ? ('?' . http_build_query($p)) : '';
};

// Handle Frontdesk Extra Person / Child & Extra Bed Charges + Immediate Payment Settlement
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action_add_extras'])) {
    $token = $_POST[CSRF_TOKEN_NAME] ?? '';
    if (!verifyCsrfToken($token)) {
        setFlash('error', 'Invalid security token.');
    } else {
        $bookingId  = (int)($_POST['booking_id'] ?? 0);
        $epCount    = max(0, min(6, (int)($_POST['extra_persons'] ?? 0)));
        $ebCount    = max(0, min(4, (int)($_POST['extra_beds'] ?? 0)));
        $collectNow = !empty($_POST['collect_payment_now']);
        $payMethod  = strtolower(trim((string)($_POST['collect_method'] ?? 'cash')));
        if (!in_array($payMethod, ['cash', 'maya', 'gcash'], true)) {
            $payMethod = 'cash';
        }
        $payRef = trim((string)($_POST['collect_ref'] ?? ''));

        $bk = dbRow("SELECT * FROM bookings WHERE id = ? LIMIT 1", [$bookingId]);
        if (!$bk || !in_array($bk['status'], ['confirmed', 'checked_in'], true)) {
            setFlash('error', 'Active booking not found for extra charge update.');
        } else {
            $nights     = max(1, (int)($bk['nights'] ?? 1));
            $baseSub    = round((float)$bk['subtotal'], 2);
            $discount   = round((float)($bk['discount'] ?? 0), 2);
            $newEpFee   = round($epCount * $extraPersonRate * $nights, 2);
            $newEbFee   = round($ebCount * $extraBedRate * $nights, 2);
            $newTotal   = max(0.0, round($baseSub + $newEpFee + $newEbFee - $discount, 2));

            $paidRow    = dbRow("SELECT COALESCE(SUM(amount), 0) AS paid FROM payments WHERE booking_id = ? AND status = 'verified'", [$bookingId]);
            $alreadyPaid = round((float)($paidRow['paid'] ?? 0), 2);
            $balanceDue  = max(0.0, round($newTotal - $alreadyPaid, 2));

            $pdo = getDB();
            $pdo->beginTransaction();
            try {
                dbExec(
                    "UPDATE bookings
                     SET extra_persons = ?, extra_beds = ?, extra_person_fee = ?, extra_bed_fee = ?, total_amount = ?
                     WHERE id = ?",
                    [$epCount, $ebCount, $newEpFee, $newEbFee, $newTotal, $bookingId]
                );

                $collectedMsg = '';
                if ($collectNow && $balanceDue > 0.009) {
                    $refVal = $payRef !== '' ? $payRef : ('DESK-' . strtoupper(substr(bin2hex(random_bytes(3)), 0, 6)));
                    $noteText = "Frontdesk additional charge settled ({$epCount} extra pax, {$ebCount} extra bed)";
                    dbInsert(
                        "INSERT INTO payments (booking_id, user_id, amount, method, reference_number, status, verified_by, verified_at, notes)
                         VALUES (?, ?, ?, ?, ?, 'verified', ?, NOW(), ?)",
                        [$bookingId, (int)$bk['user_id'], $balanceDue, $payMethod, $refVal, $staffId, $noteText]
                    );
                    $collectedMsg = ' Additional payment of ' . formatCurrency($balanceDue) . ' (' . strtoupper($payMethod) . ') recorded & verified.';
                }
                $pdo->commit();

                auditLog(
                    'Staff Updated Extra Pax/Bed',
                    'Staff Module',
                    "Booking #{$bk['booking_code']} updated to {$epCount} extra pax, {$ebCount} extra bed (New Total: " . formatCurrency($newTotal) . ") by Staff #{$staffId}." . $collectedMsg
                );
                createNotification(
                    (int)$bk['user_id'],
                    'Additional Guest / Bed Charge Updated',
                    "Booking #{$bk['booking_code']} was updated with {$epCount} additional person(s) and {$ebCount} extra bed(s). Updated total: " . formatCurrency($newTotal) . ".",
                    'payment',
                    'booking-detail.php?id=' . $bookingId
                );
                setFlash('success', "Updated Booking #{$bk['booking_code']} extras ({$epCount} extra pax, {$ebCount} extra bed). Total: " . formatCurrency($newTotal) . "." . $collectedMsg);
            } catch (Throwable $e) {
                if ($pdo->inTransaction()) $pdo->rollBack();
                setFlash('error', 'Could not save additional guest/bed charges. Please try again.');
            }
        }
    }
    header("Location: check-in.php" . $buildQs());
    exit;
}

// Handle Check-in / Check-out actions
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action_guest'])) {
    $token = $_POST[CSRF_TOKEN_NAME] ?? '';
    if (!verifyCsrfToken($token)) {
        setFlash('error', 'Invalid security token.');
    } else {
        $bookingId = (int)($_POST['booking_id'] ?? 0);
        $act = $_POST['action_type'] ?? ''; // 'check_in' or 'check_out'
        $overrideUnpaid = !empty($_POST['confirm_unpaid_checkin']);

        $bk = dbRow("
            SELECT b.*, u.verification_status, u.profile_verified,
                   r.status AS room_status, r.room_number, r.name AS room_name, r.is_dorm,
                   rt.name AS type_name
            FROM bookings b
            JOIN users u ON b.user_id = u.id
            JOIN rooms r ON b.room_id = r.id
            LEFT JOIN room_types rt ON r.room_type_id = rt.id
            WHERE b.id = ?
        ", [$bookingId]);

        if (!$bk) {
            setFlash('error', 'Booking record not found.');
        } elseif ($act === 'check_in') {
            if ($bk['status'] !== 'confirmed') {
                setFlash('warning', "Booking #{$bk['booking_code']} cannot be checked in from status '" . strtoupper($bk['status']) . "'.");
            } elseif (($bk['room_status'] ?? '') === 'maintenance') {
                setFlash('error', "Cannot check in Booking #{$bk['booking_code']}: Room #{$bk['room_number']} is currently under Maintenance. Update Room Status first.");
            } else {
                // Guard non-dorm rooms against still-in-house previous guest
                $isDormRoom = (!empty($bk['is_dorm']) || strcasecmp((string)($bk['type_name'] ?? ''), 'Dormitory') === 0);
                $inHouseGuest = !$isDormRoom
                    ? dbRow("SELECT booking_code FROM bookings WHERE room_id = ? AND status = 'checked_in' AND id != ? LIMIT 1", [(int)$bk['room_id'], $bookingId])
                    : null;

                $conflict = findConflictingBooking((int)$bk['room_id'], $bk['check_in'], $bk['check_out'], $bookingId);
                if ($inHouseGuest) {
                    setFlash('error', "Cannot check in Booking #{$bk['booking_code']}: Room #{$bk['room_number']} still has Booking #{$inHouseGuest['booking_code']} checked in. Check out the previous guest first.");
                } elseif ($conflict && ($conflict['status'] ?? '') !== 'checked_out') {
                    setFlash('error', "Cannot check in Booking #{$bk['booking_code']}: overlaps with Booking #{$conflict['booking_code']} (" . formatDate($conflict['check_in'], 'M d') . " - " . formatDate($conflict['check_out'], 'M d') . ").");
                } else {
                    $verifiedPay = dbRow("SELECT id FROM payments WHERE booking_id = ? AND status = 'verified' LIMIT 1", [$bookingId]);
                    if (!$verifiedPay && !$overrideUnpaid) {
                        setFlash('warning', "Payment for Booking #{$bk['booking_code']} is not yet verified. Verify payment first or check the Desk Override box to proceed.");
                    } else {
                        $kycState = $bk['verification_status'] ?? ($bk['profile_verified'] ? 'verified' : 'unverified');
                        $updated = dbExec(
                            "UPDATE bookings SET status = 'checked_in', checked_in_at = NOW(), accepted_by = COALESCE(accepted_by, ?), accepted_at = COALESCE(accepted_at, NOW()) WHERE id = ? AND status = 'confirmed'",
                            [$staffId, $bookingId]
                        );
                        if ($updated > 0) {
                            dbExec("UPDATE rooms SET status = 'occupied' WHERE id = ?", [(int)$bk['room_id']]);
                            $note = $verifiedPay ? 'Verified payment' : 'Frontdesk unpaid override';
                            $wasDirty = ($bk['room_status'] === 'dirty');
                            auditLog('Customer Checked In', 'Staff Module', "Booking #{$bk['booking_code']} checked in by Staff #$staffId ({$note}; KYC: {$kycState}" . ($wasDirty ? '; room was dirty' : '') . ")");
                            createNotification(
                                (int)$bk['user_id'],
                                'Checked In — Welcome!',
                                "You are now checked in to Room #{$bk['room_number']} for Booking #{$bk['booking_code']}. Enjoy your stay at Marvelous Hotel!",
                                'booking',
                                'my-bookings.php'
                            );
                            if ($wasDirty) {
                                setFlash('warning', "Customer for Booking #{$bk['booking_code']} checked in. Note: Room #{$bk['room_number']} was flagged Dirty — please alert Housekeeping.");
                            } else {
                                setFlash('success', "Customer for Booking #{$bk['booking_code']} checked in successfully.");
                            }
                        } else {
                            setFlash('info', "Booking #{$bk['booking_code']} was already updated. Auto-synchronized.");
                        }
                    }
                }
            }
        } elseif ($act === 'check_out') {
            if ($bk['status'] !== 'checked_in') {
                setFlash('warning', "Booking #{$bk['booking_code']} is not currently checked in.");
            } else {
                $updated = dbExec(
                    "UPDATE bookings SET status = 'checked_out', checked_out_at = NOW() WHERE id = ? AND status = 'checked_in'",
                    [$bookingId]
                );
                if ($updated > 0) {
                    $becameIdle = releaseRoomOccupancyIfIdle((int)$bk['room_id'], $bookingId, 'dirty');
                    createNotification(
                        (int)$bk['user_id'],
                        'Checked Out — Thank You!',
                        "You have checked out from Booking #{$bk['booking_code']}. We hope you enjoyed your stay!",
                        'booking',
                        'reviews.php'
                    );
                    if ($becameIdle) {
                        auditLog('Customer Checked Out', 'Staff Module', "Booking #{$bk['booking_code']} marked checked out by Staff #$staffId. Room #{$bk['room_number']} set to Dirty (Needs Cleaning).");
                        setFlash('info', "Customer checked out cleanly. Room #{$bk['room_number']} set to Housekeeping (Needs Cleaning).");
                    } else {
                        auditLog('Customer Checked Out', 'Staff Module', "Booking #{$bk['booking_code']} marked checked out by Staff #$staffId. Room #{$bk['room_number']} stays Occupied (remaining dorm guest).");
                        setFlash('info', "Customer checked out. Room #{$bk['room_number']} remains Occupied by another checked-in guest.");
                    }
                } else {
                    setFlash('info', "Booking #{$bk['booking_code']} was already checked out.");
                }
            }
        } elseif ($act === 'cancel_booking') {
            if ($bk['status'] !== 'confirmed') {
                setFlash('warning', "Only confirmed (not yet checked-in) bookings can be cancelled from the Arrivals desk.");
            } else {
                $cancelReason = trim((string)($_POST['cancel_reason'] ?? ''));
                $staffRow = dbRow("SELECT first_name, last_name FROM users WHERE id = ? LIMIT 1", [$staffId]);
                $staffFullName = $staffRow ? trim(($staffRow['first_name'] ?? '') . ' ' . ($staffRow['last_name'] ?? '')) : '';
                $staffLbl = $staffFullName !== '' ? "Frontdesk Staff ({$staffFullName})" : "Frontdesk Staff (#{$staffId})";
                if ($cancelReason === '') {
                    $cancelReason = "Cancelled by {$staffLbl}";
                }
                $updated = dbExec(
                    "UPDATE bookings SET status = 'cancelled', cancelled_at = NOW(), cancelled_reason = ? WHERE id = ? AND status = 'confirmed'",
                    [$cancelReason, $bookingId]
                );
                if ($updated > 0) {
                    cancelPaymentsForBooking($bookingId, $staffId, "Cancelled by {$staffLbl}: {$cancelReason}");
                    releaseRoomOccupancyIfIdle((int)$bk['room_id'], $bookingId);
                    $dateLbl = formatDate($bk['check_in'], 'M d, Y') . ' – ' . formatDate($bk['check_out'], 'M d, Y');
                    auditLog('Staff Cancelled Booking', 'Staff Module', "Confirmed Booking #{$bk['booking_code']} cancelled by {$staffLbl}. Reason: {$cancelReason}");
                    createNotification(
                        (int)$bk['user_id'],
                        'Booking & Payment Cancelled',
                        "Your booking #{$bk['booking_code']} ({$bk['room_name']}, {$dateLbl}) was cancelled by {$staffLbl}. Reason: {$cancelReason}",
                        'alert',
                        'my-bookings.php'
                    );
                    setFlash('warning', "Booking #{$bk['booking_code']} has been cancelled. Room #{$bk['room_number']} dates ({$dateLbl}) are now open for other guests.");
                } else {
                    setFlash('info', "Booking #{$bk['booking_code']} was already updated.");
                }
            }
        }
    }
    header("Location: check-in.php" . $buildQs());
    exit;
}

// Tab counters
$stayCounts = dbRow("
    SELECT
        COUNT(*) AS all_cnt,
        SUM(CASE WHEN status = 'confirmed' THEN 1 ELSE 0 END) AS arrivals_cnt,
        SUM(CASE WHEN status = 'checked_in' THEN 1 ELSE 0 END) AS inhouse_cnt
    FROM bookings
    WHERE status IN ('confirmed', 'checked_in')
") ?: ['all_cnt' => 0, 'arrivals_cnt' => 0, 'inhouse_cnt' => 0];

$statusWhere = "b.status IN ('confirmed', 'checked_in')";
$totalForTab = (int)($stayCounts['all_cnt'] ?? 0);
if ($tab === 'arrivals') {
    $statusWhere = "b.status = 'confirmed'";
    $totalForTab = (int)($stayCounts['arrivals_cnt'] ?? 0);
} elseif ($tab === 'inhouse') {
    $statusWhere = "b.status = 'checked_in'";
    $totalForTab = (int)($stayCounts['inhouse_cnt'] ?? 0);
}

$totalPages = max(1, (int)ceil($totalForTab / $perPage));
if ($page > $totalPages) {
    $page = $totalPages;
}
$offset = ($page - 1) * $perPage;

$activeStays = dbRows("
    SELECT b.*,
           u.first_name, u.middle_name, u.last_name, u.suffix, u.phone, u.profile_verified, u.verification_status, u.id_type,
           r.name AS room_name, r.room_number, r.status AS room_status, r.is_dorm,
           lp.status AS payment_status,
           lp.created_at AS payment_created_at,
           lp.verified_at AS payment_verified_at,
           COALESCE(lp.method, b.payment_method, 'maya') AS payment_method,
           pv.role AS payment_verifier_role,
           CONCAT(pv.first_name, ' ', pv.last_name) AS payment_verifier_name,
           COALESCE(ps.total_paid, 0) AS total_paid
    FROM bookings b
    JOIN users u ON b.user_id = u.id
    JOIN rooms r ON b.room_id = r.id
    LEFT JOIN (
        SELECT p1.*
        FROM payments p1
        INNER JOIN (
            SELECT booking_id, MAX(id) AS max_id
            FROM payments
            GROUP BY booking_id
        ) pm ON p1.id = pm.max_id
    ) lp ON lp.booking_id = b.id
    LEFT JOIN users pv ON lp.verified_by = pv.id
    LEFT JOIN (
        SELECT booking_id, SUM(CASE WHEN status = 'verified' THEN amount ELSE 0 END) AS total_paid
        FROM payments
        GROUP BY booking_id
    ) ps ON ps.booking_id = b.id
    WHERE {$statusWhere}
    ORDER BY (b.status = 'confirmed') DESC, b.check_in ASC
    LIMIT {$perPage} OFFSET {$offset}
");
?>
<!DOCTYPE html>
<html lang="en">
<head>
  <meta charset="UTF-8">
  <meta name="viewport" content="width=device-width, initial-scale=1.0">
  <title>Check-in &amp; Check-out — Staff Desk</title>
  <?php require_once __DIR__ . '/../components/page-head.php'; renderPerformanceHeadLinks(false); ?>
  <link rel="stylesheet" href="<?= h(assetUrl('css/base.css')) ?>">
  <link rel="stylesheet" href="<?= h(assetUrl('css/staff.css')) ?>">
</head>
<body style="background:var(--navy);">

<div class="dashboard-layout">
<?php require_once __DIR__ . '/../components/sidebar.php';
  renderSidebar('staff'); ?>
  <main class="dashboard-main">
    <header class="topbar">
      <div style="display:flex;align-items:center;gap:12px;">
        <button type="button" class="sidebar-collapse-btn" data-sidebar-collapse title="Toggle Compact Sidebar" aria-label="Toggle Compact Sidebar" aria-expanded="true"><i class="fa-solid fa-bars-staggered"></i></button>
        <div class="topbar-title">Arrivals and Departures</div>
      </div>
      <div class="topbar-actions">
        <span class="badge badge-info"><i class="fa-solid fa-key"></i> <?= (int)$stayCounts['inhouse_cnt'] ?> Checked In</span>
      </div>
    </header>

    <div class="page-content">
      <?= renderFlash() ?>

      <div class="page-header" style="display:flex;align-items:center;justify-content:space-between;flex-wrap:wrap;gap:16px;">
        <div>
          <h1 class="page-header-title">Frontdesk Check-in &amp; Check-out</h1>
          <div class="page-header-sub">Manage arriving and departing customers with room readiness and verified identity checks.</div>
        </div>
      </div>

      <div class="staff-toolbar">
        <div class="staff-filter-pills">
          <a href="check-in.php?tab=all" class="staff-filter-pill<?= $tab === 'all' ? ' active' : '' ?>">
            All Active <span class="pill-count"><?= (int)$stayCounts['all_cnt'] ?></span>
          </a>
          <a href="check-in.php?tab=arrivals" class="staff-filter-pill<?= $tab === 'arrivals' ? ' active' : '' ?>">
            Ready for Check-in <span class="pill-count"><?= (int)$stayCounts['arrivals_cnt'] ?></span>
          </a>
          <a href="check-in.php?tab=inhouse" class="staff-filter-pill<?= $tab === 'inhouse' ? ' active' : '' ?>">
            Currently Checked-in <span class="pill-count"><?= (int)$stayCounts['inhouse_cnt'] ?></span>
          </a>
        </div>

        <div style="min-width:260px;">
          <input type="text" id="checkInSearchInput" data-table-search data-table-target="#checkInTable" class="form-control" placeholder="Search by code, customer, or room..." style="background:rgba(255,255,255,0.05);font-size:0.85rem;">
        </div>
      </div>

      <div class="card">
        <div class="card-body" style="padding:0;">
          <div class="table-wrap">
            <table class="table" id="checkInTable">
              <thead>
                <tr>
                  <th class="col-nowrap">Booking ID</th>
                  <th>Customer / Contact</th>
                  <th class="col-nowrap">ID / KYC Status</th>
                  <th class="col-nowrap">Room</th>
                  <th class="col-nowrap">Stay Dates</th>
                  <th class="col-nowrap">Payment &amp; Balance</th>
                  <th class="col-nowrap">Status</th>
                  <th class="col-nowrap">Frontdesk Action</th>
                </tr>
              </thead>
              <tbody>
                <?php if (empty($activeStays)): ?>
                  <tr data-empty-row><td colspan="8" class="text-center" style="padding:30px;color:var(--text-muted);">No active bookings match this view right now.</td></tr>
                <?php else: ?>
                  <?php foreach ($activeStays as $st):
                    $kycStatus = $st['verification_status'] ?? ($st['profile_verified'] ? 'verified' : 'unverified');
                    $totalAmount = (float)$st['total_amount'];
                    $totalPaid   = (float)$st['total_paid'];
                    $balanceDue  = max(0, $totalAmount - $totalPaid);
                    $roomDirty   = ($st['room_status'] === 'dirty');
                    $roomMaint   = ($st['room_status'] === 'maintenance');
                  ?>
                    <tr>
                      <td class="col-nowrap"><strong>#<?= h($st['booking_code']) ?></strong></td>
                      <td>
                        <strong><?= h(formatFullName($st)) ?></strong>
                        <div style="font-size:0.75rem;color:var(--text-muted);margin-top:2px;">
                          <i class="fa-solid fa-phone"></i> <?= h($st['phone'] ?: 'N/A') ?>
                        </div>
                      </td>
                      <td class="col-nowrap">
                        <?php if ($kycStatus === 'verified'): ?>
                          <span class="badge" style="background:#22c55e;color:#fff;font-size:0.75rem;"><i class="fa-solid fa-shield-check"></i> Verified ID</span>
                          <?php if (!empty($st['id_type'])): ?>
                            <div style="font-size:0.72rem;color:var(--text-muted);margin-top:2px;"><?= h($st['id_type']) ?></div>
                          <?php endif; ?>
                        <?php else: ?>
                          <span class="badge" style="background:#eab308;color:#000;font-size:0.75rem;"><i class="fa-solid fa-triangle-exclamation"></i> Check Physical ID</span>
                          <div style="font-size:0.72rem;color:#fde047;margin-top:2px;">Request card upon arrival</div>
                        <?php endif; ?>
                      </td>
                      <td class="col-nowrap">
                        <div>Room <?= h($st['room_number']) ?> (<?= h($st['room_name']) ?>)</div>
                        <?php if ($roomMaint): ?>
                          <div style="font-size:0.72rem;color:#f87171;margin-top:2px;"><i class="fa-solid fa-wrench"></i> Room Under Maintenance</div>
                        <?php elseif ($roomDirty && $st['status'] === 'confirmed'): ?>
                          <div style="font-size:0.72rem;color:#facc15;margin-top:2px;"><i class="fa-solid fa-broom"></i> Needs Cleaning</div>
                        <?php endif; ?>
                      </td>
                      <td class="col-nowrap">
                        <div><?= formatDate($st['check_in']) ?> &rarr; <?= formatDate($st['check_out']) ?></div>
                        <div style="font-size:0.74rem;color:var(--text-muted);margin-top:2px;">
                          <?= (int)$st['nights'] ?> night(s) &middot; <?= (int)$st['num_guests'] ?> base pax
                        </div>
                        <?php if ((int)($st['extra_persons'] ?? 0) > 0 || (int)($st['extra_beds'] ?? 0) > 0): ?>
                          <div style="margin-top:4px;display:flex;gap:4px;flex-wrap:wrap;">
                            <?php if ((int)($st['extra_persons'] ?? 0) > 0): ?>
                              <span class="badge badge-gold" style="font-size:0.66rem;padding:2px 6px;">+<?= (int)$st['extra_persons'] ?> Extra Pax</span>
                            <?php endif; ?>
                            <?php if ((int)($st['extra_beds'] ?? 0) > 0): ?>
                              <span class="badge badge-info" style="font-size:0.66rem;padding:2px 6px;">+<?= (int)$st['extra_beds'] ?> Extra Bed</span>
                            <?php endif; ?>
                          </div>
                        <?php endif; ?>
                      </td>
                      <td class="col-nowrap">
                        <?php if ($st['payment_status'] === 'verified'): ?>
                          <span class="badge" style="background:#22c55e;color:#fff;font-size:0.75rem;"><i class="fa-solid fa-circle-check"></i> Paid (<?= h(strtoupper($st['payment_method'] ?? 'ONLINE')) ?>)</span>
                          <?php if ($balanceDue > 0.01): ?>
                            <div style="font-size:0.72rem;color:#facc15;margin-top:3px;">Balance: <?= formatCurrency($balanceDue) ?> (of <?= formatCurrency($totalAmount) ?>)</div>
                          <?php endif; ?>
                          <?php if (!empty($st['payment_verifier_role'])): ?>
                            <div style="font-size:0.72rem;margin-top:4px;">
                              <?php if ($st['payment_verifier_role'] === 'admin'): ?>
                                <span style="color:#fde047;font-weight:600;"><i class="fa-solid fa-crown" style="color:var(--gold);"></i> Admin Verified</span>
                              <?php else: ?>
                                <span style="color:#93c5fd;font-weight:600;"><i class="fa-solid fa-user-shield"></i> Staff Verified</span>
                              <?php endif; ?>
                              <?php if (!empty($st['payment_verifier_name']) && trim($st['payment_verifier_name']) !== ''): ?>
                                <span style="color:var(--text-muted);">(<?= h(trim($st['payment_verifier_name'])) ?>)</span>
                              <?php endif; ?>
                            </div>
                          <?php endif; ?>
                          <div style="font-size:0.72rem;color:var(--text-muted);margin-top:2px;">
                            <i class="fa-solid fa-clock"></i> <?= formatDate($st['payment_verified_at'] ?? $st['payment_created_at'], 'M d, Y h:i A') ?>
                          </div>
                        <?php elseif ($st['payment_status'] === 'pending'): ?>
                          <span class="badge" style="background:#eab308;color:#000;font-size:0.75rem;"><i class="fa-solid fa-hourglass-half"></i> Pending Verification</span>
                          <div style="font-size:0.72rem;color:#fde047;margin-top:3px;">
                            <i class="fa-solid fa-clock"></i> <?= formatDate($st['payment_created_at'], 'M d, Y h:i A') ?>
                          </div>
                        <?php else: ?>
                          <span class="badge" style="background:rgba(239,68,68,0.2);color:#ef4444;font-size:0.75rem;"><i class="fa-solid fa-circle-exclamation"></i> Unpaid (<?= formatCurrency($totalAmount) ?>)</span>
                        <?php endif; ?>
                      </td>
                      <td class="col-nowrap"><?= statusBadge($st['status']) ?></td>
                      <td class="col-nowrap">
                        <form action="check-in.php<?= h($buildQs()) ?>" method="POST"
                              class="staff-check-form"
                              data-dirty-room="<?= $roomDirty ? '1' : '0' ?>"
                              data-room-label="#<?= h($st['room_number']) ?>"
                              data-booking-code="<?= h($st['booking_code']) ?>"
                              style="display:inline-flex;flex-direction:column;gap:6px;align-items:flex-start;">
                          <?= csrfField() ?>
                          <input type="hidden" name="booking_id" value="<?= (int)$st['id'] ?>">
                          <input type="hidden" name="action_guest" value="1">
                          <input type="hidden" name="cancel_reason" value="">
                          <?php if ($st['status'] === 'confirmed'): ?>
                            <?php if ($roomMaint): ?>
                              <span class="badge badge-danger" title="Update Room Status before checking in"><i class="fa-solid fa-ban"></i> Room Blocked (Maint.)</span>
                            <?php else: ?>
                              <?php if ($st['payment_status'] !== 'verified'): ?>
                                <label style="font-size:0.72rem;color:#fde047;display:flex;align-items:center;gap:4px;cursor:pointer;">
                                  <input type="checkbox" name="confirm_unpaid_checkin" value="1"> Desk Override (Unpaid)
                                </label>
                              <?php endif; ?>
                              <div style="display:flex;gap:6px;flex-wrap:wrap;">
                                <button type="submit" name="action_type" value="check_in" class="btn btn-primary btn-sm"><i class="fa-solid fa-key"></i> Check In</button>
                                <button type="submit" name="action_type" value="cancel_booking" class="btn btn-danger btn-sm" onclick="return promptStaffCheckinCancel(this.form, <?= json_encode($st['booking_code']) ?>)" title="Cancel Booking &amp; Free Dates"><i class="fa-solid fa-ban"></i> Cancel</button>
                              </div>
                            <?php endif; ?>
                          <?php elseif ($st['status'] === 'checked_in'): ?>
                            <button type="submit" name="action_type" value="check_out" class="btn btn-warning btn-sm"><i class="fa-solid fa-door-closed"></i> Check Out</button>
                          <?php endif; ?>
                        </form>
                        <div style="margin-top:6px;">
                          <button type="button"
                                  class="btn btn-ghost btn-sm"
                                  style="font-size:0.72rem;padding:4px 8px;border:1px solid rgba(201,168,76,0.35);color:var(--gold);"
                                  onclick='openStaffExtrasModal(<?= json_encode([
                                      "id" => (int)$st["id"],
                                      "booking_code" => (string)$st["booking_code"],
                                      "guest_name" => formatFullName($st),
                                      "room_label" => "Room #" . $st["room_number"] . " (" . $st["room_name"] . ")",
                                      "nights" => max(1, (int)($st["nights"] ?? 1)),
                                      "base_guests" => (int)($st["num_guests"] ?? 1),
                                      "base_subtotal" => round((float)($st["subtotal"] ?? 0), 2),
                                      "discount" => round((float)($st["discount"] ?? 0), 2),
                                      "total_paid" => round((float)$totalPaid, 2),
                                      "extra_persons" => (int)($st["extra_persons"] ?? 0),
                                      "extra_beds" => (int)($st["extra_beds"] ?? 0),
                                  ], JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP) ?>)'>
                            <i class="fa-solid fa-user-plus"></i> + Extra Pax / Bed
                          </button>
                        </div>
                      </td>
                    </tr>
                  <?php endforeach; ?>
                  <tr data-no-match-row style="display:none;"><td colspan="8" class="text-center" style="padding:28px;color:var(--text-muted);">No rows match your search filter.</td></tr>
                <?php endif; ?>
              </tbody>
            </table>
          </div>

          <?php if ($totalPages > 1): ?>
            <div class="staff-pagination">
              <span>Page <strong><?= $page ?></strong> of <strong><?= $totalPages ?></strong> (<?= $totalForTab ?> booking(s))</span>
              <div class="staff-pagination-links">
                <?php if ($page > 1): ?>
                  <a href="check-in.php?<?= http_build_query(array_filter(['tab' => $tab !== 'all' ? $tab : null, 'page' => $page - 1])) ?>" class="btn btn-ghost btn-sm">&laquo; Prev</a>
                <?php endif; ?>
                <?php if ($page < $totalPages): ?>
                  <a href="check-in.php?<?= http_build_query(array_filter(['tab' => $tab !== 'all' ? $tab : null, 'page' => $page + 1])) ?>" class="btn btn-ghost btn-sm">Next &raquo;</a>
                <?php endif; ?>
              </div>
            </div>
          <?php endif; ?>
        </div>
      </div>

    </div>
  </main>
</div>

<!-- Frontdesk Extra Person / Child & Extra Bed Modal -->
<div class="staff-modal-overlay" id="staffExtrasModal" onclick="closeStaffExtrasModal()">
  <div class="staff-modal-box" style="max-width:540px;" onclick="event.stopPropagation()">
    <div style="display:flex;justify-content:space-between;align-items:center;border-bottom:1px solid var(--border-subtle);padding-bottom:12px;margin-bottom:16px;">
      <div>
        <h3 style="margin:0;color:#fff;font-size:1.1rem;">
          <i class="fa-solid fa-bed" style="color:var(--gold);margin-right:8px;"></i>
          Additional Person / Child &amp; Extra Bed
        </h3>
        <div style="font-size:0.78rem;color:var(--text-muted);margin-top:2px;" id="extrasModalSub">--</div>
      </div>
      <button type="button" class="btn btn-ghost btn-sm" onclick="closeStaffExtrasModal()" style="font-size:1.2rem;padding:4px 8px;">&times;</button>
    </div>

    <form action="check-in.php<?= h($buildQs()) ?>" method="POST">
      <?= csrfField() ?>
      <input type="hidden" name="action_add_extras" value="1">
      <input type="hidden" name="booking_id" id="extrasBookingId" value="">

      <div style="display:grid;grid-template-columns:1fr 1fr;gap:12px;margin-bottom:14px;">
        <div class="form-group" style="margin-bottom:0;">
          <label class="form-label">Additional Person / Child (+<?= formatCurrency($extraPersonRate) ?>/night)</label>
          <select name="extra_persons" id="extrasPersonsSelect" class="form-control" onchange="recalcStaffExtrasModal(true)">
            <?php for ($ep = 0; $ep <= 6; $ep++): ?>
              <option value="<?= $ep ?>"><?= $ep === 0 ? '0 (None)' : $ep . ' Extra Pax / Child' ?></option>
            <?php endfor; ?>
          </select>
        </div>
        <div class="form-group" style="margin-bottom:0;">
          <label class="form-label">Extra Bed (+<?= formatCurrency($extraBedRate) ?>/night)</label>
          <select name="extra_beds" id="extrasBedsSelect" class="form-control" onchange="recalcStaffExtrasModal(false)">
            <?php for ($eb = 0; $eb <= 4; $eb++): ?>
              <option value="<?= $eb ?>"><?= $eb === 0 ? '0 (None)' : $eb . ' Extra Bed(s)' ?></option>
            <?php endfor; ?>
          </select>
        </div>
      </div>

      <div style="background:rgba(255,255,255,0.03);border:1px solid rgba(201,168,76,0.3);border-radius:10px;padding:14px;margin-bottom:14px;font-size:0.84rem;">
        <div style="display:flex;justify-content:space-between;margin-bottom:4px;">
          <span style="color:var(--text-muted);">Base Room Stay:</span>
          <span id="extrasBaseDisplay">₱0.00</span>
        </div>
        <div style="display:flex;justify-content:space-between;margin-bottom:4px;">
          <span style="color:var(--text-muted);">Extra Person + Extra Bed Fee:</span>
          <span style="color:#facc15;font-weight:600;" id="extrasFeeDisplay">₱0.00</span>
        </div>
        <div style="display:flex;justify-content:space-between;margin-bottom:4px;">
          <span style="color:var(--text-muted);">Already Verified Paid:</span>
          <span style="color:#4ade80;" id="extrasPaidDisplay">₱0.00</span>
        </div>
        <div style="display:flex;justify-content:space-between;padding-top:8px;border-top:1px solid rgba(255,255,255,0.08);font-weight:700;font-size:0.95rem;">
          <span style="color:#fff;">Remaining Balance to Collect:</span>
          <span style="color:var(--gold);" id="extrasBalanceDisplay">₱0.00</span>
        </div>
      </div>

      <div id="extrasCollectWrap" style="background:rgba(34,197,94,0.08);border:1px solid rgba(34,197,94,0.28);border-radius:10px;padding:12px 14px;margin-bottom:16px;">
        <label style="display:flex;align-items:center;gap:8px;cursor:pointer;font-weight:600;color:#86efac;font-size:0.84rem;margin-bottom:10px;">
          <input type="checkbox" name="collect_payment_now" id="extrasCollectNowChk" value="1" checked>
          Record additional payment as collected &amp; verified now (adds directly to Hotel Revenue)
        </label>
        <div style="display:grid;grid-template-columns:1fr 1fr;gap:10px;">
          <div>
            <label class="form-label" style="font-size:0.72rem;">Payment Method</label>
            <select name="collect_method" class="form-control" style="padding:8px 10px;font-size:0.82rem;">
              <option value="cash">Cash (Frontdesk)</option>
              <option value="maya">PayMaya (Maya)</option>
              <option value="gcash">GCash</option>
            </select>
          </div>
          <div>
            <label class="form-label" style="font-size:0.72rem;">Receipt / Ref # (Optional for Cash)</label>
            <input type="text" name="collect_ref" class="form-control" placeholder="e.g. OR# or GCash Ref" style="padding:8px 10px;font-size:0.82rem;">
          </div>
        </div>
      </div>

      <div style="display:flex;gap:10px;justify-content:flex-end;">
        <button type="button" class="btn btn-ghost" onclick="closeStaffExtrasModal()">Cancel</button>
        <button type="submit" class="btn btn-primary"><i class="fa-solid fa-check"></i> Save Extras &amp; Update Payment</button>
      </div>
    </form>
  </div>
</div>

<script defer src="<?= h(assetUrl('js/core.js')) ?>"></script>
<script defer src="<?= h(assetUrl('js/staff.js')) ?>"></script>
<script>
const STAFF_EP_RATE = <?= json_encode($extraPersonRate) ?>;
const STAFF_EB_RATE = <?= json_encode($extraBedRate) ?>;
let currentStaffExtrasCtx = null;
let prevStaffEp = 0;

function promptStaffCheckinCancel(form, code) {
  const r = prompt('Cancel Booking #' + code + ' and free its dates for other guests?\n\nEnter cancellation reason (optional):', '');
  if (r === null) return false;
  const inp = form.querySelector('input[name="cancel_reason"]');
  if (inp) inp.value = r.trim();
  return true;
}

function openStaffExtrasModal(ctx) {
  currentStaffExtrasCtx = ctx;
  prevStaffEp = Number(ctx.extra_persons || 0);
  document.getElementById('extrasBookingId').value = ctx.id;
  document.getElementById('extrasModalSub').textContent = `#${ctx.booking_code} · ${ctx.guest_name} · ${ctx.room_label} (${ctx.nights} night(s), booked ${ctx.base_guests} pax)`;
  document.getElementById('extrasPersonsSelect').value = String(ctx.extra_persons || 0);
  document.getElementById('extrasBedsSelect').value = String(ctx.extra_beds || 0);
  recalcStaffExtrasModal(false);
  document.getElementById('staffExtrasModal').style.display = 'flex';
}

function closeStaffExtrasModal() {
  document.getElementById('staffExtrasModal').style.display = 'none';
}

function recalcStaffExtrasModal(fromExtraPersons) {
  if (!currentStaffExtrasCtx) return;
  const epSel = document.getElementById('extrasPersonsSelect');
  const ebSel = document.getElementById('extrasBedsSelect');
  const ep = parseInt(epSel.value || '0', 10) || 0;
  if (fromExtraPersons && prevStaffEp === 0 && ep > 0 && (parseInt(ebSel.value || '0', 10) || 0) === 0) {
    ebSel.value = '1';
  }
  prevStaffEp = ep;
  const eb = parseInt(ebSel.value || '0', 10) || 0;

  const nights = Math.max(1, Number(currentStaffExtrasCtx.nights || 1));
  const extrasFee = (ep * STAFF_EP_RATE * nights) + (eb * STAFF_EB_RATE * nights);
  const newTotal = Math.max(0, Number(currentStaffExtrasCtx.base_subtotal || 0) + extrasFee - Number(currentStaffExtrasCtx.discount || 0));
  const balance = Math.max(0, newTotal - Number(currentStaffExtrasCtx.total_paid || 0));
  const fmt = (n) => '₱ ' + Number(n).toLocaleString('en-US', { minimumFractionDigits: 2, maximumFractionDigits: 2 });

  document.getElementById('extrasBaseDisplay').textContent = fmt(currentStaffExtrasCtx.base_subtotal || 0);
  document.getElementById('extrasFeeDisplay').textContent = fmt(extrasFee);
  document.getElementById('extrasPaidDisplay').textContent = fmt(currentStaffExtrasCtx.total_paid || 0);
  document.getElementById('extrasBalanceDisplay').textContent = fmt(balance);
  document.getElementById('extrasCollectWrap').style.display = balance > 0.009 ? 'block' : 'none';
}
</script>
</body>
</html>
