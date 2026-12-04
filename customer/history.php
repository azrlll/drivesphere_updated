<?php
$pageTitle = 'My Bookings & Rental History';
$nav = 'history';
require_once __DIR__ . '/../includes/customer_header.php';

// Fetch customer's own reservations from database (no fake fallback records)
$st = $pdo->prepare("SELECT r.*, v.brand, v.make, v.model, v.plate_number, v.image_path, v.image_url, v.category, v.transmission, v.fuel_type, v.seats, c.name as category_name
                     FROM reservations r
                     JOIN vehicles v ON r.vehicle_id = v.id
                     LEFT JOIN categories c ON v.category_id = c.id
                     WHERE r.user_id = ? ORDER BY r.created_at DESC, r.id DESC");
$st->execute([$me['id']]);
$dbRows = $st->fetchAll(PDO::FETCH_ASSOC);

// Track which completed reservations the customer has already reviewed
$reviewedResIds = [];
try {
    $stRev = $pdo->prepare("SELECT reservation_id FROM reviews WHERE user_id = ? AND reservation_id IS NOT NULL");
    $stRev->execute([$me['id']]);
    foreach ($stRev->fetchAll(PDO::FETCH_COLUMN) as $rid) {
        $reviewedResIds[(int)$rid] = true;
    }
} catch (Throwable $e) {}

$historyList = [];
foreach ($dbRows as $r) {
    $fullName = ($r['brand'] ?: $r['make']) . ' ' . $r['model'];
    $img = vehicle_image_url($r['image_path'] ?: $r['image_url'], $fullName);
    $statusType = $r['status'];
    $statusPill = match($statusType) {
        'pending'   => 'Pending Approval',
        'en_route'  => 'En Route',
        'reserved'  => 'Reserved',
        'completed' => 'Completed / Settled',
        'returned'  => 'Returned',
        'rejected'  => 'Rejected',
        'cancelled' => 'Cancelled',
        default     => ucfirst($statusType)
    };
    $statusPillStyle = match($statusType) {
        'pending'   => 'background:#fef3c7; color:#b45309;',
        'en_route', 'reserved' => 'background:#eff6ff; color:#2563eb;',
        'completed' => 'background:#ecfdf5; color:#15803d;',
        'returned'  => 'background:#f1f5f9; color:#475569;',
        'rejected'  => 'background:#fef2f2; color:#dc2626;',
        'cancelled' => 'background:#f1f5f9; color:#64748b;',
        default     => 'background:#eff6ff; color:#2563eb;'
    };
    $statusSub = match($statusType) {
        'pending'   => '&bull; Awaiting Admin Confirmation',
        'en_route'  => '&bull; Live Dispatch',
        'reserved'  => '&bull; Confirmed Booking',
        'completed' => '&bull; Settlement Complete',
        'returned'  => '&bull; Inspection Logged',
        'rejected'  => '&bull; Booking Declined',
        'cancelled' => '&bull; Cancelled by Customer',
        default     => '&bull; Fleet Verified'
    };
    $btnClass = match($statusType) {
        'en_route'  => 'btn-hist-navy',
        'reserved'  => 'btn-hist-blue',
        default     => 'btn-hist-light'
    };
    $btnLabel = match($statusType) {
        'en_route'  => 'View Approved Receipt &rarr;',
        'reserved'  => 'View Reserved Receipt &rarr;',
        'completed', 'returned' => 'View Return &amp; Damage Record &rarr;',
        default     => 'View Receipt &rarr;'
    };
    $btnUrl = in_array($statusType, ['completed', 'returned'], true)
        ? $C . 'return_record.php?ref=' . urlencode($r['reference_code'])
        : $C . 'receipt.php?ref=' . urlencode($r['reference_code']);

    $displayAmount = ($statusType === 'completed' && $r['final_total'] !== null && $r['final_total'] !== '')
        ? (float)$r['final_total']
        : (float)$r['total_price'];

    $historyList[] = [
        'ref'                => $r['reference_code'],
        'code'               => '#' . $r['reference_code'],
        'vehicle_id'         => (int)$r['vehicle_id'],
        'name'               => $fullName,
        'image'              => $img,
        'badge'              => strtoupper($r['category'] ?: ($r['category_name'] ?: 'Fleet')),
        'status_type'        => $statusType,
        'can_cancel'         => in_array($statusType, ['pending', 'reserved'], true),
        'can_review'         => ($statusType === 'completed' && !isset($reviewedResIds[(int)$r['id']])),
        'has_reviewed'       => ($statusType === 'completed' && isset($reviewedResIds[(int)$r['id']])),
        'status_pill'        => $statusPill,
        'status_pill_style'  => $statusPillStyle,
        'status_sub'         => $statusSub,
        'rejection_reason'   => $r['rejection_reason'] ?? '',
        'spec'               => 'Plate # ' . $r['plate_number'] . ' &bull; ' . service_type_short_label($r['service_type'] ?? 'self_drive') . ' &bull; ' . driving_location_short_label($r['driving_location'] ?? 'city') . ' &bull; ' . get_toll_policy_meta($r['toll_responsibility'] ?? 'renter_pays')['short'],
        'dates'              => date('M d, Y', strtotime($r['pickup_date'])) . ' &ndash; ' . date('M d, Y', strtotime($r['return_date'])),
        'price_label'        => ($statusType === 'completed') ? 'Settled Amount' : 'Total Booking',
        'price'              => number_format($displayAmount, 2),
        'btn_class'          => $btnClass,
        'btn_label'          => $btnLabel,
        'btn_url'            => $btnUrl,
        'is_active_telemetry'=> ($statusType === 'en_route'),
        'bottom_left'        => ($statusType === 'rejected')
            ? '<i class="fa-solid fa-circle-exclamation" style="color:#dc2626"></i> Decline Reason: <b style="color:#dc2626">' . e($r['rejection_reason'] ?: 'Vehicle unavailable or schedule constraint.') . '</b>'
            : (($statusType === 'en_route')
                ? '<i class="fa-solid fa-location-arrow" style="color:#0284c7"></i> Active Dispatch: <b style="color:#0284c7">' . e($r['pickup_location']) . ' (En Route)</b>'
                : '<i class="fa-solid fa-location-dot" style="color:#0284c7"></i> Pick-up Hub: ' . e($r['pickup_location'])),
        'bottom_right'       => 'Booking ID: #' . e($r['reference_code'])
    ];
}

$totalRecordsCount = count($historyList);
$perPage = 5;
$page = max(1, (int)($_GET['p'] ?? 1));
$totalPages = max(1, (int)ceil($totalRecordsCount / $perPage));
if ($page > $totalPages) $page = $totalPages;
$offset = ($page - 1) * $perPage;
$paginatedHistory = array_slice($historyList, $offset, $perPage);
?>

<div class="hist-container">
    <div class="settings-top-bar" style="margin-bottom: 8px;">
        <a href="<?= $C ?>dashboard.php" class="settings-back-link">
            <i class="fa-solid fa-arrow-left"></i> Back to Dashboard
        </a>
    </div>

    <div class="hist-telemetry-tag">
        BOOKING RECORDS &bull; DriveSphere Customer Portal
    </div>
    <div class="hist-header-row">
        <div>
            <h1 class="hist-heading">Rental History</h1>
            <p class="hist-sub">Track your pending requests, active reservations, en route vehicles, and completed rentals.</p>
        </div>

        <div class="hist-stats-card">
            <div class="hist-stats-icon">
                <i class="fa-regular fa-id-card"></i>
            </div>
            <div>
                <div class="hist-stats-num"><?= $totalRecordsCount ?> Record<?= $totalRecordsCount === 1 ? '' : 's' ?></div>
                <div class="hist-stats-sub"><?= $totalPages ?> Page<?= $totalPages > 1 ? 's' : '' ?> &bull; Your Account</div>
            </div>
        </div>
    </div>

    <div class="hist-split-layout">
        <div class="hist-cards-col">
            <?php if (empty($paginatedHistory)): ?>
                <div class="hist-card" style="padding: 44px 24px; text-align: center;">
                    <i class="fa-solid fa-car-side" style="font-size: 38px; color: #94a3b8; margin-bottom: 12px;"></i>
                    <h3 style="margin: 0 0 6px; font-size: 18px; color: #0f172a;">No rental bookings yet</h3>
                    <p style="margin: 0 0 18px; font-size: 13.5px; color: #64748b;">Browse our available fleet to submit your first reservation.</p>
                    <a href="<?= $C ?>browse.php" class="btn-hist-action btn-hist-blue" style="display:inline-flex; padding: 10px 20px;">
                        Browse Available Vehicles &rarr;
                    </a>
                </div>
            <?php else: ?>
                <?php foreach ($paginatedHistory as $h): ?>
                    <div class="hist-card <?= $h['is_active_telemetry'] ? 'active-telemetry' : '' ?>">
                        <div class="hist-card-main">
                            <div class="hist-media">
                                <img src="<?= e($h['image']) ?>" alt="<?= e($h['name']) ?>" class="hist-media-img">
                                <span class="hist-media-tag"><?= e($h['badge']) ?></span>
                            </div>

                            <div class="hist-body">
                                <div class="hist-status-line">
                                    <span class="hist-status-pill" style="<?= $h['status_pill_style'] ?>">
                                        <span class="hist-status-dot"></span> <?= e($h['status_pill']) ?>
                                    </span>
                                    <span class="hist-status-sub"><?= $h['status_sub'] ?></span>
                                </div>
                                <h3 class="hist-card-title"><?= e($h['name']) ?></h3>
                                <div class="hist-card-spec"><?= $h['spec'] ?></div>
                                <div class="hist-card-dates">
                                    <i class="fa-regular fa-calendar"></i> <?= $h['dates'] ?>
                                </div>
                                <?php if (!empty($h['rejection_reason'])): ?>
                                    <div style="margin-top: 6px; font-size: 11.5px; color: #dc2626; background: #fef2f2; border: 1px solid #fecaca; border-radius: 6px; padding: 4px 8px;">
                                        <strong>Decline Reason:</strong> <?= e($h['rejection_reason']) ?>
                                    </div>
                                <?php endif; ?>
                            </div>

                            <div class="hist-pricing-box">
                                <div class="hist-price-lbl"><?= e($h['price_label']) ?></div>
                                <div class="hist-price-val">&#8369;<?= e($h['price']) ?></div>
                                <div style="display:flex; flex-direction:column; gap:6px; width:100%;">
                                    <a href="<?= e($h['btn_url']) ?>" class="btn-hist-action <?= e($h['btn_class']) ?>">
                                        <?= $h['btn_label'] ?>
                                    </a>
                                    <?php if (is_confirmed_booking_status($h['status_type'])): ?>
                                        <a href="<?= $C ?>contract.php?ref=<?= urlencode($h['ref']) ?>" class="btn-hist-action btn-hist-light" style="width:100%; justify-content:center; text-decoration:none;">
                                            <i class="fa-solid fa-file-contract"></i> Rental Contract
                                        </a>
                                        <a href="<?= $C ?>inspection.php?ref=<?= urlencode($h['ref']) ?>" class="btn-hist-action btn-hist-light" style="width:100%; justify-content:center; text-decoration:none;">
                                            <i class="fa-solid fa-clipboard-check"></i> Inspections &amp; Damage
                                        </a>
                                    <?php endif; ?>
                                    <?php if ($h['can_review']): ?>
                                        <a href="<?= $C ?>vehicle.php?id=<?= (int)$h['vehicle_id'] ?>#vehicleReviews" class="btn-hist-action" style="width:100%; justify-content:center; background:#f59e0b; color:#ffffff !important; border:1px solid #d97706;">
                                            <i class="fa-solid fa-star"></i> Rate Vehicle
                                        </a>
                                    <?php elseif ($h['has_reviewed']): ?>
                                        <a href="<?= $C ?>vehicle.php?id=<?= (int)$h['vehicle_id'] ?>#vehicleReviews" class="btn-hist-action" style="width:100%; justify-content:center; background:#ecfdf5; color:#15803d !important; border:1px solid #bbf7d0;">
                                            <i class="fa-solid fa-circle-check"></i> Reviewed
                                        </a>
                                    <?php endif; ?>
                                    <?php if ($h['can_cancel']): ?>
                                        <form method="post" action="<?= BASE_URL ?>actions/cancel_request.php" data-confirm="Cancel booking <?= e($h['ref']) ?>? This action cannot be undone." style="margin:0; width:100%;">
                                            <?= csrf_field() ?>
                                            <input type="hidden" name="ref" value="<?= e($h['ref']) ?>">
                                            <button type="submit" class="btn-hist-action btn-cancel-booking" style="width:100%; justify-content:center; cursor:pointer;">
                                                <i class="fa-solid fa-xmark"></i> Cancel Booking
                                            </button>
                                        </form>
                                    <?php endif; ?>
                                </div>
                            </div>
                        </div>

                        <div class="hist-bottom-bar">
                            <div class="hist-bottom-left"><?= $h['bottom_left'] ?></div>
                            <div class="hist-bottom-right"><?= e($h['bottom_right']) ?></div>
                        </div>
                    </div>
                <?php endforeach; ?>
            <?php endif; ?>

            <?php if ($totalPages > 1): ?>
                <div class="manage-pagination-bar" style="margin-top: 20px; display: flex; align-items: center; justify-content: space-between; background: #fff; padding: 12px 18px; border-radius: 10px; border: 1px solid #e2e8f0;">
                    <div style="font-size: 13px; color: #64748b;">
                        Showing page <b><?= $page ?></b> of <b><?= $totalPages ?></b> (<?= $totalRecordsCount ?> total bookings)
                    </div>
                    <div style="display: flex; gap: 6px;">
                        <?php if ($page > 1): ?>
                            <a href="?p=<?= $page - 1 ?>" class="btn-hist-action btn-hist-light" style="padding: 6px 12px; font-size: 12px;">&larr; Prev</a>
                        <?php endif; ?>
                        <?php for ($i = 1; $i <= $totalPages; $i++): ?>
                            <a href="?p=<?= $i ?>" class="btn-hist-action <?= $i === $page ? 'btn-hist-navy' : 'btn-hist-light' ?>" style="padding: 6px 12px; font-size: 12px;"><?= $i ?></a>
                        <?php endfor; ?>
                        <?php if ($page < $totalPages): ?>
                            <a href="?p=<?= $page + 1 ?>" class="btn-hist-action btn-hist-light" style="padding: 6px 12px; font-size: 12px;">Next &rarr;</a>
                        <?php endif; ?>
                    </div>
                </div>
            <?php endif; ?>
        </div>

        <div class="hist-sidebar-col">
            <div class="hist-side-support">
                <div class="hist-support-icon"><i class="fa-solid fa-headset"></i></div>
                <h3 class="hist-support-title">Need assistance with your booking?</h3>
                <p class="hist-support-desc">Our 24/7 Customer &amp; Dispatch Support Desk is ready to assist with extensions, schedule questions, or support inquiries.</p>
                <a href="tel:+63288883748" class="hist-support-phone"><i class="fa-solid fa-phone"></i> (02) 8888-DRIVE</a>
            </div>
        </div>
    </div>
</div>

<?php require __DIR__ . '/../includes/customer_footer.php'; ?>
