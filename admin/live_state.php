<?php
/**
 * Lightweight Admin Live State Fingerprint Endpoint
 * Returns a SHA-1 hash of live operational tables so open admin pages
 * automatically reload when DB changes occur (bookings, notifications,
 * vehicle status/edits, inquiries, or merchant profile updates).
 */
require_once __DIR__ . '/../includes/functions.php';

header('Content-Type: application/json; charset=UTF-8');
header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');
header('Pragma: no-cache');

if (!is_admin()) {
    http_response_code(401);
    echo json_encode(['ok' => false, 'error' => 'Unauthorized']);
    exit;
}

$pdo = getDBConnection();
$parts = [];
$unread = 0;

try {
    $nRow = $pdo->query("SELECT COUNT(*) c, COALESCE(SUM(is_read=0 AND (type IS NULL OR type != 'inquiry') AND LOWER(title) NOT LIKE '%inquiry%'),0) u, COALESCE(MAX(id),0) m FROM notifications WHERE audience='admin'")->fetch(PDO::FETCH_ASSOC);
    $unread = (int)($nRow['u'] ?? 0);
    $parts[] = 'n:' . ($nRow['c'] ?? 0) . ':' . $unread . ':' . ($nRow['m'] ?? 0);
} catch (Throwable $e) {
    $parts[] = 'n:0';
}

try {
    $rRow = $pdo->query("
        SELECT COUNT(*) c,
               COALESCE(SUM(status='pending'),0) p,
               COALESCE(SUM(status='reserved'),0) r,
               COALESCE(SUM(status='en_route'),0) e,
               COALESCE(SUM(status='returned'),0) ret,
               COALESCE(SUM(status='completed'),0) comp,
               COALESCE(SUM(status='rejected'),0) rej,
               COALESCE(MAX(id),0) m,
               COALESCE(MAX(settled_at),'') ms,
               COALESCE(MAX(returned_at),'') mr
        FROM reservations
    ")->fetch(PDO::FETCH_ASSOC);
    $parts[] = 'r:' . implode(':', $rRow ?: []);
} catch (Throwable $e) {
    $parts[] = 'r:0';
}

try {
    $vRow = $pdo->query("
        SELECT COUNT(*) c,
               COALESCE(SUM(is_posted=1),0) p,
               COALESCE(SUM(status='maintenance'),0) mt,
               COALESCE(SUM(status='rented'),0) rnt,
               COALESCE(SUM(status='available'),0) av,
               COALESCE(SUM(daily_rate),0) rt,
               COALESCE(SUM(COALESCE(rate_self_city,0)+COALESCE(rate_self_out_of_town,0)+COALESCE(rate_driver_city,0)+COALESCE(rate_driver_out_of_town,0)),0) r4,
               COALESCE(MAX(id),0) m
        FROM vehicles
    ")->fetch(PDO::FETCH_ASSOC);
    $parts[] = 'v:' . implode(':', $vRow ?: []);
} catch (Throwable $e) {
    $parts[] = 'v:0';
}

try {
    $mRow = $pdo->query("SELECT merchant_name, contact_name, phone, email, address FROM merchant_profile WHERE id=1")->fetch(PDO::FETCH_ASSOC);
    $parts[] = 'm:' . implode('|', $mRow ?: []);
} catch (Throwable $e) {
    $parts[] = 'm:0';
}

try {
    $iRow = $pdo->query("SELECT COUNT(*) c, COALESCE(MAX(id),0) m FROM inquiries")->fetch(PDO::FETCH_ASSOC);
    $parts[] = 'i:' . ($iRow['c'] ?? 0) . ':' . ($iRow['m'] ?? 0);
} catch (Throwable $e) {
    $parts[] = 'i:0';
}

echo json_encode([
    'ok' => true,
    'hash' => sha1(implode(';', $parts)),
    'unread' => $unread,
]);
