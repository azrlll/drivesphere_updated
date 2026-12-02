<?php
// Customer logout endpoint (keeps separate admin session isolated if both portals are open).
require_once __DIR__ . '/../includes/functions.php';
if (is_customer()) {
    logout_customer();
    header('Location: ' . BASE_URL . 'index.php');
    exit;
}
if (is_admin()) {
    logout_admin();
    header('Location: ' . BASE_URL . 'admin/login.php');
    exit;
}
logout_user();
header('Location: ' . BASE_URL . 'index.php');
exit;
