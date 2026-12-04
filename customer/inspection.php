<?php
$pageTitle = 'Vehicle Inspections & Damage Reports';
$nav = '';
require_once __DIR__ . '/../includes/customer_header.php';

$refCode = trim((string)($_GET['ref'] ?? ''));
$resIdParam = (int)($_GET['id'] ?? 0);
$uid = customer_user_id();

// Strictly enforce booking ownership — never allow access to another customer's reports
$b = null;
$baseSql = "SELECT r.*, v.brand, v.make, v.model, v.plate_number, v.category, v.year
            FROM reservations r
            JOIN vehicles v ON r.vehicle_id = v.id
            WHERE ";
if ($refCode !== '') {
    $st = $pdo->prepare($baseSql . "r.reference_code = ? AND r.user_id = ? LIMIT 1");
    $st->execute([$refCode, $uid]);
    $b = $st->fetch(PDO::FETCH_ASSOC) ?: null;
} elseif ($resIdParam > 0) {
    $st = $pdo->prepare($baseSql . "r.id = ? AND r.user_id = ? LIMIT 1");
    $st->execute([$resIdParam, $uid]);
    $b = $st->fetch(PDO::FETCH_ASSOC) ?: null;
}

if (!$b) {
    flash_set('error', 'Inspection and damage reports not found or you do not have permission to view this booking.');
    redirect('customer/history.php');
}

$resId = (int)$b['id'];
$vehName = trim(($b['brand'] ?: $b['make']) . ' ' . $b['model']);
$insp = get_booking_inspections($pdo, $resId);
$pre = $insp['pre_release'];
$post = $insp['post_return'];
$prePhotos = $pre ? decode_local_photos_json($pre['photos_json'] ?? '') : [];
$postPhotos = $post ? decode_local_photos_json($post['photos_json'] ?? '') : [];
$damageReports = get_booking_damage_reports($pdo, $resId);
$statusOpts = get_damage_report_status_options();
$respOpts = get_damage_responsibility_options();
?>

<style>
.ci-wrap { max-width: 920px; margin: 0 auto 36px; }
.ci-card { background:#fff; border:1px solid #e2e8f0; border-radius:14px; padding:22px 24px; margin-bottom:18px; box-shadow:0 4px 16px rgba(15,23,42,0.04); }
.ci-grid { display:grid; grid-template-columns:repeat(2, minmax(0, 1fr)); gap:10px 16px; margin-top:12px; }
.ci-kv { background:#f8fafc; border:1px solid #e2e8f0; border-radius:9px; padding:9px 12px; }
.ci-lbl { font-size:10.5px; font-weight:700; color:#64748b; text-transform:uppercase; letter-spacing:0.04em; margin-bottom:2px; }
.ci-val { font-size:13px; font-weight:700; color:#0f172a; word-break:break-word; }
.ci-gallery { display:flex; flex-wrap:wrap; gap:10px; margin-top:14px; }
.ci-photo { display:block; width:136px; height:96px; border-radius:9px; overflow:hidden; border:1px solid #cbd5e1; }
.ci-photo img { width:100%; height:100%; object-fit:cover; display:block; }
@media (max-width: 680px) { .ci-grid { grid-template-columns: 1fr; } .ci-card { padding:16px; } }
</style>

<div class="ci-wrap">
    <div style="display:flex; justify-content:space-between; align-items:center; flex-wrap:wrap; gap:10px; margin-bottom:16px;">
        <a href="<?= $C ?>receipt.php?ref=<?= urlencode($b['reference_code']) ?>" style="display:inline-flex; align-items:center; gap:6px; color:#0284c7; font-weight:700; text-decoration:none; font-size:13.5px;">
            <i class="fa-solid fa-arrow-left"></i> Back to Booking Receipt
        </a>
        <div style="display:flex; gap:8px; flex-wrap:wrap;">
            <?php if (is_confirmed_booking_status($b['status'])): ?>
                <a href="<?= $C ?>contract.php?ref=<?= urlencode($b['reference_code']) ?>" style="display:inline-flex; align-items:center; gap:6px; padding:8px 13px; border-radius:8px; border:1px solid #cbd5e1; background:#ffffff; color:#0f172a; font-size:12.5px; font-weight:700; text-decoration:none;">
                    <i class="fa-solid fa-file-contract"></i> View Rental Contract
                </a>
            <?php endif; ?>
            <button type="button" onclick="window.print();" style="display:inline-flex; align-items:center; gap:6px; padding:8px 13px; border-radius:8px; border:1px solid #0284c7; background:#0284c7; color:#ffffff; font-size:12.5px; font-weight:700; cursor:pointer;">
                <i class="fa-solid fa-print"></i> Print Report
            </button>
        </div>
    </div>

    <!-- Header Card -->
    <div class="ci-card" style="background:linear-gradient(135deg,#0f172a,#1e293b); color:#fff; border:none;">
        <div style="font-size:11px; font-weight:800; letter-spacing:0.06em; text-transform:uppercase; color:#38bdf8;">Vehicle Condition &amp; Damage Documentation</div>
        <h1 style="margin:5px 0 6px; font-size:21px; color:#fff;">Inspection &amp; Damage Reports</h1>
        <div style="font-size:13px; color:#cbd5e1;">
            Booking <strong style="color:#fff;"><?= e($b['reference_code']) ?></strong> &middot;
            <strong style="color:#fff;"><?= e($vehName) ?></strong> (Plate <?= e($b['plate_number']) ?>) &middot;
            Status: <strong style="color:#fff;"><?= e(status_label($b['status'])) ?></strong>
        </div>
    </div>

    <!-- Section 1: Before Vehicle Release Inspection -->
    <div class="ci-card" id="preReleaseSection">
        <div style="display:flex; justify-content:space-between; align-items:center; flex-wrap:wrap; gap:8px;">
            <h2 style="margin:0; font-size:16.5px; color:#0f172a;"><i class="fa-solid fa-clipboard-check" style="color:#0284c7; margin-right:6px;"></i>1. Before Vehicle Release Inspection</h2>
            <span style="font-size:11.5px; font-weight:700; padding:3px 10px; border-radius:999px; background:<?= $pre ? '#dcfce7' : '#f1f5f9' ?>; color:<?= $pre ? '#15803d' : '#64748b' ?>;">
                <?= $pre ? 'Recorded' : 'Not Yet Recorded' ?>
            </span>
        </div>

        <?php if (!$pre): ?>
            <p style="margin:10px 0 0; font-size:13px; color:#64748b;">No before-release inspection record has been uploaded yet. DriveSphere staff will log pre-existing vehicle conditions, fuel level, odometer reading, and handover photos before releasing the vehicle.</p>
        <?php else: ?>
            <div style="font-size:12px; color:#64748b; margin-top:4px;">
                Recorded on <strong><?= date('F j, Y · g:i A', strtotime($pre['inspected_at'])) ?> PHT</strong> by <?= e($pre['inspector_name']) ?>
            </div>
            <div class="ci-grid">
                <div class="ci-kv"><div class="ci-lbl">Odometer / Mileage Out</div><div class="ci-val"><?= number_format((int)$pre['odometer_reading']) ?> km</div></div>
                <div class="ci-kv"><div class="ci-lbl">Fuel Level</div><div class="ci-val"><?= e($pre['fuel_level']) ?></div></div>
                <div class="ci-kv"><div class="ci-lbl">Interior Condition</div><div class="ci-val"><?= e($pre['interior_condition'] ?: '—') ?></div></div>
                <div class="ci-kv"><div class="ci-lbl">Tire Condition</div><div class="ci-val"><?= e($pre['tire_condition'] ?: '—') ?></div></div>
                <div class="ci-kv"><div class="ci-lbl">Existing Scratches</div><div class="ci-val"><?= e($pre['existing_scratches'] ?: 'None recorded') ?></div></div>
                <div class="ci-kv"><div class="ci-lbl">Existing Dents</div><div class="ci-val"><?= e($pre['existing_dents'] ?: 'None recorded') ?></div></div>
                <div class="ci-kv"><div class="ci-lbl">Broken or Missing Parts</div><div class="ci-val"><?= e($pre['broken_missing_parts'] ?: 'None recorded') ?></div></div>
                <div class="ci-kv"><div class="ci-lbl">Other Existing Issues</div><div class="ci-val"><?= e($pre['other_issues'] ?: 'None recorded') ?></div></div>
                <?php if (!empty($pre['remarks'])): ?>
                    <div class="ci-kv" style="grid-column:1 / -1;"><div class="ci-lbl">Inspector Remarks</div><div class="ci-val" style="font-weight:500;"><?= e($pre['remarks']) ?></div></div>
                <?php endif; ?>
            </div>
            <?php if (!empty($prePhotos)): ?>
                <div style="margin-top:12px; font-size:11.5px; font-weight:700; color:#475569; text-transform:uppercase;">Pre-Release Photos (<?= count($prePhotos) ?>)</div>
                <div class="ci-gallery">
                    <?php foreach ($prePhotos as $ph): ?>
                        <a href="<?= BASE_URL . e($ph) ?>" target="_blank" class="ci-photo">
                            <img src="<?= BASE_URL . e($ph) ?>" alt="Pre-Release Inspection Photo">
                        </a>
                    <?php endforeach; ?>
                </div>
            <?php endif; ?>
        <?php endif; ?>
    </div>

    <!-- Section 2: After Vehicle Return Inspection -->
    <div class="ci-card" id="postReturnSection">
        <div style="display:flex; justify-content:space-between; align-items:center; flex-wrap:wrap; gap:8px;">
            <h2 style="margin:0; font-size:16.5px; color:#0f172a;"><i class="fa-solid fa-clipboard-list" style="color:#0f766e; margin-right:6px;"></i>2. After Vehicle Return Inspection</h2>
            <span style="font-size:11.5px; font-weight:700; padding:3px 10px; border-radius:999px; background:<?= $post ? '#dcfce7' : '#f1f5f9' ?>; color:<?= $post ? '#15803d' : '#64748b' ?>;">
                <?= $post ? 'Recorded' : 'Pending Return' ?>
            </span>
        </div>

        <?php if (!$post): ?>
            <p style="margin:10px 0 0; font-size:13px; color:#64748b;">Post-return inspection details will appear here once the vehicle is returned and inspected at the hub.</p>
        <?php else: ?>
            <div style="font-size:12px; color:#64748b; margin-top:4px;">
                Return Date &amp; Time: <strong><?= date('F j, Y · g:i A', strtotime($post['inspected_at'])) ?> PHT</strong> &middot; Inspected by <?= e($post['inspector_name']) ?>
            </div>
            <div class="ci-grid">
                <div class="ci-kv"><div class="ci-lbl">Return Condition</div><div class="ci-val"><?= e($post['return_condition'] ?: '—') ?></div></div>
                <div class="ci-kv"><div class="ci-lbl">Return Fuel Level</div><div class="ci-val"><?= e($post['fuel_level']) ?></div></div>
                <div class="ci-kv">
                    <div class="ci-lbl">Return Mileage / Odometer</div>
                    <div class="ci-val">
                        <?= number_format((int)$post['odometer_reading']) ?> km
                        <?php if ($pre && (int)$post['odometer_reading'] >= (int)$pre['odometer_reading']): ?>
                            <small style="color:#0284c7;">(+<?= number_format((int)$post['odometer_reading'] - (int)$pre['odometer_reading']) ?> km driven)</small>
                        <?php endif; ?>
                    </div>
                </div>
                <div class="ci-kv"><div class="ci-lbl">Missing Accessories</div><div class="ci-val"><?= e($post['missing_accessories'] ?: 'None recorded') ?></div></div>
                <div class="ci-kv" style="grid-column:1 / -1;"><div class="ci-lbl">New Visible Damage</div><div class="ci-val"><?= e($post['new_visible_damage'] ?: 'No new visible damage recorded') ?></div></div>
                <?php if (!empty($post['remarks'])): ?>
                    <div class="ci-kv" style="grid-column:1 / -1;"><div class="ci-lbl">Return Inspection Remarks</div><div class="ci-val" style="font-weight:500;"><?= e($post['remarks']) ?></div></div>
                <?php endif; ?>
            </div>
            <?php if (!empty($postPhotos)): ?>
                <div style="margin-top:12px; font-size:11.5px; font-weight:700; color:#475569; text-transform:uppercase;">Post-Return Photos (<?= count($postPhotos) ?>)</div>
                <div class="ci-gallery">
                    <?php foreach ($postPhotos as $ph): ?>
                        <a href="<?= BASE_URL . e($ph) ?>" target="_blank" class="ci-photo">
                            <img src="<?= BASE_URL . e($ph) ?>" alt="Post-Return Inspection Photo">
                        </a>
                    <?php endforeach; ?>
                </div>
            <?php endif; ?>
        <?php endif; ?>
    </div>

    <!-- Section 3: Reported Damage Reports -->
    <div class="ci-card" id="damageReportsSection">
        <h2 style="margin:0 0 8px; font-size:16.5px; color:#0f172a;"><i class="fa-solid fa-shield-halved" style="color:#dc2626; margin-right:6px;"></i>3. Reported Vehicle Damage (<?= count($damageReports) ?>)</h2>
        <div style="background:#eff6ff; border:1px solid #bfdbfe; border-radius:9px; padding:10px 14px; font-size:12px; color:#1e3a8a; line-height:1.5; margin-bottom:14px;">
            <i class="fa-solid fa-circle-info" style="color:#0284c7; margin-right:4px;"></i>
            A logged damage report documents inspection findings only and <strong>does not automatically charge your account</strong>. Responsibility and any final approved charges are determined strictly per your signed Rental Contract, before-and-after inspection evidence, and applicable insurance terms.
        </div>

        <?php if (empty($damageReports)): ?>
            <p style="margin:0; font-size:13px; color:#15803d; font-weight:600;"><i class="fa-solid fa-circle-check"></i> No new damage reports have been filed for this booking.</p>
        <?php else: ?>
            <?php foreach ($damageReports as $dr):
                $sm = $statusOpts[$dr['status']] ?? $statusOpts['reported'];
                $drPhotos = decode_local_photos_json($dr['photos_json'] ?? '');
            ?>
                <div style="border:1.5px solid #e2e8f0; border-radius:12px; padding:16px; margin-bottom:14px;">
                    <div style="display:flex; justify-content:space-between; align-items:flex-start; flex-wrap:wrap; gap:8px; margin-bottom:8px;">
                        <div>
                            <span style="font-size:11px; font-weight:800; color:#475569; background:#f1f5f9; padding:2px 8px; border-radius:5px;"><?= e($dr['report_code']) ?></span>
                            <span style="font-size:11px; font-weight:800; color:#b91c1c; background:#fee2e2; padding:2px 8px; border-radius:5px; margin-left:4px;"><?= e($dr['severity']) ?></span>
                            <h3 style="margin:6px 0 2px; font-size:15px; color:#0f172a;"><?= e($dr['title']) ?></h3>
                            <div style="font-size:11.5px; color:#64748b;">Reported <?= date('M j, Y · g:i A', strtotime($dr['created_at'])) ?> PHT</div>
                        </div>
                        <span style="font-size:11.5px; font-weight:800; padding:4px 10px; border-radius:999px; background:<?= e($sm['bg']) ?>; border:1px solid <?= e($sm['border']) ?>; color:<?= e($sm['color']) ?>;">
                            <?= e($sm['label']) ?>
                        </span>
                    </div>

                    <p style="margin:0 0 10px; font-size:13px; color:#334155; line-height:1.55;"><?= e($dr['description']) ?></p>

                    <div class="ci-grid">
                        <div class="ci-kv">
                            <div class="ci-lbl">Estimated Repair Cost</div>
                            <div class="ci-val"><?= $dr['estimated_repair_cost'] !== null ? money($dr['estimated_repair_cost']) : 'Not yet estimated' ?></div>
                        </div>
                        <div class="ci-kv">
                            <div class="ci-lbl">Final Approved Repair Cost</div>
                            <div class="ci-val"><?= $dr['final_approved_cost'] !== null ? money($dr['final_approved_cost']) : 'Pending review &amp; approval' ?></div>
                        </div>
                        <div class="ci-kv" style="grid-column:1 / -1;">
                            <div class="ci-lbl">Responsibility Determination</div>
                            <div class="ci-val"><?= e($respOpts[$dr['responsibility_determination']] ?? $dr['responsibility_determination']) ?></div>
                        </div>
                        <?php if (!empty($dr['admin_remarks'])): ?>
                            <div class="ci-kv" style="grid-column:1 / -1;">
                                <div class="ci-lbl">Review Remarks &amp; Resolution Notes</div>
                                <div class="ci-val" style="font-weight:500;"><?= e($dr['admin_remarks']) ?></div>
                            </div>
                        <?php endif; ?>
                    </div>

                    <?php if (!empty($drPhotos)): ?>
                        <div style="margin-top:12px; font-size:11.5px; font-weight:700; color:#475569; text-transform:uppercase;">Supporting Photos (<?= count($drPhotos) ?>)</div>
                        <div class="ci-gallery">
                            <?php foreach ($drPhotos as $ph): ?>
                                <a href="<?= BASE_URL . e($ph) ?>" target="_blank" class="ci-photo">
                                    <img src="<?= BASE_URL . e($ph) ?>" alt="Damage Report Photo">
                                </a>
                            <?php endforeach; ?>
                        </div>
                    <?php endif; ?>
                </div>
            <?php endforeach; ?>
        <?php endif; ?>
    </div>
</div>

<?php require __DIR__ . '/../includes/customer_footer.php'; ?>
