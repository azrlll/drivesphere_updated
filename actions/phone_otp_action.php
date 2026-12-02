<?php
/**
 * Server-side Phone Number Validation & OTP Verification Endpoint
 * Handles: send (and resend), verify, status
 * Security: Authenticated customer only, CSRF protected, SHA-256 hashed OTP,
 *           5-minute expiry, 30-second resend cooldown, max 5 attempts, single-use.
 */
require_once __DIR__ . '/../includes/functions.php';

header('Content-Type: application/json; charset=UTF-8');
header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');

if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
    http_response_code(405);
    echo json_encode(['success' => false, 'error' => 'Method not allowed.']);
    exit;
}

if (!is_customer()) {
    http_response_code(401);
    echo json_encode(['success' => false, 'error' => 'Please log in to verify your phone number.']);
    exit;
}

$sentCsrf = $_POST['csrf'] ?? '';
if (empty($_SESSION['csrf']) || !hash_equals($_SESSION['csrf'], (string)$sentCsrf)) {
    http_response_code(403);
    echo json_encode(['success' => false, 'error' => 'Invalid security token. Please refresh the page and try again.']);
    exit;
}

$pdo = getDBConnection();
if (!ensure_phone_otps_schema($pdo)) {
    http_response_code(500);
    echo json_encode(['success' => false, 'error' => 'Verification service unavailable. Please try again later.']);
    exit;
}

$userId = customer_user_id();
$action = trim($_POST['otp_action'] ?? '');

if ($action === 'status') {
    $st = $pdo->prepare("
        SELECT phone,
               TIMESTAMPDIFF(SECOND, NOW(), expires_at) AS secs_left,
               GREATEST(0, 30 - TIMESTAMPDIFF(SECOND, created_at, NOW())) AS cooldown_left
        FROM phone_otps
        WHERE user_id = ? AND verified_at IS NULL AND expires_at > NOW()
        ORDER BY id DESC LIMIT 1
    ");
    $st->execute([$userId]);
    $row = $st->fetch(PDO::FETCH_ASSOC);
    if ($row) {
        echo json_encode([
            'success' => true,
            'has_pending' => true,
            'phone' => $row['phone'],
            'secs_left' => (int)$row['secs_left'],
            'cooldown' => (int)$row['cooldown_left'],
        ]);
    } else {
        echo json_encode(['success' => true, 'has_pending' => false]);
    }
    exit;
}

if ($action === 'send' || $action === 'resend') {
    $rawPhone = trim($_POST['phone'] ?? '');
    $normalizedPhone = normalize_ph_mobile($rawPhone);

    if ($normalizedPhone === null) {
        http_response_code(400);
        echo json_encode([
            'success' => false,
            'error' => 'Please enter a valid Philippine mobile number in +639XXXXXXXXX format (e.g., +639171234567).',
        ]);
        exit;
    }

    // Cooldown / rate limit: 30 seconds between OTP requests per user
    $cdSt = $pdo->prepare("
        SELECT GREATEST(0, 30 - TIMESTAMPDIFF(SECOND, created_at, NOW())) AS cooldown_left
        FROM phone_otps
        WHERE user_id = ? AND verified_at IS NULL AND created_at > DATE_SUB(NOW(), INTERVAL 30 SECOND)
        ORDER BY id DESC LIMIT 1
    ");
    $cdSt->execute([$userId]);
    $cdLeft = (int)$cdSt->fetchColumn();
    if ($cdLeft > 0) {
        http_response_code(429);
        echo json_encode([
            'success' => false,
            'cooldown' => $cdLeft,
            'error' => "Please wait {$cdLeft} second(s) before requesting a new verification code.",
        ]);
        exit;
    }

    // Invalidate all prior unverified OTPs for this user
    $pdo->prepare("DELETE FROM phone_otps WHERE user_id = ? AND verified_at IS NULL")->execute([$userId]);

    // Generate cryptographically secure 6-digit OTP and store only SHA-256 hash
    $otpCode = str_pad((string)random_int(0, 999999), 6, '0', STR_PAD_LEFT);
    $otpHash = hash('sha256', $otpCode . '|' . $userId . '|' . $normalizedPhone);

    $ins = $pdo->prepare("
        INSERT INTO phone_otps (user_id, phone, otp_hash, attempts, max_attempts, expires_at, created_at)
        VALUES (?, ?, ?, 0, 5, DATE_ADD(NOW(), INTERVAL 5 MINUTE), NOW())
    ");
    $ins->execute([$userId, $normalizedPhone, $otpHash]);

    // Deliver the OTP to this user's private in-app Notifications inbox
    try {
        $nSt = $pdo->prepare("
            INSERT INTO notifications (user_id, audience, type, title, message, link, is_read)
            VALUES (?, 'customer', 'security', 'Phone Verification Code', ?, 'customer/settings.php', 0)
        ");
        $nSt->execute([
            $userId,
            "Your DriveSphere verification code for {$normalizedPhone} is {$otpCode}. This code expires in 5 minutes. Do not share it with anyone."
        ]);
    } catch (Throwable $e) {
        error_log('DriveSphere OTP Notification Error: ' . $e->getMessage());
    }

    echo json_encode([
        'success' => true,
        'phone' => $normalizedPhone,
        'expires_in' => 300,
        'cooldown' => 30,
        'message' => "A 6-digit verification code was sent for {$normalizedPhone}. Check your Notifications inbox and enter the code within 5 minutes.",
    ]);
    exit;
}

if ($action === 'verify') {
    $rawPhone = trim($_POST['phone'] ?? '');
    $normalizedPhone = normalize_ph_mobile($rawPhone);
    $otpInput = trim($_POST['otp'] ?? '');

    if ($normalizedPhone === null) {
        http_response_code(400);
        echo json_encode([
            'success' => false,
            'error' => 'Please enter a valid Philippine mobile number in +639XXXXXXXXX format.',
        ]);
        exit;
    }

    if (!preg_match('/^\d{6}$/', $otpInput)) {
        http_response_code(400);
        echo json_encode([
            'success' => false,
            'error' => 'Please enter the exact 6-digit numeric verification code.',
        ]);
        exit;
    }

    $st = $pdo->prepare("
        SELECT id, phone, otp_hash, attempts, max_attempts,
               TIMESTAMPDIFF(SECOND, NOW(), expires_at) AS secs_left
        FROM phone_otps
        WHERE user_id = ? AND verified_at IS NULL
        ORDER BY id DESC LIMIT 1
    ");
    $st->execute([$userId]);
    $row = $st->fetch(PDO::FETCH_ASSOC);

    if (!$row || $row['phone'] !== $normalizedPhone) {
        http_response_code(400);
        echo json_encode([
            'success' => false,
            'error' => 'No active verification code found for this phone number. Please request a new code.',
        ]);
        exit;
    }

    if ((int)$row['secs_left'] <= 0) {
        $pdo->prepare("DELETE FROM phone_otps WHERE id = ?")->execute([(int)$row['id']]);
        http_response_code(400);
        echo json_encode([
            'success' => false,
            'expired' => true,
            'error' => 'This verification code has expired. Please request a new code.',
        ]);
        exit;
    }

    if ((int)$row['attempts'] >= (int)$row['max_attempts']) {
        $pdo->prepare("DELETE FROM phone_otps WHERE id = ?")->execute([(int)$row['id']]);
        http_response_code(429);
        echo json_encode([
            'success' => false,
            'locked' => true,
            'error' => 'Too many incorrect attempts. Please request a new verification code.',
        ]);
        exit;
    }

    $expectedHash = hash('sha256', $otpInput . '|' . $userId . '|' . $normalizedPhone);
    if (!hash_equals($row['otp_hash'], $expectedHash)) {
        $newAttempts = (int)$row['attempts'] + 1;
        $remaining = max(0, (int)$row['max_attempts'] - $newAttempts);
        if ($remaining <= 0) {
            $pdo->prepare("DELETE FROM phone_otps WHERE id = ?")->execute([(int)$row['id']]);
            http_response_code(429);
            echo json_encode([
                'success' => false,
                'locked' => true,
                'remaining_attempts' => 0,
                'error' => 'Incorrect verification code. Maximum attempts reached — please request a new code.',
            ]);
        } else {
            $pdo->prepare("UPDATE phone_otps SET attempts = ? WHERE id = ?")->execute([$newAttempts, (int)$row['id']]);
            http_response_code(400);
            echo json_encode([
                'success' => false,
                'remaining_attempts' => $remaining,
                'error' => "Incorrect verification code. {$remaining} attempt(s) remaining.",
            ]);
        }
        exit;
    }

    // Valid OTP — mark single-use OTP verified & update user's verified phone in DB
    $pdo->prepare("UPDATE phone_otps SET verified_at = NOW() WHERE id = ?")->execute([(int)$row['id']]);
    $pdo->prepare("UPDATE users SET phone = ?, phone_verified = 1 WHERE id = ?")->execute([$normalizedPhone, $userId]);

    echo json_encode([
        'success' => true,
        'phone' => $normalizedPhone,
        'verified' => true,
        'message' => "Phone number ({$normalizedPhone}) verified successfully!",
    ]);
    exit;
}

http_response_code(400);
echo json_encode(['success' => false, 'error' => 'Unsupported verification action.']);
