<?php
$pageTitle = 'Damage Overview & Final Charges'; $nav = 'rentals';
require_once __DIR__ . '/../includes/admin_header.php';
require_once __DIR__ . '/../includes/admin_booking.php';
$b = load_booking($pdo, $_GET['id'] ?? $_POST['id'] ?? 0);
if (!in_array($b['status'], ['returned', 'completed'])) { flash_set('error', 'Record the vehicle return first.'); redirect('admin/receipt.php?id=' . (int)$b['id']); }
$settled = $b['status'] === 'completed';

if ($_SERVER['REQUEST_METHOD'] === 'POST' && !$settled) {
    csrf_check('admin/damage.php?id=' . (int)$b['id']);
    $desc = trim($_POST['damage_description'] ?? '');
    $sev  = in_array($_POST['damage_severity'] ?? '', ['Minor', 'Moderate', 'Major']) ? $_POST['damage_severity'] : null;
    $dmg  = max(0, (float)($_POST['damage_charge'] ?? 0));
    $tollRaw = trim((string)($_POST['toll_fee_amount'] ?? ''));
    $tollFee = ($tollRaw !== '' && is_numeric($tollRaw)) ? max(0, round((float)$tollRaw, 2)) : null;
    $disc = max(0, (float)($_POST['discount'] ?? 0));
    $final = max(0, round($b['total_price'] + $dmg + ($tollFee ?? 0) - $disc, 2));
    $pdo->prepare("UPDATE reservations SET damage_description=?, damage_severity=?, damage_charge=?, toll_fee_amount=?, discount=? WHERE id=?")->execute([$desc !== '' ? $desc : null, $sev, $dmg, $tollFee, $disc, $b['id']]);
    $op = $_POST['op'] ?? 'save';
    if ($op === 'settle') {
        $nowPht = date('Y-m-d H:i:s');
        $pdo->prepare("UPDATE reservations SET status='completed', payment_status='verified', final_total=?, settled_at=? WHERE id=?")->execute([$final, $nowPht, $b['id']]);
        if ($b['user_id']) add_notification($pdo, $b['user_id'], 'customer', 'payment', 'Final charges settled — ' . money($final), 'Rental ' . $b['reference_code'] . ' is complete. Your security deposit is released.', 'customer/charges.php?ref=' . $b['reference_code']);
        flash_set('success', 'Settlement confirmed. Rental completed.');
        redirect('admin/rentals.php?tab=completed');
    }
    if ($op === 'send' && $b['user_id']) {
        add_notification($pdo, $b['user_id'], 'customer', 'payment', 'Charges breakdown available', 'See the damage overview and final charges for ' . $b['reference_code'] . '.', 'customer/charges.php?ref=' . $b['reference_code']);
        flash_set('success', 'Charges sent to the customer.');
    } else { flash_set('success', 'Damage and settlement details saved.'); }
    redirect('admin/damage.php?id=' . $b['id']);
}
$tollAmtDmg = ($b['toll_fee_amount'] !== null && $b['toll_fee_amount'] !== '') ? (float)$b['toll_fee_amount'] : 0.0;
$final = $settled ? $b['final_total'] : max(0, round($b['total_price'] + $b['damage_charge'] + $tollAmtDmg - $b['discount'], 2));
$dis = $settled ? 'disabled' : '';
?>
<div class="crumb"><a href="<?= $A ?>rentals.php">Rentals</a> &rsaquo; Check-in &rsaquo; Damage audit &amp; settlement</div>
<form method="post" class="split"><?= csrf_field() ?><input type="hidden" name="id" value="<?= (int)$b['id'] ?>">
  <div>
    <div class="card"><h1 class="t">Damage Overview &amp; Final Charges Breakdown</h1>
      <p class="sub">Contract <?= e($b['reference_code']) ?> &middot; <?= e($b['make'] . ' ' . $b['model']) ?> &middot; Renter: <?= e($b['cust_name']) ?> <?= $settled ? '<span class="badge b-green">Settled</span>' : '' ?></p>
      <div class="act" style="margin-top:8px;">
        <a class="btn-o btn-sm" href="<?= $A ?>inspection.php?id=<?= (int)$b['id'] ?>"><i class="fa-solid fa-clipboard-check"></i> Inspections &amp; Damage Reports</a>
        <a class="btn-o btn-sm" href="<?= $A ?>contract.php?id=<?= (int)$b['id'] ?>"><i class="fa-solid fa-file-contract"></i> Rental Contract</a>
      </div>
    </div>
    <?php
      $linkedDmgReports = get_booking_damage_reports($pdo, (int)$b['id']);
      $linkedDmgStats = get_damage_report_status_options();
      $linkedDmgResps = get_damage_responsibility_options();
      if (!empty($linkedDmgReports)):
    ?>
    <div class="card">
      <h3 style="margin-top:0;"><i class="fa-solid fa-file-shield" style="color:#0284c7; margin-right:5px;"></i>Linked Damage Reports (Reference Only &mdash; Not Auto-Charged)</h3>
      <?php foreach ($linkedDmgReports as $ldr): $lsm = $linkedDmgStats[$ldr['status']] ?? $linkedDmgStats['reported']; ?>
        <div style="border:1px solid #e2e8f0; border-radius:8px; padding:10px 12px; margin-bottom:8px; font-size:12.5px;">
          <div style="display:flex; justify-content:space-between; gap:8px; flex-wrap:wrap;">
            <strong><?= e($ldr['report_code']) ?>: <?= e($ldr['title']) ?> (<?= e($ldr['severity']) ?>)</strong>
            <span style="font-size:11px; font-weight:700; padding:2px 8px; border-radius:999px; background:<?= e($lsm['bg']) ?>; color:<?= e($lsm['color']) ?>;"><?= e($lsm['label']) ?></span>
          </div>
          <div style="color:#475569; margin-top:4px;">
            Estimated: <strong><?= $ldr['estimated_repair_cost'] !== null ? money($ldr['estimated_repair_cost']) : '—' ?></strong> &middot;
            Final Approved: <strong><?= $ldr['final_approved_cost'] !== null ? money($ldr['final_approved_cost']) : 'Pending' ?></strong> &middot;
            Responsibility: <strong><?= e($linkedDmgResps[$ldr['responsibility_determination']] ?? $ldr['responsibility_determination']) ?></strong>
          </div>
        </div>
      <?php endforeach; ?>
    </div>
    <?php endif; ?>
    <div class="card"><h3>Damage overview</h3>
      <div class="row2">
        <div class="field"><label>Severity</label><select name="damage_severity" <?= $dis ?>><option value="">None</option><?php foreach (['Minor', 'Moderate', 'Major'] as $s): ?><option <?= $b['damage_severity'] === $s ? 'selected' : '' ?>><?= $s ?></option><?php endforeach; ?></select></div>
        <div class="field"><label>Repair tariff (₱)</label><input type="number" step="0.01" min="0" name="damage_charge" value="<?= e($b['damage_charge']) ?>" <?= $dis ?>></div>
      </div>
      <div class="field"><label>Detailed description &amp; technical notes</label><textarea name="damage_description" rows="4" <?= $dis ?>><?= e($b['damage_description']) ?></textarea></div>
      <div class="kv"><div><small>Odometer turn-in</small><?= number_format($b['odometer_in']) ?> km</div><div><small>Fuel level returned</small><?= e($b['fuel_level']) ?></div><div><small>Returned</small><?= date('M j, g:i A', strtotime($b['returned_at'])) ?></div></div>
    </div>
  </div>
  <?php
    $appliedRateDmg = get_reservation_applied_rate($b);
    $svcTypeDmg = $b['service_type'] ?? 'self_drive';
    $drvLocDmg = $b['driving_location'] ?? 'city';
    $driverFeeDmg = (float)($b['driver_fee'] ?? 0);
    $tollMetaDmg = get_toll_policy_meta($b['toll_responsibility'] ?? 'renter_pays');
  ?>
  <div class="card"><h3>Fiscal breakdown</h3>
    <div class="line"><span>Service &amp; location</span><b><?= e(service_type_short_label($svcTypeDmg)) ?> &middot; <?= e(driving_location_short_label($drvLocDmg)) ?></b></div>
    <div class="line"><span>Toll responsibility</span><b style="color:<?= e($tollMetaDmg['badge_color']) ?>;"><?= e($tollMetaDmg['short']) ?></b></div>
    <div class="line"><span>Agreed price per day</span><b><?= money($appliedRateDmg) ?></b></div>
    <div class="line"><span>Rented days</span><b><?= (int)$b['days'] ?></b></div>
    <?php if ($svcTypeDmg === 'with_driver' || $driverFeeDmg > 0): ?><div class="line"><span>Driver fee</span><b><?= $driverFeeDmg > 0 ? money($driverFeeDmg) : 'Included' ?></b></div><?php endif; ?>
    <div class="line"><span>Base rental + VAT</span><b><?= money($b['total_price']) ?></b></div>
    <div class="line"><span>Damage charges</span><b><?= money($b['damage_charge']) ?></b></div>
    <?php if ($tollAmtDmg > 0): ?><div class="line"><span>Confirmed post-trip toll fees</span><b><?= money($tollAmtDmg) ?></b></div><?php endif; ?>
    <div class="field" style="margin-top:12px">
      <label>Confirmed Post-Trip Toll Fee (₱, Optional)</label>
      <input type="number" step="0.01" min="0" name="toll_fee_amount" value="<?= $b['toll_fee_amount'] !== null ? e($b['toll_fee_amount']) : '' ?>" placeholder="Leave blank unless verified post-trip" <?= $dis ?>>
      <small style="font-size:11px; color:#64748b;">Only enter actual verified RFID / tollway receipt charges (never an estimate).</small>
    </div>
    <div class="field" style="margin-top:10px"><label>Discount (₱)</label><input type="number" step="0.01" min="0" name="discount" value="<?= e($b['discount']) ?>" <?= $dis ?>></div>
    <div class="total"><span>OVERALL TOTAL COST<br><small>All VAT inclusive</small></span><b><?= money($final) ?></b></div>
    <p class="sub">Security deposit <?= money($b['deposit_amount']) ?> — ready for release after settlement.</p>
    <?php if (!$settled): ?>
      <p class="sub" style="font-size:12px">Press "Save" to refresh the total after editing the amounts.</p>
      <button class="btn-o btn-full" name="op" value="save" style="margin-bottom:8px">Save damage details</button>
      <button class="btn-d btn-full" name="op" value="settle" style="margin-bottom:8px"><i class="fa-solid fa-circle-check"></i> Confirm Settlement</button>
      <button class="btn-b btn-full" name="op" value="send"><i class="fa-solid fa-paper-plane"></i> Send To User</button>
    <?php else: ?><a class="btn-o btn-full" href="<?= $A ?>rentals.php?tab=returned">Back to rentals</a><?php endif; ?>
  </div>
</form>
<?php require __DIR__ . '/../includes/admin_footer.php'; ?>
