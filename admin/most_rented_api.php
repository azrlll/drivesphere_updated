<?php
/**
 * Real-Time Most Rented Vehicles JSON Endpoint
 * Returns Top 5 and full fleet rankings from MySQL using the shared ranking helper.
 */
require_once __DIR__ . '/../includes/functions.php';

header('Content-Type: application/json; charset=UTF-8');
header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');
header('Pragma: no-cache');

if (!is_admin()) {
    http_response_code(401);
    echo json_encode(['ok' => false, 'error' => 'Unauthorized']);
    exit;
}

$pdo = getDBConnection();
$period = isset($_GET['period']) ? (string)$_GET['period'] : '30d';
$rawBranch = $_GET['branch'] ?? '0';
$branchFilter = ($rawBranch === 'all' || $rawBranch === '') ? 0 : (int)$rawBranch;

$ranking = get_most_rented_vehicles_ranking($pdo, $period, $branchFilter);

echo json_encode(array_merge(['ok' => true], $ranking), JSON_UNESCAPED_UNICODE);
