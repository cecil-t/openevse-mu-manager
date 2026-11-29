<?php
// php tests/widget_feed_test.php - the home-screen widget feed and card (widget/feed.php, widget/card.php, widget_lib.php).
// 1) the numbers (synthetic heartbeat), 2) the real feed over HTTP on an empty copy of the app with a throwaway key
// and synthetic units: key checks, https only, GET only, no cookie / redirect, nothing private in the answer,
// 3) the HTML card page (same key, options, size cap, validators), 4) Settings: make a key, show the address again later, turn it off. No real data, no live database.
$f = 0; function ck($n, $ok){ global $f; if (!$ok) $f++; echo ($ok ? 'PASS ' : 'FAIL ') . $n . "\n"; }
$php = PHP_BINARY; $app = dirname(__DIR__);

/* ---------- 1) the numbers ---------- */
require_once $app . '/widget_lib.php';
$now = time();
$units = array(
	array('id' => 1, 'name' => 'Home: Bay 1', 'loadgroupid' => 1, 'volts_override' => null, 'voltmeter' => null),
	array('id' => 2, 'name' => 'Home: Bay 2 120v', 'loadgroupid' => null, 'volts_override' => null, 'voltmeter' => null),
	array('id' => 3, 'name' => 'Home: Bay 3 (NACS)', 'loadgroupid' => 1, 'volts_override' => null, 'voltmeter' => null),
	array('id' => 4, 'name' => 'Home: Bay 4', 'loadgroupid' => 1, 'volts_override' => null, 'voltmeter' => null),
);
$ust = array(1 => array('level' => 2, 'volts' => 240), 2 => array('level' => 1, 'volts' => 120), 3 => array('level' => 2, 'volts' => 240), 4 => array('level' => 2, 'volts' => 240));
$e = function($id, $state, $plugged, $amps, $o = array()) use ($now){ return $o + array('id' => $id, 'name' => 'x', 'ok' => true, 'state' => $state, 'plugged' => $plugged, 'amps' => $amps, 'last_ok' => $now - 2, 'mqtt_seen' => $now - 2); };
$hb = function($grouped, $mon, $age = 3) use ($now){ return array('time' => $now - $age, 'mode' => 'live', 'groups' => array(array('id' => 1, 'name' => 'G', 'units' => $grouped)), 'monitor' => $mon); };

$d = oev_widget_build($units, $hb(array($e(1, 3, true, 46.3), $e(3, 254, false, 0), $e(4, 2, true, 0)), array($e(2, 1, false, 0, array('mqtt_seen' => $now - 99999)))), $ust);
ck('ok and not stale', $d['ok'] === true && $d['stale'] === false && $d['age_s'] <= 5);
ck('charging unit shows kW (46.3 A x 240 V)', $d['u']['u1']['status'] === 'charging' && $d['u']['u1']['display'] === '11.1' && $d['u']['u1']['kw'] === 11.1);
ck('sleeping unit is idle and uses the dashboard Sleeping pill', $d['u']['u3']['status'] === 'idle' && $d['u']['u3']['display'] === '-' && $d['u']['u3']['pill'] === 'Sleeping' && $d['u']['u3']['pill_cls'] === 's254');
ck('charging, not-charging and ready units use the dashboard pills', $d['u']['u1']['pill'] === 'Charging' && $d['u']['u1']['pill_cls'] === 's3' && $d['u']['u4']['pill'] === 'Not Charging' && $d['u']['u4']['pill_cls'] === 's2' && $d['u']['u2']['pill'] === 'Ready' && $d['u']['u2']['pill_cls'] === 's1');
ck('plugged but not charging shows the plug', $d['u']['u4']['status'] === 'plugged' && $d['u']['u4']['display'] === "\u{1F50C}");
ck('unit with old MQTT but fresh HTTP read is not unknown (monitor)', $d['u']['u2']['status'] === 'idle');
ck('labels are the exact MU Manager unit names', $d['u']['u2']['label'] === 'Home: Bay 2 120v' && $d['u']['u3']['label'] === 'Home: Bay 3 (NACS)' && $d['u']['u3']['label'] === $d['u']['u3']['name']);
ck('summary: 1 charging + plugged', $d['summary'] === "1 charging, 11.1 kW \u{00B7} 1 plugged in");
ck('counts', $d['charging'] === 1 && $d['plugged_idle'] === 1 && $d['unknown'] === 0 && $d['kw'] === 11.1);
ck('units list keeps the order given, keyed copy by id', count($d['units']) === 4 && $d['units'][1]['id'] === 2 && isset($d['u']['u4']));
ck('evse_state_text covers every dashboard status', evse_state_text(0) === 'Starting' && evse_state_text(1) === 'Ready' && evse_state_text(2) === 'Not Charging' && evse_state_text(3) === 'Charging' && evse_state_text(4) === 'Error: Vent Required' && evse_state_text(5) === 'Error: Diode Check' && evse_state_text(6) === 'Error: GFCI Fault' && evse_state_text(7) === 'Error: Earth Ground' && evse_state_text(8) === 'Error: Stuck Relay' && evse_state_text(9) === 'Error: GFCI Test Failed' && evse_state_text(10) === 'Error: Over Temperature' && evse_state_text(11) === 'Error: Over Current' && evse_state_text(254) === 'Sleeping' && evse_state_text(255) === 'Disabled' && evse_state_text(99) === 'Error');
$pR = evse_lb_pill(array('state' => 1, 'plugged' => false)); $pN = evse_lb_pill(array('state' => 2, 'plugged' => true)); $pC = evse_lb_pill(array('state' => 3, 'plugged' => true)); $pS = evse_lb_pill(array('state' => 254)); $pD = evse_lb_pill(array('state' => 255)); $pP = evse_lb_pill(array('state' => 254, 'lb_paused' => true)); $pE = evse_lb_pill(array('state' => 6)); $pX = evse_lb_pill(array('state' => null)); $p0 = evse_lb_pill(array('state' => 0));
ck('evse_lb_pill matches the dashboard words and colour classes', $pR['pill'] === 'Ready' && $pR['pill_cls'] === 's1' && $pN['pill'] === 'Not Charging' && $pN['pill_cls'] === 's2' && $pN['plugged'] === true && $pC['pill'] === 'Charging' && $pC['charging'] === true && $pC['pill_cls'] === 's3' && $pS['pill'] === 'Sleeping' && $pS['pill_cls'] === 's254' && $pD['pill'] === 'Disabled' && $pD['pill_cls'] === 's255' && $pP['pill'] === 'Paused' && $pP['paused'] === true && $pP['pill_cls'] === 's254' && $pE['pill'] === 'Error: GFCI Fault' && $pE['pill_cls'] === 'serr' && $pX['pill'] === 'Connection Error' && $pX['pill_cls'] === 'serr' && $pX['code'] === -1 && $p0['pill'] === 'Starting' && $p0['pill_cls'] === 'serr');

$d = oev_widget_build($units, $hb(array($e(1, 1, false, 0), $e(3, 1, false, 0), $e(4, 1, false, 0)), array($e(2, 1, false, 0))), $ust);
ck('summary: none charging', $d['summary'] === 'No vehicles charging' && $d['charging'] === 0);

$d = oev_widget_build($units, $hb(array($e(1, 3, true, 20), $e(3, 3, true, 30), $e(4, 1, false, 0)), array($e(2, 3, true, 12))), $ust);
ck('120 V unit: 12 A is 1.4 kW, not 2.9', $d['u']['u2']['kw'] === 1.4 && $d['u']['u2']['display'] === '1.4');
ck('summary: 3 charging, total kW', $d['summary'] === '3 charging, 13.4 kW' && abs($d['kw'] - (20 * 240 + 30 * 240 + 12 * 120) / 1000) < 0.06);

$d = oev_widget_build($units, $hb(array($e(1, 3, true, 0.5)), array()), $ust);
ck('a charging state still reports kW even under 1 A', $d['u']['u1']['status'] === 'charging' && $d['u']['u1']['pill'] === 'Charging' && $d['u']['u1']['display'] === '0.1');
ck('missing from heartbeat = unknown, not polled', $d['u']['u3']['status'] === 'unknown' && $d['u']['u3']['display'] === '?' && $d['unknown'] === 3);
ck('summary mentions unknown', strpos($d['summary'], '3 unknown') !== false);

$d = oev_widget_build($units, $hb(array($e(1, 3, true, 46.3), $e(3, 1, false, 0), $e(4, 1, false, 0)), array($e(2, 1, false, 0)), 200), $ust);
ck('old heartbeat: stale, every unit unknown (no old numbers shown as live)', $d['stale'] === true && $d['unknown'] === 4 && $d['u']['u1']['status'] === 'unknown' && $d['summary'] === 'No recent data' && $d['age_s'] >= 200);
$d = oev_widget_build($units, null, array());
ck('no heartbeat at all: stale, null age', $d['stale'] === true && $d['age_s'] === null && $d['updated'] === null && $d['summary'] === 'No recent data');
$d = oev_widget_build($units, $hb(array($e(1, 3, true, 10, array('ok' => false)), $e(3, null, null, null), $e(4, 1, false, 0, array('last_ok' => $now - 500, 'mqtt_seen' => $now - 500))), array($e(2, 1, false, 0))), $ust);
ck('no state is Connection Error; a unit still in a fresh heartbeat keeps its dashboard status', $d['u']['u1']['status'] === 'charging' && $d['u']['u1']['pill'] === 'Charging' && $d['u']['u3']['status'] === 'unknown' && $d['u']['u3']['pill'] === 'Connection Error' && $d['u']['u3']['pill_cls'] === 'serr' && $d['u']['u4']['status'] === 'idle' && $d['u']['u4']['pill'] === 'Ready' && $d['u']['u2']['status'] === 'idle' && $d['u']['u2']['pill'] === 'Ready');
$d = oev_widget_build(array(array('id' => 7, 'name' => 'Solo', 'volts_override' => 208)), $hb(array($e(7, 3, true, 10)), array()), array());
ck('volts override (208 V) and a name with no site prefix', $d['u']['u7']['kw'] === 2.1 && $d['u']['u7']['label'] === 'Solo');
$d = oev_widget_build(array(array('id' => 8, 'name' => 'NoLevel')), $hb(array($e(8, 3, true, 10)), array()), array());
ck('no level, no logger volts: 240 V', $d['u']['u8']['kw'] === 2.4);
$js = json_encode(oev_widget_build($units, $hb(array($e(1, 3, true, 46.3)), array()), $ust));
ck('json is ASCII (emoji escaped, safe for any reader)', preg_match('/^[\x20-\x7e]*$/', $js) === 1 && json_decode($js, true)['ok'] === true);

$labu = array(
	array('id' => 4, 'name' => '1F', 'label' => '1F', 'group_id' => 1, 'group' => 'House', 'status' => 'idle', 'kw' => 0, 'amps' => 0, 'plugged' => false, 'pill' => 'Ready', 'pill_cls' => 's1', 'pill_title' => evse_state_tip(1)),
	array('id' => 2, 'name' => '120v', 'label' => '120v', 'group_id' => 0, 'group' => '', 'status' => 'idle', 'kw' => 0, 'amps' => 0, 'plugged' => false, 'pill' => 'Ready', 'pill_cls' => 's1', 'pill_title' => evse_state_tip(1)),
	array('id' => 5, 'name' => '2F', 'label' => '2F', 'group_id' => 1, 'group' => 'House', 'status' => 'unknown', 'kw' => null, 'amps' => null),
	array('id' => 3, 'name' => '3F', 'label' => '3F', 'group_id' => 1, 'group' => 'House', 'status' => 'plugged', 'kw' => 0, 'amps' => 0, 'plugged' => true, 'pill' => 'Not Charging', 'pill_cls' => 's2', 'pill_title' => evse_state_tip(2)),
	array('id' => 1, 'name' => '3R', 'label' => '3R', 'group_id' => 1, 'group' => 'House', 'status' => 'charging', 'kw' => 11.1, 'amps' => 46.3, 'plugged' => true, 'pill' => 'Charging', 'pill_cls' => 's3', 'pill_title' => evse_state_tip(3)),
	array('id' => 9, 'name' => 'Extra', 'label' => 'Extra', 'group_id' => 1, 'group' => 'House', 'status' => 'idle', 'kw' => 0, 'amps' => 0, 'plugged' => false, 'pill' => 'Sleeping', 'pill_cls' => 's254', 'pill_title' => evse_state_tip(254)),
);
ck('card order is load group then name, with ungrouped units last', array_column(oev_widget_card_sort($labu), 'label') === array('1F', '2F', '3F', '3R', 'Extra', '120v'));
$allon = array('selected' => array(4=>true,2=>true,5=>true,3=>true,1=>true,9=>true), 'cap' => 8, 'names' => array());
list($shown, $chosen, $omitted) = oev_widget_card_pick($labu, $allon);
ck('default 4x2 cap of 8 keeps all six selected chargers', count($shown) === 6 && $omitted === 0 && $shown[0]['label'] === '1F' && $shown[5]['label'] === '120v');
$cap4 = $allon; $cap4['cap'] = 4;
list($shown, $chosen, $omitted) = oev_widget_card_pick($labu, $cap4);
ck('2x2 cap keeps the first four selected in card order', array_column($shown, 'label') === array('1F', '2F', '3F', '3R') && $omitted === 2 && count($chosen) === 6);
$some = array('selected' => array(4=>true,2=>false,5=>false,3=>true,1=>true,9=>false), 'cap' => 4, 'names' => array());
list($shown, $chosen, $omitted) = oev_widget_card_pick($labu, $some);
ck('unchecked chargers are left out of the widget and the cap count', array_column($shown, 'label') === array('1F', '3F', '3R') && $omitted === 0 && count($chosen) === 3);
ck('summary counts only included chargers', oev_widget_card_tally($shown, false) === '1 charging, 11.1 kW · 1 plugged in');
ck('empty selection has a clear summary', oev_widget_card_tally(array(), false) === 'No chargers selected');
ck('stale summary ignores old numbers', oev_widget_card_tally($shown, true) === 'No recent data');

$cdata = array('ok' => true, 'stale' => false, 'updated' => '4:15 PM', 'units' => $labu);
$opts0 = array('cfg' => false, 'title' => true, 'sum' => true, 'time' => true, 'compact' => false, 'metric' => 'kw', 'cols' => 4, 'rows' => 2, 'cap' => 8, 'panel' => false, 'selected' => $allon['selected']);
$html0 = oev_widget_card_html($cdata, $opts0, 'should-not-appear.secret');
ck('widget view has the OpenEVSE title and no options form', (strpos($html0, '<h1>Open<span>EVSE</span></h1>') !== false || strpos($html0, 'Open<span>EVSE</span></a></h1>') !== false) && strpos($html0, 'id="opts"') === false && strpos($html0, '<script') === false);
ck('the OpenEVSE title links to the MU Manager home page in slash form', oev_widget_title_html('https://home.hasslers.net/openevse/') === '<h1><a href="https://home.hasslers.net/openevse/">Open<span>EVSE</span></a></h1>' && oev_widget_title_html('') === '<h1>Open<span>EVSE</span></h1>');
ck('the title link does not carry the widget key', strpos(oev_widget_title_html('https://home.hasslers.net/openevse/'), '?') === false && strpos(oev_widget_title_html('https://home.hasslers.net/openevse/'), 'k=') === false && strpos(oev_widget_title_html('https://home.hasslers.net/openevse/'), 'should-not-appear') === false);

ck('widget view does not put the key in the HTML', strpos($html0, 'should-not-appear') === false && strpos($html0, 'secret') === false);
ck('charging card shows kW, plugged shows a plug, idle a dash, stale a question mark', strpos($html0, '<span class="chgrow">') !== false && strpos($html0, '<span class="num">11.1</span><span class="unit">kW</span>') !== false && strpos($html0, 'title="EV Connected"') !== false && strpos($html0, 'aria-label="3R, charging 11.1 kW, connected"') !== false && strpos($html0, 'class="st s3"') === false && strpos($html0, 'class="st s2"') !== false && strpos($html0, '>Not Charging</span>') !== false && strpos($html0, 'aria-label="3F, Not Charging, connected"') !== false && strpos($html0, 'viewBox="0 0 24 24"') !== false && strpos($html0, 'class="st s1"') !== false && strpos($html0, '>Ready</span>') !== false && strpos($html0, 'aria-label="120v, Ready"') !== false && strpos($html0, 'class="st s254"') !== false && strpos($html0, '>Sleeping</span>') !== false && strpos($html0, 'aria-label="2F, no recent data"') !== false && strpos($html0, 'class="slidebox card stale"') !== false);
ck('kW and A sit in a unit line under the number, and each charger is its own slidebox card', strpos($html0, '<span class="chg"><span class="num">11.1</span><span class="unit">kW</span></span>') !== false && substr_count($html0, 'class="slidebox card ') === 6);
ck('updated time is on the widget', strpos($html0, '4:15 PM') !== false);
$optsA = $opts0; $optsA['metric'] = 'amps';
$htmlA = oev_widget_card_html($cdata, $optsA, '');
ck('amps option shows amps instead of kW for charging', strpos($htmlA, 'aria-label="3R, charging 46.3 A, connected"') !== false && strpos($htmlA, 'aria-label="3R, charging 11.1 kW"') === false && strpos($htmlA, '>A</span>') !== false && strpos($htmlA, '<span class="unit">A</span>') !== false);
$optsC = $opts0; $optsC['cap'] = 2; $optsC['cols'] = 2; $optsC['rows'] = 1; $optsC['panel'] = true; $optsC['cfg'] = true;
$htmlC = oev_widget_card_html($cdata, $optsC, 'abc');
ck('size cap note is in the options panel and the summary', strpos($htmlC, 'left off so the cards stay readable') !== false && strpos($htmlC, 'showing 2 of 6 selected') !== false);
ck('cap leaves later chargers off the card row', strpos($htmlC, 'aria-label="1F, Ready"') !== false && strpos($htmlC, 'aria-label="2F, no recent data"') !== false && strpos($htmlC, 'aria-label="3F, Not Charging, connected"') === false);
ck('options form keeps the key as a hidden field and lists every charger', strpos($htmlC, 'name="k" value="abc"') !== false && strpos($htmlC, 'name="u9"') !== false && strpos($htmlC, 'Chargers to include') !== false);
ck('options form is GET and has no login cookie language', strpos($htmlC, 'method="get"') !== false && strpos($htmlC, 'Set-Cookie') === false);

ck('5 chargers in a 4x2 widget use three card columns (3 + 2)', oev_widget_card_grid_cols(5, 4, 2) === 3 && oev_widget_card_grid_cols(6, 4, 2) === 3 && oev_widget_card_grid_cols(7, 4, 2) === 4 && oev_widget_card_grid_cols(8, 4, 2) === 4 && oev_widget_card_grid_cols(2, 4, 2) === 1 && oev_widget_card_grid_cols(0, 4, 2) === 1);
ck('6 chargers in a 4x2 widget use a 3-column card grid inside the fixed 4x2 container', substr_count($html0, 'class="slot') === 6 && substr_count($html0, 'class="slot empty"') === 0 && strpos($html0, 'class="frame size-4x2 cols-4 rows-2"') !== false && strpos($html0, 'class="cards cols-3 rows-2"') !== false && substr_count($html0, 'class="slidebox card ') === 6);
$opts4 = $opts0; $opts4['selected'] = array(1 => true, 2 => false, 3 => true, 4 => true, 5 => false, 9 => true);
$html4 = oev_widget_card_html($cdata, $opts4, '');
ck('4 chargers in a 4x2 widget use two wider columns inside the same 4x2 container', substr_count($html4, 'class="slot') === 4 && substr_count($html4, 'class="slidebox card ') === 4 && substr_count($html4, 'class="slot empty"') === 0 && strpos($html4, 'class="frame size-4x2 cols-4 rows-2"') !== false && strpos($html4, 'class="cards cols-2 rows-2"') !== false);
$opts5 = $opts0; $opts5['selected'] = array(1 => true, 2 => false, 3 => true, 4 => true, 5 => true, 9 => true);
$html5 = oev_widget_card_html($cdata, $opts5, '');
ck('5 chargers in a 4x2 widget lay out as 3 + 2, with one empty slot and no change to the container', substr_count($html5, 'class="slot') === 6 && substr_count($html5, 'class="slidebox card ') === 5 && substr_count($html5, 'class="slot empty"') === 1 && strpos($html5, 'class="frame size-4x2 cols-4 rows-2"') !== false && strpos($html5, 'class="cards cols-3 rows-2"') !== false);
ck('the custom-name limit is 15 for two lines on the narrowest 6-column card', OEV_WIDGET_NAME_MAX === 15);
ck('the widget has a calm background, not the circuit-board image', strpos(oev_widget_card_css(), 'circuit') === false && strpos(oev_widget_card_css(), '#e8e8e8') !== false);
ck('unit names sit on the MU Manager green header band', strpos(oev_widget_card_css(), 'background: #00706f') !== false && strpos($html0, 'class="name">3R<') !== false);
$optsN = $opts0; $optsN['names'] = array(1 => 'Front', 3 => oev_widget_custom_name('A very long custom name XXX'));
$htmlN = oev_widget_card_html($cdata, $optsN, '');
ck('a custom name replaces the unit name; longer ones are cut to the limit', strpos($htmlN, 'class="name">Front<') !== false && strpos($htmlN, 'class="name">3R<') === false && strpos($htmlN, 'class="name">3F<') === false && strpos($htmlN, 'class="name">' . oev_widget_custom_name('A very long custom name XXX') . '<') !== false && strlen(oev_widget_custom_name('A very long custom name XXX')) === OEV_WIDGET_NAME_MAX);
$optsX = $opts0; $optsX['panel'] = true; $optsX['cfg'] = true; $optsX['names'] = array(1 => '<b>x</b>');
$htmlX = oev_widget_card_html($cdata, $optsX, 'abc');
ck('the charger list is grouped, has custom-name fields, and escapes values', strpos($htmlX, 'class="gname">House<') !== false && strpos($htmlX, 'class="gname">No load group<') !== false && strpos($htmlX, 'Custom name (max ' . OEV_WIDGET_NAME_MAX . ' characters)') !== false && strpos($htmlX, 'name="n1"') !== false && strpos($htmlX, 'size="' . OEV_WIDGET_NAME_MAX . '"') !== false && strpos($htmlX, 'aria-label="Custom name for') !== false && strpos($htmlX, 'class="crow"') !== false && strpos($htmlX, 'maxlength="' . OEV_WIDGET_NAME_MAX . '"') !== false && strpos($htmlX, 'value="&lt;b&gt;x&lt;/b&gt;"') !== false && strpos($htmlX, 'value="<b>x</b>"') === false);
ck('oev_widget_custom_name trims and truncates', oev_widget_custom_name("  ok  ") === 'ok' && strlen(oev_widget_custom_name(str_repeat('W', 40))) === OEV_WIDGET_NAME_MAX);

ck('the 4x2 page has a fixed-aspect widget container around the title, cards and summary', strpos($html0, 'class="frame size-4x2 cols-4 rows-2"') !== false && strpos($html0, 'class="stage"') !== false && strpos(oev_widget_card_css(), 'aspect-ratio: 20 / 12') !== false);
ck('the widget container has no outer border or outline shadow', preg_match('/\.frame \{[^}]*\}/s', oev_widget_card_css(), $fm) === 1 && strpos($fm[0], 'border:') === false && strpos($fm[0], 'box-shadow:') === false && strpos($fm[0], 'outline:') === false && strpos($fm[0], 'border-radius: 16px') !== false);
ck('the options panel sits outside the widget container', strpos($htmlC, 'class="frame size-2x1') !== false && strpos($htmlC, '</div></div>') === false && preg_match('/class="frame size-2x1[^"]*">.*<\/div>\s*<form id="opts"/s', $htmlC) && strpos($htmlC, '<form id="opts"') > strpos($htmlC, 'class="frame size-2x1'));
$optsHide = $opts0; $optsHide['title'] = false; $optsHide['sum'] = false; $optsHide['time'] = false;
$htmlHide = oev_widget_card_html($cdata, $optsHide, '');
ck('hiding title, summary and time does not change the 4x2 container class', strpos($htmlHide, 'class="frame size-4x2 cols-4 rows-2"') !== false && strpos($htmlHide, '<h1>') === false && strpos($htmlHide, 'class="when"') === false);
ck('the updated time is still the heartbeat clock time when that option is on', strpos($html0, 'class="when">4:15 PM</p>') !== false && strpos($html0, 'data-age') === false);
ck('updated time sits upper left in the header, the title is centered, and the top-right corner stays clear', strpos($html0, '<div class="top">') !== false && preg_match('/<div class="top">\s*<p class="when">4:15 PM<\/p>\s*<div class="header">/s', $html0) && strpos($html0, 'class="corner"') !== false && strpos(oev_widget_card_css(), 'minmax(48px, 1fr)') !== false && strpos(substr($html0, strpos($html0, 'oev-foot foot')), '4:15 PM') === false);
$css0 = oev_widget_card_css();
ck('html disables text autosizing', strpos($css0, 'text-size-adjust: 100%') !== false);
ck('the HTML root also sets the webkit text-size-adjust some webviews still need', strpos($html0, '<html lang="en" style="-webkit-text-size-adjust:100%">') !== false);
ck('widget type is sized in container-tied vw units, not em a webview can inflate', strpos($css0, '.size-4x2 .name { font-size: ' . oev_widget_vu(20, 12, 3.0) . '; }') !== false && strpos($css0, '.size-4x2 .strow { font-size: ' . oev_widget_vu(20, 12, 2.65) . '; }') !== false && strpos($css0, '.size-4x2 .val { font-size: ' . oev_widget_vu(20, 12, 5.0) . '; }') !== false && strpos($css0, 'font-size: 0.40em') !== false && strpos($css0, '.size-4x2 .oev-foot, .size-4x2 .foot { font-size: ' . oev_widget_vu(20, 12, 4.4) . '; }') !== false && strpos($css0, 'font-size: 2.4em') === false && strpos($css0, 'font-size: 4.4em') === false);
ck('the name band can wrap two full lines and does not shrink under the value', preg_match('/\.name \{[^}]*max-height: 2\.86em;[^}]*flex: 0 0 auto;/s', $css0) === 1);
ck('card column widths are scoped to the card grid, not the container size class', strpos($css0, '.cards.cols-3 .slot { width: 33.33%; }') !== false && strpos($css0, '.cards.cols-4 .slot { width: 25%; }') !== false);
ck('the OpenEVSE title link keeps the existing colors and has no underline', preg_match('/\.header h1 a \{[^}]*color: inherit;[^}]*text-decoration: none;/s', $css0) === 1);
ck('the plug stays the same black on a charging card', strpos($css0, '.charging .val .plug { color: #333; }') !== false && strpos($css0, '.charging .val { color: teal; }') !== false);


/* ---------- 2) the real feed over HTTP ---------- */
$base = sys_get_temp_dir() . '/oev_widget_' . getmypid(); $site = "$base/site";
foreach (explode("\0", trim(shell_exec('git -C ' . escapeshellarg($app) . ' ls-files -z --cached --others --exclude-standard'), "\0")) as $rel) {
	if ($rel === '' || preg_match('~(^|/)(tests|docs)/|\.db$~', $rel) || !is_file("$app/$rel")) continue;
	@mkdir(dirname("$site/$rel"), 0755, true); copy("$app/$rel", "$site/$rel");
}
@mkdir("$site/private/key", 0700, true); file_put_contents("$site/private/key/secret.key", bin2hex(random_bytes(32)) . "\n");
exec('cd / && printf "fixture-pass-123\n" | OEV_ADMIN_EMAIL=admin@example.invalid ' . escapeshellarg($php) . ' ' . escapeshellarg("$site/collector/setup_auth.php") . ' 2>&1', $o, $rc);
ck('fixture: setup_auth ran', $rc === 0);
$cfg = new PDO('sqlite:' . "$site/data/openevse.db"); $cfg->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
ck('setup_auth makes the widget_keys table', (int)$cfg->query("SELECT count(*) FROM sqlite_master WHERE name = 'widget_keys'")->fetchColumn() === 1);
ck('setup_auth includes token_enc', in_array('token_enc', array_column($cfg->query('PRAGMA table_info(widget_keys)')->fetchAll(), 'name'), true));
ck('setup_auth includes card_opts', in_array('card_opts', array_column($cfg->query('PRAGMA table_info(widget_keys)')->fetchAll(), 'name'), true));

/* table missing token_enc is healed, and existing hash-only rows are left alone */
$healdb = new PDO('sqlite::memory:'); $healdb->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
$healdb->exec("CREATE TABLE widget_keys (id INTEGER PRIMARY KEY, selector TEXT NOT NULL UNIQUE, token_hash TEXT NOT NULL, label TEXT, created_at INTEGER, created_by INTEGER, revoked_at INTEGER, last_used_at INTEGER)");
$healdb->exec("INSERT INTO widget_keys (selector, token_hash, label, created_at) VALUES ('abcdef0123456789', 'hash', 'old', 1)");
oev_widget_table($healdb);
$colsH = array_column($healdb->query('PRAGMA table_info(widget_keys)')->fetchAll(), 'name');
ck('oev_widget_table adds token_enc to an older table', in_array('token_enc', $colsH, true));
ck('oev_widget_table adds card_opts to an older table', in_array('card_opts', $colsH, true));
ck('healing leaves the existing row in place', (int)$healdb->query("SELECT count(*) FROM widget_keys WHERE selector = 'abcdef0123456789' AND token_enc IS NULL")->fetchColumn() === 1);

$cfg->exec("INSERT INTO load_groups (id, name, max_load) VALUES (1, 'Fixture group', 48)");
foreach (array(array(1, 'Fixture: Bay 1', 1), array(2, 'Fixture: Bay 2 120v', null), array(3, 'Fixture: Bay 3', 1)) as $r)
	$cfg->prepare('INSERT INTO evses (id, name, evseurl, breaker, username, password, enabled, loadgroupid) VALUES (?, ?, ?, 40, ?, ?, 1, ?)')->execute(array($r[0], $r[1], 'http://192.0.2.' . (50 + $r[0]) . '/', 'fixtureuser', 'fixture-secret-pw', $r[2]));
$sdb = new PDO('sqlite:' . "$site/data/sessions.db"); $sdb->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
$sdb->exec("INSERT INTO unit_state (unit_id, level, volts) VALUES (1, 2, 240), (2, 1, 120), (3, 2, 240)");
$writeHb = function($age) use ($site, $e, $hb, $now){
	@mkdir("$site/loadbalancer/run", 0770, true); $t = time();
	$h = array('time' => $t - $age, 'mode' => 'live', 'groups' => array(array('id' => 1, 'name' => 'Fixture group', 'units' => array(
		array('id' => 1, 'name' => 'Fixture: Bay 1', 'ok' => true, 'state' => 3, 'plugged' => true, 'amps' => 46.3, 'last_ok' => $t, 'mqtt_seen' => $t),
		array('id' => 3, 'name' => 'Fixture: Bay 3', 'ok' => true, 'state' => 1, 'plugged' => true, 'amps' => 0, 'last_ok' => $t, 'mqtt_seen' => $t)))),
		'monitor' => array(array('id' => 2, 'name' => 'Fixture: Bay 2 120v', 'ok' => true, 'state' => 3, 'plugged' => true, 'amps' => 12, 'last_ok' => $t, 'mqtt_seen' => $t)));
	file_put_contents("$site/loadbalancer/run/heartbeat.json", json_encode($h));
};
$writeHb(2);
$mk = function($label) use ($php, $site){ return trim(shell_exec('cd / && ' . escapeshellarg($php) . ' -r ' . escapeshellarg('require ' . var_export("$site/widget_lib.php", true) . '; echo oev_widget_mint(oev_db(), ' . var_export($label, true) . ', 1);'))); };
$key = $mk('Fixture phone');
ck('a key looks like selector.validator', preg_match('/^[a-f0-9]{16}\.[a-f0-9]{48}$/', $key) === 1);
$row = $cfg->query('SELECT * FROM widget_keys ORDER BY id DESC LIMIT 1')->fetch(PDO::FETCH_ASSOC);
ck('hash and encrypted copy are stored; the key itself is not in the clear', $row['token_hash'] === hash('sha256', explode('.', $key)[1]) && !empty($row['token_enc']) && strpos(json_encode($row), explode('.', $key)[1]) === false);
// this process loaded widget_lib.php from the source tree, so oev_dec would use the wrong key file; check in a child that loads the fixture site
$dec = trim(shell_exec('cd / && ' . escapeshellarg($php) . ' -r ' . escapeshellarg('require ' . var_export("$site/widget_lib.php", true) . '; $d=oev_db(); $r=$d->query("SELECT * FROM widget_keys ORDER BY id DESC LIMIT 1")->fetch(PDO::FETCH_ASSOC); echo (oev_widget_token($r) === ' . var_export($key, true) . ') ? "match" : "no";')));
ck('the encrypted copy decrypts to the key', $dec === 'match');

$port = 18700 + getmypid() % 1000;
$srv = proc_open('exec ' . escapeshellarg($php) . " -S 127.0.0.1:$port -t " . escapeshellarg($site), array(1 => array('file', '/dev/null', 'w'), 2 => array('file', "$base/server.log", 'w')), $pipes);
for ($i = 0; $i < 40; $i++) { if (@fsockopen('127.0.0.1', $port, $en, $es, 0.2)) break; usleep(100000); }
$get = function($path, $hdr = array('X-Forwarded-Proto: https'), $method = 'GET') use ($port){
	$ch = curl_init("http://127.0.0.1:$port$path"); curl_setopt_array($ch, array(CURLOPT_RETURNTRANSFER => true, CURLOPT_HEADER => true, CURLOPT_HTTPHEADER => $hdr, CURLOPT_FOLLOWLOCATION => false, CURLOPT_TIMEOUT => 10));
	if ($method === 'HEAD') curl_setopt($ch, CURLOPT_NOBODY, true); else curl_setopt($ch, CURLOPT_CUSTOMREQUEST, $method);
	$r = curl_exec($ch); $hs = curl_getinfo($ch, CURLINFO_HEADER_SIZE); $code = curl_getinfo($ch, CURLINFO_RESPONSE_CODE); curl_close($ch);
	return array($code, substr($r, 0, $hs), substr($r, $hs));
};
list($c, $h, $b) = $get('/widget/feed.php?k=' . $key); $j = json_decode($b, true);
ck('good key: 200 JSON', $c === 200 && is_array($j) && $j['ok'] === true && stripos($h, 'application/json') !== false);
ck('no cookie, no redirect', stripos($h, 'set-cookie') === false && stripos($h, 'location:') === false);
ck('headers: no-store, no-referrer, noindex', stripos($h, 'cache-control: no-store') !== false && stripos($h, 'referrer-policy: no-referrer') !== false && stripos($h, 'x-robots-tag: noindex') !== false);
ck('fresh heartbeat: three units, none unknown', !$j['stale'] && count($j['units']) === 3 && $j['unknown'] === 0);
ck('Bay 1 charging 11.1 kW', $j['u']['u1']['display'] === '11.1' && $j['u']['u1']['label'] === 'Fixture: Bay 1' && $j['u']['u1']['name'] === 'Fixture: Bay 1');
ck('120 V unit uses the logger level: 12 A = 1.4 kW', $j['u']['u2']['display'] === '1.4');
ck('Bay 3 plugged in', $j['u']['u3']['status'] === 'plugged');
ck('summary line', $j['summary'] === "2 charging, 12.6 kW \u{00B7} 1 plugged in");
foreach (array('192.0.2', 'fixtureuser', 'fixture-secret-pw', 'evseurl', 'password', explode('.', $key)[1], 'token', 'secret') as $bad) ck("nothing private in the answer: no '$bad'", stripos($b, $bad) === false);
ck('only widget fields at the top', array_keys($j) === array('ok', 'stale', 'age_s', 'updated', 'time', 'charging', 'plugged_idle', 'unknown', 'kw', 'summary', 'units', 'u'));
ck('only widget fields per unit', array_keys($j['units'][0]) === array('id', 'name', 'label', 'status', 'display', 'amps', 'kw', 'plugged', 'pill', 'pill_cls'));
list($c, $h, $b) = $get('/widget/feed.php?k=' . $key . '&t=123'); ck('extra cache-busting parameter is ignored', $c === 200);
list($c, , $b) = $get('/widget/feed.php'); ck('no key: 403, one plain answer', $c === 403 && json_decode($b, true) === array('ok' => false, 'error' => 'Not allowed'));
list($c, , $b2) = $get('/widget/feed.php?k=' . substr($key, 0, 16) . '.' . str_repeat('0', 48)); ck('right selector, wrong key: 403, same answer', $c === 403 && $b2 === $b);
list($c, , $b2) = $get('/widget/feed.php?k=' . str_repeat('a', 16) . '.' . str_repeat('b', 48)); ck('unknown key: 403, same answer', $c === 403 && $b2 === $b);
list($c) = $get('/widget/feed.php?k[]=x'); ck('array key: 403', $c === 403);
list($c, , $b) = $get('/widget/feed.php?k=' . $key, array()); ck('plain http (no https): 403, key not honoured', $c === 403 && stripos($b, 'https') !== false && strpos($b, '"units"') === false);
list($c, $h) = $get('/widget/feed.php?k=' . $key, array('X-Forwarded-Proto: https'), 'POST'); ck('POST: 405', $c === 405 && stripos($h, 'allow: GET, HEAD') !== false);
list($c) = $get('/widget/feed.php?k=' . $key, array('X-Forwarded-Proto: https'), 'DELETE'); ck('DELETE: 405', $c === 405);
list($c, $h, $b) = $get('/widget/feed.php?k=' . $key, array('X-Forwarded-Proto: https'), 'HEAD'); ck('HEAD: 200', $c === 200);
ck('.htaccess blocks widget_lib.php like the other libraries', preg_match('/FilesMatch "\^\([^"]*\bwidget_lib\b[^"]*\)\\\\\.php\$"/', file_get_contents("$site/.htaccess")) === 1);
$writeHb(200); list($c, , $b) = $get('/widget/feed.php?k=' . $key); $j = json_decode($b, true);
ck('old heartbeat: still 200, stale true, all unknown, "No recent data"', $c === 200 && $j['stale'] === true && $j['unknown'] === 3 && $j['summary'] === 'No recent data');
$writeHb(2);
$lu0 = (int)$cfg->query('SELECT last_used_at FROM widget_keys WHERE selector = ' . $cfg->quote(explode('.', $key)[0]))->fetchColumn();
ck('last used is stamped on first use', $lu0 > 0);
// the units are never called: every fixture address (192.0.2.x) is unreachable, a unit read would take seconds
$t0 = microtime(true); list($c) = $get('/widget/feed.php?k=' . $key); ck('feed answers fast with every unit address unreachable (it never calls a unit)', $c === 200 && microtime(true) - $t0 < 1.5);

/* ---------- 3) the HTML card over HTTP (same fixture, same key) ---------- */
list($c, $h, $b) = $get('/widget/card.php?k=' . $key . '&opts=0');
ck('card, good key, hidden options: 200 HTML', $c === 200 && stripos($h, 'text/html') !== false && strpos($b, '<!DOCTYPE html>') !== false && strpos($b, 'id="opts"') === false);
ck('card: no cookie, no redirect', stripos($h, 'set-cookie') === false && stripos($h, 'location:') === false);
ck('card headers: no-store, no-referrer, noindex, refresh', stripos($h, 'cache-control: no-store') !== false && stripos($h, 'referrer-policy: no-referrer') !== false && stripos($h, 'x-robots-tag: noindex') !== false && preg_match('/^refresh:\\s*60\\b/mi', $h) === 1);
ck('card shows the fixture units and summary', strpos($b, 'Bay 1') !== false && strpos($b, '11.1') !== false && strpos($b, 'Open<span>EVSE</span>') !== false);
ck('card title links to the site home in slash form and does not include the widget key', preg_match('/<h1><a href="(https:\/\/127\.0\.0\.1:' . $port . '\/)">Open<span>EVSE<\/span><\/a><\/h1>/', $b, $hm) === 1 && substr($hm[1], -1) === '/' && strpos($hm[1], '?') === false && strpos($hm[1], 'k=') === false && strpos($hm[1], $key) === false);

foreach (array('192.0.2', 'fixtureuser', 'fixture-secret-pw', 'evseurl', 'password', explode('.', $key)[1], 'token', 'secret') as $bad) ck("card body has nothing private: no '$bad'", stripos($b, $bad) === false);
list($c, , $b403) = $get('/widget/card.php'); ck('card, no key: 403 HTML, one plain answer', $c === 403 && strpos($b403, 'Not allowed') !== false && strpos($b403, '<!DOCTYPE html>') !== false && strpos($b403, 'id="opts"') === false);
list($c, , $b403b) = $get('/widget/card.php?k=' . substr($key, 0, 16) . '.' . str_repeat('0', 48)); ck('card, wrong key: 403, same answer', $c === 403 && $b403b === $b403);
list($c, , $bhttp) = $get('/widget/card.php?k=' . $key . '&opts=0', array()); ck('card, plain http: 403, key not honoured', $c === 403 && stripos($bhttp, 'https') !== false && strpos($bhttp, 'Bay 1') === false);
list($c, $h) = $get('/widget/card.php?k=' . $key, array('X-Forwarded-Proto: https'), 'POST'); ck('card POST: 405', $c === 405 && stripos($h, 'allow: GET, HEAD') !== false);
list($c, $h, $b) = $get('/widget/card.php?k=' . $key, array('X-Forwarded-Proto: https'), 'HEAD'); ck('card HEAD: 200', $c === 200 && stripos($h, 'text/html') !== false);
list($c, , $b) = $get('/widget/card.php?k=' . $key); // default: options panel on
ck('card, default: options form keeps k and lists chargers', $c === 200 && strpos($b, 'id="opts"') !== false && strpos($b, 'method="get"') !== false && strpos($b, 'name="k"') !== false && strpos($b, 'Chargers to include') !== false && strpos($b, 'name="u1"') !== false && strpos($b, 'name="compact"') !== false && strpos($b, ' Smaller text</label>') !== false && strpos($b, ' Compact</label>') === false && strpos($b, 'Add &amp;opts=1 to the end of the widget link\'s querystring if you need this panel back.') !== false);
list($c, , $b) = $get('/widget/card.php?k=' . $key . '&opts=0&title=0&sum=0&time=0');
ck('card can hide title, summary and time', $c === 200 && strpos($b, '<h1>') === false && strpos($b, 'class="foot"') === false && strpos($b, 'class="when"') === false && strpos($b, 'Bay 1') !== false);
list($c, , $b) = $get('/widget/card.php?k=' . $key . '&opts=0&metric=amps');
ck('card metric=amps shows amps for the charging unit', $c === 200 && strpos($b, '46.3') !== false && strpos($b, '11.1') === false);
list($c, , $b) = $get('/widget/card.php?k=' . $key . '&opts=0&u1=1&cols=1&rows=1');
ck('card size cap and per-charger filter: only first selected is shown, summary notes the cap', $c === 200 && strpos($b, 'Bay 1') !== false && strpos($b, 'Bay 2') === false && strpos($b, 'Bay 3') === false && strpos($b, 'showing 1 of 1 selected') === false);
// u1=1 only is one selected, cap 1, no omitted note. Now cap with all selected:
list($c, , $b) = $get('/widget/card.php?k=' . $key . '&opts=0&u1=1&u2=1&u3=1&cols=1&rows=1');
ck('card 1x1 with three selected shows only the first and notes it in the summary', $c === 200 && strpos($b, 'Bay 1') !== false && strpos($b, 'Bay 2') === false && strpos($b, 'Bay 3') === false && strpos($b, 'showing 1 of 3 selected') !== false);
ck('card 1x1 summary counts only the included charger (one charging, no Bay 2 kW)', strpos($b, '1 charging, 11.1 kW') !== false && strpos($b, '12.6') === false);

list($c, , $b) = $get('/widget/card.php?k=' . $key . '&opts=0&cols=4&rows=2');
ck('live 4x2 with three fixture units uses two card columns inside the 4x2 container', $c === 200 && strpos($b, 'class="frame size-4x2 cols-4 rows-2"') !== false && strpos($b, 'class="cards cols-2 rows-2"') !== false && substr_count($b, 'class="slot') === 4 && substr_count($b, 'class="slidebox card ') === 3 && substr_count($b, 'class="slot empty"') === 1);
list($c, , $b2) = $get('/widget/card.php?k=' . $key . '&opts=0&cols=4&rows=2&u1=1&u3=1');
ck('live 4x2 with two chargers selected uses one card column inside the same 4x2 container', $c === 200 && strpos($b2, 'class="frame size-4x2 cols-4 rows-2"') !== false && strpos($b2, 'class="cards cols-1 rows-2"') !== false && substr_count($b2, 'class="slot') === 2 && substr_count($b2, 'class="slidebox card ') === 2 && substr_count($b2, 'class="slot empty"') === 0);
list($c, , $panel) = $get('/widget/card.php?k=' . $key . '&u1=1&u2=1&u3=1&cols=1&rows=1');
ck('options panel explains the size cap', $c === 200 && strpos($panel, 'left off so the cards stay readable') !== false && strpos($panel, 'This 1×1 size is a fixed widget container') !== false);

list($c, , $b) = $get('/widget/card.php?k=' . $key . '&opts=0&n1=Front');
ck('card honors a custom name from the query string', $c === 200 && strpos($b, 'class="name">Front<') !== false && strpos($b, 'class="name">Fixture: Bay 1<') === false);
list($c, , $panel) = $get('/widget/card.php?k=' . $key . '&u1=1&u2=1&u3=1&cols=1&rows=1');
ck('options form groups chargers by load group and shows the custom-name limit', $c === 200 && strpos($panel, 'class="gname">Fixture group<') !== false && strpos($panel, 'class="gname">No load group<') !== false && strpos($panel, 'Fixture: Bay 1') !== false && strpos($panel, 'Fixture: Bay 2 120v') !== false && strpos($panel, 'name="n2"') !== false && strpos($panel, 'size="' . OEV_WIDGET_NAME_MAX . '"') !== false && strpos($panel, 'aria-label="Custom name for') !== false && strpos($panel, 'Custom name (max ' . OEV_WIDGET_NAME_MAX . ' characters)') !== false);

$key2 = $mk('Second widget');
$bay1 = (string)$cfg->query('SELECT name FROM evses WHERE id = 1')->fetchColumn();
list($c, , $savedPage) = $get('/widget/card.php?k=' . $key2 . '&cfg=1&opts=0&cols=4&rows=2&title=1&sum=1&time=1&metric=kw&u1=1&u3=1&n1=Front');
ck('submitting the options form saves them on that widget key and leaves unit names alone', $c === 200 && strpos($savedPage, 'class="name">Front<') !== false && $cfg->query('SELECT name FROM evses WHERE id = 1')->fetchColumn() === $bay1 && $bay1 === 'Fixture: Bay 1');
$row2 = $cfg->query('SELECT card_opts FROM widget_keys WHERE selector = ' . $cfg->quote(explode('.', $key2)[0]))->fetch(PDO::FETCH_ASSOC);
$jo = json_decode($row2['card_opts'] ?? '', true);
ck('the stored options are on the key and include the custom name', is_array($jo) && (int)$jo['cols'] === 4 && (int)$jo['rows'] === 2 && in_array(1, $jo['selected'], true) && !in_array(2, $jo['selected'], true) && (string)($jo['names']['1'] ?? '') === 'Front');
list($c, , $bare) = $get('/widget/card.php?k=' . $key2);
ck('the short widget address uses the names and options saved on that key', $c === 200 && strpos($bare, 'class="name">Front<') !== false && strpos($bare, 'class="frame size-4x2') !== false && strpos($bare, '<form id="opts"') === false && substr_count($bare, 'class="slidebox card ') === 2);
list($c, , $other) = $get('/widget/card.php?k=' . $key . '&opts=0');
ck('a second widget key keeps its own names and does not use the first key\'s custom name', $c === 200 && strpos($other, 'class="name">Front<') === false && strpos($other, 'class="name">Fixture: Bay 1<') !== false);
list($c, , $ov) = $get('/widget/card.php?k=' . $key2 . '&opts=0&n1=Temp');
ck('a query-string name still overrides the saved name without writing the unit name', $c === 200 && strpos($ov, 'class="name">Temp<') !== false);
$still = json_decode((string)$cfg->query('SELECT card_opts FROM widget_keys WHERE selector = ' . $cfg->quote(explode('.', $key2)[0]))->fetchColumn(), true);
ck('an override without cfg does not replace the name saved on the key', is_array($still) && (string)($still['names']['1'] ?? '') === 'Front' && $cfg->query('SELECT name FROM evses WHERE id = 1')->fetchColumn() === 'Fixture: Bay 1');
$long = 'N Penn: 2F (NACS)'; // 17 chars, longer than the new 16-char display limit
$sel2 = explode('.', $key2)[0];
$stored = json_decode((string)$cfg->query('SELECT card_opts FROM widget_keys WHERE selector = ' . $cfg->quote($sel2))->fetchColumn(), true);
$stored['names']['1'] = $long;
$cfg->prepare('UPDATE widget_keys SET card_opts = ? WHERE selector = ?')->execute(array(json_encode($stored), $sel2));
list($c, , $shown) = $get('/widget/card.php?k=' . $key2 . '&opts=0');
$after = json_decode((string)$cfg->query('SELECT card_opts FROM widget_keys WHERE selector = ' . $cfg->quote($sel2))->fetchColumn(), true);
ck('a stored custom name longer than the limit is left in the key and only cut on the card', $c === 200 && strlen($long) > OEV_WIDGET_NAME_MAX && strpos($shown, 'class="name">' . oev_widget_cut($long, OEV_WIDGET_NAME_MAX) . '<') !== false && strpos($shown, 'class="name">' . $long . '<') === false && (string)($after['names']['1'] ?? '') === $long);


// W3C Nu HTML and CSS validators: zero messages (errors, warnings or info)
$java = '/workspace/tools/jre/bin/java'; $vnu = '/workspace/tools/vnu.jar'; $cssjar = '/workspace/tools/css-validator.jar';
if (is_file($java) && is_file($vnu) && is_file($cssjar)) {
	foreach (array('widget' => $get('/widget/card.php?k=' . $key . '&opts=0')[2], 'options' => $get('/widget/card.php?k=' . $key . '&u1=1&u2=1&u3=1&cols=1&rows=1')[2], 'denied' => $get('/widget/card.php')[2]) as $name => $html) {
		$hf = "$base/card-$name.html"; file_put_contents($hf, $html);
		exec(escapeshellarg($java) . ' -jar ' . escapeshellarg($vnu) . ' --format json --also-check-css ' . escapeshellarg($hf) . ' 2>&1', $vo, $vr); $vres = implode("\n", $vo); $vo = array();
		$vm = json_decode($vres, true);
		$nmsg = is_array($vm) && isset($vm['messages']) ? count($vm['messages']) : -1;
		ck("HTML+CSS Nu validator: zero messages ($name)", $nmsg === 0);
		if ($nmsg !== 0) echo $vres . "\n";
	}
	$cf = "$base/card.css"; file_put_contents($cf, oev_widget_card_css());
	exec(escapeshellarg($java) . ' -jar ' . escapeshellarg($cssjar) . ' --profile=css3svg --output=json --warning=2 ' . escapeshellarg('file://' . $cf) . ' 2>/dev/null', $co, $cr); $cres = implode("\n", $co);
	$cv = json_decode($cres, true);
	$okcss = is_array($cv) && (($cv['cssvalidation']['result']['errorcount'] ?? -1) === 0) && (($cv['cssvalidation']['result']['warningcount'] ?? -1) === 0);
	ck('W3C CSS validator: zero errors and warnings', $okcss === true);
	if (!$okcss) echo $cres . "\n";
} else ck('W3C validators are installed on this machine', false);

$cfg->prepare('UPDATE widget_keys SET revoked_at = ? WHERE selector = ?')->execute(array(time(), explode('.', $key)[0]));
list($c, , $b) = $get('/widget/feed.php?k=' . $key); ck('SQL-revoked key: 403 at once', $c === 403);

/* ---------- 2b) a key made the old way (hash only, no encrypted copy) still works ---------- */
$leg = $mk('Legacy phone');
$lsel = explode('.', $leg)[0];
$cfg->prepare('UPDATE widget_keys SET token_enc = NULL WHERE selector = ?')->execute(array($lsel));
$rowL = $cfg->query('SELECT * FROM widget_keys WHERE selector = ' . $cfg->quote($lsel))->fetch(PDO::FETCH_ASSOC);
ck('a hash-only row has no token to show', ($rowL['token_enc'] === null || $rowL['token_enc'] === '') && oev_widget_token($rowL) === '');
list($c, , $b) = $get('/widget/feed.php?k=' . $leg); ck('a hash-only key still opens the feed', $c === 200 && json_decode($b, true)['ok'] === true);

/* ---------- 3) Settings: make a key, show the address again later, turn it off ---------- */

$jar = "$base/jar.txt";
$curl = function($url, $post = null, $follow = false) use ($jar, $port){
	$ch = curl_init("http://127.0.0.1:$port$url"); curl_setopt_array($ch, array(CURLOPT_RETURNTRANSFER => true, CURLOPT_COOKIEJAR => $jar, CURLOPT_COOKIEFILE => $jar, CURLOPT_FOLLOWLOCATION => $follow, CURLOPT_TIMEOUT => 20, CURLOPT_HTTPHEADER => array('X-Forwarded-Proto: https'), CURLOPT_HEADER => true));
	if ($post !== null) { curl_setopt($ch, CURLOPT_POST, true); curl_setopt($ch, CURLOPT_POSTFIELDS, http_build_query($post)); }
	$r = curl_exec($ch); $hs = curl_getinfo($ch, CURLINFO_HEADER_SIZE); $code = curl_getinfo($ch, CURLINFO_RESPONSE_CODE); curl_close($ch);
	return array($code, substr($r, 0, $hs), substr($r, $hs));
};
$csrf = function($html){ return preg_match('/name="csrf" value="([^"]+)"/', $html, $m) ? html_entity_decode($m[1]) : ''; };
list(, , $lg) = $curl('/login.php');
list($c) = $curl('/login.php', array('csrf' => $csrf($lg), 'email' => 'admin@example.invalid', 'password' => 'fixture-pass-123', 'next' => './'));
ck('fixture admin logs in', $c === 303);
list($c, , $pg) = $curl('/settings.php?s=users');
ck('Settings > Users shows the Widget feed section', $c === 200 && strpos($pg, 'id="widget"') !== false);
ck('a hash-only key is listed, but its address is not shown', strpos($pg, 'Legacy phone') !== false && strpos($pg, 'made before the address could be shown') !== false && strpos($pg, explode('.', $leg)[1]) === false);
list($c, $h, $pg) = $curl('/settings.php?s=users', array('csrf' => $csrf($pg), 'a' => 'widget_add', 'label' => 'Fixture <b>phone</b>'));
ck('making a key redirects back to Settings, like a view-only link', $c === 303 && stripos($h, 'settings.php?s=users') !== false);
list($c, , $pg) = $curl('/settings.php?s=users');
preg_match('~widget/feed\.php\?k=([a-f0-9]{16}\.[a-f0-9]{48})~', $pg, $m); $key2 = $m[1] ?? '';
ck('the new address is on the Settings page', $c === 200 && $key2 !== '' && substr_count($pg, explode('.', $key2)[1]) >= 2);
ck('Settings shows the card page and the JSON feed', strpos($pg, 'widget/card.php?k=' . $key2) !== false && strpos($pg, 'widget/feed.php?k=' . $key2) !== false);
ck('the label is escaped', strpos($pg, 'Fixture &lt;b&gt;phone&lt;/b&gt;') !== false && strpos($pg, 'Fixture <b>phone</b>') === false);
list($c, , $b) = $get('/widget/feed.php?k=' . $key2); ck('the new key works', $c === 200 && json_decode($b, true)['ok'] === true);
list(, , $pg2) = $curl('/settings.php?s=users');
ck('reloading Settings still shows the address', strpos($pg2, explode('.', $key2)[1]) !== false && strpos($pg2, 'Fixture &lt;b&gt;phone&lt;/b&gt;') !== false);
ck('the key itself is not stored in the clear', strpos(json_encode($cfg->query('SELECT * FROM widget_keys')->fetchAll(PDO::FETCH_ASSOC)), explode('.', $key2)[1]) === false);
$cfg = null;   // drop any write connection first, or Settings cannot update the database (SQLite lock)
$ro = new PDO('sqlite:' . "$site/data/openevse.db", null, null, array(PDO::SQLITE_ATTR_OPEN_FLAGS => PDO::SQLITE_OPEN_READONLY, PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION));
$st = $ro->prepare('SELECT id FROM widget_keys WHERE selector = ? AND revoked_at IS NULL'); $st->execute(array(explode('.', $key2)[0])); $wid = $st->fetchColumn(); $st = null; $ro = null;
ck('the new key has a row to turn off', $wid !== false && $wid !== '');
list($c, $h) = $curl('/settings.php?s=users', array('csrf' => $csrf($pg2), 'a' => 'widget_revoke', 'id' => (string)$wid));
ck('Turn off answers with a redirect back to Settings', $c === 303 && stripos($h, 'settings.php?s=users') !== false);
list($c) = $get('/widget/feed.php?k=' . $key2); ck('Settings-revoked key: 403 at once', $c === 403);
list($c) = $curl('/settings.php?s=users', array('a' => 'widget_add', 'label' => 'no csrf')); ck('making a key without the CSRF token is refused', $c >= 400);
$ro = new PDO('sqlite:' . "$site/data/openevse.db", null, null, array(PDO::SQLITE_ATTR_OPEN_FLAGS => PDO::SQLITE_OPEN_READONLY, PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION));
$n = (int)$ro->query("SELECT count(*) FROM widget_keys WHERE label = 'no csrf'")->fetchColumn(); $ro = null;
ck('no key was made without CSRF', $n === 0);
file_put_contents("$base/settings_users.html", $pg2);   // for the validator check (not a test)

proc_terminate($srv); proc_close($srv);
if (!getenv('KEEP')) exec('rm -rf ' . escapeshellarg($base)); else echo "kept $base\n";
echo $f ? "$f FAILED\n" : "ALL PASS\n"; exit($f ? 1 : 0);
