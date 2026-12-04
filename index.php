<?php 
require_once __DIR__ . '/includes/functions.php'; 
$pdo = getDBConnection();
?>
<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<title>DriveSphere - Premier Philippine Vehicle Rental &amp; Fleet Network</title>

<!-- FontAwesome Icons -->
<link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.4.0/css/all.min.css">

<!-- Google Fonts (Inter) -->
<link rel="preconnect" href="https://fonts.googleapis.com">
<link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
<link href="https://fonts.googleapis.com/css2?family=Inter:wght@400;500;600;700;800&display=swap" rel="stylesheet">

<!-- Global Stylesheet -->
<link rel="stylesheet" href="css/global.css?v=<?= filemtime(__DIR__ . '/css/global.css') ?>">
</head>
<body>

<!-- Header (Navbar matching SCREEN P01 & Public_Dropdown.png) -->
<?php include __DIR__ . '/includes/header.php'; ?>

<!-- ==========================================================================
    HERO SECTION
    ========================================================================== -->
<section class="hero">
<div class="container hero-container">
    
    <!-- Left Hero Text Content -->
    <div class="hero-content">
        <h1>Reliable Vehicle Rentals Across the Philippines</h1>
        <p>Choose Self-Drive or With-Driver vehicles for City or Out-of-Town trips with clear upfront pricing, documented vehicle inspections, and an official Rental Contract for every confirmed booking.</p>
        <div class="hero-buttons">
            <a href="rental.php" class="btn btn-primary btn-large">
                Browse Available Vehicles <i class="fa-solid fa-arrow-right"></i>
            </a>
            <a href="terms.php" class="btn btn-outline btn-large">
                <i class="fa-solid fa-file-contract" style="margin-right: 6px;"></i> Rental Terms
            </a>
        </div>
    </div>

    <!-- Right Quick Reservation Widget (matching SCREEN P01) -->
    <div class="hero-widget">
        <div class="widget-header">
            <h2>Quick Reserve</h2>
        </div>

        <form id="reserveForm" class="reservation-form" method="get" action="rental.php">
            <div class="form-group">
                <label>PICK-UP LOCATION</label>
                <div class="input-with-icon">
                    <i class="fa-solid fa-location-dot"></i>
                    <select name="pickup_location" required>
                        <option value="all" selected>All Philippine Hub Locations</option>
                        <?php foreach (get_all_branches($pdo, true, true) as $hb): ?>
                            <option value="<?= e($hb['code']) ?>"><?= e($hb['name']) ?> (<?= e($hb['city']) ?>)</option>
                        <?php endforeach; ?>
                    </select>
                </div>
            </div>

            <div class="form-row">
                <div class="form-group">
                    <label>TRIP WINDOW</label>
                    <div class="input-with-icon">
                        <i class="fa-regular fa-calendar"></i>
                        <select name="trip_window">
                            <option value="1day">Same-Day / 1 Day</option>
                            <option value="weekend">Weekend Getaway (2 Days)</option>
                            <option value="3days" selected>3 Days (Fri–Sun)</option>
                            <option value="1week">1 Week (7 Days)</option>
                        </select>
                    </div>
                </div>
                <div class="form-group">
                    <label>CATEGORY</label>
                    <div class="input-with-icon">
                        <i class="fa-solid fa-sliders"></i>
                        <select name="category">
                            <option value="all" selected>All Types</option>
                            <?php foreach ($pdo->query("SELECT slug, name FROM categories ORDER BY id")->fetchAll(PDO::FETCH_ASSOC) as $hc): ?>
                                <option value="<?= e($hc['slug']) ?>"><?= e($hc['name']) ?></option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                </div>
            </div>

            <button type="submit" class="btn btn-primary full-width">
                Search Availability <i class="fa-solid fa-magnifying-glass"></i>
            </button>
        </form>
    </div>

</div>
</section>

<!-- ==========================================================================
    FEATURES BAR (matching SCREEN P01)
    ========================================================================== -->
<section class="features-bar">
<div class="container features-container">
    
    <div class="feature-item">
        <div class="feature-icon"><i class="fa-solid fa-clipboard-check"></i></div>
        <div class="feature-text">
            <h4>Documented Inspections</h4>
            <p>Before-release &amp; return checks</p>
        </div>
    </div>

    <div class="feature-item">
        <div class="feature-icon"><i class="fa-solid fa-id-card-clip"></i></div>
        <div class="feature-text">
            <h4>Verified Renters</h4>
            <p>Protected document screening</p>
        </div>
    </div>

    <div class="feature-item">
        <div class="feature-icon"><i class="fa-solid fa-money-bill-wave"></i></div>
        <div class="feature-text">
            <h4>Transparent Pricing</h4>
            <p>Self-Drive, With-Driver &amp; toll clarity</p>
        </div>
    </div>

    <div class="feature-item">
        <div class="feature-icon"><i class="fa-solid fa-file-contract"></i></div>
        <div class="feature-text">
            <h4>Official Rental Contract</h4>
            <p>Issued on every confirmed booking</p>
        </div>
    </div>

</div>
</section>

<!-- ==========================================================================
    HOW RENTING WORKS (3 SIMPLE STEPS FOR FIRST-TIME RENTERS)
    ========================================================================== -->
<section class="ds-how-section">
<div class="container">
    <div class="ds-how-header">
        <span class="badge-text-blue"><i class="fa-solid fa-route" style="margin-right:5px;"></i> SIMPLE 3-STEP BOOKING</span>
        <h2>How DriveSphere Works</h2>
        <p>Everything you need to reserve a vehicle is clear before you confirm.</p>
    </div>
    <div class="ds-how-grid">
        <div class="ds-how-card">
            <span class="ds-how-num">1</span>
            <h3>Choose Your Vehicle &amp; Trip Type</h3>
            <p>Browse available sedans, SUVs, MPVs, and vans. Select Self-Drive or With-Driver, City or Out-of-Town driving, and review the full price and toll breakdown upfront.</p>
        </div>
        <div class="ds-how-card">
            <span class="ds-how-num">2</span>
            <h3>Verify Your Account &amp; Submit Request</h3>
            <p>Upload your required ID and license once in your protected Verification portal, review the Terms and Conditions, and submit your reservation request.</p>
        </div>
        <div class="ds-how-card">
            <span class="ds-how-num">3</span>
            <h3>Admin Confirmation &amp; Handover</h3>
            <p>Fleet Command reviews and confirms your booking, automatically issuing your Rental Contract and recording a Before-Release Inspection at pickup.</p>
        </div>
    </div>
</div>
</section>

<!-- ==========================================================================
    FEATURED RENTAL CARS CATALOG (matching SCREEN P01)
    ========================================================================== -->
<section class="fleet-section">
<div class="container">
    
    <!-- Section Header -->
    <div class="section-header">
        <div class="header-text">
            <span class="badge-text-blue"><i class="fa-solid fa-circle" style="font-size:7px;margin-right:6px;"></i> AVAILABLE INVENTORY</span>
            <h2>Featured Rental Cars</h2>
            <p>Choose from our most requested well-maintained models, meticulously detailed and road-ready.</p>
        </div>
        <a href="rental.php" class="view-all">
            View Full Catalog <i class="fa-solid fa-arrow-right"></i>
        </a>
    </div>

    <!-- Fleet Grid (6 Vehicles in 2-column layout fetched dynamically from MySQL) -->
    <div class="fleet-grid">
    <?php 
    $featuredSt = $pdo->query("SELECT v.*, c.name AS category_name, b.name AS branch_name, b.city AS branch_city
                               FROM vehicles v 
                               JOIN categories c ON v.category_id = c.id 
                               LEFT JOIN branches b ON v.branch_id = b.id
                               WHERE v.status = 'available' AND v.is_posted = 1 
                               ORDER BY v.id ASC LIMIT 6");
    $homeFeatured = $featuredSt->fetchAll(PDO::FETCH_ASSOC);
    $revMapHome = get_vehicle_review_stats($pdo);
    $bookedIdsHome = get_currently_booked_vehicle_ids($pdo);
    foreach ($homeFeatured as $fv): 
        $fImg = vehicle_image_url($fv['image_path'] ?: $fv['image_url']);
        $fTitle = ($fv['brand'] ?: $fv['make']) . ' ' . $fv['model'];
        $fTag = $fv['category_name'] ?: ($fv['category'] . ' • ' . $fv['year']);
        $fTarget = 'customer/vehicle.php?id=' . (int)$fv['id'];
        $fLoginLink = is_customer() ? BASE_URL . $fTarget : BASE_URL . 'login.php?redirect=' . urlencode($fTarget);
        $revInfo = find_vehicle_review_stat($revMapHome, (int)$fv['id'], $fTitle, $fv['model']);
        $fIsBooked = isset($bookedIdsHome[(int)$fv['id']]);
    ?>
        <div class="fleet-card">
            <a href="<?= e($fLoginLink) ?>" class="card-image-placeholder" title="View details of <?= e($fTitle) ?>">
                <img src="<?= e($fImg) ?>" alt="<?= e($fTitle) ?>" style="width:100%;height:100%;object-fit:cover;object-position:center;display:block;">
                <div class="card-tags">
                    <span class="tag tag-black"><?= e($fTag) ?></span>
                    <span class="tag tag-white">
                        <span class="status-dot" style="background:<?= $fIsBooked ? '#f59e0b' : '#10b981' ?>;"></span>
                        <?= $fIsBooked ? 'Reserved' : 'Available' ?> &middot; <?= e($fv['branch_city'] ?: 'Metro Manila') ?>
                    </span>
                </div>
            </a>
            <div class="card-content">
                <div style="display:flex; justify-content:space-between; align-items:flex-start; gap:8px;">
                    <h3 style="margin:0;"><a href="<?= e($fLoginLink) ?>" style="color:inherit;text-decoration:none;"><?= e($fTitle) ?></a></h3>
                    <?php if ($revInfo && (int)$revInfo['cnt'] > 0): ?>
                        <span style="display:inline-flex;align-items:center;gap:4px;font-size:12px;font-weight:700;color:#b45309;background:#fffbeb;border:1px solid #fde68a;padding:2px 7px;border-radius:999px;white-space:nowrap;">
                            <i class="fa-solid fa-star" style="font-size:10px;color:#f59e0b;"></i> <?= number_format((float)$revInfo['avg_r'], 1) ?> (<?= (int)$revInfo['cnt'] ?>)
                        </span>
                    <?php endif; ?>
                </div>
                <p class="description"><?= e($fv['description']) ?></p>

                <div class="specs-grid">
                    <div class="spec-item">
                        <i class="fa-solid fa-gear"></i>
                        <strong><?= e($fv['transmission']) ?></strong>
                        <span>Transmission</span>
                    </div>
                    <div class="spec-item">
                        <i class="fa-solid fa-gas-pump"></i>
                        <strong><?= e($fv['fuel_type']) ?></strong>
                        <span>Fuel Type</span>
                    </div>
                    <div class="spec-item">
                        <i class="fa-solid fa-users"></i>
                        <strong><?= (int)($fv['seating_capacity'] ?: $fv['seats']) ?> Seats</strong>
                        <span>Capacity</span>
                    </div>
                </div>

                <?php
                    $fvStartRate = get_vehicle_starting_rate($fv);
                    $fvMultiRate = get_vehicle_configured_rate_count($fv) > 1;
                ?>
                <div class="card-footer">
                    <div class="price">
                        <span class="currency-label"><?= $fvMultiRate ? 'STARTING RATE' : 'DAILY RATE' ?></span>
                        <div><strong><?= $fvMultiRate ? 'From ' : '' ?>₱<?= number_format($fvStartRate, 0) ?></strong> <span class="period">/ day</span></div>
                    </div>
                    <a href="<?= e($fLoginLink) ?>" class="btn btn-primary">
                        View Details <i class="fa-solid fa-arrow-right"></i>
                    </a>
                </div>
            </div>
        </div>
    <?php endforeach; ?>
    </div><!-- /.fleet-grid -->

</div>
</section>

<!-- Footer (matching SCREEN P01) -->
<?php include __DIR__ . '/includes/footer.php'; ?>

<!-- Main JavaScript Controller -->
<script src="js/script.js"></script>
</body>
</html>
