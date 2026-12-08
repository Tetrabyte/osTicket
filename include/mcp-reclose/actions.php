<?php
/*
 * Reopened-ticket auto re-close (2026-12) - the osTicket-dependent part of api/mcp-reclose.php. Uses ONLY osTicket's own classes (Ticket::postNote, Ticket::setStatus).
 * Pure helpers (signature, note text, snapshot rules) are in lib.php and are unit-tested without osTicket.
 */
require_once INCLUDE_DIR . 'class.ticket.php';
require_once INCLUDE_DIR . 'class.staff.php';

class McpRecloseError extends Exception {
    public $status;
    public $code_name;
    function __construct($status, $code_name, $message) {
        parent::__construct($message);
        $this->status = $status;
        $this->code_name = $code_name;
    }
}

class McpRecloseApi {
    static $cfg = array();

    static function out($status, $payload) {
        http_response_code($status);
        header('Content-Type: application/json; charset=utf-8');
        header('Cache-Control: no-store');
        header('X-Content-Type-Options: nosniff');
        echo json_encode($payload, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
        exit;
    }

    static function config() {
        $f = INCLUDE_DIR . 'ost-mcp-reclose.php';
        if (!is_file($f))
            return null;
        $c = include $f;
        return (is_array($c) && strlen((string) ($c['secret'] ?? '')) >= 32 && !empty($c['allowed_ips']) && (int) ($c['note_staff_id'] ?? 0) > 0) ? $c : null;
    }

    static function handle() {
        $c = self::config();
        $ip = (string) ($_SERVER['REMOTE_ADDR'] ?? '');
        // Checked first and the same bare answer for everything: a stranger learns nothing about whether this is configured.
        if (!$c || !empty($c['disabled']) || !mcpr_ip_allowed($ip, (array) $c['allowed_ips'])) {
            error_log('mcp-reclose: refused ' . $ip);
            self::out(403, array('error' => 'Forbidden.'));
        }
        self::$cfg = $c;
        if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
            header('Allow: POST');
            self::out(405, array('error' => 'POST only.'));
        }
        if ((int) ($_SERVER['CONTENT_LENGTH'] ?? 0) > MCPR_MAX_REQUEST)
            self::out(413, array('error' => 'Request too large.'));
        $body = (string) file_get_contents('php://input', false, null, 0, MCPR_MAX_REQUEST + 1);
        if (strlen($body) > MCPR_MAX_REQUEST)
            self::out(413, array('error' => 'Request too large.'));
        if (!mcpr_verify($c['secret'], (string) ($_SERVER['HTTP_X_MCP_TIMESTAMP'] ?? ''), (string) ($_SERVER['HTTP_X_MCP_SIGNATURE'] ?? ''), $body)) {
            error_log('mcp-reclose: bad signature from ' . $ip);
            self::out(401, array('error' => 'Invalid or expired signature.'));
        }
        $req = json_decode($body, true);
        if (!is_array($req) || !isset($req['action']) || !is_string($req['action']))
            self::out(400, array('error' => 'Bad request.'));
        try {
            switch ($req['action']) {
            case 'selftest': self::out(200, self::selftest());
            case 'reclose':  self::out(200, self::reclose($req));
            }
        } catch (McpRecloseError $e) {
            self::out($e->status, array('error' => $e->getMessage(), 'code' => $e->code_name));
        } catch (Throwable $e) {
            error_log('mcp-reclose: ' . get_class($e) . ': ' . $e->getMessage() . ' @' . basename($e->getFile()) . ':' . $e->getLine());
            self::out(500, array('error' => 'Internal error.'));
        }
        self::out(400, array('error' => 'Unknown action.'));
    }

    /** Health check that changes nothing: the note author exists and is active, the closed status exists and is a closed state. */
    static function selftest() {
        $staff = Staff::lookup((int) self::$cfg['note_staff_id']);
        $closed = TicketStatus::lookup((int) (self::$cfg['closed_status_id'] ?? 3));
        return array('ok' => true, 'note_author_active' => (bool) ($staff && $staff->isActive()), 'closed_status' => $closed ? $closed->getName() : null,
                     'closed_status_is_closed' => (bool) ($closed && $closed->getState() === 'closed'));
    }

    /** The ticket's agent, team, department and status straight from the database (not from a cached object). */
    static function dbState($ticket_id) {
        $r = db_query('SELECT staff_id, team_id, dept_id, status_id FROM ' . TICKET_TABLE . ' WHERE ticket_id=' . db_input((int) $ticket_id));
        $row = $r ? db_fetch_row($r) : null;
        return $row ? array((int) $row[0], (int) $row[1], (int) $row[2], (int) $row[3]) : null;
    }

    static function reclose($req) {
        $number = $req['number'] ?? null;
        if (!mcpr_valid_number($number))
            throw new McpRecloseError(400, 'bad_number', 'A valid ticket number is required.');
        $type = mcpr_reply_type($req['reply_type'] ?? null);
        if ($type === null)
            throw new McpRecloseError(400, 'bad_reply_type', 'reply_type must be thanks, auto-reply or reaction.');
        $expected = mcpr_snapshot($req['snapshot'] ?? null);
        if ($expected === null)
            throw new McpRecloseError(400, 'bad_snapshot', 'snapshot needs staff_id, team_id and dept_id.');

        $tid = Ticket::getIdByNumber($number);
        $t = $tid ? Ticket::lookup($tid) : null;
        if (!$t)
            throw new McpRecloseError(404, 'not_found', 'No such ticket.');
        if ($t->isClosed())
            throw new McpRecloseError(409, 'already_closed', 'The ticket is already closed.');
        $status = $t->getStatus();
        if (!$status || $status->getName() !== 'Open')
            throw new McpRecloseError(409, 'not_open', 'Only a ticket whose status is Open is re-closed.');
        if (mcpr_is_merged_child($t->ticket_pid, $t->flags))
            throw new McpRecloseError(409, 'merged', 'A merged ticket is never re-closed.');
        $before = self::dbState($tid);
        if (!$before || !mcpr_same(array($before[0], $before[1], $before[2]), $expected))
            throw new McpRecloseError(409, 'snapshot_changed', 'The ticket was assigned or moved since it was checked: someone has acted, so nothing was done.');

        $poster = Staff::lookup((int) self::$cfg['note_staff_id']);
        if (!$poster || !$poster->isActive())
            throw new McpRecloseError(500, 'note_author', 'The note author account is not available.');
        $closed = TicketStatus::lookup((int) (self::$cfg['closed_status_id'] ?? 3));
        if (!$closed || $closed->getState() !== 'closed')
            throw new McpRecloseError(500, 'closed_status', 'The closed status is not configured correctly.');
        // Closeable BEFORE anything is written, so a failed close can never leave a "re-closed" note on a ticket that is still open.
        $closeable = $t->isCloseable();
        if ($closeable !== true)
            throw new McpRecloseError(409, 'not_closeable', is_string($closeable) ? $closeable : 'The ticket cannot be closed (open tasks or missing required fields).');

        $errors = array();
        $note = $t->postNote(array('title' => MCPR_NOTE_TITLE, 'note' => mcpr_compose_note($type)), $errors, $poster, true);
        if (!$note)
            throw new McpRecloseError(500, 'note_failed', 'The internal note could not be posted: ' . implode('; ', array_map('strval', $errors)));
        $errors = array();
        // $set_closing_agent = FALSE: the ticket's agent and team stay exactly as they were (see the header of api/mcp-reclose.php).
        if (!$t->setStatus($closed, '', $errors, false))
            throw new McpRecloseError(500, 'close_failed', 'The note was posted but the ticket could not be closed: ' . implode('; ', array_map('strval', $errors)));

        $after = self::dbState($tid);
        $unchanged = $after && mcpr_same(array($after[0], $after[1], $after[2]), $expected);
        if (!$unchanged)
            error_log('mcp-reclose: OWNERSHIP CHANGED on ' . $number . ' before ' . json_encode($before) . ' after ' . json_encode($after));
        return array('ok' => true, 'number' => $number, 'closed' => (bool) ($after && (int) $after[3] === (int) $closed->getId()),
                     'unchanged' => (bool) $unchanged, 'before' => array('staff_id' => $before[0], 'team_id' => $before[1], 'dept_id' => $before[2]),
                     'after' => $after ? array('staff_id' => $after[0], 'team_id' => $after[1], 'dept_id' => $after[2]) : null);
    }
}
