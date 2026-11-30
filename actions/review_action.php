<?php
// Customer submits a verified vehicle review for a completed rental.
require_once __DIR__ . '/../includes/functions.php';
if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
    redirect('customer/dashboard.php');
}
require_customer();
$vehicleId = (int)($_POST['vehicle_id'] ?? 0);
$backUrl = $vehicleId > 0 ? ('customer/vehicle.php?id=' . $vehicleId . '#vehicleReviews') : 'customer/dashboard.php';
csrf_check($backUrl);

$pdo = getDBConnection();
ensure_reviews_schema($pdo);
$userId = customer_user_id();
$rating = (int)($_POST['rating'] ?? 0);
$comment = trim($_POST['review_text'] ?? '');

if ($vehicleId <= 0 || $rating < 1 || $rating > 5 || strlen($comment) < 5 || strlen($comment) > 1000) {
    flash_set('error', 'Please select a star rating (1–5) and write a review between 5 and 1000 characters.');
    redirect($backUrl);
}

// Verify vehicle exists
$vSt = $pdo->prepare("SELECT id, brand, make, model FROM vehicles WHERE id = ?");
$vSt->execute([$vehicleId]);
$veh = $vSt->fetch(PDO::FETCH_ASSOC);
if (!$veh) {
    flash_set('error', 'Vehicle not found.');
    redirect('customer/dashboard.php');
}

// Enforce: customer must have a completed reservation for this vehicle without an existing review
$resSt = $pdo->prepare("
    SELECT r.id, r.pickup_location
    FROM reservations r
    WHERE r.user_id = ? AND r.vehicle_id = ? AND r.status = 'completed'
      AND NOT EXISTS (SELECT 1 FROM reviews rv WHERE rv.reservation_id = r.id)
    ORDER BY r.id DESC LIMIT 1
");
$resSt->execute([$userId, $vehicleId]);
$eligibleRes = $resSt->fetch(PDO::FETCH_ASSOC);

if (!$eligibleRes) {
    flash_set('error', 'You can only submit one review per completed rental of this vehicle.');
    redirect($backUrl);
}

$uSt = $pdo->prepare("SELECT first_name, last_name FROM users WHERE id = ?");
$uSt->execute([$userId]);
$u = $uSt->fetch(PDO::FETCH_ASSOC);
$reviewerName = trim(($u['first_name'] ?? 'Verified') . ' ' . (($u['last_name'] ?? '') === '-' ? '' : ($u['last_name'] ?? 'Renter')));
$vehicleModelName = trim(($veh['brand'] ?: $veh['make']) . ' ' . $veh['model']);
$locTag = $eligibleRes['pickup_location'] ?: 'Metro Manila Hub';

try {
    $ins = $pdo->prepare("
        INSERT INTO reviews
            (vehicle_id, user_id, reservation_id, reviewer_name, reviewer_title, rating, vehicle_model, service_type, review_text, location_tag, perk_tag, tag_type, review_date)
        VALUES (?, ?, ?, ?, 'Verified DriveSphere Renter', ?, ?, 'Self-Drive', ?, ?, 'Verified Rental', 'self', CURDATE())
    ");
    $ins->execute([
        $vehicleId,
        $userId,
        (int)$eligibleRes['id'],
        $reviewerName,
        (float)$rating,
        $vehicleModelName,
        $comment,
        $locTag
    ]);
    flash_set('success', 'Thank you! Your review has been published.');
} catch (PDOException $e) {
    error_log('DriveSphere Review Insert Error: ' . $e->getMessage());
    flash_set('error', 'Unable to save review right now. Please try again.');
}

redirect($backUrl);
