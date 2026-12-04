<?php
// Customer dashboard layout (top). Set $pageTitle and $nav before including.
require_once __DIR__ . '/functions.php';
require_customer();
if (!headers_sent()) {
    header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');
    header('Pragma: no-cache');
}
$pdo = getDBConnection();
$customerId = customer_user_id();
$me = null;
if ($customerId > 0) {
    $stMe = $pdo->prepare("SELECT * FROM users WHERE id = ?");
    $stMe->execute([$customerId]);
    $me = $stMe->fetch();
}
if (!$me) {
    logout_customer();
    flash_set('error', 'Please log in to your account to access this page.');
    $current = current_relative_url();
    if ($current !== '' && !str_starts_with($current, 'login.php')) {
        redirect('login.php?redirect=' . urlencode($current));
    }
    redirect('login.php');
}
$unread = $pdo->prepare("SELECT COUNT(*) FROM notifications WHERE audience='customer' AND user_id=? AND is_read=0");
$unread->execute([$me['id']]);
$unread = (int)$unread->fetchColumn();
$myActiveBookingsNav = $pdo->prepare("SELECT COUNT(*) FROM reservations WHERE user_id=? AND status IN ('pending','reserved','en_route')");
$myActiveBookingsNav->execute([$me['id']]);
$myActiveBookingsNav = (int)$myActiveBookingsNav->fetchColumn();
$nav = $nav ?? '';
$C = BASE_URL . 'customer/';
?><!DOCTYPE html>
<html lang="en">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<title><?= e($pageTitle ?? 'Customer') ?> - DriveSphere</title>
<link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.4.0/css/all.min.css">
<link href="https://fonts.googleapis.com/css2?family=Inter:wght@400;500;600;700;800&display=swap" rel="stylesheet">
<?php if (!empty($includeGlobalCss)): ?>
<link rel="stylesheet" href="<?= BASE_URL ?>css/global.css?v=<?= filemtime(__DIR__ . '/../css/global.css') ?>">
<?php endif; ?>
<link rel="stylesheet" href="<?= BASE_URL ?>css/portal.css?v=<?= filemtime(__DIR__ . '/../css/portal.css') ?>">
</head>
<body class="portal">
<header class="p-nav">
  <div class="p-wrap">
    <a class="p-brand" href="<?= BASE_URL ?>customer/dashboard.php">
      <span class="p-brand-logo">
        <img src="<?= BASE_URL ?>images/DriveSphere_logo.jpg" alt="DriveSphere Logo">
      </span>
      <span class="p-brand-text">
        <b>DriveSphere</b>
        <small>CUSTOMER RENTAL</small>
      </span>
    </a>

    <button class="p-burger" id="burger" aria-label="Menu" type="button"><i class="fa-solid fa-bars"></i></button>

    <nav class="p-links" id="navLinks">
      <a href="<?= $C ?>dashboard.php" class="<?= $nav === 'dashboard' ? 'active' : '' ?>"><i class="fa-solid fa-house" style="font-size:12px;"></i> Dashboard</a>
      <a href="<?= $C ?>browse.php" class="<?= $nav === 'browse' ? 'active' : '' ?>"><i class="fa-solid fa-car-side" style="font-size:12px;"></i> Browse Vehicles</a>
      <a href="<?= $C ?>history.php" class="<?= $nav === 'history' ? 'active' : '' ?>"><i class="fa-solid fa-calendar-check" style="font-size:12px;"></i> My Bookings<?php if ($myActiveBookingsNav > 0): ?><span class="nav-pill-count nav-pill-warn"><?= $myActiveBookingsNav ?></span><?php endif; ?></a>
      <a href="<?= $C ?>documents.php" class="<?= $nav === 'documents' ? 'active' : '' ?>"><i class="fa-solid fa-id-card-clip" style="font-size:12px;"></i> Documents</a>
      <a href="<?= $C ?>notifications.php" class="<?= $nav === 'notifications' ? 'active' : '' ?>"><i class="fa-regular fa-bell" style="font-size:12px;"></i> Notifications<?php if ($unread > 0): ?><span class="nav-pill-count"><?= $unread ?></span><?php endif; ?></a>
    </nav>

    <div class="p-acc">
      <button class="p-acc-btn" id="accBtn" type="button" aria-expanded="false" aria-label="Customer Account Menu">
        <span>Account</span>
        <span class="av" id="navCustomerAvatar">
          <?php if (!empty($me['avatar']) && file_exists(__DIR__ . '/../' . $me['avatar'])): ?>
            <img src="<?= BASE_URL . ltrim($me['avatar'], '/') ?>?v=<?= filemtime(__DIR__ . '/../' . $me['avatar']) ?>" alt="Profile" style="width:100%;height:100%;object-fit:cover;border-radius:50%;display:block;">
          <?php else: ?>
            <svg viewBox="0 0 32 32" fill="none" style="width:100%;height:100%;display:block;">
              <circle cx="16" cy="16" r="16" fill="#0284c7"/>
              <circle cx="16" cy="12" r="5.5" fill="#ffffff"/>
              <path d="M6 28c0-5.523 4.477-10 10-10s10 4.477 10 10" fill="#ffffff"/>
            </svg>
          <?php endif; ?>
        </span>
        <i class="fa-solid fa-chevron-down p-chevron" id="accChevron"></i>
        <?php if ($unread > 0): ?>
          <span class="p-acc-notif-badge" aria-label="<?= $unread ?> unread notification<?= $unread === 1 ? '' : 's' ?>"><?= $unread > 99 ? '99+' : $unread ?></span>
        <?php endif; ?>
      </button>

      <div class="p-menu" id="accMenu">
        <div class="who">
          <div class="who-avatar" id="menuCustomerAvatar">
            <?php if (!empty($me['avatar']) && file_exists(__DIR__ . '/../' . $me['avatar'])): ?>
              <img src="<?= BASE_URL . ltrim($me['avatar'], '/') ?>?v=<?= filemtime(__DIR__ . '/../' . $me['avatar']) ?>" alt="Profile" style="width:100%;height:100%;object-fit:cover;border-radius:50%;display:block;">
            <?php else: ?>
              <svg viewBox="0 0 40 40" fill="none" style="width:100%;height:100%;display:block;border-radius:50%;">
                <circle cx="20" cy="20" r="20" fill="#e0f2fe"/>
                <circle cx="20" cy="15" r="7" fill="#0284c7"/>
                <path d="M7 36c0-7.18 5.82-13 13-13s13 5.82 13 13" fill="#0284c7"/>
              </svg>
            <?php endif; ?>
          </div>
          <div class="who-info">
            <b><?= e($me['first_name'] . ' ' . $me['last_name']) ?></b>
            <span><?= e($me['email']) ?></span>
          </div>
        </div>

        <div class="p-menu-list">
          <a href="<?= $C ?>history.php" class="p-item">
            <span class="p-item-left"><i class="fa-solid fa-clock-rotate-left"></i> My Bookings &amp; History</span>
          </a>
          <a href="<?= $C ?>documents.php" class="p-item">
            <span class="p-item-left"><i class="fa-solid fa-id-card-clip"></i> Verification &amp; Documents</span>
          </a>
          <a href="<?= $C ?>notifications.php" class="p-item">
            <span class="p-item-left"><i class="fa-regular fa-bell"></i> Notifications</span>
            <?php if ($unread > 0): ?><span class="dot"><?= $unread ?></span><?php endif; ?>
          </a>
          <a href="<?= $C ?>settings.php" class="p-item">
            <span class="p-item-left"><i class="fa-solid fa-gear"></i> Account Settings</span>
          </a>
          <a href="<?= $C ?>help.php" class="p-item">
            <span class="p-item-left"><i class="fa-regular fa-circle-question"></i> Help &amp; FAQs</span>
          </a>
          <a href="<?= BASE_URL ?>terms.php" class="p-item">
            <span class="p-item-left"><i class="fa-solid fa-file-contract"></i> Terms &amp; Conditions</span>
          </a>
        </div>

        <div class="p-menu-divider"></div>

        <a class="out p-item" href="<?= BASE_URL ?>actions/logout.php">
          <span class="p-item-left"><i class="fa-solid fa-arrow-right-from-bracket"></i> Log Out</span>
        </a>
      </div>
    </div>
  </div>
</header>
<main class="p-main <?= !empty($fullWidth) ? 'p-main-fullwidth' : '' ?>">
<?php if (empty($fullWidth)): ?>
<div class="p-wrap">
<?php flash_show(); ?>
<?php elseif (!empty($_SESSION['flash'])): ?>
<div class="container" style="padding-top: 14px;"><?php flash_show(); ?></div>
<?php endif; ?>
