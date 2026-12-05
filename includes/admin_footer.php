<?php if (empty($fullWidth)): ?>
</div><!-- /.p-wrap -->
<?php endif; ?>
</main>

<footer class="p-foot">
  <div class="p-wrap">
    <div class="p-foot-grid">
      <!-- Left: Logo & Tagline -->
      <div class="p-foot-brand">
        <a href="<?= BASE_URL ?>admin/dashboard.php" class="p-foot-logo">
          <span class="p-foot-logo-box">
            <img src="<?= BASE_URL ?>images/DriveSphere_logo.jpg" alt="DriveSphere Logo">
          </span>
          <span class="p-foot-logo-text">DriveSphere</span>
        </a>
        <p class="p-foot-desc">Your Premier Philippine Vehicle Rental &amp; Smart Fleet Management Platform</p>
      </div>

      <!-- Links 1: About Us -->
      <div class="p-foot-col">
        <h4>ABOUT US</h4>
        <a href="<?= BASE_URL ?>about.php">Our Story</a>
        <a href="<?= BASE_URL ?>admin/manage.php">Fleet Network</a>
      </div>

      <!-- Links 2: Legal & Compliance -->
      <div class="p-foot-col">
        <h4>LEGAL &amp; COMPLIANCE</h4>
        <a href="<?= BASE_URL ?>policies.php">Privacy Policy</a>
      </div>

      <!-- Links 3: Get Help -->
      <div class="p-foot-col">
        <h4>GET HELP</h4>
        <a href="<?= BASE_URL ?>admin/help.php">FAQs &amp; Guide</a>
        <a href="<?= BASE_URL ?>admin/notifications.php#inquiriesSection">Support Inquiries</a>
      </div>
    </div>

    <!-- Contact Details Bar -->
    <div class="p-foot-contact-bar">
      <div class="p-contact-item">
        <i class="fa-solid fa-phone"></i>
        <span>24/7 Hotline: <a href="tel:+63288883748" style="color:inherit;text-decoration:none;"><strong>(02) 8888-DRIVE</strong></a></span>
      </div>
      <div class="p-contact-item">
        <i class="fa-regular fa-envelope"></i>
        <span><a href="mailto:support@drivesphere.ph" style="color:inherit;text-decoration:none;">support@drivesphere.ph</a></span>
      </div>
      <div class="p-contact-item">
        <i class="fa-solid fa-location-dot"></i>
        <span>BGC, Taguig City, Philippines</span>
      </div>
    </div>

    <!-- Bottom Copyright -->
    <div class="p-foot-bot">
      <span>&copy; 2026 DriveSphere Philippines Inc. All rights reserved.</span>
    </div>
  </div>
</footer>

<script src="<?= BASE_URL ?>js/portal.js?v=<?= filemtime(__DIR__ . '/../js/portal.js') ?>"></script>
<script>
(function() {
  // Always reload if restored from browser back/forward cache
  window.addEventListener('pageshow', function(e) {
    if (e.persisted) window.location.reload();
  });

  var liveUrl = <?= json_encode(BASE_URL . 'admin/live_state.php') ?>;
  var baselineHash = null;
  var pendingReload = false;
  var formDirty = false;
  var isFormPage = /\/admin\/(vehicle_form|settings|damage|record_return)\.php/i.test(window.location.pathname);

  document.addEventListener('input', function(e) {
    if (e.target && e.target.closest && e.target.closest('form[method="post"], form[method="POST"]')) {
      formDirty = true;
    }
  });
  document.addEventListener('submit', function() {
    formDirty = false;
  });

  function hasOpenModalOrFocus() {
    var ae = document.activeElement;
    if (ae && /^(INPUT|TEXTAREA|SELECT)$/.test(ae.tagName)) return true;
    if (formDirty && isFormPage) return true;
    var modals = document.querySelectorAll('#notifDetailsModal, #historyModalBackdrop, #rejectModal, #rejectionModal, #rankingsModal, .modal-backdrop.show');
    for (var i = 0; i < modals.length; i++) {
      var st = window.getComputedStyle(modals[i]);
      if (st.display !== 'none' && st.visibility !== 'hidden' && st.opacity !== '0') return true;
    }
    return false;
  }

  function updateUnreadBadge(unread) {
    var navDot = document.querySelector('#accMenu .dot');
    if (navDot && typeof unread === 'number') {
      navDot.textContent = unread;
      navDot.style.display = unread > 0 ? '' : 'none';
    }
  }

  function checkLiveState(syncOnly) {
    if (document.visibilityState === 'hidden' && !syncOnly) return;
    fetch(liveUrl + '?_=' + Date.now(), { cache: 'no-store', credentials: 'same-origin' })
      .then(function(r) { return r.ok ? r.json() : null; })
      .then(function(data) {
        if (!data || !data.ok || !data.hash) return;
        updateUnreadBadge(data.unread);
        if (baselineHash === null || syncOnly) {
          baselineHash = data.hash;
          return;
        }
        if (data.hash !== baselineHash) {
          if (typeof window.dsOnLiveStateChange === 'function' && window.dsOnLiveStateChange(data) === true) {
            baselineHash = data.hash;
            return;
          }
          if (hasOpenModalOrFocus()) {
            pendingReload = true;
          } else {
            window.location.reload();
          }
        }
      })
      .catch(function() {});
  }

  window.dsRefreshLiveHash = function() {
    checkLiveState(true);
  };

  checkLiveState(true);
  setInterval(function() {
    if (pendingReload && !hasOpenModalOrFocus()) {
      window.location.reload();
      return;
    }
    checkLiveState(false);
  }, 5000);

  document.addEventListener('visibilitychange', function() {
    if (document.visibilityState === 'visible') {
      checkLiveState(false);
    }
  });
})();
</script>
</body>
</html>
