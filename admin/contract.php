<?php
$pageTitle = 'Vehicle Rental Contract';
$nav = 'rentals';
require_once __DIR__ . '/../includes/admin_header.php';

$resId = (int)($_GET['id'] ?? 0);
$refCode = trim((string)($_GET['ref'] ?? ''));

$booking = null;
if ($resId > 0) {
    $st = $pdo->prepare("SELECT * FROM reservations WHERE id = ? LIMIT 1");
    $st->execute([$resId]);
    $booking = $st->fetch(PDO::FETCH_ASSOC) ?: null;
} elseif ($refCode !== '') {
    $st = $pdo->prepare("SELECT * FROM reservations WHERE reference_code = ? LIMIT 1");
    $st->execute([$refCode]);
    $booking = $st->fetch(PDO::FETCH_ASSOC) ?: null;
}

if (!$booking) {
    flash_set('error', 'Booking record not found.');
    redirect('admin/rentals.php');
}

if (!is_confirmed_booking_status($booking['status'] ?? '')) {
    flash_set('error', 'Rental contracts are only issued for confirmed bookings (Reserved, En Route, Returned, or Completed).');
    redirect('admin/receipt.php?id=' . (int)$booking['id']);
}

$contract = ensure_rental_contract_for_confirmed_booking($pdo, (int)$booking['id']);
if (!$contract) {
    flash_set('error', 'Unable to load rental contract.');
    redirect('admin/receipt.php?id=' . (int)$booking['id']);
}

$viewMode  = 'admin';
$pdfUrl    = BASE_URL . 'actions/download_contract_pdf.php?id=' . (int)$booking['id'];
$backUrl   = $A . 'receipt.php?id=' . (int)$booking['id'];
$backLabel = 'Back to Admin Receipt';

require __DIR__ . '/../includes/contract_view.php';
require __DIR__ . '/../includes/admin_footer.php';
