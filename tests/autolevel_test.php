<?php
// php tests/autolevel_test.php
// Auto vs Manual from config 'service' and, when that is ambiguous, $GE bit 5.
require_once __DIR__ . '/../evse_v5.php';
$f = 0; function ck($n, $ok){ global $f; if (!$ok) $f++; echo ($ok ? 'PASS ' : 'FAIL ') . $n . "\n"; }

ck('GE flags from a normal $GE payload', evse_ge_flags_hex('12 8000') === '8000');
ck('GE flags from an L2 Auto payload', evse_ge_flags_hex('16 8001') === '8001');
ck('GE flags from an L2 Manual payload', evse_ge_flags_hex('48 8021') === '8021');
ck('GE flags reject a non-reply', evse_ge_flags_hex('Error') === null);
ck('GE flags reject a one-token reply', evse_ge_flags_hex('12') === null);
ck('GE flags reject a non-string', evse_ge_flags_hex(null) === null);

// seqid8-style: config.service is the setting (0=Auto)
ck('service 0 is Auto without $GE', evse_service_autolevel(0) === 'Auto');
ck('service "0" is Auto without $GE', evse_service_autolevel('0') === 'Auto');
ck('service 1 without $GE is Manual', evse_service_autolevel(1) === 'Manual');
ck('service 2 without $GE is Manual', evse_service_autolevel(2) === 'Manual');
ck('missing service without $GE is Manual', evse_service_autolevel(null) === 'Manual');

// local_pr1395 / 3R 120v: service is the live level (1), $GE bit 5 clear = Auto
ck('3R 120v: service 1 + GE 8000 is Auto', evse_service_autolevel(1, '8000') === 'Auto');
ck('Manual L1: service 1 + GE 8020 is Manual', evse_service_autolevel(1, '8020') === 'Manual');
ck('Auto L2: service 2 + GE 8001 is Auto', evse_service_autolevel(2, '8001') === 'Auto');
ck('Manual L2: service 2 + GE 8021 is Manual', evse_service_autolevel(2, '8021') === 'Manual');
ck('service 0 wins over a Manual $GE', evse_service_autolevel(0, '8021') === 'Auto');
ck('missing service + GE 8000 is Auto', evse_service_autolevel(null, '8000') === 'Auto');

// dialog selected option: Auto uses A, Manual uses the live level (not !empty)
$unit = file_get_contents(__DIR__ . '/../unit.php');
ck('dialog selects Auto only when autolevel is Auto',
	strpos($unit, '((($e[\'autolevel\'] ?? \'\') === \'Auto\') ? \'A\' : (string)$e[\'level\'])') !== false);
ck('dialog no longer uses !empty(autolevel)',
	strpos($unit, '!empty($e[\'autolevel\']) ? \'A\'') === false);

echo $f ? "$f failed\n" : "ok\n"; exit($f ? 1 : 0);
