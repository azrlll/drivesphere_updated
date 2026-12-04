<?php
$pageTitle = 'Vehicle Rental Contract';
$nav = '';
require_once __DIR__ . '/../includes/customer_header.php';

$refCode = trim((string)($_GET['ref'] ?? ''));
$resIdParam = (int)($_GET['id'] ?? 0);
$uid = customer_user_id();

// Strictly load only a booking owned by the logged-in customer
$booking = null;
if ($refCode !== '') {
    $st = $pdo->prepare("SELECT * FROM reservations WHERE reference_code = ? AND user_id = ? LIMIT 1");
    $st->execute([$refCode, $uid]);
    $booking = $st->fetch(PDO::FETCH_ASSOC) ?: null;
} elseif ($resIdParam > 0) {
    $st = $pdo->prepare("SELECT * FROM reservations WHERE id = ? AND user_id = ? LIMIT 1");
    $st->execute([$resIdParam, $uid]);
    $booking = $st->fetch(PDO::FETCH_ASSOC) ?: null;
}

if (!$booking) {
    flash_set('error', 'Rental contract not found or you do not have permission to access this booking.');
    redirect('customer/history.php');
}

// Strictly refuse contracts for unconfirmed bookings (pending, rejected, cancelled)
if (!is_confirmed_booking_status($booking['status'] ?? '')) {
    flash_set('error', 'Rental contracts are only generated once a booking has been confirmed by DriveSphere.');
    redirect('customer/receipt.php?ref=' . urlencode($booking['reference_code']));
}

$contract = ensure_rental_contract_for_confirmed_booking($pdo, (int)$booking['id']);
if (!$contract) {
    flash_set('error', 'Unable to load the rental contract for this booking.');
    redirect('customer/receipt.php?ref=' . urlencode($booking['reference_code']));
}

// Handle Renter Acknowledgment POST
if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST' && ($_POST['action'] ?? '') === 'renter_ack') {
    csrf_check('customer/contract.php?ref=' . urlencode($booking['reference_code']));
    if (!empty($contract['renter_acknowledged_at'])) {
        flash_set('info', 'You have already recorded your acknowledgment for this contract.');
        redirect('customer/contract.php?ref=' . urlencode($booking['reference_code']));
    }
    $ackName = trim((string)($_POST['renter_ack_name'] ?? ''));
    if ($ackName === '' || empty($_POST['confirm_ack'])) {
        flash_set('error', 'Please enter your full name and check the acknowledgment box to record your confirmation.');
        redirect('customer/contract.php?ref=' . urlencode($booking['reference_code']));
    }
    $nowPht = date('Y-m-d H:i:s');
    $clientIp = substr((string)($_SERVER['REMOTE_ADDR'] ?? ''), 0, 45);
    $pdo->prepare("UPDATE rental_contracts SET renter_acknowledged_at = ?, renter_acknowledged_name = ?, renter_acknowledged_ip = ? WHERE id = ? AND user_id = ?")
        ->execute([$nowPht, $ackName, $clientIp, (int)$contract['id'], $uid]);

    add_notification(
        $pdo,
        null,
        'admin',
        'booking',
        'Renter Acknowledged Contract — ' . $contract['contract_number'],
        $ackName . ' acknowledged Rental Contract ' . $contract['contract_number'] . ' (' . $booking['reference_code'] . ').',
        'admin/contract.php?id=' . (int)$booking['id']
    );

    flash_set('success', 'Your acknowledgment for Rental Contract ' . $contract['contract_number'] . ' has been recorded.');
    redirect('customer/contract.php?ref=' . urlencode($booking['reference_code']));
}

flash_show();

$viewMode  = 'customer';
$pdfUrl    = BASE_URL . 'actions/download_contract_pdf.php?ref=' . urlencode($booking['reference_code']);
$backUrl   = $C . 'receipt.php?ref=' . urlencode($booking['reference_code']);
$backLabel = 'Back to Booking Receipt';

require __DIR__ . '/../includes/contract_view.php';
require __DIR__ . '/../includes/customer_footer.php';
