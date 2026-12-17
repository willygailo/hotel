<?php
// ============================================================
// MARVELOUS HOTEL — Public (No-Login) Room Bookings Modal
// frontend/components/room-bookings-modal.php
// Shows who booked each room & their booked stay dates (with year)
// without requiring login and WITHOUT exposing Booking IDs or PII.
// ============================================================

if (!function_exists('renderPublicRoomBookingsModal')) {
    function renderPublicRoomBookingsModal(array $rooms, array $allBookingsMap): void
    {
        $publicRoomsPayload = [];
        foreach ($rooms as $rm) {
            $rid = (int)$rm['id'];
            $rawBookings = $allBookingsMap[$rid] ?? [];
            $publicRoomsPayload[$rid] = [
                'id'          => $rid,
                'name'        => (string)($rm['name'] ?? 'Room'),
                'room_number' => (string)($rm['room_number'] ?? ''),
                'type_name'   => (string)($rm['type_name'] ?? 'Room'),
                'floor'       => (int)($rm['floor'] ?? 1),
                'capacity'    => (int)($rm['capacity'] ?? 1),
                'bookings'    => formatPublicRoomBookings($rawBookings),
            ];
        }
        ?>
<style>
  .public-bookers-backdrop {
    display: none;
    position: fixed;
    inset: 0;
    background: rgba(5, 10, 26, 0.82);
    backdrop-filter: blur(6px);
    -webkit-backdrop-filter: blur(6px);
    z-index: 10040;
    align-items: center;
    justify-content: center;
    padding: 18px;
  }
  .public-bookers-backdrop.open {
    display: flex;
  }
  .public-bookers-card {
    width: 100%;
    max-width: 560px;
    max-height: 88vh;
    display: flex;
    flex-direction: column;
    background: var(--navy-card, #11183b);
    border: 1px solid rgba(201, 168, 76, 0.38);
    border-radius: 18px;
    box-shadow: 0 24px 60px rgba(0, 0, 0, 0.55);
    overflow: hidden;
    animation: pbModalIn 0.22s ease;
  }
  @keyframes pbModalIn {
    from { opacity: 0; transform: translateY(14px) scale(0.98); }
    to   { opacity: 1; transform: translateY(0) scale(1); }
  }
  .public-bookers-header {
    padding: 18px 22px;
    border-bottom: 1px solid var(--border, rgba(255,255,255,0.08));
    display: flex;
    align-items: center;
    justify-content: space-between;
    gap: 12px;
  }
  .public-bookers-body {
    padding: 18px 22px;
    overflow-y: auto;
    display: flex;
    flex-direction: column;
    gap: 12px;
  }
  .public-booker-item {
    background: rgba(255, 255, 255, 0.03);
    border: 1px solid var(--border, rgba(255,255,255,0.1));
    border-radius: 12px;
    padding: 14px 16px;
    display: flex;
    align-items: flex-start;
    gap: 14px;
  }
  [data-theme="light"] .public-bookers-card {
    background: #ffffff;
    border-color: rgba(184, 146, 58, 0.4);
  }
  [data-theme="light"] .public-booker-item {
    background: #f8f6f1;
    border-color: rgba(15, 23, 42, 0.1);
  }
  .public-booker-avatar {
    width: 42px;
    height: 42px;
    border-radius: 12px;
    background: linear-gradient(135deg, rgba(201, 168, 76, 0.28), rgba(78, 154, 241, 0.24));
    border: 1px solid rgba(201, 168, 76, 0.45);
    color: var(--gold, #c9a84c);
    font-weight: 800;
    font-size: 1rem;
    display: flex;
    align-items: center;
    justify-content: center;
    flex-shrink: 0;
  }
  .public-booker-dates {
    display: grid;
    grid-template-columns: 1fr 1fr;
    gap: 8px;
    margin-top: 10px;
  }
  .public-booker-date-box {
    background: rgba(0, 0, 0, 0.2);
    border: 1px solid rgba(255, 255, 255, 0.07);
    border-radius: 8px;
    padding: 8px 10px;
  }
  [data-theme="light"] .public-booker-date-box {
    background: #ffffff;
    border-color: rgba(15, 23, 42, 0.1);
  }
  .public-bookers-footer {
    padding: 14px 22px;
    border-top: 1px solid var(--border, rgba(255,255,255,0.08));
    display: flex;
    align-items: center;
    justify-content: space-between;
    gap: 10px;
    flex-wrap: wrap;
  }
  @media (max-width: 480px) {
    .public-booker-dates {
      grid-template-columns: 1fr;
    }
  }
</style>

<div id="publicRoomBookersModal" class="public-bookers-backdrop" role="dialog" aria-modal="true" aria-labelledby="pbModalRoomTitle" onclick="closeRoomBookersModal(event)">
  <div class="public-bookers-card" onclick="event.stopPropagation()">
    <div class="public-bookers-header">
      <div style="display:flex;align-items:center;gap:12px;min-width:0;">
        <div style="width:40px;height:40px;border-radius:11px;background:rgba(201,168,76,0.16);border:1px solid rgba(201,168,76,0.4);color:var(--gold);display:flex;align-items:center;justify-content:center;font-size:1.1rem;flex-shrink:0;">
          <i class="fa-solid fa-calendar-days"></i>
        </div>
        <div style="min-width:0;">
          <h3 id="pbModalRoomTitle" style="margin:0;font-family:var(--font-serif);font-size:1.2rem;color:var(--text-main, #fff);line-height:1.25;">Room Bookings</h3>
          <div id="pbModalRoomMeta" style="font-size:0.78rem;color:var(--text-muted);margin-top:2px;">Active &amp; Upcoming Stay Schedule</div>
        </div>
      </div>
      <button type="button" class="btn btn-ghost btn-sm" onclick="closeRoomBookersModal()" aria-label="Close bookings viewer" style="font-size:1.25rem;padding:4px 9px;">&times;</button>
    </div>

    <div class="public-bookers-body" id="pbModalBody">
      <!-- Populated via JS -->
    </div>

    <div class="public-bookers-footer">
      <span style="font-size:0.74rem;color:var(--text-muted);">
        <i class="fa-solid fa-shield-halved" style="color:var(--gold);margin-right:4px;"></i>
        Booking IDs &amp; private contact details are hidden for guest privacy.
      </span>
      <button type="button" class="btn btn-ghost btn-sm" onclick="closeRoomBookersModal()">Close</button>
    </div>
  </div>
</div>

<script>
window.PUBLIC_ROOM_BOOKINGS = <?= json_encode($publicRoomsPayload, JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP) ?>;

function openRoomBookersModal(roomId) {
  const modal = document.getElementById('publicRoomBookersModal');
  const titleEl = document.getElementById('pbModalRoomTitle');
  const metaEl = document.getElementById('pbModalRoomMeta');
  const bodyEl = document.getElementById('pbModalBody');
  if (!modal || !bodyEl) return;

  const safeEsc = (v) => (typeof escapeHtml === 'function')
    ? escapeHtml(v)
    : String(v ?? '').replace(/[&<>"']/g, ch => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' })[ch]);

  const data = (window.PUBLIC_ROOM_BOOKINGS && (window.PUBLIC_ROOM_BOOKINGS[String(roomId)] || window.PUBLIC_ROOM_BOOKINGS[Number(roomId)])) || null;
  if (!data) return;

  const list = Array.isArray(data.bookings) ? data.bookings : [];
  if (titleEl) {
    titleEl.textContent = data.name;
  }
  if (metaEl) {
    metaEl.textContent = `Room #${data.room_number} · ${data.type_name} · Floor ${data.floor} · ${list.length} active booking${list.length === 1 ? '' : 's'}`;
  }

  if (list.length === 0) {
    bodyEl.innerHTML = `
      <div style="text-align:center;padding:28px 16px;">
        <div style="width:54px;height:54px;border-radius:50%;background:rgba(34,197,94,0.14);border:1px solid rgba(34,197,94,0.4);color:#22c55e;display:inline-flex;align-items:center;justify-content:center;font-size:1.45rem;margin-bottom:12px;">
          <i class="fa-solid fa-circle-check"></i>
        </div>
        <div style="font-weight:700;font-size:1rem;color:var(--text-main, #fff);margin-bottom:4px;">No Active Bookings Yet</div>
        <div style="font-size:0.84rem;color:var(--text-muted);line-height:1.5;">
          This room currently has no reserved dates. All upcoming dates are open for booking!
        </div>
      </div>
    `;
  } else {
    const statusColors = {
      checked_in: 'background:rgba(59,130,246,0.18);color:#60a5fa;border:1px solid rgba(59,130,246,0.38);',
      confirmed:  'background:rgba(34,197,94,0.16);color:#4ade80;border:1px solid rgba(34,197,94,0.38);',
      pending:    'background:rgba(234,179,8,0.16);color:#facc15;border:1px solid rgba(234,179,8,0.38);'
    };

    bodyEl.innerHTML = list.map((b) => {
      const name = String(b.guest_name || 'Hotel Guest').trim();
      const initials = name.split(/\s+/).filter(Boolean).slice(0, 2).map(p => p.charAt(0).toUpperCase()).join('') || 'G';
      const badgeStyle = statusColors[b.status] || statusColors.pending;
      const nights = Number(b.nights || 1);
      return `
        <div class="public-booker-item">
          <div class="public-booker-avatar">${safeEsc(initials)}</div>
          <div style="flex:1;min-width:0;">
            <div style="display:flex;align-items:center;justify-content:space-between;gap:8px;flex-wrap:wrap;">
              <div style="font-weight:700;font-size:0.95rem;color:var(--text-main, #fff);">
                <i class="fa-solid fa-user" style="color:var(--gold);font-size:0.78rem;margin-right:5px;"></i>${safeEsc(name)}
              </div>
              <span class="badge" style="${badgeStyle}font-size:0.68rem;padding:2px 8px;">${safeEsc(b.status_label || b.status)}</span>
            </div>
            <div class="public-booker-dates">
              <div class="public-booker-date-box">
                <div style="font-size:0.66rem;text-transform:uppercase;letter-spacing:0.5px;color:var(--text-muted);font-weight:600;">Start / Check-in</div>
                <div style="font-size:0.86rem;font-weight:700;color:var(--text-main, #fff);margin-top:2px;">
                  <i class="fa-regular fa-calendar-check" style="color:#4ade80;margin-right:4px;"></i>${safeEsc(b.check_in_label || b.check_in)}
                </div>
              </div>
              <div class="public-booker-date-box">
                <div style="font-size:0.66rem;text-transform:uppercase;letter-spacing:0.5px;color:var(--text-muted);font-weight:600;">End Booking / Check-out</div>
                <div style="font-size:0.86rem;font-weight:700;color:var(--text-main, #fff);margin-top:2px;">
                  <i class="fa-regular fa-calendar-xmark" style="color:#f87171;margin-right:4px;"></i>${safeEsc(b.check_out_label || b.check_out)}
                </div>
              </div>
            </div>
            <div style="font-size:0.74rem;color:var(--text-muted);margin-top:8px;">
              <i class="fa-solid fa-moon" style="color:var(--gold);margin-right:4px;"></i>${nights} ${nights === 1 ? 'Night' : 'Nights'} Stay
            </div>
          </div>
        </div>
      `;
    }).join('');
  }

  modal.classList.add('open');
}

function closeRoomBookersModal(e) {
  const modal = document.getElementById('publicRoomBookersModal');
  if (modal) modal.classList.remove('open');
}

document.addEventListener('keydown', function (e) {
  if (e.key === 'Escape') {
    closeRoomBookersModal();
  }
});
</script>
        <?php
    }
}
