<?php
/*
 * Tetrabyte customer ticket MCP (2026-12) - the osTicket-dependent part of api/mcp-customer.php. Uses ONLY osTicket's own classes for visibility and for posting.
 * Pure helpers (signature, footer, text rules) are in lib.php and are unit-tested without osTicket.
 */
require_once INCLUDE_DIR . 'class.ticket.php';
require_once INCLUDE_DIR . 'class.user.php';
require_once INCLUDE_DIR . 'class.client.php';
require_once INCLUDE_DIR . 'class.thread.php';
require_once INCLUDE_DIR . 'class.organization.php';

class McpCustomerApi {
    const LIST_MAX = 50;
    const SEARCH_SCAN_MAX = 500;
    const THREAD_MAX = 300;
    const ATTACHMENT_MAX_BYTES = 8388608;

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
        $f = INCLUDE_DIR . 'ost-mcp-customer.php';
        if (!is_file($f))
            return null;
        $c = include $f;
        return (is_array($c) && strlen((string) ($c['secret'] ?? '')) >= 32 && !empty($c['allowed_ips'])) ? $c : null;
    }

    static function handle() {
        $c = self::config();
        $ip = (string) ($_SERVER['REMOTE_ADDR'] ?? '');
        // Checked first and the same bare answer for everything: a stranger learns nothing about whether this is configured.
        if (!$c || !empty($c['disabled']) || !mcpc_ip_allowed($ip, (array) $c['allowed_ips'])) {
            error_log('mcp-customer: refused ' . $ip);
            self::out(403, array('error' => 'Forbidden.'));
        }
        self::$cfg = $c;
        if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
            header('Allow: POST');
            self::out(405, array('error' => 'POST only.'));
        }
        if ((int) ($_SERVER['CONTENT_LENGTH'] ?? 0) > MCPC_MAX_REQUEST)
            self::out(413, array('error' => 'Request too large.'));
        $body = (string) file_get_contents('php://input', false, null, 0, MCPC_MAX_REQUEST + 1);
        if (strlen($body) > MCPC_MAX_REQUEST)
            self::out(413, array('error' => 'Request too large.'));
        if (!mcpc_verify($c['secret'], (string) ($_SERVER['HTTP_X_MCP_TIMESTAMP'] ?? ''), (string) ($_SERVER['HTTP_X_MCP_SIGNATURE'] ?? ''), $body)) {
            error_log('mcp-customer: bad signature from ' . $ip);
            self::out(401, array('error' => 'Invalid or expired signature.'));
        }
        $req = json_decode($body, true);
        if (!is_array($req) || !isset($req['action']) || !is_string($req['action']))
            self::out(400, array('error' => 'Bad request.'));
        try {
            switch ($req['action']) {
            case 'selftest':   self::out(200, self::selftest());
            case 'resolve':    self::out(200, self::resolve($req));
            case 'list':       self::out(200, self::listTickets($req));
            case 'get':        self::out(200, self::getTicket($req));
            case 'reply':      self::out(200, self::reply($req));
            case 'create':     self::out(200, self::create($req));
            case 'attachment': self::out(200, self::attachment($req));
            }
        } catch (McpCustomerError $e) {
            self::out($e->status, array('error' => $e->getMessage(), 'code' => $e->code_name));
        } catch (Throwable $e) {
            error_log('mcp-customer: ' . get_class($e) . ': ' . $e->getMessage() . ' @' . basename($e->getFile()) . ':' . $e->getLine());
            self::out(500, array('error' => 'Internal error.'));
        }
        self::out(400, array('error' => 'Unknown action.'));
    }

    // ------------------------------------------------------------------ identity
    /** The customer named in the (signed) request: an osTicket user who belongs to one of the organisations the caller says is allowed. Same answer for "no such user" and "wrong org". */
    static function identity($req) {
        $email = strtolower(trim((string) ($req['email'] ?? '')));
        if (!mcpc_valid_email($email))
            throw new McpCustomerError(400, 'bad_email', 'A valid email address is required.');
        $user = User::lookupByEmail($email);
        $orgs = array_map('intval', (array) ($req['allowed_orgs'] ?? array()));
        if (!$user || !$orgs || !in_array((int) $user->getOrgId(), $orgs, true))
            throw new McpCustomerError(403, 'not_allowed', 'This account is not enabled for ticket access.');
        return array($user, new EndUser($user));
    }

    static function iso($v) {
        if (!$v) return null;
        if (is_object($v)) return gmdate('Y-m-d\TH:i:s\Z');                     // an unevaluated SQL NOW() that osTicket has just written (e.g. lastupdate after a reply)
        $t = strtotime(((string) $v) . ' UTC');
        return $t ? gmdate('Y-m-d\TH:i:s\Z', $t) : null;
    }

    static function waitingOn($t) {
        $st = $t->getStatus();
        if ($t->isClosed()) return 'none';
        $names = array_map('strtolower', (array) (self::$cfg['customer_wait_status_names'] ?? array('Awaiting Customer')));
        return ($st && in_array(strtolower($st->getName()), $names, true)) ? 'customer' : 'tetrabyte';
    }

    /** Tickets closed for longer than this many days are ARCHIVED: readable and referenceable, never replied to or reopened. */
    static function archiveDays() {
        return max(1, (int) (self::$cfg['archive_days'] ?? 30));
    }

    static function cutoff() {
        return gmdate('Y-m-d H:i:s', time() - self::archiveDays() * 86400);
    }

    static function archived($t) {
        if (!$t->isClosed()) return false;
        $c = $t->getCloseDate();
        $ts = $c ? strtotime($c . ' UTC') : false;
        return $ts !== false && $ts < time() - self::archiveDays() * 86400;
    }

    static function locked($t) {
        $st = $t->getStatus();
        $ids = array_map('intval', (array) (self::$cfg['locked_status_ids'] ?? array(10)));
        $names = array_map('strtolower', (array) (self::$cfg['locked_status_names'] ?? array('Closed-Locked')));
        return in_array((int) $t->getStatusId(), $ids, true) || ($st && in_array(strtolower($st->getName()), $names, true));
    }

    static function summary($t) {
        $st = $t->getStatus();
        return array(
            'number' => $t->getNumber(),
            'subject' => (string) $t->getSubject(),
            'status' => $st ? $st->getName() : '',
            'state' => $st ? $st->getState() : '',
            'waiting_on' => self::waitingOn($t),
            'locked' => self::locked($t),
            'archived' => self::archived($t),
            'closed' => $t->isClosed() ? self::iso($t->getCloseDate()) : null,
            'created' => self::iso($t->getCreateDate()),
            'last_updated' => self::iso($t->getEffectiveDate()),
            'opened_by' => (string) $t->getName(),
        );
    }

    /** Ticket by number, only if osTicket's own portal rule lets THIS customer see it; otherwise exactly the same "not found" as a number that does not exist. */
    static function ticketFor($req, $client) {
        $number = $req['number'] ?? '';
        if (!mcpc_valid_number($number))
            throw new McpCustomerError(404, 'not_found', 'Ticket not found.');
        $t = Ticket::lookupByNumber($number);
        if (!$t || !$t->checkUserAccess($client))
            throw new McpCustomerError(404, 'not_found', 'Ticket not found.');
        return $t;
    }

    // ------------------------------------------------------------------ actions
    static function resolve($req) {
        list($user, $client) = self::identity($req);
        $org = $user->getOrganization();
        return array('found' => true, 'user_id' => (int) $user->getId(), 'name' => (string) $user->getName(), 'org_id' => (int) $user->getOrgId(), 'org_name' => $org ? (string) $org->getName() : '',
            'is_primary_contact' => (bool) $user->isPrimaryContact(), 'sees_organisation_tickets' => (bool) $client->canSeeOrgTickets());
    }

    /** The tickets this customer may see - the same three sources the portal's ticket list unions (own, collaborator if enabled, organisation if allowed). $extra = more ORM filters. */
    static function visible($user, $client, array $extra) {
        global $cfg;
        $basic = Ticket::objects();
        if ($extra)
            $basic->filter($extra);
        $uid = (int) $user->getId();
        $visibility = $basic->copy()->values_flat('ticket_id')->filter(array('user_id' => $uid));
        if ($cfg->collaboratorTicketsVisibility())
            $visibility = $visibility->union($basic->copy()->values_flat('ticket_id')->filter(array('thread__collaborators__user_id' => $uid)), false);
        if ($client->canSeeOrgTickets())
            $visibility = $visibility->union($basic->copy()->values_flat('ticket_id')->filter(array('user__org_id' => (int) $user->getOrgId())), false);
        return Ticket::objects()->filter(array('ticket_id__in' => $visibility))->order_by('-lastupdate');
    }

    /** scope "recent" = open tickets AND tickets closed within the archive window (default 30 days); scope "archive" = tickets closed longer ago. Keeps current work and old history apart. */
    static function listTickets($req) {
        list($user, $client) = self::identity($req);
        $scope = strtolower((string) ($req['scope'] ?? 'recent'));
        if (!in_array($scope, array('recent', 'archive'), true)) $scope = 'recent';
        $limit = max(1, min(self::LIST_MAX, (int) ($req['limit'] ?? 20)));
        $offset = max(0, min(5000, (int) ($req['offset'] ?? 0)));
        $words = array();
        foreach (preg_split('/\s+/u', trim((string) ($req['query'] ?? ''))) as $w) {
            $w = mb_strtolower(ltrim($w, '#'));
            if ($w !== '' && count($words) < 6) $words[] = mb_substr($w, 0, 60);
        }
        $waiting = !empty($req['waiting_on_me']);
        $cut = self::cutoff();
        $sets = $scope === 'archive'
            ? array(array('status__state' => 'closed', 'closed__lt' => $cut))
            : array(array('status__state' => 'open'), array('status__state' => 'closed', 'closed__gte' => $cut));
        $rows = array();
        foreach ($sets as $f) {
            $n = 0;
            foreach (self::visible($user, $client, $f)->limit(self::SEARCH_SCAN_MAX) as $t) {
                if (++$n > self::SEARCH_SCAN_MAX) break;
                $rows[] = array(strtotime(((string) $t->getEffectiveDate()) . ' UTC') ?: 0, $t);
            }
        }
        usort($rows, function ($a, $b) { return $b[0] <=> $a[0]; });                // most recently updated first
        $items = array();
        $skipped = 0;
        foreach ($rows as $r) {
            $s = self::summary($r[1]);
            if ($waiting && $s['waiting_on'] !== 'customer') continue;
            if ($words) {
                $hay = mb_strtolower($s['number'] . ' ' . $s['subject']);
                $all = true;
                foreach ($words as $w) if (mb_strpos($hay, $w) === false) { $all = false; break; }
                if (!$all) continue;
            }
            if ($skipped < $offset) { $skipped++; continue; }
            $items[] = $s;
            if (count($items) > $limit) break;
        }
        return array('scope' => $scope, 'archive_days' => self::archiveDays(), 'tickets' => array_slice($items, 0, $limit), 'has_more' => count($items) > $limit, 'offset' => $offset,
            'sees_organisation_tickets' => (bool) $client->canSeeOrgTickets(), 'searched_subject_and_number_only' => (bool) $words);
    }

    static function plain($entry) {
        $html = (string) $entry->getBody()->toHtml();
        $text = (string) Format::html2text($html, 10000, true);
        $text = trim(preg_replace("/\n{3,}/", "\n\n", str_replace("\r", '', $text)));
        return mcpc_bound_text($text);
    }

    static function getTicket($req) {
        list($user, $client) = self::identity($req);
        $t = self::ticketFor($req, $client);
        $out = self::summary($t);
        $entries = array();
        $truncated = false;
        $last_msg = $last_resp = $last_when = $last_from = null;
        $count = 0;
        foreach ($t->getClientThread()->order_by('id') as $e) {                 // types M (customer) and R (staff reply) only: never N (notes), never events
            if (!in_array($e->getType(), array('M', 'R'), true)) continue;
            if (++$count > self::THREAD_MAX) { $truncated = true; break; }
            $isStaff = $e->getType() === 'R';
            list($text, $cut) = self::plain($e);
            $atts = array();
            foreach ($e->getAttachments() as $a) {
                if (!empty($a->inline)) continue;
                $f = $a->getFile();
                $atts[] = array('id' => (int) $a->getId(), 'name' => (string) $a->getFilename(), 'size' => $f ? (int) $f->getSize() : null, 'type' => $f ? (string) $f->getType() : null);
            }
            $when = self::iso($e->getCreateDate());
            if ($isStaff) $last_resp = $when; else $last_msg = $when;
            $last_when = $when; $last_from = $isStaff ? 'staff' : 'customer';
            $entries[] = array('entry_id' => (int) $e->getId(), 'from' => $isStaff ? 'staff' : 'customer', 'name' => (string) $e->getName(), 'time' => $when,
                'text' => $text, 'text_truncated' => $cut, 'attachments' => $atts);
        }
        $out['last_customer_message'] = $last_msg;
        $out['last_staff_reply'] = $last_resp;
        $out['last_entry_from'] = $last_from;                                                       // who had the last word in the thread (the status alone does not say)
        if ($last_when && (!$out['last_updated'] || strcmp($last_when, $out['last_updated']) > 0))
            $out['last_updated'] = $last_when;                                                       // a staff reply may not move the ticket's own update time
        $out['entries'] = $entries;
        $out['entries_truncated'] = $truncated;
        return $out;
    }

    static function checkFiles($files) {
        $err = mcpc_check_files($files);
        if ($err) throw new McpCustomerError(400, 'bad_files', $err);
        $allowed = array_map('strtolower', (array) (self::$cfg['allowed_extensions'] ?? array('pdf', 'png', 'jpg', 'jpeg', 'gif', 'txt', 'csv', 'doc', 'docx', 'xls', 'xlsx', 'ppt', 'pptx', 'msg', 'eml', 'zip')));
        $out = array();
        foreach ((array) $files as $f) {
            $ext = strtolower(pathinfo($f['name'], PATHINFO_EXTENSION));
            if (!in_array($ext, $allowed, true))
                throw new McpCustomerError(400, 'bad_files', 'Files of type .' . $ext . ' are not accepted.');
            $out[] = array('name' => $f['name'], 'type' => (string) ($f['type'] ?? ''), 'data' => $f['data'], 'encoding' => 'base64');
        }
        return $out;
    }

    static function reply($req) {
        list($user, $client) = self::identity($req);
        $t = self::ticketFor($req, $client);
        if (self::locked($t))
            throw new McpCustomerError(409, 'locked', 'This ticket is closed and locked, so it cannot be replied to. Please open a new ticket.');
        if (self::archived($t))
            throw new McpCustomerError(409, 'archived', 'This ticket was closed more than ' . self::archiveDays() . ' days ago and is archived, so it cannot be replied to or reopened. Open a new ticket and mention ' . $t->getNumber() . ' in it.');
        list($text, $err) = mcpc_compose($req['message'] ?? '');
        if ($err) throw new McpCustomerError(400, 'bad_message', $err);
        $files = self::checkFiles($req['files'] ?? null);
        // The same customer posting the same text again within 5 minutes is a repeat, not a new message.
        $squash = function ($v) { return trim(preg_replace('/\s+/u', ' ', (string) $v)); };
        $norm = $squash($text);
        $since = time() - 300;
        $n = 0;
        foreach ($t->getClientThread()->order_by('-id') as $e) {
            if (++$n > 8) break;
            if ($e->getType() !== 'M' || (int) $e->getUserId() !== (int) $user->getId() || strtotime($e->getCreateDate() . ' UTC') < $since) continue;
            list($prev, ) = self::plain($e);
            if ($squash($prev) === $norm)
                throw new McpCustomerError(409, 'duplicate', 'The same message was posted a moment ago.');
        }
        $vars = array('userId' => $user->getId(), 'poster' => (string) $user->getName(), 'message' => new TextThreadEntryBody($text), 'source' => 'API');
        if ($files) $vars['attachments'] = $files;
        $msg = $t->postMessage($vars, 'API');                                  // staff alerts, last-updated and the reopen all happen here, as for a portal reply
        if (!$msg)
            throw new McpCustomerError(500, 'post_failed', 'The message could not be posted.');
        global $cfg;
        // The ORM keeps the ticket object it already holds, so read the status that is really stored now (a reply reopens the ticket; the held object still says what it was before).
        $sid = (int) db_result(db_query('SELECT status_id FROM ' . TICKET_TABLE . ' WHERE ticket_id = ' . (int) $t->getId()));
        $st = $sid ? TicketStatus::lookup($sid) : null;
        if ($st && $st->getState() === 'closed' && !self::locked($t)) {                  // belt and braces: whatever the status was, a reply leaves the ticket Open
            $t->setStatus($cfg->getDefaultTicketStatusId());
            $sid = (int) db_result(db_query('SELECT status_id FROM ' . TICKET_TABLE . ' WHERE ticket_id = ' . (int) $t->getId()));
            $st = $sid ? TicketStatus::lookup($sid) : null;
        }
        return array('ok' => true, 'entry_id' => (int) $msg->getId(), 'status' => $st ? $st->getName() : '', 'state' => $st ? $st->getState() : '', 'last_updated' => gmdate('Y-m-d\TH:i:s\Z'));
    }

    static function create($req) {
        list($user, $client) = self::identity($req);
        global $cfg;
        $subject = mcpc_subject($req['subject'] ?? '');
        if ($subject === null) throw new McpCustomerError(400, 'bad_subject', 'A subject of up to ' . MCPC_MAX_SUBJECT . ' characters is required.');
        $related = array();
        foreach ((array) ($req['related_tickets'] ?? array()) as $rn) {
            if (count($related) >= 5) break;
            $rn = ltrim((string) $rn, '#');
            if (!mcpc_valid_number($rn)) throw new McpCustomerError(400, 'bad_related', 'A related ticket number is not valid.');
            $rt = Ticket::lookupByNumber($rn);
            if (!$rt || !$rt->checkUserAccess($client)) throw new McpCustomerError(404, 'not_found', 'Related ticket ' . $rn . ' was not found.');
            $related[] = $rt->getNumber() . ($rt->isClosed() ? ' (closed)' : '');
        }
        list($text, $err) = mcpc_compose($req['message'] ?? '');
        if ($err) throw new McpCustomerError(400, 'bad_message', $err);
        if ($related)
            $text = substr($text, 0, -strlen("\n\n" . MCPC_FOOTER)) . "\n\nRelated earlier tickets: " . implode(', ', $related) . "\n\n" . MCPC_FOOTER;
        $files = self::checkFiles($req['files'] ?? null);
        $data = array('name' => (string) $user->getName(), 'email' => strtolower(trim((string) $req['email'])), 'subject' => $subject, 'message' => new TextThreadEntryBody($text),
            'source' => 'API', 'ip' => (string) ($_SERVER['REMOTE_ADDR'] ?? ''));
        if (!empty(self::$cfg['create_topic_id'])) $data['topicId'] = (int) self::$cfg['create_topic_id'];
        if (!empty(self::$cfg['create_dept_id'])) $data['deptId'] = (int) self::$cfg['create_dept_id'];
        if ($files) $data['attachments'] = $files;
        $errors = array();
        $t = Ticket::create($data, $errors, 'API', true, true);
        if (!$t || $errors)
            throw new McpCustomerError(500, 'create_failed', 'The ticket could not be created.');
        return array('ok' => true, 'number' => $t->getNumber(), 'subject' => (string) $t->getSubject(), 'status' => $t->getStatus() ? $t->getStatus()->getName() : '');
    }

    static function attachment($req) {
        list($user, $client) = self::identity($req);
        $t = self::ticketFor($req, $client);
        $id = (int) ($req['attachment_id'] ?? 0);
        foreach ($t->getClientThread() as $e) {                                  // only attachments of customer-visible entries of THIS ticket
            if (!in_array($e->getType(), array('M', 'R'), true)) continue;
            foreach ($e->getAttachments() as $a) {
                if ((int) $a->getId() !== $id || !empty($a->inline)) continue;
                $f = $a->getFile();
                if (!$f) break 2;
                if ((int) $f->getSize() > self::ATTACHMENT_MAX_BYTES)
                    throw new McpCustomerError(413, 'too_large', 'That file is larger than ' . (self::ATTACHMENT_MAX_BYTES / 1048576) . ' MB; download it from the ticket portal.');
                return array('name' => (string) $a->getFilename(), 'type' => (string) $f->getType(), 'size' => (int) $f->getSize(), 'data_base64' => base64_encode($f->getData()));
            }
        }
        throw new McpCustomerError(404, 'not_found', 'Attachment not found.');
    }

    /** No data: checks that every osTicket class/method this file relies on exists in this version, so a mismatch is found at deployment, not by a customer. */
    static function selftest() {
        $need = array('Ticket' => array('lookupByNumber', 'checkUserAccess', 'postMessage', 'getClientThread', 'getStatus', 'getStatusId', 'isClosed', 'setStatus', 'getNumber', 'getSubject', 'getCreateDate', 'getEffectiveDate', 'getName', 'getCloseDate', 'isClosed'),
            'User' => array('lookupByEmail', 'getOrgId', 'getOrganization', 'isPrimaryContact', 'canSeeOrgTickets', 'getName', 'getId'),
            'EndUser' => array('getId'), 'ThreadEntry' => array('getType', 'getBody', 'getName', 'getCreateDate', 'getAttachments', 'getUserId'),
            'Attachment' => array('getFilename', 'getFile', 'getId'), 'AttachmentFile' => array('getSize', 'getType', 'getData'), 'Format' => array('html2text'));
        $missing = array();
        foreach ($need as $cls => $methods) {
            if (!class_exists($cls)) { $missing[] = $cls; continue; }
            foreach ($methods as $m) if (!method_exists($cls, $m) && !in_array($m, array('getId'), true)) $missing[] = $cls . '::' . $m;
        }
        global $cfg;
        if (!method_exists($cfg, 'collaboratorTicketsVisibility')) $missing[] = 'Config::collaboratorTicketsVisibility';
        return array('ok' => !$missing, 'missing' => $missing, 'osticket' => defined('THIS_VERSION') ? THIS_VERSION : null, 'php' => PHP_VERSION);
    }
}

class McpCustomerError extends Exception {
    public $status;
    public $code_name;
    function __construct($status, $code_name, $message) {
        parent::__construct($message);
        $this->status = $status;
        $this->code_name = $code_name;
    }
}
