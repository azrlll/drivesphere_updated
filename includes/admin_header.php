<?php
// Admin dashboard layout (top). EVERY admin page includes this file, so every
// admin page checks for an administrator session before showing anything.
require_once __DIR__ . '/functions.php';
require_admin();
if (!headers_sent()) {
    header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');
    header('Pragma: no-cache');
}
$pdo = getDBConnection();
$unread = (int)$pdo->query("SELECT COUNT(*) FROM notifications WHERE audience='admin' AND is_read=0 AND (type IS NULL OR type != 'inquiry') AND LOWER(title) NOT LIKE '%inquiry%'")->fetchColumn();
$pendingNavCount = (int)$pdo->query("SELECT COUNT(*) FROM reservations WHERE status='pending'")->fetchColumn();
$maintNavCount = (int)$pdo->query("SELECT COUNT(*) FROM vehicles WHERE status='maintenance'")->fetchColumn();
$merchant = $pdo->query("SELECT * FROM merchant_profile WHERE id=1")->fetch() ?: ['merchant_name' => 'DriveSphere Mobility'];
$nav = $nav ?? '';
$A = BASE_URL . 'admin/';
?><!DOCTYPE html>
<html lang="en"><head>
<meta charset="UTF-8"><meta name="viewport" content="width=device-width, initial-scale=1.0">
<meta name="robots" content="noindex,nofollow">
<title><?= e($pageTitle ?? 'Admin') ?> - DriveSphere Admin</title>
<link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.4.0/css/all.min.css">
<link href="https://fonts.googleapis.com/css2?family=Inter:wght@400;500;600;700;800&display=swap" rel="stylesheet">
<link rel="stylesheet" href="<?= BASE_URL ?>css/portal.css?v=<?= filemtime(__DIR__ . '/../css/portal.css') ?>">
</head>
<body class="portal">
<header class="p-nav"><div class="p-wrap">
  <a class="p-brand" href="<?= $A ?>dashboard.php"><img src="<?= BASE_URL ?>images/DriveSphere_logo.jpg" alt="DriveSphere"><span><b>DriveSphere</b><small>Admin / Fleet Portal</small></span></a>
  <button class="p-burger" id="burger" aria-label="Menu" type="button"><i class="fa-solid fa-bars"></i></button>
  <nav class="p-links" id="navLinks">
    <a href="<?= $A ?>dashboard.php" class="<?= $nav === 'dashboard' ? 'active' : '' ?>"><i class="fa-solid fa-gauge-high" style="font-size:11.5px;"></i> Dashboard</a>
    <a href="<?= $A ?>manage.php" class="<?= $nav === 'manage' ? 'active' : '' ?>"><i class="fa-solid fa-car" style="font-size:11.5px;"></i> Vehicles</a>
    <a href="<?= $A ?>rentals.php" class="<?= $nav === 'rentals' ? 'active' : '' ?>"><i class="fa-solid fa-calendar-check" style="font-size:11.5px;"></i> Bookings</a>
    <a href="<?= $A ?>requests.php" class="<?= $nav === 'requests' ? 'active' : '' ?>"><i class="fa-solid fa-inbox" style="font-size:11.5px;"></i> Requests<?php if ($pendingNavCount > 0): ?><span class="nav-pill-count nav-pill-warn"><?= $pendingNavCount ?></span><?php endif; ?></a>
    <a href="<?= $A ?>customers.php" class="<?= $nav === 'customers' ? 'active' : '' ?>"><i class="fa-solid fa-users" style="font-size:11.5px;"></i> Customers</a>
    <a href="<?= $A ?>maintenance.php" class="<?= $nav === 'maintenance' ? 'active' : '' ?>"><i class="fa-solid fa-wrench" style="font-size:11.5px;"></i> Maintenance<?php if ($maintNavCount > 0): ?><span class="nav-pill-count"><?= $maintNavCount ?></span><?php endif; ?></a>
    <a href="<?= $A ?>merchant.php" class="<?= ($nav === 'reports' || $nav === 'merchant') ? 'active' : '' ?>"><i class="fa-solid fa-chart-column" style="font-size:11.5px;"></i> Reports</a>
  </nav>
  <div class="p-acc">
    <button class="p-acc-btn p-acc-enterprise-btn" id="accBtn" type="button">
      <span class="av"><i class="fa-solid fa-user" style="font-size:12px;color:#0d1b2e;"></i></span>
      <span class="p-acc-text-wrap">
        <span class="p-acc-name"><?= e(!empty($merchant['merchant_name']) ? $merchant['merchant_name'] : 'Merchant') ?> <i class="fa-solid fa-chevron-down" style="font-size:9px;margin-left:2px;opacity:0.8;"></i></span>
        <span class="p-acc-sub"><?= e(!empty($merchant['contact_name']) ? $merchant['contact_name'] : 'Administrator') ?></span>
      </span>
      <?php if ($unread > 0): ?>
        <span class="p-acc-notif-badge" aria-label="<?= $unread ?> unread notification<?= $unread === 1 ? '' : 's' ?>"><?= $unread > 99 ? '99+' : $unread ?></span>
      <?php endif; ?>
    </button>
    <div class="p-menu" id="accMenu">
      <div class="who"><b><?= e(!empty($merchant['merchant_name']) ? $merchant['merchant_name'] : 'Merchant') ?></b><span><?= e(!empty($merchant['contact_name']) ? $merchant['contact_name'] : 'Contact Person') ?> &middot; <?= e(!empty($merchant['email']) ? $merchant['email'] : admin_user_email()) ?></span></div>
      <a href="<?= $A ?>verifications.php"><span><i class="fa-solid fa-id-card-clip"></i> Renter Verifications</span></a>
      <a href="<?= $A ?>inspections.php"><span><i class="fa-solid fa-clipboard-check"></i> Inspections &amp; Damage</span></a>
      <a href="<?= $A ?>terms.php"><span><i class="fa-solid fa-file-contract"></i> Terms &amp; Conditions</span></a>
      <a href="<?= $A ?>notifications.php"><span><i class="fa-solid fa-bell"></i> Notifications</span><?php if ($unread): ?><span class="dot"><?= $unread ?></span><?php endif; ?></a>
      <a href="<?= $A ?>settings.php"><span><i class="fa-solid fa-gear"></i> Account &amp; Policy Settings</span></a>
      <a href="<?= $A ?>help.php"><span><i class="fa-solid fa-circle-question"></i> Help &amp; Support</span></a>
      <a class="out" href="<?= BASE_URL ?>admin/logout.php"><span><i class="fa-solid fa-right-from-bracket"></i> Log Out</span></a>
    </div>
  </div>
</div></header>
<main class="p-main"><div class="p-wrap">
<?php flash_show(); ?>
