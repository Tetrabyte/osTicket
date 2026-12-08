<?php
/*
 * Reopened-ticket auto re-close (2026-12) - pure helper functions (NO osTicket classes, NO database), so they can be unit-tested with a plain PHP CLI. Used by api/mcp-reclose.php.
 */

const MCPR_MARKER = '[TETRABYTE-AUTOMATION:AUTO-RECLOSE]';
const MCPR_SENTENCE = 'Re-closed by Tetrabyte automation: customer reply was acknowledgement only, no further action required.';
const MCPR_NOTE_TITLE = 'Re-closed by automation';
const MCPR_MAX_REQUEST = 4096;

/** Hex HMAC-SHA256 over "<timestamp>\n<sha256 of the exact request body>". */
function mcpr_sign($secret, $timestamp, $body) {
    return hash_hmac('sha256', $timestamp . "\n" . hash('sha256', (string) $body), (string) $secret);
}

/** true only for a fresh (within $window seconds), correctly signed request. Constant-time compare. Anything malformed is simply false. */
function mcpr_verify($secret, $timestamp, $signature, $body, $now = null, $window = 60) {
    $now = $now ?? time();
    if (strlen((string) $secret) < 32 || !is_string($timestamp) || !preg_match('/^\d{9,12}\z/', $timestamp)) {
        return false;
    }
    if (abs($now - (int) $timestamp) > $window) {
        return false;
    }
    if (!is_string($signature) || !preg_match('/^[0-9a-f]{64}\z/', $signature)) {
        return false;
    }
    return hash_equals(mcpr_sign($secret, $timestamp, $body), $signature);
}

function mcpr_ip_allowed($ip, array $allowed) {
    return $ip !== '' && in_array($ip, $allowed, true);
}

/** A ticket number as osTicket prints it - letters/digits only, nothing else reaches a lookup. */
function mcpr_valid_number($n) {
    return is_string($n) && preg_match('/^[A-Za-z0-9]{1,20}\z/', $n) === 1;
}

/** The three reply types the job may name. Returns the canonical word or null. */
function mcpr_reply_type($t) {
    if (!is_string($t)) {
        return null;
    }
    $t = strtolower(str_replace('_', '-', trim($t)));
    return in_array($t, array('thanks', 'auto-reply', 'reaction'), true) ? $t : null;
}

/** The ONLY text this endpoint ever posts: marker line, the fixed sentence, and a reason line from the three allowed words. The caller cannot add anything. */
function mcpr_compose_note($type) {
    return MCPR_MARKER . "\n" . MCPR_SENTENCE . "\nReason: reply type " . $type . '.';
}

/** A non-negative whole number from JSON (int, or a string of digits), else null. */
function mcpr_int($v) {
    if (is_int($v)) {
        return $v >= 0 ? $v : null;
    }
    return (is_string($v) && preg_match('/^\d{1,10}\z/', $v)) ? (int) $v : null;
}

/** The snapshot the caller sent: array(staff_id, team_id, dept_id) as ints, or null when anything is missing or malformed. */
function mcpr_snapshot($s) {
    if (!is_array($s)) {
        return null;
    }
    $out = array();
    foreach (array('staff_id', 'team_id', 'dept_id') as $k) {
        $v = array_key_exists($k, $s) ? mcpr_int($s[$k]) : null;
        if ($v === null) {
            return null;
        }
        $out[] = $v;
    }
    return $out;
}

/** true when the ticket's current agent / team / department equal the snapshot (both are array(staff, team, dept)). */
function mcpr_same(array $a, array $b) {
    return count($a) === 3 && count($b) === 3 && (int) $a[0] === (int) $b[0] && (int) $a[1] === (int) $b[1] && (int) $a[2] === (int) $b[2];
}

/** Merge children (same rule as the job and the database tool): flags with bit 1, 2 or 8 and not the parent bit 16, or a parent ticket id. */
function mcpr_is_merged_child($ticket_pid, $flags) {
    $f = (int) $flags;
    return ($ticket_pid !== null && (int) $ticket_pid > 0) || (($f & (1 | 2 | 8)) && !($f & 16));
}
