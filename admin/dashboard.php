<?php
$pageTitle = 'Fleet Operations Dashboard';
$nav = 'dashboard';
require_once __DIR__ . '/../includes/admin_header.php';

// 1. Branch filter for Inventory Monitoring
$allBranches = $pdo->query("SELECT * FROM branches ORDER BY id ASC")->fetchAll(PDO::FETCH_ASSOC);
$branchFilter = isset($_GET['branch']) && $_GET['branch'] !== 'all' && $_GET['branch'] !== '' ? (int)$_GET['branch'] : 0;
$selectedBranch = null;
if ($branchFilter > 0) {
    foreach ($allBranches as $b) {
        if ((int)$b['id'] === $branchFilter) {
            $selectedBranch = $b;
            break;
        }
    }
}

$bWhereVeh = $branchFilter > 0 ? "WHERE branch_id = $branchFilter" : "";
$bWhereVehAnd = $branchFilter > 0 ? "AND branch_id = $branchFilter" : "";
$bWhereResAnd = $branchFilter > 0 ? "AND v.branch_id = $branchFilter" : "";

// Live Database Inventory Figures (synced 1:1 with Rentals & Manage Vehicles)
$totalAllFleet  = (int)$pdo->query("SELECT COUNT(*) FROM vehicles")->fetchColumn();
$totalUnits     = (int)$pdo->query("SELECT COUNT(*) FROM vehicles $bWhereVeh")->fetchColumn();
$maintUnits     = (int)$pdo->query("SELECT COUNT(*) FROM vehicles WHERE status='maintenance' $bWhereVehAnd")->fetchColumn();
$rentedUnits    = (int)$pdo->query("SELECT COUNT(DISTINCT r.vehicle_id) FROM reservations r JOIN vehicles v ON r.vehicle_id = v.id WHERE r.status='en_route' AND v.status!='maintenance' $bWhereResAnd")->fetchColumn();
$reservedUnits  = (int)$pdo->query("SELECT COUNT(DISTINCT r.vehicle_id) FROM reservations r JOIN vehicles v ON r.vehicle_id = v.id WHERE r.status='reserved' AND v.status!='maintenance' AND NOT EXISTS (SELECT 1 FROM reservations r2 WHERE r2.vehicle_id = v.id AND r2.status='en_route') $bWhereResAnd")->fetchColumn();
$unavailableUnits = (int)$pdo->query("SELECT COUNT(*) FROM vehicles v WHERE (v.status='maintenance' OR v.is_posted=0 OR EXISTS (SELECT 1 FROM reservations r WHERE r.vehicle_id = v.id AND r.status='en_route')) " . ($branchFilter > 0 ? "AND v.branch_id = $branchFilter" : ""))->fetchColumn();
$availUnits     = (int)$pdo->query("SELECT COUNT(*) FROM vehicles v WHERE v.status='available' AND v.is_posted=1 AND NOT EXISTS (SELECT 1 FROM reservations r WHERE r.vehicle_id = v.id AND r.status IN ('pending','reserved','en_route') AND r.return_date >= NOW()) " . ($branchFilter > 0 ? "AND v.branch_id = $branchFilter" : ""))->fetchColumn();
$pendingRequests = (int)$pdo->query("SELECT COUNT(*) FROM reservations r JOIN vehicles v ON r.vehicle_id = v.id WHERE r.status='pending' $bWhereResAnd")->fetchColumn();
$approvedBookings = (int)$pdo->query("SELECT COUNT(*) FROM reservations r JOIN vehicles v ON r.vehicle_id = v.id WHERE r.status IN ('reserved','en_route','returned','completed') $bWhereResAnd")->fetchColumn();
$rejectedBookings = (int)$pdo->query("SELECT COUNT(*) FROM reservations r JOIN vehicles v ON r.vehicle_id = v.id WHERE r.status='rejected' $bWhereResAnd")->fetchColumn();

$recentBookingActivity = $pdo->query("
    SELECT r.id, r.reference_code, r.status, r.pickup_date, r.return_date, r.total_price, r.is_same_day,
           v.brand, v.make, v.model, u.first_name, u.last_name, r.driver_name
    FROM reservations r
    JOIN vehicles v ON r.vehicle_id = v.id
    LEFT JOIN users u ON r.user_id = u.id
    WHERE 1=1 $bWhereResAnd
    ORDER BY r.created_at DESC, r.id DESC
    LIMIT 5
")->fetchAll(PDO::FETCH_ASSOC);

$recentAdminNotifs = $pdo->query("
    SELECT id, title, message, link, is_read, created_at
    FROM notifications
    WHERE audience = 'admin'
    ORDER BY created_at DESC, id DESC
    LIMIT 4
")->fetchAll(PDO::FETCH_ASSOC);

// Mutually exclusive Donut percentages (sum <= 100%)
$pctAvail  = $totalUnits > 0 ? round(($availUnits / $totalUnits) * 100) : 0;
$pctRented = $totalUnits > 0 ? round(($rentedUnits / $totalUnits) * 100) : 0;
$pctMaint  = $totalUnits > 0 ? round(($maintUnits / $totalUnits) * 100) : 0;
$pctRes    = $totalUnits > 0 ? round(($reservedUnits / $totalUnits) * 100) : 0;

$circumference = 239;
$dashAvail  = round(($pctAvail / 100) * $circumference);
$dashRented = round(($pctRented / 100) * $circumference);
$dashMaint  = round(($pctMaint / 100) * $circumference);
$dashRes    = round(($pctRes / 100) * $circumference);

// 2. Real MySQL Most Rented Vehicles Analytics (respects branch & period completion-date re-ranking)
$period = isset($_GET['period']) ? (string)$_GET['period'] : '30d';
$mostRentedData = get_most_rented_vehicles_ranking($pdo, $period, $branchFilter);
$period = $mostRentedData['period'];
$periodLabels = $mostRentedData['period_labels'];
$allRankedVehicles = $mostRentedData['all_ranked'];
$top5 = $mostRentedData['top5'];

// 3. Real "Needs Attention" items queried directly from MySQL
$attnItems = [];

// 3a. Latest Pending Request
$latestPending = $pdo->query("
    SELECT r.id, r.reference_code, r.pickup_date, r.pickup_location, v.brand, v.make, v.model
    FROM reservations r JOIN vehicles v ON r.vehicle_id = v.id
    WHERE r.status = 'pending' $bWhereResAnd
    ORDER BY r.pickup_date ASC LIMIT 1
")->fetch(PDO::FETCH_ASSOC);
if ($latestPending) {
    $vLabel = trim(($latestPending['brand'] ?: $latestPending['make']) . ' ' . $latestPending['model']);
    $attnItems[] = [
        'icon'     => 'fa-file-circle-check',
        'icon_cls' => 'adm-icon-sky',
        'subject'  => 'Rental Request Pending Approval',
        'tag'      => $pendingRequests . ' Pending',
        'tag_cls'  => 'adm-tag-blue',
        'details'  => 'Ref #' . $latestPending['reference_code'] . ' · ' . $vLabel . ' · Pick-up ' . date('M j, g:i A', strtotime($latestPending['pickup_date'])) . ' · ' . $latestPending['pickup_location'],
        'btn_text' => 'Review Now',
        'btn_cls'  => 'adm-btn-navy',
        'url'      => $A . 'requests.php?tab=pending',
    ];
}

// 3b. Returned Rentals Awaiting Damage Settlement
$returnedCount = (int)$pdo->query("SELECT COUNT(*) FROM reservations r JOIN vehicles v ON r.vehicle_id = v.id WHERE r.status = 'returned' $bWhereResAnd")->fetchColumn();
$latestReturned = $pdo->query("
    SELECT r.id, r.reference_code, r.damage_description, v.brand, v.make, v.model
    FROM reservations r JOIN vehicles v ON r.vehicle_id = v.id
    WHERE r.status = 'returned' $bWhereResAnd
    ORDER BY r.returned_at DESC, r.id DESC LIMIT 1
")->fetch(PDO::FETCH_ASSOC);
if ($latestReturned) {
    $vLabel = trim(($latestReturned['brand'] ?: $latestReturned['make']) . ' ' . $latestReturned['model']);
    $attnItems[] = [
        'icon'     => 'fa-shield-halved',
        'icon_cls' => 'adm-icon-teal',
        'subject'  => 'Return Settlement Pending',
        'tag'      => $returnedCount . ' To Settle',
        'tag_cls'  => 'adm-tag-slate',
        'details'  => 'Ref #' . $latestReturned['reference_code'] . ' · ' . $vLabel . ' · ' . ($latestReturned['damage_description'] ?: 'Returned and awaiting final charge settlement'),
        'btn_text' => 'Review & Settle',
        'btn_cls'  => 'adm-btn-lavender',
        'url'      => $A . 'damage.php?id=' . (int)$latestReturned['id'],
    ];
}

// 3c. Vehicles Under Maintenance
$latestMaint = $pdo->query("
    SELECT id, brand, make, model, plate_number, next_pms
    FROM vehicles WHERE status = 'maintenance' $bWhereVehAnd
    ORDER BY id DESC LIMIT 1
")->fetch(PDO::FETCH_ASSOC);
if ($latestMaint) {
    $vLabel = trim(($latestMaint['brand'] ?: $latestMaint['make']) . ' ' . $latestMaint['model']);
    $attnItems[] = [
        'icon'     => 'fa-wrench',
        'icon_cls' => 'adm-icon-coral',
        'subject'  => 'Vehicles Under Maintenance',
        'tag'      => $maintUnits . ' In Shop',
        'tag_cls'  => 'adm-tag-red',
        'details'  => $vLabel . ' (' . $latestMaint['plate_number'] . ') · ' . ($maintUnits > 1 ? ($maintUnits . ' units currently in maintenance bay') : 'Currently in maintenance bay'),
        'btn_text' => 'Manage Shop',
        'btn_cls'  => 'adm-btn-cyan',
        'url'      => $A . 'manage.php?status=maintenance' . ($branchFilter > 0 ? '&branch=' . $branchFilter : ''),
    ];
}

// 3d. Customer Support Inquiries
$inqCount = (int)$pdo->query("SELECT COUNT(*) FROM inquiries")->fetchColumn();
$latestInq = $pdo->query("SELECT full_name, category, created_at FROM inquiries ORDER BY created_at DESC LIMIT 1")->fetch(PDO::FETCH_ASSOC);
if ($latestInq) {
    $attnItems[] = [
        'icon'     => 'fa-envelope-open-text',
        'icon_cls' => 'adm-icon-slate',
        'subject'  => 'Customer Support Inquiries',
        'tag'      => $inqCount . ' Total',
        'tag_cls'  => 'adm-tag-slate',
        'details'  => 'Latest from ' . $latestInq['full_name'] . ' (' . ucfirst($latestInq['category']) . ') · ' . date('M j, g:i A', strtotime($latestInq['created_at'])),
        'btn_text' => 'View Inquiries',
        'btn_cls'  => 'adm-btn-lavender',
        'url'      => $A . 'notifications.php#inquiriesSection',
    ];
}

// 4. Daily reservations lookup for Dispatch Calendar (scoped to selected branch if any)
$calJoin = $branchFilter > 0 ? "JOIN vehicles v ON r.vehicle_id = v.id WHERE v.branch_id = $branchFilter AND r.status NOT IN ('rejected','cancelled')" : "WHERE r.status NOT IN ('rejected','cancelled')";
$pickupCounts = $pdo->query("SELECT DATE(r.pickup_date) AS d, COUNT(*) AS n FROM reservations r $calJoin GROUP BY DATE(r.pickup_date)")->fetchAll(PDO::FETCH_KEY_PAIR);
$returnCounts = $pdo->query("SELECT DATE(r.return_date) AS d, COUNT(*) AS n FROM reservations r $calJoin GROUP BY DATE(r.return_date)")->fetchAll(PDO::FETCH_KEY_PAIR);

$nowYear = (int)date('Y');
$nowMonth = (int)date('n'); // 1..12
$nowDay = (int)date('j');
$currentMonthLabel = date('F Y');
?>

<div class="adm-dashboard-container">
  <!-- Title & Branch Inventory Selector -->
  <div style="display:flex; justify-content:space-between; align-items:flex-end; flex-wrap:wrap; gap:12px; margin-bottom:18px;">
    <div>
      <h1 class="adm-main-title" style="margin-bottom:4px;">Fleet Operations Dashboard</h1>
      <p style="margin:0; font-size:13px; color:#64748b;">Live monitoring of rental operations, scheduling, and hub inventory</p>
    </div>

    <div style="display:flex; align-items:center; gap:8px; flex-wrap:wrap; max-width:100%;">
      <label for="branchSelectFilter" style="font-size:12px; font-weight:700; color:#475569; text-transform:uppercase; letter-spacing:0.02em;">
        <i class="fa-solid fa-location-dot" style="color:#0284c7; margin-right:4px;"></i> Hub Location:
      </label>
      <select id="branchSelectFilter" onchange="window.location.href='dashboard.php?branch=' + this.value + '&period=<?= e($period) ?>'" style="padding:7px 12px; font-size:13px; font-weight:600; color:#0f172a; background:#ffffff; border:1px solid #cbd5e1; border-radius:8px; outline:none; cursor:pointer; max-width:100%;">
        <option value="all" <?= $branchFilter === 0 ? 'selected' : '' ?>>All Hubs / Overall Fleet (<?= $totalAllFleet ?> Units)</option>
        <?php foreach ($allBranches as $b): ?>
          <option value="<?= (int)$b['id'] ?>" <?= $branchFilter === (int)$b['id'] ? 'selected' : '' ?>>
            <?= e($b['name']) ?> (<?= e($b['city']) ?>)
          </option>
        <?php endforeach; ?>
      </select>
    </div>
  </div>

  <!-- Admin Operational KPI Strip (100% Real DB Data: Vehicles & Bookings) -->
  <div class="ds-adm-kpi-grid">
    <a href="<?= $A ?>manage.php<?= $branchFilter > 0 ? '?branch=' . $branchFilter : '' ?>" class="ds-adm-kpi kpi-navy">
      <div class="ds-adm-kpi-lbl">Total Vehicles</div>
      <div class="ds-adm-kpi-num"><?= $totalUnits ?></div>
      <div class="ds-adm-kpi-sub"><?= $selectedBranch ? e($selectedBranch['city']) . ' Hub' : 'Across ' . count($allBranches) . ' hubs' ?></div>
    </a>

    <a href="<?= $A ?>manage.php?status=available<?= $branchFilter > 0 ? '&branch=' . $branchFilter : '' ?>" class="ds-adm-kpi kpi-green">
      <div class="ds-adm-kpi-lbl">Available Vehicles</div>
      <div class="ds-adm-kpi-num"><?= $availUnits ?></div>
      <div class="ds-adm-kpi-sub"><?= $pctAvail ?>% ready to book</div>
    </a>

    <a href="<?= $A ?>maintenance.php<?= $branchFilter > 0 ? '?branch=' . $branchFilter : '' ?>" class="ds-adm-kpi kpi-red">
      <div class="ds-adm-kpi-lbl">Under Maintenance</div>
      <div class="ds-adm-kpi-num"><?= $maintUnits ?></div>
      <div class="ds-adm-kpi-sub"><?= $pctMaint ?>% in service bay</div>
    </a>

    <a href="<?= $A ?>requests.php?tab=pending" class="ds-adm-kpi kpi-amber">
      <div class="ds-adm-kpi-lbl">Pending Bookings</div>
      <div class="ds-adm-kpi-num"><?= $pendingRequests ?></div>
      <div class="ds-adm-kpi-sub">Needs approval review</div>
    </a>

    <a href="<?= $A ?>rentals.php?tab=all" class="ds-adm-kpi">
      <div class="ds-adm-kpi-lbl">Approved Bookings</div>
      <div class="ds-adm-kpi-num"><?= $approvedBookings ?></div>
      <div class="ds-adm-kpi-sub"><?= $rentedUnits ?> en route &middot; <?= $reservedUnits ?> reserved</div>
    </a>

    <a href="<?= $A ?>requests.php?tab=rejected" class="ds-adm-kpi kpi-red">
      <div class="ds-adm-kpi-lbl">Rejected Bookings</div>
      <div class="ds-adm-kpi-num"><?= $rejectedBookings ?></div>
      <div class="ds-adm-kpi-sub">Declined requests</div>
    </a>
  </div>

  <!-- Recent Booking Activity & Recent Notifications Split -->
  <div class="ds-dash-main-split" style="margin-bottom:22px;">
    <div class="ds-panel">
      <div class="ds-panel-head">
        <h2><i class="fa-solid fa-clock-rotate-left" style="color:#0369a1;"></i> Recent Booking Activity</h2>
        <a href="<?= $A ?>rentals.php?tab=all" class="ds-link-sm">All Bookings &rarr;</a>
      </div>
      <div class="tbl-wrap">
        <table class="tbl">
          <thead>
            <tr>
              <th>Reference</th>
              <th>Customer</th>
              <th>Vehicle</th>
              <th>Status</th>
              <th>Action</th>
            </tr>
          </thead>
          <tbody>
            <?php foreach ($recentBookingActivity as $rb): ?>
              <?php
                $rbCust = trim(($rb['first_name'] ?? '') . ' ' . ($rb['last_name'] ?? '')) ?: ($rb['driver_name'] ?? 'Customer');
                $rbVeh  = trim(($rb['brand'] ?: $rb['make']) . ' ' . $rb['model']);
              ?>
              <tr>
                <td>
                  <strong><?= e($rb['reference_code']) ?></strong>
                  <?php if (!empty($rb['is_same_day'])): ?><br><span class="badge b-amber" style="font-size:9.5px;">Same-Day</span><?php endif; ?>
                </td>
                <td><?= e($rbCust) ?></td>
                <td><?= e($rbVeh) ?><br><small class="sub"><?= date('M j', strtotime($rb['pickup_date'])) ?> &ndash; <?= date('M j', strtotime($rb['return_date'])) ?></small></td>
                <td><?= status_badge($rb['status']) ?></td>
                <td>
                  <?php if ($rb['status'] === 'pending'): ?>
                    <a href="<?= $A ?>requests.php?tab=pending" class="btn-b btn-sm">Review</a>
                  <?php else: ?>
                    <a href="<?= $A ?>receipt.php?id=<?= (int)$rb['id'] ?>" class="btn-o btn-sm">Open</a>
                  <?php endif; ?>
                </td>
              </tr>
            <?php endforeach; ?>
            <?php if (empty($recentBookingActivity)): ?>
              <tr><td colspan="5" style="text-align:center; color:#64748b;">No bookings recorded yet.</td></tr>
            <?php endif; ?>
          </tbody>
        </table>
      </div>
    </div>

    <div class="ds-panel">
      <div class="ds-panel-head">
        <h2><i class="fa-regular fa-bell" style="color:#0369a1;"></i> Recent Notifications</h2>
        <a href="<?= $A ?>notifications.php" class="ds-link-sm">All Alerts &rarr;</a>
      </div>
      <?php if (!empty($recentAdminNotifs)): ?>
        <?php foreach ($recentAdminNotifs as $an): ?>
          <?php $anHref = !empty($an['link']) ? (BASE_URL . ltrim($an['link'], '/')) : ($A . 'notifications.php'); ?>
          <a href="<?= e($anHref) ?>" class="ds-notif-item-mini <?= empty($an['is_read']) ? 'is-unread' : '' ?>">
            <div style="flex:1; min-width:0;">
              <div style="font-size:12.5px; font-weight:700; color:#0f172a; margin-bottom:2px;"><?= e($an['title']) ?></div>
              <div style="font-size:11.5px; color:#475569; line-height:1.4; display:-webkit-box; -webkit-line-clamp:2; -webkit-box-orient:vertical; overflow:hidden;"><?= e($an['message']) ?></div>
              <div style="font-size:10.5px; color:#94a3b8; margin-top:4px;"><?= date('M j, Y · g:i A', strtotime($an['created_at'])) ?> PHT</div>
            </div>
          </a>
        <?php endforeach; ?>
      <?php else: ?>
        <div style="text-align:center; padding:24px 12px; color:#64748b; font-size:13px;">No recent admin notifications.</div>
      <?php endif; ?>
    </div>
  </div>

  <style>
    @keyframes dsRankFlash {
      0% { box-shadow: 0 0 0 3px rgba(13, 148, 136, 0.38); transform: translateY(-2px); }
      100% { box-shadow: 0 1px 3px rgba(15, 23, 42, 0.08); transform: translateY(0); }
    }
    .adm-vehicle-card.ds-rank-updated {
      animation: dsRankFlash 1.4s ease-out;
    }
    .ds-live-pill {
      display: inline-flex;
      align-items: center;
      gap: 5px;
      font-size: 11px;
      font-weight: 700;
      color: #0d9488;
      background: #f0fdfa;
      border: 1px solid #99f6e4;
      padding: 3px 9px;
      border-radius: 999px;
    }
    .ds-live-dot {
      width: 6px;
      height: 6px;
      border-radius: 50%;
      background: #0d9488;
      display: inline-block;
    }
    .ds-modal-period-pills {
      display: flex;
      flex-wrap: wrap;
      gap: 6px;
      margin-top: 10px;
    }
    .ds-modal-period-btn {
      background: #ffffff;
      color: #475569;
      border: 1px solid #cbd5e1;
      border-radius: 999px;
      padding: 4px 11px;
      font-size: 11.5px;
      font-weight: 700;
      cursor: pointer;
      transition: all 0.15s ease;
    }
    .ds-modal-period-btn:hover {
      border-color: #0284c7;
      color: #0284c7;
    }
    .ds-modal-period-btn.is-active {
      background: #0f172a;
      border-color: #0f172a;
      color: #ffffff;
    }
  </style>

  <!-- Top 5 Most Rented Vehicles Section -->
  <div class="adm-section-header" style="display:flex; align-items:center; justify-content:space-between; flex-wrap:wrap; gap:10px;">
    <div style="display:flex; align-items:center; gap:8px; flex-wrap:wrap;">
      <span class="adm-title-bar"></span>
      <h2 class="adm-section-title" style="margin:0;">Most Rented Vehicles</h2>
      <button type="button" id="viewAllRankingsBtn" onclick="openRankingsModal()" style="background:#e0f2fe; color:#0369a1; border:1px solid #bae6fd; font-size:11px; font-weight:700; padding:4px 10px; border-radius:6px; cursor:pointer; margin-left:4px; display:inline-flex; align-items:center; gap:4px;">
        <i class="fa-solid fa-list-ol"></i> View All (<span id="viewAllUnitCount"><?= count($allRankedVehicles) ?></span> Units)
      </button>
      <span class="ds-live-pill" id="mostRentedLiveStatus" title="Completed rentals sync automatically when returns are confirmed">
        <span class="ds-live-dot"></span> Live
      </span>
    </div>

    <!-- Real Re-Ranking Rolling Window Dropdown -->
    <div class="adm-rolling-wrap">
      <button type="button" class="adm-badge-rolling" id="btnRollingWindow" aria-haspopup="true" aria-expanded="false" title="Filter and re-rank by completed return date">
        <span id="rollingWindowLabel"><?= e($periodLabels[$period]) ?></span>
        <i class="fa-solid fa-chevron-down" style="font-size:9px;opacity:0.7"></i>
      </button>
      <div class="adm-rolling-dropdown" id="rollingDropdown">
        <?php foreach ($periodLabels as $pKey => $pLbl): ?>
          <a href="dashboard.php?branch=<?= $branchFilter > 0 ? $branchFilter : 'all' ?>&period=<?= e($pKey) ?>" data-period="<?= e($pKey) ?>" class="adm-rolling-opt <?= $period === $pKey ? 'is-active' : '' ?>" style="display:block; text-decoration:none;">
            <?= e($pLbl) ?>
          </a>
        <?php endforeach; ?>
      </div>
    </div>
  </div>

  <div class="adm-top-grid" id="mostRentedGrid">
    <?php if (empty($top5)): ?>
      <div style="grid-column:1 / -1; background:#ffffff; border:1px dashed #cbd5e1; border-radius:12px; padding:24px; text-align:center; color:#64748b; font-size:13px;">
        No vehicles found for the selected fleet filter.
      </div>
    <?php else: ?>
      <?php foreach ($top5 as $v):
        $rankNum = (int)$v['rank'];
        $avail = $v['availability'];
        $periodCount = (int)$v['period_rentals'];
      ?>
        <a href="<?= e($v['manage_url']) ?>" class="adm-vehicle-card" data-vehicle-id="<?= (int)$v['id'] ?>" title="Manage <?= e($v['name']) ?> in fleet catalog">
          <div class="adm-card-media" style="position:relative;">
            <img src="<?= e($v['image_url']) ?>" alt="<?= e($v['name']) ?>" loading="lazy">
            <span style="position:absolute; top:8px; left:8px; background:rgba(15,23,42,0.85); color:#ffffff; font-size:10px; font-weight:800; padding:2px 7px; border-radius:6px; backdrop-filter:blur(4px);">
              #<?= $rankNum ?> Top
            </span>
            <span style="position:absolute; top:8px; right:8px; background:<?= e($avail['card_bg']) ?>; color:#ffffff; font-size:9.5px; font-weight:700; padding:2px 6px; border-radius:6px; text-transform:uppercase;">
              <?= e($avail['label']) ?>
            </span>
          </div>
          <div class="adm-card-body">
            <h3 class="adm-vehicle-name"><?= e($v['name']) ?></h3>
            <p class="adm-vehicle-spec"><?= e($v['spec']) ?></p>
            <div class="adm-rate-pill">
              <span class="adm-rate-lbl">Completed</span>
              <span class="adm-rate-val">
                <b class="adm-rate-number"><?= $periodCount ?></b>
                <small>rental<?= $periodCount === 1 ? '' : 's' ?></small>
              </span>
            </div>
          </div>
        </a>
      <?php endforeach; ?>
    <?php endif; ?>
  </div>

  <!-- Bottom Operations Section: 2 Columns -->
  <div class="adm-bottom-grid">
    <!-- Left Column: Live Needs Attention -->
    <div class="adm-panel-card adm-attention-panel">
      <div class="adm-card-header">
        <div class="adm-card-title-group">
          <span class="adm-dot-indicator"></span>
          <h2 class="adm-card-title">Needs Attention</h2>
        </div>
        <a href="<?= $A ?>requests.php" class="adm-card-action-link" title="Open fleet approval tasks">View All Tasks</a>
      </div>
      <p class="adm-card-subtitle">Live operational items requiring action across reservations, returns, maintenance, and inquiries</p>

      <div class="adm-attn-list">
        <?php if (empty($attnItems)): ?>
          <div class="adm-attn-item" style="background:#f8fafc; border:1px dashed #cbd5e1; border-radius:10px; padding:16px;">
            <div class="adm-attn-icon" style="background:#dcfce7; color:#15803d;">
              <i class="fa-solid fa-circle-check"></i>
            </div>
            <div class="adm-attn-content">
              <div class="adm-attn-subject-row">
                <span class="adm-attn-subject" style="color:#166534;">All Caught Up</span>
              </div>
              <p class="adm-attn-details">No pending approvals, unsettled returns, maintenance alerts, or open inquiries right now.</p>
            </div>
          </div>
        <?php else: ?>
          <?php foreach ($attnItems as $it): ?>
            <div class="adm-attn-item">
              <div class="adm-attn-icon <?= e($it['icon_cls']) ?>">
                <i class="fa-solid <?= e($it['icon']) ?>"></i>
              </div>
              <div class="adm-attn-content">
                <div class="adm-attn-subject-row">
                  <span class="adm-attn-subject"><?= e($it['subject']) ?></span>
                  <span class="adm-attn-tag <?= e($it['tag_cls']) ?>"><?= e($it['tag']) ?></span>
                </div>
                <p class="adm-attn-details"><?= e($it['details']) ?></p>
              </div>
              <a href="<?= e($it['url']) ?>" class="adm-action-btn <?= e($it['btn_cls']) ?>"><?= e($it['btn_text']) ?></a>
            </div>
          <?php endforeach; ?>
        <?php endif; ?>
      </div>
    </div>

    <!-- Right Column: Dispatch Calendar + Fleet Distribution -->
    <div class="adm-side-stack">
      <!-- Card 1: Dispatch Calendar (100% live DB counts & dynamic months) -->
      <div class="adm-panel-card adm-calendar-panel">
        <div class="adm-card-header">
          <div class="adm-card-title-group">
            <i class="fa-regular fa-calendar-days adm-cal-header-icon"></i>
            <h2 class="adm-card-title">Dispatch Calendar</h2>
          </div>

          <div class="adm-month-nav-wrap">
            <button type="button" class="adm-month-arrow-btn" id="btnCalPrevMonth" title="Previous month" aria-label="Previous month">
              <i class="fa-solid fa-chevron-left"></i>
            </button>
            <div class="adm-month-dropdown-wrap">
              <button type="button" class="adm-cal-month-badge" id="btnMonthToggle" aria-haspopup="true" aria-expanded="false">
                <span id="lblCalendarMonth"><?= e($currentMonthLabel) ?></span>
                <i class="fa-solid fa-chevron-down" style="font-size:9px;margin-left:4px;opacity:0.8"></i>
              </button>
              <div class="adm-month-dropdown" id="monthDropdownMenu"></div>
            </div>
            <button type="button" class="adm-month-arrow-btn" id="btnCalNextMonth" title="Next month" aria-label="Next month">
              <i class="fa-solid fa-chevron-right"></i>
            </button>
            <button type="button" class="adm-cal-today-badge" id="btnJumpToday" title="Jump back to today" style="display:none">Today</button>
          </div>
        </div>

        <div class="adm-cal-grid" id="calendarDaysGrid"></div>

        <div class="adm-cal-footer-stats">
          <a href="<?= $A ?>rentals.php?tab=reserved" class="adm-cal-stat-item" title="View Pickups queue">
            <span class="adm-stat-dot adm-dot-blue"></span>
            <span id="calPickupsCount">0 Pickups Today</span>
          </a>
          <a href="<?= $A ?>rentals.php?tab=en_route" class="adm-cal-stat-item" title="View Returns queue">
            <span class="adm-stat-dot adm-dot-teal"></span>
            <span id="calReturnsCount">0 Returns Today</span>
          </a>
        </div>
      </div>

      <!-- Card 2: Fleet Distribution Status -->
      <div class="adm-panel-card adm-dist-panel">
        <div class="adm-card-header">
          <div class="adm-card-title-group">
            <i class="fa-solid fa-chart-pie adm-dist-header-icon"></i>
            <h2 class="adm-card-title">Fleet Distribution Status</h2>
          </div>
          <a href="<?= $A ?>manage.php<?= $branchFilter > 0 ? '?branch=' . $branchFilter : '' ?>" class="adm-dist-total-units"><?= $totalUnits ?> Units</a>
        </div>

        <div class="adm-dist-layout">
          <a href="<?= $A ?>manage.php<?= $branchFilter > 0 ? '?branch=' . $branchFilter : '' ?>" class="adm-dist-donut-box" title="View vehicle inventory in Fleet Management">
            <svg viewBox="0 0 100 100" class="adm-donut-svg">
              <circle cx="50" cy="50" r="38" fill="transparent" stroke="#0a9682" stroke-width="14" stroke-dasharray="<?= $dashAvail ?> 239" stroke-dashoffset="0" />
              <circle cx="50" cy="50" r="38" fill="transparent" stroke="#0064a0" stroke-width="14" stroke-dasharray="<?= $dashRented ?> 239" stroke-dashoffset="-<?= $dashAvail ?>" />
              <circle cx="50" cy="50" r="38" fill="transparent" stroke="#be1e1e" stroke-width="14" stroke-dasharray="<?= $dashMaint ?> 239" stroke-dashoffset="-<?= $dashAvail + $dashRented ?>" />
              <circle cx="50" cy="50" r="38" fill="transparent" stroke="#8392a5" stroke-width="14" stroke-dasharray="<?= $dashRes ?> 239" stroke-dashoffset="-<?= $dashAvail + $dashRented + $dashMaint ?>" />
            </svg>
            <div class="adm-donut-overlay">
              <span class="adm-donut-count"><?= $totalUnits ?></span>
              <span class="adm-donut-label">Vehicles</span>
            </div>
          </a>

          <div class="adm-dist-legend">
            <a href="<?= $A ?>manage.php?status=available<?= $branchFilter > 0 ? '&branch=' . $branchFilter : '' ?>" class="adm-legend-item">
              <span class="adm-legend-left"><span class="adm-legend-dot" style="background:#0a9682"></span> Available Units</span>
              <span class="adm-legend-pct adm-pct-teal"><?= $pctAvail ?>% (<?= $availUnits ?>)</span>
            </a>
            <a href="<?= $A ?>rentals.php?tab=en_route" class="adm-legend-item">
              <span class="adm-legend-left"><span class="adm-legend-dot" style="background:#0064a0"></span> Rented / En Route</span>
              <span class="adm-legend-pct adm-pct-blue"><?= $pctRented ?>% (<?= $rentedUnits ?>)</span>
            </a>
            <a href="<?= $A ?>manage.php?status=maintenance<?= $branchFilter > 0 ? '&branch=' . $branchFilter : '' ?>" class="adm-legend-item">
              <span class="adm-legend-left"><span class="adm-legend-dot" style="background:#be1e1e"></span> Maintenance</span>
              <span class="adm-legend-pct adm-pct-red"><?= $pctMaint ?>% (<?= $maintUnits ?>)</span>
            </a>
            <a href="<?= $A ?>rentals.php?tab=reserved" class="adm-legend-item">
              <span class="adm-legend-left"><span class="adm-legend-dot" style="background:#8392a5"></span> Reserved</span>
              <span class="adm-legend-pct adm-pct-grey"><?= $pctRes ?>% (<?= $reservedUnits ?>)</span>
            </a>
          </div>
        </div>
      </div>
    </div>
  </div>
</div>

<!-- Modal: View All Most Rented Vehicles -->
<div id="rankingsModal" style="display:none; position:fixed; inset:0; background:rgba(15,23,42,0.6); z-index:9999; align-items:center; justify-content:center; padding:20px; backdrop-filter:blur(3px);">
  <div style="background:#ffffff; width:100%; max-width:900px; max-height:86vh; border-radius:16px; box-shadow:0 20px 40px rgba(0,0,0,0.25); display:flex; flex-direction:column; overflow:hidden;">
    <div style="padding:18px 24px; border-bottom:1px solid #e2e8f0; display:flex; justify-content:space-between; align-items:flex-start; gap:12px; background:#f8fafc;">
      <div>
        <h3 id="rankingsModalTitle" style="margin:0; font-size:18px; font-weight:800; color:#0f172a;">Fleet Rental Rankings (<?= count($allRankedVehicles) ?> Vehicles &middot; <?= e($periodLabels[$period]) ?>)</h3>
        <p style="margin:4px 0 0; font-size:12px; color:#64748b;">Ranked by completed customer rentals filtered by actual return/settlement date</p>
        <div class="ds-modal-period-pills" id="modalPeriodPills">
          <?php foreach ($periodLabels as $pKey => $pLbl): ?>
            <button type="button" class="ds-modal-period-btn <?= $period === $pKey ? 'is-active' : '' ?>" data-period="<?= e($pKey) ?>"><?= e($pLbl) ?></button>
          <?php endforeach; ?>
        </div>
      </div>
      <button type="button" onclick="closeRankingsModal()" aria-label="Close modal" style="background:transparent; border:none; font-size:20px; color:#64748b; cursor:pointer; padding:4px 8px;">&times;</button>
    </div>

    <div style="overflow:auto; padding:16px 24px; flex:1;">
      <table style="width:100%; border-collapse:collapse; font-size:13px;">
        <thead>
          <tr style="border-bottom:2px solid #e2e8f0; text-align:left; color:#64748b; font-size:11px; text-transform:uppercase;">
            <th style="padding:8px 10px;">Rank</th>
            <th style="padding:8px 10px;">Vehicle</th>
            <th style="padding:8px 10px;">Hub Branch</th>
            <th style="padding:8px 10px; text-align:center;">Completed Rentals</th>
            <th style="padding:8px 10px;">Availability</th>
            <th style="padding:8px 10px; text-align:right;">Daily Tariff</th>
            <th style="padding:8px 10px; text-align:center;">Action</th>
          </tr>
        </thead>
        <tbody id="rankingsModalBody">
          <?php if (empty($allRankedVehicles)): ?>
            <tr>
              <td colspan="7" style="padding:24px; text-align:center; color:#64748b;">No vehicles found for the selected fleet filter.</td>
            </tr>
          <?php else: ?>
            <?php foreach ($allRankedVehicles as $rv):
              $rankNum = (int)$rv['rank'];
              $avail = $rv['availability'];
              $pCnt = (int)$rv['period_rentals'];
              $allCnt = (int)$rv['rentals_all'];
            ?>
              <tr style="border-bottom:1px solid #f1f5f9;">
                <td style="padding:10px; font-weight:800; color:<?= $rankNum <= 3 ? '#0284c7' : '#64748b' ?>;">#<?= $rankNum ?></td>
                <td style="padding:10px;">
                  <div style="display:flex; align-items:center; gap:10px;">
                    <img src="<?= e($rv['image_url']) ?>" alt="<?= e($rv['name']) ?>" style="width:46px; height:32px; object-fit:cover; border-radius:6px; background:#f1f5f9;">
                    <div>
                      <div style="font-weight:700; color:#0f172a;"><?= e($rv['name']) ?></div>
                      <div style="font-size:11px; color:#64748b;"><?= e($rv['category']) ?> &middot; <?= e($rv['plate_number']) ?></div>
                    </div>
                  </div>
                </td>
                <td style="padding:10px; font-size:12px; color:#475569;"><?= e($rv['branch_name']) ?></td>
                <td style="padding:10px; text-align:center;">
                  <span style="display:inline-block; background:#f1f5f9; padding:3px 10px; border-radius:12px; font-weight:800; color:#0f172a;">
                    <?= $pCnt ?>
                  </span>
                  <?php if ($period !== 'all' && $allCnt !== $pCnt): ?>
                    <div style="font-size:10.5px; color:#64748b; margin-top:2px;"><?= $allCnt ?> all-time</div>
                  <?php endif; ?>
                </td>
                <td style="padding:10px;">
                  <span style="font-size:11px; font-weight:700; padding:2px 8px; border-radius:4px; text-transform:uppercase; background:<?= e($avail['pill_bg']) ?>; color:<?= e($avail['pill_color']) ?>;">
                    <?= e($avail['label']) ?>
                  </span>
                </td>
                <td style="padding:10px; text-align:right; font-weight:700; color:#0f172a;">₱<?= number_format($rv['daily_rate'], 0) ?></td>
                <td style="padding:10px; text-align:center;">
                  <a href="<?= e($rv['edit_url']) ?>" style="display:inline-block; padding:4px 10px; background:#f1f5f9; color:#0284c7; text-decoration:none; border-radius:6px; font-size:11px; font-weight:700;">Manage</a>
                </td>
              </tr>
            <?php endforeach; ?>
          <?php endif; ?>
        </tbody>
      </table>
    </div>
    <div style="padding:12px 24px; border-top:1px solid #e2e8f0; background:#f8fafc; text-align:right;">
      <button type="button" onclick="closeRankingsModal()" style="padding:6px 16px; background:#0f172a; color:#ffffff; border:none; border-radius:6px; font-size:12px; font-weight:700; cursor:pointer;">Close</button>
    </div>
  </div>
</div>

<script>
function openRankingsModal() {
  const m = document.getElementById('rankingsModal');
  if (m) m.style.display = 'flex';
}
function closeRankingsModal() {
  const m = document.getElementById('rankingsModal');
  if (m) m.style.display = 'none';
}

document.addEventListener('DOMContentLoaded', function() {
  const btnRolling = document.getElementById('btnRollingWindow');
  const rollingDropdown = document.getElementById('rollingDropdown');
  const rollingLabel = document.getElementById('rollingWindowLabel');
  const mostRentedGrid = document.getElementById('mostRentedGrid');
  const rankingsModal = document.getElementById('rankingsModal');
  const rankingsModalTitle = document.getElementById('rankingsModalTitle');
  const rankingsModalBody = document.getElementById('rankingsModalBody');
  const viewAllUnitCount = document.getElementById('viewAllUnitCount');
  const liveStatusPill = document.getElementById('mostRentedLiveStatus');
  const monthDropdown = document.getElementById('monthDropdownMenu');

  let currentPeriod = <?= json_encode($period) ?>;
  const currentBranch = <?= (int)$branchFilter ?>;
  let currentFingerprint = <?= json_encode($mostRentedData['fingerprint']) ?>;
  let prevCountsMap = {};
  <?php foreach ($allRankedVehicles as $rv): ?>
  prevCountsMap[<?= (int)$rv['id'] ?>] = <?= (int)$rv['period_rentals'] ?>;
  <?php endforeach; ?>
  const apiUrlBase = <?= json_encode(BASE_URL . 'admin/most_rented_api.php') ?>;
  let fetchInFlight = false;

  function escapeHtml(str) {
    return String(str == null ? '' : str)
      .replace(/&/g, '&amp;')
      .replace(/</g, '&lt;')
      .replace(/>/g, '&gt;')
      .replace(/"/g, '&quot;')
      .replace(/'/g, '&#39;');
  }

  function renderTop5Cards(items, changedIds) {
    if (!mostRentedGrid) return;
    if (!items || !items.length) {
      mostRentedGrid.innerHTML = '<div style="grid-column:1 / -1; background:#ffffff; border:1px dashed #cbd5e1; border-radius:12px; padding:24px; text-align:center; color:#64748b; font-size:13px;">No vehicles found for the selected fleet filter.</div>';
      return;
    }
    mostRentedGrid.innerHTML = items.map(function(v) {
      const cnt = Number(v.period_rentals) || 0;
      const avail = v.availability || { card_bg: '#0d9488', label: 'Available' };
      const flashCls = changedIds && changedIds[v.id] ? ' ds-rank-updated' : '';
      return '<a href="' + escapeHtml(v.manage_url) + '" class="adm-vehicle-card' + flashCls + '" data-vehicle-id="' + Number(v.id) + '" title="Manage ' + escapeHtml(v.name) + ' in fleet catalog">' +
        '<div class="adm-card-media" style="position:relative;">' +
          '<img src="' + escapeHtml(v.image_url) + '" alt="' + escapeHtml(v.name) + '" loading="lazy">' +
          '<span style="position:absolute; top:8px; left:8px; background:rgba(15,23,42,0.85); color:#ffffff; font-size:10px; font-weight:800; padding:2px 7px; border-radius:6px; backdrop-filter:blur(4px);">#' + Number(v.rank) + ' Top</span>' +
          '<span style="position:absolute; top:8px; right:8px; background:' + escapeHtml(avail.card_bg) + '; color:#ffffff; font-size:9.5px; font-weight:700; padding:2px 6px; border-radius:6px; text-transform:uppercase;">' + escapeHtml(avail.label) + '</span>' +
        '</div>' +
        '<div class="adm-card-body">' +
          '<h3 class="adm-vehicle-name">' + escapeHtml(v.name) + '</h3>' +
          '<p class="adm-vehicle-spec">' + escapeHtml(v.spec) + '</p>' +
          '<div class="adm-rate-pill">' +
            '<span class="adm-rate-lbl">Completed</span>' +
            '<span class="adm-rate-val">' +
              '<b class="adm-rate-number">' + cnt + '</b>' +
              '<small>rental' + (cnt === 1 ? '' : 's') + '</small>' +
            '</span>' +
          '</div>' +
        '</div>' +
      '</a>';
    }).join('');
  }

  function renderRankingsModalTable(items, period, periodLabel, totalUnits) {
    if (viewAllUnitCount) viewAllUnitCount.textContent = String(totalUnits || 0);
    if (rankingsModalTitle) {
      rankingsModalTitle.textContent = 'Fleet Rental Rankings (' + (totalUnits || 0) + ' Vehicles \u00b7 ' + (periodLabel || '') + ')';
    }
    if (!rankingsModalBody) return;
    if (!items || !items.length) {
      rankingsModalBody.innerHTML = '<tr><td colspan="7" style="padding:24px; text-align:center; color:#64748b;">No vehicles found for the selected fleet filter.</td></tr>';
      return;
    }
    rankingsModalBody.innerHTML = items.map(function(rv) {
      const rankNum = Number(rv.rank) || 0;
      const pCnt = Number(rv.period_rentals) || 0;
      const allCnt = Number(rv.rentals_all) || 0;
      const avail = rv.availability || { pill_bg: '#ccfbf1', pill_color: '#0d9488', label: 'Available' };
      const allSub = (period !== 'all' && allCnt !== pCnt)
        ? '<div style="font-size:10.5px; color:#64748b; margin-top:2px;">' + allCnt + ' all-time</div>'
        : '';
      const tariff = Number(rv.daily_rate || 0).toLocaleString('en-US', { maximumFractionDigits: 0 });
      return '<tr style="border-bottom:1px solid #f1f5f9;">' +
        '<td style="padding:10px; font-weight:800; color:' + (rankNum <= 3 ? '#0284c7' : '#64748b') + ';">#' + rankNum + '</td>' +
        '<td style="padding:10px;">' +
          '<div style="display:flex; align-items:center; gap:10px;">' +
            '<img src="' + escapeHtml(rv.image_url) + '" alt="' + escapeHtml(rv.name) + '" style="width:46px; height:32px; object-fit:cover; border-radius:6px; background:#f1f5f9;">' +
            '<div>' +
              '<div style="font-weight:700; color:#0f172a;">' + escapeHtml(rv.name) + '</div>' +
              '<div style="font-size:11px; color:#64748b;">' + escapeHtml(rv.category) + ' &middot; ' + escapeHtml(rv.plate_number) + '</div>' +
            '</div>' +
          '</div>' +
        '</td>' +
        '<td style="padding:10px; font-size:12px; color:#475569;">' + escapeHtml(rv.branch_name) + '</td>' +
        '<td style="padding:10px; text-align:center;">' +
          '<span style="display:inline-block; background:#f1f5f9; padding:3px 10px; border-radius:12px; font-weight:800; color:#0f172a;">' + pCnt + '</span>' +
          allSub +
        '</td>' +
        '<td style="padding:10px;">' +
          '<span style="font-size:11px; font-weight:700; padding:2px 8px; border-radius:4px; text-transform:uppercase; background:' + escapeHtml(avail.pill_bg) + '; color:' + escapeHtml(avail.pill_color) + ';">' + escapeHtml(avail.label) + '</span>' +
        '</td>' +
        '<td style="padding:10px; text-align:right; font-weight:700; color:#0f172a;">\u20b1' + tariff + '</td>' +
        '<td style="padding:10px; text-align:center;">' +
          '<a href="' + escapeHtml(rv.edit_url) + '" style="display:inline-block; padding:4px 10px; background:#f1f5f9; color:#0284c7; text-decoration:none; border-radius:6px; font-size:11px; font-weight:700;">Manage</a>' +
        '</td>' +
      '</tr>';
    }).join('');
  }

  function syncPeriodSelectors(activePeriod, periodLabel) {
    if (rollingLabel && periodLabel) rollingLabel.textContent = periodLabel;
    document.querySelectorAll('#rollingDropdown .adm-rolling-opt[data-period]').forEach(function(opt) {
      opt.classList.toggle('is-active', opt.getAttribute('data-period') === activePeriod);
    });
    document.querySelectorAll('#modalPeriodPills .ds-modal-period-btn[data-period]').forEach(function(btn) {
      btn.classList.toggle('is-active', btn.getAttribute('data-period') === activePeriod);
    });
  }

  function fetchMostRentedVehicles(periodOverride, highlightChanges) {
    if (fetchInFlight && !periodOverride) return;
    const targetPeriod = periodOverride || currentPeriod;
    const periodChanged = targetPeriod !== currentPeriod;
    fetchInFlight = true;
    const url = apiUrlBase + '?period=' + encodeURIComponent(targetPeriod) + '&branch=' + encodeURIComponent(currentBranch) + '&_=' + Date.now();
    fetch(url, { cache: 'no-store', credentials: 'same-origin' })
      .then(function(r) { return r.ok ? r.json() : null; })
      .then(function(data) {
        if (!data || !data.ok) return;
        const shouldRender = periodChanged || (data.fingerprint !== currentFingerprint);
        currentPeriod = data.period || targetPeriod;
        syncPeriodSelectors(currentPeriod, data.period_label);
        if (periodChanged && window.history && window.history.replaceState) {
          const params = new URLSearchParams(window.location.search);
          params.set('period', currentPeriod);
          window.history.replaceState(null, '', window.location.pathname + '?' + params.toString());
        }
        if (shouldRender) {
          const changedIds = {};
          const nextMap = {};
          (data.all_ranked || []).forEach(function(item) {
            nextMap[item.id] = Number(item.period_rentals) || 0;
            if (highlightChanges && !periodChanged && prevCountsMap[item.id] !== undefined && prevCountsMap[item.id] !== nextMap[item.id]) {
              changedIds[item.id] = true;
            }
          });
          prevCountsMap = nextMap;
          currentFingerprint = data.fingerprint || '';
          renderTop5Cards(data.top5 || [], changedIds);
          renderRankingsModalTable(data.all_ranked || [], currentPeriod, data.period_label, data.total_units || 0);
        }
        if (liveStatusPill) {
          const now = new Date();
          liveStatusPill.title = 'Last synced at ' + now.toLocaleTimeString();
        }
      })
      .catch(function() {})
      .finally(function() {
        fetchInFlight = false;
      });
  }

  // Coordinate with admin_footer.php live polling so Most Rented Vehicles refreshes without full reload
  window.dsOnLiveStateChange = function() {
    fetchMostRentedVehicles(null, true);
    return true;
  };

  if (btnRolling && rollingDropdown) {
    btnRolling.addEventListener('click', function(e) {
      e.stopPropagation();
      const isOpen = rollingDropdown.classList.contains('is-open');
      rollingDropdown.classList.toggle('is-open', !isOpen);
      btnRolling.setAttribute('aria-expanded', !isOpen);
      if (monthDropdown) monthDropdown.classList.remove('is-open');
    });

    rollingDropdown.querySelectorAll('.adm-rolling-opt[data-period]').forEach(function(opt) {
      opt.addEventListener('click', function(e) {
        e.preventDefault();
        const p = opt.getAttribute('data-period') || '30d';
        rollingDropdown.classList.remove('is-open');
        btnRolling.setAttribute('aria-expanded', 'false');
        fetchMostRentedVehicles(p, false);
      });
    });
  }

  document.querySelectorAll('#modalPeriodPills .ds-modal-period-btn[data-period]').forEach(function(btn) {
    btn.addEventListener('click', function() {
      const p = btn.getAttribute('data-period') || '30d';
      fetchMostRentedVehicles(p, false);
    });
  });

  if (rankingsModal) {
    rankingsModal.addEventListener('click', function(e) {
      if (e.target === rankingsModal) closeRankingsModal();
    });
    document.addEventListener('keydown', function(e) {
      if (e.key === 'Escape' && rankingsModal.style.display === 'flex') {
        closeRankingsModal();
      }
    });
  }

  // Dedicated real-time polling + tab focus sync
  setInterval(function() {
    if (document.visibilityState === 'visible') {
      fetchMostRentedVehicles(null, true);
    }
  }, 5000);

  document.addEventListener('visibilitychange', function() {
    if (document.visibilityState === 'visible') {
      fetchMostRentedVehicles(null, true);
    }
  });
  window.addEventListener('focus', function() {
    fetchMostRentedVehicles(null, true);
  });

  // DYNAMIC DISPATCH CALENDAR (100% Real DB Counts + Dynamic Months Around Today)
  const todayYear = <?= $nowYear ?>;
  const todayMonth = <?= $nowMonth - 1 ?>;
  const todayDay = <?= $nowDay ?>;

  let viewYear = todayYear;
  let viewMonth = todayMonth;
  let selectedYear = todayYear;
  let selectedMonth = todayMonth;
  let selectedDay = todayDay;

  const monthNames = ['January', 'February', 'March', 'April', 'May', 'June', 'July', 'August', 'September', 'October', 'November', 'December'];
  const shortMonths = ['Jan', 'Feb', 'Mar', 'Apr', 'May', 'Jun', 'Jul', 'Aug', 'Sep', 'Oct', 'Nov', 'Dec'];

  const dbPickups = <?= json_encode($pickupCounts) ?>;
  const dbReturns = <?= json_encode($returnCounts) ?>;

  const calGrid = document.getElementById('calendarDaysGrid');
  const monthLabel = document.getElementById('lblCalendarMonth');
  const monthBtn = document.getElementById('btnMonthToggle');
  const prevMonthBtn = document.getElementById('btnCalPrevMonth');
  const nextMonthBtn = document.getElementById('btnCalNextMonth');
  const jumpTodayBtn = document.getElementById('btnJumpToday');
  const pickupsCountEl = document.getElementById('calPickupsCount');
  const returnsCountEl = document.getElementById('calReturnsCount');

  // Build month choices dynamically around current date (-5 months to +2 months)
  const monthChoices = [];
  for (let offset = 2; offset >= -5; offset--) {
    const dt = new Date(todayYear, todayMonth + offset, 1);
    const tag = offset === 0 ? 'Current' : (offset > 0 ? 'Upcoming' : 'Previous');
    monthChoices.push({ y: dt.getFullYear(), m: dt.getMonth(), label: monthNames[dt.getMonth()] + ' ' + dt.getFullYear(), tag: tag });
  }

  function populateMonthDropdown() {
    if (!monthDropdown) return;
    monthDropdown.innerHTML = '';

    const h1 = document.createElement('div');
    h1.className = 'adm-month-dropdown-header';
    h1.textContent = 'Select Month / Date Period';
    monthDropdown.appendChild(h1);

    monthChoices.forEach(function(mc) {
      const opt = document.createElement('button');
      opt.type = 'button';
      opt.className = 'adm-month-opt' + (mc.y === viewYear && mc.m === viewMonth ? ' is-active' : '');
      opt.innerHTML = '<span>' + mc.label + '</span>' + (mc.tag ? '<span class="adm-month-opt-tag">' + mc.tag + '</span>' : '');
      opt.addEventListener('click', function(e) {
        e.stopPropagation();
        viewYear = mc.y;
        viewMonth = mc.m;
        selectedYear = viewYear;
        selectedMonth = viewMonth;
        selectedDay = (viewYear === todayYear && viewMonth === todayMonth) ? todayDay : 1;
        renderCalendar(viewYear, viewMonth);
        updateCounters(selectedYear, selectedMonth, selectedDay);
        monthDropdown.classList.remove('is-open');
        if (monthBtn) monthBtn.setAttribute('aria-expanded', 'false');
      });
      monthDropdown.appendChild(opt);
    });
  }

  function updateCounters(y, m, d) {
    const mm = String(m + 1).padStart(2, '0');
    const dd = String(d).padStart(2, '0');
    const dateKey = y + '-' + mm + '-' + dd;
    const shortM = shortMonths[m];

    const isToday = (y === todayYear && m === todayMonth && d === todayDay);
    const tomorrowDt = new Date(todayYear, todayMonth, todayDay + 1);
    const isTomorrow = (y === tomorrowDt.getFullYear() && m === tomorrowDt.getMonth() && d === tomorrowDt.getDate());
    const isPast = new Date(y, m, d) < new Date(todayYear, todayMonth, todayDay);

    const pickups = parseInt(dbPickups[dateKey] || 0, 10);
    const returns = parseInt(dbReturns[dateKey] || 0, 10);
    const pWord = pickups === 1 ? 'Pickup' : 'Pickups';
    const rWord = returns === 1 ? 'Return' : 'Returns';

    if (isToday) {
      if (pickupsCountEl) pickupsCountEl.textContent = pickups + ' ' + pWord + ' Today';
      if (returnsCountEl) returnsCountEl.textContent = returns + ' ' + rWord + ' Today';
    } else if (isTomorrow) {
      if (pickupsCountEl) pickupsCountEl.textContent = pickups + ' ' + pWord + ' Tomorrow';
      if (returnsCountEl) returnsCountEl.textContent = returns + ' ' + rWord + ' Tomorrow';
    } else if (isPast) {
      if (pickupsCountEl) pickupsCountEl.textContent = pickups + ' ' + pWord + ' on ' + shortM + ' ' + d;
      if (returnsCountEl) returnsCountEl.textContent = returns + ' ' + rWord + ' on ' + shortM + ' ' + d;
    } else {
      if (pickupsCountEl) pickupsCountEl.textContent = pickups + ' ' + pWord + ' on ' + shortM + ' ' + d;
      if (returnsCountEl) returnsCountEl.textContent = returns + ' ' + rWord + ' on ' + shortM + ' ' + d;
    }

    if (jumpTodayBtn) {
      jumpTodayBtn.style.display = isToday ? 'none' : 'inline-flex';
    }
  }

  function renderCalendar(y, m) {
    if (!calGrid) return;
    calGrid.innerHTML = '';
    if (monthLabel) monthLabel.textContent = monthNames[m] + ' ' + y;

    ['Su', 'Mo', 'Tu', 'We', 'Th', 'Fr', 'Sa'].forEach(function(wd) {
      const wEl = document.createElement('div');
      wEl.className = 'adm-cal-weekday';
      wEl.textContent = wd;
      calGrid.appendChild(wEl);
    });

    const firstDayIndex = new Date(y, m, 1).getDay();
    const daysInMonth = new Date(y, m + 1, 0).getDate();
    const prevDaysInMonth = new Date(y, m, 0).getDate();

    for (let i = firstDayIndex - 1; i >= 0; i--) {
      const prevD = prevDaysInMonth - i;
      const prevBtn = document.createElement('button');
      prevBtn.type = 'button';
      prevBtn.className = 'adm-cal-cell is-prev';
      prevBtn.textContent = prevD;
      prevBtn.addEventListener('click', function() {
        changeMonth(-1, prevD);
      });
      calGrid.appendChild(prevBtn);
    }

    for (let d = 1; d <= daysInMonth; d++) {
      const dayBtn = document.createElement('button');
      dayBtn.type = 'button';
      dayBtn.className = 'adm-cal-cell';
      dayBtn.textContent = d;
      dayBtn.setAttribute('data-day', d);

      const dateKey = y + '-' + String(m + 1).padStart(2, '0') + '-' + String(d).padStart(2, '0');
      const hasActivity = (dbPickups[dateKey] > 0) || (dbReturns[dateKey] > 0);
      const isSelected = (y === selectedYear && m === selectedMonth && d === selectedDay);

      if (isSelected) {
        dayBtn.classList.add('is-active-solid');
      } else if (hasActivity) {
        dayBtn.classList.add('is-active-sky');
      }

      dayBtn.addEventListener('click', function() {
        selectedYear = y;
        selectedMonth = m;
        selectedDay = d;
        renderCalendar(viewYear, viewMonth);
        updateCounters(y, m, d);
      });
      calGrid.appendChild(dayBtn);
    }

    populateMonthDropdown();
  }

  function changeMonth(delta, pickDay) {
    viewMonth += delta;
    if (viewMonth < 0) { viewMonth = 11; viewYear -= 1; }
    else if (viewMonth > 11) { viewMonth = 0; viewYear += 1; }
    selectedYear = viewYear;
    selectedMonth = viewMonth;
    selectedDay = pickDay || ((viewYear === todayYear && viewMonth === todayMonth) ? todayDay : 1);
    renderCalendar(viewYear, viewMonth);
    updateCounters(selectedYear, selectedMonth, selectedDay);
  }

  if (prevMonthBtn) prevMonthBtn.addEventListener('click', function(e) { e.stopPropagation(); changeMonth(-1); });
  if (nextMonthBtn) nextMonthBtn.addEventListener('click', function(e) { e.stopPropagation(); changeMonth(1); });

  if (jumpTodayBtn) {
    jumpTodayBtn.addEventListener('click', function(e) {
      e.stopPropagation();
      viewYear = todayYear; viewMonth = todayMonth;
      selectedYear = todayYear; selectedMonth = todayMonth; selectedDay = todayDay;
      renderCalendar(viewYear, viewMonth);
      updateCounters(selectedYear, selectedMonth, selectedDay);
    });
  }

  if (monthBtn && monthDropdown) {
    monthBtn.addEventListener('click', function(e) {
      e.stopPropagation();
      const isOpen = monthDropdown.classList.contains('is-open');
      monthDropdown.classList.toggle('is-open', !isOpen);
      monthBtn.setAttribute('aria-expanded', !isOpen);
      if (rollingDropdown) rollingDropdown.classList.remove('is-open');
    });
  }

  document.addEventListener('click', function(e) {
    if (monthDropdown && !monthDropdown.contains(e.target) && e.target !== monthBtn) {
      monthDropdown.classList.remove('is-open');
      if (monthBtn) monthBtn.setAttribute('aria-expanded', 'false');
    }
    if (rollingDropdown && !rollingDropdown.contains(e.target) && e.target !== btnRolling) {
      rollingDropdown.classList.remove('is-open');
      if (btnRolling) btnRolling.setAttribute('aria-expanded', 'false');
    }
  });

  renderCalendar(viewYear, viewMonth);
  updateCounters(selectedYear, selectedMonth, selectedDay);
});
</script>

<?php require_once __DIR__ . '/../includes/admin_footer.php'; ?>
