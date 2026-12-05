<?php
// Customer submits a rental request -> saved as 'pending' for the admin to approve.
require_once __DIR__ . '/../includes/functions.php';
if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
    redirect('customer/dashboard.php');
}
require_customer();
csrf_check('customer/dashboard.php');
$pdo = getDBConnection();

$vehicleId = (int)($_POST['vehicle_id'] ?? 0);

// Resolve pick-up and return date & time inputs
$pDateRaw = trim($_POST['pickup_date'] ?? '');
$rDateRaw = trim($_POST['return_date'] ?? '');
$pTimeRaw = trim($_POST['pickup_time'] ?? '09:00');
$rTimeRaw = trim($_POST['return_time'] ?? '18:00');

// Format clean times (HH:MM:00)
if (!str_contains($pTimeRaw, ':')) $pTimeRaw = '09:00';
if (strlen($pTimeRaw) === 5) $pTimeRaw .= ':00';
if (!str_contains($rTimeRaw, ':')) $rTimeRaw = '18:00';
if (strlen($rTimeRaw) === 5) $rTimeRaw .= ':00';

if (str_contains($pDateRaw, 'T') || str_contains($pDateRaw, ' ')) {
    $pickup = date('Y-m-d H:i:s', strtotime($pDateRaw));
} else {
    $pickup = date('Y-m-d H:i:s', strtotime($pDateRaw . ' ' . $pTimeRaw));
}

if (str_contains($rDateRaw, 'T') || str_contains($rDateRaw, ' ')) {
    $return = date('Y-m-d H:i:s', strtotime($rDateRaw));
} else {
    $return = date('Y-m-d H:i:s', strtotime($rDateRaw . ' ' . $rTimeRaw));
}

$pLoc   = trim($_POST['pickup_location'] ?? '');
$rLoc   = $pLoc; // Customers return to the same pick-up location
$driver = trim($_POST['driver_name'] ?? '');
$phone  = trim($_POST['driver_phone'] ?? '');
$renterAddress = trim($_POST['renter_address'] ?? '');
$licNo  = strtoupper(trim($_POST['driver_license'] ?? ''));
$serviceType = trim($_POST['service_type'] ?? '');
$drivingLocation = trim($_POST['driving_location'] ?? '');

// Payment method (Cash on Pickup only)
$paymentMethod = 'Cash on Pickup';
$paymentRef = '';

$vehicle = $pdo->prepare("SELECT * FROM vehicles WHERE id = ?");
$vehicle->execute([$vehicleId]);
$vehicle = $vehicle->fetch();

$isPhoneValid = is_valid_ph_phone($phone);
$isWithDriver = ($serviceType === 'with_driver');
$isLicenseValid = $isWithDriver
    ? ($licNo === '' || (bool)preg_match('/^[A-Za-z0-9\-]{5,30}$/', $licNo))
    : (bool)preg_match('/^[A-Za-z0-9\-]{5,30}$/', $licNo);

$daysForCheck = rental_days($pickup, $return);
$resolvedPricing = $vehicle ? calc_rental_pricing($vehicle, $serviceType, $drivingLocation, $daysForCheck) : null;
$verifCheck = in_array($serviceType, ['self_drive', 'with_driver'], true) && in_array($drivingLocation, ['city', 'out_of_town'], true)
    ? evaluate_customer_verification($pdo, customer_user_id(), $serviceType, $drivingLocation, true)
    : ['eligible' => false, 'summary_message' => 'Please select a valid rental service and driving location.'];

$error = '';
if (!$vehicle) {
    $error = 'Vehicle not found.';
} elseif (($vehicle['status'] ?? '') === 'maintenance' || empty($vehicle['is_posted'])) {
    $error = 'This vehicle is currently under maintenance or unavailable for reservation.';
} elseif (!in_array($serviceType, ['self_drive', 'with_driver'], true) || !in_array($drivingLocation, ['city', 'out_of_town'], true)) {
    $error = 'Please select a valid rental service option and driving location.';
} elseif ($resolvedPricing === null) {
    $error = 'The selected rental service or driving location is not supported for this vehicle.';
} elseif (!$verifCheck['eligible']) {
    $error = $verifCheck['summary_message'] . ' Please submit or update your documents in Verification & Documents before booking.';
} elseif ($driver === '' || $phone === '' || $pLoc === '' || (!$isWithDriver && $licNo === '')) {
    $error = $isWithDriver
        ? 'Please complete all passenger name, contact phone, and pick-up location fields.'
        : 'Please complete all driver, license, and pick-up location fields.';
} elseif (!$isPhoneValid) {
    $error = 'Please enter a valid contact mobile phone number (10–15 digits, e.g., +63 917 123 4567).';
} elseif (!$isLicenseValid) {
    $error = 'Please enter a valid driver\'s license or ID number (5–30 alphanumeric characters or hyphens, e.g., N02-14-048291).';
} elseif (empty($_POST['agree'])) {
    $error = 'You must review and agree to the DriveSphere Terms and Conditions before submitting a booking.';
} else {
    // Branch lookup
    $branch = get_branch_by_id_or_code($pdo, $pLoc) ?: get_branch_by_id_or_code($pdo, $vehicle['branch_id'] ?? 1);
    $branchId = $branch ? (int)$branch['id'] : (int)($vehicle['branch_id'] ?? 1);

    // Validate office hours, same-day cutoff/rules, and advance reservation policy (48–72h preserved)
    $schedCheck = validate_booking_schedule($pdo, $pickup, $return, $branchId, $vehicle);
    if (!$schedCheck['valid']) {
        $error = $schedCheck['error'];
    }
}
$isSameDayBooking = !empty($schedCheck['is_same_day']) ? 1 : 0;

if ($error !== '') {
    flash_set('error', $error);
    redirect($vehicle ? 'customer/vehicle.php?id=' . $vehicleId . '&pickup_date=' . urlencode(substr($pickup, 0, 10)) . '&return_date=' . urlencode(substr($return, 0, 10)) : 'customer/browse.php');
}

// Atomic database transaction to prevent double-bookings (Phase 5)
try {
    $pdo->beginTransaction();

    if (!vehicle_is_available($pdo, $vehicleId, $pickup, $return)) {
        $pdo->rollBack();
        flash_set('error', 'Sorry, this vehicle is not available for those dates. Please choose different dates.');
        redirect('customer/vehicle.php?id=' . $vehicleId);
    }

    $price = $resolvedPricing;
    $tollResp = resolve_vehicle_toll_responsibility($pdo, $vehicle, $serviceType);
    $next  = (int)$pdo->query("SELECT COALESCE(MAX(id),0)+1 FROM reservations")->fetchColumn();
    $ref   = 'DS-RN-' . date('Y') . '-' . str_pad($next, 4, '0', STR_PAD_LEFT);
    $cUserId = customer_user_id();
    $cUserName = customer_user_name() ?: $driver;

    // Record the exact Terms & Conditions version accepted for this booking (immutable historical reference)
    $postedTermsId = (int)($_POST['terms_version_id'] ?? 0);
    $acceptedTermsRow = ($postedTermsId > 0) ? get_terms_version_by_id($pdo, $postedTermsId) : null;
    if (!$acceptedTermsRow) {
        $acceptedTermsRow = get_active_terms_version($pdo);
    }
    $termsVerId   = $acceptedTermsRow ? (int)$acceptedTermsRow['id'] : null;
    $termsVerCode = $acceptedTermsRow ? $acceptedTermsRow['version_code'] : null;
    $termsAccAt   = date('Y-m-d H:i:s');

    $ins = $pdo->prepare("INSERT INTO reservations
      (reference_code, user_id, vehicle_id, branch_id, pickup_location, return_location,
       pickup_date, return_date, pickup_time, return_time, days,
       service_type, driving_location, toll_responsibility, daily_rate, base_amount, driver_fee, vat_amount,
       total_price, deposit_amount, payment_method, payment_reference, payment_status,
       driver_name, driver_phone, driver_license, renter_address, is_same_day,
       terms_version_id, terms_version_code, terms_accepted_at, status)
      VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,'pending')");

    $ins->execute([
        $ref, $cUserId, $vehicleId, $branchId, $pLoc, $rLoc,
        $pickup, $return, substr($pickup, 11), substr($return, 11),
        $price['days'],
        $price['service_type'], $price['driving_location'], $tollResp, $price['daily_rate'],
        $price['base'], $price['driver_fee'], $price['vat'],
        $price['total'], $price['deposit'], $paymentMethod,
        $paymentRef !== '' ? $paymentRef : null, 'pending',
        $driver, $phone, $licNo !== '' ? $licNo : null, $renterAddress !== '' ? $renterAddress : null,
        $isSameDayBooking,
        $termsVerId, $termsVerCode, $termsAccAt
    ]);

    // Update user profile info for faster future bookings
    $pdo->prepare("UPDATE users SET phone = COALESCE(NULLIF(phone,''), ?), license_number = COALESCE(NULLIF(license_number,''), ?), address = COALESCE(NULLIF(address,''), ?) WHERE id = ?")
        ->execute([$phone, $licNo !== '' ? $licNo : null, $renterAddress !== '' ? $renterAddress : null, $cUserId]);

    $optSummary = service_type_short_label($price['service_type']) . ' · ' . driving_location_short_label($price['driving_location']) . ($isSameDayBooking ? ' · Same-Day Request' : '');

    // Customer & Admin in-app notifications
    add_notification($pdo, $cUserId, 'customer', 'booking',
        ($isSameDayBooking ? 'Same-Day Rental Request Sent — ' : 'Rental Request Sent — ') . $vehicle['make'] . ' ' . $vehicle['model'],
        'Request ' . $ref . ' (' . $price['days'] . ' day(s) · ' . $optSummary . ' · ' . money($price['total']) . ') is pending administrator review and confirmation.',
        'customer/receipt.php?ref=' . $ref
    );

    add_notification($pdo, null, 'admin', 'booking',
        $isSameDayBooking ? '[SAME-DAY] Rental Booking Authorization Required' : 'Rental Booking Authorization Required',
        $cUserName . ' submitted a ' . ($isSameDayBooking ? 'SAME-DAY ' : '') . 'request for ' . $vehicle['make'] . ' ' . $vehicle['model'] . ' (' . $ref . ' · ' . $optSummary . ' at ' . ($branch['name'] ?? $pLoc) . ').',
        'admin/requests.php'
    );

    $pdo->commit();

    flash_set('success', $isSameDayBooking
        ? 'Your same-day rental request was submitted and is pending administrator review and confirmation (not instant approval).'
        : 'Your rental request was successfully submitted and is awaiting administrator confirmation.');
    redirect('customer/receipt.php?ref=' . $ref);

} catch (Exception $e) {
    if ($pdo->inTransaction()) {
        $pdo->rollBack();
    }
    flash_set('error', 'An error occurred while submitting your reservation: ' . $e->getMessage());
    redirect('customer/vehicle.php?id=' . $vehicleId);
}
