<?php
/*
 * Tetrabyte Portal staff door (2026-12) - pure helper functions (NO osTicket classes, NO database), so they can be unit-tested with a plain PHP CLI.
 * Used by api/portal-staff.php. See that file for what the endpoint does and the rules it enforces.
 */

const PSD_MAX_REQUEST = 262144;        // bytes of request body for every action except ticket_create (notes are small)
const PSD_MAX_REQUEST_TICKET = 24000000;   // ticket_create may carry attachments (base64) and pasted images
const PSD_TICKET_FILES_MAX = 10;        // attachments per ticket
const PSD_TICKET_FILES_TOTAL = 15728640;   // bytes: attachments + pictures inside the details, all together
const PSD_DENIED_EXT = ['php', 'php3', 'php4', 'php5', 'php7', 'phtml', 'phar', 'pht', 'htaccess', 'htpasswd', 'cgi', 'pl', 'asp', 'aspx', 'jsp'];   // never accepted, whatever the ticket system's own list says
const PSD_TARGETS = ['user', 'org'];
const PSD_FIELDS = ['phone', 'notes'];
const PSD_NOTE_TYPES = ['u', 'c'];     // u = user note, c = company (organisation) note, as in the osTicket `notes` table
const PSD_ACTIONS_READ = ['selftest', 'card', 'note_list', 'ticket_form'];
const PSD_ACTIONS_WRITE = ['contact_update', 'note_add', 'note_edit', 'note_expire', 'user_create', 'ticket_create'];
const PSD_TICKET_SUBJECT_MAX = 255;     // the ticket form's own subject field may set a lower limit (the door reads it from osTicket)
const PSD_TICKET_MESSAGE_MAX = 20000;   // characters of plain text in the first message
const PSD_TICKET_HTML_MAX = 100000;     // characters of HTML in the first message (the portal's rich-text editor)
const PSD_TICKET_FORMATS = ['text', 'html'];
const PSD_TICKET_NOTE_MAX = 20000;     // characters of plain text in the internal note posted after the ticket is created (2026-12-17)
const PSD_FILES_TARGETS = ['ticket', 'note'];   // where attachments go: the ticket's first message (default, the old behaviour) or the internal note
const PSD_TICKET_CCS_MAX = 20;          // extra collaborators chosen by the staff member (the organisation's automatic ones are added by osTicket itself)
const PSD_TICKET_NOTICES = ['all', 'user', 'none'];   // osTicket's own "Ticket Notice" values: Alert All / Alert to User / Do Not Send Alert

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


/**
 * Plain text -> the small HTML body osTicket's rich-text message field holds: paragraphs split on a blank line, single line breaks kept, and every character shown as typed.
 * The text is escaped TWICE on purpose: osTicket's Format::safe_html() first decodes &lt; &gt; &amp; once (so escaped markup could not hide from its cleaner) and then purifies,
 * which would turn a typed "<john@example.com>" into a tag and drop it. After that single decode the stored body holds the ordinary one-level escapes and the text displays literally.
 */
function psd_text_to_html($text) {
    $text = trim(str_replace(["\r\n", "\r"], "\n", (string) $text));
    if ($text === '') {
        return '';
    }
    $out = [];
    foreach (preg_split("/\n{2,}/", $text) as $para) {
        $esc = htmlspecialchars(htmlspecialchars($para, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
        $out[] = '<p>' . str_replace("\n", '<br />', $esc) . '</p>';
    }
    return implode('', $out);
}

/** Valid UTF-8 text without control characters (new lines and tabs kept only when $multiline), or null. Length is in characters. */
function psd_clean_text($v, $max, $multiline) {
    if (!is_string($v) || !preg_match('//u', $v)) {
        return null;
    }
    $v = str_replace(["\r\n", "\r"], "\n", $v);
    $v = $multiline ? preg_replace('/[^\P{C}\n\t]/u', '', $v) : preg_replace('/\s+/u', ' ', preg_replace('/[^\P{C}\s]/u', '', $v));
    $v = trim($v);
    return (preg_match_all('/./us', $v) <= $max) ? $v : null;
}

/** The visible text of an HTML fragment (tags removed, entities decoded, non-breaking spaces as spaces), trimmed: '' means "nothing was written". */
function psd_html_text($html) {
    $t = html_entity_decode(strip_tags(str_replace(['<br>', '<br/>', '<br />'], ' ', (string) $html)), ENT_QUOTES | ENT_HTML5, 'UTF-8');
    return trim(preg_replace('/[\s\x{00A0}]+/u', ' ', $t));
}

/**
 * The HTML a rich-text editor produced, made ready for osTicket's message field: valid UTF-8, control characters removed, at most $max characters. osTicket then cleans it with its
 * own HTML purifier (as it does for its own editor), so scripts, event handlers and unknown tags never reach the thread. ONE thing is done here: Format::safe_html() decodes &lt; and &gt;
 * once before purifying, which would turn a typed "<john@example.com>" (the editor writes it as &lt;john@example.com&gt;) into a tag and drop it; those two entities are written one level
 * deeper (&amp;lt; / &amp;gt;) so that single decode leaves the typed text intact. Real tags are untouched. Returns the html or null (bad text, too long).
 */
function psd_clean_html($v, $max = PSD_TICKET_HTML_MAX, &$inlineBytes = null) {
    $inlineBytes = 0;
    if (!is_string($v)) {
        return null;
    }
    // Pictures pasted or inserted in the editor arrive as data:image URIs: the text around them is what is counted and cleaned; osTicket itself extracts, checks and stores them.
    $uris = [];
    $v = preg_replace_callback('~data:image/(?:png|jpe?g|gif|webp);base64,[A-Za-z0-9+/]+={0,2}~i', function ($m) use (&$uris, &$inlineBytes) {
        $inlineBytes += (int) ((strlen($m[0]) - strpos($m[0], ',') - 1) * 3 / 4);
        $uris[] = $m[0];
        return '@@PSDIMG' . (count($uris) - 1) . '@@';
    }, $v);
    if (!is_string($v) || !preg_match('//u', $v)) {
        return null;
    }
    $v = str_replace(["\r\n", "\r"], "\n", $v);
    $v = preg_replace('/[^\P{C}\n\t]/u', '', $v);
    $v = trim($v);
    if (preg_match_all('/./us', $v) > $max) {
        return null;
    }
    $v = str_replace(['&lt;', '&gt;'], ['&amp;lt;', '&amp;gt;'], $v);
    return preg_replace_callback('/@@PSDIMG(\d+)@@/', function ($m) use ($uris) { return $uris[(int) $m[1]] ?? ''; }, $v);
}

/** A name safe to store: no path, no control characters, at most 120 characters, never empty. */
function psd_clean_filename($n) {
    $n = is_string($n) ? $n : '';
    $n = preg_match('//u', $n) ? $n : '';
    $n = preg_replace('~[\x00-\x1f\x7f\\\\/:*?"<>|]+~u', '_', $n);
    $n = trim($n, " .\t");
    if (mb_strlen($n) > 120) {
        $ext = pathinfo($n, PATHINFO_EXTENSION);
        $n = mb_substr(pathinfo($n, PATHINFO_FILENAME), 0, 110) . ($ext !== '' ? '.' . mb_substr($ext, 0, 8) : '');
    }
    return $n === '' ? 'file' : $n;
}

/** Is this file name's extension allowed? $allowed is osTicket's "allowed file types" setting (".doc, .pdf, .png" or "*" or empty = any). */
function psd_ext_allowed($name, $allowed) {
    $ext = strtolower(pathinfo((string) $name, PATHINFO_EXTENSION));
    if ($ext === '' || in_array($ext, PSD_DENIED_EXT, true)) {
        return false;
    }
    if (preg_match('/\.(php\d*|phtml|phar|pht)(\.|$)/i', (string) $name)) {
        return false;                                   // double extensions such as evil.php.png
    }
    $allowed = strtolower(trim((string) $allowed));
    if ($allowed === '' || $allowed === '*' || $allowed === '.*') {
        return true;
    }
    foreach (preg_split('/[\s,;]+/', $allowed) as $a) {
        if ($a !== '' && ltrim($a, '.*') === $ext) {
            return true;
        }
    }
    return false;
}

/**
 * The attachments of a new ticket, checked: [list of {name, data (raw bytes), type}, null] or [null, message]. $raw = list of {name, data (base64)}; $maxFile = osTicket's own per-file limit in bytes (0 = none),
 * $allowed = its allowed-file-types setting, $inlineBytes = size of pictures already inside the details (they share the total).
 */
function psd_ticket_files($raw, $maxFile, $allowed, $inlineBytes = 0) {
    if ($raw === null || $raw === []) {
        return [[], null];
    }
    if (!is_array($raw) || count($raw) > PSD_TICKET_FILES_MAX) {
        return [null, 'At most ' . PSD_TICKET_FILES_MAX . ' files can be attached.'];
    }
    $out = [];
    $total = (int) $inlineBytes;
    foreach ($raw as $f) {
        if (!is_array($f) || !isset($f['name'], $f['data']) || !is_string($f['name']) || !is_string($f['data'])) {
            return [null, 'An attachment is not valid.'];
        }
        $name = psd_clean_filename($f['name']);
        $data = base64_decode($f['data'], true);
        if ($data === false || $data === '') {
            return [null, 'The attachment "' . $name . '" is empty or damaged.'];
        }
        if (!psd_ext_allowed($name, $allowed)) {
            return [null, 'Files of that type cannot be attached: "' . $name . '".'];
        }
        if ($maxFile > 0 && strlen($data) > $maxFile) {
            return [null, 'The attachment "' . $name . '" is larger than the ' . round($maxFile / 1048576, 1) . ' MB limit.'];
        }
        $total += strlen($data);
        if ($total > PSD_TICKET_FILES_TOTAL) {
            return [null, 'The attachments and pictures are over the ' . round(PSD_TICKET_FILES_TOTAL / 1048576) . ' MB total limit.'];
        }
        $type = 'application/octet-stream';
        if (function_exists('finfo_buffer') && ($fi = finfo_open(FILEINFO_MIME_TYPE))) {
            $t = finfo_buffer($fi, $data);
            finfo_close($fi);
            if (is_string($t) && preg_match('~^[a-z0-9.+-]+/[a-z0-9.+-]+$~i', $t)) {
                $type = strtolower($t);
            }
        }
        $out[] = ['name' => $name, 'data' => $data, 'type' => $type];
    }
    return [$out, null];
}

/**
 * What a new ticket from the portal's modal needs, checked: [clean array, null] or [null, message]. The clean array holds user_id, topic_id, status_id, subject, message (plain text; for html the text it holds), message_format (text|html), message_html, ccs (unique ids, never the owner, at most PSD_TICKET_CCS_MAX) and notice (all|user|none, default all = osTicket's "Alert All"). Source, assignment and everything else are
 * fixed by the door, not by the caller.
 */
function psd_ticket_create_post(array $r, $subjectMax = PSD_TICKET_SUBJECT_MAX, $maxFile = 0, $allowedTypes = '*') {
    $subjectMax = max(10, min(PSD_TICKET_SUBJECT_MAX, (int) $subjectMax));
    $user = psd_id($r['user_id'] ?? null);
    $topic = psd_id($r['topic_id'] ?? null);
    $status = psd_id($r['status_id'] ?? null);
    if ($user === null) {
        return [null, 'The ticket needs a ticket user.'];
    }
    if ($topic === null) {
        return [null, 'Choose a help topic.'];
    }
    if ($status === null) {
        return [null, 'Choose a ticket status.'];
    }
    $subject = psd_clean_text($r['subject'] ?? null, $subjectMax, false);
    if ($subject === null || $subject === '') {
        return [null, 'A subject is required (up to ' . $subjectMax . ' characters).'];
    }
    $format = $r['message_format'] ?? 'text';
    if (!is_string($format) || !in_array($format, PSD_TICKET_FORMATS, true)) {
        return [null, 'The details format is not valid.'];
    }
    if ($format === 'html') {
        $inline = 0;
        $html = psd_clean_html($r['message'] ?? null, PSD_TICKET_HTML_MAX, $inline);
        if ($html === null || (psd_html_text(preg_replace('~data:image/[a-z+.-]+;base64,[A-Za-z0-9+/=]+~i', '', $html)) === '' && $inline === 0)) {
            return [null, 'The details are required (up to ' . PSD_TICKET_HTML_MAX . ' characters).'];
        }
        $message = psd_html_text($html);                      // the plain text of it (for the log and for callers that want a preview)
        $messageHtml = $html;
    } else {
        $inline = 0;
        $message = psd_clean_text($r['message'] ?? null, PSD_TICKET_MESSAGE_MAX, true);
        if ($message === null || $message === '') {
            return [null, 'The details are required (up to ' . PSD_TICKET_MESSAGE_MAX . ' characters).'];
        }
        $messageHtml = psd_text_to_html($message);
    }
    $ccs = [];
    $raw = $r['ccs'] ?? [];
    if (!is_array($raw)) {
        return [null, 'The CC list is not valid.'];
    }
    foreach ($raw as $c) {
        $id = psd_id($c);
        if ($id === null) {
            return [null, 'The CC list is not valid.'];
        }
        if ($id !== $user && !in_array($id, $ccs, true)) {
            $ccs[] = $id;
        }
    }
    if (count($ccs) > PSD_TICKET_CCS_MAX) {
        return [null, 'At most ' . PSD_TICKET_CCS_MAX . ' extra users can be copied in.'];
    }
    // The internal note (plain text, optional) and where the attached files go ("ticket" = the first message, the old behaviour; "note" = the internal note: with no note text it is a basic note called Attachments).
    $note = '';
    $rawNote = $r['internal_note'] ?? null;
    if ($rawNote !== null && $rawNote !== '') {
        $note = psd_clean_text($rawNote, PSD_TICKET_NOTE_MAX, true);
        if ($note === null) {
            return [null, 'The internal note is not valid (up to ' . PSD_TICKET_NOTE_MAX . ' characters of text).'];
        }
    }
    $target = $r['files_target'] ?? 'ticket';
    if (!is_string($target) || !in_array($target, PSD_FILES_TARGETS, true)) {
        return [null, 'The attachment target is not valid.'];
    }
    list($files, $ferr) = psd_ticket_files($r['files'] ?? null, (int) $maxFile, $allowedTypes, $inline);
    if ($files === null) {
        return [null, $ferr];
    }
    if ($inline > PSD_TICKET_FILES_TOTAL) {
        return [null, 'The pictures in the details are over the ' . round(PSD_TICKET_FILES_TOTAL / 1048576) . ' MB total limit.'];
    }
    $notice = $r['notice'] ?? 'all';
    if (!is_string($notice) || !in_array($notice, PSD_TICKET_NOTICES, true)) {
        return [null, 'The ticket notice is not valid.'];
    }
    return [['user_id' => $user, 'topic_id' => $topic, 'status_id' => $status, 'subject' => $subject, 'message' => $message, 'message_format' => $format, 'message_html' => $messageHtml, 'ccs' => $ccs, 'notice' => $notice, 'files' => $target === 'ticket' ? $files : [], 'note' => $note, 'note_html' => $note === '' ? '' : psd_text_to_html($note), 'files_target' => $target, 'note_files' => $target === 'note' ? $files : []], null];
}

/** The help topic the form starts on: the one named "Request Support" if it is offered, else osTicket's own default if offered, else the first. $topics = [id => name]. */
function psd_default_topic(array $topics, $configDefaultId) {
    foreach ($topics as $id => $name) {
        if (strcasecmp(trim(preg_replace('/\s+/', ' ', (string) $name)), 'Request Support') === 0) {
            return (int) $id;
        }
    }
    if (isset($topics[(int) $configDefaultId])) {
        return (int) $configDefaultId;
    }
    foreach ($topics as $id => $name) {
        return (int) $id;
    }
    return 0;
}

/** One collaborator the organisation adds by itself, as the portal receives it. */
function psd_collab_row($id, $name, $email, $primary) {
    return ['id' => (int) $id, 'name' => (string) $name, 'email' => (string) $email, 'primary' => (bool) $primary];
}
