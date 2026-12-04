<?php
/**
 * Shared formal Vehicle Rental Contract renderer.
 * Renders strictly from the immutable `rental_contracts` snapshot ($contract)
 * so historical contracts never change if vehicle prices or global policies change later.
 *
 * Expected variables:
 *   $contract  (array) - row from rental_contracts
 *   $booking   (array) - row from reservations (for status & documented post-confirmation toll_notes addendum only)
 *   $viewMode  (string) - 'customer' or 'admin'
 *   $pdfUrl    (string) - URL to download contract PDF
 *   $backUrl   (string) - Back navigation URL
 *   $backLabel (string) - Back navigation label
 */

$damageSections = json_decode((string)($contract['damage_policy_snapshot'] ?? ''), true);
if (!is_array($damageSections) || empty($damageSections)) {
    $damageSections = get_contract_damage_policy_sections();
}
$earlyOpts = get_early_return_policy_options();
$earlyPolicyTitle = $earlyOpts[$contract['early_return_policy_key'] ?? 'non_refundable'] ?? $earlyOpts['non_refundable'];
$tollMetaCtr = get_toll_policy_meta($contract['toll_responsibility'] ?? 'renter_pays');
$svcLabelCtr = service_type_label($contract['service_type'] ?? 'self_drive');
$locLabelCtr = driving_location_label($contract['driving_location'] ?? 'city');
$driverFeeCtr = (float)($contract['driver_fee'] ?? 0);
$pickupTsCtr = strtotime($contract['pickup_datetime']);
$returnTsCtr = strtotime($contract['return_datetime']);
$genTsCtr = strtotime($contract['generated_at']);
$tollAddendum = trim((string)($booking['toll_notes'] ?? ''));
$isRenterAcked = !empty($contract['renter_acknowledged_at']);
$isCompanyAcked = !empty($contract['company_acknowledged_at']);
$ctrTermsCode = trim((string)($contract['terms_version_code'] ?? ($booking['terms_version_code'] ?? '')));
$ctrTermsAcceptedAt = $contract['terms_accepted_at'] ?? ($booking['terms_accepted_at'] ?? null);
$ctrTermsUrl = BASE_URL . 'terms.php' . ($ctrTermsCode !== '' ? '?version=' . urlencode($ctrTermsCode) : '');
?>
<style>
.ctr-wrap { max-width: 920px; margin: 0 auto 36px; }
.ctr-topbar { display:flex; justify-content:space-between; align-items:center; flex-wrap:wrap; gap:10px; margin-bottom:16px; }
.ctr-sheet { background:#ffffff; border:1px solid #cbd5e1; border-radius:14px; box-shadow:0 8px 28px rgba(15,23,42,0.06); overflow:hidden; }
.ctr-banner { background:linear-gradient(135deg,#0f172a,#1e293b); color:#ffffff; padding:24px 28px; display:flex; justify-content:space-between; align-items:flex-start; flex-wrap:wrap; gap:16px; }
.ctr-banner h1 { margin:4px 0 6px; font-size:22px; font-weight:800; color:#ffffff; letter-spacing:-0.01em; }
.ctr-meta-pills { display:flex; flex-wrap:wrap; gap:8px; margin-top:8px; }
.ctr-meta-pill { background:rgba(255,255,255,0.12); border:1px solid rgba(255,255,255,0.22); color:#f8fafc; font-size:11.5px; font-weight:700; padding:4px 10px; border-radius:999px; }
.ctr-body { padding:26px 28px; }
.ctr-sec { margin-bottom:24px; padding-bottom:20px; border-bottom:1px solid #e2e8f0; }
.ctr-sec:last-child { margin-bottom:0; padding-bottom:0; border-bottom:none; }
.ctr-sec-head { display:flex; align-items:center; gap:8px; font-size:13.5px; font-weight:800; text-transform:uppercase; letter-spacing:0.05em; color:#0f172a; margin:0 0 12px; }
.ctr-sec-num { width:24px; height:24px; border-radius:6px; background:#e0f2fe; color:#0369a1; display:inline-flex; align-items:center; justify-content:center; font-size:12px; font-weight:800; flex-shrink:0; }
.ctr-grid-2 { display:grid; grid-template-columns:repeat(2, minmax(0, 1fr)); gap:10px 18px; }
.ctr-kv { background:#f8fafc; border:1px solid #e2e8f0; border-radius:8px; padding:9px 12px; }
.ctr-kv-lbl { font-size:10.5px; font-weight:700; text-transform:uppercase; letter-spacing:0.04em; color:#64748b; margin-bottom:2px; }
.ctr-kv-val { font-size:13px; font-weight:700; color:#0f172a; word-break:break-word; }
.ctr-price-tbl { width:100%; border-collapse:collapse; margin-top:12px; font-size:13px; }
.ctr-price-tbl td { padding:9px 10px; border-bottom:1px solid #f1f5f9; vertical-align:top; }
.ctr-price-tbl td:last-child { text-align:right; font-weight:700; white-space:nowrap; }
.ctr-price-total { background:#0f172a; color:#ffffff; border-radius:10px; padding:14px 18px; display:flex; justify-content:space-between; align-items:center; margin-top:12px; }
.ctr-clause-card { background:#f8fafc; border:1px solid #e2e8f0; border-radius:10px; padding:12px 14px; margin-bottom:9px; font-size:12.5px; line-height:1.55; color:#334155; }
.ctr-clause-card strong { color:#0f172a; display:block; margin-bottom:3px; font-size:13px; }
.ctr-ack-grid { display:grid; grid-template-columns:repeat(2, minmax(0, 1fr)); gap:16px; margin-top:12px; }
.ctr-ack-box { border:1.5px solid #cbd5e1; border-radius:12px; padding:16px; background:#ffffff; }
.ctr-ack-box.acked { border-color:#86efac; background:#f0fdf4; }
.ctr-sig-line { margin-top:26px; padding-top:6px; border-top:1px solid #94a3b8; font-size:11px; color:#64748b; display:flex; justify-content:space-between; }
@media (max-width: 680px) {
    .ctr-grid-2, .ctr-ack-grid { grid-template-columns: 1fr; }
    .ctr-banner, .ctr-body { padding: 18px 16px; }
}
@media print {
    .noprint, header, nav, .p-nav, .topbar, .sidebar, footer { display:none !important; }
    body { background:#ffffff !important; }
    .ctr-sheet { border:none; box-shadow:none; }
    .ctr-banner { background:#0f172a !important; -webkit-print-color-adjust:exact; print-color-adjust:exact; }
    .ctr-price-total { background:#0f172a !important; -webkit-print-color-adjust:exact; print-color-adjust:exact; }
}
</style>

<div class="ctr-wrap">
    <div class="ctr-topbar noprint">
        <a href="<?= e($backUrl) ?>" style="display:inline-flex; align-items:center; gap:6px; color:#0284c7; font-weight:700; text-decoration:none; font-size:13.5px;">
            <i class="fa-solid fa-arrow-left"></i> <?= e($backLabel) ?>
        </a>
        <div style="display:flex; gap:8px; flex-wrap:wrap;">
            <button type="button" onclick="window.print();" style="display:inline-flex; align-items:center; gap:6px; padding:8px 14px; border-radius:8px; border:1px solid #cbd5e1; background:#ffffff; color:#0f172a; font-size:12.5px; font-weight:700; cursor:pointer;">
                <i class="fa-solid fa-print"></i> Print Contract
            </button>
            <a href="<?= e($pdfUrl) ?>" style="display:inline-flex; align-items:center; gap:6px; padding:8px 14px; border-radius:8px; border:1px solid #0284c7; background:#0284c7; color:#ffffff; font-size:12.5px; font-weight:700; text-decoration:none;">
                <i class="fa-solid fa-file-pdf"></i> Download PDF
            </a>
        </div>
    </div>

    <div class="ctr-sheet">
        <!-- Contract Header -->
        <div class="ctr-banner">
            <div>
                <div style="font-size:11px; font-weight:800; letter-spacing:0.08em; text-transform:uppercase; color:#38bdf8;">
                    <?= e($contract['company_name_snapshot']) ?> &bull; Official Vehicle Rental Agreement
                </div>
                <h1>Vehicle Rental Contract</h1>
                <div style="font-size:12px; color:#cbd5e1;"><?= e($contract['company_contact_snapshot']) ?></div>
                <div class="ctr-meta-pills">
                    <span class="ctr-meta-pill"><i class="fa-solid fa-file-contract"></i> Contract #: <?= e($contract['contract_number']) ?></span>
                    <span class="ctr-meta-pill"><i class="fa-solid fa-hashtag"></i> Booking Ref: <?= e($contract['booking_reference']) ?></span>
                    <span class="ctr-meta-pill"><i class="fa-regular fa-calendar"></i> Issued: <?= date('M j, Y · g:i A', $genTsCtr) ?> PHT</span>
                    <?php if ($ctrTermsCode !== ''): ?>
                        <span class="ctr-meta-pill"><i class="fa-solid fa-scale-balanced"></i> Terms Accepted: <?= e($ctrTermsCode) ?></span>
                    <?php endif; ?>
                </div>
            </div>
            <div style="text-align:right;">
                <span style="display:inline-block; padding:5px 12px; border-radius:999px; font-size:11.5px; font-weight:800; background:<?= ($isRenterAcked && $isCompanyAcked) ? '#16a34a' : '#0284c7' ?>; color:#ffffff;">
                    <?= ($isRenterAcked && $isCompanyAcked) ? 'ACKNOWLEDGED BY BOTH PARTIES' : 'CONFIRMED CONTRACT' ?>
                </span>
                <div style="font-size:11px; color:#94a3b8; margin-top:6px;">
                    Booking Status: <strong style="color:#ffffff;"><?= e(status_label($booking['status'] ?? 'reserved')) ?></strong>
                </div>
            </div>
        </div>

        <div class="ctr-body">
            <!-- Section 1: Renter Information -->
            <section class="ctr-sec">
                <h2 class="ctr-sec-head"><span class="ctr-sec-num">1</span> Renter Information</h2>
                <div class="ctr-grid-2">
                    <div class="ctr-kv">
                        <div class="ctr-kv-lbl">Full Name</div>
                        <div class="ctr-kv-val"><?= e($contract['renter_full_name']) ?></div>
                    </div>
                    <div class="ctr-kv">
                        <div class="ctr-kv-lbl">Contact Number</div>
                        <div class="ctr-kv-val"><?= e($contract['renter_phone'] ?: '—') ?></div>
                    </div>
                    <div class="ctr-kv">
                        <div class="ctr-kv-lbl">Email Address</div>
                        <div class="ctr-kv-val"><?= e($contract['renter_email'] ?: '—') ?></div>
                    </div>
                    <div class="ctr-kv">
                        <div class="ctr-kv-lbl">Valid Identification / License Details</div>
                        <div class="ctr-kv-val"><?= e($contract['renter_id_details'] ?: '—') ?></div>
                    </div>
                    <div class="ctr-kv" style="grid-column: 1 / -1;">
                        <div class="ctr-kv-lbl">Residential Address</div>
                        <div class="ctr-kv-val"><?= e($contract['renter_address'] ?: '—') ?></div>
                    </div>
                </div>
            </section>

            <!-- Section 2: Vehicle Information -->
            <section class="ctr-sec">
                <h2 class="ctr-sec-head"><span class="ctr-sec-num">2</span> Vehicle Information</h2>
                <div class="ctr-grid-2">
                    <div class="ctr-kv">
                        <div class="ctr-kv-lbl">Vehicle Name / Model</div>
                        <div class="ctr-kv-val"><?= e($contract['vehicle_name']) ?></div>
                    </div>
                    <div class="ctr-kv">
                        <div class="ctr-kv-lbl">Plate Number</div>
                        <div class="ctr-kv-val"><?= e($contract['vehicle_plate'] ?: '—') ?></div>
                    </div>
                    <div class="ctr-kv" style="grid-column: 1 / -1;">
                        <div class="ctr-kv-lbl">Vehicle Identification</div>
                        <div class="ctr-kv-val"><?= e($contract['vehicle_identifier']) ?></div>
                    </div>
                    <div class="ctr-kv">
                        <div class="ctr-kv-lbl">Pick-up Location</div>
                        <div class="ctr-kv-val"><?= e($contract['pickup_location']) ?></div>
                    </div>
                    <div class="ctr-kv">
                        <div class="ctr-kv-lbl">Return Location</div>
                        <div class="ctr-kv-val"><?= e($contract['return_location']) ?></div>
                    </div>
                </div>
            </section>

            <!-- Section 3: Rental Details & Agreed Charges -->
            <section class="ctr-sec">
                <h2 class="ctr-sec-head"><span class="ctr-sec-num">3</span> Rental Details &amp; Agreed Charges</h2>
                <div class="ctr-grid-2">
                    <div class="ctr-kv">
                        <div class="ctr-kv-lbl">Booking Reference</div>
                        <div class="ctr-kv-val"><?= e($contract['booking_reference']) ?></div>
                    </div>
                    <div class="ctr-kv">
                        <div class="ctr-kv-lbl">Rental Duration</div>
                        <div class="ctr-kv-val"><?= (int)$contract['rental_days'] ?> Day<?= (int)$contract['rental_days'] === 1 ? '' : 's' ?></div>
                    </div>
                    <div class="ctr-kv">
                        <div class="ctr-kv-lbl">Pick-up Date &amp; Time</div>
                        <div class="ctr-kv-val"><?= date('F j, Y — g:i A', $pickupTsCtr) ?> PHT</div>
                    </div>
                    <div class="ctr-kv">
                        <div class="ctr-kv-lbl">Expected Return Date &amp; Time</div>
                        <div class="ctr-kv-val"><?= date('F j, Y — g:i A', $returnTsCtr) ?> PHT</div>
                    </div>
                    <div class="ctr-kv">
                        <div class="ctr-kv-lbl">Service Option</div>
                        <div class="ctr-kv-val"><?= e($svcLabelCtr) ?></div>
                    </div>
                    <div class="ctr-kv">
                        <div class="ctr-kv-lbl">Driving Location / Type</div>
                        <div class="ctr-kv-val"><?= e($locLabelCtr) ?></div>
                    </div>
                </div>

                <table class="ctr-price-tbl">
                    <tr>
                        <td><strong>Agreed Rental Rate</strong><br><small style="color:#64748b;"><?= e($svcLabelCtr) ?> &middot; <?= e($locLabelCtr) ?></small></td>
                        <td><?= money($contract['agreed_daily_rate']) ?> / day</td>
                    </tr>
                    <tr>
                        <td><strong>Base Rental Charge (excl. 12% VAT)</strong><br><small style="color:#64748b;"><?= (int)$contract['rental_days'] ?> billing day<?= (int)$contract['rental_days'] === 1 ? '' : 's' ?></small></td>
                        <td><?= money($contract['base_amount']) ?></td>
                    </tr>
                    <?php if (($contract['service_type'] ?? 'self_drive') === 'with_driver' || $driverFeeCtr > 0): ?>
                    <tr>
                        <td><strong>Driver Charges</strong><br><small style="color:#64748b;"><?= $driverFeeCtr > 0 ? 'Chauffeur service fee (excl. 12% VAT)' : 'Professional chauffeur included in agreed With-Driver rate' ?></small></td>
                        <td><?= $driverFeeCtr > 0 ? money($driverFeeCtr) : 'Included' ?></td>
                    </tr>
                    <?php endif; ?>
                    <tr>
                        <td><strong>Mandatory Government VAT (12%)</strong><br><small style="color:#64748b;">Included in total agreed amount</small></td>
                        <td><?= money($contract['vat_amount']) ?></td>
                    </tr>
                    <tr>
                        <td>
                            <strong>Toll Fee Responsibility</strong><br>
                            <small style="color:#475569;"><?= e($contract['toll_clause_snapshot']) ?></small>
                        </td>
                        <td style="color:<?= e($tollMetaCtr['badge_color']) ?>;"><?= e($tollMetaCtr['breakdown_val']) ?></td>
                    </tr>
                    <tr>
                        <td><strong>Refundable Security Deposit</strong><br><small style="color:#64748b;">Pre-authorized upon pickup; released after clean return inspection</small></td>
                        <td><?= money($contract['security_deposit']) ?> (Hold)</td>
                    </tr>
                    <?php if (!empty($contract['other_agreed_charges'])): ?>
                    <tr>
                        <td colspan="2" style="text-align:left; font-weight:400;">
                            <strong>Other Agreed Charges &amp; Billing Notes</strong>
                            <div style="white-space:pre-line; font-size:12px; color:#475569; margin-top:3px;"><?= e($contract['other_agreed_charges']) ?></div>
                        </td>
                    </tr>
                    <?php endif; ?>
                </table>

                <div class="ctr-price-total">
                    <div>
                        <div style="font-size:11px; font-weight:700; letter-spacing:0.06em; color:#94a3b8; text-transform:uppercase;">Total Agreed Rental Amount</div>
                        <div style="font-size:11.5px; color:#cbd5e1;">Locked at booking confirmation (12% VAT-inclusive)</div>
                    </div>
                    <div style="font-size:22px; font-weight:800;"><?= money($contract['total_agreed_amount']) ?></div>
                </div>

                <?php if ($tollAddendum !== ''): ?>
                <div style="margin-top:12px; padding:11px 14px; border-radius:9px; background:#fffbeb; border:1px solid #fde68a; font-size:12px; color:#78350f;">
                    <strong><i class="fa-solid fa-note-sticky"></i> Documented Post-Confirmation Agreement Addendum:</strong>
                    <div style="white-space:pre-line; margin-top:4px;"><?= e($tollAddendum) ?></div>
                </div>
                <?php endif; ?>
            </section>

            <!-- Section 4: Vehicle Damage and Responsibility -->
            <section class="ctr-sec">
                <h2 class="ctr-sec-head"><span class="ctr-sec-num">4</span> Vehicle Damage &amp; Responsibility</h2>
                <?php foreach ($damageSections as $idx => $ds): ?>
                    <div class="ctr-clause-card">
                        <strong>4.<?= $idx + 1 ?> <?= e($ds['title'] ?? '') ?></strong>
                        <div><?= e($ds['body'] ?? '') ?></div>
                    </div>
                <?php endforeach; ?>
            </section>

            <!-- Section 5: Early Return Policy -->
            <section class="ctr-sec">
                <h2 class="ctr-sec-head"><span class="ctr-sec-num">5</span> Early Return Policy</h2>
                <div class="ctr-clause-card">
                    <strong>Approved Policy: <?= e($earlyPolicyTitle) ?></strong>
                    <div><?= e($contract['early_return_policy_snapshot']) ?></div>
                </div>
            </section>

            <!-- Section 6: Late Return Policy -->
            <section class="ctr-sec">
                <h2 class="ctr-sec-head"><span class="ctr-sec-num">6</span> Late Return Policy</h2>
                <div class="ctr-clause-card">
                    <strong>Approved Late-Return &amp; Overtime Rules</strong>
                    <div><?= e($contract['late_return_policy_snapshot']) ?></div>
                </div>
            </section>

            <!-- Governing Terms and Conditions Version Snapshot -->
            <section class="ctr-sec">
                <h2 class="ctr-sec-head"><span class="ctr-sec-num"><i class="fa-solid fa-scale-balanced" style="font-size:11px;"></i></span> Governing Terms and Conditions</h2>
                <div class="ctr-clause-card" style="display:flex; justify-content:space-between; align-items:center; gap:14px; flex-wrap:wrap; background:#eff6ff; border-color:#bfdbfe;">
                    <div>
                        <strong>Accepted Terms Version: <?= e($ctrTermsCode !== '' ? $ctrTermsCode : 'Recorded at Booking') ?></strong>
                        <div>
                            This Rental Contract incorporates the DriveSphere Terms and Conditions version accepted by the renter for this booking<?= !empty($ctrTermsAcceptedAt) ? (' on ' . date('M j, Y · g:i A', strtotime($ctrTermsAcceptedAt)) . ' PHT') : '' ?>.
                            Future updates to DriveSphere Terms and Conditions do not alter this historical agreement.
                        </div>
                    </div>
                    <a href="<?= e($ctrTermsUrl) ?>" target="_blank" class="noprint" style="display:inline-flex; align-items:center; gap:6px; padding:8px 13px; border-radius:8px; background:#0284c7; color:#ffffff; font-size:12px; font-weight:700; text-decoration:none; white-space:nowrap;">
                        <i class="fa-solid fa-up-right-from-square"></i> View Accepted Terms<?= $ctrTermsCode !== '' ? ' (' . e($ctrTermsCode) . ')' : '' ?>
                    </a>
                </div>
            </section>

            <!-- Section 7: Contract Acknowledgment -->
            <section class="ctr-sec">
                <h2 class="ctr-sec-head"><span class="ctr-sec-num">7</span> Contract Acknowledgment Record</h2>
                <div style="background:#f8fafc; border:1px solid #cbd5e1; border-radius:9px; padding:10px 14px; font-size:12px; color:#475569; line-height:1.5; margin-bottom:14px;">
                    <i class="fa-solid fa-circle-info" style="color:#0284c7; margin-right:5px;"></i>
                    <strong>Acknowledgment Notice:</strong> Recording an acknowledgment below documents that the party has reviewed and acknowledged the terms of this Rental Contract within DriveSphere. Digital acknowledgment via checkbox is recorded for operational confirmation and is <strong>not represented as a legally certified electronic signature</strong>; handwritten signing at vehicle handover or formal verification may still be required under applicable law or company procedure.
                </div>

                <div class="ctr-ack-grid">
                    <!-- Renter Acknowledgment Card -->
                    <div class="ctr-ack-box <?= $isRenterAcked ? 'acked' : '' ?>">
                        <div style="font-size:11px; font-weight:800; text-transform:uppercase; letter-spacing:0.05em; color:#64748b; margin-bottom:6px;">
                            Renter Acknowledgment
                        </div>
                        <?php if ($isRenterAcked): ?>
                            <div style="color:#15803d; font-weight:800; font-size:13.5px; margin-bottom:4px;">
                                <i class="fa-solid fa-circle-check"></i> Acknowledged by Renter
                            </div>
                            <div style="font-size:12.5px; color:#0f172a;"><strong>Name:</strong> <?= e($contract['renter_acknowledged_name']) ?></div>
                            <div style="font-size:12px; color:#475569;"><strong>Date &amp; Time:</strong> <?= date('M j, Y · g:i A', strtotime($contract['renter_acknowledged_at'])) ?> PHT</div>
                        <?php else: ?>
                            <div style="color:#b45309; font-weight:700; font-size:13px; margin-bottom:8px;">
                                <i class="fa-regular fa-clock"></i> Pending Renter Acknowledgment
                            </div>
                            <?php if ($viewMode === 'customer'): ?>
                                <form method="post" action="<?= BASE_URL ?>customer/contract.php?ref=<?= urlencode($contract['booking_reference']) ?>" class="noprint">
                                    <?= csrf_field() ?>
                                    <input type="hidden" name="action" value="renter_ack">
                                    <div style="margin-bottom:8px;">
                                        <label style="display:block; font-size:11.5px; font-weight:700; color:#334155; margin-bottom:3px;">Confirm Full Name</label>
                                        <input type="text" name="renter_ack_name" required maxlength="120" value="<?= e($contract['renter_full_name']) ?>" style="width:100%; padding:8px 10px; border:1px solid #cbd5e1; border-radius:8px; font-size:12.5px; box-sizing:border-box;">
                                    </div>
                                    <label style="display:flex; align-items:flex-start; gap:8px; font-size:12px; color:#334155; margin-bottom:10px; cursor:pointer;">
                                        <input type="checkbox" name="confirm_ack" value="1" required style="margin-top:2px; accent-color:#0284c7;">
                                        <span>I confirm that I have read and acknowledge the renter details, vehicle details, agreed charges, toll fee responsibility, damage terms, and early/late return policies in this contract.</span>
                                    </label>
                                    <button type="submit" style="width:100%; padding:9px 14px; border:none; border-radius:8px; background:#0284c7; color:#ffffff; font-size:12.5px; font-weight:700; cursor:pointer;">
                                        <i class="fa-solid fa-check"></i> Record Renter Acknowledgment
                                    </button>
                                </form>
                            <?php else: ?>
                                <div style="font-size:12px; color:#64748b;">Awaiting renter acknowledgment via their DriveSphere customer portal or at vehicle handover.</div>
                            <?php endif; ?>
                        <?php endif; ?>
                        <div class="ctr-sig-line">
                            <span>Renter Signature (Handover Copy)</span>
                            <span>Date</span>
                        </div>
                    </div>

                    <!-- Company Representative Acknowledgment Card -->
                    <div class="ctr-ack-box <?= $isCompanyAcked ? 'acked' : '' ?>">
                        <div style="font-size:11px; font-weight:800; text-transform:uppercase; letter-spacing:0.05em; color:#64748b; margin-bottom:6px;">
                            Authorized Company Representative
                        </div>
                        <?php if ($isCompanyAcked): ?>
                            <div style="color:#15803d; font-weight:800; font-size:13.5px; margin-bottom:4px;">
                                <i class="fa-solid fa-circle-check"></i> Acknowledged by Company Representative
                            </div>
                            <div style="font-size:12.5px; color:#0f172a;"><strong>Representative:</strong> <?= e($contract['company_rep_name']) ?></div>
                            <div style="font-size:12px; color:#475569;"><strong>Title:</strong> <?= e($contract['company_rep_title'] ?: 'Authorized Fleet Representative') ?></div>
                            <div style="font-size:12px; color:#475569;"><strong>Date &amp; Time:</strong> <?= date('M j, Y · g:i A', strtotime($contract['company_acknowledged_at'])) ?> PHT</div>
                        <?php else: ?>
                            <div style="color:#b45309; font-weight:700; font-size:13px; margin-bottom:8px;">
                                <i class="fa-regular fa-clock"></i> Pending Company Representative Acknowledgment
                            </div>
                            <?php if ($viewMode === 'admin'): ?>
                                <form method="post" action="<?= BASE_URL ?>admin/action.php" class="noprint">
                                    <?= csrf_field() ?>
                                    <input type="hidden" name="op" value="acknowledge_contract">
                                    <input type="hidden" name="id" value="<?= (int)$contract['reservation_id'] ?>">
                                    <input type="hidden" name="back" value="admin/contract.php?id=<?= (int)$contract['reservation_id'] ?>">
                                    <div style="margin-bottom:8px;">
                                        <label style="display:block; font-size:11.5px; font-weight:700; color:#334155; margin-bottom:3px;">Representative Full Name</label>
                                        <input type="text" name="company_rep_name" required maxlength="120" value="<?= e(admin_user_name()) ?>" style="width:100%; padding:8px 10px; border:1px solid #cbd5e1; border-radius:8px; font-size:12.5px; box-sizing:border-box;">
                                    </div>
                                    <div style="margin-bottom:8px;">
                                        <label style="display:block; font-size:11.5px; font-weight:700; color:#334155; margin-bottom:3px;">Role / Title</label>
                                        <input type="text" name="company_rep_title" required maxlength="100" value="Authorized Fleet Representative" style="width:100%; padding:8px 10px; border:1px solid #cbd5e1; border-radius:8px; font-size:12.5px; box-sizing:border-box;">
                                    </div>
                                    <label style="display:flex; align-items:flex-start; gap:8px; font-size:12px; color:#334155; margin-bottom:10px; cursor:pointer;">
                                        <input type="checkbox" name="confirm_ack" value="1" required style="margin-top:2px; accent-color:#0f172a;">
                                        <span>I confirm authorization on behalf of <?= e($contract['company_name_snapshot']) ?> and acknowledge the terms and agreed charges in this contract.</span>
                                    </label>
                                    <button type="submit" style="width:100%; padding:9px 14px; border:none; border-radius:8px; background:#0f172a; color:#ffffff; font-size:12.5px; font-weight:700; cursor:pointer;">
                                        <i class="fa-solid fa-check"></i> Record Representative Acknowledgment
                                    </button>
                                </form>
                            <?php else: ?>
                                <div style="font-size:12px; color:#64748b;">Awaiting representative acknowledgment from <?= e($contract['company_name_snapshot']) ?>.</div>
                            <?php endif; ?>
                        <?php endif; ?>
                        <div class="ctr-sig-line">
                            <span>Company Representative Signature</span>
                            <span>Date</span>
                        </div>
                    </div>
                </div>
            </section>
        </div>
    </div>
</div>
