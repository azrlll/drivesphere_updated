<?php
require_once __DIR__ . '/includes/functions.php';
$pdo = getDBConnection();

$activeTerms = get_active_terms_version($pdo);
$allVersions = get_all_terms_versions($pdo);

$requestedVersionCode = trim((string)($_GET['version'] ?? ''));
$requestedVersionId   = (int)($_GET['version_id'] ?? 0);

$terms = null;
$requestedNotFound = false;
if ($requestedVersionId > 0) {
    $terms = get_terms_version_by_id($pdo, $requestedVersionId);
    if (!$terms) $requestedNotFound = true;
} elseif ($requestedVersionCode !== '') {
    $terms = get_terms_version_by_code($pdo, $requestedVersionCode);
    if (!$terms) $requestedNotFound = true;
}
if (!$terms) {
    $terms = $activeTerms;
}

$isArchivedView = ($terms && $activeTerms && (int)$terms['id'] !== (int)$activeTerms['id']);
$sections = $terms['sections'] ?? [];

$ohCfg  = get_office_hours_config($pdo);
$advCfg = get_advance_policy_config($pdo);
$sdCfg  = get_same_day_policy_config($pdo);
$tollCfg = get_service_toll_policies($pdo);
$selfTollMeta = get_toll_policy_meta($tollCfg['self_drive']);
$drvTollMeta  = get_toll_policy_meta($tollCfg['with_driver']);
$merchant = $pdo->query("SELECT * FROM merchant_profile WHERE id=1")->fetch(PDO::FETCH_ASSOC) ?: [
    'merchant_name' => 'DriveSphere Mobility',
    'phone'         => '(02) 8888-3748',
    'email'         => 'support@drivesphere.ph',
    'address'       => 'BGC, Taguig City, Philippines',
];

/**
 * Formats plain-text section body into clean paragraphs & bullet lists,
 * visually highlighting "For Admin/Business Approval" markers.
 */
function render_terms_body_html($bodyText) {
    $paragraphs = preg_split("/\r?\n\r?\n/", trim((string)$bodyText));
    $html = '';
    $highlightApproval = static function ($escaped) {
        return preg_replace(
            '/For Admin\/Business Approval/i',
            '<span class="tc-approval-tag"><i class="fa-solid fa-clock"></i> For Admin/Business Approval</span>',
            $escaped
        );
    };

    foreach ($paragraphs as $para) {
        $lines = preg_split("/\r?\n/", trim($para));
        $listItems = [];
        $textLines = [];
        foreach ($lines as $ln) {
            $lnTrim = trim($ln);
            if ($lnTrim === '') continue;
            if (preg_match('/^(?:[-*•]|\d+\.)\s+(.+)$/', $lnTrim, $m)) {
                if (!empty($textLines)) {
                    $html .= '<p>' . $highlightApproval(e(implode(' ', $textLines))) . '</p>';
                    $textLines = [];
                }
                $listItems[] = $m[1];
            } else {
                if (!empty($listItems)) {
                    $html .= '<ul class="tc-list">';
                    foreach ($listItems as $li) {
                        $html .= '<li>' . $highlightApproval(e($li)) . '</li>';
                    }
                    $html .= '</ul>';
                    $listItems = [];
                }
                $textLines[] = $lnTrim;
            }
        }
        if (!empty($textLines)) {
            $html .= '<p>' . $highlightApproval(e(implode(' ', $textLines))) . '</p>';
        }
        if (!empty($listItems)) {
            $html .= '<ul class="tc-list">';
            foreach ($listItems as $li) {
                $html .= '<li>' . $highlightApproval(e($li)) . '</li>';
            }
            $html .= '</ul>';
        }
    }
    return $html;
}

$useCustomerLayout = is_customer() && (($_GET['layout'] ?? '') !== 'public');
$pageTitle = 'Terms and Conditions' . ($terms ? ' (' . $terms['version_code'] . ')' : '');
if ($useCustomerLayout) {
    $nav = 'policies';
    $fullWidth = true;
    $includeGlobalCss = true;
    require_once __DIR__ . '/includes/customer_header.php';
} else {
    ?><!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>DriveSphere - <?= e($pageTitle) ?></title>
    <link rel="stylesheet" href="<?= BASE_URL ?>css/global.css?v=<?= filemtime(__DIR__ . '/css/global.css') ?>">
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.4.0/css/all.min.css">
    <link href="https://fonts.googleapis.com/css2?family=Inter:wght@400;500;600;700;800&display=swap" rel="stylesheet">
</head>
<body>
<?php include __DIR__ . '/includes/header.php'; ?>
<main>
<?php } ?>

<style>
.tc-page { background:#f8fafc; min-height:70vh; padding-bottom:64px; font-family:'Inter',system-ui,-apple-system,sans-serif; color:#0f172a; }
.tc-hero { background:linear-gradient(135deg,#0f172a 0%,#1e293b 65%,#0c4a6e 100%); color:#ffffff; padding:36px 0 32px; border-bottom:1px solid #1e293b; }
.tc-container { max-width:1160px; margin:0 auto; padding:0 20px; }
.tc-breadcrumbs { font-size:12.5px; color:#94a3b8; margin-bottom:14px; display:flex; align-items:center; gap:8px; flex-wrap:wrap; }
.tc-breadcrumbs a { color:#cbd5e1; text-decoration:none; }
.tc-breadcrumbs a:hover { color:#38bdf8; }
.tc-hero-top { display:flex; justify-content:space-between; align-items:flex-start; gap:20px; flex-wrap:wrap; }
.tc-pill { display:inline-flex; align-items:center; gap:6px; padding:5px 11px; border-radius:999px; font-size:11.5px; font-weight:800; letter-spacing:0.04em; text-transform:uppercase; background:rgba(56,189,248,0.16); color:#7dd3fc; border:1px solid rgba(56,189,248,0.35); margin-bottom:10px; }
.tc-hero h1 { font-size:clamp(24px,3.2vw,34px); font-weight:800; margin:0 0 10px; color:#ffffff; letter-spacing:-0.02em; line-height:1.18; }
.tc-hero-sub { font-size:14.5px; color:#cbd5e1; max-width:740px; line-height:1.6; margin:0 0 16px; }
.tc-meta-row { display:flex; flex-wrap:wrap; gap:8px; }
.tc-meta-chip { display:inline-flex; align-items:center; gap:6px; font-size:12px; font-weight:600; color:#e2e8f0; background:rgba(255,255,255,0.1); border:1px solid rgba(255,255,255,0.18); padding:5px 11px; border-radius:8px; }
.tc-hero-actions { display:flex; flex-direction:column; gap:8px; align-items:flex-end; }
.tc-btn-print { display:inline-flex; align-items:center; gap:7px; padding:9px 15px; border-radius:9px; border:1px solid rgba(255,255,255,0.28); background:rgba(255,255,255,0.1); color:#ffffff; font-size:13px; font-weight:700; cursor:pointer; text-decoration:none; }
.tc-btn-print:hover { background:rgba(255,255,255,0.18); }
.tc-ver-select { padding:7px 10px; border-radius:8px; border:1px solid rgba(255,255,255,0.28); background:#0f172a; color:#f8fafc; font-size:12.5px; font-weight:600; cursor:pointer; }

.tc-banner-warn { margin-top:20px; background:#fffbeb; border:1px solid #fcd34d; border-left:4px solid #d97706; border-radius:10px; padding:13px 16px; color:#78350f; font-size:13.5px; line-height:1.5; display:flex; justify-content:space-between; align-items:center; gap:14px; flex-wrap:wrap; }
.tc-banner-info { margin-top:20px; background:#eff6ff; border:1px solid #bfdbfe; border-left:4px solid #0284c7; border-radius:10px; padding:13px 16px; color:#1e3a8a; font-size:13px; line-height:1.5; }

.tc-live-strip { margin-top:20px; display:grid; grid-template-columns:repeat(4, minmax(0, 1fr)); gap:12px; }
.tc-live-card { background:#ffffff; border:1px solid #e2e8f0; border-radius:12px; padding:14px 16px; box-shadow:0 2px 6px rgba(15,23,42,0.03); }
.tc-live-k { font-size:10.5px; font-weight:800; text-transform:uppercase; letter-spacing:0.05em; color:#64748b; margin-bottom:4px; }
.tc-live-v { font-size:13.5px; font-weight:800; color:#0f172a; line-height:1.35; }
.tc-live-s { font-size:11.5px; color:#64748b; margin-top:3px; line-height:1.35; }

.tc-grid { margin-top:24px; display:grid; grid-template-columns:280px minmax(0, 1fr); gap:24px; align-items:start; }
.tc-sidebar { position:sticky; top:92px; }
.tc-toc-card { background:#ffffff; border:1px solid #e2e8f0; border-radius:14px; overflow:hidden; box-shadow:0 4px 14px rgba(15,23,42,0.04); }
.tc-toc-head { padding:14px 16px; background:#0f172a; color:#ffffff; font-size:12px; font-weight:800; letter-spacing:0.06em; text-transform:uppercase; display:flex; justify-content:space-between; align-items:center; }
.tc-toc-list { list-style:none; margin:0; padding:8px; max-height:calc(100vh - 210px); overflow-y:auto; }
.tc-toc-list li { margin:0; }
.tc-toc-list a { display:flex; align-items:flex-start; gap:8px; padding:7px 9px; border-radius:8px; font-size:12.5px; font-weight:600; color:#334155; text-decoration:none; line-height:1.35; }
.tc-toc-list a:hover, .tc-toc-list a.active { background:#eff6ff; color:#0284c7; }
.tc-toc-num { font-size:11px; font-weight:800; color:#64748b; min-width:20px; }
.tc-toc-list a.active .tc-toc-num { color:#0284c7; }

.tc-mobile-toc { display:none; margin-top:18px; background:#ffffff; border:1px solid #e2e8f0; border-radius:12px; overflow:hidden; }
.tc-mobile-toc summary { padding:13px 16px; font-size:13.5px; font-weight:800; color:#0f172a; cursor:pointer; list-style:none; display:flex; justify-content:space-between; align-items:center; }
.tc-mobile-toc summary::-webkit-details-marker { display:none; }
.tc-mobile-toc-links { padding:0 14px 14px; display:grid; grid-template-columns:repeat(2, minmax(0, 1fr)); gap:6px; border-top:1px solid #f1f5f9; padding-top:10px; }
.tc-mobile-toc-links a { font-size:12px; font-weight:600; color:#334155; text-decoration:none; padding:6px 8px; border-radius:7px; background:#f8fafc; }
.tc-mobile-toc-links a:hover { background:#eff6ff; color:#0284c7; }

.tc-sections { display:flex; flex-direction:column; gap:16px; }
.tc-sec-card { background:#ffffff; border:1px solid #e2e8f0; border-radius:14px; padding:22px 24px; box-shadow:0 2px 10px rgba(15,23,42,0.03); scroll-margin-top:96px; }
.tc-sec-head { display:flex; align-items:center; justify-content:space-between; gap:12px; flex-wrap:wrap; margin-bottom:12px; padding-bottom:10px; border-bottom:1px solid #f1f5f9; }
.tc-sec-title-wrap { display:flex; align-items:center; gap:11px; }
.tc-sec-badge { width:30px; height:30px; border-radius:8px; background:#e0f2fe; color:#0369a1; font-size:13px; font-weight:800; display:inline-flex; align-items:center; justify-content:center; flex-shrink:0; }
.tc-sec-card h2 { font-size:17px; font-weight:800; color:#0f172a; margin:0; line-height:1.3; }
.tc-sec-body { font-size:14px; color:#334155; line-height:1.7; }
.tc-sec-body p { margin:0 0 11px; }
.tc-sec-body p:last-child { margin-bottom:0; }
.tc-list { margin:6px 0 12px 0; padding-left:20px; }
.tc-list li { margin-bottom:6px; }
.tc-approval-tag { display:inline-flex; align-items:center; gap:5px; padding:2px 8px; border-radius:6px; background:#fef3c7; border:1px solid #fcd34d; color:#92400e; font-size:12px; font-weight:800; vertical-align:baseline; }
.tc-has-pending-pill { display:inline-flex; align-items:center; gap:5px; padding:3px 9px; border-radius:999px; background:#fffbeb; border:1px solid #fde68a; color:#b45309; font-size:11px; font-weight:700; }

.tc-support-card { margin-top:20px; background:#0f172a; color:#ffffff; border-radius:14px; padding:22px 24px; display:flex; justify-content:space-between; align-items:center; gap:16px; flex-wrap:wrap; }
.tc-support-card h3 { margin:0 0 5px; font-size:16px; font-weight:800; color:#ffffff; }
.tc-support-card p { margin:0; font-size:13px; color:#cbd5e1; }

@media (max-width: 960px) {
    .tc-live-strip { grid-template-columns:repeat(2, minmax(0, 1fr)); }
    .tc-grid { grid-template-columns:1fr; }
    .tc-sidebar { display:none; }
    .tc-mobile-toc { display:block; }
    .tc-hero-actions { align-items:flex-start; }
}
@media (max-width: 560px) {
    .tc-live-strip { grid-template-columns:1fr; }
    .tc-mobile-toc-links { grid-template-columns:1fr; }
    .tc-sec-card { padding:16px 16px; }
    .tc-hero { padding:26px 0 24px; }
}
@media print {
    header, footer, .p-nav, .p-foot, .tc-sidebar, .tc-mobile-toc, .tc-hero-actions, .noprint { display:none !important; }
    .tc-page { background:#ffffff; padding:0; }
    .tc-hero { background:#0f172a !important; -webkit-print-color-adjust:exact; print-color-adjust:exact; }
    .tc-grid { display:block; }
    .tc-sec-card { break-inside:avoid; box-shadow:none; border-color:#cbd5e1; }
}
</style>

<div class="tc-page">
    <section class="tc-hero">
        <div class="tc-container">
            <div class="tc-breadcrumbs">
                <a href="<?= BASE_URL ?><?= $useCustomerLayout ? 'customer/dashboard.php' : 'index.php' ?>"><?= $useCustomerLayout ? 'Dashboard' : 'Home' ?></a>
                <i class="fa-solid fa-chevron-right" style="font-size:10px;"></i>
                <strong>Terms and Conditions</strong>
            </div>
            <div class="tc-hero-top">
                <div>
                    <div class="tc-pill"><i class="fa-solid fa-file-contract"></i> Official Rental Terms</div>
                    <h1><?= e($terms['title'] ?? 'DriveSphere Vehicle Rental Terms and Conditions') ?></h1>
                    <p class="tc-hero-sub">Please review these rental rules carefully before registering or confirming a booking. Each booking permanently records the exact Terms and Conditions version accepted at booking time.</p>
                    <div class="tc-meta-row">
                        <span class="tc-meta-chip"><i class="fa-solid fa-code-branch"></i> Version <?= e($terms['version_code'] ?? 'v1.0') ?><?= $isArchivedView ? ' (Archived)' : ' (Current Active)' ?></span>
                        <span class="tc-meta-chip"><i class="fa-regular fa-calendar"></i> Effective: <?= !empty($terms['effective_date']) ? date('F j, Y', strtotime($terms['effective_date'])) : date('F j, Y') ?></span>
                        <span class="tc-meta-chip"><i class="fa-solid fa-list-ol"></i> <?= count($sections) ?> Sections</span>
                    </div>
                </div>
                <div class="tc-hero-actions noprint">
                    <button type="button" class="tc-btn-print" onclick="window.print()">
                        <i class="fa-solid fa-print"></i> Print / Save Copy
                    </button>
                    <?php if (count($allVersions) > 1): ?>
                    <form method="get" action="<?= BASE_URL ?>terms.php" style="margin:0;">
                        <label for="tcVerSel" style="display:block; font-size:11px; color:#94a3b8; margin-bottom:4px; text-align:right;">Published Versions</label>
                        <select id="tcVerSel" name="version" class="tc-ver-select" onchange="this.form.submit()">
                            <?php foreach ($allVersions as $v): ?>
                                <option value="<?= e($v['version_code']) ?>" <?= ((int)$v['id'] === (int)$terms['id']) ? 'selected' : '' ?>>
                                    <?= e($v['version_code']) ?> &middot; <?= date('M j, Y', strtotime($v['effective_date'])) ?><?= !empty($v['is_active']) ? ' (Active)' : ' (Archived)' ?>
                                </option>
                            <?php endforeach; ?>
                        </select>
                    </form>
                    <?php endif; ?>
                </div>
            </div>
        </div>
    </section>

    <div class="tc-container">
        <?php if ($requestedNotFound): ?>
            <div class="tc-banner-warn">
                <div><strong>Requested version not found.</strong> Showing the current active Terms and Conditions (<?= e($activeTerms['version_code'] ?? 'v1.0') ?>) instead.</div>
            </div>
        <?php elseif ($isArchivedView): ?>
            <div class="tc-banner-warn">
                <div>
                    <strong><i class="fa-solid fa-box-archive"></i> Viewing Archived Version <?= e($terms['version_code']) ?>:</strong>
                    This historical version is preserved unchanged for bookings and contracts accepted under <?= e($terms['version_code']) ?>. New bookings are governed by current active Version <?= e($activeTerms['version_code']) ?>.
                </div>
                <a href="<?= BASE_URL ?>terms.php" style="padding:7px 13px; border-radius:8px; background:#0f172a; color:#ffffff; font-size:12.5px; font-weight:700; text-decoration:none; white-space:nowrap;">
                    View Active <?= e($activeTerms['version_code']) ?>
                </a>
            </div>
        <?php endif; ?>

        <div class="tc-banner-info">
            <strong><i class="fa-solid fa-circle-info"></i> Transparency Notice:</strong>
            These terms reflect DriveSphere's actual configured operational rules and pricing structure. Where a specific commercial fee, refund percentage, insurance coverage limit, or legal clause has not yet been finalized by business leadership, it is explicitly marked <span class="tc-approval-tag"><i class="fa-solid fa-clock"></i> For Admin/Business Approval</span> instead of being invented.
            <?php if (!empty($terms['summary_of_changes'])): ?>
                <div style="margin-top:6px; font-size:12.5px; color:#1e40af;"><strong>Version Notes (<?= e($terms['version_code']) ?>):</strong> <?= e($terms['summary_of_changes']) ?></div>
            <?php endif; ?>
        </div>

        <!-- Live Configured Operational Snapshot -->
        <div class="tc-live-strip">
            <div class="tc-live-card">
                <div class="tc-live-k">Official Office Hours</div>
                <div class="tc-live-v"><?= e($ohCfg['label']) ?> PHT</div>
                <div class="tc-live-s">Pickup &amp; return window</div>
            </div>
            <div class="tc-live-card">
                <div class="tc-live-k">Advance &amp; Same-Day Rules</div>
                <div class="tc-live-v"><?= (int)$advCfg['min'] ?>–<?= (int)$advCfg['max'] ?> hrs advance</div>
                <div class="tc-live-s">Same-day: <?= e($sdCfg['mode_label']) ?> (<?= e($sdCfg['cutoff_label']) ?> cutoff)</div>
            </div>
            <div class="tc-live-card">
                <div class="tc-live-k">Configured Security Deposit</div>
                <div class="tc-live-v">₱<?= number_format((float)SECURITY_DEPOSIT, 2) ?></div>
                <div class="tc-live-s">Subject to inspection &amp; contract</div>
            </div>
            <div class="tc-live-card">
                <div class="tc-live-k">Default Toll Policy</div>
                <div class="tc-live-v"><?= e($selfTollMeta['label']) ?></div>
                <div class="tc-live-s">With Driver: <?= e($drvTollMeta['label']) ?></div>
            </div>
        </div>

        <!-- Mobile Collapsible Table of Contents -->
        <details class="tc-mobile-toc noprint">
            <summary>
                <span><i class="fa-solid fa-list-ul" style="color:#0284c7; margin-right:7px;"></i> Jump to Section (1–<?= count($sections) ?>)</span>
                <i class="fa-solid fa-chevron-down" style="color:#64748b;"></i>
            </summary>
            <div class="tc-mobile-toc-links">
                <?php foreach ($sections as $sec): ?>
                    <a href="#section-<?= (int)$sec['number'] ?>"><?= (int)$sec['number'] ?>. <?= e($sec['title']) ?></a>
                <?php endforeach; ?>
            </div>
        </details>

        <!-- Main Desktop 2-Column Layout -->
        <div class="tc-grid">
            <aside class="tc-sidebar noprint">
                <div class="tc-toc-card">
                    <div class="tc-toc-head">
                        <span>Contents</span>
                        <i class="fa-solid fa-list-ol"></i>
                    </div>
                    <ul class="tc-toc-list" id="tcTocList">
                        <?php foreach ($sections as $idx => $sec): ?>
                            <li>
                                <a href="#section-<?= (int)$sec['number'] ?>" class="<?= $idx === 0 ? 'active' : '' ?>">
                                    <span class="tc-toc-num"><?= str_pad((string)$sec['number'], 2, '0', STR_PAD_LEFT) ?></span>
                                    <span><?= e($sec['title']) ?></span>
                                </a>
                            </li>
                        <?php endforeach; ?>
                    </ul>
                </div>
            </aside>

            <div class="tc-sections">
                <?php foreach ($sections as $sec): ?>
                    <?php $hasPending = (stripos((string)($sec['body'] ?? ''), 'For Admin/Business Approval') !== false); ?>
                    <article id="section-<?= (int)$sec['number'] ?>" class="tc-sec-card">
                        <div class="tc-sec-head">
                            <div class="tc-sec-title-wrap">
                                <span class="tc-sec-badge"><?= (int)$sec['number'] ?></span>
                                <h2><?= e($sec['title']) ?></h2>
                            </div>
                            <?php if ($hasPending): ?>
                                <span class="tc-has-pending-pill" title="Contains business items marked For Admin/Business Approval">
                                    <i class="fa-solid fa-clock"></i> Includes Pending Business Approval Items
                                </span>
                            <?php endif; ?>
                        </div>
                        <div class="tc-sec-body">
                            <?= render_terms_body_html($sec['body'] ?? '') ?>
                        </div>
                    </article>
                <?php endforeach; ?>

                <div class="tc-support-card">
                    <div>
                        <h3>Questions about these Terms and Conditions?</h3>
                        <p><?= e($merchant['merchant_name'] ?? 'DriveSphere Mobility') ?> &bull; <?= e($merchant['phone'] ?? '(02) 8888-3748') ?> &bull; <?= e($merchant['email'] ?? 'support@drivesphere.ph') ?> &bull; <?= e($merchant['address'] ?? 'BGC, Taguig City, Philippines') ?></p>
                    </div>
                    <div style="display:flex; gap:10px; flex-wrap:wrap;" class="noprint">
                        <a href="<?= BASE_URL ?><?= $useCustomerLayout ? 'customer/contact.php' : 'contact.php' ?>" style="padding:9px 15px; border-radius:9px; background:#0284c7; color:#ffffff; font-size:13px; font-weight:700; text-decoration:none;">
                            <i class="fa-regular fa-envelope"></i> Contact Support
                        </a>
                        <?php if (is_admin()): ?>
                            <a href="<?= BASE_URL ?>admin/terms.php" style="padding:9px 15px; border-radius:9px; background:rgba(255,255,255,0.14); color:#ffffff; border:1px solid rgba(255,255,255,0.28); font-size:13px; font-weight:700; text-decoration:none;">
                                <i class="fa-solid fa-pen-to-square"></i> Manage Versions
                            </a>
                        <?php endif; ?>
                    </div>
                </div>
            </div>
        </div>
    </div>
</div>

<script>
document.addEventListener('DOMContentLoaded', function () {
    var tocLinks = Array.from(document.querySelectorAll('#tcTocList a[href^="#section-"]'));
    if (!tocLinks.length) return;
    var items = tocLinks.map(function (a) {
        var el = document.getElementById(a.getAttribute('href').slice(1));
        return el ? { a: a, el: el } : null;
    }).filter(Boolean);

    function onScroll() {
        var scrollPos = window.scrollY + 130;
        var current = items[0];
        for (var i = 0; i < items.length; i++) {
            if (items[i].el.offsetTop <= scrollPos) {
                current = items[i];
            }
        }
        items.forEach(function (it) {
            it.a.classList.toggle('active', it === current);
        });
    }
    window.addEventListener('scroll', onScroll, { passive: true });
});
</script>

<?php
if ($useCustomerLayout) {
    require_once __DIR__ . '/includes/customer_footer.php';
} else {
    echo '</main>';
    include __DIR__ . '/includes/footer.php';
    echo '<script src="' . BASE_URL . 'js/script.js"></script></body></html>';
}
