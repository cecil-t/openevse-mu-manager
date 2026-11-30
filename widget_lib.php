<?php
/******************************************************************************
 * widget_lib.php - the home-screen widget feed and card (widget/feed.php, widget/card.php).
 * A read-only JSON feed and an HTML card page for a phone home-screen widget.
 * Neither needs a login or a cookie: the address carries a widget key (?k=),
 * made in Settings > Users > Widget feed. The same key opens both pages.
 *  - A hash of the key is stored, plus an encrypted copy so Settings can show
 *    the address again (same pattern as a view-only link). Turn a key off in
 *    Settings and both pages stop at once. Keys made before the encrypted copy
 *    still work; Settings just cannot show their address.
 *  - It is separate from the view-only link: a widget key opens only these pages.
 *  - It never calls a unit and never changes MU Manager unit names or charger
 *    settings. Custom card names and the other card options are stored on the
 *    widget key (each key has its own), not on the charger. Numbers come
 *    from the load balancer's heartbeat (include_lb.php, rewritten every 5 s).
 *    If the heartbeat is old, every unit shows as unknown instead of old numbers.
 *  - It sends the widget numbers and unit names only: no addresses, logins,
 *    settings or history.
 ******************************************************************************/
require_once __DIR__ . '/auth_lib.php';      // oev_split_token(), oev_new_token(), oev_db(), settings_lib.php, db_path.php
require_once __DIR__ . '/include_lb.php';    // evse_lb_heartbeat(), evse_lb_units(), evse_lb_checkin_age()
require_once __DIR__ . '/volts_lib.php';     // evse_volts(): the one voltage rule
require_once __DIR__ . '/util_lib.php';      // oev_sess_ro()

define('OEV_WIDGET_STALE', 90);              // seconds: a unit (or the heartbeat) older than this shows as unknown
define('OEV_WIDGET_NAME_MAX', 15);           // custom card names: 2 lines at the narrowest 6-column card on a 412px-wide phone

function oev_widget_table($db){
	$db->exec('CREATE TABLE IF NOT EXISTS widget_keys (id INTEGER PRIMARY KEY, selector TEXT NOT NULL UNIQUE, token_hash TEXT NOT NULL, token_enc TEXT, label TEXT, created_at INTEGER, created_by INTEGER, revoked_at INTEGER, last_used_at INTEGER)');
	$cols = array_column($db->query('PRAGMA table_info(widget_keys)')->fetchAll(), 'name');
	if (!in_array('token_enc', $cols, true)) $db->exec('ALTER TABLE widget_keys ADD COLUMN token_enc TEXT');   // older tables: hash only; those keys still work, the address just cannot be shown again
	if (!in_array('card_opts', $cols, true)) $db->exec('ALTER TABLE widget_keys ADD COLUMN card_opts TEXT');   // per-key card options and custom names; never written to evses
}
// makes a key and stores its hash and an encrypted copy (same pattern as public_links), so Settings can show the address again
function oev_widget_mint($db, $label, $uid){
	oev_widget_table($db);
	list($sel, $val) = oev_new_token();
	$tok = "$sel.$val";
	$db->prepare('INSERT INTO widget_keys (selector, token_hash, token_enc, label, created_at, created_by) VALUES (?,?,?,?,?,?)')->execute(array($sel, hash('sha256', $val), oev_enc($tok), oev_widget_cut($label !== '' ? $label : 'Widget', 60), time(), $uid));
	return $tok;
}
function oev_widget_cut($s, $n){ return strlen($s) > $n ? substr($s, 0, $n) : $s; }   // no mbstring on the web PHP
function oev_widget_revoke($db, $id){ oev_widget_table($db); $db->prepare('UPDATE widget_keys SET revoked_at = ? WHERE id = ? AND revoked_at IS NULL')->execute(array(time(), (int)$id)); }
function oev_widget_keys($db){ oev_widget_table($db); return $db->query('SELECT id, label, created_at, last_used_at, token_enc FROM widget_keys WHERE revoked_at IS NULL ORDER BY id')->fetchAll(); }
// the stored key from token_enc, or '' if this row predates the encrypted copy (the key still works; Settings just cannot show it)
function oev_widget_token($row){
	if (!is_array($row) || empty($row['token_enc'])) return '';
	$t = oev_dec($row['token_enc']);
	return oev_split_token($t) ? $t : '';
}
// saved card options and custom names for this widget key (the link), or null if none are stored
function oev_widget_opts_load($row){
	if (!is_array($row) || !isset($row['card_opts']) || !is_string($row['card_opts']) || $row['card_opts'] === '') return null;
	$j = json_decode($row['card_opts'], true);
	if (!is_array($j)) return null;
	$cols = (int)($j['cols'] ?? 4); if ($cols < 1) $cols = 1; if ($cols > 6) $cols = 6;
	$rows = (int)($j['rows'] ?? 2); if ($rows < 1) $rows = 1; if ($rows > 4) $rows = 4;
	$selected = array();
	if (isset($j['selected']) && is_array($j['selected'])) {
		foreach ($j['selected'] as $id) $selected[(int)$id] = true;
	}
	$names = array();
	if (isset($j['names']) && is_array($j['names'])) {
		foreach ($j['names'] as $id => $n) $names[(int)$id] = oev_widget_custom_name_clean($n);
	}
	return array(
		'title' => !empty($j['title']),
		'sum' => !empty($j['sum']),
		'time' => !empty($j['time']),
		'compact' => !empty($j['compact']),
		'metric' => (($j['metric'] ?? '') === 'amps') ? 'amps' : 'kw',
		'cols' => $cols,
		'rows' => $rows,
		'panel' => !empty($j['panel']),
		'selected' => $selected,
		'names' => $names,
	);
}
// store this key's card options and custom names; does not change evses unit names
function oev_widget_opts_save($id, $opts){
	$id = (int)$id;
	if ($id < 1 || !is_array($opts)) return false;
	$selected = array();
	foreach ((array)($opts['selected'] ?? array()) as $uid => $on) {
		if ($on) $selected[] = (int)$uid;
	}
	$names = array();
	foreach ((array)($opts['names'] ?? array()) as $uid => $n) {
		$n = oev_widget_custom_name($n);
		if ($n !== '') $names[(string)((int)$uid)] = $n;
	}
	$payload = json_encode(array(
		'title' => !empty($opts['title']),
		'sum' => !empty($opts['sum']),
		'time' => !empty($opts['time']),
		'compact' => !empty($opts['compact']),
		'metric' => (($opts['metric'] ?? '') === 'amps') ? 'amps' : 'kw',
		'cols' => (int)$opts['cols'],
		'rows' => (int)$opts['rows'],
		'panel' => !empty($opts['panel']),
		'selected' => $selected,
		'names' => $names,
	));
	if ($payload === false) return false;
	try {
		oev_widget_table(oev_db());
		oev_db()->prepare('UPDATE widget_keys SET card_opts = ? WHERE id = ?')->execute(array($payload, $id));
		return true;
	} catch (Throwable $e) { return false; }
}

// the key row if the key is good and not turned off, else null. Reads on a read-only connection; the
// "last used" time is refreshed at most once an hour and never blocks the feed.
function oev_widget_check($k){
	$t = oev_split_token((string)$k);
	if (!$t) return null;
	try {
		$ro = oev_cfg_db_open(array(PDO::SQLITE_ATTR_OPEN_FLAGS => PDO::SQLITE_OPEN_READONLY, PDO::ATTR_TIMEOUT => 3, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC));
		$st = $ro->prepare('SELECT * FROM widget_keys WHERE selector = ? AND revoked_at IS NULL'); $st->execute(array($t[0])); $r = $st->fetch(); $st->closeCursor(); $st = null; $ro = null;   // closed before the write below, or the SELECT would hold a lock
	} catch (Throwable $e) { return null; }   // no table yet (no key was ever made), or the DB is busy: closed
	if (!$r || !hash_equals((string)$r['token_hash'], hash('sha256', $t[1]))) return null;
	if (time() - (int)$r['last_used_at'] > 3600 && !oev_cfg_maint()) { try { oev_db()->prepare('UPDATE widget_keys SET last_used_at = ? WHERE id = ?')->execute(array(time(), $r['id'])); } catch (Throwable $e) {} }
	return $r;
}

// enabled units: id, name and what the voltage rule needs (never the address or login), read-only, by name like the home page
function oev_widget_units(){
	$db = oev_cfg_db_open(array(PDO::SQLITE_ATTR_OPEN_FLAGS => PDO::SQLITE_OPEN_READONLY, PDO::ATTR_TIMEOUT => 3, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC));
	$have = array_column($db->query('PRAGMA table_info(evses)')->fetchAll(), 'name');
	$cols = array_values(array_intersect(array('id', 'name', 'loadgroupid', 'volts_override', 'voltmeter'), $have));
	$rows = $db->query('SELECT ' . implode(', ', $cols) . ' FROM evses WHERE enabled ORDER BY name')->fetchAll();
	$gname = array();
	try {
		foreach ($db->query('SELECT id, name FROM load_groups') as $g) $gname[(int)$g['id']] = (string)$g['name'];
	} catch (Throwable $e) {}
	$db = null;
	foreach ($rows as &$r) {
		$gid = !empty($r['loadgroupid']) ? (int)$r['loadgroupid'] : 0;
		$r['group_id'] = $gid;
		$r['group'] = ($gid && isset($gname[$gid]) && $gname[$gid] !== '') ? $gname[$gid] : '';
	}
	unset($r);
	return $rows;
}
// the name shown on a card: the MU Manager unit name, unchanged
function oev_widget_label($name){
	return (string)$name;
}
function oev_widget_custom_name_clean($v){
	$v = str_replace(array("\r", "\n", "\0"), '', is_string($v) ? $v : '');
	return trim($v);
}
// new or edited custom names are cut to the limit; already-stored names are left as-is and only cut on display
function oev_widget_custom_name($v){
	return oev_widget_cut(oev_widget_custom_name_clean($v), OEV_WIDGET_NAME_MAX);
}
// unit_state (level, volts) from the session logger, read-only; empty if unavailable
function oev_widget_ustate(){
	$o = array();
	try { $s = oev_sess_ro(1); foreach ($s->query('SELECT unit_id, level, volts FROM unit_state')->fetchAll(PDO::FETCH_ASSOC) as $r) $o[(int)$r['unit_id']] = $r; $s = null; } catch (Throwable $e) {}
	return $o;
}

// the feed's data. $units: oev_widget_units(); $hb: evse_lb_heartbeat() or null; $ustate: oev_widget_ustate()
function oev_widget_build($units, $hb, $ustate){
	$now = time();
	$fresh = is_array($hb) && !empty($hb['time']) && $now - (int)$hb['time'] <= OEV_WIDGET_STALE;
	if (is_array($hb)) $hb['fresh'] = $fresh;
	$byid = evse_lb_units($hb);   // heartbeat entry per unit id, only while the heartbeat is fresh
	$list = array(); $map = array(); $ch = 0; $pl = 0; $un = 0; $kw = 0.0;
	foreach ($units as $unit) {
		$id = (int)$unit['id']; $x = $byid[$id] ?? null;
		$u = array('id' => $id, 'name' => (string)$unit['name'], 'label' => oev_widget_label($unit['name']), 'group_id' => !empty($unit['group_id']) ? (int)$unit['group_id'] : (!empty($unit['loadgroupid']) ? (int)$unit['loadgroupid'] : 0), 'group' => (string)($unit['group'] ?? ''), 'status' => 'unknown', 'display' => '?', 'amps' => null, 'kw' => null, 'plugged' => null, 'pill' => '', 'pill_cls' => '', 'pill_title' => '');
		if (is_array($x) && $fresh) {
			$view = evse_lb_pill($x);
			$u['pill'] = $view['pill'];
			$u['pill_cls'] = $view['pill_cls'];
			$u['pill_title'] = $view['pill_title'];
			$u['plugged'] = $view['plugged'];
			$amps = isset($x['amps']) && is_numeric($x['amps']) ? (float)$x['amps'] : 0.0;
			$us = $ustate[$id] ?? array();
			$v = evse_volts($unit, $us['level'] ?? null); if ($v === null) $v = evse_volts_v($us['volts'] ?? null); if ($v === null) $v = 240;
			$u['amps'] = round($amps, 1);
			if ($view['charging']) {
				$k = $amps * $v / 1000; $kw += $k; $ch++;
				$u['status'] = 'charging'; $u['kw'] = round($k, 1); $u['display'] = sprintf('%.1f', $k);
			} elseif ($view['code'] === -1 && !$view['paused']) {
				$un++;
			} elseif ($u['plugged']) {
				$pl++; $u['status'] = 'plugged'; $u['kw'] = 0.0; $u['display'] = "\u{1F50C}";
			} else {
				$u['status'] = 'idle'; $u['kw'] = 0.0; $u['display'] = '-';
			}
		} else $un++;
		$list[] = $u; $map['u' . $id] = $u;
	}
	if (!$fresh || ($un && $un === count($units))) $sum = 'No recent data';
	else {
		$sum = $ch === 0 ? 'No vehicles charging' : ($ch . ' charging, ' . sprintf('%.1f', $kw) . ' kW');
		$pin = 0; foreach ($list as $x) if ($x['status'] !== 'unknown' && !empty($x['plugged'])) $pin++;   // all connected, charging too
		if ($pin) $sum .= " \u{00B7} " . $pin . ' plugged in';
		if ($un) $sum .= " \u{00B7} " . $un . ' unknown';
	}
	return array('ok' => true, 'stale' => !$fresh, 'age_s' => (is_array($hb) && !empty($hb['time'])) ? max(0, $now - (int)$hb['time']) : null,
		'updated' => (is_array($hb) && !empty($hb['time'])) ? date('g:i A', (int)$hb['time']) : null, 'time' => $now,
		'charging' => $ch, 'plugged_idle' => $pl, 'unknown' => $un, 'kw' => round($kw, 1), 'summary' => $sum, 'units' => $list, 'u' => $map);
}

function oev_widget_reply($code, $data){
	http_response_code($code);
	header('Content-Type: application/json; charset=utf-8');
	header('Cache-Control: no-store');
	header('Referrer-Policy: no-referrer');
	header('X-Content-Type-Options: nosniff');
	header('X-Robots-Tag: noindex, nofollow');
	echo json_encode($data); exit;
}
// widget/feed.php: GET or HEAD, https only, a good key, nothing else
// shared gate for feed.php and card.php. $deny($code, $msg) must send the answer and exit.
function oev_widget_open($deny){
	if (!in_array($_SERVER['REQUEST_METHOD'] ?? 'GET', array('GET', 'HEAD'), true)) { header('Allow: GET, HEAD'); $deny(405, 'GET only'); }
	if (!oev_https()) $deny(403, 'Use https');   // the key would travel in the clear
	if (oev_cfg_maint()) { header('Retry-After: 60'); $deny(503, 'Busy, try again'); }
	$k = $_GET['k'] ?? '';
	if (!is_string($k) || !oev_widget_check($k)) $deny(403, 'Not allowed');   // one answer for missing, wrong and turned-off keys
	try { $units = oev_widget_units(); } catch (Throwable $e) { $deny(503, 'Busy, try again'); }
	return oev_widget_build($units, evse_lb_heartbeat(), oev_widget_ustate());
}
function oev_widget_public_unit($u){
	$out = array();
	foreach (array('id', 'name', 'label', 'status', 'display', 'amps', 'kw', 'plugged', 'pill', 'pill_cls') as $k) $out[$k] = $u[$k] ?? null;
	return $out;
}
function oev_widget_serve(){
	$data = oev_widget_open(function($code, $msg){ oev_widget_reply($code, array('ok' => false, 'error' => $msg)); });
	foreach ($data['units'] as $i => $u) $data['units'][$i] = oev_widget_public_unit($u);
	foreach ($data['u'] as $k => $u) $data['u'][$k] = oev_widget_public_unit($u);
	oev_widget_reply(200, $data);
}

// ---- HTML card page (widget/card.php) ----

// preferred left-to-right order for this site; any other unit is appended in the feed's name order
function oev_widget_card_sort($units){
	// same grouping as the home page: load groups by id, then "No load group"; units by name inside a group
	$keyed = array();
	foreach (array_values($units) as $i => $u) {
		$gid = !empty($u['group_id']) ? (int)$u['group_id'] : 0;
		$name = (string)($u['name'] ?? $u['label'] ?? '');
		$id = (int)($u['id'] ?? 0);
		$keyed[] = array($gid === 0 ? PHP_INT_MAX : $gid, strtolower($name), $id, $i, $u);
	}
	usort($keyed, function($a, $b){
		if ($a[0] !== $b[0]) return $a[0] < $b[0] ? -1 : 1;
		$c = strcmp($a[1], $b[1]);
		if ($c !== 0) return $c;
		if ($a[2] !== $b[2]) return $a[2] < $b[2] ? -1 : 1;
		return $a[3] < $b[3] ? -1 : 1;
	});
	$out = array();
	foreach ($keyed as $row) $out[] = $row[4];
	return $out;
}

// options from the query string, falling back to this widget key's saved options.
// A GET form (cfg=1) omits unchecked boxes, so those are off, and is saved on the key.
// without cfg, saved values (or the built-in defaults) are used unless a flag is set explicitly.
function oev_widget_card_opts($units, $saved = null){
	$q = function($name){ $v = $_GET[$name] ?? null; return is_string($v) ? $v : null; };
	$cfg = ($q('cfg') === '1');
	$has = is_array($saved);
	$flag = function($name, $default_on) use ($cfg, $q, $has, $saved){
		$v = $q($name);
		if ($cfg) return $v === '1';
		if ($v === '0') return false;
		if ($v === '1') return true;
		if ($has) return !empty($saved[$name]);
		return $default_on;
	};
	$col_src = $q('cols'); if ($col_src === null && $has) $col_src = (string)(int)$saved['cols'];
	$row_src = $q('rows'); if ($row_src === null && $has) $row_src = (string)(int)$saved['rows'];
	$cols = (int)($col_src ?? 4); if ($cols < 1) $cols = 1; if ($cols > 6) $cols = 6;
	$rows = (int)($row_src ?? 2); if ($rows < 1) $rows = 1; if ($rows > 4) $rows = 4;
	$selected = array(); $any = false;
	foreach ($units as $u) { if ($q('u' . (int)$u['id']) !== null) $any = true; }
	$names = array();
	$saved_sel = ($has && isset($saved['selected']) && is_array($saved['selected'])) ? $saved['selected'] : null;
	foreach ($units as $u) {
		$id = (int)$u['id'];
		if ($cfg || $any) $selected[$id] = ($q('u' . $id) === '1');
		elseif ($saved_sel !== null) $selected[$id] = !empty($saved_sel[$id]);
		else $selected[$id] = true;
		if ($q('n' . $id) !== null) $names[$id] = oev_widget_custom_name($q('n' . $id));
		elseif ($has) $names[$id] = oev_widget_custom_name($saved['names'][$id] ?? '');
		else $names[$id] = '';
	}
	if ($cfg) $panel = ($q('opts') === '1');
	elseif ($q('opts') === '0') $panel = false;
	elseif ($q('opts') === '1') $panel = true;
	elseif ($has) $panel = !empty($saved['panel']);
	else $panel = true;
	$metric = $q('metric');
	if ($metric !== 'amps' && $metric !== 'kw') $metric = ($has && ($saved['metric'] ?? '') === 'amps') ? 'amps' : 'kw';
	return array(
		'cfg' => $cfg,
		'title' => $flag('title', true),
		'sum' => $flag('sum', true),
		'time' => $flag('time', true),
		'compact' => $flag('compact', false),
		'metric' => ($metric === 'amps') ? 'amps' : 'kw',
		'cols' => $cols,
		'rows' => $rows,
		'cap' => $cols * $rows,
		'panel' => $panel,
		'selected' => $selected,
		'names' => $names,
	);
}

function oev_widget_card_display_name($u, $opts){
	$id = (int)$u['id'];
	$custom = oev_widget_custom_name($opts['names'][$id] ?? '');
	if ($custom !== '') return $custom;
	if (isset($u['name']) && (string)$u['name'] !== '') return (string)$u['name'];
	return (string)($u['label'] ?? '');
}

// $shown: first N selected in display order, limited to cols x rows; $omitted is how many selected were left off
function oev_widget_card_pick($units, $opts){
	$chosen = array();
	foreach (oev_widget_card_sort($units) as $u) {
		if (!empty($opts['selected'][(int)$u['id']])) $chosen[] = $u;
	}
	$shown = array_slice($chosen, 0, (int)$opts['cap']);
	return array($shown, $chosen, count($chosen) - count($shown));
}

// fewest card columns that still fit every shown charger in the chosen rows, never more than the chosen cols
function oev_widget_card_grid_cols($shown, $cols, $rows){
	$cols = (int)$cols; if ($cols < 1) $cols = 1;
	$rows = (int)$rows; if ($rows < 1) $rows = 1;
	$n = is_array($shown) ? count($shown) : (int)$shown;
	$need = $n < 1 ? 1 : (int)(($n + $rows - 1) / $rows);
	if ($need > $cols) $need = $cols;
	return $need;
}

// summary line for the chargers actually on the widget (not ones left off by the size cap)
function oev_widget_card_tally($shown, $stale){
	if ($stale) return 'No recent data';
	if (!$shown) return 'No chargers selected';
	$ch = 0; $pl = 0; $un = 0; $kw = 0.0;
	foreach ($shown as $u) {
		if (($u['status'] ?? '') === 'charging') { $ch++; $kw += (float)$u['kw']; }
		elseif (($u['status'] ?? '') === 'unknown') $un++;
		if (($u['status'] ?? '') !== 'unknown' && !empty($u['plugged'])) $pl++;   // plugged in = every connected vehicle, charging or not
	}
	$sum = $ch === 0 ? 'No vehicles charging' : ($ch . ' charging, ' . sprintf('%.1f', $kw) . ' kW');
	if ($pl) $sum .= ' · ' . $pl . ' plugged in';
	if ($un) $sum .= ' · ' . $un . ' unknown';
	return $sum;
}

// a length tied to the widget container: $n percent of its width (also when height limits the size)
function oev_widget_vu($w, $h, $n){
	$vw = rtrim(rtrim(sprintf('%.4F', $n), '0'), '.');
	$k = rtrim(rtrim(sprintf('%.6F', $n / 100), '0'), '.');
	return 'min(' . $vw . 'vw, calc((100vh - 3vw) * ' . (int)$w . ' / ' . (int)$h . ' * ' . $k . '))';
}

function oev_widget_card_css(){
	$css = <<<'CSS'
html, body {
	height: 100%;
	text-size-adjust: 100%;
}
body {
	margin: 0;
	padding: 1.5vw;
	box-sizing: border-box;
	min-height: 100%;
	font-family: Arial, Helvetica, sans-serif;
	background: #e8e8e8;
	color: #666;
}
.frame {
	position: relative;
	display: block;
	box-sizing: border-box;
	margin: 0 auto;
	max-height: calc(100vh - 3vw);
	background: #e8e8e8;
	border-radius: 16px;
	overflow: hidden;
}
.stage {
	position: absolute;
	inset: 0;
	display: flex;
	flex-direction: column;
	justify-content: center;
	box-sizing: border-box;
	padding: 0.5% 1.2% 2.6% 1.2%;
	min-height: 0;
}
.top {
	display: grid;
	grid-template-columns: minmax(48px, 1fr) auto minmax(48px, 1fr);
	align-items: center;
	flex: 0 0 auto;
	box-sizing: border-box;
	height: max(13%, 48px);
	margin: 0;
	padding: 0 0 0.1em 0.2em;
}
.when {
	justify-self: start;
	align-self: center;
	margin: 0;
	padding: 0;
	color: #666;
	line-height: 1.2;
	white-space: nowrap;
}
.corner {
	justify-self: end;
	align-self: start;
	width: 48px;
	height: 48px;
	min-width: 48px;
}
.header {
	justify-self: center;
	text-align: center;
	padding: 0;
	color: #333;
	font-family: Arial, Helvetica, sans-serif;
	min-width: 0;
}
.header h1 {
	padding-bottom: 0.05em;
	color: teal;
	font-weight: normal;
	text-align: center;
	margin: 0;
	line-height: 1.05;
}
.header h1 span {
	font-weight: bold;
	color: #000;
	text-shadow: 1px 1px #c4c4c4;
}
.header h1 a {
	color: inherit;
	text-decoration: none;
}
.header .sub {
	padding-left: 0;
	font-weight: bold;
	color: #666;
	margin: -0.4em 0 0 0;
	text-align: center;
}
.board {
	flex: 0 0 auto;
	min-height: 0;
}
.rows-1 .board { height: 48%; }
.rows-2 .board { height: 62%; }
.rows-3 .board { height: 68%; }
.rows-4 .board { height: 72%; }
.cards {
	display: flex;
	flex-wrap: wrap;
	align-content: center;
	justify-content: flex-start;
	list-style-type: none;
	margin: 0;
	padding: 0;
	width: 100%;
	height: 100%;
}
.slot {
	display: flex;
	box-sizing: border-box;
	padding: 0.3em;
}
.cards.cols-1 .slot { width: 100%; }
.cards.cols-2 .slot { width: 50%; }
.cards.cols-3 .slot { width: 33.33%; }
.cards.cols-4 .slot { width: 25%; }
.cards.cols-5 .slot { width: 20%; }
.cards.cols-6 .slot { width: 16.66%; }
.cards.rows-1 .slot { height: 100%; }
.cards.rows-2 .slot { height: 50%; }
.cards.rows-3 .slot { height: 33.33%; }
.cards.rows-4 .slot { height: 25%; }
.slot .slidebox,
.slot .card {
	display: flex;
	flex-direction: column;
	align-items: stretch;
	justify-content: flex-start;
	box-sizing: border-box;
	width: 100%;
	height: 100%;
	margin: 0;
	padding: 0;
	overflow: hidden;
	min-width: 0;
	background: #fff;
	border: 1px solid #ccc;
	border-radius: 10px;
	box-shadow: 0 1px 3px rgba(0, 0, 0, 0.18);
	text-align: center;
}
.name {
	display: block;
	box-sizing: border-box;
	width: 100%;
	margin: 0;
	padding: 0.28em 0.3em;
	background: #00706f;
	color: #fff;
	font-weight: bold;
	overflow: hidden;
	overflow-wrap: break-word;
	line-height: 1.15;
	max-height: 2.86em;
	white-space: normal;
	flex: 0 0 auto;
}
.val {
	display: flex;
	flex-direction: column;
	align-items: center;
	justify-content: center;
	flex: 1 1 auto;
	font-weight: bold;
	line-height: 1;
	color: #333;
	padding: 0.15em 0.2em;
	min-height: 0;
}
.num {
	display: block;
	height: 1em;
	line-height: 1;
}
.unit {
	display: block;
	font-size: 0.40em;
	font-weight: bold;
	line-height: 1.2;
	height: 1.2em;
	margin-top: 0.15em;
}
.chgrow {
	display: flex;
	flex-direction: row;
	align-items: center;
	justify-content: center;
	gap: 0.15em;
	min-width: 0;
	max-width: 100%;
}
.chg {
	display: flex;
	flex-direction: column;
	align-items: center;
	justify-content: center;
	min-width: 0;
}
.chgrow .plug {
	flex: 0 0 auto;
	display: flex;
	align-items: center;
}
.chgrow .plug svg {
	display: block;
	width: 0.5em;
	height: 0.5em;
	margin: 0;
}
.charging .val { color: teal; }
.charging .val .plug { color: #333; }
.stale .val { color: #c06000; }
.strow {
	display: flex;
	align-items: center;
	justify-content: center;
	flex: 0 0 auto;
	max-width: 100%;
	min-width: 0;
	gap: 0.25em;
	font-weight: bold;
	line-height: 1.15;
}
.strow .plug {
	flex: 0 0 auto;
	display: flex;
	align-items: center;
}
.strow .plug svg {
	display: block;
	width: 1em;
	height: 1em;
	margin: 0;
}
.st {
	display: inline-block;
	box-sizing: border-box;
	max-width: 100%;
	min-width: 0;
	padding: 0.12em 0.4em;
	border-radius: 0.8em;
	background: rgba(136, 136, 136, 0.16);
	color: #555;
	font-weight: bold;
	font-style: normal;
	line-height: 1.15;
	overflow-wrap: break-word;
	text-align: center;
}
.st.s1 { background: rgba(0, 170, 0, 0.15); color: #060; }
.st.s2 { background: rgba(184, 224, 74, 0.28); color: #3d5208; }
.st.s3 { background: rgba(0, 170, 170, 0.18); color: #045a5a; }
.st.s254, .st.s255 { background: rgba(136, 34, 221, 0.13); color: #5a1a96; }
.st.serr { background: rgba(255, 34, 34, 0.13); color: #a11; }
.num svg {
	display: block;
	width: 0.85em;
	height: 0.85em;
	margin: 0 auto;
}
.oev-foot, .foot {
	box-sizing: border-box;
	flex: 0 0 auto;
	height: 12%;
	background: #f6f6f6;
	border: 1px solid #ccc;
	border-radius: 8px;
	box-shadow: 0 1px 3px rgba(0, 0, 0, 0.18);
	margin: 0;
	padding: 0 0.5em;
	color: #444;
	line-height: 1.1;
	font-family: Arial, Helvetica, sans-serif;
	display: flex;
	align-items: center;
}
.foot p {
	margin: 0;
	overflow: hidden;
	text-overflow: ellipsis;
	white-space: nowrap;
	width: 100%;
}
body.compact .name { padding: 0.2em 0.25em; max-height: 2.7em; }
body.compact .top { padding-bottom: 0; }
body.compact .slot { padding: 0.2em; }
body.compact .foot { padding: 0 0.4em; }
.options {
	background: #fff;
	border: 1px solid #ccc;
	border-radius: 10px;
	box-shadow: 0 1px 3px rgba(0, 0, 0, 0.18);
	margin-top: 12px;
	padding: 12px 14px 14px 14px;
	color: #333;
	font-family: Arial, Helvetica, sans-serif;
	font-size: 16px;
	line-height: 1.4;
	text-align: left;
	max-width: 52em;
	margin-left: auto;
	margin-right: auto;
}
.options h2 {
	font-size: 18px;
	margin: 0 0 8px 0;
	color: #333;
}
.options fieldset {
	border: 1px solid #ccc;
	border-radius: 8px;
	margin: 0 0 10px 0;
	padding: 8px 10px 8px 10px;
}
.options legend {
	padding: 0 4px 0 4px;
	color: #333;
}
.options label {
	display: inline-block;
	margin: 3px 12px 3px 0;
}
.options .gname {
	font-weight: bold;
	margin: 12px 0 6px 0;
	color: #333;
}
.options .crow {
	display: grid;
	grid-template-columns: minmax(0, 1fr) auto;
	align-items: center;
	margin: 0 0 6px 0;
}
.options .crow label {
	display: block;
	margin: 0 8px 0 0;
	min-width: 0;
	overflow-wrap: break-word;
}
.options .crow input[type="text"] {
	box-sizing: content-box;
	width: 14ch;
	max-width: 14ch;
	justify-self: end;
	font-size: 16px;
	padding: 3px 6px 3px 6px;
}
.options .note {
	color: #666;
	margin: 0 0 8px 0;
}
.options .warn {
	color: #a11;
	margin: 0 0 8px 0;
}
.options button {
	font-size: 17px;
	padding: 7px 22px 7px 22px;
	margin: 6px 0 0 0;
	border: 1px solid #00706f;
	border-radius: 5px;
	background: #00706f;
	color: #fff;
}
CSS;
	// One UI 4x6 cells are about 5:6 (slightly taller than square). A cols x rows widget is (5*cols):(6*rows); 4x2 is 5:3.
	for ($c = 1; $c <= 6; $c++) {
		for ($r = 1; $r <= 4; $r++) {
			$w = 5 * $c;
			$h = 6 * $r;
			$sel = '.size-' . $c . 'x' . $r;
			$css .= $sel . ' {' . "\n"
				. "\t" . 'aspect-ratio: ' . $w . ' / ' . $h . ';' . "\n"
				. "\t" . 'width: min(100%, calc((100vh - 3vw) * ' . $w . ' / ' . $h . '));' . "\n"
				. '}' . "\n"
				. $sel . ' .stage { font-size: ' . oev_widget_vu($w, $h, 1) . '; }' . "\n"
				. $sel . ' .when { font-size: ' . oev_widget_vu($w, $h, 4) . '; }' . "\n"
				. $sel . ' .header h1 { font-size: ' . oev_widget_vu($w, $h, 4.5) . '; }' . "\n"
				. $sel . ' .header .sub { font-size: ' . oev_widget_vu($w, $h, 1.6) . '; }' . "\n"
				. $sel . ' .name { font-size: ' . oev_widget_vu($w, $h, 3.0) . '; }' . "\n"
				. $sel . ' .strow { font-size: ' . oev_widget_vu($w, $h, 2.65) . '; }' . "\n"
				. $sel . ' .val { font-size: ' . oev_widget_vu($w, $h, 5.0) . '; }' . "\n"
				. $sel . ' .oev-foot, ' . $sel . ' .foot { font-size: ' . oev_widget_vu($w, $h, 4.4) . '; }' . "\n"
				. 'body.compact ' . $sel . ' .header h1 { font-size: ' . oev_widget_vu($w, $h, 3.8) . '; }' . "\n"
				. 'body.compact ' . $sel . ' .header .sub { font-size: ' . oev_widget_vu($w, $h, 1.4) . '; }' . "\n"
				. 'body.compact ' . $sel . ' .when { font-size: ' . oev_widget_vu($w, $h, 3.4) . '; }' . "\n"
				. 'body.compact ' . $sel . ' .strow { font-size: ' . oev_widget_vu($w, $h, 2.35) . '; }' . "\n"
				. 'body.compact ' . $sel . ' .val { font-size: ' . oev_widget_vu($w, $h, 4.2) . '; }' . "\n"
				. 'body.compact ' . $sel . ' .name { font-size: ' . oev_widget_vu($w, $h, 2.6) . '; }' . "\n"
				. 'body.compact ' . $sel . ' .oev-foot, body.compact ' . $sel . ' .foot { font-size: ' . oev_widget_vu($w, $h, 3.8) . '; }' . "\n";
		}
	}
	return $css;
}

function oev_widget_card_doc($body, $class = ''){
	$css = oev_widget_card_css();
	$attr = $class !== '' ? ' class="' . h($class) . '"' : '';
	return '<!DOCTYPE html>' . "\n" . '<html lang="en" style="-webkit-text-size-adjust:100%">' . "\n" . '<head>' . "\n"
		. '<meta charset="utf-8">' . "\n"
		. '<meta name="viewport" content="width=device-width, initial-scale=1">' . "\n"
		. '<meta name="robots" content="noindex, nofollow">' . "\n"
		. '<title>' . h(function_exists('oev_site_name') ? oev_site_name() : 'OpenEVSE MU Manager') . '</title>' . "\n"
		. '<style>' . "\n" . $css . '</style>' . "\n" . '</head>' . "\n"
		. '<body' . $attr . '>' . "\n" . $body . '</body>' . "\n" . '</html>' . "\n";
}

function oev_widget_card_reply($code, $html){
	http_response_code($code);
	header('Content-Type: text/html; charset=utf-8');
	header('Cache-Control: no-store');
	header('Referrer-Policy: no-referrer');
	header('X-Content-Type-Options: nosniff');
	header('X-Robots-Tag: noindex, nofollow');
	if ((int)$code === 200) header('Refresh: 60');
	echo $html; exit;
}
function oev_widget_card_err($code, $msg){
	oev_widget_card_reply($code, oev_widget_card_doc('<div class="slidebox">' . "\n" . '<p>' . h($msg) . '</p>' . "\n" . '</div>' . "\n"));
}

function oev_widget_card_plug(){
	return '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" width="24" height="24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M9 2v5M15 2v5"/><path d="M6 7h12v4a6 6 0 0 1-12 0z" fill="currentColor"/><path d="M12 17v2a3 3 0 0 0 3 3h3"/></svg>';
}

// the OpenEVSE title, optionally a plain link to the MU Manager home page (slash form, no widget key)
function oev_widget_title_html($home){
	$t = 'Open<span>EVSE</span>';
	$home = is_string($home) ? $home : '';
	if ($home !== '') $t = '<a href="' . h($home) . '">' . $t . '</a>';
	return '<h1>' . $t . '</h1>';
}

function oev_widget_pill_cls($c){
	return in_array($c, array('s1', 's2', 's3', 's254', 's255', 'serr'), true) ? $c : 'serr';
}

// the value area: kW/amps while charging (with a plug when a vehicle is connected); other states use the dashboard status pill and a plug when connected
function oev_widget_card_val($u, $opts){
	$lab = oev_widget_card_display_name($u, $opts);
	$pill = (string)($u['pill'] ?? '');
	$pcls = oev_widget_pill_cls((string)($u['pill_cls'] ?? ''));
	$ptitle = (string)($u['pill_title'] ?? '');
	$plugged = !empty($u['plugged']);
	$st = (string)($u['status'] ?? '');
	$row = '';
	if ($pill !== '') {
		$plug = $plugged ? '<span class="plug" title="EV Connected">' . oev_widget_card_plug() . '</span>' : '';
		$row = '<span class="strow">' . $plug . '<span class="st ' . h($pcls) . '"' . ($ptitle !== '' ? ' title="' . h($ptitle) . '"' : '') . '>' . h($pill) . '</span></span>';
	}
	// charging keeps kW/A (no Charging pill, which would clip the value on a 4x2 / 6-column card) and shows the plug when connected
	if ($st === 'charging') {
		if ($opts['metric'] === 'amps') {
			$num = sprintf('%.1f', (float)$u['amps']);
			$unit = 'A';
			$aria = $lab . ', charging ' . $num . ' A';
		} else {
			$num = sprintf('%.1f', (float)$u['kw']);
			$unit = 'kW';
			$aria = $lab . ', charging ' . $num . ' kW';
		}
		if ($plugged) $aria .= ', connected';
		$plug = $plugged ? '<span class="plug" title="EV Connected">' . oev_widget_card_plug() . '</span>' : '';
		$val = '<span class="chgrow">' . $plug . '<span class="chg"><span class="num">' . h($num) . '</span><span class="unit">' . h($unit) . '</span></span></span>';
		return array('html' => $val, 'aria' => $aria, 'class' => 'charging');
	}
	if ($row !== '') {
		$aria = $lab . ', ' . $pill . ($plugged ? ', connected' : '');
		$cls = ($st === 'unknown') ? 'stale' : ($st === 'plugged' ? 'plugged' : 'idle');
		return array('html' => $row, 'aria' => $aria, 'class' => $cls);
	}
	if ($st === 'unknown') return array('html' => '<span class="num">?</span><span class="unit"></span>', 'aria' => $lab . ', no recent data', 'class' => 'stale');
	return array('html' => '<span class="num">-</span><span class="unit"></span>', 'aria' => $lab . ', not connected', 'class' => 'idle');
}

function oev_widget_card_html($data, $opts, $k = ''){
	list($shown, $chosen, $omitted) = oev_widget_card_pick($data['units'], $opts);
	$stale = !empty($data['stale']);
	$sum = oev_widget_card_tally($shown, $stale);
	if ($omitted > 0) $sum .= ' · showing ' . count($shown) . ' of ' . count($chosen) . ' selected';
	$site = function_exists('oev_site_name') ? oev_site_name() : 'OpenEVSE MU Manager';
	$sub = trim((string)preg_replace('/^\s*open\s*evse\b[\s:-]*/i', '', $site));
	if ($sub === '') $sub = $site;
	$cols = (int)$opts['cols']; $rows = (int)$opts['rows']; $cap = (int)$opts['cap'];
	$card_cols = oev_widget_card_grid_cols($shown, $cols, $rows);
	$home = function_exists('oev_site_url') ? oev_site_url() : '';
	$when = ($opts['time'] && !empty($data['updated'])) ? (string)$data['updated'] : '';
	$class = ($opts['panel'] ? 'configure' : 'widget') . (!empty($opts['compact']) ? ' compact' : '');

	$out = '';
	$out .= '<div class="frame size-' . $cols . 'x' . $rows . ' cols-' . $cols . ' rows-' . $rows . '">' . "\n";
	$out .= '<div class="stage">' . "\n";
	if ($opts['title'] || $when !== '') {
		$out .= '<div class="top">' . "\n";
		if ($when !== '') $out .= '<p class="when">' . h($when) . '</p>' . "\n";
		else $out .= '<span class="when" aria-hidden="true"></span>' . "\n";
		if ($opts['title']) {
			$out .= '<div class="header">' . "\n" . oev_widget_title_html($home) . "\n"
				. '<p class="sub">' . h($sub) . '</p>' . "\n" . '</div>' . "\n";
		} else $out .= '<span class="header" aria-hidden="true"></span>' . "\n";
		$out .= '<span class="corner" aria-hidden="true"></span>' . "\n";
		$out .= '</div>' . "\n";
	}
	$out .= '<div class="board">' . "\n";
	$out .= '<ul class="cards cols-' . $card_cols . ' rows-' . $rows . '">' . "\n";
	$slots = $card_cols * $rows;
	for ($i = 0; $i < $slots; $i++) {
		if (!isset($shown[$i])) {
			$out .= '<li class="slot empty" aria-hidden="true"><span class="vacant"></span></li>' . "\n";
			continue;
		}
		$u = $shown[$i];
		$lab = oev_widget_card_display_name($u, $opts);
		$cell = oev_widget_card_val($u, $opts);
		$out .= '<li class="slot" aria-label="' . h($cell['aria']) . '"><div class="slidebox card ' . h($cell['class']) . '"><span class="name">' . h($lab) . '</span><span class="val">' . $cell['html'] . '</span></div></li>' . "\n";
	}
	$out .= '</ul>' . "\n" . '</div>' . "\n";
	if ($opts['sum'] || (!$shown && !$opts['title'] && $when === '')) {
		$out .= '<footer class="oev-foot foot">' . "\n" . '<p>' . h($sum) . '</p>' . "\n" . '</footer>' . "\n";
	}
	$out .= '</div>' . "\n" . '</div>' . "\n";

	if ($opts['panel']) {
		$chk = function($name, $on){ return '<input type="checkbox" name="' . h($name) . '" id="opt-' . h($name) . '" value="1"' . ($on ? ' checked' : '') . '>'; };
		$sel = function($name, $max, $cur){
			$s = '<select name="' . $name . '" id="' . $name . '">' . "\n";
			for ($i = 1; $i <= $max; $i++) $s .= '<option value="' . $i . '"' . ($i === $cur ? ' selected' : '') . '>' . $i . '</option>' . "\n";
			return $s . '</select>';
		};
		$out .= '<form id="opts" class="options" method="get" action="card.php">' . "\n";
		$out .= '<input type="hidden" name="k" value="' . h($k) . '">' . "\n";
		$out .= '<input type="hidden" name="cfg" value="1">' . "\n";
		$out .= '<h2>Widget options</h2>' . "\n";
		$out .= '<p class="note">The address in your browser is what you paste into a home-screen widget app. Custom names and these other options are saved with this widget link (the widget key), not with the charger, and they do not change MU Manager unit names. Each widget key has its own. Hide this panel first so the widget shows only the cards. Add &amp;opts=1 to the end of the widget link\'s querystring if you need this panel back.</p>' . "\n";
		$out .= '<fieldset>' . "\n" . '<legend>Display</legend>' . "\n" . '<p>' . "\n";
		$out .= '<label>' . $chk('title', $opts['title']) . ' Show title</label>' . "\n";
		$out .= '<label>' . $chk('sum', $opts['sum']) . ' Show summary</label>' . "\n";
		$out .= '<label>' . $chk('time', $opts['time']) . ' Show updated time</label>' . "\n";
		$out .= '<label>' . $chk('compact', $opts['compact']) . ' Smaller text</label>' . "\n";
		$out .= '</p>' . "\n" . '<p>' . "\n" . '<span>Values</span>' . "\n";
		$out .= '<label><input type="radio" name="metric" id="opt-kw" value="kw"' . ($opts['metric'] !== 'amps' ? ' checked' : '') . '> kW</label>' . "\n";
		$out .= '<label><input type="radio" name="metric" id="opt-amps" value="amps"' . ($opts['metric'] === 'amps' ? ' checked' : '') . '> Amps</label>' . "\n";
		$out .= '</p>' . "\n" . '<p>' . "\n";
		$out .= '<label for="cols">Columns</label>' . "\n" . $sel('cols', 6, $cols) . "\n";
		$out .= '<label for="rows">Rows</label>' . "\n" . $sel('rows', 4, $rows) . "\n";
		$out .= '</p>' . "\n";
		$times = $cols . '×' . $rows;
		$out .= '<p class="note">This ' . h($times) . ' size is a fixed widget container: ' . (int)$cols . ' launcher cells wide by ' . (int)$rows . ' tall. That container never changes when you hide the title or summary or turn a charger off. If fewer chargers are shown than the grid holds, the cards use fewer columns so they get wider; card height stays based on the number of rows. The widget holds up to ' . $cap . ' charger' . ($cap === 1 ? '' : 's') . '.</p>' . "\n";
		if ($omitted > 0) {
			$out .= '<p class="warn">Only the first ' . count($shown) . ' selected charger' . (count($shown) === 1 ? ' is' : 's are') . ' shown. '
				. $omitted . ' selected charger' . ($omitted === 1 ? ' is' : 's are') . ' left off so the cards stay readable. The summary counts only the chargers on the widget.</p>' . "\n";
		}
		$out .= '</fieldset>' . "\n";
		$out .= '<fieldset>' . "\n" . '<legend>Chargers to include</legend>' . "\n";
		$out .= '<p class="note">The summary line counts only the chargers that are included (and not left off by the size cap). A blank custom name uses the MU Manager unit name. Custom name (max ' . (int)OEV_WIDGET_NAME_MAX . ' characters).</p>' . "\n";
		$groups = array();
		foreach (oev_widget_card_sort($data['units']) as $u) {
			$gid = !empty($u['group_id']) ? (int)$u['group_id'] : 0;
			$g = $gid ? ((string)($u['group'] ?? '') !== '' ? (string)$u['group'] : 'Load group ' . $gid) : 'No load group';
			$groups[$gid]['name'] = $g;
			$groups[$gid]['units'][] = $u;
		}
		foreach ($groups as $gid => $g) {
			$out .= '<p class="gname">' . h($g['name']) . '</p>' . "\n";
			foreach ($g['units'] as $u) {
				$id = (int)$u['id']; $on = !empty($opts['selected'][$id]);
				$real = (string)($u['name'] ?? $u['label'] ?? '');
				$custom = (string)($opts['names'][$id] ?? '');
				$out .= '<p class="crow">' . "\n";
				$out .= '<label><input type="checkbox" name="u' . $id . '" id="u' . $id . '" value="1"' . ($on ? ' checked' : '') . ' data-unit="' . $id . '"> ' . h($real) . '</label>' . "\n";
				$out .= '<input type="text" name="n' . $id . '" id="n' . $id . '" value="' . h($custom) . '" maxlength="' . (int)OEV_WIDGET_NAME_MAX . '" size="' . (int)OEV_WIDGET_NAME_MAX . '" aria-label="Custom name for ' . h($real) . '">' . "\n";
				$out .= '</p>' . "\n";
			}
		}
		$out .= '</fieldset>' . "\n";
		$out .= '<fieldset>' . "\n" . '<legend>Options panel</legend>' . "\n" . '<p>' . "\n";
		$out .= '<label><input type="radio" name="opts" id="opt-opts-1" value="1" checked> Show this panel</label>' . "\n";
		$out .= '<label><input type="radio" name="opts" id="opt-opts-0" value="0"> Hide this panel in the widget</label>' . "\n";
		$out .= '</p>' . "\n" . '</fieldset>' . "\n";
		$out .= '<p><button type="submit">Update widget</button></p>' . "\n";
		$out .= '</form>' . "\n";
		$out .= '<script>' . "\n"
			. '(function () {' . "\n"
			. 'var f = document.getElementById("opts");' . "\n"
			. 'if (!f) return;' . "\n"
			. 'function cap() {' . "\n"
			. 'var c = parseInt(f.cols.value, 10) || 4;' . "\n"
			. 'var r = parseInt(f.rows.value, 10) || 2;' . "\n"
			. 'var max = c * r;' . "\n"
			. 'var boxes = f.querySelectorAll("input[data-unit]");' . "\n"
			. 'var n = 0;' . "\n"
			. 'var i;' . "\n"
			. 'for (i = 0; i < boxes.length; i++) {' . "\n"
			. 'if (boxes[i].checked) n++;' . "\n"
			. '}' . "\n"
			. 'for (i = 0; i < boxes.length; i++) {' . "\n"
			. 'if (boxes[i].checked) boxes[i].disabled = false;' . "\n"
			. 'else boxes[i].disabled = n >= max;' . "\n"
			. '}' . "\n"
			. '}' . "\n"
			. 'f.addEventListener("change", cap);' . "\n"
			. 'cap();' . "\n"
			. '})();' . "\n"
			. '</script>' . "\n";
	}
	return oev_widget_card_doc($out, $class);
}

function oev_widget_card_serve(){
	$data = oev_widget_open(function($code, $msg){ oev_widget_card_err($code, $msg); });
	$k = is_string($_GET['k'] ?? null) ? $_GET['k'] : '';
	$row = oev_widget_check($k);
	$opts = oev_widget_card_opts($data['units'], oev_widget_opts_load($row));
	if (!empty($opts['cfg']) && $row && !oev_cfg_maint()) oev_widget_opts_save((int)$row['id'], $opts);
	oev_widget_card_reply(200, oev_widget_card_html($data, $opts, $k));
}

// ---- native app (widget/cards.php and widget/pair.php) ----

// what widget/card.php draws, as data for a native home-screen widget: the same picked chargers, card columns,
// display names, status pills, kW or amps and summary, from this key's saved options. Nothing is saved here.
function oev_widget_cards_data($data, $opts){
	list($shown, $chosen, $omitted) = oev_widget_card_pick($data['units'], $opts);
	$stale = !empty($data['stale']);
	$sum = oev_widget_card_tally($shown, $stale);
	if ($omitted > 0) $sum .= ' · showing ' . count($shown) . ' of ' . count($chosen) . ' selected';
	$site = function_exists('oev_site_name') ? oev_site_name() : 'OpenEVSE MU Manager';
	$sub = trim((string)preg_replace('/^\s*open\s*evse\b[\s:-]*/i', '', $site));
	if ($sub === '') $sub = $site;
	$cards = array();
	foreach ($shown as $u) {
		$st = (string)($u['status'] ?? '');
		$c = array('id' => (int)$u['id'], 'name' => oev_widget_card_display_name($u, $opts), 'status' => $st,
			'pill' => (string)($u['pill'] ?? ''), 'pill_cls' => ((string)($u['pill'] ?? '') !== '') ? oev_widget_pill_cls((string)($u['pill_cls'] ?? '')) : '',
			'plugged' => !empty($u['plugged']), 'num' => '', 'unit' => '',
			'link' => 'unit.php?unitid=' . (int)$u['id']);   // the unit details page, relative to the site (the app opens it on a card tap)
		if ($st === 'charging') {
			if ($opts['metric'] === 'amps') { $c['num'] = sprintf('%.1f', (float)$u['amps']); $c['unit'] = 'A'; }
			else { $c['num'] = sprintf('%.1f', (float)$u['kw']); $c['unit'] = 'kW'; }
		} elseif ($c['pill'] === '') $c['num'] = ($st === 'unknown') ? '?' : '-';
		$cards[] = $c;
	}
	return array('ok' => true, 'stale' => $stale, 'updated' => ($opts['time'] && !empty($data['updated'])) ? (string)$data['updated'] : '',
		'time' => (int)$data['time'], 'site' => $site, 'sub' => $sub, 'home' => function_exists('oev_site_url') ? oev_site_url() : '',
		'title' => (bool)$opts['title'], 'sum' => (bool)$opts['sum'], 'compact' => (bool)$opts['compact'], 'metric' => $opts['metric'],
		'cols' => (int)$opts['cols'], 'rows' => (int)$opts['rows'], 'card_cols' => oev_widget_card_grid_cols($shown, $opts['cols'], $opts['rows']),
		'summary' => $sum, 'omitted' => $omitted, 'cards' => $cards);
}
// widget/cards.php: same gate as feed.php and card.php (GET or HEAD, https, a good key), JSON out
function oev_widget_cards_serve(){
	$data = oev_widget_open(function($code, $msg){ oev_widget_reply($code, array('ok' => false, 'error' => $msg)); });
	$k = is_string($_GET['k'] ?? null) ? $_GET['k'] : '';
	$saved = oev_widget_opts_load(oev_widget_check($k));
	$q = $_GET; $_GET = array('k' => $k);   // saved options only: the app never overrides them in the address
	$opts = oev_widget_card_opts($data['units'], $saved);
	$_GET = $q;
	oev_widget_reply(200, oev_widget_cards_data($data, $opts));
}

// widget/pair.php: the Android app gets a widget key for the admin who is logged in inside the app.
// GET: who is logged in, plus the CSRF value for the POST. POST (CSRF + X-Requested-With header): the app's
// current key back if it still works, else a new key labelled for the app. Keys are the normal widget keys:
// listed in Settings > Users > Home-screen widget and turned off there.
function oev_widget_app_label($device){
	$d = trim((string)preg_replace('/[^A-Za-z0-9 ._()+-]/', '', is_string($device) ? $device : ''));
	return 'Android app' . ($d !== '' ? ' (' . oev_widget_cut($d, 40) . ')' : '');
}
function oev_widget_pair_serve(){
	header('Cache-Control: no-store');
	header('X-Robots-Tag: noindex, nofollow');
	$m = $_SERVER['REQUEST_METHOD'] ?? 'GET';
	if ($m !== 'GET' && $m !== 'POST') { header('Allow: GET, POST'); oev_widget_reply(405, array('ok' => false, 'error' => 'GET or POST only')); }
	if (!oev_https()) oev_widget_reply(403, array('ok' => false, 'error' => 'Use https'));
	$u = oev_require('view', true);   // 401 JSON if not logged in; view-only links are refused
	if (($u['role'] ?? '') !== 'admin') oev_widget_reply(403, array('ok' => false, 'error' => 'Only an admin login can connect the widget.'));
	if ($m === 'GET') oev_widget_reply(200, array('ok' => true, 'user' => oev_user_name($u), 'csrf' => oev_csrf_token()));
	if (($_SERVER['HTTP_X_REQUESTED_WITH'] ?? '') !== 'OEMU-App' || !oev_csrf_ok()) oev_widget_reply(400, array('ok' => false, 'error' => 'Expired, try again'));
	if (oev_cfg_maint()) { header('Retry-After: 60'); oev_widget_reply(503, array('ok' => false, 'error' => 'Busy, try again')); }
	$cur = $_POST['key'] ?? '';
	if (is_string($cur) && $cur !== '' && oev_widget_check($cur)) $tok = $cur;
	else {
		try { $tok = oev_widget_mint(oev_db(), oev_widget_app_label($_POST['device'] ?? ''), (int)$u['id']); }
		catch (Throwable $e) { oev_widget_reply(503, array('ok' => false, 'error' => 'Busy, try again')); }
	}
	oev_widget_reply(200, array('ok' => true, 'reused' => $tok === $cur, 'key' => $tok));
}
