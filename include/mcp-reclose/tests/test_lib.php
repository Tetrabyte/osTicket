<?php
// php include/mcp-reclose/tests/test_lib.php   - pure tests of lib.php (no osTicket, no database). Prints PASS/FAIL lines; exit code 1 on any failure.
require __DIR__ . '/../lib.php';
$fails = 0;
function t($name, $ok) { global $fails; echo ($ok ? 'PASS  ' : 'FAIL  ') . $name . "\n"; if (!$ok) $fails++; }
$secret = str_repeat('s', 40); $body = '{"action":"reclose"}'; $now = 1800000000; $ts = (string) $now;
$sig = mcpr_sign($secret, $ts, $body);
t('a correct, fresh signature verifies', mcpr_verify($secret, $ts, $sig, $body, $now));
t('a changed body does not verify', !mcpr_verify($secret, $ts, $sig, $body . ' ', $now));
t('a stale timestamp (61 s) does not verify', !mcpr_verify($secret, $ts, $sig, $body, $now + 61));
t('a 59 s old timestamp verifies', mcpr_verify($secret, $ts, $sig, $body, $now + 59));
t('a short secret never verifies', !mcpr_verify('short', $ts, mcpr_sign('short', $ts, $body), $body, $now));
t('a malformed signature never verifies', !mcpr_verify($secret, $ts, 'ZZ', $body, $now) && !mcpr_verify($secret, $ts, null, $body, $now));
t('a malformed timestamp never verifies', !mcpr_verify($secret, 'abc', $sig, $body, $now));
t('ip allow-list is exact', mcpr_ip_allowed('1.2.3.4', array('1.2.3.4')) && !mcpr_ip_allowed('1.2.3.5', array('1.2.3.4')) && !mcpr_ip_allowed('', array('')));
t('ticket numbers: letters and digits only', mcpr_valid_number('T664589') && !mcpr_valid_number('T1; DROP') && !mcpr_valid_number('') && !mcpr_valid_number(123) && !mcpr_valid_number(str_repeat('A', 21)));
t('reply types: exactly three, normalised', mcpr_reply_type('thanks') === 'thanks' && mcpr_reply_type('auto_reply') === 'auto-reply' && mcpr_reply_type(' Reaction ') === 'reaction' && mcpr_reply_type('question') === null && mcpr_reply_type(null) === null);
$n = mcpr_compose_note('thanks');
t('the note is marker + the fixed sentence + a reason line, nothing else', $n === "[TETRABYTE-AUTOMATION:AUTO-RECLOSE]\nRe-closed by Tetrabyte automation: customer reply was acknowledgement only, no further action required.\nReason: reply type thanks.");
t('mcpr_int accepts non-negative whole numbers only', mcpr_int(0) === 0 && mcpr_int('12') === 12 && mcpr_int(-1) === null && mcpr_int('1.5') === null && mcpr_int('x') === null && mcpr_int(null) === null);
t('snapshot needs all three ids', mcpr_snapshot(array('staff_id' => 1, 'team_id' => 0, 'dept_id' => 1)) === array(1, 0, 1) && mcpr_snapshot(array('staff_id' => 1, 'team_id' => 0)) === null && mcpr_snapshot('x') === null && mcpr_snapshot(array('staff_id' => -1, 'team_id' => 0, 'dept_id' => 1)) === null);
t('same: equal triples match, any difference does not', mcpr_same(array(1, 0, 1), array('1', '0', '1')) && !mcpr_same(array(1, 0, 1), array(28, 0, 1)) && !mcpr_same(array(0, 1, 1), array(0, 0, 1)) && !mcpr_same(array(1, 0, 1), array(1, 0, 2)));
t('merged children are recognised, parents and plain tickets are not', mcpr_is_merged_child(5, 0) && mcpr_is_merged_child(null, 1) && !mcpr_is_merged_child(null, 16) && !mcpr_is_merged_child(null, 0) && !mcpr_is_merged_child(0, 17));
exit($fails ? 1 : 0);
