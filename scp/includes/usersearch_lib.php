<?php
/**
 * Tetrabyte User Search helpers (security fix SR-137, 2026-12-05).
 *
 * Why this file exists: scp/UserSearch.php changed user and organisation phone numbers and notes through GET parameters pasted into SQL (no CSRF
 * protection, SQL injection for any agent) and printed customer-controlled values (names, emails, phones, ticket SUBJECTS) into the page as raw HTML,
 * i.e. stored cross-site scripting that anyone who can email support@ could trigger in an agent's session.
 *
 * Everything that decides what is accepted, stored and shown lives here as small functions that do not need osTicket, so they can be tested on their own:
 *   - us_h()                    escape any value for HTML text or an attribute
 *   - us_phone_clean/href()     strict phone numbers
 *   - us_notes_in/out/edit()    user / organisation notes: stored as HTML, but only an allow-list of tags ever reaches a page (notes_lib.php)
 *   - us_mail_link()            mailto: only for a valid address
 *   - us_ticket_row()           one escaped row of the ticket tables
 *   - us_safe_query()           the query string a redirect may carry
 *   - us_handle_update()        the four updates (user phone/notes, org phone/notes) as prepared statements
 */
require_once __DIR__ . '/notes_lib.php';

const US_MAX_NOTES = 4000;

/** Escape for HTML text and attribute values. Arrays/objects (e.g. ?keyword[]=x) become an empty string. */
function us_h($v) {
    if (is_array($v) || is_object($v) || $v === null) {
        return '';
    }
    return htmlspecialchars((string)$v, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

/** osTicket's hidden CSRF input (csrf_token() echoes it) as a string, to splice into HTML built with echo '...'. */
function us_csrf_input() {
    ob_start();
    csrf_token();
    return (string)ob_get_clean();
}

/** Number of rows of a (buffered) result, 0 when the query failed. */
function us_rows($result) {
    return is_object($result) ? (int)$result->num_rows : 0;
}

/** Phone number as it is STORED (spaces removed, +44 -> 0, as before), or null when it holds anything but digits, spaces and + ( ) - (max 30). */
function us_phone_clean($raw) {
    if (!is_string($raw)) {
        return null;
    }
    $t = trim($raw);
    if ($t === '' || !preg_match('/^[0-9 +()\-]{1,30}$/D', $t)) {
        return null;
    }
    return str_replace('+44', '0', str_replace(' ', '', $t));
}

/** tel: link target for a stored phone value, or '' when it is not a plain number (then no link is printed). */
function us_phone_href($phone) {
    $t = is_string($phone) ? str_replace(' ', '', $phone) : '';
    return preg_match('/^[0-9+()\-]{3,30}$/D', $t) ? 'tel:' . $t : '';
}

/** A mailto link for a valid address, otherwise the escaped text with no link. */
function us_mail_link($email) {
    $e = us_h($email);
    if (is_string($email) && strlen($email) <= 254 && filter_var($email, FILTER_VALIDATE_EMAIL)) {
        return '<a href="mailto:' . $e . '">' . $e . '</a>';
    }
    return $e;
}

/** Textarea text -> the HTML that is STORED for a user/org note ("<p>...<br />...</p>"), allow-listed; null when empty, not UTF-8 or too long. */
function us_notes_in($text) {
    if (!is_string($text)) {
        return null;
    }
    $t = trim(str_replace(["\r\n", "\r", "\0"], ["\n", "\n", ''], $text));
    if ($t === '' || !mb_check_encoding($t, 'UTF-8') || mb_strlen($t, 'UTF-8') > US_MAX_NOTES) {
        return null;
    }
    return '<p>' . str_replace("\n", '<br />', notes_sanitise_html($t, ENT_NOQUOTES, false)) . '</p>';
}

/** Stored user/org note HTML -> HTML that is safe to print in a table cell (allow-list; stored values are never trusted). */
function us_notes_out($stored) {
    return notes_sanitise_html((string)$stored, ENT_NOQUOTES, false);
}

/** Stored user/org note HTML -> the text for the edit box (as before: <br /> becomes a newline, <p> removed), escaped for a textarea. */
function us_notes_edit($stored) {
    return us_h(str_replace(['<p>', '</p>'], '', str_replace('<br />', "\n", (string)$stored)));
}

/** One row of the ticket tables, every value escaped, ids as integers. */
function us_ticket_row(array $row, $rowcolor) {
    $color = (is_string($rowcolor) && preg_match('/^(#[0-9a-fA-F]{3,8}|[a-zA-Z]{1,20})$/D', $rowcolor)) ? $rowcolor : 'transparent';
    $tid = (int)(isset($row['TicketId']) ? $row['TicketId'] : 0);
    $uid = (int)(isset($row['UserId']) ? $row['UserId'] : 0);
    $g = function ($k) use ($row) { return us_h(isset($row[$k]) ? $row[$k] : ''); };
    $due = (isset($row['TicketOverdue']) && $row['TicketOverdue'] == 1) ? '<td style="color:red;">' . $g('TicketDue') . '</td>' : '<td>' . $g('TicketDue') . '</td>';
    return '<tr style="background-color:' . $color . '">'
        . '<td> <a target="_blank" href="/scp/tickets.php?id=' . $tid . '#note">' . $g('TicketNumber') . ' </a> </td>'
        . '<td>' . $g('TicketStatusName') . '</td>'
        . '<td> <a target="_blank" href="/scp/users.php?id=' . $uid . '">' . $g('UserName') . '</a></td> '
        . '<td> <a target="_blank" href="/scp/tickets.php?id=' . $tid . '#note">' . $g('TicketSubject') . ' </a> </td>'
        . $due
        . '<td>' . $g('TicketLastUpdate') . '</td>'
        . '<td>' . $g('TicketCreated') . '</td>'
        . '<td>' . $g('Staff') . '</td>'
        . '</tr>';
}

/** A query string that is safe to put after "UserSearch.php?" in a redirect: only characters a browser itself would produce; otherwise ''. */
function us_safe_query($q) {
    return (is_string($q) && preg_match('/^[A-Za-z0-9_%=&+.:\-]{0,500}$/D', $q)) ? $q : '';
}

/**
 * The four updates from the User Search page (all POST + CSRF, checked by the staff bootstrap before this runs).
 *   $exec($sql, $types, $params) -> bool   (a prepared statement)
 * Returns ['ok' => bool, 'code' => http status when not ok, 'msg' => text, 'user_id' => int].
 */
function us_handle_update(array $post, callable $exec) {
    $fail = function ($code, $msg) { return ['ok' => false, 'code' => $code, 'msg' => $msg]; };
    $userId = notes_valid_id(isset($post['UserId']) ? $post['UserId'] : null);
    if ($userId === null) {
        return $fail(400, 'Invalid user.');
    }
    $phoneMsg = 'Invalid phone number: use digits, spaces and + ( ) - only (max 30 characters).';
    $notesMsg = 'The note is empty, too long (max ' . US_MAX_NOTES . ' characters) or not valid text.';
    $userJoin = "UPDATE ost_form_entry_values INNER JOIN ost_form_entry ON ost_form_entry_values.entry_id = ost_form_entry.id INNER JOIN ost_user ON ost_form_entry.object_id = ost_user.id "
              . "SET `value` = ? WHERE ost_user.id = ? AND ost_form_entry.form_id = 1 AND ost_form_entry.object_type = 'U' AND ost_form_entry_values.field_id = ";
    $orgJoin = "UPDATE ost_form_entry_values INNER JOIN ost_form_entry ON ost_form_entry_values.entry_id = ost_form_entry.id INNER JOIN ost_organization ON ost_form_entry.object_id = ost_organization.id "
             . "SET `value` = ? WHERE ost_organization.id = ? AND ost_form_entry.form_id = 4 AND ost_form_entry.object_type = 'O' AND ost_form_entry_values.field_id = ";
    $two = function ($sql1, $sql2, $value, $id) use ($exec, $userId) {
        $a = $exec($sql1, 'si', [$value, $id]);
        $b = $exec($sql2, 'si', [$value, $id]);
        return ($a && $b) ? ['ok' => true, 'user_id' => $userId] : ['ok' => false, 'code' => 500, 'msg' => 'Error saving. Please try again.'];
    };
    if (isset($post['UserNumber'])) {
        $v = us_phone_clean($post['UserNumber']);
        return $v === null ? $fail(400, $phoneMsg) : $two('UPDATE ost_user__cdata SET `phone` = ? WHERE `user_id` = ?', $userJoin . '3', $v, $userId);
    }
    if (isset($post['UserNotes'])) {
        $v = us_notes_in($post['UserNotes']);
        return $v === null ? $fail(400, $notesMsg) : $two('UPDATE ost_user__cdata SET `notes` = ? WHERE `user_id` = ?', $userJoin . '4', $v, $userId);
    }
    $orgId = notes_valid_id(isset($post['OrgId']) ? $post['OrgId'] : null);
    if (isset($post['OrgPhone']) || isset($post['OrgNotes'])) {
        if ($orgId === null) {
            return $fail(400, 'Invalid organisation.');
        }
        if (isset($post['OrgPhone'])) {
            $v = us_phone_clean($post['OrgPhone']);
            return $v === null ? $fail(400, $phoneMsg) : $two('UPDATE ost_organization__cdata SET `phone` = ? WHERE `org_id` = ?', $orgJoin . '29', $v, $orgId);
        }
        $v = us_notes_in($post['OrgNotes']);
        return $v === null ? $fail(400, $notesMsg) : $two('UPDATE ost_organization__cdata SET `notes` = ? WHERE `org_id` = ?', $orgJoin . '31', $v, $orgId);
    }
    return $fail(400, 'Unknown action.');
}

/** Run one prepared INSERT/UPDATE/DELETE. $prepare is osTicket's db_prepare (a callable so the tests can pass a stand-in). */
function us_stmt_exec(callable $prepare, $sql, $types, array $params) {
    $stmt = $prepare($sql);
    if (!$stmt) {
        return false;
    }
    $stmt->bind_param($types, ...$params);
    return (bool)$stmt->execute();
}

/** Run one prepared SELECT and return every row as an array (no dependency on mysqlnd's get_result). */
function us_stmt_fetch(callable $prepare, $sql, $types, array $params) {
    $stmt = $prepare($sql);
    if (!$stmt) {
        return [];
    }
    $stmt->bind_param($types, ...$params);
    if (!$stmt->execute()) {
        return [];
    }
    $meta = $stmt->result_metadata();
    if (!$meta) {
        return [];
    }
    $row = [];
    $bind = [];
    foreach ($meta->fetch_fields() as $f) {
        $row[$f->name] = null;
        $bind[] = &$row[$f->name];
    }
    $stmt->bind_result(...$bind);
    $out = [];
    while ($stmt->fetch()) {
        $copy = [];
        foreach ($row as $k => $v) {
            $copy[$k] = $v;              // copy the values: $row's elements are references
        }
        $out[] = $copy;
    }
    return $out;
}
