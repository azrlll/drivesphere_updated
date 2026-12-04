<?php
$pageTitle = 'Vehicle Inspections & Damage Reports';
$nav = 'rentals';
require_once __DIR__ . '/../includes/admin_header.php';
require_once __DIR__ . '/../includes/admin_booking.php';

$b = load_booking($pdo, $_GET['id'] ?? $_POST['id'] ?? 0);
$resId = (int)$b['id'];
$vehId = (int)$b['vehicle_id'];
$renterUserId = !empty($b['user_id']) ? (int)$b['user_id'] : null;

$fuels = ['Full (8/8)', '7/8 tank', '3/4 tank', '1/2 tank', '1/4 tank', 'Empty'];
$condLevels = ['Excellent', 'Good Condition', 'Fair (Minor Wear)', 'Needs Cleaning / Attention', 'Damaged'];
$tireLevels = ['Good Tread (All 4 + Spare)', 'Moderate Wear', 'Needs Tire Inspection / Replacement'];
$statusOpts = get_damage_report_status_options();
$respOpts = get_damage_responsibility_options();

if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST') {
    csrf_check('admin/inspection.php?id=' . $resId);
    $formOp = trim((string)($_POST['form_op'] ?? ''));
    $admId = admin_user_id();
    $admName = admin_user_name();

    if ($formOp === 'save_pre_release') {
        $existingInsp = get_booking_inspections($pdo, $resId)['pre_release'];
        $existingPhotos = $existingInsp ? decode_local_photos_json($existingInsp['photos_json'] ?? '') : [];
        $up = save_uploaded_report_photos('pre_photos', 'inspections', 'pre_r' . $resId);
        $mergedPhotos = array_values(array_unique(array_merge($existingPhotos, $up['paths'])));

        $inspAt = !empty($_POST['inspected_at']) ? date('Y-m-d H:i:s', strtotime($_POST['inspected_at'])) : date('Y-m-d H:i:s');
        $scratches = trim((string)($_POST['existing_scratches'] ?? ''));
        $dents = trim((string)($_POST['existing_dents'] ?? ''));
        $broken = trim((string)($_POST['broken_missing_parts'] ?? ''));
        $interior = trim((string)($_POST['interior_condition'] ?? 'Good Condition'));
        $tires = trim((string)($_POST['tire_condition'] ?? 'Good Tread (All 4 + Spare)'));
        $fuel = trim((string)($_POST['fuel_level'] ?? 'Full (8/8)'));
        $odo = max(0, (int)($_POST['odometer_reading'] ?? ($b['odometer_out'] ?: $b['v_odometer'] ?: 0)));
        $other = trim((string)($_POST['other_issues'] ?? ''));
        $remarks = trim((string)($_POST['remarks'] ?? ''));

        if ($existingInsp) {
            $pdo->prepare("
                UPDATE vehicle_inspections
                SET inspected_by=?, inspector_name=?, inspected_at=?,
                    existing_scratches=?, existing_dents=?, broken_missing_parts=?,
                    interior_condition=?, tire_condition=?, fuel_level=?,
                    odometer_reading=?, other_issues=?, remarks=?, photos_json=?
                WHERE id=?
            ")->execute([
                $admId, $admName, $inspAt,
                $scratches !== '' ? $scratches : null,
                $dents !== '' ? $dents : null,
                $broken !== '' ? $broken : null,
                $interior, $tires, $fuel, $odo,
                $other !== '' ? $other : null,
                $remarks !== '' ? $remarks : null,
                json_encode($mergedPhotos),
                (int)$existingInsp['id']
            ]);
        } else {
            $pdo->prepare("
                INSERT INTO vehicle_inspections
                  (reservation_id, vehicle_id, user_id, inspection_type, inspected_by, inspector_name, inspected_at,
                   existing_scratches, existing_dents, broken_missing_parts, interior_condition, tire_condition,
                   fuel_level, odometer_reading, other_issues, remarks, photos_json)
                VALUES (?,?,?,'pre_release',?,?,?,?,?,?,?,?,?,?,?,?,?)
            ")->execute([
                $resId, $vehId, $renterUserId, $admId, $admName, $inspAt,
                $scratches !== '' ? $scratches : null,
                $dents !== '' ? $dents : null,
                $broken !== '' ? $broken : null,
                $interior, $tires, $fuel, $odo,
                $other !== '' ? $other : null,
                $remarks !== '' ? $remarks : null,
                json_encode($mergedPhotos)
            ]);
        }

        if ($renterUserId) {
            add_notification(
                $pdo, $renterUserId, 'customer', 'fleet',
                'Pre-Release Inspection Recorded — ' . $b['reference_code'],
                'Before-release vehicle condition and inspection photos for ' . $b['reference_code'] . ' are now available to review.',
                'customer/inspection.php?ref=' . $b['reference_code']
            );
        }

        if (!empty($up['errors'])) {
            flash_set('warning', 'Pre-release inspection saved, with photo warnings: ' . implode(' ', $up['errors']));
        } else {
            flash_set('success', 'Before-vehicle-release inspection recorded successfully.');
        }
        redirect('admin/inspection.php?id=' . $resId . '#preReleaseSection');
    }

    if ($formOp === 'save_post_return') {
        $existingInsp = get_booking_inspections($pdo, $resId)['post_return'];
        $existingPhotos = $existingInsp ? decode_local_photos_json($existingInsp['photos_json'] ?? '') : [];
        $up = save_uploaded_report_photos('post_photos', 'inspections', 'post_r' . $resId);
        $mergedPhotos = array_values(array_unique(array_merge($existingPhotos, $up['paths'])));

        $inspAt = !empty($_POST['inspected_at']) ? date('Y-m-d H:i:s', strtotime($_POST['inspected_at'])) : date('Y-m-d H:i:s');
        $retCond = trim((string)($_POST['return_condition'] ?? 'Good Condition'));
        $newDmg = trim((string)($_POST['new_visible_damage'] ?? ''));
        $fuel = trim((string)($_POST['fuel_level'] ?? 'Full (8/8)'));
        $odo = max(0, (int)($_POST['odometer_reading'] ?? ($b['odometer_in'] ?: $b['odometer_out'] ?: $b['v_odometer'] ?: 0)));
        $missing = trim((string)($_POST['missing_accessories'] ?? ''));
        $remarks = trim((string)($_POST['remarks'] ?? ''));

        if ($existingInsp) {
            $pdo->prepare("
                UPDATE vehicle_inspections
                SET inspected_by=?, inspector_name=?, inspected_at=?,
                    return_condition=?, new_visible_damage=?, fuel_level=?,
                    odometer_reading=?, missing_accessories=?, remarks=?, photos_json=?
                WHERE id=?
            ")->execute([
                $admId, $admName, $inspAt,
                $retCond,
                $newDmg !== '' ? $newDmg : null,
                $fuel, $odo,
                $missing !== '' ? $missing : null,
                $remarks !== '' ? $remarks : null,
                json_encode($mergedPhotos),
                (int)$existingInsp['id']
            ]);
        } else {
            $pdo->prepare("
                INSERT INTO vehicle_inspections
                  (reservation_id, vehicle_id, user_id, inspection_type, inspected_by, inspector_name, inspected_at,
                   return_condition, new_visible_damage, fuel_level, odometer_reading, missing_accessories, remarks, photos_json)
                VALUES (?,?,?,'post_return',?,?,?,?,?,?,?,?,?,?)
            ")->execute([
                $resId, $vehId, $renterUserId, $admId, $admName, $inspAt,
                $retCond,
                $newDmg !== '' ? $newDmg : null,
                $fuel, $odo,
                $missing !== '' ? $missing : null,
                $remarks !== '' ? $remarks : null,
                json_encode($mergedPhotos)
            ]);
        }

        if ($renterUserId) {
            add_notification(
                $pdo, $renterUserId, 'customer', 'fleet',
                'Post-Return Inspection Recorded — ' . $b['reference_code'],
                'After-return vehicle condition report for ' . $b['reference_code'] . ' is now available to review.',
                'customer/inspection.php?ref=' . $b['reference_code']
            );
        }

        if (!empty($up['errors'])) {
            flash_set('warning', 'Post-return inspection saved, with photo warnings: ' . implode(' ', $up['errors']));
        } else {
            flash_set('success', 'After-vehicle-return inspection recorded successfully.');
        }
        redirect('admin/inspection.php?id=' . $resId . '#postReturnSection');
    }

    if ($formOp === 'create_damage_report') {
        $title = trim((string)($_POST['title'] ?? ''));
        $sev = in_array($_POST['severity'] ?? '', ['Minor', 'Moderate', 'Major'], true) ? $_POST['severity'] : 'Minor';
        $desc = trim((string)($_POST['description'] ?? ''));
        $estCost = trim((string)($_POST['estimated_repair_cost'] ?? '')) !== '' ? max(0, round((float)$_POST['estimated_repair_cost'], 2)) : null;
        $finCost = trim((string)($_POST['final_approved_cost'] ?? '')) !== '' ? max(0, round((float)$_POST['final_approved_cost'], 2)) : null;
        $repExp  = trim((string)($_POST['repair_expenses'] ?? '')) !== '' ? max(0, round((float)$_POST['repair_expenses'], 2)) : null;
        $resp = isset($respOpts[$_POST['responsibility_determination'] ?? '']) ? $_POST['responsibility_determination'] : 'under_review';
        $dStat = isset($statusOpts[$_POST['status'] ?? '']) ? $_POST['status'] : 'reported';
        $admRem = trim((string)($_POST['admin_remarks'] ?? ''));

        if ($title === '' || $desc === '') {
            flash_set('error', 'Please enter a damage title and description.');
            redirect('admin/inspection.php?id=' . $resId . '#damageReportsSection');
        }

        $up = save_uploaded_report_photos('damage_photos', 'damages', 'dmg_r' . $resId);
        $postInsp = get_booking_inspections($pdo, $resId)['post_return'];
        $postInspId = $postInsp ? (int)$postInsp['id'] : null;

        $nextNum = (int)$pdo->query("SELECT COALESCE(MAX(id), 0) + 1 FROM damage_reports")->fetchColumn();
        $repCode = 'DS-DMG-' . date('Y') . '-' . str_pad((string)$nextNum, 4, '0', STR_PAD_LEFT);
        $nowPht = date('Y-m-d H:i:s');

        // IMPORTANT: Creating a damage report NEVER automatically modifies reservations.damage_charge or final_total!
        $pdo->prepare("
            INSERT INTO damage_reports
              (report_code, reservation_id, vehicle_id, user_id, inspection_id, title, severity, description,
               photos_json, estimated_repair_cost, final_approved_cost, repair_expenses,
               responsibility_determination, status, admin_remarks, reported_by, reported_by_name,
               reviewed_by, reviewed_at, created_at)
            VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?)
        ")->execute([
            $repCode, $resId, $vehId, $renterUserId, $postInspId, $title, $sev, $desc,
            json_encode($up['paths']), $estCost, $finCost, $repExp,
            $resp, $dStat, $admRem !== '' ? $admRem : null, $admId, $admName,
            ($dStat !== 'reported' || $finCost !== null) ? $admId : null,
            ($dStat !== 'reported' || $finCost !== null) ? $nowPht : null,
            $nowPht
        ]);

        if ($renterUserId) {
            add_notification(
                $pdo, $renterUserId, 'customer', 'security',
                'Damage Report Filed — ' . $repCode,
                'A vehicle damage report (' . $repCode . ': ' . $title . ') was logged for booking ' . $b['reference_code'] . ' for contract and insurance review. No automatic charge has been applied.',
                'customer/inspection.php?ref=' . $b['reference_code'] . '#damageReportsSection'
            );
        }

        if (!empty($up['errors'])) {
            flash_set('warning', 'Damage report ' . $repCode . ' created (no automatic charge applied), with photo warnings: ' . implode(' ', $up['errors']));
        } else {
            flash_set('success', 'Damage report ' . $repCode . ' documented. No automatic customer charge has been applied.');
        }
        redirect('admin/inspection.php?id=' . $resId . '#damageReportsSection');
    }

    if ($formOp === 'update_damage_report') {
        $drId = (int)($_POST['damage_report_id'] ?? 0);
        $stDr = $pdo->prepare("SELECT * FROM damage_reports WHERE id = ? AND reservation_id = ? LIMIT 1");
        $stDr->execute([$drId, $resId]);
        $dr = $stDr->fetch(PDO::FETCH_ASSOC);
        if (!$dr) {
            flash_set('error', 'Damage report not found.');
            redirect('admin/inspection.php?id=' . $resId . '#damageReportsSection');
        }

        $existingPhotos = decode_local_photos_json($dr['photos_json'] ?? '');
        $up = save_uploaded_report_photos('update_damage_photos', 'damages', 'dmg_r' . $resId);
        $mergedPhotos = array_values(array_unique(array_merge($existingPhotos, $up['paths'])));

        $sev = in_array($_POST['severity'] ?? '', ['Minor', 'Moderate', 'Major'], true) ? $_POST['severity'] : $dr['severity'];
        $estCost = trim((string)($_POST['estimated_repair_cost'] ?? '')) !== '' ? max(0, round((float)$_POST['estimated_repair_cost'], 2)) : null;
        $finCost = trim((string)($_POST['final_approved_cost'] ?? '')) !== '' ? max(0, round((float)$_POST['final_approved_cost'], 2)) : null;
        $repExp  = trim((string)($_POST['repair_expenses'] ?? '')) !== '' ? max(0, round((float)$_POST['repair_expenses'], 2)) : null;
        $resp = isset($respOpts[$_POST['responsibility_determination'] ?? '']) ? $_POST['responsibility_determination'] : $dr['responsibility_determination'];
        $dStat = isset($statusOpts[$_POST['status'] ?? '']) ? $_POST['status'] : $dr['status'];
        $admRem = trim((string)($_POST['admin_remarks'] ?? ''));
        $nowPht = date('Y-m-d H:i:s');

        $pdo->prepare("
            UPDATE damage_reports
            SET severity=?, estimated_repair_cost=?, final_approved_cost=?, repair_expenses=?,
                responsibility_determination=?, status=?, admin_remarks=?, photos_json=?,
                reviewed_by=?, reviewed_at=?
            WHERE id=?
        ")->execute([
            $sev, $estCost, $finCost, $repExp,
            $resp, $dStat, $admRem !== '' ? $admRem : null, json_encode($mergedPhotos),
            $admId, $nowPht, $drId
        ]);

        if ($renterUserId) {
            add_notification(
                $pdo, $renterUserId, 'customer', 'security',
                'Damage Report Updated — ' . $dr['report_code'],
                'Status for damage report ' . $dr['report_code'] . ' (' . $b['reference_code'] . ') updated to: ' . ($statusOpts[$dStat]['label'] ?? $dStat) . '.',
                'customer/inspection.php?ref=' . $b['reference_code'] . '#damageReportsSection'
            );
        }

        flash_set('success', 'Damage report ' . $dr['report_code'] . ' updated.');
        redirect('admin/inspection.php?id=' . $resId . '#damageReportsSection');
    }
}

$insp = get_booking_inspections($pdo, $resId);
$pre = $insp['pre_release'];
$post = $insp['post_return'];
$prePhotos = $pre ? decode_local_photos_json($pre['photos_json'] ?? '') : [];
$postPhotos = $post ? decode_local_photos_json($post['photos_json'] ?? '') : [];
$damageReports = get_booking_damage_reports($pdo, $resId);
$vehName = trim(($b['brand'] ?: $b['make']) . ' ' . $b['model']);
?>

<div class="crumb">
  <a href="<?= $A ?>rentals.php">Rentals</a> &rsaquo;
  <a href="<?= $A ?>inspections.php">Inspections &amp; Damage History</a> &rsaquo;
  <?= e($b['reference_code']) ?>
</div>

<div style="display:flex; justify-content:space-between; align-items:flex-start; flex-wrap:wrap; gap:12px; margin-bottom:16px;">
  <div>
    <span class="badge b-blue">VEHICLE CONDITION &amp; DAMAGE DOCUMENTATION</span>
    <h1 class="t" style="margin:6px 0 4px;">Inspections &amp; Damage Reports &mdash; <?= e($b['reference_code']) ?></h1>
    <p class="sub" style="margin:0;">
      <strong><?= e($vehName) ?></strong> (Plate <?= e($b['plate_number']) ?>) &middot; Renter: <strong><?= e($b['cust_name']) ?></strong> &middot; Status: <?= status_badge($b['status']) ?>
    </p>
  </div>
  <div class="act">
    <a class="btn-o btn-sm" href="<?= $A ?>receipt.php?id=<?= $resId ?>">Admin Receipt</a>
    <?php if (is_confirmed_booking_status($b['status'])): ?>
      <a class="btn-o btn-sm" href="<?= $A ?>contract.php?id=<?= $resId ?>"><i class="fa-solid fa-file-contract"></i> Rental Contract</a>
    <?php endif; ?>
    <?php if (in_array($b['status'], ['returned', 'completed'], true)): ?>
      <a class="btn-d btn-sm" href="<?= $A ?>damage.php?id=<?= $resId ?>">Settlement &amp; Final Charges</a>
    <?php endif; ?>
  </div>
</div>

<!-- Side-by-side Before vs After Comparison Strip -->
<?php if ($pre || $post): ?>
<div class="card" style="background:#f8fafc; border-color:#cbd5e1;">
  <h3 style="margin:0 0 10px;"><i class="fa-solid fa-scale-balanced" style="color:#0284c7; margin-right:6px;"></i>Before vs. After Condition Summary</h3>
  <div class="row2">
    <div style="background:#fff; border:1px solid #e2e8f0; border-radius:10px; padding:12px 14px;">
      <div style="font-size:11px; font-weight:800; color:#0369a1; text-transform:uppercase; margin-bottom:4px;">1. Before Release</div>
      <?php if ($pre): ?>
        <div style="font-size:12.5px; color:#334155;">
          <strong>Recorded:</strong> <?= date('M j, Y · g:i A', strtotime($pre['inspected_at'])) ?> PHT by <?= e($pre['inspector_name']) ?><br>
          <strong>Odometer Out:</strong> <?= number_format((int)$pre['odometer_reading']) ?> km &middot; <strong>Fuel:</strong> <?= e($pre['fuel_level']) ?><br>
          <strong>Existing Issues:</strong> <?= e(implode(' | ', array_filter([$pre['existing_scratches'] ? ('Scratches: ' . $pre['existing_scratches']) : '', $pre['existing_dents'] ? ('Dents: ' . $pre['existing_dents']) : '', $pre['broken_missing_parts'] ? ('Parts: ' . $pre['broken_missing_parts']) : '', $pre['other_issues'] ? ('Other: ' . $pre['other_issues']) : ''])) ?: 'None recorded') ?>
        </div>
      <?php else: ?>
        <div style="font-size:12.5px; color:#64748b;">Not yet recorded.</div>
      <?php endif; ?>
    </div>
    <div style="background:#fff; border:1px solid #e2e8f0; border-radius:10px; padding:12px 14px;">
      <div style="font-size:11px; font-weight:800; color:#0f766e; text-transform:uppercase; margin-bottom:4px;">2. After Return</div>
      <?php if ($post): ?>
        <div style="font-size:12.5px; color:#334155;">
          <strong>Returned:</strong> <?= date('M j, Y · g:i A', strtotime($post['inspected_at'])) ?> PHT by <?= e($post['inspector_name']) ?><br>
          <strong>Odometer In:</strong> <?= number_format((int)$post['odometer_reading']) ?> km
          <?php if ($pre && (int)$post['odometer_reading'] >= (int)$pre['odometer_reading']): ?>
            (<strong>+<?= number_format((int)$post['odometer_reading'] - (int)$pre['odometer_reading']) ?> km</strong>)
          <?php endif; ?>
          &middot; <strong>Fuel:</strong> <?= e($post['fuel_level']) ?><br>
          <strong>New Visible Damage:</strong> <?= e($post['new_visible_damage'] ?: 'None noted') ?>
          <?php if (!empty($post['missing_accessories'])): ?><br><strong>Missing Accessories:</strong> <?= e($post['missing_accessories']) ?><?php endif; ?>
        </div>
      <?php else: ?>
        <div style="font-size:12.5px; color:#64748b;">Not yet recorded.</div>
      <?php endif; ?>
    </div>
  </div>
</div>
<?php endif; ?>

<!-- SECTION 1: BEFORE VEHICLE RELEASE INSPECTION -->
<form method="post" enctype="multipart/form-data" class="card" id="preReleaseSection" style="scroll-margin-top:80px;">
  <?= csrf_field() ?>
  <input type="hidden" name="id" value="<?= $resId ?>">
  <input type="hidden" name="form_op" value="save_pre_release">
  <div style="display:flex; justify-content:space-between; align-items:center; flex-wrap:wrap; gap:8px; margin-bottom:12px;">
    <div>
      <h2 style="margin:0 0 3px; font-size:17px;">1. Before Vehicle Release Inspection</h2>
      <p class="sub" style="margin:0;">Document all pre-existing vehicle conditions, mileage, fuel level, and handover photos before releasing the unit.</p>
    </div>
    <span class="badge <?= $pre ? 'b-green' : 'b-amber' ?>"><?= $pre ? 'Recorded' : 'Not Yet Recorded' ?></span>
  </div>

  <div class="row2">
    <div class="field">
      <label>Inspection Date &amp; Time (PHT)</label>
      <input type="datetime-local" name="inspected_at" value="<?= $pre ? date('Y-m-d\TH:i', strtotime($pre['inspected_at'])) : date('Y-m-d\TH:i') ?>" required>
    </div>
    <div class="field">
      <label>Mileage / Odometer Reading (km)</label>
      <input type="number" min="0" name="odometer_reading" value="<?= (int)($pre ? $pre['odometer_reading'] : ($b['odometer_out'] ?: $b['v_odometer'] ?: 0)) ?>" required>
    </div>
    <div class="field">
      <label>Fuel Level</label>
      <select name="fuel_level" required>
        <?php $curPreFuel = $pre['fuel_level'] ?? 'Full (8/8)'; ?>
        <?php foreach ($fuels as $f): ?><option value="<?= e($f) ?>" <?= $curPreFuel === $f ? 'selected' : '' ?>><?= e($f) ?></option><?php endforeach; ?>
      </select>
    </div>
    <div class="field">
      <label>Interior Condition</label>
      <select name="interior_condition" required>
        <?php $curInt = $pre['interior_condition'] ?? 'Good Condition'; ?>
        <?php foreach ($condLevels as $cl): ?><option value="<?= e($cl) ?>" <?= $curInt === $cl ? 'selected' : '' ?>><?= e($cl) ?></option><?php endforeach; ?>
      </select>
    </div>
    <div class="field">
      <label>Tire Condition</label>
      <select name="tire_condition" required>
        <?php $curTire = $pre['tire_condition'] ?? 'Good Tread (All 4 + Spare)'; ?>
        <?php foreach ($tireLevels as $tl): ?><option value="<?= e($tl) ?>" <?= $curTire === $tl ? 'selected' : '' ?>><?= e($tl) ?></option><?php endforeach; ?>
      </select>
    </div>
    <div class="field">
      <label>Existing Scratches</label>
      <input type="text" name="existing_scratches" value="<?= e($pre['existing_scratches'] ?? '') ?>" placeholder="e.g. None, or 3cm light scratch on front right bumper">
    </div>
    <div class="field">
      <label>Existing Dents</label>
      <input type="text" name="existing_dents" value="<?= e($pre['existing_dents'] ?? '') ?>" placeholder="e.g. None, or small door ding on rear left panel">
    </div>
    <div class="field">
      <label>Broken or Missing Parts</label>
      <input type="text" name="broken_missing_parts" value="<?= e($pre['broken_missing_parts'] ?? '') ?>" placeholder="e.g. None, or missing rear wiper cap">
    </div>
  </div>
  <div class="field">
    <label>Other Existing Issues</label>
    <input type="text" name="other_issues" value="<?= e($pre['other_issues'] ?? '') ?>" placeholder="e.g. Spare tire, jack, EWD, and RFID tags verified intact">
  </div>
  <div class="field">
    <label>Inspector Remarks</label>
    <textarea name="remarks" rows="2" placeholder="Additional handover notes..."><?= e($pre['remarks'] ?? '') ?></textarea>
  </div>
  <div class="field">
    <label>Attach Pre-Release Photos (JPG, PNG, or WebP &mdash; multiple allowed, max 5 MB each)</label>
    <input type="file" name="pre_photos[]" multiple accept="image/jpeg,image/png,image/webp">
  </div>

  <?php if (!empty($prePhotos)): ?>
    <div style="display:flex; flex-wrap:wrap; gap:10px; margin-bottom:14px;">
      <?php foreach ($prePhotos as $ph): ?>
        <a href="<?= BASE_URL . e($ph) ?>" target="_blank" style="display:block; border:1px solid #cbd5e1; border-radius:8px; overflow:hidden; width:120px; height:86px;">
          <img src="<?= BASE_URL . e($ph) ?>" alt="Pre-Release Photo" style="width:100%; height:100%; object-fit:cover; display:block;">
        </a>
      <?php endforeach; ?>
    </div>
  <?php endif; ?>

  <button type="submit" class="btn-d"><i class="fa-solid fa-clipboard-check"></i> Save Pre-Release Inspection</button>
</form>

<!-- SECTION 2: AFTER VEHICLE RETURN INSPECTION -->
<form method="post" enctype="multipart/form-data" class="card" id="postReturnSection" style="scroll-margin-top:80px;">
  <?= csrf_field() ?>
  <input type="hidden" name="id" value="<?= $resId ?>">
  <input type="hidden" name="form_op" value="save_post_return">
  <div style="display:flex; justify-content:space-between; align-items:center; flex-wrap:wrap; gap:8px; margin-bottom:12px;">
    <div>
      <h2 style="margin:0 0 3px; font-size:17px;">2. After Vehicle Return Inspection</h2>
      <p class="sub" style="margin:0;">Record vehicle return condition, any new visible damage, return mileage, fuel level, missing accessories, return timestamp, and photos.</p>
    </div>
    <span class="badge <?= $post ? 'b-green' : 'b-slate' ?>"><?= $post ? 'Recorded' : 'Pending Return Inspection' ?></span>
  </div>

  <div class="row2">
    <div class="field">
      <label>Return Date &amp; Time (PHT)</label>
      <input type="datetime-local" name="inspected_at" value="<?= $post ? date('Y-m-d\TH:i', strtotime($post['inspected_at'])) : (!empty($b['returned_at']) ? date('Y-m-d\TH:i', strtotime($b['returned_at'])) : date('Y-m-d\TH:i')) ?>" required>
    </div>
    <div class="field">
      <label>Return Condition</label>
      <select name="return_condition" required>
        <?php $curRetCond = $post['return_condition'] ?? 'Good Condition'; ?>
        <?php foreach ($condLevels as $cl): ?><option value="<?= e($cl) ?>" <?= $curRetCond === $cl ? 'selected' : '' ?>><?= e($cl) ?></option><?php endforeach; ?>
      </select>
    </div>
    <div class="field">
      <label>Return Mileage / Odometer (km)</label>
      <input type="number" min="0" name="odometer_reading" value="<?= (int)($post ? $post['odometer_reading'] : ($b['odometer_in'] ?: $b['odometer_out'] ?: $b['v_odometer'] ?: 0)) ?>" required>
    </div>
    <div class="field">
      <label>Return Fuel Level</label>
      <select name="fuel_level" required>
        <?php $curPostFuel = $post['fuel_level'] ?? ($b['fuel_level'] ?: 'Full (8/8)'); ?>
        <?php foreach ($fuels as $f): ?><option value="<?= e($f) ?>" <?= $curPostFuel === $f ? 'selected' : '' ?>><?= e($f) ?></option><?php endforeach; ?>
      </select>
    </div>
  </div>
  <div class="field">
    <label>New Visible Damage (if any)</label>
    <textarea name="new_visible_damage" rows="2" placeholder="Describe any newly observed scratches, dents, or broken parts not present before release (or leave blank if none)"><?= e($post['new_visible_damage'] ?? '') ?></textarea>
  </div>
  <div class="field">
    <label>Missing Accessories (if any)</label>
    <input type="text" name="missing_accessories" value="<?= e($post['missing_accessories'] ?? '') ?>" placeholder="e.g. None, or missing floor mat / EWD / spare key">
  </div>
  <div class="field">
    <label>Return Inspection Remarks</label>
    <textarea name="remarks" rows="2" placeholder="Additional check-in inspection remarks..."><?= e($post['remarks'] ?? '') ?></textarea>
  </div>
  <div class="field">
    <label>Attach Post-Return Photos (JPG, PNG, or WebP &mdash; multiple allowed, max 5 MB each)</label>
    <input type="file" name="post_photos[]" multiple accept="image/jpeg,image/png,image/webp">
  </div>

  <?php if (!empty($postPhotos)): ?>
    <div style="display:flex; flex-wrap:wrap; gap:10px; margin-bottom:14px;">
      <?php foreach ($postPhotos as $ph): ?>
        <a href="<?= BASE_URL . e($ph) ?>" target="_blank" style="display:block; border:1px solid #cbd5e1; border-radius:8px; overflow:hidden; width:120px; height:86px;">
          <img src="<?= BASE_URL . e($ph) ?>" alt="Post-Return Photo" style="width:100%; height:100%; object-fit:cover; display:block;">
        </a>
      <?php endforeach; ?>
    </div>
  <?php endif; ?>

  <button type="submit" class="btn-d"><i class="fa-solid fa-clipboard-list"></i> Save Post-Return Inspection</button>
</form>

<!-- SECTION 3: DAMAGE REPORTS (DOCUMENTED SEPARATELY FROM AUTOMATIC BILLING) -->
<div class="card" id="damageReportsSection" style="scroll-margin-top:80px;">
  <div style="display:flex; justify-content:space-between; align-items:center; flex-wrap:wrap; gap:8px; margin-bottom:10px;">
    <div>
      <h2 style="margin:0 0 3px; font-size:17px;">3. Vehicle Damage Reports (<?= count($damageReports) ?>)</h2>
      <p class="sub" style="margin:0;">Log new damage found upon return, attach supporting photos, track estimated vs. final approved repair costs, and document review status.</p>
    </div>
  </div>

  <div style="background:#eff6ff; border:1px solid #bfdbfe; border-left:4px solid #0284c7; border-radius:8px; padding:11px 14px; font-size:12.5px; color:#1e3a8a; margin-bottom:16px; line-height:1.5;">
    <i class="fa-solid fa-shield-halved" style="color:#0284c7; margin-right:5px;"></i>
    <strong>No Automatic Charging Policy:</strong> Creating or updating a damage report documents evidence only and <strong>does not automatically charge the customer</strong>. Responsibility and any final charges must be reviewed and documented in accordance with the signed Rental Contract and applicable insurance terms before settlement.
  </div>

  <!-- Create New Damage Report Form -->
  <form method="post" enctype="multipart/form-data" style="background:#f8fafc; border:1px solid #e2e8f0; border-radius:10px; padding:16px; margin-bottom:18px;">
    <?= csrf_field() ?>
    <input type="hidden" name="id" value="<?= $resId ?>">
    <input type="hidden" name="form_op" value="create_damage_report">
    <h3 style="margin:0 0 12px; font-size:14.5px;"><i class="fa-solid fa-plus-circle" style="color:#dc2626; margin-right:5px;"></i>Create New Damage Report</h3>

    <div class="row2">
      <div class="field">
        <label>Damage Summary / Title <span style="color:#dc2626">*</span></label>
        <input type="text" name="title" required maxlength="160" placeholder="e.g. Rear bumper dent and paint scrape">
      </div>
      <div class="field">
        <label>Severity</label>
        <select name="severity">
          <option value="Minor">Minor</option>
          <option value="Moderate">Moderate</option>
          <option value="Major">Major</option>
        </select>
      </div>
    </div>
    <div class="field">
      <label>Detailed Description <span style="color:#dc2626">*</span></label>
      <textarea name="description" rows="3" required placeholder="Describe location, size, and comparison against pre-release inspection record..."></textarea>
    </div>
    <div class="row2">
      <div class="field">
        <label>Estimated Repair Cost (₱ PHP, Optional)</label>
        <input type="number" step="0.01" min="0" name="estimated_repair_cost" placeholder="Initial quotation / estimate">
      </div>
      <div class="field">
        <label>Final Approved Repair Cost (₱ PHP, Separate)</label>
        <input type="number" step="0.01" min="0" name="final_approved_cost" placeholder="Leave blank until formally approved">
      </div>
      <div class="field">
        <label>Recorded Repair Expenses (₱ PHP, Optional)</label>
        <input type="number" step="0.01" min="0" name="repair_expenses" placeholder="Actual shop repair expense">
      </div>
      <div class="field">
        <label>Responsibility Determination</label>
        <select name="responsibility_determination">
          <?php foreach ($respOpts as $rk => $rl): ?>
            <option value="<?= e($rk) ?>"><?= e($rl) ?></option>
          <?php endforeach; ?>
        </select>
      </div>
      <div class="field">
        <label>Report Status / Resolution</label>
        <select name="status">
          <?php foreach ($statusOpts as $sk => $sm): ?>
            <option value="<?= e($sk) ?>"><?= e($sm['label']) ?></option>
          <?php endforeach; ?>
        </select>
      </div>
      <div class="field">
        <label>Supporting Photos (JPG, PNG, WebP)</label>
        <input type="file" name="damage_photos[]" multiple accept="image/jpeg,image/png,image/webp">
      </div>
    </div>
    <div class="field">
      <label>Admin Review Remarks / Insurance &amp; Contract Notes</label>
      <textarea name="admin_remarks" rows="2" placeholder="Document contract clause review, insurance coverage applicability, or customer discussion..."></textarea>
    </div>
    <button type="submit" class="btn-b"><i class="fa-solid fa-file-circle-plus"></i> Log Damage Report (No Auto-Charge)</button>
  </form>

  <!-- Existing Damage Reports -->
  <?php if (empty($damageReports)): ?>
    <p class="sub" style="margin:0;">No damage reports have been filed for this booking.</p>
  <?php else: ?>
    <?php foreach ($damageReports as $dr):
      $stMeta = $statusOpts[$dr['status']] ?? $statusOpts['reported'];
      $drPhotos = decode_local_photos_json($dr['photos_json'] ?? '');
    ?>
      <div style="border:1.5px solid #e2e8f0; border-radius:12px; padding:16px; margin-bottom:14px; background:#ffffff;">
        <div style="display:flex; justify-content:space-between; align-items:flex-start; flex-wrap:wrap; gap:8px; margin-bottom:10px;">
          <div>
            <span style="font-size:11px; font-weight:800; color:#475569; background:#f1f5f9; padding:2px 8px; border-radius:5px;"><?= e($dr['report_code']) ?></span>
            <span style="font-size:11px; font-weight:800; color:#b91c1c; background:#fee2e2; padding:2px 8px; border-radius:5px; margin-left:4px;"><?= e($dr['severity']) ?></span>
            <h4 style="margin:6px 0 2px; font-size:15px; color:#0f172a;"><?= e($dr['title']) ?></h4>
            <small class="sub">Logged <?= date('M j, Y · g:i A', strtotime($dr['created_at'])) ?> PHT by <?= e($dr['reported_by_name']) ?></small>
          </div>
          <span style="font-size:11.5px; font-weight:800; padding:4px 10px; border-radius:999px; background:<?= e($stMeta['bg']) ?>; border:1px solid <?= e($stMeta['border']) ?>; color:<?= e($stMeta['color']) ?>;">
            <?= e($stMeta['label']) ?>
          </span>
        </div>

        <p style="margin:0 0 10px; font-size:13px; color:#334155; line-height:1.5;"><?= e($dr['description']) ?></p>

        <?php if (!empty($drPhotos)): ?>
          <div style="display:flex; flex-wrap:wrap; gap:8px; margin-bottom:12px;">
            <?php foreach ($drPhotos as $ph): ?>
              <a href="<?= BASE_URL . e($ph) ?>" target="_blank" style="display:block; border:1px solid #cbd5e1; border-radius:8px; overflow:hidden; width:110px; height:80px;">
                <img src="<?= BASE_URL . e($ph) ?>" alt="Damage Evidence Photo" style="width:100%; height:100%; object-fit:cover; display:block;">
              </a>
            <?php endforeach; ?>
          </div>
        <?php endif; ?>

        <!-- Review & Update Form -->
        <form method="post" enctype="multipart/form-data" style="border-top:1px solid #f1f5f9; padding-top:12px; margin-top:10px;">
          <?= csrf_field() ?>
          <input type="hidden" name="id" value="<?= $resId ?>">
          <input type="hidden" name="form_op" value="update_damage_report">
          <input type="hidden" name="damage_report_id" value="<?= (int)$dr['id'] ?>">

          <div class="row2">
            <div class="field" style="margin-bottom:8px;">
              <label>Estimated Repair Cost (₱)</label>
              <input type="number" step="0.01" min="0" name="estimated_repair_cost" value="<?= $dr['estimated_repair_cost'] !== null ? e($dr['estimated_repair_cost']) : '' ?>">
            </div>
            <div class="field" style="margin-bottom:8px;">
              <label>Final Approved Repair Cost (₱, Separate)</label>
              <input type="number" step="0.01" min="0" name="final_approved_cost" value="<?= $dr['final_approved_cost'] !== null ? e($dr['final_approved_cost']) : '' ?>">
            </div>
            <div class="field" style="margin-bottom:8px;">
              <label>Recorded Repair Expenses (₱)</label>
              <input type="number" step="0.01" min="0" name="repair_expenses" value="<?= $dr['repair_expenses'] !== null ? e($dr['repair_expenses']) : '' ?>">
            </div>
            <div class="field" style="margin-bottom:8px;">
              <label>Severity</label>
              <select name="severity">
                <?php foreach (['Minor', 'Moderate', 'Major'] as $sv): ?>
                  <option value="<?= $sv ?>" <?= $dr['severity'] === $sv ? 'selected' : '' ?>><?= $sv ?></option>
                <?php endforeach; ?>
              </select>
            </div>
            <div class="field" style="margin-bottom:8px;">
              <label>Responsibility Determination</label>
              <select name="responsibility_determination">
                <?php foreach ($respOpts as $rk => $rl): ?>
                  <option value="<?= e($rk) ?>" <?= $dr['responsibility_determination'] === $rk ? 'selected' : '' ?>><?= e($rl) ?></option>
                <?php endforeach; ?>
              </select>
            </div>
            <div class="field" style="margin-bottom:8px;">
              <label>Status / Resolution</label>
              <select name="status">
                <?php foreach ($statusOpts as $sk => $sm): ?>
                  <option value="<?= e($sk) ?>" <?= $dr['status'] === $sk ? 'selected' : '' ?>><?= e($sm['label']) ?></option>
                <?php endforeach; ?>
              </select>
            </div>
          </div>
          <div class="field" style="margin-bottom:8px;">
            <label>Admin Review Remarks</label>
            <textarea name="admin_remarks" rows="2"><?= e($dr['admin_remarks'] ?? '') ?></textarea>
          </div>
          <div class="field" style="margin-bottom:10px;">
            <label>Attach Additional Supporting Photos (Optional)</label>
            <input type="file" name="update_damage_photos[]" multiple accept="image/jpeg,image/png,image/webp">
          </div>
          <button type="submit" class="btn-o btn-sm"><i class="fa-solid fa-floppy-disk"></i> Save Report Review &amp; Status</button>
        </form>
      </div>
    <?php endforeach; ?>
  <?php endif; ?>
</div>

<?php require __DIR__ . '/../includes/admin_footer.php'; ?>
