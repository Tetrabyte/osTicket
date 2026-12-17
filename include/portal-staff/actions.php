<?php
/*
 * Tetrabyte Portal staff door (2026-12) - the osTicket-dependent part of api/portal-staff.php.
 *
 * Every WRITE here calls the SAME already-fixed code that scp/UserSearch.php uses (SR-113 / SR-137): us_handle_update() for the four contact edits (it updates BOTH the
 * cdata table and the real form-entry values, with prepared statements) and notes_handle() for sticky notes. So the rules (phone characters, note length and HTML allow-list,
 * the eight colours, expiry dates, "delete = expire") are identical wherever the edit is made, and the portal never needs a database account that can write to osTicket.
 * Pure helpers (signature, ids, request shaping) are in lib.php and are unit-tested without osTicket.
 */
require_once INCLUDE_DIR . 'portal-staff/lib.php';
require_once dirname(rtrim(INCLUDE_DIR, '/')) . '/scp/includes/notes_lib.php';
require_once dirname(rtrim(INCLUDE_DIR, '/')) . '/scp/includes/usersearch_lib.php';
require_once INCLUDE_DIR . 'class.ticket.php';
require_once INCLUDE_DIR . 'class.staff.php';
require_once INCLUDE_DIR . 'class.user.php';
require_once INCLUDE_DIR . 'class.organization.php';
require_once INCLUDE_DIR . 'class.topic.php';
require_once INCLUDE_DIR . 'class.list.php';

class PortalStaffError extends Exception {
    public $status;
    public $code_name;
    function __construct($status, $message, $code_name = 'error') {
        parent::__construct($message);
        $this->status = $status;
        $this->code_name = $code_name;
    }
}

class PortalStaffApi {
    const OPEN_LIST_MAX = 200;
    const USER_CLOSED_MAX = 5;
    const ORG_CLOSED_MAX = 100;
    const NOTES_MAX_ROWS = 20000;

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
        $f = INCLUDE_DIR . 'ost-portal-staff.php';
        if (!is_file($f))
            return null;
        $c = include $f;
        return (is_array($c) && strlen((string) ($c['secret'] ?? '')) >= 32 && !empty($c['allowed_ips'])) ? $c : null;
    }

    static function handle() {
        $c = self::config();
        $ip = (string) ($_SERVER['REMOTE_ADDR'] ?? '');
        // Checked first and the same bare answer for everything: a stranger learns nothing about whether this is configured.
        if (!$c || !empty($c['disabled']) || !psd_ip_allowed($ip, (array) $c['allowed_ips'])) {
            error_log('portal-staff: refused ' . $ip);
            self::out(403, array('error' => 'Forbidden.'));
        }
        self::$cfg = $c;
        if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
            header('Allow: POST');
            self::out(405, array('error' => 'POST only.'));
        }
        if ((int) ($_SERVER['CONTENT_LENGTH'] ?? 0) > PSD_MAX_REQUEST_TICKET)
            self::out(413, array('error' => 'Request too large.'));
        $body = (string) file_get_contents('php://input', false, null, 0, PSD_MAX_REQUEST_TICKET + 1);
        if (strlen($body) > PSD_MAX_REQUEST_TICKET)
            self::out(413, array('error' => 'Request too large.'));
        if (!psd_verify($c['secret'], (string) ($_SERVER['HTTP_X_PORTAL_TIMESTAMP'] ?? ''), (string) ($_SERVER['HTTP_X_PORTAL_SIGNATURE'] ?? ''), $body)) {
            error_log('portal-staff: bad signature from ' . $ip);
            self::out(401, array('error' => 'Invalid or expired signature.'));
        }
        $req = json_decode($body, true);
        if (!is_array($req) || !isset($req['action']) || !is_string($req['action']))
            self::out(400, array('error' => 'Bad request.'));
        $action = $req['action'];
        if ($action !== 'ticket_create' && strlen($body) > PSD_MAX_REQUEST)
            self::out(413, array('error' => 'Request too large.'));
        unset($body);
        try {
            if (in_array($action, PSD_ACTIONS_WRITE, true)) {
                $staff = self::actor($req);                                   // every write names an active osTicket staff member (the portal user's email)
                $result = self::{'do_' . $action}($req, $staff);
                error_log(sprintf('portal-staff: %s by staff #%d (%s)', $action, $staff['staff_id'], $result['log'] ?? ''));
                unset($result['log']);
                self::out(200, $result);
            }
            if (in_array($action, PSD_ACTIONS_READ, true))
                self::out(200, self::{'do_' . $action}($req));
            self::out(400, array('error' => 'Unknown action.'));
        } catch (PortalStaffError $e) {
            self::out($e->status, array('error' => $e->getMessage(), 'code' => $e->code_name));
        } catch (Throwable $e) {
            error_log('portal-staff: ' . get_class($e) . ': ' . $e->getMessage() . ' @' . basename($e->getFile()) . ':' . $e->getLine());
            self::out(500, array('error' => 'Server error.'));
        }
    }

    // ------------------------------------------------------------------ helpers
    /** A prepared INSERT/UPDATE runner for notes_handle() / us_handle_update(); $last receives the id of the row inserted by the last successful statement. */
    static function runner(&$last) {
        return function ($sql, $types, $params) use (&$last) {
            $ok = us_stmt_exec('db_prepare', $sql, $types, $params);
            if ($ok)
                $last = (int) db_insert_id();
            return $ok;
        };
    }

    static function fetch($sql, $types, array $params) {
        return us_stmt_fetch('db_prepare', $sql, $types, $params);
    }

    /** The active osTicket staff member whose email is the portal user's email; the request is refused otherwise. */
    static function actor(array $req) {
        $email = $req['actor_email'] ?? null;
        if (!psd_valid_email($email))
            throw new PortalStaffError(400, 'A valid actor_email is required.', 'actor_required');
        $rows = self::fetch('SELECT staff_id, firstname, lastname FROM ' . TABLE_PREFIX . 'staff WHERE email = ? AND isactive = 1 LIMIT 1', 's', array($email));
        if (!$rows)
            throw new PortalStaffError(403, 'Your portal email address has no active osTicket staff account, so the change was not made.', 'no_staff');
        return array('staff_id' => (int) $rows[0]['staff_id'], 'name' => trim($rows[0]['firstname'] . ' ' . $rows[0]['lastname']), 'email' => $email);
    }

    static function userExists($id) {
        return (bool) self::fetch('SELECT id FROM ' . TABLE_PREFIX . 'user WHERE id = ?', 'i', array($id));
    }

    static function orgExists($id) {
        return (bool) self::fetch('SELECT id FROM ' . TABLE_PREFIX . 'organization WHERE id = ?', 'i', array($id));
    }

    /** The stored phone/notes of a user or an organisation (what the cdata tables hold), or null when the row does not exist. */
    static function storedContact($target, $id) {
        $sql = $target === 'user'
            ? 'SELECT phone, notes FROM ' . TABLE_PREFIX . 'user__cdata WHERE user_id = ?'
            : 'SELECT phone, notes FROM ' . TABLE_PREFIX . 'organization__cdata WHERE org_id = ?';
        $rows = self::fetch($sql, 'i', array($id));
        return $rows ? array('phone' => (string) $rows[0]['phone'], 'notes' => (string) $rows[0]['notes']) : null;
    }

    static function noteById($idNote) {
        $rows = self::fetch('SELECT id_note, id, type, colour, text, expiry, created, priority, staffid FROM notes WHERE id_note = ?', 'i', array((int) $idNote));
        return $rows ? psd_note_row($rows[0]) : null;
    }

    /** Notes of the given [type, id] pairs; every note when $pairs is null. */
    static function notes($pairs = null) {
        $where = '1';
        if ($pairs !== null) {
            $parts = array();
            foreach ($pairs as $p)
                $parts[] = "(type = '" . ($p[0] === 'c' ? 'c' : 'u') . "' AND id = " . (int) $p[1] . ')';
            $where = $parts ? implode(' OR ', $parts) : '0';
        }
        $out = array();
        $res = db_query('SELECT id_note, id, type, colour, text, expiry, created, priority, staffid FROM notes WHERE ' . $where . ' ORDER BY id_note ASC LIMIT ' . self::NOTES_MAX_ROWS);
        while ($res && ($row = db_fetch_array($res)))
            $out[] = psd_note_row($row);
        return $out;
    }

    static function ticketRows($sql) {
        $out = array();
        $res = db_query($sql);
        while ($res && ($row = db_fetch_array($res)))
            $out[] = psd_ticket_row($row);
        return $out;
    }

    /** The same select list scp/UserSearch.php uses for its four ticket tables; $where is built from integers only. */
    static function ticketSql($where, $limit) {
        return 'SELECT t.ticket_id AS TicketId, t.number AS TicketNumber, t.status_id AS TicketStatus, s.name AS TicketStatusName, t.duedate AS TicketDue, t.isoverdue AS TicketOverdue,'
            . ' t.lastupdate AS TicketLastUpdate, t.created AS TicketCreated, cd.subject AS TicketSubject, u.id AS UserId, u.name AS UserName,'
            . " CASE WHEN t.staff_id = 0 THEN '-' ELSE st.firstname END AS Staff"
            . ' FROM ' . TABLE_PREFIX . 'ticket t'
            . ' INNER JOIN ' . TABLE_PREFIX . 'user u ON t.user_id = u.id'
            . ' INNER JOIN ' . TABLE_PREFIX . 'ticket__cdata cd ON t.ticket_id = cd.ticket_id'
            . ' INNER JOIN ' . TABLE_PREFIX . 'ticket_status s ON t.status_id = s.id'
            . ' LEFT JOIN ' . TABLE_PREFIX . 'staff st ON t.staff_id = st.staff_id AND t.staff_id != 0'
            . ' WHERE ' . $where . ' ORDER BY t.lastupdate DESC LIMIT ' . (int) $limit;
    }

    // ------------------------------------------------------------------ read actions
    static function do_selftest($req) {
        $need = array('db_query', 'db_prepare', 'db_insert_id', 'db_fetch_array', 'notes_handle', 'us_handle_update', 'us_stmt_exec', 'us_stmt_fetch', 'us_phone_clean', 'us_notes_in');
        $missing = array();
        foreach ($need as $fn)
            if (!function_exists($fn))
                $missing[] = $fn;
        foreach (array('Ticket', 'Topic', 'Staff', 'User', 'Organization', 'TicketStatusList', 'TicketForm') as $cl)      // the new-ticket actions (ticket_form / ticket_create)
            if (!class_exists($cl))
                $missing[] = $cl;
        if (class_exists('Ticket') && !method_exists('Ticket', 'open'))
            $missing[] = 'Ticket::open';
        $counts = array();
        foreach (array('notes' => 'notes', 'users' => TABLE_PREFIX . 'user', 'organisations' => TABLE_PREFIX . 'organization') as $k => $t) {
            $r = db_query('SELECT COUNT(*) FROM ' . $t);
            $row = $r ? db_fetch_row($r) : null;
            $counts[$k] = $row ? (int) $row[0] : null;
        }
        $r = db_query('SELECT COUNT(*) FROM ' . TABLE_PREFIX . "staff WHERE isactive = 1 AND email <> ''");
        $row = $r ? db_fetch_row($r) : null;
        $counts['active_staff_with_email'] = $row ? (int) $row[0] : null;
        return array('ok' => !$missing, 'missing_functions' => $missing, 'counts' => $counts, 'actions' => array_merge(PSD_ACTIONS_READ, PSD_ACTIONS_WRITE));
    }

    /** All sticky notes (optionally only for the given {type,id} pairs). The portal's sync reads this; text is returned exactly as stored. */
    static function do_note_list($req) {
        $pairs = null;
        if (isset($req['refs'])) {
            if (!is_array($req['refs']) || count($req['refs']) > 50)
                throw new PortalStaffError(400, 'refs must be a list of at most 50 {type,id} pairs.');
            $pairs = array();
            foreach ($req['refs'] as $r) {
                $t = is_array($r) ? psd_note_type($r['type'] ?? null) : null;
                $i = is_array($r) ? psd_id($r['id'] ?? null) : null;
                if ($t === null || $i === null)
                    throw new PortalStaffError(400, 'Each ref needs a type (u or c) and an id.');
                $pairs[] = array($t, $i);
            }
        }
        return array('notes' => self::notes($pairs), 'server_time' => date('Y-m-d H:i:s'));
    }

    /**
 * Everything the portal's contact card needs live: the user and organisation, their notes and the four ticket lists of scp/UserSearch.php. The two COMPANY lists are of the
 * OTHER people at the company (the selected user's own tickets are in the two user lists), as Ashley specified; the old page repeated the user's own closed tickets in its company list.
 */
    static function do_card($req) {
        $userId = psd_id($req['user_id'] ?? null);
        if ($userId === null)
            throw new PortalStaffError(400, 'user_id is required.');
        $rows = self::fetch(
            'SELECT u.id, u.name, u.org_id, u.default_email_id, uc.phone, uc.notes, o.name AS org_name, oc.phone AS org_phone, oc.notes AS org_notes, oc.address AS org_address, oc.website AS org_web'
            . ' FROM ' . TABLE_PREFIX . 'user u'
            . ' LEFT JOIN ' . TABLE_PREFIX . 'user__cdata uc ON uc.user_id = u.id'
            . ' LEFT JOIN ' . TABLE_PREFIX . 'organization o ON o.id = u.org_id'
            . ' LEFT JOIN ' . TABLE_PREFIX . 'organization__cdata oc ON oc.org_id = u.org_id'
            . ' WHERE u.id = ?', 'i', array($userId));
        if (!$rows)
            throw new PortalStaffError(404, 'No such user.', 'not_found');
        $u = $rows[0];
        $orgId = (int) $u['org_id'];
        $emails = array();
        foreach (self::fetch('SELECT id, address FROM ' . TABLE_PREFIX . 'user_email WHERE user_id = ? ORDER BY id ASC', 'i', array($userId)) as $e)
            $emails[] = array('address' => (string) $e['address'], 'default' => ((int) $e['id'] === (int) $u['default_email_id']));
        $open = implode(',', psd_open_status_ids());
        $closed = implode(',', psd_closed_status_ids());
        $pairs = array(array('u', $userId));
        if ($orgId > 0)
            $pairs[] = array('c', $orgId);
        return array(
            'user' => array('id' => (int) $u['id'], 'name' => (string) $u['name'], 'phone' => (string) $u['phone'], 'notes' => (string) $u['notes'], 'emails' => $emails),
            'org'  => $orgId > 0 ? array('id' => $orgId, 'name' => (string) $u['org_name'], 'phone' => (string) $u['org_phone'], 'notes' => (string) $u['org_notes'],
                                         'address' => (string) $u['org_address'], 'website' => (string) $u['org_web']) : null,
            'notes' => self::notes($pairs),
            'tickets' => array(
                'user_open'   => self::ticketRows(self::ticketSql('t.user_id = ' . $userId . ' AND t.status_id IN (' . $open . ')', self::OPEN_LIST_MAX)),
                'user_closed' => self::ticketRows(self::ticketSql('t.user_id = ' . $userId . ' AND t.status_id IN (' . $closed . ')', self::USER_CLOSED_MAX)),
                'org_open'    => $orgId > 0 ? self::ticketRows(self::ticketSql('u.org_id = ' . $orgId . ' AND t.user_id <> ' . $userId . ' AND t.status_id IN (' . $open . ')', self::OPEN_LIST_MAX)) : array(),
                'org_closed'  => $orgId > 0 ? self::ticketRows(self::ticketSql('u.org_id = ' . $orgId . ' AND t.user_id <> ' . $userId . ' AND t.status_id IN (' . $closed . ')', self::ORG_CLOSED_MAX)) : array(),
            ),
            'limits' => array('open' => self::OPEN_LIST_MAX, 'user_closed' => self::USER_CLOSED_MAX, 'org_closed' => self::ORG_CLOSED_MAX),
            'server_time' => date('Y-m-d H:i:s'),
        );
    }

    // ------------------------------------------------------------------ write actions
    /** One of the four contact edits: user|org + phone|notes. Returns what was stored before and after. */
    static function do_contact_update($req, $staff) {
        list($post, $err) = psd_contact_post($req['target'] ?? null, $req['id'] ?? null, $req['field'] ?? null, $req['value'] ?? null);
        if ($err !== null)
            throw new PortalStaffError(400, $err);
        $target = $req['target'];
        $id = psd_id($req['id']);
        if (!($target === 'user' ? self::userExists($id) : self::orgExists($id)))
            throw new PortalStaffError(404, $target === 'user' ? 'No such user.' : 'No such organisation.', 'not_found');
        $before = self::storedContact($target, $id);
        if ($before === null)
            throw new PortalStaffError(404, 'That record has no contact data to change.', 'not_found');
        $last = 0;
        $res = us_handle_update($post, self::runner($last));
        if (empty($res['ok']))
            throw new PortalStaffError((int) ($res['code'] ?? 400), (string) ($res['msg'] ?? 'Not saved.'), 'rejected');
        $after = self::storedContact($target, $id);
        $field = $req['field'];
        return array('ok' => true, 'target' => $target, 'id' => $id, 'field' => $field, 'old' => $before[$field], 'new' => $after[$field], 'log' => "$target #$id $field");
    }

    /**
     * A new ticket user, made the way osTicket's own Add User dialog makes one (User::fromVars: the user, the default email, the contact form entry with phone and notes, and the
     * organisation chosen by the email's domain). A second user with the same email address is refused; the existing user's id is returned so the portal can point to them.
     */
    static function do_user_create($req, $staff) {
        list($vars, $err) = psd_user_create_post($req['email'] ?? null, $req['name'] ?? null, $req['phone'] ?? null, $req['notes'] ?? null);
        if ($err !== null)
            throw new PortalStaffError(400, $err);
        $dup = self::fetch('SELECT u.id, u.name FROM ' . TABLE_PREFIX . 'user_email e INNER JOIN ' . TABLE_PREFIX . 'user u ON u.id = e.user_id WHERE e.address = ? LIMIT 1', 's', array($vars['email']));
        if ($dup)
            throw new PortalStaffError(409, 'A ticket user with that email address already exists: ' . $dup[0]['name'] . '.', 'duplicate:' . (int) $dup[0]['id']);
        $user = User::fromVars($vars, true, false);
        if (!$user || !$user->getId())
            throw new PortalStaffError(500, 'The ticket system did not create the user.', 'not_created');
        $id = (int) $user->getId();
        $row = self::fetch('SELECT u.id, u.name, u.org_id, e.address, uc.phone, uc.notes, o.name AS org_name FROM ' . TABLE_PREFIX . 'user u'
            . ' LEFT JOIN ' . TABLE_PREFIX . 'user_email e ON e.id = u.default_email_id'
            . ' LEFT JOIN ' . TABLE_PREFIX . 'user__cdata uc ON uc.user_id = u.id'
            . ' LEFT JOIN ' . TABLE_PREFIX . 'organization o ON o.id = u.org_id WHERE u.id = ?', 'i', array($id));
        $r = $row ? $row[0] : array();
        return array('ok' => true, 'user' => array(
            'id' => $id, 'name' => (string) ($r['name'] ?? $vars['name']), 'email' => (string) ($r['address'] ?? $vars['email']), 'org_id' => (int) ($r['org_id'] ?? 0),
            'org_name' => (string) ($r['org_name'] ?? ''), 'phone' => (string) ($r['phone'] ?? ($vars['phone'] ?? '')), 'notes' => (string) ($r['notes'] ?? ($vars['notes'] ?? ''))),
            'log' => "user #$id created");
    }

    static function do_note_add($req, $staff) {
        list($post, $err) = psd_note_post('add', $req);
        if ($err !== null)
            throw new PortalStaffError(400, $err);
        $type = $req['type'];
        $id = psd_id($req['id']);
        if (!($type === 'u' ? self::userExists($id) : self::orgExists($id)))
            throw new PortalStaffError(404, $type === 'u' ? 'No such user.' : 'No such organisation.', 'not_found');
        $last = 0;
        $res = notes_handle($post, $staff['staff_id'], self::runner($last));
        if (empty($res['ok']))
            throw new PortalStaffError((int) ($res['code'] ?? 400), (string) ($res['msg'] ?? 'Not saved.'), 'rejected');
        $note = $last > 0 ? self::noteById($last) : null;
        if (!$note)
            throw new PortalStaffError(500, 'The note was saved but could not be read back.');
        return array('ok' => true, 'note' => $note, 'log' => "note #{$note['id_note']} $type$id");
    }

    static function do_note_edit($req, $staff) {
        $idNote = psd_id($req['id_note'] ?? null);
        $current = $idNote === null ? null : self::noteById($idNote);
        if (!$current)
            throw new PortalStaffError(404, 'No such note.', 'not_found');
        // Optional optimistic check: the portal sends the "changed" value it last saw; if osTicket's copy moved on since, nothing is overwritten.
        if (isset($req['base_changed']) && is_string($req['base_changed']) && $req['base_changed'] !== $current['changed'])
            throw new PortalStaffError(409, 'The note was changed in osTicket since it was last synced.', 'conflict');
        list($post, $err) = psd_note_post('edit', $req);
        if ($err !== null)
            throw new PortalStaffError(400, $err);
        $last = 0;
        $res = notes_handle($post, $staff['staff_id'], self::runner($last));
        if (empty($res['ok']))
            throw new PortalStaffError((int) ($res['code'] ?? 400), (string) ($res['msg'] ?? 'Not saved.'), 'rejected');
        return array('ok' => true, 'note' => self::noteById($idNote), 'log' => "note #$idNote edit");
    }

    /** "Delete" is expiry a year ago, exactly as scp/UserSearch.php does it: notes are never removed from the table. */
    static function do_note_expire($req, $staff) {
        $idNote = psd_id($req['id_note'] ?? null);
        if ($idNote === null || !self::noteById($idNote))
            throw new PortalStaffError(404, 'No such note.', 'not_found');
        list($post, $err) = psd_note_post('expire', $req);
        if ($err !== null)
            throw new PortalStaffError(400, $err);
        $last = 0;
        $res = notes_handle($post, $staff['staff_id'], self::runner($last));
        if (empty($res['ok']))
            throw new PortalStaffError((int) ($res['code'] ?? 400), (string) ($res['msg'] ?? 'Not saved.'), 'rejected');
        return array('ok' => true, 'note' => self::noteById($idNote), 'log' => "note #$idNote expire");
    }

    // ------------------------------------------------------------------ a new ticket from the portal's modal (2026-12)
    /** The osTicket staff object of the portal user named by actor_email, when that email belongs to an ACTIVE staff member; null otherwise (reads may be asked without one). */
    static function staffObject(array $req) {
        $email = $req['actor_email'] ?? null;
        if (!psd_valid_email($email))
            return null;
        $rows = self::fetch('SELECT staff_id FROM ' . TABLE_PREFIX . 'staff WHERE email = ? AND isactive = 1 LIMIT 1', 's', array($email));
        return $rows ? Staff::lookup((int) $rows[0]['staff_id']) : null;
    }

    /** The subject length the ticket form allows (the field's own setting, never above the door's cap). */
    static function ticketSubjectMax() {
        $max = PSD_TICKET_SUBJECT_MAX;
        try {
            $f = TicketForm::objects()->one()->getForm()->getField('subject');
            $c = $f ? $f->getConfiguration() : array();
            if (!empty($c['length']) && (int) $c['length'] > 0)
                $max = min($max, (int) $c['length']);
        } catch (Throwable $e) {
            // keep the cap
        }
        return $max;
    }

    /** The statuses the staff "open ticket" form offers: the open ones, plus Closed only for staff who may close tickets. */
    static function ticketStatuses($staff) {
        $states = array('open');
        if ($staff && $staff->hasPerm(Ticket::PERM_CLOSE, false))
            $states[] = 'closed';
        $out = array();
        foreach (TicketStatusList::getStatuses(array('states' => $states)) as $s) {
            if (!$s->isEnabled())
                continue;
            $out[] = array('id' => (int) $s->getId(), 'name' => (string) __($s->getName()), 'state' => (string) $s->getState());
        }
        return $out;
    }

    /** What the portal's new-ticket modal needs for one ticket user: who, the organisation and the collaborators it adds by itself, help topics, statuses, limits, and what the actor may do. */
    /** What the ticket system itself will take as attachments (its own settings), capped by the door's own limits. */
    static function attachmentRules() {
        global $cfg;
        $max = (int) $cfg->getMaxFileSize();
        return array(
            'enabled' => (bool) $cfg->allowAttachments(),
            'max_files' => PSD_TICKET_FILES_MAX,
            'max_file_bytes' => $max > 0 ? $max : PSD_TICKET_FILES_TOTAL,
            'max_total_bytes' => PSD_TICKET_FILES_TOTAL,
            'allowed_types' => (string) $cfg->getAllowedFileTypes(),
            'image_types' => array('image/png', 'image/jpeg', 'image/gif', 'image/webp'),
        );
    }

    static function do_ticket_form($req) {
        global $cfg;
        $uid = psd_id($req['user_id'] ?? null);
        if ($uid === null)
            throw new PortalStaffError(400, 'Invalid user.');
        $user = User::lookup($uid);
        if (!$user)
            throw new PortalStaffError(404, 'No such user.', 'not_found');
        $staff = self::staffObject($req);
        $org = $user->getOrganization();
        $orgOut = null;
        if ($org) {
            $mode = $org->autoAddMembersAsCollabs() ? 'members' : ($org->autoAddPrimaryContactsAsCollabs() ? 'primary' : 'none');
            $collabs = array();
            $more = false;
            if ($mode !== 'none') {
                foreach ($org->allMembers() as $m) {
                    if ((int) $m->getId() === $uid || ($mode === 'primary' && !$m->isPrimaryContact()))
                        continue;
                    if (count($collabs) >= 25) {
                        $more = true;
                        break;
                    }
                    $collabs[] = psd_collab_row($m->getId(), (string) $m->getName(), (string) $m->getEmail(), $m->isPrimaryContact());
                }
            }
            $orgOut = array('id' => (int) $org->getId(), 'name' => (string) $org->getName(), 'auto_collaborators' => $mode, 'collaborators' => $collabs, 'more' => $more);
        }
        $topics = Topic::getHelpTopics(false, false, true);
        $topicOut = array();
        foreach ($topics as $id => $name)
            $topicOut[] = array('id' => (int) $id, 'name' => (string) $name);
        return array(
            'ok' => true,
            'user' => array('id' => $uid, 'name' => (string) $user->getName(), 'email' => (string) $user->getEmail()),
            'org' => $orgOut,
            'topics' => $topicOut,
            'default_topic_id' => psd_default_topic($topics, (int) $cfg->getDefaultTopicId()),
            'statuses' => self::ticketStatuses($staff),
            'default_status_id' => (int) $cfg->getDefaultTicketStatusId(),
            'subject_max' => self::ticketSubjectMax(),
            'message_max' => PSD_TICKET_MESSAGE_MAX,
            'ccs_max' => PSD_TICKET_CCS_MAX,
            'attachments' => self::attachmentRules(),
            'actor' => $staff ? array('id' => (int) $staff->getId(), 'name' => (string) $staff->getName(), 'can_create' => (bool) $staff->hasPerm(Ticket::PERM_CREATE, false),
                'can_assign' => (bool) $staff->hasPerm(Ticket::PERM_ASSIGN, false)) : null,
        );
    }

    /**
     * A new ticket for a ticket user, made by osTicket's OWN staff path (Ticket::open, as scp/tickets.php?a=open does): source Phone, assigned to the acting staff member, the organisation's
     * automatic collaborators added by osTicket, the chosen extra collaborators, notice "Alert All" (osTicket's own default), the "my signature" setting, no response, no internal note.
     * Department, SLA, due date and priority are left to the help topic and the system defaults. The acting person must be an ACTIVE staff member allowed to create tickets.
     */
    /** Files stored on the ticket's first message (attachments and inline pictures). */
    static function attachmentCount($t) {
        try {
            $rows = self::fetch('SELECT COUNT(*) AS n FROM ' . TABLE_PREFIX . 'attachment a JOIN ' . TABLE_PREFIX . 'thread_entry e ON e.id = a.object_id AND a.type = ? JOIN ' . TABLE_PREFIX . "thread t ON t.id = e.thread_id AND t.object_type = 'T' WHERE t.object_id = ?", 'si', array('H', (int) $t->getId()));
            return $rows ? (int) $rows[0]['n'] : null;
        } catch (Throwable $e) {
            return null;
        }
    }

    static function do_ticket_create($req, $staff) {
        global $thisstaff;
        $rules = self::attachmentRules();
        list($p, $err) = psd_ticket_create_post($req, self::ticketSubjectMax(), $rules['max_file_bytes'], $rules['allowed_types']);
        if ($err !== null)
            throw new PortalStaffError(400, $err);
        $st = Staff::lookup($staff['staff_id']);
        if (!$st || !$st->isActive())
            throw new PortalStaffError(403, 'Your portal email address has no active osTicket staff account.', 'no_staff');
        if (!$st->hasPerm(Ticket::PERM_CREATE, false))
            throw new PortalStaffError(403, 'Your ticket-system role does not allow creating tickets.', 'no_permission');
        $user = User::lookup($p['user_id']);
        if (!$user)
            throw new PortalStaffError(404, 'No such user.', 'not_found');
        $topic = Topic::lookup($p['topic_id']);
        if (!$topic || !$topic->isActive())
            throw new PortalStaffError(400, 'That help topic is not available.', 'bad_topic');
        $okStatus = false;
        foreach (self::ticketStatuses($st) as $s)
            if ($s['id'] === $p['status_id'])
                $okStatus = true;
        if (!$okStatus)
            throw new PortalStaffError(400, 'That ticket status is not available to you.', 'bad_status');
        foreach ($p['ccs'] as $cid)
            if (!User::lookup($cid))
                throw new PortalStaffError(400, 'One of the users to copy in no longer exists.', 'bad_cc');
        if (!$rules['enabled'] && ($p['files'] || $p['note_files'] || stripos($p['message_html'], 'data:image') !== false))
            throw new PortalStaffError(400, 'The ticket system is set not to accept attachments.', 'no_attachments');
        $thisstaff = $st;                                   // Ticket::open() and everything it calls act as this staff member
        $vars = array(
            'uid' => $p['user_id'], 'topicId' => $p['topic_id'], 'deptId' => '', 'source' => 'Phone', 'statusId' => $p['status_id'],
            'subject' => $p['subject'], 'message' => $p['message_html'], 'ccs' => $p['ccs'],
            'assignId' => 's' . (int) $st->getId(), 'reply-to' => $p['notice'], 'signature' => 'mine',
            'attachments' => $p['files'],
            'response' => '', 'note' => '', 'slaId' => '', 'duedate' => '', 'cannedResponseId' => 0, 'ip_address' => (string) ($_SERVER['REMOTE_ADDR'] ?? ''),
        );
        $errors = array();
        $t = Ticket::open($vars, $errors);
        if (!$t) {
            $msg = !empty($errors['err']) ? (string) $errors['err'] : '';
            $fields = array();
            foreach ($errors as $k => $v)
                if ($k !== 'err' && is_string($v) && $v !== '')
                    $fields[] = $v;
            if ($fields)
                $msg = trim($msg . ' ' . implode(' ', $fields));
            throw new PortalStaffError(422, $msg !== '' ? $msg : 'The ticket system did not create the ticket.', 'not_created');
        }
        $noteOut = ($p['note'] !== '' || $p['note_files']) ? self::postInternalNote($t, $st, $p) : null;      // the ticket exists now: a failure here is reported, never thrown
        $status = $t->getStatus();
        $owner = $t->getStaff();
        return array('ok' => true) + ($noteOut !== null ? array('note' => $noteOut) : array()) + array('ticket' => array(
            'id' => (int) $t->getId(), 'number' => (string) $t->getNumber(), 'subject' => (string) $t->getSubject(),
            'status' => $status ? (string) $status->getName() : '', 'assigned_to' => $owner ? (string) $owner->getName() : '',
            'collaborators' => count($t->getCollaborators()), 'attachments' => self::attachmentCount($t),
        ), 'log' => 'ticket #' . (int) $t->getId() . ' ' . $t->getNumber() . ' for user #' . $p['user_id'] . ', cc ' . count($p['ccs']) . ', files ' . count($p['files'])
            . ($noteOut !== null ? ', internal note ' . (!empty($noteOut['ok']) ? 'posted' : 'FAILED') . ' with ' . count($p['note_files']) . ' file(s)' : ''));
    }

    /**
     * The internal note after a new ticket (2026-12-17): the text the staff member typed, with the attached files on it; with no text it is a basic note, "Attachments", that carries the files.
     * Posted as the acting staff member with no alert. Returns {ok, id, title, attachments} or {ok:false, error}: the ticket has already been made, so a problem never undoes it.
     */
    static function postInternalNote($t, $st, array $p) {
        $title = $p['note'] !== '' ? 'Internal note' : 'Attachments';
        $html = $p['note'] !== '' ? $p['note_html'] : psd_text_to_html('Attachments');
        $errors = array();
        try {
            $n = $t->postNote(array('title' => $title, 'note' => new HtmlThreadEntryBody($html), 'attachments' => $p['note_files'], 'ip_address' => (string) ($_SERVER['REMOTE_ADDR'] ?? '')), $errors, $st, false);
            if (!$n) {
                $msg = !empty($errors['err']) ? (string) $errors['err'] : (!empty($errors['note']) ? (string) $errors['note'] : 'The ticket system did not accept the note.');
                return array('ok' => false, 'error' => $msg);
            }
            return array('ok' => true, 'id' => (int) $n->getId(), 'title' => $title, 'attachments' => (int) $n->getNumAttachments());
        } catch (Throwable $e) {
            error_log('portal-staff: internal note failed: ' . get_class($e) . ': ' . $e->getMessage());
            return array('ok' => false, 'error' => 'The note could not be saved.');
        }
    }
}
