<?php
/******************************************************************************
 * Settings check from the command line (drift_lib.php). CLI only, as the web user. Read only:
 * GET /config from the units, nothing is written to them or to the databases.
 *   php drift_check.php        every unit: ok / differs (what) / could not be read
 *   php drift_check.php N      unit N in detail, and both ways of resolving each difference (dry run)
 * Never prints a password or key (the units show only a placeholder for them anyway).
 ******************************************************************************/
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
define('OEV_SITE', dirname(__DIR__));
chdir(OEV_SITE);
require OEV_SITE . '/include_v5.php';
require_once OEV_SITE . '/util_lib.php';
require_once OEV_SITE . '/drift_lib.php';
$one = (int)($argv[1] ?? 0);
$cdb = oev_cfg_db_open(array(PDO::SQLITE_ATTR_OPEN_FLAGS => PDO::SQLITE_OPEN_READONLY, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC));
$rows = $cdb->query('SELECT id, name, enabled, loadgroupid, emon_mode, emon_ext_server, emon_ext_node FROM evses ORDER BY id')->fetchAll(); $cdb = null;
$ctx = oev_drift_ctx($rows);
$all = evse_units(array_map(function($r){ return (int)$r['id']; }, $rows));
$us = array(); $gens = array();
foreach ($rows as $r) { $id = (int)$r['id']; if (($one && $id !== $one) || !isset($all[$id])) continue; $us[$id] = array_merge($all[$id], $r); $gens[$id] = (function(){ $c = yield from evse_par_get('config'); return $c; })(); }
if (!$us) { fwrite(STDERR, "no such unit\n"); exit(1); }
$how = array('post' => 'set on the unit', 'emon' => 'Emoncms setup again (new key)', 'mqtt' => 'MQTT setup again (saved login)', 'manual' => 'by hand');
foreach (evse_par_run($us, $gens) as $id => $r) {
	$u = $us[$id];
	if (!$r['ok'] || !is_array($r['json'])) { echo "#$id {$u['name']}: could not be read (" . ($r['issue'] ? $r['issue'] : 'HTTP ' . $r['code']) . "): not checked\n"; continue; }
	$d = oev_drift_check($u, $r['json'], $ctx);
	if (!$d['v5']) { echo "#$id {$u['name']}: WiFi 2.x: not checked\n"; continue; }
	echo "#$id {$u['name']}: " . ($d['items'] ? 'DIFFERS: ' . oev_drift_labels($d) . ($d['factory'] ? ' (looks like a factory reset)' : '') : 'ok') . "\n";
	if (!$one || !$d['items']) continue;
	foreach ($d['items'] as $it) {
		echo "  {$it['label']}: unit '{$it['have']}', MU Manager '{$it['want']}'\n";
		echo "    Update the unit: {$how[$it['fix']]}\n";
		echo '    Update our records: ' . ($it['rec'] !== '' ? $it['rec'] . " (MU Manager only; nothing is sent to the unit)\n" : 'not offered. ' . $it['why'] . "\n");
	}
	$both = array(); foreach ($d['items'] as $it) if ($it['rec'] !== '') $both[$it['key']] = 'records';
	foreach (array('every difference put right on the unit' => array(), 'where offered, our records updated instead' => $both) as $what => $ch) {
		$res = oev_drift_resolve($d, $ch); $p = oev_drift_plan($u, array('items' => $res['unit']));
		echo "  dry run ($what):\n";
		echo '    our records: ' . ($res['records'] ? implode('; ', array_column($res['records'], 'rec')) : 'no change') . "\n";
		echo '    POST /config to the unit: ' . ($p['post'] ? json_encode($p['post'], JSON_UNESCAPED_SLASHES) : 'nothing') . "\n";
		echo '    then Emoncms setup on the unit: ' . ($p['emon'] !== null ? $p['emon'] . ' (a new key, never shown)' : 'no') . "\n";
		echo '    then MQTT setup on the unit: ' . ($p['mqtt'] ? 'yes (the saved login, never shown)' : 'no') . "\n";
		if ($p['manual']) echo '    by hand: ' . implode(', ', $p['manual']) . "\n";
	}
}
