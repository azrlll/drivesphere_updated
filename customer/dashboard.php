<?php
$pageTitle = 'Customer Dashboard';
$nav = 'dashboard';
require_once __DIR__ . '/../includes/customer_header.php';

$q = trim($_GET['q'] ?? '');

// Vehicle catalog loaded directly from MySQL Database
$categoryMeta = [
    'sedan' => [
        'id' => 2,
        'name' => 'Sedan & Compact',
        'subtitle' => 'Agile, fuel-efficient daily city commuters and luxury executive sedans',
        'icon' => 'fa-solid fa-car-side',
        'page' => '1 / 2'
    ],
    'hatchback' => [
        'id' => 4,
        'name' => 'Hatchbacks & City Cars',
        'subtitle' => 'Compact 5-door urban runabouts with exceptional fuel mileage and tight parking ease',
        'icon' => 'fa-solid fa-car',
        'page' => '1 / 2'
    ],
    'suv' => [
        'id' => 1,
        'name' => 'SUVs & Crossovers',
        'subtitle' => 'Robust 7-seater family explorers with 4x4 off-road and provincial versatility',
        'icon' => 'fa-solid fa-truck-monster',
        'page' => '1 / 3'
    ],
    'mpv' => [
        'id' => 5,
        'name' => 'MPVs & Family Shuttles',
        'subtitle' => 'Versatile 7-seater family carriers featuring flexible folding seats and plush riding comfort',
        'icon' => 'fa-solid fa-people-roof',
        'page' => '1 / 2'
    ],
    'van' => [
        'id' => 3,
        'name' => 'Vans & Group Shuttles',
        'subtitle' => 'High-capacity 12 to 15-passenger group travel, corporate shuttles, and airport transfers',
        'icon' => 'fa-solid fa-van-shuttle',
        'page' => '1 / 1'
    ],
    'pickup' => [
        'id' => 6,
        'name' => 'Pickups & Utility 4x4',
        'subtitle' => 'Heavy-duty double-cab 4x4 utility pickups built for provincial cargo and rugged terrain',
        'icon' => 'fa-solid fa-truck-pickup',
        'page' => '1 / 1'
    ]
];

// Query all posted vehicles from MySQL with branch & review stats
$dbVehicles = $pdo->query("SELECT v.*, c.slug AS category_slug, c.name AS category_name, b.code AS branch_code, b.city AS branch_city, b.name AS branch_name
                        FROM vehicles v 
                        JOIN categories c ON v.category_id = c.id 
                        LEFT JOIN branches b ON v.branch_id = b.id
                        WHERE v.is_posted = 1
                        ORDER BY v.daily_rate ASC")->fetchAll(PDO::FETCH_ASSOC);

$revStatsDash = get_vehicle_review_stats($pdo);
$bookedVehicleIds = get_currently_booked_vehicle_ids($pdo);
$approvedReturnMap = get_approved_return_dates_map($pdo);

$categories = [];
foreach ($categoryMeta as $slug => $meta) {
    $categories[$slug] = $meta;
    $categories[$slug]['vehicles'] = [];
}

foreach ($dbVehicles as $v) {
    $slug = $v['category_slug'];
    if (!isset($categories[$slug])) {
        $slug = strtolower($v['category']);
    }
    if (!isset($categories[$slug])) {
        $slug = 'sedan';
    }

    $fullName = ($v['brand'] ?: $v['make']) . ' ' . $v['model'];
    $image = vehicle_image_url($v['image_path'] ?: $v['image_url'], $fullName);
    $rInfo = find_vehicle_review_stat($revStatsDash, (int)$v['id'], $fullName, $v['model']);
    $effectiveStatus = $v['status'];
    if ($effectiveStatus !== 'maintenance' && ($effectiveStatus === 'rented' || isset($bookedVehicleIds[(int)$v['id']]))) {
        $effectiveStatus = 'reserved';
    }
    $categories[$slug]['vehicles'][] = [
        'id' => (int)$v['id'],
        'branch_id' => (int)($v['branch_id'] ?? 0),
        'branch_code' => $v['branch_code'] ?? '',
        'branch_city' => $v['branch_city'] ?: 'Metro Manila',
        'name' => $fullName,
        'class' => 'Class: ' . $v['category'] . ' â€¢ ' . $v['year'],
        'image' => $image,
        'status' => $effectiveStatus,
        'approved_return' => $approvedReturnMap[(int)$v['id']] ?? null,
        'badge' => $v['tag_label'] ?: $v['category'],
        'rating' => $rInfo ? $rInfo['avg_r'] : null,
        'review_count' => $rInfo ? (int)$rInfo['cnt'] : 0,
        'latest_review_text' => $rInfo ? ($rInfo['latest_text'] ?? '') : '',
        'latest_reviewer' => $rInfo ? ($rInfo['latest_reviewer'] ?? '') : '',
        'specs' => [
            ['icon' => 'fa-solid fa-dharmachakra', 'title' => $v['transmission'], 'sub' => 'Transmission'],
            ['icon' => 'fa-solid fa-user-group', 'title' => $v['seating_capacity'] . ' Seats', 'sub' => 'Capacity'],
            ['icon' => 'fa-solid fa-gas-pump', 'title' => $v['fuel_type'], 'sub' => 'Engine / Fuel']
        ],
        'rate' => number_format(get_vehicle_starting_rate($v), 0),
        'multi_rate' => get_vehicle_configured_rate_count($v) > 1
    ];
};

// Filter modal parameters
$filterType = $_GET['type'] ?? 'all';
$filterTrans = $_GET['transmission'] ?? 'all';
$filterMinPrice = (int)($_GET['min_price'] ?? 0);
$filterMaxPrice = (int)($_GET['max_price'] ?? 0);
$filterBrand = $_GET['brand'] ?? 'all';
$filterBranch = isset($_GET['branch']) && $_GET['branch'] !== 'all' && $_GET['branch'] !== '' ? (int)$_GET['branch'] : 0;
$filterHub = trim($_GET['hub'] ?? $_GET['location'] ?? '');

$activeFilters = 0;
if ($filterType !== 'all') $activeFilters++;
if ($filterTrans !== 'all') $activeFilters++;
if ($filterBrand !== 'all') $activeFilters++;
if ($filterBranch > 0 || ($filterHub !== '' && $filterHub !== 'all')) $activeFilters++;
if (($filterMinPrice > 1000) || ($filterMaxPrice > 0 && $filterMaxPrice < 10000)) $activeFilters++;

// If search query or filters are active, filter vehicles across categories
$totalFilteredVehicles = 0;
foreach ($categories as $catKey => &$catData) {
    if ($filterType !== 'all' && $filterType !== $catKey) {
        $catData['vehicles'] = [];
        continue;
    }

    $catData['vehicles'] = array_values(array_filter($catData['vehicles'], function($v) use ($q, $filterTrans, $filterBrand, $filterBranch, $filterHub, $filterMinPrice, $filterMaxPrice) {
        if ($q !== '') {
            $qLower = strtolower($q);
            $matchesQ = strpos(strtolower($v['name']), $qLower) !== false 
                || strpos(strtolower($v['class']), $qLower) !== false
                || strpos(strtolower($v['badge']), $qLower) !== false
                || strpos(strtolower($v['branch_city']), $qLower) !== false;
            if (!$matchesQ) return false;
        }

        if ($filterBranch > 0 && $v['branch_id'] !== $filterBranch) {
            return false;
        } elseif ($filterHub !== '' && $filterHub !== 'all' && strcasecmp($v['branch_code'], $filterHub) !== 0) {
            return false;
        }

        if ($filterBrand !== 'all') {
            if (!str_starts_with(strtolower($v['name']), strtolower($filterBrand))) return false;
        }

        if ($filterTrans !== 'all') {
            $transMatch = false;
            foreach ($v['specs'] as $s) {
                if (stripos($s['title'], $filterTrans) !== false || stripos($s['sub'], $filterTrans) !== false) {
                    $transMatch = true;
                    break;
                }
            }
            if (!$transMatch) return false;
        }

        $numericRate = (float)str_replace(',', '', $v['rate']);
        if ($filterMinPrice > 0 && $numericRate < $filterMinPrice) return false;
        if ($filterMaxPrice > 0 && $filterMaxPrice < 10000 && $numericRate > $filterMaxPrice) return false;

        return true;
    }));
    $totalFilteredVehicles += count($catData['vehicles']);
}
unset($catData);

// Real Customer Account Overview Data (Bookings, Pending, Verification, Recent Notifications)
$stMyTrips = $pdo->prepare("
    SELECT r.*, v.brand, v.make, v.model, v.plate_number, v.image_path, v.image_url
    FROM reservations r
    JOIN vehicles v ON r.vehicle_id = v.id
    WHERE r.user_id = ?
    ORDER BY FIELD(r.status, 'en_route', 'reserved', 'pending', 'returned', 'completed', 'rejected', 'cancelled'), r.pickup_date ASC, r.id DESC
");
$stMyTrips->execute([$me['id']]);
$myAllTrips = $stMyTrips->fetchAll(PDO::FETCH_ASSOC);

$myActiveTrips = [];
$myPendingCount = 0;
$myConfirmedCount = 0;
$myCompletedCount = 0;
foreach ($myAllTrips as $tr) {
    if ($tr['status'] === 'pending') $myPendingCount++;
    if (in_array($tr['status'], ['reserved', 'en_route'], true)) $myConfirmedCount++;
    if ($tr['status'] === 'completed') $myCompletedCount++;
    if (in_array($tr['status'], ['en_route', 'reserved', 'pending', 'returned'], true) && count($myActiveTrips) < 3) {
        $myActiveTrips[] = $tr;
    }
}

$myVerifSelf = evaluate_customer_verification($pdo, (int)$me['id'], 'self_drive', 'city');
$myVerifDrv  = evaluate_customer_verification($pdo, (int)$me['id'], 'with_driver', 'city');

$stMyNotifs = $pdo->prepare("
    SELECT id, title, message, link, is_read, created_at
    FROM notifications
    WHERE audience = 'customer' AND user_id = ?
    ORDER BY created_at DESC, id DESC
    LIMIT 4
");
$stMyNotifs->execute([$me['id']]);
$myRecentNotifs = $stMyNotifs->fetchAll(PDO::FETCH_ASSOC);
$firstNameDash = trim((string)($me['first_name'] ?? 'Customer'));
?>

<!-- ==========================================================================
    1. CUSTOMER OVERVIEW HEADER & QUICK ACTIONS
    ========================================================================== -->
<section class="ds-dash-header">
    <div>
        <h1>Welcome back, <?= e($firstNameDash) ?></h1>
        <p>Track your active bookings, check verification status, or browse available vehicles ready for Self-Drive and With-Driver rental.</p>
    </div>
    <div class="ds-dash-actions">
        <a href="<?= $C ?>browse.php" class="ds-dash-cta-primary">
            <i class="fa-solid fa-car-side"></i> Browse Vehicles
        </a>
        <a href="<?= $C ?>documents.php" class="ds-dash-cta-secondary">
            <i class="fa-solid fa-id-card-clip"></i> <?= !empty($myVerifSelf['eligible']) ? 'Verified Documents' : 'Upload Documents' ?>
        </a>
    </div>
</section>

<!-- 2. AT-A-GLANCE STATUS CARDS (100% Real DB Data) -->
<section class="ds-overview-grid">
    <a href="<?= $C ?>history.php" class="ds-ov-card">
        <div class="ds-ov-top">
            <span class="ds-ov-label">Upcoming / Active</span>
            <span class="ds-ov-icon"><i class="fa-solid fa-calendar-check"></i></span>
        </div>
        <div class="ds-ov-val"><?= $myConfirmedCount ?></div>
        <div class="ds-ov-sub"><?= $myConfirmedCount > 0 ? 'Confirmed or currently on the road' : 'No active upcoming rental yet' ?></div>
    </a>

    <a href="<?= $C ?>history.php" class="ds-ov-card">
        <div class="ds-ov-top">
            <span class="ds-ov-label">Pending Requests</span>
            <span class="ds-ov-icon" style="background:#fffbeb; color:#b45309;"><i class="fa-regular fa-clock"></i></span>
        </div>
        <div class="ds-ov-val"><?= $myPendingCount ?></div>
        <div class="ds-ov-sub"><?= $myPendingCount > 0 ? 'Awaiting administrator confirmation' : 'No pending booking requests' ?></div>
    </a>

    <a href="<?= $C ?>documents.php" class="ds-ov-card">
        <div class="ds-ov-top">
            <span class="ds-ov-label">Verification Status</span>
            <span class="ds-ov-icon" style="background:<?= !empty($myVerifSelf['eligible']) ? '#ecfdf3; color:#067647;' : '#fff7ed; color:#c2410c;' ?>">
                <i class="fa-solid <?= !empty($myVerifSelf['eligible']) ? 'fa-circle-check' : 'fa-id-card' ?>"></i>
            </span>
        </div>
        <div class="ds-ov-val" style="font-size:17px; padding-top:3px; color:<?= !empty($myVerifSelf['eligible']) ? '#067647' : '#b45309' ?>;">
            <?= !empty($myVerifSelf['eligible']) ? 'Verified (All Modes)' : (!empty($myVerifDrv['eligible']) ? 'With-Driver Ready' : 'Action Needed') ?>
        </div>
        <div class="ds-ov-sub"><?= !empty($myVerifSelf['eligible']) ? 'Approved for Self-Drive & With-Driver' : 'Submit required ID/license before booking' ?></div>
    </a>

    <a href="<?= $C ?>notifications.php" class="ds-ov-card">
        <div class="ds-ov-top">
            <span class="ds-ov-label">Notifications</span>
            <span class="ds-ov-icon" style="background:<?= $unread > 0 ? '#fef2f2; color:#dc2626;' : '#f1f5f9; color:#475569;' ?>">
                <i class="fa-regular fa-bell"></i>
            </span>
        </div>
        <div class="ds-ov-val"><?= $unread ?></div>
        <div class="ds-ov-sub"><?= $unread > 0 ? 'Unread booking or account alerts' : 'You are all caught up' ?></div>
    </a>
</section>

<!-- 3. CURRENT BOOKINGS + RECENT NOTIFICATIONS SPLIT -->
<section class="ds-dash-main-split">
    <!-- Left: Active, Upcoming & Pending Bookings -->
    <div class="ds-panel">
        <div class="ds-panel-head">
            <h2><i class="fa-solid fa-car-on" style="color:#0369a1;"></i> Your Current &amp; Upcoming Bookings</h2>
            <a href="<?= $C ?>history.php" class="ds-link-sm">View All History &rarr;</a>
        </div>

        <?php if (!empty($myActiveTrips)): ?>
            <?php foreach ($myActiveTrips as $trip): ?>
                <?php
                    $tVehName = trim(($trip['brand'] ?: $trip['make']) . ' ' . $trip['model']);
                    $tImg = vehicle_image_url($trip['image_path'] ?: $trip['image_url'], $tVehName);
                    $tRefEnc = urlencode($trip['reference_code']);
                ?>
                <div class="ds-active-trip-row">
                    <div class="ds-active-trip-img">
                        <img src="<?= e($tImg) ?>" alt="<?= e($tVehName) ?>">
                    </div>
                    <div class="ds-active-trip-info">
                        <div style="display:flex; align-items:center; gap:8px; flex-wrap:wrap; margin-bottom:3px;">
                            <span class="ds-active-trip-title"><?= e($tVehName) ?></span>
                            <?= status_badge($trip['status']) ?>
                            <?php if (!empty($trip['is_same_day'])): ?>
                                <span class="badge b-amber" style="font-size:10px;">Same-Day</span>
                            <?php endif; ?>
                        </div>
                        <div class="ds-active-trip-meta">
                            <strong>Ref #<?= e($trip['reference_code']) ?></strong> &middot;
                            <?= date('M j, g:i A', strtotime($trip['pickup_date'])) ?> &ndash; <?= date('M j, g:i A', strtotime($trip['return_date'])) ?> PHT<br>
                            <?= e($trip['pickup_location']) ?> &middot; <?= e(service_type_short_label($trip['service_type'] ?? 'self_drive')) ?> &middot; <?= money($trip['total_price']) ?>
                        </div>
                        <div style="display:flex; gap:6px; flex-wrap:wrap; margin-top:8px;">
                            <a href="<?= $C ?>receipt.php?ref=<?= $tRefEnc ?>" class="btn-o btn-sm">View Details</a>
                            <?php if (is_confirmed_booking_status($trip['status'])): ?>
                                <a href="<?= $C ?>contract.php?ref=<?= $tRefEnc ?>" class="btn-b btn-sm"><i class="fa-solid fa-file-contract"></i> Contract</a>
                                <a href="<?= $C ?>inspection.php?ref=<?= $tRefEnc ?>" class="btn-o btn-sm"><i class="fa-solid fa-clipboard-check"></i> Inspection</a>
                            <?php endif; ?>
                        </div>
                    </div>
                </div>
            <?php endforeach; ?>
        <?php else: ?>
            <div style="text-align:center; padding:26px 14px; background:#f8fafc; border:1px dashed #cbd5e1; border-radius:12px;">
                <i class="fa-solid fa-car-side" style="font-size:26px; color:#94a3b8; margin-bottom:8px;"></i>
                <div style="font-size:14.5px; font-weight:700; color:#0f172a; margin-bottom:4px;">No Active or Pending Bookings</div>
                <p style="font-size:12.5px; color:#64748b; margin:0 0 14px;">Ready to plan your next trip? Browse available vehicles and view full rates upfront.</p>
                <a href="<?= $C ?>browse.php" class="btn-b btn-sm"><i class="fa-solid fa-magnifying-glass"></i> Browse Available Vehicles</a>
            </div>
        <?php endif; ?>
    </div>

    <!-- Right: Recent Notifications -->
    <div class="ds-panel">
        <div class="ds-panel-head">
            <h2><i class="fa-regular fa-bell" style="color:#0369a1;"></i> Recent Notifications</h2>
            <a href="<?= $C ?>notifications.php" class="ds-link-sm">See All &rarr;</a>
        </div>

        <?php if (!empty($myRecentNotifs)): ?>
            <?php foreach ($myRecentNotifs as $nf): ?>
                <?php
                    $nfHref = !empty($nf['link']) ? (BASE_URL . ltrim($nf['link'], '/')) : ($C . 'notifications.php');
                ?>
                <a href="<?= e($nfHref) ?>" class="ds-notif-item-mini <?= empty($nf['is_read']) ? 'is-unread' : '' ?>">
                    <div style="flex:1; min-width:0;">
                        <div style="font-size:12.5px; font-weight:700; color:#0f172a; margin-bottom:2px;"><?= e($nf['title']) ?></div>
                        <div style="font-size:11.5px; color:#475569; line-height:1.4; display:-webkit-box; -webkit-line-clamp:2; -webkit-box-orient:vertical; overflow:hidden;"><?= e($nf['message']) ?></div>
                        <div style="font-size:10.5px; color:#94a3b8; margin-top:4px;"><?= date('M j, Y Â· g:i A', strtotime($nf['created_at'])) ?> PHT</div>
                    </div>
                </a>
            <?php endforeach; ?>
        <?php else: ?>
            <div style="text-align:center; padding:26px 14px; color:#64748b; font-size:13px;">
                <i class="fa-regular fa-bell-slash" style="font-size:22px; color:#94a3b8; margin-bottom:6px; display:block;"></i>
                No notifications yet. Booking confirmations and updates will appear here.
            </div>
        <?php endif; ?>
    </div>
</section>

<!-- ==========================================================================
    4. QUICK FLEET SEARCH & LIVE INVENTORY PREVIEW
    ========================================================================== -->
<div class="live-inventory-header" style="display:flex; justify-content:space-between; align-items:flex-end; flex-wrap:wrap; gap:12px; text-align:left; margin-bottom:14px;">
    <div>
        <span class="tag-live">QUICK FLEET PREVIEW</span>
        <h2 class="title-live" style="margin-bottom:2px;">Browse Available Vehicles</h2>
        <p class="desc-live" style="margin:0;">Search by model or category below, or open the full catalog with advanced hub and price filters.</p>
    </div>
    <a href="<?= $C ?>browse.php" class="btn-b"><i class="fa-solid fa-sliders"></i> Full Browse &amp; Filters &rarr;</a>
</div>

<form method="get" action="dashboard.php" class="browse-search-bar" id="browseSearchForm" style="margin-bottom:24px;">
    <?php if ($filterType !== 'all'): ?><input type="hidden" name="type" value="<?= e($filterType) ?>"><?php endif; ?>
    <?php if ($filterTrans !== 'all'): ?><input type="hidden" name="transmission" value="<?= e($filterTrans) ?>"><?php endif; ?>
    <?php if ($filterBrand !== 'all'): ?><input type="hidden" name="brand" value="<?= e($filterBrand) ?>"><?php endif; ?>
    <?php if ($filterBranch > 0): ?><input type="hidden" name="branch" value="<?= (int)$filterBranch ?>"><?php endif; ?>
    <?php if ($filterMinPrice > 0): ?><input type="hidden" name="min_price" value="<?= (int)$filterMinPrice ?>"><?php endif; ?>
    <?php if ($filterMaxPrice > 0): ?><input type="hidden" name="max_price" value="<?= (int)$filterMaxPrice ?>"><?php endif; ?>
    <div class="search-input-wrap">
        <i class="fa-solid fa-magnifying-glass" style="color: #94a3b8;"></i>
        <input type="text" name="q" id="browseSearchInput" value="<?= e($q) ?>" placeholder="Search by model, brand, or location..." autocomplete="off">
    </div>

    <div class="filter-chip-btn" id="filterToggleBtn" title="Active Filter Criteria">
        <i class="fa-solid fa-sliders"></i>
        <span>Filter</span>
        <span class="filter-badge"><?= (int)$activeFilters ?></span>
    </div>

    <button type="submit" class="btn-find-vehicles">
        Find Vehicles
    </button>
</form>

<!-- ==========================================================================
    4. CATEGORY VEHICLE ROWS (Sedans, Hatchbacks, SUVs, MPVs, Vans, Pickups)
    ========================================================================== -->
<?php foreach ($categories as $catKey => $cat): ?>
    <?php 
        $perPage = 3;
        $totalVehicles = count($cat['vehicles']);
        $totalPages = max(1, (int)ceil($totalVehicles / $perPage));
        if ($totalVehicles === 0) continue; 
    ?>
    <section class="category-row" id="cat-<?= e($catKey) ?>">
        <div class="category-header">
            <div class="cat-title-group">
                <div class="cat-icon-sq">
                    <i class="<?= e($cat['icon']) ?>"></i>
                </div>
                <div>
                    <h3 class="cat-name"><?= e($cat['name']) ?></h3>
                    <p class="cat-sub"><?= e($cat['subtitle']) ?></p>
                </div>
            </div>

            <!-- Category Pagination Controls matching Mockup (< 1/2 >) -->
            <div class="cat-pagination" data-cat="<?= e($catKey) ?>" data-page="1" data-total="<?= $totalPages ?>">
                <button class="cat-page-btn btn-cat-prev" type="button" aria-label="Previous Page in <?= e($cat['name']) ?>" disabled><i class="fa-solid fa-chevron-left"></i></button>
                <span class="cat-page-num"><span class="cat-curr-page">1</span> / <span class="cat-total-page"><?= $totalPages ?></span></span>
                <button class="cat-page-btn btn-cat-next" type="button" aria-label="Next Page in <?= e($cat['name']) ?>" <?= $totalPages <= 1 ? 'disabled' : '' ?>><i class="fa-solid fa-chevron-right"></i></button>
            </div>
        </div>

        <div class="vehicle-grid-3" id="grid-<?= e($catKey) ?>">
            <?php foreach ($cat['vehicles'] as $idx => $v): ?>
                <?php 
                    $pageIndex = (int)floor($idx / $perPage) + 1;
                    $isAvailable = ($v['status'] === 'available'); 
                ?>
                <div class="v-card-exact" data-card-cat="<?= e($catKey) ?>" data-card-page="<?= $pageIndex ?>" style="<?= $pageIndex > 1 ? 'display: none;' : '' ?>">
                    <!-- Photo & Badges (Clickable to Details) -->
                    <a href="<?= $C ?>vehicle.php?id=<?= (int)$v['id'] ?>" class="v-card-media" title="View details of <?= e($v['name']) ?>">
                        <img src="<?= e($v['image']) ?>" alt="<?= e($v['name']) ?>" class="v-card-img" loading="lazy">
                        
                        <!-- Top-Right Status Badge -->
                        <?php if ($v['status'] === 'maintenance'): ?>
                            <span class="v-status-badge" style="background:#fee2e2;color:#b91c1c;border:1px solid #fca5a5;">
                                <span class="status-dot" style="background:#dc2626;"></span> Maintenance
                            </span>
                        <?php elseif ($isAvailable): ?>
                            <span class="v-status-badge available">
                                <span class="status-dot"></span> Available
                            </span>
                        <?php else: ?>
                            <?php
                                $retTs = !empty($v['approved_return']) ? strtotime($v['approved_return']) : false;
                                $retShort = $retTs ? date('M j', $retTs) : '';
                                $retFull = $retTs ? date('M j, Y Â· g:i A', $retTs) . ' PHT' : '';
                            ?>
                            <span class="v-status-badge reserved"<?= $retFull ? ' title="Scheduled Return: ' . e($retFull) . '"' : '' ?>>
                                <span class="status-dot"></span> Reserved<?= $retShort ? ' &middot; Returns ' . e($retShort) : '' ?>
                            </span>
                        <?php endif; ?>

                        <!-- Bottom-Left Vehicle Type Pill -->
                        <span class="v-type-badge"><?= e($v['badge']) ?></span>
                    </a>

                    <!-- Card Body -->
                    <div class="v-card-content">
                        <div class="v-card-header" style="display:flex;justify-content:space-between;align-items:flex-start;gap:6px;">
                            <h4 class="v-card-title">
                                <a href="<?= $C ?>vehicle.php?id=<?= (int)$v['id'] ?>"><?= e($v['name']) ?></a>
                            </h4>
                            <?php if (!empty($v['rating'])): ?>
                                <span style="font-size:11.5px;font-weight:700;color:#f59e0b;white-space:nowrap;" title="Customer rating">
                                    <i class="fa-solid fa-star"></i> <?= e($v['rating']) ?> <small style="color:#64748b;font-weight:500;">(<?= (int)$v['review_count'] ?>)</small>
                                </span>
                            <?php endif; ?>
                        </div>
                        <div class="v-class-line"><?= e($v['class']) ?> &bull; <i class="fa-solid fa-location-dot" style="color:#0284c7;"></i> <?= e($v['branch_city']) ?></div>

                        <!-- 3-Column Specifications Row -->
                        <div class="v-specs-row">
                            <?php foreach ($v['specs'] as $spec): ?>
                                <div class="spec-col">
                                    <i class="<?= e($spec['icon']) ?>"></i>
                                    <span class="spec-primary"><?= e($spec['title']) ?></span>
                                    <span class="spec-secondary"><?= e($spec['sub']) ?></span>
                                </div>
                            <?php endforeach; ?>
                        </div>

                        <!-- Compact Shopee-Style Review Strip -->
                        <div class="dash-review-strip" style="display:flex;justify-content:space-between;align-items:center;gap:6px;margin:8px 0 10px;padding:7px 10px;background:#fffbeb;border:1px solid #fde68a;border-radius:8px;font-size:11.5px;">
                            <span style="display:inline-flex;align-items:center;gap:4px;color:#92400e;font-weight:700;">
                                <span style="color:#f59e0b;letter-spacing:0.5px;">
                                    <?php $dStars = !empty($v['rating']) ? (int)round((float)$v['rating']) : 0; ?>
                                    <?php for ($s = 1; $s <= 5; $s++): ?><i class="fa-<?= $s <= $dStars ? 'solid' : 'regular' ?> fa-star" style="font-size:10px;"></i><?php endfor; ?>
                                </span>
                                <?php if (!empty($v['rating'])): ?>
                                    <?= e($v['rating']) ?> <small style="color:#78716c;font-weight:500;">(<?= (int)$v['review_count'] ?>)</small>
                                <?php else: ?>
                                    <small style="color:#78716c;font-weight:500;">No reviews</small>
                                <?php endif; ?>
                            </span>
                            <a href="<?= $C ?>vehicle.php?id=<?= (int)$v['id'] ?>#vehicleReviews" style="color:#0284c7;font-weight:700;text-decoration:none;white-space:nowrap;">Reviews &rarr;</a>
                        </div>

                        <!-- Card Footer: Rate & Action Button -->
                        <div class="v-card-footer">
                            <div class="v-price-block">
                                <span class="price-label"><?= !empty($v['multi_rate']) ? 'Starting rate' : 'Rental rate' ?></span>
                                <div>
                                    <span class="price-val"><?= !empty($v['multi_rate']) ? 'From ' : '' ?>â‚±<?= e($v['rate']) ?></span>
                                    <span class="price-period">/ day</span>
                                </div>
                            </div>

                            <a href="<?= $C ?>vehicle.php?id=<?= (int)$v['id'] ?>" class="<?= $isAvailable ? 'btn-details-blue' : 'btn-details-muted' ?>">
                                View Details <i class="fa-solid fa-arrow-right"></i>
                            </a>
                        </div>
                    </div>
                </div>
            <?php endforeach; ?>
        </div>
    </section>
<?php endforeach; ?>

<!-- No Search Results Container -->
<div id="noBrowseResults" class="no-results-box" style="display: <?= $totalFilteredVehicles === 0 ? 'block' : 'none' ?>; margin: 30px 0; text-align: center; padding: 48px 24px; background: #ffffff; border: 1px solid #e2e8f0; border-radius: 12px;">
    <i class="fa-solid fa-car-tunnel" style="font-size: 38px; color: #94a3b8; margin-bottom: 14px;"></i>
    <h3 style="font-size: 18px; font-weight: 700; color: #0f172a; margin-bottom: 6px;">No vehicles match your search</h3>
    <p style="font-size: 14px; color: #64748b; margin-bottom: 18px;">Try adjusting your keyword or reset filters to browse our full fleet of vehicles.</p>
    <a href="dashboard.php" class="btn btn-primary" style="display: inline-block; padding: 10px 20px; border-radius: 8px; background: #0284c7; color: #fff; font-weight: 700; text-decoration: none;">Reset All Filters</a>
</div>

<!-- Dynamic Category Pagination & Search Filter Script -->
<script>
document.addEventListener('DOMContentLoaded', function() {
    // 1. CATEGORY PAGINATION CONTROLLER (< 1/2 >, < 1/3 >)
    document.querySelectorAll('.cat-pagination').forEach(pagin => {
        const cat = pagin.getAttribute('data-cat');
        const btnPrev = pagin.querySelector('.btn-cat-prev');
        const btnNext = pagin.querySelector('.btn-cat-next');
        const currSpan = pagin.querySelector('.cat-curr-page');
        const totalSpan = pagin.querySelector('.cat-total-page');
        const grid = document.getElementById('grid-' + cat);
        if (!grid) return;

        function updateCategoryPage(newPage) {
            let total = parseInt(pagin.getAttribute('data-total') || '1', 10);
            if (newPage < 1) newPage = 1;
            if (newPage > total) newPage = total;
            pagin.setAttribute('data-page', newPage);
            if (currSpan) currSpan.textContent = newPage;
            if (btnPrev) btnPrev.disabled = (newPage <= 1);
            if (btnNext) btnNext.disabled = (newPage >= total);

            // Filter cards: show cards matching data-card-page == newPage (if not filtered out by search)
            const cards = grid.querySelectorAll('.v-card-exact');
            cards.forEach(card => {
                const cardPage = parseInt(card.getAttribute('data-card-page'), 10);
                const isFilteredOut = card.getAttribute('data-filtered-out') === '1';
                if (!isFilteredOut && cardPage === newPage) {
                    card.style.display = 'flex';
                } else {
                    card.style.display = 'none';
                }
            });
        }

        if (btnPrev) {
            btnPrev.addEventListener('click', function(e) {
                e.preventDefault();
                let current = parseInt(pagin.getAttribute('data-page') || '1', 10);
                updateCategoryPage(current - 1);
            });
        }

        if (btnNext) {
            btnNext.addEventListener('click', function(e) {
                e.preventDefault();
                let current = parseInt(pagin.getAttribute('data-page') || '1', 10);
                updateCategoryPage(current + 1);
            });
        }
    });

    // 2. REAL-TIME SEARCH & FILTER CONTROLLER
    const searchInput = document.getElementById('browseSearchInput');
    const noResultsBox = document.getElementById('noBrowseResults');

    function applySearchAndPaging() {
        const query = searchInput ? searchInput.value.toLowerCase().trim() : '';
        let totalVisibleCardsOverall = 0;

        document.querySelectorAll('.category-row').forEach(row => {
            const cat = row.id.replace('cat-', '');
            const pagin = row.querySelector('.cat-pagination');
            const grid = document.getElementById('grid-' + cat);
            if (!grid) return;

            const cards = grid.querySelectorAll('.v-card-exact');
            let matchingCards = [];

            cards.forEach(card => {
                const text = card.innerText.toLowerCase();
                const matches = (!query || text.includes(query));
                if (matches) {
                    card.removeAttribute('data-filtered-out');
                    matchingCards.push(card);
                } else {
                    card.setAttribute('data-filtered-out', '1');
                    card.style.display = 'none';
                }
            });

            totalVisibleCardsOverall += matchingCards.length;

            if (matchingCards.length === 0) {
                row.style.display = 'none';
            } else {
                row.style.display = 'block';
                // Recalculate pages for matching cards: 3 cards per page
                const perPage = 3;
                const newTotalPages = Math.max(1, Math.ceil(matchingCards.length / perPage));
                if (pagin) {
                    pagin.setAttribute('data-total', newTotalPages);
                    pagin.setAttribute('data-page', '1');
                    const currSpan = pagin.querySelector('.cat-curr-page');
                    const totalSpan = pagin.querySelector('.cat-total-page');
                    const btnPrev = pagin.querySelector('.btn-cat-prev');
                    const btnNext = pagin.querySelector('.btn-cat-next');
                    if (currSpan) currSpan.textContent = '1';
                    if (totalSpan) totalSpan.textContent = newTotalPages;
                    if (btnPrev) btnPrev.disabled = true;
                    if (btnNext) btnNext.disabled = (newTotalPages <= 1);
                }

                // Assign page indexes and show page 1
                matchingCards.forEach((card, idx) => {
                    const page = Math.floor(idx / perPage) + 1;
                    card.setAttribute('data-card-page', page);
                    if (page === 1) {
                        card.style.display = 'flex';
                    } else {
                        card.style.display = 'none';
                    }
                });
            }
        });

        if (noResultsBox) {
            noResultsBox.style.display = (totalVisibleCardsOverall === 0) ? 'block' : 'none';
        }
    }

    if (searchInput) {
        searchInput.addEventListener('input', applySearchAndPaging);
    }
});
</script>


<?php require __DIR__ . '/../includes/customer_footer.php'; ?>
