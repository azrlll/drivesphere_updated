<?php
$pageTitle = 'Rental Receipt';
$nav = '';
require_once __DIR__ . '/../includes/customer_header.php';
require_once __DIR__ . '/../includes/customer_booking.php';

$refCode = $_GET['ref'] ?? '';
$b = load_my_booking($pdo, $refCode);

$isReservedView = in_array($b['status'], ['reserved', 'pending', 'rejected'], true);
$pickupTime = strtotime($b['pickup_date']);
$returnTime = strtotime($b['return_date']);
$deadlineTime = strtotime($b['pickup_date'] . ' + 2 hours');
$days = max(1, (int)$b['days']);

// Resolve physical hub address
$pickupBranchRow = null;
if (!empty($b['pickup_location'])) {
    $stBranch = $pdo->prepare("SELECT * FROM branches WHERE name = ? OR code = ? LIMIT 1");
    $stBranch->execute([$b['pickup_location'], $b['pickup_location']]);
    $pickupBranchRow = $stBranch->fetch();
}
$pickupBranchAddr = $pickupBranchRow ? ($pickupBranchRow['address'] . ', ' . $pickupBranchRow['city']) : 'Station Check-in Bay';

$ohCfgRcpt = get_office_hours_config($pdo);
$rcptHoursLabel = $ohCfgRcpt['label'];
$payMethodDisp = $b['payment_method'] ?: 'Cash on Pickup';
$payRefDisp = $b['payment_reference'] ?? '';
$payStatusDisp = $b['payment_status'] ?: 'pending';
$damageAmtRcpt = (float)($b['damage_charge'] ?? 0);
$discountAmtRcpt = (float)($b['discount'] ?? 0);
$appliedDailyRate = get_reservation_applied_rate($b);
$serviceTypeRcpt = $b['service_type'] ?? 'self_drive';
$drivingLocRcpt = $b['driving_location'] ?? 'city';
$serviceLabelRcpt = service_type_label($serviceTypeRcpt);
$drivingLocLabelRcpt = driving_location_label($drivingLocRcpt);
$driverFeeRcpt = (float)($b['driver_fee'] ?? 0);
$tollKeyRcpt = $b['toll_responsibility'] ?? 'renter_pays';
$tollMetaRcpt = get_toll_policy_meta($tollKeyRcpt);
$tollAmtRcpt = ($b['toll_fee_amount'] !== null && $b['toll_fee_amount'] !== '') ? (float)$b['toll_fee_amount'] : null;
$tollNotesRcpt = trim((string)($b['toll_notes'] ?? ''));
$displayFinalAmt = ($b['final_total'] !== null && $b['final_total'] !== '')
    ? (float)$b['final_total']
    : max(0, (float)$b['total_price'] + $damageAmtRcpt + ($tollAmtRcpt ?? 0) - $discountAmtRcpt);
?>

<div class="rcpt-container">
    <!-- Top Bar Navigation -->
    <div class="rcpt-top-bar">
        <a href="<?= $C ?>history.php" class="settings-back-link">
            <i class="fa-solid fa-arrow-left"></i> Back to Rental History
        </a>

        <?php if ($isReservedView && $b['status'] !== 'rejected'): ?>
            <div class="rcpt-top-actions">
                <button type="button" class="rcpt-btn-top" onclick="window.print();">
                    <i class="fa-solid fa-print"></i> Print Receipt
                </button>
                <button type="button" class="rcpt-btn-top rcpt-btn-top-pdf" onclick="exportReceiptPDF();">
                    <i class="fa-solid fa-file-pdf"></i> PDF Export
                </button>
            </div>
        <?php endif; ?>
    </div>

    <!-- Rejection Alert Notice -->
    <?php if ($b['status'] === 'rejected'): ?>
        <div style="background: #fef2f2; border: 1.5px solid #f87171; border-radius: 12px; padding: 18px 22px; margin-bottom: 20px; box-shadow: 0 4px 12px rgba(220, 38, 38, 0.08);">
            <div style="display: flex; align-items: flex-start; gap: 14px;">
                <div style="width: 38px; height: 38px; border-radius: 50%; background: #fee2e2; color: #dc2626; display: flex; align-items: center; justify-content: center; font-size: 18px; flex-shrink: 0;">
                    <i class="fa-solid fa-circle-xmark"></i>
                </div>
                <div>
                    <h3 style="font-size: 16px; font-weight: 800; color: #991b1b; margin: 0 0 4px;">Rental Request Declined</h3>
                    <p style="font-size: 13.5px; color: #7f1d1d; margin: 0 0 8px;">
                        Your reservation for <strong><?= e(($b['brand'] ?: $b['make']) . ' ' . $b['model']) ?></strong> (<?= e($b['reference_code']) ?>) was declined by DriveSphere Fleet Command.
                    </p>
                    <div style="background: #ffffff; border: 1px solid #fecaca; border-radius: 8px; padding: 10px 14px; font-size: 13px; color: #b91c1c;">
                        <strong>Decline Reason:</strong> <?= e($b['rejection_reason'] ?: 'Vehicle unavailable at the selected location or schedule constraint.') ?>
                    </div>
                </div>
            </div>
        </div>
    <?php endif; ?>

    <!-- Main Receipt Card -->
    <div class="rcpt-main-card">
        <?php if (!$isReservedView): ?>
            <!-- ================= VIEW 1: EN ROUTE / RETURNED / COMPLETED / CANCELLED ================= -->
            <div class="rcpt-header">
                <div class="rcpt-header-left">
                    <div class="rcpt-header-icon">
                        <i class="fa-solid fa-receipt"></i>
                    </div>
                    <div class="rcpt-title-wrap">
                        <h1 class="rcpt-title-main">Rental Receipt <span>/ Official Customer Voucher</span></h1>
                        <div class="rcpt-header-tag">
                            DRIVESPHERE FLEET VERIFIED &bull; <b>Status: <?= e(status_label($b['status'])) ?></b>
                        </div>
                    </div>
                </div>
            </div>

            <div class="rcpt-summary-grid">
                <div class="rcpt-summary-col">
                    <div class="rcpt-summary-lbl">RENTAL ID</div>
                    <div class="rcpt-summary-val"><?= e($b['reference_code']) ?></div>
                </div>
                <div class="rcpt-summary-col">
                    <div class="rcpt-summary-lbl">DATE ISSUED</div>
                    <div class="rcpt-summary-val"><?= date('F j, Y — g:i A', strtotime($b['created_at'])) ?></div>
                </div>
                <div class="rcpt-summary-col">
                    <div class="rcpt-summary-lbl">CUSTOMER NAME</div>
                    <div class="rcpt-summary-val"><?= e($b['driver_name']) ?></div>
                </div>
                <div class="rcpt-summary-col">
                    <div class="rcpt-summary-lbl">ISSUED BY</div>
                    <div class="rcpt-summary-val blue"><?= e($b['pickup_location']) ?></div>
                </div>
            </div>

            <div class="rcpt-fleet-card">
                <div class="rcpt-specimen-box" style="background: #ffffff; display: flex; align-items: center; justify-content: center;">
                    <img src="<?= e(vehicle_image_url($b['image_path'] ?: $b['image_url'])) ?>" alt="<?= e($b['make'] . ' ' . $b['model']) ?>" class="rcpt-specimen-img" style="object-fit: contain; max-height: 100%;">
                    <span class="rcpt-specimen-tag"><?= e(strtoupper($b['category'] ?: 'FLEET')) ?> CLASS</span>
                </div>
                <div class="rcpt-fleet-info">
                    <div class="rcpt-fleet-top">
                        <span class="rcpt-fleet-tag-blue">SELECTED FLEET UNIT</span>
                        <span class="rcpt-fleet-plate">Plate: <?= e($b['plate_number']) ?></span>
                    </div>
                    <h2 class="rcpt-fleet-model"><?= e(($b['brand'] ?: $b['make']) . ' ' . $b['model']) ?></h2>
                    <p class="rcpt-fleet-desc">Includes Verified Pre-Trip Maintenance Check, 12% VAT-Inclusive Rate, and Dedicated Customer Support.</p>
                    <div class="rcpt-pills-wrap">
                        <span class="rcpt-pill-item"><i class="fa-solid fa-users"></i> <?= (int)($b['seating_capacity'] ?: $b['seats']) ?> Seats</span>
                        <span class="rcpt-pill-item"><i class="fa-solid fa-door-closed"></i> <?= (int)($b['passenger_doors'] ?? ($b['category'] === 'Sedan' ? 4 : 5)) ?> Doors</span>
                        <span class="rcpt-pill-item"><i class="fa-solid fa-gauge-high"></i> <?= e($b['fuel_consumption'] ?? '14.5 km/L') ?></span>
                        <span class="rcpt-pill-item"><i class="fa-solid fa-gear"></i> <?= e($b['transmission']) ?></span>
                        <span class="rcpt-pill-item"><i class="fa-solid fa-gas-pump"></i> <?= e($b['fuel_type']) ?></span>
                    </div>
                </div>
            </div>

            <div class="rcpt-sec-heading">TRIP ITINERARY &amp; HANDOVER</div>
            <div class="rcpt-itinerary-2col">
                <div class="rcpt-itinerary-card">
                    <div class="rcpt-itinerary-header">
                        <span>PICK-UP DETAILS</span>
                    </div>
                    <div class="rcpt-itinerary-date"><?= date('M d, Y', $pickupTime) ?></div>
                    <div class="rcpt-itinerary-time"><?= date('h:i A', $pickupTime) ?> PHT</div>
                    <div class="rcpt-itinerary-hub"><?= e($b['pickup_location']) ?></div>
                    <div class="rcpt-itinerary-addr"><?= e($pickupBranchAddr) ?></div>
                </div>

                <div class="rcpt-itinerary-card">
                    <div class="rcpt-itinerary-header">
                        <span>EXPECTED RETURN</span>
                    </div>
                    <div class="rcpt-itinerary-date"><?= date('M d, Y', $returnTime) ?></div>
                    <div class="rcpt-itinerary-time"><?= date('h:i A', $returnTime) ?> PHT (Duration: <?= $days ?> Day<?= $days === 1 ? '' : 's' ?>)</div>
                    <div class="rcpt-itinerary-hub"><?= e($b['return_location']) ?></div>
                    <div class="rcpt-itinerary-addr">Same Hub Return &bull; Operating Hours: <?= e($rcptHoursLabel) ?></div>
                </div>
            </div>

            <div class="rcpt-breakdown-bar">
                <span>FISCAL BREAKDOWN</span>
                <span class="rcpt-fiscal-curr">Currency: Philippine Peso (PHP)</span>
            </div>
            <div class="rcpt-breakdown-box">
                <div class="rcpt-breakdown-row" style="background:#f8fafc; border-radius:8px; padding:10px 12px; margin-bottom:8px;">
                    <div class="rcpt-fiscal-left">
                        <div class="rcpt-breakdown-title" style="font-size:12.5px;">Rental Option Selected</div>
                        <div class="rcpt-breakdown-sub"><?= e($serviceLabelRcpt) ?> &middot; <?= e($drivingLocLabelRcpt) ?></div>
                    </div>
                    <div class="rcpt-breakdown-val" style="font-size:12.5px; color:#0369a1;">&#8369;<?= number_format($appliedDailyRate, 2) ?> / day</div>
                </div>
                <div class="rcpt-breakdown-row">
                    <div class="rcpt-fiscal-left">
                        <div class="rcpt-breakdown-title">Base Rental Price</div>
                        <div class="rcpt-breakdown-sub"><?= $days ?> billing day<?= $days === 1 ? '' : 's' ?> (agreed rate &#8369;<?= number_format($appliedDailyRate, 2) ?> / day)</div>
                    </div>
                    <div class="rcpt-breakdown-val">&#8369;<?= number_format($b['base_amount'], 2) ?></div>
                </div>
                <?php if ($serviceTypeRcpt === 'with_driver' || $driverFeeRcpt > 0): ?>
                <div class="rcpt-breakdown-row">
                    <div class="rcpt-fiscal-left">
                        <div class="rcpt-breakdown-title">Driver Fee</div>
                        <div class="rcpt-breakdown-sub"><?= $driverFeeRcpt > 0 ? 'Chauffeur service fee (excl. 12% VAT)' : 'Professional chauffeur included in With-Driver rate' ?></div>
                    </div>
                    <div class="rcpt-breakdown-val"><?= $driverFeeRcpt > 0 ? ('&#8369;' . number_format($driverFeeRcpt, 2)) : 'Included' ?></div>
                </div>
                <?php endif; ?>
                <div class="rcpt-breakdown-row">
                    <div class="rcpt-fiscal-left">
                        <div class="rcpt-breakdown-title">Mandatory Value-Added Tax (VAT)</div>
                        <div class="rcpt-breakdown-sub">Official Philippine BIR tax rate (12%)</div>
                    </div>
                    <div class="rcpt-breakdown-val">&#8369;<?= number_format($b['vat_amount'], 2) ?></div>
                </div>
                <div class="rcpt-breakdown-row">
                    <div class="rcpt-fiscal-left">
                        <div class="rcpt-breakdown-title">Toll Fee Responsibility</div>
                        <div class="rcpt-breakdown-sub"><?= e($tollMetaRcpt['description']) ?></div>
                    </div>
                    <div class="rcpt-breakdown-val" style="color:<?= e($tollMetaRcpt['badge_color']) ?>; font-size:12.5px;"><?= e($tollMetaRcpt['breakdown_val']) ?></div>
                </div>
                <?php if ($tollAmtRcpt !== null && $tollAmtRcpt > 0): ?>
                    <div class="rcpt-breakdown-row">
                        <div class="rcpt-fiscal-left">
                            <div class="rcpt-breakdown-title">Confirmed Post-Trip Toll Fees</div>
                            <div class="rcpt-breakdown-sub">Verified expressway / RFID usage settled after trip</div>
                        </div>
                        <div class="rcpt-breakdown-val">&#8369;<?= number_format($tollAmtRcpt, 2) ?></div>
                    </div>
                <?php endif; ?>
                <?php if ($damageAmtRcpt > 0): ?>
                    <div class="rcpt-breakdown-row">
                        <div class="rcpt-fiscal-left">
                            <div class="rcpt-breakdown-title">Assessed Damage / Repair Charges</div>
                            <div class="rcpt-breakdown-sub">Post-rental inspection assessment</div>
                        </div>
                        <div class="rcpt-breakdown-val" style="color:#dc2626;">&#8369;<?= number_format($damageAmtRcpt, 2) ?></div>
                    </div>
                <?php endif; ?>
                <?php if ($discountAmtRcpt > 0): ?>
                    <div class="rcpt-breakdown-row">
                        <div class="rcpt-fiscal-left">
                            <div class="rcpt-breakdown-title">Applied Discount / Adjustment</div>
                            <div class="rcpt-breakdown-sub">Merchant rebate applied</div>
                        </div>
                        <div class="rcpt-breakdown-val" style="color:#0284c7;">-&#8369;<?= number_format($discountAmtRcpt, 2) ?></div>
                    </div>
                <?php endif; ?>
                <div class="rcpt-breakdown-row">
                    <div class="rcpt-fiscal-left">
                        <div class="rcpt-breakdown-title">
                            Pre-authorized Security Deposit <i class="fa-solid fa-circle-info" style="color: #94a3b8; font-size: 12px;"></i>
                        </div>
                        <div class="rcpt-breakdown-sub">Refundable upon clean post-rental inspection</div>
                    </div>
                    <div class="rcpt-breakdown-val">&#8369;<?= number_format($b['deposit_amount'], 2) ?> <span style="font-size:11px;color:#0284c7;font-weight:700;">[<?= $b['status'] === 'completed' ? 'Released' : 'Hold' ?>]</span></div>
                </div>

                <!-- Total Settled Banner (Real DB payment method, reference & status) -->
                <div class="rcpt-settled-bar">
                    <div>
                        <div class="rcpt-settled-title"><?= $b['status'] === 'completed' ? 'TOTAL SETTLED AMOUNT' : ($b['status'] === 'cancelled' ? 'CANCELLED BOOKING AMOUNT' : 'TOTAL PAYABLE AMOUNT') ?></div>
                        <div class="rcpt-settled-amt">
                            &#8369;<?= number_format($displayFinalAmt, 2) ?>
                            <?php if ($b['status'] === 'cancelled'): ?>
                                <span class="rcpt-paid-pill" style="background:#64748b;">CANCELLED</span>
                            <?php elseif ($payStatusDisp === 'verified' || $b['status'] === 'completed'): ?>
                                <span class="rcpt-paid-pill">VERIFIED</span>
                            <?php else: ?>
                                <span class="rcpt-paid-pill" style="background:#d97706;">PENDING</span>
                            <?php endif; ?>
                        </div>
                    </div>
                    <div>
                        <div class="rcpt-channel-title">PAYMENT CHANNEL</div>
                        <div class="rcpt-channel-name">&bull; <?= e($payMethodDisp) ?></div>
                        <?php if ($payRefDisp !== ''): ?>
                            <div class="rcpt-channel-ref">Ref: <?= e($payRefDisp) ?></div>
                        <?php else: ?>
                            <div class="rcpt-channel-ref">Status: <?= e(ucfirst($payStatusDisp)) ?></div>
                        <?php endif; ?>
                    </div>
                </div>
            </div>

            <div class="rcpt-gate-pass">
                <div class="rcpt-gate-left">
                    <i class="fa-solid fa-qrcode rcpt-gate-icon"></i>
                    <div>
                        <div class="rcpt-gate-title">Express Hub Gate Pass</div>
                        <div class="rcpt-gate-sub">Present reference <b><?= e($b['reference_code']) ?></b> at station entry or return.</div>
                    </div>
                </div>
                <img src="<?= BASE_URL ?>images/history_color_codes.png" alt="Pass Bar" style="height: 28px; width: 60px; object-fit: cover; border-radius: 4px;">
            </div>

            <!-- Rental Contract: Agreed Toll Fee Responsibility -->
            <div style="margin-top:14px; padding:13px 16px; border-radius:10px; background:<?= e($tollMetaRcpt['badge_bg']) ?>; border:1px solid <?= e($tollMetaRcpt['badge_border']) ?>; font-size:12.5px; color:#1e293b; line-height:1.5;">
                <div style="font-weight:800; color:<?= e($tollMetaRcpt['badge_color']) ?>; margin-bottom:4px;">
                    <i class="fa-solid fa-file-contract" style="margin-right:5px;"></i>Rental Contract &mdash; Agreed Toll Fee Responsibility: <?= e($tollMetaRcpt['label']) ?>
                </div>
                <div><?= e($tollMetaRcpt['contract_clause']) ?></div>
                <?php if ($tollNotesRcpt !== ''): ?>
                    <div style="margin-top:8px; padding-top:8px; border-top:1px dashed <?= e($tollMetaRcpt['badge_border']) ?>; font-size:11.5px; color:#334155;">
                        <strong>Recorded Agreement Updates:</strong>
                        <div style="white-space:pre-line; margin-top:3px;"><?= e($tollNotesRcpt) ?></div>
                    </div>
                <?php endif; ?>
            </div>

            <?php if (!empty($b['terms_version_code'])): ?>
            <div style="margin-top:12px; padding:11px 15px; border-radius:10px; background:#f8fafc; border:1px solid #cbd5e1; font-size:12px; color:#334155; display:flex; justify-content:space-between; align-items:center; gap:10px; flex-wrap:wrap;">
                <div>
                    <i class="fa-solid fa-scale-balanced" style="color:#0284c7; margin-right:5px;"></i>
                    <strong>Accepted Terms &amp; Conditions:</strong> Version <?= e($b['terms_version_code']) ?><?= !empty($b['terms_accepted_at']) ? (' &middot; Accepted ' . date('M j, Y · g:i A', strtotime($b['terms_accepted_at'])) . ' PHT') : '' ?>
                </div>
                <a href="<?= BASE_URL ?>terms.php?version=<?= urlencode($b['terms_version_code']) ?>" target="_blank" class="noprint" style="color:#0284c7; font-weight:700; text-decoration:underline;">
                    View Accepted Terms (<?= e($b['terms_version_code']) ?>)
                </a>
            </div>
            <?php endif; ?>

            <div class="rcpt-bottom-actions noprint">
                <?php if (is_confirmed_booking_status($b['status'])): ?>
                    <a href="<?= $C ?>contract.php?ref=<?= urlencode($b['reference_code']) ?>" class="btn-rcpt-confirm" style="background:#0284c7; text-decoration:none; display:inline-flex; align-items:center; gap:6px;">
                        <i class="fa-solid fa-file-contract"></i> View Rental Contract
                    </a>
                    <a href="<?= $C ?>inspection.php?ref=<?= urlencode($b['reference_code']) ?>" class="rcpt-pdf-link" style="display:inline-flex; align-items:center; gap:6px;">
                        <i class="fa-solid fa-clipboard-check"></i> Inspections &amp; Damage
                    </a>
                <?php endif; ?>
                <a href="#" onclick="exportReceiptPDF(); return false;" class="rcpt-pdf-link">
                    <i class="fa-solid fa-download"></i> Download Official PDF
                </a>
                <button type="button" onclick="window.print();" class="btn-rcpt-confirm">
                    <i class="fa-solid fa-print"></i> Print Receipt
                </button>
            </div>

        <?php else: ?>
            <!-- ================= VIEW 2: PENDING / RESERVED / REJECTED ================= -->
            <div class="rcpt-header">
                <div class="rcpt-header-left">
                    <div class="rcpt-header-icon blue-soft">
                        <i class="fa-solid fa-shield-halved"></i>
                    </div>
                    <div class="rcpt-title-wrap">
                        <div class="rcpt-header-tag" style="margin:0 0 2px;">DRIVESPHERE OFFICIAL VOUCHER</div>
                        <h1 class="rcpt-title-main">Rental Reservation Summary</h1>
                        <p style="color:#64748b; font-size:12px; margin:2px 0 0;">Official customer booking confirmation slip &amp; fleet authorization record.</p>
                    </div>
                </div>
                <?php if ($b['status'] === 'pending'): ?>
                    <span class="rcpt-status-badge-reserved" style="background:#fef3c7; color:#92400e; border:1px solid #fde68a;">
                        <span class="rcpt-status-dot-amber"></span> STATUS: <?= !empty($b['is_same_day']) ? 'SAME-DAY · PENDING CONFIRMATION' : 'PENDING APPROVAL' ?>
                    </span>
                <?php elseif ($b['status'] === 'rejected'): ?>
                    <span class="rcpt-status-badge-reserved" style="background:#fee2e2; color:#b91c1c; border:1px solid #fca5a5;">
                        <span class="rcpt-status-dot-amber" style="background:#dc2626;"></span> STATUS: DECLINED
                    </span>
                <?php else: ?>
                    <span class="rcpt-status-badge-reserved" style="background:#ecfdf5; color:#065f46; border:1px solid #a7f3d0;">
                        <span class="rcpt-status-dot-amber" style="background:#10b981;"></span> STATUS: RESERVED
                    </span>
                <?php endif; ?>
            </div>

            <div class="rcpt-summary-grid" style="grid-template-columns: 1.4fr 1.1fr 1fr 1.3fr 1.1fr;">
                <div class="rcpt-summary-col">
                    <div class="rcpt-summary-lbl">VEHICLE NAME</div>
                    <div class="rcpt-summary-val" style="white-space: normal; line-height: 1.25;"><?= e(($b['brand'] ?: $b['make']) . ' ' . $b['model']) ?></div>
                </div>
                <div class="rcpt-summary-col">
                    <div class="rcpt-summary-lbl">CUSTOMER NAME</div>
                    <div class="rcpt-summary-val"><?= e($b['driver_name']) ?></div>
                </div>
                <div class="rcpt-summary-col">
                    <div class="rcpt-summary-lbl">DATE ISSUED</div>
                    <div class="rcpt-summary-val"><?= date('M d, Y', strtotime($b['created_at'])) ?></div>
                </div>
                <div class="rcpt-summary-col">
                    <div class="rcpt-summary-lbl">PAYMENT METHOD</div>
                    <div class="rcpt-summary-val" style="color: #0284c7; font-weight:700;">
                        <?= e($payMethodDisp) ?>
                        <?php if ($payRefDisp !== ''): ?><br><small style="font-size:10px;color:#64748b;">Ref: <?= e($payRefDisp) ?></small><?php endif; ?>
                        <?php
                        $isCash = (stripos($payMethodDisp, 'Cash') !== false);
                        $statusLbl = ($b['status'] === 'rejected')
                            ? 'Cancelled'
                            : ($payStatusDisp === 'verified'
                                ? 'Payment Verified'
                                : ($isCash ? 'Payment upon Pickup' : 'Auto-Verified on Approval'));
                        $statusClr = ($b['status'] === 'rejected')
                            ? '#dc2626'
                            : ($payStatusDisp === 'verified' ? '#16a34a' : ($isCash ? '#0d9488' : '#d97706'));
                        ?>
                        <div style="font-size:9.5px; font-weight:700; color:<?= $statusClr ?>; margin-top:2px;">
                            &bull; <?= $statusLbl ?>
                        </div>
                    </div>
                </div>
                <div class="rcpt-summary-col">
                    <div class="rcpt-summary-lbl">RENTAL ID</div>
                    <div class="rcpt-summary-val blue"><?= e($b['reference_code']) ?></div>
                </div>
            </div>

            <div class="rcpt-fleet-card" style="margin-bottom: 22px;">
                <div class="rcpt-specimen-box" style="height: 140px; background: #ffffff; display: flex; align-items: center; justify-content: center;">
                    <img src="<?= e(vehicle_image_url($b['image_path'] ?: $b['image_url'])) ?>" alt="<?= e($b['make'] . ' ' . $b['model']) ?>" class="rcpt-specimen-img" style="object-fit: contain; max-height: 100%;">
                    <span class="rcpt-specimen-tag"><?= e(strtoupper($b['category'] ?: 'FLEET')) ?> CLASS</span>
                </div>
                <div class="rcpt-fleet-info">
                    <div class="rcpt-fleet-top">
                        <span class="rcpt-fleet-tag-blue">RESERVED FLEET UNIT</span>
                        <span class="rcpt-fleet-plate">Plate: <?= e($b['plate_number'] ?: 'Standard Fleet Unit') ?></span>
                    </div>
                    <h2 class="rcpt-fleet-model"><?= e(($b['brand'] ?: $b['make']) . ' ' . $b['model']) ?></h2>
                    <p class="rcpt-fleet-desc">Assigned and prepared for pickup at <?= e($b['pickup_location']) ?>.</p>
                    <div class="rcpt-pills-wrap">
                        <span class="rcpt-pill-item"><i class="fa-solid fa-users"></i> <?= (int)($b['seating_capacity'] ?: $b['seats']) ?> Seats</span>
                        <span class="rcpt-pill-item"><i class="fa-solid fa-door-closed"></i> <?= (int)($b['passenger_doors'] ?? ($b['category'] === 'Sedan' ? 4 : 5)) ?> Doors</span>
                        <span class="rcpt-pill-item"><i class="fa-solid fa-gauge-high"></i> <?= e($b['fuel_consumption'] ?? '14.5 km/L') ?></span>
                        <span class="rcpt-pill-item"><i class="fa-solid fa-gear"></i> <?= e($b['transmission']) ?></span>
                        <span class="rcpt-pill-item"><i class="fa-solid fa-gas-pump"></i> <?= e($b['fuel_type']) ?></span>
                    </div>
                </div>
            </div>

            <div class="rcpt-sec-heading">HANDOVER &amp; LOGISTICAL SPECIFICATIONS</div>
            <div class="rcpt-specs-4grid">
                <div class="rcpt-spec-card">
                    <div class="rcpt-spec-icon"><i class="fa-solid fa-money-bill-wave"></i></div>
                    <div class="rcpt-spec-info">
                        <div class="rcpt-spec-lbl">Agreed Rate Per Day</div>
                        <div class="rcpt-spec-val">&#8369;<?= number_format($appliedDailyRate, 2) ?></div>
                        <div class="rcpt-spec-sub"><?= e(service_type_short_label($serviceTypeRcpt)) ?> &bull; <?= e(driving_location_short_label($drivingLocRcpt)) ?></div>
                    </div>
                </div>
                <div class="rcpt-spec-card">
                    <div class="rcpt-spec-icon"><i class="fa-regular fa-calendar"></i></div>
                    <div class="rcpt-spec-info">
                        <div class="rcpt-spec-lbl">Rental Duration</div>
                        <div class="rcpt-spec-val"><?= $days ?> Day<?= $days === 1 ? '' : 's' ?></div>
                        <div class="rcpt-spec-sub"><?= date('M d', $pickupTime) ?> &ndash; <?= date('M d, Y', $returnTime) ?></div>
                    </div>
                </div>
                <div class="rcpt-spec-card">
                    <div class="rcpt-spec-icon"><i class="fa-regular fa-clock"></i></div>
                    <div class="rcpt-spec-info">
                        <div class="rcpt-spec-lbl">Date of Pick-up</div>
                        <div class="rcpt-spec-val"><?= date('F j, Y (l) — g:i A', $pickupTime) ?></div>
                        <div class="rcpt-spec-sub">Primary check-in slot</div>
                    </div>
                </div>
                <div class="rcpt-spec-card">
                    <div class="rcpt-spec-icon"><i class="fa-solid fa-location-dot"></i></div>
                    <div class="rcpt-spec-info">
                        <div class="rcpt-spec-lbl">Pick-up Hub Location</div>
                        <div class="rcpt-spec-val"><?= e($b['pickup_location']) ?></div>
                        <div class="rcpt-spec-sub"><?= e($pickupBranchAddr) ?></div>
                    </div>
                </div>
            </div>

            <div class="rcpt-deadline-banner">
                <i class="fa-solid fa-hourglass-half rcpt-deadline-icon"></i>
                <div>
                    <div class="rcpt-deadline-title">Pickup Deadline: <?= date('F j, Y — g:i A', $deadlineTime) ?></div>
                    <p class="rcpt-deadline-desc">Strict 2-hour reservation grace window. Vehicles uncollected by <?= date('g:i A', $deadlineTime) ?> may be re-assigned to standby fleet.</p>
                </div>
            </div>

            <div style="background: #f0fdf4; border: 1px solid #bbf7d0; border-radius: 10px; padding: 12px 16px; margin: 12px 0 16px; display: flex; align-items: center; justify-content: space-between; flex-wrap: wrap; gap: 8px;">
                <div style="display: flex; align-items: center; gap: 8px;">
                    <i class="fa-solid fa-clock" style="color: #16a34a; font-size: 14px;"></i>
                    <span style="font-size: 12.5px; color: #166534; font-weight: 600;">
                        Official Hub Operating Hours: <strong><?= e($rcptHoursLabel) ?>, Philippine Time (PHT)</strong>
                    </span>
                </div>
                <span style="font-size: 11px; color: #15803d; background: #dcfce7; padding: 3px 8px; border-radius: 6px; font-weight: 700;">Daily Service</span>
            </div>

            <div class="rcpt-sec-heading">FISCAL BREAKDOWN &amp; PRE-AUTHORIZATION</div>
            <div class="rcpt-breakdown-box">
                <div class="rcpt-breakdown-row" style="background:#f8fafc; border-radius:8px; padding:10px 12px; margin-bottom:8px;">
                    <div class="rcpt-fiscal-left">
                        <div class="rcpt-breakdown-title" style="font-size:12.5px;">Service &amp; Driving Location</div>
                        <div class="rcpt-breakdown-sub"><?= e($serviceLabelRcpt) ?> &middot; <?= e($drivingLocLabelRcpt) ?></div>
                    </div>
                    <div class="rcpt-breakdown-val" style="font-size:12.5px; color:#0369a1;">&#8369;<?= number_format($appliedDailyRate, 2) ?> / day</div>
                </div>
                <div class="rcpt-breakdown-row">
                    <div class="rcpt-fiscal-left">
                        <div class="rcpt-breakdown-title">Base Rental Price (<?= $days ?> Day<?= $days === 1 ? '' : 's' ?>)</div>
                        <div class="rcpt-breakdown-sub"><?= e($serviceLabelRcpt) ?> &middot; <?= e($drivingLocLabelRcpt) ?> (excl. 12% VAT)</div>
                    </div>
                    <div class="rcpt-breakdown-val">&#8369;<?= number_format($b['base_amount'], 2) ?></div>
                </div>
                <?php if ($serviceTypeRcpt === 'with_driver' || $driverFeeRcpt > 0): ?>
                <div class="rcpt-breakdown-row">
                    <div class="rcpt-fiscal-left">
                        <div class="rcpt-breakdown-title">Driver Fee</div>
                        <div class="rcpt-breakdown-sub"><?= $driverFeeRcpt > 0 ? 'Chauffeur service fee (excl. 12% VAT)' : 'Professional chauffeur included in With-Driver rate' ?></div>
                    </div>
                    <div class="rcpt-breakdown-val"><?= $driverFeeRcpt > 0 ? ('&#8369;' . number_format($driverFeeRcpt, 2)) : 'Included' ?></div>
                </div>
                <?php endif; ?>
                <div class="rcpt-breakdown-row">
                    <div class="rcpt-fiscal-left">
                        <div class="rcpt-breakdown-title">Mandatory Government VAT (12%)</div>
                        <div class="rcpt-breakdown-sub">BIR Official Electronic Invoice itemized</div>
                    </div>
                    <div class="rcpt-breakdown-val">&#8369;<?= number_format($b['vat_amount'], 2) ?></div>
                </div>
                <div class="rcpt-breakdown-row">
                    <div class="rcpt-fiscal-left">
                        <div class="rcpt-breakdown-title">Toll Fee Responsibility</div>
                        <div class="rcpt-breakdown-sub"><?= e($tollMetaRcpt['description']) ?></div>
                    </div>
                    <div class="rcpt-breakdown-val" style="color:<?= e($tollMetaRcpt['badge_color']) ?>; font-size:12.5px;"><?= e($tollMetaRcpt['breakdown_val']) ?></div>
                </div>
                <div class="rcpt-hold-card">
                    <span class="rcpt-hold-lbl">TOTAL RESERVATION HOLD</span>
                    <span class="rcpt-hold-amt">&#8369;<?= number_format($b['total_price'], 2) ?></span>
                </div>
                <div class="rcpt-breakdown-row" style="margin-top: 6px;">
                    <div class="rcpt-fiscal-left">
                        <div class="rcpt-breakdown-title">
                            <i class="fa-solid fa-shield-halved" style="color: #64748b; font-size: 12px; margin-right: 4px;"></i>
                            Security Deposit Due on Handover
                        </div>
                    </div>
                    <div class="rcpt-breakdown-val">&#8369;<?= number_format($b['deposit_amount'], 2) ?></div>
                </div>
                <div style="font-size: 11px; font-style: italic; color: #64748b; margin-top: 10px;">
                    *Refundable post-inspection upon vehicle return with full fuel tank and zero damage.
                </div>

                <!-- Rental Contract Clause: Agreed Toll Fee Responsibility -->
                <div style="margin-top:14px; padding:12px 15px; border-radius:10px; background:<?= e($tollMetaRcpt['badge_bg']) ?>; border:1px solid <?= e($tollMetaRcpt['badge_border']) ?>; font-size:12.5px; color:#1e293b; line-height:1.5;">
                    <div style="font-weight:800; color:<?= e($tollMetaRcpt['badge_color']) ?>; margin-bottom:4px;">
                        <i class="fa-solid fa-file-contract" style="margin-right:5px;"></i>Rental Contract &mdash; Agreed Toll Fee Responsibility: <?= e($tollMetaRcpt['label']) ?>
                    </div>
                    <div><?= e($tollMetaRcpt['contract_clause']) ?></div>
                    <?php if ($tollNotesRcpt !== ''): ?>
                        <div style="margin-top:8px; padding-top:8px; border-top:1px dashed <?= e($tollMetaRcpt['badge_border']) ?>; font-size:11.5px; color:#334155;">
                            <strong>Recorded Agreement Updates:</strong>
                            <div style="white-space:pre-line; margin-top:3px;"><?= e($tollNotesRcpt) ?></div>
                        </div>
                    <?php endif; ?>
                </div>

                <?php if (!empty($b['terms_version_code'])): ?>
                <div style="margin-top:12px; padding:11px 15px; border-radius:10px; background:#f8fafc; border:1px solid #cbd5e1; font-size:12px; color:#334155; display:flex; justify-content:space-between; align-items:center; gap:10px; flex-wrap:wrap;">
                    <div>
                        <i class="fa-solid fa-scale-balanced" style="color:#0284c7; margin-right:5px;"></i>
                        <strong>Accepted Terms &amp; Conditions:</strong> Version <?= e($b['terms_version_code']) ?><?= !empty($b['terms_accepted_at']) ? (' &middot; Accepted ' . date('M j, Y · g:i A', strtotime($b['terms_accepted_at'])) . ' PHT') : '' ?>
                    </div>
                    <a href="<?= BASE_URL ?>terms.php?version=<?= urlencode($b['terms_version_code']) ?>" target="_blank" class="noprint" style="color:#0284c7; font-weight:700; text-decoration:underline;">
                        View Accepted Terms (<?= e($b['terms_version_code']) ?>)
                    </a>
                </div>
                <?php endif; ?>
            </div>

            <!-- Action Buttons (Rental Contract & Add to Calendar ONLY for Confirmed/Reserved; Cancel for Pending/Reserved) -->
            <div class="noprint" style="display:flex; gap:10px; flex-wrap:wrap; margin-top:12px;">
                <?php if ($b['status'] === 'reserved'): ?>
                    <a href="<?= $C ?>contract.php?ref=<?= urlencode($b['reference_code']) ?>" class="btn-rcpt-confirm" style="background:#0f172a; color:#ffffff; text-decoration:none; display:inline-flex; align-items:center; gap:6px;">
                        <i class="fa-solid fa-file-contract"></i> View Rental Contract
                    </a>
                    <a href="<?= $C ?>inspection.php?ref=<?= urlencode($b['reference_code']) ?>" class="btn-rcpt-confirm" style="background:#f8fafc; color:#0f172a; border:1px solid #cbd5e1; text-decoration:none; display:inline-flex; align-items:center; gap:6px;">
                        <i class="fa-solid fa-clipboard-check"></i> Inspections &amp; Damage
                    </a>
                    <?php
                        $calTitle = 'DriveSphere Rental: ' . trim(($b['brand'] ?: $b['make']) . ' ' . $b['model']);
                        $calLocation = trim($b['pickup_location'] . ($pickupBranchAddr ? ' — ' . $pickupBranchAddr : ''));
                        $calDetails = "Reservation Reference: " . $b['reference_code'] . "\n"
                            . "Vehicle: " . trim(($b['brand'] ?: $b['make']) . ' ' . $b['model']) . " (" . ($b['plate_number'] ?? '') . ")\n"
                            . "Pick-up Hub: " . $calLocation . "\n"
                            . "Operating Hours: " . $rcptHoursLabel . " PHT";
                        $gcalUrl = 'https://calendar.google.com/calendar/render?' . http_build_query([
                            'action'   => 'TEMPLATE',
                            'text'     => $calTitle,
                            'dates'    => date('Ymd\THis', $pickupTime) . '/' . date('Ymd\THis', $returnTime),
                            'ctz'      => 'Asia/Manila',
                            'details'  => $calDetails,
                            'location' => $calLocation,
                        ]);
                        $outlookUrl = 'https://outlook.live.com/calendar/0/deeplink/compose?' . http_build_query([
                            'path'     => '/calendar/action/compose',
                            'rru'      => 'addevent',
                            'subject'  => $calTitle,
                            'startdt'  => date('Y-m-d\TH:i:s+08:00', $pickupTime),
                            'enddt'    => date('Y-m-d\TH:i:s+08:00', $returnTime),
                            'body'     => $calDetails,
                            'location' => $calLocation,
                        ]);
                    ?>
                    <div class="rcpt-cal-wrap" style="position:relative; flex:1; min-width:220px;">
                        <button type="button" id="calMenuBtn" class="btn-rcpt-confirm" style="width:100%; justify-content:center;" onclick="toggleCalendarMenu(event);" aria-expanded="false" aria-haspopup="true">
                            <i class="fa-regular fa-calendar-check"></i> Add Reservation to Calendar
                            <i class="fa-solid fa-chevron-down" style="font-size:11px; margin-left:4px; opacity:0.85;"></i>
                        </button>
                        <div id="calDropdownMenu" style="display:none; position:absolute; bottom:calc(100% + 8px); left:0; right:0; background:#ffffff; border:1px solid #e2e8f0; border-radius:10px; box-shadow:0 12px 30px rgba(15,23,42,0.16); padding:6px; z-index:60;">
                            <a href="<?= e($gcalUrl) ?>" target="_blank" rel="noopener" onclick="closeCalendarMenu();" style="display:flex; align-items:center; gap:10px; padding:10px 12px; border-radius:7px; color:#0f172a; text-decoration:none; font-size:13px; font-weight:600;" onmouseover="this.style.background='#f1f5f9'" onmouseout="this.style.background='transparent'">
                                <i class="fa-brands fa-google" style="color:#ea4335; width:18px; text-align:center;"></i>
                                <span>Google Calendar</span>
                            </a>
                            <a href="<?= e($outlookUrl) ?>" target="_blank" rel="noopener" onclick="closeCalendarMenu();" style="display:flex; align-items:center; gap:10px; padding:10px 12px; border-radius:7px; color:#0f172a; text-decoration:none; font-size:13px; font-weight:600;" onmouseover="this.style.background='#f1f5f9'" onmouseout="this.style.background='transparent'">
                                <i class="fa-brands fa-microsoft" style="color:#0078d4; width:18px; text-align:center;"></i>
                                <span>Outlook / Windows Calendar</span>
                            </a>
                            <button type="button" onclick="closeCalendarMenu(); addToCalendar();" style="display:flex; align-items:center; gap:10px; width:100%; padding:10px 12px; border-radius:7px; border:none; background:transparent; color:#0f172a; font-size:13px; font-weight:600; cursor:pointer; text-align:left;" onmouseover="this.style.background='#f1f5f9'" onmouseout="this.style.background='transparent'">
                                <i class="fa-brands fa-apple" style="color:#334155; width:18px; text-align:center;"></i>
                                <span>Apple / Device Calendar</span>
                            </button>
                        </div>
                    </div>
                <?php endif; ?>
                <?php if (in_array($b['status'], ['pending', 'reserved'], true)): ?>
                    <form method="post" action="<?= BASE_URL ?>actions/cancel_request.php" data-confirm="Cancel booking <?= e($b['reference_code']) ?>? This action cannot be undone." style="margin:0; <?= $b['status'] === 'pending' ? 'width:100%;' : '' ?>">
                        <?= csrf_field() ?>
                        <input type="hidden" name="ref" value="<?= e($b['reference_code']) ?>">
                        <button type="submit" class="btn-rcpt-confirm btn-cancel-booking" style="width:100%;">
                            <i class="fa-solid fa-xmark"></i> Cancel Booking
                        </button>
                    </form>
                <?php endif; ?>
            </div>
        <?php endif; ?>

        <?php if (in_array($b['status'], ['returned', 'completed'], true)): ?>
            <?php
                $rcptHasReviewed = false;
                if ($b['status'] === 'completed') {
                    try {
                        $stRcptRev = $pdo->prepare("SELECT id FROM reviews WHERE reservation_id = ? LIMIT 1");
                        $stRcptRev->execute([(int)$b['id']]);
                        $rcptHasReviewed = (bool)$stRcptRev->fetchColumn();
                    } catch (Throwable $e) {}
                }
            ?>
            <div class="rcpt-bottom-actions noprint" style="margin-top: 16px; border-top: 1px solid #f1f5f9; padding-top: 16px; display:flex; gap:10px; flex-wrap:wrap;">
                <a class="btn-hist-action btn-hist-light" href="<?= $C ?>return_record.php?ref=<?= urlencode($b['reference_code']) ?>">
                    <i class="fa-solid fa-clipboard-check"></i> View Return Record
                </a>
                <a class="btn-hist-action btn-hist-blue" href="<?= $C ?>charges.php?ref=<?= urlencode($b['reference_code']) ?>">
                    <i class="fa-solid fa-file-invoice-dollar"></i> Final Charges
                </a>
                <?php if ($b['status'] === 'completed' && !$rcptHasReviewed): ?>
                    <a class="btn-hist-action" href="<?= $C ?>vehicle.php?id=<?= (int)$b['vehicle_id'] ?>#vehicleReviews" style="background:#f59e0b; color:#ffffff !important; border:1px solid #d97706;">
                        <i class="fa-solid fa-star"></i> Rate Vehicle
                    </a>
                <?php elseif ($b['status'] === 'completed' && $rcptHasReviewed): ?>
                    <a class="btn-hist-action" href="<?= $C ?>vehicle.php?id=<?= (int)$b['vehicle_id'] ?>#vehicleReviews" style="background:#ecfdf5; color:#15803d !important; border:1px solid #bbf7d0;">
                        <i class="fa-solid fa-circle-check"></i> Reviewed
                    </a>
                <?php endif; ?>
            </div>
        <?php endif; ?>
    </div>
</div>

<script src="<?= BASE_URL ?>js/html2pdf.bundle.min.js"></script>
<script>
function exportReceiptPDF() {
    const refCode = '<?= e($b['reference_code']) ?>';
    const card = document.querySelector('.rcpt-main-card');
    const pdfButtons = document.querySelectorAll('.rcpt-btn-top-pdf, .rcpt-pdf-link');

    const triggerServerDownload = function() {
        window.location.href = '<?= BASE_URL ?>actions/download_receipt_pdf.php?ref=' + encodeURIComponent(refCode);
    };

    if (typeof html2pdf === 'undefined' || !card) {
        triggerServerDownload();
        return;
    }

    const originalHtml = [];
    pdfButtons.forEach(function(btn, i) {
        originalHtml[i] = btn.innerHTML;
        btn.innerHTML = '<i class="fa-solid fa-spinner fa-spin"></i> Downloading PDF...';
        btn.style.pointerEvents = 'none';
    });

    const restoreButtons = function() {
        pdfButtons.forEach(function(btn, i) {
            btn.innerHTML = originalHtml[i] || '<i class="fa-solid fa-file-pdf"></i> PDF Export';
            btn.style.pointerEvents = 'auto';
        });
    };

    document.body.classList.add('rcpt-exporting-pdf');

    html2pdf().set({
        margin: [8, 8, 8, 8],
        filename: 'DriveSphere_Receipt_' + refCode + '.pdf',
        image: { type: 'jpeg', quality: 0.98 },
        html2canvas: { scale: 2, useCORS: true, logging: false, scrollY: 0 },
        jsPDF: { unit: 'mm', format: 'a4', orientation: 'portrait' }
    }).from(card).save()
        .then(function() {
            document.body.classList.remove('rcpt-exporting-pdf');
            restoreButtons();
        })
        .catch(function() {
            document.body.classList.remove('rcpt-exporting-pdf');
            restoreButtons();
            triggerServerDownload();
        });
}

function toggleCalendarMenu(e) {
    if (e) e.stopPropagation();
    const menu = document.getElementById('calDropdownMenu');
    const btn = document.getElementById('calMenuBtn');
    if (!menu) return;
    const isOpen = menu.style.display === 'block';
    menu.style.display = isOpen ? 'none' : 'block';
    if (btn) btn.setAttribute('aria-expanded', isOpen ? 'false' : 'true');
}

function closeCalendarMenu() {
    const menu = document.getElementById('calDropdownMenu');
    const btn = document.getElementById('calMenuBtn');
    if (menu) menu.style.display = 'none';
    if (btn) btn.setAttribute('aria-expanded', 'false');
}

document.addEventListener('click', function(e) {
    const wrap = document.querySelector('.rcpt-cal-wrap');
    if (wrap && !wrap.contains(e.target)) closeCalendarMenu();
});
document.addEventListener('keydown', function(e) {
    if (e.key === 'Escape') closeCalendarMenu();
});

function addToCalendar() {
    const title = <?= json_encode('DriveSphere Rental: ' . trim(($b['brand'] ?: $b['make']) . ' ' . $b['model'])) ?>;
    const description = <?= json_encode('Reservation Reference: ' . $b['reference_code'] . '\nPick-up Location: ' . $b['pickup_location']) ?>;
    const location = <?= json_encode(trim($b['pickup_location'] . (!empty($pickupBranchAddr) ? ' — ' . $pickupBranchAddr : ''))) ?>;
    const uid = <?= json_encode($b['reference_code'] . '@drivesphere.local') ?>;
    const dtstamp = '<?= gmdate('Ymd\THis\Z') ?>';
    const start = '<?= date('Ymd\THis', $pickupTime) ?>';
    const end = '<?= date('Ymd\THis', $returnTime) ?>';

    const icsContent = [
        'BEGIN:VCALENDAR',
        'VERSION:2.0',
        'PRODID:-//DriveSphere Philippines//Rental Booking//EN',
        'CALSCALE:GREGORIAN',
        'METHOD:PUBLISH',
        'BEGIN:VEVENT',
        'UID:' + uid,
        'DTSTAMP:' + dtstamp,
        'DTSTART;TZID=Asia/Manila:' + start,
        'DTEND;TZID=Asia/Manila:' + end,
        'SUMMARY:' + title,
        'DESCRIPTION:' + description,
        'LOCATION:' + location,
        'STATUS:CONFIRMED',
        'END:VEVENT',
        'END:VCALENDAR'
    ].join('\r\n');

    const blob = new Blob([icsContent], { type: 'text/calendar;charset=utf-8' });
    const url = window.URL.createObjectURL(blob);
    const link = document.createElement('a');
    link.href = url;
    link.setAttribute('download', 'DriveSphere_Reservation_<?= e($b['reference_code']) ?>.ics');
    document.body.appendChild(link);
    link.click();
    document.body.removeChild(link);
    setTimeout(function() { window.URL.revokeObjectURL(url); }, 1000);
}
</script>

<?php require __DIR__ . '/../includes/customer_footer.php'; ?>
