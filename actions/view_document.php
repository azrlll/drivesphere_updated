<?php
// actions/view_document.php
// Protected document viewer: streams private renter verification documents ONLY to the document owner or an authorized admin.
require_once __DIR__ . '/../includes/functions.php';
$pdo = getDBConnection();

$isAdm = is_admin();
$custId = customer_user_id();

if (!$isAdm && $custId <= 0) {
    http_response_code(403);
    header('Content-Type: text/plain; charset=UTF-8');
    echo '403 Forbidden: Authentication required.';
    exit;
}

$docId = (int)($_GET['id'] ?? 0);
if ($docId <= 0) {
    http_response_code(404);
    header('Content-Type: text/plain; charset=UTF-8');
    echo '404 Not Found.';
    exit;
}

$st = $pdo->prepare("SELECT * FROM customer_documents WHERE id = ? LIMIT 1");
$st->execute([$docId]);
$doc = $st->fetch(PDO::FETCH_ASSOC);

if (!$doc) {
    http_response_code(404);
    header('Content-Type: text/plain; charset=UTF-8');
    echo '404 Document not found.';
    exit;
}

// Strict owner-or-admin access boundary
if (!$isAdm && (int)$doc['user_id'] !== $custId) {
    http_response_code(403);
    header('Content-Type: text/plain; charset=UTF-8');
    echo '403 Forbidden: You do not have permission to view this private document.';
    exit;
}

$dirReal = realpath(private_docs_dir());
$baseFile = basename((string)$doc['stored_filename']);
$fileReal = ($dirReal && $baseFile !== '') ? realpath($dirReal . DIRECTORY_SEPARATOR . $baseFile) : false;

if (!$fileReal || !str_starts_with($fileReal, $dirReal) || !is_file($fileReal)) {
    http_response_code(404);
    header('Content-Type: text/plain; charset=UTF-8');
    echo '404 Document file missing from protected storage.';
    exit;
}

$allowedMimes = ['image/jpeg', 'image/png', 'image/webp', 'application/pdf'];
$mime = in_array($doc['mime_type'] ?? '', $allowedMimes, true) ? $doc['mime_type'] : 'application/octet-stream';
$safeDispName = preg_replace('/[^A-Za-z0-9\.\-_]/', '_', (string)($doc['original_filename'] ?: $baseFile));

header('Content-Type: ' . $mime);
header('Content-Length: ' . filesize($fileReal));
header('Content-Disposition: inline; filename="' . $safeDispName . '"');
header('X-Content-Type-Options: nosniff');
header('Cache-Control: private, no-store, no-cache, must-revalidate, max-age=0');
header('Pragma: no-cache');

readfile($fileReal);
exit;
