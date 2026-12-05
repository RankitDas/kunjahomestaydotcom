<?php
/**
 * Kunja Homestay — Guest Bookings & Confirmations API
 * Public creation endpoint + Admin-authenticated list, confirmation, and .txt export.
 */

header('Content-Type: application/json; charset=utf-8');
require_once __DIR__ . '/config.php';

define('BOOKINGS_FILE', __DIR__ . '/bookings.json');

$action = $_GET['action'] ?? $_POST['action'] ?? 'list';

function load_bookings() {
    if (!file_exists(BOOKINGS_FILE)) return [];
    $raw = file_get_contents(BOOKINGS_FILE);
    $decoded = json_decode($raw, true);
    return is_array($decoded) ? $decoded : [];
}

function save_bookings($bookings) {
    return file_put_contents(BOOKINGS_FILE, json_encode($bookings, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE), LOCK_EX);
}

// 1. Create Booking (Public endpoint called from booking.html)
if ($action === 'create') {
    if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
        http_response_code(405);
        echo json_encode(['success' => false, 'error' => 'Method not allowed']);
        exit;
    }

    $input = json_decode(file_get_contents('php://input'), true);
    if (!is_array($input)) $input = $_POST;

    $guestName      = htmlspecialchars(strip_tags(trim($input['guestName'] ?? '')), ENT_QUOTES, 'UTF-8');
    $phone          = htmlspecialchars(strip_tags(trim($input['phone'] ?? '')), ENT_QUOTES, 'UTF-8');
    $emergencyPhone = htmlspecialchars(strip_tags(trim($input['emergencyPhone'] ?? '')), ENT_QUOTES, 'UTF-8');
    $roomName       = htmlspecialchars(strip_tags(trim($input['roomName'] ?? '')), ENT_QUOTES, 'UTF-8');
    $buildingName   = htmlspecialchars(strip_tags(trim($input['buildingName'] ?? 'KUNJA HOMESTAY')), ENT_QUOTES, 'UTF-8');
    $adults         = max(1, min(10, intval($input['adults'] ?? 2)));
    $children       = max(0, min(10, intval($input['children'] ?? 0)));
    $checkIn        = htmlspecialchars(strip_tags(trim($input['checkIn'] ?? '')), ENT_QUOTES, 'UTF-8');
    $checkOut       = htmlspecialchars(strip_tags(trim($input['checkOut'] ?? '')), ENT_QUOTES, 'UTF-8');
    $mealPlan       = htmlspecialchars(strip_tags(trim($input['mealPlan'] ?? 'Fooding + Lodging')), ENT_QUOTES, 'UTF-8');
    $paymentMethod  = htmlspecialchars(strip_tags(trim($input['paymentMethod'] ?? 'Pay on Spot')), ENT_QUOTES, 'UTF-8');

    if (mb_strlen($guestName) < 2 || mb_strlen($phone) < 6 || empty($roomName) || empty($checkIn) || empty($checkOut)) {
        http_response_code(400);
        echo json_encode(['success' => false, 'error' => 'Please complete all required booking fields.']);
        exit;
    }

    $paymentStatus = ($paymentMethod === 'QR Advance') ? 'Pending Verification' : 'WILL BE PAID ON SPOT';

    $newBooking = [
        'id'             => 'BK-' . date('Ymd') . '-' . mt_rand(1000, 9999),
        'guestName'      => $guestName,
        'phone'          => $phone,
        'emergencyPhone' => $emergencyPhone,
        'roomName'       => $roomName,
        'buildingName'   => $buildingName,
        'adults'         => $adults,
        'children'       => $children,
        'checkIn'        => $checkIn,
        'checkOut'       => $checkOut,
        'mealPlan'       => $mealPlan,
        'paymentMethod'  => $paymentMethod,
        'paymentStatus'  => $paymentStatus,
        'status'         => 'Pending',
        'createdAt'      => date('c')
    ];

    $bookings = load_bookings();
    array_unshift($bookings, $newBooking);
    if (count($bookings) > 500) {
        $bookings = array_slice($bookings, 0, 500);
    }
    save_bookings($bookings);

    echo json_encode(['success' => true, 'booking' => $newBooking]);
    exit;
}

// 2. List Bookings (Admin Only)
if ($action === 'list') {
    require_auth();
    echo json_encode(['success' => true, 'bookings' => load_bookings()]);
    exit;
}

// 3. Confirm Booking & Set Payment Status (Admin Only)
if ($action === 'confirm') {
    require_auth();
    if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
        http_response_code(405);
        echo json_encode(['success' => false, 'error' => 'Method not allowed']);
        exit;
    }

    $input = json_decode(file_get_contents('php://input'), true);
    if (!is_array($input)) $input = $_POST;

    $csrf = $input['csrf_token'] ?? $_SERVER['HTTP_X_CSRF_TOKEN'] ?? '';
    if (!verify_csrf_token($csrf)) {
        http_response_code(403);
        echo json_encode(['success' => false, 'error' => 'Invalid or expired CSRF token']);
        exit;
    }

    $id = trim($input['id'] ?? '');
    $paymentStatus = trim($input['paymentStatus'] ?? 'PAID');
    if (!in_array($paymentStatus, ['PAID', 'WILL BE PAID ON SPOT'], true)) {
        $paymentStatus = 'WILL BE PAID ON SPOT';
    }

    $bookings = load_bookings();
    $found = false;
    foreach ($bookings as &$b) {
        if ($b['id'] === $id) {
            $b['status'] = 'Confirmed';
            $b['paymentStatus'] = $paymentStatus;
            $b['confirmedAt'] = date('c');
            $found = true;
            log_change_action('Booking Confirmed', "Confirmed booking {$id} for {$b['guestName']} ({$b['roomName']}) — {$paymentStatus}.");
            break;
        }
    }

    if (!$found) {
        http_response_code(404);
        echo json_encode(['success' => false, 'error' => 'Booking not found.']);
        exit;
    }

    save_bookings($bookings);
    echo json_encode(['success' => true, 'message' => "Booking confirmed ({$paymentStatus})."]);
    exit;
}

// 4. Smart .txt Export (Admin Only)
if ($action === 'export_txt') {
    require_auth();
    $targetId = trim($_GET['id'] ?? '');
    $bookings = load_bookings();

    if ($targetId !== '') {
        $filtered = array_values(array_filter($bookings, function($b) use ($targetId) {
            return $b['id'] === $targetId;
        }));
    } else {
        $filtered = array_values(array_filter($bookings, function($b) {
            return ($b['status'] ?? '') === 'Confirmed';
        }));
    }

    header('Content-Type: text/plain; charset=utf-8');
    $filename = $targetId !== '' ? "kunja-booking-{$targetId}.txt" : "kunja-confirmed-bookings-" . date('Y-m-d') . ".txt";
    header("Content-Disposition: attachment; filename=\"{$filename}\"");

    echo "==========================================================\n";
    echo "KUNJA HOMESTAY — CONFIRMED GUEST BOOKING RECORD\n";
    echo "Exported on: " . date('d M Y, h:i A') . " IST\n";
    echo "==========================================================\n\n";

    if (empty($filtered)) {
        echo "No matching confirmed bookings found.\n";
        exit;
    }

    foreach ($filtered as $idx => $b) {
        $isPaid = (($b['paymentStatus'] ?? '') === 'PAID');
        $smartPay = $isPaid ? 'Payment Method: Online QR — PAID' : 'Payment Method: Pay on Spot — WILL BE PAID ON SPOT';
        echo "[" . ($idx + 1) . "] BOOKING ID   : " . ($b['id'] ?? '') . "\n";
        echo "    GUEST NAME   : " . ($b['guestName'] ?? '') . "\n";
        echo "    ROOM NAME    : " . ($b['roomName'] ?? '') . " (" . ($b['buildingName'] ?? '') . ")\n";
        echo "    PHONE NUMBER : " . ($b['phone'] ?? '') . "\n";
        if (!empty($b['emergencyPhone'])) {
            echo "    EMERGENCY    : " . $b['emergencyPhone'] . "\n";
        }
        echo "    GUESTS       : " . ($b['adults'] ?? 2) . " Adult(s), " . ($b['children'] ?? 0) . " Child(ren)\n";
        echo "    CHECK-IN     : " . ($b['checkIn'] ?? '') . "\n";
        echo "    CHECK-OUT    : " . ($b['checkOut'] ?? '') . "\n";
        echo "    MEAL PLAN    : " . ($b['mealPlan'] ?? '') . "\n";
        echo "    STATUS       : " . ($b['status'] ?? 'Pending') . "\n";
        echo "    " . $smartPay . "\n";
        echo "----------------------------------------------------------\n";
    }
    exit;
}

http_response_code(400);
echo json_encode(['success' => false, 'error' => 'Invalid action']);
