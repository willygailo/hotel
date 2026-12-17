<?php
// ============================================================
// MARVELOUS HOTEL — Live User Booking & Cancellation Updates
// backend/endpoints/user-booking-updates.php
// Accessed cleanly via /user/check-booking-status.php
// Strictly scoped to the authenticated logged-in user only.
// ============================================================

require_once __DIR__ . '/../core/config.php';
require_once __DIR__ . '/../core/db.php';
require_once __DIR__ . '/../core/session.php';
require_once __DIR__ . '/../core/functions.php';

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');

if (!isLoggedIn() || !isUser()) {
    releaseSessionLock();
    http_response_code(401);
    echo json_encode(['ok' => false, 'error' => 'Authentication required.']);
    exit;
}

$userId = (int)currentUserId();

// Handle POST: mark cancellation/alert notifications as read
if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
    $token = $_POST[CSRF_TOKEN_NAME] ?? ($_SERVER['HTTP_X_CSRF_TOKEN'] ?? '');
    if (!verifyCsrfToken((string)$token)) {
        releaseSessionLock();
        http_response_code(403);
        echo json_encode(['ok' => false, 'error' => 'Invalid security token.']);
        exit;
    }
    releaseSessionLock();

    $action = trim((string)($_POST['action'] ?? ''));
    if ($action === 'mark_read') {
        $rawIds = trim((string)($_POST['ids'] ?? ''));
        $ids = array_values(array_filter(array_map('intval', explode(',', $rawIds)), static fn($v) => $v > 0));
        if (!empty($ids)) {
            $placeholders = implode(',', array_fill(0, count($ids), '?'));
            $params = array_merge([$userId], $ids);
            dbExec("UPDATE notifications SET is_read = 1 WHERE user_id = ? AND id IN ({$placeholders})", $params);
        }
        echo json_encode(['ok' => true]);
        exit;
    }

    echo json_encode(['ok' => false, 'error' => 'Unknown action.']);
    exit;
}

// Release PHP session lock immediately on GET so concurrent requests never block
releaseSessionLock();

try {
    $bookingRows = dbRows("
        SELECT b.id, b.booking_code, b.status, b.check_in, b.check_out,
               b.cancelled_reason, b.cancelled_at,
               r.name AS room_name, r.room_number,
               lp.status AS latest_payment_status
        FROM bookings b
        JOIN rooms r ON b.room_id = r.id
        LEFT JOIN (
            SELECT p1.booking_id, p1.status
            FROM payments p1
            INNER JOIN (
                SELECT booking_id, MAX(id) AS max_id
                FROM payments
                GROUP BY booking_id
            ) pm ON p1.id = pm.max_id
        ) lp ON lp.booking_id = b.id
        WHERE b.user_id = ?
        ORDER BY b.id DESC
        LIMIT 25
    ", [$userId]);

    $bookings = [];
    foreach ($bookingRows as $b) {
        $bookings[] = [
            'id'                    => (int)$b['id'],
            'booking_code'          => (string)$b['booking_code'],
            'room_name'             => (string)$b['room_name'],
            'room_number'           => (string)$b['room_number'],
            'check_in_label'        => formatDate((string)$b['check_in'], 'M d, Y'),
            'check_out_label'       => formatDate((string)$b['check_out'], 'M d, Y'),
            'status'                => (string)$b['status'],
            'cancelled_reason'      => (string)($b['cancelled_reason'] ?? ''),
            'cancelled_at'          => !empty($b['cancelled_at']) ? formatDate((string)$b['cancelled_at'], 'M d, Y h:i A') : null,
            'latest_payment_status' => (string)($b['latest_payment_status'] ?? ''),
        ];
    }

    $unreadAlerts = dbRows("
        SELECT id, title, message, type, link, created_at
        FROM notifications
        WHERE user_id = ?
          AND is_read = 0
          AND type = 'alert'
        ORDER BY id DESC
        LIMIT 5
    ", [$userId]);

    $alerts = [];
    foreach ($unreadAlerts as $a) {
        $alerts[] = [
            'id'         => (int)$a['id'],
            'title'      => (string)$a['title'],
            'message'    => (string)$a['message'],
            'link'       => (string)($a['link'] ?? 'my-bookings.php'),
            'created_at' => formatDate((string)$a['created_at'], 'M d, Y h:i A'),
        ];
    }

    $unreadCount = unreadNotifCount($userId);

    echo json_encode([
        'ok'            => true,
        'bookings'      => $bookings,
        'unread_alerts' => $alerts,
        'unread_count'  => $unreadCount,
    ]);
} catch (\Throwable $e) {
    http_response_code(500);
    echo json_encode(['ok' => false, 'error' => 'Unable to check booking updates right now.']);
}
