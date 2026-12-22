<?php
require_once 'connection.php';
header('Content-Type: application/json; charset=utf-8');

$action = $_GET['action'] ?? $_POST['action'] ?? '';

function json_out($data, $code = 200) {
    http_response_code($code);
    echo json_encode($data);
    exit();
}

function check_csrf() {
    $token = $_POST['csrf'] ?? $_SERVER['HTTP_X_CSRF_TOKEN'] ?? '';
    if (!hash_equals($_SESSION['csrf'], $token)) {
        json_out(['ok' => false, 'error' => 'Invalid request. Reload the page and try again.'], 403);
    }
}

function need_login() {
    if (empty($_SESSION['uid'])) {
        json_out(['ok' => false, 'error' => 'Please log in first.', 'redirect' => 'login.html'], 401);
    }
}

function need_admin() {
    need_login();
    if (!is_admin()) {
        json_out(['ok' => false, 'error' => 'Admin access required.', 'redirect' => 'index.html'], 403);
    }
}

switch ($action) {
    case 'me':
        $uid = $_SESSION['uid'] ?? null;
        $offer = false;
        if ($uid) {
            $r = mysqli_fetch_assoc(mysqli_execute_query($conn, "SELECT bookings_made FROM users WHERE id = ?", [$uid]));
            $offer = $r && $r['bookings_made'] < OFFER_BOOKINGS;
        }
        json_out([
            'ok' => true,
            'logged_in' => !empty($uid),
            'uid' => $uid ? (int)$uid : null,
            'fname' => $_SESSION['fname'] ?? '',
            'is_admin' => is_admin(),
            'csrf' => $_SESSION['csrf'],
            'offer_eligible' => $offer,
            'offer_amount' => OFFER_AMOUNT,
            'offer_bookings' => OFFER_BOOKINGS,
            'cancel_hours' => CANCEL_HOURS,
        ]);

    case 'turfs':
        $turfs = mysqli_fetch_all(mysqli_query($conn, "SELECT * FROM turfs ORDER BY id"), MYSQLI_ASSOC);
        json_out(['ok' => true, 'turfs' => $turfs]);

    case 'slots':
        $turfs = mysqli_fetch_all(mysqli_query($conn, "SELECT * FROM turfs ORDER BY id"), MYSQLI_ASSOC);
        $tid = (int)($_GET['turf'] ?? $turfs[0]['id']);
        $turf = $turfs[0];
        foreach ($turfs as $t) if ((int)$t['id'] === $tid) $turf = $t;
        $tid = (int)$turf['id'];

        $today = date('Y-m-d');
        $date = $_GET['date'] ?? $today;
        if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $date) || $date < $today || $date > date('Y-m-d', strtotime('+6 days'))) {
            $date = $today;
        }

        $me = $_SESSION['uid'] ?? null;
        $taken = [];
        $res = mysqli_execute_query($conn, "SELECT b.start_hour, b.user_id, u.fname FROM bookings b JOIN users u ON u.id = b.user_id WHERE b.turf_id = ? AND b.play_date = ?", [$tid, $date]);
        while ($r = mysqli_fetch_assoc($res)) $taken[(int)$r['start_hour']] = $r;

        $days = [];
        for ($i = 0; $i < 7; $i++) {
            $d = date('Y-m-d', strtotime("+$i days"));
            $days[] = ['date' => $d, 'label' => date('D j M', strtotime($d))];
        }

        $slots = [];
        for ($h = OPEN_HOUR; $h < CLOSE_HOUR; $h++) {
            $past = strtotime("$date +" . ($h + 1) . " hours") <= time();
            $isTaken = isset($taken[$h]);
            $mine = $isTaken && $me && ($taken[$h]['user_id'] == $me || is_admin());
            $slots[] = [
                'hour' => $h,
                'label' => fmt_hour($h) . ' - ' . fmt_hour($h + 1),
                'short_label' => fmt_hour($h),
                'peak' => $h >= PEAK_FROM,
                'price' => slot_price($turf, $h),
                'status' => $isTaken ? 'taken' : ($past ? 'past' : 'free'),
                'booked_by' => $mine ? $taken[$h]['fname'] : '',
            ];
        }

        json_out([
            'ok' => true,
            'turfs' => $turfs,
            'turf' => $turf,
            'date' => $date,
            'date_label' => date('l, j F', strtotime($date)),
            'days' => $days,
            'slots' => $slots,
        ]);

    case 'book':
        if ($_SERVER['REQUEST_METHOD'] !== 'POST') json_out(['ok' => false, 'error' => 'Method not allowed'], 405);
        need_login();
        check_csrf();

        $tid = (int)($_POST['turf_id'] ?? 0);
        $date = $_POST['date'] ?? '';
        $hour = (int)($_POST['hour'] ?? -1);
        $dur = (int)($_POST['duration'] ?? 1);
        $sport = $_POST['sport'] ?? '';
        $today = date('Y-m-d');
        $allowedSports = ['Football', 'Cricket', 'Box cricket', 'Other'];

        $turf = mysqli_fetch_assoc(mysqli_execute_query($conn, "SELECT * FROM turfs WHERE id = ?", [$tid]));
        if (!$turf || !preg_match('/^\d{4}-\d{2}-\d{2}$/', $date) || $date < $today || $date > date('Y-m-d', strtotime('+6 days'))
            || !in_array($sport, $allowedSports, true) || !in_array($dur, [1, 2], true)
            || $hour < OPEN_HOUR || $hour + $dur > CLOSE_HOUR || strtotime("$date +" . ($hour + 1) . " hours") <= time()) {
            json_out(['ok' => false, 'error' => 'That booking is not valid.'], 400);
        }

        $me = (int)$_SESSION['uid'];
        $r = mysqli_fetch_assoc(mysqli_execute_query($conn, "SELECT bookings_made FROM users WHERE id = ?", [$me]));
        $offer = $r && $r['bookings_made'] < OFFER_BOOKINGS;
        $disc = $offer ? OFFER_AMOUNT : 0;

        mysqli_begin_transaction($conn);
        try {
            for ($i = 0; $i < $dur; $i++) {
                mysqli_execute_query($conn,
                    "INSERT INTO bookings (user_id, turf_id, play_date, start_hour, sport, amount, discount) VALUES (?, ?, ?, ?, ?, ?, ?)",
                    [$me, $tid, $date, $hour + $i, $sport, slot_price($turf, $hour + $i), $i === 0 ? $disc : 0]
                );
            }
            mysqli_execute_query($conn, "UPDATE users SET bookings_made = bookings_made + 1 WHERE id = ?", [$me]);
            mysqli_commit($conn);
            json_out(['ok' => true, 'message' => $turf['name'] . ' booked for ' . $sport . ' on ' . $date . ' at ' . fmt_hour($hour) . '. Pay at the counter. See My Bookings for the amount.']);
        } catch (mysqli_sql_exception $ex) {
            mysqli_rollback($conn);
            json_out(['ok' => false, 'error' => 'Sorry, one of those hours was just booked. Please pick another.'], 409);
        }

    case 'login':
        if ($_SERVER['REQUEST_METHOD'] !== 'POST') json_out(['ok' => false, 'error' => 'Method not allowed'], 405);
        check_csrf();
        $email = trim($_POST['email'] ?? '');
        $row = mysqli_fetch_assoc(mysqli_execute_query($conn, "SELECT id, fname, password, role FROM users WHERE email = ?", [$email]));
        if ($row && password_verify($_POST['password'] ?? '', $row['password'])) {
            session_regenerate_id(true);
            $_SESSION['uid'] = $row['id'];
            $_SESSION['fname'] = $row['fname'];
            $_SESSION['role'] = $row['role'];
            $_SESSION['csrf'] = bin2hex(random_bytes(16));
            json_out(['ok' => true, 'redirect' => 'book.html']);
        }
        json_out(['ok' => false, 'error' => 'Login Failed: Incorrect Email or Password'], 401);

    case 'signup':
        if ($_SERVER['REQUEST_METHOD'] !== 'POST') json_out(['ok' => false, 'error' => 'Method not allowed'], 405);
        check_csrf();
        $fname = trim($_POST['fname'] ?? '');
        $lname = trim($_POST['lname'] ?? '');
        $phone = trim($_POST['phone'] ?? '');
        $email = trim($_POST['email'] ?? '');
        $pwd = $_POST['password'] ?? '';
        $cpwd = $_POST['cpassword'] ?? '';

        if ($fname === '' || $lname === '' || !filter_var($email, FILTER_VALIDATE_EMAIL)) {
            json_out(['ok' => false, 'error' => 'Please fill in all fields with a valid email.'], 400);
        } elseif (!preg_match('/^[0-9]{10}$/', $phone)) {
            json_out(['ok' => false, 'error' => 'Enter a 10-digit phone number.'], 400);
        } elseif ($pwd !== $cpwd) {
            json_out(['ok' => false, 'error' => 'Password mismatch.'], 400);
        }
        try {
            mysqli_execute_query($conn, "INSERT INTO users (fname, lname, phone, email, password) VALUES (?, ?, ?, ?, ?)",
                [$fname, $lname, $phone, $email, password_hash($pwd, PASSWORD_DEFAULT)]);
            json_out(['ok' => true, 'message' => 'Account created. Please log in.', 'redirect' => 'login.html']);
        } catch (mysqli_sql_exception $ex) {
            json_out(['ok' => false, 'error' => 'This email or phone number already has an account.'], 409);
        }

    case 'logout':
        $_SESSION = [];
        session_destroy();
        json_out(['ok' => true, 'redirect' => 'login.html']);

    case 'my_bookings':
        need_login();
        $rows = mysqli_fetch_all(mysqli_execute_query($conn,
            "SELECT b.*, t.name AS turf_name FROM bookings b JOIN turfs t ON t.id = b.turf_id WHERE b.user_id = ? ORDER BY b.play_date DESC, b.start_hour DESC",
            [$_SESSION['uid']]), MYSQLI_ASSOC);
        foreach ($rows as &$b) {
            $b['time_label'] = fmt_hour((int)$b['start_hour']);
            $b['to_pay'] = max(0, (int)$b['amount'] - (int)$b['discount']);
            $b['can_cancel'] = can_cancel($b['play_date'], (int)$b['start_hour']);
        }
        json_out(['ok' => true, 'bookings' => $rows]);

    case 'cancel':
        if ($_SERVER['REQUEST_METHOD'] !== 'POST') json_out(['ok' => false, 'error' => 'Method not allowed'], 405);
        need_login();
        check_csrf();
        $id = (int)($_POST['id'] ?? 0);
        $b = mysqli_fetch_assoc(mysqli_execute_query($conn, "SELECT * FROM bookings WHERE id = ?", [$id]));
        if ($b && ($b['user_id'] == $_SESSION['uid'] || is_admin()) && (is_admin() || can_cancel($b['play_date'], (int)$b['start_hour']))) {
            mysqli_execute_query($conn, "DELETE FROM bookings WHERE id = ?", [$id]);
            json_out(['ok' => true, 'message' => 'Booking cancelled.']);
        }
        json_out(['ok' => false, 'error' => 'Free cancellation closes ' . CANCEL_HOURS . ' hours before the slot. Please call us.'], 400);

    case 'contact':
        if ($_SERVER['REQUEST_METHOD'] !== 'POST') json_out(['ok' => false, 'error' => 'Method not allowed'], 405);
        check_csrf();
        $name = trim($_POST['name'] ?? '');
        $email = trim($_POST['email'] ?? '');
        $phone = trim($_POST['phone'] ?? '');
        $subject = trim($_POST['subject'] ?? '');
        $message = trim($_POST['message'] ?? '');
        if ($name === '' || !filter_var($email, FILTER_VALIDATE_EMAIL) || $subject === '' || $message === '') {
            json_out(['ok' => false, 'error' => 'Please fill in your name, a valid email, subject, and message.'], 400);
        } elseif ($phone !== '' && !preg_match('/^[0-9]{10}$/', $phone)) {
            json_out(['ok' => false, 'error' => 'Phone number must be 10 digits (or leave it blank).'], 400);
        }
        mysqli_execute_query($conn, "INSERT INTO contact_messages (name, email, phone, subject, message) VALUES (?, ?, ?, ?, ?)",
            [$name, $email, $phone, $subject, $message]);
        json_out(['ok' => true, 'message' => 'Message sent! Our turf desk will get back to you shortly.']);

    case 'partner':
        if ($_SERVER['REQUEST_METHOD'] !== 'POST') json_out(['ok' => false, 'error' => 'Method not allowed'], 405);
        check_csrf();
        $name = trim($_POST['name'] ?? '');
        $tn = trim($_POST['turf_name'] ?? '');
        $city = trim($_POST['city'] ?? '');
        $phone = trim($_POST['phone'] ?? '');
        if ($name === '' || $tn === '' || $city === '' || !preg_match('/^[0-9]{10}$/', $phone)) {
            json_out(['ok' => false, 'error' => 'Fill in every field and enter a 10-digit phone number.'], 400);
        }
        mysqli_execute_query($conn, "INSERT INTO partner_requests (name, turf_name, city, phone) VALUES (?, ?, ?, ?)", [$name, $tn, $city, $phone]);
        json_out(['ok' => true, 'message' => 'Request received. We will get in touch.']);

    case 'admin':
        need_admin();
        $stat = mysqli_fetch_assoc(mysqli_query($conn, "SELECT COUNT(*) AS hrs, COALESCE(SUM(amount - discount), 0) AS inc FROM bookings WHERE play_date >= CURDATE()"));
        $rows = mysqli_fetch_all(mysqli_query($conn,
            "SELECT b.*, t.name AS turf, u.fname, u.lname, u.phone FROM bookings b JOIN turfs t ON t.id = b.turf_id JOIN users u ON u.id = b.user_id
             WHERE b.play_date >= CURDATE() ORDER BY b.play_date, b.start_hour"), MYSQLI_ASSOC);
        foreach ($rows as &$b) {
            $b['time_label'] = fmt_hour((int)$b['start_hour']);
            $b['to_pay'] = max(0, (int)$b['amount'] - (int)$b['discount']);
        }
        $leads = mysqli_fetch_all(mysqli_query($conn, "SELECT * FROM partner_requests ORDER BY id DESC"), MYSQLI_ASSOC);
        $messages = mysqli_fetch_all(mysqli_query($conn, "SELECT * FROM contact_messages ORDER BY id DESC"), MYSQLI_ASSOC);
        json_out(['ok' => true, 'stat' => $stat, 'bookings' => $rows, 'leads' => $leads, 'messages' => $messages]);

    default:
        json_out(['ok' => false, 'error' => 'Unknown action'], 400);
}
