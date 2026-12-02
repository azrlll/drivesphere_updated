<?php
// Saves the "Contact Us" form (with optional supporting document upload) into the inquiries table.
require_once __DIR__ . '/../includes/functions.php';

$redirectTo = !empty($_POST['redirect_to']) && (str_starts_with($_POST['redirect_to'], 'customer/') || $_POST['redirect_to'] === 'contact.php') ? $_POST['redirect_to'] : 'contact.php';

if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
    redirect($redirectTo);
}
csrf_check($redirectTo);

$name    = trim($_POST['full_name'] ?? '');
$email   = trim($_POST['email'] ?? '');
$phone   = trim($_POST['phone'] ?? '');
$topic   = trim($_POST['category'] ?? '');
$message = trim($_POST['message'] ?? '');

if ($name === '' || $message === '' || $topic === '' || !filter_var($email, FILTER_VALIDATE_EMAIL)) {
    flash_set('error', 'Please complete all required fields with a valid email.');
    redirect($redirectTo);
}

// Handle optional supporting file upload (PNG, JPG, WebP, PDF up to 15MB)
$attachmentPath = null;
if (!empty($_FILES['attachment']['name'])) {
    $file = $_FILES['attachment'];
    $errCode = (int)($file['error'] ?? UPLOAD_ERR_NO_FILE);
    if ($errCode !== UPLOAD_ERR_OK) {
        flash_set('error', 'Attachment upload failed. Please choose a PNG, JPG, WebP, or PDF file up to 15MB.');
        redirect($redirectTo);
    }
    if ((int)($file['size'] ?? 0) > 15 * 1024 * 1024) {
        flash_set('error', 'Attachment file is too large. Maximum allowed size is 15MB.');
        redirect($redirectTo);
    }
    $ext = strtolower(pathinfo($file['name'], PATHINFO_EXTENSION));
    if (!in_array($ext, ['png', 'jpg', 'jpeg', 'webp', 'pdf'], true)) {
        flash_set('error', 'Invalid attachment file type. Allowed formats: PNG, JPG, WebP, or PDF.');
        redirect($redirectTo);
    }
    $dir = __DIR__ . '/../uploads/inquiries';
    if (!is_dir($dir)) {
        @mkdir($dir, 0775, true);
    }
    $safeBase = trim(preg_replace('/[^a-z0-9]+/i', '-', pathinfo($file['name'], PATHINFO_FILENAME)), '-') ?: 'attachment';
    $safeBase = substr($safeBase, 0, 40);
    $fileName = 'inq_' . time() . '_' . bin2hex(random_bytes(3)) . '_' . $safeBase . '.' . $ext;
    if (move_uploaded_file($file['tmp_name'], $dir . '/' . $fileName)) {
        $attachmentPath = 'uploads/inquiries/' . $fileName;
    } else {
        flash_set('error', 'Unable to save your attachment right now. Please try again.');
        redirect($redirectTo);
    }
}

$pdo = getDBConnection();
$stmt = $pdo->prepare("INSERT INTO inquiries (full_name, email, phone, category, message, attachment_path) VALUES (?,?,?,?,?,?)");
$stmt->execute([$name, $email, $phone !== '' ? $phone : null, $topic, $message, $attachmentPath]);

add_notification(
    $pdo,
    null,
    'admin',
    'inquiry',
    'New Customer Inquiry — ' . ucfirst($topic),
    $name . ' sent a support inquiry regarding ' . $topic . ($attachmentPath ? ' (with attachment).' : '.'),
    'admin/notifications.php#inquiriesSection'
);

flash_set('success', 'Thank you! Your inquiry has been received and our support team will reply shortly.');
redirect($redirectTo);
