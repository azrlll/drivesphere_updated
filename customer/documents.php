<?php
$pageTitle = 'Renter Verification & Required Documents';
$nav = 'documents';
require_once __DIR__ . '/../includes/customer_header.php';

$uid = customer_user_id();
$docTypes = get_supported_document_types();
$statusOpts = get_document_status_options();
$polCfg = get_verification_policy_settings($pdo);

if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST') {
    csrf_check('customer/documents.php');
    $op = trim((string)($_POST['doc_op'] ?? ''));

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

        // Check if replacing an existing document for this user + docType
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

    if ($op === 'delete_doc') {
        $docId = (int)($_POST['doc_id'] ?? 0);
        $stDel = $pdo->prepare("SELECT * FROM customer_documents WHERE id = ? AND user_id = ? LIMIT 1");
        $stDel->execute([$docId, $uid]);
        $rowDel = $stDel->fetch(PDO::FETCH_ASSOC);
        if ($rowDel) {
            $pdo->prepare("DELETE FROM customer_documents WHERE id = ? AND user_id = ?")->execute([$docId, $uid]);
            delete_private_document_file($rowDel['stored_filename']);
            flash_set('success', 'Document removed from protected storage.');
        } else {
            flash_set('error', 'Document not found.');
        }
        redirect('customer/documents.php');
    }
}

$docsMap = get_customer_documents_map($pdo, $uid);
$evalSelfCity = evaluate_customer_verification($pdo, $uid, 'self_drive', 'city');
$evalSelfOut  = evaluate_customer_verification($pdo, $uid, 'self_drive', 'out_of_town');
$evalDrvCity  = evaluate_customer_verification($pdo, $uid, 'with_driver', 'city');
$evalDrvOut   = evaluate_customer_verification($pdo, $uid, 'with_driver', 'out_of_town');

$selfReqKeys = array_unique(array_merge($evalSelfCity['required'], $evalSelfOut['required']));
$drvReqKeys  = array_unique(array_merge($evalDrvCity['required'], $evalDrvOut['required']));
?>

<style>
.vd-wrap { max-width: 960px; margin: 0 auto 40px; }
.vd-card { background:#fff; border:1px solid #e2e8f0; border-radius:14px; padding:20px 22px; margin-bottom:16px; box-shadow:0 4px 14px rgba(15,23,42,0.04); }
.vd-status-grid { display:grid; grid-template-columns:repeat(2, minmax(0, 1fr)); gap:14px; margin-bottom:16px; }
.vd-doc-grid { display:grid; grid-template-columns:repeat(2, minmax(0, 1fr)); gap:16px; }
.vd-doc-card { background:#fff; border:1.5px solid #e2e8f0; border-radius:14px; padding:18px; display:flex; flex-direction:column; justify-content:space-between; scroll-margin-top:84px; }
.vd-doc-card.approved { border-color:#86efac; }
.vd-doc-card.rejected { border-color:#fca5a5; background:#fffbfb; }
.vd-doc-card.expired { border-color:#cbd5e1; background:#f8fafc; }
.vd-preview-box { margin:10px 0 12px; padding:10px; border:1px solid #e2e8f0; border-radius:10px; background:#f8fafc; display:flex; align-items:center; gap:12px; }
.vd-preview-thumb { width:84px; height:62px; border-radius:7px; object-fit:cover; border:1px solid #cbd5e1; background:#fff; flex-shrink:0; }
.vd-input { width:100%; padding:8px 10px; border:1px solid #cbd5e1; border-radius:8px; font-size:12.5px; box-sizing:border-box; background:#fff; color:#0f172a; }
.vd-lbl { display:block; font-size:11px; font-weight:700; color:#475569; margin-bottom:4px; text-transform:uppercase; letter-spacing:0.04em; }
@media (max-width: 760px) { .vd-status-grid, .vd-doc-grid { grid-template-columns: 1fr; } }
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

    <?php flash_show(); ?>

    <!-- Header -->
    <div class="vd-card" style="background:linear-gradient(135deg,#0f172a,#1e293b); color:#fff; border:none;">
        <div style="font-size:11px; font-weight:800; letter-spacing:0.08em; text-transform:uppercase; color:#38bdf8;">Renter Identity &amp; Document Verification</div>
        <h1 style="margin:5px 0 6px; font-size:22px; color:#fff;">Verification &amp; Required Documents</h1>
        <p style="margin:0; font-size:13px; color:#cbd5e1; line-height:1.5;">
            Upload and track your verification documents to unlock vehicle bookings. Requirements depend on whether you book a <strong>Self-Drive</strong> or <strong>With Driver</strong> rental.
        </p>
    </div>

    <!-- Overall Eligibility Summary (Self-Drive vs With-Driver) -->
    <div class="vd-status-grid">
        <div class="vd-card" style="margin:0; border-left:4px solid <?= $evalSelfCity['eligible'] ? '#16a34a' : '#d97706' ?>;">
            <div style="display:flex; justify-content:space-between; align-items:center; gap:8px; margin-bottom:6px;">
                <strong style="font-size:14px; color:#0f172a;"><i class="fa-solid fa-car-side" style="color:#0284c7; margin-right:5px;"></i>Self-Drive Eligibility</strong>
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
                <strong style="font-size:14px; color:#0f172a;"><i class="fa-solid fa-user-tie" style="color:#0f766e; margin-right:5px;"></i>With-Driver Eligibility</strong>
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

    <!-- Document Upload & Status Cards -->
    <div class="vd-doc-grid">
        <?php foreach ($docTypes as $dtKey => $dtMeta):
            $doc = $docsMap[$dtKey] ?? null;
            $stKey = $doc ? ($doc['status'] ?? 'pending') : 'missing';
            $stMeta = $doc ? ($statusOpts[$stKey] ?? $statusOpts['pending']) : ['label' => 'Not Submitted', 'bg' => '#f1f5f9', 'border' => '#cbd5e1', 'color' => '#475569'];

            $reqBadges = [];
            if (in_array($dtKey, $selfReqKeys, true)) $reqBadges[] = 'Required for Self-Drive';
            if (in_array($dtKey, $drvReqKeys, true))  $reqBadges[] = 'Required for With-Driver';
            if (empty($reqBadges)) {
                $reqBadges[] = ($dtKey === 'nbi_clearance') ? 'Optional (Not Required by Current Policy)' : 'Optional / If Applicable';
            }
            $isImg = $doc && str_starts_with((string)$doc['mime_type'], 'image/');
            $previewUrl = $doc ? (BASE_URL . 'actions/view_document.php?id=' . (int)$doc['id']) : '';
        ?>
            <div class="vd-doc-card <?= e($stKey) ?>" id="doc-<?= e($dtKey) ?>">
                <div>
                    <div style="display:flex; justify-content:space-between; align-items:flex-start; gap:8px; margin-bottom:6px;">
                        <div>
                            <div style="font-size:10px; font-weight:800; color:#0284c7; text-transform:uppercase; letter-spacing:0.05em;"><?= e($dtMeta['category']) ?></div>
                            <h3 style="margin:2px 0 0; font-size:15px; font-weight:800; color:#0f172a;"><?= e($dtMeta['label']) ?></h3>
                        </div>
                        <span style="font-size:11px; font-weight:800; padding:3px 9px; border-radius:999px; white-space:nowrap; background:<?= e($stMeta['bg']) ?>; border:1px solid <?= e($stMeta['border']) ?>; color:<?= e($stMeta['color']) ?>;">
                            <?= e($stMeta['label']) ?>
                        </span>
                    </div>

                    <div style="display:flex; flex-wrap:wrap; gap:5px; margin-bottom:8px;">
                        <?php foreach ($reqBadges as $rb): ?>
                            <span style="font-size:10.5px; font-weight:700; padding:2px 7px; border-radius:5px; background:<?= str_starts_with($rb, 'Required') ? '#e0f2fe' : '#f1f5f9' ?>; color:<?= str_starts_with($rb, 'Required') ? '#0369a1' : '#64748b' ?>;"><?= e($rb) ?></span>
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
                                    <form method="post" action="<?= $C ?>documents.php" data-confirm="Remove this uploaded document from protected storage?" style="margin:0; display:inline;">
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
                            <label class="vd-lbl">Document Type</label>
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
                                    <label class="vd-lbl">ID / Reference # (Optional)</label>
                                    <input type="text" name="document_number" maxlength="80" class="vd-input" value="<?= e($doc['document_number'] ?? '') ?>" placeholder="e.g. N02-14-048291">
                                </div>
                            <?php endif; ?>
                            <?php if ($dtMeta['has_expiry']): ?>
                                <div>
                                    <label class="vd-lbl">Expiry Date <?= $dtKey === 'drivers_license' ? '(Recommended)' : '(Optional)' ?></label>
                                    <input type="date" name="expires_at" class="vd-input" value="<?= e($doc['expires_at'] ?? '') ?>" min="<?= date('Y-m-d') ?>">
                                </div>
                            <?php endif; ?>
                        </div>
                    <?php endif; ?>

                    <div style="margin-bottom:10px;">
                        <label class="vd-lbl"><?= $doc ? 'Replace Document File' : 'Upload Document File' ?> (JPG, PNG, WebP, or PDF &mdash; max 5 MB)</label>
                        <input type="file" name="doc_file" required accept="image/jpeg,image/png,image/webp,application/pdf" class="vd-input" style="padding:6px;">
                    </div>

                    <button type="submit" style="width:100%; padding:9px 12px; border:none; border-radius:8px; background:<?= $doc ? '#0f172a' : '#0284c7' ?>; color:#fff; font-size:12.5px; font-weight:700; cursor:pointer;">
                        <i class="fa-solid fa-upload"></i> <?= $doc ? 'Replace Document' : 'Upload &amp; Submit for Verification' ?>
                    </button>
                </form>
            </div>
        <?php endforeach; ?>
    </div>
</div>

<?php require __DIR__ . '/../includes/customer_footer.php'; ?>
