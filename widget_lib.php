<?php
/******************************************************************************
 * widget_lib.php - the home-screen widget feed (widget/feed.php).
 * One small read-only JSON page for an Android widget (KWGT) or any other app
 * that can fetch a web address. It needs no login and sets no cookie: the
 * address carries a widget key (?k=), made in Settings > Users > Widget feed.
 *  - Only a hash of the key is stored (openevse.db `widget_keys`), so the key is
 *    shown once, when it is made. Turn a key off in Settings and it stops at once.
 *  - It is separate from the view-only link: a widget key opens only this feed.
 *  - Read only: it never calls a unit and never writes a setting. Numbers come
 *    from the load balancer's heartbeat (include_lb.php, rewritten every 5 s).
 *    If the heartbeat is old, every unit shows "unknown" instead of old numbers.
 *  - It sends the widget numbers and unit names only: no addresses, logins,
 *    settings or history.
 ******************************************************************************/
require_once __DIR__ . '/auth_lib.php';      // oev_split_token(), oev_new_token(), oev_db(), settings_lib.php, db_path.php
require_once __DIR__ . '/include_lb.php';    // evse_lb_heartbeat(), evse_lb_units(), evse_lb_checkin_age()
require_once __DIR__ . '/volts_lib.php';     // evse_volts(): the one voltage rule
require_once __DIR__ . '/util_lib.php';      // oev_sess_ro()

define('OEV_WIDGET_STALE', 90);              // seconds: a unit (or the heartbeat) older than this shows as unknown

function oev_widget_table($db){
	$db->exec('CREATE TABLE IF NOT EXISTS widget_keys (id INTEGER PRIMARY KEY, selector TEXT NOT NULL UNIQUE, token_hash TEXT NOT NULL, token_enc TEXT, label TEXT, created_at INTEGER, created_by INTEGER, revoked_at INTEGER, last_used_at INTEGER)');
	$cols = array_column($db->query('PRAGMA table_info(widget_keys)')->fetchAll(), 'name');
	if (!in_array('token_enc', $cols, true)) $db->exec('ALTER TABLE widget_keys ADD COLUMN token_enc TEXT');   // older tables: hash only; those keys still work, the address just cannot be shown again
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
	$rows = $db->query('SELECT ' . implode(', ', $cols) . ' FROM evses WHERE enabled ORDER BY name')->fetchAll(); $db = null;
	return $rows;
}
// short card name: "Site: Unit 1 (NACS)" -> "Unit 1"
function oev_widget_label($name){
	$l = trim((string)preg_replace('/^[^:]*:\s*/', '', (string)$name));
	$l = trim((string)preg_replace('/\s*\([^)]*\)\s*$/', '', $l));
	return $l !== '' ? $l : (string)$name;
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
		$age = is_array($x) ? evse_lb_checkin_age($x) : null;
		$known = is_array($x) && !empty($x['ok']) && $age !== null && $age <= OEV_WIDGET_STALE && ($x['state'] ?? null) !== null;
		$u = array('id' => $id, 'name' => (string)$unit['name'], 'label' => oev_widget_label($unit['name']), 'status' => 'unknown', 'display' => '?', 'amps' => null, 'kw' => null, 'plugged' => null);
		if ($known) {
			$amps = isset($x['amps']) && is_numeric($x['amps']) ? (float)$x['amps'] : 0.0;
			$us = $ustate[$id] ?? array();
			$v = evse_volts($unit, $us['level'] ?? null); if ($v === null) $v = evse_volts_v($us['volts'] ?? null); if ($v === null) $v = 240;
			$u['amps'] = round($amps, 1); $u['plugged'] = !empty($x['plugged']);
			if ($amps >= 1) { $k = $amps * $v / 1000; $kw += $k; $ch++; $u['status'] = 'charging'; $u['kw'] = round($k, 1); $u['display'] = sprintf('%.1f', $k); }
			elseif ($u['plugged']) { $pl++; $u['status'] = 'plugged'; $u['kw'] = 0.0; $u['display'] = "\u{1F50C}"; }
			else { $u['status'] = 'idle'; $u['kw'] = 0.0; $u['display'] = '-'; }
		} else $un++;
		$list[] = $u; $map['u' . $id] = $u;
	}
	if (!$fresh || ($un && $un === count($units))) $sum = 'No recent data';
	else {
		$sum = $ch === 0 ? 'No vehicles charging' : ($ch === 1 ? '1 vehicle charging' : $ch . ' vehicles charging') . ', ' . sprintf('%.1f', $kw) . ' kW';
		if ($pl) $sum .= " \u{00B7} " . $pl . ' plugged in';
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
function oev_widget_serve(){
	if (!in_array($_SERVER['REQUEST_METHOD'] ?? 'GET', array('GET', 'HEAD'), true)) { header('Allow: GET, HEAD'); oev_widget_reply(405, array('ok' => false, 'error' => 'GET only')); }
	if (!oev_https()) oev_widget_reply(403, array('ok' => false, 'error' => 'Use https'));   // the key would travel in the clear
	if (oev_cfg_maint()) { header('Retry-After: 60'); oev_widget_reply(503, array('ok' => false, 'error' => 'Busy, try again')); }
	$k = $_GET['k'] ?? '';
	if (!is_string($k) || !oev_widget_check($k)) oev_widget_reply(403, array('ok' => false, 'error' => 'Not allowed'));   // one answer for missing, wrong and turned-off keys
	try { $units = oev_widget_units(); } catch (Throwable $e) { oev_widget_reply(503, array('ok' => false, 'error' => 'Busy, try again')); }
	oev_widget_reply(200, oev_widget_build($units, evse_lb_heartbeat(), oev_widget_ustate()));
}
