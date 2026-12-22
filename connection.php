<?php
// Database connection + shared helpers (included only by pages that need DB/session)
date_default_timezone_set('Asia/Kolkata');
if (session_status() === PHP_SESSION_NONE) session_start();

$hostname = 'localhost';
$user = 'root';
$password = '';            // XAMPP default is empty. Change it if you set a password.
$database = 'turf-booking';

$conn = mysqli_connect($hostname, $user, $password, $database);
if (!$conn) { die('Connection failed'); }
mysqli_set_charset($conn, 'utf8mb4');

const OPEN_HOUR = 6, CLOSE_HOUR = 23, PEAK_FROM = 18, CANCEL_HOURS = 4, OFFER_AMOUNT = 100, OFFER_BOOKINGS = 3;

if (empty($_SESSION['csrf'])) $_SESSION['csrf'] = bin2hex(random_bytes(16));

function e($s) { return htmlspecialchars((string)$s, ENT_QUOTES, 'UTF-8'); }
function csrf_ok() { return hash_equals($_SESSION['csrf'], $_POST['csrf'] ?? ''); }
function is_admin() { return ($_SESSION['role'] ?? '') === 'admin'; }
function require_login() { if (empty($_SESSION['uid'])) { header('Location: login.php'); exit(); } }
function require_admin() { require_login(); if (!is_admin()) { header('Location: index.html'); exit(); } }
function fmt_hour($h) { return (($h % 12) ?: 12) . ($h >= 12 ? ' pm' : ' am'); }
function slot_price($turf, $h) { return $h >= PEAK_FROM ? (int)$turf['peak_price'] : (int)$turf['base_price']; }
function can_cancel($date, $hour) { return strtotime("$date +$hour hours") - time() >= CANCEL_HOURS * 3600; }
function flash() {
    if (!empty($_SESSION['flash'])) { echo '<p class="msg">' . e($_SESSION['flash']) . '</p>'; unset($_SESSION['flash']); }
}
