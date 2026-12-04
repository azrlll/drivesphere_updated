<?php
$pageTitle = 'Inspections & Damage Reports Console';
$nav = 'rentals';
require_once __DIR__ . '/../includes/admin_header.php';

$statusOpts = get_damage_report_status_options();
$respOpts = get_damage_responsibility_options();
$dmgStatusFilter = trim((string)($_GET['dmg_status'] ?? 'all'));
$inspTypeFilter = trim((string)($_GET['insp_type'] ?? 'all'));
$vehicleFilter = (int)($_GET['vehicle_id'] ?? 0);

// Fetch damage reports
$dWhere = ["1=1"];
$dArgs = [];
if ($dmgStatusFilter !== 'all' && isset($statusOpts[$dmgStatusFilter])) {
    $dWhere[] = "dr.status = ?";
    $dArgs[] = $dmgStatusFilter;
}
if ($vehicleFilter > 0) {
    $dWhere[] = "dr.vehicle_id = ?";
    $dArgs[] = $vehicleFilter;
}
$stD = $pdo->prepare("
    SELECT dr.*, r.reference_code, v.brand, v.make, v.model, v.plate_number,
           u.first_name, u.last_name
    FROM damage_reports dr
    JOIN reservations r ON dr.reservation_id = r.id
    JOIN vehicles v ON dr.vehicle_id = v.id
    LEFT JOIN users u ON dr.user_id = u.id
    WHERE " . implode(' AND ', $dWhere) . "
    ORDER BY dr.created_at DESC, dr.id DESC
    LIMIT 100
");
$stD->execute($dArgs);
$damageRows = $stD->fetchAll(PDO::FETCH_ASSOC);

// Fetch inspection history
$iWhere = ["1=1"];
$iArgs = [];
if (in_array($inspTypeFilter, ['pre_release', 'post_return'], true)) {
    $iWhere[] = "vi.inspection_type = ?";
    $iArgs[] = $inspTypeFilter;
}
if ($vehicleFilter > 0) {
    $iWhere[] = "vi.vehicle_id = ?";
    $iArgs[] = $vehicleFilter;
}
$stI = $pdo->prepare("
    SELECT vi.*, r.reference_code, v.brand, v.make, v.model, v.plate_number,
           u.first_name, u.last_name
    FROM vehicle_inspections vi
    JOIN reservations r ON vi.reservation_id = r.id
    JOIN vehicles v ON vi.vehicle_id = v.id
    LEFT JOIN users u ON vi.user_id = u.id
    WHERE " . implode(' AND ', $iWhere) . "
    ORDER BY vi.inspected_at DESC, vi.id DESC
    LIMIT 100
");
$stI->execute($iArgs);
$inspRows = $stI->fetchAll(PDO::FETCH_ASSOC);

$allVehiclesList = $pdo->query("SELECT id, brand, make, model, plate_number FROM vehicles ORDER BY id ASC")->fetchAll(PDO::FETCH_ASSOC);
?>

<div class="crumb"><a href="<?= $A ?>rentals.php">Rentals</a> &rsaquo; Inspections &amp; Damage Reports</div>
<div style="display:flex; justify-content:space-between; align-items:flex-start; flex-wrap:wrap; gap:12px; margin-bottom:16px;">
  <div>
    <span class="badge b-blue">FLEET AUDIT &amp; CONDITION LEDGER</span>
    <h1 class="t" style="margin:6px 0 4px;">Vehicle Inspection History &amp; Damage Reports</h1>
    <p class="sub" style="margin:0;">Review documented pre-release and post-return inspections, manage damage report statuses, and track repair expenses.</p>
  </div>
  <form method="get" style="display:flex; gap:8px; flex-wrap:wrap; align-items:center;">
    <select name="vehicle_id" style="padding:8px 10px; border:1px solid var(--line); border-radius:8px; font-size:12.5px;">
      <option value="0">All Vehicles</option>
      <?php foreach ($allVehiclesList as $vl): ?>
        <option value="<?= (int)$vl['id'] ?>" <?= $vehicleFilter === (int)$vl['id'] ? 'selected' : '' ?>>
          <?= e(trim(($vl['brand'] ?: $vl['make']) . ' ' . $vl['model']) . ' (' . $vl['plate_number'] . ')') ?>
        </option>
      <?php endforeach; ?>
    </select>
    <input type="hidden" name="dmg_status" value="<?= e($dmgStatusFilter) ?>">
    <input type="hidden" name="insp_type" value="<?= e($inspTypeFilter) ?>">
    <button class="btn-b btn-sm">Filter</button>
    <?php if ($vehicleFilter > 0 || $dmgStatusFilter !== 'all' || $inspTypeFilter !== 'all'): ?>
      <a href="<?= $A ?>inspections.php" class="btn-o btn-sm">Reset</a>
    <?php endif; ?>
  </form>
</div>

<!-- Damage Reports Management Table -->
<div class="card">
  <div style="display:flex; justify-content:space-between; align-items:center; flex-wrap:wrap; gap:10px; margin-bottom:12px;">
    <h2 style="margin:0;">Damage Reports (<?= count($damageRows) ?>)</h2>
    <div class="tabs" style="margin:0;">
      <a class="<?= $dmgStatusFilter === 'all' ? 'on' : '' ?>" href="?dmg_status=all&insp_type=<?= urlencode($inspTypeFilter) ?>&vehicle_id=<?= $vehicleFilter ?>">All</a>
      <?php foreach ($statusOpts as $sk => $sm): ?>
        <a class="<?= $dmgStatusFilter === $sk ? 'on' : '' ?>" href="?dmg_status=<?= urlencode($sk) ?>&insp_type=<?= urlencode($inspTypeFilter) ?>&vehicle_id=<?= $vehicleFilter ?>"><?= e(explode(' (', $sm['label'])[0]) ?></a>
      <?php endforeach; ?>
    </div>
  </div>
  <div class="tbl-wrap">
    <table class="tbl">
      <thead>
        <tr>
          <th>Report &amp; Booking</th>
          <th>Vehicle &amp; Renter</th>
          <th>Damage Summary</th>
          <th>Estimated / Final / Expense</th>
          <th>Responsibility &amp; Status</th>
          <th>Actions</th>
        </tr>
      </thead>
      <tbody>
        <?php foreach ($damageRows as $dr):
          $sm = $statusOpts[$dr['status']] ?? $statusOpts['reported'];
          $vTitle = trim(($dr['brand'] ?: $dr['make']) . ' ' . $dr['model']);
          $rName = trim(($dr['first_name'] ?? '') . ' ' . (($dr['last_name'] ?? '') === '-' ? '' : ($dr['last_name'] ?? ''))) ?: 'Renter';
        ?>
          <tr>
            <td>
              <strong><?= e($dr['report_code']) ?></strong><br>
              <small class="sub"><?= e($dr['reference_code']) ?></small><br>
              <small class="sub"><?= date('M j, Y', strtotime($dr['created_at'])) ?></small>
            </td>
            <td>
              <strong><?= e($vTitle) ?></strong><br>
              <small class="sub">Plate: <?= e($dr['plate_number']) ?></small><br>
              <small class="sub">Renter: <?= e($rName) ?></small>
            </td>
            <td>
              <strong><?= e($dr['title']) ?></strong> <span class="badge b-amber" style="font-size:10px;"><?= e($dr['severity']) ?></span><br>
              <small class="sub"><?= e(mb_strlen($dr['description']) > 90 ? mb_substr($dr['description'], 0, 87) . '...' : $dr['description']) ?></small>
            </td>
            <td style="font-size:12px;">
              <div>Est.: <strong><?= $dr['estimated_repair_cost'] !== null ? money($dr['estimated_repair_cost']) : '—' ?></strong></div>
              <div>Final Approved: <strong><?= $dr['final_approved_cost'] !== null ? money($dr['final_approved_cost']) : 'Pending' ?></strong></div>
              <div>Repair Expense: <strong><?= $dr['repair_expenses'] !== null ? money($dr['repair_expenses']) : '—' ?></strong></div>
            </td>
            <td>
              <span style="display:inline-block; font-size:11px; font-weight:700; padding:3px 8px; border-radius:999px; background:<?= e($sm['bg']) ?>; border:1px solid <?= e($sm['border']) ?>; color:<?= e($sm['color']) ?>;"><?= e($sm['label']) ?></span><br>
              <small class="sub"><?= e($respOpts[$dr['responsibility_determination']] ?? $dr['responsibility_determination']) ?></small>
            </td>
            <td>
              <a class="btn-b btn-sm" href="<?= $A ?>inspection.php?id=<?= (int)$dr['reservation_id'] ?>#damageReportsSection">Review / Update</a>
            </td>
          </tr>
        <?php endforeach; ?>
        <?php if (empty($damageRows)): ?>
          <tr><td colspan="6" style="text-align:center; padding:24px; color:#64748b;">No damage reports match this filter.</td></tr>
        <?php endif; ?>
      </tbody>
    </table>
  </div>
</div>

<!-- Inspection History Table -->
<div class="card">
  <div style="display:flex; justify-content:space-between; align-items:center; flex-wrap:wrap; gap:10px; margin-bottom:12px;">
    <h2 style="margin:0;">Vehicle Inspection History (<?= count($inspRows) ?>)</h2>
    <div class="tabs" style="margin:0;">
      <a class="<?= $inspTypeFilter === 'all' ? 'on' : '' ?>" href="?dmg_status=<?= urlencode($dmgStatusFilter) ?>&insp_type=all&vehicle_id=<?= $vehicleFilter ?>">All Inspections</a>
      <a class="<?= $inspTypeFilter === 'pre_release' ? 'on' : '' ?>" href="?dmg_status=<?= urlencode($dmgStatusFilter) ?>&insp_type=pre_release&vehicle_id=<?= $vehicleFilter ?>">Before Release</a>
      <a class="<?= $inspTypeFilter === 'post_return' ? 'on' : '' ?>" href="?dmg_status=<?= urlencode($dmgStatusFilter) ?>&insp_type=post_return&vehicle_id=<?= $vehicleFilter ?>">After Return</a>
    </div>
  </div>
  <div class="tbl-wrap">
    <table class="tbl">
      <thead>
        <tr>
          <th>Type &amp; Date (PHT)</th>
          <th>Booking &amp; Vehicle</th>
          <th>Odometer &amp; Fuel</th>
          <th>Condition / Findings</th>
          <th>Photos</th>
          <th>Action</th>
        </tr>
      </thead>
      <tbody>
        <?php foreach ($inspRows as $ir):
          $vTitle = trim(($ir['brand'] ?: $ir['make']) . ' ' . $ir['model']);
          $phCount = count(decode_local_photos_json($ir['photos_json'] ?? ''));
          $isPre = ($ir['inspection_type'] === 'pre_release');
        ?>
          <tr>
            <td>
              <span class="badge <?= $isPre ? 'b-blue' : 'b-green' ?>"><?= $isPre ? 'Before Release' : 'After Return' ?></span><br>
              <small class="sub"><?= date('M j, Y · g:i A', strtotime($ir['inspected_at'])) ?></small><br>
              <small class="sub">By: <?= e($ir['inspector_name']) ?></small>
            </td>
            <td>
              <strong><?= e($ir['reference_code']) ?></strong><br>
              <span><?= e($vTitle) ?></span> <small class="sub">(<?= e($ir['plate_number']) ?>)</small>
            </td>
            <td>
              <strong><?= number_format((int)$ir['odometer_reading']) ?> km</strong><br>
              <small class="sub">Fuel: <?= e($ir['fuel_level']) ?></small>
            </td>
            <td style="font-size:12px;">
              <?php if ($isPre): ?>
                Interior: <strong><?= e($ir['interior_condition'] ?: '—') ?></strong> &middot; Tires: <strong><?= e($ir['tire_condition'] ?: '—') ?></strong><br>
                <small class="sub">Scratches/Dents: <?= e(implode('; ', array_filter([$ir['existing_scratches'] ?? '', $ir['existing_dents'] ?? '', $ir['broken_missing_parts'] ?? ''])) ?: 'None') ?></small>
              <?php else: ?>
                Return Condition: <strong><?= e($ir['return_condition'] ?: '—') ?></strong><br>
                <small class="sub">New Damage: <?= e($ir['new_visible_damage'] ?: 'None noted') ?></small>
              <?php endif; ?>
            </td>
            <td><?= $phCount ?> photo<?= $phCount === 1 ? '' : 's' ?></td>
            <td>
              <a class="btn-o btn-sm" href="<?= $A ?>inspection.php?id=<?= (int)$ir['reservation_id'] ?>">View Record</a>
            </td>
          </tr>
        <?php endforeach; ?>
        <?php if (empty($inspRows)): ?>
          <tr><td colspan="6" style="text-align:center; padding:24px; color:#64748b;">No inspection records logged yet.</td></tr>
        <?php endif; ?>
      </tbody>
    </table>
  </div>
</div>

<?php require __DIR__ . '/../includes/admin_footer.php'; ?>
