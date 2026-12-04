<?php
$pageTitle = 'Official Check-In Record';
$nav = '';
require_once __DIR__ . '/../includes/customer_header.php';
require_once __DIR__ . '/../includes/customer_booking.php';

$refCode = $_GET['ref'] ?? $_POST['ref'] ?? '';
$b = load_my_booking($pdo, $refCode);

// Handle POST: Customer confirms return record -> save timestamp in DB & redirect to final charges
if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST' && !empty($_POST['confirm_return'])) {
    csrf_check('customer/return_record.php?ref=' . urlencode($b['reference_code']));
    $nowPht = date('Y-m-d H:i:s');
    $pdo->prepare("UPDATE reservations SET customer_return_confirmed_at = ? WHERE id = ? AND user_id = ?")
        ->execute([$nowPht, (int)$b['id'], customer_user_id()]);
    flash_set('success', 'Return record confirmed! Proceeding to your damage overview and final charges.');
    redirect('customer/charges.php?ref=' . urlencode($b['reference_code']));
}

$returnedAt = !empty($b['returned_at']) ? $b['returned_at'] : (!empty($b['return_date']) ? $b['return_date'] : $b['created_at']);
$pickupAt   = !empty($b['pickup_date']) ? $b['pickup_date'] : $b['created_at'];

$days = max(1, (int)($b['days'] ?: 1));
$extraHrs = max(0, round(((strtotime($returnedAt) - strtotime($pickupAt)) % 86400) / 3600, 1));

$odoOut = !empty($b['odometer_out']) ? (int)$b['odometer_out'] : 0;
$odoIn  = !empty($b['odometer_in']) ? (int)$b['odometer_in'] : $odoOut;
$traveledKm = max(0, $odoIn - $odoOut);
$capKm = max(450, (int)(ceil(max(1, $traveledKm) / 100) * 100 + 50));
$capPercent = min(100, round(($traveledKm / $capKm) * 100, 1));

$overlapDays = 0;
if (!empty($b['returned_at']) && !empty($b['return_date'])) {
    $overlapDays = max(0, (int)ceil((strtotime($b['returned_at']) - strtotime($b['return_date'])) / 86400));
}

$customerFullName = !empty($b['driver_name'])
    ? $b['driver_name']
    : trim(($b['first_name'] ?? '') . ' ' . (($b['last_name'] ?? '') === '-' ? '' : ($b['last_name'] ?? '')));
$nameParts = preg_split('/\s+/', trim($customerFullName));
$initials = count($nameParts) >= 2
    ? strtoupper(substr($nameParts[0], 0, 1) . '.' . substr($nameParts[1], 0, 1) . '. ') . end($nameParts)
    : $customerFullName;

$hasIncident = (!empty($b['damage_description']) && stripos(trim($b['damage_description']), 'no damage') === false) || ((float)($b['damage_charge'] ?? 0) > 0);
$incidentText = $hasIncident
    ? ($b['damage_description'] ?: 'Inspection logged repair assessment notes during vehicle turn-in.')
    : 'Physical inspection completed at return hub. No exterior damage or mechanical faults detected.';
$exteriorColor = !empty($b['exterior_color']) ? $b['exterior_color'] : 'Standard Finish';
$isConfirmedByCustomer = !empty($b['customer_return_confirmed_at']);
?>

<div class="ret-record-container">
    <div class="ret-record-crumb noprint" style="display:flex; justify-content:space-between; align-items:center; flex-wrap:wrap; gap:8px;">
        <a href="<?= $C ?>history.php">
            <i class="fa-solid fa-arrow-left"></i> Back to Rental History
        </a>
        <a href="<?= $C ?>inspection.php?ref=<?= urlencode($b['reference_code']) ?>" style="color:#0284c7; font-weight:700; text-decoration:none;">
            <i class="fa-solid fa-clipboard-check"></i> View Full Inspection &amp; Damage Reports &rarr;
        </a>
    </div>

    <div class="ret-main-card" id="returnRecordSlip">
        <div class="ret-dark-header">
            <div class="ret-header-icon-box"><i class="fa-solid fa-square-check"></i></div>
            <div class="ret-header-titles">
                <span class="ret-header-kicker">AUDIT DOCUMENT</span>
                <h2 class="ret-header-title">Official Check-In Record</h2>
            </div>
        </div>

        <div class="ret-card-body">
            <div class="ret-info-row">
                <div class="ret-info-left">
                    <h1>Record Vehicle Return</h1>
                    <span class="ret-rent-id-tag">RENT ID: <?= e($b['reference_code']) ?></span>
                </div>
                <div class="ret-info-right">
                    <div class="ret-facility-lbl">RETURN HUB FACILITY</div>
                    <div class="ret-facility-val"><?= e($b['return_location'] ?: $b['pickup_location']) ?></div>
                    <div class="ret-issued-date">Date Issued: <b><?= date('M d, Y', strtotime($returnedAt)) ?></b></div>
                </div>
            </div>

            <div class="ret-grid-4">
                <div class="ret-meta-box">
                    <span class="ret-meta-lbl">VEHICLE NAME</span>
                    <span class="ret-meta-val"><i class="fa-solid fa-car"></i> <?= e(($b['brand'] ?: $b['make']) . ' ' . $b['model']) ?></span>
                </div>
                <div class="ret-meta-box">
                    <span class="ret-meta-lbl">CUSTOMER NAME</span>
                    <span class="ret-meta-val"><i class="fa-solid fa-user"></i> <?= e($customerFullName) ?></span>
                </div>
                <div class="ret-meta-box">
                    <span class="ret-meta-lbl">RETURN STATUS</span>
                    <span class="ret-meta-val green">
                        <i class="fa-solid fa-circle" style="font-size:7px;"></i>
                        <?= e(status_label($b['status'])) ?>
                    </span>
                </div>
                <div class="ret-meta-box">
                    <span class="ret-meta-lbl">INSPECTION FACILITY</span>
                    <span class="ret-meta-val"><i class="fa-solid fa-id-badge"></i> DriveSphere Fleet Ops</span>
                </div>
            </div>

            <div class="ret-vehicle-pod">
                <div class="ret-vehicle-img-wrap">
                    <img src="<?= e(vehicle_image_url($b['image_path'] ?: $b['image_url'])) ?>"
                         alt="<?= e($b['make'] . ' ' . $b['model']) ?>"
                         class="ret-vehicle-img">
                    <div class="ret-plate-badge">PLATE: <?= e($b['plate_number']) ?> &bull; PH</div>
                </div>

                <div class="ret-vehicle-details">
                    <div class="ret-vehicle-topline">
                        <span class="ret-vehicle-name"><?= (int)($b['year'] ?: 2024) ?> <?= e($b['model']) ?></span>
                        <span class="ret-vehicle-class">Class: <?= e($b['category'] ?: 'Fleet') ?></span>
                    </div>
                    <div class="ret-vehicle-sub">
                        <?= e($exteriorColor) ?> &bull; <?= e($b['fuel_type']) ?> &bull; <?= e($b['transmission']) ?>
                    </div>
                    <div class="ret-specs-row">
                        <div class="ret-spec-pill">
                            Fuel Level In: <b><?= e($b['fuel_level'] ?: 'Recorded at Hub') ?></b>
                        </div>
                        <div class="ret-spec-pill">
                            Damage Assessed: <b style="color:<?= (float)($b['damage_charge'] ?? 0) > 0 ? '#dc2626' : '#16a34a' ?>;"><?= money($b['damage_charge'] ?? 0) ?></b>
                        </div>
                    </div>
                </div>
            </div>

            <div class="ret-section-title">
                <i class="fa-solid fa-chart-simple"></i>
                <span>Return Metrics &amp; Operational Log</span>
            </div>

            <div class="ret-metrics-grid">
                <div class="ret-metric-card">
                    <span class="ret-metric-lbl">RETURN DATE</span>
                    <div>
                        <div class="ret-metric-val"><?= date('M d, Y', strtotime($returnedAt)) ?></div>
                        <div class="ret-metric-sub"><?= date('h:i A', strtotime($returnedAt)) ?> (PHT)</div>
                    </div>
                    <div class="ret-metric-footer blue"><i class="fa-solid fa-rotate-left"></i> Turn-In Logged</div>
                </div>

                <div class="ret-metric-card">
                    <span class="ret-metric-lbl">PICKUP DATE</span>
                    <div>
                        <div class="ret-metric-val"><?= date('M d, Y', strtotime($pickupAt)) ?></div>
                        <div class="ret-metric-sub"><?= date('h:i A', strtotime($pickupAt)) ?> (PHT)</div>
                    </div>
                    <div class="ret-metric-footer gray"><i class="fa-regular fa-clock"></i> Duration: <?= $days ?> Day<?= $days === 1 ? '' : 's' ?></div>
                </div>

                <div class="ret-metric-card">
                    <span class="ret-metric-lbl">ODOMETER IN</span>
                    <div>
                        <div class="ret-metric-val"><?= $odoIn > 0 ? number_format($odoIn) : '—' ?> <span style="font-size:13px;font-weight:600;color:#64748b;">km</span></div>
                        <div class="ret-metric-sub">Out: <?= $odoOut > 0 ? number_format($odoOut) . ' km' : '—' ?> &bull; Traveled: <?= number_format($traveledKm) ?> km</div>
                    </div>
                    <div class="ret-metric-footer blue"><i class="fa-solid fa-gauge-high"></i> Verified Odometer</div>
                </div>

                <div class="ret-metric-card">
                    <span class="ret-metric-lbl">OVERLAP TIMELINE</span>
                    <div>
                        <div class="ret-metric-val <?= $overlapDays > 0 ? '' : 'green' ?>" style="<?= $overlapDays > 0 ? 'color:#dc2626;' : '' ?>"><?= $overlapDays ?> Day<?= $overlapDays === 1 ? '' : 's' ?></div>
                        <div class="ret-metric-sub"><?= $overlapDays > 0 ? 'Returned past scheduled return date.' : 'On-time return within scheduled window.' ?></div>
                    </div>
                    <div class="ret-metric-footer <?= $overlapDays > 0 ? '' : 'green' ?>" style="<?= $overlapDays > 0 ? 'color:#dc2626;' : '' ?>">
                        <i class="fa-solid <?= $overlapDays > 0 ? 'fa-clock' : 'fa-circle-check' ?>"></i>
                        <?= $overlapDays > 0 ? 'Late Return Logged' : 'On-Time Return' ?>
                    </div>
                </div>
            </div>

            <div class="ret-audit-bar-card">
                <div class="ret-audit-left">
                    <div class="ret-audit-icon-box"><i class="fa-solid fa-route"></i></div>
                    <div>
                        <div class="ret-audit-title">Trip Distance Summary</div>
                        <div class="ret-audit-sub"><?= e($b['pickup_location']) ?> &rarr; <?= e($b['return_location']) ?></div>
                    </div>
                </div>
                <div class="ret-audit-right">
                    <div class="ret-audit-labels">
                        <span>Traveled: <?= number_format($traveledKm) ?> km</span>
                        <span><?= $capPercent ?>% of <?= $capKm ?> km</span>
                    </div>
                    <div class="ret-progress-track">
                        <div class="ret-progress-fill" style="width: <?= $capPercent ?>%;"></div>
                    </div>
                </div>
            </div>

            <div class="ret-audit-completed-card" id="conditionCard">
                <div class="ret-compl-left">
                    <div class="ret-compl-icon-box"><i class="fa-solid fa-shield-halved"></i></div>
                    <div class="ret-compl-content">
                        <span class="ret-incident-badge <?= $hasIncident ? 'badge-incident' : 'badge-clean' ?>">
                            <?= $hasIncident ? 'INCIDENT LOGGED' : 'NO DAMAGE REPORTED' ?>
                        </span>
                        <h3 class="ret-compl-title">Vehicle Inspection &amp; Condition Audit Completed</h3>
                        <p class="ret-compl-desc"><?= e($incidentText) ?></p>
                    </div>
                </div>
                <div>
                    <a href="<?= $C ?>charges.php?ref=<?= urlencode($b['reference_code']) ?>" class="btn-ret-charges">
                        Proceed to Damage Overview &amp; Final Charges &rarr;
                    </a>
                </div>
            </div>

            <div class="ret-bottom-bar noprint">
                <div class="ret-telematics-info">
                    <div class="ret-telematics-icon"><i class="fa-solid fa-microchip"></i></div>
                    <div>
                        <div class="ret-telematics-title">DriveSphere Check-In Audit Record</div>
                        <div class="ret-telematics-sub">
                            <?= $isConfirmedByCustomer
                                ? 'Confirmed by customer on ' . date('M j, Y · g:i A', strtotime($b['customer_return_confirmed_at']))
                                : 'Confirm this return record to save your acknowledgment and view final charges.' ?>
                        </div>
                    </div>
                </div>
                <div class="ret-actions-wrap">
                    <button type="button" class="btn-ret-action btn-ret-pdf" id="btnDownloadSlip" onclick="downloadReturnRecordPDF();">
                        <i class="fa-solid fa-file-arrow-down"></i> Download PDF Slip
                    </button>
                    <?php if ($isConfirmedByCustomer): ?>
                        <a href="<?= $C ?>charges.php?ref=<?= urlencode($b['reference_code']) ?>" class="btn-ret-action btn-ret-confirm" style="text-decoration:none; background:#dcfce7; color:#15803d; border-color:#86efac;">
                            <i class="fa-solid fa-check-double"></i> Confirmed &middot; View Final Charges &rarr;
                        </a>
                    <?php else: ?>
                        <form method="post" style="margin:0;">
                            <?= csrf_field() ?>
                            <input type="hidden" name="ref" value="<?= e($b['reference_code']) ?>">
                            <input type="hidden" name="confirm_return" value="1">
                            <button type="submit" class="btn-ret-action btn-ret-confirm" id="btnConfirmSlip">
                                <i class="fa-solid fa-circle-check"></i> Confirm Return Record
                            </button>
                        </form>
                    <?php endif; ?>
                </div>
            </div>
        </div>

        <div class="ret-card-footer">
            <div>Customer: <b><?= e($initials) ?></b><?= $isConfirmedByCustomer ? ' (Confirmed)' : '' ?></div>
            <div>Ref: <b><?= e($b['reference_code']) ?></b></div>
        </div>
    </div>
</div>

<script src="<?= BASE_URL ?>js/html2pdf.bundle.min.js"></script>
<script>
function downloadReturnRecordPDF() {
    const card = document.getElementById('returnRecordSlip');
    const btn = document.getElementById('btnDownloadSlip');
    const refCode = '<?= e($b['reference_code']) ?>';

    if (typeof html2pdf === 'undefined' || !card) {
        window.print();
        return;
    }

    const originalText = btn.innerHTML;
    btn.innerHTML = '<i class="fa-solid fa-spinner fa-spin"></i> Generating PDF...';
    btn.disabled = true;
    document.body.classList.add('rcpt-exporting-pdf');

    html2pdf().set({
        margin: [6, 6, 6, 6],
        filename: 'DriveSphere_Return_Record_' + refCode + '.pdf',
        image: { type: 'jpeg', quality: 0.98 },
        html2canvas: { scale: 2, useCORS: true, logging: false, scrollY: 0 },
        jsPDF: { unit: 'mm', format: 'a4', orientation: 'portrait' }
    }).from(card).save()
        .then(function() {
            document.body.classList.remove('rcpt-exporting-pdf');
            btn.innerHTML = originalText;
            btn.disabled = false;
        })
        .catch(function() {
            document.body.classList.remove('rcpt-exporting-pdf');
            btn.innerHTML = originalText;
            btn.disabled = false;
            window.print();
        });
}
</script>

<?php require __DIR__ . '/../includes/customer_footer.php'; ?>
