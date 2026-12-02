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
    $name   = trim($_POST['full_name'] ?? '');
    $email  = trim($_POST['email'] ?? '');
    $phone  = trim($_POST['phone'] ?? '');
    $licenseNumber = strtoupper(trim($_POST['license_number'] ?? ''));
    $emailVerified = !empty($_POST['email_verified']) ? 1 : 0;

    // Strict Philippine mobile format validation (+639XXXXXXXXX or 09XXXXXXXXX -> canonical +639XXXXXXXXX)
    $normalizedPhone = ($phone === '') ? null : normalize_ph_mobile($phone);
    $isPhoneValid = ($phone === '') || ($normalizedPhone !== null);

    // NEVER trust client-supplied phone_verified: only preserve DB verified status if phone is unchanged
    $currentNormPhone = normalize_ph_mobile($me['phone'] ?? '');
    $phoneVerified = ($normalizedPhone !== null && $currentNormPhone !== null && $normalizedPhone === $currentNormPhone && ((int)($me['phone_verified'] ?? 0) === 1)) ? 1 : 0;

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
        $errMsg = 'Please enter a valid Philippine mobile number in +639XXXXXXXXX format (e.g., +639171234567) or leave it blank.';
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

        // Check avatar handling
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
            if (in_array($ext, ['jpg', 'jpeg', 'png', 'webp'])) {
                $dir = __DIR__ . '/../uploads/avatars';
                if (!is_dir($dir)) {
                    mkdir($dir, 0777, true);
                }
                // If previous avatar exists, clean it up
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

        // Update MySQL record
        $phoneToSave = $normalizedPhone;
        $licenseToSave = $licenseNumber !== '' ? $licenseNumber : null;
        try {
            $up = $pdo->prepare("UPDATE users SET first_name=?, last_name=?, email=?, phone=?, license_number=?, avatar=?, phone_verified=?, email_verified=? WHERE id=?");
            $up->execute([$firstName, $lastName, $email, $phoneToSave, $licenseToSave, $avatarPath, $phoneVerified, $emailVerified, $me['id']]);
        } catch (PDOException $ex) {
            $up = $pdo->prepare("UPDATE users SET first_name=?, last_name=?, email=?, phone=?, license_number=?, avatar=? WHERE id=?");
            $up->execute([$firstName, $lastName, $email, $phoneToSave, $licenseToSave, $avatarPath, $me['id']]);
        }

        $_SESSION['user_name'] = $firstName . ($lastName !== '-' ? ' ' . $lastName : '');
        $_SESSION['user_email'] = $email;
        if ($avatarPath) {
            $_SESSION['user_avatar'] = $avatarPath;
        } else {
            unset($_SESSION['user_avatar']);
        }

        if ($isAjax) {
            header('Content-Type: application/json');
            echo json_encode([
                'success' => true,
                'message' => 'Settings updated successfully.',
                'user_name' => $_SESSION['user_name'],
                'phone' => $phoneToSave ?? '',
                'phone_verified' => $phoneVerified === 1,
                'avatar' => $avatarPath,
                'avatar_url' => $avatarPath ? (BASE_URL . $avatarPath . '?v=' . time()) : ''
            ]);
            exit;
        }

        flash_set('success', 'Your account settings have been saved successfully.');
        redirect('customer/settings.php');
    }
}

// Include customer layout header (HTML output begins here)
$pageTitle = 'Account Settings';
$nav = '';
require_once __DIR__ . '/../includes/customer_header.php';

// User display values from database (never inject fake default phone/license)
$userFullName = trim(($me['first_name'] ?? '') . ' ' . (($me['last_name'] ?? '') === '-' ? '' : ($me['last_name'] ?? '')));
$userPhone = trim($me['phone'] ?? '');
$userLicense = trim($me['license_number'] ?? '');
$userEmail = trim($me['email'] ?? '');
$phoneVerified = ($userPhone !== '') && ((int)($me['phone_verified'] ?? 0) === 1);
$emailVerified = ($userEmail !== '') && (!isset($me['email_verified']) || (int)$me['email_verified'] === 1);

// Avatar state: empty by default unless user has chosen and saved an image
$hasAvatar = !empty($me['avatar']) && file_exists(__DIR__ . '/../' . $me['avatar']);
$avatarUrl = $hasAvatar ? (BASE_URL . ltrim($me['avatar'], '/') . '?v=' . filemtime(__DIR__ . '/../' . $me['avatar'])) : '';
$avatarFileName = $hasAvatar ? basename($me['avatar']) : 'No image selected yet';
$avatarMeta = $hasAvatar ? 'Custom photo uploaded • Active' : 'No file chosen • PNG or JPG max 4MB';
?>

<!-- Top Breadcrumbs Bar -->
<div class="settings-top-bar">
    <a href="<?= $C ?>dashboard.php" class="settings-back-link">
        <i class="fa-solid fa-arrow-left"></i> Back to Account Profile
    </a>
</div>

<!-- Account Settings Main Card -->
<div class="settings-main-card">
    <h1 class="settings-header-title">Account Settings</h1>
    <p class="settings-header-sub">Update your personal profile details, verified credentials, and avatar.</p>

    <form method="post" action="<?= $C ?>settings.php" enctype="multipart/form-data" id="settingsForm">
        <?= csrf_field() ?>
        <input type="hidden" name="remove_avatar" id="removeAvatarInput" value="0">
        <input type="hidden" name="phone_verified" id="phoneVerifiedInput" value="<?= $phoneVerified ? '1' : '0' ?>">
        <input type="hidden" name="email_verified" id="emailVerifiedInput" value="<?= $emailVerified ? '1' : '0' ?>">

        <!-- Row 1: Full Name -->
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
                <button type="button" class="badge-done" id="btnDoneName" title="Confirm and save your name">
                    <i class="fa-solid fa-check"></i> <span id="doneNameText">Done</span>
                </button>
            </div>
        </div>

        <!-- Row 2: Phone Number -->
        <div class="settings-row">
            <div class="settings-row-label">
                <h4>Phone Number</h4>
                <p>SMS reservation notifications</p>
            </div>
            <div class="settings-input-group">
                <div class="settings-input-box">
                    <input type="tel" name="phone" id="inputPhone" value="<?= e($userPhone) ?>" maxlength="16" autocomplete="tel" placeholder="+639171234567" title="Philippine mobile number in +639XXXXXXXXX format (10 digits after +63)">
                    <i class="fa-solid fa-mobile-screen"></i>
                </div>
                <button type="button" class="<?= $phoneVerified ? 'badge-verified' : 'badge-action-unverified' ?>" id="btnVerifyPhone" title="Click to verify or view status">
                    <i class="fa-solid <?= $phoneVerified ? 'fa-circle-check' : 'fa-shield-halved' ?>" id="phoneVerifyIcon"></i> 
                    <span id="phoneVerifyText"><?= $phoneVerified ? 'Verified' : ($userPhone !== '' ? 'Verify Now' : 'Not Provided') ?></span>
                </button>
            </div>
        </div>

        <!-- Row 2b: License Identification -->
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
                <?php if ($userLicense !== ''): ?>
                    <span class="badge-verified-green" style="pointer-events:none;">
                        <i class="fa-solid fa-circle-check"></i> Saved
                    </span>
                <?php else: ?>
                    <span class="badge-action-unverified" style="pointer-events:none;">
                        <i class="fa-regular fa-id-badge"></i> Not Provided
                    </span>
                <?php endif; ?>
            </div>
        </div>

        <!-- Row 3: Profile Picture (Starts with NO image selected yet by default) -->
        <div class="settings-row">
            <div class="settings-row-label">
                <h4>Profile Picture</h4>
                <p>PNG or JPG max 4MB size</p>
            </div>
            <div class="settings-avatar-card">
                <!-- Circular Avatar Preview Box (Clickable to trigger upload) -->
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

        <!-- Row 4: Contact Email -->
        <div class="settings-row">
            <div class="settings-row-label">
                <h4>Contact Email</h4>
                <p>Primary billing &amp; key deliveries</p>
            </div>
            <div class="settings-input-group">
                <div class="settings-input-box">
                    <input type="email" name="email" id="inputEmail" value="<?= e($userEmail) ?>" required autocomplete="email" placeholder="name@domain.com">
                    <i class="fa-regular fa-envelope"></i>
                </div>
                <button type="button" class="<?= $emailVerified ? 'badge-verified-green' : 'badge-action-unverified' ?>" id="btnVerifyEmail" title="Click to verify or view status">
                    <i class="fa-solid <?= $emailVerified ? 'fa-circle-check' : 'fa-paper-plane' ?>" id="emailVerifyIcon"></i> 
                    <span id="emailVerifyText"><?= $emailVerified ? 'Verified' : 'Verify Email' ?></span>
                </button>
            </div>
        </div>

        <!-- Footer Actions Bar -->
        <div class="settings-card-foot" style="justify-content: flex-end;">
            <div class="settings-foot-actions">
                <a href="<?= $C ?>dashboard.php" class="btn-settings-cancel">Cancel</a>
                <button type="submit" class="btn-settings-save" id="btnSaveChanges">
                    <i class="fa-solid fa-check"></i> Save Changes
                </button>
            </div>
        </div>
    </form>
</div>

<!-- Interactive Verification Modal (Phone / Email OTP Verification) -->
<div class="settings-modal-backdrop" id="verifyModalBackdrop" style="display:none;">
    <div class="settings-modal-box" id="verifyModalBox">
        <div style="display:flex;justify-content:space-between;align-items:flex-start;margin-bottom:16px;">
            <div style="display:flex;align-items:center;gap:12px;">
                <div id="modalIconBox" style="width:42px;height:42px;border-radius:10px;background:#e0f2fe;color:#0284c7;display:flex;align-items:center;justify-content:center;font-size:18px;">
                    <i class="fa-solid fa-shield-halved"></i>
                </div>
                <div>
                    <h3 id="modalTitle" style="font-size:17px;font-weight:700;color:#0f172a;margin:0 0 2px;">Verification Status</h3>
                    <span id="modalTarget" style="font-size:12px;color:#64748b;">+63 917 123 4567</span>
                </div>
            </div>
            <button type="button" id="modalCloseBtn" style="background:none;border:none;color:#94a3b8;font-size:18px;cursor:pointer;padding:4px;">
                <i class="fa-solid fa-xmark"></i>
            </button>
        </div>

        <div id="modalBodyText" style="font-size:13px;color:#475569;line-height:1.55;margin-bottom:20px;">
            Your credentials are authenticated and verified.
        </div>

        <!-- OTP Code Input Row (shown when verifying via server-side 6-digit OTP) -->
        <div id="otpInputRow" style="margin-bottom:20px;display:none;">
            <label id="otpInputLabel" style="display:block;font-size:11px;font-weight:700;color:#64748b;margin-bottom:6px;letter-spacing:0.5px;">ENTER 6-DIGIT VERIFICATION CODE</label>
            <div style="display:flex;gap:10px;align-items:center;">
                <input type="text" id="otpCodeInput" inputmode="numeric" maxlength="6" autocomplete="one-time-code" placeholder="000000" style="flex:1;padding:10px 14px;border:1px solid #cbd5e1;border-radius:8px;font-size:16px;letter-spacing:4px;font-weight:700;text-align:center;">
                <button type="button" id="btnResendOtp" style="background:#f1f5f9;border:1px solid #cbd5e1;border-radius:8px;padding:10px 12px;font-size:12px;font-weight:600;color:#0f172a;cursor:pointer;white-space:nowrap;">
                    Resend Code
                </button>
            </div>
            <div id="otpInfoMsg" style="font-size:11.5px;color:#475569;margin-top:8px;line-height:1.45;">
                Check your <a href="<?= $C ?>notifications.php" target="_blank" style="color:#0284c7;font-weight:600;text-decoration:underline;">Notifications inbox</a> for the 6-digit code (expires in 5 minutes).
            </div>
            <div id="otpErrorMsg" style="display:none;font-size:12px;color:#b91c1c;background:#fef2f2;border:1px solid #fecaca;border-radius:6px;padding:8px 10px;margin-top:8px;font-weight:600;"></div>
        </div>

        <div style="display:flex;justify-content:flex-end;gap:10px;">
            <button type="button" id="modalCancelBtn" style="background:#f1f5f9;border:none;padding:9px 16px;border-radius:8px;font-size:13px;font-weight:600;color:#475569;cursor:pointer;">Close</button>
            <button type="button" id="modalActionBtn" style="background:#0284c7;border:none;padding:9px 20px;border-radius:8px;font-size:13px;font-weight:700;color:#ffffff;cursor:pointer;">
                Confirm Verification
            </button>
        </div>
    </div>
</div>

<!-- Floating Toast Feedback Banner -->
<div class="settings-toast success" id="settingsToast">
    <i class="fa-solid fa-circle-check" style="font-size:16px;"></i>
    <span id="toastMessage">Changes saved.</span>
</div>

<script>
document.addEventListener('DOMContentLoaded', function () {
    // -------------------------------------------------------------
    // Toast Notification Helper
    // -------------------------------------------------------------
    const toast = document.getElementById('settingsToast');
    const toastMsg = document.getElementById('toastMessage');
    let toastTimer = null;
    function showToast(message, isSuccess = true) {
        if (!toast || !toastMsg) return;
        toastMsg.textContent = message;
        toast.className = 'settings-toast ' + (isSuccess ? 'success' : '');
        toast.classList.add('show');
        clearTimeout(toastTimer);
        toastTimer = setTimeout(() => {
            toast.classList.remove('show');
        }, 3200);
    }

    // -------------------------------------------------------------
    // 1. Full Name "Done" Interactive Button
    // -------------------------------------------------------------
    const btnDoneName = document.getElementById('btnDoneName');
    const inputFullName = document.getElementById('inputFullName');
    const doneNameText = document.getElementById('doneNameText');

    if (btnDoneName && inputFullName) {
        btnDoneName.addEventListener('click', function () {
            const val = inputFullName.value.trim();
            if (val === '') {
                showToast('Please enter your full name.', false);
                inputFullName.focus();
                return;
            }
            
            // Visual Done animation
            btnDoneName.style.transform = 'scale(0.94)';
            doneNameText.textContent = 'Saved!';
            btnDoneName.innerHTML = '<i class="fa-solid fa-circle-check"></i> <span>Saved!</span>';
            btnDoneName.style.background = '#d1fae5';
            btnDoneName.style.borderColor = '#10b981';

            showToast('Full Name confirmed as "' + val + '".');

            setTimeout(() => {
                btnDoneName.style.transform = '';
                btnDoneName.innerHTML = '<i class="fa-solid fa-check"></i> <span id="doneNameText">Done</span>';
                btnDoneName.style.background = '#ecfdf5';
                btnDoneName.style.borderColor = '#a7f3d0';
            }, 1800);
        });

        inputFullName.addEventListener('input', function () {
            btnDoneName.innerHTML = '<i class="fa-solid fa-check"></i> <span id="doneNameText">Done</span>';
            btnDoneName.style.background = '#ecfdf5';
            btnDoneName.style.borderColor = '#a7f3d0';
        });
    }

    // -------------------------------------------------------------
    // 2. Profile Picture Upload & Live Header Synchronization
    // -------------------------------------------------------------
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
            if (navCustomerAvatar) {
                navCustomerAvatar.innerHTML = '<img src="' + imgUrl + '" alt="Profile" style="width:100%;height:100%;object-fit:cover;border-radius:50%;display:block;">';
            }
            if (menuCustomerAvatar) {
                menuCustomerAvatar.innerHTML = '<img src="' + imgUrl + '" alt="Profile" style="width:100%;height:100%;object-fit:cover;border-radius:50%;display:block;">';
            }
        } else {
            if (navCustomerAvatar) {
                navCustomerAvatar.innerHTML = '<svg viewBox="0 0 32 32" fill="none" style="width:100%;height:100%;display:block;"><circle cx="16" cy="16" r="16" fill="#0284c7"/><circle cx="16" cy="12" r="5.5" fill="#ffffff"/><path d="M6 28c0-5.523 4.477-10 10-10s10 4.477 10 10" fill="#ffffff"/></svg>';
            }
            if (menuCustomerAvatar) {
                menuCustomerAvatar.innerHTML = '<svg viewBox="0 0 40 40" fill="none" style="width:100%;height:100%;display:block;border-radius:50%;"><circle cx="20" cy="20" r="20" fill="#e0f2fe"/><circle cx="20" cy="15" r="7" fill="#0284c7"/><path d="M7 36c0-7.18 5.82-13 13-13s13 5.82 13 13" fill="#0284c7"/></svg>';
            }
        }
    }

    // Click on avatar circle triggers file picker
    if (previewBox && fileInput) {
        previewBox.addEventListener('click', function () {
            fileInput.click();
        });
    }

    if (fileInput) {
        fileInput.addEventListener('change', function (e) {
            const file = e.target.files[0];
            if (file) {
                if (file.size > 4 * 1024 * 1024) {
                    showToast('Selected file exceeds 4MB limit. Please choose a smaller photo.', false);
                    fileInput.value = '';
                    return;
                }
                const reader = new FileReader();
                reader.onload = function (evt) {
                    const dataUrl = evt.target.result;
                    previewImg.src = dataUrl;
                    previewImg.style.display = 'block';
                    if (placeholder) placeholder.style.display = 'none';

                    fileNameEl.textContent = file.name;
                    metaEl.textContent = 'Selected: ' + (file.size / (1024 * 1024)).toFixed(1) + ' MB • Ready to save';
                    if (btnPhotoText) btnPhotoText.textContent = 'Change Photo';
                    if (btnRemove) btnRemove.style.display = 'inline-block';
                    if (removeInput) removeInput.value = '0';

                    // Update header avatar in real-time as soon as photo is selected!
                    updateNavAvatars(dataUrl);
                    showToast('Photo chosen! Nav header avatar preview updated.');
                };
                reader.readAsDataURL(file);
            }
        });
    }

    if (btnRemove) {
        btnRemove.addEventListener('click', function (e) {
            e.stopPropagation();
            if (fileInput) fileInput.value = '';
            if (previewImg) {
                previewImg.src = '';
                previewImg.style.display = 'none';
            }
            if (placeholder) placeholder.style.display = 'flex';

            fileNameEl.textContent = 'No image selected yet';
            metaEl.textContent = 'No file chosen • PNG or JPG max 4MB';
            if (btnPhotoText) btnPhotoText.textContent = 'Choose Photo';
            btnRemove.style.display = 'none';
            if (removeInput) removeInput.value = '1';

            // Reset header icon back to default
            updateNavAvatars(null);
            showToast('Image removed. Nav header avatar restored to default.');
        });
    }

    // Form submit handler with AJAX enhancement + instant feedback
    const settingsForm = document.getElementById('settingsForm');
    const btnSaveChanges = document.getElementById('btnSaveChanges');
    if (settingsForm) {
        settingsForm.addEventListener('submit', function (e) {
            e.preventDefault();
            const origHtml = btnSaveChanges.innerHTML;
            btnSaveChanges.disabled = true;
            btnSaveChanges.innerHTML = '<i class="fa-solid fa-spinner fa-spin"></i> Saving...';

            const formData = new FormData(settingsForm);
            formData.append('ajax', '1');

            fetch(settingsForm.action, {
                method: 'POST',
                body: formData
            })
            .then(res => res.json())
            .then(data => {
                btnSaveChanges.disabled = false;
                btnSaveChanges.innerHTML = origHtml;
                if (data.success) {
                    showToast('✓ ' + (data.message || 'Changes saved successfully!'));
                    if (typeof data.phone === 'string' && inputPhone) {
                        inputPhone.value = data.phone;
                    }
                    if (typeof data.phone_verified === 'boolean' && phoneVerifiedInput) {
                        phoneVerifiedInput.value = data.phone_verified ? '1' : '0';
                        if (data.phone_verified) {
                            btnVerifyPhone.className = 'badge-verified';
                            phoneVerifyText.textContent = 'Verified';
                            phoneVerifyIcon.className = 'fa-solid fa-circle-check';
                        } else {
                            btnVerifyPhone.className = 'badge-action-unverified';
                            phoneVerifyText.textContent = (data.phone && data.phone !== '') ? 'Verify Now' : 'Not Provided';
                            phoneVerifyIcon.className = 'fa-solid fa-shield-halved';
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
            .catch(err => {
                // If fetch fails for any reason, perform standard HTML submission
                settingsForm.submit();
            });
        });
    }

    // -------------------------------------------------------------
    // 3. Phone & Email Verification Interactive Modal System
    // -------------------------------------------------------------
    const modalBackdrop = document.getElementById('verifyModalBackdrop');
    const modalTitle = document.getElementById('modalTitle');
    const modalTarget = document.getElementById('modalTarget');
    const modalBodyText = document.getElementById('modalBodyText');
    const modalCloseBtn = document.getElementById('modalCloseBtn');
    const modalCancelBtn = document.getElementById('modalCancelBtn');
    const modalActionBtn = document.getElementById('modalActionBtn');
    const otpInputRow = document.getElementById('otpInputRow');
    const otpInputLabel = document.getElementById('otpInputLabel');
    const otpCodeInput = document.getElementById('otpCodeInput');
    const btnResendOtp = document.getElementById('btnResendOtp');
    const otpInfoMsg = document.getElementById('otpInfoMsg');
    const otpErrorMsg = document.getElementById('otpErrorMsg');

    const inputPhone = document.getElementById('inputPhone');
    const inputEmail = document.getElementById('inputEmail');
    const btnVerifyPhone = document.getElementById('btnVerifyPhone');
    const btnVerifyEmail = document.getElementById('btnVerifyEmail');
    const phoneVerifiedInput = document.getElementById('phoneVerifiedInput');
    const emailVerifiedInput = document.getElementById('emailVerifiedInput');
    const phoneVerifyText = document.getElementById('phoneVerifyText');
    const emailVerifyText = document.getElementById('emailVerifyText');
    const phoneVerifyIcon = document.getElementById('phoneVerifyIcon');
    const emailVerifyIcon = document.getElementById('emailVerifyIcon');
    const csrfInput = settingsForm ? settingsForm.querySelector('input[name="csrf"]') : null;

    const OTP_ENDPOINT = '<?= BASE_URL ?>actions/phone_otp_action.php';
    let currentModalType = null; // 'phone' or 'email'
    let phoneOtpStep = 'idle';   // 'verified', 'send', 'enter_otp'
    let resendTimer = null;

    function normalizePhMobileClient(raw) {
        const cleaned = (raw || '').trim();
        if (!/^\+?[0-9\s\-]{10,17}$/.test(cleaned)) return null;
        const digits = cleaned.replace(/\D/g, '');
        if (/^0(9\d{9})$/.test(digits)) return '+63' + digits.slice(1);
        if (/^63(9\d{9})$/.test(digits)) return '+63' + digits.slice(2);
        return null;
    }

    function showOtpError(msg) {
        if (!otpErrorMsg) return;
        if (msg) {
            otpErrorMsg.textContent = msg;
            otpErrorMsg.style.display = 'block';
        } else {
            otpErrorMsg.textContent = '';
            otpErrorMsg.style.display = 'none';
        }
    }

    function startResendCooldown(seconds) {
        if (!btnResendOtp) return;
        if (resendTimer) clearInterval(resendTimer);
        let left = Math.max(0, parseInt(seconds, 10) || 0);
        if (left <= 0) {
            btnResendOtp.disabled = false;
            btnResendOtp.textContent = 'Resend Code';
            return;
        }
        btnResendOtp.disabled = true;
        btnResendOtp.textContent = 'Resend (' + left + 's)';
        resendTimer = setInterval(() => {
            left--;
            if (left <= 0) {
                clearInterval(resendTimer);
                resendTimer = null;
                btnResendOtp.disabled = false;
                btnResendOtp.textContent = 'Resend Code';
            } else {
                btnResendOtp.textContent = 'Resend (' + left + 's)';
            }
        }, 1000);
    }

    async function callPhoneOtpApi(otpAction, extraFields) {
        const fd = new FormData();
        fd.append('csrf', csrfInput ? csrfInput.value : '');
        fd.append('otp_action', otpAction);
        Object.keys(extraFields || {}).forEach(k => fd.append(k, extraFields[k]));
        const resp = await fetch(OTP_ENDPOINT, { method: 'POST', body: fd });
        let data = {};
        try { data = await resp.json(); } catch (_) { data = { success: false, error: 'Invalid server response.' }; }
        return data;
    }

    function setPhoneModalToEnterOtp(normPhone, message, cooldownSecs) {
        phoneOtpStep = 'enter_otp';
        modalTarget.textContent = normPhone;
        modalBodyText.textContent = message || ('Enter the 6-digit verification code sent for ' + normPhone + '.');
        otpInputRow.style.display = 'block';
        if (otpInputLabel) otpInputLabel.textContent = 'ENTER 6-DIGIT VERIFICATION CODE';
        if (otpInfoMsg) otpInfoMsg.style.display = 'block';
        if (btnResendOtp) btnResendOtp.style.display = 'inline-block';
        otpCodeInput.value = '';
        otpCodeInput.placeholder = '000000';
        modalActionBtn.textContent = 'Verify OTP Code';
        modalActionBtn.style.background = '#059669';
        startResendCooldown(cooldownSecs || 0);
        setTimeout(() => otpCodeInput.focus(), 150);
    }

    async function openModal(type) {
        currentModalType = type;
        showOtpError('');

        if (type === 'phone') {
            const raw = inputPhone.value.trim();
            const norm = normalizePhMobileClient(raw);
            if (!norm) {
                showToast('Enter a valid Philippine mobile number in +639XXXXXXXXX format first (e.g., +639171234567).', false);
                inputPhone.focus();
                return;
            }
            inputPhone.value = norm;
            modalBackdrop.style.display = 'flex';
            void modalBackdrop.offsetWidth;
            modalBackdrop.classList.add('show');

            modalTitle.textContent = 'Phone Verification';
            modalTarget.textContent = norm;

            const isVerified = phoneVerifiedInput.value === '1';
            if (isVerified) {
                phoneOtpStep = 'verified';
                modalBodyText.innerHTML = '<strong>' + norm + '</strong> is verified on your account for SMS reservation notifications and dispatch updates.';
                otpInputRow.style.display = 'none';
                modalActionBtn.textContent = 'Re-Verify Phone';
                modalActionBtn.style.background = '#0284c7';
                return;
            }

            // Check if a pending unexpired OTP already exists (e.g. user refreshed mid-verification)
            try {
                const st = await callPhoneOtpApi('status', {});
                if (st.success && st.has_pending && st.phone === norm) {
                    setPhoneModalToEnterOtp(
                        norm,
                        'An active 6-digit code was already sent for ' + norm + ' (' + Math.ceil((st.secs_left || 60) / 60) + ' min left). Enter it below:',
                        st.cooldown || 0
                    );
                    return;
                }
            } catch (_) {}

            phoneOtpStep = 'send';
            modalBodyText.innerHTML = 'We will generate a secure 6-digit verification code for <strong>' + norm + '</strong>. You must enter the exact code within 5 minutes to verify this number.';
            otpInputRow.style.display = 'none';
            modalActionBtn.textContent = 'Send OTP Code';
            modalActionBtn.style.background = '#0284c7';
        } else if (type === 'email') {
            modalBackdrop.style.display = 'flex';
            void modalBackdrop.offsetWidth;
            modalBackdrop.classList.add('show');
            const em = inputEmail.value.trim() || 'Email Address';
            modalTitle.textContent = 'Email Verification';
            modalTarget.textContent = em;

            const isVerified = emailVerifiedInput.value === '1';
            otpInputRow.style.display = 'none';
            if (isVerified) {
                modalBodyText.innerHTML = '<strong>' + em + '</strong> is verified on your DriveSphere account for official digital rental agreements, payment receipts, and security alerts.';
                modalActionBtn.textContent = 'OK';
                modalActionBtn.style.background = '#059669';
            } else {
                modalBodyText.innerHTML = 'Save your updated email address <strong>' + em + '</strong> to update your contact email.';
                modalActionBtn.textContent = 'Close';
                modalActionBtn.style.background = '#0284c7';
            }
        }
    }

    function closeModal() {
        modalBackdrop.classList.remove('show');
        showOtpError('');
        setTimeout(() => {
            modalBackdrop.style.display = 'none';
        }, 220);
    }

    if (btnVerifyPhone) {
        btnVerifyPhone.addEventListener('click', () => openModal('phone'));
    }
    if (btnVerifyEmail) {
        btnVerifyEmail.addEventListener('click', () => openModal('email'));
    }
    if (modalCloseBtn) modalCloseBtn.addEventListener('click', closeModal);
    if (modalCancelBtn) modalCancelBtn.addEventListener('click', closeModal);
    if (modalBackdrop) {
        modalBackdrop.addEventListener('click', (e) => {
            if (e.target === modalBackdrop) closeModal();
        });
    }

    if (otpCodeInput) {
        otpCodeInput.addEventListener('input', function () {
            this.value = this.value.replace(/\D/g, '').slice(0, 6);
            showOtpError('');
        });
    }

    async function handleSendOtp(isResend) {
        const norm = normalizePhMobileClient(inputPhone.value.trim());
        if (!norm) {
            showOtpError('Please enter a valid Philippine mobile number in +639XXXXXXXXX format.');
            return;
        }
        showOtpError('');
        modalActionBtn.disabled = true;
        if (btnResendOtp) btnResendOtp.disabled = true;
        try {
            const res = await callPhoneOtpApi(isResend ? 'resend' : 'send', { phone: norm });
            if (res.success) {
                setPhoneModalToEnterOtp(res.phone || norm, res.message, res.cooldown || 30);
                showToast('6-digit OTP code sent! Check your Notifications inbox.');
            } else {
                if (phoneOtpStep === 'send') {
                    otpInputRow.style.display = 'block';
                    if (otpInfoMsg) otpInfoMsg.style.display = 'none';
                }
                showOtpError(res.error || 'Could not send verification code.');
                if (res.cooldown) startResendCooldown(res.cooldown);
                else if (btnResendOtp) btnResendOtp.disabled = false;
            }
        } catch (_) {
            showOtpError('Network error while sending verification code. Please try again.');
            if (btnResendOtp) btnResendOtp.disabled = false;
        } finally {
            modalActionBtn.disabled = false;
        }
    }

    if (btnResendOtp) {
        btnResendOtp.addEventListener('click', function () {
            handleSendOtp(true);
        });
    }

    if (modalActionBtn) {
        modalActionBtn.addEventListener('click', async function () {
            if (currentModalType === 'phone') {
                if (phoneOtpStep === 'verified') {
                    phoneOtpStep = 'send';
                    await handleSendOtp(false);
                    return;
                }
                if (phoneOtpStep === 'send') {
                    await handleSendOtp(false);
                    return;
                }
                if (phoneOtpStep === 'enter_otp') {
                    const norm = normalizePhMobileClient(inputPhone.value.trim());
                    const code = (otpCodeInput.value || '').trim();
                    if (!norm) {
                        showOtpError('Invalid phone number format. Use +639XXXXXXXXX.');
                        return;
                    }
                    if (!/^\d{6}$/.test(code)) {
                        showOtpError('Please enter the exact 6-digit numeric verification code.');
                        otpCodeInput.focus();
                        return;
                    }
                    showOtpError('');
                    modalActionBtn.disabled = true;
                    const prevText = modalActionBtn.textContent;
                    modalActionBtn.textContent = 'Verifying...';
                    try {
                        const res = await callPhoneOtpApi('verify', { phone: norm, otp: code });
                        if (res.success && res.verified) {
                            inputPhone.value = res.phone || norm;
                            phoneVerifiedInput.value = '1';
                            btnVerifyPhone.className = 'badge-verified';
                            phoneVerifyText.textContent = 'Verified';
                            phoneVerifyIcon.className = 'fa-solid fa-circle-check';
                            closeModal();
                            showToast('✓ ' + (res.message || ('Phone number (' + norm + ') verified!')));
                        } else {
                            showOtpError(res.error || 'Verification failed. Please check your code.');
                            if (res.expired || res.locked) {
                                otpCodeInput.value = '';
                            }
                        }
                    } catch (_) {
                        showOtpError('Network error while verifying code. Please try again.');
                    } finally {
                        modalActionBtn.disabled = false;
                        modalActionBtn.textContent = prevText;
                    }
                }
            } else if (currentModalType === 'email') {
                closeModal();
            }
        });
    }

    if (inputPhone) {
        inputPhone.addEventListener('input', function () {
            phoneVerifiedInput.value = '0';
            btnVerifyPhone.className = 'badge-action-unverified';
            phoneVerifyText.textContent = this.value.trim() !== '' ? 'Verify Now' : 'Not Provided';
            phoneVerifyIcon.className = 'fa-solid fa-shield-halved';
        });
    }
    if (inputEmail) {
        inputEmail.addEventListener('input', function () {
            emailVerifiedInput.value = '0';
            btnVerifyEmail.className = 'badge-action-unverified';
            emailVerifyText.textContent = 'Verify Email';
            emailVerifyIcon.className = 'fa-solid fa-paper-plane';
        });
    }
});
</script>

<?php require __DIR__ . '/../includes/customer_footer.php'; ?>
