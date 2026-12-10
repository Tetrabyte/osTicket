<?php
/*
 * Tetrabyte Portal staff door (2026-12) - pure helper functions (NO osTicket classes, NO database), so they can be unit-tested with a plain PHP CLI.
 * Used by api/portal-staff.php. See that file for what the endpoint does and the rules it enforces.
 */

const PSD_MAX_REQUEST = 262144;        // bytes of request body (notes are small; nothing here carries attachments)
const PSD_TARGETS = ['user', 'org'];
const PSD_FIELDS = ['phone', 'notes'];
const PSD_NOTE_TYPES = ['u', 'c'];     // u = user note, c = company (organisation) note, as in the osTicket `notes` table
const PSD_ACTIONS_READ = ['selftest', 'card', 'note_list'];
const PSD_ACTIONS_WRITE = ['contact_update', 'note_add', 'note_edit', 'note_expire', 'user_create'];

/** Hex HMAC-SHA256 over "<timestamp>\n<sha256 of the exact request body>". The body carries the acting person, so signing it signs the identity too. */
function psd_sign($secret, $timestamp, $body) {
    return hash_hmac('sha256', $timestamp . "\n" . hash('sha256', (string) $body), (string) $secret);
}

/** true only for a fresh (within $window seconds), correctly signed request. Constant-time compare. Anything malformed is simply false. */
function psd_verify($secret, $timestamp, $signature, $body, $now = null, $window = 60) {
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
    return hash_equals(psd_sign($secret, $timestamp, $body), $signature);
}

function psd_ip_allowed($ip, array $allowed) {
    return $ip !== '' && in_array($ip, $allowed, true);
}

function psd_valid_email($e) {
    return is_string($e) && strlen($e) <= 254 && filter_var($e, FILTER_VALIDATE_EMAIL) !== false;
}

/** Positive integer id (int or digit string, max 9 digits) or null - the same rule as notes_valid_id() in scp/includes/notes_lib.php. */
function psd_id($v) {
    if (!is_int($v) && !is_string($v)) {
        return null;
    }
    $v = (string) $v;
    return (ctype_digit($v) && strlen($v) <= 9 && (int) $v > 0) ? (int) $v : null;
}

/** 'u' / 'c' or null. */
function psd_note_type($t) {
    return (is_string($t) && in_array($t, PSD_NOTE_TYPES, true)) ? $t : null;
}

/**
 * The $_POST-shaped array scp/includes/usersearch_lib.php::us_handle_update() expects for ONE contact edit, or [null, error].
 * $target user|org, $id the user / organisation id, $field phone|notes. us_handle_update() itself validates the value (phone characters, note length and HTML allow-list),
 * so this only builds the request and rejects anything that is not one of the four known edits. For an organisation the "UserId" slot (checked, otherwise unused) carries the organisation id.
 */
function psd_contact_post($target, $id, $field, $value) {
    $id = psd_id($id);
    if ($id === null) {
        return [null, 'Invalid id.'];
    }
    if (!in_array($target, PSD_TARGETS, true) || !in_array($field, PSD_FIELDS, true)) {
        return [null, 'Unknown edit.'];
    }
    if (!is_string($value)) {
        return [null, 'The value must be text.'];
    }
    if ($target === 'user') {
        return [['UserId' => (string) $id, ($field === 'phone' ? 'UserNumber' : 'UserNotes') => $value], null];
    }
    return [['UserId' => (string) $id, 'OrgId' => (string) $id, ($field === 'phone' ? 'OrgPhone' : 'OrgNotes') => $value], null];
}

/**
 * The $_POST-shaped array scp/includes/notes_lib.php::notes_handle() expects, or [null, error].
 * $op add|edit|expire. add needs type + id (the user / organisation the note belongs to); edit and expire need id_note.
 */
function psd_note_post($op, array $r) {
    $text = $r['text'] ?? null;
    $colour = $r['colour'] ?? null;
    $expiry = $r['expiry'] ?? null;
    if ($op === 'add') {
        $type = psd_note_type($r['type'] ?? null);
        $id = psd_id($r['id'] ?? null);
        if ($type === null || $id === null) {
            return [null, 'A note needs a type (u or c) and the id of its user or organisation.'];
        }
        $p = ['id' => (string) $id, 'noteText' => $text, 'noteColour' => $colour];
        if ($type === 'u') {
            return [$p + ['save_user' => '1', 'expiryDate' => $expiry], null];
        }
        return [$p + ['save_company' => '1', 'cexpiryDate' => $expiry], null];
    }
    $idNote = psd_id($r['id_note'] ?? null);
    if ($idNote === null) {
        return [null, 'Invalid note.'];
    }
    if ($op === 'edit') {
        return [['edit_note' => '1', 'id_note' => (string) $idNote, 'noteText' => $text, 'noteColour' => $colour, 'expiryDate' => $expiry], null];
    }
    if ($op === 'expire') {
        return [['delete_note' => '1', 'id_note' => (string) $idNote], null];
    }
    return [null, 'Unknown note action.'];
}

/** A note row as the portal receives it: ids as integers, text exactly as stored (htmlspecialchars-encoded), nothing else. */
function psd_note_row(array $row) {
    return [
        'id_note'  => (int) ($row['id_note'] ?? 0),
        'type'     => (string) ($row['type'] ?? ''),
        'id'       => (int) ($row['id'] ?? 0),
        'colour'   => (string) ($row['colour'] ?? ''),
        'text'     => (string) ($row['text'] ?? ''),
        'expiry'   => (string) ($row['expiry'] ?? ''),
        'priority' => (int) ($row['priority'] ?? 0),
        'staffid'  => isset($row['staffid']) ? (int) $row['staffid'] : null,
        'changed'  => (string) ($row['created'] ?? ''),          // the table's own "Created/Updated" timestamp (it changes on every UPDATE)
    ];
}

/** One ticket as the portal receives it (every value a plain string/int - the portal escapes on output). */
function psd_ticket_row(array $row) {
    return [
        'id'        => (int) ($row['TicketId'] ?? 0),
        'number'    => (string) ($row['TicketNumber'] ?? ''),
        'status_id' => (int) ($row['TicketStatus'] ?? 0),
        'status'    => (string) ($row['TicketStatusName'] ?? ''),
        'subject'   => (string) ($row['TicketSubject'] ?? ''),
        'due'       => (string) ($row['TicketDue'] ?? ''),
        'overdue'   => !empty($row['TicketOverdue']),
        'updated'   => (string) ($row['TicketLastUpdate'] ?? ''),
        'created'   => (string) ($row['TicketCreated'] ?? ''),
        'user_id'   => (int) ($row['UserId'] ?? 0),
        'user'      => (string) ($row['UserName'] ?? ''),
        'staff'     => (string) ($row['Staff'] ?? ''),
    ];
}

/** The osTicket status ids that mean "open" (Open, Hold, Awaiting Customer, Awaiting 3rd Party, COVID-19 Hold) and "closed", exactly as scp/UserSearch.php uses them. */
function psd_open_status_ids() { return [1, 6, 7, 8, 9]; }
function psd_closed_status_ids() { return [3]; }

/**
 * The values User::fromVars() takes for a new ticket user, from the portal's "New" dialog (the fields of osTicket's own Add User form: email, full name, phone - no extension -
 * and internal notes), or [null, error message]. Phone and notes go through the SAME cleaners as an edit of an existing user (us_phone_clean / us_notes_in).
 */
function psd_user_create_post($email, $name, $phone, $notes) {
    if (!is_string($email) || !psd_valid_email(trim($email))) {
        return [null, 'A valid email address is required.'];
    }
    if (!is_string($name)) {
        return [null, 'A full name is required.'];
    }
    $n = trim(preg_replace('/\s+/u', ' ', $name));
    if ($n === '' || mb_strlen($n, 'UTF-8') > 128 || preg_match('/[<>]/', $n) || !mb_check_encoding($n, 'UTF-8')) {
        return [null, 'A full name is required (up to 128 characters, no < or >).'];
    }
    $vars = ['email' => trim($email), 'name' => $n];
    if ($phone !== null && trim((string) $phone) !== '') {
        $p = us_phone_clean($phone);
        if ($p === null) {
            return [null, 'Invalid phone number: use digits, spaces and + ( ) - only (max 30 characters).'];
        }
        $vars['phone'] = $p;
    }
    if ($notes !== null && trim((string) $notes) !== '') {
        $h = us_notes_in($notes);
        if ($h === null) {
            return [null, 'The notes are too long (max ' . US_MAX_NOTES . ' characters) or not valid text.'];
        }
        $vars['notes'] = $h;
    }
    return [$vars, null];
}
