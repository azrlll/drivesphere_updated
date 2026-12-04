<?php
$pageTitle = $pageTitle ?? 'Manage Vehicles';
$nav = $nav ?? 'manage';
require_once __DIR__ . '/../includes/admin_header.php';

// Filter parameters
$statusFilter = $_GET['status'] ?? 'all';
$catFilter = $_GET['cat'] ?? 'all';
$branchFilter = isset($_GET['branch']) && $_GET['branch'] !== 'all' && $_GET['branch'] !== '' ? (int)$_GET['branch'] : 0;
$q = trim($_GET['q'] ?? '');
$vehicleId = isset($_GET['vehicle_id']) && (int)$_GET['vehicle_id'] > 0 
    ? (int)$_GET['vehicle_id'] 
    : (isset($_GET['id']) && (int)$_GET['id'] > 0 ? (int)$_GET['id'] : 0);
$perPage = max(1, min(42, (int)($_GET['per_page'] ?? 6))); // Default 6 matching mockup

// Branches list for filtering
$allBranches = $pdo->query("SELECT id, name, city FROM branches ORDER BY id ASC")->fetchAll(PDO::FETCH_ASSOC);

// Compute global status counts
$countAll = (int)$pdo->query("SELECT COUNT(*) FROM vehicles")->fetchColumn();
$countPosted = (int)$pdo->query("SELECT COUNT(*) FROM vehicles WHERE is_posted = 1")->fetchColumn();
$countNotPosted = (int)$pdo->query("SELECT COUNT(*) FROM vehicles WHERE is_posted = 0")->fetchColumn();
$countMaint = (int)$pdo->query("SELECT COUNT(*) FROM vehicles WHERE status = 'maintenance'")->fetchColumn();

// Build query
$where = ["1=1"];
$params = [];

if ($statusFilter === 'posted') {
    $where[] = "v.is_posted = 1";
} elseif ($statusFilter === 'not_posted') {
    $where[] = "v.is_posted = 0";
} elseif ($statusFilter === 'maintenance') {
    $where[] = "v.status = 'maintenance'";
} elseif ($statusFilter === 'available') {
    $where[] = "v.status = 'available' AND v.is_posted = 1 AND NOT EXISTS (SELECT 1 FROM reservations r WHERE r.vehicle_id = v.id AND r.status IN ('pending','reserved','en_route') AND r.return_date >= NOW())";
} elseif ($statusFilter === 'unavailable') {
    $where[] = "(v.status = 'maintenance' OR v.is_posted = 0 OR EXISTS (SELECT 1 FROM reservations r WHERE r.vehicle_id = v.id AND r.status = 'en_route'))";
}

if ($catFilter !== 'all' && $catFilter !== '') {
    $where[] = "(LOWER(c.slug) = :cat1 OR LOWER(v.category) = :cat2)";
    $params['cat1'] = strtolower($catFilter);
    $params['cat2'] = strtolower($catFilter);
}

if ($branchFilter > 0) {
    $where[] = "v.branch_id = :branch";
    $params['branch'] = $branchFilter;
}

if ($vehicleId > 0) {
    $where[] = "v.id = :vid";
    $params['vid'] = $vehicleId;
} elseif ($q !== '') {
    $qNormalized = str_replace(['×', '✕'], 'x', $q);
    $terms = preg_split('/\s+/', $qNormalized, -1, PREG_SPLIT_NO_EMPTY);
    foreach ($terms as $tIdx => $term) {
        $pKey = 'qt' . $tIdx;
        $where[] = "LOWER(REPLACE(REPLACE(CONCAT_WS(' ', COALESCE(v.brand,''), COALESCE(v.make,''), COALESCE(v.model,''), COALESCE(v.plate_number,''), COALESCE(v.category,''), COALESCE(c.name,''), COALESCE(b.name,''), COALESCE(b.city,''), COALESCE(v.tag_class,'')), '×', 'x'), '✕', 'x')) LIKE :{$pKey}";
        $params[$pKey] = '%' . strtolower($term) . '%';
    }
}

$whereSql = implode(' AND ', $where);

try {
    $countStmt = $pdo->prepare("SELECT COUNT(*) FROM vehicles v LEFT JOIN categories c ON v.category_id=c.id LEFT JOIN branches b ON v.branch_id=b.id WHERE $whereSql");
    $countStmt->execute($params);
    $totalVehicles = (int)$countStmt->fetchColumn();

    // Pagination calculation
    $totalPages = max(1, (int)ceil($totalVehicles / $perPage));
    $page = max(1, min($totalPages, (int)($_GET['page'] ?? 1)));
    $offset = ($page - 1) * $perPage;

    $sql = "SELECT v.*, c.name AS cat_name, b.name AS branch_name, b.city AS branch_city 
            FROM vehicles v 
            LEFT JOIN categories c ON v.category_id=c.id 
            LEFT JOIN branches b ON v.branch_id=b.id
            WHERE $whereSql 
            ORDER BY v.id ASC 
            LIMIT :limit OFFSET :offset";
    $stmt = $pdo->prepare($sql);
    foreach ($params as $k => $val) {
        $stmt->bindValue(':' . $k, $val);
    }
    $stmt->bindValue(':limit', $perPage, PDO::PARAM_INT);
    $stmt->bindValue(':offset', $offset, PDO::PARAM_INT);
    $stmt->execute();
    $vehicles = $stmt->fetchAll(PDO::FETCH_ASSOC);
} catch (PDOException $e) {
    error_log("DriveSphere Manage Vehicles Query Error: " . $e->getMessage());
    $totalVehicles = 0;
    $totalPages = 1;
    $page = 1;
    $offset = 0;
    $vehicles = [];
}

$start = $totalVehicles > 0 ? ($offset + 1) : 0;
$end = min($offset + $perPage, $totalVehicles);

$manageBackQuery = http_build_query(array_filter([
    'status'     => $statusFilter !== 'all' ? $statusFilter : null,
    'cat'        => $catFilter !== 'all' ? $catFilter : null,
    'branch'     => $branchFilter > 0 ? $branchFilter : null,
    'q'          => $q !== '' ? $q : null,
    'vehicle_id' => $vehicleId > 0 ? $vehicleId : null,
    'per_page'   => $perPage !== 6 ? $perPage : null,
    'page'       => $page > 1 ? $page : null,
], fn($val) => $val !== null));
$manageBackParam = 'admin/manage.php' . ($manageBackQuery !== '' ? '?' . $manageBackQuery : '');

// Helper to preserve ALL active query params across tabs, dropdowns, and pagination
$buildManageUrl = function(array $overrides = []) use ($statusFilter, $catFilter, $branchFilter, $q, $perPage) {
    $p = [
        'status'   => $statusFilter,
        'cat'      => $catFilter,
        'branch'   => $branchFilter > 0 ? $branchFilter : 'all',
        'q'        => $q,
        'per_page' => $perPage,
        'page'     => 1,
    ];
    foreach ($overrides as $k => $v) {
        $p[$k] = $v;
    }
    $clean = [];
    if (($p['status'] ?? 'all') !== 'all') $clean['status'] = $p['status'];
    if (($p['cat'] ?? 'all') !== 'all') $clean['cat'] = $p['cat'];
    if (!empty($p['branch']) && $p['branch'] !== 'all') $clean['branch'] = (int)$p['branch'];
    if (trim((string)($p['q'] ?? '')) !== '') $clean['q'] = $p['q'];
    if ((int)($p['per_page'] ?? 6) !== 6) $clean['per_page'] = (int)$p['per_page'];
    if ((int)($p['page'] ?? 1) > 1) $clean['page'] = (int)$p['page'];
    $qs = http_build_query($clean);
    return 'manage.php' . ($qs !== '' ? '?' . $qs : '');
};
?>

<!-- 1. Header Section -->
<div class="manage-header-block">
  <h1 class="manage-head-title">Manage Vehicles</h1>
  <p class="manage-head-sub">Manage availability, maintenance intervals, daily billing tariffs, and live merchant catalog visibility.</p>
</div>

<!-- 2. Search & Filter Bar -->
<div class="manage-toolbar">
  <!-- Search input -->
  <div class="manage-search-wrap">
    <i class="fa-solid fa-magnifying-glass"></i>
    <input type="text" name="q" id="manageSearchInput" class="manage-search-input" placeholder="Search by vehicle name, plate number, or category..." value="<?= e($q) ?>" autocomplete="off">
  </div>

  <!-- Status Tabs (Preserve cat, branch, q, per_page) -->
  <div class="manage-status-tabs">
    <a href="<?= e($buildManageUrl(['status' => 'all', 'page' => 1])) ?>" class="manage-tab-btn <?= $statusFilter === 'all' ? 'active' : '' ?>">All (<?= $countAll ?>)</a>
    <a href="<?= e($buildManageUrl(['status' => 'posted', 'page' => 1])) ?>" class="manage-tab-btn <?= $statusFilter === 'posted' ? 'active' : '' ?>">Posted (<span id="postedTabCount"><?= $countPosted ?></span>)</a>
    <a href="<?= e($buildManageUrl(['status' => 'not_posted', 'page' => 1])) ?>" class="manage-tab-btn <?= $statusFilter === 'not_posted' ? 'active' : '' ?>">Not Posted (<span id="notPostedTabCount"><?= $countNotPosted ?></span>)</a>
    <a href="<?= e($buildManageUrl(['status' => 'maintenance', 'page' => 1])) ?>" class="manage-tab-btn tab-danger <?= $statusFilter === 'maintenance' ? 'active' : '' ?>"><span class="red-dot"></span> Under Maintenance (<span id="maintTabCount"><?= $countMaint ?></span>)</a>
  </div>

  <!-- Category Quick Filter Dropdown (All 6 DB categories + preserves filters) -->
  <div style="position:relative;">
    <button type="button" class="btn-filter-icon" id="quickFilterBtn" title="Filter by Vehicle Category" aria-haspopup="true" aria-expanded="false">
      <i class="fa-solid fa-sliders"></i>
    </button>
    <div id="categoryFilterDropdown" style="display:none;position:absolute;right:0;top:calc(100% + 8px);width:210px;background:#fff;border:1px solid #cbd5e1;border-radius:10px;box-shadow:0 12px 28px rgba(15,23,42,0.15);z-index:100;padding:6px 0;">
      <div style="padding:6px 14px;font-size:11px;font-weight:700;color:#64748b;text-transform:uppercase;border-bottom:1px solid #f1f5f9;display:flex;justify-content:space-between;align-items:center;">
        <span>Filter by Class</span>
        <?php if ($catFilter !== 'all'): ?><a href="<?= e($buildManageUrl(['cat' => 'all', 'page' => 1])) ?>" style="font-size:11px;color:#0284c7;text-decoration:none;">Reset</a><?php endif; ?>
      </div>
      <?php
      $catMenuItems = [
          'all'       => 'All Categories',
          'suv'       => 'SUV & 4x4',
          'sedan'     => 'Sedans & Executive',
          'mpv'       => 'MPVs & Family',
          'van'       => 'Vans & Shuttles',
          'hatchback' => 'Compact Hatchbacks',
          'pickup'    => '4x4 Utility Pickups',
      ];
      foreach ($catMenuItems as $cSlug => $cLbl):
      ?>
        <a href="<?= e($buildManageUrl(['cat' => $cSlug, 'page' => 1])) ?>" style="display:block;padding:8px 14px;font-size:13px;font-weight:600;color:#0f172a;text-decoration:none;<?= $catFilter === $cSlug ? 'background:#f0f9ff;color:#0284c7;' : '' ?>"><?= e($cLbl) ?></a>
      <?php endforeach; ?>
    </div>
  </div>

  <!-- Branch Hub Quick Filter Dropdown (Preserves status, cat, q, per_page) -->
  <div style="position:relative;">
    <button type="button" class="btn-filter-icon" id="branchFilterBtn" title="Filter by Branch Hub" aria-haspopup="true" aria-expanded="false" style="display:flex; align-items:center; gap:6px; width:auto; padding:0 12px; font-size:12px; font-weight:700;">
      <i class="fa-solid fa-location-dot" style="color:#0284c7;"></i>
      <span><?= $branchFilter > 0 ? 'Hub: Selected' : 'Hub Locations' ?></span>
      <i class="fa-solid fa-chevron-down" style="font-size:9px; opacity:0.7;"></i>
    </button>
    <div id="branchFilterDropdown" style="display:none;position:absolute;right:0;top:calc(100% + 8px);width:270px;background:#fff;border:1px solid #cbd5e1;border-radius:10px;box-shadow:0 12px 28px rgba(15,23,42,0.15);z-index:100;padding:6px 0;">
      <div style="padding:6px 14px;font-size:11px;font-weight:700;color:#64748b;text-transform:uppercase;border-bottom:1px solid #f1f5f9;display:flex;justify-content:space-between;align-items:center;">
        <span>Filter by Hub Location</span>
        <?php if ($branchFilter > 0): ?><a href="<?= e($buildManageUrl(['branch' => 'all', 'page' => 1])) ?>" style="font-size:11px;color:#0284c7;text-decoration:none;">Reset</a><?php endif; ?>
      </div>
      <a href="<?= e($buildManageUrl(['branch' => 'all', 'page' => 1])) ?>" style="display:block;padding:8px 14px;font-size:13px;font-weight:600;color:#0f172a;text-decoration:none;<?= $branchFilter === 0 ? 'background:#f0f9ff;color:#0284c7;' : '' ?>">All <?= count($allBranches) ?> Hubs (Overall Fleet)</a>
      <?php foreach ($allBranches as $b): ?>
        <a href="<?= e($buildManageUrl(['branch' => (int)$b['id'], 'page' => 1])) ?>" style="display:block;padding:8px 14px;font-size:12px;font-weight:600;color:#0f172a;text-decoration:none;<?= $branchFilter == $b['id'] ? 'background:#f0f9ff;color:#0284c7;' : '' ?>">
          <?= e($b['name']) ?> (<?= e($b['city']) ?>)
        </a>
      <?php endforeach; ?>
    </div>
  </div>

  <!-- + Add Vehicle Button -->
  <a href="<?= $A ?>vehicle_form.php?back=<?= urlencode($manageBackParam) ?>" class="btn-add-vehicle" style="color: #ffffff !important;" title="Add a new vehicle to fleet">
    <i class="fa-solid fa-plus" style="color: #ffffff !important;"></i> Add Vehicle
  </a>
</div>

<?php if ($vehicleId > 0 && !empty($vehicles)): ?>
  <div style="background:#e0f2fe; border:1px solid #bae6fd; color:#0369a1; padding:10px 16px; border-radius:10px; font-size:12.5px; font-weight:600; margin-bottom:16px; display:flex; align-items:center; justify-content:space-between; flex-wrap:wrap; gap:8px;">
    <span><i class="fa-solid fa-filter" style="color:#0284c7;"></i> Showing selected vehicle: <strong><?= e(($vehicles[0]['brand'] ?: $vehicles[0]['make']) . ' ' . $vehicles[0]['model']) ?></strong> (ID #<?= $vehicleId ?> &bull; Plate <?= e($vehicles[0]['plate_number']) ?>)</span>
    <a href="manage.php" style="color:#0284c7; text-decoration:none; font-weight:700; background:#fff; border:1px solid #bae6fd; padding:3px 10px; border-radius:6px; font-size:11.5px; display:inline-flex; align-items:center; gap:4px;">
      <i class="fa-solid fa-xmark"></i> Clear Filter &amp; View All
    </a>
  </div>
<?php endif; ?>

<!-- 3. Vehicles Grid (2 rows x 3 columns matching image) -->
<div class="manage-v-grid" id="manageFleetGrid">
  <?php if (empty($vehicles)): ?>
    <div style="grid-column: 1 / -1; background:#fff; border:1px solid #e2e8f0; border-radius:12px; padding:48px 20px; text-align:center;">
      <i class="fa-solid fa-car-tunnel" style="font-size:42px; color:#94a3b8; margin-bottom:12px;"></i>
      <h3 style="font-size:18px; font-weight:800; color:#0f172a; margin-bottom:6px;">No vehicles match your criteria</h3>
      <p style="font-size:14px; color:#64748b; margin-bottom:18px;">Try clearing search keywords or view all active fleet units.</p>
      <a href="manage.php" class="btn-manage-add" style="display:inline-flex;">View All Vehicles</a>
    </div>
  <?php endif; ?>

  <?php foreach ($vehicles as $v): 
    $makeBrand = $v['brand'] ?: $v['make'];
    if (!empty($makeBrand) && !str_starts_with(strtolower($v['model']), strtolower($makeBrand))) {
        $fullName = $makeBrand . ' ' . $v['model'];
    } else {
        $fullName = $v['model'];
    }
    $isPosted = !empty($v['is_posted']);
    $tagClass = $v['tag_class'] ?: ($v['category'] . ' • ' . $v['transmission']);
    $plate = $v['plate_number'];
    $condStatus = $v['condition_status'] ?: 'Good Condition';
    $condType = $v['condition_type'] ?: 'good';
    $nextPms = $v['next_pms'] ?: '30,000 km';
    $fuelLevel = $v['fuel_level'] ?: '90% Full';
    $pmsIsBay = str_starts_with($nextPms, 'Finish');
    $pmsIsDue = (stripos($nextPms, 'Past Due') !== false || stripos($condStatus, 'Due') !== false);
  ?>
    <div class="manage-v-card" id="vcard-<?= $v['id'] ?>" style="scroll-margin-top: 84px;" data-search-text="<?= strtolower(e($fullName . ' ' . $plate . ' ' . $tagClass . ' ' . $v['category'])) ?>">
      <!-- Media Header with Real Badges -->
      <div class="manage-card-media">
        <img src="<?= e(vehicle_image_url($v['image_path'] ?: $v['image_url'])) ?>" alt="<?= e($fullName) ?>" class="manage-card-img" loading="lazy">
        
        <!-- Left Overlays: Category & Plate & Hub -->
        <div class="v-overlays-left">
          <span class="v-pill-class"><?= e($tagClass) ?></span>
          <span class="v-pill-plate"><?= e($plate) ?></span>
          <?php if (!empty($v['branch_city'])): ?>
            <span class="v-pill-branch" style="background:rgba(15,23,42,0.85); color:#fff; font-size:10px; font-weight:700; padding:2px 7px; border-radius:4px; display:inline-flex; align-items:center; gap:3px;">
              <i class="fa-solid fa-location-dot" style="color:#38bdf8;"></i> <?= e($v['branch_city']) ?>
            </span>
          <?php endif; ?>
        </div>

        <!-- Right Overlay: Posted / Not Posted Badge -->
        <div class="v-overlays-right" id="vbadge-wrap-<?= $v['id'] ?>">
          <?php if ($isPosted): ?>
            <span class="v-badge-posted"><i class="fa-solid fa-globe"></i> Posted</span>
          <?php else: ?>
            <span class="v-badge-notposted"><i class="fa-solid fa-lock"></i> Not Posted</span>
          <?php endif; ?>
        </div>
      </div>

      <!-- Card Body -->
      <div class="manage-card-body">
        <div class="manage-v-head-row">
          <a href="<?= $A ?>vehicle_form.php?id=<?= $v['id'] ?>&back=<?= urlencode($manageBackParam . '#vcard-' . (int)$v['id']) ?>" class="manage-v-title" title="Edit <?= e($fullName) ?> Details">
            <?= e($fullName) ?>
          </a>
          <?php
            $vRateMat = get_vehicle_rate_matrix($v);
            $vStartRate = get_vehicle_starting_rate($v);
            $vRateCount = get_vehicle_configured_rate_count($v);
          ?>
          <div class="manage-v-rate">
            <?php if ($vRateCount > 1): ?><small style="font-size:10px;display:block;line-height:1;color:#64748b;font-weight:700;">FROM</small><?php endif; ?>
            ₱<?= number_format($vStartRate, 0) ?>
            <small>/ day</small>
          </div>
        </div>

        <div class="manage-v-specs">
          <?= e(!empty($v['specs_text']) ? $v['specs_text'] : ($v['transmission'] . ' • ' . $v['fuel_type'] . ' • ' . (int)($v['seating_capacity'] ?: $v['seats']) . ' Seater')) ?>
        </div>

        <!-- Configured Rental Rates Summary -->
        <div style="display:flex; flex-wrap:wrap; gap:5px; margin:0 0 10px;">
          <?php if ($vRateMat['self_drive']['city'] !== null): ?>
            <span style="font-size:10.5px; font-weight:700; color:#0369a1; background:#f0f9ff; border:1px solid #bae6fd; padding:2px 7px; border-radius:6px;">Self · City: ₱<?= number_format($vRateMat['self_drive']['city'], 0) ?></span>
          <?php endif; ?>
          <?php if ($vRateMat['self_drive']['out_of_town'] !== null): ?>
            <span style="font-size:10.5px; font-weight:700; color:#0369a1; background:#f0f9ff; border:1px solid #bae6fd; padding:2px 7px; border-radius:6px;">Self · Out-of-Town: ₱<?= number_format($vRateMat['self_drive']['out_of_town'], 0) ?></span>
          <?php endif; ?>
          <?php if ($vRateMat['with_driver']['city'] !== null): ?>
            <span style="font-size:10.5px; font-weight:700; color:#0f766e; background:#f0fdfa; border:1px solid #99f6e4; padding:2px 7px; border-radius:6px;">Driver · City: ₱<?= number_format($vRateMat['with_driver']['city'], 0) ?></span>
          <?php endif; ?>
          <?php if ($vRateMat['with_driver']['out_of_town'] !== null): ?>
            <span style="font-size:10.5px; font-weight:700; color:#0f766e; background:#f0fdfa; border:1px solid #99f6e4; padding:2px 7px; border-radius:6px;">Driver · Out-of-Town: ₱<?= number_format($vRateMat['with_driver']['out_of_town'], 0) ?></span>
          <?php endif; ?>
        </div>

        <!-- 3-Column Metric Box -->
        <div class="manage-metrics-box">
          <div class="metric-col">
            <span class="metric-lbl">ODOMETER</span>
            <span class="metric-val"><?= number_format($v['odometer']) ?> km</span>
          </div>
          <div class="metric-col">
            <span class="metric-lbl">FUEL LEVEL</span>
            <span class="metric-val"><?= e($fuelLevel) ?></span>
          </div>
          <div class="metric-col">
            <span class="metric-lbl"><?= $pmsIsBay ? 'BAY STATUS' : 'NEXT PMS' ?></span>
            <span class="metric-val <?= $pmsIsDue ? 'val-danger' : ($pmsIsBay ? 'val-info' : '') ?>">
              <?= e($nextPms) ?>
            </span>
          </div>
        </div>

        <!-- Condition Status Pill & Manual Maintenance Toggle -->
        <?php $isMaint = (($v['status'] ?? '') === 'maintenance'); ?>
        <div style="display:flex;align-items:center;justify-content:space-between;gap:8px;flex-wrap:wrap;margin-bottom:10px;">
          <div class="v-cond-pill cond-<?= e($isMaint ? 'info' : $condType) ?>" id="vcond-<?= $v['id'] ?>" style="margin:0;">
            <?php if ($isMaint || $condType === 'info'): ?>
              <i class="fa-solid fa-wrench" style="font-size:10px;"></i>
            <?php else: ?>
              <span class="cond-dot"></span>
            <?php endif; ?>
            <span><?= e($isMaint ? 'Under Maintenance' : $condStatus) ?></span>
          </div>
          <button type="button"
                  class="btn-card-maint <?= $isMaint ? 'is-maint' : '' ?>"
                  id="vmaint-btn-<?= $v['id'] ?>"
                  data-id="<?= (int)$v['id'] ?>"
                  data-status="<?= e($v['status']) ?>"
                  title="<?= $isMaint ? 'End maintenance and make vehicle available' : 'Manually turn on maintenance mode' ?>"
                  style="display:inline-flex;align-items:center;gap:5px;padding:4px 10px;border-radius:999px;font-size:11px;font-weight:700;cursor:pointer;border:1px solid <?= $isMaint ? '#dc2626' : '#cbd5e1' ?>;background:<?= $isMaint ? '#fee2e2' : '#f8fafc' ?>;color:<?= $isMaint ? '#b91c1c' : '#475569' ?>;">
            <i class="fa-solid fa-wrench" style="font-size:10px;"></i>
            <span><?= $isMaint ? 'End Maintenance' : 'Maintenance' ?></span>
          </button>
        </div>

        <!-- Actions Footer: Edit Info | Clock History | Post/Unpost | Delete -->
        <div class="manage-card-actions">
          <a href="<?= $A ?>vehicle_form.php?id=<?= $v['id'] ?>&back=<?= urlencode($manageBackParam . '#vcard-' . (int)$v['id']) ?>" class="btn-card-edit" title="Edit Vehicle Specs &amp; Photos">
            <i class="fa-solid fa-pencil"></i> Edit Info
          </a>

          <button type="button" class="btn-card-history" id="vhist-btn-<?= $v['id'] ?>"
                  data-id="<?= $v['id'] ?>" 
                  data-name="<?= e($fullName) ?>" 
                  data-plate="<?= e($plate) ?>"
                  data-odo="<?= number_format($v['odometer']) ?> km"
                  data-pms="<?= e($nextPms) ?>"
                  data-fuel="<?= e($fuelLevel) ?>"
                  data-cond="<?= e($isMaint ? 'Under Maintenance' : $condStatus) ?>"
                  data-status="<?= e($v['status']) ?>"
                  title="Service &amp; Maintenance Log">
            <i class="fa-regular fa-clock"></i>
          </button>

          <div id="vbtn-wrap-<?= $v['id'] ?>" style="flex: 1; display: flex;">
            <?php if ($isPosted): ?>
              <button type="button" class="btn-card-unpost" data-id="<?= $v['id'] ?>" title="Temporarily hide vehicle from customer browse catalog">
                <i class="fa-solid fa-arrow-up-from-bracket" style="transform: rotate(180deg);"></i> Unpost
              </button>
            <?php else: ?>
              <button type="button" class="btn-card-postnow" data-id="<?= $v['id'] ?>" title="Publish vehicle to customer rental catalog">
                <i class="fa-solid fa-upload"></i> Post Now
              </button>
            <?php endif; ?>
          </div>

          <form method="post" action="<?= $A ?>action.php" data-confirm="Delete <?= e($fullName) ?> (<?= e($plate) ?>)? Vehicles with existing rental records cannot be deleted." style="margin:0; display:flex;">
            <?= csrf_field() ?>
            <input type="hidden" name="op" value="vehicle_delete">
            <input type="hidden" name="id" value="<?= (int)$v['id'] ?>">
            <input type="hidden" name="back" value="<?= e($manageBackParam) ?>">
            <button type="submit" class="btn-card-delete" style="width:36px; height:36px; border-radius:8px; display:inline-flex; align-items:center; justify-content:center; cursor:pointer; color:#dc2626; border:1px solid #fecaca; background:#fef2f2;" title="Delete vehicle">
              <i class="fa-solid fa-trash"></i>
            </button>
          </form>
        </div>
      </div>
    </div>
  <?php endforeach; ?>
</div>

<!-- 4. Pagination Bar (Matches Mockup) -->
<?php if ($totalVehicles > 0): ?>
  <div class="manage-pagination-bar">
    <div class="manage-page-info">
      <span>Showing <strong><?= $start ?>–<?= $end ?></strong> of <strong><?= $totalVehicles ?></strong> vehicles</span>
      <span>&bull;</span>
      <span>Per page:</span>
      <select id="perPageSelect" class="per-page-select" aria-label="Vehicles per page">
        <option value="6" <?= $perPage === 6 ? 'selected' : '' ?>>6</option>
        <option value="12" <?= $perPage === 12 ? 'selected' : '' ?>>12</option>
        <option value="24" <?= $perPage === 24 ? 'selected' : '' ?>>24</option>
        <option value="42" <?= $perPage === 42 ? 'selected' : '' ?>>42</option>
      </select>
    </div>

    <div class="manage-page-navs">
      <!-- Prev -->
      <?php if ($page <= 1): ?>
        <span class="manage-page-btn disabled"><i class="fa-solid fa-chevron-left"></i> Prev</span>
      <?php else: ?>
        <a href="<?= e($buildManageUrl(['page' => $page - 1])) ?>" class="manage-page-btn">
          <i class="fa-solid fa-chevron-left"></i> Prev
        </a>
      <?php endif; ?>

      <!-- Page Numbers with Ellipsis -->
      <?php
      $startPage = max(1, $page - 1);
      $endPage = min($totalPages, $page + 1);
      if ($page === 1) {
          $endPage = min($totalPages, 3);
      } elseif ($page === $totalPages) {
          $startPage = max(1, $totalPages - 2);
      }
      
      if ($startPage > 1) {
          echo '<a href="' . e($buildManageUrl(['page' => 1])) . '" class="manage-page-btn">1</a>';
          if ($startPage > 2) echo '<span class="manage-page-ellipsis">...</span>';
      }

      for ($p = $startPage; $p <= $endPage; $p++):
      ?>
        <?php if ($p === $page): ?>
          <span class="manage-page-btn active"><?= $p ?></span>
        <?php else: ?>
          <a href="<?= e($buildManageUrl(['page' => $p])) ?>" class="manage-page-btn"><?= $p ?></a>
        <?php endif; ?>
      <?php endfor; ?>

      <?php
      if ($endPage < $totalPages) {
          if ($endPage < $totalPages - 1) echo '<span class="manage-page-ellipsis">...</span>';
          echo '<a href="' . e($buildManageUrl(['page' => $totalPages])) . '" class="manage-page-btn">' . $totalPages . '</a>';
      }
      ?>

      <!-- Next -->
      <?php if ($page >= $totalPages): ?>
        <span class="manage-page-btn disabled">Next <i class="fa-solid fa-chevron-right"></i></span>
      <?php else: ?>
        <a href="<?= e($buildManageUrl(['page' => $page + 1])) ?>" class="manage-page-btn">
          Next <i class="fa-solid fa-chevron-right"></i>
        </a>
      <?php endif; ?>
    </div>
  </div>
<?php endif; ?>

<!-- 5. Vehicle Service & Maintenance History Modal -->
<div class="manage-modal-backdrop" id="historyModalBackdrop" style="display:none;" role="dialog" aria-modal="true">
  <div class="manage-modal-box">
    <div style="display:flex;justify-content:space-between;align-items:flex-start;padding:16px 20px;border-bottom:1px solid #f1f5f9;background:#f8fafc;">
      <div>
        <h3 id="histModalVehicleName" style="margin:0 0 4px;font-size:17px;font-weight:800;color:#0f172a;">Vehicle Service History</h3>
        <span id="histModalPlate" style="font-size:12px;color:#64748b;font-weight:700;">Plate: N/A</span>
      </div>
      <button type="button" id="histModalClose" style="background:none;border:none;font-size:18px;color:#94a3b8;cursor:pointer;padding:4px;" aria-label="Close">
        <i class="fa-solid fa-xmark"></i>
      </button>
    </div>

    <div style="padding:20px;">
      <div style="display:grid;grid-template-columns:repeat(2,1fr);gap:12px;margin-bottom:18px;">
        <div style="background:#f8fafc;border:1px solid #e2e8f0;border-radius:8px;padding:10px 14px;">
          <span style="font-size:10px;font-weight:700;color:#64748b;display:block;text-transform:uppercase;margin-bottom:2px;">Current Odometer</span>
          <span id="histModalOdo" style="font-size:14px;font-weight:800;color:#0f172a;">--</span>
        </div>
        <div style="background:#f8fafc;border:1px solid #e2e8f0;border-radius:8px;padding:10px 14px;">
          <span style="font-size:10px;font-weight:700;color:#64748b;display:block;text-transform:uppercase;margin-bottom:2px;">Next Scheduled PMS</span>
          <span id="histModalPms" style="font-size:14px;font-weight:800;color:#0284c7;">--</span>
        </div>
      </div>

      <div style="margin-bottom:16px;">
        <span style="font-size:11px;font-weight:700;color:#64748b;text-transform:uppercase;display:block;margin-bottom:8px;">Recent Fleet Health Log</span>
        <div style="border-left:2px solid #0284c7;padding-left:14px;margin-bottom:10px;">
          <strong id="histModalCond" style="font-size:13px;color:#0f172a;display:block;">Condition Status</strong>
          <span style="font-size:12px;color:#64748b;">Verified by DriveSphere Fleet Mechanics Depot &bull; BGC Flagship Station</span>
        </div>
        <div style="border-left:2px solid #cbd5e1;padding-left:14px;">
          <strong style="font-size:13px;color:#0f172a;display:block;">Multi-Point Sanitization &amp; Fluid Inspection</strong>
          <span style="font-size:12px;color:#64748b;">100-Point Pre-Rental Diagnostic Safety Check Cleared</span>
        </div>
      </div>

      <div style="display:flex;justify-content:flex-end;gap:10px;margin-top:20px;padding-top:14px;border-top:1px solid #f1f5f9;">
        <a id="histModalMaintLink" href="maintenance.php" class="btn-card-edit" style="flex:initial;padding:8px 16px;">
          <i class="fa-solid fa-wrench"></i> Full Maintenance Hub
        </a>
        <a id="histModalEditLink" href="vehicle_form.php" class="btn-manage-add" style="padding:8px 16px;">
          <i class="fa-solid fa-pencil"></i> Edit Details
        </a>
      </div>
    </div>
  </div>
</div>

<!-- 6. Floating Action Toast Notification -->
<div class="settings-toast success" id="manageToast">
  <i class="fa-solid fa-circle-check" style="font-size:16px;"></i>
  <span id="manageToastMessage">Vehicle published to catalog.</span>
</div>

<script>
document.addEventListener('DOMContentLoaded', function() {
    // 1. Toast helper
    const toast = document.getElementById('manageToast');
    const toastMsg = document.getElementById('manageToastMessage');
    let toastTimer = null;
    function showManageToast(msg, isSuccess = true) {
        if (!toast || !toastMsg) return;
        toastMsg.textContent = msg;
        toast.className = 'settings-toast ' + (isSuccess ? 'success' : 'error');
        toast.classList.add('show');
        clearTimeout(toastTimer);
        toastTimer = setTimeout(() => {
            toast.classList.remove('show');
        }, 3000);
    }

    // 2. Full-Catalog Server-Side Search (debounced typing + Enter submit across ALL pages & newly added vehicles)
    const searchInput = document.getElementById('manageSearchInput');
    if (searchInput) {
        if (sessionStorage.getItem('manageSearchFocus') === '1') {
            sessionStorage.removeItem('manageSearchFocus');
            searchInput.focus();
            const len = searchInput.value.length;
            searchInput.setSelectionRange(len, len);
        }

        let searchDebounce = null;
        let lastSubmittedQ = searchInput.value.trim();

        function runCatalogSearch(keepFocus) {
            const qVal = searchInput.value.trim();
            if (qVal === lastSubmittedQ) return;
            lastSubmittedQ = qVal;
            if (keepFocus) sessionStorage.setItem('manageSearchFocus', '1');
            const url = new URL(window.location.href);
            if (qVal !== '') {
                url.searchParams.set('q', qVal);
            } else {
                url.searchParams.delete('q');
            }
            url.searchParams.set('page', '1');
            url.searchParams.delete('vehicle_id');
            url.searchParams.delete('id');
            window.location.href = url.toString();
        }

        searchInput.addEventListener('input', function() {
            clearTimeout(searchDebounce);
            searchDebounce = setTimeout(function() {
                runCatalogSearch(true);
            }, 400);
        });

        searchInput.addEventListener('keydown', function(e) {
            if (e.key === 'Enter') {
                e.preventDefault();
                clearTimeout(searchDebounce);
                lastSubmittedQ = '__force__';
                runCatalogSearch(false);
            }
        });
    }

    // 3. Category Filter Dropdown Toggle
    const filterBtn = document.getElementById('quickFilterBtn');
    const filterDrop = document.getElementById('categoryFilterDropdown');
    if (filterBtn && filterDrop) {
        filterBtn.addEventListener('click', function(e) {
            e.stopPropagation();
            const isOpen = filterDrop.style.display === 'block';
            filterDrop.style.display = isOpen ? 'none' : 'block';
            filterBtn.setAttribute('aria-expanded', !isOpen);
        });

        document.addEventListener('click', function(e) {
            if (!filterBtn.contains(e.target) && !filterDrop.contains(e.target)) {
                filterDrop.style.display = 'none';
                filterBtn.setAttribute('aria-expanded', 'false');
            }
        });
    }

    // 3b. Branch Hub Filter Dropdown Toggle
    const branchBtn = document.getElementById('branchFilterBtn');
    const branchDrop = document.getElementById('branchFilterDropdown');
    if (branchBtn && branchDrop) {
        branchBtn.addEventListener('click', function(e) {
            e.stopPropagation();
            const isOpen = branchDrop.style.display === 'block';
            branchDrop.style.display = isOpen ? 'none' : 'block';
            branchBtn.setAttribute('aria-expanded', !isOpen);
            if (filterDrop) filterDrop.style.display = 'none';
        });

        document.addEventListener('click', function(e) {
            if (!branchBtn.contains(e.target) && !branchDrop.contains(e.target)) {
                branchDrop.style.display = 'none';
                branchBtn.setAttribute('aria-expanded', 'false');
            }
        });
    }

    // 4. Per Page Selector Handler
    const perPageSelect = document.getElementById('perPageSelect');
    if (perPageSelect) {
        perPageSelect.addEventListener('change', function() {
            const url = new URL(window.location.href);
            url.searchParams.set('per_page', this.value);
            url.searchParams.set('page', '1');
            window.location.href = url.toString();
        });
    }

    // 5. Post / Unpost Toggle AJAX Handler
    document.addEventListener('click', function(e) {
        const unpostBtn = e.target.closest('.btn-card-unpost');
        const postBtn = e.target.closest('.btn-card-postnow');
        const targetBtn = unpostBtn || postBtn;

        if (targetBtn) {
            e.preventDefault();
            const vId = targetBtn.getAttribute('data-id');
            const isUnposting = !!unpostBtn;

            const origHtml = targetBtn.innerHTML;
            targetBtn.disabled = true;
            targetBtn.innerHTML = '<i class="fa-solid fa-spinner fa-spin"></i> Processing...';

            const formData = new FormData();
            formData.append('op', 'toggle_post');
            formData.append('id', vId);
            formData.append('csrf', '<?= csrf_token() ?>');

            fetch('<?= $A ?>action.php', {
                method: 'POST',
                headers: {
                    'X-Requested-With': 'XMLHttpRequest'
                },
                body: formData
            })
            .then(res => res.json())
            .then(data => {
                targetBtn.disabled = false;
                if (data.ok) {
                    const badgeWrap = document.getElementById('vbadge-wrap-' + vId);
                    const btnWrap = document.getElementById('vbtn-wrap-' + vId);

                    if (data.is_posted) {
                        if (badgeWrap) badgeWrap.innerHTML = '<span class="v-badge-posted"><i class="fa-solid fa-globe"></i> Posted</span>';
                        if (btnWrap) btnWrap.innerHTML = '<button type="button" class="btn-card-unpost" data-id="' + vId + '" title="Temporarily hide vehicle from customer browse catalog"><i class="fa-solid fa-arrow-up-from-bracket" style="transform: rotate(180deg);"></i> Unpost</button>';
                        showManageToast('✓ Vehicle published to live customer catalog!');
                    } else {
                        if (badgeWrap) badgeWrap.innerHTML = '<span class="v-badge-notposted"><i class="fa-solid fa-lock"></i> Not Posted</span>';
                        if (btnWrap) btnWrap.innerHTML = '<button type="button" class="btn-card-postnow" data-id="' + vId + '" title="Publish vehicle to customer rental catalog"><i class="fa-solid fa-upload"></i> Post Now</button>';
                        showManageToast('Vehicle unpublished from customer catalog.');
                    }
                    const postedEl = document.getElementById('postedTabCount');
                    const notPostedEl = document.getElementById('notPostedTabCount');
                    if (postedEl && typeof data.posted_count !== 'undefined') postedEl.textContent = data.posted_count;
                    if (notPostedEl && typeof data.not_posted_count !== 'undefined') notPostedEl.textContent = data.not_posted_count;
                    const curStatusFilter = <?= json_encode($statusFilter) ?>;
                    if (curStatusFilter === 'posted' || curStatusFilter === 'not_posted') {
                        window.location.reload();
                        return;
                    }
                    if (typeof window.dsRefreshLiveHash === 'function') window.dsRefreshLiveHash();
                } else {
                    targetBtn.innerHTML = origHtml;
                    showManageToast('Failed to update status.', false);
                }
            })
            .catch(err => {
                targetBtn.disabled = false;
                targetBtn.innerHTML = origHtml;
                showManageToast('Error updating vehicle.', false);
            });
        }

        const maintBtn = e.target.closest('.btn-card-maint');
        if (maintBtn) {
            e.preventDefault();
            const vId = maintBtn.getAttribute('data-id');
            const curStatus = maintBtn.getAttribute('data-status') || 'available';
            const nextStatus = curStatus === 'maintenance' ? 'available' : 'maintenance';
            const origHtml = maintBtn.innerHTML;

            maintBtn.disabled = true;
            maintBtn.innerHTML = '<i class="fa-solid fa-spinner fa-spin" style="font-size:10px;"></i> Updating...';

            const fd = new FormData();
            fd.append('op', 'vehicle_status');
            fd.append('id', vId);
            fd.append('status', nextStatus);
            fd.append('csrf', '<?= csrf_token() ?>');

            fetch('<?= $A ?>action.php', {
                method: 'POST',
                headers: { 'X-Requested-With': 'XMLHttpRequest' },
                body: fd
            })
            .then(res => res.json())
            .then(data => {
                maintBtn.disabled = false;
                if (data && data.ok) {
                    const isNowMaint = data.status === 'maintenance';
                    maintBtn.setAttribute('data-status', data.status);
                    maintBtn.classList.toggle('is-maint', isNowMaint);
                    maintBtn.style.borderColor = isNowMaint ? '#dc2626' : '#cbd5e1';
                    maintBtn.style.background = isNowMaint ? '#fee2e2' : '#f8fafc';
                    maintBtn.style.color = isNowMaint ? '#b91c1c' : '#475569';
                    maintBtn.title = isNowMaint ? 'End maintenance and make vehicle available' : 'Manually turn on maintenance mode';
                    maintBtn.innerHTML = '<i class="fa-solid fa-wrench" style="font-size:10px;"></i> <span>' + (isNowMaint ? 'End Maintenance' : 'Maintenance') + '</span>';

                    const condPill = document.getElementById('vcond-' + vId);
                    if (condPill) {
                        condPill.className = 'v-cond-pill cond-' + (isNowMaint ? 'info' : 'good');
                        condPill.innerHTML = isNowMaint
                            ? '<i class="fa-solid fa-wrench" style="font-size:10px;"></i> <span>Under Maintenance</span>'
                            : '<span class="cond-dot"></span> <span>Good Condition</span>';
                    }
                    const histBtnEl = document.getElementById('vhist-btn-' + vId);
                    if (histBtnEl) {
                        histBtnEl.setAttribute('data-cond', isNowMaint ? 'Under Maintenance' : 'Good Condition');
                        histBtnEl.setAttribute('data-status', data.status);
                    }
                    const maintCountEl = document.getElementById('maintTabCount');
                    if (maintCountEl && typeof data.maint_count !== 'undefined') {
                        maintCountEl.textContent = data.maint_count;
                    }
                    const curStatusFilter = <?= json_encode($statusFilter) ?>;
                    if (curStatusFilter === 'maintenance' && !isNowMaint) {
                        window.location.reload();
                        return;
                    }
                    if (typeof window.dsRefreshLiveHash === 'function') window.dsRefreshLiveHash();
                    showManageToast('✓ ' + (data.message || 'Maintenance status updated.'));
                } else {
                    maintBtn.innerHTML = origHtml;
                    showManageToast((data && data.error) ? data.error : 'Failed to update maintenance status.', false);
                }
            })
            .catch(() => {
                maintBtn.disabled = false;
                maintBtn.innerHTML = origHtml;
                showManageToast('Network error updating maintenance status.', false);
            });
        }
    });

    // 6. Service & Maintenance History Modal Handler
    const historyModal = document.getElementById('historyModalBackdrop');
    const modalClose = document.getElementById('histModalClose');
    const modalName = document.getElementById('histModalVehicleName');
    const modalPlate = document.getElementById('histModalPlate');
    const modalOdo = document.getElementById('histModalOdo');
    const modalPms = document.getElementById('histModalPms');
    const modalCond = document.getElementById('histModalCond');
    const modalMaintLink = document.getElementById('histModalMaintLink');
    const modalEditLink = document.getElementById('histModalEditLink');

    document.addEventListener('click', function(e) {
        const histBtn = e.target.closest('.btn-card-history');
        if (histBtn) {
            e.preventDefault();
            const id = histBtn.getAttribute('data-id');
            const name = histBtn.getAttribute('data-name');
            const plate = histBtn.getAttribute('data-plate');
            const odo = histBtn.getAttribute('data-odo');
            const pms = histBtn.getAttribute('data-pms');
            const cond = histBtn.getAttribute('data-cond');

            if (modalName) modalName.textContent = name;
            if (modalPlate) modalPlate.textContent = 'Plate: ' + plate;
            if (modalOdo) modalOdo.textContent = odo;
            if (modalPms) modalPms.textContent = pms;
            if (modalCond) modalCond.textContent = cond;
            if (modalMaintLink) modalMaintLink.href = 'maintenance.php';
            if (modalEditLink) modalEditLink.href = 'vehicle_form.php?id=' + id + '&back=' + encodeURIComponent(<?= json_encode($manageBackParam) ?> + '#vcard-' + id);

            if (historyModal) historyModal.style.display = 'flex';
        }
    });

    if (modalClose) {
        modalClose.addEventListener('click', function() {
            if (historyModal) historyModal.style.display = 'none';
        });
    }
    if (historyModal) {
        historyModal.addEventListener('click', function(e) {
            if (e.target === historyModal) historyModal.style.display = 'none';
        });
    }
});
</script>

<?php require __DIR__ . '/../includes/admin_footer.php'; ?>
