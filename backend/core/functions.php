<?php
// ============================================================
// MARVELOUS HOTEL — Helper Functions
// includes/functions.php
// ============================================================

require_once __DIR__ . '/db.php';
require_once __DIR__ . '/logger.php';

// ---- Sanitize output ----
function h(?string $str): string {
    return htmlspecialchars((string)($str ?? ''), ENT_QUOTES | ENT_HTML5, 'UTF-8');
}

// ---- Generate unique booking code ----
function generateBookingCode(): string {
    do {
        $code = 'MH-' . strtoupper(substr(md5(uniqid(mt_rand(), true)), 0, 8));
        try {
            $exists = dbRow("SELECT id FROM bookings WHERE booking_code = ?", [$code]);
        } catch (\Throwable $e) {
            $exists = false;
        }
    } while ($exists);
    return $code;
}

// ---- Format PHP currency ----
function formatCurrency(float $amount): string {
    return '₱ ' . number_format($amount, 2);
}

// ---- Format date for display ----
function formatDate(string $date, string $format = 'M d, Y'): string {
    return date($format, strtotime($date));
}

// ---- Calculate nights between two dates ----
function calculateNights(string $checkIn, string $checkOut): int {
    $d1 = new DateTime($checkIn);
    $d2 = new DateTime($checkOut);
    return max(1, (int) $d1->diff($d2)->days);
}

// ---- Check date range overlap (standard half-open interval [in, out)) ----
function datesOverlap(string $in1, string $out1, string $in2, string $out2): bool {
    return ($in1 < $out2 && $out1 > $in2);
}

// ---- Normalize configured check-out time (HH:MM, default 12:00) ----
function getNormalizedCheckOutTime(): string {
    $raw = function_exists('getSetting') ? trim((string)getSetting('check_out_time', '12:00')) : '12:00';
    if (preg_match('/^(\d{1,2}):(\d{2})/', $raw, $m)) {
        $h = max(0, min(23, (int)$m[1]));
        $min = max(0, min(59, (int)$m[2]));
        return sprintf('%02d:%02d', $h, $min);
    }
    return '12:00';
}

// ---- Check whether a booking's check-out date + check-out time has already passed ----
function isBookingStayExpired(string $checkOutDate, ?string $checkOutTime = null, ?int $nowTs = null): bool {
    $datePart = trim($checkOutDate);
    if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $datePart)) {
        return false;
    }
    $timePart = $checkOutTime !== null && trim($checkOutTime) !== ''
        ? trim($checkOutTime)
        : getNormalizedCheckOutTime();
    if (preg_match('/^(\d{1,2}):(\d{2})/', $timePart, $m)) {
        $timePart = sprintf('%02d:%02d:00', max(0, min(23, (int)$m[1])), max(0, min(59, (int)$m[2])));
    } else {
        $timePart = '12:00:00';
    }
    $cutoffTs = strtotime($datePart . ' ' . $timePart);
    if ($cutoffTs === false) {
        return false;
    }
    return ($nowTs ?? time()) >= $cutoffTs;
}

// ---- Find specific conflicting booking (if any) ----
function findConflictingBooking(int $roomId, string $checkIn, string $checkOut, ?int $excludeBookingId = null): ?array {
    $sql = "SELECT b.id, b.user_id, b.booking_code, b.room_id, b.check_in, b.check_out, b.status, r.name as room_name, r.room_number
            FROM bookings b
            JOIN rooms r ON b.room_id = r.id
            WHERE b.room_id = ? 
              AND b.status NOT IN ('cancelled', 'rejected', 'checked_out')
              AND b.check_in < ? AND b.check_out > ?";
    $params = [$roomId, $checkOut, $checkIn];
    if ($excludeBookingId) {
        $sql .= " AND b.id != ?";
        $params[] = $excludeBookingId;
    }
    $sql .= " ORDER BY b.check_in ASC LIMIT 1";
    return dbRow($sql, $params);
}

// ---- Get room availability ----
function isRoomAvailable(int $roomId, string $checkIn, string $checkOut, ?int $excludeBookingId = null): bool {
    return findConflictingBooking($roomId, $checkIn, $checkOut, $excludeBookingId) === null;
}

// ---- Get active future/current bookings for a specific room ----
function getRoomActiveBookings(int $roomId, ?int $excludeBookingId = null): array {
    $sql = "SELECT b.id, b.user_id, b.booking_code, b.check_in, b.check_out, b.status, b.nights,
                   u.first_name AS guest_first_name, u.last_name AS guest_last_name
            FROM bookings b
            LEFT JOIN users u ON b.user_id = u.id
            WHERE b.room_id = ?
              AND b.status NOT IN ('cancelled', 'rejected', 'checked_out')
              AND b.check_out >= CURDATE()
            ORDER BY b.check_in ASC";
    $params = [$roomId];
    if ($excludeBookingId) {
        $sql .= " AND b.id != ?";
        $params[] = $excludeBookingId;
    }
    $rows = dbRows($sql, $params);
    $checkOutTime = getNormalizedCheckOutTime();
    $nowTs = time();
    $active = [];
    foreach ($rows as $r) {
        if (isBookingStayExpired((string)$r['check_out'], $checkOutTime, $nowTs)) {
            continue;
        }
        $r['guest_name'] = trim(((string)($r['guest_first_name'] ?? '')) . ' ' . ((string)($r['guest_last_name'] ?? ''))) ?: 'Guest';
        $r['display_dates'] = formatDate($r['check_in'], 'M d, Y') . ' — ' . formatDate($r['check_out'], 'M d, Y');
        $active[] = $r;
    }
    return $active;
}

// ---- Get active bookings map for all rooms (indexed by room_id) ----
function getAllRoomsActiveBookingsMap(): array {
    $rows = dbRows("SELECT b.id, b.user_id, b.room_id, b.booking_code, b.check_in, b.check_out, b.status, b.nights,
                           u.first_name AS guest_first_name, u.last_name AS guest_last_name
                    FROM bookings b
                    LEFT JOIN users u ON b.user_id = u.id
                    WHERE b.status NOT IN ('cancelled', 'rejected', 'checked_out')
                      AND b.check_out >= CURDATE()
                    ORDER BY b.check_in ASC");
    $checkOutTime = getNormalizedCheckOutTime();
    $nowTs = time();
    $map = [];
    foreach ($rows as $r) {
        if (isBookingStayExpired((string)$r['check_out'], $checkOutTime, $nowTs)) {
            continue;
        }
        $rid = (int)$r['room_id'];
        if (!isset($map[$rid])) {
            $map[$rid] = [];
        }
        $r['guest_name'] = trim(((string)($r['guest_first_name'] ?? '')) . ' ' . ((string)($r['guest_last_name'] ?? ''))) ?: 'Guest';
        $r['display_dates'] = formatDate($r['check_in'], 'M d, Y') . ' — ' . formatDate($r['check_out'], 'M d, Y');
        $map[$rid][] = $r;
    }
    return $map;
}

// ---- Public-safe booking schedule serializer (NO Booking ID, user_id, email, or phone) ----
function formatPublicRoomBookings(array $bookings): array {
    $statusLabels = [
        'pending'    => 'Pending Approval',
        'confirmed'  => 'Confirmed',
        'checked_in' => 'Currently Checked In',
    ];
    $out = [];
    foreach ($bookings as $b) {
        $guestName = trim((string)($b['guest_name'] ?? ''));
        if ($guestName === '') {
            $guestName = trim(((string)($b['guest_first_name'] ?? '')) . ' ' . ((string)($b['guest_last_name'] ?? '')));
        }
        if ($guestName === '') {
            $guestName = 'Hotel Guest';
        }
        $checkIn  = (string)($b['check_in'] ?? '');
        $checkOut = (string)($b['check_out'] ?? '');
        $status   = (string)($b['status'] ?? 'pending');
        $nights   = isset($b['nights']) ? max(1, (int)$b['nights']) : (($checkIn !== '' && $checkOut !== '') ? calculateNights($checkIn, $checkOut) : 1);

        $out[] = [
            'guest_name'      => $guestName,
            'check_in'        => $checkIn,
            'check_out'       => $checkOut,
            'check_in_label'  => $checkIn !== '' ? formatDate($checkIn, 'M d, Y') : '',
            'check_out_label' => $checkOut !== '' ? formatDate($checkOut, 'M d, Y') : '',
            'display_dates'   => ($checkIn !== '' && $checkOut !== '') ? (formatDate($checkIn, 'M d, Y') . ' — ' . formatDate($checkOut, 'M d, Y')) : '',
            'nights'          => $nights,
            'status'          => $status,
            'status_label'    => $statusLabels[$status] ?? ucfirst($status),
        ];
    }
    return $out;
}

// ---- Client-safe room bookings map for logged-in user booking page (strips other accounts' Booking IDs) ----
function sanitizeRoomBookingsForClient(array $allBookingsMap, int $viewerUserId): array {
    $sanitized = [];
    foreach ($allBookingsMap as $roomId => $bookings) {
        $roomList = [];
        foreach ($bookings as $b) {
            $isMine = ($viewerUserId > 0 && (int)($b['user_id'] ?? 0) === $viewerUserId);
            $checkIn  = (string)($b['check_in'] ?? '');
            $checkOut = (string)($b['check_out'] ?? '');
            $displayDates = (string)($b['display_dates'] ?? (($checkIn !== '' && $checkOut !== '') ? (formatDate($checkIn, 'M d, Y') . ' — ' . formatDate($checkOut, 'M d, Y')) : ''));
            $entry = [
                'is_mine'       => $isMine,
                'check_in'      => $checkIn,
                'check_out'     => $checkOut,
                'display_dates' => $displayDates,
                'status'        => (string)($b['status'] ?? 'pending'),
                'nights'        => max(1, (int)($b['nights'] ?? 1)),
            ];
            if ($isMine && !empty($b['booking_code'])) {
                $entry['booking_code'] = (string)$b['booking_code'];
            }
            $roomList[] = $entry;
        }
        $sanitized[$roomId] = $roomList;
    }
    return $sanitized;
}

// ---- Conflict error message helper that NEVER exposes another account's Booking ID ----
function formatConflictMessageForUser(array $conflict, int $viewerUserId): string {
    $roomName = (string)($conflict['room_name'] ?? 'Selected Room');
    $from     = !empty($conflict['check_in']) ? formatDate((string)$conflict['check_in']) : '';
    $to       = !empty($conflict['check_out']) ? formatDate((string)$conflict['check_out']) : '';
    $isMine   = ($viewerUserId > 0 && (int)($conflict['user_id'] ?? 0) === $viewerUserId);

    if ($isMine && !empty($conflict['booking_code'])) {
        return 'Duplicate Booking Prevented: You already have a reservation for Room "' . $roomName . '" from ' . $from . ' to ' . $to . ' (Your Booking #' . $conflict['booking_code'] . '). Please select other dates.';
    }

    return 'Duplicate Booking Prevented: Room "' . $roomName . '" is already reserved by another guest from ' . $from . ' to ' . $to . '. Please select other dates.';
}

// ---- Determine real-time occupancy and booking status of a room (Gray = Your Booking, Red = Booked by Others, Green = Available) ----
function getRoomOccupancyStatus(int $roomId, string $roomBaseStatus = 'available', ?array $preloadedBookings = null, ?int $viewerUserId = null): array {
    if ($viewerUserId === null && function_exists('isLoggedIn') && isLoggedIn() && function_exists('isUser') && isUser()) {
        $viewerUserId = currentUserId();
    }

    if ($roomBaseStatus === 'maintenance') {
        return [
            'state'            => 'maintenance',
            'badge_class'      => 'badge-booked-gray',
            'card_state_class' => 'room-state-gray',
            'label'            => 'Maintenance',
            'subtitle'         => 'Temporarily closed for maintenance',
            'tag_html'         => '<span class="badge badge-booked-gray"><i class="fa-solid fa-wrench"></i> Maintenance</span>',
            'is_bookable'      => false,
            'active_now'       => false,
            'current_until'    => null,
            'next_booking'     => null,
            'bookings'         => [],
        ];
    }

    $activeBookings = $preloadedBookings !== null ? $preloadedBookings : getRoomActiveBookings($roomId);
    $today = date('Y-m-d');

    // 1. Did the currently logged-in user book this room? -> GRAY ("Your Booking")
    if ($viewerUserId !== null && $viewerUserId > 0) {
        foreach ($activeBookings as $b) {
            if ((int)($b['user_id'] ?? 0) === $viewerUserId) {
                $fromDate = formatDate($b['check_in'], 'M d');
                $toDate   = formatDate($b['check_out'], 'M d');
                $isActiveToday = ($b['check_in'] <= $today && $b['check_out'] > $today);
                return [
                    'state'            => 'booked_by_me',
                    'badge_class'      => 'badge-booked-gray',
                    'card_state_class' => 'room-state-gray',
                    'label'            => 'Your Booking (' . $fromDate . ' - ' . $toDate . ')',
                    'subtitle'         => 'Booked by you: ' . $fromDate . ' – ' . $toDate,
                    'tag_html'         => '<span class="badge badge-booked-gray" title="You booked this room (' . $fromDate . ' - ' . $toDate . ')"><i class="fa-solid fa-user-check"></i> Your Booking · ' . $fromDate . '–' . $toDate . '</span>',
                    'is_bookable'      => true,
                    'active_now'       => $isActiveToday,
                    'current_until'    => $b['check_out'],
                    'next_booking'     => $b,
                    'bookings'         => $activeBookings,
                ];
            }
        }
    }

    // 2. Is it currently occupied today by another guest? -> RED
    foreach ($activeBookings as $b) {
        if ($b['check_in'] <= $today && $b['check_out'] > $today) {
            $untilDate = formatDate($b['check_out'], 'M d, Y');
            return [
                'state'            => 'occupied',
                'badge_class'      => 'badge-booked-red',
                'card_state_class' => 'room-state-red',
                'label'            => 'Booked / Occupied',
                'subtitle'         => 'Booked until ' . $untilDate,
                'tag_html'         => '<span class="badge badge-booked-red" title="Currently booked until ' . $untilDate . '"><i class="fa-solid fa-bed"></i> Booked until ' . formatDate($b['check_out'], 'M d') . '</span>',
                'is_bookable'      => true,
                'active_now'       => true,
                'current_until'    => $b['check_out'],
                'next_booking'     => $b,
                'bookings'         => $activeBookings,
            ];
        }
    }

    // 3. Does it have upcoming reservations by another guest? -> RED ("Booked")
    if (!empty($activeBookings)) {
        $next = $activeBookings[0];
        $fromDate = formatDate($next['check_in'], 'M d');
        $toDate   = formatDate($next['check_out'], 'M d');
        return [
            'state'            => 'reserved',
            'badge_class'      => 'badge-booked-red',
            'card_state_class' => 'room-state-red',
            'label'            => 'Booked (' . $fromDate . ' - ' . $toDate . ')',
            'subtitle'         => 'Booked: ' . $fromDate . ' - ' . $toDate . ' · Other dates open',
            'tag_html'         => '<span class="badge badge-booked-red" title="Booked by another guest (' . $fromDate . ' - ' . $toDate . ')"><i class="fa-solid fa-calendar-xmark"></i> Booked ' . $fromDate . '–' . $toDate . '</span>',
            'is_bookable'      => true,
            'active_now'       => false,
            'current_until'    => $next['check_out'],
            'next_booking'     => $next,
            'bookings'         => $activeBookings,
        ];
    }

    // 4. Unbooked / Open -> GREEN ("Available")
    return [
        'state'            => 'available',
        'badge_class'      => 'badge-available-green',
        'card_state_class' => 'room-state-green',
        'label'            => 'Available',
        'subtitle'         => 'Ready for instant booking',
        'tag_html'         => '<span class="badge badge-available-green"><i class="fa-solid fa-circle-check"></i> Available</span>',
        'is_bookable'      => true,
        'active_now'       => false,
        'current_until'    => null,
        'next_booking'     => null,
        'bookings'         => [],
    ];
}

// ---- Build status badge HTML ----
function statusBadge(string $status): string {
    $map = [
        'pending'     => ['badge-warning',  'Pending'],
        'confirmed'   => ['badge-info',     'Confirmed'],
        'checked_in'  => ['badge-primary',  'Checked In'],
        'checked_out' => ['badge-secondary','Checked Out'],
        'cancelled'   => ['badge-danger',   'Cancelled'],
        'rejected'    => ['badge-danger',   'Rejected'],
        'refunded'    => ['badge-danger',   'Cancelled / Refunded'],
        'verified'    => ['badge-success',  'Verified'],
        'available'   => ['badge-success',  'Available'],
        'occupied'    => ['badge-danger',   'Occupied'],
        'dirty'       => ['badge-warning',  'Needs Cleaning'],
        'maintenance' => ['badge-warning',  'Maintenance'],
        'active'      => ['badge-success',  'Active'],
        'inactive'    => ['badge-secondary','Inactive'],
        'banned'      => ['badge-danger',   'Banned'],
        'approved'    => ['badge-success',  'Approved'],
        'hidden'      => ['badge-secondary','Hidden'],
    ];
    [$cls, $label] = $map[$status] ?? ['badge-secondary', ucfirst($status)];
    return '<span class="badge ' . $cls . '">' . $label . '</span>';
}

// ---- Get star rating HTML ----
function starRating(int $rating, int $max = 5): string {
    $html = '<span class="stars">';
    for ($i = 1; $i <= $max; $i++) {
        $html .= '<i class="fa-star ' . ($i <= $rating ? 'fa-solid' : 'fa-regular') . '"></i>';
    }
    $html .= '</span>';
    return $html;
}

// ---- Create notification for a user ----
function createNotification(int $userId, string $title, string $message, string $type = 'system', string $link = '', string $icon = 'fa-bell'): void {
    $allowedTypes = ['booking', 'payment', 'review', 'system', 'alert'];
    if (!in_array($type, $allowedTypes, true)) {
        $type = 'system';
    }
    dbExec(
        "INSERT INTO notifications (user_id, title, message, type, link, icon) VALUES (?,?,?,?,?,?)",
        [$userId, $title, $message, $type, $link, $icon]
    );
}

// ---- Count unread notifications ----
function unreadNotifCount(?int $userId = null): int {
    $uid = $userId ?? currentUserId();
    if (!$uid) return 0;
    $row = dbRow("SELECT COUNT(*) as cnt FROM notifications WHERE user_id = ? AND is_read = 0", [$uid]);
    return (int) ($row['cnt'] ?? 0);
}

// ---- Secure Upload file helper ----
function uploadFile(array $file, string $destination, array $allowedTypes = [], int $maxSize = 0, ?string &$errorMsg = null): string|false {
    // Check for upload errors
    if ($file['error'] !== UPLOAD_ERR_OK) {
        $errorMsg = match ($file['error']) {
            UPLOAD_ERR_INI_SIZE, UPLOAD_ERR_FORM_SIZE => 'The uploaded file is too large for the server. Maximum file size is ' . ($maxSize ? round($maxSize / (1024 * 1024)) : 15) . 'MB.',
            UPLOAD_ERR_PARTIAL => 'File upload was interrupted. Please check your internet and try again.',
            UPLOAD_ERR_NO_FILE => 'No file was uploaded.',
            UPLOAD_ERR_NO_TMP_DIR => 'Missing temporary folder on the server.',
            UPLOAD_ERR_CANT_WRITE => 'Failed to write file to disk.',
            default => 'Upload error (code ' . $file['error'] . ').'
        };
        error_log('Upload error: ' . $file['error'] . ' - ' . $errorMsg);
        return false;
    }

    // Check file size
    if ($maxSize && $file['size'] > $maxSize) {
        $fileSizeMb = round($file['size'] / (1024 * 1024), 2);
        $maxMb = round($maxSize / (1024 * 1024));
        $errorMsg = "File size ({$fileSizeMb}MB) exceeds the maximum allowed {$maxMb}MB.";
        error_log('File too large: ' . $file['size'] . ' > ' . $maxSize);
        return false;
    }

    // Detect MIME type using finfo (more reliable than mime_content_type)
    $finfo = finfo_open(FILEINFO_MIME_TYPE);
    $mime = finfo_file($finfo, $file['tmp_name']);
    finfo_close($finfo);

    // Fallback detection for mobile phone cameras or generic streams
    if (!$mime || $mime === 'application/octet-stream') {
        $imageInfo = @getimagesize($file['tmp_name']);
        if ($imageInfo && !empty($imageInfo['mime'])) {
            $mime = $imageInfo['mime'];
        } elseif (is_file($file['tmp_name'])) {
            $header = @file_get_contents($file['tmp_name'], false, null, 0, 5);
            if ($header && str_starts_with($header, '%PDF')) {
                $mime = 'application/pdf';
            }
        }
    }

    if (!$mime) {
        $errorMsg = 'Could not detect the file format. Please upload a standard JPG, PNG, or PDF.';
        error_log('Could not detect MIME type');
        return false;
    }

    // Normalize and validate MIME type against allowed list
    if ($allowedTypes) {
        // Expand common variations
        $expandedAllowed = $allowedTypes;
        if (in_array('image/jpeg', $allowedTypes, true)) {
            $expandedAllowed[] = 'image/pjpeg';
            $expandedAllowed[] = 'image/jpg';
        }
        if (in_array('image/png', $allowedTypes, true)) {
            $expandedAllowed[] = 'image/x-png';
        }
        if (in_array('application/pdf', $allowedTypes, true)) {
            $expandedAllowed[] = 'application/x-pdf';
        }

        if (!in_array($mime, $expandedAllowed, true)) {
            $errorMsg = 'Unsupported file format (Detected: ' . htmlspecialchars($mime) . '). Allowed: JPG, PNG, WebP, PDF.';
            error_log('Disallowed MIME type: ' . $mime);
            return false;
        }
    }

    // Map MIME to safe extension
    $mimeToExt = [
        'image/jpeg'  => 'jpg',
        'image/pjpeg' => 'jpg',
        'image/jpg'   => 'jpg',
        'image/png'   => 'png',
        'image/x-png' => 'png',
        'image/webp'  => 'webp',
        'image/gif'   => 'gif',
        'application/pdf'   => 'pdf',
        'application/x-pdf' => 'pdf',
    ];
    $ext = $mimeToExt[$mime] ?? 'bin';

    // Generate secure random filename
    $filename = bin2hex(random_bytes(16)) . '.' . $ext;

    // Use secure upload path (outside webroot if possible)
    $securePath = defined('SECURE_UPLOADS_PATH') ? SECURE_UPLOADS_PATH : (UPLOADS_PATH . '_secure/');
    $fullPath = $securePath . $destination . '/' . $filename;

    // Create directory with secure permissions
    $dir = dirname($fullPath);
    if (!is_dir($dir)) {
        if (!mkdir($dir, 0777, true)) {
            $errorMsg = 'Failed to create upload folder on the server.';
            error_log('Failed to create upload directory: ' . $dir);
            return false;
        }
        @chmod($dir, 0777);
    }

    // Move uploaded file
    if (!move_uploaded_file($file['tmp_name'], $fullPath)) {
        $errorMsg = 'Server could not save the uploaded file. Please verify directory permissions.';
        error_log('move_uploaded_file failed for: ' . $fullPath);
        return false;
    }

    // Automatically downscale & compress uploaded images (keeps PNG/WebP transparency)
    if (str_starts_with($mime, 'image/') && $mime !== 'image/gif') {
        $maxDim = ($destination === 'avatars') ? 400 : 1600;
        $tmpOpt = $fullPath . '.opt';
        if (optimizeImageFileGd($fullPath, $tmpOpt, $mime, $maxDim, 82)) {
            $origBytes = @filesize($fullPath) ?: PHP_INT_MAX;
            $optBytes  = @filesize($tmpOpt) ?: PHP_INT_MAX;
            if ($optBytes > 0 && $optBytes < $origBytes) {
                @rename($tmpOpt, $fullPath);
            } else {
                @unlink($tmpOpt);
            }
        } else {
            @unlink($tmpOpt);
        }
    }

    // Set readable file permissions
    chmod($fullPath, 0666);

    // Return relative path for database storage
    return $destination . '/' . $filename;
}

/**
 * Resize and compress a JPEG/PNG/WebP image using GD if available and safe in memory.
 */
function optimizeImageFileGd(string $srcPath, string $destPath, string $mime, int $maxDim = 1600, int $quality = 82): bool {
    if (!extension_loaded('gd') || !is_file($srcPath) || !is_readable($srcPath)) {
        return false;
    }
    $info = @getimagesize($srcPath);
    if (!$info || empty($info[0]) || empty($info[1])) {
        return false;
    }
    $srcW = (int)$info[0];
    $srcH = (int)$info[1];
    // Skip ultra-huge bitmaps to avoid exceeding PHP memory_limit
    if (($srcW * $srcH) > 20000000) {
        return false;
    }

    $isJpeg = in_array($mime, ['image/jpeg', 'image/pjpeg', 'image/jpg'], true);
    $isPng  = in_array($mime, ['image/png', 'image/x-png'], true);
    $isWebp = ($mime === 'image/webp');

    $srcImg = null;
    if ($isJpeg && function_exists('imagecreatefromjpeg')) {
        $srcImg = @imagecreatefromjpeg($srcPath);
    } elseif ($isPng && function_exists('imagecreatefrompng')) {
        $srcImg = @imagecreatefrompng($srcPath);
    } elseif ($isWebp && function_exists('imagecreatefromwebp')) {
        $srcImg = @imagecreatefromwebp($srcPath);
    }
    if (!$srcImg) {
        return false;
    }

    if ($isJpeg && function_exists('exif_read_data')) {
        $exif = @exif_read_data($srcPath);
        $orient = (int)($exif['Orientation'] ?? 1);
        if ($orient === 3) {
            $srcImg = imagerotate($srcImg, 180, 0);
        } elseif ($orient === 6) {
            $srcImg = imagerotate($srcImg, -90, 0);
            [$srcW, $srcH] = [$srcH, $srcW];
        } elseif ($orient === 8) {
            $srcImg = imagerotate($srcImg, 90, 0);
            [$srcW, $srcH] = [$srcH, $srcW];
        }
    }

    $targetW = $srcW;
    $targetH = $srcH;
    if (max($srcW, $srcH) > $maxDim) {
        $ratio = $maxDim / max($srcW, $srcH);
        $targetW = max(1, (int)round($srcW * $ratio));
        $targetH = max(1, (int)round($srcH * $ratio));
    }

    $dstImg = imagecreatetruecolor($targetW, $targetH);
    if (!$dstImg) {
        imagedestroy($srcImg);
        return false;
    }

    if ($isPng || $isWebp) {
        imagealphablending($dstImg, false);
        imagesavealpha($dstImg, true);
        $transparent = imagecolorallocatealpha($dstImg, 0, 0, 0, 127);
        imagefilledrectangle($dstImg, 0, 0, $targetW, $targetH, $transparent);
    }

    imagecopyresampled($dstImg, $srcImg, 0, 0, 0, 0, $targetW, $targetH, $srcW, $srcH);
    imagedestroy($srcImg);

    $dir = dirname($destPath);
    if (!is_dir($dir)) {
        @mkdir($dir, 0777, true);
    }

    $ok = false;
    if ($isJpeg && function_exists('imagejpeg')) {
        if (function_exists('imageinterlace')) {
            @imageinterlace($dstImg, 1);
        }
        $ok = @imagejpeg($dstImg, $destPath, $quality);
    } elseif ($isPng && function_exists('imagepng')) {
        $ok = @imagepng($dstImg, $destPath, 9);
    } elseif ($isWebp && function_exists('imagewebp')) {
        $ok = @imagewebp($dstImg, $destPath, $quality);
    }

    imagedestroy($dstImg);
    return $ok && is_file($destPath);
}

/**
 * Get public URL for uploaded file (served via proxy script)
 */
function getUploadUrl(string $storedPath): string {
    return SITE_URL . '/serve-file.php?file=' . urlencode($storedPath);
}

/**
 * Resolve user avatar URL safely.
 * Uploaded avatars contain a folder (avatars/x.jpg) and are served via getUploadUrl();
 * static defaults are plain filenames in assets/images/avatars/.
 */
function getUserAvatarUrl(?string $avatar): string {
    if (!empty($avatar) && strpos($avatar, '/') !== false) {
        return getUploadUrl($avatar);
    }
    return ASSETS_URL . '/images/avatars/' . (!empty($avatar) ? $avatar : 'default-avatar.png');
}

/**
 * Resolve room thumbnail URL.
 * Uploaded thumbnails contain a folder (rooms/x.jpg) and are served via
 * getUploadUrl(); bundled assets are plain filenames in frontend/assets/images/rooms/.
 */
function roomThumbUrl(?string $thumbnail): string {
    if (!empty($thumbnail) && strpos($thumbnail, '/') !== false) {
        return getUploadUrl($thumbnail);
    }
    return assetUrl('images/rooms/' . ($thumbnail ?: 'default-room.jpg'));
}

/**
 * Delete uploaded file
 */
function deleteUpload(string $storedPath): bool {
    $securePath = defined('SECURE_UPLOADS_PATH') ? SECURE_UPLOADS_PATH : (UPLOADS_PATH . '_secure/');
    $fullPath = $securePath . $storedPath;
    if (file_exists($fullPath)) {
        return unlink($fullPath);
    }
    return false;
}

// ---- Paginate results ----
function paginate(string $sql, array $params, int $page = 1, int $perPage = 10): array {
    $countSql = "SELECT COUNT(*) as total FROM (" . $sql . ") as sub";
    $totalRow  = dbRow($countSql, $params);
    $total     = (int) ($totalRow['total'] ?? 0);
    $totalPages = max(1, (int) ceil($total / $perPage));
    $page       = max(1, min($page, $totalPages));
    $offset     = ($page - 1) * $perPage;
    $rows = dbRows($sql . " LIMIT $perPage OFFSET $offset", $params);
    return [
        'data'        => $rows,
        'total'       => $total,
        'page'        => $page,
        'per_page'    => $perPage,
        'total_pages' => $totalPages,
    ];
}

// ---- Get average room rating ----
function roomAvgRating(int $roomId): float {
    $row = dbRow("SELECT AVG(rating) as avg FROM reviews WHERE room_id = ? AND status = 'approved'", [$roomId]);
    return round((float) ($row['avg'] ?? 0), 1);
}

// ---- Batch-load average room ratings (avoids N+1 queries) ----
function getRoomsAvgRatingsMap(): array {
    $rows = dbRows("SELECT room_id, ROUND(AVG(rating), 1) AS avg_rating FROM reviews WHERE status = 'approved' AND room_id IS NOT NULL GROUP BY room_id");
    $map = [];
    foreach ($rows as $r) {
        $map[(int)$r['room_id']] = (float)$r['avg_rating'];
    }
    return $map;
}

// ---- Shorten text ----
function truncate(string $text, int $length = 100): string {
    return mb_strlen($text) > $length ? mb_substr($text, 0, $length) . '...' : $text;
}
function truncateText(string $text, int $length = 100): string {
    return truncate($text, $length);
}

// ---- Is weekend ----
function isWeekend(string $date): bool {
    $day = (int) date('N', strtotime($date));
    return $day >= 6;
}

// ---- Get room price for a date (Fixed flat rate — never fluctuates on weekends) ----
function getRoomPrice(array $room, string $date = ''): float {
    return (float) ($room['price_per_night'] ?? 0);
}

// ---- Configurable Extra Person / Child & Extra Bed Rates ----
function getExtraPersonRate(): float {
    $raw = function_exists('getSetting') ? getSetting('extra_person_rate', '300') : '300';
    return max(0.0, round((float)$raw, 2));
}

function getExtraBedRate(): float {
    $raw = function_exists('getSetting') ? getSetting('extra_bed_rate', '500') : '500';
    return max(0.0, round((float)$raw, 2));
}

// ---- JSON decode safely ----
function safeJson(?string $json): array {
    if (!$json) return [];
    $decoded = json_decode($json, true);
    return is_array($decoded) ? $decoded : [];
}

// ---- Redirect helper ----
function redirect(string $url): never {
    header('Location: ' . $url);
    exit;
}

// ---- Active nav helper ----
function isActivePage(string $path): string {
    return str_contains($_SERVER['REQUEST_URI'], $path) ? 'active' : '';
}

// ---- Format full name with middle name and suffix ----
function formatFullName(string|array $userOrFirst, string $middle = '', string $last = '', string $suffix = ''): string {
    if (is_array($userOrFirst)) {
        $first = $userOrFirst['first_name'] ?? '';
        $middle = $userOrFirst['middle_name'] ?? '';
        $last = $userOrFirst['last_name'] ?? '';
        $suffix = $userOrFirst['suffix'] ?? '';
    } else {
        $first = $userOrFirst;
    }
    $parts = array_filter([trim($first), trim($middle), trim($last)], fn($p) => $p !== '');
    $name = implode(' ', $parts);
    if (!empty(trim($suffix))) {
        $name .= ' ' . trim($suffix);
    }
    return $name;
}

// ---- Validate user/staff name length, allowed characters, and uniqueness ----
function validatePersonName(string $firstName, string $lastName, string $middleName = '', string $suffix = '', ?int $excludeUserId = null): ?string {
    $fn = trim($firstName);
    $mn = trim($middleName);
    $ln = trim($lastName);
    $suf = trim($suffix);

    if ($fn === '' || $ln === '') {
        return 'First name and last name are required.';
    }

    // Minimum limit: 2 characters for first and last name
    if (mb_strlen($fn) < 2 || mb_strlen($ln) < 2) {
        return 'First name and last name must each be at least 2 characters long. (Ang First Name at Last Name ay dapat hindi bababa sa 2 letra).';
    }

    // Maximum limit: 50 characters
    if (mb_strlen($fn) > 50 || mb_strlen($ln) > 50 || mb_strlen($mn) > 50) {
        return 'Names cannot exceed 50 characters each. (Ang pangalan ay hindi dapat lumagpas sa 50 letra).';
    }

    // Suffix limit: 20 characters
    if (mb_strlen($suf) > 20) {
        return 'Suffix cannot exceed 20 characters.';
    }

    // Allowed characters: letters (with accents/ñ), spaces, hyphens, apostrophes, and periods
    if (!preg_match("/^[\p{L}\s'\-\.]+$/u", $fn) || !preg_match("/^[\p{L}\s'\-\.]+$/u", $ln)) {
        return 'Names can only contain valid letters, spaces, hyphens (-), and apostrophes (\'). Numbers and special symbols are not allowed.';
    }

    if ($mn !== '' && !preg_match("/^[\p{L}\s'\-\.]+$/u", $mn)) {
        return 'Middle name can only contain valid letters, spaces, hyphens (-), and apostrophes (\').';
    }

    if ($suf !== '' && !preg_match("/^[\p{L}\s'\-\.]+$/u", $suf)) {
        return 'Suffix can only contain valid letters, periods, and spaces (e.g. Jr., Sr., III).';
    }

    // Uniqueness constraint: Bawal gamitin ang buong kombinasyon ng pangalan kapag nakarehistro na sa ibang user
    if (function_exists('isDbAvailable') && isDbAvailable()) {
        $fullNameDisplay = formatFullName($fn, $mn, $ln, $suf);
        try {
            $sql = "SELECT id FROM users WHERE LOWER(TRIM(first_name)) = LOWER(?) 
                    AND LOWER(TRIM(last_name)) = LOWER(?) 
                    AND LOWER(TRIM(COALESCE(middle_name, ''))) = LOWER(?)
                    AND LOWER(TRIM(COALESCE(suffix, ''))) = LOWER(?)";
            $params = [$fn, $ln, $mn, $suf];
            if ($excludeUserId !== null) {
                $sql .= " AND id != ?";
                $params[] = $excludeUserId;
            }
            $existing = dbRow($sql, $params);
            if ($existing) {
                return "Ang buong pangalang '{$fullNameDisplay}' ay nakarehistro na sa system. Bawal gamitin ang kaparehong pangalan ng ibang user. Pakiusap gumamit ng buong legal name o magdagdag ng middle initial/suffix.";
            }
        } catch (\Throwable $e) {
            // DB fallback in case columns are pending migration
            try {
                $sql = "SELECT id FROM users WHERE LOWER(TRIM(first_name)) = LOWER(?) AND LOWER(TRIM(last_name)) = LOWER(?)";
                $params = [$fn, $ln];
                if ($excludeUserId !== null) {
                    $sql .= " AND id != ?";
                    $params[] = $excludeUserId;
                }
                $existing = dbRow($sql, $params);
                if ($existing) {
                    return "Ang pangalang '{$fn} {$ln}' ay nakarehistro na sa system. Bawal gamitin ang kaparehong pangalan ng ibang user.";
                }
            } catch (\Throwable $e2) {}
        }
    }

    return null;
}

// ---- Check if user profile is fully verified ----
function isUserProfileVerified(int $userId): bool {
    try {
        $user = dbRow("SELECT profile_verified, verification_status FROM users WHERE id = ?", [$userId]);
        if (!$user) return false;
        
        if (isset($user['verification_status'])) {
            return $user['verification_status'] === 'verified' || (int)$user['profile_verified'] === 1;
        }
        
        return !empty($user['profile_verified']) && (int)$user['profile_verified'] === 1;
    } catch (\Throwable $e) {
        // Fallback for environments before migration 0009
        $user = dbRow("SELECT profile_verified FROM users WHERE id = ?", [$userId]);
        return !empty($user['profile_verified']) && (int)$user['profile_verified'] === 1;
    }
}

// ---- Get full KYC status breakdown for a user ----
function getUserKycStatus(int $userId): array {
    try {
        $user = dbRow("SELECT avatar, phone, address, location, id_type, id_number, id_document, profile_verified, verification_status, rejection_reason, verification_submitted_at, verified_at FROM users WHERE id = ?", [$userId]);
    } catch (\Throwable $e) {
        $user = dbRow("SELECT avatar, phone, address, location, id_type, id_number, id_document, profile_verified, verification_submitted_at FROM users WHERE id = ?", [$userId]);
    }

    if (!$user) {
        return [
            'status' => 'unverified',
            'is_verified' => false,
            'is_pending' => false,
            'is_rejected' => false,
            'rejection_reason' => null,
            'submitted_at' => null,
            'verified_at' => null,
            'has_complete_fields' => false,
        ];
    }

    $hasAvatar   = !empty($user['avatar']) && $user['avatar'] !== 'default-avatar.png';
    $hasPhone    = !empty(trim($user['phone'] ?? ''));
    $hasAddress  = !empty(trim($user['address'] ?? ''));
    $hasLocation = !empty(trim($user['location'] ?? ''));
    $hasIdType   = !empty(trim($user['id_type'] ?? ''));
    $hasIdNumber = !empty(trim($user['id_number'] ?? ''));
    $hasIdDoc    = !empty(trim($user['id_document'] ?? ''));
    $complete    = $hasAvatar && $hasPhone && $hasAddress && $hasLocation && $hasIdType && $hasIdNumber && $hasIdDoc;

    $status = $user['verification_status'] ?? ($user['profile_verified'] ? 'verified' : ($complete ? 'pending' : 'unverified'));

    return [
        'status' => $status,
        'is_verified' => $status === 'verified',
        'is_pending' => $status === 'pending',
        'is_rejected' => $status === 'rejected',
        'rejection_reason' => $user['rejection_reason'] ?? null,
        'submitted_at' => $user['verification_submitted_at'] ?? null,
        'verified_at' => $user['verified_at'] ?? null,
        'has_complete_fields' => $complete,
    ];
}

// ---- Render KYC status badge ----
function kycBadge(string $status): string {
    return match($status) {
        'verified'   => '<span class="badge" style="background:#22c55e;color:#fff;font-weight:600;"><i class="fa-solid fa-shield-check"></i> Verified</span>',
        'pending'    => '<span class="badge" style="background:#eab308;color:#000;font-weight:600;"><i class="fa-solid fa-clock"></i> Pending Review</span>',
        'rejected'   => '<span class="badge" style="background:#ef4444;color:#fff;font-weight:600;"><i class="fa-solid fa-circle-exclamation"></i> Rejected</span>',
        default      => '<span class="badge" style="background:#64748b;color:#fff;font-weight:600;"><i class="fa-solid fa-id-card"></i> Unverified</span>',
    };
}

// ---- Auto-expire stale unpaid bookings older than 24 hours ----
function autoExpireStaleBookings(int $hoursThreshold = 24): int {
    try {
        $stale = dbRows("
            SELECT b.id, b.booking_code, b.user_id, b.room_id 
            FROM bookings b 
            WHERE b.status = 'pending' 
              AND b.created_at < DATE_SUB(NOW(), INTERVAL ? HOUR)
              AND NOT EXISTS (
                  SELECT 1 FROM payments p 
                  WHERE p.booking_id = b.id AND p.status IN ('verified', 'pending')
              )
        ", [$hoursThreshold]);

        $cancelledCount = 0;
        foreach ($stale as $item) {
            dbExec("
                UPDATE bookings 
                SET status = 'cancelled', 
                    cancelled_reason = 'Auto-cancelled: Payment was not settled within 24 hours of booking.',
                    cancelled_at = NOW() 
                WHERE id = ? AND status = 'pending'
            ", [$item['id']]);

            createNotification(
                (int)$item['user_id'], 
                'Booking Expired', 
                "Your booking #{$item['booking_code']} was automatically cancelled due to no payment within 24 hours.", 
                'alert'
            );
            auditLog('Booking Auto-Expired', 'System Daemon', "Booking #{$item['booking_code']} auto-cancelled after {$hoursThreshold}h without payment proof.");
            $cancelledCount++;
        }
        return $cancelledCount;
    } catch (\Throwable $e) {
        if (function_exists('logError')) {
            logError("autoExpireStaleBookings failed: " . $e->getMessage(), ['exception' => $e]);
        }
        return 0;
    }
}

// ---- Sanitize AI-generated HTML output against XSS ----
function sanitizeAiHtml(string $html): string {
    // Convert markdown bold (**text**) to <strong> before tag stripping
    $formatted = preg_replace('/\*\*(.*?)\*\*/s', '<strong>$1</strong>', $html);
    // Redact internal port/file paths if an LLM ever echoes them
    $formatted = preg_replace('/\b(?:port\s*)?(?:8080|8081|8082)\b/i', '[redacted]', $formatted);
    $formatted = preg_replace('/\b(?:admin\/[a-z0-9_-]+\.php|includes\/[a-z0-9_-]+\.php|\.env|config\.php)\b/i', '[restricted]', $formatted);
    // Allowlist safe formatting tags only (strip script, iframe, img, a, event handlers)
    $allowed = '<strong><b><em><i><br><ul><ol><li><p>';
    $clean = strip_tags($formatted, $allowed);
    // Strip any attributes (onclick, style, class, onerror, etc.) from allowed tags
    $clean = preg_replace('/<([a-z][a-z0-9]*)\b[^>]*>/i', '<$1>', $clean);
    return nl2br(trim($clean));
}

// ---- Safe Redirect Helper (prevents Open Redirect while supporting relative app routes) ----
function getSafeRedirectUrl(?string $url, string $default = ''): string {
    if ($default === '') {
        $default = (defined('SITE_URL') ? SITE_URL : '') . '/index.php';
    }
    $raw = trim((string)($url ?? ''));
    if ($raw === '') {
        return $default;
    }
    $sanitized = filter_var($raw, FILTER_SANITIZE_URL);
    if (!is_string($sanitized) || $sanitized === '') {
        return $default;
    }
    // Reject protocol schemes (http:, https:, javascript:, data:), protocol-relative //, backslashes, or CR/LF
    if (preg_match('#^(?:[a-z][a-z0-9+.-]*:|//)#i', $sanitized) || strpbrk($sanitized, "\\\r\n") !== false) {
        return $default;
    }
    // Root-relative (/hotel/...) or explicit parent-relative (../...)
    if (preg_match('#^(/[^/]|(?:\.\./)+)#', $sanitized)) {
        return $sanitized;
    }
    // App-relative paths like "user/booking.php?room_id=1" or "index.php#reviews-section"
    if (preg_match('~^[a-z0-9_./-]+\.php(?:[?#].*)?$~i', $sanitized)) {
        return (defined('SITE_URL') ? rtrim(SITE_URL, '/') . '/' : '/') . ltrim($sanitized, '/');
    }
    return $default;
}

// ---- Shared Stay Quote Calculator (Fixed flat nightly rate + optional Extra Person / Extra Bed fees) ----
function calculateStayQuote(
    float $weekdayRate,
    ?float $weekendRate = null,
    string $checkIn = '',
    string $checkOut = '',
    int $extraPersons = 0,
    int $extraBeds = 0,
    ?float $extraPersonRate = null,
    ?float $extraBedRate = null
): array {
    $nights = ($checkIn !== '' && $checkOut !== '') ? calculateNights($checkIn, $checkOut) : 1;
    $fixedRate = round(max(0.0, $weekdayRate), 2);
    $roomSubtotal = round($nights * $fixedRate, 2);

    $epCount = max(0, $extraPersons);
    $ebCount = max(0, $extraBeds);
    $epRate  = round(max(0.0, $extraPersonRate ?? getExtraPersonRate()), 2);
    $ebRate  = round(max(0.0, $extraBedRate ?? getExtraBedRate()), 2);

    $epFee   = round($epCount * $epRate * $nights, 2);
    $ebFee   = round($ebCount * $ebRate * $nights, 2);
    $extrasTotal = round($epFee + $ebFee, 2);
    $total   = round($roomSubtotal + $extrasTotal, 2);

    return [
        'nights'            => $nights,
        'weekday_nights'    => $nights,
        'weekend_nights'    => 0,
        'room_rate'         => $fixedRate,
        'weekday_rate'      => $fixedRate,
        'weekend_rate'      => $fixedRate,
        'room_subtotal'     => $roomSubtotal,
        'extra_persons'     => $epCount,
        'extra_beds'        => $ebCount,
        'extra_person_rate' => $epRate,
        'extra_bed_rate'    => $ebRate,
        'extra_person_fee'  => $epFee,
        'extra_bed_fee'     => $ebFee,
        'extras_total'      => $extrasTotal,
        'estimated_total'   => $total,
        'formatted_total'   => formatCurrency($total),
    ];
}

// ---- Auto-reject dangling pending payments when a parent booking is cancelled or declined ----
function rejectPendingPaymentsForBooking(int $bookingId, string $reasonNote = 'Parent booking was cancelled or declined', ?int $actorId = null): int {
    if ($bookingId <= 0 || !function_exists('dbExec')) {
        return 0;
    }
    if ($actorId !== null && $actorId > 0) {
        return dbExec(
            "UPDATE payments
             SET status = 'rejected',
                 verified_by = ?,
                 verified_at = NOW(),
                 notes = CASE
                     WHEN notes IS NULL OR notes = '' THEN ?
                     ELSE CONCAT(notes, ' | ', ?)
                 END
             WHERE booking_id = ? AND status = 'pending'",
            [$actorId, $reasonNote, $reasonNote, $bookingId]
        );
    }
    return dbExec(
        "UPDATE payments
         SET status = 'rejected',
             notes = CASE
                 WHEN notes IS NULL OR notes = '' THEN ?
                 ELSE CONCAT(notes, ' | ', ?)
             END
         WHERE booking_id = ? AND status = 'pending'",
        [$reasonNote, $reasonNote, $bookingId]
    );
}

// ---- Sync all payments on a cancelled/rejected booking (pending -> rejected, verified -> refunded) ----
function cancelPaymentsForBooking(int $bookingId, int $actorId, string $reasonNote = 'Booking cancelled'): int {
    if ($bookingId <= 0 || !function_exists('dbExec')) {
        return 0;
    }
    $count = rejectPendingPaymentsForBooking($bookingId, $reasonNote, $actorId);
    $count += dbExec(
        "UPDATE payments
         SET status = 'refunded',
             verified_by = ?,
             verified_at = NOW(),
             notes = CASE
                 WHEN notes IS NULL OR notes = '' THEN ?
                 ELSE CONCAT(notes, ' | ', ?)
             END
         WHERE booking_id = ? AND status = 'verified'",
        [$actorId, $reasonNote, $reasonNote, $bookingId]
    );
    return $count;
}

// ---- Atomic payment verification / rejection / cancellation shared by Admin & Staff ----
function processPaymentDecision(int $payId, string $decision, int $actorId, string $actorContext = 'Admin', string $reason = ''): array {
    if (!in_array($decision, ['verify', 'reject', 'cancel'], true)) {
        return ['ok' => false, 'flash_type' => 'error', 'message' => 'Invalid payment action requested.'];
    }

    $pdo = getDB();
    $startedTx = !$pdo->inTransaction();
    if ($startedTx) {
        $pdo->beginTransaction();
    }

    try {
        $pay = dbRow("
            SELECT p.*, b.booking_code, b.status AS booking_status,
                   b.room_id, b.check_in, b.check_out,
                   r.name AS room_name, r.room_number,
                   v.first_name AS verifier_first_name, v.last_name AS verifier_last_name, v.role AS verifier_role
            FROM payments p
            JOIN bookings b ON p.booking_id = b.id
            JOIN rooms r ON b.room_id = r.id
            LEFT JOIN users v ON p.verified_by = v.id
            WHERE p.id = ?
            FOR UPDATE
        ", [$payId]);

        if (!$pay) {
            if ($startedTx && $pdo->inTransaction()) $pdo->rollBack();
            return ['ok' => false, 'flash_type' => 'error', 'message' => 'Payment record not found.'];
        }

        $actorRow = dbRow("SELECT first_name, last_name, role FROM users WHERE id = ? LIMIT 1", [$actorId]);
        $actorName = $actorRow ? trim(((string)($actorRow['first_name'] ?? '')) . ' ' . ((string)($actorRow['last_name'] ?? ''))) : '';
        $isAdminActor = ($actorRow ? (($actorRow['role'] ?? '') === 'admin') : (stripos($actorContext, 'admin') !== false));
        $actorRoleLabel = $isAdminActor ? 'Super Admin' : 'Frontdesk Staff';
        $actorDisplay = $actorName !== '' ? "{$actorRoleLabel} ({$actorName})" : $actorRoleLabel;
        $moduleTag = $isAdminActor ? 'Admin Module' : 'Staff Finance';
        $actorTitle = $isAdminActor ? 'Administration' : 'the Frontdesk team';
        $actorShort = $actorName !== '' ? "{$actorRoleLabel} {$actorName} (#{$actorId})" : ($isAdminActor ? "Admin #$actorId" : "Staff #$actorId");

        $vName = !empty($pay['verifier_first_name'])
            ? trim($pay['verifier_first_name'] . ' ' . ($pay['verifier_last_name'] ?? ''))
            : 'Staff/Admin';
        $vRole = (($pay['verifier_role'] ?? '') === 'admin') ? 'Super Admin' : 'Frontdesk Staff';

        if ($decision === 'verify') {
            if ($pay['status'] === 'verified') {
                if ($startedTx && $pdo->inTransaction()) $pdo->rollBack();
                $when = !empty($pay['verified_at']) ? formatDate($pay['verified_at'], 'M d, Y h:i A') : 'earlier';
                return [
                    'ok' => true,
                    'flash_type' => 'info',
                    'message' => "Already Verified: Payment #$payId for Booking #{$pay['booking_code']} was already approved by $vRole ($vName) on $when. Automatically synchronized!"
                ];
            }

            if (in_array($pay['booking_status'], ['cancelled', 'rejected'], true)) {
                if ($startedTx && $pdo->inTransaction()) $pdo->rollBack();
                return [
                    'ok' => false,
                    'flash_type' => 'error',
                    'message' => "Cannot approve Payment #$payId: Booking #{$pay['booking_code']} is already " . strtoupper((string)$pay['booking_status']) . ". Reject this receipt or reinstate the booking first."
                ];
            }

            if ($pay['booking_status'] === 'pending') {
                $conflict = findConflictingBooking((int)$pay['room_id'], $pay['check_in'], $pay['check_out'], (int)$pay['booking_id']);
                if ($conflict) {
                    if ($startedTx && $pdo->inTransaction()) $pdo->rollBack();
                    return [
                        'ok' => false,
                        'flash_type' => 'error',
                        'message' => "Cannot approve Payment #$payId: Booking #{$pay['booking_code']} overlaps with Booking #{$conflict['booking_code']} (" . formatDate($conflict['check_in'], 'M d') . " - " . formatDate($conflict['check_out'], 'M d') . ")."
                    ];
                }
            }

            dbExec("UPDATE payments SET status = 'verified', verified_by = ?, verified_at = NOW() WHERE id = ?", [$actorId, $payId]);
            dbExec("UPDATE bookings SET status = 'confirmed', accepted_by = COALESCE(accepted_by, ?), accepted_at = COALESCE(accepted_at, NOW()), cancelled_reason = NULL WHERE id = ? AND status IN ('pending', 'confirmed')", [$actorId, $pay['booking_id']]);
            if ($startedTx && $pdo->inTransaction()) $pdo->commit();

            createNotification(
                (int)$pay['user_id'],
                $isAdminActor ? 'Payment Verified & Booking Confirmed' : 'Payment Verified by Staff',
                "Your payment for Booking #{$pay['booking_code']} has been verified by {$actorDisplay}.",
                'payment',
                'my-bookings.php'
            );
            auditLog(
                $isAdminActor ? 'Verified Payment' : 'Staff Verified Payment',
                $moduleTag,
                "Payment #$payId for Booking #{$pay['booking_code']} verified by $actorShort"
            );
            return [
                'ok' => true,
                'flash_type' => 'success',
                'message' => "Payment for Booking #{$pay['booking_code']} verified and confirmed successfully by {$actorDisplay}."
            ];
        }

        // ---- Reject (pending payment) OR Cancel (pending/verified payment) ----
        $cleanReason = trim($reason);
        $wasVerified = ($pay['status'] === 'verified');

        if ($decision === 'reject' && $wasVerified) {
            if ($startedTx && $pdo->inTransaction()) $pdo->rollBack();
            $when = !empty($pay['verified_at']) ? formatDate($pay['verified_at'], 'M d, Y h:i A') : 'earlier';
            return [
                'ok' => true,
                'flash_type' => 'info',
                'message' => "Already Verified: Payment #$payId for Booking #{$pay['booking_code']} was already approved by $vRole ($vName) on $when. Use Cancel Payment if you need to cancel the booking."
            ];
        }

        if ($decision === 'cancel' && $pay['booking_status'] === 'checked_out') {
            if ($startedTx && $pdo->inTransaction()) $pdo->rollBack();
            return [
                'ok' => false,
                'flash_type' => 'error',
                'message' => "Cannot cancel Payment #$payId: Booking #{$pay['booking_code']} has already checked out."
            ];
        }

        if (in_array($pay['status'], ['rejected', 'refunded'], true)) {
            if ($startedTx && $pdo->inTransaction()) $pdo->rollBack();
            return [
                'ok' => true,
                'flash_type' => 'info',
                'message' => "Payment #$payId for Booking #{$pay['booking_code']} is already marked as " . strtoupper((string)$pay['status']) . "."
            ];
        }

        $targetPayStatus = $wasVerified ? 'refunded' : 'rejected';
        $cancelReason = $cleanReason !== ''
            ? $cleanReason
            : ($wasVerified ? "Payment & booking cancelled by {$actorDisplay}" : "Payment rejected & booking cancelled by {$actorDisplay}");
        $noteEntry = ($wasVerified ? "Cancelled by {$actorDisplay}: " : "Rejected by {$actorDisplay}: ") . $cancelReason;

        dbExec(
            "UPDATE payments
             SET status = ?,
                 verified_by = ?,
                 verified_at = NOW(),
                 notes = CASE
                     WHEN notes IS NULL OR notes = '' THEN ?
                     ELSE CONCAT(notes, ' | ', ?)
                 END
             WHERE id = ?",
            [$targetPayStatus, $actorId, $noteEntry, $noteEntry, $payId]
        );

        // Check whether any OTHER verified payment remains for this booking (e.g. extra bed payment vs base stay)
        $otherVerified = dbRow(
            "SELECT id FROM payments WHERE booking_id = ? AND id != ? AND status = 'verified' LIMIT 1",
            [(int)$pay['booking_id'], $payId]
        );

        $bookingCancelled = false;
        if (($decision === 'cancel' || !$otherVerified) && in_array($pay['booking_status'], ['pending', 'confirmed', 'checked_in'], true)) {
            $wasCheckedIn = ($pay['booking_status'] === 'checked_in');
            dbExec(
                "UPDATE bookings
                 SET status = 'cancelled',
                     cancelled_at = NOW(),
                     cancelled_reason = ?
                 WHERE id = ? AND status IN ('pending', 'confirmed', 'checked_in')",
                [$cancelReason, (int)$pay['booking_id']]
            );
            // Also clean up any other pending/verified payments if full booking cancel
            if ($decision === 'cancel') {
                dbExec(
                    "UPDATE payments
                     SET status = CASE WHEN status = 'verified' THEN 'refunded' ELSE 'rejected' END,
                         verified_by = ?,
                         verified_at = NOW(),
                         notes = CASE
                             WHEN notes IS NULL OR notes = '' THEN ?
                             ELSE CONCAT(notes, ' | ', ?)
                         END
                     WHERE booking_id = ? AND id != ? AND status IN ('pending', 'verified')",
                    [$actorId, $noteEntry, $noteEntry, (int)$pay['booking_id'], $payId]
                );
            }
            if ($wasCheckedIn) {
                releaseRoomOccupancyIfIdle((int)$pay['room_id'], (int)$pay['booking_id']);
            }
            $bookingCancelled = true;
        }

        if ($startedTx && $pdo->inTransaction()) $pdo->commit();

        $dateRangeLabel = formatDate($pay['check_in'], 'M d, Y') . ' – ' . formatDate($pay['check_out'], 'M d, Y');
        if ($bookingCancelled) {
            createNotification(
                (int)$pay['user_id'],
                'Booking & Payment Cancelled',
                "Your booking #{$pay['booking_code']} ({$pay['room_name']}, {$dateRangeLabel}) was cancelled by {$actorDisplay}. Reason: {$cancelReason}",
                'alert',
                'my-bookings.php'
            );
        } else {
            createNotification(
                (int)$pay['user_id'],
                'Payment Receipt Rejected',
                "Your receipt for Booking #{$pay['booking_code']} was rejected by {$actorDisplay}. Reason: {$cancelReason}",
                'alert',
                'payment-history.php'
            );
        }

        $auditAction = $wasVerified
            ? ($isAdminActor ? 'Cancelled Payment & Booking' : 'Staff Cancelled Payment & Booking')
            : ($isAdminActor ? 'Rejected Payment & Cancelled Booking' : 'Staff Rejected Payment & Cancelled Booking');
        auditLog(
            $auditAction,
            $moduleTag,
            "Payment #$payId for Booking #{$pay['booking_code']} marked {$targetPayStatus} by $actorShort." . ($bookingCancelled ? " Parent booking cancelled and room dates released. Reason: {$cancelReason}" : " Reason: {$cancelReason}")
        );

        return [
            'ok' => true,
            'flash_type' => 'warning',
            'booking_cancelled' => $bookingCancelled,
            'message' => $bookingCancelled
                ? "Payment #$payId and Booking #{$pay['booking_code']} have been cancelled. The room dates ({$dateRangeLabel}) are now open for other guests."
                : "Payment #$payId for Booking #{$pay['booking_code']} has been marked as {$targetPayStatus}."
        ];
    } catch (\Throwable $e) {
        if ($startedTx && $pdo->inTransaction()) {
            $pdo->rollBack();
        }
        if (function_exists('logError')) {
            logError("processPaymentDecision failed: " . $e->getMessage(), ['payment_id' => $payId]);
        }
        return ['ok' => false, 'flash_type' => 'error', 'message' => 'Failed to process payment decision. Please try again.'];
    }
}

/**
 * Validate, deduplicate, and save a guest review for a booking or General Stay.
 */
function submitUserReview(int $userId, int $bookingId, int $rating, string $comment, string $title = '', string $sourceModule = 'User Module'): array {
    $comment = trim($comment);
    $title   = trim($title);

    if ($rating < 1 || $rating > 5 || $comment === '') {
        return ['ok' => false, 'flash_type' => 'error', 'message' => 'Please provide a star rating (1-5) and write your review comment.'];
    }

    $targetRoomId    = null;
    $targetBookingId = null;
    $bookingCode     = '';

    if ($bookingId > 0) {
        $bk = dbRow("SELECT id, room_id, booking_code, status FROM bookings WHERE id = ? AND user_id = ?", [$bookingId, $userId]);
        if (!$bk) {
            return ['ok' => false, 'flash_type' => 'error', 'message' => 'Invalid booking selected for review.'];
        }
        if (!in_array($bk['status'] ?? '', ['confirmed', 'checked_in', 'checked_out'], true)) {
            return ['ok' => false, 'flash_type' => 'error', 'message' => 'Only confirmed, checked-in, or completed stays can be reviewed.'];
        }
        $existingReview = dbRow("SELECT id FROM reviews WHERE booking_id = ? LIMIT 1", [$bookingId]);
        if ($existingReview) {
            return ['ok' => false, 'flash_type' => 'error', 'message' => "You have already submitted a review for Booking #{$bk['booking_code']}."];
        }
        $targetBookingId = (int)$bk['id'];
        $targetRoomId    = (int)$bk['room_id'];
        $bookingCode     = $bk['booking_code'];
    } else {
        // General Stay review: optionally tag the user's most recent completed/confirmed room if any
        $latestBk = dbRow("SELECT room_id FROM bookings WHERE user_id = ? AND status IN ('confirmed', 'checked_in', 'checked_out') ORDER BY id DESC LIMIT 1", [$userId]);
        if ($latestBk) {
            $targetRoomId = (int)$latestBk['room_id'];
        }
    }

    dbInsert(
        "INSERT INTO reviews (user_id, room_id, booking_id, rating, title, comment, status) 
         VALUES (?, ?, ?, ?, ?, ?, 'approved')",
        [$userId, $targetRoomId, $targetBookingId, $rating, $title !== '' ? $title : null, $comment]
    );

    if (function_exists('auditLog')) {
        $actionLabel = ($sourceModule === 'Homepage') ? 'Submitted Homepage Review' : 'Submitted Room Review';
        $detailSuffix = $bookingCode ? " for Booking #$bookingCode" : ' (General Stay)';
        auditLog($actionLabel, 'User Module', "Review submitted by User #$userId" . $detailSuffix);
    }

    return ['ok' => true, 'flash_type' => 'success', 'message' => 'Thank you! Your review has been published and is now live in Customer Reviews.'];
}

/**
 * Release 'occupied' room status if no other booking for that room remains checked_in.
 * Returns true if the room became idle (and was transitioned to $idleStatus), false if another guest remains checked in.
 */
function releaseRoomOccupancyIfIdle(int $roomId, int $excludeBookingId = 0, string $idleStatus = 'available'): bool {
    if (!in_array($idleStatus, ['available', 'dirty'], true)) {
        $idleStatus = 'available';
    }
    $otherActive = dbRow(
        "SELECT id FROM bookings WHERE room_id = ? AND status = 'checked_in' AND id != ? LIMIT 1",
        [$roomId, $excludeBookingId]
    );
    if ($otherActive) {
        dbExec("UPDATE rooms SET status = 'occupied' WHERE id = ?", [$roomId]);
        return false;
    }
    if ($idleStatus === 'dirty') {
        dbExec("UPDATE rooms SET status = 'dirty' WHERE id = ? AND status != 'maintenance'", [$roomId]);
    } else {
        dbExec("UPDATE rooms SET status = 'available' WHERE id = ? AND status = 'occupied'", [$roomId]);
    }
    return true;
}

/**
 * Hash a raw password-reset session watch token using SHA-256 before storing in DB.
 */
function hashResetRequestToken(string $rawToken): string {
    return hash('sha256', $rawToken);
}

/**
 * Constant-time verification of a session watch token against the stored DB hash.
 */
function verifyResetRequestToken(?string $storedHash, ?string $rawToken): bool {
    if ($storedHash === null || $storedHash === '' || $rawToken === null || $rawToken === '') {
        return false;
    }
    return hash_equals($storedHash, hashResetRequestToken($rawToken));
}

/**
 * Generate a cryptographically secure numeric password reset code (default 6 digits).
 */
function generatePasswordResetCode(int $digits = 6): string {
    $digits = max(6, min(8, $digits));
    $max = (10 ** $digits) - 1;
    return str_pad((string)random_int(0, $max), $digits, '0', STR_PAD_LEFT);
}

/**
 * Normalize user/admin reset code input (strips spaces/dashes, uppercases).
 */
function normalizeResetCode(string $raw): string {
    return strtoupper((string)preg_replace('/[\s\-]+/', '', trim($raw)));
}

/**
 * Hash a normalized password reset code using SHA-256 before storing in DB.
 */
function hashPasswordResetCode(string $code): string {
    return hash('sha256', normalizeResetCode($code));
}

/**
 * Constant-time verification of a submitted reset code against its stored DB hash.
 */
function verifyPasswordResetCode(?string $storedHash, string $submittedCode): bool {
    $normalized = normalizeResetCode($submittedCode);
    if ($storedHash === null || $storedHash === '' || $normalized === '') {
        return false;
    }
    return hash_equals($storedHash, hash('sha256', $normalized));
}

/**
 * Evaluate the live password reset status payload for a session-bound watch.
 * Pure helper (DB-free) so it can be unit-tested thoroughly.
 */
function buildResetStatusPayload(?array $row, array $watch, int $expiryMinutes = 15, ?int $nowTs = null): array {
    $now        = $nowTs ?? time();
    $requestId  = (int)($watch['request_id'] ?? 0);
    $rawToken   = (string)($watch['token'] ?? '');
    $watchEmail = (string)($watch['email'] ?? '');

    if ($rawToken === '') {
        return ['status' => 'none'];
    }

    // Dummy watch for non-existent email — behaves identically to pending (prevents enumeration)
    if ($requestId <= 0) {
        return [
            'status'       => 'pending',
            'email'        => $watchEmail,
            'requested_at' => !empty($watch['created_at']) ? date('M d, Y h:i A', (int)$watch['created_at']) : null,
        ];
    }

    if ($row === null || !verifyResetRequestToken($row['request_token'] ?? null, $rawToken)) {
        return ['status' => 'none'];
    }

    $email  = (string)($row['email'] ?? $watchEmail);
    $status = (string)($row['status'] ?? '');

    if ($status === 'pending') {
        return [
            'status'       => 'pending',
            'email'        => $email,
            'requested_at' => !empty($row['requested_at']) ? formatDate($row['requested_at'], 'M d, Y h:i A') : null,
        ];
    }

    if ($status === 'dismissed') {
        return ['status' => 'none'];
    }

    if ($status === 'completed') {
        $dispatchType = (string)($row['dispatch_type'] ?? '');
        if ($dispatchType === '') {
            if (!empty($row['reset_code']) || !empty($row['reset_code_hash'])) {
                $dispatchType = 'code';
            } elseif (!empty($row['new_password_assigned'])) {
                $dispatchType = 'password';
            } else {
                $dispatchType = 'link';
            }
        }

        $resolvedFormatted = !empty($row['resolved_at'])
            ? formatDate($row['resolved_at'], 'M d, Y h:i A')
            : date('M d, Y h:i A', $now);

        // Absolute auth URLs so popup redirects work from any page path
        $authBase = defined('SITE_URL') ? rtrim((string)SITE_URL, '/') . '/auth/' : '';

        // Primary flow: Admin-dispatched one-time Reset Code
        if ($dispatchType === 'code') {
            if (!empty($row['code_used_at'])) {
                return [
                    'status' => 'acknowledged',
                    'email'  => $email,
                ];
            }

            $resetCode = trim((string)($row['reset_code'] ?? ''));
            $expiresRaw = (string)($row['reset_code_expires'] ?? '');
            $expiresTs = $expiresRaw !== '' ? strtotime($expiresRaw) : false;

            if ($resetCode === '' || ($expiresTs !== false && $expiresTs <= $now)) {
                return [
                    'status' => 'expired',
                    'email'  => $email,
                ];
            }

            return [
                'status'        => 'completed',
                'dispatch_type' => 'code',
                'email'         => $email,
                'resolved_at'   => $resolvedFormatted,
                'reset_code'    => $resetCode,
                'expires_at'    => $expiresTs !== false ? date('h:i A', $expiresTs) : null,
                'viewed'        => !empty($row['user_notified_at']),
                'reset_url'     => $authBase . 'reset-password.php?email=' . urlencode($email),
                'login_url'     => $authBase . 'login.php?email=' . urlencode($email),
            ];
        }

        // Legacy password/link one-time consumption guard
        if (!empty($row['user_notified_at'])) {
            return [
                'status' => 'acknowledged',
                'email'  => $email,
            ];
        }

        // Enforce expiry window after admin resolution
        if (!empty($row['resolved_at'])) {
            $resolvedTs = strtotime((string)$row['resolved_at']);
            if ($resolvedTs !== false && ($now - $resolvedTs) > ($expiryMinutes * 60)) {
                return [
                    'status' => 'expired',
                    'email'  => $email,
                ];
            }
        }

        if ($dispatchType === 'link') {
            $resetToken = (string)($row['reset_token'] ?? '');
            $resetExpiresTs = !empty($row['reset_expires']) ? strtotime((string)$row['reset_expires']) : false;
            if ($resetToken === '' || ($resetExpiresTs !== false && $resetExpiresTs <= $now)) {
                return [
                    'status' => 'expired',
                    'email'  => $email,
                ];
            }
            return [
                'status'        => 'completed',
                'dispatch_type' => 'link',
                'email'         => $email,
                'resolved_at'   => $resolvedFormatted,
                'reset_url'     => $authBase . 'reset-password.php?token=' . urlencode($resetToken),
                'login_url'     => $authBase . 'login.php?email=' . urlencode($email),
            ];
        }

        $newPass = (string)($row['new_password_assigned'] ?? '');
        if ($newPass === '') {
            return [
                'status' => 'expired',
                'email'  => $email,
            ];
        }

        return [
            'status'        => 'completed',
            'dispatch_type' => 'password',
            'email'         => $email,
            'resolved_at'   => $resolvedFormatted,
            'new_password'  => $newPass,
            'login_url'     => $authBase . 'login.php?email=' . urlencode($email),
        ];
    }

    return ['status' => 'none'];
}

/**
 * Mark the current session's watched password reset request as viewed (without clearing the watch).
 */
function markPasswordResetWatchViewed(): void {
    $watch = $_SESSION['password_reset_watch'] ?? null;
    if (!is_array($watch)) {
        return;
    }

    $requestId = (int)($watch['request_id'] ?? 0);
    $rawToken  = (string)($watch['token'] ?? '');

    if ($requestId > 0 && $rawToken !== '' && function_exists('dbRow') && function_exists('dbExec')) {
        try {
            $row = dbRow("SELECT id, request_token FROM password_reset_requests WHERE id = ? LIMIT 1", [$requestId]);
            if ($row && verifyResetRequestToken($row['request_token'] ?? null, $rawToken)) {
                dbExec(
                    "UPDATE password_reset_requests SET user_notified_at = COALESCE(user_notified_at, ?) WHERE id = ?",
                    [appNowSql(), $requestId]
                );
            }
        } catch (\Throwable $e) {
            // Non-fatal
        }
    }
}

/**
 * Mark the current session's watched password reset request as acknowledged and clear session watch.
 */
function consumePasswordResetWatch(): void {
    markPasswordResetWatchViewed();
    unset($_SESSION['password_reset_watch']);
}

/**
 * Sanitize and bound multi-turn AI chat history (prevents prompt injection and oversized payloads).
 */
function normalizeAiChatHistory(array $history, int $maxMessages = 10, int $maxCharsPerMsg = 600): array {
    $clean = [];
    foreach ($history as $item) {
        if (!is_array($item)) {
            continue;
        }
        $role = strtolower(trim((string)($item['role'] ?? '')));
        if (!in_array($role, ['user', 'assistant'], true)) {
            continue;
        }
        $content = trim((string)($item['content'] ?? ''));
        if ($content === '') {
            continue;
        }
        if (mb_strlen($content, 'UTF-8') > $maxCharsPerMsg) {
            $content = mb_substr($content, 0, $maxCharsPerMsg, 'UTF-8') . '…';
        }
        $clean[] = [
            'role'    => $role,
            'content' => $content,
        ];
    }

    if ($maxMessages > 0 && count($clean) > $maxMessages) {
        $clean = array_slice($clean, -$maxMessages);
    }

    return $clean;
}

/**
 * Extract allowlisted structured action markers ([[BOOK_ROOM:7]], [[GOTO:my_bookings]], [[VIEW_ROOMS:Dorm]])
 * from an AI response and strip all bracket markers cleanly from visible text.
 */
function parseAiActionMarkers(string $rawText): array {
    $allowedRoutes = [
        'rooms', 'my_bookings', 'payment', 'payment_history', 'profile', 'ai_recommend',
        'reviews', 'notifications', 'contact', 'about', 'forgot_password', 'login', 'register', 'dashboard'
    ];

    $roomIds = [];
    $routes = [];
    $roomQueries = [];

    $cleanText = preg_replace_callback('/\[\[\s*([A-Z_]+)\s*:\s*([^\]]+?)\s*\]\]/i', function (array $m) use (&$roomIds, &$routes, &$roomQueries, $allowedRoutes): string {
        $cmd = strtoupper(trim($m[1]));
        $arg = trim($m[2]);

        if ($cmd === 'BOOK_ROOM') {
            $id = (int)preg_replace('/[^0-9]/', '', $arg);
            if ($id > 0 && !in_array($id, $roomIds, true)) {
                $roomIds[] = $id;
            }
        } elseif ($cmd === 'GOTO') {
            $key = strtolower(preg_replace('/[^a-z0-9_]/i', '', $arg));
            if (in_array($key, $allowedRoutes, true) && !in_array($key, $routes, true)) {
                $routes[] = $key;
            }
        } elseif ($cmd === 'VIEW_ROOMS') {
            $q = trim(preg_replace('/[^\p{L}\p{N}\s\-]/u', '', $arg));
            if ($q !== '') {
                $q = mb_substr($q, 0, 60, 'UTF-8');
                if (!in_array($q, $roomQueries, true)) {
                    $roomQueries[] = $q;
                }
            }
        }

        return '';
    }, $rawText);

    // Strip any stray unparsed [[...]] markers so raw tags never leak to the UI
    $cleanText = preg_replace('/\[\[[^\]]*\]\]/', '', (string)$cleanText);
    $cleanText = preg_replace("/\n{3,}/", "\n\n", trim((string)$cleanText));

    return [
        'clean_text'   => $cleanText,
        'room_ids'     => $roomIds,
        'routes'       => $routes,
        'room_queries' => $roomQueries,
    ];
}

/**
 * Convert an AI response (HTML or Markdown) into clean, natural plain text for Text-to-Speech.
 */
function aiPlainTextForSpeech(string $text): string {
    $parsed = parseAiActionMarkers($text);
    $plain = $parsed['clean_text'];

    // Preserve natural sentence pauses at line breaks and list boundaries
    $plain = preg_replace('/<(?:br\s*\/?|\/p|\/li|\/div|\/ol|\/ul)>/i', '. ', $plain);
    $plain = preg_replace('/<li\b[^>]*>/i', ' ', $plain);
    $plain = strip_tags($plain);
    $plain = html_entity_decode($plain, ENT_QUOTES | ENT_HTML5, 'UTF-8');

    // Remove markdown formatting tokens and URLs
    $plain = preg_replace('/https?:\/\/\S+/i', '', $plain);
    $plain = preg_replace('/[*_`#~]+/', '', $plain);
    $plain = str_replace(['•', '—', '–'], [', ', ', ', ' '], $plain);
    $plain = preg_replace('/\s*(?:→|->|&rarr;)\s*/iu', ', ', $plain);

    // Strip emoji / pictograph Unicode blocks & zero-width joiners so TTS sounds natural
    $plain = preg_replace('/[\x{1F1E6}-\x{1F1FF}\x{1F300}-\x{1FAFF}\x{2600}-\x{27BF}\x{FE0E}\x{FE0F}\x{200D}]/u', '', $plain);

    // Normalize punctuation & whitespace
    $plain = preg_replace('/\s*,\s*,+/', ', ', $plain);
    $plain = preg_replace('/\s*\.\s*(?:,\s*|\.+)+/', '. ', $plain);
    $plain = preg_replace('/\s+/', ' ', $plain);

    return trim((string)$plain);
}

/**
 * Normalize plain text specifically for natural Tagalog ('tl') or English ('en') speech pronunciation
 * (handles currency, rates, room codes, slashes, acronyms, and all-caps names).
 */
function formatAiSpeechScript(string $text, string $lang = 'tl'): string {
    $s = aiPlainTextForSpeech($text);
    if ($s === '') {
        return '';
    }

    $isTl = ($lang !== 'en');

    // Normalize all-caps account holder name and social handles so TTS reads them as names, not acronyms
    $s = preg_replace('/\bWILLY\s+GAILO\b/u', 'Willy Gailo', $s);
    $s = preg_replace('/\(\s*@[a-zA-Z0-9_.]+\s*\)/u', '', $s);
    $s = preg_replace('/@([a-zA-Z0-9_.]+)/u', 'at $1', $s);

    // Currency & rate units (e.g., "₱350/bed·night", "₱1,500.00 / night", "₱1,250.50")
    $s = preg_replace('/₱\s*([\d,]+)\.00\b/u', '$1 pesos', $s);
    if ($isTl) {
        $s = preg_replace('/₱\s*([\d,]+)\.(\d{2})\b/u', '$1 pesos at $2 centavos', $s);
    } else {
        $s = preg_replace('/₱\s*([\d,]+)\.(\d{2})\b/u', '$1 pesos and $2 cents', $s);
    }
    $s = preg_replace('/₱\s*([\d,]+)\b/u', '$1 pesos', $s);
    $s = str_replace('₱', 'pesos ', $s);

    // Clear pronunciation of times, percentages, and promo codes
    $s = preg_replace('/\b(\d{1,2}):00\s*(AM|PM)\b/iu', '$1 $2', $s);
    $s = preg_replace('/\b(\d+(?:\.\d+)?)\s*%\s*OFF\b/iu', '$1 percent off', $s);
    $s = preg_replace('/\bWELCOME10\b/u', 'Welcome 10', $s);
    $s = preg_replace('/\bLONGSTAY20\b/u', 'Longstay 20', $s);
    $s = preg_replace('/\bSUMMER500\b/u', 'Summer 500', $s);

    if ($isTl) {
        $s = preg_replace('/\s*\/\s*bed\s*[·\/.]\s*night\b/iu', ' bawat kama kada gabi', $s);
        $s = preg_replace('/\s*\/\s*(?:gabi|night)\b/iu', ' bawat gabi', $s);
        $s = preg_replace('/\b(\d+)\s*\+\s*nights?\b/iu', '$1 o higit pang gabi', $s);
        $s = preg_replace('/\bcheck-in\s*\/\s*(?:check-)?out\b/iu', 'check-in at check-out', $s);
        $s = preg_replace('/\bgcash\s*\/\s*maya\b/iu', 'G-Cash o Maya', $s);
        $s = preg_replace('/\bmaya\s*\/\s*gcash\b/iu', 'Maya o G-Cash', $s);
        $s = preg_replace('/\bmaya\s*\/\s*instapay\b/iu', 'Maya o InstaPay', $s);
        $s = preg_replace('/\bfrontdesk\s*\/\s*admin\b/iu', 'Frontdesk o Admin', $s);
        $s = preg_replace('/\bjpg\s*\/\s*png\s*\/\s*webp\s*\/\s*pdf\b/iu', 'J P G, P N G, Web P, o P D F', $s);
        $s = preg_replace('/\bjpg\s*\/\s*png\s*\/\s*pdf\b/iu', 'J P G, P N G, o P D F', $s);
        $s = preg_replace('/\b(\d+)\s*pax\b/iu', '$1 katao', $s);
    } else {
        $s = preg_replace('/\s*\/\s*bed\s*[·\/.]\s*night\b/iu', ' per bed per night', $s);
        $s = preg_replace('/\s*\/\s*(?:night|gabi)\b/iu', ' per night', $s);
        $s = preg_replace('/\b(\d+)\s*\+\s*nights?\b/iu', '$1 or more nights', $s);
        $s = preg_replace('/\bcheck-in\s*\/\s*(?:check-)?out\b/iu', 'check-in and check-out', $s);
        $s = preg_replace('/\bgcash\s*\/\s*maya\b/iu', 'G-Cash or Maya', $s);
        $s = preg_replace('/\bmaya\s*\/\s*gcash\b/iu', 'Maya or G-Cash', $s);
        $s = preg_replace('/\bmaya\s*\/\s*instapay\b/iu', 'Maya or InstaPay', $s);
        $s = preg_replace('/\bfrontdesk\s*\/\s*admin\b/iu', 'Frontdesk or Admin', $s);
        $s = preg_replace('/\bjpg\s*\/\s*png\s*\/\s*webp\s*\/\s*pdf\b/iu', 'J P G, P N G, Web P, or P D F', $s);
        $s = preg_replace('/\bjpg\s*\/\s*png\s*\/\s*pdf\b/iu', 'J P G, P N G, or P D F', $s);
        $s = preg_replace('/\b(\d+)\s*pax\b/iu', '$1 guests', $s);
    }

    // Shared hotel abbreviations, room codes, & technical units
    $s = preg_replace('/\b24\/7\b/u', '24 7', $s);
    $s = preg_replace('/\b(\d+)\s*Mbps\b/iu', '$1 megabits per second', $s);
    $s = preg_replace('/\bRoom\s*#\s*([A-Za-z0-9]+)\b/iu', 'Room $1', $s);
    $s = preg_replace('/#([A-Z]{2,4}-[A-Z0-9-]+)/u', '$1', $s);
    $s = preg_replace('/\bD0([1-9])\b/u', 'D zero $1', $s);
    $s = preg_replace('/\bGCash\b/iu', 'G-Cash', $s);
    $s = preg_replace('/\bAI\b/u', 'A I', $s);
    $s = preg_replace('/\bIDs\b/u', 'I Ds', $s);
    $s = preg_replace('/\bID\b/u', 'I D', $s);
    $s = preg_replace('/\bOTP\b/u', 'O T P', $s);
    $s = preg_replace('/\bSMS\b/u', 'S M S', $s);
    $s = preg_replace('/\bKYC\b/u', 'K Y C', $s);
    $s = preg_replace('/\bQR\b/u', 'Q R', $s);
    $s = preg_replace('/\bCCTV\b/u', 'C C T V', $s);
    $s = preg_replace('/\bPDF\b/u', 'P D F', $s);
    $s = preg_replace('/\bAir\s+Con\b/iu', 'Aircon', $s);
    $s = preg_replace('/\bWiFi\b/iu', 'Wi-Fi', $s);

    // Replace remaining word/word slashes and middle-dot separators cleanly
    $slashWord = $isTl ? ' o ' : ' or ';
    $s = preg_replace('/(?<=\p{L})\s*\/\s*(?=\p{L})/u', $slashWord, $s);
    $s = preg_replace('/\s+·\s+/u', ', ', (string)$s);

    $s = preg_replace('/\s+/', ' ', (string)$s);
    return trim((string)$s);
}

/**
 * Return the catalog of available neural TTS voice presets for Marvi AI.
 */
function getAiTtsVoicePresets(): array {
    return [
        'ph_female' => [
            'label'       => 'PH Bilingual — Female (Blessica + Rosa) [Recommended]',
            'description' => 'Native Filipino Tagalog (Blessica) paired with Philippine English (Rosa) for a consistent Filipino concierge tone.',
            'tl_primary'  => 'fil-PH-BlessicaNeural',
            'tl_fallback' => 'fil-PH-AngeloNeural',
            'en_primary'  => 'en-PH-RosaNeural',
            'en_fallback' => 'en-US-AvaMultilingualNeural',
        ],
        'ph_male' => [
            'label'       => 'PH Bilingual — Male (Angelo + James)',
            'description' => 'Native Filipino Tagalog (Angelo) paired with Philippine English (James) male voice.',
            'tl_primary'  => 'fil-PH-AngeloNeural',
            'tl_fallback' => 'fil-PH-BlessicaNeural',
            'en_primary'  => 'en-PH-JamesNeural',
            'en_fallback' => 'en-US-AndrewMultilingualNeural',
        ],
        'multilingual_ava' => [
            'label'       => 'Multilingual Smooth — Female (Ava Multilingual)',
            'description' => 'Single expressive neural voice for both English and Taglish (very smooth English, light global accent on pure Tagalog).',
            'tl_primary'  => 'en-US-AvaMultilingualNeural',
            'tl_fallback' => 'fil-PH-BlessicaNeural',
            'en_primary'  => 'en-US-AvaMultilingualNeural',
            'en_fallback' => 'en-PH-RosaNeural',
        ],
        'multilingual_andrew' => [
            'label'       => 'Multilingual Smooth — Male (Andrew Multilingual)',
            'description' => 'Single warm male multilingual voice for both English and Taglish.',
            'tl_primary'  => 'en-US-AndrewMultilingualNeural',
            'tl_fallback' => 'fil-PH-AngeloNeural',
            'en_primary'  => 'en-US-AndrewMultilingualNeural',
            'en_fallback' => 'en-PH-JamesNeural',
        ],
        'classic_jenny' => [
            'label'       => 'Classic Split — Blessica (TL) + Jenny (US EN)',
            'description' => 'Native Filipino Tagalog (Blessica) with US English (Jenny).',
            'tl_primary'  => 'fil-PH-BlessicaNeural',
            'tl_fallback' => 'fil-PH-AngeloNeural',
            'en_primary'  => 'en-US-JennyNeural',
            'en_fallback' => 'en-US-AriaNeural',
        ],
    ];
}

/**
 * Return allowlisted Edge Neural TTS speech rate options.
 */
function getAiTtsSpeechRates(): array {
    return [
        '-10%' => '-10% (Slower / Extra Clear)',
        '-5%'  => '-5% (Slightly Slower)',
        '+0%'  => '+0% (Natural Default)',
        '+5%'  => '+5% (Slightly Faster)',
        '+10%' => '+10% (Faster)',
    ];
}

/**
 * Resolve active TTS voice preset and speech rate from settings or valid overrides.
 */
function resolveAiTtsConfig(?string $presetOverride = null, ?string $rateOverride = null): array {
    $presets = getAiTtsVoicePresets();
    $rates   = getAiTtsSpeechRates();

    $preset = 'ph_female';
    $rate   = '+0%';

    if (function_exists('getSetting')) {
        try {
            $savedPreset = trim((string)getSetting('ai_tts_voice_preset', 'ph_female'));
            if (isset($presets[$savedPreset])) {
                $preset = $savedPreset;
            }
            $savedRate = trim((string)getSetting('ai_tts_rate', '+0%'));
            if (isset($rates[$savedRate])) {
                $rate = $savedRate;
            }
        } catch (\Throwable $e) {
            // Keep defaults when DB/settings are unavailable
        }
    }

    if ($presetOverride !== null) {
        $candPreset = trim($presetOverride);
        if (isset($presets[$candPreset])) {
            $preset = $candPreset;
        }
    }

    if ($rateOverride !== null) {
        $candRate = trim($rateOverride);
        if (isset($rates[$candRate])) {
            $rate = $candRate;
        }
    }

    $cfg = $presets[$preset];

    return [
        'preset'      => $preset,
        'label'       => $cfg['label'],
        'rate'        => $rate,
        'tl_primary'  => $cfg['tl_primary'],
        'tl_fallback' => $cfg['tl_fallback'],
        'en_primary'  => $cfg['en_primary'],
        'en_fallback' => $cfg['en_fallback'],
    ];
}

/**
 * Evaluate room recommendations against a guest's budget, pax count, stay preference, and stay nights.
 * Explicitly identifies budget ceilings ("hanggang dito lang kaya ng budget") and shortfalls
 * instead of returning misleading or empty dead-end results.
 */
function evaluateBudgetRoomMatch(
    array $rooms,
    float $budget,
    int $guests = 1,
    string $preference = 'any',
    int $nights = 1
): array {
    $guests = max(1, $guests);
    $nights = max(1, $nights);
    $budget = max(0.0, $budget);
    $preference = in_array($preference, ['any', 'budget', 'luxury'], true) ? $preference : 'any';

    if (empty($rooms)) {
        return [
            'status'            => 'no_availability',
            'rooms'             => [],
            'ceiling_room'      => null,
            'next_tier_room'    => null,
            'cheapest_room'     => null,
            'shortfall'         => 0.0,
            'min_hotel_rate'    => 0.0,
            'multi_dorm_option' => null,
            'pax_exceeded'      => false,
        ];
    }

    $enrich = static function (array $r) use ($budget, $nights): array {
        $price = (float)($r['price_per_night'] ?? 0);
        $r['_is_dorm']         = !empty($r['is_dorm']) || (stripos((string)($r['type_name'] ?? ''), 'dorm') !== false);
        $r['_is_available']    = strtolower((string)($r['status'] ?? 'available')) === 'available';
        $r['_shortfall']       = ($budget > 0) ? max(0.0, round($price - $budget, 2)) : 0.0;
        $r['_savings']         = ($budget > 0) ? max(0.0, round($budget - $price, 2)) : 0.0;
        $r['_is_short']        = ($budget > 0 && $price > $budget);
        $r['_total_for_stay']  = round($price * $nights, 2);
        return $r;
    };

    $enriched = array_map($enrich, $rooms);
    $allPrices = array_map(static fn($r) => (float)($r['price_per_night'] ?? 0), $enriched);
    $minHotelRate = !empty($allPrices) ? min($allPrices) : 0.0;

    // Multi-bed dormitory option when group size exceeds 1 pax
    $multiDormOption = null;
    $dormRooms = array_values(array_filter($enriched, static fn($r) => $r['_is_dorm']));
    if ($guests > 1 && !empty($dormRooms)) {
        usort($dormRooms, static function ($a, $b) {
            if ($a['_is_available'] !== $b['_is_available']) {
                return $a['_is_available'] ? -1 : 1;
            }
            return (float)$a['price_per_night'] <=> (float)$b['price_per_night'];
        });
        $bestDorm = $dormRooms[0];
        $multiTotal = round((float)$bestDorm['price_per_night'] * $guests, 2);
        $multiShortfall = ($budget > 0) ? max(0.0, round($multiTotal - $budget, 2)) : 0.0;
        $multiDormOption = [
            'room'            => $bestDorm,
            'beds_needed'     => $guests,
            'total_per_night' => $multiTotal,
            'shortfall'       => $multiShortfall,
            'affordable'      => ($budget <= 0 || $multiTotal <= $budget),
        ];
    }

    $paxEligible = array_values(array_filter($enriched, static fn($r) => (int)($r['capacity'] ?? 1) >= $guests));
    $paxExceeded = false;
    if (empty($paxEligible)) {
        $paxExceeded = true;
        $paxEligible = $enriched;
    }

    $sortByPriceAsc = static function (array $a, array $b): int {
        if ($a['_is_available'] !== $b['_is_available']) {
            return $a['_is_available'] ? -1 : 1;
        }
        return (float)$a['price_per_night'] <=> (float)$b['price_per_night'];
    };

    $sortByPriceDesc = static function (array $a, array $b): int {
        if ($a['_is_available'] !== $b['_is_available']) {
            return $a['_is_available'] ? -1 : 1;
        }
        $cmp = (float)$b['price_per_night'] <=> (float)$a['price_per_night'];
        if ($cmp !== 0) {
            return $cmp;
        }
        return (int)($a['capacity'] ?? 1) <=> (int)($b['capacity'] ?? 1);
    };

    // No budget limit set
    if ($budget <= 0.0) {
        $list = $paxEligible;
        if ($preference === 'luxury') {
            usort($list, $sortByPriceDesc);
        } elseif ($preference === 'budget') {
            usort($list, $sortByPriceAsc);
        } else {
            usort($list, static function ($a, $b) {
                if ($a['_is_available'] !== $b['_is_available']) {
                    return $a['_is_available'] ? -1 : 1;
                }
                $capCmp = (int)($a['capacity'] ?? 1) <=> (int)($b['capacity'] ?? 1);
                return $capCmp !== 0 ? $capCmp : ((float)$a['price_per_night'] <=> (float)$b['price_per_night']);
            });
        }
        return [
            'status'            => $paxExceeded ? 'pax_exceeded' : 'no_budget_limit',
            'rooms'             => array_slice($list, 0, 6),
            'ceiling_room'      => null,
            'next_tier_room'    => null,
            'cheapest_room'     => null,
            'shortfall'         => 0.0,
            'min_hotel_rate'    => $minHotelRate,
            'multi_dorm_option' => $multiDormOption,
            'pax_exceeded'      => $paxExceeded,
        ];
    }

    $affordable = array_values(array_filter($paxEligible, static fn($r) => (float)$r['price_per_night'] <= $budget));
    $aboveBudget = array_values(array_filter($paxEligible, static fn($r) => (float)$r['price_per_night'] > $budget));
    usort($aboveBudget, $sortByPriceAsc);
    $nextTierRoom = $aboveBudget[0] ?? null;

    if (!empty($affordable)) {
        $sortedByCeiling = $affordable;
        usort($sortedByCeiling, $sortByPriceDesc);
        $ceilingRoom = $sortedByCeiling[0];

        $sortedResults = $affordable;
        if ($preference === 'budget') {
            usort($sortedResults, $sortByPriceAsc);
        } else {
            // For both 'any' (Balanced) and 'luxury', prioritize the highest-value room within budget
            usort($sortedResults, $sortByPriceDesc);
        }

        // Check if user specifically requested Deluxe/Suites ('luxury') but budget only reaches Standard/Dorm (< ₱1,500)
        $status = 'within_budget';
        if ($paxExceeded) {
            $status = 'pax_exceeded';
        } elseif ($preference === 'luxury') {
            $luxuryAffordable = array_filter($affordable, static fn($r) => (float)$r['price_per_night'] >= 1500.0);
            $luxuryAbove = array_values(array_filter($aboveBudget, static fn($r) => (float)$r['price_per_night'] >= 1500.0));
            if (empty($luxuryAffordable) && !empty($luxuryAbove)) {
                $status = 'preference_short';
                $nextTierRoom = $luxuryAbove[0];
            }
        }

        return [
            'status'            => $status,
            'rooms'             => array_slice($sortedResults, 0, 6),
            'ceiling_room'      => $ceilingRoom,
            'next_tier_room'    => $nextTierRoom,
            'cheapest_room'     => null,
            'shortfall'         => $nextTierRoom ? (float)$nextTierRoom['_shortfall'] : 0.0,
            'min_hotel_rate'    => $minHotelRate,
            'multi_dorm_option' => $multiDormOption,
            'pax_exceeded'      => $paxExceeded,
        ];
    }

    // Short budget: no room fits $budget for $guests pax -> show closest lowest-cost options with shortfall
    $fallback = $paxEligible;
    usort($fallback, $sortByPriceAsc);
    $cheapestRoom = $fallback[0] ?? null;

    return [
        'status'            => $paxExceeded ? 'pax_exceeded' : 'short_budget',
        'rooms'             => array_slice($fallback, 0, 6),
        'ceiling_room'      => null,
        'next_tier_room'    => $cheapestRoom,
        'cheapest_room'     => $cheapestRoom,
        'shortfall'         => $cheapestRoom ? (float)$cheapestRoom['_shortfall'] : 0.0,
        'min_hotel_rate'    => $minHotelRate,
        'multi_dorm_option' => $multiDormOption,
        'pax_exceeded'      => $paxExceeded,
    ];
}

/**
 * Return a cache-busted URL for a frontend asset based on file modification time.
 */
function assetUrl(string $subpath): string {
    $clean = ltrim($subpath, '/');
    $diskPath = SITE_ROOT . '/frontend/assets/' . $clean;
    $ver = @filemtime($diskPath) ?: '1';
    return ASSETS_URL . '/' . $clean . '?v=' . $ver;
}

/**
 * Automatically check out active stays and expire un-checked-in bookings whose
 * scheduled check-out date + check-out time (settings.check_out_time) have elapsed.
 */
function autoReleaseExpiredStays(string $idleRoomStatus = 'available'): array {
    if (!in_array($idleRoomStatus, ['available', 'dirty'], true)) {
        $idleRoomStatus = 'available';
    }
    $stats = ['checked_out' => 0, 'expired_noshows' => 0];
    try {
        $checkOutTime = getNormalizedCheckOutTime();
        $nowStr       = date('Y-m-d H:i:s');
        $cutoffExpr   = "CONCAT(b.check_out, ' ', ?, ':00') <= ?";

        // 1. Auto check-out active checked_in bookings whose stay window ended
        $expiredStays = dbRows("
            SELECT b.id, b.booking_code, b.user_id, b.room_id, b.check_out
            FROM bookings b
            WHERE b.status = 'checked_in'
              AND {$cutoffExpr}
        ", [$checkOutTime, $nowStr]);

        foreach ($expiredStays as $stay) {
            $updated = dbExec(
                "UPDATE bookings
                 SET status = 'checked_out', checked_out_at = COALESCE(checked_out_at, NOW())
                 WHERE id = ? AND status = 'checked_in'",
                [(int)$stay['id']]
            );
            if ($updated > 0) {
                releaseRoomOccupancyIfIdle((int)$stay['room_id'], (int)$stay['id'], $idleRoomStatus);
                createNotification(
                    (int)$stay['user_id'],
                    'Stay Completed — Checked Out',
                    "Your stay for Booking #{$stay['booking_code']} reached its scheduled check-out ({$stay['check_out']} {$checkOutTime}) and was automatically marked Checked Out. Thank you for staying with us!",
                    'booking',
                    'reviews.php'
                );
                auditLog(
                    'Booking Auto-Checked Out',
                    'System Daemon',
                    "Booking #{$stay['booking_code']} automatically checked out after scheduled check-out ({$stay['check_out']} {$checkOutTime}) elapsed."
                );
                $stats['checked_out']++;
            }
        }

        // 2. Auto-expire un-checked-in confirmed/pending bookings whose stay window completely ended
        $expiredUnchecked = dbRows("
            SELECT b.id, b.booking_code, b.user_id, b.check_out, b.status
            FROM bookings b
            WHERE b.status IN ('confirmed', 'pending')
              AND {$cutoffExpr}
        ", [$checkOutTime, $nowStr]);

        foreach ($expiredUnchecked as $bk) {
            $reason = "Auto-expired: Scheduled check-out ({$bk['check_out']} {$checkOutTime}) passed without check-in.";
            $updated = dbExec(
                "UPDATE bookings
                 SET status = 'cancelled', cancelled_reason = ?, cancelled_at = COALESCE(cancelled_at, NOW())
                 WHERE id = ? AND status IN ('confirmed', 'pending')",
                [$reason, (int)$bk['id']]
            );
            if ($updated > 0) {
                createNotification(
                    (int)$bk['user_id'],
                    'Reservation Window Ended',
                    "Your reservation #{$bk['booking_code']} expired because the scheduled check-out ({$bk['check_out']} {$checkOutTime}) passed without check-in.",
                    'alert',
                    'my-bookings.php'
                );
                auditLog(
                    'Booking Auto-Expired',
                    'System Daemon',
                    "Booking #{$bk['booking_code']} ({$bk['status']}) auto-cancelled after check-out ({$bk['check_out']} {$checkOutTime}) elapsed."
                );
                $stats['expired_noshows']++;
            }
        }

        // 3. Heal any stale rooms still flagged 'occupied' with zero checked_in bookings remaining
        dbExec(
            "UPDATE rooms r
             SET r.status = ?
             WHERE r.status = 'occupied'
               AND NOT EXISTS (
                   SELECT 1 FROM bookings b WHERE b.room_id = r.id AND b.status = 'checked_in'
               )",
            [$idleRoomStatus]
        );
    } catch (\Throwable $e) {
        if (function_exists('logError')) {
            logError("autoReleaseExpiredStays failed: " . $e->getMessage(), ['exception' => $e]);
        }
    }
    return $stats;
}

/**
 * Throttle autoExpireStaleBookings() and autoReleaseExpiredStays() across dashboards, room boards, and booking portals.
 */
function throttleStaleBookingSweep(int $hoursThreshold = 24, int $cooldownSeconds = 60): void {
    $cacheDir = SITE_ROOT . '/storage/cache';
    $stampFile = $cacheDir . '/stale_booking_sweep.ts';
    $now = time();

    if ($cooldownSeconds > 0 && is_file($stampFile)) {
        $lastRun = (int)@file_get_contents($stampFile);
        if ($lastRun > 0 && ($now - $lastRun) < $cooldownSeconds) {
            return;
        }
    }

    autoExpireStaleBookings($hoursThreshold);
    autoReleaseExpiredStays('available');

    if (!is_dir($cacheDir)) {
        @mkdir($cacheDir, 0775, true);
    }
    if (is_dir($cacheDir) && is_writable($cacheDir)) {
        @file_put_contents($stampFile, (string)$now, LOCK_EX);
    }
}

/**
 * Idempotently ensure temp-credential tracking columns exist on users table (safety bridge if migration 0018 was not yet run).
 */
function ensureTempCredentialSchema(): bool {
    static $ready = null;
    if ($ready !== null) {
        return $ready;
    }
    try {
        $col = dbRow("SHOW COLUMNS FROM `users` LIKE 'temp_password_enc'");
        if ($col) {
            $ready = true;
            return true;
        }
        dbExec("ALTER TABLE `users` ADD COLUMN `temp_password_enc` TEXT DEFAULT NULL AFTER `remember_expires`");
        dbExec("ALTER TABLE `users` ADD COLUMN `password_is_temp` TINYINT(1) NOT NULL DEFAULT 0 AFTER `temp_password_enc`");
        dbExec("ALTER TABLE `users` ADD COLUMN `password_updated_at` DATETIME DEFAULT NULL AFTER `password_is_temp`");
        try {
            $hasMigTable = dbRow("SHOW TABLES LIKE 'schema_migrations'");
            if ($hasMigTable) {
                dbExec("INSERT IGNORE INTO schema_migrations (migration) VALUES ('0018_admin_temp_credentials.sql')");
            }
        } catch (\Throwable $e) {}
        $ready = true;
        return true;
    } catch (\Throwable $e) {
        $ready = false;
        return false;
    }
}

/**
 * Idempotently ensure the password_reset_requests table matches the live-popup & reset-code schema
 * (status ENUM incl. 'dismissed', dispatch_type ENUM incl. 'code', reset_code*, code_used_at, ...).
 * Safety bridge if migrations 0014 / 0016 / 0019 / 0021 were not (fully) applied.
 */
function ensurePasswordResetSchema(): bool {
    static $ready = null;
    if ($ready !== null) {
        return $ready;
    }
    try {
        dbExec("CREATE TABLE IF NOT EXISTS `password_reset_requests` (
            `id`                    INT(11) NOT NULL AUTO_INCREMENT,
            `user_id`               INT(11) DEFAULT NULL,
            `email`                 VARCHAR(191) NOT NULL,
            `phone`                 VARCHAR(30) DEFAULT NULL,
            `request_token`         VARCHAR(64) DEFAULT NULL,
            `status`                ENUM('pending','completed','dismissed') NOT NULL DEFAULT 'pending',
            `dispatch_type`         ENUM('code','password','link') DEFAULT NULL,
            `new_password_assigned` VARCHAR(255) DEFAULT NULL,
            `reset_code`            VARCHAR(16) DEFAULT NULL,
            `reset_code_hash`       VARCHAR(64) DEFAULT NULL,
            `reset_code_expires`    DATETIME DEFAULT NULL,
            `reset_code_attempts`   TINYINT UNSIGNED NOT NULL DEFAULT 0,
            `requested_at`          DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
            `resolved_at`           DATETIME DEFAULT NULL,
            `user_notified_at`      DATETIME DEFAULT NULL,
            `code_used_at`          DATETIME DEFAULT NULL,
            PRIMARY KEY (`id`),
            KEY `idx_prr_status` (`status`),
            KEY `idx_prr_user` (`user_id`),
            KEY `idx_prr_token` (`request_token`),
            KEY `idx_prr_user_code` (`user_id`, `status`, `code_used_at`)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");

        $cols = [];
        foreach (dbRows("SHOW COLUMNS FROM `password_reset_requests`") as $c) {
            $cols[strtolower((string)$c['Field'])] = strtolower((string)$c['Type']);
        }

        // 1. status ENUM must contain pending/completed/dismissed
        $statusType = $cols['status'] ?? '';
        if (strpos($statusType, "'dismissed'") === false || strpos($statusType, "'completed'") === false || strpos($statusType, "'pending'") === false) {
            $values = ['pending', 'completed', 'dismissed'];
            if (preg_match_all("/'([^']*)'/", $statusType, $m)) {
                $values = array_values(array_unique(array_merge($values, $m[1])));
            }
            $enumSql = implode(',', array_map(fn($v) => "'" . str_replace("'", "''", $v) . "'", $values));
            dbExec("ALTER TABLE `password_reset_requests` MODIFY COLUMN `status` ENUM({$enumSql}) NOT NULL DEFAULT 'pending'");
        }

        // 2. Live-popup & reset-code columns
        $adds = [
            'request_token'         => "ADD COLUMN `request_token` VARCHAR(64) DEFAULT NULL",
            'dispatch_type'         => "ADD COLUMN `dispatch_type` ENUM('code','password','link') DEFAULT NULL",
            'new_password_assigned' => "ADD COLUMN `new_password_assigned` VARCHAR(255) DEFAULT NULL",
            'reset_code'            => "ADD COLUMN `reset_code` VARCHAR(16) DEFAULT NULL",
            'reset_code_hash'       => "ADD COLUMN `reset_code_hash` VARCHAR(64) DEFAULT NULL",
            'reset_code_expires'    => "ADD COLUMN `reset_code_expires` DATETIME DEFAULT NULL",
            'reset_code_attempts'   => "ADD COLUMN `reset_code_attempts` TINYINT UNSIGNED NOT NULL DEFAULT 0",
            'resolved_at'           => "ADD COLUMN `resolved_at` DATETIME DEFAULT NULL",
            'user_notified_at'      => "ADD COLUMN `user_notified_at` DATETIME DEFAULT NULL",
            'code_used_at'          => "ADD COLUMN `code_used_at` DATETIME DEFAULT NULL",
        ];
        foreach ($adds as $col => $ddl) {
            if (!isset($cols[$col])) {
                dbExec("ALTER TABLE `password_reset_requests` {$ddl}");
            }
        }

        // 2b. Ensure dispatch_type ENUM includes 'code'
        $dispType = $cols['dispatch_type'] ?? '';
        if ($dispType !== '' && strpos($dispType, "'code'") === false) {
            $dValues = ['code', 'password', 'link'];
            if (preg_match_all("/'([^']*)'/", $dispType, $dm)) {
                $dValues = array_values(array_unique(array_merge($dValues, $dm[1])));
            }
            $dEnumSql = implode(',', array_map(fn($v) => "'" . str_replace("'", "''", $v) . "'", $dValues));
            dbExec("ALTER TABLE `password_reset_requests` MODIFY COLUMN `dispatch_type` ENUM({$dEnumSql}) DEFAULT NULL");
        }

        // 3. Indexes
        if (!dbRow("SHOW INDEX FROM `password_reset_requests` WHERE Key_name = 'idx_prr_token'")) {
            dbExec("ALTER TABLE `password_reset_requests` ADD INDEX `idx_prr_token` (`request_token`)");
        }
        if (!dbRow("SHOW INDEX FROM `password_reset_requests` WHERE Key_name = 'idx_prr_user_code'")) {
            dbExec("ALTER TABLE `password_reset_requests` ADD INDEX `idx_prr_user_code` (`user_id`, `status`, `code_used_at`)");
        }

        try {
            if (dbRow("SHOW TABLES LIKE 'schema_migrations'")) {
                dbExec("INSERT IGNORE INTO schema_migrations (migration) VALUES ('0019_fix_password_reset_status_enum.sql'), ('0021_password_reset_code_flow.sql')");
            }
        } catch (\Throwable $e) {}

        $ready = true;
    } catch (\Throwable $e) {
        error_log('ensurePasswordResetSchema failed: ' . $e->getMessage());
        $ready = false;
    }
    return $ready;
}

/**
 * Current timestamp in PHP's configured timezone (Asia/Manila) for DATETIME columns.
 * Avoids MySQL NOW() vs PHP time() skew when the DB server runs in a different timezone.
 */
function appNowSql(): string {
    return date('Y-m-d H:i:s');
}

/**
 * Resolve 32-byte encryption key for Admin-assigned temporary credentials vault.
 */
function getTempCredentialVaultKey(): string {
    static $key = null;
    if ($key !== null) {
        return $key;
    }
    $envSecret = getenv('MH_CRED_VAULT_KEY');
    if (is_string($envSecret) && $envSecret !== '') {
        $key = hash('sha256', $envSecret, true);
        return $key;
    }
    $keyFile = SITE_ROOT . '/storage/.cred_vault.key';
    if (is_file($keyFile)) {
        $raw = trim((string)@file_get_contents($keyFile));
        if (strlen($raw) === 64 && ctype_xdigit($raw)) {
            $decoded = @hex2bin($raw);
            if ($decoded !== false && strlen($decoded) === 32) {
                $key = $decoded;
                return $key;
            }
        }
    }
    try {
        $generated = random_bytes(32);
        if (!is_dir(dirname($keyFile))) {
            @mkdir(dirname($keyFile), 0775, true);
        }
        if (is_writable(dirname($keyFile))) {
            @file_put_contents($keyFile, bin2hex($generated), LOCK_EX);
            @chmod($keyFile, 0600);
            $key = $generated;
            return $key;
        }
    } catch (\Throwable $e) {}

    $key = hash('sha256', DB_HOST . '|' . DB_NAME . '|' . SITE_ROOT, true);
    return $key;
}

function encryptAdminTempPassword(string $plain): string {
    if ($plain === '' || !extension_loaded('openssl')) {
        return '';
    }
    try {
        $key = getTempCredentialVaultKey();
        $iv  = random_bytes(12);
        $tag = '';
        $ct  = openssl_encrypt($plain, 'aes-256-gcm', $key, OPENSSL_RAW_DATA, $iv, $tag, '', 16);
        if ($ct === false || strlen($tag) !== 16) {
            return '';
        }
        return 'v1:' . base64_encode($iv . $tag . $ct);
    } catch (\Throwable $e) {
        return '';
    }
}

function decryptAdminTempPassword(?string $stored): ?string {
    if ($stored === null || $stored === '' || !extension_loaded('openssl')) {
        return null;
    }
    if (!str_starts_with($stored, 'v1:')) {
        return null;
    }
    $blob = base64_decode(substr($stored, 3), true);
    if ($blob === false || strlen($blob) <= 28) {
        return null;
    }
    $iv  = substr($blob, 0, 12);
    $tag = substr($blob, 12, 16);
    $ct  = substr($blob, 28);
    $plain = openssl_decrypt($ct, 'aes-256-gcm', getTempCredentialVaultKey(), OPENSSL_RAW_DATA, $iv, $tag);
    return ($plain === false || $plain === '') ? null : $plain;
}

/**
 * Store encrypted temporary/initial password assigned by Admin (keeps users.password as Bcrypt).
 */
function setAdminAssignedTempPassword(int $userId, string $plainTempPass): void {
    if ($userId <= 0 || $plainTempPass === '' || !ensureTempCredentialSchema()) {
        return;
    }
    $enc = encryptAdminTempPassword($plainTempPass);
    if ($enc === '') {
        return;
    }
    try {
        dbExec(
            "UPDATE users SET temp_password_enc = ?, password_is_temp = 1, password_updated_at = NOW() WHERE id = ?",
            [$enc, $userId]
        );
    } catch (\Throwable $e) {}
}

/**
 * Clear active Admin temporary password once a user changes their own password.
 */
function clearAdminTempPassword(int $userId): void {
    if ($userId <= 0) {
        return;
    }
    if (ensureTempCredentialSchema()) {
        try {
            dbExec(
                "UPDATE users SET temp_password_enc = NULL, password_is_temp = 0, password_updated_at = NOW() WHERE id = ?",
                [$userId]
            );
        } catch (\Throwable $e) {}
    }
    try {
        dbExec(
            "UPDATE password_reset_requests
             SET new_password_assigned = NULL,
                 reset_code = NULL,
                 reset_code_hash = NULL,
                 status = CASE WHEN status = 'pending' THEN 'dismissed' ELSE status END,
                 resolved_at = COALESCE(resolved_at, ?)
             WHERE user_id = ? AND (new_password_assigned IS NOT NULL OR reset_code IS NOT NULL OR reset_code_hash IS NOT NULL OR status = 'pending')",
            [appNowSql(), $userId]
        );
    } catch (\Throwable $e) {}
}

/**
 * Render an Admin table pill for an active one-time password reset code.
 */
function renderAdminResetCodeBadge(string $code): string {
    $safe = h($code);
    return '<div class="cred-pill-wrap" data-revealed="1" data-secret="' . $safe . '">'
        . '<span class="badge" style="background:rgba(201,168,76,0.18);color:#facc15;border:1px solid rgba(201,168,76,0.45);font-size:0.62rem;padding:2px 5px;">Code</span>'
        . '<span class="cred-value" style="letter-spacing:1.5px;font-weight:700;color:#facc15;">' . $safe . '</span>'
        . '<button type="button" class="cred-btn" onclick="copyTempCredential(this)" title="Copy Reset Code" aria-label="Copy Reset Code"><i class="fa-regular fa-copy"></i></button>'
        . '</div>';
}

/**
 * Return decrypted temporary password for an Admin table row when still active.
 */
function getAdminTempPasswordForRow(array $userRow): ?string {
    if (empty($userRow['password_is_temp']) || empty($userRow['temp_password_enc'])) {
        return null;
    }
    return decryptAdminTempPassword((string)$userRow['temp_password_enc']);
}

/**
 * Idempotently ensure fixed-pricing & extra-person / extra-bed columns exist on bookings/rooms/settings
 * (safety bridge if migration 0022 was not yet executed via CLI).
 */
function ensureBookingPricingAndExtrasSchema(): bool {
    static $ready = null;
    if ($ready !== null) {
        return $ready;
    }
    if (!function_exists('isDbAvailable') || !isDbAvailable()) {
        return false;
    }
    try {
        $cols = [];
        foreach (dbRows("SHOW COLUMNS FROM `bookings`") as $c) {
            $cols[strtolower((string)$c['Field'])] = true;
        }

        $needsMigration = false;
        if (!isset($cols['extra_persons'])) {
            dbExec("ALTER TABLE `bookings` ADD COLUMN `extra_persons` INT(5) NOT NULL DEFAULT 0 AFTER `num_guests`");
            $needsMigration = true;
        }
        if (!isset($cols['extra_beds'])) {
            dbExec("ALTER TABLE `bookings` ADD COLUMN `extra_beds` INT(5) NOT NULL DEFAULT 0 AFTER `extra_persons`");
            $needsMigration = true;
        }
        if (!isset($cols['room_rate'])) {
            dbExec("ALTER TABLE `bookings` ADD COLUMN `room_rate` DECIMAL(10,2) DEFAULT NULL AFTER `nights`");
            $needsMigration = true;
        }
        if (!isset($cols['extra_person_fee'])) {
            dbExec("ALTER TABLE `bookings` ADD COLUMN `extra_person_fee` DECIMAL(10,2) NOT NULL DEFAULT 0.00 AFTER `subtotal`");
            $needsMigration = true;
        }
        if (!isset($cols['extra_bed_fee'])) {
            dbExec("ALTER TABLE `bookings` ADD COLUMN `extra_bed_fee` DECIMAL(10,2) NOT NULL DEFAULT 0.00 AFTER `extra_person_fee`");
            $needsMigration = true;
        }

        if ($needsMigration) {
            dbExec("UPDATE `rooms` SET `weekend_rate` = NULL WHERE `weekend_rate` IS NOT NULL");
            dbExec("UPDATE `bookings` SET `room_rate` = ROUND(`subtotal` / GREATEST(`nights`, 1), 2) WHERE `room_rate` IS NULL");
            dbExec(
                "INSERT IGNORE INTO `settings` (`key`, `value`, `description`) VALUES
                 ('extra_person_rate', '300', 'Additional fee per extra person or child per night (PHP)'),
                 ('extra_bed_rate', '500', 'Additional fee per extra bed per night (PHP)')"
            );
            clearSettingsCache();
            try {
                if (dbRow("SHOW TABLES LIKE 'schema_migrations'")) {
                    dbExec("INSERT IGNORE INTO schema_migrations (migration) VALUES ('0022_fixed_pricing_extras_and_reports.sql')");
                }
            } catch (\Throwable $e) {}
        }

        $ready = true;
        return true;
    } catch (\Throwable $e) {
        error_log('ensureBookingPricingAndExtrasSchema failed: ' . $e->getMessage());
        $ready = false;
        return false;
    }
}

/**
 * Render a shared Admin table badge renderer for masked/revealable/copyable temporary credentials.
 */
function renderAdminCredentialBadge(?string $tempPlain, bool $hasResetLink = false): string {
    if ($tempPlain !== null && $tempPlain !== '') {
        $safe = h($tempPlain);
        return '<div class="cred-pill-wrap" data-revealed="0" data-secret="' . $safe . '">'
            . '<span class="badge" style="background:rgba(249,115,22,0.16);color:#fb923c;border:1px solid rgba(249,115,22,0.35);font-size:0.62rem;padding:2px 5px;">Temp</span>'
            . '<span class="cred-value">••••••••</span>'
            . '<button type="button" class="cred-btn" onclick="toggleTempCredential(this)" title="Show Password" aria-label="Show Password"><i class="fa-solid fa-eye"></i></button>'
            . '<button type="button" class="cred-btn" onclick="copyTempCredential(this)" title="Copy Password" aria-label="Copy Password"><i class="fa-regular fa-copy"></i></button>'
            . '</div>';
    }
    if ($hasResetLink) {
        return '<span class="badge badge-gold" style="font-size:0.7rem;"><i class="fa-solid fa-link"></i> Reset Link Active</span>';
    }
    return '<span class="badge badge-secondary" style="font-size:0.7rem;" title="Personal user-set password is protected by one-way Bcrypt hashing"><i class="fa-solid fa-lock"></i> Protected (Bcrypt)</span>';
}



