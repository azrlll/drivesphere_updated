<?php
$pageTitle = 'Notifications'; $nav = '';
require_once __DIR__ . '/../includes/admin_header.php';

$allNotifs = $pdo->query("SELECT * FROM notifications WHERE audience='admin' ORDER BY created_at DESC, id DESC LIMIT 50")->fetchAll(PDO::FETCH_ASSOC);
$inq       = $pdo->query("SELECT * FROM inquiries ORDER BY created_at DESC LIMIT 20")->fetchAll(PDO::FETCH_ASSOC);

// Split into Operational Notifications (non-inquiry) and Inquiries (strictly shown ONLY in Inquiries tab)
$isInquiryNotif = static function ($n): bool {
    if (($n['type'] ?? '') === 'inquiry') return true;
    $t = strtolower(($n['title'] ?? '') . ' ' . ($n['message'] ?? ''));
    return str_contains($t, 'inquiry') || str_contains($t, 'sent a message');
};

$unreadCount = 0;
$needsAttention = [];
$activityFeed = [];

foreach ($allNotifs as $n) {
    if ($isInquiryNotif($n)) {
        continue; // Keep inquiries strictly inside the Inquiries tab
    }
    if (!$n['is_read']) {
        $unreadCount++;
        $needsAttention[] = $n;
    }
    $activityFeed[] = $n;
}

// Helper to determine icon, badges, and action labels cleanly
function get_notif_meta($n) {
    $t = strtolower($n['title'] . ' ' . $n['message']);
    $type = $n['type'] ?: 'system';
    
    $icon = 'fa-bell';
    $urgency = 'Urgent';
    $category = 'System';
    $ctaText = 'Open &rarr;';
    $secondaryText = 'Dismiss';
    $tag1 = 'Operations';
    $tag2 = 'Fleet Command';

    if ($type === 'inquiry' || str_contains($t, 'inquiry') || str_contains($t, 'contact') || str_contains($t, 'message')) {
        $icon = 'fa-envelope-open-text';
        $urgency = 'Inquiry';
        $category = 'Customer Care';
        $ctaText = 'View Message &rarr;';
        $secondaryText = 'Archive';
        $tag1 = 'Public Portal';
        $tag2 = 'Direct Message';
    } elseif (str_contains($t, 'maintenance') || str_contains($t, 'shop') || str_contains($t, 'brake') || str_contains($t, 'oil')) {
        $icon = 'fa-wrench';
        $urgency = 'Urgent';
        $category = 'Fleet Ops';
        $ctaText = 'Schedule Shop &rarr;';
        $secondaryText = 'Quick View';
        $tag1 = 'Bay Rapid Service';
        $tag2 = 'Turnaround Priority';
    } elseif (str_contains($t, 'authorization') || str_contains($t, 'booking') || str_contains($t, 'requested')) {
        $icon = 'fa-file-circle-check';
        $urgency = 'Pending';
        $category = 'Booking';
        $ctaText = 'Approve Now &rarr;';
        $secondaryText = 'Details';
        $tag1 = 'Instant Booking';
        $tag2 = 'Driver Verified';
    } elseif (str_contains($t, 'damage') || str_contains($t, 'claim') || str_contains($t, 'settlement')) {
        $icon = 'fa-shield-halved';
        $urgency = 'Claim';
        $category = 'Damage Audit';
        $ctaText = 'Review Claim &rarr;';
        $secondaryText = 'Audit Log';
        $tag1 = 'Turn-in Inspection';
        $tag2 = 'Deposit Escrow';
    } elseif (str_contains($t, 'kyc') || str_contains($t, 'identity') || str_contains($t, 'license')) {
        $icon = 'fa-id-card';
        $urgency = 'KYC';
        $category = 'Compliance';
        $ctaText = 'Validate KYC &rarr;';
        $secondaryText = 'Profile';
        $tag1 = 'Government ID';
        $tag2 = 'LTO Verification';
    }

    // Extract reference if present
    if (preg_match('/(DS-[A-Z0-9-]+)/', $n['title'] . ' ' . $n['message'], $m)) {
        $tag1 = 'Ref #' . $m[1];
    }

    return [
        'icon' => $icon,
        'urgency' => $urgency,
        'category' => $category,
        'ctaText' => $ctaText,
        'secondaryText' => $secondaryText,
        'tag1' => $tag1,
        'tag2' => $tag2,
    ];
}

function resolve_notif_url($n, $meta) {
    if (!empty($n['link'])) {
        $lnk = ltrim((string)$n['link'], '/');
        // Never send an admin to a customer-only route (which redirects to customer login.php)
        if (!str_starts_with($lnk, 'customer/')) {
            return str_starts_with($lnk, 'http') ? $lnk : BASE_URL . $lnk;
        }
    }
    return BASE_URL . match ($meta['category'] ?? '') {
        'Fleet Ops'     => 'admin/manage.php?status=maintenance',
        'Damage Audit'  => 'admin/rentals.php?tab=returned',
        'Booking'       => 'admin/requests.php',
        'Compliance'    => 'admin/customers.php',
        'Customer Care' => 'admin/notifications.php#inquiriesSection',
        default         => 'admin/rentals.php',
    };
}
?>

<div class="adm-notif-wrap">
  <!-- Top Header Row -->
  <div class="adm-notif-header-row">
    <h1 class="adm-notif-main-title">System &amp; Operational Notifications</h1>
    <div class="adm-notif-header-tools">
      <button type="button" class="adm-btn-refresh-circle" id="btnRefreshPage" title="Refresh notification feed" aria-label="Refresh feed">
        <i class="fa-solid fa-rotate-right"></i>
      </button>

      <form method="post" action="<?= $A ?>action.php" id="formMarkAllRead" style="margin:0">
        <?= csrf_field() ?>
        <input type="hidden" name="op" value="mark_read">
        <input type="hidden" name="back" value="admin/notifications.php">
        <button type="submit" class="adm-btn-mark-all-pill" id="btnMarkAllRead" title="Mark all notifications as read">
          <i class="fa-solid fa-check-double" style="color:#0284c7"></i>
          <span>Mark All As Read</span>
        </button>
      </form>
    </div>
  </div>

  <!-- Search and Filter Bar -->
  <div class="adm-notif-filter-bar">
    <div class="adm-notif-search-container">
      <i class="fa-solid fa-magnifying-glass adm-notif-search-icon"></i>
      <input type="text" id="notifSearchInput" class="adm-notif-search-input" placeholder="Search notifications by keyword, customer name, plate or booking ref..." autocomplete="off">
    </div>

    <div class="adm-notif-pills-group" id="notifFilterPills">
      <button type="button" class="adm-notif-pill-btn active" data-filter="all">All</button>
      <button type="button" class="adm-notif-pill-btn" data-filter="unread">
        <?php if ($unreadCount > 0): ?><span class="adm-dot-indicator-red"></span><?php endif; ?>
        <span id="pillUnreadLabel">Unread (<?= $unreadCount ?>)</span>
      </button>
      <button type="button" class="adm-notif-pill-btn" data-filter="booking">Bookings</button>
      <button type="button" class="adm-notif-pill-btn" data-filter="fleet">Fleet &amp; Maintenance</button>
      <button type="button" class="adm-notif-pill-btn" data-filter="inquiry" id="pillInquiriesTab">Inquiries (<?= count($inq) ?>)</button>
    </div>
  </div>

  <!-- Section 1: Needs Attention -->
  <section class="adm-notif-section-block" id="sectionNeedsAttention">
    <div class="adm-notif-sec-header">
      <h2 class="adm-notif-sec-heading">Needs Attention</h2>
      <p class="adm-notif-sec-sub">Operational alerts requiring immediate administrative action</p>
    </div>

    <div class="adm-attn-cards-stack" id="attnCardsStack">
      <?php if ($needsAttention): ?>
        <?php foreach ($needsAttention as $idx => $n): 
          $meta = get_notif_meta($n);
          $isOlder = ($idx >= 3);
          $targetUrl = resolve_notif_url($n, $meta);
        ?>
          <div class="adm-attn-card-box <?= $isOlder ? 'adm-older-attn-item' : '' ?>" 
               id="notif-card-<?= (int)$n['id'] ?>"
               style="<?= $isOlder ? 'display:none;' : '' ?>"
               data-id="<?= (int)$n['id'] ?>"
               data-type="<?= e($n['type'] ?: 'fleet') ?>"
               data-read="<?= (int)$n['is_read'] ?>"
               data-search="<?= e(strtolower($n['title'] . ' ' . $n['message'] . ' ' . $meta['tag1'] . ' ' . $meta['tag2'])) ?>">
            
            <div class="adm-attn-card-icon-box">
              <i class="fa-solid <?= e($meta['icon']) ?>"></i>
            </div>

            <div class="adm-attn-card-body">
              <div class="adm-attn-card-title-line">
                <span class="adm-attn-card-title"><?= e($n['title']) ?></span>
                <span class="adm-pill-urgent"><?= e($meta['urgency']) ?></span>
                <span class="adm-pill-category"><?= e($meta['category']) ?></span>
              </div>
              <p class="adm-attn-card-msg"><?= e($n['message']) ?></p>
              <div class="adm-attn-card-meta-line">
                <span class="adm-attn-card-time">
                  <i class="fa-regular fa-clock"></i> <?= date('M j, g:i A', strtotime($n['created_at'])) ?>
                </span>
                <span class="adm-attn-card-chip"><?= e($meta['tag1']) ?></span>
                <span class="adm-attn-card-chip"><?= e($meta['tag2']) ?></span>
              </div>
            </div>

            <div class="adm-attn-card-actions">
              <button type="button" class="adm-btn-card-sec btn-notif-details"
                      data-id="<?= (int)$n['id'] ?>"
                      data-title="<?= e($n['title']) ?>"
                      data-msg="<?= e($n['message']) ?>"
                      data-time="<?= e(date('M j, Y g:i A', strtotime($n['created_at']))) ?>"
                      data-cat="<?= e($meta['category']) ?>"
                      data-urgency="<?= e($meta['urgency']) ?>"
                      data-tag1="<?= e($meta['tag1']) ?>"
                      data-tag2="<?= e($meta['tag2']) ?>"
                      data-url="<?= e($targetUrl) ?>"
                      title="View full notification details">
                Details
              </button>
              
              <a href="<?= e($targetUrl) ?>" class="adm-btn-card-pri btn-notif-cta-read" data-notif-id="<?= (int)$n['id'] ?>" title="Open target page and mark as read">
                <span><?= $meta['ctaText'] ?></span>
              </a>

              <button type="button" class="adm-btn-card-check btn-toggle-read <?= $n['is_read'] ? 'is-checked' : '' ?>" data-id="<?= (int)$n['id'] ?>" title="Mark as read / unread" aria-label="Toggle read status">
                <i class="fa-solid fa-square-check"></i>
              </button>
            </div>
          </div>
        <?php endforeach; ?>
      <?php else: ?>
        <div class="adm-attn-card-box" style="background:#f8fafc;border-style:dashed;">
          <div class="adm-attn-card-icon-box" style="background:#ecfdf5;color:#10b981;">
            <i class="fa-solid fa-circle-check"></i>
          </div>
          <div class="adm-attn-card-body">
            <span class="adm-attn-card-title" style="color:#059669">All operational alerts resolved</span>
            <p class="adm-attn-card-msg" style="margin:2px 0 0">There are no urgent maintenance tasks or pending reservations requiring review at this time.</p>
          </div>
        </div>
      <?php endif; ?>
    </div>

    <?php if (count($needsAttention) > 3): ?>
      <button type="button" class="adm-btn-load-older-pill" id="btnToggleOlderAttn" data-expanded="false">
        <span>Load Older Telemetry Logs (30 Days)</span> <i class="fa-solid fa-chevron-down" style="margin-left:6px;font-size:11px;"></i>
      </button>
    <?php endif; ?>
  </section>

  <!-- Section 2: System Activity Feed -->
  <section class="adm-notif-section-block" id="sectionActivityFeed">
    <div class="adm-notif-sec-header">
      <h2 class="adm-notif-sec-heading">System Activity Feed</h2>
      <p class="adm-notif-sec-sub">(Ordered by latest timestamp)</p>
    </div>

    <div class="adm-feed-cards-stack" id="feedCardsStack">
      <?php if ($activityFeed): ?>
        <?php foreach ($activityFeed as $idx => $n): 
          $meta = get_notif_meta($n);
          $isOlder = ($idx >= 3);
          $targetUrl = resolve_notif_url($n, $meta);
        ?>
          <div class="adm-feed-card-box <?= $isOlder ? 'adm-older-feed-item' : '' ?>" 
               id="feed-card-<?= (int)$n['id'] ?>"
               style="<?= $isOlder ? 'display:none;' : '' ?>"
               data-id="<?= (int)$n['id'] ?>"
               data-type="<?= e($n['type'] ?: 'system') ?>"
               data-read="<?= (int)$n['is_read'] ?>"
               data-search="<?= e(strtolower($n['title'] . ' ' . $n['message'] . ' ' . $meta['tag1'] . ' ' . $meta['tag2'])) ?>">
            
            <div class="adm-feed-card-icon-box">
              <i class="fa-solid <?= e($meta['icon']) ?>"></i>
            </div>

            <div class="adm-feed-card-body">
              <h3 class="adm-feed-card-title"><?= e($n['title']) ?></h3>
              <p class="adm-feed-card-msg"><?= e($n['message']) ?></p>
              <div class="adm-feed-card-pills-row">
                <span class="adm-feed-pill-badge"><?= e($meta['category']) ?></span>
                <span class="adm-feed-pill-badge"><?= e($meta['tag1']) ?></span>
              </div>
            </div>

            <div class="adm-feed-card-right">
              <span class="adm-feed-datetime"><?= strtoupper(date('M j, g:i A', strtotime($n['created_at']))) ?></span>
              
              <button type="button" class="adm-btn-card-check btn-toggle-read <?= $n['is_read'] ? 'is-checked' : '' ?>" data-id="<?= (int)$n['id'] ?>" title="Toggle read" aria-label="Toggle read">
                <i class="fa-solid fa-square-check"></i>
              </button>

              <button type="button" class="adm-btn-card-sec btn-notif-details" style="padding:4px 10px;font-size:11px;"
                      data-id="<?= (int)$n['id'] ?>"
                      data-title="<?= e($n['title']) ?>"
                      data-msg="<?= e($n['message']) ?>"
                      data-time="<?= e(date('M j, Y g:i A', strtotime($n['created_at']))) ?>"
                      data-cat="<?= e($meta['category']) ?>"
                      data-urgency="<?= e($meta['urgency']) ?>"
                      data-tag1="<?= e($meta['tag1']) ?>"
                      data-tag2="<?= e($meta['tag2']) ?>"
                      data-url="<?= e($targetUrl) ?>"
                      title="View full notification details">
                Details
              </button>

              <a href="<?= e($targetUrl) ?>" class="adm-feed-cta-link" title="Open record">
                <span>Open &rarr;</span>
              </a>
            </div>
          </div>
        <?php endforeach; ?>
      <?php else: ?>
        <p class="sub">No notifications.</p>
      <?php endif; ?>
    </div>

    <?php if (count($activityFeed) > 3): ?>
      <button type="button" class="adm-btn-load-older-pill" id="btnToggleOlderFeed" data-expanded="false">
        <span>Load Older Telemetry Logs (30 Days)</span> <i class="fa-solid fa-chevron-down" style="margin-left:6px;font-size:11px;"></i>
      </button>
    <?php endif; ?>
  </section>

  <!-- Section 3: Customer Inquiries (Visible ONLY when Inquiries tab is active) -->
  <section class="adm-inquiries-card" id="inquiriesSection" style="display:none;">
    <h2 class="adm-inquiries-title">Customer Inquiries (from the Contact Support Page)</h2>
    <div class="tbl-wrap">
      <table class="tbl" id="inquiriesTable">
        <thead>
          <tr>
            <th>Date</th>
            <th>Name</th>
            <th>Email</th>
            <th>Topic</th>
            <th>Message</th>
            <th>Attachment</th>
          </tr>
        </thead>
        <tbody>
          <?php foreach ($inq as $i): ?>
            <tr data-search="<?= e(strtolower($i['full_name'] . ' ' . $i['email'] . ' ' . $i['category'] . ' ' . $i['message'])) ?>">
              <td style="white-space:nowrap;color:#64748b"><?= date('M j, g:i A', strtotime($i['created_at'])) ?></td>
              <td><b><?= e($i['full_name']) ?></b><?php if (!empty($i['phone'])): ?><br><small style="color:#64748b"><?= e($i['phone']) ?></small><?php endif; ?></td>
              <td><a href="mailto:<?= e($i['email']) ?>" style="color:#0284c7;text-decoration:none"><?= e($i['email']) ?></a></td>
              <td><span class="adm-pill-category"><?= e(ucfirst($i['category'])) ?></span></td>
              <td style="color:#334155"><?= e($i['message']) ?></td>
              <td style="white-space:nowrap;">
                <?php if (!empty($i['attachment_path'])): ?>
                  <a href="<?= BASE_URL . ltrim($i['attachment_path'], '/') ?>" target="_blank" rel="noopener" class="btn-o btn-sm" style="display:inline-flex;align-items:center;gap:5px;">
                    <i class="fa-solid fa-paperclip"></i> View File
                  </a>
                <?php else: ?>
                  <span style="color:#94a3b8;font-size:12px;">—</span>
                <?php endif; ?>
              </td>
            </tr>
          <?php endforeach; ?>
          <?php if (!$inq): ?>
            <tr><td colspan="6" style="text-align:center;color:#64748b;padding:24px 0">No inquiries yet.</td></tr>
          <?php endif; ?>
        </tbody>
      </table>
    </div>
  </section>
</div>

<script>
document.addEventListener('DOMContentLoaded', function() {
  const searchInput = document.getElementById('notifSearchInput');
  const filterPills = document.querySelectorAll('#notifFilterPills .adm-notif-pill-btn');
  const attnCards = document.querySelectorAll('.adm-attn-card-box');
  const feedCards = document.querySelectorAll('.adm-feed-card-box');
  const inqRows = document.querySelectorAll('#inquiriesTable tbody tr');

  let activeFilter = 'all';
  let searchTerm = '';

  // 1. Refresh Feed Button
  const btnRefresh = document.getElementById('btnRefreshPage');
  if (btnRefresh) {
    btnRefresh.addEventListener('click', function() {
      btnRefresh.style.transform = 'rotate(360deg)';
      setTimeout(() => { window.location.reload(); }, 250);
    });
  }

  // 2. Client-side Search and Filter Engine (Inquiries strictly isolated to Inquiries tab)
  const secAttn = document.getElementById('sectionNeedsAttention');
  const secFeed = document.getElementById('sectionActivityFeed');
  const secInq = document.getElementById('inquiriesSection');

  function applyFilters() {
    const isInquiryTab = (activeFilter === 'inquiry');
    if (secAttn) secAttn.style.display = isInquiryTab ? 'none' : '';
    if (secFeed) secFeed.style.display = isInquiryTab ? 'none' : '';
    if (secInq) secInq.style.display = isInquiryTab ? '' : 'none';

    if (isInquiryTab) {
      if (inqRows.length > 0) {
        inqRows.forEach(row => {
          const text = row.getAttribute('data-search') || '';
          row.style.display = (searchTerm === '' || text.includes(searchTerm)) ? '' : 'none';
        });
      }
      return;
    }

    // Filter Needs Attention
    attnCards.forEach(card => {
      const type = card.getAttribute('data-type') || '';
      const isRead = card.getAttribute('data-read') === '1';
      const text = card.getAttribute('data-search') || '';
      const isOlder = card.classList.contains('adm-older-attn-item');
      const isOlderExpanded = document.getElementById('btnToggleOlderAttn') && document.getElementById('btnToggleOlderAttn').getAttribute('data-expanded') === 'true';

      let matchesFilter = true;
      if (activeFilter === 'unread') {
        matchesFilter = !isRead;
      } else if (activeFilter === 'booking') {
        matchesFilter = (type === 'booking');
      } else if (activeFilter === 'fleet') {
        matchesFilter = (type === 'fleet' || type === 'maintenance');
      }

      let matchesSearch = (searchTerm === '' || text.includes(searchTerm));
      let matchesExpanded = !isOlder || isOlderExpanded || searchTerm !== '' || activeFilter !== 'all';

      card.style.display = (matchesFilter && matchesSearch && matchesExpanded) ? 'flex' : 'none';
    });

    // Filter Activity Feed
    feedCards.forEach(card => {
      const type = card.getAttribute('data-type') || '';
      const isRead = card.getAttribute('data-read') === '1';
      const text = card.getAttribute('data-search') || '';
      const isOlder = card.classList.contains('adm-older-feed-item');
      const isOlderExpanded = document.getElementById('btnToggleOlderFeed') && document.getElementById('btnToggleOlderFeed').getAttribute('data-expanded') === 'true';

      let matchesFilter = true;
      if (activeFilter === 'unread') {
        matchesFilter = !isRead;
      } else if (activeFilter === 'booking') {
        matchesFilter = (type === 'booking');
      } else if (activeFilter === 'fleet') {
        matchesFilter = (type === 'fleet' || type === 'maintenance');
      }

      let matchesSearch = (searchTerm === '' || text.includes(searchTerm));
      let matchesExpanded = !isOlder || isOlderExpanded || searchTerm !== '' || activeFilter !== 'all';

      card.style.display = (matchesFilter && matchesSearch && matchesExpanded) ? 'flex' : 'none';
    });
  }

  // Filter Pills Click Handler
  filterPills.forEach(pill => {
    pill.addEventListener('click', function() {
      filterPills.forEach(p => p.classList.remove('active'));
      pill.classList.add('active');
      activeFilter = pill.getAttribute('data-filter') || 'all';
      applyFilters();
    });
  });

  // Auto-open Inquiries tab if linked via #inquiriesSection or #inquiriesTable
  if (window.location.hash === '#inquiriesSection' || window.location.hash === '#inquiriesTable') {
    const inqPill = document.getElementById('pillInquiriesTab');
    if (inqPill) {
      filterPills.forEach(p => p.classList.remove('active'));
      inqPill.classList.add('active');
      activeFilter = 'inquiry';
    }
  }
  applyFilters();

  // Search Input Handler
  if (searchInput) {
    searchInput.addEventListener('input', function() {
      searchTerm = searchInput.value.trim().toLowerCase();
      applyFilters();
    });
  }

  // 3. Toggle Older Telemetry Logs (Needs Attention)
  const btnToggleOlderAttn = document.getElementById('btnToggleOlderAttn');
  if (btnToggleOlderAttn) {
    btnToggleOlderAttn.addEventListener('click', function() {
      const isExpanded = btnToggleOlderAttn.getAttribute('data-expanded') === 'true';
      btnToggleOlderAttn.setAttribute('data-expanded', !isExpanded);
      btnToggleOlderAttn.querySelector('span').textContent = isExpanded 
        ? 'Load Older Telemetry Logs (30 Days)' 
        : 'Collapse Older Telemetry Logs';
      btnToggleOlderAttn.querySelector('i').style.transform = isExpanded ? 'rotate(0deg)' : 'rotate(180deg)';
      applyFilters();
    });
  }

  // 4. Toggle Older Telemetry Logs (Activity Feed)
  const btnToggleOlderFeed = document.getElementById('btnToggleOlderFeed');
  if (btnToggleOlderFeed) {
    btnToggleOlderFeed.addEventListener('click', function() {
      const isExpanded = btnToggleOlderFeed.getAttribute('data-expanded') === 'true';
      btnToggleOlderFeed.setAttribute('data-expanded', !isExpanded);
      btnToggleOlderFeed.querySelector('span').textContent = isExpanded 
        ? 'Load Older Telemetry Logs (30 Days)' 
        : 'Collapse Older Telemetry Logs';
      btnToggleOlderFeed.querySelector('i').style.transform = isExpanded ? 'rotate(0deg)' : 'rotate(180deg)';
      applyFilters();
    });
  }

  // 5. Checkbox Button: Toggle Read / Unread Status via AJAX
  const csrfToken = document.querySelector('input[name="csrf"]') ? document.querySelector('input[name="csrf"]').value : '';

  document.querySelectorAll('.btn-toggle-read').forEach(btn => {
    btn.addEventListener('click', function(e) {
      e.preventDefault();
      e.stopPropagation();
      const id = btn.getAttribute('data-id');
      if (!id) return;

      const fd = new FormData();
      fd.append('op', 'notif_toggle');
      fd.append('id', id);
      fd.append('csrf', csrfToken);
      fd.append('back', 'admin/notifications.php');

      const isCurrentlyChecked = btn.classList.contains('is-checked');
      btn.disabled = true;

      fetch('<?= $A ?>action.php', {
        method: 'POST',
        headers: { 'X-Requested-With': 'XMLHttpRequest' },
        body: fd
      }).then(r => {
        if (!r.ok) throw new Error('HTTP ' + r.status);
        return r.json();
      }).then(res => {
        btn.disabled = false;
        if (!res || !res.ok) {
          showNotifToast((res && res.error) ? res.error : 'Failed to update notification status. Please try again.');
          return;
        }
        // Automatically reload so Needs Attention, Activity Feed, and counters stay 100% synced
        window.location.reload();
      }).catch(() => {
        btn.disabled = false;
        showNotifToast('Network error: could not update notification status.');
      });
    });
  });

  function showNotifToast(msg) {
    let t = document.getElementById('admNotifToast');
    if (!t) {
      t = document.createElement('div');
      t.id = 'admNotifToast';
      t.style.cssText = 'position:fixed;bottom:24px;right:24px;z-index:9999;background:#0f172a;color:#fff;padding:12px 18px;border-radius:10px;font-size:13px;font-weight:600;box-shadow:0 12px 28px rgba(15,23,42,0.28);max-width:360px;';
      document.body.appendChild(t);
    }
    t.textContent = msg;
    t.style.display = 'block';
    clearTimeout(t._timer);
    t._timer = setTimeout(() => { t.style.display = 'none'; }, 3500);
  }

  // 6. Notification Details Modal (replaces vanish behavior; shows details and working Open link)
  const detailsModal = document.getElementById('notifDetailsModal');
  const ndTitle = document.getElementById('ndModalTitle');
  const ndMsg = document.getElementById('ndModalMsg');
  const ndMeta = document.getElementById('ndModalMeta');
  const ndOpenLink = document.getElementById('ndModalOpenLink');
  const ndCloseBtn = document.getElementById('ndModalClose');

  document.addEventListener('click', function(e) {
    const detBtn = e.target.closest('.btn-notif-details');
    if (detBtn && detailsModal) {
      e.preventDefault();
      e.stopPropagation();
      if (ndTitle) ndTitle.textContent = detBtn.getAttribute('data-title') || 'Notification Details';
      if (ndMsg) ndMsg.textContent = detBtn.getAttribute('data-msg') || '';
      if (ndMeta) {
        const cat = detBtn.getAttribute('data-cat') || 'System';
        const urg = detBtn.getAttribute('data-urgency') || 'Info';
        const tm = detBtn.getAttribute('data-time') || '';
        const t1 = detBtn.getAttribute('data-tag1') || '';
        ndMeta.textContent = `${urg} • ${cat} • ${tm}` + (t1 ? ` • ${t1}` : '');
      }
      if (ndOpenLink) {
        const url = detBtn.getAttribute('data-url') || '<?= $A ?>requests.php';
        ndOpenLink.href = url;
        ndOpenLink.setAttribute('data-notif-id', detBtn.getAttribute('data-id') || '');
      }
      detailsModal.style.display = 'flex';
    }

    // 7. Clicking primary CTA ("Approve Now →", etc.) or modal "Open Target Page" marks notification as read before navigating
    const ctaLink = e.target.closest('.btn-notif-cta-read, #ndModalOpenLink');
    if (ctaLink) {
      const nid = ctaLink.getAttribute('data-notif-id');
      const targetHref = ctaLink.getAttribute('href');
      if (nid && targetHref && targetHref !== '#') {
        e.preventDefault();
        const fd = new FormData();
        fd.append('op', 'notif_dismiss');
        fd.append('id', nid);
        fd.append('csrf', csrfToken);
        fd.append('back', 'admin/notifications.php');
        fetch('<?= $A ?>action.php', {
          method: 'POST',
          headers: { 'X-Requested-With': 'XMLHttpRequest' },
          body: fd,
          keepalive: true
        }).catch(() => {}).finally(() => {
          window.location.href = targetHref;
        });
      }
    }
  });

  if (ndCloseBtn && detailsModal) {
    ndCloseBtn.addEventListener('click', function() { detailsModal.style.display = 'none'; });
    detailsModal.addEventListener('click', function(e) {
      if (e.target === detailsModal) detailsModal.style.display = 'none';
    });
  }
});
</script>

<!-- Notification Details Modal -->
<div id="notifDetailsModal" style="display:none; position:fixed; inset:0; background:rgba(15,23,42,0.55); z-index:9999; align-items:center; justify-content:center; padding:20px; backdrop-filter:blur(2px);">
  <div style="background:#ffffff; width:100%; max-width:520px; border-radius:14px; box-shadow:0 20px 40px rgba(0,0,0,0.2); overflow:hidden;">
    <div style="padding:16px 20px; background:#f8fafc; border-bottom:1px solid #e2e8f0; display:flex; justify-content:space-between; align-items:center;">
      <div>
        <div id="ndModalMeta" style="font-size:11px; font-weight:700; color:#0284c7; text-transform:uppercase; margin-bottom:2px;"></div>
        <h3 id="ndModalTitle" style="margin:0; font-size:16px; font-weight:800; color:#0f172a;"></h3>
      </div>
      <button type="button" id="ndModalClose" style="background:none; border:none; font-size:20px; color:#64748b; cursor:pointer; padding:4px 8px;">&times;</button>
    </div>
    <div style="padding:20px;">
      <p id="ndModalMsg" style="margin:0; font-size:14px; line-height:1.6; color:#334155;"></p>
    </div>
    <div style="padding:14px 20px; background:#f8fafc; border-top:1px solid #e2e8f0; display:flex; justify-content:flex-end; gap:10px;">
      <button type="button" onclick="document.getElementById('notifDetailsModal').style.display='none'" style="padding:8px 14px; border:1px solid #cbd5e1; background:#ffffff; color:#334155; border-radius:8px; font-size:12.5px; font-weight:600; cursor:pointer;">Close</button>
      <a href="#" id="ndModalOpenLink" style="padding:8px 16px; background:#0284c7; color:#ffffff; text-decoration:none; border-radius:8px; font-size:12.5px; font-weight:700;">Open Target Page &rarr;</a>
    </div>
  </div>
</div>

<?php require __DIR__ . '/../includes/admin_footer.php'; ?>
