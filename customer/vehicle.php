<?php
$pageTitle = 'Vehicle Details';
$nav = 'browse';
require_once __DIR__ . '/../includes/customer_header.php';

$id = (int)($_GET['id'] ?? 1);
$st = $pdo->prepare("SELECT v.*, c.name AS category_name, c.slug AS category_slug FROM vehicles v JOIN categories c ON v.category_id = c.id WHERE v.id = ?");
$st->execute([$id]);
$v = $st->fetch();

// If ID not found, fallback to vehicle 1 (Toyota Fortuner)
if (!$v) {
    $st->execute([1]);
    $v = $st->fetch();
    if (!$v) {
        flash_set('error', 'Vehicle not found.');
        redirect('customer/dashboard.php');
    }
}

// Fetch active Philippine branches that have available inventory (plus this vehicle's assigned hub)
$allBranches = get_all_branches($pdo, true, true);
if (!empty($v['branch_id'])) {
    $hasOwnBranch = false;
    foreach ($allBranches as $bCheck) {
        if ((int)$bCheck['id'] === (int)$v['branch_id']) { $hasOwnBranch = true; break; }
    }
    if (!$hasOwnBranch) {
        $ownB = get_branch_by_id_or_code($pdo, (int)$v['branch_id']);
        if ($ownB) $allBranches[] = $ownB;
    }
}
$branchesByCode = [];
$hubLabels = [];
foreach ($allBranches as $bRow) {
    $branchesByCode[$bRow['code']] = $bRow;
    $hubLabels[$bRow['code']] = $bRow['name'];
}
if (empty($hubLabels)) {
    $hubLabels = [
        'bgc'     => 'Metro Manila - BGC Central Hub (Active)',
        'mnl'     => "NAIA Airport Terminal 3 Hub - Pasay",
        'makati'  => 'Makati CBD Hub (Ayala Center)',
        'ortigas' => 'Ortigas Center Hub - Pasig',
        'crk'     => "Clark Int'l Airport Hub (Pampanga)",
        'ceb'     => 'Cebu City - Mactan Airport Hub',
        'dvo'     => 'Davao City - Lanang Hub'
    ];
}

// Hub & Location resolution (default to the vehicle's actual assigned branch!)
$assignedBranch = get_branch_by_id_or_code($pdo, (int)($v['branch_id'] ?? 1));
$hubParam = trim((string)($_GET['hub'] ?? $_GET['pickup_location'] ?? ''));
if ($hubParam === '' || strtolower($hubParam) === 'all') {
    $hubParam = $assignedBranch['code'] ?? 'bgc';
}
$currentBranch = get_branch_by_id_or_code($pdo, $hubParam) ?: $assignedBranch;
$pickupLocationDisplay = $currentBranch['name'] ?? ($hubLabels[$hubParam] ?? reset($hubLabels));

// Dynamic office hours & advance reservation policy from system_settings
$activeTermsBooking = get_active_terms_version($pdo);
$ohCfg = get_office_hours_config($pdo);
$advCfg = get_advance_policy_config($pdo);
$branchOpHours = $ohCfg['label'];
$timeSlots = $ohCfg['slots'];
$openHourInt = (int)substr($ohCfg['start'], 0, 2);
$closeHourInt = (int)substr($ohCfg['end'], 0, 2);

// Vehicle specific metadata
$fleetPlate = !empty($v['plate_number']) ? $v['plate_number'] : ('MNL-FT-' . str_pad($v['id'], 3, '0', STR_PAD_LEFT));
$categoryClass = strtoupper($v['category_name'] ?? 'FLEET CLASS');

// Date & Time parameters (default to valid slot inside active advance policy window & office hours)
$rawPickupParam = trim((string)($_GET['pickup_date'] ?? ''));
$rawReturnParam = trim((string)($_GET['return_date'] ?? ''));
$pickupTimeVal = trim((string)($_GET['pickup_time'] ?? ''));
$returnTimeVal = trim((string)($_GET['return_time'] ?? ''));

if (str_contains($rawPickupParam, 'T')) {
    [$pickupDateVal, $extractedPTime] = explode('T', $rawPickupParam, 2);
    if ($pickupTimeVal === '') $pickupTimeVal = substr($extractedPTime, 0, 5);
} else {
    $pickupDateVal = $rawPickupParam;
}
if (str_contains($rawReturnParam, 'T')) {
    [$returnDateVal, $extractedRTime] = explode('T', $rawReturnParam, 2);
    if ($returnTimeVal === '') $returnTimeVal = substr($extractedRTime, 0, 5);
} else {
    $returnDateVal = $rawReturnParam;
}

if (!$pickupDateVal || !$returnDateVal) {
    $now = time();
    $midHours = ($advCfg['min'] + $advCfg['max']) / 2;
    $candPickupTime = $now + (int)round($midHours * 3600);
    $candPickupHour = (int)date('G', $candPickupTime);
    if ($candPickupHour < $openHourInt) {
        $candPickupTime = strtotime(date('Y-m-d ', $candPickupTime) . $ohCfg['start'] . ':00');
    } elseif ($candPickupHour >= $closeHourInt) {
        $candPickupTime = strtotime(date('Y-m-d ', strtotime('+1 day', $candPickupTime)) . $ohCfg['start'] . ':00');
    }
    $diffH = ($candPickupTime - $now) / 3600;
    if ($diffH < $advCfg['min']) $candPickupTime = $now + (int)ceil(($advCfg['min'] + 1) * 3600);
    if ($diffH > $advCfg['max']) $candPickupTime = $now + (int)floor(($advCfg['max'] - 1) * 3600);

    $candPickupHour = (int)date('G', $candPickupTime);
    if ($candPickupHour < $openHourInt || $candPickupHour > $closeHourInt) {
        $candPickupTime = strtotime(date('Y-m-d ', $candPickupTime) . $ohCfg['start'] . ':00');
    }

    $pickupDateVal = date('Y-m-d', $candPickupTime);
    $pickupTimeVal = date('H:00', $candPickupTime);
    if (!isset($timeSlots[$pickupTimeVal])) {
        $pickupTimeVal = $ohCfg['start'];
    }

    // Default return: +3 days at closing or 18:00 (clamped to office hours)
    $candReturnTime = strtotime('+3 days', strtotime($pickupDateVal));
    $returnDateVal = date('Y-m-d', $candReturnTime);
    $returnTimeVal = isset($timeSlots['18:00']) ? '18:00' : $ohCfg['end'];
} else {
    if ($pickupTimeVal === '' || !isset($timeSlots[substr($pickupTimeVal, 0, 5)])) {
        $pickupTimeVal = $ohCfg['start'];
    } else {
        $pickupTimeVal = substr($pickupTimeVal, 0, 5);
    }
    if ($returnTimeVal === '' || !isset($timeSlots[substr($returnTimeVal, 0, 5)])) {
        $returnTimeVal = isset($timeSlots['18:00']) ? '18:00' : $ohCfg['end'];
    } else {
        $returnTimeVal = substr($returnTimeVal, 0, 5);
    }
}

$pickupSql = date('Y-m-d H:i:s', strtotime($pickupDateVal . ' ' . $pickupTimeVal));
$returnSql = date('Y-m-d H:i:s', strtotime($returnDateVal . ' ' . $returnTimeVal));

$pickupTime = strtotime($pickupSql);
$returnTime = strtotime($returnSql);
if ($returnTime <= $pickupTime) {
    $returnTime = strtotime('+3 days 18:00:00', $pickupTime);
    $returnDateVal = date('Y-m-d', $returnTime);
    $returnTimeVal = '18:00';
    $returnSql = date('Y-m-d H:i:s', $returnTime);
}

$days = rental_days($pickupSql, $returnSql);
$rateMatrix = get_vehicle_rate_matrix($v);
$supportedServices = get_vehicle_supported_services($v);
$supportedLocsOverall = get_vehicle_supported_locations($v);
$defaultOpt = get_vehicle_default_option($v);

$reqService = trim((string)($_GET['service_type'] ?? ''));
$reqLocation = trim((string)($_GET['driving_location'] ?? ''));

$selectedService = in_array($reqService, $supportedServices, true) ? $reqService : $defaultOpt['service_type'];
$locsForSelectedService = get_vehicle_supported_locations($v, $selectedService);
$selectedLocation = in_array($reqLocation, $locsForSelectedService, true)
    ? $reqLocation
    : ($locsForSelectedService[0] ?? $defaultOpt['driving_location']);

$pricing = calc_rental_pricing($v, $selectedService, $selectedLocation, $days);
$hasValidRate = ($pricing !== null);
$dailyRate = $hasValidRate ? $pricing['daily_rate'] : (float)$v['daily_rate'];
$vehicleBaseDailyRate = $hasValidRate ? $pricing['vehicle_daily_rate'] : $dailyRate;
$driverFeePerDay = $hasValidRate ? $pricing['driver_fee_per_day'] : 0.0;
$driverIncludedInRate = $hasValidRate ? $pricing['driver_included_in_rate'] : false;
$subtotal = $hasValidRate ? $pricing['base'] : 0.0;
$driverFee = $hasValidRate ? $pricing['driver_fee'] : 0.0;
$vatAmount = $hasValidRate ? $pricing['vat'] : 0.0;
$lateFeeRate = $hasValidRate ? $pricing['late_fee_per_day'] : round($dailyRate * 0.10, 2);
$deposit = $hasValidRate ? $pricing['deposit'] : SECURITY_DEPOSIT;
$total = $hasValidRate ? $pricing['total'] : 0.0;

// Resolve toll fee responsibility per service type (vehicle override -> service policy -> default)
$tollByService = [
    'self_drive'  => get_toll_policy_meta(resolve_vehicle_toll_responsibility($pdo, $v, 'self_drive')),
    'with_driver' => get_toll_policy_meta(resolve_vehicle_toll_responsibility($pdo, $v, 'with_driver')),
];
$activeTollMeta = $tollByService[$selectedService] ?? $tollByService['self_drive'];

// Evaluate customer verification eligibility per (service_type, driving_location) — no private document paths exposed
$verifMatrix = [];
foreach (['self_drive', 'with_driver'] as $vs) {
    foreach (['city', 'out_of_town'] as $vl) {
        $ev = evaluate_customer_verification($pdo, customer_user_id(), $vs, $vl);
        $verifMatrix[$vs . '|' . $vl] = [
            'eligible'        => $ev['eligible'],
            'summary_message' => $ev['summary_message'],
        ];
    }
}
$activeVerif = $verifMatrix[$selectedService . '|' . $selectedLocation] ?? ['eligible' => false, 'summary_message' => 'Verification required before booking.'];
$isInitiallyVerified = !empty($activeVerif['eligible']);

// Initial server-side availability & policy check
$isMaintenance = ($v['status'] === 'maintenance' || empty($v['is_posted']));
$sameDayCfg = get_same_day_policy_config($pdo);
$vehSameDay = get_vehicle_same_day_status($pdo, $v);
$schedCheck = validate_booking_schedule($pdo, $pickupSql, $returnSql, $currentBranch['id'] ?? 1, $v);
$isScheduleValid = $schedCheck['valid'];
$isSelectedSameDay = ($pickupDateVal === date('Y-m-d'));
$isInitiallyAvailable = !$isMaintenance && $hasValidRate && $isScheduleValid && vehicle_is_available($pdo, $v['id'], $pickupSql, $returnSql);

// Check if vehicle currently has an Admin-approved reservation ('reserved' or 'en_route')
$stAppRes = $pdo->prepare("
    SELECT user_id, pickup_date, return_date, status
    FROM reservations
    WHERE vehicle_id = ?
      AND (status = 'en_route' OR (status = 'reserved' AND return_date >= NOW()))
    ORDER BY return_date DESC
    LIMIT 1
");
$stAppRes->execute([(int)$v['id']]);
$activeApprovedRes = $stAppRes->fetch(PDO::FETCH_ASSOC) ?: null;
$showReservedReturnPopup = ($activeApprovedRes !== null && (int)$activeApprovedRes['user_id'] !== customer_user_id());
$approvedReturnLabel = $activeApprovedRes ? (date('M j, Y · g:i A', strtotime($activeApprovedRes['return_date'])) . ' PHT') : '';
$approvedPickupLabel = $activeApprovedRes ? (date('M j, Y · g:i A', strtotime($activeApprovedRes['pickup_date'])) . ' PHT') : '';

// Fetch real vehicle reviews from database (schema-safe)
$vFullNameForRev = trim(($v['brand'] ?: $v['make']) . ' ' . $v['model']);
$vehicleReviews = get_vehicle_reviews($pdo, $v['id'], $vFullNameForRev, $v['model']);
$revCount = count($vehicleReviews);
$revAvg = $revCount > 0 ? round(array_sum(array_column($vehicleReviews, 'rating')) / $revCount, 1) : 0;

// Check if logged-in customer is eligible to review (completed rental with no review yet)
$canWriteReview = customer_can_review_vehicle($pdo, customer_user_id(), $v['id']);

// Image resolution - local downloaded vehicle photo
$vehiclePhoto = vehicle_image_url($v['image_path'] ?: $v['image_url']);

// Custom descriptions per vehicle or mockup standard
$vehicleFullName = ($v['brand'] ?: $v['make']) . ' ' . $v['model'];
$descP1 = !empty($v['description']) 
    ? $v['description'] 
    : 'Engineered for executive journeys, family holiday retreats, and extended provincial touring across Northern and Southern Luzon. The ' . e($vehicleFullName) . ' delivers an authoritative presence combined with whisper-quiet cabin insulation and responsive performance.';

$descP2 = 'Equipped with full safety sensors, adaptive drive controls, and advanced connectivity. Whether navigating metropolitan Manila corridors or winding ascent routes up to Baguio and Tagaytay, this self-drive vehicle delivers absolute confidence and spacious comfort.';

// User / Driver details from logged-in session (never inject fake defaults)
$driverName = trim(($me['first_name'] ?? '') . ' ' . (($me['last_name'] ?? '') === '-' ? '' : ($me['last_name'] ?? '')));
$driverPhone = trim($me['phone'] ?? '');
$driverAddress = trim($me['address'] ?? '');
$driverLicense = trim($me['license_number'] ?? '');

$backUrl = (!empty($_SERVER['HTTP_REFERER']) && str_contains($_SERVER['HTTP_REFERER'], 'browse')) ? $C . 'browse.php' : $C . 'dashboard.php';
$backLabel = str_contains($backUrl, 'browse') ? 'Back to Browse' : 'Back to Dashboard';
?>

<div class="v-details-container">
    <!-- Top Action Bar -->
    <div class="v-top-bar">
        <a href="<?= $backUrl ?>" class="back-link">
            <i class="fa-solid fa-arrow-left"></i> <?= $backLabel ?>
        </a>
        <div class="v-top-actions">
            <button type="button" class="btn-v-action" id="shareBtn" onclick="(function(btn){ var url = window.location.href; var done = function(){ var orig = btn.innerHTML; btn.innerHTML = '<i class=&quot;fa-solid fa-check&quot; style=&quot;color:#16a34a;&quot;></i> Link Copied!'; btn.disabled = true; setTimeout(function(){ btn.innerHTML = orig; btn.disabled = false; }, 2000); }; if (navigator.clipboard && navigator.clipboard.writeText) { navigator.clipboard.writeText(url).then(done).catch(done); } else { var ta = document.createElement('textarea'); ta.value = url; document.body.appendChild(ta); ta.select(); try { document.execCommand('copy'); } catch(e){} document.body.removeChild(ta); done(); } })(this);">
                <i class="fa-solid fa-share-nodes"></i> Share
            </button>
        </div>
    </div>

    <!-- Main Split Layout (Left: Details, Visuals, Overview | Right: Merged Price Overview & Reservation) -->
    <div class="v-main-split">
        <!-- ================= LEFT COLUMN: DETAILS & SPECS ================= -->
        <div class="v-left-col">
            <!-- Header Block -->
            <div class="v-header-block">
                <div class="v-category-fleet">
                    <?= e($categoryClass) ?> &bull; Fleet Plate: <?= e($fleetPlate) ?>
                </div>
                <div class="v-title-row">
                    <h1 class="v-main-title"><?= e($vehicleFullName) ?></h1>
                    <?php if ($isMaintenance): ?>
                        <span class="v-status-pill reserved" id="vehicleLeftStatusPill" style="background:#fee2e2;color:#b91c1c;border-color:#fca5a5;">
                            <span class="dot" style="background:#dc2626;"></span> Under Maintenance
                        </span>
                    <?php else: ?>
                        <span class="v-status-pill <?= $isInitiallyAvailable ? '' : 'reserved' ?>" id="vehicleLeftStatusPill">
                            <span class="dot"></span> <?= $isInitiallyAvailable ? 'Available' : ($isScheduleValid ? 'Reserved' : 'Policy Notice') ?>
                        </span>
                    <?php endif; ?>
                </div>
            </div>

            <!-- Big Visual Card -->
            <div class="v-visual-card">
                <img src="<?= e($vehiclePhoto) ?>" alt="<?= e($vehicleFullName) ?>" class="v-visual-img">
                <span class="v-chip-left">
                    <i class="fa-solid fa-shield-halved"></i> Fully Inspected &amp; Sanitized
                </span>
                <span class="v-chip-right">
                    <i class="fa-solid fa-camera"></i> Exterior &amp; Cockpit (360&deg;)
                </span>
            </div>

            <!-- 4 Key Spec Badges -->
            <div class="v-key-specs-grid">
                <div class="key-spec-box">
                    <div class="key-spec-icon"><i class="fa-solid fa-user-group"></i></div>
                    <div class="key-spec-text">
                        <span class="key-spec-lbl">PASSENGER</span>
                        <span class="key-spec-val"><?= (int)($v['seating_capacity'] ?: $v['seats']) ?> Seats</span>
                    </div>
                </div>
                <div class="key-spec-box">
                    <div class="key-spec-icon"><i class="fa-solid fa-door-closed"></i></div>
                    <div class="key-spec-text">
                        <span class="key-spec-lbl">DOORS</span>
                        <span class="key-spec-val"><?= (int)($v['passenger_doors'] ?? ($v['category'] === 'Sedan' ? 4 : 5)) ?> Doors</span>
                    </div>
                </div>
                <div class="key-spec-box">
                    <div class="key-spec-icon"><i class="fa-solid fa-gauge-high"></i></div>
                    <div class="key-spec-text">
                        <span class="key-spec-lbl">CONSUMPTION</span>
                        <span class="key-spec-val"><?= e($v['fuel_consumption'] ?? '14.5 km/L') ?></span>
                    </div>
                </div>
                <div class="key-spec-box">
                    <div class="key-spec-icon"><i class="fa-solid fa-dharmachakra"></i></div>
                    <div class="key-spec-text">
                        <span class="key-spec-lbl">TRANSMISSION</span>
                        <span class="key-spec-val"><?= e($v['transmission']) ?></span>
                    </div>
                </div>
            </div>

            <!-- Section: Vehicle Overview -->
            <div class="v-section-head">
                <h2 class="v-section-title">Vehicle Overview</h2>
                <span class="v-section-sub"><?= (int)$v['year'] ?> <?= e($v['model']) ?></span>
            </div>
            <div class="v-overview-grid">
                <div class="v-overview-item">
                    <i class="fa-solid fa-palette v-overview-icon"></i>
                    <div class="v-overview-content">
                        <span class="v-overview-lbl">EXTERIOR COLOR</span>
                        <span class="v-overview-val"><?= e($v['exterior_color'] ?? 'Platinum White Pearl') ?></span>
                    </div>
                </div>
                <div class="v-overview-item">
                    <i class="fa-solid fa-couch v-overview-icon"></i>
                    <div class="v-overview-content">
                        <span class="v-overview-lbl">INTERIOR COLOR</span>
                        <span class="v-overview-val"><?= e($v['interior_color'] ?? 'Dual-Tone Black & Charcoal') ?></span>
                    </div>
                </div>
                <div class="v-overview-item">
                    <i class="fa-solid fa-gauge-high v-overview-icon"></i>
                    <div class="v-overview-content">
                        <span class="v-overview-lbl">TRANSMISSION</span>
                        <span class="v-overview-val"><?= e($v['transmission']) ?></span>
                    </div>
                </div>
                <div class="v-overview-item">
                    <i class="fa-solid fa-gears v-overview-icon"></i>
                    <div class="v-overview-content">
                        <span class="v-overview-lbl">ENGINE CAPACITY</span>
                        <span class="v-overview-val"><?= e($v['engine_specs'] ?: ($v['specs_text'] ?: '1.5L 4-Cylinder DOHC')) ?></span>
                    </div>
                </div>
                <div class="v-overview-item">
                    <i class="fa-solid fa-gas-pump v-overview-icon"></i>
                    <div class="v-overview-content">
                        <span class="v-overview-lbl">FUEL TYPE</span>
                        <span class="v-overview-val"><?= e($v['fuel_type']) ?></span>
                    </div>
                </div>
                <div class="v-overview-item">
                    <i class="fa-solid fa-location-arrow v-overview-icon"></i>
                    <div class="v-overview-content">
                        <span class="v-overview-lbl">GPS NAVIGATION</span>
                        <span class="v-overview-val">Built-in Apple CarPlay &amp; Android Auto GPS</span>
                    </div>
                </div>
            </div>

            <!-- Vehicle Details: Toll Fee Responsibility Notice -->
            <div id="vehicleDetailsTollBox" style="margin:14px 0 22px; padding:13px 16px; border-radius:12px; background:<?= e($activeTollMeta['badge_bg']) ?>; border:1px solid <?= e($activeTollMeta['badge_border']) ?>; display:flex; align-items:flex-start; gap:12px;">
                <div style="width:34px; height:34px; border-radius:9px; background:#ffffff; border:1px solid <?= e($activeTollMeta['badge_border']) ?>; color:<?= e($activeTollMeta['badge_color']) ?>; display:inline-flex; align-items:center; justify-content:center; flex-shrink:0; font-size:15px;">
                    <i class="fa-solid fa-road-barrier"></i>
                </div>
                <div style="font-size:12.5px; line-height:1.5; color:#1e293b;">
                    <div style="font-size:10.5px; font-weight:800; text-transform:uppercase; letter-spacing:0.05em; color:<?= e($activeTollMeta['badge_color']) ?>;">Toll Fee Responsibility</div>
                    <div style="font-weight:700; color:#0f172a; margin-top:1px;" id="vehDetailTollTitle"><?= e($activeTollMeta['label']) ?></div>
                    <div style="font-size:12px; color:#475569; margin-top:2px;" id="vehDetailTollDesc"><?= e($activeTollMeta['description']) ?></div>
                </div>
            </div>

            <!-- Section: Description -->
            <div class="v-section-head">
                <h2 class="v-section-title">Description</h2>
            </div>
            <div class="v-desc-body">
                <p><?= e($descP1) ?></p>
                <p><?= e($descP2) ?></p>
            </div>

            <!-- Section: Vehicle Highlights (Dynamic from DB Specs) -->
            <div class="v-section-head">
                <h2 class="v-section-title">Vehicle Highlights</h2>
            </div>
            <div class="v-features-grid">
                <div class="v-feature-card">
                    <div class="v-feature-icon-box"><i class="fa-solid fa-users"></i></div>
                    <h3 class="v-feature-title"><?= (int)($v['seating_capacity'] ?: $v['seats']) ?>-Seater <?= e($v['category'] ?: $v['category_name']) ?> Cabin</h3>
                    <p class="v-feature-desc"><?= e($v['interior_color'] ?: 'Modern Cabin Trim') ?> interior with <?= (int)($v['passenger_doors'] ?? ($v['category'] === 'Sedan' ? 4 : 5)) ?>-door access and full cabin climate control.</p>
                </div>
                <div class="v-feature-card">
                    <div class="v-feature-icon-box"><i class="fa-solid fa-gas-pump"></i></div>
                    <h3 class="v-feature-title"><?= e($v['fuel_type']) ?> &middot; <?= e($v['transmission']) ?></h3>
                    <p class="v-feature-desc">Rated at <?= e($v['fuel_consumption'] ?: '14.5 km/L') ?> fuel efficiency with <?= e($v['engine_specs'] ?: ($v['specs_text'] ?: 'factory-maintained powertrain')) ?>.</p>
                </div>
                <div class="v-feature-card">
                    <div class="v-feature-icon-box"><i class="fa-solid fa-location-dot"></i></div>
                    <h3 class="v-feature-title"><?= e($assignedBranch['city'] ?? 'Metro Manila') ?> Fleet Hub Ready</h3>
                    <p class="v-feature-desc">Assigned to <?= e($assignedBranch['name'] ?? 'DriveSphere Central Hub') ?> (<?= e($branchOpHours) ?>) with <?= number_format((int)($v['odometer'] ?? 0)) ?> km verified odometer.</p>
                </div>
            </div>

            <!-- Trust Guarantees & Direct Unit -->
            <div style="margin-top: 32px; display: flex; flex-direction: column; gap: 14px;">
                <div class="w-trust-list" style="background: #ffffff; border: 1px solid #e2e8f0; border-radius: 12px; padding: 18px 20px;">
                    <div class="w-trust-item" style="margin-bottom: 12px;">
                        <i class="fa-regular fa-circle-check" style="color: #22c55e;"></i>
                        <span><strong>Free Cancellation</strong> up to 24 hours before pickup time.</span>
                    </div>
                    <div class="w-trust-item" style="margin-bottom: 12px;">
                        <i class="fa-solid fa-headset" style="color: #0284c7;"></i>
                        <span>24/7 Customer Support &amp; Fleet Hotline: <strong>(02) 8888-DRIVE</strong></span>
                    </div>
                    <div class="w-trust-item">
                        <i class="fa-solid fa-shield-halved" style="color: #0284c7;"></i>
                        <span>Full LTFRB &amp; Comprehensive Commercial Insurance coverage provided.</span>
                    </div>
                </div>

                <div class="direct-unit-card" style="margin: 0;">
                    <div class="direct-unit-icon">
                        <img src="<?= BASE_URL ?>images/DriveSphere_logo.jpg" alt="DriveSphere Logo">
                    </div>
                    <div>
                        <div class="direct-unit-title">DRIVESPHERE DIRECT</div>
                        <p class="direct-unit-desc">Official fleet unit. No middleman broker markups.</p>
                    </div>
                </div>
            </div>

            <!-- Section: Customer Reviews (Shopee-style E-Commerce Layout) -->
            <?php
                $starCounts = [5 => 0, 4 => 0, 3 => 0, 2 => 0, 1 => 0];
                foreach ($vehicleReviews as $rvItem) {
                    $rs = max(1, min(5, (int)round((float)$rvItem['rating'])));
                    $starCounts[$rs]++;
                }
            ?>
            <div id="vehicleReviews" style="margin-top: 32px; background: #ffffff; border: 1px solid #e2e8f0; border-radius: 14px; padding: 22px; scroll-margin-top: 84px;">
                <div style="display:flex; justify-content:space-between; align-items:center; flex-wrap:wrap; gap:14px; padding:16px; background:#fffbeb; border:1px solid #fde68a; border-radius:12px;">
                    <div style="display:flex; align-items:center; gap:14px;">
                        <div style="text-align:center;">
                            <div style="font-size:28px; font-weight:800; color:#b45309; line-height:1;">
                                <?= $revCount > 0 ? number_format((float)$revAvg, 1) : '—' ?> <span style="font-size:13px; font-weight:600; color:#92400e;">out of 5</span>
                            </div>
                            <div style="color:#f59e0b; font-size:14px; margin-top:4px; letter-spacing:1px;">
                                <?php for ($s = 1; $s <= 5; $s++): ?>
                                    <i class="fa-<?= ($revCount > 0 && $s <= round($revAvg)) ? 'solid' : 'regular' ?> fa-star"></i>
                                <?php endfor; ?>
                            </div>
                            <div style="font-size:11.5px; color:#92400e; font-weight:600; margin-top:3px;"><?= $revCount ?> Verified Review<?= $revCount === 1 ? '' : 's' ?></div>
                        </div>
                    </div>
                    <div id="reviewStarFilters" style="display:flex; flex-wrap:wrap; gap:6px; align-items:center;">
                        <button type="button" class="rev-star-tab active" data-star="all" style="padding:6px 12px; border-radius:8px; border:1px solid #f59e0b; background:#f59e0b; color:#ffffff; font-size:12px; font-weight:700; cursor:pointer;">All (<?= $revCount ?>)</button>
                        <?php for ($s = 5; $s >= 1; $s--): ?>
                            <button type="button" class="rev-star-tab" data-star="<?= $s ?>" style="padding:6px 10px; border-radius:8px; border:1px solid #fde68a; background:#ffffff; color:#78716c; font-size:12px; font-weight:600; cursor:pointer;"><?= $s ?> Star (<?= $starCounts[$s] ?>)</button>
                        <?php endfor; ?>
                    </div>
                </div>

                <?php if ($canWriteReview): ?>
                    <form method="post" action="<?= BASE_URL ?>actions/review_action.php" style="margin-top:16px; background:#f8fafc; border:1px solid #e2e8f0; border-radius:10px; padding:16px;">
                        <?= csrf_field() ?>
                        <input type="hidden" name="vehicle_id" value="<?= (int)$v['id'] ?>">
                        <div style="font-weight:700; font-size:13.5px; color:#0f172a; margin-bottom:10px;">
                            <i class="fa-regular fa-pen-to-square" style="color:#0284c7;"></i> Rate Your Completed Rental
                        </div>
                        <div style="display:flex; gap:12px; align-items:center; margin-bottom:10px; flex-wrap:wrap;">
                            <label style="font-size:12px; font-weight:600; color:#475569;">Rating:</label>
                            <select name="rating" required style="padding:6px 10px; border:1px solid #cbd5e1; border-radius:6px; font-size:13px; font-weight:600;">
                                <option value="5">5 Stars — Excellent</option>
                                <option value="4">4 Stars — Very Good</option>
                                <option value="3">3 Stars — Good</option>
                                <option value="2">2 Stars — Fair</option>
                                <option value="1">1 Star — Poor</option>
                            </select>
                        </div>
                        <textarea name="review_text" required minlength="5" maxlength="1000" rows="3" placeholder="Share how the vehicle performed, cleanliness, and pickup experience..." style="width:100%; padding:10px; border:1px solid #cbd5e1; border-radius:8px; font-size:13px; font-family:inherit; resize:vertical;"></textarea>
                        <div style="margin-top:10px; text-align:right;">
                            <button type="submit" class="btn-d" style="padding:8px 16px; border-radius:8px; font-size:12.5px; font-weight:700; cursor:pointer;">Submit Review</button>
                        </div>
                    </form>
                <?php endif; ?>

                <div id="reviewCardsList" style="margin-top:16px; display:flex; flex-direction:column; gap:14px;">
                    <?php if ($vehicleReviews): ?>
                        <?php foreach ($vehicleReviews as $rv):
                            $rvStar = max(1, min(5, (int)round((float)$rv['rating'])));
                            $rvNameParts = preg_split('/\s+/', trim($rv['reviewer_name']));
                            $rvInitials = strtoupper(substr($rvNameParts[0] ?? 'R', 0, 1) . substr($rvNameParts[1] ?? '', 0, 1));
                        ?>
                            <div class="vehicle-review-item" data-star="<?= $rvStar ?>" style="padding:14px; border:1px solid #f1f5f9; border-radius:10px; background:#fafafa;">
                                <div style="display:flex; justify-content:space-between; align-items:flex-start; gap:10px; margin-bottom:6px; flex-wrap:wrap;">
                                    <div style="display:flex; align-items:center; gap:10px;">
                                        <span style="width:34px; height:34px; border-radius:50%; background:#0f172a; color:#ffffff; display:inline-flex; align-items:center; justify-content:center; font-size:12px; font-weight:800; flex-shrink:0;"><?= e($rvInitials) ?></span>
                                        <div>
                                            <div style="font-weight:700; font-size:13.5px; color:#0f172a; display:flex; align-items:center; gap:6px; flex-wrap:wrap;">
                                                <?= e($rv['reviewer_name']) ?>
                                                <span style="font-size:10px; font-weight:700; background:#ecfdf5; color:#059669; border:1px solid #a7f3d0; padding:1px 6px; border-radius:999px;"><i class="fa-solid fa-circle-check"></i> Verified Renter</span>
                                            </div>
                                            <div style="font-size:11px; color:#64748b;"><?= e($rv['reviewer_title']) ?> &bull; <?= e($rv['location_tag']) ?></div>
                                        </div>
                                    </div>
                                    <div style="text-align:right;">
                                        <div style="color:#f59e0b; font-size:12px;">
                                            <?php for ($s = 1; $s <= 5; $s++): ?>
                                                <i class="fa-<?= $s <= $rvStar ? 'solid' : 'regular' ?> fa-star"></i>
                                            <?php endfor; ?>
                                        </div>
                                        <div style="font-size:11px; color:#94a3b8;"><?= date('M j, Y', strtotime($rv['review_date'])) ?></div>
                                    </div>
                                </div>
                                <p style="margin:8px 0 0; font-size:13px; line-height:1.55; color:#334155;"><?= e($rv['review_text']) ?></p>
                            </div>
                        <?php endforeach; ?>
                        <div id="reviewFilterEmpty" style="display:none; text-align:center; padding:18px 12px; color:#64748b; font-size:13px;">
                            No reviews match this star rating filter.
                        </div>
                    <?php else: ?>
                        <div style="text-align:center; padding:24px 12px; color:#64748b; font-size:13px;">
                            <i class="fa-regular fa-comment-dots" style="font-size:24px; color:#cbd5e1; display:block; margin-bottom:6px;"></i>
                            No customer reviews yet for this vehicle. Complete a rental to be the first to leave feedback!
                        </div>
                    <?php endif; ?>
                </div>
            </div>
            <script>
            document.addEventListener('DOMContentLoaded', function() {
                const tabs = document.querySelectorAll('#reviewStarFilters .rev-star-tab');
                const items = document.querySelectorAll('#reviewCardsList .vehicle-review-item');
                const emptyMsg = document.getElementById('reviewFilterEmpty');
                tabs.forEach(tab => {
                    tab.addEventListener('click', function() {
                        const targetStar = this.getAttribute('data-star');
                        tabs.forEach(t => {
                            const isAct = t === this;
                            t.classList.toggle('active', isAct);
                            t.style.background = isAct ? '#f59e0b' : '#ffffff';
                            t.style.borderColor = isAct ? '#f59e0b' : '#fde68a';
                            t.style.color = isAct ? '#ffffff' : '#78716c';
                        });
                        let shown = 0;
                        items.forEach(it => {
                            const match = (targetStar === 'all') || (it.getAttribute('data-star') === targetStar);
                            it.style.display = match ? '' : 'none';
                            if (match) shown++;
                        });
                        if (emptyMsg) emptyMsg.style.display = (items.length > 0 && shown === 0) ? 'block' : 'none';
                    });
                });
            });
            </script>
        </div>

        <!-- ================= RIGHT COLUMN: MERGED PRICE OVERVIEW & RESERVATION ================= -->
        <div class="v-right-col v-merged-col">
            <!-- Header Block -->
            <div class="merged-head-block">
                <h2 class="merged-main-title">Price Overview</h2>
                <p class="merged-main-sub">Review rental period, vehicle schedule, and transparent fee schedule before final authorization.</p>
            </div>

            <form method="post" action="<?= BASE_URL ?>actions/request_action.php" id="mergedReservationForm">
                <?= csrf_field() ?>
                <input type="hidden" name="vehicle_id" value="<?= (int)$v['id'] ?>">

                <!-- Card 1: VEHICLE NAME Card -->
                <div class="merged-card merged-v-card">
                    <div class="merged-v-top-row">
                        <span class="merged-card-label">VEHICLE NAME</span>
                        <span class="merged-avail-badge <?= $isInitiallyAvailable ? 'available' : 'unavailable' ?>" id="topAvailBadge">
                            <span class="dot"></span> <span id="topAvailText"><?= $isMaintenance ? 'Under Maintenance' : ($isInitiallyAvailable ? 'Available' : ($isScheduleValid ? 'Reserved' : 'Policy Notice')) ?></span>
                        </span>
                    </div>
                    <div class="merged-v-bottom-row">
                        <div class="merged-v-title"><?= e($vehicleFullName) ?></div>
                        <div class="merged-v-price-block">
                            <span class="m-price-tag" id="headerRateTag"><?= e(strtoupper(service_type_short_label($selectedService) . ' · ' . driving_location_short_label($selectedLocation))) ?></span>
                            <div class="m-price-val-wrap">
                                <span class="m-price-val" id="headerDailyRateVal">₱<?= number_format($dailyRate, 0) ?></span>
                                <span class="m-price-sub">/ day</span>
                            </div>
                        </div>
                    </div>
                </div>

                <!-- Card 1B: Rental Service & Driving Location Selector -->
                <div class="merged-card" style="margin-top: 18px;" id="rateOptionsCard">
                    <span class="ds-step-badge"><i class="fa-solid fa-1"></i> Step 1 &middot; Service &amp; Driving Area</span>
                    <div class="merged-card-title" style="margin-bottom: 12px;">
                        <i class="fa-solid fa-sliders"></i> Rental Service &amp; Driving Location
                    </div>

                    <?php if (!$hasValidRate): ?>
                        <div style="background:#fef2f2; border:1px solid #fecaca; border-radius:8px; padding:12px 14px; font-size:12.5px; color:#991b1b;">
                            <i class="fa-solid fa-circle-exclamation"></i> Rental rates are not yet configured for this vehicle. Please check back later or choose another vehicle.
                        </div>
                    <?php else: ?>
                        <!-- Service Type Selector (Only render supported services) -->
                        <div style="margin-bottom: 14px;">
                            <div style="font-size:11px; font-weight:700; color:#64748b; text-transform:uppercase; letter-spacing:0.05em; margin-bottom:7px;">
                                1. Select Rental Service
                            </div>
                            <div style="display:grid; grid-template-columns:repeat(<?= count($supportedServices) > 1 ? 2 : 1 ?>, minmax(0, 1fr)); gap:8px;" id="serviceOptionsGrid">
                                <?php if (in_array('self_drive', $supportedServices, true)): ?>
                                    <?php $isSelfSel = ($selectedService === 'self_drive'); ?>
                                    <label class="ds-opt-card" data-group="service" data-value="self_drive" style="border:1.5px solid <?= $isSelfSel ? '#0284c7' : '#e2e8f0' ?>; background:<?= $isSelfSel ? '#f0f9ff' : '#ffffff' ?>; border-radius:10px; padding:10px 12px; cursor:pointer; display:flex; align-items:flex-start; gap:8px; transition:all 0.15s;">
                                        <input type="radio" name="service_type" value="self_drive" <?= $isSelfSel ? 'checked' : '' ?> style="margin-top:3px; accent-color:#0284c7;">
                                        <span style="display:block; line-height:1.3;">
                                            <span style="display:block; font-size:12.5px; font-weight:700; color:#0f172a;"><i class="fa-solid fa-car-side" style="color:#0284c7; margin-right:4px;"></i>Self-Drive</span>
                                            <span style="display:block; font-size:11px; color:#64748b;">Without Driver</span>
                                        </span>
                                    </label>
                                <?php endif; ?>

                                <?php if (in_array('with_driver', $supportedServices, true)): ?>
                                    <?php $isDrvSel = ($selectedService === 'with_driver'); ?>
                                    <label class="ds-opt-card" data-group="service" data-value="with_driver" style="border:1.5px solid <?= $isDrvSel ? '#0284c7' : '#e2e8f0' ?>; background:<?= $isDrvSel ? '#f0f9ff' : '#ffffff' ?>; border-radius:10px; padding:10px 12px; cursor:pointer; display:flex; align-items:flex-start; gap:8px; transition:all 0.15s;">
                                        <input type="radio" name="service_type" value="with_driver" <?= $isDrvSel ? 'checked' : '' ?> style="margin-top:3px; accent-color:#0284c7;">
                                        <span style="display:block; line-height:1.3;">
                                            <span style="display:block; font-size:12.5px; font-weight:700; color:#0f172a;"><i class="fa-solid fa-user-tie" style="color:#0f766e; margin-right:4px;"></i>With Driver</span>
                                            <span style="display:block; font-size:11px; color:#64748b;">Chauffeur Provided</span>
                                        </span>
                                    </label>
                                <?php endif; ?>
                            </div>
                        </div>

                        <!-- Driving Location Selector (Only show locations supported by active service) -->
                        <div>
                            <div style="font-size:11px; font-weight:700; color:#64748b; text-transform:uppercase; letter-spacing:0.05em; margin-bottom:7px;">
                                2. Select Driving Location / Type
                            </div>
                            <div style="display:grid; grid-template-columns:repeat(<?= count($locsForSelectedService) > 1 ? 2 : 1 ?>, minmax(0, 1fr)); gap:8px;" id="locationOptionsGrid">
                                <?php if (in_array('city', $supportedLocsOverall, true)): ?>
                                    <?php
                                        $cityRateInit = $rateMatrix[$selectedService]['city'];
                                        $cityVisibleInit = ($cityRateInit !== null);
                                        $isCitySel = ($selectedLocation === 'city');
                                    ?>
                                    <label class="ds-opt-card" id="locCardCity" data-group="location" data-value="city" style="border:1.5px solid <?= $isCitySel ? '#0284c7' : '#e2e8f0' ?>; background:<?= $isCitySel ? '#f0f9ff' : '#ffffff' ?>; border-radius:10px; padding:10px 12px; cursor:pointer; display:<?= $cityVisibleInit ? 'flex' : 'none' ?>; align-items:flex-start; gap:8px; transition:all 0.15s;">
                                        <input type="radio" name="driving_location" id="locRadioCity" value="city" <?= $isCitySel ? 'checked' : '' ?> <?= !$cityVisibleInit ? 'disabled' : '' ?> style="margin-top:3px; accent-color:#0284c7;">
                                        <span style="display:block; line-height:1.3; flex:1;">
                                            <span style="display:block; font-size:12.5px; font-weight:700; color:#0f172a;"><i class="fa-solid fa-city" style="color:#0284c7; margin-right:4px;"></i>Within City</span>
                                            <span style="display:block; font-size:11px; color:#64748b;">City Driving</span>
                                            <span id="locRateCity" style="display:inline-block; margin-top:4px; font-size:11.5px; font-weight:800; color:#0369a1;"><?= $cityRateInit !== null ? ('₱' . number_format($cityRateInit, 0) . ' / day') : '' ?></span>
                                        </span>
                                    </label>
                                <?php endif; ?>

                                <?php if (in_array('out_of_town', $supportedLocsOverall, true)): ?>
                                    <?php
                                        $outRateInit = $rateMatrix[$selectedService]['out_of_town'];
                                        $outVisibleInit = ($outRateInit !== null);
                                        $isOutSel = ($selectedLocation === 'out_of_town');
                                    ?>
                                    <label class="ds-opt-card" id="locCardOut" data-group="location" data-value="out_of_town" style="border:1.5px solid <?= $isOutSel ? '#0284c7' : '#e2e8f0' ?>; background:<?= $isOutSel ? '#f0f9ff' : '#ffffff' ?>; border-radius:10px; padding:10px 12px; cursor:pointer; display:<?= $outVisibleInit ? 'flex' : 'none' ?>; align-items:flex-start; gap:8px; transition:all 0.15s;">
                                        <input type="radio" name="driving_location" id="locRadioOut" value="out_of_town" <?= $isOutSel ? 'checked' : '' ?> <?= !$outVisibleInit ? 'disabled' : '' ?> style="margin-top:3px; accent-color:#0284c7;">
                                        <span style="display:block; line-height:1.3; flex:1;">
                                            <span style="display:block; font-size:12.5px; font-weight:700; color:#0f172a;"><i class="fa-solid fa-road" style="color:#0284c7; margin-right:4px;"></i>Out-of-Town</span>
                                            <span style="display:block; font-size:11px; color:#64748b;">Provincial / Long Drive</span>
                                            <span id="locRateOut" style="display:inline-block; margin-top:4px; font-size:11.5px; font-weight:800; color:#0369a1;"><?= $outRateInit !== null ? ('₱' . number_format($outRateInit, 0) . ' / day') : '' ?></span>
                                        </span>
                                    </label>
                                <?php endif; ?>
                            </div>
                        </div>
                    <?php endif; ?>
                </div>

                <!-- Card 2: Rental Period Card with Office Hours & Policy Notice -->
                <div class="merged-card merged-period-card" style="margin-top: 18px;">
                    <span class="ds-step-badge"><i class="fa-solid fa-2"></i> Step 2 &middot; Pickup, Return &amp; Hub</span>
                    <div class="merged-period-head">
                        <div class="merged-card-title">
                            <i class="fa-regular fa-calendar-days"></i> Rental Period &amp; Schedule
                        </div>
                        <span class="merged-days-badge" id="daysBadge"><?= $days ?> Day<?= $days > 1 ? 's' : '' ?> Rental</span>
                    </div>

                    <!-- Policy, Operating Hours & Same-Day Availability Banner (Dynamic from system_settings) -->
                    <div style="background: #eff6ff; border: 1px solid #bfdbfe; border-radius: 8px; padding: 10px 14px; font-size: 11.5px; line-height: 1.5; color: #1e40af;">
                        <div style="display: flex; align-items: center; justify-content: space-between; flex-wrap: wrap; gap: 6px; font-weight: 700; margin-bottom: 3px;">
                            <span><i class="fa-solid fa-clock"></i> Official Office Hours: <?= e($branchOpHours) ?> (PHT)</span>
                            <span style="font-size:10.5px; font-weight:800; padding:2px 8px; border-radius:999px; background:<?= $vehSameDay['has_slot_today'] ? '#dcfce7' : ($vehSameDay['allowed'] ? '#fef3c7' : '#f1f5f9') ?>; color:<?= $vehSameDay['has_slot_today'] ? '#15803d' : ($vehSameDay['allowed'] ? '#92400e' : '#475569') ?>;">
                                <i class="fa-solid fa-bolt"></i> <?= e($vehSameDay['badge_label']) ?>
                            </span>
                        </div>
                        <div>
                            <strong>Advance Reservations:</strong> Future reservations require <?= e($advCfg['min']) ?> to <?= e($advCfg['max']) ?> hours advance notice.
                        </div>
                        <div style="margin-top:3px;">
                            <strong>Same-Day Requests:</strong> <?= e($vehSameDay['description']) ?>
                        </div>
                        <?php if ($vehSameDay['has_slot_today'] && !empty($vehSameDay['earliest_slot'])): ?>
                            <div style="margin-top:7px;">
                                <button type="button" id="btnPickSameDay" data-today="<?= date('Y-m-d') ?>" data-slot="<?= e($vehSameDay['earliest_slot']) ?>" data-ret-slot="<?= e($ohCfg['end']) ?>" style="padding:4px 10px; border-radius:6px; border:1px solid #0284c7; background:#ffffff; color:#0369a1; font-size:11px; font-weight:700; cursor:pointer;">
                                    <i class="fa-solid fa-bolt"></i> Request Same-Day Pickup Today (Earliest: <?= date('g:i A', strtotime(date('Y-m-d') . ' ' . $vehSameDay['earliest_slot'] . ':00')) ?> PHT)
                                </button>
                            </div>
                        <?php endif; ?>
                    </div>

                    <!-- Explicit Same-Day Pending Confirmation Notice -->
                    <div id="sameDayPendingNotice" style="margin-top:10px; <?= $isSelectedSameDay ? '' : 'display:none;' ?> background:#fff7ed; border:1px solid #fdba74; border-left:4px solid #ea580c; border-radius:8px; padding:9px 12px; font-size:11.5px; color:#9a3412; line-height:1.45;">
                        <strong><i class="fa-solid fa-hourglass-half"></i> Same-Day Booking Request &mdash; Subject to Admin Confirmation:</strong>
                        Same-day booking requests are <strong>not instantly approved</strong>. An administrator will review vehicle availability, preparation time (minimum <?= e($sameDayCfg['cutoff_label']) ?> cutoff), and your approved verification documents before confirming or declining.
                    </div>

                    <!-- Date & Time Grid -->
                    <div class="merged-dates-grid">
                        <div class="merged-date-cell">
                            <div class="merged-date-meta">
                                <span class="date-lbl">Pick-up Date</span>
                                <span class="time-lbl"><i class="fa-solid fa-business-time"></i> <?= e($branchOpHours) ?></span>
                            </div>
                            <div class="merged-date-input-wrap" style="margin-bottom: 6px;">
                                <input type="date" name="pickup_date" id="pickupDateInput" value="<?= e($pickupDateVal) ?>" required min="<?= date('Y-m-d') ?>">
                                <i class="fa-regular fa-calendar"></i>
                            </div>
                            <div style="display: flex; align-items: center; gap: 6px; font-size: 11px; color: #475569;">
                                <span>Time:</span>
                                <select name="pickup_time" id="pickupTimeSelect" style="background:#fff; border:1px solid #cbd5e1; border-radius:6px; padding:3px 6px; font-size:11.5px; font-weight:600; color:#0f172a; outline:none; width:100%;">
                                    <?php foreach ($timeSlots as $tKey => $tLabel): ?>
                                        <option value="<?= $tKey ?>" <?= ($pickupTimeVal === $tKey || substr($pickupTimeVal,0,5) === $tKey) ? 'selected' : '' ?>><?= $tLabel ?></option>
                                    <?php endforeach; ?>
                                </select>
                            </div>
                        </div>

                        <div class="merged-date-cell">
                            <div class="merged-date-meta">
                                <span class="date-lbl">Return Date</span>
                                <span class="time-lbl"><i class="fa-solid fa-business-time"></i> <?= e($branchOpHours) ?></span>
                            </div>
                            <div class="merged-date-input-wrap" style="margin-bottom: 6px;">
                                <input type="date" name="return_date" id="returnDateInput" value="<?= e($returnDateVal) ?>" required min="<?= date('Y-m-d') ?>">
                                <i class="fa-regular fa-calendar"></i>
                            </div>
                            <div style="display: flex; align-items: center; gap: 6px; font-size: 11px; color: #475569;">
                                <span>Time:</span>
                                <select name="return_time" id="returnTimeSelect" style="background:#fff; border:1px solid #cbd5e1; border-radius:6px; padding:3px 6px; font-size:11.5px; font-weight:600; color:#0f172a; outline:none; width:100%;">
                                    <?php foreach ($timeSlots as $tKey => $tLabel): ?>
                                        <option value="<?= $tKey ?>" <?= ($returnTimeVal === $tKey || substr($returnTimeVal,0,5) === $tKey) ? 'selected' : '' ?>><?= $tLabel ?></option>
                                    <?php endforeach; ?>
                                </select>
                            </div>
                        </div>
                    </div>

                    <!-- Hub / Branch Selection -->
                    <div class="merged-hub-row">
                        <i class="fa-solid fa-location-dot" style="color: #0284c7;"></i>
                        <select name="pickup_location" id="pickupLocationSelect" class="merged-hub-select" required>
                            <?php foreach ($allBranches as $b): ?>
                                <option value="<?= e($b['name']) ?>" data-code="<?= e($b['code']) ?>" data-hours="<?= e($branchOpHours) ?>" data-city="<?= e($b['city']) ?>" <?= ($pickupLocationDisplay === $b['name'] || $hubParam === $b['code']) ? 'selected' : '' ?>>
                                    <?= e($b['name']) ?> (<?= e($b['city']) ?>) &bull; <?= e($branchOpHours) ?>
                                </option>
                            <?php endforeach; ?>
                        </select>
                        <input type="hidden" name="return_location" id="returnLocationInput" value="<?= e($pickupLocationDisplay) ?>">
                    </div>

                    <!-- Travel Time & Distance Validation Hint -->
                    <div id="travelTimeBox" style="background: #f8fafc; border: 1px dashed #cbd5e1; border-radius: 6px; padding: 7px 10px; font-size: 11px; color: #475569; display: flex; align-items: center; gap: 8px;">
                        <i class="fa-solid fa-route" style="color: #0284c7;"></i>
                        <span><strong>Estimated Travel:</strong> <span id="travelTimeEstimate">~25–40 mins</span> via city arterial roads. Ensure you arrive within operating hours (<?= e($branchOpHours) ?>).</span>
                    </div>
                </div>

                    <!-- Live Availability Feedback Box -->
                <div id="availStatusBox" class="avail-status-box <?= $isInitiallyAvailable ? 'available' : 'unavailable' ?>" style="margin-top: 18px;">
                    <div class="avail-status-icon">
                        <i class="fa-solid <?= $isInitiallyAvailable ? 'fa-circle-check' : ($isMaintenance ? 'fa-wrench' : 'fa-circle-xmark') ?>" id="availStatusIcon"></i>
                    </div>
                    <div class="avail-status-content">
                        <strong id="availStatusTitle"><?= $isMaintenance ? 'Vehicle Under Maintenance' : ($isInitiallyAvailable ? 'Available for Selected Dates' : ($isScheduleValid ? 'Unavailable for Selected Dates' : 'Scheduling Policy Notice')) ?></strong>
                        <p id="availStatusDesc">
                            <?= $isMaintenance
                                ? 'This vehicle is currently undergoing scheduled maintenance and cannot be reserved at this time.'
                                : ($isInitiallyAvailable 
                                    ? 'Vehicle is verified in fleet stock and open for booking from ' . date('M d, Y g:i A', $pickupTime) . ' to ' . date('M d, Y g:i A', $returnTime) . '.'
                                    : ($isScheduleValid
                                        ? ($activeApprovedRes
                                            ? 'This vehicle has an approved reservation until ' . e($approvedReturnLabel) . '. Expected Return Date: ' . e($approvedReturnLabel) . '.'
                                            : 'Vehicle is currently reserved for part of these dates. Please choose different dates.')
                                        : e($schedCheck['error']))) ?>
                        </p>
                    </div>
                </div>
                <?php if ($activeApprovedRes): ?>
                <div style="margin-top:10px; background:#fef2f2; border:1px solid #fecaca; border-radius:10px; padding:10px 14px; display:flex; align-items:center; justify-content:space-between; flex-wrap:wrap; gap:8px; font-size:12px; color:#991b1b;">
                    <span><i class="fa-regular fa-calendar-check" style="margin-right:6px; color:#dc2626;"></i><strong>Approved Reservation Return Date:</strong></span>
                    <span style="background:#ffffff; border:1px solid #fca5a5; color:#b91c1c; font-weight:800; padding:3px 10px; border-radius:999px;"><?= e($approvedReturnLabel) ?></span>
                </div>
                <?php endif; ?>

                <!-- Card 3: Itemized Breakdown -->
                <div class="merged-breakdown-card" style="margin-top: 18px;">
                    <span class="ds-step-badge"><i class="fa-solid fa-3"></i> Step 3 &middot; Review Pricing &amp; Tolls</span>
                    <div class="merged-breakdown-head">
                        <span>PRICE BREAKDOWN</span>
                        <span class="merged-curr-tag">Philippine Peso (PHP)</span>
                    </div>

                    <!-- Booking Selection Summary Metadata -->
                    <div style="background:#f8fafc; border:1px solid #e2e8f0; border-radius:10px; padding:11px 13px; margin-bottom:12px; display:grid; grid-template-columns:repeat(2, minmax(0, 1fr)); gap:8px 12px; font-size:12px;">
                        <div>
                            <div style="font-size:10px; font-weight:700; color:#64748b; text-transform:uppercase; letter-spacing:0.04em;">Selected Vehicle</div>
                            <div style="font-weight:700; color:#0f172a; margin-top:1px;"><?= e($vehicleFullName) ?></div>
                        </div>
                        <div>
                            <div style="font-size:10px; font-weight:700; color:#64748b; text-transform:uppercase; letter-spacing:0.04em;">Rental Duration</div>
                            <div style="font-weight:700; color:#0f172a; margin-top:1px;" id="bdDuration"><?= $days ?> Day<?= $days > 1 ? 's' : '' ?></div>
                        </div>
                        <div>
                            <div style="font-size:10px; font-weight:700; color:#64748b; text-transform:uppercase; letter-spacing:0.04em;">Service Type</div>
                            <div style="font-weight:700; color:#0369a1; margin-top:1px;" id="bdServiceType"><?= e(service_type_label($selectedService)) ?></div>
                        </div>
                        <div>
                            <div style="font-size:10px; font-weight:700; color:#64748b; text-transform:uppercase; letter-spacing:0.04em;">Driving Location</div>
                            <div style="font-weight:700; color:#0369a1; margin-top:1px;" id="bdDrivingLoc"><?= e(driving_location_label($selectedLocation)) ?></div>
                        </div>
                    </div>

                    <!-- Line 1: Base Rental Price (VATable Sales) -->
                    <div class="merged-item-row">
                        <div class="merged-item-left">
                            <div class="merged-item-title">Base Rental Price (VATable Sales)</div>
                            <div class="merged-item-sub" id="itemBaseSub">
                                <span id="itemDays"><?= $days ?></span> Day<?= $days > 1 ? 's' : '' ?> &times; ₱<?= number_format($vehicleBaseDailyRate, 2) ?> / day (excl. 12% VAT)
                            </div>
                        </div>
                        <div class="merged-item-val" id="itemBaseSubtotal">₱<?= number_format($subtotal, 2) ?></div>
                    </div>

                    <!-- Line 2: Driver Fee (shown only when With Driver is selected) -->
                    <div class="merged-item-row" id="itemDriverRow" style="<?= $selectedService === 'with_driver' ? '' : 'display:none;' ?>">
                        <div class="merged-item-left">
                            <div class="merged-item-title">Driver Fee</div>
                            <div class="merged-item-sub" id="itemDriverSub">
                                <?php if ($driverFee > 0): ?>
                                    <?= $days ?> Day<?= $days > 1 ? 's' : '' ?> &times; ₱<?= number_format($driverFeePerDay, 2) ?> / day chauffeur fee (excl. 12% VAT)
                                <?php else: ?>
                                    Professional chauffeur included in With-Driver daily rate
                                <?php endif; ?>
                            </div>
                        </div>
                        <div class="merged-item-val" id="itemDriverVal"><?= $driverFee > 0 ? ('₱' . number_format($driverFee, 2)) : 'Included' ?></div>
                    </div>

                    <!-- Line 3: Additional Charges — Mandatory Government VAT (12% included in rate) -->
                    <div class="merged-item-row">
                        <div class="merged-item-left">
                            <div class="merged-item-title">Mandatory Government VAT (12%)</div>
                            <div class="merged-item-sub">Included in rental rate &middot; Official BIR e-receipt issued</div>
                        </div>
                        <div class="merged-item-val" id="itemVatAmount">₱<?= number_format($vatAmount, 2) ?></div>
                    </div>

                    <!-- Line 4: Additional Charges — Toll Fee Responsibility -->
                    <div class="merged-item-row" id="itemTollRow">
                        <div class="merged-item-left">
                            <div class="merged-item-title">
                                Toll Fees
                                <i class="fa-solid fa-road-barrier" style="color: #94a3b8; font-size: 12px; margin-left: 3px;"></i>
                            </div>
                            <div class="merged-item-sub" id="itemTollDesc"><?= e($activeTollMeta['description']) ?></div>
                        </div>
                        <div class="merged-item-val" id="itemTollVal" style="color:<?= e($activeTollMeta['badge_color']) ?>; font-size:12.5px; text-align:right; max-width:140px; line-height:1.25;"><?= e($activeTollMeta['breakdown_val']) ?></div>
                    </div>

                    <!-- Line 5: Additional Charges — Late Return Fee Policy -->
                    <div class="merged-item-row">
                        <div class="merged-item-left">
                            <div class="merged-item-title">
                                Additional Charge: Late Return Policy
                                <i class="fa-solid fa-circle-info" style="color: #94a3b8; font-size: 13px;" title="Applies only if returned past scheduled deadline (+10% of daily rate per day)"></i>
                            </div>
                            <div class="merged-item-sub">Applies only if returned past deadline (+10% of daily rate)</div>
                        </div>
                        <div class="merged-item-val" id="itemLateRate">+₱<?= number_format($lateFeeRate, 2) ?> / day</div>
                    </div>

                    <!-- Line 5: Security Deposit -->
                    <div class="merged-item-row">
                        <div class="merged-item-left">
                            <div class="merged-item-title">
                                Refundable Security Deposit
                                <i class="fa-solid fa-circle-info" style="color: #94a3b8; font-size: 13px;"></i>
                            </div>
                            <div class="merged-item-sub">Released immediately upon vehicle return check-in inspection</div>
                        </div>
                        <div class="merged-item-val">₱<?= number_format($deposit, 2) ?>*</div>
                    </div>

                    <div class="merged-deposit-note">
                        *Security deposit is pre-authorized on arrival and does not incur upfront billing.
                    </div>

                    <!-- Dark Navy Net Total Banner -->
                    <div class="merged-total-banner">
                        <div>
                            <div class="m-total-title">ESTIMATED TOTAL</div>
                            <div class="m-total-sub">12% VAT-Inclusive Payable Amount:</div>
                        </div>
                        <div class="m-total-right">
                            <div class="m-total-amount" id="netTotalVal">₱<?= number_format($total, 2) ?></div>
                        </div>
                    </div>
                </div>

                <!-- Card 4: Reservation Form Card -->
                <div class="merged-card merged-res-card" style="margin-top: 18px;">
                    <span class="ds-step-badge"><i class="fa-solid fa-4"></i> Step 4 &middot; Renter Details &amp; Submit</span>
                    <div class="merged-res-head">
                        <div class="merged-card-title">
                            <i class="fa-regular fa-id-card"></i> Reservation
                        </div>
                        <span class="req-status-pill">
                            <span class="req-status-dot"></span> Status: Waiting for Confirmation
                        </span>
                    </div>

                    <!-- Reservation Agreement Box -->
                    <div class="merged-sec-tag" style="display:flex; justify-content:space-between; align-items:center; gap:8px; flex-wrap:wrap;">
                        <span>RESERVATION AGREEMENT</span>
                        <?php if ($activeTermsBooking): ?>
                            <span style="font-size:10.5px; font-weight:700; color:#0369a1; background:#e0f2fe; padding:2px 8px; border-radius:999px;">
                                Terms <?= e($activeTermsBooking['version_code']) ?> &middot; Eff. <?= date('M j, Y', strtotime($activeTermsBooking['effective_date'])) ?>
                            </span>
                        <?php endif; ?>
                    </div>
                    <div class="req-terms-box">
                        <div class="req-terms-head" id="termsHeadTitle"><?= $selectedService === 'with_driver' ? 'DriveSphere With-Driver Service Terms:' : 'DriveSphere Self-Drive Operating Terms:' ?></div>
                        <p class="req-terms-p" id="termsRule1"><?= $selectedService === 'with_driver'
                            ? '1. An authorized DriveSphere driver operates the vehicle for your booking. Primary passenger must complete required identity verification.'
                            : '1. Self-Drive rentals require completed identity verification and an approved, valid Driver\'s License.' ?></p>
                        <p class="req-terms-p">2. Vehicle condition, fuel level, and mileage are recorded before release and after return; normal wear and tear is distinguished from actual damage.</p>
                        <p class="req-terms-p" id="termsRuleToll">3. <strong>Toll Fee Responsibility:</strong> <?= e($activeTollMeta['contract_clause']) ?></p>
                        <details style="margin-top:8px; background:#ffffff; border:1px solid #e2e8f0; border-radius:8px; padding:8px 11px; font-size:12px; color:#334155;">
                            <summary style="cursor:pointer; font-weight:700; color:#0284c7; list-style:none; display:flex; justify-content:space-between; align-items:center;">
                                <span><i class="fa-solid fa-file-contract" style="margin-right:5px;"></i>Review Relevant Rental Terms Before Confirming</span>
                                <i class="fa-solid fa-chevron-down" style="font-size:10px;"></i>
                            </summary>
                            <ul style="margin:8px 0 6px; padding-left:18px; line-height:1.55;">
                                <li><strong>Confirmation &amp; Same-Day Rules:</strong> All bookings (including same-day requests) are pending administrator review and confirmation.</li>
                                <li><strong>Rates &amp; Deposit:</strong> Your quoted rate snapshot and refundable ₱<?= number_format((float)SECURITY_DEPOSIT, 2) ?> security deposit are locked on the booking; no unauthorized automatic deductions are made.</li>
                                <li><strong>Early/Late Return &amp; Damage:</strong> Governed by the approved policies snapshotted in your Rental Contract; damage reports require documented review and do not auto-charge.</li>
                                <li><strong>Privacy:</strong> Uploaded verification documents are stored in protected server storage for authorized verification and contract fulfillment only.</li>
                            </ul>
                            <a href="<?= BASE_URL ?>terms.php<?= !empty($activeTermsBooking['version_code']) ? '?version=' . urlencode($activeTermsBooking['version_code']) : '' ?>" target="_blank" style="display:inline-flex; align-items:center; gap:5px; font-weight:700; color:#0284c7; text-decoration:underline;">
                                Read Complete 20-Section Terms &amp; Conditions (<?= e($activeTermsBooking['version_code'] ?? 'v1.0') ?>) <i class="fa-solid fa-up-right-from-square" style="font-size:10px;"></i>
                            </a>
                        </details>
                    </div>

                    <!-- Highlighted Toll Fee Confirmation Notice in Booking Form -->
                    <div id="bookingFormTollBox" style="margin:10px 0 12px; padding:10px 13px; border-radius:9px; background:<?= e($activeTollMeta['badge_bg']) ?>; border:1px solid <?= e($activeTollMeta['badge_border']) ?>; font-size:12px; line-height:1.45; color:#1e293b;">
                        <div style="font-weight:800; color:<?= e($activeTollMeta['badge_color']) ?>; margin-bottom:2px;">
                            <i class="fa-solid fa-road-barrier" style="margin-right:5px;"></i>Toll Fee Arrangement: <span id="bookingFormTollLabel"><?= e($activeTollMeta['label']) ?></span>
                        </div>
                        <div id="bookingFormTollDesc" style="color:#475569;"><?= e($activeTollMeta['description']) ?></div>
                    </div>

                    <!-- Terms agreement checkbox (records accepted version permanently on booking) -->
                    <input type="hidden" name="terms_version_id" value="<?= (int)($activeTermsBooking['id'] ?? 0) ?>">
                    <label class="req-agree-row">
                        <input type="checkbox" name="agree" value="1" required>
                        <span>I have reviewed and agree to the DriveSphere <a href="<?= BASE_URL ?>terms.php<?= !empty($activeTermsBooking['version_code']) ? '?version=' . urlencode($activeTermsBooking['version_code']) : '' ?>" target="_blank" style="color: #0284c7; font-weight: 600; text-decoration: underline;">Terms and Conditions (<?= e($activeTermsBooking['version_code'] ?? 'v1.0') ?>)</a> and Rental Requirements.</span>
                    </label>

                    <!-- Driver Full Name -->
                    <div class="req-field">
                        <div class="req-field-head">
                            <label class="req-field-label" id="driverNameLabel"><?= $selectedService === 'with_driver' ? 'Primary Passenger / Renter Full Name' : 'Driver Full Name (as on License)' ?></label>
                        </div>
                        <div class="req-input-box">
                            <i class="fa-regular fa-user"></i>
                            <input type="text" name="driver_name" required maxlength="100" value="<?= e($driverName) ?>" placeholder="Full Name">
                        </div>
                    </div>

                    <!-- Contact Mobile Phone -->
                    <div class="req-field">
                        <div class="req-field-head">
                            <label class="req-field-label">Contact Mobile Phone</label>
                        </div>
                        <div class="req-input-box">
                            <i class="fa-solid fa-phone"></i>
                            <input type="text" name="driver_phone" required maxlength="30" value="<?= e($driverPhone) ?>" placeholder="+63 917 554 9021">
                        </div>
                    </div>

                    <!-- Renter Residential Address (for Rental Contract) -->
                    <div class="req-field">
                        <div class="req-field-head">
                            <label class="req-field-label">Renter Address</label>
                            <span class="req-field-badge">For Contract</span>
                        </div>
                        <div class="req-input-box">
                            <i class="fa-solid fa-house"></i>
                            <input type="text" name="renter_address" required maxlength="255" value="<?= e($driverAddress) ?>" placeholder="House/Unit, Street, Barangay, City">
                        </div>
                    </div>

                    <!-- Philippine LTO Driver's License Number -->
                    <div class="req-field">
                        <div class="req-field-head">
                            <label class="req-field-label" id="driverLicenseLabel"><?= $selectedService === 'with_driver' ? 'Government ID / License Number (Optional for With-Driver)' : 'Philippine LTO Driver\'s License Number' ?></label>
                            <span class="req-field-badge" id="driverLicenseBadge"><?= $selectedService === 'with_driver' ? 'Optional' : 'Verified Member' ?></span>
                        </div>
                        <div class="req-input-box">
                            <i class="fa-regular fa-id-card"></i>
                            <input type="text" name="driver_license" id="driverLicenseInput" <?= $selectedService === 'with_driver' ? '' : 'required' ?> maxlength="50" value="<?= e($driverLicense) ?>" placeholder="N02-14-048291">
                        </div>
                    </div>

                    <!-- Payment Method Selection -->
                    <div class="req-field" style="margin-top: 14px;">
                        <div class="req-field-head">
                            <label class="req-field-label">Payment Method</label>
                            <span class="req-field-badge">Pay at Hub</span>
                        </div>
                        <label style="border: 1.5px solid #0284c7; border-radius: 8px; padding: 10px 12px; display: flex; align-items: center; justify-content: space-between; gap: 10px; cursor: pointer; background: #f0f9ff; font-size: 12.5px; font-weight: 700; color: #0f172a;">
                            <span style="display: inline-flex; align-items: center; gap: 8px;">
                                <input type="radio" name="payment_method" value="Cash on Pickup" checked style="accent-color:#0284c7;">
                                <i class="fa-solid fa-money-bill-wave" style="color:#16a34a"></i> Cash on Pickup
                            </span>
                            <span style="font-size: 11px; font-weight: 500; color: #475569;">Settled upon vehicle handover</span>
                        </label>
                    </div>

                    <!-- Renter Verification Gate Notice -->
                    <div id="bookingVerifBox" style="margin:14px 0 12px; padding:11px 13px; border-radius:9px; background:<?= $isInitiallyVerified ? '#ecfdf5' : '#fef2f2' ?>; border:1px solid <?= $isInitiallyVerified ? '#a7f3d0' : '#fecaca' ?>; font-size:12px; line-height:1.45; color:<?= $isInitiallyVerified ? '#166534' : '#991b1b' ?>;">
                        <div style="font-weight:800; margin-bottom:2px;" id="bookingVerifTitle">
                            <i class="fa-solid <?= $isInitiallyVerified ? 'fa-circle-check' : 'fa-id-card-clip' ?>" id="bookingVerifIcon" style="margin-right:5px;"></i>
                            <span><?= $isInitiallyVerified ? 'Renter Verification Approved' : 'Verification Required Before Booking' ?></span>
                        </div>
                        <div id="bookingVerifDesc"><?= e($activeVerif['summary_message']) ?></div>
                        <div id="bookingVerifLinkWrap" style="margin-top:7px; <?= $isInitiallyVerified ? 'display:none;' : '' ?>">
                            <a href="<?= $C ?>documents.php" style="display:inline-flex; align-items:center; gap:5px; padding:5px 10px; border-radius:6px; background:#dc2626; color:#ffffff; font-weight:700; font-size:11.5px; text-decoration:none;">
                                <i class="fa-solid fa-upload"></i> Upload / Manage Verification Documents &rarr;
                            </a>
                        </div>
                    </div>

                    <!-- Request to Book Primary CTA -->
                    <button type="submit" class="btn-merged-book" id="btnRequestReservation" <?= (!$isInitiallyAvailable || !$isInitiallyVerified) ? 'disabled' : '' ?>>
                        <i class="fa-regular fa-paper-plane"></i> Request to Book Reservation
                    </button>

                    <!-- Assurance Footer -->
                    <div class="req-res-footer">
                        <span><i class="fa-regular fa-circle-check"></i> DriveSphere Enterprise Assurance</span>
                        <span>LTFRB Registered Operator #2024-4902</span>
                    </div>
                </div>
            </form>
        </div>
    </div>
</div>

<!-- Interactive Date, Time & Live Availability Script -->
<script>
document.addEventListener('DOMContentLoaded', function() {
    const pickupInput = document.getElementById('pickupDateInput');
    const returnInput = document.getElementById('returnDateInput');
    const pickupTimeInput = document.getElementById('pickupTimeSelect');
    const returnTimeInput = document.getElementById('returnTimeSelect');
    const daysBadge = document.getElementById('daysBadge');
    const itemDays = document.getElementById('itemDays');
    const itemBaseSubtotal = document.getElementById('itemBaseSubtotal');
    const itemLateRate = document.getElementById('itemLateRate');
    const netTotalVal = document.getElementById('netTotalVal');
    const availBox = document.getElementById('availStatusBox');
    const availIcon = document.getElementById('availStatusIcon');
    const availTitle = document.getElementById('availStatusTitle');
    const availDesc = document.getElementById('availStatusDesc');
    const topAvailBadge = document.getElementById('topAvailBadge');
    const topAvailText = document.getElementById('topAvailText');
    const leftStatusPill = document.getElementById('vehicleLeftStatusPill');
    const btnSubmit = document.getElementById('btnRequestReservation');
    const locationSelect = document.getElementById('pickupLocationSelect');
    const returnLocationInput = document.getElementById('returnLocationInput');
    const travelTimeBox = document.getElementById('travelTimeEstimate');
    const vehicleId = <?= (int)$v['id'] ?>;
    const rateMatrix = <?= json_encode($rateMatrix) ?>;
    const tollByService = <?= json_encode($tollByService) ?>;
    const verifMatrix = <?= json_encode($verifMatrix) ?>;
    const vatRate = <?= (float)VAT_RATE ?>;
    let lastScheduleAvailable = <?= $isInitiallyAvailable ? 'true' : 'false' ?>;

    const headerDailyRateVal = document.getElementById('headerDailyRateVal');
    const headerRateTag = document.getElementById('headerRateTag');
    const bdDuration = document.getElementById('bdDuration');
    const bdServiceType = document.getElementById('bdServiceType');
    const bdDrivingLoc = document.getElementById('bdDrivingLoc');
    const itemBaseSub = document.getElementById('itemBaseSub');
    const itemDriverRow = document.getElementById('itemDriverRow');
    const itemDriverSub = document.getElementById('itemDriverSub');
    const itemDriverVal = document.getElementById('itemDriverVal');
    const locCardCity = document.getElementById('locCardCity');
    const locCardOut = document.getElementById('locCardOut');
    const locRadioCity = document.getElementById('locRadioCity');
    const locRadioOut = document.getElementById('locRadioOut');
    const locRateCity = document.getElementById('locRateCity');
    const locRateOut = document.getElementById('locRateOut');
    const locGrid = document.getElementById('locationOptionsGrid');
    const termsHeadTitle = document.getElementById('termsHeadTitle');
    const termsRule1 = document.getElementById('termsRule1');
    const driverNameLabel = document.getElementById('driverNameLabel');
    const driverLicenseLabel = document.getElementById('driverLicenseLabel');
    const driverLicenseBadge = document.getElementById('driverLicenseBadge');
    const driverLicenseInput = document.getElementById('driverLicenseInput');

    function fmtPeso(val) {
        return '₱' + Number(val).toLocaleString('en-US', {minimumFractionDigits: 2, maximumFractionDigits: 2});
    }
    function fmtPesoInt(val) {
        return '₱' + Number(val).toLocaleString('en-US', {minimumFractionDigits: 0, maximumFractionDigits: 0});
    }

    function getSelectedService() {
        const checked = document.querySelector('input[name="service_type"]:checked');
        return checked ? checked.value : <?= json_encode($selectedService) ?>;
    }

    function getSelectedLocation() {
        const checked = document.querySelector('input[name="driving_location"]:checked:not(:disabled)');
        return checked ? checked.value : <?= json_encode($selectedLocation) ?>;
    }

    function syncOptionCardsUI() {
        const svc = getSelectedService();
        const svcRates = rateMatrix[svc] || { city: null, out_of_town: null };
        const hasCity = svcRates.city !== null && svcRates.city > 0;
        const hasOut = svcRates.out_of_town !== null && svcRates.out_of_town > 0;

        if (locCardCity && locRadioCity) {
            locCardCity.style.display = hasCity ? 'flex' : 'none';
            locRadioCity.disabled = !hasCity;
            if (locRateCity) locRateCity.textContent = hasCity ? (fmtPesoInt(svcRates.city) + ' / day') : '';
        }
        if (locCardOut && locRadioOut) {
            locCardOut.style.display = hasOut ? 'flex' : 'none';
            locRadioOut.disabled = !hasOut;
            if (locRateOut) locRateOut.textContent = hasOut ? (fmtPesoInt(svcRates.out_of_town) + ' / day') : '';
        }
        if (locGrid) {
            const visibleCount = (hasCity ? 1 : 0) + (hasOut ? 1 : 0);
            locGrid.style.gridTemplateColumns = visibleCount > 1 ? 'repeat(2, minmax(0, 1fr))' : 'repeat(1, minmax(0, 1fr))';
        }

        // Auto-select valid driving location if current selection became unsupported
        const curLocRadio = document.querySelector('input[name="driving_location"]:checked');
        if (!curLocRadio || curLocRadio.disabled) {
            if (hasCity && locRadioCity) locRadioCity.checked = true;
            else if (hasOut && locRadioOut) locRadioOut.checked = true;
        }

        // Update active highlight on radio cards
        document.querySelectorAll('.ds-opt-card').forEach(card => {
            const inp = card.querySelector('input[type="radio"]');
            const active = inp && inp.checked && !inp.disabled;
            card.style.borderColor = active ? '#0284c7' : '#e2e8f0';
            card.style.background = active ? '#f0f9ff' : '#ffffff';
        });

        // Update terms & driver license requirements for Self-Drive vs With Driver
        const isWithDriver = (svc === 'with_driver');
        if (termsHeadTitle) termsHeadTitle.textContent = isWithDriver ? 'DriveSphere With-Driver Service Terms:' : 'DriveSphere Self-Drive Operating Terms:';
        if (termsRule1) termsRule1.textContent = isWithDriver
            ? '1. A professional DriveSphere chauffeur is assigned for your booking. Primary passenger must present a valid government-issued ID at pickup.'
            : '1. Primary driver must be at least 21 years of age with a valid government LTO driver\'s license (non-professional or professional).';
        if (driverNameLabel) driverNameLabel.textContent = isWithDriver ? 'Primary Passenger / Renter Full Name' : 'Driver Full Name (as on License)';
        if (driverLicenseLabel) driverLicenseLabel.textContent = isWithDriver ? 'Government ID / License Number (Optional for With-Driver)' : 'Philippine LTO Driver\'s License Number';
        if (driverLicenseBadge) driverLicenseBadge.textContent = isWithDriver ? 'Optional' : 'Verified Member';
        if (driverLicenseInput) driverLicenseInput.required = !isWithDriver;

        // Update Toll Fee Responsibility display across Vehicle Details, Price Breakdown, and Booking Form
        const tMeta = tollByService[svc] || tollByService.self_drive;
        if (tMeta) {
            const vdBox = document.getElementById('vehicleDetailsTollBox');
            const vdTitle = document.getElementById('vehDetailTollTitle');
            const vdDesc = document.getElementById('vehDetailTollDesc');
            if (vdBox) { vdBox.style.background = tMeta.badge_bg; vdBox.style.borderColor = tMeta.badge_border; }
            if (vdTitle) vdTitle.textContent = tMeta.label;
            if (vdDesc) vdDesc.textContent = tMeta.description;

            const itDesc = document.getElementById('itemTollDesc');
            const itVal = document.getElementById('itemTollVal');
            if (itDesc) itDesc.textContent = tMeta.description;
            if (itVal) { itVal.textContent = tMeta.breakdown_val; itVal.style.color = tMeta.badge_color; }

            const bfBox = document.getElementById('bookingFormTollBox');
            const bfLbl = document.getElementById('bookingFormTollLabel');
            const bfDesc = document.getElementById('bookingFormTollDesc');
            const trToll = document.getElementById('termsRuleToll');
            if (bfBox) { bfBox.style.background = tMeta.badge_bg; bfBox.style.borderColor = tMeta.badge_border; }
            if (bfLbl) bfLbl.textContent = tMeta.label;
            if (bfDesc) bfDesc.textContent = tMeta.description;
            if (trToll) trToll.innerHTML = '3. <strong>Toll Fee Responsibility:</strong> ' + tMeta.contract_clause;
        }

        // Update Renter Verification status box for current (service, location)
        const curLocForVerif = getSelectedLocation();
        const curVerif = verifMatrix[svc + '|' + curLocForVerif] || { eligible: false, summary_message: 'Verification required before booking.' };
        const vBox = document.getElementById('bookingVerifBox');
        const vTitle = document.getElementById('bookingVerifTitle');
        const vDesc = document.getElementById('bookingVerifDesc');
        const vLinkWrap = document.getElementById('bookingVerifLinkWrap');
        if (vBox) {
            vBox.style.background = curVerif.eligible ? '#ecfdf5' : '#fef2f2';
            vBox.style.borderColor = curVerif.eligible ? '#a7f3d0' : '#fecaca';
            vBox.style.color = curVerif.eligible ? '#166534' : '#991b1b';
        }
        if (vTitle) {
            vTitle.innerHTML = '<i class="fa-solid ' + (curVerif.eligible ? 'fa-circle-check' : 'fa-id-card-clip') + '" style="margin-right:5px;"></i><span>' + (curVerif.eligible ? 'Renter Verification Approved' : 'Verification Required Before Booking') + '</span>';
        }
        if (vDesc) vDesc.textContent = curVerif.summary_message;
        if (vLinkWrap) vLinkWrap.style.display = curVerif.eligible ? 'none' : '';
        if (btnSubmit) btnSubmit.disabled = !(lastScheduleAvailable && curVerif.eligible);
    }

    function recalculateAndCheck() {
        syncOptionCardsUI();
        if (!pickupInput || !returnInput) return;
        const pVal = pickupInput.value;
        const rVal = returnInput.value;
        const pTime = pickupTimeInput ? pickupTimeInput.value : '09:00';
        const rTime = returnTimeInput ? returnTimeInput.value : '18:00';
        const loc = locationSelect ? locationSelect.value : '';
        const svc = getSelectedService();
        const drvLoc = getSelectedLocation();

        if (!pVal || !rVal) return;

        // Show explicit Same-Day Pending Confirmation notice whenever pickup date is today
        const sdNoticeEl = document.getElementById('sameDayPendingNotice');
        if (sdNoticeEl) {
            sdNoticeEl.style.display = (pVal === <?= json_encode(date('Y-m-d')) ?>) ? '' : 'none';
        }

        const pFull = pVal + 'T' + pTime;
        const rFull = rVal + 'T' + rTime;
        const pDate = new Date(pFull);
        const rDate = new Date(rFull);

        let diffSecs = (rDate - pDate) / 1000;
        let diffDays = Math.max(1, Math.ceil(diffSecs / 86400));

        const activeRate = (rateMatrix[svc] && rateMatrix[svc][drvLoc]) ? Number(rateMatrix[svc][drvLoc]) : null;
        const svcLabel = svc === 'with_driver' ? 'With Driver' : 'Self-Drive (Without Driver)';
        const svcShort = svc === 'with_driver' ? 'WITH DRIVER' : 'SELF-DRIVE';
        const locLabel = drvLoc === 'out_of_town' ? 'Out-of-Town Driving' : 'Within City / City Driving';
        const locShort = drvLoc === 'out_of_town' ? 'OUT-OF-TOWN' : 'WITHIN CITY';

        if (daysBadge) daysBadge.textContent = diffDays + ' Day' + (diffDays > 1 ? 's' : '') + ' Rental';
        if (bdDuration) bdDuration.textContent = diffDays + ' Day' + (diffDays > 1 ? 's' : '');
        if (bdServiceType) bdServiceType.textContent = svcLabel;
        if (bdDrivingLoc) bdDrivingLoc.textContent = locLabel;
        if (headerRateTag) headerRateTag.textContent = svcShort + ' · ' + locShort;

        if (activeRate !== null && activeRate > 0) {
            const total = Math.round(diffDays * activeRate * 100) / 100;
            const matchingSelf = (rateMatrix.self_drive && rateMatrix.self_drive[drvLoc]) ? Number(rateMatrix.self_drive[drvLoc]) : null;

            let vehicleRate = activeRate;
            let driverFeePerDay = 0;
            let baseAmt = 0;
            let driverFeeAmt = 0;
            let vatAmt = 0;

            if (svc === 'with_driver' && matchingSelf !== null && activeRate > matchingSelf) {
                vehicleRate = matchingSelf;
                driverFeePerDay = Math.round((activeRate - matchingSelf) * 100) / 100;
                const vehicleGross = Math.round(vehicleRate * diffDays * 100) / 100;
                const driverGross = Math.round(driverFeePerDay * diffDays * 100) / 100;
                baseAmt = Math.round((vehicleGross / (1 + vatRate)) * 100) / 100;
                driverFeeAmt = Math.round((driverGross / (1 + vatRate)) * 100) / 100;
                vatAmt = Math.round((total - baseAmt - driverFeeAmt) * 100) / 100;
            } else {
                baseAmt = Math.round((total / (1 + vatRate)) * 100) / 100;
                driverFeeAmt = 0;
                vatAmt = Math.round((total - baseAmt) * 100) / 100;
            }

            const lateRate = Math.round(activeRate * 0.10 * 100) / 100;

            if (headerDailyRateVal) headerDailyRateVal.textContent = fmtPesoInt(activeRate);
            if (itemBaseSub) itemBaseSub.textContent = diffDays + ' Day' + (diffDays > 1 ? 's' : '') + ' × ' + fmtPeso(vehicleRate) + ' / day (excl. 12% VAT)';
            if (itemBaseSubtotal) itemBaseSubtotal.textContent = fmtPeso(baseAmt);

            if (itemDriverRow) {
                if (svc === 'with_driver') {
                    itemDriverRow.style.display = '';
                    if (driverFeeAmt > 0) {
                        if (itemDriverSub) itemDriverSub.textContent = diffDays + ' Day' + (diffDays > 1 ? 's' : '') + ' × ' + fmtPeso(driverFeePerDay) + ' / day chauffeur fee (excl. 12% VAT)';
                        if (itemDriverVal) itemDriverVal.textContent = fmtPeso(driverFeeAmt);
                    } else {
                        if (itemDriverSub) itemDriverSub.textContent = 'Professional chauffeur included in With-Driver daily rate';
                        if (itemDriverVal) itemDriverVal.textContent = 'Included';
                    }
                } else {
                    itemDriverRow.style.display = 'none';
                }
            }

            const itemVatEl = document.getElementById('itemVatAmount');
            if (itemVatEl) itemVatEl.textContent = fmtPeso(vatAmt);
            if (itemLateRate) itemLateRate.textContent = '+' + fmtPeso(lateRate) + ' / day';
            if (netTotalVal) netTotalVal.textContent = fmtPeso(total);
        }

        // Set status box into querying mode
        if (availBox) {
            availBox.className = 'avail-status-box';
            if (availIcon) availIcon.className = 'fa-solid fa-circle-notch fa-spin';
            if (availTitle) availTitle.textContent = 'Verifying operating hours & availability...';
            if (availDesc) availDesc.textContent = <?= json_encode('Validating ' . $branchOpHours . ' office hours and ' . $advCfg['min'] . '–' . $advCfg['max'] . 'h advance policy...') ?>;
        }

        const url = '<?= BASE_URL ?>actions/check_availability.php?vehicle_id=' + vehicleId +
            '&pickup_date=' + encodeURIComponent(pVal) +
            '&pickup_time=' + encodeURIComponent(pTime) +
            '&return_date=' + encodeURIComponent(rVal) +
            '&return_time=' + encodeURIComponent(rTime) +
            '&pickup_location=' + encodeURIComponent(loc) +
            '&service_type=' + encodeURIComponent(svc) +
            '&driving_location=' + encodeURIComponent(drvLoc);

        fetch(url)
            .then(res => res.json())
            .then(data => {
                const curVerifNow = verifMatrix[svc + '|' + drvLoc] || { eligible: false };
                if (data.available) {
                    lastScheduleAvailable = true;
                    if (availBox) {
                        availBox.className = 'avail-status-box available';
                        if (availIcon) availIcon.className = 'fa-solid fa-circle-check';
                        if (availTitle) availTitle.textContent = 'Available for Selected Schedule';
                        if (availDesc) availDesc.textContent = data.message;
                    }
                    if (topAvailBadge) {
                        topAvailBadge.className = 'merged-avail-badge available';
                        if (topAvailText) topAvailText.textContent = 'Available';
                    }
                    if (leftStatusPill) {
                        leftStatusPill.className = 'v-status-pill';
                        leftStatusPill.innerHTML = '<span class="dot"></span> Available';
                    }
                    if (btnSubmit) {
                        btnSubmit.disabled = !curVerifNow.eligible;
                    }
                } else {
                    lastScheduleAvailable = false;
                    if (availBox) {
                        availBox.className = 'avail-status-box unavailable';
                        if (availIcon) availIcon.className = 'fa-solid fa-circle-xmark';
                        if (availTitle) availTitle.textContent = data.policy_error ? 'Booking Policy Restriction' : 'Unavailable for Selected Dates';
                        if (availDesc) availDesc.textContent = data.message;
                    }
                    if (topAvailBadge) {
                        topAvailBadge.className = 'merged-avail-badge unavailable';
                        if (topAvailText) topAvailText.textContent = data.policy_error ? 'Policy Restriction' : 'Reserved';
                    }
                    if (leftStatusPill) {
                        leftStatusPill.className = 'v-status-pill reserved';
                        leftStatusPill.innerHTML = '<span class="dot"></span> ' + (data.policy_error ? 'Policy Notice' : 'Reserved');
                    }
                    if (btnSubmit) {
                        btnSubmit.disabled = true;
                    }
                }
            })
            .catch(err => {
                console.error('Availability check error:', err);
                if (availBox) {
                    availBox.className = 'avail-status-box unavailable';
                    if (availIcon) availIcon.className = 'fa-solid fa-triangle-exclamation';
                    if (availTitle) availTitle.textContent = 'Check Failed';
                    if (availDesc) availDesc.textContent = 'Unable to verify dates right now. Please try again.';
                }
            });
    }

    if (locationSelect && returnLocationInput) {
        locationSelect.addEventListener('change', function() {
            returnLocationInput.value = this.value;
            // Update travel estimate based on city
            const opt = this.options[this.selectedIndex];
            const city = opt ? opt.getAttribute('data-city') : '';
            if (travelTimeBox) {
                if (city.includes('Manila') || city.includes('Taguig') || city.includes('Pasay') || city.includes('Makati')) {
                    travelTimeBox.textContent = '~20–35 mins via C-5 / EDSA / Skyway';
                } else if (city.includes('Pampanga') || city.includes('Angeles')) {
                    travelTimeBox.textContent = '~1h 15m via NLEX / SCTEX';
                } else if (city.includes('Cebu') || city.includes('Lapu')) {
                    travelTimeBox.textContent = '~25–40 mins via CCLEX / Mactan Causeway';
                } else {
                    travelTimeBox.textContent = '~30–45 mins via City Arterial Route';
                }
            }
            recalculateAndCheck();
        });
    }

    if (pickupInput && returnInput) {
        pickupInput.addEventListener('change', function() {
            if (new Date(returnInput.value) < new Date(pickupInput.value)) {
                returnInput.value = pickupInput.value;
            }
            recalculateAndCheck();
        });
        returnInput.addEventListener('change', recalculateAndCheck);
    }
    if (pickupTimeInput) pickupTimeInput.addEventListener('change', recalculateAndCheck);
    if (returnTimeInput) returnTimeInput.addEventListener('change', recalculateAndCheck);

    document.querySelectorAll('input[name="service_type"], input[name="driving_location"]').forEach(inp => {
        inp.addEventListener('change', recalculateAndCheck);
    });
    const btnSameDay = document.getElementById('btnPickSameDay');
    if (btnSameDay && pickupInput && returnInput) {
        btnSameDay.addEventListener('click', function() {
            const todayStr = this.getAttribute('data-today');
            const slotStr = this.getAttribute('data-slot');
            const retSlotStr = this.getAttribute('data-ret-slot');
            pickupInput.value = todayStr;
            if (pickupTimeInput && slotStr) pickupTimeInput.value = slotStr;
            if (returnInput.value < todayStr) returnInput.value = todayStr;
            if (returnInput.value === todayStr && returnTimeInput && retSlotStr) {
                returnTimeInput.value = retSlotStr;
            }
            recalculateAndCheck();
        });
    }
    syncOptionCardsUI();
});
</script>

<?php if ($showReservedReturnPopup): ?>
<!-- Auto-Popup: Approved Reservation Expected Return Date Notice for Other Customers -->
<div id="reservedReturnPopup" role="dialog" aria-modal="true" aria-labelledby="resRetPopupTitle" style="position:fixed; inset:0; background:rgba(15,23,42,0.58); z-index:9999; display:flex; align-items:center; justify-content:center; padding:16px; backdrop-filter:blur(3px);">
    <div style="background:#ffffff; width:100%; max-width:440px; border-radius:16px; box-shadow:0 24px 48px rgba(15,23,42,0.28); overflow:hidden; animation:fadeInUp 0.2s ease;">
        <div style="background:linear-gradient(135deg,#991b1b,#dc2626); color:#ffffff; padding:18px 20px; display:flex; align-items:center; justify-content:space-between; gap:12px;">
            <div style="display:flex; align-items:center; gap:10px;">
                <span style="width:36px; height:36px; border-radius:10px; background:rgba(255,255,255,0.18); display:inline-flex; align-items:center; justify-content:center; font-size:17px;">
                    <i class="fa-regular fa-calendar-xmark"></i>
                </span>
                <div>
                    <div style="font-size:10.5px; font-weight:700; letter-spacing:0.06em; text-transform:uppercase; opacity:0.9;">Approved Reservation Notice</div>
                    <h3 id="resRetPopupTitle" style="margin:2px 0 0; font-size:16px; font-weight:800; color:#ffffff;">
                        <?= $activeApprovedRes['status'] === 'en_route' ? 'Vehicle Currently En Route' : 'Vehicle Currently Reserved' ?>
                    </h3>
                </div>
            </div>
            <button type="button" onclick="document.getElementById('reservedReturnPopup').style.display='none';" aria-label="Close" style="background:rgba(255,255,255,0.18); border:none; color:#ffffff; width:30px; height:30px; border-radius:8px; cursor:pointer; font-size:16px; display:inline-flex; align-items:center; justify-content:center;">&times;</button>
        </div>
        <div style="padding:20px;">
            <p style="margin:0 0 14px; font-size:13.5px; color:#334155; line-height:1.55;">
                <strong><?= e($vehicleFullName) ?></strong> is currently booked under an Admin-approved reservation from <strong><?= e($approvedPickupLabel) ?></strong>.
            </p>
            <div style="background:#fef2f2; border:1.5px solid #fecaca; border-radius:12px; padding:14px 16px; text-align:center; margin-bottom:16px;">
                <div style="font-size:11px; font-weight:700; color:#b91c1c; text-transform:uppercase; letter-spacing:0.06em; margin-bottom:4px;">Scheduled Return Date</div>
                <div style="font-size:18px; font-weight:800; color:#7f1d1d;">
                    <i class="fa-regular fa-calendar-check" style="margin-right:6px; color:#dc2626;"></i><?= e($approvedReturnLabel) ?>
                </div>
                <div style="font-size:11.5px; color:#991b1b; margin-top:4px;">Available for new reservations once returned and checked in.</div>
            </div>
            <div style="display:flex; gap:10px; flex-wrap:wrap;">
                <a href="<?= $C ?>dashboard.php" style="flex:1; text-align:center; padding:10px 14px; border-radius:9px; background:#0284c7; color:#ffffff; text-decoration:none; font-size:13px; font-weight:700;">Browse Other Cars</a>
                <button type="button" onclick="document.getElementById('reservedReturnPopup').style.display='none';" style="flex:1; padding:10px 14px; border-radius:9px; background:#f1f5f9; color:#0f172a; border:1px solid #cbd5e1; font-size:13px; font-weight:700; cursor:pointer;">Close</button>
            </div>
        </div>
    </div>
</div>
<script>
document.addEventListener('click', function(e) {
    var pop = document.getElementById('reservedReturnPopup');
    if (pop && e.target === pop) pop.style.display = 'none';
});
document.addEventListener('keydown', function(e) {
    var pop = document.getElementById('reservedReturnPopup');
    if (e.key === 'Escape' && pop) pop.style.display = 'none';
});
</script>
<?php endif; ?>

<?php require __DIR__ . '/../includes/customer_footer.php'; ?>
