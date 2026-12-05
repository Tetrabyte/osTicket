<?php
// Unit tests for include/mcp-customer/lib.php (no osTicket, no database).  Run:  php -n include/mcp-customer/tests/test_lib.php
// Test-only stand-ins for the mbstring functions when the CLI used for the tests does not have the extension (the real server has it).
if (!function_exists('mb_check_encoding')) { function mb_check_encoding($s, $e = 'UTF-8') { return preg_match('//u', $s) === 1; } }
if (!function_exists('mb_strlen')) { function mb_strlen($s, $e = null) { return preg_match_all('/./us', $s); } }
if (!function_exists('mb_substr')) { function mb_substr($s, $a, $l = null, $e = null) { preg_match_all('/./us', $s, $m); return implode('', array_slice($m[0], $a, $l)); } }
require __DIR__ . '/../lib.php';
$ok = 0; $bad = 0;
function t($n, $c) { global $ok, $bad; echo ($c ? "ok   " : "FAIL ") . $n . "\n"; $c ? $ok++ : $bad++; }
$secret = str_repeat('k', 40); $body = '{"action":"list","email":"a@b.co"}'; $now = 1800000000; $ts = (string) $now;
$sig = mcpc_sign($secret, $ts, $body);
t('valid signature accepted', mcpc_verify($secret, $ts, $sig, $body, $now));
t('body changed -> rejected', !mcpc_verify($secret, $ts, $sig, $body . ' ', $now));
t('identity changed in body -> rejected', !mcpc_verify($secret, $ts, $sig, str_replace('a@b.co', 'x@y.co', $body), $now));
t('wrong secret -> rejected', !mcpc_verify(str_repeat('z', 40), $ts, $sig, $body, $now));
t('61 seconds old -> rejected', !mcpc_verify($secret, $ts, $sig, $body, $now + 61));
t('60 seconds old -> accepted', mcpc_verify($secret, $ts, $sig, $body, $now + 60));
t('from the future -> rejected', !mcpc_verify($secret, $ts, $sig, $body, $now - 61));
t('timestamp altered -> rejected', !mcpc_verify($secret, (string) ($now + 1), $sig, $body, $now));
t('short secret -> rejected', !mcpc_verify('short', $ts, mcpc_sign('short', $ts, $body), $body, $now));
foreach (['', 'abc', str_repeat('G', 64), strtoupper($sig), substr($sig, 0, 63), $sig . '0'] as $badsig) t('malformed signature ' . json_encode(substr($badsig, 0, 12)), !mcpc_verify($secret, $ts, $badsig, $body, $now));
foreach (['', 'abc', '12', '-1700000000', '1.7e9', '17000000000000'] as $bts) t('malformed timestamp ' . json_encode($bts), !mcpc_verify($secret, $bts, mcpc_sign($secret, $bts, $body), $body, $now));
t('ip allowed', mcpc_ip_allowed('212.221.212.138', ['212.221.212.138']));
t('ip not on list', !mcpc_ip_allowed('1.2.3.4', ['212.221.212.138']));
t('empty ip refused', !mcpc_ip_allowed('', ['']));
// footer
list($m, $e) = mcpc_compose("Hello\nthere");
t('footer appended on its own line', $e === null && $m === "Hello\nthere\n\n[VIA MCP SERVER]");
list($m,) = mcpc_compose("Hi [VIA MCP SERVER] there [via mcp server] and [ VIA  MCP   SERVER ]");
t('typed markers removed, exactly one footer', substr_count(strtolower($m), 'via mcp server') === 1 && substr($m, -16) === '[VIA MCP SERVER]');
list($m,) = mcpc_compose("text\n\n[VIA MCP SERVER]\n\n");
t('caller-supplied footer is not doubled', substr_count($m, 'VIA MCP SERVER') === 1);
list($m, $e) = mcpc_compose("   \n\t ");
t('empty message refused', $m === null && $e !== null);
list($m, $e) = mcpc_compose('[VIA MCP SERVER]');
t('marker-only message refused', $m === null);
list($m, $e) = mcpc_compose(str_repeat('a', MCPC_MAX_BODY + 1));
t('over-long refused', $m === null && strpos($e, 'too long') !== false);
list($m, $e) = mcpc_compose(str_repeat('a', MCPC_MAX_BODY));
t('exactly at the limit accepted', $m !== null);
list($m,) = mcpc_compose("a\x00b\x07c\r\nd\re");
t('control characters dropped, newlines normalised', $m === "abc\nd\ne\n\n[VIA MCP SERVER]");
list($m,) = mcpc_compose("a\n\n\n\n\nb");
t('blank lines collapsed', strpos($m, "\n\n\n") === false);
list($m, $e) = mcpc_compose("bad \xff\xfe bytes");
t('invalid UTF-8 refused', $m === null);
list($m,) = mcpc_compose('<script>alert(1)</script> & "quotes"');
t('markup is kept as plain text (not interpreted here)', strpos($m, '<script>') !== false);
list($m,) = mcpc_compose("héllo wörld ✓ 日本語");
t('unicode preserved', strpos($m, '日本語') !== false);
t('subject trimmed and squashed', mcpc_subject("  Hello   \n world ") === 'Hello world');
t('subject marker removed', mcpc_subject('Help [VIA MCP SERVER]') === 'Help');
t('empty subject refused', mcpc_subject('  ') === null && mcpc_subject('[VIA MCP SERVER]') === null);
t('long subject refused', mcpc_subject(str_repeat('s', 201)) === null);
foreach (['T123456', 'T1', 'abc123'] as $n) t('ticket number ok ' . $n, mcpc_valid_number($n));
foreach (['', 'T12 34', 'T12;DROP', "T1\n", '../x', str_repeat('1', 21), 123456, null, ['T1']] as $n) t('ticket number refused ' . json_encode($n), !mcpc_valid_number($n));
t('email ok', mcpc_valid_email('James.Wragg@student-cribs.com'));
foreach (['', 'x', 'a@', "a@b.co\r\nBcc: z@z.z", 'a b@c.co', str_repeat('a', 250) . '@b.co', null] as $e2) t('email refused ' . json_encode(is_string($e2) ? substr($e2, 0, 20) : $e2), !mcpc_valid_email($e2));
list($tx, $cut) = mcpc_bound_text(str_repeat('x', 50), 100);
t('bound text short untouched', $tx === str_repeat('x', 50) && $cut === false);
list($tx, $cut) = mcpc_bound_text(str_repeat('x', 150), 100);
t('bound text cut and flagged', strlen($tx) === 100 && $cut === true);
$f = fn ($name, $raw = 'hello') => ['name' => $name, 'data' => base64_encode($raw)];
t('files: none ok', mcpc_check_files(null) === null && mcpc_check_files([]) === null);
t('files: one ok', mcpc_check_files([$f('a.pdf')]) === null);
t('files: too many', mcpc_check_files([$f('a.pdf'), $f('b.pdf'), $f('c.pdf'), $f('d.pdf')]) !== null);
foreach (['../x.pdf', 'a/b.pdf', 'a\\b.pdf', '.htaccess', '', "a\0.pdf", str_repeat('n', 201) . '.pdf'] as $nm) t('files: bad name ' . json_encode(substr($nm, 0, 12)), mcpc_check_files([$f($nm)]) !== null);
t('files: bad base64', mcpc_check_files([['name' => 'a.pdf', 'data' => '***']]) !== null);
t('files: empty data', mcpc_check_files([$f('a.pdf', '')]) !== null);
t('files: missing key', mcpc_check_files([['name' => 'a.pdf']]) !== null);
t('files: total size cap', mcpc_check_files([$f('a.pdf', str_repeat('x', 6000000)), $f('b.pdf', str_repeat('x', 6000000))]) !== null);
t('files: not an array', mcpc_check_files('nope') !== null);
echo "\n$ok passed, $bad failed\n"; exit($bad ? 1 : 0);
