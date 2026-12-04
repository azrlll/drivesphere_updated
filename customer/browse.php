<?php
$pageTitle = 'Browse Vehicles';
$nav = 'browse';
require_once __DIR__ . '/../includes/customer_header.php';

$allBranches = get_all_branches($pdo, true, true);

$q = trim($_GET['q'] ?? '');
$filterBranch = isset($_GET['branch']) && $_GET['branch'] !== 'all' && $_GET['branch'] !== '' ? (int)$_GET['branch'] : 0;
$filterType = $_GET['type'] ?? 'all';
$filterTrans = $_GET['transmission'] ?? 'all';
$filterSeats = (int)($_GET['seats'] ?? 0);
$filterMinPrice = (int)($_GET['min_price'] ?? 0);
$filterMaxPrice = (int)($_GET['max_price'] ?? 0);
$filterBrand = $_GET['brand'] ?? 'all';
$originLabels = [
    'makati'      => 'Makati',
    'bgc'         => 'BGC (Taguig)',
    'quezon_city' => 'Quezon City',
    'pasay'       => 'Pasay (NAIA)',
    'pampanga'    => 'Pampanga (Clark)',
    'cebu'        => 'Cebu City',
    'davao'       => 'Davao City',
];
$userOrigin = isset($originLabels[$_GET['origin'] ?? '']) ? $_GET['origin'] : 'makati';

$activeFilters = 0;
if ($filterBranch > 0) $activeFilters++;
if ($filterType !== 'all') $activeFilters++;
if ($filterTrans !== 'all') $activeFilters++;
if ($filterSeats > 0) $activeFilters++;
if ($filterBrand !== 'all') $activeFilters++;
if (($filterMinPrice > 1000) || ($filterMaxPrice > 0 && $filterMaxPrice < 10000)) $activeFilters++;

$totalPostedFleet = (int)$pdo->query("SELECT COUNT(*) FROM vehicles WHERE status = 'available' AND is_posted = 1")->fetchColumn();

// Standard manual travel-time and distance table between origins and Philippine hub branches (Phase 4)
$travelEstimates = [
    'makati' => [
        1 => ['time' => '15–25 mins', 'dist' => '5.8 km'],
        2 => ['time' => '20–35 mins', 'dist' => '8.4 km'],
        3 => ['time' => '5–10 mins',  'dist' => '1.5 km'],
        4 => ['time' => '25–40 mins', 'dist' => '10.2 km'],
        5 => ['time' => '1.5–2.0 hrs','dist' => '94 km'],
        6 => ['time' => 'Flight required (1.5 hrs)', 'dist' => '570 km'],
        7 => ['time' => 'Flight required (2.0 hrs)', 'dist' => '960 km'],
    ],
    'bgc' => [
        1 => ['time' => '5–10 mins',  'dist' => '1.2 km'],
        2 => ['time' => '20–30 mins', 'dist' => '9.5 km'],
        3 => ['time' => '15–25 mins', 'dist' => '5.8 km'],
        4 => ['time' => '20–35 mins', 'dist' => '8.6 km'],
        5 => ['time' => '1.5–2.0 hrs','dist' => '96 km'],
        6 => ['time' => 'Flight required', 'dist' => '570 km'],
        7 => ['time' => 'Flight required', 'dist' => '960 km'],
    ],
    'quezon_city' => [
        1 => ['time' => '35–55 mins', 'dist' => '16.5 km'],
        2 => ['time' => '45–65 mins', 'dist' => '21.0 km'],
        3 => ['time' => '35–50 mins', 'dist' => '15.2 km'],
        4 => ['time' => '20–35 mins', 'dist' => '9.8 km'],
        5 => ['time' => '1.2–1.5 hrs','dist' => '82 km'],
        6 => ['time' => 'Flight required', 'dist' => '580 km'],
        7 => ['time' => 'Flight required', 'dist' => '970 km'],
    ],
    'pasay' => [
        1 => ['time' => '20–30 mins', 'dist' => '9.5 km'],
        2 => ['time' => '5–10 mins',  'dist' => '1.5 km'],
        3 => ['time' => '15–25 mins', 'dist' => '6.5 km'],
        4 => ['time' => '30–45 mins', 'dist' => '13.2 km'],
        5 => ['time' => '1.5–2.0 hrs','dist' => '98 km'],
        6 => ['time' => 'Flight required', 'dist' => '565 km'],
        7 => ['time' => 'Flight required', 'dist' => '955 km'],
    ],
    'pampanga' => [
        1 => ['time' => '1.5–2.0 hrs','dist' => '96 km'],
        2 => ['time' => '1.5–2.0 hrs','dist' => '98 km'],
        3 => ['time' => '1.5–2.0 hrs','dist' => '94 km'],
        4 => ['time' => '1.5–2.0 hrs','dist' => '90 km'],
        5 => ['time' => '10–20 mins', 'dist' => '5.0 km'],
        6 => ['time' => 'Flight/Transit', 'dist' => '640 km'],
        7 => ['time' => 'Flight/Transit', 'dist' => '1,040 km'],
    ],
    'cebu' => [
        1 => ['time' => 'Flight required', 'dist' => '570 km'],
        2 => ['time' => 'Flight required', 'dist' => '565 km'],
        3 => ['time' => 'Flight required', 'dist' => '570 km'],
        4 => ['time' => 'Flight required', 'dist' => '570 km'],
        5 => ['time' => 'Flight/Transit', 'dist' => '640 km'],
        6 => ['time' => '10–25 mins', 'dist' => '6.2 km'],
        7 => ['time' => 'Flight / Ferry', 'dist' => '400 km'],
    ],
    'davao' => [
        1 => ['time' => 'Flight required', 'dist' => '960 km'],
        2 => ['time' => 'Flight required', 'dist' => '955 km'],
        3 => ['time' => 'Flight required', 'dist' => '960 km'],
        4 => ['time' => 'Flight required', 'dist' => '960 km'],
        5 => ['time' => 'Flight/Transit', 'dist' => '1,040 km'],
        6 => ['time' => 'Flight / Ferry', 'dist' => '400 km'],
        7 => ['time' => '10–25 mins', 'dist' => '5.5 km'],
    ]
];

// Build filter conditions (only posted available vehicles)
$where = ["v.status = 'available'", "v.is_posted = 1"];
$params = [];

if ($filterBranch > 0) {
    $where[] = "v.branch_id = :fbranch";
    $params['fbranch'] = $filterBranch;
}
if ($filterType !== 'all') {
    $where[] = "(LOWER(c.slug) = :ftype1 OR LOWER(v.category) = :ftype2)";
    $params['ftype1'] = strtolower($filterType);
    $params['ftype2'] = strtolower($filterType);
}
if ($filterTrans !== 'all') {
    $where[] = "LOWER(v.transmission) LIKE :ftrans";
    $params['ftrans'] = '%' . strtolower($filterTrans) . '%';
}
if ($filterSeats > 0) {
    $where[] = "(v.seating_capacity >= :fseats1 OR v.seats >= :fseats2)";
    $params['fseats1'] = $filterSeats;
    $params['fseats2'] = $filterSeats;
}
if ($filterBrand !== 'all') {
    $where[] = "(v.brand = :fbrand1 OR v.make = :fbrand2)";
    $params['fbrand1'] = $filterBrand;
    $params['fbrand2'] = $filterBrand;
}
if ($filterMinPrice > 0) {
    $where[] = "v.daily_rate >= :fmin";
    $params['fmin'] = $filterMinPrice;
}
if ($filterMaxPrice > 0 && $filterMaxPrice < 10000) {
    $where[] = "v.daily_rate <= :fmax";
    $params['fmax'] = $filterMaxPrice;
}
if ($q !== '') {
    $where[] = "(v.model LIKE :fq1 OR v.brand LIKE :fq2 OR v.make LIKE :fq3 OR v.description LIKE :fq4 OR b.name LIKE :fq5 OR b.city LIKE :fq6)";
    $likeQ = '%' . $q . '%';
    $params['fq1'] = $likeQ;
    $params['fq2'] = $likeQ;
    $params['fq3'] = $likeQ;
    $params['fq4'] = $likeQ;
    $params['fq5'] = $likeQ;
    $params['fq6'] = $likeQ;
}

$whereSql = implode(' AND ', $where);

try {
    // Count total matching for pagination
    $countStmt = $pdo->prepare("SELECT COUNT(*) FROM vehicles v 
                                JOIN categories c ON v.category_id = c.id 
                                LEFT JOIN branches b ON v.branch_id = b.id
                                WHERE $whereSql");
    $countStmt->execute($params);
    $totalMatching = (int)$countStmt->fetchColumn();

    // Numbered pagination calculation (Phase 11: 8 vehicles per page)
    $perPage = 8;
    $totalPages = max(1, (int)ceil($totalMatching / $perPage));
    $page = max(1, min($totalPages, (int)($_GET['page'] ?? 1)));
    $offset = ($page - 1) * $perPage;

    $st = $pdo->prepare("SELECT v.*, c.name AS category_name, b.name AS branch_name, b.city AS branch_city 
                        FROM vehicles v 
                        JOIN categories c ON v.category_id = c.id 
                        LEFT JOIN branches b ON v.branch_id = b.id
                        WHERE $whereSql 
                        ORDER BY v.id ASC 
                        LIMIT :limit OFFSET :offset");
    foreach ($params as $k => $val) {
        $st->bindValue(':' . $k, $val);
    }
    $st->bindValue(':limit', $perPage, PDO::PARAM_INT);
    $st->bindValue(':offset', $offset, PDO::PARAM_INT);
    $st->execute();
    $dbFeatured = $st->fetchAll(PDO::FETCH_ASSOC);
} catch (PDOException $e) {
    error_log("DriveSphere Customer Browse Query Error: " . $e->getMessage());
    $totalMatching = 0;
    $perPage = 8;
    $totalPages = 1;
    $page = 1;
    $offset = 0;
    $dbFeatured = [];
}

$start = $totalMatching > 0 ? ($offset + 1) : 0;
$end = min($offset + $perPage, $totalMatching);

// Base params for pagination links
$pageParams = [];
if ($q !== '') $pageParams['q'] = $q;
if ($filterBranch > 0) $pageParams['branch'] = $filterBranch;
if ($filterType !== 'all') $pageParams['type'] = $filterType;
if ($filterTrans !== 'all') $pageParams['transmission'] = $filterTrans;
if ($filterSeats > 0) $pageParams['seats'] = $filterSeats;
if ($filterBrand !== 'all') $pageParams['brand'] = $filterBrand;
if ($filterMinPrice > 0) $pageParams['min_price'] = $filterMinPrice;
if ($filterMaxPrice > 0) $pageParams['max_price'] = $filterMaxPrice;
if ($userOrigin !== 'makati') $pageParams['origin'] = $userOrigin;
$pageBase = http_build_query($pageParams);

$revStatsBrowse = get_vehicle_review_stats($pdo);
$bookedVehicleIdsBrowse = get_currently_booked_vehicle_ids($pdo);
$approvedReturnMapBrowse = get_approved_return_dates_map($pdo);

$featuredVehicles = [];
foreach ($dbFeatured as $row) {
    $bId = (int)($row['branch_id'] ?: 1);
    $est = $travelEstimates[$userOrigin][$bId] ?? ['time' => '15–30 mins', 'dist' => '7 km'];
    $vFullName = ($row['brand'] ?: $row['make']) . ' ' . $row['model'];
    $rInfo = find_vehicle_review_stat($revStatsBrowse, (int)$row['id'], $vFullName, $row['model']);
    $effStatus = $row['status'] ?? 'available';
    if ($effStatus !== 'maintenance' && ($effStatus === 'rented' || isset($bookedVehicleIdsBrowse[(int)$row['id']]))) {
        $effStatus = 'reserved';
    }

    $featuredVehicles[] = [
        'id' => (int)$row['id'],
        'name' => $vFullName,
        'status' => $effStatus,
        'approved_return' => $approvedReturnMapBrowse[(int)$row['id']] ?? null,
        'desc' => $row['description'],
        'branch_id' => $bId,
        'branch_name' => $row['branch_name'] ?: 'Metro Manila - BGC Central Hub',
        'branch_city' => $row['branch_city'] ?: 'Taguig',
        'travel_time' => $est['time'],
        'distance' => $est['dist'],
        'rating' => $rInfo ? $rInfo['avg_r'] : null,
        'review_count' => $rInfo ? (int)$rInfo['cnt'] : 0,
        'latest_review_text' => $rInfo ? ($rInfo['latest_text'] ?? '') : '',
        'latest_reviewer' => $rInfo ? ($rInfo['latest_reviewer'] ?? '') : '',
        'image' => vehicle_image_url($row['image_path'] ?: $row['image_url'], $vFullName),
        'specs' => [
            ['icon' => 'fa-solid fa-dharmachakra', 'title' => $row['transmission'], 'sub' => 'Drivetrain'],
            ['icon' => 'fa-solid fa-gas-pump', 'title' => $row['fuel_type'], 'sub' => 'Fuel Type'],
            ['icon' => 'fa-solid fa-user-group', 'title' => $row['seating_capacity'] . ' Seats', 'sub' => 'Capacity']
        ],
        'rate' => number_format(get_vehicle_starting_rate($row), 0),
        'multi_rate' => get_vehicle_configured_rate_count($row) > 1
    ];
}
?>

<!-- Floating Search & Filter Bar -->
<form method="get" action="browse.php" class="browse-search-bar" id="browseSearchForm" style="display:flex; align-items:center; gap:10px;">
    <?php if ($filterType !== 'all'): ?><input type="hidden" name="type" value="<?= e($filterType) ?>"><?php endif; ?>
    <?php if ($filterTrans !== 'all'): ?><input type="hidden" name="transmission" value="<?= e($filterTrans) ?>"><?php endif; ?>
    <?php if ($filterBrand !== 'all'): ?><input type="hidden" name="brand" value="<?= e($filterBrand) ?>"><?php endif; ?>
    <?php if ($filterMinPrice > 0): ?><input type="hidden" name="min_price" value="<?= (int)$filterMinPrice ?>"><?php endif; ?>
    <?php if ($filterMaxPrice > 0): ?><input type="hidden" name="max_price" value="<?= (int)$filterMaxPrice ?>"><?php endif; ?>
    <?php if ($userOrigin !== 'makati'): ?><input type="hidden" name="origin" value="<?= e($userOrigin) ?>"><?php endif; ?>

    <div class="search-input-wrap" style="flex:1;">
        <i class="fa-solid fa-magnifying-glass" style="color: #94a3b8;"></i>
        <input type="text" name="q" id="browseSearchInput" value="<?= e($q) ?>" placeholder="Search by model, brand, or hub location..." autocomplete="off">
    </div>

    <!-- Quick Hub Selector -->
    <div style="position:relative; display:flex; align-items:center;">
        <select name="branch" onchange="this.form.submit()" style="padding:10px 14px; font-size:13px; font-weight:600; color:#0f172a; background:#ffffff; border:1px solid #cbd5e1; border-radius:8px; outline:none; cursor:pointer;">
            <option value="all" <?= $filterBranch === 0 ? 'selected' : '' ?>>All Hubs (<?= count($allBranches) ?> Locations)</option>
            <?php foreach ($allBranches as $b): ?>
                <option value="<?= $b['id'] ?>" <?= $filterBranch == $b['id'] ? 'selected' : '' ?>>
                    📍 <?= e($b['name']) ?>
                </option>
            <?php endforeach; ?>
        </select>
    </div>

    <button type="button" class="filter-chip-btn" id="filterToggleBtn" title="Detailed Filter Criteria">
        <i class="fa-solid fa-sliders"></i>
        <span>Filter</span>
        <span class="filter-badge"><?= (int)$activeFilters ?></span>
    </button>

    <button type="submit" class="btn-find-vehicles">
        Find Vehicles
    </button>
</form>

<!-- Section Header -->
<div class="dash-fleet-header" style="margin-top:20px;">
    <div>
        <span class="avail-inv-tag"><span class="inv-dot"></span> AVAILABLE INVENTORY</span>
        <h1 class="dash-fleet-title">Featured Rental Cars</h1>
        <p class="dash-fleet-sub">Choose from our most requested well-maintained models, meticulously detailed and road-ready.</p>
    </div>
    <div style="display: flex; align-items: center; gap: 14px; flex-wrap: wrap;">
        <form method="get" action="browse.php" style="margin:0; font-size:12px; color:#64748b; background:#f1f5f9; padding:5px 12px; border-radius:8px; display:flex; align-items:center; gap:6px;">
            <?php if ($q !== ''): ?><input type="hidden" name="q" value="<?= e($q) ?>"><?php endif; ?>
            <?php if ($filterBranch > 0): ?><input type="hidden" name="branch" value="<?= (int)$filterBranch ?>"><?php endif; ?>
            <?php if ($filterType !== 'all'): ?><input type="hidden" name="type" value="<?= e($filterType) ?>"><?php endif; ?>
            <?php if ($filterTrans !== 'all'): ?><input type="hidden" name="transmission" value="<?= e($filterTrans) ?>"><?php endif; ?>
            <?php if ($filterBrand !== 'all'): ?><input type="hidden" name="brand" value="<?= e($filterBrand) ?>"><?php endif; ?>
            <?php if ($filterMinPrice > 0): ?><input type="hidden" name="min_price" value="<?= (int)$filterMinPrice ?>"><?php endif; ?>
            <?php if ($filterMaxPrice > 0): ?><input type="hidden" name="max_price" value="<?= (int)$filterMaxPrice ?>"><?php endif; ?>
            <i class="fa-solid fa-street-view" style="color:#0284c7;"></i>
            <label for="originSelect" style="margin:0; font-weight:500;">Your Location:</label>
            <select id="originSelect" name="origin" onchange="this.form.submit()" style="background:#ffffff; border:1px solid #cbd5e1; border-radius:6px; padding:3px 8px; font-size:12px; font-weight:700; color:#0f172a; cursor:pointer; outline:none;">
                <?php foreach ($originLabels as $oKey => $oLabel): ?>
                    <option value="<?= e($oKey) ?>" <?= $userOrigin === $oKey ? 'selected' : '' ?>><?= e($oLabel) ?></option>
                <?php endforeach; ?>
            </select>
        </form>
        <a href="<?= $C ?>dashboard.php" class="view-catalog-link">
            View Full Catalog <i class="fa-solid fa-arrow-right"></i>
        </a>
    </div>
</div>

<!-- 2-Column Grid of Featured Vehicles -->
<div class="dash-fleet-grid" id="featuredGrid">
    <?php if (empty($featuredVehicles)): ?>
        <div class="no-results-box" style="grid-column: 1 / -1; margin: 20px 0; text-align: center; padding: 48px 24px; background: #ffffff; border: 1px solid #e2e8f0; border-radius: 12px;">
            <i class="fa-solid fa-car-tunnel" style="font-size: 38px; color: #94a3b8; margin-bottom: 14px;"></i>
            <h3 style="font-size: 18px; font-weight: 700; color: #0f172a; margin-bottom: 6px;">No vehicles match your search or branch filters</h3>
            <p style="font-size: 14px; color: #64748b; margin-bottom: 18px;">Try clearing branch or category filters to view our full <?= $totalPostedFleet ?>-vehicle fleet.</p>
            <a href="browse.php" class="btn btn-primary" style="display: inline-block; padding: 9px 18px; border-radius: 6px; background: #0284c7; color: #fff; font-weight: 700; text-decoration: none; margin-right: 8px;">Reset Search</a>
            <a href="dashboard.php" class="btn btn-dark" style="display: inline-block; padding: 9px 18px; border-radius: 6px; background: #0f172a; color: #fff; font-weight: 700; text-decoration: none;">View Full Catalog</a>
        </div>
    <?php endif; ?>
    <?php foreach ($featuredVehicles as $v): ?>
        <div class="featured-card">
            <!-- Vehicle Photo with Hub Location Overlay -->
            <div class="featured-card-media" style="position:relative;">
                <img src="<?= e($v['image']) ?>" alt="<?= e($v['name']) ?>" class="featured-card-img" loading="lazy">
                
                <!-- Hub Badge -->
                <div style="position:absolute; top:10px; left:10px; background:rgba(15,23,42,0.85); backdrop-filter:blur(4px); color:#ffffff; font-size:11px; font-weight:700; padding:4px 8px; border-radius:6px; display:inline-flex; align-items:center; gap:5px;">
                    <i class="fa-solid fa-location-dot" style="color:#38bdf8;"></i> <?= e($v['branch_city']) ?> Hub
                </div>

                <!-- Live Status Badge -->
                <?php if ($v['status'] === 'maintenance'): ?>
                    <span class="v-status-badge" style="background:#fee2e2;color:#b91c1c;border:1px solid #fca5a5;">
                        <span class="status-dot" style="background:#dc2626;"></span> Maintenance
                    </span>
                <?php elseif ($v['status'] === 'available'): ?>
                    <span class="v-status-badge available">
                        <span class="status-dot"></span> Available
                    </span>
                <?php else: ?>
                    <?php
                        $bRetTs = !empty($v['approved_return']) ? strtotime($v['approved_return']) : false;
                        $bRetShort = $bRetTs ? date('M j', $bRetTs) : '';
                        $bRetFull = $bRetTs ? date('M j, Y · g:i A', $bRetTs) . ' PHT' : '';
                    ?>
                    <span class="v-status-badge reserved"<?= $bRetFull ? ' title="Scheduled Return: ' . e($bRetFull) . '"' : '' ?>>
                        <span class="status-dot"></span> Reserved<?= $bRetShort ? ' &middot; Returns ' . e($bRetShort) : '' ?>
                    </span>
                <?php endif; ?>

                <!-- Manual Travel Time Estimate (Phase 4) -->
                <div style="position:absolute; bottom:10px; left:10px; background:rgba(255,255,255,0.92); backdrop-filter:blur(4px); color:#1e293b; font-size:10.5px; font-weight:600; padding:3px 8px; border-radius:6px; border:1px solid rgba(226,232,240,0.8);">
                    <i class="fa-solid fa-car-side" style="color:#0284c7; margin-right:3px;"></i>
                    <?= e($v['travel_time']) ?> &middot; <?= e($v['distance']) ?>
                </div>
            </div>

            <!-- Card Body -->
            <div class="featured-card-body">
                <div style="display:flex; justify-content:space-between; align-items:flex-start; gap:8px; margin-bottom:2px;">
                    <h3 class="featured-card-title"><?= e($v['name']) ?></h3>
                </div>
                <div style="font-size:11px; color:#0284c7; font-weight:600; margin-bottom:6px; display:flex; justify-content:space-between; align-items:center;">
                    <span><i class="fa-solid fa-building"></i> <?= e($v['branch_name']) ?></span>
                    <?php if ($v['status'] === 'maintenance'): ?>
                        <span style="background:#fee2e2;color:#b91c1c;padding:2px 6px;border-radius:4px;font-size:10px;font-weight:700;">Maintenance</span>
                    <?php endif; ?>
                </div>
                <p class="featured-card-desc"><?= e($v['desc']) ?></p>

                <!-- 3-Column Specifications -->
                <div class="featured-specs-row">
                    <?php foreach ($v['specs'] as $spec): ?>
                        <div class="f-spec-col">
                            <i class="<?= e($spec['icon']) ?>"></i>
                            <span class="f-spec-val"><?= e($spec['title']) ?></span>
                            <span class="f-spec-sub"><?= e($spec['sub']) ?></span>
                        </div>
                    <?php endforeach; ?>
                </div>

                <!-- Shopee-Style Customer Review Preview Strip -->
                <div class="card-review-strip" style="margin:12px 0; padding:10px 12px; background:#fffbeb; border:1px solid #fde68a; border-radius:10px;">
                    <div style="display:flex; justify-content:space-between; align-items:center; gap:8px; flex-wrap:wrap;">
                        <div style="display:flex; align-items:center; gap:6px; flex-wrap:wrap;">
                            <span style="color:#f59e0b; font-size:12px; letter-spacing:1px;">
                                <?php $filled = !empty($v['rating']) ? (int)round((float)$v['rating']) : 0; ?>
                                <?php for ($s = 1; $s <= 5; $s++): ?>
                                    <i class="fa-<?= $s <= $filled ? 'solid' : 'regular' ?> fa-star"></i>
                                <?php endfor; ?>
                            </span>
                            <?php if (!empty($v['rating'])): ?>
                                <strong style="font-size:12.5px; color:#92400e;"><?= e($v['rating']) ?></strong>
                                <span style="font-size:11.5px; color:#78716c;">(<?= (int)$v['review_count'] ?> review<?= (int)$v['review_count'] === 1 ? '' : 's' ?>)</span>
                            <?php else: ?>
                                <span style="font-size:11.5px; color:#78716c; font-weight:600;">No reviews yet</span>
                            <?php endif; ?>
                        </div>
                        <a href="<?= $C ?>vehicle.php?id=<?= (int)$v['id'] ?>#vehicleReviews" style="font-size:11.5px; font-weight:700; color:#0284c7; text-decoration:none; white-space:nowrap;">
                            See Reviews &rarr;
                        </a>
                    </div>
                    <?php if (!empty($v['latest_review_text'])): ?>
                        <?php $snip = mb_strlen($v['latest_review_text']) > 85 ? mb_substr($v['latest_review_text'], 0, 82) . '...' : $v['latest_review_text']; ?>
                        <div style="margin-top:6px; font-size:11.5px; color:#475569; line-height:1.4; white-space:nowrap; overflow:hidden; text-overflow:ellipsis;">
                            &ldquo;<?= e($snip) ?>&rdquo; <span style="color:#64748b; font-weight:600;">&mdash; <?= e($v['latest_reviewer']) ?></span>
                        </div>
                    <?php endif; ?>
                </div>

                <!-- Footer: Daily Rate & Rent Now Button -->
                <div class="featured-card-footer">
                    <div class="f-rate-block">
                        <span class="f-rate-label"><?= !empty($v['multi_rate']) ? 'STARTING RATE' : 'DAILY RATE' ?></span>
                        <div>
                            <span class="f-rate-val"><?= !empty($v['multi_rate']) ? 'From ' : '' ?>₱<?= e($v['rate']) ?></span>
                            <span class="f-rate-period">/ day</span>
                        </div>
                    </div>

                    <?php if ($v['status'] === 'maintenance'): ?>
                        <a href="<?= $C ?>vehicle.php?id=<?= (int)$v['id'] ?>" class="btn-rent-now" style="background:#94a3b8;cursor:not-allowed;">
                            Under Maintenance
                        </a>
                    <?php else: ?>
                        <a href="<?= $C ?>vehicle.php?id=<?= (int)$v['id'] ?>" class="btn-rent-now">
                            Rent Now <i class="fa-solid fa-arrow-up-right-from-square"></i>
                        </a>
                    <?php endif; ?>
                </div>
            </div>
        </div>
    <?php endforeach; ?>
</div>

<!-- Functional Numbered Pagination Bar (Phase 11) -->
<?php if ($totalMatching > 0): ?>
    <div style="display:flex; justify-content:space-between; align-items:center; flex-wrap:wrap; gap:12px; margin:28px 0 36px; padding:16px 20px; background:#ffffff; border:1px solid #e2e8f0; border-radius:12px;">
        <div style="font-size:13px; color:#64748b;">
            Showing <strong><?= $start ?>–<?= $end ?></strong> of <strong><?= $totalMatching ?></strong> available vehicles
        </div>

        <div style="display:flex; gap:6px; align-items:center; flex-wrap:wrap;">
            <?php if ($page > 1): ?>
                <a href="?<?= $pageBase ? $pageBase . '&' : '' ?>page=<?= $page - 1 ?>" style="padding:6px 12px; background:#f1f5f9; border:1px solid #cbd5e1; border-radius:6px; color:#0f172a; text-decoration:none; font-weight:600; font-size:12px;">
                    &laquo; Prev
                </a>
            <?php else: ?>
                <span style="padding:6px 12px; background:#f8fafc; border:1px solid #e2e8f0; border-radius:6px; color:#94a3b8; font-weight:600; font-size:12px; cursor:default;">
                    &laquo; Prev
                </span>
            <?php endif; ?>

            <?php for ($p = 1; $p <= $totalPages; $p++): ?>
                <?php if ($p === $page): ?>
                    <span style="padding:6px 12px; background:#0284c7; color:#ffffff; border-radius:6px; font-weight:700; font-size:12px;">
                        <?= $p ?>
                    </span>
                <?php else: ?>
                    <a href="?<?= $pageBase ? $pageBase . '&' : '' ?>page=<?= $p ?>" style="padding:6px 12px; background:#f1f5f9; border:1px solid #cbd5e1; border-radius:6px; color:#0f172a; text-decoration:none; font-weight:600; font-size:12px;">
                        <?= $p ?>
                    </a>
                <?php endif; ?>
            <?php endfor; ?>

            <?php if ($page < $totalPages): ?>
                <a href="?<?= $pageBase ? $pageBase . '&' : '' ?>page=<?= $page + 1 ?>" style="padding:6px 12px; background:#f1f5f9; border:1px solid #cbd5e1; border-radius:6px; color:#0f172a; text-decoration:none; font-weight:600; font-size:12px;">
                    Next &raquo;
                </a>
            <?php else: ?>
                <span style="padding:6px 12px; background:#f8fafc; border:1px solid #e2e8f0; border-radius:6px; color:#94a3b8; font-weight:600; font-size:12px; cursor:default;">
                    Next &raquo;
                </span>
            <?php endif; ?>
        </div>
    </div>
<?php endif; ?>

<?php require __DIR__ . '/../includes/customer_footer.php'; ?>
