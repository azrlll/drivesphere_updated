<?php
$pageTitle = 'Damage Overview & Final Charges';
$nav = '';
require_once __DIR__ . '/../includes/customer_header.php';
require_once __DIR__ . '/../includes/customer_booking.php';

$refCode = $_GET['ref'] ?? '';
$b = load_my_booking($pdo, $refCode);

// Exact real DB financial breakdown (matches admin/damage.php 1:1)
$days = max(1, (int)($b['days'] ?: 1));
$dailyRate = get_reservation_applied_rate($b);
$svcTypeChg = $b['service_type'] ?? 'self_drive';
$drvLocChg = $b['driving_location'] ?? 'city';
$driverFeeChg = (float)($b['driver_fee'] ?? 0);
$fallbackPricing = calc_price($dailyRate, $days);
$baseAmount = ((float)($b['base_amount'] ?? 0) > 0) ? (float)$b['base_amount'] : $fallbackPricing['base'];
$vatAmount = ((float)($b['vat_amount'] ?? 0) > 0) ? (float)$b['vat_amount'] : $fallbackPricing['vat'];
$rentalTotalWithVat = ((float)($b['total_price'] ?? 0) > 0) ? (float)$b['total_price'] : round($baseAmount + $driverFeeChg + $vatAmount, 2);

// Real Damage Charge (Customer is actually charged what Admin assesses)
$damageCharge = max(0.0, (float)($b['damage_charge'] ?? 0));
$hasDamage = (!empty($b['damage_description']) && stripos(trim($b['damage_description']), 'no damage') === false) || ($damageCharge > 0);
$damagePoints = $hasDamage ? 1 : 0;

// Agreed Toll Responsibility & Confirmed Post-Trip Toll Fee (only when explicitly confirmed)
$tollMetaChg = get_toll_policy_meta($b['toll_responsibility'] ?? 'renter_pays');
$tollFeeChg = ($b['toll_fee_amount'] !== null && $b['toll_fee_amount'] !== '') ? max(0.0, (float)$b['toll_fee_amount']) : 0.0;

// Real Discount (no fake default rebate)
$discountFee = max(0.0, (float)($b['discount'] ?? 0));

// Real Final Total
$settled = ($b['status'] === 'completed');
$finalPayable = ($settled && $b['final_total'] !== null && $b['final_total'] !== '')
    ? (float)$b['final_total']
    : max(0.0, round($rentalTotalWithVat + $damageCharge + $tollFeeChg - $discountFee, 2));

$depositAmount = !empty($b['deposit_amount']) ? (float)$b['deposit_amount'] : (float)SECURITY_DEPOSIT;

// Overlap / late return indicator
$overlapDays = 0;
if (!empty($b['returned_at']) && !empty($b['return_date'])) {
    $overlapDays = max(0, (int)ceil((strtotime($b['returned_at']) - strtotime($b['return_date'])) / 86400));
}

$returnedAt = !empty($b['returned_at']) ? $b['returned_at'] : (!empty($b['return_date']) ? $b['return_date'] : $b['created_at']);
$damageTitle = $hasDamage ? ($b['damage_description'] ?: 'Damage Assessed on Return') : 'No Exterior or Mechanical Damage';
$damageSeverity = $hasDamage ? ($b['damage_severity'] ?: 'Assessed') : 'None (Clean Return)';
$inspectorNotation = $hasDamage
    ? ($b['damage_description'] ?: 'Return bay inspection logged repair assessment charges for this vehicle.')
    : 'Physical return inspection completed with zero exterior damage or mechanical issues noted.';
$exteriorColor = !empty($b['exterior_color']) ? $b['exterior_color'] : 'Standard Finish';
?>

<div class="dmg-overview-container">
            <!-- Top Bar Navigation -->
            <div class="dmg-overview-crumb noprint" style="display:flex; justify-content:space-between; align-items:center; flex-wrap:wrap; gap:8px;">
                <a href="<?= $C ?>return_record.php?ref=<?= urlencode($b['reference_code']) ?>">
                    <i class="fa-solid fa-arrow-left"></i> Back to Returned Vehicle Record
                </a>
                <a href="<?= $C ?>inspection.php?ref=<?= urlencode($b['reference_code']) ?>" style="color:#0284c7; font-weight:700; text-decoration:none;">
                    <i class="fa-solid fa-clipboard-check"></i> View Inspections &amp; Damage Reports &rarr;
                </a>
            </div>

    <!-- Main Card Container -->
    <div class="dmg-main-card" id="damageChargesCard">
        <!-- Dark Top Banner with Vehicle Badge -->
        <div class="dmg-dark-header">
            <div class="dmg-header-left">
                <span class="dmg-verified-badge">
                    <i class="fa-solid fa-shield-halved"></i> VERIFIED VEHICLE INSPECTION
                </span>
                <h1 class="dmg-header-title">Damage Overview &amp; Final Charges</h1>
                <p class="dmg-header-sub">
                    Official inspection assessment and settlement breakdown for Rental #<b><?= e($b['reference_code']) ?></b>.
                </p>
            </div>

            <div class="dmg-header-vehicle-box">
                <div class="dmg-vehicle-icon-box">
                    <i class="fa-solid fa-car"></i>
                </div>
                <div>
                    <div class="dmg-veh-title"><?= e(($b['brand'] ?: $b['make']) . ' ' . $b['model']) ?></div>
                    <div class="dmg-veh-plate">Plate: <?= e($b['plate_number']) ?> &bull; <?= e($exteriorColor) ?></div>
                    <div class="dmg-veh-depot">Hub: <?= e($b['pickup_location']) ?></div>
                </div>
            </div>
        </div>

        <!-- Card Body -->
        <div class="dmg-card-body">
            <!-- 2 Columns: Inspection photo + Vehicle Summary -->
            <div class="dmg-top-2col">
                <div class="dmg-scan-card">
                    <div class="dmg-scan-header">
                        <div class="dmg-scan-title">
                            <i class="fa-solid fa-camera"></i>
                            <span>Return Inspection Vehicle Record</span>
                        </div>
                        <span class="dmg-scan-timestamp">Checked in: <?= date('M d, Y · g:i A', strtotime($returnedAt)) ?></span>
                    </div>

                    <div class="dmg-scan-img-wrap">
                        <img src="<?= e(vehicle_image_url($b['image_path'] ?: $b['image_url'])) ?>"
                             alt="<?= e($b['make'] . ' ' . $b['model']) ?>"
                             class="dmg-scan-img">
                        <div class="dmg-lidar-badge">
                            <i class="fa-solid fa-clipboard-check"></i> Check-In Inspection Logged
                        </div>
                    </div>
                </div>

                <div class="dmg-paint-card">
                    <div>
                        <div class="dmg-paint-title">
                            <i class="fa-solid fa-car-side"></i>
                            <span>Returned Unit Summary</span>
                        </div>
                        <p class="dmg-paint-desc">Recorded turn-in telemetry and vehicle specification snapshot.</p>

                        <div style="display:flex;flex-direction:column;gap:8px;margin-top:12px;font-size:12.5px;color:#334155;">
                            <div style="display:flex;justify-content:space-between;border-bottom:1px solid #f1f5f9;padding-bottom:6px;">
                                <span style="color:#64748b;">Exterior Finish</span>
                                <strong><?= e($exteriorColor) ?></strong>
                            </div>
                            <div style="display:flex;justify-content:space-between;border-bottom:1px solid #f1f5f9;padding-bottom:6px;">
                                <span style="color:#64748b;">Odometer In</span>
                                <strong><?= !empty($b['odometer_in']) ? number_format((int)$b['odometer_in']) . ' km' : 'Pending' ?></strong>
                            </div>
                            <div style="display:flex;justify-content:space-between;border-bottom:1px solid #f1f5f9;padding-bottom:6px;">
                                <span style="color:#64748b;">Fuel Level In</span>
                                <strong><?= e($b['fuel_level'] ?: 'Recorded at Hub') ?></strong>
                            </div>
                            <div style="display:flex;justify-content:space-between;">
                                <span style="color:#64748b;">Return Punctuality</span>
                                <strong style="color:<?= $overlapDays > 0 ? '#dc2626' : '#16a34a' ?>;">
                                    <?= $overlapDays > 0 ? ($overlapDays . ' Day(s) Late') : 'Returned On Time' ?>
                                </strong>
                            </div>
                        </div>
                    </div>
                </div>
            </div>

            <!-- Section 2: Damage Overview -->
            <div class="dmg-sec-header">
                <div class="dmg-sec-title">
                    <i class="fa-solid fa-shield-halved"></i>
                    <span>Damage Overview</span>
                </div>
                <span class="dmg-points-pill"><?= $damagePoints ?> POINT<?= $damagePoints === 1 ? '' : 'S' ?> NOTED</span>
            </div>

            <div class="dmg-overview-box">
                <div class="dmg-3col-row">
                    <div>
                        <div class="dmg-col-lbl">INSPECTION FINDING</div>
                        <div class="dmg-col-val <?= $hasDamage ? 'pill-damage' : '' ?>">&bull; <?= e($damageTitle) ?></div>
                    </div>
                    <div>
                        <div class="dmg-col-lbl">SEVERITY LEVEL</div>
                        <div class="dmg-col-val"><?= e($damageSeverity) ?></div>
                    </div>
                    <div>
                        <div class="dmg-col-lbl">DAMAGE ASSESSMENT CHARGE</div>
                        <div class="dmg-col-val" style="font-size:16px;font-weight:800;color:<?= $damageCharge > 0 ? '#dc2626' : '#16a34a' ?>;">
                            <?= money($damageCharge) ?>
                        </div>
                        <div class="dmg-cdw-tag" style="color:<?= $damageCharge > 0 ? '#b45309' : '#15803d' ?>;">
                            <i class="fa-solid <?= $damageCharge > 0 ? 'fa-triangle-exclamation' : 'fa-circle-check' ?>"></i>
                            <?= $damageCharge > 0 ? 'Billed to final settlement' : 'No repair charges applied' ?>
                        </div>
                    </div>
                </div>

                <div class="dmg-notation-box">
                    <div class="dmg-notation-lbl">
                        <i class="fa-regular fa-file-lines"></i> INSPECTOR TECHNICAL NOTATION
                    </div>
                    <p class="dmg-notation-text"><?= e($inspectorNotation) ?></p>
                </div>

                <div class="dmg-surcharge-bar">
                    <div class="dmg-surcharge-left">
                        <i class="fa-solid <?= $damageCharge > 0 ? 'fa-wrench' : 'fa-circle-check' ?>"></i> Net Customer Damage Charge
                    </div>
                    <div class="dmg-surcharge-right">
                        <span class="dmg-surcharge-final" style="color:<?= $damageCharge > 0 ? '#dc2626' : '#16a34a' ?>;"><?= money($damageCharge) ?></span>
                    </div>
                </div>
            </div>

            <!-- Section 3: Financial Breakdown -->
            <div class="dmg-sec-header">
                <div class="dmg-sec-title">
                    <i class="fa-solid fa-calculator"></i>
                    <span>Financial Breakdown</span>
                </div>
            </div>

            <div class="dmg-finance-list">
                <div class="dmg-finance-row">
                    <span class="lbl"><i class="fa-solid fa-sliders"></i> Service &amp; Driving Location</span>
                    <span class="val"><?= e(service_type_label($svcTypeChg)) ?> &middot; <?= e(driving_location_label($drvLocChg)) ?></span>
                </div>
                <div class="dmg-finance-row">
                    <span class="lbl"><i class="fa-solid fa-road-barrier"></i> Toll Fee Responsibility</span>
                    <span class="val" style="color:<?= e($tollMetaChg['badge_color']) ?>;"><?= e($tollMetaChg['label']) ?></span>
                </div>
                <div class="dmg-finance-row">
                    <span class="lbl"><i class="fa-solid fa-receipt"></i> Agreed price per day</span>
                    <span class="val"><?= money($dailyRate) ?></span>
                </div>
                <div class="dmg-finance-row">
                    <span class="lbl"><i class="fa-regular fa-calendar-check"></i> Rented Duration</span>
                    <span class="val"><b><?= $days ?></b> Day<?= $days === 1 ? '' : 's' ?></span>
                </div>
                <div class="dmg-finance-row">
                    <span class="lbl"><i class="fa-solid fa-car"></i> Base Rental Subtotal</span>
                    <span class="val"><?= money($baseAmount) ?></span>
                </div>
                <?php if ($svcTypeChg === 'with_driver' || $driverFeeChg > 0): ?>
                <div class="dmg-finance-row">
                    <span class="lbl"><i class="fa-solid fa-user-tie"></i> Driver Fee</span>
                    <span class="val"><?= $driverFeeChg > 0 ? money($driverFeeChg) : 'Included' ?></span>
                </div>
                <?php endif; ?>
                <div class="dmg-finance-row">
                    <span class="lbl"><i class="fa-solid fa-file-invoice"></i> Mandatory Government VAT (12%)</span>
                    <span class="val"><?= money($vatAmount) ?></span>
                </div>
                <div class="dmg-finance-row total-orig">
                    <span class="lbl">RENTAL SUBTOTAL (BASE + VAT)</span>
                    <span class="val"><?= money($rentalTotalWithVat) ?></span>
                </div>
                <?php if ($tollFeeChg > 0): ?>
                <div class="dmg-finance-row">
                    <span class="lbl"><i class="fa-solid fa-road-barrier"></i> Confirmed Post-Trip Toll Fees</span>
                    <span class="val"><?= money($tollFeeChg) ?></span>
                </div>
                <?php endif; ?>
                <div class="dmg-finance-row">
                    <span class="lbl">
                        <i class="fa-solid fa-wrench"></i> Damage / Repair Charges
                        <?php if ($damageCharge <= 0): ?>
                            <span class="dmg-tag-pill blue">None</span>
                        <?php endif; ?>
                    </span>
                    <span class="val" style="color:<?= $damageCharge > 0 ? '#dc2626' : 'inherit' ?>;"><?= money($damageCharge) ?></span>
                </div>
                <?php if ($discountFee > 0): ?>
                    <div class="dmg-finance-row">
                        <span class="lbl"><i class="fa-solid fa-tag"></i> Applied Discount / Adjustment</span>
                        <span class="val" style="color:#0284c7;">-<?= money($discountFee) ?></span>
                    </div>
                <?php endif; ?>
                <div class="dmg-finance-discounted-bar">
                    <span class="dmg-discounted-lbl">Final Total Payable</span>
                    <span class="dmg-discounted-val"><?= money($finalPayable) ?></span>
                </div>
            </div>

            <!-- Section 4: Final Settlement Balance -->
            <div class="dmg-settlement-dark-card">
                <div class="dmg-settle-left">
                    <span class="dmg-settle-kicker">FINAL SETTLEMENT BALANCE</span>
                    <div class="dmg-settle-total-wrap">
                        <span class="txt">Overall Total Cost:</span>
                        <span class="amt"><?= money($finalPayable) ?></span>
                    </div>
                    <span class="dmg-settle-vat-note">Includes base rental, 12% VAT, and any admin-assessed damage or discount adjustments.</span>
                </div>

                <div class="dmg-deposit-release-box">
                    <div class="dmg-deposit-header">
                        <span class="dot"></span> SECURITY DEPOSIT
                    </div>
                    <p class="dmg-deposit-desc">
                        <b><?= money($depositAmount) ?> Security Deposit</b>
                        <?= $settled ? 'released upon admin settlement completion.' : 'held until Fleet Command finalizes settlement.' ?>
                    </p>
                    <div class="dmg-deposit-eta"><?= $settled ? 'Status: Released' : 'Status: Pending Admin Settlement' ?></div>
                </div>
            </div>

            <!-- Admin-Only Settlement Status Banner (Customer cannot self-finalize) -->
            <div class="noprint" style="margin-top: 20px;">
                <?php if ($settled): ?>
                    <div style="background:#ecfdf5; border:1.5px solid #86efac; border-radius:12px; padding:16px 20px; display:flex; align-items:center; justify-content:space-between; flex-wrap:wrap; gap:12px;">
                        <div style="display:flex; align-items:center; gap:12px;">
                            <div style="width:38px;height:38px;border-radius:50%;background:#dcfce7;color:#15803d;display:flex;align-items:center;justify-content:center;font-size:18px;flex-shrink:0;">
                                <i class="fa-solid fa-circle-check"></i>
                            </div>
                            <div>
                                <div style="font-size:15px;font-weight:800;color:#166534;">Settlement Finalized &bull; Account Cleared</div>
                                <div style="font-size:12.5px;color:#15803d;">
                                    Finalized by DriveSphere Fleet Command<?= !empty($b['settled_at']) ? ' on ' . date('M j, Y · g:i A', strtotime($b['settled_at'])) . ' PHT' : '' ?>.
                                </div>
                            </div>
                        </div>
                        <?php
                            $chgHasReviewed = false;
                            try {
                                $stChgRev = $pdo->prepare("SELECT id FROM reviews WHERE reservation_id = ? LIMIT 1");
                                $stChgRev->execute([(int)$b['id']]);
                                $chgHasReviewed = (bool)$stChgRev->fetchColumn();
                            } catch (Throwable $e) {}
                        ?>
                        <div style="display:flex;gap:8px;flex-wrap:wrap;">
                            <?php if (!$chgHasReviewed): ?>
                                <a href="<?= $C ?>vehicle.php?id=<?= (int)$b['vehicle_id'] ?>#vehicleReviews" class="btn-hist-action" style="text-decoration:none; background:#f59e0b; color:#ffffff !important; border:1px solid #d97706;">
                                    <i class="fa-solid fa-star"></i> Rate Vehicle
                                </a>
                            <?php else: ?>
                                <a href="<?= $C ?>vehicle.php?id=<?= (int)$b['vehicle_id'] ?>#vehicleReviews" class="btn-hist-action" style="text-decoration:none; background:#ecfdf5; color:#15803d !important; border:1px solid #bbf7d0;">
                                    <i class="fa-solid fa-circle-check"></i> Reviewed
                                </a>
                            <?php endif; ?>
                            <a href="<?= $C ?>receipt.php?ref=<?= urlencode($b['reference_code']) ?>" class="btn-hist-action btn-hist-light" style="text-decoration:none;">
                                <i class="fa-solid fa-receipt"></i> View Official Receipt
                            </a>
                        </div>
                    </div>
                <?php else: ?>
                    <div style="background:#fffbeb; border:1.5px solid #fde68a; border-radius:12px; padding:16px 20px; display:flex; align-items:center; justify-content:space-between; flex-wrap:wrap; gap:12px;">
                        <div style="display:flex; align-items:center; gap:12px;">
                            <div style="width:38px;height:38px;border-radius:50%;background:#fef3c7;color:#b45309;display:flex;align-items:center;justify-content:center;font-size:18px;flex-shrink:0;">
                                <i class="fa-solid fa-hourglass-half"></i>
                            </div>
                            <div>
                                <div style="font-size:15px;font-weight:800;color:#92400e;">Awaiting Admin Final Settlement</div>
                                <div style="font-size:12.5px;color:#b45309;">
                                    Only DriveSphere Fleet Command can finalize post-rental charges and release your security deposit. You will be notified once settlement is completed.
                                </div>
                            </div>
                        </div>
                        <a href="<?= $C ?>history.php" class="btn-hist-action btn-hist-light" style="text-decoration:none;">
                            &larr; Back to Rental History
                        </a>
                    </div>
                <?php endif; ?>
            </div>
        </div>
    </div>
</div>

<?php require __DIR__ . '/../includes/customer_footer.php'; ?>
