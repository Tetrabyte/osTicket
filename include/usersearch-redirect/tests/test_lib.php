<?php
// Unit tests for include/usersearch-redirect/lib.php (no osTicket, no database).  Run:  php -n include/usersearch-redirect/tests/test_lib.php
require __DIR__ . '/../lib.php';
$ok = 0; $bad = 0;
function t($n, $c, $info = '') { global $ok, $bad; echo ($c ? "ok   " : "FAIL ") . $n . (!$c && $info !== '' ? '  -> ' . $info : '') . "\n"; $c ? $ok++ : $bad++; }
$H = 'https://portal.remoteit.co.uk/home/index.php';
$go = function (array $get, $m = 'GET') { return usersearch_portal_target($get, $m); };

// the three addresses Ashley named
t('UserSearch.php?UserId=35 -> the portal contact page', $go(['UserId' => '35']) === $H . '?userid=35', (string) $go(['UserId' => '35']));
t('UserSearch.php?tel=02037587000 -> the portal phone search', $go(['tel' => '02037587000']) === $H . '?tel=02037587000', (string) $go(['tel' => '02037587000']));
t('UserSearch.php with nothing -> the portal home page', $go([]) === $H);

// the other ways the old page was reached
t('?keyword= -> the list of every ticket user it matches (the ticket page\'s button, Quick Ticket)', $go(['keyword' => 'james.w@student-cribs.com']) === $H . '?keyword=james.w%40student-cribs.com');
t('a keyword with spaces and odd characters is encoded', $go(['keyword' => 'Jo & "Bob" <b>']) === $H . '?keyword=Jo%20%26%20%22Bob%22%20%3Cb%3E');
t('a tel with spaces and a plus is encoded', $go(['tel' => '+44 20 3758 7000']) === $H . '?tel=%2B44%2020%203758%207000');
t('the old page\'s order: UserId beats keyword beats tel', $go(['UserId' => '5', 'keyword' => 'x', 'tel' => '1234']) === $H . '?userid=5' && $go(['keyword' => 'x', 'tel' => '1234']) === $H . '?keyword=x');
t('a lower-case userid works as well', $go(['userid' => '7']) === $H . '?userid=7');
t('an unrelated parameter is dropped', $go(['foo' => 'bar', 'UserId' => '35']) === $H . '?userid=35' && $go(['foo' => 'bar']) === $H);
t('an empty value is ignored (falls through to the next)', $go(['UserId' => '', 'tel' => '0203']) === $H . '?tel=0203' && $go(['keyword' => '   ']) === $H);

// safety: only a number or an encoded string reaches the address; the host is fixed
t('UserId is a number: junk after it is dropped', $go(['UserId' => '35&x=<script>']) === $H . '?userid=35');
t('a non-numeric, zero or negative UserId is ignored', $go(['UserId' => 'abc']) === $H && $go(['UserId' => '0']) === $H && $go(['UserId' => '-4']) === $H);
t('an array (UserId[]=1) is ignored, not an error', $go(['UserId' => ['1'], 'keyword' => ['a'], 'tel' => ['b']]) === $H);
t('a CR/LF in a value cannot start a new header', strpos((string) $go(['keyword' => "a\r\nSet-Cookie: x=1"]), "\r") === false && strpos((string) $go(['keyword' => "a\r\nSet-Cookie: x=1"]), "\n") === false);
t('a value that looks like a URL stays inside the query string (no open redirect)', strpos((string) $go(['keyword' => 'https://evil.example/']), $H . '?keyword=https%3A%2F%2Fevil.example%2F') === 0 && strpos((string) $go(['tel' => '//evil.example']), $H . '?tel=') === 0);
t('every target starts with the fixed portal address', array_reduce([['UserId' => '1'], ['tel' => 'x'], ['keyword' => 'y'], []], function ($c, $g) use ($go, $H) { return $c && strpos($go($g), $H) === 0; }, true));
t('very long values are cut (keyword 200, tel 40, id 10 digits)', strlen(rawurldecode(substr($go(['keyword' => str_repeat('a', 5000)]), strlen($H . '?keyword=')))) === 200 && strlen(rawurldecode(substr($go(['tel' => str_repeat('1', 500)]), strlen($H . '?tel=')))) === 40 && $go(['UserId' => '123456789012345']) === $H . '?userid=1234567890');

// when the old page must still run
t('a POST is not redirected (a form from a page that was already open still saves)', $go(['UserId' => '35'], 'POST') === null && $go([], 'post') === null);
t('GET and HEAD are redirected, in any letter case', $go(['UserId' => '35'], 'get') !== null && $go(['UserId' => '35'], 'HEAD') !== null);
t('another method (PUT, DELETE, OPTIONS) is left alone', $go([], 'PUT') === null && $go([], 'DELETE') === null && $go([], 'OPTIONS') === null);
t('?legacy=1 opens the old page', $go(['legacy' => '1', 'UserId' => '35']) === null && $go(['legacy' => '1']) === null);
t('?legacy=0, ?legacy= or legacy[]= does not', $go(['legacy' => '0', 'UserId' => '35']) !== null && $go(['legacy' => '']) !== null && $go(['legacy' => ['1']]) !== null);
echo "\n$ok passed, $bad failed\n"; exit($bad ? 1 : 0);
