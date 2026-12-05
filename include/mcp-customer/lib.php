<?php
/*
 * Tetrabyte customer ticket MCP (2026-12) - pure helper functions (NO osTicket classes, NO database), so they can be unit-tested with a plain PHP CLI.
 * Used by api/mcp-customer.php. See that file for what the endpoint does and the rules it enforces.
 */

const MCPC_FOOTER = '[VIA MCP SERVER]';
const MCPC_MAX_BODY = 10000;          // characters in a customer's reply / new ticket message (before the footer)
const MCPC_MAX_SUBJECT = 200;
const MCPC_MAX_REQUEST = 20971520;    // bytes of request body (attachments are base64 inside it)

/** Hex HMAC-SHA256 over "<timestamp>\n<sha256 of the exact request body>". The body carries the (already verified) identity, so signing it signs the identity too. */
function mcpc_sign($secret, $timestamp, $body) {
    return hash_hmac('sha256', $timestamp . "\n" . hash('sha256', (string) $body), (string) $secret);
}

/** true only for a fresh (within $window seconds), correctly signed request. Constant-time compare. Anything malformed is simply false. */
function mcpc_verify($secret, $timestamp, $signature, $body, $now = null, $window = 60) {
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
    return hash_equals(mcpc_sign($secret, $timestamp, $body), $signature);
}

function mcpc_ip_allowed($ip, array $allowed) {
    return $ip !== '' && in_array($ip, $allowed, true);
}

/** Removes every copy of the footer marker (any case, any spacing inside the brackets) so a sender can neither fake nor duplicate it. */
function mcpc_strip_marker($text) {
    return preg_replace('/\[\s*VIA\s+MCP\s+SERVER\s*\]/i', '', (string) $text);
}

/**
 * The text that is posted: cleaned, bounded, and ALWAYS ending with the footer on its own line. Returns [text, error]. $limit applies to what the customer wrote.
 * Control characters other than newline/tab are dropped; line endings are normalised; runs of 3+ blank lines are collapsed.
 */
function mcpc_compose($message, $limit = MCPC_MAX_BODY) {
    $m = (string) $message;
    if (!mb_check_encoding($m, 'UTF-8')) {
        return [null, 'The message is not valid UTF-8 text.'];
    }
    $m = mcpc_strip_marker($m);
    $m = preg_replace('/\r\n?/', "\n", $m);
    $m = preg_replace('/[^\P{C}\n\t]/u', '', $m);
    $m = preg_replace("/\n{3,}/", "\n\n", $m);
    $m = trim($m);
    if ($m === '') {
        return [null, 'The message is empty.'];
    }
    if (mb_strlen($m) > $limit) {
        return [null, sprintf('The message is too long (%d characters; the limit is %d).', mb_strlen($m), $limit)];
    }
    return [$m . "\n\n" . MCPC_FOOTER, null];
}

function mcpc_subject($subject) {
    $s = preg_replace('/\s+/u', ' ', mcpc_strip_marker((string) $subject));
    $s = trim(preg_replace('/[^\P{C}]/u', '', $s));
    if ($s === '' || mb_strlen($s) > MCPC_MAX_SUBJECT) {
        return null;
    }
    return $s;
}

/** A ticket number as osTicket prints it (letters/digits only) - nothing else reaches a lookup. */
function mcpc_valid_number($n) {
    return is_string($n) && preg_match('/^[A-Za-z0-9]{1,20}\z/', $n) === 1;
}

function mcpc_valid_email($e) {
    return is_string($e) && strlen($e) <= 254 && filter_var($e, FILTER_VALIDATE_EMAIL) !== false;
}

/** Customer-safe text of an entry: tags and entities removed by the caller's html2text; this only bounds the size and says so. Returns [text, truncated]. */
function mcpc_bound_text($text, $limit = 20000) {
    $text = (string) $text;
    if (mb_strlen($text) <= $limit) {
        return [$text, false];
    }
    return [mb_substr($text, 0, $limit), true];
}

/** Attachment checks that do not need osTicket: name, size and count. Returns an error string or null. */
function mcpc_check_files($files, $max_files = 3, $max_total = 10485760) {
    if ($files === null || $files === []) {
        return null;
    }
    if (!is_array($files) || count($files) > $max_files) {
        return sprintf('At most %d attachments per message.', $max_files);
    }
    $total = 0;
    foreach ($files as $f) {
        if (!is_array($f) || !isset($f['name'], $f['data']) || !is_string($f['name']) || !is_string($f['data'])) {
            return 'Each attachment needs a name and base64 data.';
        }
        if ($f['name'] === '' || strlen($f['name']) > 200 || preg_match('/[\x00-\x1f\/\\\\]/', $f['name']) || $f['name'][0] === '.') {
            return 'An attachment has an invalid file name.';
        }
        $raw = base64_decode($f['data'], true);
        if ($raw === false || $raw === '') {
            return 'An attachment is not valid base64 data.';
        }
        $total += strlen($raw);
    }
    return $total > $max_total ? 'The attachments are too large in total.' : null;
}
