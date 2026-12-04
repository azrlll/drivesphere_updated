<?php
$pageTitle = 'Merchant Profile & Corporate Settings'; $nav = 'merchant';
require_once __DIR__ . '/../includes/admin_header.php';
$adminId = admin_user_id();
$me = $pdo->prepare("SELECT * FROM users WHERE id=?"); $me->execute([$adminId]); $me = $me->fetch();

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_check('admin/settings.php');
    $action = $_POST['action'] ?? '';
    if ($action === 'merchant') {
        $name    = trim($_POST['merchant_name'] ?? '');
        $contact = trim($_POST['contact_name'] ?? '');
        $phone   = trim($_POST['phone'] ?? '');
        $email   = trim($_POST['email'] ?? '');
        $address = trim($_POST['address'] ?? '');

        $isPhoneValid = is_valid_ph_phone($phone);

        if ($name === '' || $contact === '' || $phone === '' || $email === '' || $address === '') {
            flash_set('error', 'All Legal Entity & Contact Details fields (Merchant name, Contact person, Business phone, Business email, and Address) are required and cannot be blank.');
        } elseif (!$isPhoneValid) {
            flash_set('error', 'Please enter a valid Philippine business phone number (e.g., +63 917 123 4567, 09171234567, or (02) 8888-3748).');
        } elseif (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
            flash_set('error', 'Please enter a valid business email address.');
        } else {
            $pdo->prepare("UPDATE merchant_profile SET merchant_name=?, contact_name=?, phone=?, email=?, address=? WHERE id=1")
                ->execute([$name, $contact, $phone, $email, $address]);
            flash_set('success', 'Merchant profile saved.');
        }
    } elseif ($action === 'account') {
        $full = trim($_POST['full_name'] ?? ''); $email = trim($_POST['email'] ?? '');
        $dup = $pdo->prepare("SELECT id FROM users WHERE email=? AND id<>?"); $dup->execute([$email, $me['id']]);
        if ($full === '' || !filter_var($email, FILTER_VALIDATE_EMAIL)) flash_set('error', 'Enter your name and a valid email.');
        elseif ($dup->fetch()) flash_set('error', 'That email is used by another account.');
        else {
            $p = explode(' ', $full, 2);
            $pdo->prepare("UPDATE users SET first_name=?, last_name=?, email=? WHERE id=?")->execute([$p[0], $p[1] ?? '-', $email, $me['id']]);
            $_SESSION['admin_user_name'] = $p[0] . ' ' . ($p[1] ?? '-');
            $_SESSION['admin_user_email'] = $email;
            if (($_SESSION['user_role'] ?? '') === 'admin') {
                $_SESSION['user_name'] = $p[0] . ' ' . ($p[1] ?? '-');
                $_SESSION['user_email'] = $email;
            }
            flash_set('success', 'Account details saved.');
        }
    } elseif ($action === 'password') {
        $new = $_POST['new_password'] ?? '';
        if (!password_verify($_POST['current_password'] ?? '', $me['password'])) flash_set('error', 'Current password is incorrect.');
        elseif (strlen($new) < 8 || $new !== ($_POST['confirm_password'] ?? '')) flash_set('error', 'New password must be 8+ characters and match the confirmation.');
        else { $pdo->prepare("UPDATE users SET password=? WHERE id=?")->execute([password_hash($new, PASSWORD_DEFAULT), $me['id']]); flash_set('success', 'Password changed.'); }
    } elseif ($action === 'scheduling_policy') {
        $ohStart = trim($_POST['office_hours_start'] ?? '08:00');
        $ohEnd   = trim($_POST['office_hours_end'] ?? '20:00');
        $advMin  = (float)($_POST['advance_min_hours'] ?? 48);
        $advMax  = (float)($_POST['advance_max_hours'] ?? 72);
        $leadMin = (float)($_POST['lead_time_min_hours'] ?? 1);
        $sdMode  = trim($_POST['same_day_booking_mode'] ?? 'enabled');
        $sdStart = trim($_POST['same_day_hours_start'] ?? $ohStart);
        $sdEnd   = trim($_POST['same_day_hours_end'] ?? '18:00');
        $sdCut   = (float)($_POST['same_day_cutoff_hours'] ?? 1);

        $startTs = strtotime('2000-01-01 ' . $ohStart . ':00');
        $endTs   = strtotime('2000-01-01 ' . $ohEnd . ':00');
        $sdStartTs = strtotime('2000-01-01 ' . $sdStart . ':00');
        $sdEndTs   = strtotime('2000-01-01 ' . $sdEnd . ':00');
        $sdModes = get_same_day_mode_options();

        if (!$startTs || !$endTs || $endTs <= $startTs) {
            flash_set('error', 'Office closing time must be later than office opening time.');
        } elseif ($advMin < 0 || $advMax < $advMin) {
            flash_set('error', 'Maximum advance notice hours must be greater than or equal to minimum advance notice hours.');
        } elseif (!isset($sdModes[$sdMode])) {
            flash_set('error', 'Please select a valid same-day booking mode.');
        } elseif (!$sdStartTs || !$sdEndTs || $sdEndTs <= $sdStartTs || $sdStartTs < $startTs || $sdEndTs > $endTs) {
            flash_set('error', 'Same-day selected hours must be valid and fall within official office operating hours.');
        } elseif ($sdCut < 0.5 || $sdCut > 12) {
            flash_set('error', 'Same-day booking cutoff must be between 0.5 and 12 hours.');
        } else {
            $updSt = $pdo->prepare("INSERT INTO system_settings (setting_key, setting_value) VALUES (?, ?) ON DUPLICATE KEY UPDATE setting_value = VALUES(setting_value)");
            $updSt->execute(['office_hours_start', $ohStart]);
            $updSt->execute(['office_hours_end', $ohEnd]);
            $updSt->execute(['advance_min_hours', (string)$advMin]);
            $updSt->execute(['advance_max_hours', (string)$advMax]);
            $updSt->execute(['lead_time_min_hours', (string)$leadMin]);
            $updSt->execute(['same_day_booking_mode', $sdMode]);
            $updSt->execute(['same_day_hours_start', $sdStart]);
            $updSt->execute(['same_day_hours_end', $sdEnd]);
            $updSt->execute(['same_day_cutoff_hours', (string)$sdCut]);

            // Keep branch records synchronized with global office hours
            $opLabel = date('g:i A', $startTs) . ' – ' . date('g:i A', $endTs);
            $pdo->prepare("UPDATE branches SET opening_time = ?, closing_time = ?, operating_hours = ?")
                ->execute([$ohStart . ':00', $ohEnd . ':00', $opLabel]);

            flash_set('success', 'Fleet operating hours, advance reservation window, and same-day booking policy saved.');
        }
    } elseif ($action === 'toll_policy') {
        $tpSelf = trim($_POST['toll_policy_self_drive'] ?? '');
        $tpDrv  = trim($_POST['toll_policy_with_driver'] ?? '');
        if (!is_valid_toll_responsibility($tpSelf) || !is_valid_toll_responsibility($tpDrv)) {
            flash_set('error', 'Please select valid toll fee responsibility arrangements for both services.');
        } else {
            $updSt = $pdo->prepare("INSERT INTO system_settings (setting_key, setting_value) VALUES (?, ?) ON DUPLICATE KEY UPDATE setting_value = VALUES(setting_value)");
            $updSt->execute(['toll_policy_self_drive', $tpSelf]);
            $updSt->execute(['toll_policy_with_driver', $tpDrv]);
            flash_set('success', 'Default toll fee responsibility policy updated. Existing bookings retain their original agreed terms.');
        }
    } elseif ($action === 'contract_policies') {
        $erKey = trim($_POST['contract_early_return_policy'] ?? 'non_refundable');
        $erDet = trim($_POST['contract_early_return_details'] ?? '');
        $lrRul = trim($_POST['contract_late_return_rules'] ?? '');
        $erOpts = get_early_return_policy_options();
        if (!isset($erOpts[$erKey]) || $erDet === '' || $lrRul === '') {
            flash_set('error', 'Please select an early-return policy and fill in both early-return and late-return policy texts.');
        } else {
            $updSt = $pdo->prepare("INSERT INTO system_settings (setting_key, setting_value) VALUES (?, ?) ON DUPLICATE KEY UPDATE setting_value = VALUES(setting_value)");
            $updSt->execute(['contract_early_return_policy', $erKey]);
            $updSt->execute(['contract_early_return_details', $erDet]);
            $updSt->execute(['contract_late_return_rules', $lrRul]);
            flash_set('success', 'Approved Rental Contract early-return and late-return policies saved. Existing historical contracts remain unchanged.');
        }
    }
    redirect('admin/settings.php');
}
$m = $merchant;
$currOhStart = get_system_setting($pdo, 'office_hours_start', '08:00');
$currOhEnd   = get_system_setting($pdo, 'office_hours_end', '20:00');
$currAdvMin  = get_system_setting($pdo, 'advance_min_hours', '48');
$currAdvMax  = get_system_setting($pdo, 'advance_max_hours', '72');
$currLeadMin = get_system_setting($pdo, 'lead_time_min_hours', '1');
$tollPolicyOpts = get_toll_responsibility_options();
$currTollPolicies = get_service_toll_policies($pdo);
$earlyReturnOpts = get_early_return_policy_options();
$currContractPolicies = get_contract_policy_settings($pdo);
$sameDayModeOpts = get_same_day_mode_options();
$currSameDayCfg = get_same_day_policy_config($pdo);
?>
<div class="crumb"><a href="<?= $A ?>merchant.php">&larr; Back to Merchant Overview</a></div>
<div style="max-width:760px;margin:0 auto">
<h1 class="t">Merchant Profile &amp; Corporate Settings</h1>

<!-- Fleet Scheduling Policy (Phase 2 & Phase 3) -->
<form method="post" class="card">
  <?= csrf_field() ?>
  <input type="hidden" name="action" value="scheduling_policy">
  <div style="display:flex; justify-content:space-between; align-items:center; margin-bottom:12px;">
    <div>
      <h3 style="margin:0 0 4px;">Fleet Operations &amp; Reservation Policy</h3>
      <p style="margin:0; font-size:12px; color:#64748b;">Configure official branch office hours and advance booking policy.</p>
    </div>
    <span class="badge b-blue">OPERATIONS POLICY</span>
  </div>

  <div class="row2">
    <div class="field">
      <label>Office Opening Time (PHT)</label>
      <input type="time" name="office_hours_start" value="<?= e($currOhStart) ?>" required>
      <small style="font-size:11px; color:#64748b;">Standard: 08:00 AM PHT</small>
    </div>
    <div class="field">
      <label>Office Closing Time (PHT)</label>
      <input type="time" name="office_hours_end" value="<?= e($currOhEnd) ?>" required>
      <small style="font-size:11px; color:#64748b;">Standard: 08:00 PM PHT</small>
    </div>
  </div>

  <div class="row2">
    <div class="field">
      <label>Minimum Advance Notice (Hours)</label>
      <input type="number" step="0.5" min="0" max="168" name="advance_min_hours" value="<?= e($currAdvMin) ?>" required>
      <small style="font-size:11px; color:#64748b;">Standard: 24 hours (Set to 0 to permit same-day rush reservations)</small>
    </div>
    <div class="field">
      <label>Maximum Advance Notice (Hours)</label>
      <input type="number" step="0.5" min="1" max="720" name="advance_max_hours" value="<?= e($currAdvMax) ?>" required>
      <small style="font-size:11px; color:#64748b;">Standard: 48 hours</small>
    </div>
  </div>

  <div class="field">
    <label>Minimum Lead Time Before Pickup (Hours)</label>
    <input type="number" step="0.25" min="0" max="24" name="lead_time_min_hours" value="<?= e($currLeadMin) ?>" required>
    <small style="font-size:11px; color:#64748b;">Standard: 1.0 hour minimum cutoff before scheduled vehicle collection (48–72h advance booking option remains preserved for future reservations).</small>
  </div>

  <!-- Same-Day Booking Controls -->
  <div style="margin:14px 0; padding:14px 16px; background:#f8fafc; border:1px solid #cbd5e1; border-radius:10px;">
    <div style="font-weight:800; font-size:13.5px; color:#0f172a; margin-bottom:4px;">
      <i class="fa-solid fa-bolt" style="color:#d97706; margin-right:5px;"></i>Same-Day Booking Controls (Always Pending Admin Approval)
    </div>
    <p style="margin:0 0 12px; font-size:12px; color:#475569;">
      Control whether customers can submit same-day booking requests. Same-day requests are never auto-approved &mdash; an admin must always verify vehicle readiness and confirm or decline.
    </p>
    <div class="row2">
      <div class="field" style="margin-bottom:10px;">
        <label>Same-Day Booking Availability</label>
        <select name="same_day_booking_mode" required>
          <?php foreach ($sameDayModeOpts as $mk => $ml): ?>
            <option value="<?= e($mk) ?>" <?= $currSameDayCfg['mode'] === $mk ? 'selected' : '' ?>><?= e($ml) ?></option>
          <?php endforeach; ?>
        </select>
      </div>
      <div class="field" style="margin-bottom:10px;">
        <label>Same-Day Preparation Cutoff (Hours Before Pickup)</label>
        <input type="number" step="0.5" min="0.5" max="12" name="same_day_cutoff_hours" value="<?= e($currSameDayCfg['cutoff_hours']) ?>" required>
        <small style="font-size:11px; color:#64748b;">Approved default: 1 hour before selected pickup time.</small>
      </div>
      <div class="field" style="margin-bottom:0;">
        <label>Selected Hours Window &mdash; Start (PHT)</label>
        <input type="time" name="same_day_hours_start" value="<?= e($currSameDayCfg['hours_start']) ?>" required>
        <small style="font-size:11px; color:#64748b;">Applied when mode is "Available Only During Selected Hours".</small>
      </div>
      <div class="field" style="margin-bottom:0;">
        <label>Selected Hours Window &mdash; End (PHT)</label>
        <input type="time" name="same_day_hours_end" value="<?= e($currSameDayCfg['hours_end']) ?>" required>
        <small style="font-size:11px; color:#64748b;">Must be within official office hours.</small>
      </div>
    </div>
  </div>

  <button class="btn-d">Save Scheduling Policy</button>
</form>

<!-- Toll Fee Responsibility Policy (Per Service Default) -->
<form method="post" class="card">
  <?= csrf_field() ?>
  <input type="hidden" name="action" value="toll_policy">
  <div style="display:flex; justify-content:space-between; align-items:center; margin-bottom:12px; gap:8px; flex-wrap:wrap;">
    <div>
      <h3 style="margin:0 0 4px;">Toll Fee Responsibility Policy</h3>
      <p style="margin:0; font-size:12px; color:#64748b;">Set the default toll fee arrangement per rental service. Changes apply to new bookings only &mdash; existing reservations keep their agreed terms.</p>
    </div>
    <span class="badge b-blue">TOLL POLICY</span>
  </div>

  <div class="row2">
    <div class="field">
      <label><i class="fa-solid fa-car-side" style="color:#0284c7; margin-right:4px;"></i> Self-Drive (Without Driver) Default</label>
      <select name="toll_policy_self_drive" required>
        <?php foreach ($tollPolicyOpts as $tk => $tMeta): ?>
          <option value="<?= e($tk) ?>" <?= $currTollPolicies['self_drive'] === $tk ? 'selected' : '' ?>><?= e($tMeta['label']) ?></option>
        <?php endforeach; ?>
      </select>
    </div>
    <div class="field">
      <label><i class="fa-solid fa-user-tie" style="color:#0f766e; margin-right:4px;"></i> With Driver Default</label>
      <select name="toll_policy_with_driver" required>
        <?php foreach ($tollPolicyOpts as $tk => $tMeta): ?>
          <option value="<?= e($tk) ?>" <?= $currTollPolicies['with_driver'] === $tk ? 'selected' : '' ?>><?= e($tMeta['label']) ?></option>
        <?php endforeach; ?>
      </select>
    </div>
  </div>
  <p style="margin:0 0 12px; font-size:11.5px; color:#64748b;">
    <i class="fa-solid fa-circle-info" style="color:#0284c7;"></i> You can also set a vehicle-specific override in <strong>Manage Vehicles &rarr; Edit Info</strong> or adjust an individual booking's agreed toll arrangement on its <strong>Admin Receipt</strong> page.
  </p>

  <button class="btn-d">Save Toll Fee Policy</button>
</form>

<!-- Rental Contract Policies (Early Return & Late Return) -->
<form method="post" class="card">
  <?= csrf_field() ?>
  <input type="hidden" name="action" value="contract_policies">
  <div style="display:flex; justify-content:space-between; align-items:center; margin-bottom:12px; gap:8px; flex-wrap:wrap;">
    <div>
      <h3 style="margin:0 0 4px;">Rental Contract Terms (Early &amp; Late Return)</h3>
      <p style="margin:0; font-size:12px; color:#64748b;">Configure approved company policies snapshotted onto newly confirmed rental contracts. Historical contracts keep their original terms.</p>
    </div>
    <span class="badge b-blue">CONTRACT TERMS</span>
  </div>

  <div class="field">
    <label>Approved Early-Return Refund Policy</label>
    <select name="contract_early_return_policy" required>
      <?php foreach ($earlyReturnOpts as $ek => $el): ?>
        <option value="<?= e($ek) ?>" <?= $currContractPolicies['early_return_key'] === $ek ? 'selected' : '' ?>><?= e($el) ?></option>
      <?php endforeach; ?>
    </select>
  </div>

  <div class="field">
    <label>Early-Return Policy Clause (Printed on Contract)</label>
    <textarea name="contract_early_return_details" rows="3" required><?= e($currContractPolicies['early_return_details']) ?></textarea>
    <small style="font-size:11px; color:#64748b;">State clearly whether unused time is refundable, partially refundable, or non-refundable, and confirm no automatic charges/deductions apply without documented agreement.</small>
  </div>

  <div class="field">
    <label>Late-Return &amp; Overtime Rules (Printed on Contract)</label>
    <textarea name="contract_late_return_rules" rows="3" required><?= e($currContractPolicies['late_return_rules']) ?></textarea>
    <small style="font-size:11px; color:#64748b;">Specify the approved company grace period and overtime/additional-day rules without inventing unapproved penalty amounts.</small>
  </div>

  <div style="display:flex; gap:10px; align-items:center; flex-wrap:wrap;">
    <button class="btn-d">Save Contract Policies</button>
    <a href="<?= BASE_URL ?>admin/terms.php" class="btn-o" style="text-decoration:none;"><i class="fa-solid fa-file-contract"></i> Manage Terms &amp; Conditions Versions</a>
  </div>
</form>
<form method="post" class="card"><?= csrf_field() ?><input type="hidden" name="action" value="merchant"><h3>Legal entity &amp; contact details</h3>
  <div class="field"><label>Merchant name <span style="color:#dc2626">*</span></label><input name="merchant_name" required value="<?= e($m['merchant_name']) ?>"></div>
  <div class="row2"><div class="field"><label>Contact person <span style="color:#dc2626">*</span></label><input name="contact_name" required value="<?= e($m['contact_name'] ?? '') ?>"></div><div class="field"><label>Business phone <span style="color:#dc2626">*</span></label><input type="tel" name="phone" id="merchantPhoneInput" required pattern="^(\+?63[\s\-]?(?:9\d{2}|2|[3-8]\d)[\s\-\(\)]?\d{3,4}[\s\-]?\d{4}|0(?:9\d{2}|2|[3-8]\d)[\s\-\(\)]?\d{3,4}[\s\-]?\d{4}|\(0(?:2|[3-8]\d)\)[\s\-]?\d{3,4}[\s\-]?\d{4})$" title="Enter a valid Philippine phone number, e.g. +63 917 123 4567, 09171234567, or (02) 8888-3748" placeholder="+63 917 123 4567" value="<?= e($m['phone'] ?? '') ?>"></div></div>
  <div class="field"><label>Business email <span style="color:#dc2626">*</span></label><input type="email" name="email" required value="<?= e($m['email'] ?? '') ?>"></div>
  <div class="field"><label>Address <span style="color:#dc2626">*</span></label><input name="address" required value="<?= e($m['address'] ?? '') ?>"></div>
  <button class="btn-d">Save merchant profile</button></form>
<form method="post" class="card"><?= csrf_field() ?><input type="hidden" name="action" value="account"><h3>My administrator account</h3>
  <div class="row2"><div class="field"><label>Full name</label><input name="full_name" required value="<?= e(trim($me['first_name'] . ' ' . ($me['last_name'] === '-' ? '' : $me['last_name']))) ?>"></div><div class="field"><label>Email</label><input type="email" name="email" required value="<?= e($me['email']) ?>"></div></div>
  <button class="btn-d">Save account</button></form>
<form method="post" class="card"><?= csrf_field() ?><input type="hidden" name="action" value="password"><h3>Change password</h3>
  <div class="field"><label>Current password</label><input type="password" name="current_password" required></div>
  <div class="row2"><div class="field"><label>New password</label><input type="password" name="new_password" minlength="8" required></div><div class="field"><label>Confirm</label><input type="password" name="confirm_password" minlength="8" required></div></div>
  <button class="btn-d">Update password</button></form>
</div>
<?php require __DIR__ . '/../includes/admin_footer.php'; ?>
