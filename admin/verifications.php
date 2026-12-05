<?php
$pageTitle = 'Renter Verification & Document Review';
$nav = 'customers';
require_once __DIR__ . '/../includes/admin_header.php';

$docTypes = get_supported_document_types();
$statusOpts = get_document_status_options();
$nbiOpts = get_nbi_policy_options();

// Auto-mark any past-expiry documents as expired before listing
try {
    $pdo->prepare("UPDATE customer_documents SET status = 'expired' WHERE expires_at IS NOT NULL AND expires_at < ? AND status IN ('approved', 'pending')")
        ->execute([date('Y-m-d')]);
} catch (Throwable $e) {}

if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST') {
    csrf_check('admin/verifications.php');
    $op = trim((string)($_POST['verif_op'] ?? ''));
    $admId = admin_user_id();
    $admName = admin_user_name();
    $backQ = trim((string)($_POST['back_q'] ?? ''));
    $qSuffix = $backQ !== '' ? ('&q=' . urlencode($backQ)) : '';

    if ($op === 'save_policy') {
        $reqSelf = !empty($_POST['verify_require_self_drive']) ? '1' : '0';
        $reqDrv  = !empty($_POST['verify_require_with_driver']) ? '1' : '0';
        $nbiPol  = trim((string)($_POST['verify_nbi_policy'] ?? 'none'));
        $nbiReason = trim((string)($_POST['verify_nbi_business_reason'] ?? ''));
        $retDays = max(30, min(730, (int)($_POST['verify_doc_retention_days'] ?? 90)));

        if (!isset($nbiOpts[$nbiPol])) {
            flash_set('error', 'Invalid NBI Clearance policy selected.');
        } elseif ($nbiPol !== 'none' && $nbiReason === '') {
            flash_set('error', 'NBI Clearance requires an approved business reason before it can be made mandatory for a rental policy.');
        } else {
            $updSt = $pdo->prepare("INSERT INTO system_settings (setting_key, setting_value) VALUES (?, ?) ON DUPLICATE KEY UPDATE setting_value = VALUES(setting_value)");
            $updSt->execute(['verify_require_self_drive', $reqSelf]);
            $updSt->execute(['verify_require_with_driver', $reqDrv]);
            $updSt->execute(['verify_nbi_policy', $nbiPol]);
            $updSt->execute(['verify_nbi_business_reason', $nbiReason]);
            $updSt->execute(['verify_doc_retention_days', (string)$retDays]);
            flash_set('success', 'Renter verification and NBI Clearance policy settings saved.');
        }
        redirect('admin/verifications.php');
    }

    if ($op === 'review_doc') {
        $docId = (int)($_POST['doc_id'] ?? 0);
        $newStatus = trim((string)($_POST['status'] ?? ''));
        $reason = trim((string)($_POST['rejection_reason'] ?? ''));
        $backTab = trim((string)($_POST['back_status'] ?? 'pending'));

        $stD = $pdo->prepare("SELECT * FROM customer_documents WHERE id = ? LIMIT 1");
        $stD->execute([$docId]);
        $doc = $stD->fetch(PDO::FETCH_ASSOC);

        if (!$doc) {
            flash_set('error', 'Document record not found.');
        } elseif (!isset($statusOpts[$newStatus])) {
            flash_set('error', 'Invalid review status selected.');
        } elseif ($newStatus === 'rejected' && $reason === '') {
            flash_set('error', 'Please enter a rejection reason when rejecting a document.');
        } elseif ($newStatus === 'approved' && !is_private_document_file_present($doc['stored_filename'] ?? '')) {
            flash_set('error', 'Cannot approve document: the uploaded file is missing or unreadable in protected storage.');
        } elseif ($newStatus === 'approved' && !empty($doc['expires_at']) && $doc['expires_at'] < date('Y-m-d')) {
            $pdo->prepare("UPDATE customer_documents SET status = 'expired' WHERE id = ?")->execute([$docId]);
            sync_user_verification_status($pdo, (int)$doc['user_id']);
            flash_set('error', 'Cannot approve an expired document. The customer must upload a valid replacement.');
        } else {
            $nowPht = date('Y-m-d H:i:s');
            $finalReason = ($newStatus === 'rejected') ? $reason : ($reason !== '' ? $reason : null);
            $pdo->prepare("
                UPDATE customer_documents
                SET status = ?, rejection_reason = ?, reviewed_by = ?, reviewed_by_name = ?, reviewed_at = ?
                WHERE id = ?
            ")->execute([$newStatus, $finalReason, $admId, $admName, $nowPht, $docId]);

            sync_user_verification_status($pdo, (int)$doc['user_id']);

            $docLbl = $docTypes[$doc['document_type']]['label'] ?? $doc['document_type'];
            $stLbl = $statusOpts[$newStatus]['label'];
            $msg = 'Your submitted ' . $docLbl . ' status is now: ' . $stLbl . '.';
            if ($newStatus === 'rejected' && $finalReason) {
                $msg .= ' Reason: ' . $finalReason . ' Please upload a replacement.';
            } elseif ($newStatus === 'expired') {
                $msg .= ' Please upload a valid unexpired replacement.';
            }
            add_notification(
                $pdo,
                (int)$doc['user_id'],
                'customer',
                'security',
                'Document Verification Update — ' . $docLbl,
                $msg,
                'customer/documents.php#doc-' . $doc['document_type']
            );
            flash_set('success', $docLbl . ' marked as ' . $stLbl . '.');
        }
        redirect('admin/verifications.php?status=' . urlencode($backTab) . $qSuffix);
    }

    if ($op === 'approve_renter') {
        $targetUserId = (int)($_POST['user_id'] ?? 0);
        $reqIntent = trim((string)($_POST['intent'] ?? ''));
        $backTab = trim((string)($_POST['back_status'] ?? 'pending'));

        $check = can_admin_approve_renter($pdo, $targetUserId, $reqIntent !== '' ? $reqIntent : null);
        if (!$check['allowed']) {
            sync_user_verification_status($pdo, $targetUserId);
            flash_set('error', $check['error']);
        } else {
            $nowPht = date('Y-m-d H:i:s');
            $pdo->prepare("
                UPDATE users
                SET verification_status = 'verified',
                    verification_intent = ?,
                    verification_approved_at = ?,
                    verification_approved_by = ?,
                    verification_approved_by_name = ?
                WHERE id = ? AND role = 'customer'
            ")->execute([$check['intent'], $nowPht, $admId, $admName, $targetUserId]);

            add_notification(
                $pdo,
                $targetUserId,
                'customer',
                'security',
                'Account Verification Approved',
                'All required ' . service_type_short_label($check['intent']) . ' verification documents have been approved. Your account is now verified for booking.',
                'customer/documents.php'
            );
            flash_set('success', 'Customer account verified and approved for ' . service_type_short_label($check['intent']) . ' rentals.');
        }
        redirect('admin/verifications.php?status=' . urlencode($backTab) . $qSuffix);
    }

    if ($op === 'delete_doc') {
        $docId = (int)($_POST['doc_id'] ?? 0);
        $backTab = trim((string)($_POST['back_status'] ?? 'all'));
        $stD = $pdo->prepare("SELECT * FROM customer_documents WHERE id = ? LIMIT 1");
        $stD->execute([$docId]);
        $doc = $stD->fetch(PDO::FETCH_ASSOC);
        if ($doc) {
            $pdo->prepare("DELETE FROM customer_documents WHERE id = ?")->execute([$docId]);
            delete_private_document_file($doc['stored_filename']);
            sync_user_verification_status($pdo, (int)$doc['user_id']);
            flash_set('success', 'Document permanently deleted from protected storage.');
        }
        redirect('admin/verifications.php?status=' . urlencode($backTab) . $qSuffix);
    }

    if ($op === 'purge_retention') {
        $today = date('Y-m-d');
        $oldRows = $pdo->prepare("SELECT id, user_id, stored_filename FROM customer_documents WHERE retention_delete_after IS NOT NULL AND retention_delete_after < ? AND status IN ('expired', 'rejected')");
        $oldRows->execute([$today]);
        $purged = 0;
        foreach ($oldRows->fetchAll(PDO::FETCH_ASSOC) as $or) {
            $pdo->prepare("DELETE FROM customer_documents WHERE id = ?")->execute([(int)$or['id']]);
            delete_private_document_file($or['stored_filename']);
            sync_user_verification_status($pdo, (int)$or['user_id']);
            $purged++;
        }
        flash_set('success', 'Retention cleanup complete: ' . $purged . ' expired/rejected document(s) past retention window removed.');
        redirect('admin/verifications.php');
    }
}

$tab = trim((string)($_GET['status'] ?? 'pending'));
$validTabs = ['pending', 'approved', 'rejected', 'expired', 'all'];
if (!in_array($tab, $validTabs, true)) $tab = 'pending';
$q = trim((string)($_GET['q'] ?? ''));

$counts = $pdo->query("SELECT status, COUNT(*) FROM customer_documents GROUP BY status")->fetchAll(PDO::FETCH_KEY_PAIR);

// Fetch Renter Verification Checklists (customers prioritizing those with submitted documents or pending/actionable status)
$custWhere = ["u.role = 'customer'"];
$custArgs = [];
if ($q !== '') {
    $custWhere[] = "CONCAT(COALESCE(u.first_name,''),' ',COALESCE(u.last_name,''),' ',COALESCE(u.email,'')) LIKE ?";
    $custArgs[] = '%' . $q . '%';
}
$custSql = "
    SELECT u.id, u.first_name, u.last_name, u.email, u.phone,
           u.verification_status, u.verification_intent, u.verification_submitted_at, u.verification_approved_at,
           (SELECT COUNT(*) FROM customer_documents cd WHERE cd.user_id = u.id) AS doc_count,
           (SELECT COUNT(*) FROM customer_documents cd WHERE cd.user_id = u.id AND cd.status = 'pending') AS pending_doc_count
    FROM users u
    WHERE " . implode(' AND ', $custWhere) . "
    ORDER BY (pending_doc_count > 0) DESC,
             FIELD(u.verification_status, 'pending', 'rejected', 'incomplete', 'verified'),
             doc_count DESC,
             u.id DESC
    LIMIT 25
";
$stCust = $pdo->prepare($custSql);
$stCust->execute($custArgs);
$renterRows = $stCust->fetchAll(PDO::FETCH_ASSOC);

// Fetch Individual Document Queue
$where = ["1=1"];
$args = [];
if ($tab !== 'all') {
    $where[] = "d.status = ?";
    $args[] = $tab;
}
if ($q !== '') {
    $where[] = "CONCAT(COALESCE(u.first_name,''),' ',COALESCE(u.last_name,''),' ',COALESCE(u.email,''),' ',d.document_type,' ',COALESCE(d.document_subtype,'')) LIKE ?";
    $args[] = '%' . $q . '%';
}

$st = $pdo->prepare("
    SELECT d.*, u.first_name, u.last_name, u.email AS user_email, u.phone AS user_phone
    FROM customer_documents d
    JOIN users u ON d.user_id = u.id
    WHERE " . implode(' AND ', $where) . "
    ORDER BY d.uploaded_at DESC, d.id DESC
    LIMIT 100
");
$st->execute($args);
$rows = $st->fetchAll(PDO::FETCH_ASSOC);

$polCfg = get_verification_policy_settings($pdo);
$rawNbiPol = (string)get_system_setting($pdo, 'verify_nbi_policy', 'none');
$rawNbiReason = (string)get_system_setting($pdo, 'verify_nbi_business_reason', '');
?>

<style>
.avr-card { border:1px solid #e2e8f0; border-radius:12px; padding:16px 18px; margin-bottom:14px; background:#ffffff; }
.avr-head { display:flex; justify-content:space-between; align-items:flex-start; flex-wrap:wrap; gap:10px; margin-bottom:12px; padding-bottom:10px; border-bottom:1px solid #f1f5f9; }
.avr-checklist { display:grid; grid-template-columns:repeat(2, minmax(0, 1fr)); gap:10px; }
.avr-item { border:1px solid #e2e8f0; border-radius:10px; padding:11px 12px; background:#f8fafc; display:flex; flex-direction:column; gap:8px; }
.avr-item.is-approved { border-color:#bbf7d0; background:#f0fdf4; }
.avr-item.is-rejected { border-color:#fecaca; background:#fef2f2; }
.avr-item.is-missing  { border-style:dashed; border-color:#cbd5e1; }
@media (max-width: 780px) { .avr-checklist { grid-template-columns: 1fr; } }
</style>

<div class="crumb"><a href="<?= $A ?>customers.php">Customers</a> &rsaquo; Renter Verification &amp; Document Review</div>
<div style="display:flex; justify-content:space-between; align-items:flex-start; flex-wrap:wrap; gap:12px; margin-bottom:16px;">
  <div>
    <span class="badge b-blue">MANDATORY RENTER VERIFICATION</span>
    <h1 class="t" style="margin:6px 0 4px;">Renter Verification &amp; Document Review</h1>
    <p class="sub" style="margin:0;">Inspect submitted customer documents, approve or reject individual files, and verify eligible renters. Accounts missing any required document cannot be approved.</p>
  </div>
  <form method="post" data-confirm="Purge all expired or rejected documents past their configured retention date?" style="margin:0;">
    <?= csrf_field() ?>
    <input type="hidden" name="verif_op" value="purge_retention">
    <button type="submit" class="btn-o btn-sm"><i class="fa-solid fa-broom"></i> Purge Past-Retention Docs</button>
  </form>
</div>

<!-- Renter Verification Checklists (Per-Customer Mandatory Completeness View) -->
<div class="card">
  <div style="display:flex; justify-content:space-between; align-items:center; flex-wrap:wrap; gap:10px; margin-bottom:14px;">
    <div>
      <h2 style="margin:0 0 2px; font-size:17px;"><i class="fa-solid fa-list-check" style="color:#0284c7; margin-right:6px;"></i>Renter Verification Checklists</h2>
      <p class="sub" style="margin:0;">Approve every required document first before marking a renter account as Verified.</p>
    </div>
    <form method="get" style="display:flex; gap:6px;">
      <input type="hidden" name="status" value="<?= e($tab) ?>">
      <input name="q" value="<?= e($q) ?>" placeholder="Search renter name or email..." style="padding:7px 11px; border:1px solid var(--line); border-radius:8px; font-size:12.5px;">
      <button class="btn-b btn-sm">Search</button>
      <?php if ($q !== ''): ?><a href="<?= $A ?>verifications.php?status=<?= urlencode($tab) ?>" class="btn-o btn-sm">Clear</a><?php endif; ?>
    </form>
  </div>

  <?php foreach ($renterRows as $rc):
    $rUid = (int)$rc['id'];
    $rIntent = (($rc['verification_intent'] ?? '') === 'with_driver') ? 'with_driver' : 'self_drive';
    $rCheck = can_admin_approve_renter($pdo, $rUid, $rIntent);
    $rEval  = $rCheck['eval'];
    $rStatusSynced = sync_user_verification_status($pdo, $rUid);
    $rFullName = trim(($rc['first_name'] ?? '') . ' ' . (($rc['last_name'] ?? '') === '-' ? '' : ($rc['last_name'] ?? '')));

    $rStatusBadgeCls = match($rStatusSynced) {
        'verified' => 'b-green',
        'pending'  => 'b-blue',
        'rejected' => 'b-red',
        default    => 'b-amber',
    };
    $rStatusLabel = match($rStatusSynced) {
        'verified' => 'Verified',
        'pending'  => 'Pending Review',
        'rejected' => 'Rejected / Action Needed',
        default    => 'Incomplete',
    };
  ?>
    <div class="avr-card" id="renter-<?= $rUid ?>">
      <div class="avr-head">
        <div>
          <div style="display:flex; align-items:center; gap:8px; flex-wrap:wrap;">
            <strong style="font-size:15px; color:#0f172a;"><?= e($rFullName) ?></strong>
            <span class="badge <?= $rStatusBadgeCls ?>"><?= e($rStatusLabel) ?></span>
            <span class="badge b-grey"><?= e(service_type_short_label($rIntent)) ?> Intent</span>
          </div>
          <div style="font-size:12px; color:#64748b; margin-top:3px;">
            <?= e($rc['email']) ?> &middot; <?= e($rc['phone'] ?: 'No phone') ?>
            <?php if (!empty($rc['verification_approved_at'])): ?>
              &middot; Verified <?= date('M j, Y g:i A', strtotime($rc['verification_approved_at'])) ?> PHT
            <?php endif; ?>
          </div>
        </div>

        <form method="post" style="margin:0;">
          <?= csrf_field() ?>
          <input type="hidden" name="verif_op" value="approve_renter">
          <input type="hidden" name="user_id" value="<?= $rUid ?>">
          <input type="hidden" name="intent" value="<?= e($rIntent) ?>">
          <input type="hidden" name="back_status" value="<?= e($tab) ?>">
          <input type="hidden" name="back_q" value="<?= e($q) ?>">
          <?php if ($rStatusSynced === 'verified' && $rCheck['allowed']): ?>
            <span class="btn-o btn-sm" style="border-color:#86efac; background:#f0fdf4; color:#15803d; cursor:default;">
              <i class="fa-solid fa-circle-check"></i> Renter Verified
            </span>
          <?php else: ?>
            <button type="submit" class="btn-b btn-sm" <?= !$rCheck['allowed'] ? 'disabled title="' . e($rCheck['error']) . '"' : '' ?>>
              <i class="fa-solid fa-user-check"></i> Approve Renter Verification
            </button>
          <?php endif; ?>
        </form>
      </div>

      <?php if (!$rCheck['allowed']): ?>
        <div style="margin-bottom:10px; padding:8px 12px; border-radius:8px; background:#fffbeb; border:1px solid #fde68a; font-size:12px; color:#92400e;">
          <i class="fa-solid fa-shield-exclamation"></i> <strong>Approval Blocked:</strong> <?= e($rCheck['error']) ?>
        </div>
      <?php endif; ?>

      <div class="avr-checklist">
        <?php foreach ($rEval['checklist'] as $item):
          $iSt = $item['status'];
          $iDoc = $item['doc'];
          $itemCls = match($iSt) {
              'approved' => 'is-approved',
              'rejected' => 'is-rejected',
              'not_submitted' => 'is-missing',
              default => '',
          };
          $stLabelItem = match($iSt) {
              'approved' => 'Approved',
              'pending'  => 'Pending Review',
              'rejected' => 'Rejected',
              'expired'  => 'Expired',
              default    => 'Not Submitted',
          };
          $stPillColor = match($iSt) {
              'approved' => 'b-green',
              'pending'  => 'b-amber',
              'rejected' => 'b-red',
              default    => 'b-grey',
          };
        ?>
          <div class="avr-item <?= $itemCls ?>">
            <div style="display:flex; justify-content:space-between; align-items:flex-start; gap:8px;">
              <div style="font-size:13px; font-weight:700; color:#0f172a;">
                <i class="fa-regular <?= $iSt === 'approved' ? 'fa-square-check' : 'fa-square' ?>" style="color:<?= $iSt === 'approved' ? '#16a34a' : '#64748b' ?>; margin-right:5px;"></i>
                <?= e($item['label']) ?>
              </div>
              <span class="badge <?= $stPillColor ?>"><?= e($stLabelItem) ?></span>
            </div>

            <?php if ($iDoc): ?>
              <div style="font-size:11.5px; color:#475569;">
                <?php if (!empty($iDoc['document_subtype'])): ?><?= e($iDoc['document_subtype']) ?> &middot; <?php endif; ?>
                Uploaded <?= date('M j, g:i A', strtotime($iDoc['uploaded_at'])) ?>
                <?php if (!empty($iDoc['expires_at'])): ?> &middot; Exp: <?= date('M j, Y', strtotime($iDoc['expires_at'])) ?><?php endif; ?>
              </div>
              <?php if (!empty($iDoc['rejection_reason'])): ?>
                <div style="font-size:11.5px; color:#b91c1c;"><strong>Reason:</strong> <?= e($iDoc['rejection_reason']) ?></div>
              <?php endif; ?>
              <div style="display:flex; gap:6px; flex-wrap:wrap; align-items:center;">
                <a href="<?= BASE_URL ?>actions/view_document.php?id=<?= (int)$iDoc['id'] ?>" target="_blank" class="btn-o btn-sm">
                  <i class="fa-solid fa-eye"></i> View File
                </a>
                <?php if ($iSt !== 'approved'): ?>
                  <form method="post" style="margin:0;">
                    <?= csrf_field() ?>
                    <input type="hidden" name="verif_op" value="review_doc">
                    <input type="hidden" name="doc_id" value="<?= (int)$iDoc['id'] ?>">
                    <input type="hidden" name="status" value="approved">
                    <input type="hidden" name="back_status" value="<?= e($tab) ?>">
                    <input type="hidden" name="back_q" value="<?= e($q) ?>">
                    <button type="submit" class="btn-b btn-sm">Approve</button>
                  </form>
                <?php endif; ?>
                <form method="post" style="display:flex; gap:4px; flex:1; min-width:170px; margin:0;">
                  <?= csrf_field() ?>
                  <input type="hidden" name="verif_op" value="review_doc">
                  <input type="hidden" name="doc_id" value="<?= (int)$iDoc['id'] ?>">
                  <input type="hidden" name="status" value="rejected">
                  <input type="hidden" name="back_status" value="<?= e($tab) ?>">
                  <input type="hidden" name="back_q" value="<?= e($q) ?>">
                  <input type="text" name="rejection_reason" required maxlength="240" placeholder="Rejection reason *" style="flex:1; min-width:100px; padding:5px 8px; border:1px solid #cbd5e1; border-radius:6px; font-size:11.5px;">
                  <button type="submit" class="btn-r btn-sm">Reject</button>
                </form>
              </div>
            <?php else: ?>
              <div style="font-size:11.5px; color:#64748b;">No valid file submitted yet by this renter.</div>
            <?php endif; ?>
          </div>
        <?php endforeach; ?>
      </div>
    </div>
  <?php endforeach; ?>
  <?php if (empty($renterRows)): ?>
    <p class="sub" style="text-align:center; padding:20px 0;">No customer accounts match your search.</p>
  <?php endif; ?>
</div>

<!-- Individual Document Review Queue -->
<div class="card">
  <div style="display:flex; justify-content:space-between; align-items:center; flex-wrap:wrap; gap:10px; margin-bottom:14px;">
    <div class="tabs" style="margin:0;">
      <a class="<?= $tab === 'pending' ? 'on' : '' ?>" href="?status=pending<?= $q !== '' ? '&q=' . urlencode($q) : '' ?>">Pending Review (<?= (int)($counts['pending'] ?? 0) ?>)</a>
      <a class="<?= $tab === 'approved' ? 'on' : '' ?>" href="?status=approved<?= $q !== '' ? '&q=' . urlencode($q) : '' ?>">Approved (<?= (int)($counts['approved'] ?? 0) ?>)</a>
      <a class="<?= $tab === 'rejected' ? 'on' : '' ?>" href="?status=rejected<?= $q !== '' ? '&q=' . urlencode($q) : '' ?>">Rejected (<?= (int)($counts['rejected'] ?? 0) ?>)</a>
      <a class="<?= $tab === 'expired' ? 'on' : '' ?>" href="?status=expired<?= $q !== '' ? '&q=' . urlencode($q) : '' ?>">Expired (<?= (int)($counts['expired'] ?? 0) ?>)</a>
      <a class="<?= $tab === 'all' ? 'on' : '' ?>" href="?status=all<?= $q !== '' ? '&q=' . urlencode($q) : '' ?>">All (<?= array_sum($counts) ?>)</a>
    </div>
  </div>

  <div class="tbl-wrap">
    <table class="tbl">
      <thead>
        <tr>
          <th>Renter</th>
          <th>Document &amp; File</th>
          <th>Status &amp; Review Info</th>
          <th>Admin Decision</th>
        </tr>
      </thead>
      <tbody>
        <?php foreach ($rows as $r):
          $dtLbl = $docTypes[$r['document_type']]['label'] ?? $r['document_type'];
          $sm = $statusOpts[$r['status']] ?? $statusOpts['pending'];
          $rName = trim(($r['first_name'] ?? '') . ' ' . (($r['last_name'] ?? '') === '-' ? '' : ($r['last_name'] ?? '')));
          $viewUrl = BASE_URL . 'actions/view_document.php?id=' . (int)$r['id'];
        ?>
          <tr>
            <td>
              <strong><?= e($rName) ?></strong><br>
              <small class="sub"><?= e($r['user_email']) ?></small><br>
              <small class="sub"><?= e($r['user_phone'] ?: '—') ?></small>
            </td>
            <td>
              <strong><?= e($dtLbl) ?></strong><br>
              <?php if (!empty($r['document_subtype'])): ?><small class="sub"><?= e($r['document_subtype']) ?></small><br><?php endif; ?>
              <?php if (!empty($r['document_number'])): ?><small class="sub">Ref #: <?= e($r['document_number']) ?></small><br><?php endif; ?>
              <?php if (!empty($r['expires_at'])): ?><small class="sub">Expires: <?= date('M j, Y', strtotime($r['expires_at'])) ?></small><br><?php endif; ?>
              <small class="sub">Uploaded: <?= date('M j, Y · g:i A', strtotime($r['uploaded_at'])) ?> PHT</small><br>
              <a href="<?= e($viewUrl) ?>" target="_blank" class="btn-o btn-sm" style="margin-top:6px; display:inline-flex; align-items:center; gap:4px;">
                <i class="fa-solid fa-lock"></i> View Protected File
              </a>
            </td>
            <td>
              <span style="display:inline-block; font-size:11px; font-weight:800; padding:3px 9px; border-radius:999px; background:<?= e($sm['bg']) ?>; border:1px solid <?= e($sm['border']) ?>; color:<?= e($sm['color']) ?>;">
                <?= e($sm['label']) ?>
              </span>
              <?php if (!empty($r['rejection_reason'])): ?>
                <div style="margin-top:5px; font-size:11.5px; color:#b91c1c; background:#fef2f2; border:1px solid #fecaca; padding:4px 7px; border-radius:6px; max-width:220px;">
                  <?= e($r['rejection_reason']) ?>
                </div>
              <?php endif; ?>
              <?php if (!empty($r['reviewed_at'])): ?>
                <div style="margin-top:4px;"><small class="sub">Reviewed <?= date('M j, g:i A', strtotime($r['reviewed_at'])) ?> by <?= e($r['reviewed_by_name'] ?: 'Admin') ?></small></div>
              <?php endif; ?>
            </td>
            <td style="min-width:250px;">
              <form method="post" style="display:flex; flex-direction:column; gap:6px;">
                <?= csrf_field() ?>
                <input type="hidden" name="verif_op" value="review_doc">
                <input type="hidden" name="doc_id" value="<?= (int)$r['id'] ?>">
                <input type="hidden" name="back_status" value="<?= e($tab) ?>">
                <input type="hidden" name="back_q" value="<?= e($q) ?>">
                <select name="status" style="padding:6px 8px; border:1px solid var(--line); border-radius:7px; font-size:12px; font-weight:600;">
                  <?php foreach ($statusOpts as $sk => $sMeta): ?>
                    <option value="<?= e($sk) ?>" <?= $r['status'] === $sk ? 'selected' : '' ?>><?= e($sMeta['label']) ?></option>
                  <?php endforeach; ?>
                </select>
                <input type="text" name="rejection_reason" maxlength="240" value="<?= e($r['rejection_reason'] ?? '') ?>" placeholder="Rejection reason (required if Rejected)" style="padding:6px 8px; border:1px solid var(--line); border-radius:7px; font-size:12px;">
                <div style="display:flex; gap:6px;">
                  <button type="submit" class="btn-d btn-sm" style="flex:1;">Save Decision</button>
                </div>
              </form>
              <form method="post" data-confirm="Permanently delete this document file?" style="margin-top:6px;">
                <?= csrf_field() ?>
                <input type="hidden" name="verif_op" value="delete_doc">
                <input type="hidden" name="doc_id" value="<?= (int)$r['id'] ?>">
                <input type="hidden" name="back_status" value="<?= e($tab) ?>">
                <input type="hidden" name="back_q" value="<?= e($q) ?>">
                <button type="submit" class="btn-r btn-sm" style="width:100%;"><i class="fa-solid fa-trash-can"></i> Delete Document</button>
              </form>
            </td>
          </tr>
        <?php endforeach; ?>
        <?php if (empty($rows)): ?>
          <tr><td colspan="4" style="text-align:center; padding:28px; color:#64748b;">No customer documents in this view.</td></tr>
        <?php endif; ?>
      </tbody>
    </table>
  </div>
</div>

<!-- Verification & NBI Clearance Policy Configuration -->
<form method="post" class="card" style="max-width:820px;">
  <?= csrf_field() ?>
  <input type="hidden" name="verif_op" value="save_policy">
  <div style="display:flex; justify-content:space-between; align-items:center; flex-wrap:wrap; gap:8px; margin-bottom:12px;">
    <div>
      <h2 style="margin:0 0 3px; font-size:17px;">Verification Requirements &amp; NBI Clearance Policy</h2>
      <p class="sub" style="margin:0;">Configure required documents per rental type and whether NBI Clearance is required for a documented business reason.</p>
    </div>
    <span class="badge b-blue">COMPLIANCE POLICY</span>
  </div>

  <div class="row2" style="margin-bottom:12px;">
    <label style="display:flex; align-items:flex-start; gap:8px; padding:12px; border:1px solid #e2e8f0; border-radius:9px; background:#f8fafc; cursor:pointer; font-size:12.5px;">
      <input type="checkbox" name="verify_require_self_drive" value="1" <?= $polCfg['require_self_drive'] ? 'checked' : '' ?> style="margin-top:2px;">
      <span><strong>Require Verification for Self-Drive</strong><br><small class="sub">Requires approved Government ID, Driver's License, Selfie with ID, and Proof of Address.</small></span>
    </label>
    <label style="display:flex; align-items:flex-start; gap:8px; padding:12px; border:1px solid #e2e8f0; border-radius:9px; background:#f8fafc; cursor:pointer; font-size:12.5px;">
      <input type="checkbox" name="verify_require_with_driver" value="1" <?= $polCfg['require_with_driver'] ? 'checked' : '' ?> style="margin-top:2px;">
      <span><strong>Require Verification for With-Driver</strong><br><small class="sub">Requires approved Government ID, Selfie with ID, and Proof of Address (Driver's License not required).</small></span>
    </label>
  </div>

  <div class="row2">
    <div class="field">
      <label>NBI Clearance Policy (Only Required When Policy Specifies)</label>
      <select name="verify_nbi_policy">
        <?php foreach ($nbiOpts as $nk => $nl): ?>
          <option value="<?= e($nk) ?>" <?= $rawNbiPol === $nk ? 'selected' : '' ?>><?= e($nl) ?></option>
        <?php endforeach; ?>
      </select>
    </div>
    <div class="field">
      <label>Document Retention Period (Days)</label>
      <input type="number" min="30" max="730" name="verify_doc_retention_days" value="<?= (int)$polCfg['retention_days'] ?>" required>
    </div>
  </div>

  <div class="field">
    <label>Approved Business Reason for NBI Clearance (Required if NBI Policy is Enabled)</label>
    <input type="text" name="verify_nbi_business_reason" maxlength="255" value="<?= e($rawNbiReason) ?>" placeholder="e.g. Required for multi-day out-of-town high-value vehicle security screening">
    <small style="font-size:11px; color:#64748b;">NBI Clearance is never forced on all customers unless explicitly configured above with an approved business reason.</small>
  </div>

  <button type="submit" class="btn-d">Save Verification Policy</button>
</form>

<?php require __DIR__ . '/../includes/admin_footer.php'; ?>
