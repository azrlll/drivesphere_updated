<?php
$pageTitle = 'Terms & Conditions Versions';
$nav = 'merchant';
require_once __DIR__ . '/../includes/admin_header.php';

$adminId   = admin_user_id();
$adminName = admin_user_name() ?: 'Administrator';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_check('admin/terms.php');
    $action = trim((string)($_POST['action'] ?? ''));

    if ($action === 'publish_version') {
        $versionCode = trim((string)($_POST['version_code'] ?? ''));
        $title       = trim((string)($_POST['title'] ?? ''));
        $effDate     = trim((string)($_POST['effective_date'] ?? date('Y-m-d')));
        $summary     = trim((string)($_POST['summary_of_changes'] ?? ''));

        $titlesIn = $_POST['sec_title'] ?? [];
        $bodiesIn = $_POST['sec_body'] ?? [];
        $slugsIn  = $_POST['sec_slug'] ?? [];

        $sectionsPayload = [];
        $countSec = max(count($titlesIn), count($bodiesIn));
        for ($i = 0; $i < $countSec; $i++) {
            $sectionsPayload[] = [
                'number' => $i + 1,
                'slug'   => (string)($slugsIn[$i] ?? ('section-' . ($i + 1))),
                'title'  => (string)($titlesIn[$i] ?? ''),
                'body'   => (string)($bodiesIn[$i] ?? ''),
            ];
        }

        $res = publish_new_terms_version($pdo, $versionCode, $title, $effDate, $summary, $sectionsPayload, $adminId, $adminName);
        if (!empty($res['ok'])) {
            flash_set('success', 'Published Terms and Conditions Version ' . $res['version_code'] . ' as active. All previous versions and historical signed contracts remain permanently preserved.');
        } else {
            flash_set('error', $res['error'] ?? 'Could not publish new Terms version.');
        }
        redirect('admin/terms.php');
    }
}

$activeTerms = get_active_terms_version($pdo);
$allVersions = get_all_terms_versions($pdo);
$sections    = $activeTerms['sections'] ?? get_default_terms_sections($pdo);

// Suggest next minor version code (e.g., v1.0 -> v1.1)
$suggestedCode = 'v1.1';
if ($activeTerms && preg_match('/^v?(\d+)\.(\d+)$/i', $activeTerms['version_code'], $vm)) {
    $suggestedCode = 'v' . $vm[1] . '.' . ((int)$vm[2] + 1);
} elseif ($activeTerms) {
    $suggestedCode = $activeTerms['version_code'] . '.1';
}
?>

<style>
.at-wrap { max-width:1100px; margin:0 auto 40px; }
.at-head { display:flex; justify-content:space-between; align-items:flex-end; gap:14px; flex-wrap:wrap; margin-bottom:20px; }
.at-head h1 { margin:0 0 4px; font-size:24px; font-weight:800; color:#0f172a; }
.at-head p { margin:0; font-size:13.5px; color:#64748b; }
.at-card { background:#ffffff; border:1px solid #e2e8f0; border-radius:14px; padding:22px 24px; margin-bottom:22px; box-shadow:0 2px 10px rgba(15,23,42,0.03); }
.at-card h2 { margin:0 0 12px; font-size:16.5px; font-weight:800; color:#0f172a; display:flex; align-items:center; gap:8px; }
.at-table { width:100%; border-collapse:collapse; font-size:13px; }
.at-table th { text-align:left; font-size:11px; text-transform:uppercase; letter-spacing:0.05em; color:#64748b; padding:10px 12px; border-bottom:1px solid #e2e8f0; background:#f8fafc; }
.at-table td { padding:11px 12px; border-bottom:1px solid #f1f5f9; vertical-align:middle; }
.at-badge-active { display:inline-block; padding:3px 9px; border-radius:999px; background:#dcfce7; color:#15803d; font-size:11px; font-weight:800; }
.at-badge-arch { display:inline-block; padding:3px 9px; border-radius:999px; background:#f1f5f9; color:#475569; font-size:11px; font-weight:700; }
.at-grid-3 { display:grid; grid-template-columns:1fr 2fr 1fr; gap:14px; margin-bottom:14px; }
.at-sec-editor { background:#f8fafc; border:1px solid #e2e8f0; border-radius:10px; padding:14px 16px; margin-bottom:12px; }
.at-sec-editor label { display:block; font-size:11.5px; font-weight:700; color:#334155; margin-bottom:4px; }
.at-input { width:100%; padding:9px 11px; border:1px solid #cbd5e1; border-radius:8px; font-size:13px; font-family:inherit; box-sizing:border-box; background:#ffffff; }
.at-textarea { width:100%; min-height:110px; padding:10px 12px; border:1px solid #cbd5e1; border-radius:8px; font-size:13px; font-family:inherit; line-height:1.55; box-sizing:border-box; background:#ffffff; resize:vertical; }
@media (max-width: 760px) {
    .at-grid-3 { grid-template-columns:1fr; }
    .at-table { display:block; overflow-x:auto; }
}
</style>

<div class="at-wrap">
    <div class="at-head">
        <div>
            <h1>Terms &amp; Conditions Version Manager</h1>
            <p>Manage published Terms and Conditions versions. Publishing a new version preserves all prior versions and historical signed contracts unchanged.</p>
        </div>
        <div style="display:flex; gap:10px; flex-wrap:wrap;">
            <a href="<?= BASE_URL ?>terms.php" target="_blank" style="display:inline-flex; align-items:center; gap:6px; padding:9px 14px; border-radius:9px; border:1px solid #cbd5e1; background:#ffffff; color:#0f172a; font-size:13px; font-weight:700; text-decoration:none;">
                <i class="fa-solid fa-up-right-from-square"></i> Preview Active Public Page
            </a>
            <a href="<?= BASE_URL ?>admin/settings.php" style="display:inline-flex; align-items:center; gap:6px; padding:9px 14px; border-radius:9px; border:1px solid #cbd5e1; background:#f8fafc; color:#334155; font-size:13px; font-weight:700; text-decoration:none;">
                <i class="fa-solid fa-gear"></i> Fleet Settings
            </a>
        </div>
    </div>

    <div style="background:#eff6ff; border:1px solid #bfdbfe; border-left:4px solid #0284c7; border-radius:10px; padding:13px 16px; margin-bottom:20px; font-size:13px; color:#1e3a8a; line-height:1.55;">
        <strong><i class="fa-solid fa-shield-halved"></i> Immutability Guarantee:</strong>
        Published Terms versions cannot be edited in place. When business leadership approves updates (such as replacing <strong>For Admin/Business Approval</strong> items with approved rules), publish a new version below. Existing bookings and Rental Contracts continue pointing permanently to the exact version the renter accepted.
    </div>

    <!-- Published Versions History -->
    <div class="at-card">
        <h2><i class="fa-solid fa-clock-rotate-left" style="color:#0284c7;"></i> Published Version History</h2>
        <table class="at-table">
            <thead>
                <tr>
                    <th>Version</th>
                    <th>Status</th>
                    <th>Effective Date</th>
                    <th>Published By &amp; Date</th>
                    <th>Bookings Accepted</th>
                    <th>Contracts Linked</th>
                    <th>Action</th>
                </tr>
            </thead>
            <tbody>
                <?php foreach ($allVersions as $v): ?>
                    <tr>
                        <td>
                            <strong style="color:#0f172a;"><?= e($v['version_code']) ?></strong>
                            <?php if (!empty($v['summary_of_changes'])): ?>
                                <div style="font-size:11.5px; color:#64748b; max-width:300px; margin-top:2px;"><?= e($v['summary_of_changes']) ?></div>
                            <?php endif; ?>
                        </td>
                        <td>
                            <?php if (!empty($v['is_active'])): ?>
                                <span class="at-badge-active">Active</span>
                            <?php else: ?>
                                <span class="at-badge-arch">Archived (Immutable)</span>
                            <?php endif; ?>
                        </td>
                        <td><?= date('M j, Y', strtotime($v['effective_date'])) ?></td>
                        <td>
                            <div><?= e($v['published_by_name'] ?: 'Administration') ?></div>
                            <div style="font-size:11.5px; color:#64748b;"><?= date('M j, Y · g:i A', strtotime($v['published_at'])) ?> PHT</div>
                        </td>
                        <td><strong><?= (int)($v['bookings_count'] ?? 0) ?></strong></td>
                        <td><strong><?= (int)($v['contracts_count'] ?? 0) ?></strong></td>
                        <td>
                            <a href="<?= BASE_URL ?>terms.php?version=<?= urlencode($v['version_code']) ?>" target="_blank" style="display:inline-flex; align-items:center; gap:5px; padding:6px 11px; border-radius:7px; border:1px solid #cbd5e1; background:#ffffff; color:#0284c7; font-size:12px; font-weight:700; text-decoration:none;">
                                <i class="fa-regular fa-eye"></i> View
                            </a>
                        </td>
                    </tr>
                <?php endforeach; ?>
            </tbody>
        </table>
    </div>

    <!-- Publish New Version Form -->
    <div class="at-card">
        <h2><i class="fa-solid fa-file-circle-plus" style="color:#0284c7;"></i> Publish New Terms &amp; Conditions Version</h2>
        <p style="font-size:13px; color:#64748b; margin:0 0 16px;">
            Pre-populated from current active Version <strong><?= e($activeTerms['version_code'] ?? 'v1.0') ?></strong>. Update any approved sections and publish under a new version code. Do not invent unapproved fees or legal claims — keep undecided clauses marked <strong>For Admin/Business Approval</strong>.
        </p>

        <form method="post" action="<?= BASE_URL ?>admin/terms.php">
            <?= csrf_field() ?>
            <input type="hidden" name="action" value="publish_version">

            <div class="at-grid-3">
                <div>
                    <label style="display:block; font-size:12px; font-weight:700; color:#334155; margin-bottom:4px;">New Version Code *</label>
                    <input type="text" name="version_code" class="at-input" required maxlength="32" value="<?= e($suggestedCode) ?>" placeholder="e.g. v1.1">
                </div>
                <div>
                    <label style="display:block; font-size:12px; font-weight:700; color:#334155; margin-bottom:4px;">Document Title *</label>
                    <input type="text" name="title" class="at-input" required maxlength="180" value="<?= e($activeTerms['title'] ?? 'DriveSphere Vehicle Rental Terms and Conditions') ?>">
                </div>
                <div>
                    <label style="display:block; font-size:12px; font-weight:700; color:#334155; margin-bottom:4px;">Effective Date *</label>
                    <input type="date" name="effective_date" class="at-input" required value="<?= date('Y-m-d') ?>">
                </div>
            </div>

            <div style="margin-bottom:18px;">
                <label style="display:block; font-size:12px; font-weight:700; color:#334155; margin-bottom:4px;">Summary of Changes (shown in version log)</label>
                <input type="text" name="summary_of_changes" class="at-input" maxlength="500" placeholder="e.g. Updated Section 9 fuel policy and Section 16 cancellation rules per management approval.">
            </div>

            <div style="margin-bottom:16px;">
                <div style="font-size:12px; font-weight:800; text-transform:uppercase; letter-spacing:0.05em; color:#64748b; margin-bottom:10px;">
                    All 20 Required Sections
                </div>
                <?php foreach ($sections as $idx => $sec): ?>
                    <div class="at-sec-editor">
                        <input type="hidden" name="sec_slug[]" value="<?= e($sec['slug'] ?? ('section-' . ($idx + 1))) ?>">
                        <div style="display:flex; justify-content:space-between; align-items:center; gap:10px; margin-bottom:8px;">
                            <span style="font-size:12px; font-weight:800; color:#0369a1;">SECTION <?= $idx + 1 ?></span>
                            <?php if (stripos((string)($sec['body'] ?? ''), 'For Admin/Business Approval') !== false): ?>
                                <span style="font-size:11px; font-weight:700; color:#b45309; background:#fef3c7; padding:2px 8px; border-radius:999px;">Contains "For Admin/Business Approval"</span>
                            <?php endif; ?>
                        </div>
                        <div style="margin-bottom:8px;">
                            <label>Section Title</label>
                            <input type="text" name="sec_title[]" class="at-input" required value="<?= e($sec['title'] ?? '') ?>">
                        </div>
                        <div>
                            <label>Section Content</label>
                            <textarea name="sec_body[]" class="at-textarea" required><?= e($sec['body'] ?? '') ?></textarea>
                        </div>
                    </div>
                <?php endforeach; ?>
            </div>

            <div style="display:flex; justify-content:flex-end; gap:10px; align-items:center; flex-wrap:wrap;">
                <span style="font-size:12px; color:#64748b;">Existing signed contracts will remain linked to their original accepted version.</span>
                <button type="submit" style="padding:11px 20px; border:none; border-radius:9px; background:#0284c7; color:#ffffff; font-size:13.5px; font-weight:800; cursor:pointer;">
                    <i class="fa-solid fa-cloud-arrow-up"></i> Publish New Active Version
                </button>
            </div>
        </form>
    </div>
</div>

<?php require_once __DIR__ . '/../includes/admin_footer.php'; ?>
