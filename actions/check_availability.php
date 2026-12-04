<?php
// API Endpoint: Check vehicle availability and validate policy constraints for selected dates/times
require_once __DIR__ . '/../includes/functions.php';

header('Content-Type: application/json; charset=utf-8');

$pdo = getDBConnection();

$vehicleId = (int)($_GET['vehicle_id'] ?? $_POST['vehicle_id'] ?? 0);
$pickupIn  = trim($_GET['pickup_date'] ?? $_POST['pickup_date'] ?? '');
$returnIn  = trim($_GET['return_date'] ?? $_POST['return_date'] ?? '');
$pickupTimeIn = trim($_GET['pickup_time'] ?? $_POST['pickup_time'] ?? '09:00');
$returnTimeIn = trim($_GET['return_time'] ?? $_POST['return_time'] ?? '18:00');
$branchCode = trim($_GET['branch_code'] ?? $_GET['hub'] ?? $_GET['pickup_location'] ?? '');
$serviceTypeIn = trim($_GET['service_type'] ?? $_POST['service_type'] ?? '');
$drivingLocIn  = trim($_GET['driving_location'] ?? $_POST['driving_location'] ?? '');

if ($vehicleId <= 0) {
    echo json_encode(['available' => false, 'message' => 'Invalid vehicle ID specified.']);
    exit;
}

$vStmt = $pdo->prepare("SELECT v.*, b.name AS branch_name, b.operating_hours, b.opening_time, b.closing_time 
                        FROM vehicles v 
                        LEFT JOIN branches b ON v.branch_id = b.id 
                        WHERE v.id = ?");
$vStmt->execute([$vehicleId]);
$vehicle = $vStmt->fetch(PDO::FETCH_ASSOC);

if (!$vehicle) {
    echo json_encode(['available' => false, 'message' => 'Vehicle not found in database.']);
    exit;
}

if ($vehicle['status'] === 'maintenance' || empty($vehicle['is_posted'])) {
    echo json_encode([
        'available' => false,
        'message' => 'This vehicle is currently undergoing scheduled maintenance or is unlisted and is unavailable for booking.',
        'status' => 'maintenance'
    ]);
    exit;
}

if ($pickupIn === '' || $returnIn === '') {
    echo json_encode(['available' => false, 'message' => 'Please select both pick-up and return dates.']);
    exit;
}

// Format clean times
if (strlen($pickupTimeIn) === 5) $pickupTimeIn .= ':00';
if (strlen($returnTimeIn) === 5) $returnTimeIn .= ':00';

// Combine date and time
if (str_contains($pickupIn, 'T') || str_contains($pickupIn, ' ')) {
    $pickupSql = date('Y-m-d H:i:s', strtotime($pickupIn));
} else {
    $pickupSql = date('Y-m-d H:i:s', strtotime($pickupIn . ' ' . $pickupTimeIn));
}

if (str_contains($returnIn, 'T') || str_contains($returnIn, ' ')) {
    $returnSql = date('Y-m-d H:i:s', strtotime($returnIn));
} else {
    $returnSql = date('Y-m-d H:i:s', strtotime($returnIn . ' ' . $returnTimeIn));
}

$pickupTimestamp = strtotime($pickupSql);
$returnTimestamp = strtotime($returnSql);

// Validate office hours, 1-hour lead time, and 48–72-hour advance reservation policy
$branchId = $vehicle['branch_id'] ?? 1;
if ($branchCode !== '') {
    $bRow = get_branch_by_id_or_code($pdo, $branchCode);
    if ($bRow) $branchId = $bRow['id'];
}

$sched = validate_booking_schedule($pdo, $pickupSql, $returnSql, $branchId, $vehicle);
if (!$sched['valid']) {
    echo json_encode([
        'available' => false,
        'policy_error' => true,
        'is_same_day' => !empty($sched['is_same_day']),
        'message' => $sched['error']
    ]);
    exit;
}

// Check conflicting bookings in reservations table (reserved, en_route, or pending)
$confStmt = $pdo->prepare("SELECT id, reference_code, pickup_date, return_date, status 
                           FROM reservations 
                           WHERE vehicle_id = ? 
                             AND status IN ('reserved', 'en_route', 'pending') 
                             AND pickup_date < ? 
                             AND return_date > ? 
                           LIMIT 1");
$confStmt->execute([$vehicleId, $returnSql, $pickupSql]);
$conflict = $confStmt->fetch(PDO::FETCH_ASSOC);

if ($conflict) {
    $cStart = date('M d, Y g:i A', strtotime($conflict['pickup_date']));
    $cEnd   = date('M d, Y g:i A', strtotime($conflict['return_date']));
    $cStatus = $conflict['status'] === 'en_route' ? 'En Route' : ucfirst($conflict['status']);
    $isApprovedConflict = in_array($conflict['status'], ['reserved', 'en_route'], true);
    $msg = $isApprovedConflict
        ? "Vehicle has an approved reservation ({$cStatus}) from {$cStart} to {$cEnd} PHT. Expected Return Date: {$cEnd} PHT."
        : "Vehicle has a pending booking request from {$cStart} to {$cEnd} PHT. Please pick different dates or hours.";
    echo json_encode([
        'available' => false,
        'conflict'  => true,
        'approved_conflict' => $isApprovedConflict,
        'message'   => $msg,
        'booked_from' => $cStart,
        'booked_to'   => $cEnd
    ]);
    exit;
}

// Calculate days (supports same-day rental duration with 1 day minimum)
$days = rental_days($pickupSql, $returnSql);
$defaultOpt = get_vehicle_default_option($vehicle);
$serviceType = $serviceTypeIn !== '' ? $serviceTypeIn : $defaultOpt['service_type'];
$drivingLoc  = $drivingLocIn !== '' ? $drivingLocIn : $defaultOpt['driving_location'];

$pricing = calc_rental_pricing($vehicle, $serviceType, $drivingLoc, $days);
if ($pricing === null) {
    echo json_encode([
        'available'  => false,
        'rate_error' => true,
        'message'    => 'The selected rental service or driving location is not supported for this vehicle. Please choose an available option.'
    ]);
    exit;
}

$ohCfgApi = get_office_hours_config($pdo);
$tollKeyApi = resolve_vehicle_toll_responsibility($pdo, $vehicle, $pricing['service_type']);
$tollMetaApi = get_toll_policy_meta($tollKeyApi);
$isSameDayApi = !empty($sched['is_same_day']);
$availMsgApi = $isSameDayApi
    ? 'Same-day booking request is available for your selected time and is subject to administrator review and confirmation (not instant approval).'
    : 'Vehicle is verified in fleet stock and open for booking for your selected dates!';
echo json_encode([
    'available'   => true,
    'is_same_day' => $isSameDayApi,
    'message'     => $availMsgApi,
    'vehicle_id'  => $vehicleId,
    'brand'       => $vehicle['brand'] ?: $vehicle['make'],
    'model'       => $vehicle['model'],
    'year'        => (int)$vehicle['year'],
    'days'        => $days,
    'service_type'            => $pricing['service_type'],
    'service_label'           => $pricing['service_label'],
    'driving_location'        => $pricing['driving_location'],
    'location_label'          => $pricing['location_label'],
    'toll_responsibility'     => $tollKeyApi,
    'toll_label'              => $tollMetaApi['label'],
    'toll_breakdown_val'      => $tollMetaApi['breakdown_val'],
    'toll_description'        => $tollMetaApi['description'],
    'daily_rate'              => $pricing['daily_rate'],
    'vehicle_daily_rate'      => $pricing['vehicle_daily_rate'],
    'driver_fee_per_day'      => $pricing['driver_fee_per_day'],
    'driver_included_in_rate' => $pricing['driver_included_in_rate'],
    'subtotal'                => $pricing['base'],
    'driver_fee'              => $pricing['driver_fee'],
    'vat'                     => $pricing['vat'],
    'late_fee_per_day'        => $pricing['late_fee_per_day'],
    'deposit'                 => $pricing['deposit'],
    'total'                   => $pricing['total'],
    'pickup_date' => date('Y-m-d', $pickupTimestamp),
    'return_date' => date('Y-m-d', $returnTimestamp),
    'pickup_time' => date('H:i', $pickupTimestamp),
    'return_time' => date('H:i', $returnTimestamp),
    'operating_hours' => $ohCfgApi['label']
]);
