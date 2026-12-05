<?php
/**
 * Tetrabyte "Advanced Functions" tool helpers (security fix SR-137, 2026-12-05).
 *
 * scp/AdvFunctions.php used to run its five actions (move a post, move a user's tickets, silent-assign, change a subject, list merged tickets) from GET
 * parameters pasted into SQL, echoing the SQL back. The actions now arrive by POST (with the CSRF token the staff bootstrap checks), every value is
 * validated and every statement is prepared. Any logged-in staff member may use the tool, as before.
 *
 *   adv_handle($post, $exec, $fetch)
 *     $exec($sql, $types, $params)  -> bool          (INSERT/UPDATE/DELETE as a prepared statement)
 *     $fetch($sql, $types, $params) -> array of rows (SELECT as a prepared statement)
 * Returns ['ok' => bool, 'msg' => text, 'links' => [ticket ids]]; msg is plain text (the page escapes it).
 */
require_once __DIR__ . '/notes_lib.php';

function adv_ticket_number($v) {
    $t = is_string($v) ? trim($v) : '';
    return preg_match('/^[A-Za-z0-9\-]{1,20}$/D', $t) ? $t : null;
}

function adv_subject($v) {
    if (!is_string($v)) {
        return null;
    }
    $t = trim($v);
    if ($t === '' || !mb_check_encoding($t, 'UTF-8') || mb_strlen($t, 'UTF-8') > 255 || preg_match('/[\x00-\x1F\x7F]/', $t)) {
        return null;
    }
    return $t;
}

function adv_handle(array $post, callable $exec, callable $fetch) {
    $res = function ($ok, $msg, $links = []) { return ['ok' => $ok, 'msg' => $msg, 'links' => $links]; };
    $ticketIdByNumber = function ($num) use ($fetch) {
        $rows = $fetch('SELECT ticket_id FROM ost_ticket WHERE number = ?', 's', [$num]);
        return $rows ? (int)$rows[0]['ticket_id'] : null;
    };

    if (isset($post['TikNum']) && isset($post['PostID'])) {                      // Post Switcher: move one thread entry to another ticket
        $num = adv_ticket_number($post['TikNum']);
        $postId = notes_valid_id($post['PostID']);
        if ($num === null || $postId === null) { return $res(false, 'Enter a valid entry id and ticket number.'); }
        $rows = $fetch("SELECT ost_thread.id AS ThreadID FROM ost_thread INNER JOIN ost_ticket ON ost_thread.object_id = ost_ticket.ticket_id "
                     . "WHERE ost_thread.object_type = 'T' AND ost_ticket.number = ?", 's', [$num]);
        if (!$rows) { return $res(false, 'Ticket not found.'); }
        return $exec('UPDATE ost_thread_entry SET thread_id = ? WHERE id = ?', 'ii', [(int)$rows[0]['ThreadID'], $postId]) ? $res(true, 'POST MOVED') : $res(false, 'Error moving the post.');
    }
    if (isset($post['OrigUser']) && isset($post['DestUser'])) {                   // User Ticket Move
        $orig = notes_valid_id($post['OrigUser']);
        $dest = notes_valid_id($post['DestUser']);
        if ($orig === null || $dest === null || $orig === $dest) { return $res(false, 'Enter two different valid user ids.'); }
        $ok = $exec('UPDATE ost_ticket SET user_id = ? WHERE user_id = ?', 'ii', [$dest, $orig]);
        $exec('UPDATE ost_thread_collaborator SET user_id = ? WHERE user_id = ?', 'ii', [$dest, $orig]);      // may hit a duplicate: the leftovers are deleted next, as before
        $exec('DELETE FROM ost_thread_collaborator WHERE user_id = ?', 'i', [$orig]);
        return $ok ? $res(true, 'Users Tickets Moved') : $res(false, 'Error moving the tickets.');
    }
    if (isset($post['SilentJamesTikID'])) {                                       // Silent Assign to James (staff id 6, as before)
        $id = notes_valid_id($post['SilentJamesTikID']);
        if ($id === null) { return $res(false, 'Enter a valid ticket id.'); }
        return $exec('UPDATE ost_ticket SET staff_id = 6 WHERE ticket_id = ?', 'i', [$id]) ? $res(true, 'Ticket Assigned to James') : $res(false, 'Error assigning the ticket.');
    }
    if (isset($post['ChangeTicket']) && isset($post['ChangeSubject'])) {          // Change Ticket Subject
        $id = notes_valid_id($post['ChangeTicket']);
        $subject = adv_subject($post['ChangeSubject']);
        if ($id === null || $subject === null) { return $res(false, 'Enter a valid ticket id and a subject (1-255 characters, no control characters).'); }
        $rows = $fetch('SELECT ost_form_entry_values.entry_id AS entry_id FROM ost_ticket__cdata JOIN ost_form_entry ON ost_ticket__cdata.ticket_id = ost_form_entry.object_id '
                     . 'JOIN ost_form_entry_values ON ost_form_entry.id = ost_form_entry_values.entry_id '
                     . 'WHERE ost_form_entry.form_id = 2 AND ost_form_entry_values.value_id IS NULL AND ost_ticket__cdata.ticket_id = ?', 'i', [$id]);
        if (!$rows) { return $res(false, 'Ticket not found.'); }
        $a = $exec('UPDATE ost_ticket__cdata SET subject = ? WHERE ticket_id = ?', 'si', [$subject, $id]);
        $b = $exec('UPDATE ost_form_entry_values SET value = ? WHERE entry_id = ? AND field_id = 20', 'si', [$subject, (int)$rows[0]['entry_id']]);
        return ($a && $b) ? $res(true, 'Subject Changed') : $res(false, 'Error changing the subject.');
    }
    if (isset($post['TicketNumber'])) {                                           // Unmerge Tickets: lists the tickets merged into this one (the unmerge itself is done in osTicket)
        $num = adv_ticket_number($post['TicketNumber']);
        if ($num === null) { return $res(false, 'Enter a valid parent ticket number.'); }
        $parent = $ticketIdByNumber($num);
        if ($parent === null) { return $res(false, 'Ticket not found.'); }
        $links = [];
        foreach ($fetch('SELECT ticket_id FROM ost_ticket WHERE ticket_pid = ?', 'i', [$parent]) as $r) {
            $links[] = (int)$r['ticket_id'];
        }
        return $res(true, 'Tickets Unmerged', $links);
    }
    return $res(false, '');
}
