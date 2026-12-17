<?php
// ============================================================
// MARVELOUS HOTEL — Live User Booking Cancellation Alert Watcher
// frontend/components/user-live-alerts.php
// Automatically detects when Staff or Admin cancels/rejects a
// user's booking or payment, shows a prominent live alert popup,
// and updates visible booking status badges in real time.
// ============================================================

if (!function_exists('renderUserLiveBookingAlerts')) {
    function renderUserLiveBookingAlerts(): void
    {
        $csrfToken = function_exists('generateCsrfToken') ? generateCsrfToken() : '';
        $pollUrl = (defined('SITE_URL') ? rtrim((string)SITE_URL, '/') : '') . '/user/check-booking-status.php';
        $myBookingsUrl = (defined('SITE_URL') ? rtrim((string)SITE_URL, '/') : '') . '/user/my-bookings.php';
        $roomsUrl = (defined('SITE_URL') ? rtrim((string)SITE_URL, '/') : '') . '/rooms.php';
        ?>
<style>
  .mh-cancel-alert-backdrop {
    display: none;
    position: fixed;
    inset: 0;
    background: rgba(5, 10, 26, 0.78);
    backdrop-filter: blur(6px);
    -webkit-backdrop-filter: blur(6px);
    z-index: 10060;
    align-items: center;
    justify-content: center;
    padding: 18px;
  }
  .mh-cancel-alert-backdrop.open {
    display: flex;
  }
  .mh-cancel-alert-card {
    width: 100%;
    max-width: 480px;
    background: var(--navy-card, #11183b);
    border: 1px solid rgba(239, 68, 68, 0.55);
    border-radius: 18px;
    padding: 24px;
    box-shadow: 0 24px 60px rgba(0, 0, 0, 0.65), 0 0 28px rgba(239, 68, 68, 0.16);
    position: relative;
    animation: mhCancelSlideIn 0.24s ease;
  }
  [data-theme="light"] .mh-cancel-alert-card {
    background: #ffffff;
    border-color: rgba(220, 38, 38, 0.45);
  }
  @keyframes mhCancelSlideIn {
    from { opacity: 0; transform: translateY(16px) scale(0.97); }
    to   { opacity: 1; transform: translateY(0) scale(1); }
  }
  .mh-cancel-alert-icon {
    width: 54px;
    height: 54px;
    border-radius: 15px;
    margin: 0 auto 14px;
    background: rgba(239, 68, 68, 0.15);
    border: 1px solid rgba(239, 68, 68, 0.45);
    color: #ef4444;
    display: flex;
    align-items: center;
    justify-content: center;
    font-size: 1.5rem;
  }
  .mh-cancel-alert-list {
    display: flex;
    flex-direction: column;
    gap: 10px;
    margin: 16px 0 20px;
    max-height: 45vh;
    overflow-y: auto;
  }
  .mh-cancel-alert-item {
    background: rgba(239, 68, 68, 0.08);
    border: 1px solid rgba(239, 68, 68, 0.28);
    border-radius: 12px;
    padding: 12px 14px;
    text-align: left;
  }
  [data-theme="light"] .mh-cancel-alert-item {
    background: #fef2f2;
    border-color: rgba(220, 38, 38, 0.25);
  }
</style>

<div id="mhUserCancelAlertModal" class="mh-cancel-alert-backdrop" role="alertdialog" aria-modal="true" aria-labelledby="mhCancelAlertHeading">
  <div class="mh-cancel-alert-card">
    <div style="text-align:center;">
      <div class="mh-cancel-alert-icon">
        <i class="fa-solid fa-calendar-xmark"></i>
      </div>
      <h3 id="mhCancelAlertHeading" style="margin:0 0 6px;font-family:var(--font-serif);font-size:1.35rem;color:var(--text-main, #fff);">
        Booking Update Alert
      </h3>
      <p style="margin:0;font-size:0.84rem;color:var(--text-muted);line-height:1.5;">
        Your reservation status was updated by the hotel team.
      </p>
    </div>

    <div class="mh-cancel-alert-list" id="mhCancelAlertList"></div>

    <div style="display:flex;gap:10px;justify-content:center;flex-wrap:wrap;">
      <a href="<?= h($myBookingsUrl) ?>" class="btn btn-gold btn-sm" id="mhCancelAlertBookingsBtn">
        <i class="fa-solid fa-book-bookmark"></i> View My Bookings
      </a>
      <a href="<?= h($roomsUrl) ?>" class="btn btn-ghost btn-sm" style="border:1px solid rgba(201,168,76,0.35);">
        <i class="fa-solid fa-door-open"></i> Book Another Date
      </a>
      <button type="button" class="btn btn-ghost btn-sm" id="mhCancelAlertDismissBtn">
        Dismiss
      </button>
    </div>
  </div>
</div>

<script>
(function () {
  const POLL_URL = <?= json_encode($pollUrl, JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP) ?>;
  const CSRF_TOKEN = <?= json_encode($csrfToken, JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP) ?>;
  const MY_BOOKINGS_URL = <?= json_encode($myBookingsUrl, JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP) ?>;
  const POLL_MS = 5000;

  let pollTimer = null;
  let inFlight = false;
  let shownAlertIds = new Set();
  let activeAlertIds = [];
  let knownStatuses = {};

  // Snapshot initial statuses from DOM elements with data-booking-id
  document.querySelectorAll('[data-booking-id][data-booking-status]').forEach((el) => {
    const id = el.getAttribute('data-booking-id');
    const st = el.getAttribute('data-booking-status');
    if (id && st) knownStatuses[id] = st;
  });

  const safeEsc = (v) => (typeof escapeHtml === 'function')
    ? escapeHtml(v)
    : String(v ?? '').replace(/[&<>"']/g, ch => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' })[ch]);

  function badgeHtmlForStatus(status) {
    const map = {
      pending:     ['badge-warning',   'Pending'],
      confirmed:   ['badge-info',      'Confirmed'],
      checked_in:  ['badge-primary',   'Checked In'],
      checked_out: ['badge-secondary', 'Checked Out'],
      cancelled:   ['badge-danger',    'Cancelled'],
      rejected:    ['badge-danger',    'Rejected'],
    };
    const pair = map[status] || ['badge-secondary', status];
    return '<span class="badge ' + pair[0] + '">' + safeEsc(pair[1]) + '</span>';
  }

  function syncDomBookings(bookings) {
    if (!Array.isArray(bookings)) return;
    const currentParams = new URLSearchParams(window.location.search);
    const onPaymentPage = window.location.pathname.endsWith('/payment.php');
    const paymentBookingId = onPaymentPage ? Number(currentParams.get('booking_id') || 0) : 0;

    bookings.forEach((b) => {
      const idStr = String(b.id);
      const prevStatus = knownStatuses[idStr];
      knownStatuses[idStr] = b.status;

      // Update any live rows/cards on dashboard.php, my-bookings.php, booking-detail.php
      document.querySelectorAll('[data-booking-id="' + idStr + '"]').forEach((container) => {
        const oldDomStatus = container.getAttribute('data-booking-status');
        if (oldDomStatus === b.status) return;
        container.setAttribute('data-booking-status', b.status);

        const badgeSlot = container.querySelector('[data-booking-status-slot]');
        if (badgeSlot) {
          let extra = '';
          if ((b.status === 'cancelled' || b.status === 'rejected') && b.cancelled_reason) {
            extra = '<div style="font-size:0.72rem;color:#fca5a5;margin-top:4px;max-width:220px;line-height:1.35;">' + safeEsc(b.cancelled_reason) + '</div>';
          }
          badgeSlot.innerHTML = badgeHtmlForStatus(b.status) + extra;
        }

        if (b.status === 'cancelled' || b.status === 'rejected') {
          container.querySelectorAll('[data-hide-on-cancel]').forEach((el) => {
            el.style.display = 'none';
          });
        }
      });

      // If user is currently on payment.php for a booking that was just cancelled, alert & redirect
      if (paymentBookingId > 0 && Number(b.id) === paymentBookingId && (b.status === 'cancelled' || b.status === 'rejected')) {
        setTimeout(() => {
          window.location.href = MY_BOOKINGS_URL;
        }, 3500);
      }

      // If a visible booking transitioned from active -> cancelled/rejected while open, ensure modal shows even if alert was already read
      if (prevStatus && prevStatus !== 'cancelled' && prevStatus !== 'rejected' && (b.status === 'cancelled' || b.status === 'rejected')) {
        const synthId = 'status_' + idStr + '_' + b.status;
        if (!shownAlertIds.has(synthId)) {
          shownAlertIds.add(synthId);
          showCancelPopup([{
            id: 0,
            title: b.status === 'rejected' ? 'Booking Declined' : 'Booking Cancelled',
            message: 'Booking #' + b.booking_code + ' (' + b.room_name + ', ' + b.check_in_label + ' – ' + b.check_out_label + ') was ' + b.status + '.' + (b.cancelled_reason ? ' Reason: ' + b.cancelled_reason : ''),
            created_at: b.cancelled_at || 'Just now'
          }]);
        }
      }
    });
  }

  function showCancelPopup(alerts) {
    const modal = document.getElementById('mhUserCancelAlertModal');
    const listEl = document.getElementById('mhCancelAlertList');
    if (!modal || !listEl || !alerts.length) return;

    alerts.forEach((a) => {
      if (a.id > 0 && !activeAlertIds.includes(a.id)) {
        activeAlertIds.push(a.id);
      }
    });

    listEl.innerHTML = alerts.map((a) => `
      <div class="mh-cancel-alert-item">
        <div style="display:flex;justify-content:space-between;align-items:center;gap:8px;margin-bottom:4px;">
          <strong style="color:#f87171;font-size:0.9rem;"><i class="fa-solid fa-triangle-exclamation" style="margin-right:5px;"></i>${safeEsc(a.title)}</strong>
          <span style="font-size:0.7rem;color:var(--text-muted);">${safeEsc(a.created_at || '')}</span>
        </div>
        <div style="font-size:0.82rem;color:var(--text-main, #e2e8f0);line-height:1.5;">${safeEsc(a.message)}</div>
      </div>
    `).join('');

    modal.classList.add('open');
  }

  async function markAlertsRead(ids) {
    const clean = ids.filter(n => Number(n) > 0);
    if (!clean.length) return;
    try {
      const body = new URLSearchParams();
      body.set('action', 'mark_read');
      body.set('ids', clean.join(','));
      body.set('csrf_token', CSRF_TOKEN);
      await fetch(POLL_URL, {
        method: 'POST',
        credentials: 'same-origin',
        headers: {
          'Content-Type': 'application/x-www-form-urlencoded',
          'X-CSRF-Token': CSRF_TOKEN,
          'Accept': 'application/json'
        },
        body: body.toString()
      });
    } catch (e) {}
  }

  async function pollUpdates() {
    if (inFlight || document.hidden) return;
    inFlight = true;
    try {
      const res = await fetch(POLL_URL, {
        method: 'GET',
        credentials: 'same-origin',
        cache: 'no-store',
        headers: { 'Accept': 'application/json' }
      });
      if (!res.ok) return;
      const data = await res.json();
      if (!data || !data.ok) return;

      syncDomBookings(data.bookings || []);

      const freshAlerts = (data.unread_alerts || []).filter((a) => !shownAlertIds.has(a.id));
      if (freshAlerts.length > 0) {
        freshAlerts.forEach((a) => shownAlertIds.add(a.id));
        showCancelPopup(freshAlerts);
      }
    } catch (e) {
      // Silent retry on next interval
    } finally {
      inFlight = false;
    }
  }

  const dismissBtn = document.getElementById('mhCancelAlertDismissBtn');
  const bookingsBtn = document.getElementById('mhCancelAlertBookingsBtn');
  const modal = document.getElementById('mhUserCancelAlertModal');

  if (dismissBtn) {
    dismissBtn.addEventListener('click', () => {
      if (modal) modal.classList.remove('open');
      if (activeAlertIds.length) {
        markAlertsRead(activeAlertIds.slice());
        activeAlertIds = [];
      }
    });
  }
  if (bookingsBtn) {
    bookingsBtn.addEventListener('click', () => {
      if (activeAlertIds.length) {
        markAlertsRead(activeAlertIds.slice());
        activeAlertIds = [];
      }
    });
  }

  document.addEventListener('visibilitychange', () => {
    if (!document.hidden) pollUpdates();
  });

  // Initial check shortly after page load, then periodic polling
  setTimeout(pollUpdates, 1200);
  pollTimer = setInterval(pollUpdates, POLL_MS);
})();
</script>
        <?php
    }
}
