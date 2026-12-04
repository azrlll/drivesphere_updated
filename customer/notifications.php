<?php
$pageTitle = 'Notifications';
$nav = 'notifications';
require_once __DIR__ . '/../includes/customer_header.php';

if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST') {
    csrf_check('customer/notifications.php');
    $pdo->prepare("UPDATE notifications SET is_read = 1 WHERE audience='customer' AND user_id = ?")->execute([$me['id']]);
    flash_set('success', 'All notifications marked as read.');
    redirect('customer/notifications.php');
}

$tab = $_GET['type'] ?? 'all';
if (!in_array($tab, ['all', 'booking', 'payment', 'security'], true)) {
    $tab = 'all';
}

$st = $pdo->prepare("SELECT * FROM notifications WHERE audience = 'customer' AND user_id = ? ORDER BY created_at DESC, id DESC LIMIT 50");
$st->execute([$me['id']]);
$dbRows = $st->fetchAll(PDO::FETCH_ASSOC);

$countAll = count($dbRows);
$countBooking = 0;
$countPayment = 0;
$countSecurity = 0;
$unreadCount = 0;

$notifications = [];
foreach ($dbRows as $row) {
    $t = $row['type'] ?: 'booking';
    if ($t === 'booking') $countBooking++;
    elseif ($t === 'payment') $countPayment++;
    else $countSecurity++;

    $isUnread = empty($row['is_read']);
    if ($isUnread) $unreadCount++;

    $icon = match ($t) {
        'payment'  => 'fa-regular fa-credit-card',
        'security' => 'fa-solid fa-shield-halved',
        'fleet'    => 'fa-solid fa-car',
        default    => (stripos($row['title'], 'declined') !== false || stripos($row['title'], 'cancel') !== false)
            ? 'fa-solid fa-circle-xmark'
            : 'fa-solid fa-check'
    };

    $activeBg = match ($t) {
        'payment'  => '#0ea5e9',
        'security' => '#1e293b',
        'fleet'    => '#0284c7',
        default    => (stripos($row['title'], 'declined') !== false || stripos($row['title'], 'cancel') !== false)
            ? '#dc2626'
            : '#059669'
    };

    $tagLabel = match ($t) {
        'payment'  => 'Billing & Payment',
        'security' => 'Inspection & Security',
        'fleet'    => 'Fleet Update',
        default    => 'Reservation Update'
    };
    if (preg_match('/(DS-[A-Z0-9-]+)/', $row['title'] . ' ' . $row['message'], $m)) {
        $tagLabel = '#' . $m[1];
    }

    $actionLink = '';
    $actionLabel = '';
    if (!empty($row['link'])) {
        $rawLink = trim((string)$row['link']);
        if (str_starts_with($rawLink, 'http://') || str_starts_with($rawLink, 'https://')) {
            $actionLink = is_https_request() ? preg_replace('#^http://#i', 'https://', $rawLink) : $rawLink;
        } else {
            $actionLink = BASE_URL . ltrim($rawLink, '/');
        }
        if (str_contains($rawLink, 'charges.php')) {
            $actionLabel = 'View Final Charges &rarr;';
        } elseif (str_contains($rawLink, 'return_record.php')) {
            $actionLabel = 'View Return Record &rarr;';
        } elseif (str_contains($rawLink, 'receipt.php')) {
            $actionLabel = 'View Booking Receipt &rarr;';
        } else {
            $actionLabel = 'Open Details &rarr;';
        }
    }

    $notifications[] = [
        'id'           => (int)$row['id'],
        'type'         => ($t === 'booking' || $t === 'payment') ? $t : 'security',
        'icon'         => $icon,
        'icon_bg'      => $isUnread ? $activeBg : '#94a3b8',
        'title'        => $row['title'],
        'time'         => date('M j, Y · g:i A', strtotime($row['created_at'])) . ' PHT',
        'unread'       => $isUnread,
        'desc'         => $row['message'],
        'tag_icon'     => $t === 'payment' ? 'fa-solid fa-receipt' : ($t === 'security' ? 'fa-solid fa-shield' : 'fa-solid fa-ticket'),
        'tag_text'     => $tagLabel,
        'action_label' => $actionLabel,
        'action_link'  => $actionLink,
    ];
}

$filtered = $tab === 'all'
    ? $notifications
    : array_values(array_filter($notifications, fn($n) => $n['type'] === $tab));
?>

<div class="notif-container">
    <!-- Top Bar Breadcrumb -->
    <div class="settings-top-bar" style="margin-bottom: 18px;">
        <a href="<?= $C ?>dashboard.php" class="settings-back-link">
            <i class="fa-solid fa-arrow-left"></i> Back to Dashboard
        </a>
    </div>

    <!-- Main Notifications Card -->
    <div class="notif-main-card">
        <!-- Header Row -->
        <div class="notif-header">
            <div class="notif-header-left">
                <div class="notif-bell-icon">
                    <i class="fa-regular fa-bell"></i>
                </div>
                <h1 class="notif-title">Notifications</h1>
                <?php if ($unreadCount === 0): ?>
                    <span class="notif-count-pill" style="background:#f1f5f9; color:#64748b; border-color:#e2e8f0;">0 New Alerts</span>
                <?php else: ?>
                    <span class="notif-count-pill"><?= $unreadCount ?> New Alert<?= $unreadCount === 1 ? '' : 's' ?></span>
                <?php endif; ?>
            </div>

            <?php if ($unreadCount > 0): ?>
                <form method="post" id="markAllReadForm" style="margin: 0;">
                    <?= csrf_field() ?>
                    <button type="submit" class="btn-mark-all" id="btnMarkAll">
                        <i class="fa-solid fa-check-double"></i> Mark all as read
                    </button>
                </form>
            <?php endif; ?>
        </div>

        <!-- Filter Tabs -->
        <div class="notif-tabs">
            <a href="?type=all" class="notif-tab <?= $tab === 'all' ? 'active' : '' ?>">All Alerts (<?= $countAll ?>)</a>
            <a href="?type=booking" class="notif-tab <?= $tab === 'booking' ? 'active' : '' ?>">Bookings (<?= $countBooking ?>)</a>
            <a href="?type=payment" class="notif-tab <?= $tab === 'payment' ? 'active' : '' ?>">Payments (<?= $countPayment ?>)</a>
            <a href="?type=security" class="notif-tab <?= $tab === 'security' ? 'active' : '' ?>">Security &amp; Deposit (<?= $countSecurity ?>)</a>
        </div>

        <!-- Notifications List -->
        <div class="notif-list" id="notifListContainer">
            <?php if (empty($filtered)): ?>
                <div style="text-align:center; padding: 40px 20px; color:#64748b;">
                    <i class="fa-regular fa-bell-slash" style="font-size:32px; color:#cbd5e1; margin-bottom:10px; display:block;"></i>
                    <strong style="display:block; color:#0f172a; font-size:15px; margin-bottom:4px;">No notifications yet</strong>
                    <span style="font-size:13px;">Booking approvals, dispatches, returns, and settlement updates will appear here automatically.</span>
                </div>
            <?php else: ?>
                <?php foreach ($filtered as $n): ?>
                    <div class="notif-card-item <?= $n['unread'] ? 'unread' : '' ?>">
                        <div class="notif-item-icon" style="background-color: <?= e($n['icon_bg']) ?>;">
                            <i class="<?= e($n['icon']) ?>"></i>
                        </div>

                        <div class="notif-item-body">
                            <div class="notif-item-top">
                                <span class="notif-item-title"><?= e($n['title']) ?></span>
                                <span class="notif-item-time">
                                    <?= e($n['time']) ?>
                                    <?php if ($n['unread']): ?>
                                        <span class="notif-dot-blue"></span>
                                    <?php endif; ?>
                                </span>
                            </div>

                            <p class="notif-item-desc"><?= e($n['desc']) ?></p>

                            <div class="notif-item-sub">
                                <span class="notif-tag-pill">
                                    <i class="<?= e($n['tag_icon']) ?>"></i> <?= e($n['tag_text']) ?>
                                </span>

                                <?php if ($n['action_label'] && $n['action_link']): ?>
                                    <a href="<?= e($n['action_link']) ?>" class="notif-action-link">
                                        <?= $n['action_label'] ?>
                                    </a>
                                <?php endif; ?>
                            </div>
                        </div>
                    </div>
                <?php endforeach; ?>
            <?php endif; ?>
        </div>
    </div>

    <!-- Bottom 2 Quick Action Boxes -->
    <div class="notif-bottom-grid">
        <a href="tel:+63288883748" class="notif-info-box">
            <div class="notif-info-icon">
                <i class="fa-solid fa-headset"></i>
            </div>
            <div>
                <h4 class="notif-info-title">Need Immediate Dispatch?</h4>
                <p class="notif-info-sub">Fleet Command hotline 24/7 active</p>
            </div>
        </a>

        <a href="<?= $C ?>help.php" class="notif-info-box">
            <div class="notif-info-icon">
                <i class="fa-solid fa-circle-question"></i>
            </div>
            <div>
                <h4 class="notif-info-title">Help &amp; Support Center</h4>
                <p class="notif-info-sub">FAQs, hub policies, and booking support</p>
            </div>
        </a>
    </div>
</div>

<?php require __DIR__ . '/../includes/customer_footer.php'; ?>
