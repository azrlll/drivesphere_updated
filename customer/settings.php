<?php
require_once __DIR__ . '/../includes/functions.php';
require_customer();
$pdo = getDBConnection();
$customerId = customer_user_id();

$stMe = $pdo->prepare("SELECT * FROM users WHERE id = ?");
$stMe->execute([$customerId]);
$me = $stMe->fetch();

if (!$me) {
    logout_customer();
    flash_set('error', 'Please log in to your account.');
    redirect('login.php');
}

// Handle AJAX updates or full form POST
if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST') {
    csrf_check('customer/settings.php');

    $isAjax = !empty($_POST['ajax']) || (!empty($_SERVER['HTTP_X_REQUESTED_WITH']) && strtolower($_SERVER['HTTP_X_REQUESTED_WITH']) === 'xmlhttprequest');

    // Quick Full Name save triggered by the "Done" button next to Full Name
    if (!empty($_POST['quick_save_name'])) {
        $name = trim($_POST['full_name'] ?? '');
        if ($name === '' || strlen($name) > 100) {
            header('Content-Type: application/json');
            echo json_encode(['success' => false, 'error' => 'Please enter a valid full name.']);
            exit;
        }
        $parts = explode(' ', $name, 2);
        $firstName = $parts[0];
        $lastName = $parts[1] ?? '-';
        $pdo->prepare("UPDATE users SET first_name=?, last_name=? WHERE id=?")->execute([$firstName, $lastName, $me['id']]);
        $displayName = $firstName . ($lastName !== '-' ? ' ' . $lastName : '');
        $_SESSION['customer_user_name'] = $displayName;
        $_SESSION['user_name'] = $displayName;
        header('Content-Type: application/json');
        echo json_encode([
            'success' => true,
            'message' => 'Full Name saved as "' . $displayName . '".',
            'user_name' => $displayName,
        ]);
        exit;
    }

    $name          = trim($_POST['full_name'] ?? '');
    $email         = trim($_POST['email'] ?? '');
    $phone         = trim($_POST['phone'] ?? '');
    $address       = trim($_POST['address'] ?? '');
    $licenseNumber = strtoupper(trim($_POST['license_number'] ?? ''));

    // Philippine mobile/landline format validation (optional field)
    $normalizedPhone = ($phone === '') ? null : (normalize_ph_mobile($phone) ?? (is_valid_ph_phone($phone) ? $phone : null));
    $isPhoneValid = ($phone === '') || ($normalizedPhone !== null);

    // Validate license identification if provided
    $isLicenseValid = ($licenseNumber === '') || preg_match('/^[A-Za-z0-9\-]{5,30}$/', $licenseNumber);

    // Duplicate email validation excluding current user
    $dup = $pdo->prepare("SELECT id FROM users WHERE email = ? AND id <> ?");
    $dup->execute([$email, $me['id']]);

    if ($name === '' || !filter_var($email, FILTER_VALIDATE_EMAIL)) {
        if ($isAjax) {
            header('Content-Type: application/json');
            echo json_encode(['success' => false, 'error' => 'Please provide a valid full name and email address.']);
            exit;
        }
        flash_set('error', 'Please provide a valid full name and email address.');
    } elseif (!$isPhoneValid) {
        $errMsg = 'Please enter a valid Philippine phone number (e.g., +639171234567 or 09171234567) or leave it blank.';
        if ($isAjax) {
            header('Content-Type: application/json');
            echo json_encode(['success' => false, 'error' => $errMsg]);
            exit;
        }
        flash_set('error', $errMsg);
    } elseif (!$isLicenseValid) {
        $errMsg = 'Please enter a valid driver\'s license number (5–30 alphanumeric characters or hyphens, e.g., N02-14-048291).';
        if ($isAjax) {
            header('Content-Type: application/json');
            echo json_encode(['success' => false, 'error' => $errMsg]);
            exit;
        }
        flash_set('error', $errMsg);
    } elseif ($dup->fetch()) {
        if ($isAjax) {
            header('Content-Type: application/json');
            echo json_encode(['success' => false, 'error' => 'That email address is already in use by another account.']);
            exit;
        }
        flash_set('error', 'That email address is already in use by another account.');
    } else {
        $parts = explode(' ', $name, 2);
        $firstName = $parts[0];
        $lastName = $parts[1] ?? '-';

        // Avatar handling
        $avatarPath = $me['avatar'] ?? null;
        if (!empty($_POST['remove_avatar']) && $_POST['remove_avatar'] === '1') {
            if ($avatarPath && file_exists(__DIR__ . '/../' . $avatarPath)) {
                @unlink(__DIR__ . '/../' . $avatarPath);
            }
            $avatarPath = null;
        }

        if (isset($_FILES['avatar_file']) && $_FILES['avatar_file']['error'] === UPLOAD_ERR_OK) {
            $file = $_FILES['avatar_file'];
            $ext  = strtolower(pathinfo($file['name'], PATHINFO_EXTENSION));
            if (in_array($ext, ['jpg', 'jpeg', 'png', 'webp'], true)) {
                $dir = __DIR__ . '/../uploads/avatars';
                if (!is_dir($dir)) {
                    @mkdir($dir, 0775, true);
                }
                if ($avatarPath && file_exists(__DIR__ . '/../' . $avatarPath)) {
                    @unlink(__DIR__ . '/../' . $avatarPath);
                }
                $newFileName = 'avatar_' . $me['id'] . '_' . time() . '.' . $ext;
                $dest = $dir . '/' . $newFileName;
                if (move_uploaded_file($file['tmp_name'], $dest)) {
                    $avatarPath = 'uploads/avatars/' . $newFileName;
                }
            }
        }

        $phoneToSave = $normalizedPhone;
        $licenseToSave = $licenseNumber !== '' ? $licenseNumber : null;
        $addressToSave = $address !== '' ? $address : null;
        $up = $pdo->prepare("UPDATE users SET first_name=?, last_name=?, email=?, phone=?, address=?, license_number=?, avatar=? WHERE id=?");
        $up->execute([$firstName, $lastName, $email, $phoneToSave, $addressToSave, $licenseToSave, $avatarPath, $me['id']]);

        $displayName = $firstName . ($lastName !== '-' ? ' ' . $lastName : '');
        $_SESSION['customer_user_name'] = $displayName;
        $_SESSION['customer_user_email'] = $email;
        $_SESSION['user_name'] = $displayName;
        $_SESSION['user_email'] = $email;
        if ($avatarPath) {
            $_SESSION['user_avatar'] = $avatarPath;
        } else {
            unset($_SESSION['user_avatar']);
        }

        if ($isAjax) {
            header('Content-Type: application/json');
            echo json_encode([
                'success'        => true,
                'message'        => 'Settings updated successfully.',
                'user_name'      => $displayName,
                'user_email'     => $email,
                'phone'          => $phoneToSave ?? '',
                'license_number' => $licenseToSave ?? '',
                'avatar'         => $avatarPath,
                'avatar_url'     => $avatarPath ? (BASE_URL . $avatarPath . '?v=' . time()) : ''
            ]);
            exit;
        }

        flash_set('success', 'Your account settings have been saved successfully.');
        redirect('customer/settings.php');
    }
}

// Include customer layout header
$pageTitle = 'Account Settings';
$nav = '';
require_once __DIR__ . '/../includes/customer_header.php';

$userFullName = trim(($me['first_name'] ?? '') . ' ' . (($me['last_name'] ?? '') === '-' ? '' : ($me['last_name'] ?? '')));
$userPhone    = trim($me['phone'] ?? '');
$userAddress  = trim($me['address'] ?? '');
$userLicense  = trim($me['license_number'] ?? '');
$userEmail    = trim($me['email'] ?? '');

$hasAvatar      = !empty($me['avatar']) && file_exists(__DIR__ . '/../' . $me['avatar']);
$avatarUrl      = $hasAvatar ? (BASE_URL . ltrim($me['avatar'], '/') . '?v=' . filemtime(__DIR__ . '/../' . $me['avatar'])) : '';
$avatarFileName = $hasAvatar ? basename($me['avatar']) : 'No image selected yet';
$avatarMeta     = $hasAvatar ? 'Custom photo uploaded • Active' : 'No file chosen • PNG or JPG max 4MB';
?>

<!-- Top Breadcrumbs Bar -->
<div class="settings-top-bar">
    <a href="<?= $C ?>dashboard.php" class="settings-back-link">
        <i class="fa-solid fa-arrow-left"></i> Back to Dashboard
    </a>
</div>

<!-- Account Settings Main Card -->
<div class="settings-main-card">
    <h1 class="settings-header-title">Account Settings</h1>
    <p class="settings-header-sub">Update your personal profile details, license number, and avatar.</p>

    <form method="post" action="<?= $C ?>settings.php" enctype="multipart/form-data" id="settingsForm">
        <?= csrf_field() ?>
        <input type="hidden" name="remove_avatar" id="removeAvatarInput" value="0">

        <!-- Row 1: Full Name (with live DB-saving "Done" button) -->
        <div class="settings-row">
            <div class="settings-row-label">
                <h4>Full Name</h4>
                <p>Official government ID name</p>
            </div>
            <div class="settings-input-group">
                <div class="settings-input-box">
                    <input type="text" name="full_name" id="inputFullName" value="<?= e($userFullName) ?>" required autocomplete="name" placeholder="Enter your full name">
                    <i class="fa-regular fa-user"></i>
                </div>
                <button type="button" class="badge-done" id="btnDoneName" title="Save your full name to your profile">
                    <i class="fa-solid fa-check"></i> <span id="doneNameText">Done</span>
                </button>
            </div>
        </div>

        <!-- Row 2: Phone Number (no OTP verification) -->
        <div class="settings-row">
            <div class="settings-row-label">
                <h4>Phone Number</h4>
                <p>Contact number for reservation updates</p>
            </div>
            <div class="settings-input-group">
                <div class="settings-input-box">
                    <input type="tel" name="phone" id="inputPhone" value="<?= e($userPhone) ?>" maxlength="20" autocomplete="tel" placeholder="e.g. +639171234567">
                    <i class="fa-solid fa-mobile-screen"></i>
                </div>
            </div>
        </div>

        <!-- Row 3: License Identification -->
        <div class="settings-row">
            <div class="settings-row-label">
                <h4>License Identification</h4>
                <p>Philippine LTO or valid driver's license</p>
            </div>
            <div class="settings-input-group">
                <div class="settings-input-box">
                    <input type="text" name="license_number" id="inputLicense" value="<?= e($userLicense) ?>" maxlength="30" placeholder="Enter license number (e.g. N02-14-048291)">
                    <i class="fa-regular fa-id-card"></i>
                </div>
                <span class="<?= $userLicense !== '' ? 'badge-verified-green' : 'badge-action-unverified' ?>" id="licenseStatusBadge" style="pointer-events:none;">
                    <i class="fa-solid <?= $userLicense !== '' ? 'fa-circle-check' : 'fa-id-badge' ?>"></i>
                    <span><?= $userLicense !== '' ? 'Saved' : 'Not Provided' ?></span>
                </span>
            </div>
        </div>

        <!-- Row 4: Profile Picture -->
        <div class="settings-row">
            <div class="settings-row-label">
                <h4>Profile Picture</h4>
                <p>PNG or JPG max 4MB size</p>
            </div>
            <div class="settings-avatar-card">
                <div class="settings-avatar-preview" id="avatarPreviewBox" style="cursor:pointer;" title="Click to choose a photo">
                    <?php if ($hasAvatar): ?>
                        <img src="<?= $avatarUrl ?>" alt="Profile Preview" class="settings-avatar-img" id="avatarPreviewImg" style="width:100%;height:100%;object-fit:cover;border-radius:50%;">
                        <div id="avatarPlaceholder" style="display:none;width:100%;height:100%;align-items:center;justify-content:center;background:#e0f2fe;border-radius:50%;color:#0284c7;">
                            <i class="fa-regular fa-user" style="font-size:24px;"></i>
                        </div>
                    <?php else: ?>
                        <img src="" alt="Profile Preview" class="settings-avatar-img" id="avatarPreviewImg" style="display:none;width:100%;height:100%;object-fit:cover;border-radius:50%;">
                        <div id="avatarPlaceholder" style="width:100%;height:100%;display:flex;align-items:center;justify-content:center;background:#e0f2fe;border-radius:50%;color:#0284c7;">
                            <i class="fa-regular fa-user" style="font-size:24px;"></i>
                        </div>
                    <?php endif; ?>
                    <span class="settings-cam-badge"><i class="fa-solid fa-camera"></i></span>
                </div>

                <div class="settings-avatar-info">
                    <div class="settings-avatar-filename" id="avatarFileName"><?= e($avatarFileName) ?></div>
                    <div class="settings-avatar-meta" id="avatarMeta"><?= e($avatarMeta) ?></div>
                    <div class="settings-avatar-btns">
                        <label class="btn-photo-change" style="cursor:pointer;">
                            <i class="fa-solid fa-upload"></i> <span id="btnPhotoText"><?= $hasAvatar ? 'Change Photo' : 'Choose Photo' ?></span>
                            <input type="file" name="avatar_file" id="avatarFileInput" accept="image/png,image/jpeg,image/webp" style="display:none">
                        </label>
                        <button type="button" class="btn-photo-remove" id="btnRemovePhoto" style="<?= $hasAvatar ? '' : 'display:none;' ?>">Remove</button>
                    </div>
                </div>
            </div>
        </div>

        <!-- Row 5: Contact Email (no email verification modal) -->
        <div class="settings-row">
            <div class="settings-row-label">
                <h4>Contact Email</h4>
                <p>Primary billing &amp; booking notifications</p>
            </div>
            <div class="settings-input-group">
                <div class="settings-input-box">
                    <input type="email" name="email" id="inputEmail" value="<?= e($userEmail) ?>" required autocomplete="email" placeholder="name@domain.com">
                    <i class="fa-regular fa-envelope"></i>
                </div>
            </div>
        </div>

        <!-- Row 6: Residential Address (used for Rental Contracts) -->
        <div class="settings-row">
            <div class="settings-row-label">
                <h4>Residential Address</h4>
                <p>Printed on confirmed vehicle rental contracts</p>
            </div>
            <div class="settings-input-group">
                <div class="settings-input-box">
                    <input type="text" name="address" id="inputAddress" value="<?= e($userAddress) ?>" maxlength="255" placeholder="Street, Barangay, City / Province">
                    <i class="fa-solid fa-location-dot"></i>
                </div>
            </div>
        </div>

        <!-- Footer Actions Bar -->
        <div class="settings-card-foot" style="justify-content: space-between; flex-wrap:wrap; gap:10px;">
            <a href="<?= $C ?>documents.php" style="display:inline-flex; align-items:center; gap:6px; color:#0284c7; font-weight:700; text-decoration:none; font-size:13px;">
                <i class="fa-solid fa-id-card-clip"></i> Manage Verification &amp; Required Documents &rarr;
            </a>
            <div class="settings-foot-actions">
                <a href="<?= $C ?>dashboard.php" class="btn-settings-cancel">Cancel</a>
                <button type="submit" class="btn-settings-save" id="btnSaveChanges">
                    <i class="fa-solid fa-check"></i> Save Changes
                </button>
            </div>
        </div>
    </form>
</div>

<!-- Floating Toast Feedback Banner -->
<div class="settings-toast success" id="settingsToast">
    <i class="fa-solid fa-circle-check" style="font-size:16px;"></i>
    <span id="toastMessage">Changes saved.</span>
</div>

<script>
document.addEventListener('DOMContentLoaded', function () {
    const toast = document.getElementById('settingsToast');
    const toastMsg = document.getElementById('toastMessage');
    const settingsForm = document.getElementById('settingsForm');
    const csrfInput = settingsForm ? settingsForm.querySelector('input[name="csrf"]') : null;
    let toastTimer = null;

    function showToast(message, isSuccess = true) {
        if (!toast || !toastMsg) return;
        toastMsg.textContent = message;
        toast.className = 'settings-toast ' + (isSuccess ? 'success' : 'error');
        toast.classList.add('show');
        clearTimeout(toastTimer);
        toastTimer = setTimeout(() => {
            toast.classList.remove('show');
        }, 3200);
    }

    function updateNavProfileText(name, email) {
        const whoB = document.querySelector('#accMenu .who-info b');
        const whoSpan = document.querySelector('#accMenu .who-info span');
        if (whoB && name) whoB.textContent = name;
        if (whoSpan && email) whoSpan.textContent = email;
    }

    // 1. Full Name "Done" Button — saves directly to MySQL via AJAX
    const btnDoneName = document.getElementById('btnDoneName');
    const inputFullName = document.getElementById('inputFullName');
    if (btnDoneName && inputFullName) {
        btnDoneName.addEventListener('click', function () {
            const val = inputFullName.value.trim();
            if (val === '') {
                showToast('Please enter your full name.', false);
                inputFullName.focus();
                return;
            }
            btnDoneName.disabled = true;
            btnDoneName.innerHTML = '<i class="fa-solid fa-spinner fa-spin"></i> <span>Saving...</span>';

            const fd = new FormData();
            fd.append('csrf', csrfInput ? csrfInput.value : '');
            fd.append('ajax', '1');
            fd.append('quick_save_name', '1');
            fd.append('full_name', val);

            fetch(settingsForm.action, { method: 'POST', body: fd })
                .then(res => res.json())
                .then(data => {
                    btnDoneName.disabled = false;
                    if (data.success) {
                        btnDoneName.innerHTML = '<i class="fa-solid fa-circle-check"></i> <span>Saved!</span>';
                        btnDoneName.style.background = '#d1fae5';
                        btnDoneName.style.borderColor = '#10b981';
                        updateNavProfileText(data.user_name, null);
                        showToast('✓ ' + (data.message || 'Full name saved to database.'));
                        setTimeout(() => {
                            btnDoneName.innerHTML = '<i class="fa-solid fa-check"></i> <span id="doneNameText">Done</span>';
                            btnDoneName.style.background = '#ecfdf5';
                            btnDoneName.style.borderColor = '#a7f3d0';
                        }, 1800);
                    } else {
                        btnDoneName.innerHTML = '<i class="fa-solid fa-check"></i> <span id="doneNameText">Done</span>';
                        showToast(data.error || 'Could not save name.', false);
                    }
                })
                .catch(() => {
                    btnDoneName.disabled = false;
                    btnDoneName.innerHTML = '<i class="fa-solid fa-check"></i> <span id="doneNameText">Done</span>';
                    showToast('Network error saving name.', false);
                });
        });
    }

    // 2. Profile Picture Upload & Live Header Synchronization
    const fileInput = document.getElementById('avatarFileInput');
    const previewImg = document.getElementById('avatarPreviewImg');
    const placeholder = document.getElementById('avatarPlaceholder');
    const previewBox = document.getElementById('avatarPreviewBox');
    const fileNameEl = document.getElementById('avatarFileName');
    const metaEl = document.getElementById('avatarMeta');
    const btnPhotoText = document.getElementById('btnPhotoText');
    const btnRemove = document.getElementById('btnRemovePhoto');
    const removeInput = document.getElementById('removeAvatarInput');
    const navCustomerAvatar = document.getElementById('navCustomerAvatar');
    const menuCustomerAvatar = document.getElementById('menuCustomerAvatar');

    function updateNavAvatars(imgUrl) {
        if (imgUrl) {
            if (navCustomerAvatar) navCustomerAvatar.innerHTML = '<img src="' + imgUrl + '" alt="Profile" style="width:100%;height:100%;object-fit:cover;border-radius:50%;display:block;">';
            if (menuCustomerAvatar) menuCustomerAvatar.innerHTML = '<img src="' + imgUrl + '" alt="Profile" style="width:100%;height:100%;object-fit:cover;border-radius:50%;display:block;">';
        } else {
            if (navCustomerAvatar) navCustomerAvatar.innerHTML = '<svg viewBox="0 0 32 32" fill="none" style="width:100%;height:100%;display:block;"><circle cx="16" cy="16" r="16" fill="#0284c7"/><circle cx="16" cy="12" r="5.5" fill="#ffffff"/><path d="M6 28c0-5.523 4.477-10 10-10s10 4.477 10 10" fill="#ffffff"/></svg>';
            if (menuCustomerAvatar) menuCustomerAvatar.innerHTML = '<svg viewBox="0 0 40 40" fill="none" style="width:100%;height:100%;display:block;border-radius:50%;"><circle cx="20" cy="20" r="20" fill="#e0f2fe"/><circle cx="20" cy="15" r="7" fill="#0284c7"/><path d="M7 36c0-7.18 5.82-13 13-13s13 5.82 13 13" fill="#0284c7"/></svg>';
        }
    }

    if (previewBox && fileInput) {
        previewBox.addEventListener('click', () => fileInput.click());
    }

    if (fileInput) {
        fileInput.addEventListener('change', function (e) {
            const file = e.target.files[0];
            if (!file) return;
            if (file.size > 4 * 1024 * 1024) {
                showToast('Selected file exceeds 4MB limit.', false);
                fileInput.value = '';
                return;
            }
            const reader = new FileReader();
            reader.onload = function (evt) {
                previewImg.src = evt.target.result;
                previewImg.style.display = 'block';
                if (placeholder) placeholder.style.display = 'none';
                fileNameEl.textContent = file.name;
                metaEl.textContent = 'Selected: ' + (file.size / (1024 * 1024)).toFixed(1) + ' MB • Click Save Changes to persist';
                if (btnPhotoText) btnPhotoText.textContent = 'Change Photo';
                if (btnRemove) btnRemove.style.display = 'inline-block';
                if (removeInput) removeInput.value = '0';
                updateNavAvatars(evt.target.result);
            };
            reader.readAsDataURL(file);
        });
    }

    if (btnRemove) {
        btnRemove.addEventListener('click', function (e) {
            e.stopPropagation();
            if (fileInput) fileInput.value = '';
            if (previewImg) { previewImg.src = ''; previewImg.style.display = 'none'; }
            if (placeholder) placeholder.style.display = 'flex';
            fileNameEl.textContent = 'No image selected yet';
            metaEl.textContent = 'No file chosen • PNG or JPG max 4MB';
            if (btnPhotoText) btnPhotoText.textContent = 'Choose Photo';
            btnRemove.style.display = 'none';
            if (removeInput) removeInput.value = '1';
            updateNavAvatars(null);
            showToast('Photo marked for removal. Click Save Changes to persist.');
        });
    }

    // 3. Full Form Save Handler
    const btnSaveChanges = document.getElementById('btnSaveChanges');
    const inputPhone = document.getElementById('inputPhone');
    const inputLicense = document.getElementById('inputLicense');
    const licenseBadge = document.getElementById('licenseStatusBadge');

    if (settingsForm) {
        settingsForm.addEventListener('submit', function (e) {
            e.preventDefault();
            const origHtml = btnSaveChanges.innerHTML;
            btnSaveChanges.disabled = true;
            btnSaveChanges.innerHTML = '<i class="fa-solid fa-spinner fa-spin"></i> Saving...';

            const formData = new FormData(settingsForm);
            formData.append('ajax', '1');

            fetch(settingsForm.action, { method: 'POST', body: formData })
                .then(res => res.json())
                .then(data => {
                    btnSaveChanges.disabled = false;
                    btnSaveChanges.innerHTML = origHtml;
                    if (data.success) {
                        showToast('✓ ' + (data.message || 'Changes saved successfully!'));
                        updateNavProfileText(data.user_name, data.user_email);
                        if (typeof data.phone === 'string' && inputPhone) inputPhone.value = data.phone;
                        if (typeof data.license_number === 'string' && inputLicense) {
                            inputLicense.value = data.license_number;
                            if (licenseBadge) {
                                if (data.license_number !== '') {
                                    licenseBadge.className = 'badge-verified-green';
                                    licenseBadge.innerHTML = '<i class="fa-solid fa-circle-check"></i> <span>Saved</span>';
                                } else {
                                    licenseBadge.className = 'badge-action-unverified';
                                    licenseBadge.innerHTML = '<i class="fa-solid fa-id-badge"></i> <span>Not Provided</span>';
                                }
                            }
                        }
                        if (data.avatar_url) {
                            updateNavAvatars(data.avatar_url);
                            if (btnPhotoText) btnPhotoText.textContent = 'Change Photo';
                            if (btnRemove) btnRemove.style.display = 'inline-block';
                        } else if (removeInput && removeInput.value === '1') {
                            updateNavAvatars(null);
                        }
                    } else {
                        showToast(data.error || 'Failed to save changes.', false);
                    }
                })
                .catch(() => {
                    settingsForm.submit();
                });
        });
    }
});
</script>

<?php require __DIR__ . '/../includes/customer_footer.php'; ?>
