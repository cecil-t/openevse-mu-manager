<?php
/******************************************************************************
 * drift_lib.php - "settings lost" check: what a unit's own /config says vs what
 * MU Manager set on it (Unit List, the unit page, restore.php, the collector,
 * collector/jobs.php "restore" and collector/drift_check.php).
 *
 * Checked (WiFi v4/v5 units only; nothing here writes to a unit):
 *  - Setup wizard done (wizard_passed). A factory reset sets it back to false.
 *  - Hostname: any difference from the hostname MU Manager has on record for the unit (evses.hostname).
 *  - Time zone: the zone name must be the site's (Settings > Preferences).
 *  - Emoncms (Settings > Units "Emoncms"): on/off, server, node, and that a key is set.
 *  - MQTT for the load balancer (units in a load group, or units this site has
 *    seen reporting to its broker): on, protocol, server, port, topic, login name,
 *    certificate check, and that a password is set.
 * Every difference can be resolved two ways (restore.php): "Update the unit" (push MU Manager's value) or, where
 * MU Manager keeps a per-unit record, "Update our records" (accept the unit's value; never writes to the unit).
 * Settings that are shared by the whole system (time zone, Emoncms server, the MQTT set-up, the setup wizard flag, the
 * Emoncms key) are restore-only: each item says so and why ('rec' false, 'why').
 * Passwords and keys are never compared by value: the unit only returns a
 * placeholder for them. Only "set" vs "empty" counts, and nothing secret is shown.
 *
 * Last good values (time zone, MQTT seen on our broker; MQTT stays
 * expected until Settings turns it off, as when a unit leaves its load group) are kept by
 * the collector in collector/drift_state.json, so a wiped unit can be put back
 * the way it was. That file holds no secrets.
 ******************************************************************************/
require_once __DIR__ . '/settings_lib.php';   // oev_site_url(), oev_timezone(), oev_host_suggest()
require_once __DIR__ . '/loadbalancer/tools/users_lib.php';   // lb_v5_mqtt_on_fields() (no logins are read here)
if (!function_exists('evse_config_is_v5')) require_once __DIR__ . '/evse_v5.php';

if (!defined('OEV_DRIFT_STATE')) define('OEV_DRIFT_STATE', __DIR__ . '/collector/drift_state.json');   // tests point it elsewhere
define('OEV_DRIFT_CONFIRM', 2);   // checks in a row before the email (a unit that is still starting up can read odd)

function oev_drift_state_load(){
	$j = @json_decode((string)@file_get_contents(OEV_DRIFT_STATE), true);
	return (is_array($j) && isset($j['units']) && is_array($j['units'])) ? $j : array('units' => array());
}
function oev_drift_state_save($st){
	$j = json_encode($st, JSON_UNESCAPED_SLASHES); if ($j === false) return false;
	$t = OEV_DRIFT_STATE . '.tmp'; if (@file_put_contents($t, $j, LOCK_EX) === false) return false;
	@chmod($t, 0640); return @rename($t, OEV_DRIFT_STATE);
}

// Everything the check needs that is not on the unit. $units: evses rows (id, name; for hostname suggestions).
// $nodes: unit id => Emoncms node with a key on file (emon_nodes); null = read sessions.db here (read only).
function oev_drift_ctx($units, $nodes = null){
	if ($nodes === null) {
		$nodes = array();
		try {
			$s = function_exists('oev_sess_ro') ? oev_sess_ro(3) : null;
			if ($s) { $nodes = $s->query('SELECT unit_id, node FROM emon_nodes WHERE key_hash IS NOT NULL')->fetchAll(PDO::FETCH_KEY_PAIR); $s = null; }
		} catch (Throwable $e) { $nodes = null; }   // can't tell: the Emoncms node and key on file are not checked
	}
	$lb = __DIR__ . '/loadbalancer';
	$mq = lb_v5_mqtt_on_fields($lb, 'u0', 'openevse/u0', '');   // the shape only (no login is read)
	if (is_array($mq)) unset($mq['mqtt_pass'], $mq['mqtt_user'], $mq['mqtt_topic']);
	$site = oev_site_url();
	return array(
		'emon_server' => $site !== '' ? $site . 'emoncms' : '',   // same as collector/jobs.php emon_server(true)
		'tz' => oev_timezone(),
		'nodes' => $nodes,
		'mqtt' => is_array($mq) ? $mq : null,
		'broker_hosts' => array_values(array_filter(array(lb_mqtts_host($lb), lb_broker_ip($lb)))),
		'sug' => oev_host_suggest($units),
		'hosts' => oev_drift_hosts(),
		'state' => oev_drift_state_load(),
		'mqtt_off' => oev_drift_mqtt_off_times(),
	);
}
// unit id => when MQTT was last turned off on it by Settings (a unit that left its load group): from then on MQTT is not expected
function oev_drift_mqtt_off_times(){
	try {
		$db = oev_cfg_db_open(array(PDO::SQLITE_ATTR_OPEN_FLAGS => PDO::SQLITE_OPEN_READONLY));
		$r = $db->query("SELECT unit_id, max(done_at) FROM jobs WHERE kind = 'mqtt_off' AND status = 'done' GROUP BY unit_id")->fetchAll(PDO::FETCH_KEY_PAIR);
		$db = null; return array_map('intval', $r);
	} catch (Throwable $e) { return array(); }
}

// unit id => the hostname MU Manager has on record for it (evses.hostname; '' = none yet). Read only, ids and hostnames only.
function oev_drift_hosts(){
	try {
		$db = oev_cfg_db_open(array(PDO::SQLITE_ATTR_OPEN_FLAGS => PDO::SQLITE_OPEN_READONLY));
		if (!in_array('hostname', array_column($db->query('PRAGMA table_info(evses)')->fetchAll(PDO::FETCH_ASSOC), 'name'), true)) { $db = null; return array(); }
		$r = $db->query("SELECT id, hostname FROM evses WHERE hostname IS NOT NULL AND hostname != ''")->fetchAll(PDO::FETCH_KEY_PAIR);
		$db = null; return array_map('strval', $r);
	} catch (Throwable $e) { return array(); }
}
// Writable config database (collector and jobs only; the web pages never write here). Adds evses.hostname when it is missing.
function oev_drift_host_col($db){
	if (!in_array('hostname', array_column($db->query('PRAGMA table_info(evses)')->fetchAll(PDO::FETCH_ASSOC), 'name'), true)) $db->exec('ALTER TABLE evses ADD COLUMN hostname TEXT');
	return $db;
}
function oev_drift_cfg_rw(){ return oev_drift_host_col(oev_cfg_db_open(array(PDO::ATTR_TIMEOUT => 10, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC))); }
// $db: an open writable config connection (Settings passes its own); none = open one
function oev_drift_set_host($id, $host, $db = null){
	$own = $db === null; if ($own) $db = oev_drift_cfg_rw(); else oev_drift_host_col($db);
	$db->prepare('UPDATE evses SET hostname = ? WHERE id = ?')->execute(array((string)$host, (int)$id)); if ($own) $db = null;
}
// a hostname the firmware would accept (letters, digits, hyphens), so a damaged reading is never stored as the record
function oev_drift_host_ok($h){ return (bool)preg_match('/^[A-Za-z0-9]([A-Za-z0-9-]{0,30}[A-Za-z0-9])?$/', (string)$h); }

function oev_drift_factory_host($h){ return (bool)preg_match('/^openevse-[0-9a-f]{4}$/i', (string)$h); }
function oev_drift_tz_name($tz){ $tz = (string)$tz; $p = strpos($tz, '|'); return $p === false ? $tz : substr($tz, 0, $p); }
// "Zone|POSIX rule" as the WiFi firmware stores it, for a zone name: a last good value seen on any unit, else the
// server's own time zone file (its last line is the POSIX rule). '' = not known.
function oev_drift_tz_full($zone, $ctx){
	foreach ((array)($ctx['state']['units'] ?? array()) as $s) if (!empty($s['base']['tz']) && oev_drift_tz_name($s['base']['tz']) === $zone && strpos($s['base']['tz'], '|') !== false) return (string)$s['base']['tz'];
	if (!in_array($zone, DateTimeZone::listIdentifiers(), true)) return '';
	$raw = @file_get_contents('/usr/share/zoneinfo/' . $zone);
	if (!is_string($raw) || substr($raw, 0, 4) !== 'TZif') return '';
	$l = explode("\n", rtrim($raw, "\n")); $rule = trim((string)end($l));
	return preg_match('/^[A-Za-z<>0-9+,.:\/-]{3,60}$/', $rule) ? $zone . '|' . $rule : '';
}
// the unit reports to this site's broker with its own login
function oev_drift_mqtt_ours($u, $c, $ctx){
	return !empty($c['mqtt_enabled']) && (string)($c['mqtt_user'] ?? '') === 'u' . (int)$u['id'] && in_array((string)($c['mqtt_server'] ?? ''), $ctx['broker_hosts'], true);
}
function oev_drift_secret_state($v){ return ($v === null || $v === '') ? 'not set' : 'set'; }
function oev_drift_show($v){ if (is_bool($v)) return $v ? 'on' : 'off'; $v = (string)$v; return $v === '' ? 'not set' : $v; }

/* Compare one unit. $u: evses row (id, name, loadgroupid, emon_mode, emon_ext_server, emon_ext_node). $c: its GET /config.
 * Returns array('v5' => bool, 'factory' => bool, 'items' => list of
 *   array('key', 'label', 'have', 'want', 'fix' => 'post'|'emon'|'mqtt'|'manual', 'post' => fields (non-secret, 'post' only), 'note',
 *         'rec' => what "Update our records" would do, or '' when this setting is restore-only, 'why' => plain reason when restore-only)). */
function oev_drift_check($u, $c, $ctx){
	$out = array('v5' => false, 'factory' => false, 'items' => array());
	if (!is_array($c) || !evse_config_is_v5($c)) return $out;   // 2.x units: not checked
	$out['v5'] = true;
	$id = (int)$u['id']; $base = $ctx['state']['units'][$id]['base'] ?? array();
	$add = function($key, $label, $have, $want, $fix, $post = array(), $note = '', $rec = '', $why = '') use (&$out){ $out['items'][] = array('key' => $key, 'label' => $label, 'have' => $have, 'want' => $want, 'fix' => $fix, 'post' => $post, 'note' => $note, 'rec' => $rec, 'why' => $why); };
	$shared = 'MU Manager has one setting for the whole site here, not one per unit, so it can only be put back on the unit.';
	// setup wizard (factory reset sends the unit's own page back to its first-time setup)
	if (array_key_exists('wizard_passed', $c) && empty($c['wizard_passed'])) {
		$out['factory'] = true;
		$add('wizard', 'Setup wizard', 'not done (the unit\'s own page opens its first-time setup)', 'done', 'post', array('wizard_passed' => true), '', '', 'Whether the first-time setup was done is not a MU Manager setting. A unit that is back at its factory settings needs it put back.');
	}
	// hostname: any difference from MU Manager's record for this unit (evses.hostname)
	$h = (string)($c['hostname'] ?? ''); $recd = (string)($ctx['hosts'][$id] ?? '');
	if (oev_drift_factory_host($h)) $out['factory'] = true;
	if ($recd !== '') {
		if (strcasecmp($h, $recd) !== 0) {
			$ok = oev_drift_host_ok($h);
			$add('hostname', 'Hostname', oev_drift_show($h), $recd, 'post', array('hostname' => $recd), 'Takes effect the next time the unit\'s WiFi module restarts.',
				$ok ? 'Keep ' . $h . ' as this unit\'s hostname in MU Manager.' : '', $ok ? '' : 'The hostname on the unit is blank or not a valid hostname, so MU Manager can\'t keep it as the record.');
		}
	} elseif (oev_drift_factory_host($h)) {   // no record yet and the unit shows its factory name: suggest the usual name
		$want = (!empty($base['host']) && !oev_drift_factory_host($base['host'])) ? (string)$base['host'] : (string)($ctx['sug'][$id] ?? '');
		if ($want !== '') $add('hostname', 'Hostname', $h, $want, 'post', array('hostname' => $want), 'Takes effect the next time the unit\'s WiFi module restarts.', '', 'MU Manager has no hostname on record for this unit yet and the unit shows its factory name.');
	}
	// time zone (zone name only; the firmware adds the rule after a "|")
	if (array_key_exists('time_zone', $c) && $ctx['tz'] !== '') {
		$zn = oev_drift_tz_name($c['time_zone']);
		if ($zn !== $ctx['tz']) {
			$full = oev_drift_tz_full($ctx['tz'], $ctx);
			$why = 'MU Manager has one time zone for the whole site (Settings > Preferences), not one per unit. Accepting the unit\'s would change it for every unit.';
			if ($full !== '') $add('tz', 'Time zone', $zn !== '' ? $zn : 'not set', $ctx['tz'], 'post', array('time_zone' => $full), '', '', $why);
			else $add('tz', 'Time zone', $zn !== '' ? $zn : 'not set', $ctx['tz'], 'manual', array(), 'Set it on the unit\'s own page (Settings > Time).', '', $why);
		}
	}
	// Emoncms (Settings > Units: Emoncms)
	if (array_key_exists('emoncms_enabled', $c)) {
		$mode = (string)($u['emon_mode'] ?? '') ?: 'internal';
		$on = !empty($c['emoncms_enabled']);
		if ($mode === 'none') {
			if ($on) $add('emon', 'Emoncms output', 'on', 'off', 'emon', array(), '', '', 'This unit\'s Emoncms key can\'t be read back from it, so MU Manager can\'t take over a setup it can\'t check. Turn it off on the unit to match.');
		} else {
			$srv = $mode === 'internal' ? (string)$ctx['emon_server'] : trim((string)($u['emon_ext_server'] ?? ''));
			$node = $mode === 'internal' ? (is_array($ctx['nodes']) && isset($ctx['nodes'][$id]) ? (string)$ctx['nodes'][$id] : null) : trim((string)($u['emon_ext_node'] ?? ''));
			$ek = 'The unit\'s Emoncms key can\'t be read back (it shows only a placeholder) and MU Manager keeps only a fingerprint, so a key can\'t be copied either way. Restore makes a new one.';
			if (!$on) $add('emon', 'Emoncms output', 'off', 'on' . ($mode === 'internal' ? ' (this site\'s logging)' : ' (external server)'), 'emon', array(), '', 'Set Emoncms to Off for this unit in MU Manager (Settings > Units). This site then reads the unit directly every minute.');
			else {
				$nrec = function() use ($c){ $n = trim((string)($c['emoncms_node'] ?? '')); return preg_match('/^[A-Za-z0-9_.-]{1,32}$/', $n) ? $n : ''; };
				if ($srv !== '' && (string)($c['emoncms_server'] ?? '') !== $srv) {
					$usv = trim((string)($c['emoncms_server'] ?? ''));
					if ($mode === 'internal') $add('emon_server', 'Emoncms server', oev_drift_show($c['emoncms_server'] ?? ''), $srv, 'emon', array(), '', '', 'Every unit sends its readings to this site\'s own Emoncms address (Settings > Preferences, site web address). ' . $shared);
					else $add('emon_server', 'Emoncms server', oev_drift_show($c['emoncms_server'] ?? ''), $srv, 'emon', array(), '', $usv !== '' ? 'Keep ' . $usv . ' as this unit\'s external Emoncms server in MU Manager.' : '', $usv !== '' ? '' : 'The unit\'s server is blank, so there is nothing to keep.');
				}
				if ($node !== null && $node !== '' && (string)($c['emoncms_node'] ?? '') !== $node) {
					$un = $nrec();
					$add('emon_node', 'Emoncms node', oev_drift_show($c['emoncms_node'] ?? ''), $node, 'emon', array(), '', $un !== '' ? 'Keep node ' . $un . ' as this unit\'s Emoncms node in MU Manager' . ($mode === 'internal' ? ' (its saved key keeps working; refused if another unit already has that node).' : '.') : '', $un !== '' ? '' : 'The unit\'s node is blank or not a valid node name, so there is nothing to keep.');
				}
				if (array_key_exists('emoncms_apikey', $c) && oev_drift_secret_state($c['emoncms_apikey']) === 'not set') $add('emon_key', 'Emoncms key', 'not set', 'set', 'emon', array(), '', '', $ek);
				if ($mode === 'internal' && is_array($ctx['nodes']) && !isset($ctx['nodes'][$id])) $add('emon_key_site', 'Emoncms key on file', 'none on this site', 'one key for this unit', 'emon', array(), 'MU Manager keeps only a fingerprint of each unit\'s key, so it can\'t check the key itself.', '', $ek);
			}
		}
	}
	// MQTT (load balancer): load-group units, and units seen reporting to our broker before
	$need = !empty($u['loadgroupid']) || (!empty($base['mqtt']) && (int)($base['mqtt_at'] ?? 0) > (int)($ctx['mqtt_off'][$id] ?? 0));
	if ($need && is_array($ctx['mqtt']) && array_key_exists('mqtt_enabled', $c)) {
		$want = $ctx['mqtt'] + array('mqtt_topic' => 'openevse/u' . $id, 'mqtt_user' => 'u' . $id);
		$mwhy = 'MQTT is how the load balancer talks to the units. Its server, port, protocol, certificate check, topic and login are the same set-up for every unit, so accepting a different value would break load balancing.';
		if (empty($c['mqtt_enabled'])) {
			if (!empty($u['loadgroupid'])) $add('mqtt', 'MQTT (load balancer)', 'off', 'on', 'mqtt', array(), '', '', 'This unit is in a load group, and MQTT is how the load balancer controls it. To stop using MQTT, take the unit out of its group in Settings > Units.');
			else $add('mqtt', 'MQTT (load balancer)', 'off', 'on', 'mqtt', array(), '', 'Stop expecting MQTT on this unit in MU Manager (it isn\'t in a load group). If MQTT is turned on again later, MU Manager notices and expects it again.');
		} else {
			$lbl = array('mqtt_protocol' => 'MQTT protocol', 'mqtt_server' => 'MQTT server', 'mqtt_port' => 'MQTT port', 'mqtt_topic' => 'MQTT topic', 'mqtt_user' => 'MQTT login name', 'mqtt_reject_unauthorized' => 'MQTT certificate check');
			foreach ($lbl as $k => $l) {
				if (!array_key_exists($k, $want) || !array_key_exists($k, $c)) continue;   // older firmware: no protocol / certificate check fields
				$a = $c[$k]; $b = $want[$k];
				$same = is_bool($b) ? ((bool)$a === $b) : ((string)$a === (string)$b);
				if (!$same) $add($k, $l, is_bool($b) ? ((bool)$a ? 'on' : 'off') : oev_drift_show($a), is_bool($b) ? ($b ? 'on' : 'off') : (string)$b, 'mqtt', array(), '', '', $mwhy);
			}
			if (array_key_exists('mqtt_pass', $c) && oev_drift_secret_state($c['mqtt_pass']) === 'not set') $add('mqtt_pass', 'MQTT password', 'not set', 'set', 'mqtt', array(), '', '', 'The MQTT password is kept by the load balancer and is never shown or copied from a unit. Restore sends the saved one.');
		}
	}
	return $out;
}
// Which way each difference is resolved. $choices: item key => 'unit' | 'records' (anything else, or a restore-only item, = 'unit').
// Emoncms is set as a whole: when any Emoncms difference is put right on the unit, they all are (the new key and node go together).
// Returns array('unit' => items, 'records' => items) (each item as from oev_drift_check).
function oev_drift_resolve($d, $choices){
	$r = array('unit' => array(), 'records' => array()); $emon_unit = false;
	foreach ($d['items'] as $it) { $c = ($choices[$it['key']] ?? 'unit') === 'records' && $it['rec'] !== '' ? 'records' : 'unit'; if ($c === 'unit' && $it['fix'] === 'emon') $emon_unit = true; }
	foreach ($d['items'] as $it) {
		$c = ($choices[$it['key']] ?? 'unit') === 'records' && $it['rec'] !== '' ? 'records' : 'unit';
		if ($c === 'records' && $it['fix'] === 'emon' && $emon_unit) { $it['forced'] = 1; $c = 'unit'; }
		$r[$c][] = $it;
	}
	return $r;
}
// What a restore would do for these items: one POST of the plain fields, then the Emoncms job (new key) and/or the MQTT job.
function oev_drift_plan($u, $d){
	$p = array('post' => array(), 'emon' => null, 'mqtt' => false, 'manual' => array());
	foreach ($d['items'] as $it) {
		if ($it['fix'] === 'post') $p['post'] += $it['post'];
		elseif ($it['fix'] === 'emon') $p['emon'] = (string)($u['emon_mode'] ?? '') ?: 'internal';
		elseif ($it['fix'] === 'mqtt') $p['mqtt'] = true;
		else $p['manual'][] = $it['label'];
	}
	return $p;
}
// What "Update our records" would change in MU Manager for these items (never the unit): list of array(table, column, value text)
function oev_drift_rec_texts($items){ return array_map(function($i){ return $i['rec']; }, $items); }
// short list of what differs ("Emoncms node, Time zone")
function oev_drift_labels($d){ return implode(', ', array_unique(array_map(function($i){ return $i['label']; }, $d['items']))); }

// Collector: after a successful /config read, keep the last good values and the drift seen (no unit is called here).
// Returns the unit's new state entry.
function oev_drift_record($u, $c, $ctx, $now){
	$id = (int)$u['id'];
	$st = oev_drift_state_load();
	$e = $st['units'][$id] ?? array();
	// no hostname on record yet (a new unit): take the one the unit has now, unless it shows its factory name
	$h = (string)($c['hostname'] ?? '');
	if (is_array($c) && evse_config_is_v5($c) && empty($ctx['hosts'][$id]) && !oev_drift_factory_host($h) && oev_drift_host_ok($h) && !(array_key_exists('wizard_passed', $c) && empty($c['wizard_passed']))) {
		try { oev_drift_set_host($id, $h); $ctx['hosts'][$id] = $h; } catch (Throwable $e) {}
	}
	$d = oev_drift_check($u, $c, $ctx);
	if (!$d['v5']) { unset($st['units'][$id]); oev_drift_state_save($st); return null; }
	$keys = array_map(function($i){ return $i['key']; }, $d['items']);
	$was = (array)($e['keys'] ?? array());
	$e['checked_at'] = $now;
	if ($keys) {
		$e['seen'] = ($was ? (int)($e['seen'] ?? 0) : 0) + 1;
		if (!$was) $e['since'] = $now;
	} else { $e['seen'] = 0; unset($e['since']); }
	$e['keys'] = $keys; $e['labels'] = oev_drift_labels($d); $e['factory'] = $d['factory'] ? 1 : 0;
	// last good values: only from a unit that does not look factory-reset
	if (!$d['factory']) {
		$b = (array)($e['base'] ?? array());
		if (isset($c['time_zone']) && oev_drift_tz_name($c['time_zone']) === $ctx['tz'] && strpos((string)$c['time_zone'], '|') !== false) $b['tz'] = (string)$c['time_zone'];
		if (array_key_exists('mqtt_enabled', $c) && oev_drift_mqtt_ours($u, $c, $ctx)) { $b['mqtt'] = 1; $b['mqtt_at'] = $now; }   // kept until Settings turns MQTT off on it
		$e['base'] = $b;
	}
	$st['units'][$id] = $e;
	oev_drift_state_save($st);
	return $e;
}
