<?php
require_once __DIR__ . '/../../backend/core/config.php';
require_once __DIR__ . '/../../backend/core/db.php';
require_once __DIR__ . '/../../backend/core/session.php';
require_once __DIR__ . '/../../backend/core/functions.php';

requireRole('user');
releaseReadOnlySession();

throttleStaleBookingSweep(24, 15);

$recommendations = [];
$matchResult = null;
$searched = false;
$budget = 0.0;
$guests = 1;
$preference = 'any';
$checkIn = '';
$checkOut = '';
$nights = 1;
$dateError = '';
$minRoomRate = (float)(dbRow("SELECT MIN(price_per_night) AS min_rate FROM rooms WHERE status != 'maintenance'")['min_rate'] ?? 350.0);

function renderAmenityTag(string $amenity): string {
    $icon = 'fa-circle-check';
    $lower = strtolower($amenity);
    if (strpos($lower, 'wifi') !== false) $icon = 'fa-wifi';
    elseif (strpos($lower, 'air') !== false || strpos($lower, 'ac') !== false) $icon = 'fa-snowflake';
    elseif (strpos($lower, 'tv') !== false) $icon = 'fa-tv';
    elseif (strpos($lower, 'shower') !== false || strpos($lower, 'bath') !== false) $icon = 'fa-shower';
    elseif (strpos($lower, 'lock') !== false) $icon = 'fa-lock';
    elseif (strpos($lower, 'ref') !== false) $icon = 'fa-box-archive';
    elseif (strpos($lower, 'desk') !== false) $icon = 'fa-laptop';
    return '<span class="room-amenity-tag"><i class="fa-solid ' . $icon . '"></i> ' . htmlspecialchars($amenity) . '</span>';
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $token = $_POST[CSRF_TOKEN_NAME] ?? '';
    if (verifyCsrfToken($token)) {
        $searched = true;
        $budget = max(0.0, (float)($_POST['budget'] ?? 0));
        $guests = max(1, (int)($_POST['guests'] ?? 1));
        $preference = $_POST['preference'] ?? 'any';
        $checkIn = trim($_POST['check_in'] ?? '');
        $checkOut = trim($_POST['check_out'] ?? '');

        $hasDates = ($checkIn !== '' || $checkOut !== '');
        if ($hasDates) {
            if ($checkIn === '' || $checkOut === '') {
                $dateError = 'Please select both Check-in and Check-out dates to filter availability.';
            } elseif ($checkIn < date('Y-m-d')) {
                $dateError = 'Check-in date cannot be in the past.';
            } elseif ($checkIn >= $checkOut) {
                $dateError = 'Check-out date must be after the Check-in date.';
            }
        }

        if ($dateError === '') {
            if ($checkIn !== '' && $checkOut !== '') {
                $nights = max(1, (int)((strtotime($checkOut) - strtotime($checkIn)) / 86400));
            }

            $candidates = dbRows("
                SELECT r.*, rt.name AS type_name
                FROM rooms r
                JOIN room_types rt ON r.room_type_id = rt.id
                WHERE r.status != 'maintenance'
                ORDER BY CASE WHEN r.status = 'available' THEN 0 ELSE 1 END ASC, r.price_per_night ASC
            ");

            if ($checkIn !== '' && $checkOut !== '') {
                $candidates = array_values(array_filter($candidates, fn($rm) => isRoomAvailable((int)$rm['id'], $checkIn, $checkOut)));
            }

            $matchResult = evaluateBudgetRoomMatch($candidates, $budget, $guests, $preference, $nights);
            $recommendations = $matchResult['rooms'] ?? [];
            auditLog('Used AI Room Recommendation', 'AI Module', "Preference: $preference, Budget: $budget, Guests: $guests, Dates: {$checkIn}-{$checkOut}, Status: " . ($matchResult['status'] ?? 'ok'));
        }
    }
} else {
    // Initial display: show top curated rooms so the page is never blank
    $recommendations = dbRows("
        SELECT r.*, rt.name as type_name 
        FROM rooms r 
        JOIN room_types rt ON r.room_type_id = rt.id 
        WHERE r.status = 'available' 
        ORDER BY r.price_per_night ASC 
        LIMIT 6
    ");
}

$unreadNotifs = unreadNotifCount(currentUserId());
?>
<!DOCTYPE html>
<html lang="en">
<head>
  <meta charset="UTF-8">
  <meta name="viewport" content="width=device-width, initial-scale=1.0">
  <title>AI Room Recommendation — Marvelous Hotel</title>
  <?php require_once __DIR__ . '/../components/page-head.php'; renderPerformanceHeadLinks(true); ?>
  <link rel="stylesheet" href="<?= h(assetUrl('css/base.css')) ?>">
  <link rel="stylesheet" href="<?= h(assetUrl('css/user.css')) ?>">
</head>
<body style="background:var(--navy);">

<div class="dashboard-layout">
  <?php 
    require_once __DIR__ . '/../components/sidebar.php';
    renderSidebar('user'); 
  ?>

  <main class="dashboard-main">
    <header class="topbar">
      <div style="display:flex;align-items:center;gap:12px;">
        <button class="user-mobile-toggle" data-sidebar-toggle><i class="fa-solid fa-bars"></i></button>
        <div class="topbar-title">Smart AI Room Matcher</div>
      </div>
      <div class="topbar-actions">
        <a href="notifications.php" class="topbar-notif" title="Notifications">
          <i class="fa-solid fa-bell"></i>
          <?php if ($unreadNotifs > 0): ?>
            <span class="badge-dot"></span>
          <?php endif; ?>
        </a>
      </div>
    </header>

    <div class="page-content">
      <div class="page-header" style="display:flex;align-items:flex-start;justify-content:space-between;flex-wrap:wrap;gap:12px;">
        <div>
          <h1 class="page-header-title">Smart AI Room Matcher ✨</h1>
          <div class="page-header-sub">Let our intelligent matcher suggest the optimal room or dormitory bed for your budget and group size.</div>
        </div>
        <div style="display:flex;align-items:center;gap:8px;">
          <span class="badge" style="background:rgba(212,175,55,0.15);color:var(--gold);border:1px solid rgba(212,175,55,0.3);padding:6px 12px;font-size:0.8rem;">
            <i class="fa-solid fa-wand-magic-sparkles"></i> AI Recommender v2
          </span>
        </div>
      </div>

      <!-- AI Questionnaire Form -->
      <div class="glass-card" style="padding:28px;margin-bottom:32px;border:1px solid rgba(212,175,55,0.22);background:rgba(21,31,56,0.75);">
        <form action="" method="POST" style="display:grid;grid-template-columns:repeat(auto-fit, minmax(210px, 1fr));gap:18px;align-items:flex-end;">
          <?= csrfField() ?>
          <div class="form-group" style="margin-bottom:0;">
            <label class="form-label" style="display:flex;align-items:center;justify-content:space-between;gap:6px;font-size:0.85rem;">
              <span style="display:inline-flex;align-items:center;gap:6px;"><i class="fa-solid fa-peso-sign" style="color:var(--gold);"></i> Budget Limit (₱ / Night)</span>
              <small style="color:var(--text-muted);font-weight:400;">Min: ₱<?= number_format($minRoomRate, 0) ?></small>
            </label>
            <input type="number" id="ai_budget_input" name="budget" class="form-control" min="0" step="50" placeholder="e.g. 1500 (Leave empty for any)" value="<?= $budget > 0 ? h($budget) : '' ?>">
          </div>

          <div class="form-group" style="margin-bottom:0;">
            <label class="form-label" style="display:flex;align-items:center;gap:6px;font-size:0.85rem;">
              <i class="fa-solid fa-users" style="color:var(--gold);"></i>
              Number of Pax (Persons)
            </label>
            <input type="number" name="guests" class="form-control" value="<?= h($guests) ?>" min="1" max="10" required>
          </div>

          <div class="form-group" style="margin-bottom:0;">
            <label class="form-label" style="display:flex;align-items:center;gap:6px;font-size:0.85rem;">
              <i class="fa-solid fa-calendar-check" style="color:var(--gold);"></i>
              Check-in Date <small style="color:var(--text-muted);">(optional)</small>
            </label>
            <input type="date" name="check_in" class="form-control" min="<?= date('Y-m-d') ?>" value="<?= h($checkIn) ?>">
          </div>

          <div class="form-group" style="margin-bottom:0;">
            <label class="form-label" style="display:flex;align-items:center;gap:6px;font-size:0.85rem;">
              <i class="fa-solid fa-calendar-day" style="color:var(--gold);"></i>
              Check-out Date <small style="color:var(--text-muted);">(optional)</small>
            </label>
            <input type="date" name="check_out" class="form-control" min="<?= date('Y-m-d', strtotime('+1 day')) ?>" value="<?= h($checkOut) ?>">
          </div>

          <div class="form-group" style="margin-bottom:0;">
            <label class="form-label" style="display:flex;align-items:center;gap:6px;font-size:0.85rem;">
              <i class="fa-solid fa-sliders" style="color:var(--gold);"></i>
              Stay Preference
            </label>
            <select name="preference" class="form-control" style="cursor:pointer;">
              <option value="any" <?= $preference === 'any' ? 'selected' : '' ?>>⚖️ Balanced (Best Overall Value)</option>
              <option value="budget" <?= $preference === 'budget' ? 'selected' : '' ?>>🎒 Budget &amp; Dormitory Beds (₱350+)</option>
              <option value="luxury" <?= $preference === 'luxury' ? 'selected' : '' ?>>👑 Deluxe &amp; Family Suites</option>
            </select>
          </div>

          <div>
            <button type="submit" class="btn btn-gold btn-block" style="height:46px;display:flex;align-items:center;justify-content:center;gap:8px;font-weight:700;">
              <i class="fa-solid fa-wand-magic-sparkles"></i> Find My Room
            </button>
          </div>
        </form>
        <?php if ($dateError !== ''): ?>
          <div class="flash-message flash-error" style="margin-top:14px;margin-bottom:0;"><i class="fa-solid fa-circle-exclamation"></i><span><?= h($dateError) ?></span></div>
        <?php endif; ?>
        <div style="display:flex;align-items:center;flex-wrap:wrap;gap:8px;margin-top:14px;padding-top:12px;border-top:1px solid rgba(255,255,255,0.08);">
          <span style="font-size:0.76rem;color:var(--text-muted);margin-right:4px;">Quick Budget:</span>
          <?php foreach ([350, 500, 800, 1500, 2500] as $presetAmt): ?>
            <button type="button" onclick="setAiBudgetPreset(<?= $presetAmt ?>)" style="background:rgba(255,255,255,0.05);border:1px solid rgba(212,175,55,0.25);color:#e2e8f0;border-radius:999px;padding:3px 11px;font-size:0.75rem;cursor:pointer;">
              ₱<?= number_format($presetAmt, 0) ?>
            </button>
          <?php endforeach; ?>
        </div>
      </div>

      <?php if ($searched && $dateError === '' && is_array($matchResult)): ?>
        <?php
          $mStatus = $matchResult['status'] ?? 'within_budget';
          $mCeiling = $matchResult['ceiling_room'] ?? null;
          $mNext = $matchResult['next_tier_room'] ?? null;
          $mCheapest = $matchResult['cheapest_room'] ?? null;
          $mShortfall = (float)($matchResult['shortfall'] ?? 0);
          $mMultiDorm = $matchResult['multi_dorm_option'] ?? null;
        ?>
        <?php if ($mStatus === 'short_budget' && $mCheapest): ?>
          <div class="glass-card" style="padding:18px 22px;margin-bottom:22px;border:1px solid rgba(233,69,96,0.45);border-left:4px solid #e94560;background:rgba(233,69,96,0.08);display:flex;align-items:flex-start;gap:14px;">
            <i class="fa-solid fa-triangle-exclamation" style="color:#f87171;font-size:1.35rem;margin-top:2px;"></i>
            <div style="font-size:0.92rem;color:#f1f5f9;line-height:1.55;">
              <strong style="color:#fda4af;">Budget Shortfall — Hanggang <?= formatCurrency($budget) ?> lang ang budget mo:</strong>
              Walang available na kwarto o dorm bed na <?= formatCurrency($budget) ?>/night pababa para sa <?= (int)$guests ?> pax.
              Ang pinakamura at pinakamalapit na option na kaya ng system ay
              <strong><?= h($mCheapest['name']) ?></strong> (<strong><?= formatCurrency((float)$mCheapest['price_per_night']) ?>/night</strong>) —
              kulang lang ng <strong style="color:#fda4af;"><?= formatCurrency($mShortfall) ?></strong>.
              <?php if ($guests > 1 && is_array($mMultiDorm) && !empty($mMultiDorm['room'])): ?>
                <div style="margin-top:6px;font-size:0.84rem;color:#cbd5e1;">
                  <i class="fa-solid fa-bed" style="color:var(--gold);"></i>
                  <strong>Dormitory Alternative:</strong> <?= (int)$mMultiDorm['beds_needed'] ?> Dormitory Beds =
                  <strong><?= formatCurrency((float)$mMultiDorm['total_per_night']) ?>/night</strong>
                  <?= $mMultiDorm['affordable'] ? '(pasok sa budget mo!)' : '(short by <strong>' . formatCurrency((float)$mMultiDorm['shortfall']) . '</strong>)' ?>.
                </div>
              <?php endif; ?>
            </div>
          </div>
        <?php elseif ($mStatus === 'preference_short' && $mCeiling): ?>
          <div class="glass-card" style="padding:18px 22px;margin-bottom:22px;border:1px solid rgba(243,156,18,0.45);border-left:4px solid #f39c12;background:rgba(243,156,18,0.08);display:flex;align-items:flex-start;gap:14px;">
            <i class="fa-solid fa-circle-info" style="color:#fbbf24;font-size:1.35rem;margin-top:2px;"></i>
            <div style="font-size:0.92rem;color:#f1f5f9;line-height:1.55;">
              <strong style="color:#fcd34d;">Short for Deluxe &amp; Suites — Hanggang <?= h($mCeiling['name']) ?> (<?= formatCurrency((float)$mCeiling['price_per_night']) ?>) lang ang abot ng <?= formatCurrency($budget) ?> budget mo.</strong>
              <?php if ($mNext): ?>
                Para sa pinakamalapit na Deluxe/Suite option (<strong><?= h($mNext['name']) ?></strong> at <?= formatCurrency((float)$mNext['price_per_night']) ?>/night), kulang pa ng <strong><?= formatCurrency((float)$mNext['_shortfall']) ?></strong>.
              <?php endif; ?>
            </div>
          </div>
        <?php elseif ($mStatus === 'pax_exceeded' && !empty($recommendations)): ?>
          <div class="glass-card" style="padding:18px 22px;margin-bottom:22px;border:1px solid rgba(243,156,18,0.45);border-left:4px solid #f39c12;background:rgba(243,156,18,0.08);display:flex;align-items:flex-start;gap:14px;">
            <i class="fa-solid fa-users-viewfinder" style="color:#fbbf24;font-size:1.35rem;margin-top:2px;"></i>
            <div style="font-size:0.92rem;color:#f1f5f9;line-height:1.55;">
              <strong>Group Size Notice (<?= (int)$guests ?> pax):</strong> Walang single room na may capacity para sa <?= (int)$guests ?> katao nang sabay (max single room ay 4 pax). Narito ang pinakamalaking rooms o multiple dormitory beds (<?= (int)$guests ?> beds ≈ <?= is_array($mMultiDorm) ? formatCurrency((float)$mMultiDorm['total_per_night']) . '/night' : 'contact frontdesk' ?>).
            </div>
          </div>
        <?php elseif ($mStatus === 'within_budget' && $mCeiling): ?>
          <?php $topRec = $recommendations[0]; ?>
          <div class="glass-card" style="padding:16px 20px;margin-bottom:22px;border-left:4px solid var(--gold);display:flex;align-items:flex-start;gap:12px;">
            <i class="fa-solid fa-robot" style="color:var(--gold);font-size:1.3rem;margin-top:2px;"></i>
            <div style="font-size:0.9rem;color:#e2e8f0;line-height:1.5;">
              <strong>Marvi's Top Match:</strong> <strong><?= h($topRec['name']) ?></strong> (<?= formatCurrency((float)$topRec['price_per_night']) ?>/night, max <?= (int)$topRec['capacity'] ?> pax)
              <?php if ($budget > 0 && $budget >= (float)$topRec['price_per_night']): ?>
                — saves you <strong><?= formatCurrency($budget - (float)$topRec['price_per_night']) ?></strong> under your ₱<?= number_format($budget, 0) ?> budget.
              <?php endif; ?>
              <div style="margin-top:4px;font-size:0.83rem;color:#cbd5e1;">
                <span style="color:var(--gold);font-weight:600;">Budget Ceiling:</span> Hanggang <strong><?= h($mCeiling['name']) ?> (<?= formatCurrency((float)$mCeiling['price_per_night']) ?>/night)</strong> lang ang kaya ng ₱<?= number_format($budget, 0) ?> budget mo.
                <?php if ($mNext): ?>
                  Next higher tier: <strong><?= h($mNext['name']) ?></strong> (<?= formatCurrency((float)$mNext['price_per_night']) ?>/night — add <strong><?= formatCurrency((float)$mNext['_shortfall']) ?></strong>).
                <?php endif; ?>
              </div>
            </div>
          </div>
        <?php elseif ($mStatus === 'no_availability'): ?>
          <div class="glass-card" style="padding:16px 20px;margin-bottom:22px;border-left:4px solid #e94560;background:rgba(233,69,96,0.08);display:flex;align-items:center;gap:12px;">
            <i class="fa-solid fa-calendar-xmark" style="color:#f87171;font-size:1.3rem;"></i>
            <div style="font-size:0.9rem;color:#f1f5f9;">
              <strong>Fully Booked on Selected Dates:</strong> Lahat ng kwarto ay may active booking mula <?= h($checkIn) ?> hanggang <?= h($checkOut) ?>. Subukan ang ibang dates.
            </div>
          </div>
        <?php endif; ?>
      <?php endif; ?>

      <!-- Recommendation Results Section -->
      <div style="display:flex;align-items:center;justify-content:space-between;margin-bottom:18px;">
        <h2 style="font-family:var(--font-serif);font-size:1.35rem;color:#fff;margin:0;display:flex;align-items:center;gap:8px;">
          <span><?= $searched ? (($matchResult['status'] ?? '') === 'short_budget' ? 'Closest Options (Budget Shortfall)' : 'AI Suggestions for You') : 'Top Curated AI Recommendations' ?></span>
          <span style="font-size:0.82rem;font-family:var(--font-sans);font-weight:400;color:var(--text-muted);">(<?= count($recommendations) ?> found)</span>
        </h2>
        <?php if ($searched): ?>
          <a href="ai-recommend.php" style="font-size:0.82rem;color:var(--gold);text-decoration:none;display:flex;align-items:center;gap:5px;">
            <i class="fa-solid fa-rotate-left"></i> Reset Filter
          </a>
        <?php endif; ?>
      </div>

      <div class="rooms-grid">
        <?php if (empty($recommendations)): ?>
          <div class="empty-state" style="grid-column:1/-1;padding:48px;text-align:center;background:var(--navy-card);border:1px solid var(--border);border-radius:var(--radius-lg);">
            <div class="empty-state-icon" style="font-size:2.8rem;color:var(--gold);margin-bottom:12px;">
              <i class="fa-solid fa-robot"></i>
            </div>
            <div class="empty-state-title" style="font-size:1.2rem;font-weight:700;color:#fff;margin-bottom:6px;">No rooms matched your criteria</div>
            <div class="empty-state-desc" style="color:var(--text-muted);font-size:0.88rem;max-width:440px;margin:0 auto 20px;">
              Try raising your budget limit or adjusting your pax count to see more recommendations.
            </div>
            <a href="ai-recommend.php" class="btn btn-gold btn-sm">
              <i class="fa-solid fa-rotate-left"></i> View All Available Rooms
            </a>
          </div>
        <?php else: ?>
          <?php foreach ($recommendations as $index => $rec): 
              $amenitiesList = json_decode($rec['amenities'] ?? '[]', true) ?: [];
              $isShortCard = !empty($rec['_is_short']);
              $shortfallAmt = (float)($rec['_shortfall'] ?? 0);
              $isOccupiedNow = ($checkIn === '' && $checkOut === '' && strtolower((string)($rec['status'] ?? 'available')) !== 'available');
              if ($isShortCard) {
                  $matchBadge = '⚠️ Short by ' . formatCurrency($shortfallAmt);
                  $badgeClass = 'badge-rejected';
              } elseif ($index === 0) {
                  $matchBadge = '✨ AI Top Match';
                  $badgeClass = 'badge-gold';
              } elseif ((float)$rec['price_per_night'] <= 500) {
                  $matchBadge = '💡 Best Budget Pick';
                  $badgeClass = 'badge-gold';
              } else {
                  $matchBadge = '⭐ Recommended';
                  $badgeClass = 'badge-gold';
              }
          ?>
            <div class="room-card">
              <div class="room-card-img">
                <img src="<?= roomThumbUrl($rec['thumbnail']) ?>" alt="<?= h($rec['name']) ?>" loading="lazy" decoding="async" onerror="this.src='../frontend/assets/images/rooms/default-room.jpg'">
                <div class="room-card-badge" style="display:flex;gap:6px;flex-wrap:wrap;">
                  <span class="badge <?= $badgeClass ?>" style="font-size:0.74rem;padding:4px 9px;font-weight:700;box-shadow:0 4px 10px rgba(0,0,0,0.6);">
                    <?= $matchBadge ?>
                  </span>
                  <?php if ($isOccupiedNow): ?>
                    <span class="badge badge-occupied" style="font-size:0.7rem;padding:4px 8px;font-weight:600;box-shadow:0 4px 10px rgba(0,0,0,0.6);">
                      Currently <?= h(ucfirst((string)$rec['status'])) ?>
                    </span>
                  <?php endif; ?>
                </div>
              </div>

              <div class="room-card-body">
                <div style="display:flex;justify-content:space-between;align-items:center;margin-bottom:6px;">
                  <span style="font-size:0.75rem;color:var(--gold);text-transform:uppercase;font-weight:700;letter-spacing:0.5px;">
                    <?= h($rec['type_name'] ?? ($rec['is_dorm'] ? 'Dormitory' : 'Room')) ?>
                  </span>
                  <span style="font-size:0.75rem;color:var(--text-muted);display:flex;align-items:center;gap:4px;">
                    <i class="fa-solid fa-users"></i> Max <?= $rec['capacity'] ?> Pax
                  </span>
                </div>

                <h3 class="room-card-name"><?= h($rec['name']) ?></h3>

                <?php if (!empty($amenitiesList)): ?>
                  <div class="room-amenity-tags">
                    <?php foreach (array_slice($amenitiesList, 0, 3) as $am): ?>
                      <?= renderAmenityTag($am) ?>
                    <?php endforeach; ?>
                  </div>
                <?php endif; ?>

                <div class="room-card-footer">
                  <div>
                    <div class="room-price-main"><?= formatCurrency($rec['price_per_night']) ?></div>
                    <div class="room-price-sub"><?= $rec['is_dorm'] ? 'per bed / night' : 'per night' ?></div>
                    <?php if ($isShortCard && $budget > 0): ?>
                      <div style="font-size:0.72rem;color:#fda4af;margin-top:2px;">
                        Budget: <?= formatCurrency($budget) ?> · Need +<?= formatCurrency($shortfallAmt) ?>
                      </div>
                    <?php elseif ($nights > 1): ?>
                      <div style="font-size:0.72rem;color:var(--text-muted);margin-top:2px;">
                        <?= (int)$nights ?> nights est.: <?= formatCurrency((float)$rec['price_per_night'] * $nights) ?>
                      </div>
                    <?php endif; ?>
                  </div>
                  <?php
                    $bookHref = 'booking.php?room_id=' . (int)$rec['id'];
                    if ($checkIn !== '' && $checkOut !== '') {
                        $bookHref .= '&check_in=' . urlencode($checkIn) . '&check_out=' . urlencode($checkOut);
                    }
                  ?>
                  <a href="<?= $bookHref ?>" class="btn btn-gold btn-sm" style="display:inline-flex;align-items:center;gap:6px;padding:8px 14px;">
                    <span>Book Now</span>
                    <i class="fa-solid fa-arrow-right" style="font-size:0.72rem;"></i>
                  </a>
                </div>
              </div>
            </div>
          <?php endforeach; ?>
        <?php endif; ?>
      </div>

    </div>
  </main>
</div>

<script defer src="<?= h(assetUrl('js/core.js')) ?>"></script>
<script defer src="<?= h(assetUrl('js/user.js')) ?>"></script>
<script>
function setAiBudgetPreset(amount) {
  const input = document.getElementById('ai_budget_input');
  if (input) {
    input.value = amount;
    input.focus();
  }
}
</script>
<?php require_once __DIR__ . '/../components/ai-chatbot.php'; ?>
</body>
</html>
