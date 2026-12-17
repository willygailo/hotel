<?php
require_once __DIR__ . '/../../backend/core/config.php';
require_once __DIR__ . '/../../backend/core/db.php';
require_once __DIR__ . '/../../backend/core/session.php';
require_once __DIR__ . '/../../backend/core/functions.php';

requireRole('admin');
releaseReadOnlySession();

$adminId = currentUserId();
$statusFilter = $_GET['status'] ?? 'all';
$page = max(1, (int)($_GET['page'] ?? 1));
$perPage = 30;
$offset = ($page - 1) * $perPage;

// Handle verify / reject / cancel payment while preserving active filter & page
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action_payment'])) {
    $token = $_POST[CSRF_TOKEN_NAME] ?? '';
    if (!verifyCsrfToken($token)) {
        setFlash('error', 'Invalid security token.');
    } else {
        $payId = (int)($_POST['payment_id'] ?? 0);
        $act = $_POST['action_type'] ?? ''; // 'verify', 'reject', or 'cancel'
        $cancelReason = trim((string)($_POST['cancel_reason'] ?? ''));
        $res = processPaymentDecision($payId, $act, $adminId, 'Admin', $cancelReason);
        setFlash($res['flash_type'], $res['message']);
    }
    $redirectParams = [];
    if ($statusFilter !== 'all') {
        $redirectParams['status'] = $statusFilter;
    }
    if ($page > 1) {
        $redirectParams['page'] = $page;
    }
    $qs = !empty($redirectParams) ? ('?' . http_build_query($redirectParams)) : '';
    header("Location: payments.php{$qs}");
    exit;
}

$whereSql = '';
$queryParams = [];
if ($statusFilter === 'rejected') {
    $whereSql = "WHERE p.status IN ('rejected', 'refunded')";
} elseif (in_array($statusFilter, ['pending', 'verified', 'refunded'], true)) {
    $whereSql = 'WHERE p.status = ?';
    $queryParams[] = $statusFilter;
}

$isCsvExport = (isset($_GET['export']) && $_GET['export'] === 'csv');
$totalPayments = (int)(dbRow("SELECT COUNT(*) as c FROM payments p {$whereSql}", $queryParams)['c'] ?? 0);
$totalPages = max(1, (int)ceil($totalPayments / $perPage));
if ($page > $totalPages) {
    $page = $totalPages;
    $offset = ($page - 1) * $perPage;
}
$limitSql = $isCsvExport ? '' : "LIMIT {$perPage} OFFSET {$offset}";

$payments = dbRows("
    SELECT p.*, b.booking_code, b.status AS booking_status,
           u.first_name, u.middle_name, u.last_name, u.suffix, u.email, u.phone, u.address, u.location, u.avatar, u.id_type, u.id_number, u.id_document, u.profile_verified, 
           r.name as room_name,
           v.first_name as verifier_first_name, v.last_name as verifier_last_name, v.role as verifier_role
    FROM payments p 
    JOIN bookings b ON p.booking_id = b.id 
    JOIN users u ON p.user_id = u.id 
    JOIN rooms r ON b.room_id = r.id 
    LEFT JOIN users v ON p.verified_by = v.id 
    {$whereSql}
    ORDER BY p.id DESC
    {$limitSql}
", $queryParams);

// CSV Export with formula-injection neutralization
if (isset($_GET['export']) && $_GET['export'] === 'csv') {
    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename="payments_export_' . date('Ymd_His') . '.csv"');
    $out = fopen('php://output', 'w');
    fputcsv($out, ['Payment ID', 'Booking Code', 'Guest Name', 'Email', 'Room', 'Method', 'Amount (PHP)', 'Reference #', 'Status', 'Processed By', 'Processor Role', 'Created At', 'Processed At']);
    $csvSafe = function (?string $v): string {
        $s = (string)$v;
        if ($s !== '' && in_array($s[0], ['=', '+', '-', '@', "\t", "\r"], true)) {
            return "'" . $s;
        }
        return $s;
    };
    foreach ($payments as $row) {
        $vFull = trim(((string)($row['verifier_first_name'] ?? '')) . ' ' . ((string)($row['verifier_last_name'] ?? '')));
        $vRoleLbl = !empty($row['verifier_role']) ? (($row['verifier_role'] === 'admin') ? 'Super Admin' : 'Frontdesk Staff') : '';
        fputcsv($out, [
            $row['id'],
            $csvSafe($row['booking_code']),
            $csvSafe(formatFullName($row)),
            $csvSafe($row['email']),
            $csvSafe($row['room_name']),
            $csvSafe(strtoupper($row['method'])),
            number_format((float)$row['amount'], 2, '.', ''),
            $csvSafe($row['reference_number']),
            $csvSafe($row['status']),
            $csvSafe($vFull),
            $csvSafe($vRoleLbl),
            $row['created_at'],
            $row['verified_at'] ?? ''
        ]);
    }
    fclose($out);
    auditLog('Exported Payments CSV', 'Admin Module', "Exported " . count($payments) . " payment records (filter: {$statusFilter})");
    exit;
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
  <meta charset="UTF-8">
  <meta name="viewport" content="width=device-width, initial-scale=1.0">
  <title>Payment Verification — Admin Portal</title>
  <?php require_once __DIR__ . '/../components/page-head.php'; renderPerformanceHeadLinks(false); ?>
  <link rel="stylesheet" href="<?= h(assetUrl('css/base.css')) ?>">
  <link rel="stylesheet" href="<?= h(assetUrl('css/admin.css')) ?>">
</head>
<body style="background:var(--navy);">

<div class="dashboard-layout">
<?php require_once __DIR__ . '/../components/sidebar.php';
  renderSidebar('admin'); ?>
  <main class="dashboard-main">
    <header class="topbar">
      <div style="display:flex;align-items:center;gap:12px;">
        <button type="button" class="sidebar-collapse-btn" data-sidebar-collapse title="Toggle Compact Sidebar" aria-label="Toggle Compact Sidebar" aria-expanded="true"><i class="fa-solid fa-bars-staggered"></i></button>
        <div class="topbar-title">Payment Verification &amp; Audit</div>
      </div>
    </header>

    <div class="page-content">
      <?= renderFlash() ?>

      <div class="page-header" style="display:flex;justify-content:space-between;align-items:flex-end;flex-wrap:wrap;gap:12px;">
        <div>
          <h1 class="page-header-title">Payment Management and Verification</h1>
          <div class="page-header-sub">Review uploaded Maya and GCash payment receipts before confirming.</div>
        </div>
        <div style="display:flex;gap:8px;flex-wrap:wrap;align-items:center;">
          <a href="payments.php?status=all" class="btn btn-sm <?= $statusFilter === 'all' ? 'btn-gold' : 'btn-ghost' ?>">All</a>
          <a href="payments.php?status=pending" class="btn btn-sm <?= $statusFilter === 'pending' ? 'btn-gold' : 'btn-ghost' ?>">Pending</a>
          <a href="payments.php?status=verified" class="btn btn-sm <?= $statusFilter === 'verified' ? 'btn-gold' : 'btn-ghost' ?>">Verified</a>
          <a href="payments.php?status=rejected" class="btn btn-sm <?= $statusFilter === 'rejected' ? 'btn-gold' : 'btn-ghost' ?>">Rejected / Cancelled</a>
          <a href="payments.php?status=<?= urlencode($statusFilter) ?>&export=csv" class="btn btn-ghost btn-sm"><i class="fa-solid fa-file-csv"></i> Export CSV</a>
        </div>
      </div>

      <div class="admin-toolbar">
        <div style="font-size:0.84rem;color:var(--text-muted);">
          Showing page <strong style="color:#fff;"><?= $page ?></strong> of <strong style="color:#fff;"><?= $totalPages ?></strong> (<?= $totalPayments ?> record(s))
        </div>
        <div style="min-width:260px;">
          <input type="text" id="paymentSearchInput" data-table-search data-table-target="#paymentsTable" class="form-control" placeholder="Search booking code, guest, ref #..." style="background:rgba(255,255,255,0.05);font-size:0.85rem;">
        </div>
      </div>

      <div class="card">
        <div class="card-body" style="padding:0;">
          <div class="table-wrap">
            <table class="table" id="paymentsTable">
              <thead>
                <tr>
                  <th>ID</th>
                  <th>User Account</th>
                  <th>Booking</th>
                  <th>Method</th>
                  <th>Amount</th>
                  <th>Ref # / Proof</th>
                  <th>Date &amp; Time Paid</th>
                  <th>Status &amp; Approved By</th>
                  <th>Admin Action</th>
                </tr>
              </thead>
              <tbody>
                <?php if (empty($payments)): ?>
                  <tr data-empty-row><td colspan="9" class="text-center" style="padding:30px;color:var(--text-muted);">No payment records found.</td></tr>
                <?php else: ?>
                  <?php foreach ($payments as $pay): ?>
                    <tr>
                      <td class="col-nowrap">#<?= $pay['id'] ?></td>
                      <td>
                        <div class="user-account-inline">
                          <img src="<?= h(getUserAvatarUrl($pay['avatar'] ?? null)) ?>" class="user-account-avatar" alt="" onerror="this.src='<?= h(assetUrl('images/avatars/default-avatar.png')) ?>'; this.onerror=null;">
                          <div class="user-account-details">
                            <div class="user-account-top">
                              <strong style="color:#fff;"><?= h(formatFullName($pay)) ?></strong>
                              <?php if (!empty($pay['profile_verified'])): ?>
                                <span class="badge badge-success" style="font-size:0.62rem;padding:2px 5px;"><i class="fa-solid fa-circle-check"></i> Verified</span>
                              <?php else: ?>
                                <span class="badge badge-warning" style="font-size:0.62rem;padding:2px 5px;"><i class="fa-solid fa-clock"></i> Unverified</span>
                              <?php endif; ?>
                            </div>
                            <div class="user-account-sub">
                              <span><i class="fa-solid fa-envelope" style="font-size:0.7rem;"></i> <?= h($pay['email']) ?></span>
                              <?php if (!empty($pay['phone'])): ?>
                                <span>&bull; <?= h($pay['phone']) ?></span>
                              <?php endif; ?>
                            </div>
                            <?php if (!empty($pay['id_document'])): ?>
                              <div style="margin-top:2px;">
                                <a href="<?= h(getUploadUrl($pay['id_document'])) ?>" target="_blank" style="color:#4ade80;font-size:0.72rem;display:inline-flex;align-items:center;gap:4px;">
                                  <i class="fa-solid fa-id-card"></i> Valid ID (<?= h($pay['id_type'] ?: 'ID') ?>)
                                </a>
                              </div>
                            <?php endif; ?>
                          </div>
                        </div>
                      </td>
                      <td class="col-nowrap"><code>#<?= h($pay['booking_code']) ?></code></td>
                      <td class="col-nowrap"><span class="badge" style="background:rgba(255,255,255,0.08);color:#fff;text-transform:uppercase;font-size:0.72rem;padding:3px 8px;"><?= h($pay['method']) ?></span></td>
                      <td class="col-amount"><?= formatCurrency($pay['amount']) ?></td>
                      <td class="col-nowrap">
                        <div><code><?= h($pay['reference_number'] ?: 'No Ref #') ?></code></div>
                        <?php if ($pay['proof_image']): ?>
                          <div style="margin-top:3px;">
                            <a href="<?= getUploadUrl($pay['proof_image']) ?>" target="_blank" style="color:var(--accent);font-size:0.75rem;display:inline-flex;align-items:center;gap:4px;">
                              <i class="fa-solid fa-image"></i> View Receipt
                            </a>
                          </div>
                        <?php endif; ?>
                      </td>
                      <td class="col-nowrap">
                        <div style="font-weight:600;color:#fff;"><?= formatDate($pay['created_at'], 'M d, Y') ?></div>
                        <div style="font-size:0.74rem;color:var(--gold);margin-top:2px;">
                          <i class="fa-solid fa-clock" style="margin-right:3px;"></i><?= formatDate($pay['created_at'], 'h:i A') ?>
                        </div>
                        <?php if (!empty($pay['verified_at']) && $pay['status'] === 'verified'): ?>
                          <div style="font-size:0.7rem;color:#4ade80;margin-top:2px;">
                            <i class="fa-solid fa-circle-check"></i> Approved: <?= formatDate($pay['verified_at'], 'M d, Y h:i A') ?>
                          </div>
                        <?php elseif (!empty($pay['verified_at']) && in_array($pay['status'], ['rejected', 'refunded'], true)): ?>
                          <div style="font-size:0.7rem;color:#f87171;margin-top:2px;">
                            <i class="fa-solid fa-ban"></i> Cancelled: <?= formatDate($pay['verified_at'], 'M d, Y h:i A') ?>
                          </div>
                        <?php endif; ?>
                      </td>
                      <td class="col-nowrap">
                        <div><?= statusBadge($pay['status']) ?></div>
                        <?php
                          $verifierFullName = trim(((string)($pay['verifier_first_name'] ?? '')) . ' ' . ((string)($pay['verifier_last_name'] ?? '')));
                          $verifierRole = (string)($pay['verifier_role'] ?? '');
                        ?>
                        <?php if ($verifierFullName !== '' && $pay['status'] !== 'pending'): ?>
                          <div style="margin-top:4px;">
                            <?php if ($verifierRole === 'admin'): ?>
                              <span class="badge" style="background:rgba(234,179,8,0.16);color:#fde047;border:1px solid rgba(234,179,8,0.35);font-size:0.68rem;padding:2px 7px;">
                                <i class="fa-solid fa-crown"></i> Admin: <?= h($verifierFullName) ?>
                              </span>
                            <?php else: ?>
                              <span class="badge" style="background:rgba(59,130,246,0.18);color:#60a5fa;border:1px solid rgba(59,130,246,0.4);font-size:0.68rem;padding:2px 7px;">
                                <i class="fa-solid fa-user-tie"></i> Staff: <?= h($verifierFullName) ?>
                              </span>
                            <?php endif; ?>
                          </div>
                        <?php endif; ?>
                      </td>
                      <td class="col-nowrap">
                        <?php
                          $canCancelVerified = ($pay['status'] === 'verified' && !in_array((string)($pay['booking_status'] ?? ''), ['checked_out', 'cancelled', 'rejected'], true));
                          $inspectorPayload = [
                            'id' => $pay['id'],
                            'guest' => formatFullName($pay),
                            'email' => $pay['email'],
                            'booking_code' => $pay['booking_code'],
                            'booking_status' => $pay['booking_status'] ?? '',
                            'room' => $pay['room_name'],
                            'method' => strtoupper($pay['method']),
                            'amount' => formatCurrency($pay['amount']),
                            'ref_num' => $pay['reference_number'] ?: 'No Reference Number',
                            'status' => $pay['status'],
                            'can_cancel' => $canCancelVerified,
                            'proof_url' => !empty($pay['proof_image']) ? getUploadUrl($pay['proof_image']) : '',
                            'proof_raw' => $pay['proof_image'] ?: '',
                            'notes' => $pay['notes'] ?: 'No additional notes provided.',
                            'paid_at' => formatDate($pay['created_at'], 'F d, Y \a\t h:i:s A'),
                            'verified_by' => $verifierFullName !== '' ? (($verifierRole === 'admin' ? 'Super Admin: ' : 'Frontdesk Staff: ') . $verifierFullName) : null,
                            'verified_at' => !empty($pay['verified_at']) ? formatDate($pay['verified_at'], 'M d, Y \a\t h:i A') : null
                          ];
                        ?>
                        <div style="display:inline-flex;gap:6px;align-items:center;">
                          <button type="button" class="btn btn-ghost btn-sm" onclick='openReceiptInspector(<?= json_encode($inspectorPayload, JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP) ?>)' title="Inspect Payment Details" style="padding:4px 8px;font-size:0.75rem;">
                            <i class="fa-solid fa-magnifying-glass-chart"></i> Inspect
                          </button>

                          <?php if ($pay['status'] === 'pending'): ?>
                            <form action="payments.php?status=<?= urlencode($statusFilter) ?>&page=<?= $page ?>" method="POST" style="display:inline-flex;gap:4px;" onsubmit="return handleAdminPaymentAction(this, event)">
                              <?= csrfField() ?>
                              <input type="hidden" name="payment_id" value="<?= $pay['id'] ?>">
                              <input type="hidden" name="action_payment" value="1">
                              <input type="hidden" name="cancel_reason" value="">
                              <button type="submit" name="action_type" value="verify" class="btn btn-success btn-sm" title="Approve Payment"><i class="fa-solid fa-check"></i></button>
                              <button type="submit" name="action_type" value="reject" class="btn btn-danger btn-sm" title="Reject &amp; Cancel Booking"><i class="fa-solid fa-xmark"></i></button>
                            </form>
                          <?php elseif ($canCancelVerified): ?>
                            <form action="payments.php?status=<?= urlencode($statusFilter) ?>&page=<?= $page ?>" method="POST" style="display:inline-flex;gap:4px;" onsubmit="return handleAdminPaymentAction(this, event)">
                              <?= csrfField() ?>
                              <input type="hidden" name="payment_id" value="<?= $pay['id'] ?>">
                              <input type="hidden" name="action_payment" value="1">
                              <input type="hidden" name="cancel_reason" value="">
                              <button type="submit" name="action_type" value="cancel" class="btn btn-danger btn-sm" style="padding:4px 8px;font-size:0.72rem;" title="Cancel Payment &amp; Free Dates">
                                <i class="fa-solid fa-ban"></i> Cancel
                              </button>
                            </form>
                          <?php else: ?>
                            <span style="font-size:0.75rem;color:var(--text-muted);margin-left:4px;">Done</span>
                          <?php endif; ?>
                        </div>
                      </td>
                    </tr>
                  <?php endforeach; ?>
                <?php endif; ?>
              </tbody>
            </table>
          </div>
          <?php if ($totalPages > 1): ?>
            <div class="admin-pagination">
              <span>Page <strong><?= $page ?></strong> of <strong><?= $totalPages ?></strong></span>
              <div class="admin-pagination-links">
                <?php if ($page > 1): ?>
                  <a href="payments.php?status=<?= urlencode($statusFilter) ?>&page=<?= $page - 1 ?>" class="btn btn-ghost btn-sm">&laquo; Prev</a>
                <?php endif; ?>
                <?php if ($page < $totalPages): ?>
                  <a href="payments.php?status=<?= urlencode($statusFilter) ?>&page=<?= $page + 1 ?>" class="btn btn-ghost btn-sm">Next &raquo;</a>
                <?php endif; ?>
              </div>
            </div>
          <?php endif; ?>
        </div>
      </div>

    </div>
  </main>
</div>

<!-- Receipt Quick Inspector Modal -->
<div id="receiptInspectorModal" class="admin-modal-overlay" onclick="closeReceiptInspector()" style="display:none;position:fixed;inset:0;background:rgba(5,10,24,0.85);backdrop-filter:blur(8px);z-index:9999;align-items:center;justify-content:center;padding:20px;">
  <div class="glass-card" style="max-width:850px;width:100%;max-height:90vh;overflow-y:auto;padding:28px;background:var(--navy);border:1px solid rgba(201,168,76,0.3);border-radius:16px;box-shadow:0 25px 60px rgba(0,0,0,0.7);" onclick="event.stopPropagation()">
    <div style="display:flex;justify-content:space-between;align-items:center;border-bottom:1px solid var(--border);padding-bottom:14px;margin-bottom:20px;">
      <div style="display:flex;align-items:center;gap:10px;">
        <span style="width:36px;height:36px;border-radius:10px;background:rgba(201,168,76,0.15);display:flex;align-items:center;justify-content:center;color:var(--gold);font-size:1.1rem;">
          <i class="fa-solid fa-receipt"></i>
        </span>
        <div>
          <h3 style="color:#fff;font-size:1.2rem;margin:0;">Payment Verification &amp; Receipt Inspector</h3>
          <div style="font-size:0.78rem;color:var(--text-muted);">Side-by-side transaction audit for Admin</div>
        </div>
      </div>
      <button type="button" class="btn btn-ghost btn-sm" onclick="closeReceiptInspector()" style="font-size:1.2rem;padding:4px 8px;color:#94a3b8;">&times;</button>
    </div>

    <div class="admin-modal-grid-2" id="inspectorGrid">
      <!-- Screenshot Preview Column -->
      <div style="background:rgba(0,0,0,0.4);border:1px solid var(--border);border-radius:12px;padding:12px;text-align:center;">
        <div style="font-size:0.75rem;color:var(--text-muted);text-transform:uppercase;margin-bottom:8px;font-weight:700;">Uploaded Proof Receipt</div>
        <img id="inspectorReceiptImg" src="#" alt="Proof Receipt" style="max-width:100%;max-height:380px;border-radius:8px;box-shadow:0 4px 20px rgba(0,0,0,0.5);display:block;margin:0 auto;object-fit:contain;">
        <div id="inspectorReceiptFallback" style="display:none;padding:28px 16px;color:var(--text-muted);font-size:0.85rem;">
          <i class="fa-solid fa-file-pdf" style="font-size:2.4rem;color:var(--gold);margin-bottom:8px;display:block;"></i>
          <span>Preview unavailable inline. Open file in a new tab below.</span>
        </div>
        <div style="margin-top:10px;">
          <a href="#" id="inspectorReceiptLink" target="_blank" class="btn btn-ghost btn-sm" style="font-size:0.75rem;">
            <i class="fa-solid fa-arrow-up-right-from-square"></i> Open Full File
          </a>
        </div>
      </div>

      <!-- Transaction Comparison Column -->
      <div>
        <div style="background:rgba(255,255,255,0.03);border:1px solid var(--border);border-radius:12px;padding:18px;margin-bottom:18px;">
          <div style="font-size:0.75rem;text-transform:uppercase;color:var(--gold);font-weight:700;margin-bottom:12px;">Transaction Details</div>
          
          <div style="display:flex;justify-content:space-between;padding:6px 0;border-bottom:1px solid rgba(255,255,255,0.05);font-size:0.85rem;">
            <span style="color:var(--text-muted);">Customer Name:</span>
            <strong style="color:#fff;" id="inspectorGuestName">-</strong>
          </div>

          <div style="display:flex;justify-content:space-between;padding:6px 0;border-bottom:1px solid rgba(255,255,255,0.05);font-size:0.85rem;">
            <span style="color:var(--text-muted);">Booking Code:</span>
            <span style="color:#60a5fa;font-weight:600;" id="inspectorBookingCode">-</span>
          </div>

          <div style="display:flex;justify-content:space-between;padding:6px 0;border-bottom:1px solid rgba(255,255,255,0.05);font-size:0.85rem;">
            <span style="color:var(--text-muted);">Room Assigned:</span>
            <span style="color:#fff;" id="inspectorRoomName">-</span>
          </div>

          <div style="display:flex;justify-content:space-between;padding:6px 0;border-bottom:1px solid rgba(255,255,255,0.05);font-size:0.85rem;">
            <span style="color:var(--text-muted);">Channel:</span>
            <span style="color:#00e074;font-weight:700;" id="inspectorMethod">-</span>
          </div>

          <div style="display:flex;justify-content:space-between;padding:6px 0;border-bottom:1px solid rgba(255,255,255,0.05);font-size:0.85rem;">
            <span style="color:var(--text-muted);">Amount Due:</span>
            <strong style="color:var(--gold);font-size:1.1rem;" id="inspectorAmount">-</strong>
          </div>

          <div style="display:flex;justify-content:space-between;padding:6px 0;border-bottom:1px solid rgba(255,255,255,0.05);font-size:0.85rem;">
            <span style="color:var(--text-muted);">Timestamp Paid:</span>
            <span style="color:#fde047;font-weight:600;" id="inspectorPaidAt">-</span>
          </div>

          <div style="display:flex;justify-content:space-between;padding:6px 0;font-size:0.85rem;">
            <span style="color:var(--text-muted);">Reference Number:</span>
            <code style="color:#facc15;font-weight:700;" id="inspectorRefNum">-</code>
          </div>
        </div>

        <!-- Notes -->
        <div style="background:rgba(255,255,255,0.02);border:1px solid var(--border);border-radius:10px;padding:12px;margin-bottom:18px;font-size:0.8rem;color:#cbd5e1;">
          <div style="color:var(--text-muted);font-size:0.75rem;margin-bottom:4px;">Customer Notes:</div>
          <div id="inspectorNotes">-</div>
        </div>

        <!-- Actions -->
        <div id="inspectorActionArea">
          <form id="inspectorActionForm" action="payments.php?status=<?= urlencode($statusFilter) ?>&page=<?= $page ?>" method="POST" style="display:flex;gap:10px;" onsubmit="return handleAdminPaymentAction(this, event)">
            <?= csrfField() ?>
            <input type="hidden" name="payment_id" id="inspectorPaymentId" value="">
            <input type="hidden" name="action_payment" value="1">
            <input type="hidden" name="cancel_reason" value="">
            <button type="submit" name="action_type" value="verify" class="btn btn-success" style="flex:1;">
              <i class="fa-solid fa-check"></i> Approve &amp; Confirm Booking
            </button>
            <button type="submit" name="action_type" value="reject" class="btn btn-danger" style="flex:1;">
              <i class="fa-solid fa-xmark"></i> Reject &amp; Cancel Booking
            </button>
          </form>
          <div id="inspectorStatusNotice" style="display:none;text-align:center;color:#4ade80;background:rgba(34,197,94,0.1);border:1px solid rgba(34,197,94,0.25);border-radius:8px;padding:12px;font-size:0.85rem;font-weight:600;"></div>
          <form id="inspectorCancelVerifiedForm" action="payments.php?status=<?= urlencode($statusFilter) ?>&page=<?= $page ?>" method="POST" style="display:none;margin-top:10px;" onsubmit="return handleAdminPaymentAction(this, event)">
            <?= csrfField() ?>
            <input type="hidden" name="payment_id" id="inspectorCancelPaymentId" value="">
            <input type="hidden" name="action_payment" value="1">
            <input type="hidden" name="cancel_reason" value="">
            <button type="submit" name="action_type" value="cancel" class="btn btn-danger btn-block">
              <i class="fa-solid fa-ban"></i> Cancel Payment &amp; Free Room Dates
            </button>
          </form>
        </div>
      </div>
    </div>
  </div>
</div>

<script defer src="<?= h(assetUrl('js/core.js')) ?>"></script>
<script defer src="<?= h(assetUrl('js/admin.js')) ?>"></script>
<script>
function handleAdminPaymentAction(form, ev) {
  const submitter = ev && ev.submitter ? ev.submitter : null;
  const act = submitter ? submitter.value : '';
  const reasonInp = form.querySelector('input[name="cancel_reason"]');
  if (act === 'reject' || act === 'cancel') {
    const label = act === 'cancel'
      ? 'Cancel this verified payment AND cancel the booking? The dates will immediately become available for other guests.\n\nEnter cancellation reason (optional):'
      : 'Reject this payment AND cancel the pending booking so the room dates open up for other guests?\n\nEnter rejection/cancellation reason (optional):';
    const r = prompt(label, '');
    if (r === null) return false;
    if (reasonInp) reasonInp.value = r.trim();
  }
  return true;
}

function openReceiptInspector(data) {
  document.getElementById('inspectorPaymentId').value = data.id;
  const cancelPid = document.getElementById('inspectorCancelPaymentId');
  if (cancelPid) cancelPid.value = data.id;
  document.getElementById('inspectorGuestName').textContent = data.guest + ' (' + data.email + ')';
  document.getElementById('inspectorBookingCode').textContent = '#' + data.booking_code;
  document.getElementById('inspectorRoomName').textContent = data.room;
  document.getElementById('inspectorMethod').textContent = data.method;
  document.getElementById('inspectorAmount').textContent = data.amount;
  document.getElementById('inspectorRefNum').textContent = data.ref_num;
  document.getElementById('inspectorPaidAt').textContent = data.paid_at || 'N/A';
  document.getElementById('inspectorNotes').textContent = data.notes;

  const imgEl = document.getElementById('inspectorReceiptImg');
  const fallbackEl = document.getElementById('inspectorReceiptFallback');
  const linkEl = document.getElementById('inspectorReceiptLink');
  const rawName = (data.proof_raw || data.proof_url || '').toLowerCase();
  const isPdf = rawName.endsWith('.pdf');

  if (data.proof_url && !isPdf) {
    if (fallbackEl) fallbackEl.style.display = 'none';
    imgEl.onerror = function () {
      imgEl.style.display = 'none';
      if (fallbackEl) fallbackEl.style.display = 'block';
    };
    imgEl.src = data.proof_url;
    imgEl.style.display = 'block';
    linkEl.href = data.proof_url;
    linkEl.style.display = 'inline-flex';
  } else if (data.proof_url) {
    imgEl.style.display = 'none';
    if (fallbackEl) fallbackEl.style.display = 'block';
    linkEl.href = data.proof_url;
    linkEl.style.display = 'inline-flex';
  } else {
    imgEl.style.display = 'none';
    if (fallbackEl) fallbackEl.style.display = 'none';
    linkEl.href = '#';
    linkEl.style.display = 'none';
  }

  const formEl = document.getElementById('inspectorActionForm');
  const cancelVerifiedForm = document.getElementById('inspectorCancelVerifiedForm');
  const noticeEl = document.getElementById('inspectorStatusNotice');
  const safeEsc = (v) => (typeof escapeHtml === 'function')
    ? escapeHtml(v)
    : String(v ?? '').replace(/[&<>"']/g, ch => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' })[ch]);
  if (data.status !== 'pending') {
    let verifierNotice = '';
    if (data.verified_by) {
      verifierNotice = '<div style="margin-top:6px;font-size:0.8rem;color:#fde047;"><i class="fa-solid fa-user-check"></i> Processed by ' + safeEsc(data.verified_by) + (data.verified_at ? ' (' + safeEsc(data.verified_at) + ')' : '') + '</div>';
    }
    const statusLabel = data.status === 'refunded' ? 'CANCELLED / REFUNDED' : String(data.status).toUpperCase();
    noticeEl.innerHTML = '<i class="fa-solid fa-circle-check"></i> This payment has already been processed (' + safeEsc(statusLabel) + ').' + verifierNotice;
    formEl.style.display = 'none';
    noticeEl.style.display = 'block';
    if (cancelVerifiedForm) {
      cancelVerifiedForm.style.display = data.can_cancel ? 'block' : 'none';
    }
  } else {
    formEl.style.display = 'flex';
    noticeEl.style.display = 'none';
    noticeEl.innerHTML = '';
    if (cancelVerifiedForm) cancelVerifiedForm.style.display = 'none';
  }

  const modal = document.getElementById('receiptInspectorModal');
  modal.style.display = 'flex';
}

function closeReceiptInspector() {
  document.getElementById('receiptInspectorModal').style.display = 'none';
}
</script>
</body>
</html>
