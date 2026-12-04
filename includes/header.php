<?php
// Public website navbar (shared by every public page).
require_once __DIR__ . '/functions.php';

$currentPage = basename($_SERVER['PHP_SELF']);
$navLinks = [
    'index.php'   => 'Home',
    'rental.php'  => 'Browse Vehicles',
    'fleet.php'   => 'Fleet Guide',
    'about.php'   => 'About',
    'help.php'    => 'Help &amp; FAQ',
    'contact.php' => 'Contact'
];

// Determine the active link so the user always knows which page/section they are on
$activePage = $currentPage;
if ($currentPage === 'book.php') {
    $activePage = 'rental.php';
} elseif (in_array($currentPage, ['terms.php', 'policies.php'])) {
    $activePage = 'help.php';
}
?>
<header class="main-header">
<div class="container header-container">
    <a href="<?= BASE_URL ?>index.php" class="logo">
        <span class="logo-box">
            <img src="<?= BASE_URL ?>images/DriveSphere_logo.jpg" alt="DriveSphere Logo">
        </span>
        <span class="logo-text">DriveSphere</span>
    </a>

    <nav class="main-nav" id="publicMainNav">
        <?php foreach ($navLinks as $file => $label): ?>
            <a href="<?= BASE_URL . $file ?>" class="<?= $activePage === $file ? 'active' : '' ?>"><?= $label ?></a>
        <?php endforeach; ?>
    </nav>

    <div class="header-actions">
        <?php if (!is_customer()): ?>
        <div class="ds-pub-auth-links">
            <a href="<?= BASE_URL ?>login.php" class="ds-pub-btn-login">Log In</a>
            <a href="<?= BASE_URL ?>register.php" class="ds-pub-btn-register">Register</a>
        </div>
        <?php else: ?>
        <div class="ds-pub-auth-links">
            <a href="<?= BASE_URL ?>customer/dashboard.php" class="ds-pub-btn-register"><i class="fa-solid fa-gauge-high"></i> My Portal</a>
        </div>
        <?php endif; ?>
        <button class="public-burger" id="publicBurger" type="button" aria-label="Toggle Menu" aria-expanded="false">
            <i class="fa-solid fa-bars"></i>
        </button>
        <!-- Account Avatar Capsule & Dropdown Modal (matches Public_Dropdown.png and Figma Mockup) -->
        <div class="account-wrapper">
            <button id="accountTrigger" class="user-avatar-capsule" type="button" aria-expanded="false" aria-label="User Account Menu">
                <span class="capsule-avatar-circle">
                    <svg viewBox="0 0 32 32" fill="none" class="avatar-svg" style="width:100%;height:100%;display:block;">
                        <circle cx="16" cy="16" r="16" fill="#cbd5e1"/>
                        <circle cx="16" cy="12" r="5.5" fill="#8a99ad"/>
                        <path d="M6 28c0-5.523 4.477-10 10-10s10 4.477 10 10" fill="#8a99ad"/>
                    </svg>
                </span>
                <i class="fa-solid fa-chevron-down chevron-icon"></i>
            </button>

            <div id="accountDropdown" class="account-dropdown">
                <div class="dropdown-brand-header">
                    <span class="brand-logo-box">
                        <img src="<?= BASE_URL ?>images/DriveSphere_logo.jpg" alt="DriveSphere Logo">
                    </span>
                    <span class="brand-name">DriveSphere Mobility</span>
                </div>

                <div class="menu-section-label">ACCOUNT ACCESS</div>
                <ul class="dropdown-menu-list">
                    <?php if (is_customer()): ?>
                        <li><a href="<?= BASE_URL ?>customer/dashboard.php" class="dropdown-item">
                            <div class="item-left"><i class="fa-solid fa-gauge-high item-icon"></i><span class="item-text">My Dashboard</span></div>
                            <i class="fa-solid fa-chevron-right item-arrow"></i></a></li>
                        <li><a href="<?= BASE_URL ?>actions/logout.php" class="dropdown-item">
                            <div class="item-left"><i class="fa-solid fa-right-from-bracket item-icon"></i><span class="item-text">Log Out</span></div>
                            <i class="fa-solid fa-chevron-right item-arrow"></i></a></li>
                    <?php else: ?>
                        <li><a href="<?= BASE_URL ?>login.php" class="dropdown-item">
                            <div class="item-left"><i class="fa-solid fa-arrow-right-to-bracket item-icon"></i><span class="item-text">Log In</span></div>
                            <i class="fa-solid fa-chevron-right item-arrow"></i></a></li>
                        <li><a href="<?= BASE_URL ?>register.php" class="dropdown-item">
                            <div class="item-left"><i class="fa-solid fa-user-plus item-icon"></i><span class="item-text">Register</span></div>
                            <i class="fa-solid fa-chevron-right item-arrow"></i></a></li>
                    <?php endif; ?>
                </ul>
            </div>
        </div>
    </div>
</div>
</header>
