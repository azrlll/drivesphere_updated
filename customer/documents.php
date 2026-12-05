<?php
$pageTitle = 'Renter Verification & Required Documents';
$nav = 'documents';
require_once __DIR__ . '/../includes/customer_header.php';

$uid = customer_user_id();
$docTypes = get_supported_document_types();
$statusOpts = get_document_status_options();
$polCfg = get_verification_policy_settings($pdo);

$currentIntent = (($me['verification_intent'] ?? '') === 'with_driver') ? 'with_driver' : 'self_drive';

if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST') {
    csrf_check('customer/documents.php');
    $op = trim((string)($_POST['doc_op'] ?? ''));

    if ($op === 'set_intent') {
        $newIntent = trim((string)($_POST['verification_intent'] ?? 'self_drive'));
        if (!in_array($newIntent, ['self_drive', 'with_driver'], true)) {
            flash_set('error', 'Please select a valid rental service intent.');
        } else {
            $pdo->prepare("UPDATE users SET verification_intent = ? WHERE id = ?")->execute([$newIntent, $uid]);
            sync_user_verification_status($pdo, $uid);
            flash_set('success', 'Verification requirements updated for ' . service_type_short_label($newIntent) . ' rentals.');
        }
        redirect('customer/documents.php');
    }

    if ($op === 'upload_doc') {
        $docType = trim((string)($_POST['document_type'] ?? ''));
        if (!isset($docTypes[$docType])) {
            flash_set('error', 'Unsupported document type selected.');
            redirect('customer/documents.php');
        }
        $meta = $docTypes[$docType];
        $subtype = trim((string)($_POST['document_subtype'] ?? ''));
        if ($subtype === '' && !empty($meta['subtypes'])) {
            $subtype = $meta['subtypes'][0];
        }
        $docNumber = trim((string)($_POST['document_number'] ?? ''));
        $expiresRaw = trim((string)($_POST['expires_at'] ?? ''));
        $expiresAt = null;

        // Explicitly reject raw payment card numbers to protect financial credentials
        if ($docNumber !== '' && looks_like_payment_card_number($docNumber)) {
            flash_set('error', 'For your security, do not enter complete payment card numbers or CVV in DriveSphere.');
            redirect('customer/documents.php#doc-' . $docType);
        }

        if ($expiresRaw !== '') {
            $expTs = strtotime($expiresRaw);
            if (!$expTs) {
                flash_set('error', 'Please enter a valid expiration date.');
                redirect('customer/documents.php#doc-' . $docType);
            }
            $expiresAt = date('Y-m-d', $expTs);
            if ($expiresAt < date('Y-m-d')) {
                flash_set('error', 'This document is already expired. Please upload a valid, unexpired document.');
                redirect('customer/documents.php#doc-' . $docType);
            }
        }

        $saved = save_private_verification_document('doc_file', $uid, $docType);
        if (!$saved['ok']) {
            flash_set('error', $saved['error']);
            redirect('customer/documents.php#doc-' . $docType);
        }

        $nowPht = date('Y-m-d H:i:s');
        $retDate = date('Y-m-d', strtotime('+' . $polCfg['retention_days'] . ' days'));

        $stOld = $pdo->prepare("SELECT id, stored_filename FROM customer_documents WHERE user_id = ? AND document_type = ? LIMIT 1");
        $stOld->execute([$uid, $docType]);
        $oldDoc = $stOld->fetch(PDO::FETCH_ASSOC);

        if ($oldDoc) {
            $pdo->prepare("
                UPDATE customer_documents
                SET document_subtype=?, document_number=?, stored_filename=?, original_filename=?,
                    mime_type=?, file_size=?, expires_at=?, status='pending', rejection_reason=NULL,
                    reviewed_by=NULL, reviewed_by_name=NULL, reviewed_at=NULL,
                    retention_delete_after=?, uploaded_at=?
                WHERE id=? AND user_id=?
            ")->execute([
                $subtype !== '' ? $subtype : null,
                $docNumber !== '' ? $docNumber : null,
                $saved['stored_filename'],
                $saved['original_filename'],
                $saved['mime_type'],
                $saved['file_size'],
                $expiresAt,
                $retDate,
                $nowPht,
                (int)$oldDoc['id'],
                $uid
            ]);
            delete_private_document_file($oldDoc['stored_filename']);
        } else {
            $pdo->prepare("
                INSERT INTO customer_documents
                  (user_id, document_type, document_subtype, document_number, stored_filename, original_filename,
                   mime_type, file_size, expires_at, status, retention_delete_after, uploaded_at)
                VALUES (?,?,?,?,?,?,?,?,?,'pending',?,?)
            ")->execute([
                $uid, $docType,
                $subtype !== '' ? $subtype : null,
                $docNumber !== '' ? $docNumber : null,
                $saved['stored_filename'],
                $saved['original_filename'],
                $saved['mime_type'],
                $saved['file_size'],
                $expiresAt,
                $retDate,
                $nowPht
            ]);
        }

        sync_user_verification_status($pdo, $uid);

        // Notify admins that a renter document is ready for review
        $renterName = customer_user_name() ?: ($me['email'] ?? 'Customer');
        add_notification(
            $pdo, null, 'admin', 'security',
            'Renter Verification Document Submitted',
            $renterName . ' uploaded ' . $meta['label'] . ($subtype ? ' (' . $subtype . ')' : '') . ' for verification review.',
            'admin/verifications.php?status=pending'
        );

        flash_set('success', $meta['label'] . ' uploaded securely and submitted for admin verification.');
        redirect('customer/documents.php#doc-' . $docType);
    }

    if ($op === 'submit_verification') {
        $reqIntent = trim((string)($_POST['verification_intent'] ?? $currentIntent));
        if (!in_array($reqIntent, ['self_drive', 'with_driver'], true)) {
            $reqIntent = $currentIntent;
        }
        $pdo->prepare("UPDATE users SET verification_intent = ? WHERE id = ?")->execute([$reqIntent, $uid]);

        // Strict server-side check verifying all required docs exist on disk and are not rejected/expired
        $evalSubmit = evaluate_customer_verification($pdo, $uid, $reqIntent, 'city', true);
        if (!$evalSubmit['submitted_complete']) {
            sync_user_verification_status($pdo, $uid);
            $probs = [];
            if (!empty($evalSubmit['missing']))  $probs[] = 'Missing: ' . implode(', ', $evalSubmit['missing']);
            if (!empty($evalSubmit['expired']))  $probs[] = 'Expired: ' . implode(', ', $evalSubmit['expired']);
            if (!empty($evalSubmit['rejected'])) {
                $rNames = array_map(static fn($x) => $x['label'], $evalSubmit['rejected']);
                $probs[] = 'Rejected (must replace): ' . implode(', ', $rNames);
            }
            flash_set('error', 'Please submit all required documents before your account can be approved. ' . implode(' | ', $probs) . '.');
            redirect('customer/documents.php');
        }

        $nowPht = date('Y-m-d H:i:s');
        if ($evalSubmit['eligible']) {
            // Admin already approved every required document; sync normally
            sync_user_verification_status($pdo, $uid);
            flash_set('success', 'All required verification documents are already submitted and approved.');
        } else {
            $pdo->prepare("
                UPDATE users
                SET verification_status = 'pending',
                    verification_submitted_at = ?,
                    verification_approved_at = NULL,
                    verification_approved_by = NULL,
                    verification_approved_by_name = NULL
                WHERE id = ?
            ")->execute([$nowPht, $uid]);

            $renterName = customer_user_name() ?: ($me['email'] ?? 'Customer');
            add_notification(
                $pdo, null, 'admin', 'security',
                'Complete Verification Application Ready — ' . $renterName,
                $renterName . ' submitted all required ' . service_type_short_label($reqIntent) . ' verification documents for admin approval.',
                'admin/verifications.php?q=' . urlencode($me['email'] ?? '')
            );
            flash_set('success', 'Verification application submitted! An administrator will review all required documents before approving your account.');
        }
        redirect('customer/documents.php');
    }

    if ($op === 'delete_doc') {
        $docId = (int)($_POST['doc_id'] ?? 0);
        $stDel = $pdo->prepare("SELECT * FROM customer_documents WHERE id = ? AND user_id = ? LIMIT 1");
        $stDel->execute([$docId, $uid]);
        $rowDel = $stDel->fetch(PDO::FETCH_ASSOC);
        if ($rowDel) {
            $pdo->prepare("DELETE FROM customer_documents WHERE id = ? AND user_id = ?")->execute([$docId, $uid]);
            delete_private_document_file($rowDel['stored_filename']);
            sync_user_verification_status($pdo, $uid);
            flash_set('success', 'Document removed from protected storage. Your verification status has been updated.');
        } else {
            flash_set('error', 'Document not found.');
        }
        redirect('customer/documents.php');
    }
}

$syncedStatus = sync_user_verification_status($pdo, $uid);
$stMeFresh = $pdo->prepare("SELECT verification_status, verification_intent, verification_submitted_at, verification_approved_at FROM users WHERE id = ? LIMIT 1");
$stMeFresh->execute([$uid]);
$meVerif = $stMeFresh->fetch(PDO::FETCH_ASSOC) ?: [];
$currentIntent = (($meVerif['verification_intent'] ?? '') === 'with_driver') ? 'with_driver' : 'self_drive';
$userVerifStatus = $meVerif['verification_status'] ?? $syncedStatus;

$docsMap = get_customer_documents_map($pdo, $uid);
$evalIntent   = evaluate_customer_verification($pdo, $uid, $currentIntent, 'city', true);
$evalSelfCity = evaluate_customer_verification($pdo, $uid, 'self_drive', 'city', true);
$evalSelfOut  = evaluate_customer_verification($pdo, $uid, 'self_drive', 'out_of_town', true);
$evalDrvCity  = evaluate_customer_verification($pdo, $uid, 'with_driver', 'city', true);
$evalDrvOut   = evaluate_customer_verification($pdo, $uid, 'with_driver', 'out_of_town', true);

$selfReqKeys = array_unique(array_merge($evalSelfCity['required'], $evalSelfOut['required']));
$drvReqKeys  = array_unique(array_merge($evalDrvCity['required'], $evalDrvOut['required']));
$activeReqKeys = $evalIntent['required'];

// Partition document cards into Required vs Additional
$requiredDocKeys = [];
$additionalDocKeys = [];
foreach (array_keys($docTypes) as $k) {
    if (in_array($k, $activeReqKeys, true)) {
        $requiredDocKeys[] = $k;
    } else {
        $additionalDocKeys[] = $k;
    }
}

$progressHeading = 'Account Verification: Incomplete';
$progressColor   = '#b45309';
$progressBg      = '#fffbeb';
$progressBorder  = '#fcd34d';
if ($userVerifStatus === 'verified' && $evalIntent['eligible']) {
    $progressHeading = 'Account Verification: Verified';
    $progressColor   = '#15803d';
    $progressBg      = '#f0fdf4';
    $progressBorder  = '#86efac';
} elseif (!empty($evalIntent['rejected']) || !empty($evalIntent['expired'])) {
    $progressHeading = 'Account Verification: Action Required (Incomplete)';
    $progressColor   = '#b91c1c';
    $progressBg      = '#fef2f2';
    $progressBorder  = '#fecaca';
} elseif ($evalIntent['submitted_complete'] && !$evalIntent['eligible']) {
    $progressHeading = 'Account Verification: Pending Admin Review';
    $progressColor   = '#0369a1';
    $progressBg      = '#eff6ff';
    $progressBorder  = '#bae6fd';
}
?>

<style>
.vd-wrap { max-width: 980px; margin: 0 auto 40px; }
.vd-card { background:#fff; border:1px solid #e2e8f0; border-radius:14px; padding:20px 22px; margin-bottom:16px; box-shadow:0 4px 14px rgba(15,23,42,0.04); }
.vd-status-grid { display:grid; grid-template-columns:repeat(2, minmax(0, 1fr)); gap:14px; margin-bottom:16px; }
.vd-doc-grid { display:grid; grid-template-columns:repeat(2, minmax(0, 1fr)); gap:16px; margin-bottom:22px; }
.vd-doc-card { background:#fff; border:1.5px solid #e2e8f0; border-radius:14px; padding:18px; display:flex; flex-direction:column; justify-content:space-between; scroll-margin-top:84px; }
.vd-doc-card.approved { border-color:#86efac; }
.vd-doc-card.rejected { border-color:#fca5a5; background:#fffbfb; }
.vd-doc-card.expired { border-color:#cbd5e1; background:#f8fafc; }
.vd-preview-box { margin:10px 0 12px; padding:10px; border:1px solid #e2e8f0; border-radius:10px; background:#f8fafc; display:flex; align-items:center; gap:12px; }
.vd-preview-thumb { width:84px; height:62px; border-radius:7px; object-fit:cover; border:1px solid #cbd5e1; background:#fff; flex-shrink:0; }
.vd-input { width:100%; padding:8px 10px; border:1px solid #cbd5e1; border-radius:8px; font-size:12.5px; box-sizing:border-box; background:#fff; color:#0f172a; }
.vd-lbl { display:block; font-size:11px; font-weight:700; color:#475569; margin-bottom:4px; text-transform:uppercase; letter-spacing:0.04em; }
.vd-chk-list { list-style:none; margin:12px 0; padding:0; display:grid; grid-template-columns:repeat(2, minmax(0, 1fr)); gap:8px; }
.vd-chk-item { display:flex; justify-content:space-between; align-items:center; gap:8px; padding:9px 12px; border-radius:9px; background:#ffffff; border:1px solid #e2e8f0; font-size:12.5px; }
.vd-sec-heading { display:flex; align-items:center; justify-content:space-between; gap:10px; flex-wrap:wrap; margin:20px 0 12px; }
.vd-sec-heading h2 { margin:0; font-size:16.5px; font-weight:800; color:#0f172a; }
@media (max-width: 760px) { .vd-status-grid, .vd-doc-grid, .vd-chk-list { grid-template-columns: 1fr; } }
</style>

<div class="vd-wrap">
    <div style="display:flex; justify-content:space-between; align-items:center; flex-wrap:wrap; gap:10px; margin-bottom:14px;">
        <a href="<?= $C ?>dashboard.php" style="display:inline-flex; align-items:center; gap:6px; color:#0284c7; font-weight:700; text-decoration:none; font-size:13.5px;">
            <i class="fa-solid fa-arrow-left"></i> Back to Dashboard
        </a>
        <a href="<?= $C ?>settings.php" style="color:#475569; font-weight:600; text-decoration:none; font-size:13px;">
            <i class="fa-solid fa-gear"></i> Account Settings
        </a>
    </div>

    <!-- Header -->
    <div class="vd-card" style="background:linear-gradient(135deg,#0f172a,#1e293b); color:#fff; border:none;">
        <div style="font-size:11px; font-weight:800; letter-spacing:0.08em; text-transform:uppercase; color:#38bdf8;">Mandatory Renter Identity &amp; Document Verification</div>
        <h1 style="margin:5px 0 6px; font-size:22px; color:#fff;">Verification &amp; Required Documents</h1>
        <p style="margin:0; font-size:13px; color:#cbd5e1; line-height:1.5;">
            All required documents (<span style="color:#fca5a5; font-weight:700;">*</span>) must be uploaded and approved by an administrator before your account can be verified and eligible to book vehicles.
        </p>
    </div>

    <!-- Verification Progress & Checklist Section -->
    <div class="vd-card" style="background:<?= e($progressBg) ?>; border:1.5px solid <?= e($progressBorder) ?>;">
        <div style="display:flex; justify-content:space-between; align-items:flex-start; flex-wrap:wrap; gap:12px;">
            <div>
                <h2 style="margin:0 0 4px; font-size:18px; font-weight:800; color:<?= e($progressColor) ?>;">
                    <?= e($progressHeading) ?>
                </h2>
                <div style="font-size:12.5px; color:#334155;">
                    <?php if (!$evalIntent['submitted_complete']): ?>
                        <strong>Please submit all required documents before your account can be approved.</strong>
                    <?php elseif (!$evalIntent['eligible']): ?>
                        All required files for <?= e(service_type_short_label($currentIntent)) ?> have been uploaded and are awaiting administrator review.
                    <?php else: ?>
                        Your account is verified for <?= e(service_type_short_label($currentIntent)) ?> rentals.
                    <?php endif; ?>
                </div>
            </div>

            <!-- Rental Intent Selector -->
            <form method="post" action="<?= $C ?>documents.php" style="display:flex; align-items:center; gap:8px; flex-wrap:wrap; margin:0;">
                <?= csrf_field() ?>
                <input type="hidden" name="doc_op" value="set_intent">
                <label for="verifIntentSel" style="font-size:11.5px; font-weight:700; color:#334155;">Intended Rental Type:</label>
                <select id="verifIntentSel" name="verification_intent" onchange="this.form.submit()" style="padding:6px 10px; border:1px solid #cbd5e1; border-radius:8px; background:#ffffff; font-size:12.5px; font-weight:700; color:#0f172a;">
                    <option value="self_drive" <?= $currentIntent === 'self_drive' ? 'selected' : '' ?>>Self-Drive (Requires Driver's License)</option>
                    <option value="with_driver" <?= $currentIntent === 'with_driver' ? 'selected' : '' ?>>With Driver Only (Identity Verification)</option>
                </select>
            </form>
        </div>

        <!-- Required Documents Progress Checklist -->
        <ul class="vd-chk-list">
            <?php foreach ($evalIntent['checklist'] as $chk):
                $cSt = $chk['status'];
                $cText = match($cSt) {
                    'approved' => 'Approved',
                    'pending'  => 'Submitted (Pending Review)',
                    'rejected' => 'Rejected — Replace File',
                    'expired'  => 'Expired — Replace File',
                    default    => 'Missing',
                };
                $cColor = match($cSt) {
                    'approved' => '#15803d',
                    'pending'  => '#0369a1',
                    'rejected' => '#dc2626',
                    'expired'  => '#64748b',
                    default    => '#b45309',
                };
                $cIcon = match($cSt) {
                    'approved' => 'fa-circle-check',
                    'pending'  => 'fa-hourglass-half',
                    'rejected' => 'fa-circle-xmark',
                    'expired'  => 'fa-calendar-xmark',
                    default    => 'fa-circle-exclamation',
                };
            ?>
                <li class="vd-chk-item">
                    <a href="#doc-<?= e($chk['key']) ?>" style="font-weight:700; color:#0f172a; text-decoration:none;">
                        <?= e($chk['label']) ?> <span style="color:#dc2626;">*</span>
                    </a>
                    <span style="font-weight:800; color:<?= $cColor ?>; white-space:nowrap;">
                        <i class="fa-solid <?= $cIcon ?>"></i> <?= e($cText) ?>
                    </span>
                </li>
            <?php endforeach; ?>
        </ul>

        <!-- Submit Verification Application Button (Disabled if any required document is missing/rejected/expired) -->
        <form method="post" action="<?= $C ?>documents.php" style="display:flex; justify-content:space-between; align-items:center; flex-wrap:wrap; gap:10px; margin-top:8px;">
            <?= csrf_field() ?>
            <input type="hidden" name="doc_op" value="submit_verification">
            <input type="hidden" name="verification_intent" value="<?= e($currentIntent) ?>">
            <div style="font-size:12px; color:#475569;">
                <?php if (!$evalIntent['submitted_complete']): ?>
                    <span style="color:#b91c1c; font-weight:600;"><i class="fa-solid fa-triangle-exclamation"></i> Upload all missing or rejected required documents below before submitting for verification.</span>
                <?php elseif (!$evalIntent['eligible']): ?>
                    <span>All required documents are uploaded. You may notify Fleet Command to finalize review.</span>
                <?php else: ?>
                    <span style="color:#15803d; font-weight:700;"><i class="fa-solid fa-shield-check"></i> Verification complete. Your account is eligible for <?= e(service_type_short_label($currentIntent)) ?> bookings.</span>
                <?php endif; ?>
            </div>
            <?php if (!$evalIntent['eligible']): ?>
                <button type="submit" class="btn-d" <?= !$evalIntent['submitted_complete'] ? 'disabled title="Please upload all required documents first"' : '' ?>>
                    <i class="fa-solid fa-paper-plane"></i> Submit Documents for Admin Approval
                </button>
            <?php endif; ?>
        </form>
    </div>

    <!-- Booking Eligibility Summary by Rental Type -->
    <div class="vd-status-grid">
        <div class="vd-card" style="margin:0; border-left:4px solid <?= $evalSelfCity['eligible'] ? '#16a34a' : '#d97706' ?>;">
            <div style="display:flex; justify-content:space-between; align-items:center; gap:8px; margin-bottom:6px;">
                <strong style="font-size:14px; color:#0f172a;"><i class="fa-solid fa-car-side" style="color:#0284c7; margin-right:5px;"></i>Self-Drive Booking Eligibility</strong>
                <span style="font-size:11px; font-weight:800; padding:3px 9px; border-radius:999px; background:<?= $evalSelfCity['eligible'] ? '#dcfce7' : '#fef3c7' ?>; color:<?= $evalSelfCity['eligible'] ? '#15803d' : '#92400e' ?>;">
                    <?= $evalSelfCity['eligible'] ? 'VERIFIED &amp; ELIGIBLE' : 'VERIFICATION REQUIRED' ?>
                </span>
            </div>
            <p style="margin:0; font-size:12.5px; color:#475569; line-height:1.5;"><?= e($evalSelfCity['summary_message']) ?></p>
            <?php if (!$evalSelfOut['eligible'] && $evalSelfCity['eligible']): ?>
                <p style="margin:6px 0 0; font-size:12px; color:#b45309;"><strong>Out-of-Town Note:</strong> <?= e($evalSelfOut['summary_message']) ?></p>
            <?php endif; ?>
        </div>

        <div class="vd-card" style="margin:0; border-left:4px solid <?= $evalDrvCity['eligible'] ? '#16a34a' : '#d97706' ?>;">
            <div style="display:flex; justify-content:space-between; align-items:center; gap:8px; margin-bottom:6px;">
                <strong style="font-size:14px; color:#0f172a;"><i class="fa-solid fa-user-tie" style="color:#0f766e; margin-right:5px;"></i>With-Driver Booking Eligibility</strong>
                <span style="font-size:11px; font-weight:800; padding:3px 9px; border-radius:999px; background:<?= $evalDrvCity['eligible'] ? '#dcfce7' : '#fef3c7' ?>; color:<?= $evalDrvCity['eligible'] ? '#15803d' : '#92400e' ?>;">
                    <?= $evalDrvCity['eligible'] ? 'VERIFIED &amp; ELIGIBLE' : 'VERIFICATION REQUIRED' ?>
                </span>
            </div>
            <p style="margin:0; font-size:12.5px; color:#475569; line-height:1.5;"><?= e($evalDrvCity['summary_message']) ?></p>
            <?php if (!$evalDrvOut['eligible'] && $evalDrvCity['eligible']): ?>
                <p style="margin:6px 0 0; font-size:12px; color:#b45309;"><strong>Out-of-Town Note:</strong> <?= e($evalDrvOut['summary_message']) ?></p>
            <?php endif; ?>
        </div>
    </div>

    <!-- Security, Privacy & Payment Safety Banner -->
    <div style="background:#eff6ff; border:1px solid #bfdbfe; border-radius:12px; padding:13px 16px; margin-bottom:18px; font-size:12.5px; color:#1e3a8a; line-height:1.55;">
        <div style="font-weight:800; margin-bottom:3px;"><i class="fa-solid fa-lock" style="color:#0284c7; margin-right:5px;"></i>Document Privacy, Retention &amp; Payment Security</div>
        <div>
            Your documents are stored in a <strong>protected, non-public directory</strong> accessible only to you and authorized DriveSphere administrators, and are never shown on public pages. Documents are retained for up to <strong><?= (int)$polCfg['retention_days'] ?> days</strong> per company retention rules and can be replaced or deleted anytime below.
            <strong>Important:</strong> Never upload photos of payment cards or enter complete credit/debit card numbers or CVV codes.
        </div>
    </div>

    <?php
    $renderDocCard = static function ($dtKey, $isMandatoryForIntent) use ($docTypes, $docsMap, $statusOpts, $selfReqKeys, $drvReqKeys, $polCfg, $C) {
        $dtMeta = $docTypes[$dtKey];
        $doc = $docsMap[$dtKey] ?? null;
        $stKey = $doc ? ($doc['status'] ?? 'pending') : 'missing';
        $stMeta = $doc ? ($statusOpts[$stKey] ?? $statusOpts['pending']) : ['label' => 'Not Submitted', 'bg' => '#f1f5f9', 'border' => '#cbd5e1', 'color' => '#475569'];

        $reqBadges = [];
        if (in_array($dtKey, $selfReqKeys, true)) $reqBadges[] = 'Mandatory for Self-Drive';
        if (in_array($dtKey, $drvReqKeys, true))  $reqBadges[] = 'Mandatory for With-Driver';
        if (empty($reqBadges)) {
            $reqBadges[] = ($dtKey === 'nbi_clearance') ? 'Required Only When Active Policy Applies' : 'Additional (When Applicable)';
        }
        $isImg = $doc && str_starts_with((string)$doc['mime_type'], 'image/');
        $previewUrl = $doc ? (BASE_URL . 'actions/view_document.php?id=' . (int)$doc['id']) : '';
        ?>
        <div class="vd-doc-card <?= e($stKey) ?>" id="doc-<?= e($dtKey) ?>">
            <div>
                <div style="display:flex; justify-content:space-between; align-items:flex-start; gap:8px; margin-bottom:6px;">
                    <div>
                        <div style="font-size:10px; font-weight:800; color:#0284c7; text-transform:uppercase; letter-spacing:0.05em;"><?= e($dtMeta['category']) ?></div>
                        <h3 style="margin:2px 0 0; font-size:15px; font-weight:800; color:#0f172a;">
                            <?= e($dtMeta['label']) ?>
                            <?php if ($isMandatoryForIntent): ?><span style="color:#dc2626;" title="Mandatory document">*</span><?php endif; ?>
                        </h3>
                    </div>
                    <span style="font-size:11px; font-weight:800; padding:3px 9px; border-radius:999px; white-space:nowrap; background:<?= e($stMeta['bg']) ?>; border:1px solid <?= e($stMeta['border']) ?>; color:<?= e($stMeta['color']) ?>;">
                        <?= e($stMeta['label']) ?>
                    </span>
                </div>

                <div style="display:flex; flex-wrap:wrap; gap:5px; margin-bottom:8px;">
                    <?php foreach ($reqBadges as $rb): ?>
                        <span style="font-size:10.5px; font-weight:700; padding:2px 7px; border-radius:5px; background:<?= str_starts_with($rb, 'Mandatory') ? '#e0f2fe' : '#f1f5f9' ?>; color:<?= str_starts_with($rb, 'Mandatory') ? '#0369a1' : '#64748b' ?>;"><?= e($rb) ?></span>
                    <?php endforeach; ?>
                </div>

                <p style="margin:0 0 10px; font-size:12px; color:#475569; line-height:1.45;"><?= e($dtMeta['description']) ?></p>

                <?php if ($dtKey === 'nbi_clearance' && $polCfg['nbi_policy'] !== 'none' && $polCfg['nbi_business_reason'] !== ''): ?>
                    <div style="background:#fffbeb; border:1px solid #fde68a; border-radius:8px; padding:8px 10px; font-size:11.5px; color:#92400e; margin-bottom:10px;">
                        <strong>Policy Requirement (<?= e($polCfg['nbi_policy_label']) ?>):</strong> <?= e($polCfg['nbi_business_reason']) ?>
                    </div>
                <?php endif; ?>

                <?php if ($doc && $stKey === 'rejected'): ?>
                    <div style="background:#fef2f2; border:1px solid #fecaca; border-radius:8px; padding:8px 10px; font-size:12px; color:#b91c1c; margin-bottom:10px;">
                        <strong><i class="fa-solid fa-circle-xmark"></i> Rejection Reason:</strong> <?= e($doc['rejection_reason'] ?: 'Please upload a clearer, valid copy.') ?>
                    </div>
                <?php elseif ($doc && $stKey === 'expired'): ?>
                    <div style="background:#f1f5f9; border:1px solid #cbd5e1; border-radius:8px; padding:8px 10px; font-size:12px; color:#334155; margin-bottom:10px;">
                        <strong><i class="fa-regular fa-calendar-xmark"></i> Expired:</strong> This document expired<?= !empty($doc['expires_at']) ? (' on ' . date('M j, Y', strtotime($doc['expires_at']))) : '' ?>. Please upload a valid replacement.
                    </div>
                <?php endif; ?>

                <?php if ($doc): ?>
                    <div class="vd-preview-box">
                        <?php if ($isImg): ?>
                            <a href="<?= e($previewUrl) ?>" target="_blank" title="Preview document">
                                <img src="<?= e($previewUrl) ?>" alt="Document Preview" class="vd-preview-thumb">
                            </a>
                        <?php else: ?>
                            <a href="<?= e($previewUrl) ?>" target="_blank" style="width:84px; height:62px; border-radius:7px; border:1px solid #cbd5e1; background:#fee2e2; color:#dc2626; display:inline-flex; flex-direction:column; align-items:center; justify-content:center; text-decoration:none; font-size:11px; font-weight:800; flex-shrink:0;">
                                <i class="fa-solid fa-file-pdf" style="font-size:20px; margin-bottom:2px;"></i> PDF
                            </a>
                        <?php endif; ?>
                        <div style="font-size:12px; color:#334155; min-width:0; flex:1;">
                            <div style="font-weight:700; color:#0f172a; white-space:nowrap; overflow:hidden; text-overflow:ellipsis;"><?= e($doc['document_subtype'] ?: $dtMeta['label']) ?></div>
                            <?php if (!empty($doc['document_number'])): ?>
                                <div style="font-size:11.5px; color:#475569;">Ref/ID #: <?= e($doc['document_number']) ?></div>
                            <?php endif; ?>
                            <?php if (!empty($doc['expires_at'])): ?>
                                <div style="font-size:11.5px; color:#475569;">Expires: <?= date('M j, Y', strtotime($doc['expires_at'])) ?></div>
                            <?php endif; ?>
                            <div style="font-size:11px; color:#64748b;">Uploaded <?= date('M j, Y · g:i A', strtotime($doc['uploaded_at'])) ?> PHT</div>
                            <div style="margin-top:5px; display:flex; gap:10px; align-items:center;">
                                <a href="<?= e($previewUrl) ?>" target="_blank" style="font-size:11.5px; font-weight:700; color:#0284c7; text-decoration:none;"><i class="fa-regular fa-eye"></i> Preview</a>
                                <form method="post" action="<?= $C ?>documents.php" data-confirm="Remove this uploaded document from protected storage? This will mark verification incomplete." style="margin:0; display:inline;">
                                    <?= csrf_field() ?>
                                    <input type="hidden" name="doc_op" value="delete_doc">
                                    <input type="hidden" name="doc_id" value="<?= (int)$doc['id'] ?>">
                                    <button type="submit" style="background:none; border:none; padding:0; color:#dc2626; font-size:11.5px; font-weight:700; cursor:pointer;"><i class="fa-solid fa-trash-can"></i> Delete</button>
                                </form>
                            </div>
                        </div>
                    </div>
                <?php endif; ?>
            </div>

            <!-- Upload / Replace Form -->
            <form method="post" action="<?= $C ?>documents.php" enctype="multipart/form-data" style="border-top:1px solid #f1f5f9; padding-top:12px; margin-top:6px;">
                <?= csrf_field() ?>
                <input type="hidden" name="doc_op" value="upload_doc">
                <input type="hidden" name="document_type" value="<?= e($dtKey) ?>">

                <?php if (count($dtMeta['subtypes']) > 1): ?>
                    <div style="margin-bottom:8px;">
                        <label class="vd-lbl">Document Type <?= $isMandatoryForIntent ? '<span style="color:#dc2626;">*</span>' : '' ?></label>
                        <select name="document_subtype" class="vd-input">
                            <?php $curSub = $doc['document_subtype'] ?? ''; ?>
                            <?php foreach ($dtMeta['subtypes'] as $subOpt): ?>
                                <option value="<?= e($subOpt) ?>" <?= $curSub === $subOpt ? 'selected' : '' ?>><?= e($subOpt) ?></option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                <?php else: ?>
                    <input type="hidden" name="document_subtype" value="<?= e($dtMeta['subtypes'][0] ?? $dtMeta['label']) ?>">
                <?php endif; ?>

                <?php if ($dtMeta['has_number'] || $dtMeta['has_expiry']): ?>
                    <div style="display:grid; grid-template-columns:repeat(<?= ($dtMeta['has_number'] && $dtMeta['has_expiry']) ? 2 : 1 ?>, minmax(0, 1fr)); gap:8px; margin-bottom:8px;">
                        <?php if ($dtMeta['has_number']): ?>
                            <div>
                                <label class="vd-lbl">ID / License Number</label>
                                <input type="text" name="document_number" maxlength="80" class="vd-input" value="<?= e($doc['document_number'] ?? '') ?>" placeholder="e.g. N02-14-048291">
                            </div>
                        <?php endif; ?>
                        <?php if ($dtMeta['has_expiry']): ?>
                            <div>
                                <label class="vd-lbl">Expiration Date</label>
                                <input type="date" name="expires_at" class="vd-input" value="<?= e($doc['expires_at'] ?? '') ?>" min="<?= date('Y-m-d') ?>">
                            </div>
                        <?php endif; ?>
                    </div>
                <?php endif; ?>

                <div style="margin-bottom:10px;">
                    <label class="vd-lbl">
                        <?= $doc ? 'Replace Document File' : 'Upload Document File' ?> <?= $isMandatoryForIntent ? '<span style="color:#dc2626;">*</span>' : '' ?>
                        (JPG, PNG, WebP, or PDF &mdash; max 5 MB)
                    </label>
                    <input type="file" name="doc_file" required accept="image/jpeg,image/png,image/webp,application/pdf" class="vd-input" style="padding:6px;">
                </div>

                <button type="submit" style="width:100%; padding:9px 12px; border:none; border-radius:8px; background:<?= $doc ? '#0f172a' : '#0284c7' ?>; color:#fff; font-size:12.5px; font-weight:700; cursor:pointer;">
                    <i class="fa-solid fa-upload"></i> <?= $doc ? 'Replace Document' : 'Upload &amp; Submit for Verification' ?>
                </button>
            </form>
        </div>
        <?php
    };
    ?>

    <!-- Section 1: Mandatory Verification Documents -->
    <div class="vd-sec-heading">
        <h2><i class="fa-solid fa-asterisk" style="color:#dc2626; font-size:13px; margin-right:5px;"></i>Required Documents for <?= e(service_type_short_label($currentIntent)) ?> Verification</h2>
        <span class="badge b-red">All Items Mandatory</span>
    </div>
    <div class="vd-doc-grid">
        <?php foreach ($requiredDocKeys as $rk) { $renderDocCard($rk, true); } ?>
    </div>

    <!-- Section 2: Additional & Conditional Documents -->
    <?php if (!empty($additionalDocKeys)): ?>
        <div class="vd-sec-heading">
            <h2><i class="fa-solid fa-folder-plus" style="color:#0284c7; margin-right:5px;"></i>Additional &amp; Conditional Documents (When Applicable)</h2>
            <span class="badge b-grey">Policy / Rental Specific</span>
        </div>
        <div class="vd-doc-grid">
            <?php foreach ($additionalDocKeys as $ak) { $renderDocCard($ak, false); } ?>
        </div>
    <?php endif; ?>
</div>

<?php require __DIR__ . '/../includes/customer_footer.php'; ?>
