<?php
/**
 * Save / edit / delete a sticky note (called by the modals in scp/UserSearch.php).
 *
 * SR-113 (2026-12-05): this file used to load the PUBLIC bootstrap, so it had no staff login and no CSRF check, and it built SQL from POST fields.
 * It now goes through the staff bootstrap (staff login, active staff account, CSRF token on every POST) and every change is a prepared statement,
 * validated in notes_lib.php. The author of a note is the logged-in staff member, never a form field.
 */
// scp/staff.inc.php loads the core with a RELATIVE path ('../main.inc.php'), so it must run from the scp/ folder like every other staff page.
chdir(dirname(__DIR__));
require_once(dirname(__DIR__) . '/staff.inc.php');
require_once(__DIR__ . '/notes_lib.php');

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    Http::response(405, 'POST only');
    exit;
}

$exec = function ($sql, $types, $params) {
    $stmt = db_prepare($sql);
    if (!$stmt) {
        return false;
    }
    $stmt->bind_param($types, ...$params);
    return $stmt->execute();
};

$result = notes_handle($_POST, $thisstaff->getId(), $exec);
if (!$result['ok']) {
    Http::response($result['code'], $result['msg']);
    exit;
}
header('Location: ' . notes_safe_return(isset($_SERVER['HTTP_REFERER']) ? $_SERVER['HTTP_REFERER'] : '', isset($_SERVER['HTTP_HOST']) ? $_SERVER['HTTP_HOST'] : ''));
exit;
