<?php
$pageTitle = 'Rental Receipt'; $nav = 'rentals';
require_once __DIR__ . '/../includes/admin_header.php';
require_once __DIR__ . '/../includes/admin_booking.php';
$b = load_booking($pdo, $_GET['id'] ?? 0);
$st = $b['status'];
$heading = ['pending' => 'Receipt for a Pending Request', 'reserved' => 'Receipt for a Reserved Vehicle', 'en_route' => 'Receipt for an Approved Vehicle',
            'returned' => 'Receipt for a Returned Vehicle', 'completed' => 'Receipt for a Completed Rental', 'rejected' => 'Rejected Request', 'cancelled' => 'Cancelled Booking'][$st] ?? 'Rental Receipt';
$vehImgUrl = vehicle_image_url($b['image_path'] ?: $b['image_url']);
$payMethodAdm = $b['payment_method'] ?: 'Cash on Pickup';
$payStatusAdm = $b['payment_status'] ?: 'pending';
$payRefAdm = $b['payment_reference'] ?? '';
$appliedRateAdm = get_reservation_applied_rate($b);
$svcTypeAdm = $b['service_type'] ?? 'self_drive';
$drvLocAdm = $b['driving_location'] ?? 'city';
$driverFeeAdm = (float)($b['driver_fee'] ?? 0);
$tollKeyAdm = $b['toll_responsibility'] ?? 'renter_pays';
$tollMetaAdm = get_toll_policy_meta($tollKeyAdm);
$tollAmtAdm = ($b['toll_fee_amount'] !== null && $b['toll_fee_amount'] !== '') ? (float)$b['toll_fee_amount'] : null;
$tollNotesAdm = trim((string)($b['toll_notes'] ?? ''));
$canEditTollAdm = !in_array($st, ['completed', 'cancelled', 'rejected'], true);
$allTollOptsAdm = get_toll_responsibility_options();
?>
<div class="crumb noprint"><a href="<?= $A ?>rentals.php">Rentals</a> &rsaquo; <?= e($b['reference_code']) ?></div>
<div style="display:flex;justify-content:space-between;gap:10px;flex-wrap:wrap" class="noprint"><div><span class="badge b-blue">FLEET BOOKING RECORD</span><h1 class="t" style="margin-top:6px"><?= e($heading) ?></h1></div>
  <div class="act"><button class="btn-o" data-print><i class="fa-solid fa-print"></i> Print Receipt</button></div></div>
<div class="split">
  <div class="card">
    <div class="kv"><div><small>Status</small><?= status_badge($st) ?><?php if (!empty($b['is_same_day'])): ?> <span style="display:inline-block;margin-left:4px;font-size:10px;font-weight:800;padding:2px 7px;border-radius:4px;background:#ffedd5;border:1px solid #fdba74;color:#c2410c;">SAME-DAY</span><?php endif; ?></div><div><small>Rental ID</small><b><?= e($b['reference_code']) ?></b></div><div><small>Customer</small><?= e($b['cust_name']) ?></div><div><small>Date issued</small><?= date('M j, Y g:i A', strtotime($b['created_at'])) ?></div></div>
    <div class="grid2" style="margin-bottom:16px"><div style="height:170px;border-radius:12px;background:url('<?= e($vehImgUrl) ?>') center/cover #f1f5f9"></div>
      <div><h3 style="margin:0"><?= e(($b['brand'] ?: $b['make']) . ' ' . $b['model']) ?></h3><p class="sub">Plate <?= e($b['plate_number']) ?><br><?= e($b['transmission']) ?> &middot; <?= e($b['fuel_type']) ?> &middot; <?= (int)($b['seating_capacity'] ?: $b['seats']) ?> seats</p><b><?= money($appliedRateAdm) ?></b> / day agreed rate<br><span class="badge b-blue" style="margin-top:6px;display:inline-block;"><?= e(service_type_label($svcTypeAdm)) ?> &middot; <?= e(driving_location_label($drvLocAdm)) ?></span></div></div>
    <div class="kv"><div><small>Pick-up</small><?= date('M j, Y g:i A', strtotime($b['pickup_date'])) ?><br><?= e($b['pickup_location']) ?></div><div><small>Return</small><?= date('M j, Y g:i A', strtotime($b['return_date'])) ?><br><?= e($b['return_location']) ?></div><div><small>Duration</small><?= (int)$b['days'] ?> day(s)</div><div><small>Payment</small><b><?= e($payMethodAdm) ?></b> (<?= e(ucfirst($payStatusAdm)) ?>)<?php if ($payRefAdm !== ''): ?><br><small>Ref: <?= e($payRefAdm) ?></small><?php endif; ?></div></div>
    <h3>Itemized settlement details</h3>
    <div class="line"><span>Service &amp; Driving Location</span><b><?= e(service_type_label($svcTypeAdm)) ?> &middot; <?= e(driving_location_label($drvLocAdm)) ?></b></div>
    <div class="line"><span>Toll Fee Responsibility</span><b style="color:<?= e($tollMetaAdm['badge_color']) ?>;"><?= e($tollMetaAdm['label']) ?></b></div>
    <div class="line"><span>Base rental price (<?= (int)$b['days'] ?> day(s))</span><b><?= money($b['base_amount']) ?></b></div>
    <?php if ($svcTypeAdm === 'with_driver' || $driverFeeAdm > 0): ?><div class="line"><span>Driver fee</span><b><?= $driverFeeAdm > 0 ? money($driverFeeAdm) : 'Included' ?></b></div><?php endif; ?>
    <div class="line"><span>VAT (12%)</span><b><?= money($b['vat_amount']) ?></b></div>
    <?php if ($tollAmtAdm !== null && $tollAmtAdm > 0): ?><div class="line"><span>Confirmed post-trip toll fees</span><b><?= money($tollAmtAdm) ?></b></div><?php endif; ?>
    <?php if ($b['damage_charge'] > 0): ?><div class="line"><span>Damage charges</span><b><?= money($b['damage_charge']) ?></b></div><?php endif; ?>
    <?php if ($b['discount'] > 0): ?><div class="line"><span>Discount</span><b>- <?= money($b['discount']) ?></b></div><?php endif; ?>
    <div class="total"><span><?= $st === 'completed' ? 'TOTAL SETTLED AMOUNT' : 'TOTAL PRE-AUTHORIZATION' ?></span><b><?= money($b['final_total'] ?? ($b['total_price'] + ($tollAmtAdm ?? 0) + $b['damage_charge'] - $b['discount'])) ?></b></div>
    <div class="line"><span>Refundable security deposit</span><b><?= money($b['deposit_amount']) ?> hold</b></div>
    <div style="margin-top:12px; padding:12px 14px; border-radius:10px; background:<?= e($tollMetaAdm['badge_bg']) ?>; border:1px solid <?= e($tollMetaAdm['badge_border']) ?>; font-size:12.5px; color:#1e293b;">
      <div style="font-weight:800; color:<?= e($tollMetaAdm['badge_color']) ?>; margin-bottom:3px;"><i class="fa-solid fa-road-barrier"></i> Rental Contract &mdash; Agreed Toll Fee Clause</div>
      <div><?= e($tollMetaAdm['contract_clause']) ?></div>
      <?php if ($tollNotesAdm !== ''): ?>
        <div style="margin-top:8px; padding-top:8px; border-top:1px dashed <?= e($tollMetaAdm['badge_border']) ?>; font-size:11.5px; color:#334155;">
          <strong>Recorded Agreement Changes:</strong>
          <div style="white-space:pre-line; margin-top:3px;"><?= e($tollNotesAdm) ?></div>
        </div>
      <?php endif; ?>
    </div>
    <?php if ($st === 'rejected'): ?><div class="note">Rejected: <?= e($b['rejection_reason']) ?></div><?php endif; ?>
    <div class="act noprint" style="margin-top:16px">
      <?php if (is_confirmed_booking_status($st)): ?><a class="btn-b" href="<?= $A ?>contract.php?id=<?= (int)$b['id'] ?>"><i class="fa-solid fa-file-contract"></i> Rental Contract</a><?php endif; ?>
      <?php if (is_confirmed_booking_status($st)): ?><a class="btn-o" href="<?= $A ?>inspection.php?id=<?= (int)$b['id'] ?>"><i class="fa-solid fa-clipboard-check"></i> Inspections &amp; Damage</a><?php endif; ?>
      <?php if ($b['user_id']): ?><form method="post" action="<?= $A ?>action.php"><?= csrf_field() ?><input type="hidden" name="op" value="send_receipt"><input type="hidden" name="id" value="<?= (int)$b['id'] ?>"><input type="hidden" name="back" value="admin/receipt.php?id=<?= (int)$b['id'] ?>"><button class="btn-b">Send To User</button></form><?php endif; ?>
      <?php if ($st === 'pending'): ?><a class="btn-d" href="<?= $A ?>requests.php">Review request</a><?php endif; ?>
      <?php if ($st === 'reserved'): ?><form method="post" action="<?= $A ?>action.php"><?= csrf_field() ?><input type="hidden" name="op" value="dispatch"><input type="hidden" name="id" value="<?= (int)$b['id'] ?>"><input type="hidden" name="back" value="admin/receipt.php?id=<?= (int)$b['id'] ?>"><button class="btn-d">Dispatch vehicle</button></form><?php endif; ?>
      <?php if ($st === 'en_route'): ?><a class="btn-d" href="<?= $A ?>record_return.php?id=<?= (int)$b['id'] ?>">Record Return</a><?php endif; ?>
      <?php if (in_array($st, ['returned', 'completed'])): ?><a class="btn-d" href="<?= $A ?>damage.php?id=<?= (int)$b['id'] ?>">Damage &amp; Final Charges</a><?php endif; ?>
      <a class="btn-o" href="<?= $A ?>rentals.php">Back to rentals</a>
    </div>
  </div>
  <div>
    <div class="card"><h3>Customer</h3><p style="margin:0"><b><?= e($b['cust_name']) ?></b><br><?= e($b['cust_email'] ?? '') ?><br><?= e($b['driver_phone'] ?: $b['cust_phone']) ?><br>License: <?= e($b['driver_license'] ?: '—') ?></p>
      <?php if (!empty($b['terms_version_code'])): ?>
        <div style="margin-top:10px; padding-top:10px; border-top:1px solid #f1f5f9; font-size:12px; color:#334155;">
          <i class="fa-solid fa-scale-balanced" style="color:#0284c7; margin-right:4px;"></i>
          <strong>Accepted Terms:</strong>
          <a href="<?= BASE_URL ?>terms.php?version=<?= urlencode($b['terms_version_code']) ?>" target="_blank" style="color:#0284c7; font-weight:700; text-decoration:underline;"><?= e($b['terms_version_code']) ?></a>
          <?php if (!empty($b['terms_accepted_at'])): ?>
            <div style="font-size:11px; color:#64748b; margin-top:2px;">Accepted <?= date('M j, Y · g:i A', strtotime($b['terms_accepted_at'])) ?> PHT</div>
          <?php endif; ?>
        </div>
      <?php endif; ?>
    </div>

    <div class="card noprint">
      <h3><i class="fa-solid fa-road-barrier" style="color:#0284c7; margin-right:5px;"></i>Toll Fee Arrangement</h3>
      <p class="sub" style="margin:0 0 10px;">Current agreement: <strong style="color:<?= e($tollMetaAdm['badge_color']) ?>;"><?= e($tollMetaAdm['label']) ?></strong></p>
      <?php if ($canEditTollAdm): ?>
        <form method="post" action="<?= $A ?>action.php">
          <?= csrf_field() ?>
          <input type="hidden" name="op" value="update_toll_policy">
          <input type="hidden" name="id" value="<?= (int)$b['id'] ?>">
          <input type="hidden" name="back" value="admin/receipt.php?id=<?= (int)$b['id'] ?>">
          <div class="field" style="margin-bottom:8px;">
            <label style="font-size:12px;">Select Agreed Toll Arrangement</label>
            <select name="toll_responsibility" required>
              <?php foreach ($allTollOptsAdm as $tk => $tMeta): ?>
                <option value="<?= e($tk) ?>" <?= $tollKeyAdm === $tk ? 'selected' : '' ?>><?= e($tMeta['label']) ?></option>
              <?php endforeach; ?>
            </select>
          </div>
          <div class="field" style="margin-bottom:10px;">
            <label style="font-size:12px;">Agreed Change Note (Optional)</label>
            <input type="text" name="toll_note" maxlength="200" placeholder="e.g. Agreed with customer to cover Skyway tolls">
          </div>
          <button type="submit" class="btn-b btn-sm" style="width:100%;">Update &amp; Log Toll Agreement</button>
        </form>
      <?php else: ?>
        <p class="sub" style="margin:0; font-size:12px;">Finalized bookings preserve their agreed toll fee terms permanently.</p>
      <?php endif; ?>
    </div>
    <?php if (!in_array($st, ['rejected', 'cancelled'], true)): ?>
    <div class="card"><h3>Vehicle checklist</h3>
      <?php if (in_array($st, ['pending', 'reserved'], true)): ?>
        <div class="line"><span>Current odometer</span><b><?= number_format((int)($b['v_odometer'] ?? 0)) ?> km</b></div>
        <div class="line"><span>Odometer out</span><span style="color:#64748b;font-size:12.5px;font-style:italic">Recorded on dispatch</span></div>
        <div class="line"><span>Odometer in</span><span style="color:#64748b;font-size:12.5px;font-style:italic">Recorded on return</span></div>
        <div class="line"><span>Fuel level in</span><span style="color:#64748b;font-size:12.5px;font-style:italic">Recorded on return</span></div>
      <?php elseif ($st === 'en_route'): ?>
        <?php $odoOutDisp = !empty($b['odometer_out']) ? (int)$b['odometer_out'] : (int)($b['v_odometer'] ?? 0); ?>
        <div class="line"><span>Odometer out</span><b><?= number_format($odoOutDisp) ?> km</b></div>
        <div class="line"><span>Odometer in</span><span style="color:#64748b;font-size:12.5px;font-style:italic">Pending return check-in</span></div>
        <div class="line"><span>Fuel level in</span><span style="color:#64748b;font-size:12.5px;font-style:italic">Pending return check-in</span></div>
      <?php else: ?>
        <?php
          $odoOutVal = !empty($b['odometer_out']) ? (int)$b['odometer_out'] : null;
          $odoInVal  = !empty($b['odometer_in']) ? (int)$b['odometer_in'] : null;
          $distDriven = ($odoOutVal !== null && $odoInVal !== null && $odoInVal >= $odoOutVal) ? ($odoInVal - $odoOutVal) : null;
        ?>
        <div class="line"><span>Odometer out</span><b><?= $odoOutVal !== null ? number_format($odoOutVal) . ' km' : '—' ?></b></div>
        <div class="line"><span>Odometer in</span><b><?= $odoInVal !== null ? number_format($odoInVal) . ' km' : '—' ?></b></div>
        <?php if ($distDriven !== null): ?>
          <div class="line"><span>Distance driven</span><b><?= number_format($distDriven) ?> km</b></div>
        <?php endif; ?>
        <div class="line"><span>Fuel level in</span><b><?= e($b['fuel_level'] ?: '—') ?></b></div>
      <?php endif; ?>
    </div>
    <?php endif; ?>
  </div>
</div>
<?php require __DIR__ . '/../includes/admin_footer.php'; ?>
