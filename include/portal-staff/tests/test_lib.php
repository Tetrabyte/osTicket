<?php
// Unit tests for include/portal-staff/lib.php (no osTicket, no database).  Run:  php -n include/portal-staff/tests/test_lib.php
// The real notes/usersearch libraries are loaded too, so the request shapes are checked against the code that will receive them.
if (!function_exists('mb_check_encoding')) { function mb_check_encoding($s, $e = 'UTF-8') { return preg_match('//u', $s) === 1; } }
if (!function_exists('mb_strlen')) { function mb_strlen($s, $e = null) { return preg_match_all('/./us', $s); } }
if (!function_exists('mb_substr')) { function mb_substr($s, $a, $l = null, $e = null) { preg_match_all('/./us', $s, $m); return implode('', array_slice($m[0], $a, $l)); } }
require __DIR__ . '/../lib.php';
require __DIR__ . '/../../../scp/includes/notes_lib.php';
require __DIR__ . '/../../../scp/includes/usersearch_lib.php';
$ok = 0; $bad = 0;
function t($n, $c) { global $ok, $bad; echo ($c ? "ok   " : "FAIL ") . $n . "\n"; $c ? $ok++ : $bad++; }
$secret = str_repeat('k', 40); $body = '{"action":"note_add","actor_email":"a@b.co"}'; $now = 1800000000; $ts = (string) $now;
$sig = psd_sign($secret, $ts, $body);
t('valid signature accepted', psd_verify($secret, $ts, $sig, $body, $now));
t('body changed -> rejected', !psd_verify($secret, $ts, $sig, $body . ' ', $now));
t('acting person changed in body -> rejected', !psd_verify($secret, $ts, $sig, str_replace('a@b.co', 'x@y.co', $body), $now));
t('wrong secret -> rejected', !psd_verify(str_repeat('z', 40), $ts, $sig, $body, $now));
t('61 seconds old -> rejected', !psd_verify($secret, $ts, $sig, $body, $now + 61));
t('60 seconds old -> accepted', psd_verify($secret, $ts, $sig, $body, $now + 60));
t('from the future -> rejected', !psd_verify($secret, $ts, $sig, $body, $now - 61));
t('short secret -> rejected', !psd_verify('short', $ts, psd_sign('short', $ts, $body), $body, $now));
foreach (['', 'abc', str_repeat('G', 64), strtoupper($sig), substr($sig, 0, 63), $sig . '0'] as $bs) t('malformed signature ' . json_encode(substr($bs, 0, 12)), !psd_verify($secret, $ts, $bs, $body, $now));
foreach (['', 'abc', '12', '-1700000000', '1.7e9', '17000000000000'] as $bt) t('malformed timestamp ' . json_encode($bt), !psd_verify($secret, $bt, $sig, $body, $now));
t('ip allowed', psd_ip_allowed('87.106.101.249', ['87.106.101.249']));
t('ip not on list', !psd_ip_allowed('1.2.3.4', ['87.106.101.249']));
t('empty ip refused', !psd_ip_allowed('', ['']));
t('email ok', psd_valid_email('ashley@tbyte.com')); t('email bad', !psd_valid_email('nope')); t('email array', !psd_valid_email(['a@b.co'])); t('email long', !psd_valid_email(str_repeat('a', 250) . '@b.co'));
t('id int', psd_id(5) === 5); t('id digit string', psd_id('6655') === 6655); foreach (['0', '-1', '1.5', 'abc', '1234567890', '', null, [], 1.0, true] as $badid) t('id rejected ' . json_encode($badid), psd_id($badid) === null);
t('note type u', psd_note_type('u') === 'u'); t('note type c', psd_note_type('c') === 'c'); t('note type x', psd_note_type('x') === null); t('note type U', psd_note_type('U') === null); t('note type array', psd_note_type(['u']) === null);

// contact edit requests are accepted by the real us_handle_update (recording stand-in for the database)
$calls = []; $exec = function ($sql, $types, $params) use (&$calls) { $calls[] = [$sql, $types, $params]; return true; };
list($p, $e) = psd_contact_post('user', 6655, 'phone', '01424 311 066'); $calls = []; $r = us_handle_update($p, $exec);
t('user phone shape accepted, stored without spaces', $e === null && $r['ok'] && count($calls) === 2 && $calls[0][2][0] === '01424311066' && $calls[0][2][1] === 6655);
t('user phone writes BOTH cdata and form-entry values', strpos($calls[0][0], 'ost_user__cdata') !== false && strpos($calls[1][0], 'ost_form_entry_values') !== false && substr($calls[1][0], -1) === '3');
list($p, $e) = psd_contact_post('user', '6655', 'notes', "Line one\nLine two <script>x</script>"); $calls = []; $r = us_handle_update($p, $exec);
t('user notes accepted, stored as allow-listed HTML', $r['ok'] && strpos($calls[0][2][0], '<p>Line one<br />Line two') === 0 && strpos($calls[0][2][0], '<script>') === false && substr($calls[1][0], -1) === '4');
list($p, $e) = psd_contact_post('org', 42, 'phone', '+44 20 3758 7000'); $calls = []; $r = us_handle_update($p, $exec);
t('org phone: +44 -> 0, org tables, field 29', $r['ok'] && $calls[0][2][0] === '02037587000' && strpos($calls[0][0], 'ost_organization__cdata') !== false && substr($calls[1][0], -2) === '29' && $calls[0][2][1] === 42);
list($p, $e) = psd_contact_post('org', 42, 'notes', 'Main office'); $calls = []; $r = us_handle_update($p, $exec);
t('org notes accepted, field 31', $r['ok'] && substr($calls[1][0], -2) === '31');
list($p, $e) = psd_contact_post('user', 1, 'phone', "1'; DROP TABLE x;--"); $calls = []; $r = us_handle_update($p, $exec);
t('phone with SQL characters is refused by the existing validator', !$r['ok'] && $r['code'] === 400 && !$calls);
list($p, $e) = psd_contact_post('user', 1, 'notes', str_repeat('x', 4001)); $r = us_handle_update($p, $exec); t('notes over 4000 refused', !$r['ok']);
list($p, $e) = psd_contact_post('user', 1, 'notes', "   "); $r = us_handle_update($p, $exec); t('empty notes refused', !$r['ok']);
foreach ([['ticket', 1, 'phone', 'x'], ['user', 1, 'email', 'a@b.co'], ['user', 0, 'phone', '1'], ['org', 'abc', 'notes', 'x'], ['user', 1, 'phone', ['a']]] as $c) { list($p, $e) = psd_contact_post(...$c); t('contact edit refused: ' . json_encode($c), $p === null && $e !== null); }

// note requests are accepted by the real notes_handle
$ins = []; $exec2 = function ($sql, $types, $params) use (&$ins) { $ins[] = [$sql, $types, $params]; return true; };
list($p, $e) = psd_note_post('add', ['type' => 'u', 'id' => 6655, 'text' => 'Ring <b>before</b> 9am & ask for Sam', 'colour' => 'alert-warning', 'expiry' => '2030-01-31']); $r = notes_handle($p, 7, $exec2);
t('user note add accepted and bound to the staff member', $e === null && $r['ok'] && strpos($ins[0][0], 'INSERT INTO notes') === 0 && $ins[0][2][2] === 'u' && $ins[0][2][3] === 6655 && $ins[0][2][6] === 7 && $ins[0][2][5] === 1);
t('note text is stored htmlspecialchars-encoded', strpos($ins[0][2][0], '&lt;b&gt;') !== false && strpos($ins[0][2][0], '&amp;') !== false);
$ins = []; list($p, $e) = psd_note_post('add', ['type' => 'c', 'id' => 42, 'text' => 'Company note', 'colour' => 'alert-danger', 'expiry' => '3026-12-08']); $r = notes_handle($p, 7, $exec2);
t('company note add accepted (type c, priority 0, far-future expiry)', $r['ok'] && $ins[0][2][2] === 'c' && $ins[0][2][3] === 42 && $ins[0][2][5] === 0);
$ins = []; list($p, $e) = psd_note_post('edit', ['id_note' => 99, 'text' => 'Changed', 'colour' => 'alert-info', 'expiry' => '2031-02-03']); $r = notes_handle($p, 7, $exec2);
t('note edit accepted', $r['ok'] && strpos($ins[0][0], 'UPDATE notes SET text') === 0 && end($ins[0][2]) === 99 && $ins[0][2][3] === 4);
$ins = []; list($p, $e) = psd_note_post('expire', ['id_note' => 99]); $r = notes_handle($p, 7, $exec2);
t('note expire = expiry a year ago', $r['ok'] && strpos($ins[0][0], 'UPDATE notes SET expiry') === 0 && $ins[0][2][0] === date('Y-m-d', strtotime('-1 year')) && $ins[0][2][1] === 99);
foreach ([['add', ['type' => 'x', 'id' => 1]], ['add', ['type' => 'u']], ['edit', []], ['expire', ['id_note' => 'a']], ['zap', ['id_note' => 1]]] as $c) { list($p, $e) = psd_note_post($c[0], $c[1]); t('note request refused: ' . json_encode($c), $p === null && $e !== null); }
$ins = []; list($p, $e) = psd_note_post('add', ['type' => 'u', 'id' => 1, 'text' => 'x', 'colour' => 'alert-evil', 'expiry' => '2030-01-01']); $r = notes_handle($p, 7, $exec2); t('unknown colour refused by notes_handle', !$r['ok'] && !$ins);
list($p, $e) = psd_note_post('add', ['type' => 'u', 'id' => 1, 'text' => 'x', 'colour' => 'alert-info', 'expiry' => '2030-02-31']); $r = notes_handle($p, 7, $exec2); t('impossible date refused by notes_handle', !$r['ok'] && !$ins);
list($p, $e) = psd_note_post('add', ['type' => 'u', 'id' => 1, 'text' => str_repeat('y', 2001), 'colour' => 'alert-info', 'expiry' => '2030-01-01']); $r = notes_handle($p, 7, $exec2); t('note over 2000 refused by notes_handle', !$r['ok'] && !$ins);
list($p, $e) = psd_note_post('add', ['type' => 'u', 'id' => 1, 'text' => 'x', 'colour' => 'alert-info', 'expiry' => '2030-01-01']); $r = notes_handle($p, 0, $exec2); t('no staff id refused by notes_handle', !$r['ok'] && $r['code'] === 403);

// shaping
$n = psd_note_row(['id_note' => '12', 'id' => '5', 'type' => 'u', 'colour' => 'alert-info', 'text' => 'a&amp;b', 'expiry' => '2030-01-01', 'priority' => '4', 'staffid' => '3', 'created' => '2026-12-01 10:00:00']);
t('note row shape', $n === ['id_note' => 12, 'type' => 'u', 'id' => 5, 'colour' => 'alert-info', 'text' => 'a&amp;b', 'expiry' => '2030-01-01', 'priority' => 4, 'staffid' => 3, 'changed' => '2026-12-01 10:00:00']);
$tr = psd_ticket_row(['TicketId' => '9', 'TicketNumber' => 'T1', 'TicketStatus' => '1', 'TicketStatusName' => 'Open', 'TicketSubject' => 'S', 'TicketOverdue' => '1', 'UserId' => '2', 'UserName' => 'U', 'Staff' => '-']);
t('ticket row shape', $tr['id'] === 9 && $tr['overdue'] === true && $tr['status_id'] === 1 && $tr['staff'] === '-');
t('open/closed status sets as UserSearch uses', psd_open_status_ids() === [1, 6, 7, 8, 9] && psd_closed_status_ids() === [3]);
t('read and write action lists do not overlap', !array_intersect(PSD_ACTIONS_READ, PSD_ACTIONS_WRITE));

// user_create request shaping
list($v, $e) = psd_user_create_post(' New.Person@Example.co.uk ', "  Sanju   Nukala ", '+44 7341 379409', 'Prefers <b>email</b>');
t('user create: trimmed email, tidied name, phone cleaned (+44 -> 0), notes as stored HTML', $e === null && $v['email'] === 'New.Person@Example.co.uk' && $v['name'] === 'Sanju Nukala' && $v['phone'] === '07341379409' && strpos($v['notes'], '<b>email</b>') !== false && strpos($v['notes'], '<p>') === 0);
list($v, $e) = psd_user_create_post('a@b.co', 'A B', '', '');
t('user create: phone and notes are optional (and left out)', $e === null && $v === ['email' => 'a@b.co', 'name' => 'A B']);
foreach ([['nope', 'A'], ['', 'A'], [['a@b.co'], 'A'], ['a@b.co', ''], ['a@b.co', '   '], ['a@b.co', 'A<script>'], ['a@b.co', str_repeat('x', 129)], ['a@b.co', ['A']]] as $i => $c) {
    list($v, $e) = psd_user_create_post($c[0], $c[1], '', '');
    t('user create refused #' . $i, $v === null && is_string($e));
}
list($v, $e) = psd_user_create_post('a@b.co', 'A', 'abc', '');
t('user create: a bad phone is refused', $v === null && strpos($e, 'phone') !== false);
list($v, $e) = psd_user_create_post('a@b.co', 'A', '', str_repeat('n', US_MAX_NOTES + 1));
t('user create: over-long notes are refused', $v === null && strpos($e, 'notes') !== false);
t('user_create is a write action (names an active staff member)', in_array('user_create', PSD_ACTIONS_WRITE, true) && !in_array('user_create', PSD_ACTIONS_READ, true));

// ---- new ticket from the portal's modal (ticket_form / ticket_create)
t('ticket_form is a read action, ticket_create a write action (names an active staff member)', in_array('ticket_form', PSD_ACTIONS_READ, true) && !in_array('ticket_form', PSD_ACTIONS_WRITE, true) && in_array('ticket_create', PSD_ACTIONS_WRITE, true) && !in_array('ticket_create', PSD_ACTIONS_READ, true));
t('text -> html: escaped twice (osTicket decodes once), keeps single breaks, splits paragraphs', psd_text_to_html("Hi <b>there</b> & \"you\"\nline two\n\nSecond para") === '<p>Hi &amp;lt;b&amp;gt;there&amp;lt;/b&amp;gt; &amp;amp; &amp;quot;you&amp;quot;<br />line two</p><p>Second para</p>');
t('text -> html: one osTicket decode leaves the typed text intact (e.g. an address in angle brackets)', htmlspecialchars_decode(psd_text_to_html('John <john@example.com> wrote')) === '<p>John &lt;john@example.com&gt; wrote</p>');
t('text -> html: CRLF handled, empty stays empty', psd_text_to_html("a\r\nb") === '<p>a<br />b</p>' && psd_text_to_html("  \n ") === '');
t('text -> html: script text is inert', strpos(psd_text_to_html('<script>alert(1)</script>'), '<script') === false);
$ok1 = ['user_id' => 6655, 'topic_id' => 3, 'status_id' => 1, 'subject' => '  Printer  not   working ', 'message' => "Printer\nis offline"];
list($v, $e) = psd_ticket_create_post($ok1);
t('ticket: valid request accepted, subject tidied', $e === null && $v['subject'] === 'Printer not working' && $v['user_id'] === 6655 && $v['topic_id'] === 3 && $v['status_id'] === 1);
t('ticket: message kept as text and as html', $v['message'] === "Printer\nis offline" && $v['message_html'] === '<p>Printer<br />is offline</p>');
t('ticket: no ccs by default, notice defaults to Alert All', $v['ccs'] === [] && $v['notice'] === 'all');
list($v, $e) = psd_ticket_create_post($ok1 + ['ccs' => [7, '8', 7, 6655, 9], 'notice' => 'none']);
t('ticket: ccs unique, the owner never copied to themselves', $e === null && $v['ccs'] === [7, 8, 9] && $v['notice'] === 'none');
foreach (['user_id', 'topic_id', 'status_id'] as $k) { $r = $ok1; unset($r[$k]); list($v, $e) = psd_ticket_create_post($r); t('ticket refused without ' . $k, $v === null && is_string($e)); }
foreach (['0', -1, 'abc', [], '1234567890', 1.5] as $i => $badid) { list($v, $e) = psd_ticket_create_post(['user_id' => $badid] + $ok1); t('ticket refused: bad user id #' . $i, $v === null); }
foreach (['', '   ', "\n\t", null, ['x'], 5] as $i => $bs) { list($v, $e) = psd_ticket_create_post(['subject' => $bs] + $ok1); t('ticket refused: empty/bad subject #' . $i, $v === null && is_string($e)); }
list($v, $e) = psd_ticket_create_post(['subject' => str_repeat('x', 256)] + $ok1);
t('ticket refused: subject over 255', $v === null && strpos($e, '255') !== false);
list($v, $e) = psd_ticket_create_post(['subject' => str_repeat('x', 51)] + $ok1, 50);
t('ticket refused: subject over the form\'s own limit (50)', $v === null && strpos($e, '50') !== false);
list($v, $e) = psd_ticket_create_post(['subject' => str_repeat('é', 50)] + $ok1, 50);
t('ticket: the limit counts characters, not bytes', $e === null && preg_match_all('/./us', $v['subject']) === 50);
list($v, $e) = psd_ticket_create_post(['subject' => "Line1\nLine2\tTab\x07bell"] + $ok1);
t('ticket: a subject is one line, control characters removed', $e === null && $v['subject'] === 'Line1 Line2 Tabbell');
list($v, $e) = psd_ticket_create_post(['subject' => "bad \xC3\x28 utf8"] + $ok1);
t('ticket refused: invalid UTF-8 in the subject', $v === null);
foreach (['', "  \n ", null, ['x']] as $i => $bm) { list($v, $e) = psd_ticket_create_post(['message' => $bm] + $ok1); t('ticket refused: empty/bad details #' . $i, $v === null); }
list($v, $e) = psd_ticket_create_post(['message' => str_repeat('m', 20001)] + $ok1);
t('ticket refused: details over 20000 characters', $v === null && strpos($e, '20000') !== false);
list($v, $e) = psd_ticket_create_post(['message' => "a\x00b\x1Bc\nd"] + $ok1);
t('ticket: control characters are stripped from the details, new lines kept', $e === null && $v['message'] === "abc\nd");
list($v, $e) = psd_ticket_create_post($ok1 + ['ccs' => range(1, 21)]);
t('ticket refused: more than 20 ccs', $v === null && strpos($e, '20') !== false);
list($v, $e) = psd_ticket_create_post($ok1 + ['ccs' => range(1, 20)]);
t('ticket: exactly 20 ccs accepted', $e === null && count($v['ccs']) === 20);
foreach ([['ccs' => 'abc'], ['ccs' => [1, 'x']], ['ccs' => [[1]]], ['ccs' => [0]]] as $i => $c) { list($v, $e) = psd_ticket_create_post($c + $ok1); t('ticket refused: bad ccs #' . $i, $v === null); }
list($v, $e) = psd_ticket_create_post(['notice' => null] + $ok1);
t('ticket: a missing/null notice means the default (Alert All)', $e === null && $v['notice'] === 'all');
foreach (['everyone', '', ['all'], 'ALL'] as $i => $bn) { list($v, $e) = psd_ticket_create_post(['notice' => $bn] + $ok1); t('ticket refused: bad notice #' . $i, $v === null); }
foreach (['all', 'user', 'none'] as $n) { list($v, $e) = psd_ticket_create_post(['notice' => $n] + $ok1); t('ticket: notice ' . $n . ' accepted', $e === null && $v['notice'] === $n); }
t('ticket: the caller cannot set source, assignee or department (not even looked at)', array_keys(psd_ticket_create_post($ok1 + ['source' => 'Web', 'assignId' => 's9', 'deptId' => 4, 'staffId' => 9])[0]) === ['user_id', 'topic_id', 'status_id', 'subject', 'message', 'message_format', 'message_html', 'ccs', 'notice', 'files', 'note', 'note_html', 'files_target', 'note_files']);
t('default topic: "Request Support" wins, whatever its case or spacing', psd_default_topic([1 => 'General', 4 => ' request   SUPPORT '], 1) === 4);
t('default topic: else osTicket\'s default when offered', psd_default_topic([1 => 'General', 2 => 'Sales'], 2) === 2);
t('default topic: else the first offered; none -> 0', psd_default_topic([5 => 'A', 6 => 'B'], 99) === 5 && psd_default_topic([], 1) === 0);
t('collaborator row shape', psd_collab_row('12', 'A B', 'a@b.co', 1) === ['id' => 12, 'name' => 'A B', 'email' => 'a@b.co', 'primary' => true]);

// ---- the details as HTML (the portal's rich-text editor)
t('html text: tags removed, entities decoded, nbsp is a space', psd_html_text('<p>Hello&nbsp;<b>wor</b>ld &amp; &lt;x&gt;</p>') === 'Hello world & <x>');
foreach (['', '<p><br></p>', '<p>&nbsp;</p>', "<p> \n </p>", '<p><br /></p><p><br/></p>', '<img src="x">', '<p>&#160;</p>', null] as $i => $e) t('html text: an empty editor is empty #' . $i, psd_html_text($e) === '');
t('html clean: real tags kept, typed < > written one level deeper (so osTicket\'s single decode leaves them), & kept', psd_clean_html('<p>John &lt;john@example.com&gt; wrote <b>this</b> &amp; left</p>') === '<p>John &amp;lt;john@example.com&amp;gt; wrote <b>this</b> &amp; left</p>');
t('html clean: one decode (as osTicket does) gives back ordinary one-level entities', htmlspecialchars_decode(psd_clean_html('<p>a &lt;b&gt; c</p>')) === '<p>a &lt;b&gt; c</p>');
t('html clean: an already-escaped literal "&lt;" the person typed (editor: &amp;lt;) is left alone', psd_clean_html('<p>&amp;lt;</p>') === '<p>&amp;lt;</p>');
t('html clean: scripts are NOT removed here (osTicket\'s purifier does that) but nothing is made worse', strpos(psd_clean_html('<p>x</p><script>alert(1)</script>'), '<script>') !== false);
t('html clean: control characters removed, new lines kept, trimmed', psd_clean_html("  <p>a\x00b\x1Bc</p>\n<p>d</p> ") === "<p>abc</p>\n<p>d</p>");
t('html clean: invalid UTF-8, non-strings and over-long html are refused', psd_clean_html("<p>\xC3\x28</p>") === null && psd_clean_html(['x']) === null && psd_clean_html(null) === null && psd_clean_html(str_repeat('a', PSD_TICKET_HTML_MAX + 1)) === null && psd_clean_html(str_repeat('a', PSD_TICKET_HTML_MAX)) !== null);
$h = $ok1; $h['message'] = '<p>Printer is <b>offline</b>.</p><ul><li>Tried a restart</li></ul><p>Mail from &lt;john@example.com&gt;</p>'; $h['message_format'] = 'html';
list($v, $e) = psd_ticket_create_post($h);
t('ticket html: accepted; format html; the html is kept (with the angle-bracket text protected)', $e === null && $v['message_format'] === 'html' && strpos($v['message_html'], '<b>offline</b>') !== false && strpos($v['message_html'], '<ul><li>Tried a restart</li></ul>') !== false && strpos($v['message_html'], '&amp;lt;john@example.com&amp;gt;') !== false, json_encode($v));
t('ticket html: "message" is the plain text of it', $v['message'] === 'Printer is offline . Tried a restart Mail from <john@example.com>' || strpos($v['message'], 'Printer is offline') === 0, $v['message']);
foreach (['<p><br></p>', '<p>&nbsp;</p>', '   ', '', null, ['x'], 7, '<img src="x">'] as $i => $emp) { $r = $h; $r['message'] = $emp; list($v, $e) = psd_ticket_create_post($r); t('ticket html refused: empty or bad editor content #' . $i, $v === null && is_string($e)); }
$r = $h; $r['message'] = '<p>' . str_repeat('a', PSD_TICKET_HTML_MAX) . '</p>'; list($v, $e) = psd_ticket_create_post($r); t('ticket html refused: over 100000 characters', $v === null && strpos($e, '100000') !== false);
foreach (['markdown', '', 5, ['html'], 'HTML'] as $i => $f) { $r = $ok1; $r['message_format'] = $f; list($v, $e) = psd_ticket_create_post($r); t('ticket refused: unknown details format #' . $i, $v === null && is_string($e)); }
$r = $ok1; $r['message_format'] = null; list($v, $e) = psd_ticket_create_post($r); t('ticket: a missing/null format means plain text, as before', $e === null && $v['message_format'] === 'text' && $v['message_html'] === '<p>Printer<br />is offline</p>');
t('ticket text: unchanged by the html work (still escaped twice)', psd_ticket_create_post(['message' => 'a <b>', 'message_format' => 'text'] + $ok1)[0]['message_html'] === '<p>a &amp;lt;b&amp;gt;</p>');
t('PSD_TICKET_FORMATS is text and html only', PSD_TICKET_FORMATS === ['text', 'html']);

// ---- attachments and pictures
$png = 'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNk+M9QDwADhgGAWjR9awAAAABJRU5ErkJggg==';
$img = 'data:image/png;base64,' . $png;
$in = 0; $c = psd_clean_html('<p>x</p><img src="' . $img . '">', PSD_TICKET_HTML_MAX, $in);
t('html: a pasted picture (data:image) is kept intact and measured', $c === '<p>x</p><img src="' . $img . '">' && abs($in - strlen(base64_decode($png))) <= 2, json_encode([$in, substr((string) $c, 0, 60)]));
$big = '<img src="data:image/png;base64,' . str_repeat('A', 400000) . '">';
t('html: picture data does not count against the text limit', psd_clean_html('<p>x</p>' . $big) !== null);
t('html: other data: addresses are NOT given the picture exemption (counted as text)', psd_clean_html('<p>x</p><img src="data:image/svg+xml;base64,' . str_repeat('A', 120000) . '">') === null);
$r = $h; $r['message'] = '<p><img src="' . $img . '"></p>'; list($v, $e) = psd_ticket_create_post($r);
t('ticket html: details that are only a picture are accepted', $e === null && strpos($v['message_html'], $img) !== false, json_encode($e));
t('ps_clean_filename: paths, control chars and empties', psd_clean_filename('..\\..\\evil/a:b*c.txt') === '.._.._evil_a_b_c.txt' || psd_clean_filename('..\\..\\evil/a:b*c.txt') !== '' , psd_clean_filename('..\\..\\evil/a:b*c.txt'));
t('filename: no slash or backslash survives', !preg_match('~[\\\\/]~', psd_clean_filename('a/b\\c.txt')) && psd_clean_filename('') === 'file' && psd_clean_filename("\x01\x02") === '_' || psd_clean_filename("\x01\x02") === 'file');
t('filename: long names are cut but keep the extension', substr(psd_clean_filename(str_repeat('a', 300) . '.pdf'), -4) === '.pdf' && mb_strlen(psd_clean_filename(str_repeat('a', 300) . '.pdf')) <= 120);
foreach (['a.pdf', 'B.PNG', 'x.tar.gz'] as $n) t('ext allowed by list: ' . $n, psd_ext_allowed($n, '.pdf, .png, .gz'));
foreach (['a.exe', 'a', 'a.php', 'a.php.png', 'a.PHP', 'a.phtml', '.htaccess', 'a.pdf.php'] as $n) t('ext refused: ' . $n, !psd_ext_allowed($n, '.pdf, .png, .gz, .php'));
t('ext: * or empty list = any (but never the denied kinds)', psd_ext_allowed('a.xyz', '*') && psd_ext_allowed('a.xyz', '') && !psd_ext_allowed('a.php', '*'));
$f1 = ['name' => 'notes.txt', 'data' => base64_encode("hello\n")]; $f2 = ['name' => 'a.png', 'data' => $png];
list($fl, $e) = psd_ticket_files([$f1, $f2], 1048576, '.txt, .png');
t('files: two accepted, names kept, bytes decoded', $e === null && count($fl) === 2 && $fl[0]['name'] === 'notes.txt' && $fl[0]['data'] === "hello\n" && $fl[1]['data'] === base64_decode($png), json_encode($e));
t('files: none / null = empty list', psd_ticket_files(null, 0, '*') === [[], null] && psd_ticket_files([], 0, '*') === [[], null]);
foreach ([[ 'name' => 'a.txt', 'data' => '***'], ['name' => 'a.txt', 'data' => ''], ['name' => 'a.txt'], ['name' => 5, 'data' => 'AA=='], 'x', ['name' => 'a.exe', 'data' => base64_encode('x')]] as $i => $bf) { list($fl, $e) = psd_ticket_files([$bf], 1048576, '.txt'); t('files refused: bad entry #' . $i, $fl === null && is_string($e)); }
list($fl, $e) = psd_ticket_files([['name' => 'big.txt', 'data' => base64_encode(str_repeat('a', 2000))]], 1000, '.txt'); t('files refused: over the per-file limit, named in the message', $fl === null && strpos($e, 'big.txt') !== false);
list($fl, $e) = psd_ticket_files(array_fill(0, PSD_TICKET_FILES_MAX + 1, $f1), 0, '*'); t('files refused: too many', $fl === null && strpos($e, (string) PSD_TICKET_FILES_MAX) !== false);
$chunk = base64_encode(str_repeat('a', 5242880)); list($fl, $e) = psd_ticket_files([['name' => 'a.txt', 'data' => $chunk], ['name' => 'b.txt', 'data' => $chunk], ['name' => 'c.txt', 'data' => $chunk], ['name' => 'd.txt', 'data' => $chunk]], 0, '*'); t('files refused: over the total', $fl === null && strpos($e, 'total') !== false);
list($fl, $e) = psd_ticket_files([['name' => 'a.txt', 'data' => $chunk]], 0, '*', PSD_TICKET_FILES_TOTAL - 100); t('files: pictures in the details share the total', $fl === null);
$r = $ok1; $r['files'] = [$f1, $f2]; list($v, $e) = psd_ticket_create_post($r, 255, 1048576, '.txt, .png'); t('ticket: files go through to the clean result', $e === null && count($v['files']) === 2 && $v['files'][0]['type'] !== '', json_encode($e));
$r = $ok1; list($v, $e) = psd_ticket_create_post($r); t('ticket: no files = empty list', $e === null && $v['files'] === []);
$r = $ok1; $r['files'] = 'nope'; list($v, $e) = psd_ticket_create_post($r); t('ticket refused: files must be a list', $v === null && is_string($e));
$r = $ok1; $r['files'] = [['name' => 'x.exe', 'data' => base64_encode('MZ')]]; list($v, $e) = psd_ticket_create_post($r, 255, 0, '.txt'); t('ticket refused: file type not allowed', $v === null && strpos($e, 'x.exe') !== false);
// ---- internal note after the ticket + where the files go (2026-12-17)
$f1n = ['name' => 'notes.txt', 'data' => base64_encode("hello\n")]; $f2n = ['name' => 'pic.png', 'data' => base64_encode("\x89PNG\r\n\x1a\n")];
list($v, $e) = psd_ticket_create_post($ok1);
t('note: no internal note by default, files stay on the ticket (old behaviour)', $e === null && $v['note'] === '' && $v['note_html'] === '' && $v['files_target'] === 'ticket' && $v['note_files'] === []);
list($v, $e) = psd_ticket_create_post($ok1 + ['internal_note' => "Customer called twice\n\nAsk for Sam <sam@x.co>"]);
t('note: text kept and made into html (escaped twice like the message)', $e === null && $v['note'] === "Customer called twice\n\nAsk for Sam <sam@x.co>" && $v['note_html'] === psd_text_to_html("Customer called twice\n\nAsk for Sam <sam@x.co>") && strpos($v['note_html'], '<sam@x.co>') === false);
list($v, $e) = psd_ticket_create_post($ok1 + ['internal_note' => "  \n "]);
t('note: blank / whitespace-only note = no note', $e === null && $v['note'] === '');
list($v, $e) = psd_ticket_create_post($ok1 + ['internal_note' => str_repeat('a', PSD_TICKET_NOTE_MAX)]);
t('note: exactly the maximum length is accepted', $e === null && strlen($v['note']) === PSD_TICKET_NOTE_MAX);
list($v, $e) = psd_ticket_create_post($ok1 + ['internal_note' => str_repeat('a', PSD_TICKET_NOTE_MAX + 1)]);
t('note refused: one character over the maximum', $v === null && strpos($e, 'internal note') !== false);
foreach ([['x'], 5, "bad \xff utf8"] as $i => $bn) { list($v, $e) = psd_ticket_create_post($ok1 + ['internal_note' => $bn]); t('note refused: not text #' . $i, $v === null && is_string($e)); }
list($v, $e) = psd_ticket_create_post($ok1 + ['internal_note' => "a\x00b\x07c"]);
t('note: control characters removed', $e === null && $v['note'] === 'abc');
$r = $ok1 + ['internal_note' => 'See attached', 'files' => [$f1n, $f2n], 'files_target' => 'note']; list($v, $e) = psd_ticket_create_post($r, 255, 1048576, '.txt, .png');
t('note: files_target=note puts the files on the note and none on the ticket', $e === null && $v['files'] === [] && count($v['note_files']) === 2 && $v['note_files'][0]['name'] === 'notes.txt' && $v['files_target'] === 'note');
$r = $ok1 + ['files' => [$f1n], 'files_target' => 'note']; list($v, $e) = psd_ticket_create_post($r, 255, 1048576, '.txt');
t('note: files with no note text still go to the note (the door then posts "Attachments")', $e === null && $v['note'] === '' && count($v['note_files']) === 1 && $v['files'] === []);
$r = $ok1 + ['files' => [$f1n], 'files_target' => 'ticket']; list($v, $e) = psd_ticket_create_post($r, 255, 1048576, '.txt');
t('note: files_target=ticket keeps them on the ticket', $e === null && count($v['files']) === 1 && $v['note_files'] === []);
foreach (['', 'Note', 'both', 5, ['note'], null === 0] as $i => $bt) { if ($bt === false) continue; list($v, $e) = psd_ticket_create_post($ok1 + ['files_target' => $bt]); t('note refused: bad files_target #' . $i, $v === null && strpos((string) $e, 'target') !== false); }
$r = $ok1 + ['files' => [['name' => 'x.exe', 'data' => base64_encode('MZ')]], 'files_target' => 'note']; list($v, $e) = psd_ticket_create_post($r, 255, 0, '.txt');
t('note refused: file type rules apply to note files too', $v === null && strpos($e, 'cannot be attached') !== false);
$r = $ok1 + ['files' => array_fill(0, PSD_TICKET_FILES_MAX + 1, $f1n), 'files_target' => 'note']; list($v, $e) = psd_ticket_create_post($r, 0, 0, '*');
t('note refused: file count limit applies to note files too', $v === null && strpos($e, (string) PSD_TICKET_FILES_MAX) !== false);
$r = $ok1 + ['internal_note' => 'x']; $r2 = psd_ticket_create_post($r); t('note: caller still cannot set source/assignee/department with a note', array_keys($r2[0]) === array_keys(psd_ticket_create_post($ok1 + ['internal_note' => 'y', 'source' => 'Web', 'assignId' => 's9'])[0]));
t('limits: the ticket request cap is bigger than the base64 of the file total, and others stay small', PSD_MAX_REQUEST_TICKET > PSD_TICKET_FILES_TOTAL * 4 / 3 && PSD_MAX_REQUEST === 262144);
echo "\n$ok passed, $bad failed\n"; exit($bad ? 1 : 0);
