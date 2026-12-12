<?php
/**
 * api.php
 * Single JSON endpoint used by dashboard-guest.js and dashboard-admin.js.
 * Talks to the ERD schema in database/erd_schema.sql:
 *   users -> accommodations -> reservations -> payments -> notifications
 *   users -> feedback_concerns / reports / security_logs
 *
 * Responses are shaped to keep field names the existing front-end
 * already expects (id, cabin_id, cabin_name, check_in, check_out,
 * guests_count, status ...) even though the underlying DB columns now
 * follow the ERD (reservation_id, accommodation_id, check_in_date,
 * check_out_date, number_of_guests, reservation_status ...).
 *
 * Usage: POST php/api.php?action=... (see the switch below).
 * Every response is JSON: { success: bool, ... }
 */

declare(strict_types=1);

// XAMPP's default php.ini shows warnings/notices directly in the output,
// which breaks the JSON this endpoint promises (fetch().json() then fails
// with a generic network-looking error on the front-end, e.g. "Could not
// send feedback"). Keep errors out of the response body but still log them,
// and turn any fatal error into a proper JSON error instead of an HTML
// error page.
ini_set('display_errors', '0');
error_reporting(E_ALL);

header('Content-Type: application/json');

register_shutdown_function(function () {
    $error = error_get_last();
    if ($error && in_array($error['type'], [E_ERROR, E_PARSE, E_CORE_ERROR, E_COMPILE_ERROR], true)) {
        if (!headers_sent()) {
            http_response_code(500);
        }
        echo json_encode(['success' => false, 'message' => 'Server error. Please try again.']);
    }
});

require_once __DIR__ . '/db.php';
require_once __DIR__ . '/session.php';
require_once __DIR__ . '/login_helpers.php';

$user   = currentUser();
$action = $_GET['action'] ?? $_POST['action'] ?? '';

$input = json_decode(file_get_contents('php://input'), true);
if (!is_array($input)) {
    $input = [];
}

function deny(string $message = 'You must be logged in.', int $code = 401): void
{
    http_response_code($code);
    echo json_encode(['success' => false, 'message' => $message]);
    exit;
}

function requireLogin(?array $user): void
{
    if (!$user) deny();
}

function requireAdmin(?array $user): void
{
    if (!$user || $user['role'] !== 'admin') deny('Admins only.', 403);
}

/** True for Admin and Staff. Staff share the admin dashboard data (all
 *  reservations, admin notifications, all feedback); what each staff
 *  account may actually open is still controlled by requireModuleAccess()
 *  (Security Management > Roles & Permissions). */
function isStaffOrAdmin(?array $user): bool
{
    return $user !== null && in_array($user['role'], ['admin', 'staff'], true);
}

/* ------------------------------------------------------------
   ROLE-BASED ACCESS CONTROL (Security Management > Roles & Permissions)
------------------------------------------------------------ */
const ACCESS_MODULES = [
    'dashboard'      => 'Dashboard',
    'reservation'    => 'Reservation',
    'payments'       => 'Payment Transactions',
    'accommodation'  => 'Accommodation',
    'guest_record'   => 'Guest Record',
    'notifications'  => 'Notifications',
    'feedback'       => 'Feedback & Concern',
    'reports'        => 'Reports',
    'user_account'   => 'User Account',
    'settings'       => 'Settings',
];

const DEFAULT_ACCESS_MATRIX = [
    'dashboard'     => ['admin' => true,  'staff' => true,  'guest' => false],
    'reservation'   => ['admin' => true,  'staff' => true,  'guest' => true],
    'payments'      => ['admin' => true,  'staff' => true,  'guest' => false],
    'accommodation' => ['admin' => true,  'staff' => true,  'guest' => true],
    'guest_record'  => ['admin' => true,  'staff' => true,  'guest' => false],
    'notifications' => ['admin' => true,  'staff' => true,  'guest' => true],
    'feedback'      => ['admin' => true,  'staff' => true,  'guest' => true],
    'reports'       => ['admin' => true,  'staff' => true,  'guest' => false],
    'user_account'  => ['admin' => true,  'staff' => false, 'guest' => false],
    'settings'      => ['admin' => true,  'staff' => false, 'guest' => false],
];

/** Seeds any module/role row that doesn't exist yet in role_permissions,
 *  using DEFAULT_ACCESS_MATRIX. Safe to call every time - it never
 *  overwrites a row an admin already edited. */
/** Incident reports logged by admin/staff for things that happen at the campsite. */
function ensureIncidentTable(PDO $pdo): void
{
    static $done = false;
    if ($done) return;
    $pdo->exec(
        "CREATE TABLE IF NOT EXISTS incident_reports (
            incident_id    INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
            incident_date  DATETIME NOT NULL,
            location       VARCHAR(120) NOT NULL DEFAULT '',
            incident_type  VARCHAR(60)  NOT NULL DEFAULT 'Other',
            severity       VARCHAR(20)  NOT NULL DEFAULT 'Low',
            description    TEXT NOT NULL,
            people_involved VARCHAR(255) NOT NULL DEFAULT '',
            contact_person VARCHAR(150) NOT NULL DEFAULT '',
            contact_number VARCHAR(40)  NOT NULL DEFAULT '',
            action_taken   TEXT NULL,
            status         VARCHAR(20)  NOT NULL DEFAULT 'Open',
            reported_by    VARCHAR(150) NOT NULL DEFAULT '',
            created_at     TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
            updated_at     TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
        ) ENGINE=InnoDB"
    );
    $done = true;
}

function ensureAmenitiesColumn(PDO $pdo): void
{
    static $done = false;
    if ($done) return;
    $has = $pdo->query("SHOW COLUMNS FROM accommodations LIKE 'amenities'")->fetch();
    if (!$has) {
        $pdo->exec('ALTER TABLE accommodations ADD COLUMN amenities TEXT NULL AFTER description');
    }
    $done = true;
}

/** Adds accommodations.maintenance_until (date the maintenance ends; NULL = no end date set). */
function ensureMaintenanceColumn(PDO $pdo): void
{
    static $done = false;
    if ($done) return;
    $has = $pdo->query("SHOW COLUMNS FROM accommodations LIKE 'maintenance_until'")->fetch();
    if (!$has) {
        $pdo->exec('ALTER TABLE accommodations ADD COLUMN maintenance_until DATE NULL');
    }
    $hasR = $pdo->query("SHOW COLUMNS FROM accommodations LIKE 'maintenance_reason'")->fetch();
    if (!$hasR) {
        $pdo->exec('ALTER TABLE accommodations ADD COLUMN maintenance_reason VARCHAR(255) NULL');
    }
    $done = true;
}

/** Adds accommodations.temp_blocked_until (DATETIME, Manila time). The accommodation
 *  cannot be booked by guests until this moment. NULL = no temporary block. */
function ensureTempBlockColumn(PDO $pdo): void
{
    static $done = false;
    if ($done) return;
    $has = $pdo->query("SHOW COLUMNS FROM accommodations LIKE 'temp_blocked_until'")->fetch();
    if (!$has) {
        $pdo->exec('ALTER TABLE accommodations ADD COLUMN temp_blocked_until DATETIME NULL');
    }
    $done = true;
}

/** Returns the block end time (Y-m-d H:i:s, Manila) if it is still in the future, else null. */
function activeTempBlock($value): ?string
{
    $value = trim((string)$value);
    if ($value === '') return null;
    $now = (new DateTime('now', new DateTimeZone('Asia/Manila')))->format('Y-m-d H:i:s');
    return $value > $now ? $value : null;
}

/** Adds reservations.amount_paid (how much the guest has actually paid).
 *  Existing rows already marked 'paid' are backfilled to their full total. */
function ensureAmountPaidColumn(PDO $pdo): void
{
    static $done = false;
    if ($done) return;
    $has = $pdo->query("SHOW COLUMNS FROM reservations LIKE 'amount_paid'")->fetch();
    if (!$has) {
        $pdo->exec('ALTER TABLE reservations ADD COLUMN amount_paid DECIMAL(10,2) NOT NULL DEFAULT 0 AFTER total_amount');
        $pdo->exec("UPDATE reservations SET amount_paid = total_amount WHERE payment_status = 'paid'");
    }
    $done = true;
}

/** Feedback/concern photos (JSON array of data URLs) - column added on demand. */
function ensureFeedbackImagesColumn(PDO $pdo): void
{
    static $done = false;
    if ($done) return;
    $has = $pdo->query("SHOW COLUMNS FROM feedback_concerns LIKE 'images'")->fetch();
    if (!$has) {
        $pdo->exec('ALTER TABLE feedback_concerns ADD COLUMN images MEDIUMTEXT NULL');
    }
    $done = true;
}

/** Confirmed reservations that have checked out (past check-out day, or today after noon)
 *  become 'completed' - but only when fully paid. Unpaid/partial ones stay open
 *  until the balance is settled (payments_record re-runs this). */
function autoCompleteCheckedOut(PDO $pdo): void
{
    try {
        ensureAmountPaidColumn($pdo);
        $now = new DateTime('now', new DateTimeZone('Asia/Manila'));
        $today = $now->format('Y-m-d');
        $noonPassed = (int)$now->format('H') >= 12;
        $pdo->prepare(
            "UPDATE reservations SET reservation_status = 'completed'
             WHERE reservation_status = 'confirmed'
               AND payment_status <> 'refunded'
               AND amount_paid + 0.004 >= total_amount
               AND (check_out_date < :d1 OR (check_out_date = :d2 AND :n = 1))"
        )->execute(['d1' => $today, 'd2' => $today, 'n' => $noonPassed ? 1 : 0]);
        // Still 'pending' after the stay's check-out (noon) has passed -> auto-cancel.
        $pdo->prepare(
            "UPDATE reservations SET reservation_status = 'cancelled', cancel_requested = 0,
                    cancel_reason = 'Auto-cancelled: still pending after the reservation date had passed.'
             WHERE reservation_status = 'pending'
               AND (check_out_date < :d1 OR (check_out_date = :d2 AND :n = 1))"
        )->execute(['d1' => $today, 'd2' => $today, 'n' => $noonPassed ? 1 : 0]);
    } catch (Throwable $e) { /* never block the page */ }
}

/** unpaid / partial / paid from the amounts. */
function paymentStatusFor(float $total, float $paid): string
{
    if ($paid <= 0) return 'unpaid';
    if ($total > 0 && $paid + 0.004 < $total) return 'partial';
    return 'paid';
}

/** Photos that ship with the code (committed to GitHub under assets/images/accommodations),
 *  so they survive every Railway deploy. Matched by accommodation NAME (not slug),
 *  because new accommodations added from the admin get their own slug. */
const BUNDLED_ACCOMMODATION_PHOTOS = [
    'nipahut1'   => 'assets/images/accommodations/nipa1.jpg',
    'nipahut2'   => 'assets/images/accommodations/nipa2.jpg',
    'nipahut3'   => 'assets/images/accommodations/nipa3.jpg',
    'nipahut4'   => 'assets/images/accommodations/nipa4.jpg',
    'nipahut5'   => 'assets/images/accommodations/nipa5.jpg',
    'tentarea'   => 'assets/images/accommodations/tent.jpg',
    'bonfirearea'=> 'assets/images/accommodations/bonfire.jpg',
    'bighouse1'  => 'assets/images/accommodations/big1.jpg',
    'bighouse2'  => 'assets/images/accommodations/big2.jpg',
];

/** "Big House 2 ( 2nd floor )" -> the bundled photo path, or null. */
function bundledPhotoForName(string $name): ?string
{
    $n = preg_replace('/[^a-z0-9]/', '', strtolower($name));
    foreach (BUNDLED_ACCOMMODATION_PHOTOS as $key => $path) {
        if (strpos($n, $key) === 0) {
            return is_file(__DIR__ . '/../' . $path) ? $path : null;
        }
    }
    return null;
}

/** One time only: point the accommodations at the bundled photos (replaces the old pictures).
 *  Remembered in system_settings so later admin uploads are never overwritten. */
function applyBundledAccommodationPhotos(PDO $pdo): void
{
    static $done = false;
    if ($done) return;
    $done = true;
    try {
        $flag = $pdo->prepare("SELECT 1 FROM system_settings WHERE setting_key = 'accom_photos_v3'");
        $flag->execute();
        if ($flag->fetchColumn()) return;
        $upd = $pdo->prepare('UPDATE accommodations SET image = :img WHERE accommodation_id = :id');
        foreach ($pdo->query('SELECT accommodation_id, accommodation_name FROM accommodations')->fetchAll() as $row) {
            $path = bundledPhotoForName((string)$row['accommodation_name']);
            if ($path !== null) {
                $upd->execute(['img' => $path, 'id' => $row['accommodation_id']]);
            }
        }
        $pdo->prepare("INSERT INTO system_settings (setting_key, setting_value) VALUES ('accom_photos_v3', '1')")->execute();
    } catch (PDOException $e) {
        // non-fatal: the list below still works with whatever image is saved
    }
}

function sanitizeAmenities($raw): ?string
{
    if (!is_array($raw)) return null;
    $out = [];
    foreach ($raw as $item) {
        $t = trim(preg_replace('/\s+/', ' ', (string)$item));
        if ($t === '') continue;
        $t = mb_substr($t, 0, 40);
        foreach ($out as $existing) { if (mb_strtolower($existing) === mb_strtolower($t)) continue 2; }
        $out[] = $t;
        if (count($out) >= 20) break;
    }
    return json_encode($out, JSON_UNESCAPED_UNICODE);
}

function ensureRolePermissionsSeeded(PDO $pdo): void
{
    $existing = $pdo->query('SELECT module_key, role FROM role_permissions')->fetchAll();
    $have = [];
    foreach ($existing as $row) {
        $have[$row['module_key'] . '|' . $row['role']] = true;
    }
    $insert = $pdo->prepare(
        'INSERT INTO role_permissions (module_key, role, allowed) VALUES (:module_key, :role, :allowed)'
    );
    foreach (DEFAULT_ACCESS_MATRIX as $moduleKey => $roles) {
        foreach ($roles as $role => $allowed) {
            if (!isset($have[$moduleKey . '|' . $role])) {
                $insert->execute(['module_key' => $moduleKey, 'role' => $role, 'allowed' => $allowed ? 1 : 0]);
            }
        }
    }
}

/** Full access-module matrix for the admin table, e.g.
 *  [ ['module_key'=>'dashboard','module'=>'Dashboard','admin'=>true,'staff'=>true,'guest'=>false], ... ] */
function getAccessModuleMatrix(PDO $pdo): array
{
    ensureRolePermissionsSeeded($pdo);
    $matrix = [];
    foreach (ACCESS_MODULES as $key => $label) {
        $matrix[$key] = ['module_key' => $key, 'module' => $label, 'admin' => false, 'staff' => false, 'guest' => false];
    }
    $stmt = $pdo->query('SELECT module_key, role, allowed FROM role_permissions');
    foreach ($stmt->fetchAll() as $row) {
        if (isset($matrix[$row['module_key']])) {
            $matrix[$row['module_key']][$row['role']] = (bool)$row['allowed'];
        }
    }
    return array_values($matrix);
}

/** Just the modules a single role may access, e.g. ['reservation'=>true,...] */
function getPermissionsForRole(PDO $pdo, string $role): array
{
    $out = [];
    foreach (getAccessModuleMatrix($pdo) as $row) {
        $out[$row['module_key']] = !empty($row[$role]);
    }
    return $out;
}

/** Blocks the request if the logged-in user's role does not have
 *  access to $moduleKey. Admins always pass - full system access is
 *  guaranteed for admin (see the guard in permissions_update below),
 *  so only Staff and Guest are actually restricted by this. */
function requireModuleAccess(PDO $pdo, ?array $user, string $moduleKey): void
{
    if (!$user) deny();
    if ($user['role'] === 'admin') return;
    $perms = getPermissionsForRole($pdo, $user['role']);
    if (empty($perms[$moduleKey])) {
        deny('You do not have access to this feature. Please contact the administrator.', 403);
    }
}

/** Admin-side "read" state kept in system_settings (value column is only 60 chars,
 *  so no id lists): one watermark key "<prefix>_upto" (everything up to that id is read)
 *  plus one tiny key "<prefix>_<id>" per individually opened item. */
function readStateLoad(PDO $pdo, string $prefix, ?string $legacyKey = null): array
{
    $state = ['upto' => 0, 'ids' => []];
    try {
        $stmt = $pdo->prepare('SELECT setting_key, setting_value FROM system_settings WHERE setting_key LIKE :p');
        $stmt->execute(['p' => $prefix . '\\_%']);
        foreach ($stmt->fetchAll() as $r) {
            $suffix = substr((string)$r['setting_key'], strlen($prefix) + 1);
            if ($suffix === 'upto') { $state['upto'] = (int)$r['setting_value']; }
            elseif (ctype_digit($suffix)) { $state['ids'][(int)$suffix] = true; }
        }
        if ($legacyKey) {
            $lv = $pdo->prepare('SELECT setting_value FROM system_settings WHERE setting_key = :k');
            $lv->execute(['k' => $legacyKey]);
            $dec = json_decode((string)$lv->fetchColumn(), true);
            if (is_array($dec)) { foreach ($dec as $i) { $state['ids'][(int)$i] = true; } }
        }
    } catch (Throwable $e) { /* treat as nothing read */ }
    return $state;
}
function readStateIsRead(array $state, int $id): bool
{
    return $id <= $state['upto'] || isset($state['ids'][$id]);
}
function readStateSet(PDO $pdo, string $prefix, ?array $ids, int $maxId): void
{
    $up = $pdo->prepare("INSERT INTO system_settings (setting_key, setting_value) VALUES (:k, :v) ON DUPLICATE KEY UPDATE setting_value = :v2");
    if (is_array($ids) && count($ids)) {
        foreach ($ids as $i) {
            $i = (int)$i;
            if ($i > 0) { $up->execute(['k' => $prefix . '_' . $i, 'v' => '1', 'v2' => '1']); }
        }
    } else {
        $up->execute(['k' => $prefix . '_upto', 'v' => (string)$maxId, 'v2' => (string)$maxId]);
    }
}

/** Adds a notification row. $userId = null means "broadcast to admins".
 *  $recipientEmail/$emailStatus are only relevant for guest-facing
 *  messages that were also emailed out (see the "Add Message" composer). */
function addNotification(PDO $pdo, ?int $userId, string $audience, string $type, string $title, string $desc, ?int $reservationId = null, ?string $recipientEmail = null, string $emailStatus = 'not_applicable'): int
{
    $stmt = $pdo->prepare(
        'INSERT INTO notifications (user_id, audience, notification_type, title, message, reservation_id, recipient_email, email_status)
         VALUES (:user_id, :audience, :type, :title, :message, :reservation_id, :recipient_email, :email_status)'
    );
    $stmt->execute([
        'user_id'         => $userId,
        'audience'        => $audience,
        'type'            => $type,
        'title'           => $title,
        'message'         => $desc,
        'reservation_id'  => $reservationId,
        'recipient_email' => $recipientEmail,
        'email_status'    => $emailStatus,
    ]);
    return (int)$pdo->lastInsertId();
}

/** Saves an in-app notification for a guest AND emails the same message to
 *  their address (booking received / confirmed / cancelled ...). The email
 *  result is recorded on the notification (sent / failed). Never throws:
 *  a mail problem must not break the booking itself. */
function notifyGuestWithEmail(PDO $pdo, ?int $userId, ?string $email, string $type, string $title, string $message, ?int $reservationId = null): void
{
    $email = trim((string)$email);
    $status = 'not_applicable';
    if ($email !== '' && filter_var($email, FILTER_VALIDATE_EMAIL)) {
        try {
            require_once __DIR__ . '/mailer.php';
            $err = null;
            $status = sendNotificationEmail($email, 'Camp Mayagay - ' . $title, $message, $err) ? 'sent' : 'failed';
        } catch (Throwable $e) { $status = 'failed'; }
    } else {
        $email = null;
    }
    try {
        addNotification($pdo, $userId, 'guest', $type, $title, $message, $reservationId, $email, $status);
    } catch (Throwable $e) { /* best effort */ }
}

/* ------------------------------------------------------------
   PAYMENT REMINDERS
   Staff/admin remind guests who still owe a balance. Each reminder is
   saved as an in-app notification (if the guest has an account) AND
   emailed. Every send is written to payment_reminder_log so the same
   guest is not reminded twice by accident.
------------------------------------------------------------ */
const PAYMENT_REMINDER_COOLDOWN_HOURS = 24;
const PAYMENT_REMINDER_MAX_PER_CALL   = 50;

function ensurePaymentReminderLog(PDO $pdo): void
{
    static $done = false;
    if ($done) return;
    $columns =
        "id             INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
         reservation_id INT UNSIGNED NOT NULL,
         sent_by        INT UNSIGNED NULL,
         in_app         TINYINT(1) NOT NULL DEFAULT 0,
         email_status   ENUM('sent','failed','not_applicable') NOT NULL DEFAULT 'not_applicable',
         sent_at        TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
         KEY idx_reservation_sent (reservation_id, sent_at)";
    try {
        $pdo->exec("CREATE TABLE IF NOT EXISTS payment_reminder_log ($columns,
            FOREIGN KEY (reservation_id) REFERENCES reservations(reservation_id) ON DELETE CASCADE
        ) ENGINE=InnoDB");
    } catch (PDOException $e) {
        // The link to reservations is only for tidy-up; if this database's column types
        // differ, create the table without it so the Payments page keeps working.
        $pdo->exec("CREATE TABLE IF NOT EXISTS payment_reminder_log ($columns) ENGINE=InnoDB");
    }
    $done = true;
}

/** Reservations that still owe money (unpaid/partial, not declined/cancelled). */
function paymentReminderRows(PDO $pdo, array $ids): array
{
    if (!$ids) return [];
    $in = implode(',', array_fill(0, count($ids), '?'));
    $stmt = $pdo->prepare(
        "SELECT r.reservation_id, r.user_id, r.code, r.guest_name, r.guest_email, r.check_in_date,
                r.total_amount, r.amount_paid, r.payment_status, r.reservation_status,
                a.accommodation_name, u.email AS user_email,
                (SELECT TIMESTAMPDIFF(MINUTE, MAX(l.sent_at), NOW())
                   FROM payment_reminder_log l WHERE l.reservation_id = r.reservation_id) AS minutes_since_reminder
         FROM reservations r
         JOIN accommodations a ON a.accommodation_id = r.accommodation_id
         LEFT JOIN users u ON u.user_id = r.user_id
         WHERE r.reservation_id IN ($in)
           AND r.payment_status IN ('unpaid','partial')
           AND r.reservation_status NOT IN ('declined','cancelled')
           AND r.total_amount > r.amount_paid"
    );
    $stmt->execute(array_values($ids));
    return $stmt->fetchAll();
}

/** Sends one reminder. Returns ['ok' => bool, 'in_app' => bool, 'email' => 'sent|failed|not_applicable', 'reason' => string]. */
function sendPaymentReminder(PDO $pdo, array $r, ?int $sentBy): array
{
    $total   = (float)$r['total_amount'];
    $paid    = (float)$r['amount_paid'];
    $balance = max(0.0, $total - $paid);
    $name    = trim((string)$r['guest_name']);
    $first   = $name !== '' ? preg_split('/\s+/', $name)[0] : 'Guest';
    $checkIn = $r['check_in_date'] ? date('M j, Y', strtotime((string)$r['check_in_date'])) : '';
    $userId  = $r['user_id'] ? (int)$r['user_id'] : null;
    $resId   = (int)$r['reservation_id'];

    // Booking email first, then the account's email; use the first one that is valid.
    $email = '';
    foreach ([$r['guest_email'] ?? '', $r['user_email'] ?? ''] as $candidate) {
        $candidate = trim((string)$candidate);
        if ($candidate !== '' && filter_var($candidate, FILTER_VALIDATE_EMAIL)) { $email = $candidate; break; }
    }

    $title = 'Payment Reminder';
    // notifications.message is VARCHAR(255): keep it short and cut it safely.
    $message = mb_strimwidth(
        'Hi ' . $first . ', friendly reminder: reservation ' . $r['code'] . ' (' . $r['accommodation_name'] .
        ($checkIn !== '' ? ', check-in ' . $checkIn : '') . ') still has a balance of ₱' . number_format($balance, 2) .
        '. Please settle it before your stay.',
        0, 250, '…', 'UTF-8'
    );

    $emailStatus = 'not_applicable';
    if ($email !== '') {
        try {
            require_once __DIR__ . '/mailer.php';
            $err = null;
            $ok = sendPaymentReminderEmail($email, $name !== '' ? $name : 'Guest', [
                'code' => $r['code'], 'accommodation' => $r['accommodation_name'], 'check_in' => $checkIn,
                'total' => $total, 'paid' => $paid, 'balance' => $balance,
            ], $err);
            if (!$ok) error_log('Payment reminder mail error: ' . $err);
            $emailStatus = $ok ? 'sent' : 'failed';
        } catch (Throwable $e) {
            error_log('Payment reminder mail exception: ' . $e->getMessage());
            $emailStatus = 'failed';
        }
    }

    $inApp = false;
    if ($userId) {
        try {
            addNotification($pdo, $userId, 'guest', 'payment', $title, $message, $resId, $email !== '' ? $email : null, $emailStatus);
            $inApp = true;
        } catch (Throwable $e) {
            error_log('Payment reminder notification error: ' . $e->getMessage());
        }
    }

    if (!$inApp && $emailStatus !== 'sent') {
        $reason = ($userId === null && $email === '')
            ? 'No account or email on file.'
            : ($emailStatus === 'failed' ? 'The email could not be sent.' : 'Nothing could be delivered.');
        return ['ok' => false, 'in_app' => false, 'email' => $emailStatus, 'reason' => $reason];
    }

    try {
        $pdo->prepare('INSERT INTO payment_reminder_log (reservation_id, sent_by, in_app, email_status) VALUES (:r, :s, :a, :e)')
            ->execute(['r' => $resId, 's' => $sentBy, 'a' => $inApp ? 1 : 0, 'e' => $emailStatus]);
    } catch (Throwable $e) {
        error_log('Payment reminder log error: ' . $e->getMessage());
    }
    return ['ok' => true, 'in_app' => $inApp, 'email' => $emailStatus, 'reason' => ''];
}

/** Logs an entry to security_logs. */
/** Decodes a base64 data-URL image and saves it under assets/uploads/accommodations.
 *  Returns the relative path on success, or null (with $error set) on failure. */
function saveAccommodationImage(string $dataUrl, int $accommodationHint, ?string &$error): ?string
{
    if (!preg_match('/^data:image\/(jpeg|png|webp);base64,(.+)$/', $dataUrl, $matches)) {
        $error = 'Please choose a JPEG, PNG, or WEBP image.';
        return null;
    }

    $extMap = ['jpeg' => 'jpg', 'png' => 'png', 'webp' => 'webp'];
    $extension = $extMap[$matches[1]];
    $binary = base64_decode($matches[2], true);

    if ($binary === false) {
        $error = 'Could not read that image. Please try another file.';
        return null;
    }
    if (strlen($binary) > 5 * 1024 * 1024) {
        $error = 'Image is larger than 5MB. Please choose a smaller photo.';
        return null;
    }

    $uploadDir = __DIR__ . '/../assets/uploads/accommodations';
    if (!is_dir($uploadDir)) {
        mkdir($uploadDir, 0755, true);
    }

    $filename = 'acc' . $accommodationHint . '_' . time() . '_' . bin2hex(random_bytes(3)) . '.' . $extension;
    $fullPath = $uploadDir . '/' . $filename;

    if (file_put_contents($fullPath, $binary) === false) {
        $error = 'Could not save the photo on the server.';
        return null;
    }

    return 'assets/uploads/accommodations/' . $filename;
}

function logSecurity(PDO $pdo, ?int $userId, string $activity, string $status = 'success'): void
{
    $stmt = $pdo->prepare(
        'INSERT INTO security_logs (user_id, activity, ip_address, login_time, status)
         VALUES (:user_id, :activity, :ip, NOW(), :status)'
    );
    $stmt->execute([
        'user_id'  => $userId,
        'activity' => $activity,
        'ip'       => clientIp(),
        'status'   => $status,
    ]);
}

/** Reshapes a reservation (joined with accommodations) into the
 *  legacy field names dashboard-guest.js / dashboard-admin.js expect. */
function reservationRow(array $r): array
{
    return [
        'id'             => (int)$r['reservation_id'],
        'user_id'        => $r['user_id'] !== null ? (int)$r['user_id'] : null,
        'code'           => $r['code'],
        'guest_name'     => $r['guest_name'],
        'guest_email'    => $r['guest_email'],
        'guest_phone'    => $r['guest_phone'],
        'cabin_id'       => $r['slug'],
        'cabin_name'     => $r['accommodation_name'],
        'accommodation_id' => (int)$r['accommodation_id'],
        'check_in'       => $r['check_in_date'],
        'check_out'      => $r['check_out_date'],
        'guests_count'   => (int)$r['number_of_guests'],
        'payment_method' => $r['payment_method'],
        'total_amount'   => $r['total_amount'],
        'amount_paid'    => isset($r['amount_paid']) ? $r['amount_paid'] : '0.00',
        'status'         => $r['reservation_status'],
        'cancel_requested' => (bool)($r['cancel_requested'] ?? false),
        'cancel_reason'  => $r['cancel_reason'] ?? null,
        'payment_status' => $r['payment_status'],
        'created_by'     => $r['created_by'],
        'data'           => $r['data'] ? json_decode((string)$r['data'], true) : null,
        'created_at'     => $r['created_at'],
        'updated_at'     => $r['updated_at'],
    ];
}

/** Rental inventory (blankets, pillows, tents for rent and anything the admin adds).
 *  Kept in system_settings as rent_<id> = "price|stock|name" (the value column only
 *  holds 60 characters), so no schema change is needed. Defaults are created once. */
function rentalItems(PDO $pdo): array
{
    $load = function () use ($pdo): array {
        $items = [];
        $st = $pdo->query("SELECT setting_key, setting_value FROM system_settings WHERE setting_key LIKE 'rent\\_%'");
        foreach ($st->fetchAll() as $r) {
            $parts = explode('|', (string)$r['setting_value'], 3);
            if (count($parts) !== 3) { continue; }
            $items[] = ['id' => substr((string)$r['setting_key'], 5), 'price' => (int)$parts[0], 'stock' => (int)$parts[1], 'name' => $parts[2]];
        }
        return $items;
    };
    $items = $load();
    if (!$items) {
        $old = ['blankets' => 30, 'pillows' => 30];
        try {
            $st = $pdo->query("SELECT setting_key, setting_value FROM system_settings WHERE setting_key IN ('stock_blankets','stock_pillows')");
            foreach ($st->fetchAll() as $row) {
                $k = substr((string)$row['setting_key'], 6);
                if (isset($old[$k]) && is_numeric($row['setting_value'])) { $old[$k] = max(0, (int)$row['setting_value']); }
            }
        } catch (PDOException $e) { /* defaults */ }
        $defaults = [
            'rent_blankets' => '50|' . $old['blankets'] . '|Blanket',
            'rent_pillows'  => '50|' . $old['pillows'] . '|Pillow',
            'rent_tents'    => '500|10|Tent (for rent)',
        ];
        $ins = $pdo->prepare('INSERT IGNORE INTO system_settings (setting_key, setting_value) VALUES (:k, :v)');
        foreach ($defaults as $k => $v) { $ins->execute(['k' => $k, 'v' => $v]); }
        $items = $load();
    }
    $order = ['blankets' => 1, 'pillows' => 2, 'tents' => 3];
    usort($items, function ($x, $y) use ($order) {
        $ox = $order[$x['id']] ?? (10 + (int)substr($x['id'], 1));
        $oy = $order[$y['id']] ?? (10 + (int)substr($y['id'], 1));
        return $ox <=> $oy;
    });
    return $items;
}

/** Stock limit per rental item id. */
function addonStockLimits(PDO $pdo): array
{
    $limits = [];
    foreach (rentalItems($pdo) as $it) { $limits[$it['id']] = $it['stock']; }
    return $limits;
}

/** Rental units reserved per night: ['YYYY-MM-DD' => ['blankets'=>n, 'tents'=>n, ...]]. */
function addonUsedByNight(PDO $pdo, string $from, string $to): array
{
    $used = [];
    $st = $pdo->prepare(
        "SELECT check_in_date, check_out_date, data FROM reservations
         WHERE reservation_status IN ('pending','confirmed','completed')
           AND check_out_date > :from AND check_in_date < :to"
    );
    $st->execute(['from' => $from . ' 00:00:00', 'to' => $to . ' 23:59:59']);
    foreach ($st->fetchAll() as $r) {
        $d = $r['data'] ? json_decode((string)$r['data'], true) : null;
        $qty = reservationRentalQty(is_array($d) ? $d : []);
        if (!$qty) { continue; }
        $day = new DateTime(substr((string)$r['check_in_date'], 0, 10));
        $end = new DateTime(substr(effectiveCheckOut((string)$r['check_out_date'], $r['data']), 0, 10));
        for ($i = 0; $day < $end && $i < 120; $i++, $day->modify('+1 day')) {
            $k = $day->format('Y-m-d');
            foreach ($qty as $id => $n) { $used[$k][$id] = ($used[$k][$id] ?? 0) + $n; }
        }
    }
    return $used;
}

/** Rental quantities stored in a reservation's data (new "rentals" map, or the old blankets/pillows keys). */
function reservationRentalQty(array $d): array
{
    $out = [];
    if (isset($d['rentals']) && is_array($d['rentals'])) {
        foreach ($d['rentals'] as $id => $n) {
            $n = (int)$n;
            if ($n > 0 && preg_match('/^[a-z0-9]{1,12}$/', (string)$id)) { $out[(string)$id] = $n; }
        }
        return $out;
    }
    if (!empty($d['blankets'])) { $out['blankets'] = max(0, (int)$d['blankets']); }
    if (!empty($d['pillows']))  { $out['pillows']  = max(0, (int)$d['pillows']); }
    return array_filter($out);
}

/** Scheduled check-out, or the earlier date the guest actually checked out
 *  (reservations.data.actual_check_out). Once an actual check-out time is
 *  recorded the room is free again from that day, so it never extends a stay. */
function effectiveCheckOut(string $checkOut, $dataJson): string
{
    $d = is_string($dataJson) && $dataJson !== '' ? json_decode($dataJson, true) : null;
    $act = is_array($d) ? (string)($d['actual_check_out'] ?? '') : '';
    if ($act === '') { return $checkOut; }
    $ts = strtotime($act);
    if ($ts === false) { return $checkOut; }
    $actDate = date('Y-m-d', $ts);
    return $actDate < substr($checkOut, 0, 10) ? $actDate . substr($checkOut, 10) : $checkOut;
}

/** True when another active reservation (pending/confirmed/completed) already
 *  occupies this accommodation during [$checkIn, $checkOut). $excludeId skips
 *  the reservation being edited. */
function reservationOverlaps(PDO $pdo, int $accommodationId, string $checkIn, string $checkOut, int $excludeId = 0): bool
{
    $stmt = $pdo->prepare(
        "SELECT check_in_date, check_out_date, data FROM reservations
         WHERE accommodation_id = :aid
           AND reservation_id <> :ex
           AND reservation_status IN ('pending', 'confirmed', 'completed')
           AND check_in_date < :check_out
           AND check_out_date > :check_in"
    );
    $stmt->execute(['aid' => $accommodationId, 'ex' => $excludeId, 'check_in' => $checkIn, 'check_out' => $checkOut]);
    foreach ($stmt->fetchAll() as $r) {
        // Skip stays whose guest already checked out early: the room is free again.
        if (effectiveCheckOut((string)$r['check_out_date'], $r['data']) > $checkIn) { return true; }
    }
    return false;
}

const RESERVATION_SELECT = 'SELECT r.*, a.slug, a.accommodation_name FROM reservations r
     JOIN accommodations a ON a.accommodation_id = r.accommodation_id';

try {
    switch ($action) {

        /* ------------------------------------------------------------ */
        case 'session':
            echo json_encode(['success' => true, 'user' => $user]);
            break;

        /* ------------------------------------------------------------
           PROFILE / SETTINGS
        ------------------------------------------------------------ */
        case 'profile_update':
            requireLogin($user);
            requireModuleAccess($pdo, $user, 'settings');
            $firstname = trim((string)($input['firstname'] ?? ''));
            $lastname  = trim((string)($input['lastname'] ?? ''));
            $contact   = trim((string)($input['contact_number'] ?? ''));
            $address   = trim((string)($input['address'] ?? ''));

            if ($firstname === '' || $lastname === '') {
                http_response_code(422);
                echo json_encode(['success' => false, 'message' => 'First and last name are required.']);
                break;
            }

            $stmt = $pdo->prepare('UPDATE users SET firstname = :fn, lastname = :ln, contact_number = :cn, address = :addr WHERE user_id = :id');
            $stmt->execute(['fn' => $firstname, 'ln' => $lastname, 'cn' => $contact !== '' ? $contact : null, 'addr' => $address !== '' ? $address : null, 'id' => $user['id']]);

            $_SESSION['firstname']      = $firstname;
            $_SESSION['lastname']       = $lastname;
            $_SESSION['contact_number'] = $contact;
            $_SESSION['address']        = $address;

            echo json_encode(['success' => true, 'user' => currentUser()]);
            break;

        /* ------------------------------------------------------------
           PROFILE PHOTO: guest picks a photo (sent as a base64 data
           URL), we save it as a real file under assets/uploads/avatars
           and remember only the file path in the database - this is
           what actually fixes the photo not saving / not following the
           right account, since it's now tied to the user's row instead
           of the browser's localStorage.
        ------------------------------------------------------------ */
        case 'profile_photo_update':
            requireLogin($user);
            requireModuleAccess($pdo, $user, 'settings');
            $photo = (string)($input['photo'] ?? '');

            if ($photo === '' || !preg_match('/^data:image\/(jpeg|png);base64,(.+)$/', $photo, $matches)) {
                http_response_code(422);
                echo json_encode(['success' => false, 'message' => 'Please choose a JPEG or PNG image.']);
                break;
            }

            $extension = $matches[1] === 'jpeg' ? 'jpg' : 'png';
            $binary    = base64_decode($matches[2], true);

            if ($binary === false) {
                http_response_code(422);
                echo json_encode(['success' => false, 'message' => 'Could not read that image. Please try another file.']);
                break;
            }

            if (strlen($binary) > 3 * 1024 * 1024) {
                http_response_code(422);
                echo json_encode(['success' => false, 'message' => 'Image is larger than 3MB. Please choose a smaller photo.']);
                break;
            }

            $uploadDir = __DIR__ . '/../assets/uploads/avatars';
            if (!is_dir($uploadDir)) {
                mkdir($uploadDir, 0755, true);
            }

            $filename = 'user' . $user['id'] . '_' . time() . '.' . $extension;
            $fullPath = $uploadDir . '/' . $filename;

            if (file_put_contents($fullPath, $binary) === false) {
                http_response_code(500);
                echo json_encode(['success' => false, 'message' => 'Could not save the photo on the server.']);
                break;
            }

            $oldStmt = $pdo->prepare('SELECT profile_image FROM users WHERE user_id = :id');
            $oldStmt->execute(['id' => $user['id']]);
            $oldPath = $oldStmt->fetchColumn();
            if ($oldPath) {
                $oldFullPath = __DIR__ . '/../' . $oldPath;
                if (is_file($oldFullPath)) {
                    @unlink($oldFullPath);
                }
            }

            $relativePath = 'assets/uploads/avatars/' . $filename;

            $stmt = $pdo->prepare('UPDATE users SET profile_image = :img WHERE user_id = :id');
            $stmt->execute(['img' => $relativePath, 'id' => $user['id']]);

            $_SESSION['profile_image'] = $relativePath;

            echo json_encode(['success' => true, 'profile_image' => $relativePath, 'user' => currentUser()]);
            break;

        /* ------------------------------------------------------------
           CHANGE PASSWORD: guest confirms their current password, then
           sets a new one. Uses password_verify() against the stored
           hash - never compares plain text.
        ------------------------------------------------------------ */
        case 'change_password':
            requireLogin($user);
            requireModuleAccess($pdo, $user, 'settings');
            $currentPassword = (string)($input['current_password'] ?? '');
            $newPassword     = (string)($input['new_password'] ?? '');
            $confirmPassword = (string)($input['confirm_password'] ?? '');

            if ($currentPassword === '' || $newPassword === '' || $confirmPassword === '') {
                http_response_code(422);
                echo json_encode(['success' => false, 'message' => 'Please fill in all password fields.']);
                break;
            }
            $policyError = validatePasswordPolicy($newPassword, getSystemSettings($pdo)['password_policy_enabled'] === '1');
            if ($policyError !== null) {
                http_response_code(422);
                echo json_encode(['success' => false, 'message' => $policyError]);
                break;
            }
            if ($newPassword !== $confirmPassword) {
                http_response_code(422);
                echo json_encode(['success' => false, 'message' => 'New password and confirmation do not match.']);
                break;
            }

            $stmt = $pdo->prepare('SELECT password FROM users WHERE user_id = :id LIMIT 1');
            $stmt->execute(['id' => $user['id']]);
            $row = $stmt->fetch();

            if (!$row || !password_verify($currentPassword, $row['password'])) {
                http_response_code(422);
                echo json_encode(['success' => false, 'message' => 'Current password is incorrect.']);
                break;
            }

            $hashed = password_hash($newPassword, PASSWORD_DEFAULT);
            $update = $pdo->prepare('UPDATE users SET password = :password WHERE user_id = :id');
            $update->execute(['password' => $hashed, 'id' => $user['id']]);

            echo json_encode(['success' => true, 'message' => 'Password updated successfully.']);
            break;

        /* ------------------------------------------------------------
           USER MANAGEMENT (admin only)
        ------------------------------------------------------------ */
        /* ------------------------------------------------------------
           ACCOUNT SECURITY SETTINGS (admin only)
        ------------------------------------------------------------ */
        case 'security_settings_get':
            requireAdmin($user);
            echo json_encode(['success' => true, 'settings' => getSystemSettings($pdo)]);
            break;

        case 'security_settings_update':
            requireAdmin($user);
            $allowedKeys = [
                'two_factor_enabled'       => ['0', '1'],
                'activity_logging_enabled' => ['0', '1'],
                'password_policy_enabled'  => ['0', '1'],
                'session_timeout_minutes'  => null,
                'login_attempt_limit'      => null,
            ];
            $upsert = $pdo->prepare(
                'INSERT INTO system_settings (setting_key, setting_value) VALUES (:k, :v)
                 ON DUPLICATE KEY UPDATE setting_value = :v2'
            );
            foreach ($allowedKeys as $key => $allowedValues) {
                if (!array_key_exists($key, $input)) continue;
                $value = (string)$input[$key];
                if ($key === 'session_timeout_minutes' || $key === 'login_attempt_limit') {
                    $value = (string)max(1, (int)$value);
                } elseif ($allowedValues !== null && !in_array($value, $allowedValues, true)) {
                    continue;
                }
                $upsert->execute(['k' => $key, 'v' => $value, 'v2' => $value]);
            }
            echo json_encode(['success' => true, 'settings' => getSystemSettings($pdo)]);
            break;

        /* ------------------------------------------------------------
           ROLE & PERMISSION MATRIX (admin edits; every role reads its own)
        ------------------------------------------------------------ */
        case 'permissions_get':
            requireAdmin($user);
            echo json_encode(['success' => true, 'modules' => getAccessModuleMatrix($pdo)]);
            break;

        case 'permissions_update':
            requireAdmin($user);
            $moduleKey = (string)($input['module_key'] ?? '');
            $role      = (string)($input['role'] ?? '');
            $allowed   = !empty($input['allowed']) ? 1 : 0;

            if (!array_key_exists($moduleKey, ACCESS_MODULES) || !in_array($role, ['admin', 'staff', 'guest'], true)) {
                http_response_code(422);
                echo json_encode(['success' => false, 'message' => 'Invalid module or role.']);
                break;
            }

            // Safety guard: admin must always keep full system access
            // per the project spec, so this toggle only meaningfully
            // restricts the Staff and Guest columns.
            if ($role === 'admin' && $allowed === 0) {
                http_response_code(422);
                echo json_encode(['success' => false, 'message' => 'Admin must always have full access to every module.']);
                break;
            }

            ensureRolePermissionsSeeded($pdo);
            $upsert = $pdo->prepare(
                'INSERT INTO role_permissions (module_key, role, allowed) VALUES (:module_key, :role, :allowed)
                 ON DUPLICATE KEY UPDATE allowed = :allowed2'
            );
            $upsert->execute(['module_key' => $moduleKey, 'role' => $role, 'allowed' => $allowed, 'allowed2' => $allowed]);

            logSecurity($pdo, $user['id'], 'updated permission: ' . $moduleKey . ' (' . $role . ') -> ' . ($allowed ? 'allowed' : 'denied'));

            echo json_encode(['success' => true, 'modules' => getAccessModuleMatrix($pdo)]);
            break;

        case 'my_permissions':
            requireLogin($user);
            echo json_encode(['success' => true, 'permissions' => getPermissionsForRole($pdo, $user['role'])]);
            break;

        case 'users_list':
            // Admin: all accounts. Staff: guest accounts only.
            if (!isStaffOrAdmin($user)) deny('Admins only.', 403);
            $usersWhere = $user['role'] === 'admin' ? '' : " WHERE role = 'guest'";
            $stmt = $pdo->query('SELECT user_id, firstname, lastname, username, email, contact_number, role, status, created_at FROM users' . $usersWhere . ' ORDER BY user_id ASC');
            $rows = array_map(function ($u) {
                return [
                    'id'             => (int)$u['user_id'],
                    'user_id'        => 'USR-' . str_pad((string)$u['user_id'], 2, '0', STR_PAD_LEFT),
                    'firstname'      => $u['firstname'],
                    'lastname'       => $u['lastname'],
                    'name'           => trim($u['firstname'] . ' ' . $u['lastname']),
                    'username'       => $u['username'],
                    'email'          => $u['email'],
                    'contact_number' => $u['contact_number'],
                    'role'           => $u['role'],
                    'status'         => $u['status'],
                    'created_at'     => $u['created_at'],
                ];
            }, $stmt->fetchAll());
            echo json_encode(['success' => true, 'users' => $rows]);
            break;

        case 'users_create':
            requireAdmin($user);
            $firstname = trim((string)($input['firstname'] ?? ''));
            $lastname  = trim((string)($input['lastname'] ?? ''));
            $username  = trim((string)($input['username'] ?? ''));
            $email     = trim((string)($input['email'] ?? ''));
            $contact   = trim((string)($input['contact_number'] ?? ''));
            $role      = (string)($input['role'] ?? 'guest');
            $password  = (string)($input['password'] ?? '');

            if ($firstname === '' || $lastname === '' || $username === '' || $email === '') {
                http_response_code(422);
                echo json_encode(['success' => false, 'message' => 'First name, last name, username, and email are required.']);
                break;
            }
            if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
                http_response_code(422);
                echo json_encode(['success' => false, 'message' => 'Enter a valid email address.']);
                break;
            }
            if (!in_array($role, ['guest', 'staff', 'admin'], true)) {
                http_response_code(422);
                echo json_encode(['success' => false, 'message' => 'Invalid role.']);
                break;
            }
            if ($password === '') {
                $password = bin2hex(random_bytes(6)) . 'Aa!1'; // strong temp password if none supplied
            } elseif (($pwErr = validatePasswordPolicy($password)) !== null) {
                http_response_code(422);
                echo json_encode(['success' => false, 'message' => $pwErr]);
                break;
            }

            $check = $pdo->prepare('SELECT user_id FROM users WHERE email = :email OR username = :username LIMIT 1');
            $check->execute(['email' => $email, 'username' => $username]);
            if ($check->fetch()) {
                http_response_code(409);
                echo json_encode(['success' => false, 'message' => 'A user with this email or username already exists.']);
                break;
            }

            $stmt = $pdo->prepare(
                'INSERT INTO users (firstname, lastname, username, email, contact_number, password, role, status)
                 VALUES (:fn, :ln, :un, :em, :cn, :pw, :role, :status)'
            );
            $stmt->execute([
                'fn'     => $firstname,
                'ln'     => $lastname,
                'un'     => $username,
                'em'     => $email,
                'cn'     => $contact !== '' ? $contact : null,
                'pw'     => password_hash($password, PASSWORD_DEFAULT),
                'role'   => $role,
                'status' => 'active',
            ]);
            $newId = (int)$pdo->lastInsertId();
            logSecurity($pdo, $user['id'], 'Created user #' . $newId . ' (' . $username . ')');
            echo json_encode(['success' => true, 'user_id' => $newId]);
            break;

        case 'users_update':
            requireAdmin($user);
            $id = (int)($input['id'] ?? 0);
            if (!$id) { http_response_code(422); echo json_encode(['success' => false, 'message' => 'Missing id.']); break; }

            $map = [
                'firstname'      => 'firstname',
                'lastname'       => 'lastname',
                'username'       => 'username',
                'email'          => 'email',
                'contact_number' => 'contact_number',
            ];
            $fields = [];
            $params = ['id' => $id];
            foreach ($map as $inKey => $col) {
                if (isset($input[$inKey])) {
                    $val = trim((string)$input[$inKey]);
                    $fields[] = "$col = :$col";
                    $params[$col] = $val !== '' ? $val : null;
                }
            }
            if (isset($input['role']) && in_array($input['role'], ['guest', 'staff', 'admin'], true)) {
                $fields[] = 'role = :role';
                $params['role'] = $input['role'];
            }
            if (isset($input['status']) && in_array($input['status'], ['active', 'disabled'], true)) {
                $fields[] = 'status = :status';
                $params['status'] = $input['status'];
            }
            if (!empty($input['password'])) {
                if (($pwErr = validatePasswordPolicy((string)$input['password'])) !== null) {
                    http_response_code(422);
                    echo json_encode(['success' => false, 'message' => $pwErr]);
                    break;
                }
                $fields[] = 'password = :password';
                $params['password'] = password_hash((string)$input['password'], PASSWORD_DEFAULT);
            }
            if (empty($fields)) { echo json_encode(['success' => false, 'message' => 'Nothing to update.']); break; }

            if (isset($params['email']) || isset($params['username'])) {
                $check = $pdo->prepare('SELECT user_id FROM users WHERE (email = :email OR username = :username) AND user_id != :id LIMIT 1');
                $check->execute([
                    'email'    => $params['email']    ?? '',
                    'username' => $params['username'] ?? '',
                    'id'       => $id,
                ]);
                if ($check->fetch()) {
                    http_response_code(409);
                    echo json_encode(['success' => false, 'message' => 'Another user already uses that email or username.']);
                    break;
                }
            }

            $sql = 'UPDATE users SET ' . implode(', ', $fields) . ' WHERE user_id = :id';
            $pdo->prepare($sql)->execute($params);

            if ($user['id'] === $id) {
                foreach (['firstname', 'lastname', 'username', 'email', 'contact_number'] as $f) {
                    if (isset($params[$f])) $_SESSION[$f] = $params[$f];
                }
            }
            logSecurity($pdo, $user['id'], 'Updated user #' . $id);
            echo json_encode(['success' => true]);
            break;

        case 'users_delete':
            requireAdmin($user);
            $id = (int)($input['id'] ?? 0);
            if (!$id) { http_response_code(422); echo json_encode(['success' => false, 'message' => 'Missing id.']); break; }
            if ($id === (int)$user['id']) {
                http_response_code(422);
                echo json_encode(['success' => false, 'message' => 'You cannot delete your own account.']);
                break;
            }
            $pdo->prepare('DELETE FROM users WHERE user_id = :id')->execute(['id' => $id]);
            logSecurity($pdo, $user['id'], 'Deleted user #' . $id);
            echo json_encode(['success' => true]);
            break;

        /* ------------------------------------------------------------
           ACCOMMODATIONS
        ------------------------------------------------------------ */
        case 'accommodations_list':
            if ($user) requireModuleAccess($pdo, $user, 'accommodation');
            ensureAmenitiesColumn($pdo);
            ensureMaintenanceColumn($pdo);
            ensureTempBlockColumn($pdo);
            applyBundledAccommodationPhotos($pdo);
            $stmt = $pdo->query('SELECT * FROM accommodations ORDER BY accommodation_id ASC');
            $accRows = $stmt->fetchAll();
            // Average guest rating (from submitted feedback) for each accommodation.
            $ratingMap = [];
            foreach ($pdo->query("SELECT accommodation_id, ROUND(AVG(rating), 1) AS avg_rating, COUNT(*) AS rating_count
                                  FROM feedback_concerns
                                  WHERE category = 'feedback' AND rating IS NOT NULL AND accommodation_id IS NOT NULL
                                  GROUP BY accommodation_id")->fetchAll() as $rt) {
                $ratingMap[(int)$rt['accommodation_id']] = $rt;
            }
            foreach ($accRows as &$accRow) {
                $rtRow = $ratingMap[(int)($accRow['accommodation_id'] ?? 0)] ?? null;
                $accRow['temp_blocked_until'] = activeTempBlock($accRow['temp_blocked_until'] ?? '');
                $accRow['avg_rating']   = $rtRow ? (float)$rtRow['avg_rating'] : null;
                $accRow['rating_count'] = $rtRow ? (int)$rtRow['rating_count'] : 0;
                // If there is no image, or the saved upload no longer exists on disk
                // (Railway wipes uploads on deploy), use the bundled photo for that name.
                $img = (string)($accRow['image'] ?? '');
                $missing = $img === '' || (!preg_match('#^https?://#', $img) && !is_file(__DIR__ . '/../' . $img));
                if ($missing) {
                    $accRow['image'] = bundledPhotoForName((string)($accRow['accommodation_name'] ?? ''));
                }
                $decoded = isset($accRow['amenities']) && $accRow['amenities'] !== null ? json_decode($accRow['amenities'], true) : null;
                $accRow['amenities'] = is_array($decoded) ? $decoded : null;
            }
            unset($accRow);
            echo json_encode(['success' => true, 'accommodations' => $accRows]);
            break;

        case 'accommodations_trending':
            // Trending = ONLY accommodations na may kahit isang rating na
            // (hindi na fixed list). Ranked by average rating, tapos by dami
            // ng ratings, tapos by dami ng bookings.
            requireLogin($user);
            $stmt = $pdo->query(
                "SELECT a.accommodation_id, a.accommodation_name, a.slug, a.type, a.price, a.capacity, a.image,
                        rt.avg_rating, rt.rating_count,
                        (SELECT COUNT(*) FROM reservations r
                          WHERE r.accommodation_id = a.accommodation_id
                            AND r.reservation_status NOT IN ('cancelled', 'declined')) AS booking_count
                 FROM accommodations a
                 INNER JOIN (
                     SELECT accommodation_id,
                            ROUND(AVG(rating), 1) AS avg_rating,
                            COUNT(*) AS rating_count
                     FROM feedback_concerns
                     WHERE category = 'feedback' AND rating IS NOT NULL AND accommodation_id IS NOT NULL
                     GROUP BY accommodation_id
                 ) rt ON rt.accommodation_id = a.accommodation_id
                 WHERE a.status != 'unavailable'
                 ORDER BY rt.avg_rating DESC, rt.rating_count DESC, booking_count DESC
                 LIMIT 10"
            );
            echo json_encode(['success' => true, 'accommodations' => $stmt->fetchAll()]);
            break;

        case 'accommodation_reviews':
            // Lahat ng ratings/comments ng mga dating nag-stay sa ISANG
            // accommodation (para sa reviews modal ng Trending cards).
            requireLogin($user);
            $accId = (int)($input['accommodation_id'] ?? 0);
            if ($accId <= 0) { http_response_code(422); echo json_encode(['success' => false, 'message' => 'Accommodation is required.']); break; }
            $stmt = $pdo->prepare(
                "SELECT fc.feedback_id, fc.rating, fc.message, fc.submitted_at, fc.guest_name
                 FROM feedback_concerns fc
                 WHERE fc.category = 'feedback' AND fc.rating IS NOT NULL AND fc.accommodation_id = :id
                 ORDER BY fc.submitted_at DESC
                 LIMIT 200"
            );
            $stmt->execute(['id' => $accId]);
            $rows = $stmt->fetchAll();
            $sum = 0;
            foreach ($rows as &$row) {
                $sum += (int)$row['rating'];
                $nameParts = preg_split('/\s+/', trim((string)$row['guest_name']));
                $first = $nameParts[0] ?? 'Guest';
                $lastInitial = isset($nameParts[1]) && $nameParts[1] !== '' ? strtoupper($nameParts[1][0]) . '.' : '';
                $row['guest_display_name'] = trim($first . ' ' . $lastInitial);
                unset($row['guest_name']);
            }
            unset($row);
            $count = count($rows);
            echo json_encode([
                'success'    => true,
                'reviews'    => $rows,
                'rating_count' => $count,
                'avg_rating' => $count ? round($sum / $count, 1) : null
            ]);
            break;

        case 'accommodations_create':
            requireModuleAccess($pdo, $user, 'accommodation');
            $name     = trim((string)($input['accommodation_name'] ?? ''));
            $type     = (string)($input['type'] ?? 'cabin');
            $capacity = trim((string)($input['capacity'] ?? ''));
            $price    = (float)($input['price'] ?? 0);
            $desc     = trim((string)($input['description'] ?? ''));
            $slug     = trim((string)($input['slug'] ?? ''));
            ensureAmenitiesColumn($pdo);
            $amenities = sanitizeAmenities($input['amenities'] ?? null);

            if ($name === '') { http_response_code(422); echo json_encode(['success' => false, 'message' => 'Accommodation name is required.']); break; }
            if (!in_array($type, ['room', 'cabin', 'nipa', 'tent area'], true)) {
                http_response_code(422); echo json_encode(['success' => false, 'message' => 'Invalid type.']); break;
            }
            if ($slug === '') {
                $slug = strtolower(preg_replace('/[^a-z0-9]+/i', '-', $name));
                $slug = trim($slug, '-') . '-' . random_int(100, 999);
            }

            $imagePath = null;
            if (!empty($input['image'])) {
                $imgError = null;
                $imagePath = saveAccommodationImage((string)$input['image'], 0, $imgError);
                if ($imagePath === null) {
                    http_response_code(422);
                    echo json_encode(['success' => false, 'message' => $imgError]);
                    break;
                }
            }

            $stmt = $pdo->prepare(
                'INSERT INTO accommodations (slug, accommodation_name, description, amenities, type, capacity, price, status, image)
                 VALUES (:slug, :name, :desc, :amenities, :type, :capacity, :price, :status, :image)'
            );
            $stmt->execute([
                'slug'     => $slug,
                'name'     => $name,
                'desc'     => $desc !== '' ? $desc : null,
                'amenities' => $amenities,
                'type'     => $type,
                'capacity' => $capacity !== '' ? $capacity : null,
                'price'    => $price,
                'status'   => 'available',
                'image'    => $imagePath,
            ]);
            echo json_encode(['success' => true, 'accommodation_id' => (int)$pdo->lastInsertId()]);
            break;

        case 'accommodations_update':
            requireModuleAccess($pdo, $user, 'accommodation');
            $id = (int)($input['accommodation_id'] ?? 0);
            if (!$id) { http_response_code(422); echo json_encode(['success' => false, 'message' => 'Missing id.']); break; }

            ensureAmenitiesColumn($pdo);
            ensureMaintenanceColumn($pdo);
            $fields = [];
            $params = ['id' => $id];
            if (array_key_exists('amenities', $input) && is_array($input['amenities'])) {
                $fields[] = 'amenities = :amenities'; $params['amenities'] = sanitizeAmenities($input['amenities']);
            }
            if (isset($input['accommodation_name'])) { $fields[] = 'accommodation_name = :name'; $params['name'] = trim((string)$input['accommodation_name']); }
            if (isset($input['description']))         { $fields[] = 'description = :desc';         $params['desc'] = trim((string)$input['description']); }
            if (isset($input['capacity']))             { $fields[] = 'capacity = :capacity';         $params['capacity'] = trim((string)$input['capacity']); }
            if (isset($input['price']))                 { $fields[] = 'price = :price';               $params['price'] = (float)$input['price']; }
            if (isset($input['type']) && in_array($input['type'], ['room', 'cabin', 'nipa', 'tent area'], true)) {
                $fields[] = 'type = :type'; $params['type'] = $input['type'];
            }
            if (isset($input['status']) && in_array($input['status'], ['available', 'unavailable'], true)) {
                $fields[] = 'status = :status'; $params['status'] = $input['status'];
                // Maintenance end date only applies while unavailable; clear it when available again.
                $fields[] = 'maintenance_until = :mu';
                $mu = trim((string)($input['maintenance_until'] ?? ''));
                $params['mu'] = ($input['status'] === 'unavailable' && preg_match('/^\d{4}-\d{2}-\d{2}$/', $mu)) ? $mu : null;
                $fields[] = 'maintenance_reason = :mr';
                $mr = mb_substr(trim((string)($input['maintenance_reason'] ?? '')), 0, 255);
                $params['mr'] = ($input['status'] === 'unavailable' && $mr !== '') ? $mr : null;
            }
            if (!empty($input['image'])) {
                $imgError = null;
                $newImagePath = saveAccommodationImage((string)$input['image'], $id, $imgError);
                if ($newImagePath === null) {
                    http_response_code(422);
                    echo json_encode(['success' => false, 'message' => $imgError]);
                    break;
                }
                $oldImgStmt = $pdo->prepare('SELECT image FROM accommodations WHERE accommodation_id = :id');
                $oldImgStmt->execute(['id' => $id]);
                $oldImage = $oldImgStmt->fetchColumn();
                if ($oldImage) {
                    $oldFullPath = __DIR__ . '/../' . $oldImage;
                    if (is_file($oldFullPath)) {
                        @unlink($oldFullPath);
                    }
                }
                $fields[] = 'image = :image';
                $params['image'] = $newImagePath;
            }
            if (empty($fields)) { echo json_encode(['success' => false, 'message' => 'Nothing to update.']); break; }

            $pdo->prepare('UPDATE accommodations SET ' . implode(', ', $fields) . ' WHERE accommodation_id = :id')->execute($params);
            echo json_encode(['success' => true]);
            break;

        case 'accommodations_update_status':
            requireModuleAccess($pdo, $user, 'accommodation');
            $id     = (int)($input['accommodation_id'] ?? 0);
            $status = (string)($input['status'] ?? '');
            if (!$id || !in_array($status, ['available', 'unavailable'], true)) {
                http_response_code(422);
                echo json_encode(['success' => false, 'message' => 'Invalid accommodation or status.']);
                break;
            }
            ensureMaintenanceColumn($pdo);
            $mu = trim((string)($input['maintenance_until'] ?? ''));
            $mu = ($status === 'unavailable' && preg_match('/^\d{4}-\d{2}-\d{2}$/', $mu)) ? $mu : null;
            $mr = mb_substr(trim((string)($input['maintenance_reason'] ?? '')), 0, 255);
            $mr = ($status === 'unavailable' && $mr !== '') ? $mr : null;
            $pdo->prepare('UPDATE accommodations SET status = :status, maintenance_until = :mu, maintenance_reason = :mr WHERE accommodation_id = :id')
                ->execute(['status' => $status, 'mu' => $mu, 'mr' => $mr, 'id' => $id]);
            echo json_encode(['success' => true]);
            break;

        case 'accommodations_block_temp':
            // Admin only: temporarily block an accommodation for a number of hours
            // (for example, cleaning after a guest checks out). hours = 0 removes the block.
            requireAdmin($user);
            $id    = (int)($input['accommodation_id'] ?? 0);
            $hours = (int)($input['hours'] ?? -1);
            if (!$id || $hours < 0 || $hours > 72) {
                http_response_code(422);
                echo json_encode(['success' => false, 'message' => 'Enter a number of hours from 1 to 72.']);
                break;
            }
            ensureTempBlockColumn($pdo);
            $until = null;
            if ($hours > 0) {
                $until = (new DateTime('now', new DateTimeZone('Asia/Manila')))
                    ->modify('+' . $hours . ' hours')->format('Y-m-d H:i:s');
            }
            $pdo->prepare('UPDATE accommodations SET temp_blocked_until = :u WHERE accommodation_id = :id')
                ->execute(['u' => $until, 'id' => $id]);
            echo json_encode(['success' => true, 'temp_blocked_until' => $until]);
            break;

        case 'accommodations_delete':
            requireAdmin($user);
            $id = (int)($input['accommodation_id'] ?? 0);
            if (!$id) { http_response_code(422); echo json_encode(['success' => false, 'message' => 'Missing id.']); break; }
            $inUse = $pdo->prepare('SELECT COUNT(*) FROM reservations WHERE accommodation_id = :id');
            $inUse->execute(['id' => $id]);
            if ((int)$inUse->fetchColumn() > 0) {
                http_response_code(409);
                echo json_encode(['success' => false, 'message' => 'This accommodation has existing reservations and cannot be deleted.']);
                break;
            }
            $pdo->prepare('DELETE FROM accommodations WHERE accommodation_id = :id')->execute(['id' => $id]);
            echo json_encode(['success' => true]);
            break;

        /* ------------------------------------------------------------
           RESERVATIONS
        ------------------------------------------------------------ */
        case 'reservations_list':
            ensureAmountPaidColumn($pdo);
            requireLogin($user);
            requireModuleAccess($pdo, $user, 'reservation');
            autoCompleteCheckedOut($pdo);
            if (isStaffOrAdmin($user)) {
                $stmt = $pdo->query(RESERVATION_SELECT . ' ORDER BY r.created_at DESC');
                $rows = $stmt->fetchAll();
            } else {
                $stmt = $pdo->prepare(RESERVATION_SELECT . ' WHERE r.user_id = :uid ORDER BY r.created_at DESC');
                $stmt->execute(['uid' => $user['id']]);
                $rows = $stmt->fetchAll();
            }
            echo json_encode(['success' => true, 'reservations' => array_map('reservationRow', $rows)]);
            break;

        // Real accommodation availability, used by the Guest booking grid.
        // Only returns accommodation + dates (no guest name/contact info),
        // so any logged-in guest can safely use it to see which cabins are
        // actually free - no more fake/random availability.
        case 'availability_list':
            requireLogin($user);
            requireModuleAccess($pdo, $user, 'reservation');
            $stmt = $pdo->query(
                "SELECT a.slug, r.check_in_date, r.check_out_date, r.data
                 FROM reservations r
                 JOIN accommodations a ON a.accommodation_id = r.accommodation_id
                 WHERE r.reservation_status IN ('pending', 'confirmed', 'completed')"
            );
            $rows = $stmt->fetchAll();
            $bookings = [];
            foreach ($rows as $row) {
                // Once the guest's actual check-out is recorded, the room is available again.
                $out = effectiveCheckOut((string)$row['check_out_date'], $row['data']);
                if ($out <= (string)$row['check_in_date']) { continue; }
                $bookings[] = [
                    'slug'      => $row['slug'],
                    'check_in'  => $row['check_in_date'],
                    'check_out' => $out,
                ];
            }
            echo json_encode(['success' => true, 'bookings' => $bookings]);
            break;

        case 'inventory_list':
            requireLogin($user);
            requireModuleAccess($pdo, $user, 'reservation');
            $items = rentalItems($pdo);
            $limits = addonStockLimits($pdo);
            $used = addonUsedByNight($pdo, date('Y-m-d'), date('Y-m-d', strtotime('+400 days')));
            $remaining = [];
            foreach ($used as $day => $u) {
                foreach ($limits as $id => $lim) { $remaining[$day][$id] = max(0, $lim - ($u[$id] ?? 0)); }
            }
            echo json_encode(['success' => true, 'items' => $items, 'limits' => $limits, 'remaining' => $remaining]);
            break;

        case 'rental_item_save':
            requireModuleAccess($pdo, $user, 'accommodation');
            $rid   = trim((string)($input['id'] ?? ''));
            $rname = trim(preg_replace('/[|]/', ' ', (string)($input['name'] ?? '')));
            $rname = function_exists('mb_substr') ? mb_substr($rname, 0, 36) : substr($rname, 0, 36);
            $rprice = (int)($input['price'] ?? -1);
            $rstock = (int)($input['stock'] ?? -1);
            if ($rname === '' || $rprice < 0 || $rprice > 999999 || $rstock < 0 || $rstock > 99999) {
                deny('Please enter a name, a price and a stock count.', 422);
            }
            $existing = rentalItems($pdo);
            if ($rid === '') {
                $max = 0;
                foreach ($existing as $it) { if (preg_match('/^i(\d+)$/', $it['id'], $m)) { $max = max($max, (int)$m[1]); } }
                $rid = 'i' . ($max + 1);
            } elseif (!preg_match('/^[a-z0-9]{1,12}$/', $rid) || !in_array($rid, array_column($existing, 'id'), true)) {
                deny('Item not found.', 404);
            }
            $pdo->prepare('INSERT INTO system_settings (setting_key, setting_value) VALUES (:k, :v) ON DUPLICATE KEY UPDATE setting_value = VALUES(setting_value)')
                ->execute(['k' => 'rent_' . $rid, 'v' => $rprice . '|' . $rstock . '|' . $rname]);
            echo json_encode(['success' => true, 'items' => rentalItems($pdo)]);
            break;

        case 'rental_item_delete':
            requireModuleAccess($pdo, $user, 'accommodation');
            $rid = trim((string)($input['id'] ?? ''));
            if (!preg_match('/^i\d+$/', $rid)) { deny('Only items you added can be removed.', 422); }
            $pdo->prepare('DELETE FROM system_settings WHERE setting_key = :k')->execute(['k' => 'rent_' . $rid]);
            echo json_encode(['success' => true, 'items' => rentalItems($pdo)]);
            break;

        case 'reservations_create':
            requireLogin($user);
            requireModuleAccess($pdo, $user, 'reservation');
            // Staff and admin both manage the front-desk / reservation panel,
            // so both are allowed to record a reservation as already
            // confirmed (walk-in guests), unlike a regular guest self-booking
            // through the public site, which always starts as 'pending'.
            $isAdmin = in_array($user['role'], ['admin', 'staff'], true);

            $guestName  = trim((string)($input['guest_name'] ?? ($user['firstname'] . ' ' . $user['lastname'])));
            $guestEmail = trim((string)($input['guest_email'] ?? ($user['email'] ?? '')));
            $guestPhone = trim((string)($input['guest_phone'] ?? ''));
            $cabinId    = trim((string)($input['cabin_id'] ?? ''));
            $cabinName  = trim((string)($input['cabin_name'] ?? ''));
            $checkIn    = trim((string)($input['check_in'] ?? ''));
            $checkOut   = trim((string)($input['check_out'] ?? ''));
            $guestsCnt  = max(1, (int)($input['guests_count'] ?? 1));
            $payment    = trim((string)($input['payment_method'] ?? ''));
            $total      = (float)($input['total_amount'] ?? 0);
            $status     = $isAdmin ? (string)($input['status'] ?? 'confirmed') : 'pending';
            ensureAmountPaidColumn($pdo);
            // Walk-in (admin/staff): the amount actually received is typed in.
            // Online (guest): depends on the receipt/reference they submitted.
            if ($isAdmin) {
                $amountPaid = max(0.0, min($total, (float)($input['amount_paid'] ?? 0)));
            } else {
                // Online (guest): the receipt / GCash reference is only a claim.
                // Payment stays unpaid until staff confirm the booking.
                $amountPaid = 0.0;
            }
            $payStatus = paymentStatusFor($total, $amountPaid);
            // Reference number: the server always assigns the next free number for
            // the prefix (e.g. CMY-2026-NIP-), so two bookings never share a code.
            $clientCode = trim((string)($input['code'] ?? ''));
            if (preg_match('/^(CMY-\d{4}-[A-Z0-9]{2,5})-\d+$/', $clientCode, $cm)) {
                $codePrefix = $cm[1];
            } else {
                $codePrefix = 'CMY-' . date('Y') . '-' . strtoupper(substr(preg_replace('/[^A-Za-z0-9]/', '', $cabinId), 0, 3));
            }
            $data       = $input['data'] ?? null;
            $gcashRef   = is_array($data) ? trim((string)($data['gcashRef'] ?? '')) : '';
            if (!$isAdmin && stripos($payment, 'gcash') !== false && !preg_match('/^\d{13}$/', $gcashRef)) {
                deny('GCash reference number must be exactly 13 digits.', 422);
            }
            try { $pdo->query("SELECT GET_LOCK('cmy_reservation_code', 5)")->fetch(); } catch (PDOException $e) { /* best effort */ }

            if ($guestName === '' || $cabinId === '' || $checkIn === '' || $checkOut === '') {
                http_response_code(422);
                echo json_encode(['success' => false, 'message' => 'Missing required booking details.']);
                break;
            }

            // Resolve (or create) the accommodation row from the slug
            // the front-end already uses (nipa1, glass, tent, ...).
            $stmt = $pdo->prepare('SELECT accommodation_id FROM accommodations WHERE slug = :slug');
            $stmt->execute(['slug' => $cabinId]);
            $accommodationId = $stmt->fetchColumn();
            // Temporary block set by the admin: guests cannot book until it ends.
            if ($accommodationId && !$isAdmin) {
                ensureTempBlockColumn($pdo);
                $tb = $pdo->prepare('SELECT temp_blocked_until FROM accommodations WHERE accommodation_id = :id');
                $tb->execute(['id' => $accommodationId]);
                if (activeTempBlock($tb->fetchColumn())) {
                    deny('This accommodation is temporarily unavailable. Please try again later.', 409);
                }
            }
            if (!$accommodationId) {
                $stmt = $pdo->prepare(
                    'INSERT INTO accommodations (slug, accommodation_name, price) VALUES (:slug, :name, :price)'
                );
                $stmt->execute(['slug' => $cabinId, 'name' => $cabinName !== '' ? $cabinName : $cabinId, 'price' => $total]);
                $accommodationId = (int)$pdo->lastInsertId();
            }

            $userIdForRow = $isAdmin ? (isset($input['user_id']) ? (int)$input['user_id'] : null) : $user['id'];

            // ---- Double-booking guard ---------------------------------
            // 1) I-lock muna ang row ng accommodation na ito (FOR UPDATE).
            //    Kung dalawang booking request ang dumating para sa parehong
            //    cabin nang halos sabay-sabay, hihintayin ng pangalawa na
            //    matapos muna ang una - hindi na sila pareho makakakuha ng
            //    "available" nang sabay.
            // 2) Pagkatapos lang ma-lock, i-che-check kung may existing
            //    pending/confirmed reservation na overlapping ang petsa.
            $pdo->beginTransaction();
            try {
                $seqStmt = $pdo->prepare('SELECT code FROM reservations WHERE code LIKE :p');
                $seqStmt->execute(['p' => $codePrefix . '-%']);
                $maxSeq = 0;
                foreach ($seqStmt->fetchAll(PDO::FETCH_COLUMN) as $existingCode) {
                    if (preg_match('/-(\d+)$/', (string)$existingCode, $sm)) { $maxSeq = max($maxSeq, (int)$sm[1]); }
                }
                $code = $codePrefix . '-' . str_pad((string)($maxSeq + 1), 2, '0', STR_PAD_LEFT);
                if (is_array($data)) { $data['code'] = $code; }
                $lockStmt = $pdo->prepare('SELECT accommodation_id FROM accommodations WHERE accommodation_id = :id FOR UPDATE');
                $lockStmt->execute(['id' => $accommodationId]);

                // ---- Rental stock (blankets, pillows, tents, added items) per night ----
                $wantQty = reservationRentalQty(is_array($data) ? $data : []);
                if ($wantQty) {
                    $rItems = [];
                    foreach (rentalItems($pdo) as $it) { $rItems[$it['id']] = $it; }
                    $dFrom = substr($checkIn, 0, 10);
                    $dTo   = substr($checkOut, 0, 10);
                    $usedMap = addonUsedByNight($pdo, $dFrom, $dTo);
                    $day = new DateTime($dFrom);
                    $endDay = new DateTime($dTo);
                    for ($i = 0; $day < $endDay && $i < 120; $i++, $day->modify('+1 day')) {
                        $u = $usedMap[$day->format('Y-m-d')] ?? [];
                        foreach ($wantQty as $rid2 => $n) {
                            if (!isset($rItems[$rid2])) { continue; }
                            if (($u[$rid2] ?? 0) + $n > $rItems[$rid2]['stock']) {
                                $pdo->rollBack();
                                http_response_code(409);
                                echo json_encode(['success' => false, 'message' => 'Not enough ' . strtolower($rItems[$rid2]['name']) . ' left on ' . $day->format('M j, Y') . '. Please lower the quantity.']);
                                break 3;
                            }
                        }
                    }
                }

                $overlapStmt = $pdo->prepare(
                    "SELECT check_in_date, check_out_date, data FROM reservations
                     WHERE accommodation_id = :accommodation_id
                       AND reservation_status IN ('pending', 'confirmed', 'completed')
                       AND check_in_date < :check_out
                       AND check_out_date > :check_in
                     LIMIT 1"
                );
                $overlapStmt->execute([
                    'accommodation_id' => $accommodationId,
                    'check_in'         => $checkIn,
                    'check_out'        => $checkOut,
                ]);

                $isTaken = false;
                foreach ($overlapStmt->fetchAll() as $ov) {
                    if (effectiveCheckOut((string)$ov['check_out_date'], $ov['data']) > $checkIn) { $isTaken = true; break; }
                }
                if ($isTaken) {
                    $pdo->rollBack();
                    http_response_code(409);
                    echo json_encode([
                        'success' => false,
                        'message' => 'This accommodation is no longer available for the selected dates. Please choose different dates or another accommodation.',
                    ]);
                    break;
                }

                $stmt = $pdo->prepare(
                    'INSERT INTO reservations
                        (code, user_id, accommodation_id, guest_name, guest_email, guest_phone,
                         check_in_date, check_out_date, number_of_guests, payment_method, total_amount, amount_paid,
                         reservation_status, payment_status, created_by, data)
                     VALUES
                        (:code, :user_id, :accommodation_id, :guest_name, :guest_email, :guest_phone,
                         :check_in_date, :check_out_date, :number_of_guests, :payment_method, :total_amount, :amount_paid,
                         :reservation_status, :payment_status, :created_by, :data)'
                );
                $stmt->execute([
                    'code'               => $code,
                    'user_id'            => $userIdForRow,
                    'accommodation_id'   => $accommodationId,
                    'guest_name'         => $guestName,
                    'guest_email'        => $guestEmail,
                    'guest_phone'        => $guestPhone,
                    'check_in_date'      => $checkIn,
                    'check_out_date'     => $checkOut,
                    'number_of_guests'   => $guestsCnt,
                    'payment_method'     => $payment,
                    'total_amount'       => $total,
                    'amount_paid'        => $amountPaid,
                    'reservation_status' => $status,
                    'payment_status'     => $payStatus,
                    'created_by'         => $isAdmin ? 'admin' : 'guest',
                    'data'               => $data !== null ? json_encode($data) : null,
                ]);
                $newId = (int)$pdo->lastInsertId();

                // A reservation always gets a matching payments row (per the ERD).
                $stmt = $pdo->prepare(
                    'INSERT INTO payments (reservation_id, payment_method, reference_number, amount, payment_status, payment_date)
                     VALUES (:reservation_id, :payment_method, :reference_number, :amount, :payment_status, :payment_date)'
                );
                $stmt->execute([
                    'reservation_id'   => $newId,
                    'payment_method'   => $payment,
                    'reference_number' => $gcashRef !== '' ? $gcashRef : $code,
                    'amount'           => $amountPaid,
                    'payment_status'   => $payStatus,
                    'payment_date'     => $amountPaid > 0 ? date('Y-m-d H:i:s') : null,
                ]);

                $pdo->commit();
            } catch (PDOException $e) {
                $pdo->rollBack();
                http_response_code(500);
                echo json_encode(['success' => false, 'message' => 'Could not save the reservation. Please try again.']);
                break;
            }

            if ($isAdmin) {
                if ($userIdForRow) {
                    addNotification($pdo, $userIdForRow, 'guest', 'confirmation', 'Reservation Added', 'A reservation was created for you by Camp Mayagay staff.', $newId);
                }
            } else {
                addNotification($pdo, null, 'admin', 'booking', 'New booking received', $guestName . ' booked ' . $cabinName . '.', $newId);
                $in  = date('M j, Y', strtotime($checkIn));
                $out = date('M j, Y', strtotime($checkOut));
                notifyGuestWithEmail($pdo, (int)$user['id'], $guestEmail, 'confirmation', 'Booking Received',
                    "Hi " . $guestName . ",\n\nWe received your booking. Here are the details:\n\n" .
                    "Reference no.: " . $code . "\nAccommodation: " . $cabinName . "\n" .
                    "Check-in: " . $in . ", 2:00 PM\nCheck-out: " . $out . ", 12:00 NN\n" .
                    "Total amount: PHP " . number_format($total, 2) . "\nPayment method: " . $payment . "\n\n" .
                    "Status: PENDING. Camp Mayagay will verify your payment and email you once your booking is confirmed.", $newId);
                addNotification($pdo, $user['id'], 'guest', 'payment', 'Payment Received', 'We received your payment details. Camp Mayagay will verify them and confirm your booking.', $newId);
            }

            $stmt = $pdo->prepare(RESERVATION_SELECT . ' WHERE r.reservation_id = :id');
            $stmt->execute(['id' => $newId]);
            echo json_encode(['success' => true, 'reservation' => reservationRow($stmt->fetch())]);
            break;

        case 'reservation_checkinout':
            // Records the actual time the guest arrived / left (kept inside reservations.data).
            requireModuleAccess($pdo, $user, 'reservation');
            $id     = (int)($input['id'] ?? 0);
            $field  = (string)($input['field'] ?? '');      // 'check_in' or 'check_out'
            $clear  = !empty($input['clear']);
            $timeIn = trim((string)($input['time'] ?? ''));
            if (!$id || !in_array($field, ['check_in', 'check_out'], true)) {
                deny('Invalid request.', 422);
            }
            $key = $field === 'check_in' ? 'actual_check_in' : 'actual_check_out';
            $cur = $pdo->prepare('SELECT reservation_status, data FROM reservations WHERE reservation_id = :id');
            $cur->execute(['id' => $id]);
            $row = $cur->fetch();
            if (!$row) { deny('Reservation not found.', 404); }
            if ($row['reservation_status'] !== 'confirmed') {
                deny('Arrival and departure times can only be set while the reservation is confirmed.', 409);
            }
            $data = $row['data'] ? json_decode((string)$row['data'], true) : [];
            if (!is_array($data)) { $data = []; }
            if ($clear) {
                unset($data[$key]);
            } else {
                $stamp = $timeIn !== '' ? strtotime($timeIn) : time();
                if ($stamp === false) { deny('Invalid date or time.', 422); }
                $data[$key] = date('Y-m-d H:i:s', $stamp);
            }
            $pdo->prepare('UPDATE reservations SET data = :d WHERE reservation_id = :id')
                ->execute(['d' => json_encode($data), 'id' => $id]);
            $stmt = $pdo->prepare(RESERVATION_SELECT . ' WHERE r.reservation_id = :id');
            $stmt->execute(['id' => $id]);
            echo json_encode(['success' => true, 'reservation' => reservationRow($stmt->fetch())]);
            break;

        case 'emergency_report':
            // A logged-in guest reports an emergency; admin/staff see it in Incident Reports + a notification.
            requireLogin($user);
            ensureIncidentTable($pdo);
            $desc = trim((string)($input['description'] ?? ''));
            if ($desc === '') { deny('Please describe what is happening.', 422); }
            $types = ['Injury / Medical', 'Fire', 'Theft / Lost item', 'Property damage', 'Guest dispute', 'Weather / Calamity', 'Other'];
            $type  = in_array($input['incident_type'] ?? '', $types, true) ? $input['incident_type'] : 'Other';
            $gname = trim(($user['firstname'] ?? '') . ' ' . ($user['lastname'] ?? ''));
            $recent = $pdo->prepare("SELECT COUNT(*) FROM incident_reports WHERE reported_by = :rb AND created_at > (NOW() - INTERVAL 60 SECOND)");
            $recent->execute(['rb' => 'Guest: ' . $gname]);
            if ((int)$recent->fetchColumn() > 0) { deny('Your emergency report was just sent. Please wait a minute before sending another.', 429); }
            $loc = mb_substr(trim((string)($input['location'] ?? '')), 0, 120);
            $num = mb_substr(trim((string)($input['contact_number'] ?? '')), 0, 40);
            $pdo->prepare("INSERT INTO incident_reports (incident_date, location, incident_type, severity, description, people_involved,
                           contact_person, contact_number, action_taken, status, reported_by)
                           VALUES (NOW(), :loc, :t, 'High', :ds, :pi, :cp, :cn, '', 'Open', :rb)")
                ->execute(['loc' => $loc, 't' => $type, 'ds' => $desc, 'pi' => $gname, 'cp' => $gname, 'cn' => $num, 'rb' => 'Guest: ' . $gname]);
            $msg = mb_substr($gname . ' - ' . $type . ($loc !== '' ? ' at ' . $loc : '') . ($num !== '' ? '. Contact: ' . $num : ''), 0, 250);
            $pdo->prepare("INSERT INTO notifications (user_id, audience, notification_type, title, message) VALUES (NULL, 'admin', 'announcement', 'EMERGENCY reported by a guest', :m)")
                ->execute(['m' => $msg]);
            echo json_encode(['success' => true]);
            break;

        case 'incidents_list':
            requireModuleAccess($pdo, $user, 'reservation');
            ensureIncidentTable($pdo);
            $rows = $pdo->query('SELECT * FROM incident_reports ORDER BY incident_date DESC, incident_id DESC LIMIT 500')->fetchAll();
            echo json_encode(['success' => true, 'incidents' => $rows]);
            break;

        case 'incident_save':
            requireModuleAccess($pdo, $user, 'reservation');
            ensureIncidentTable($pdo);
            $iid   = (int)($input['id'] ?? 0);
            $when  = strtotime((string)($input['incident_date'] ?? ''));
            $desc  = trim((string)($input['description'] ?? ''));
            if ($when === false || $desc === '') {
                deny('Date/time and description are required.', 422);
            }
            $types = ['Injury / Medical', 'Fire', 'Theft / Lost item', 'Property damage', 'Guest dispute', 'Weather / Calamity', 'Other'];
            $sevs  = ['Low', 'Medium', 'High'];
            $stats = ['Open', 'In progress', 'Resolved'];
            $type  = in_array($input['incident_type'] ?? '', $types, true) ? $input['incident_type'] : 'Other';
            $sev   = in_array($input['severity'] ?? '', $sevs, true) ? $input['severity'] : 'Low';
            $stat  = in_array($input['status'] ?? '', $stats, true) ? $input['status'] : 'Open';
            $vals = [
                'd' => date('Y-m-d H:i:s', $when),
                'loc' => mb_substr(trim((string)($input['location'] ?? '')), 0, 120),
                't' => $type, 'sv' => $sev, 'ds' => $desc,
                'pi' => mb_substr(trim((string)($input['people_involved'] ?? '')), 0, 255),
                'cp' => mb_substr(trim((string)($input['contact_person'] ?? '')), 0, 150),
                'cn' => mb_substr(trim((string)($input['contact_number'] ?? '')), 0, 40),
                'at' => trim((string)($input['action_taken'] ?? '')),
                'st' => $stat,
            ];
            if ($iid) {
                $vals['id'] = $iid;
                $pdo->prepare('UPDATE incident_reports SET incident_date=:d, location=:loc, incident_type=:t, severity=:sv, description=:ds,
                               people_involved=:pi, contact_person=:cp, contact_number=:cn, action_taken=:at, status=:st WHERE incident_id=:id')
                    ->execute($vals);
            } else {
                $vals['rb'] = trim(($user['firstname'] ?? '') . ' ' . ($user['lastname'] ?? ''));
                $pdo->prepare('INSERT INTO incident_reports (incident_date, location, incident_type, severity, description, people_involved,
                               contact_person, contact_number, action_taken, status, reported_by)
                               VALUES (:d,:loc,:t,:sv,:ds,:pi,:cp,:cn,:at,:st,:rb)')
                    ->execute($vals);
            }
            echo json_encode(['success' => true]);
            break;

        case 'incident_delete':
            requireModuleAccess($pdo, $user, 'reservation');
            ensureIncidentTable($pdo);
            $iid = (int)($input['id'] ?? 0);
            if (!$iid) { deny('Invalid id.', 422); }
            $pdo->prepare('DELETE FROM incident_reports WHERE incident_id = :id')->execute(['id' => $iid]);
            echo json_encode(['success' => true]);
            break;

        case 'reservations_update_status':
            requireModuleAccess($pdo, $user, 'reservation');
            $id     = (int)($input['id'] ?? 0);
            $status = (string)($input['status'] ?? '');
            $allowed = ['pending', 'confirmed', 'declined', 'cancelled', 'completed'];
            if (!$id || !in_array($status, $allowed, true)) {
                http_response_code(422);
                echo json_encode(['success' => false, 'message' => 'Invalid id or status.']);
                break;
            }
            // Bringing a declined/cancelled booking back (or re-activating any)
            // must not double-book the accommodation.
            if (in_array($status, ['pending', 'confirmed', 'completed'], true)) {
                $cur = $pdo->prepare('SELECT accommodation_id, check_in_date, check_out_date FROM reservations WHERE reservation_id = :id');
                $cur->execute(['id' => $id]);
                $curRow = $cur->fetch();
                if ($curRow && reservationOverlaps($pdo, (int)$curRow['accommodation_id'], (string)$curRow['check_in_date'], (string)$curRow['check_out_date'], $id)) {
                    deny('This reservation cannot be restored or updated: another reservation already occupies this accommodation on the same dates.', 409);
                }
            }
            $pdo->prepare('UPDATE reservations SET reservation_status = :status WHERE reservation_id = :id')
                ->execute(['status' => $status, 'id' => $id]);
            $statusReason = mb_substr(trim((string)($input['reason'] ?? '')), 0, 300);
            if (in_array($status, ['declined', 'cancelled'], true) && $statusReason !== '') {
                $pdo->prepare('UPDATE reservations SET cancel_requested = 0, cancel_reason = :r WHERE reservation_id = :id')
                    ->execute(['r' => $statusReason, 'id' => $id]);
            }

            // Payment status is no longer flipped to 'paid' just because a booking
            // is confirmed - it follows the amount actually paid (see payments_record).
            if ($status === 'declined' || $status === 'cancelled') {
                $pdo->prepare("UPDATE payments SET payment_status = 'refunded' WHERE reservation_id = :id")
                    ->execute(['id' => $id]);
                $pdo->prepare("UPDATE reservations SET payment_status = 'refunded' WHERE reservation_id = :id")
                    ->execute(['id' => $id]);
            }

            $stmt = $pdo->prepare(RESERVATION_SELECT . ' WHERE r.reservation_id = :id');
            $stmt->execute(['id' => $id]);
            $row = $stmt->fetch();
            if ($row && $row['user_id']) {
                $extra = in_array($status, ['declined', 'cancelled'], true) ? ' Your payment will be refunded.' : '';
                if ($statusReason !== '' && $extra !== '') { $extra = ' Reason: ' . $statusReason . '.' . $extra; }
                notifyGuestWithEmail($pdo, (int)$row['user_id'], $row['guest_email'] ?? null, 'confirmation', 'Reservation ' . ucfirst($status),
                    'Your reservation ' . $row['code'] . ' (' . ($row['accommodation_name'] ?? 'Camp Mayagay') . ') is now ' . strtoupper($status) . '.' . $extra, $id);
            }
            echo json_encode(['success' => true, 'reservation' => $row ? reservationRow($row) : null]);
            break;

        case 'reservations_update':
            requireModuleAccess($pdo, $user, 'reservation');
            $id = (int)($input['id'] ?? 0);
            if (!$id) { http_response_code(422); echo json_encode(['success' => false, 'message' => 'Missing id.']); break; }

            $map = [
                'guest_name'     => 'guest_name',
                'guest_email'    => 'guest_email',
                'guest_phone'    => 'guest_phone',
                'check_in'       => 'check_in_date',
                'check_out'      => 'check_out_date',
                'payment_method' => 'payment_method',
            ];
            $fields = [];
            $params = ['id' => $id];
            foreach ($map as $inKey => $col) {
                if (isset($input[$inKey])) { $fields[] = "$col = :$col"; $params[$col] = $input[$inKey]; }
            }
            if (isset($input['guests_count'])) { $fields[] = 'number_of_guests = :number_of_guests'; $params['number_of_guests'] = (int)$input['guests_count']; }
            if (isset($input['total_amount'])) { $fields[] = 'total_amount = :total_amount'; $params['total_amount'] = (float)$input['total_amount']; }
            if (empty($fields)) { echo json_encode(['success' => false, 'message' => 'Nothing to update.']); break; }

            // Changing the dates must not double-book the accommodation.
            if (isset($input['check_in']) || isset($input['check_out'])) {
                $cur = $pdo->prepare('SELECT accommodation_id, reservation_status, check_in_date, check_out_date FROM reservations WHERE reservation_id = :id');
                $cur->execute(['id' => $id]);
                $curRow = $cur->fetch();
                if ($curRow && in_array($curRow['reservation_status'], ['pending', 'confirmed', 'completed'], true)) {
                    $newIn  = isset($input['check_in'])  ? (string)$input['check_in']  : (string)$curRow['check_in_date'];
                    $newOut = isset($input['check_out']) ? (string)$input['check_out'] : (string)$curRow['check_out_date'];
                    if ($newOut <= $newIn) {
                        deny('Check-out must be after check-in.', 422);
                    }
                    if (reservationOverlaps($pdo, (int)$curRow['accommodation_id'], $newIn, $newOut, $id)) {
                        deny('This accommodation is no longer available for the selected dates.', 409);
                    }
                }
            }

            $sql = 'UPDATE reservations SET ' . implode(', ', $fields) . ' WHERE reservation_id = :id';
            $pdo->prepare($sql)->execute($params);

            $stmt = $pdo->prepare(RESERVATION_SELECT . ' WHERE r.reservation_id = :id');
            $stmt->execute(['id' => $id]);
            $row = $stmt->fetch();
            if ($row && $row['user_id']) {
                addNotification($pdo, (int)$row['user_id'], 'guest', 'announcement', 'Reservation Updated', 'Your reservation ' . $row['code'] . ' details were updated.', $id);
            }
            echo json_encode(['success' => true, 'reservation' => $row ? reservationRow($row) : null]);
            break;

        case 'reservations_cancel':
            requireLogin($user);
            requireModuleAccess($pdo, $user, 'reservation');
            $id = (int)($input['id'] ?? 0);
            $reason = trim((string)($input['reason'] ?? ''));
            $stmt = $pdo->prepare('SELECT * FROM reservations WHERE reservation_id = :id');
            $stmt->execute(['id' => $id]);
            $row = $stmt->fetch();
            if (!$row || ((int)$row['user_id'] !== $user['id'] && !isStaffOrAdmin($user))) {
                deny('Reservation not found.', 404);
            }
            if (in_array($row['reservation_status'], ['cancelled', 'declined', 'completed'], true)) {
                http_response_code(422);
                echo json_encode(['success' => false, 'message' => 'This reservation can no longer be cancelled.']);
                break;
            }
            if ($reason === '') {
                http_response_code(422);
                echo json_encode(['success' => false, 'message' => 'Please tell us why you want to cancel.']);
                break;
            }
            // Confirmed bookings can no longer be cancelled by guests.
            if (!isStaffOrAdmin($user) && $row['reservation_status'] === 'confirmed') {
                http_response_code(422);
                echo json_encode(['success' => false, 'message' => 'Confirmed bookings can no longer be cancelled.']);
                break;
            }
            // Guests can only cancel within 24 hours after booking (staff/admin are exempt).
            if (!isStaffOrAdmin($user) && !empty($row['created_at']) && strtotime((string)$row['created_at']) < time() - 24 * 3600) {
                http_response_code(422);
                echo json_encode(['success' => false, 'message' => 'Cancellation is only allowed within 24 hours after booking.']);
                break;
            }
            $pdo->prepare("UPDATE reservations SET cancel_requested = 1, cancel_reason = :reason WHERE reservation_id = :id")
                ->execute(['reason' => $reason, 'id' => $id]);
            addNotification($pdo, null, 'admin', 'booking', 'Cancellation requested', $row['guest_name'] . ' requested to cancel reservation ' . $row['code'] . '. Reason: ' . $reason, $id);
            $stmt = $pdo->prepare(RESERVATION_SELECT . ' WHERE r.reservation_id = :id');
            $stmt->execute(['id' => $id]);
            echo json_encode(['success' => true, 'reservation' => reservationRow($stmt->fetch())]);
            break;

        case 'reservations_approve_cancel':
            requireModuleAccess($pdo, $user, 'reservation');
            $id = (int)($input['id'] ?? 0);
            $stmt = $pdo->prepare('SELECT * FROM reservations WHERE reservation_id = :id');
            $stmt->execute(['id' => $id]);
            $row = $stmt->fetch();
            if (!$row || !$row['cancel_requested']) {
                http_response_code(422);
                echo json_encode(['success' => false, 'message' => 'No pending cancellation request for this reservation.']);
                break;
            }
            $pdo->prepare("UPDATE reservations SET reservation_status = 'cancelled', cancel_requested = 0 WHERE reservation_id = :id")->execute(['id' => $id]);
            $pdo->prepare("UPDATE payments SET payment_status = 'refunded' WHERE reservation_id = :id")->execute(['id' => $id]);
            $pdo->prepare("UPDATE reservations SET payment_status = 'refunded' WHERE reservation_id = :id")->execute(['id' => $id]);
            if ($row['user_id']) {
                notifyGuestWithEmail($pdo, (int)$row['user_id'], $row['guest_email'] ?? null, 'confirmation', 'Cancellation approved', 'Your cancellation request for reservation ' . $row['code'] . ' has been approved. Your payment will be returned to you in a few minutes.', $id);
            }
            $stmt = $pdo->prepare(RESERVATION_SELECT . ' WHERE r.reservation_id = :id');
            $stmt->execute(['id' => $id]);
            echo json_encode(['success' => true, 'reservation' => reservationRow($stmt->fetch())]);
            break;
            
        case 'reservations_reject_cancel':
            requireModuleAccess($pdo, $user, 'reservation');
            $id = (int)($input['id'] ?? 0);
            $stmt = $pdo->prepare('SELECT * FROM reservations WHERE reservation_id = :id');
            $stmt->execute(['id' => $id]);
            $row = $stmt->fetch();
            if (!$row || !$row['cancel_requested']) {
                http_response_code(422);
                echo json_encode(['success' => false, 'message' => 'No pending cancellation request for this reservation.']);
                break;
            }
            $pdo->prepare("UPDATE reservations SET cancel_requested = 0, cancel_reason = NULL WHERE reservation_id = :id")->execute(['id' => $id]);
            if ($row['user_id']) {
                notifyGuestWithEmail($pdo, (int)$row['user_id'], $row['guest_email'] ?? null, 'announcement', 'Cancellation request declined', 'Your request to cancel reservation ' . $row['code'] . ' was declined. Your booking is still active.', $id);
            }
            $stmt = $pdo->prepare(RESERVATION_SELECT . ' WHERE r.reservation_id = :id');
            $stmt->execute(['id' => $id]);
            echo json_encode(['success' => true, 'reservation' => reservationRow($stmt->fetch())]);
            break;

        case 'reservations_delete':
            requireAdmin($user);
            $id = (int)($input['id'] ?? 0);
            $pdo->prepare('DELETE FROM reservations WHERE reservation_id = :id')->execute(['id' => $id]);
            echo json_encode(['success' => true]);
            break;

        /* ------------------------------------------------------------
           PAYMENTS
        ------------------------------------------------------------ */
        case 'payments_list':
            requireLogin($user);
            if (!isStaffOrAdmin($user)) deny('Admins and staff only.', 403);
            requireModuleAccess($pdo, $user, 'payments');
            ensureAmountPaidColumn($pdo);
            ensurePaymentReminderLog($pdo);
            // One row per reservation: how much it costs, how much was paid,
            // and the balance. (The heavy `data` JSON / receipt image is not sent.)
            $stmt = $pdo->query(
                "SELECT r.reservation_id, r.code, r.guest_name, r.guest_email, r.guest_phone,
                        a.accommodation_name, r.check_in_date, r.check_out_date,
                        r.payment_method, r.total_amount, r.amount_paid, r.payment_status,
                        r.reservation_status, r.created_by, r.created_at,
                        (SELECT MAX(p.payment_date) FROM payments p WHERE p.reservation_id = r.reservation_id) AS last_payment_date,
                        (SELECT MAX(l.sent_at) FROM payment_reminder_log l WHERE l.reservation_id = r.reservation_id) AS last_reminder_at,
                        (SELECT TIMESTAMPDIFF(MINUTE, MAX(l.sent_at), NOW()) FROM payment_reminder_log l WHERE l.reservation_id = r.reservation_id) AS minutes_since_reminder
                 FROM reservations r
                 JOIN accommodations a ON a.accommodation_id = r.accommodation_id
                 ORDER BY r.created_at DESC"
            );
            $rows = array_map(function ($r) {
                $total = (float)$r['total_amount'];
                $paid  = (float)$r['amount_paid'];
                return [
                    'id'               => (int)$r['reservation_id'],
                    'code'             => $r['code'],
                    'guest_name'       => $r['guest_name'],
                    'guest_email'      => $r['guest_email'],
                    'cabin_name'       => $r['accommodation_name'],
                    'check_in'         => $r['check_in_date'],
                    'check_out'        => $r['check_out_date'],
                    'payment_method'   => $r['payment_method'],
                    'total_amount'     => $total,
                    'amount_paid'      => $paid,
                    'balance'          => $r['payment_status'] === 'refunded' ? 0.0 : max(0.0, $total - $paid),
                    'payment_status'   => $r['payment_status'],
                    'reservation_status' => $r['reservation_status'],
                    'source'           => $r['created_by'] === 'admin' ? 'walk-in' : 'website',
                    'last_payment_date'=> $r['last_payment_date'],
                    'last_reminder_at' => $r['last_reminder_at'],
                    'reminded_recently'=> $r['minutes_since_reminder'] !== null
                                          && (int)$r['minutes_since_reminder'] < PAYMENT_REMINDER_COOLDOWN_HOURS * 60,
                    'created_at'       => $r['created_at'],
                ];
            }, $stmt->fetchAll());
            echo json_encode(['success' => true, 'payments' => $rows]);
            break;

        /** Sends a payment reminder (in-app notification + email) to the guests of
         *  the given reservations. Input: `ids` (up to 50 reservation ids), and
         *  `force` = true to resend even if reminded in the last 24 hours (single only). */
        case 'payments_send_reminder':
            requireLogin($user);
            if (!isStaffOrAdmin($user)) deny('Admins and staff only.', 403);
            requireModuleAccess($pdo, $user, 'payments');
            ensureAmountPaidColumn($pdo);
            ensurePaymentReminderLog($pdo);

            $ids = array_values(array_unique(array_filter(array_map('intval', (array)($input['ids'] ?? [])), function ($n) { return $n > 0; })));
            if (!$ids) deny('Choose at least one reservation.', 422);
            if (count($ids) > PAYMENT_REMINDER_MAX_PER_CALL) deny('Too many at once. Send up to ' . PAYMENT_REMINDER_MAX_PER_CALL . ' per request.', 422);
            $force = !empty($input['force']) && count($ids) === 1;

            $found = paymentReminderRows($pdo, $ids);
            $sum = ['sent' => 0, 'in_app' => 0, 'emailed' => 0, 'skipped_recent' => 0, 'no_balance' => count($ids) - count($found), 'failed' => 0];
            $failures = [];
            foreach ($found as $r) {
                $recent = $r['minutes_since_reminder'] !== null && (int)$r['minutes_since_reminder'] < PAYMENT_REMINDER_COOLDOWN_HOURS * 60;
                if ($recent && !$force) { $sum['skipped_recent']++; continue; }
                $res = sendPaymentReminder($pdo, $r, (int)$user['id']);
                if ($res['ok']) {
                    $sum['sent']++;
                    if ($res['in_app']) $sum['in_app']++;
                    if ($res['email'] === 'sent') $sum['emailed']++;
                } else {
                    $sum['failed']++;
                    $failures[] = $r['guest_name'] . ' (' . $r['code'] . '): ' . $res['reason'];
                }
            }
            echo json_encode(['success' => true] + $sum + ['failures' => $failures]);
            break;

        /** Staff/admin records money received for a reservation.
         *  Input: id + either `add_amount` (adds to what was paid),
         *  `amount_paid` (sets the total paid), or `mark_paid` = true (pays the balance in full). */
        case 'payments_record':
            requireLogin($user);
            if (!isStaffOrAdmin($user)) deny('Admins and staff only.', 403);
            requireModuleAccess($pdo, $user, 'payments');
            ensureAmountPaidColumn($pdo);
            $id = (int)($input['id'] ?? 0);
            $stmt = $pdo->prepare('SELECT reservation_id, total_amount, amount_paid, payment_status, payment_method, code FROM reservations WHERE reservation_id = :id');
            $stmt->execute(['id' => $id]);
            $res = $stmt->fetch();
            if (!$res) deny('Reservation not found.', 404);
            if ($res['payment_status'] === 'refunded') deny('This reservation was refunded; payments cannot be recorded.', 422);
            $total = (float)$res['total_amount'];
            $paid  = (float)$res['amount_paid'];
            if (!empty($input['mark_paid'])) {
                $newPaid = $total;
            } elseif (isset($input['add_amount'])) {
                $add = (float)$input['add_amount'];
                if ($add <= 0) deny('Enter an amount greater than 0.', 422);
                $newPaid = $paid + $add;
            } elseif (isset($input['amount_paid'])) {
                $newPaid = (float)$input['amount_paid'];
            } else {
                deny('Nothing to record.', 422);
            }
            if ($newPaid < 0) deny('Amount cannot be negative.', 422);
            if ($newPaid > $total + 0.004) deny('Amount exceeds the total of ' . number_format($total, 2) . '.', 422);
            $newPaid = min($newPaid, $total);
            $newStatus = paymentStatusFor($total, $newPaid);

            $pdo->beginTransaction();
            try {
                $pdo->prepare('UPDATE reservations SET amount_paid = :p, payment_status = :s WHERE reservation_id = :id')
                    ->execute(['p' => $newPaid, 's' => $newStatus, 'id' => $id]);
                $upd = $pdo->prepare('UPDATE payments SET amount = :p, payment_status = :s, payment_date = IF(:p2 > 0, NOW(), NULL) WHERE reservation_id = :id');
                $upd->execute(['p' => $newPaid, 's' => $newStatus, 'p2' => $newPaid, 'id' => $id]);
                if ($upd->rowCount() === 0) {
                    $chk = $pdo->prepare('SELECT COUNT(*) FROM payments WHERE reservation_id = :id');
                    $chk->execute(['id' => $id]);
                    if ((int)$chk->fetchColumn() === 0) {
                        $pdo->prepare('INSERT INTO payments (reservation_id, payment_method, reference_number, amount, payment_status, payment_date)
                                       VALUES (:id, :m, :c, :p, :s, IF(:p2 > 0, NOW(), NULL))')
                            ->execute(['id' => $id, 'm' => $res['payment_method'], 'c' => $res['code'], 'p' => $newPaid, 's' => $newStatus, 'p2' => $newPaid]);
                    }
                }
                $pdo->commit();
            } catch (PDOException $e) {
                $pdo->rollBack();
                deny('Could not record the payment.', 500);
            }
            autoCompleteCheckedOut($pdo);
            echo json_encode([
                'success' => true,
                'id' => $id,
                'amount_paid' => $newPaid,
                'balance' => max(0.0, $total - $newPaid),
                'payment_status' => $newStatus,
            ]);
            break;

        /* ------------------------------------------------------------
           NOTIFICATIONS
        ------------------------------------------------------------ */
        case 'notifications_list':
            requireLogin($user);
            requireModuleAccess($pdo, $user, 'notifications');
            if (isStaffOrAdmin($user)) {
                $stmt = $pdo->query("SELECT * FROM notifications WHERE audience = 'admin' ORDER BY created_at DESC LIMIT 100");
            } else {
                $stmt = $pdo->prepare("SELECT * FROM notifications WHERE audience = 'guest' AND user_id = :uid ORDER BY created_at DESC LIMIT 100");
                $stmt->execute(['uid' => $user['id']]);
            }
            $rows = array_map(function ($n) {
                $n['id']          = (int)$n['notification_id'];
                $n['type']        = $n['notification_type'];
                $n['description'] = $n['message'];
                $n['is_read']     = $n['status'] === 'read' ? 1 : 0;
                $n['recipient']   = $n['recipient_email'];
                return $n;
            }, $stmt->fetchAll());
            $emailStats = null;
            if (isStaffOrAdmin($user)) {
                // Delivery counts cover every email the system sent (announcements,
                // feedback replies, booking mails), not only the admin-audience rows.
                $emailStats = ['sent' => 0, 'failed' => 0];
                foreach ($pdo->query("SELECT email_status, COUNT(*) c FROM notifications WHERE email_status IN ('sent','failed') GROUP BY email_status")->fetchAll() as $es) {
                    $emailStats[$es['email_status']] = (int)$es['c'];
                }
            }
            echo json_encode(['success' => true, 'notifications' => $rows, 'email_stats' => $emailStats]);
            break;

        /** Admin composes a message from the "Add Message" button and sends
         *  it to all guests with a reservation, all staff accounts, a
         *  specific registered account, a specific reservation, or a custom
         *  email address. Creates a notification row for each recipient and
         *  emails them via mailer.php. */
        case 'notifications_send':
            requireModuleAccess($pdo, $user, 'notifications');
            $title = trim((string)($input['title'] ?? ''));
            $message = trim((string)($input['message'] ?? ''));
            $recipientType = (string)($input['recipient_type'] ?? '');
            if ($title === '' || $message === '') {
                deny('Title and message are required.', 422);
            }
            if ($recipientType === '') {
                deny('Please choose a recipient.', 422);
            }

            $targets = [];

            if ($recipientType === 'all') {
                $stmt = $pdo->query(
                    "SELECT DISTINCT r.user_id, r.guest_email, r.reservation_id
                     FROM reservations r WHERE r.guest_email IS NOT NULL AND r.guest_email <> ''"
                );
                $targets = $stmt->fetchAll();
            } elseif ($recipientType === 'all_staff') {
                $stmt = $pdo->query("SELECT user_id, email AS guest_email FROM users WHERE role = 'staff' AND email IS NOT NULL AND email <> ''");
                $targets = $stmt->fetchAll();
            } elseif ($recipientType === 'user') {
                $userId = (int)($input['user_id'] ?? 0);
                $stmt = $pdo->prepare('SELECT user_id, email AS guest_email FROM users WHERE user_id = :id LIMIT 1');
                $stmt->execute(['id' => $userId]);
                $u = $stmt->fetch();
                if (!$u) {
                    deny('That user could not be found.', 404);
                }
                $targets = [$u];
            } elseif ($recipientType === 'reservation') {
                $reservationId = (int)($input['reservation_id'] ?? 0);
                $stmt = $pdo->prepare(
                    'SELECT user_id, guest_email, reservation_id FROM reservations WHERE reservation_id = :id LIMIT 1'
                );
                $stmt->execute(['id' => $reservationId]);
                $targets = $stmt->fetchAll();
                if (!$targets) {
                    deny('That reservation could not be found.', 404);
                }
            } elseif ($recipientType === 'email') {
                $customEmail = trim((string)($input['custom_email'] ?? ''));
                if ($customEmail === '' || !filter_var($customEmail, FILTER_VALIDATE_EMAIL)) {
                    deny('Enter a valid email address.', 422);
                }
                $targets = [['user_id' => null, 'guest_email' => $customEmail, 'reservation_id' => null]];
            } else {
                deny('Please choose a recipient.', 422);
            }

            $queued = [];
            foreach ($targets as $t) {
                $notifId = addNotification(
                    $pdo,
                    isset($t['user_id']) && $t['user_id'] !== null ? (int)$t['user_id'] : null,
                    'guest',
                    'announcement',
                    $title,
                    $message,
                    isset($t['reservation_id']) && $t['reservation_id'] !== null ? (int)$t['reservation_id'] : null,
                    $t['guest_email'] ?? null
                );
                $queued[] = ['notification_id' => $notifId, 'email' => $t['guest_email'] ?? null];
            }

            addNotification(
                $pdo,
                null,
                'admin',
                'announcement',
                $title,
                $message . ' (Sent to ' . count($targets) . ' recipient' . (count($targets) === 1 ? '' : 's') . ')'
            );

            respondNow(['success' => true, 'queued' => count($targets)]);

            require_once __DIR__ . '/mailer.php';
            foreach ($queued as $q) {
                $status = 'failed';
                if (!empty($q['email'])) {
                    $mailError = null;
                    if (sendNotificationEmail($q['email'], $title, $message, $mailError)) {
                        $status = 'sent';
                    } else {
                        error_log('notifications_send mail error: ' . $mailError);
                    }
                }
                $pdo->prepare('UPDATE notifications SET email_status = :status WHERE notification_id = :id')
                    ->execute(['status' => $status, 'id' => $q['notification_id']]);
            }
            break;

        /** Guest writes a message to the admin ("Contact Us" / Reply).
         *  Shows up in the admin's Notifications; the admin answers with
         *  "Add Message", which lands in the guest's Notifications (and email). */
        case 'guest_message_send':
            requireLogin($user);
            requireModuleAccess($pdo, $user, 'feedback');
            $subject = trim(preg_replace('/\s+/', ' ', (string)($input['subject'] ?? '')));
            $body    = trim((string)($input['message'] ?? ''));
            if ($subject === '' || $body === '') {
                deny('Subject and message are required.', 422);
            }
            $subject = mb_substr($subject, 0, 100);
            $body    = mb_substr($body, 0, 2000);
            if (!empty($_SESSION['last_guest_message_at']) && time() - (int)$_SESSION['last_guest_message_at'] < 20) {
                deny('Please wait a few seconds before sending another message.', 429);
            }
            $_SESSION['last_guest_message_at'] = time();
            $senderName = trim((string)($user['firstname'] ?? '') . ' ' . (string)($user['lastname'] ?? ''));
            if ($senderName === '') $senderName = $user['username'] ?? 'Guest';
            addNotification(
                $pdo,
                null,
                'admin',
                'feedback',
                mb_substr('Message from ' . $senderName . ': ' . $subject, 0, 150),
                $body . "\n\n- " . $senderName . ' <' . ($user['email'] ?? 'no email') . '>'
            );
            echo json_encode(['success' => true]);
            break;

        case 'notifications_mark_read':
            requireLogin($user);
            requireModuleAccess($pdo, $user, 'notifications');
            $ids = $input['ids'] ?? null;
            if (isStaffOrAdmin($user)) {
                if ($ids) {
                    $in = implode(',', array_fill(0, count($ids), '?'));
                    $pdo->prepare("UPDATE notifications SET status = 'read' WHERE audience = 'admin' AND notification_id IN ($in)")->execute(array_map('intval', $ids));
                } else {
                    $pdo->exec("UPDATE notifications SET status = 'read' WHERE audience = 'admin'");
                }
            } else {
                if ($ids) {
                    $in = implode(',', array_fill(0, count($ids), '?'));
                    $params = array_merge(array_map('intval', $ids), [$user['id']]);
                    $pdo->prepare("UPDATE notifications SET status = 'read' WHERE audience = 'guest' AND notification_id IN ($in) AND user_id = ?")->execute($params);
                } else {
                    $pdo->prepare("UPDATE notifications SET status = 'read' WHERE audience = 'guest' AND user_id = ?")->execute([$user['id']]);
                }
            }
            echo json_encode(['success' => true]);
            break;

        case 'notifications_mark_unread':
            requireLogin($user);
            requireModuleAccess($pdo, $user, 'notifications');
            $ids = $input['ids'] ?? null;
            if ($ids && is_array($ids)) {
                $in = implode(',', array_fill(0, count($ids), '?'));
                if (isStaffOrAdmin($user)) {
                    $pdo->prepare("UPDATE notifications SET status = 'unread' WHERE audience = 'admin' AND notification_id IN ($in)")->execute(array_map('intval', $ids));
                } else {
                    $params = array_merge(array_map('intval', $ids), [$user['id']]);
                    $pdo->prepare("UPDATE notifications SET status = 'unread' WHERE audience = 'guest' AND notification_id IN ($in) AND user_id = ?")->execute($params);
                }
            }
            echo json_encode(['success' => true]);
            break;

        case 'notifications_delete':
            requireLogin($user);
            requireModuleAccess($pdo, $user, 'notifications');
            $ids = $input['ids'] ?? null;
            // Staff share the admin notifications, so only an admin may wipe them all at once.
            if ((!$ids || !is_array($ids)) && $user['role'] === 'staff') {
                deny('Only an admin can delete all notifications at once.', 403);
            }
            if (isStaffOrAdmin($user)) {
                if ($ids) {
                    $in = implode(',', array_fill(0, count($ids), '?'));
                    $pdo->prepare("DELETE FROM notifications WHERE audience = 'admin' AND notification_id IN ($in)")->execute(array_map('intval', $ids));
                } else {
                    $pdo->exec("DELETE FROM notifications WHERE audience = 'admin'");
                }
            } else {
                if ($ids) {
                    $in = implode(',', array_fill(0, count($ids), '?'));
                    $params = array_merge(array_map('intval', $ids), [$user['id']]);
                    $pdo->prepare("DELETE FROM notifications WHERE audience = 'guest' AND notification_id IN ($in) AND user_id = ?")->execute($params);
                } else {
                    $pdo->prepare("DELETE FROM notifications WHERE audience = 'guest' AND user_id = ?")->execute([$user['id']]);
                }
            }
            echo json_encode(['success' => true]);
            break;

        /* ------------------------------------------------------------
           FEEDBACK / CONCERNS
        ------------------------------------------------------------ */
        case 'feedback_list':
            requireLogin($user);
            try { ensureFeedbackImagesColumn($pdo); } catch (\Throwable $e) { error_log('[camp-mayagay/api.php] images column: ' . $e->getMessage()); }
            $seeAllFeedback = $user['role'] === 'admin'
                || ($user['role'] === 'staff' && !empty(getPermissionsForRole($pdo, 'staff')['feedback']));
            if ($seeAllFeedback) {
                $stmt = $pdo->query(
                    "SELECT fc.*, a.accommodation_name
                     FROM feedback_concerns fc
                     LEFT JOIN accommodations a ON a.accommodation_id = fc.accommodation_id
                     ORDER BY fc.submitted_at DESC"
                );
            } else {
                $stmt = $pdo->prepare(
                    "SELECT fc.*, a.accommodation_name
                     FROM feedback_concerns fc
                     LEFT JOIN accommodations a ON a.accommodation_id = fc.accommodation_id
                     WHERE fc.user_id = :uid ORDER BY fc.submitted_at DESC"
                );
                $stmt->execute(['uid' => $user['id']]);
            }
            $fbRows = $stmt->fetchAll();
            // Read/unread flag for admin/staff (see readStateLoad): no table or column changed.
            $fbState = readStateLoad($pdo, 'fb_read', 'feedback_read_ids');
            foreach ($fbRows as &$fbr) { $fbr['is_read'] = readStateIsRead($fbState, (int)$fbr['feedback_id']) ? 1 : 0; }
            unset($fbr);
            echo json_encode(['success' => true, 'feedback' => $fbRows]);
            break;

        case 'feedback_mark_read':
            requireModuleAccess($pdo, $user, 'feedback');
            $maxFb = (int)$pdo->query('SELECT COALESCE(MAX(feedback_id), 0) FROM feedback_concerns')->fetchColumn();
            readStateSet($pdo, 'fb_read', is_array($input['ids'] ?? null) ? $input['ids'] : null, $maxFb);
            echo json_encode(['success' => true]);
            break;

        /** Admin/staff view of everything sent to guests: replies to their
         *  feedback and messages from the "Add Message" composer. */
        case 'sent_messages_list':
            requireLogin($user);
            requireModuleAccess($pdo, $user, 'feedback');
            $stmt = $pdo->query(
                "SELECT n.notification_id, n.user_id, n.title, n.message, n.notification_type,
                        n.recipient_email, n.email_status, n.status, n.created_at,
                        TRIM(CONCAT(u.firstname, ' ', u.lastname)) AS guest_name,
                        u.email AS user_email
                 FROM notifications n
                 LEFT JOIN users u ON u.user_id = n.user_id
                 WHERE n.audience = 'guest' AND n.notification_type IN ('announcement', 'feedback')
                 ORDER BY n.created_at DESC, n.notification_id DESC
                 LIMIT 300"
            );
            // Admin-side read flag; the guest's own read status in notifications.status is untouched.
            $sentState = readStateLoad($pdo, 'sent_read', 'sent_messages_read_ids');
            $sentDel = readStateLoad($pdo, 'sent_del');
                        $rows = array_map(function ($n) use ($sentState) {
                return [
                    'id'          => (int)$n['notification_id'],
                    'admin_read'  => readStateIsRead($sentState, (int)$n['notification_id']),
                    'guest_name'  => $n['guest_name'] ?: 'Guest',
                    'email'       => $n['recipient_email'] ?: ($n['user_email'] ?? ''),
                    'kind'        => $n['notification_type'] === 'feedback' ? 'reply' : 'message',
                    'title'       => $n['title'],
                    'message'     => $n['message'],
                    'email_status'=> $n['email_status'],
                    'seen'        => $n['status'] === 'read',
                    'created_at'  => $n['created_at'],
                ];
            }, array_values(array_filter($stmt->fetchAll(), function ($n) use ($sentDel) {
                return !isset($sentDel['ids'][(int)$n['notification_id']]);
            })));
            echo json_encode(['success' => true, 'messages' => $rows]);
            break;

        case 'sent_messages_mark_read':
            requireModuleAccess($pdo, $user, 'feedback');
            $maxSent = (int)$pdo->query("SELECT COALESCE(MAX(notification_id), 0) FROM notifications WHERE audience = 'guest' AND notification_type IN ('announcement','feedback')")->fetchColumn();
            readStateSet($pdo, 'sent_read', is_array($input['ids'] ?? null) ? $input['ids'] : null, $maxSent);
            echo json_encode(['success' => true]);
            break;

        /** Hides sent messages from the admin/staff Sent list only; the guest keeps their copy. */
        case 'sent_messages_delete':
            requireLogin($user);
            requireModuleAccess($pdo, $user, 'feedback');
            $delIds = is_array($input['ids'] ?? null) ? $input['ids'] : [];
            if (!count($delIds)) { echo json_encode(['success' => false, 'message' => 'No messages selected.']); break; }
            readStateSet($pdo, 'sent_del', $delIds, 0);
            echo json_encode(['success' => true]);
            break;

        case 'feedback_public_list':
            // Public-facing reviews feed - any logged-in guest/staff/admin can
            // see what OTHER guests said about their stay. Only approved
            // "feedback" entries are shown here (not private "concern"
            // reports), and the guest's name is shortened to first name +
            // last initial for privacy.
            requireLogin($user);
            $stmt = $pdo->query(
                "SELECT fc.feedback_id, fc.rating, fc.message, fc.submitted_at, fc.guest_name,
                        fc.accommodation_id, a.accommodation_name
                 FROM feedback_concerns fc
                 LEFT JOIN accommodations a ON a.accommodation_id = fc.accommodation_id
                 WHERE fc.category = 'feedback'
                 ORDER BY fc.submitted_at DESC
                 LIMIT 100"
            );
            $rows = $stmt->fetchAll();
            foreach ($rows as &$row) {
                $nameParts = preg_split('/\s+/', trim((string)$row['guest_name']));
                $first = $nameParts[0] ?? 'Guest';
                $lastInitial = isset($nameParts[1]) && $nameParts[1] !== '' ? strtoupper($nameParts[1][0]) . '.' : '';
                $row['guest_display_name'] = trim($first . ' ' . $lastInitial);
                unset($row['guest_name']);
            }
            unset($row);
            echo json_encode(['success' => true, 'feedback' => $rows]);
            break;

        case 'feedback_create':
            requireLogin($user);
            $rating   = max(1, min(5, (int)($input['rating'] ?? 5)));
            $message  = trim((string)($input['message'] ?? ''));
            $subject  = trim((string)($input['subject'] ?? 'Guest feedback'));
            $categoryInput = (string)($input['category'] ?? 'feedback');
            $category = in_array($categoryInput, ['feedback', 'concern'], true) ? $categoryInput : 'feedback';
            $accommodationId = isset($input['accommodation_id']) && $input['accommodation_id'] !== '' ? (int)$input['accommodation_id'] : null;
            if ($message === '') { http_response_code(422); echo json_encode(['success' => false, 'message' => 'Message is required.']); break; }
            $guestName = trim((string)($user['firstname'] ?? '') . ' ' . (string)($user['lastname'] ?? ''));
            if ($guestName === '') $guestName = $user['username'] ?? 'Guest';
            $accommodationName = null;
            if ($accommodationId) {
                try {
                    $accStmt = $pdo->prepare('SELECT accommodation_name FROM accommodations WHERE accommodation_id = :id');
                    $accStmt->execute(['id' => $accommodationId]);
                    $accommodationName = $accStmt->fetchColumn() ?: null;
                    if (!$accommodationName) $accommodationId = null; // ignore unknown/stale ids
                    // Room ratings are only for rooms the guest has really booked
                    // (confirmed or completed stay).
                    if ($accommodationId) {
                        $bookedChk = $pdo->prepare(
                            "SELECT 1 FROM reservations
                             WHERE user_id = :uid AND accommodation_id = :aid
                               AND reservation_status IN ('confirmed', 'completed') LIMIT 1"
                        );
                        $bookedChk->execute(['uid' => $user['id'], 'aid' => $accommodationId]);
                        if (!$bookedChk->fetchColumn()) {
                            http_response_code(403);
                            echo json_encode(['success' => false, 'message' => 'You can only rate a room you have booked.']);
                            break;
                        }
                    }
                } catch (\Throwable $e) {
                    error_log('[camp-mayagay/api.php] feedback_create accommodation lookup failed: ' . $e->getMessage());
                    $accommodationId = null;
                    $accommodationName = null;
                }
            }
            // Guests can only rate a room they actually booked (a confirmed or
            // completed reservation under their own account).
            if (($user['role'] ?? '') === 'guest') {
                if ($category === 'feedback' && !$accommodationId) {
                    http_response_code(422);
                    echo json_encode(['success' => false, 'message' => 'Please pick a room you booked to rate.']);
                    break;
                }
                if ($accommodationId) {
                    $bookedStmt = $pdo->prepare(
                        "SELECT 1 FROM reservations
                         WHERE user_id = :uid AND accommodation_id = :aid
                           AND reservation_status IN ('confirmed', 'completed') LIMIT 1"
                    );
                    $bookedStmt->execute(['uid' => $user['id'], 'aid' => $accommodationId]);
                    if (!$bookedStmt->fetchColumn()) {
                        http_response_code(403);
                        echo json_encode(['success' => false, 'message' => 'You can only rate a room you have booked.']);
                        break;
                    }
                }
            }
            // Ito ang pangunahing pag-save ng feedback - dapat gumana ito
            // kahit mabigo ang notification sa ibaba, kaya hiwalay ito sa
            // try/catch ng addNotification() (hindi dapat ma-block ang
            // pag-save ng feedback dahil lang sa hindi pag-send ng
            // notification sa admin).
            $fbImages = [];
            if (isset($input['images']) && is_array($input['images'])) {
                foreach (array_slice($input['images'], 0, 3) as $img) {
                    if (is_string($img) && strlen($img) <= 2500000 && preg_match('#^data:image/(jpeg|png|webp);base64,[A-Za-z0-9+/=]+$#', $img)) {
                        $fbImages[] = $img;
                    }
                }
            }
            $fbHasImages = false;
            if ($fbImages) {
                try { ensureFeedbackImagesColumn($pdo); $fbHasImages = true; } catch (\Throwable $e) { error_log('[camp-mayagay/api.php] images column: ' . $e->getMessage()); }
            }
            $stmt = $pdo->prepare(
                'INSERT INTO feedback_concerns (user_id, accommodation_id, guest_name, subject, message, category, rating' . ($fbHasImages ? ', images' : '') . ')
                 VALUES (:uid, :accommodation_id, :name, :subject, :message, :category, :rating' . ($fbHasImages ? ', :images' : '') . ')'
            );
            $fbParams = [
                'uid' => $user['id'],
                'accommodation_id' => $accommodationId,
                'name' => $guestName,
                'subject' => $subject,
                'message' => $message,
                'category' => $category,
                'rating' => $rating
            ];
            if ($fbHasImages) $fbParams['images'] = json_encode($fbImages);
            $stmt->execute($fbParams);
            try {
                $notifMessage = $guestName . ' left a ' . $rating . '-star review' . ($accommodationName ? ' for ' . $accommodationName : '') . '.';
                addNotification($pdo, null, 'admin', 'feedback', 'New feedback received', $notifMessage);
            } catch (\Throwable $e) {
                // Huwag hayaang mabigo ang feedback save kung may problema
                // lang sa notifications table (hal. hindi pa na-import ang
                // migration na nagdaragdag ng recipient_email/email_status
                // na column) - naka-save na ang feedback bago pa man dito.
                error_log('[camp-mayagay/api.php] feedback_create addNotification failed: ' . $e->getMessage());
                try {
                    // Ayusin ang table kung lumang bersyon (ENUM) ang notification_type, tapos ulitin
                    $pdo->exec("ALTER TABLE notifications MODIFY notification_type VARCHAR(30) NOT NULL DEFAULT 'announcement'");
                    addNotification($pdo, null, 'admin', 'feedback', 'New feedback received', $notifMessage);
                } catch (\Throwable $e2) {
                    error_log('[camp-mayagay/api.php] feedback_create retry failed: ' . $e2->getMessage());
                    // Huling backup: type na 'announcement' para siguradong dumating
                    try {
                        $pdo->prepare("INSERT INTO notifications (user_id, audience, notification_type, title, message) VALUES (NULL, 'admin', 'announcement', 'New feedback received', :m)")
                            ->execute(['m' => $notifMessage]);
                    } catch (\Throwable $e3) {
                        error_log('[camp-mayagay/api.php] feedback_create last backup failed: ' . $e3->getMessage());
                    }
                }
            }
            echo json_encode(['success' => true]);
            break;

        case 'feedback_respond':
            requireModuleAccess($pdo, $user, 'feedback');
            $id       = (int)($input['id'] ?? 0);
            $response = trim((string)($input['response'] ?? ''));
            if (!$id) { http_response_code(422); echo json_encode(['success' => false, 'message' => 'Missing id.']); break; }

            $pdo->prepare("UPDATE feedback_concerns SET response = :response, status = 'closed' WHERE feedback_id = :id")
                ->execute(['response' => $response, 'id' => $id]);

            // Tell the guest a response has arrived - without this, the
            // reply only ever sat in the database and the guest had no
            // way of knowing it exists.
            $fbStmt = $pdo->prepare(
                'SELECT fc.user_id, fc.subject, u.email
                 FROM feedback_concerns fc
                 LEFT JOIN users u ON u.user_id = fc.user_id
                 WHERE fc.feedback_id = :id LIMIT 1'
            );
            $fbStmt->execute(['id' => $id]);
            $fbRow = $fbStmt->fetch();

            if ($fbRow && $fbRow['user_id']) {
                addNotification(
                    $pdo,
                    (int)$fbRow['user_id'],
                    'guest',
                    'feedback',
                    'Response to your feedback',
                    $response !== '' ? $response : 'Camp Mayagay has responded to your feedback.'
                );
                $fbNotifId = (int)$pdo->lastInsertId();

                if (!empty($fbRow['email'])) {
                    require_once __DIR__ . '/mailer.php';
                    $mailError = null;
                    $mailOk = sendNotificationEmail(
                        $fbRow['email'],
                        'Response to your feedback: ' . ($fbRow['subject'] ?: 'Camp Mayagay'),
                        $response,
                        $mailError
                    );
                    if ($fbNotifId > 0) {
                        $pdo->prepare('UPDATE notifications SET recipient_email = :e, email_status = :s WHERE notification_id = :id')
                            ->execute(['e' => $fbRow['email'], 's' => $mailOk ? 'sent' : 'failed', 'id' => $fbNotifId]);
                    }
                }
            }

            echo json_encode(['success' => true]);
            break;

        case 'feedback_delete':
            requireAdmin($user);
            $id = (int)($input['id'] ?? 0);
            $pdo->prepare('DELETE FROM feedback_concerns WHERE feedback_id = :id')->execute(['id' => $id]);
            echo json_encode(['success' => true]);
            break;

        /* ------------------------------------------------------------
           REPORTS
        ------------------------------------------------------------ */
        case 'reports_list':
            requireModuleAccess($pdo, $user, 'reports');
            $stmt = $pdo->query('SELECT * FROM reports ORDER BY created_at DESC');
            echo json_encode(['success' => true, 'reports' => $stmt->fetchAll()]);
            break;

        case 'reports_create':
            requireModuleAccess($pdo, $user, 'reports');
            $type = trim((string)($input['report_type'] ?? 'summary'));
            $desc = trim((string)($input['description'] ?? ''));
            $stmt = $pdo->prepare(
                'INSERT INTO reports (user_id, report_type, generated_date, description)
                 VALUES (:uid, :type, CURDATE(), :desc)'
            );
            $stmt->execute(['uid' => $user['id'], 'type' => $type, 'desc' => $desc]);
            echo json_encode(['success' => true, 'report_id' => (int)$pdo->lastInsertId()]);
            break;

        /** Logged automatically whenever the Reports page finishes
         *  building the Detailed Reports summary, so there's a saved
         *  history AND an admin notification for every report generated. */
        case 'reports_generate':
            requireModuleAccess($pdo, $user, 'reports');
            $totalReservations  = (int)($input['total_reservations'] ?? 0);
            $totalRevenue       = (float)($input['total_revenue'] ?? 0);
            $totalFeedback      = (int)($input['total_feedback'] ?? 0);
            $accommodationCount = (int)($input['accommodation_count'] ?? 0);

            $description = 'Reservations: ' . $totalReservations
                . ', Revenue: ₱' . number_format($totalRevenue, 2)
                . ', Accommodations: ' . $accommodationCount
                . ', Feedback entries: ' . $totalFeedback;

            $stmt = $pdo->prepare(
                'INSERT INTO reports (user_id, report_type, generated_date, description)
                 VALUES (:uid, :type, CURDATE(), :desc)'
            );
            $stmt->execute(['uid' => $user['id'], 'type' => 'Detailed Summary', 'desc' => $description]);

            // Only an explicit export creates a notification (input.export = true),
            // so merely opening the Reports page no longer floods Notifications.
            if (!empty($input['export'])) {
                addNotification($pdo, null, 'admin', 'announcement', 'Detailed Report Generated', $description);
            }

            echo json_encode(['success' => true]);
            break;

        /* ------------------------------------------------------------
           SECURITY LOGS
        ------------------------------------------------------------ */
        case 'my_last_login':
            // The signed-in user's own latest successful login (used by Settings > Account Security for staff).
            requireLogin($user);
            $stmt = $pdo->prepare(
                "SELECT login_time, created_at, device_info, ip_address
                 FROM security_logs
                 WHERE user_id = :u AND status = 'success'
                 ORDER BY log_id DESC LIMIT 1"
            );
            $stmt->execute(['u' => (int)$user['id']]);
            $row = $stmt->fetch();
            echo json_encode(['success' => true, 'login' => $row ? [
                'login_time' => $row['login_time'],
                'created_at' => $row['created_at'],
                'device'     => $row['device_info'] ?: 'Unknown Device',
                'ip_address' => $row['ip_address'],
            ] : null]);
            break;

        case 'security_logs_list':
            requireAdmin($user);
            $stmt = $pdo->query(
                "SELECT sl.*, u.username,
                        TRIM(CONCAT(u.firstname, ' ', u.lastname)) AS full_name,
                        u.role AS user_role
                 FROM security_logs sl
                 LEFT JOIN users u ON u.user_id = sl.user_id
                 ORDER BY sl.log_id DESC LIMIT 200"
            );
            $rows = $stmt->fetchAll();
            $logs = array_map(function ($row) {
                return [
                    'log_id'      => (int)$row['log_id'],
                    'login_id'    => 'LOG-' . str_pad((string)$row['log_id'], 4, '0', STR_PAD_LEFT),
                    'user_id'     => $row['user_id'] !== null ? (int)$row['user_id'] : null,
                    'user'        => $row['full_name'] ?: 'Unknown User',
                    'username'    => $row['username'],
                    'role'        => $row['user_role'] ? ucfirst($row['user_role']) : 'Unknown',
                    'activity'    => $row['activity'],
                    'status'      => $row['status'],
                    'device'      => $row['device_info'] ?: 'Unknown Device',
                    'location'    => (($row['location'] ?? '') !== '' && $row['location'] !== 'Unknown') ? $row['location'] : (!empty($row['ip_address']) ? 'IP ' . $row['ip_address'] : 'Unknown'),
                    'location_lat' => $row['location_lat'] !== null ? (float)$row['location_lat'] : null,
                    'location_lng' => $row['location_lng'] !== null ? (float)$row['location_lng'] : null,
                    'ip_address'  => $row['ip_address'],
                    'login_time'  => $row['login_time'],
                    'created_at'  => $row['created_at'],
                ];
            }, $rows);
            echo json_encode(['success' => true, 'logs' => $logs]);
            break;

        /* ------------------------------------------------------------
           GUEST RECORDS (aggregated from reservations + users)
        ------------------------------------------------------------ */
        case 'guests_list':
            requireModuleAccess($pdo, $user, 'guest_record');
            // Registered guest accounts (even with no booking yet) + walk-in guests
            // that only exist on reservations.
            $stmt = $pdo->query(
                "SELECT u.user_id AS user_id,
                        TRIM(CONCAT(u.firstname, ' ', u.lastname)) AS guest_name,
                        u.email AS guest_email,
                        u.status AS account_status,
                        u.created_at AS registered_at,
                        (SELECT COUNT(*) FROM reservations r WHERE r.user_id = u.user_id) AS total_bookings,
                        (SELECT MAX(r.check_in_date) FROM reservations r WHERE r.user_id = u.user_id) AS last_reservation,
                        (SELECT GROUP_CONCAT(r.code SEPARATOR ' ') FROM reservations r WHERE r.user_id = u.user_id) AS codes
                 FROM users u WHERE u.role = 'guest'
                 UNION ALL
                 SELECT 0, r.guest_name, COALESCE(r.guest_email, ''), 'active', MIN(r.created_at),
                        COUNT(*), MAX(r.check_in_date), GROUP_CONCAT(r.code SEPARATOR ' ')
                 FROM reservations r WHERE r.user_id IS NULL
                 GROUP BY r.guest_name, r.guest_email
                 ORDER BY registered_at DESC"
            );
            $rows = $stmt->fetchAll();
            $guests = array_map(function ($g, $i) {
                return [
                    'guest_id'         => 'GST-' . str_pad((string)($i + 1), 4, '0', STR_PAD_LEFT),
                    'user_id'          => (int)$g['user_id'],
                    'guest_name'       => $g['guest_name'],
                    'guest_email'      => $g['guest_email'],
                    'total_bookings'   => (int)$g['total_bookings'],
                    'last_reservation' => $g['last_reservation'],
                    'registered_at'    => $g['registered_at'],
                    'codes'            => (string)($g['codes'] ?? ''),
                    'status'           => $g['account_status'] === 'disabled' ? 'inactive' : 'active',
                ];
            }, $rows, array_keys($rows));
            echo json_encode(['success' => true, 'guests' => $guests]);
            break;

        default:
            http_response_code(400);
            echo json_encode(['success' => false, 'message' => 'Unknown action.']);
    }
} catch (PDOException $e) {
    error_log('[camp-mayagay/api.php] action=' . $action . ' PDOException: ' . $e->getMessage());
    http_response_code(500);
    echo json_encode(['success' => false, 'message' => 'Server error. Please try again.']);
}
