<?php
/**
 * Tetrabyte sticky notes: validation, request handling and safe rendering (security fix SR-113, 2026-12-05).
 *
 * Why this file exists: scp/includes/notes.php used to load the PUBLIC bootstrap (no staff login, no CSRF check) and build SQL from POST fields, and
 * scp/UserSearch.php printed note text as raw HTML and the colour straight into a class attribute. Everything that decides what is accepted, stored and shown now
 * lives here as small functions that do not need osTicket, so they can be tested on their own.
 *
 * Storage format is UNCHANGED (text is stored htmlspecialchars-encoded, ENT_QUOTES), so old and new rows look the same and nothing needs migrating.
 * Display: the stored text is decoded once (what the old code showed) and then passed through a strict allow-list (NOTES_ALLOWED_TAGS, attributes dropped)
 * plus <a> with an http(s) or mailto href. Anything else is removed (editor layout tags) or shown as plain text, never executed. notes_sanitise_html() is shared with the user/org notes (usersearch_lib.php).
 */

const NOTES_COLOURS = [
    'alert-danger' => 0, 'alert-warning' => 1, 'alert-success' => 2, 'alert-primary' => 3,
    'alert-info' => 4, 'alert-light' => 5, 'alert-secondary' => 6, 'alert-dark' => 7,
];
const NOTES_MAX_TEXT = 2000;

/** Priority (sort order) for a colour, or null when the colour is not one of the eight allowed. */
function notes_priority($colour) {
    return (is_string($colour) && isset(NOTES_COLOURS[$colour])) ? NOTES_COLOURS[$colour] : null;
}

/** A colour that is safe to print inside class="alert ..." : the allowed value, or the neutral grey. */
function notes_colour_class($colour) {
    return notes_priority($colour) === null ? 'alert-secondary' : $colour;
}

/** Strict YYYY-MM-DD, a real calendar date, year 2000 or later. No upper limit: the "add note" forms default to 1000 years ahead (never expires). */
function notes_valid_date($s) {
    if (!is_string($s) || !preg_match('/^(\d{4})-(\d{2})-(\d{2})$/D', $s, $m)) {
        return false;
    }
    return (int)$m[1] >= 2000 && checkdate((int)$m[2], (int)$m[3], (int)$m[1]);
}

/** Positive integer id from a form value (digits only), or null. */
function notes_valid_id($v) {
    if (!is_string($v) && !is_int($v)) {
        return null;
    }
    $v = (string)$v;
    return (ctype_digit($v) && strlen($v) <= 9 && (int)$v > 0) ? (int)$v : null;
}

/** Note text as it is STORED (htmlspecialchars-encoded), or null when empty, not UTF-8 or longer than NOTES_MAX_TEXT characters. */
function notes_clean_text($raw) {
    if (!is_string($raw)) {
        return null;
    }
    $t = trim(str_replace(["\r\n", "\r", "\0"], ["\n", "\n", ''], $raw));
    if ($t === '' || !mb_check_encoding($t, 'UTF-8') || mb_strlen($t, 'UTF-8') > NOTES_MAX_TEXT) {
        return null;
    }
    return htmlspecialchars($t, ENT_QUOTES, 'UTF-8');
}

/** Tags that may appear in a note. Their attributes are always DROPPED; <a> is kept only with an http(s) or mailto href. */
const NOTES_ALLOWED_TAGS = 'b|strong|i|em|u|s|small|sub|sup|code|pre|blockquote|p|div|span|ul|ol|li|h3|h4|h5|br|a';

/** Layout tags the editors add: removed, their text is kept. "asda" is the sticky-note editor's own line wrapper (forced_root_block in UserSearch.php). */
const NOTES_DROPPED_TAGS = 'asda|font|h1|h2|h6|table|thead|tbody|tr|td|th';

/**
 * Raw HTML typed by staff -> HTML that is safe to print or store (allow-list, see the file header). $flags is the htmlspecialchars flag for plain text
 * (ENT_QUOTES for the sticky notes, ENT_NOQUOTES for the user/org notes which are stored as HTML); $nl2br turns newlines into <br>.
 * Entities already in the text (&nbsp; &amp; &pound; ...) are left as they are, so they show as the character; any other tag is shown as plain text.
 */
function notes_sanitise_html($html, $flags = ENT_QUOTES, $nl2br = true) {
    $html = preg_replace('~(</asda\s*>)[ \t]*(?=<asda\b)~i', "$1\n", (string)$html);   // two editor lines are two lines
    if ($nl2br) {
        // a newline after <br> or a block tag already breaks the line: adding another <br> leaves a blank line
        $html = preg_replace('~(<br\s*/?>|</?(?:p|div|ul|ol|li|h3|h4|h5|blockquote)(?=[\s/>])[^>]*>)\r?\n~i', '$1', $html);
    }
    $parts = preg_split('/(<[^>]*>)/', $html, -1, PREG_SPLIT_DELIM_CAPTURE);
    $out = '';
    $stack = [];
    foreach ($parts as $p) {
        if ($p === '') {
            continue;
        }
        if ($p[0] !== '<') {
            $t = htmlspecialchars($p, $flags | ENT_SUBSTITUTE, 'UTF-8', false);
            $out .= $nl2br ? nl2br($t, false) : $t;
            continue;
        }
        if (preg_match('~^</?(?:' . NOTES_DROPPED_TAGS . ')(?=[\s/>])[^>]*>$~i', $p)) {
            continue;
        }
        if (preg_match('~^<(/?)(' . NOTES_ALLOWED_TAGS . ')(?=[\s/>])[^>]*>$~i', $p, $m)
                && !($m[1] === '' && strtolower($m[2]) === 'a' && preg_match('~\shref\s*=~i', $p))) {
            $name = strtolower($m[2]);
            $closing = $m[1] === '/';
            if ($name === 'br') {
                if (!$closing) {
                    $out .= '<br>';
                }
            } elseif (!$closing && $name !== 'a') {
                $stack[] = $name;
                $out .= "<$name>";
            } elseif ($closing && $stack && end($stack) === $name) {
                array_pop($stack);
                $out .= "</$name>";
            }                                                   // a stray closing tag, or a bare <a> without an href, carries no text: dropped
            continue;
        }
        if (preg_match('~^<a\s(?:[^>]*\s)?href\s*=\s*(["\'])((?:https?://|mailto:)[^"\'<>\s]{1,500})\1[^>]*>$~i', $p, $m)) {
            $stack[] = 'a';
            $out .= '<a href="' . htmlspecialchars($m[2], ENT_QUOTES, 'UTF-8', false) . '" target="_blank" rel="noopener noreferrer">';
            continue;
        }
        $out .= htmlspecialchars($p, $flags | ENT_SUBSTITUTE, 'UTF-8');   // any other tag (script, img, javascript: links ...) is displayed as text
    }
    while ($stack) {
        $out .= '</' . array_pop($stack) . '>';
    }
    return $out;
}

/** Stored sticky-note text -> HTML that is safe to print in a page (decoded once, as the old code showed it, then allow-listed). */
function notes_render_text($stored) {
    return notes_sanitise_html(html_entity_decode((string)$stored, ENT_QUOTES, 'UTF-8'));
}

/** Stored text -> what goes INSIDE the edit <textarea> (the raw text the author typed, escaped for the page). */
function notes_edit_text($stored) {
    return htmlspecialchars(html_entity_decode((string)$stored, ENT_QUOTES, 'UTF-8'), ENT_QUOTES, 'UTF-8');
}

/** Where to send the browser after a save: a path on THIS site under /scp/ taken from the Referer, never a full URL from the sender. */
function notes_safe_return($referer, $host) {
    $default = '/scp/UserSearch.php';
    $u = is_string($referer) ? parse_url($referer) : false;
    if (!$u || empty($u['host']) || !is_string($host) || strcasecmp($u['host'] . (isset($u['port']) ? ':' . $u['port'] : ''), $host) !== 0) {
        return $default;
    }
    $path = isset($u['path']) ? $u['path'] : '';
    if (strpos($path, '/scp/') !== 0 || strpos($path, '..') !== false || preg_match('/[\x00-\x20\\\\]/', $path)) {
        return $default;
    }
    $q = isset($u['query']) ? preg_replace('/[\x00-\x20\\\\]/', '', $u['query']) : '';
    return $path . ($q !== '' ? '?' . $q : '');
}

/**
 * Handle one POST from the note forms. Pure: the caller passes the logged-in staff id and a function that runs a prepared statement.
 *   $exec($sql, $types, $params) -> bool
 * Returns ['ok' => bool, 'code' => http status when not ok, 'msg' => text].
 * Everything is validated and REJECTED when wrong (never "corrected"); the author is always the logged-in staff member.
 */
function notes_handle(array $post, $staffId, callable $exec) {
    $fail = function ($code, $msg) { return ['ok' => false, 'code' => $code, 'msg' => $msg]; };
    $staffId = (int)$staffId;
    if ($staffId <= 0) {
        return $fail(403, 'Staff login required.');
    }
    if (isset($post['save_user']) || isset($post['save_company'])) {
        $type = isset($post['save_user']) ? 'u' : 'c';
        $id = notes_valid_id(isset($post['id']) ? $post['id'] : null);
        $text = notes_clean_text(isset($post['noteText']) ? $post['noteText'] : null);
        $colour = isset($post['noteColour']) ? $post['noteColour'] : null;
        $expiry = isset($post[$type === 'u' ? 'expiryDate' : 'cexpiryDate']) ? $post[$type === 'u' ? 'expiryDate' : 'cexpiryDate'] : null;
        if ($id === null) { return $fail(400, 'Invalid user or organisation.'); }
        if ($text === null) { return $fail(400, 'The note is empty, too long (max ' . NOTES_MAX_TEXT . ' characters) or not valid text.'); }
        if (notes_priority($colour) === null) { return $fail(400, 'Invalid note colour.'); }
        if (!notes_valid_date($expiry)) { return $fail(400, 'Invalid expiry date (use YYYY-MM-DD).'); }
        $ok = $exec('INSERT INTO notes (text, colour, type, id, expiry, priority, staffid) VALUES (?, ?, ?, ?, ?, ?, ?)', 'sssisii',
                    [$text, $colour, $type, $id, $expiry, notes_priority($colour), $staffId]);
        return $ok ? ['ok' => true, 'msg' => 'Note saved.'] : $fail(500, 'Error saving note. Please try again.');
    }
    if (isset($post['edit_note'])) {
        $idNote = notes_valid_id(isset($post['id_note']) ? $post['id_note'] : null);
        $text = notes_clean_text(isset($post['noteText']) ? $post['noteText'] : null);
        $colour = isset($post['noteColour']) ? $post['noteColour'] : null;
        $expiry = isset($post['expiryDate']) ? $post['expiryDate'] : null;
        if ($idNote === null) { return $fail(400, 'Invalid note.'); }
        if ($text === null) { return $fail(400, 'The note is empty, too long (max ' . NOTES_MAX_TEXT . ' characters) or not valid text.'); }
        if (notes_priority($colour) === null) { return $fail(400, 'Invalid note colour.'); }
        if (!notes_valid_date($expiry)) { return $fail(400, 'Invalid expiry date (use YYYY-MM-DD).'); }
        $ok = $exec('UPDATE notes SET text = ?, colour = ?, expiry = ?, priority = ? WHERE id_note = ?', 'sssii',
                    [$text, $colour, $expiry, notes_priority($colour), $idNote]);
        return $ok ? ['ok' => true, 'msg' => 'Note updated.'] : $fail(500, 'Error saving note. Please try again.');
    }
    if (isset($post['delete_note'])) {
        $idNote = notes_valid_id(isset($post['id_note']) ? $post['id_note'] : null);
        if ($idNote === null) { return $fail(400, 'Invalid note.'); }
        $ok = $exec('UPDATE notes SET expiry = ? WHERE id_note = ?', 'si', [date('Y-m-d', strtotime('-1 year')), $idNote]);   // "delete" = expire, as before
        return $ok ? ['ok' => true, 'msg' => 'Note deleted.'] : $fail(500, 'Error saving note. Please try again.');
    }
    return $fail(400, 'Unknown action.');
}
