<?php
// Unit checks for lib/staffip.php pure functions (run: php /app/tests/staffip_unit.php)
require __DIR__ . '/../lib/staffip.php';
$fail = 0;
function t($name, $got, $exp) { global $fail; $ok = $got === $exp; if (!$ok) $fail++; echo ($ok ? 'PASS ' : 'FAIL ') . $name . ' got=' . var_export($got, true) . ($ok ? '' : ' exp=' . var_export($exp, true)) . "\n"; }
function ip($srv) { $_SERVER = $srv; return access_client_ip(); }
// normalize
t('norm v4', staff_ip_normalize(' 203.0.113.25 '), '203.0.113.25');
t('norm bad', staff_ip_normalize('300.1.1.1'), null);
t('norm hello', staff_ip_normalize('hello'), null);
t('norm cidr', staff_ip_normalize('203.0.113.0/29'), '203.0.113.0/29');
t('norm cidr host bits', staff_ip_normalize('203.0.113.5/29'), '203.0.113.0/29');
t('norm v6 cidr', staff_ip_normalize('2001:db8::5/64'), '2001:db8::/64');
t('norm /32', staff_ip_normalize('203.0.113.5/32'), '203.0.113.5');
t('norm /0', staff_ip_normalize('1.2.3.4/0'), null);
t('norm /33', staff_ip_normalize('1.2.3.4/33'), null);
t('norm v6', staff_ip_normalize('2001:DB8::0001'), '2001:db8::1');
t('norm mapped', staff_ip_normalize('::ffff:1.2.3.4'), '1.2.3.4');
// rule match
t('cidr in', ip_in_rule('203.0.113.7', '203.0.113.0/29'), true);
t('cidr out', ip_in_rule('203.0.113.8', '203.0.113.0/29'), false);
t('exact', ip_in_rule('198.51.100.7', '198.51.100.7'), true);
t('exact no', ip_in_rule('198.51.100.70', '198.51.100.7'), false);
t('v6 vs v4', ip_in_rule('2001:db8::1', '203.0.113.0/29'), false);
t('empty ip', ip_in_rule('', '203.0.113.25'), false);
t('/12 odd', ip_in_rule('172.20.1.1', '172.16.0.0/12'), true);
// client IP detection
t('direct public ignores XFF', ip(['REMOTE_ADDR' => '34.1.1.1', 'HTTP_X_FORWARDED_FOR' => '203.0.113.25', 'HTTP_CF_CONNECTING_IP' => '203.0.113.25']), '34.1.1.1');
t('direct cf uses CF hdr', ip(['REMOTE_ADDR' => '172.70.1.1', 'HTTP_CF_CONNECTING_IP' => '9.9.9.9']), '9.9.9.9');
t('proxy rightmost', ip(['REMOTE_ADDR' => '10.0.0.5', 'HTTP_X_FORWARDED_FOR' => '203.0.113.25, 34.170.12.145']), '34.170.12.145');
t('proxy spoof + cf + lb', ip(['REMOTE_ADDR' => '10.0.0.5', 'HTTP_X_FORWARDED_FOR' => '203.0.113.25, 34.170.12.145, 172.70.1.1, 35.191.0.1', 'HTTP_CF_CONNECTING_IP' => '34.170.12.145']), '34.170.12.145');
t('proxy garbage', ip(['REMOTE_ADDR' => '10.0.0.5', 'HTTP_X_FORWARDED_FOR' => '1.2.3.4, junk']), '');
t('no remote', ip([]), '');
echo $fail ? "$fail FAILED\n" : "ALL PASS\n";
