<?php
require_once __DIR__ . '/../includes/functions.php';
$redirectTarget = get_safe_redirect('redirect', 'customer/dashboard.php');
$registerFallback = 'register.php' . ($redirectTarget !== 'customer/dashboard.php' ? '?redirect=' . urlencode($redirectTarget) : '');

if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
    redirect($registerFallback);
}
csrf_check($registerFallback);

$fullName = trim($_POST['full_name'] ?? '');
$email    = trim($_POST['email'] ?? '');
$password = $_POST['password'] ?? '';
$confirm  = $_POST['confirm_password'] ?? '';
$agree    = !empty($_POST['agree']);

$error = '';
if ($fullName === '' || strlen($fullName) > 100) {
    $error = 'Please enter your full name.';
} elseif (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
    $error = 'Please enter a valid email address.';
} elseif (strlen($password) < 8) {
    $error = 'Password must be at least 8 characters.';
} elseif ($password !== $confirm) {
    $error = 'Passwords do not match.';
} elseif (!$agree) {
    $error = 'You must agree to the Terms of Rental Service.';
}
if ($error !== '') {
    flash_set('error', $error);
    redirect($registerFallback);
}

$pdo = getDBConnection();
$check = $pdo->prepare("SELECT id FROM users WHERE email = ?");
$check->execute([$email]);
if ($check->fetch()) {
    flash_set('error', 'That email is already registered. Please log in instead.');
    redirect($registerFallback);
}

$parts = explode(' ', $fullName, 2);
$first = $parts[0];
$last  = $parts[1] ?? '-';

$reqTermsId = (int)($_POST['terms_version_id'] ?? 0);
$acceptedTerms = ($reqTermsId > 0) ? get_terms_version_by_id($pdo, $reqTermsId) : null;
if (!$acceptedTerms) {
    $acceptedTerms = get_active_terms_version($pdo);
}
$regTermsId   = $acceptedTerms ? (int)$acceptedTerms['id'] : null;
$regTermsCode = $acceptedTerms ? $acceptedTerms['version_code'] : null;
$regTermsAt   = date('Y-m-d H:i:s');

$insert = $pdo->prepare("INSERT INTO users (first_name, last_name, email, password, role, phone_verified, terms_version_id, terms_version_code, terms_accepted_at) VALUES (?, ?, ?, ?, 'customer', 0, ?, ?, ?)");
$insert->execute([$first, $last, $email, password_hash($password, PASSWORD_DEFAULT), $regTermsId, $regTermsCode, $regTermsAt]);

$userId = $pdo->lastInsertId();
$_SESSION['registered_email'] = $email;
$confirmUrl = 'register_confirm.php' . ($redirectTarget !== 'customer/dashboard.php' ? '?redirect=' . urlencode($redirectTarget) : '');
redirect($confirmUrl);
