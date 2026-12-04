<?php
/******************************************************************************
 * restore.php - Resolve settings (admins only), one unit. MU Manager and the unit should
 * never stay out of sync: it reads the unit's own settings (GET /config), shows every
 * difference from what MU Manager has on record (drift_lib.php), and for each one offers
 *   "Update the unit"      push MU Manager's value to the unit, or
 *   "Update our records"   accept the unit's value into MU Manager (never writes to the unit).
 * Settings shared by the whole system are restore-only, and the page says why. Steps: choose ->
 * review (exactly what will change) -> confirm, which queues a "restore" job that
 * collector/jobs.php carries out within a minute. Opening the page or the review changes nothing.
 * Passwords and keys are never shown: the unit returns only a placeholder for them.
 ******************************************************************************/
require_once __DIR__ . '/auth_lib.php';
$me = oev_require('admin');
require_once __DIR__ . '/include_v5.php';
require_once __DIR__ . '/util_lib.php';   // h(), ago()
require_once __DIR__ . '/drift_lib.php';
@set_time_limit(60);
$db = oev_db();
$id = (int)($_POST['unitid'] ?? $_GET['unitid'] ?? 0);
$q = $db->prepare('SELECT id, name, evseurl, enabled, loadgroupid, emon_mode, emon_ext_server, emon_ext_node FROM evses WHERE id = ?'); $q->execute(array($id)); $row = $q->fetch(PDO::FETCH_ASSOC);
$us = $row ? evse_units(array($id)) : array();
if (!$row || !isset($us[$id])) { http_response_code(404); $title = 'Resolve settings'; $wq = ''; include __DIR__ . '/_head.php'; echo '<div class="pgcard rs"><p>That unit was not found. <a href="unitlist.php">Unit List</a></p></div>' . oev_home_footer() . '</div></body></html>'; exit; }
$unit = array_merge($us[$id], $row);   // login (in memory only) + the settings columns this check needs
$all = $db->query('SELECT id, name FROM evses ORDER BY id')->fetchAll(PDO::FETCH_ASSOC);
$read = function() use ($unit, $all){
	$r = evse_http($unit, 'GET', 'config');
	if (!$r['ok'] || !is_array($r['json'])) return array($r, null);
	return array($r, oev_drift_check($unit, $r['json'], oev_drift_ctx($all)));
};
$self = 'restore.php?unitid=' . $id;
$how = array('post' => 'Set on the unit', 'emon' => 'Emoncms set up again on the unit with a new key', 'mqtt' => 'MQTT set up again on the unit with the saved login', 'manual' => 'Set by hand on the unit');
// the choices from the form: item key => 'unit' | 'records'
$posted = function(){ $c = array(); foreach ((array)($_POST['c'] ?? array()) as $k => $v) if (is_string($k) && is_string($v) && in_array($v, array('unit', 'records'), true)) $c[$k] = $v; return $c; };

$step = 'choose'; $res = null; $choices = array();
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
	oev_csrf_check();
	$a = $_POST['a'] ?? '';
	if ($a !== 'review' && $a !== 'apply') { header('Location: ' . $self, true, 303); exit; }
	list($r, $d) = $read();
	if (!$d) { header('Location: ' . $self . '&msg=' . urlencode('Could not read the unit, so nothing was queued. Try again when it answers.'), true, 303); exit; }
	if (!$d['items']) { header('Location: ' . $self . '&msg=' . urlencode('The unit already matches MU Manager. Nothing was queued.'), true, 303); exit; }
	$res = oev_drift_resolve($d, $posted());
	if ($a === 'apply') {
		$arg = json_encode(array('unit' => array_column($res['unit'], 'key'), 'records' => array_column($res['records'], 'key')));
		$db->prepare("UPDATE jobs SET status = 'replaced', done_at = ? WHERE status = 'queued' AND unit_id = ? AND kind = 'restore'")->execute(array(time(), $id));
		$db->prepare('INSERT INTO jobs (kind, unit_id, arg, created_at, created_by) VALUES (?, ?, ?, ?, ?)')->execute(array('restore', $id, $arg, time(), $me['id']));
		$lab = function($l){ return $l ? implode(', ', array_unique(array_column($l, 'label'))) : 'none'; };
		@file_put_contents(__DIR__ . '/collector/jobs.log', date('Y-m-d H:i:s') . " resolve u$id queued (unit: " . $lab($res['unit']) . '; our records: ' . $lab($res['records']) . ') by ' . $me['email'] . "\n", FILE_APPEND | LOCK_EX);
		header('Location: ' . $self . '&msg=' . urlencode('Queued. It is carried out within a minute; use Check again to see the result.'), true, 303); exit;
	}
	$step = 'review';
}

list($r, $d) = $step === 'review' ? array($r, $d) : $read(); $read_at = time();
$jobs = $db->prepare("SELECT status, msg, created_at, done_at FROM jobs WHERE unit_id = ? AND kind = 'restore' ORDER BY id DESC LIMIT 3"); $jobs->execute(array($id)); $jobs = $jobs->fetchAll(PDO::FETCH_ASSOC);
$queued = $jobs && $jobs[0]['status'] === 'queued';
$title = 'Resolve settings'; $wq = '';
$OEV_WIDE = 1; include __DIR__ . '/_head.php';
?>
<div class="pgcard rs">
<h2>Resolve settings: <?=h($unit['name'])?></h2>
<?php if (isset($_GET['msg'])) { ?><p class="rs-msg"><?=h($_GET['msg'])?></p><?php } ?>
<?php if (!$d) { ?>
<p class="rs-bad">Could not read the unit (<?=h(!empty($r['issue']) ? $r['error'] : ($r['code'] ? 'HTTP ' . $r['code'] : 'no answer'))?>). It may be off, restarting or out of WiFi range. That is not the same as lost settings: nothing can be checked or changed until it answers.</p>
<?php } elseif (!$d['v5']) { ?>
<p>This check works on units with WiFi firmware 4 or newer. This unit's firmware is older, so it isn't checked.</p>
<?php } elseif (!$d['items']) { ?>
<p class="rs-ok">&#10003; This unit's settings match MU Manager. Nothing to resolve.</p>
<?php } elseif ($step === 'review') { $p = oev_drift_plan($unit, array('items' => $res['unit'])); ?>
<p>Please check what will happen. Nothing has been changed yet.</p>
<?php if ($res['unit']) { ?>
<h3>Update the unit</h3>
<ul class="rs-notes">
<?php foreach ($res['unit'] as $it) { ?><li><b><?=h($it['label'])?></b>: now <?=h($it['have'])?> on the unit, will be <?=h($it['want'])?>. <?=h($how[$it['fix']])?>.<?=!empty($it['forced']) ? ' <small>Emoncms is set up as a whole, so it goes to the unit together with the other Emoncms changes.</small>' : ''?></li><?php } ?>
</ul>
<?php } ?>
<?php if ($res['records']) { ?>
<h3>Update our records</h3>
<ul class="rs-notes">
<?php foreach ($res['records'] as $it) { ?><li><b><?=h($it['label'])?></b>: <?=h($it['rec'])?></li><?php } ?>
</ul>
<p><small>These change only MU Manager. Nothing is sent to the unit for them.</small></p>
<?php } ?>
<ul class="rs-notes">
<?php if ($p['emon'] !== null) { ?><li>The unit shows only a placeholder for its Emoncms key, so MU Manager can't send the old key back or check it. A new key is made, sent to the unit, and only its fingerprint is kept here. Readings carry on under the same unit.</li><?php } ?>
<?php if ($p['mqtt']) { ?><li>MQTT is set up with the login the load balancer already has for this unit (the password is never shown). The unit reconnects within a few seconds.</li><?php } ?>
<?php if (isset($p['post']['hostname'])) { ?><li>A hostname set on the unit takes effect the next time its WiFi module restarts (Settings &gt; Units, "Set hostname on unit", restarts it now).</li><?php } ?>
<li>Nothing else is changed. The unit is read again just before this runs, using its values at that moment, and only what still differs is touched.</li>
</ul>
<form method="post" action="restore.php"><?=oev_csrf_field()?><input type="hidden" name="unitid" value="<?=$id?>"><input type="hidden" name="a" value="apply">
<?php foreach (array('unit' => $res['unit'], 'records' => $res['records']) as $ch => $l) foreach ($l as $it) { ?><input type="hidden" name="c[<?=h($it['key'])?>]" value="<?=$ch?>">
<?php } ?>
<button type="submit" class="rs-btn">Confirm</button><a class="rs-back" href="<?=h($self)?>">Back</a></form>
<?php } else { ?>
<p>MU Manager and the unit should always agree. <?=$d['factory'] ? 'It looks like the unit went back to its factory settings (after a crash, a firmware update that didn\'t keep its settings, or a reset).' : 'These settings were changed on the unit\'s own web page, or lost after a firmware problem.'?> For each difference, choose which side is right. You will see exactly what happens before anything is changed.</p>
<form method="post" action="restore.php"><?=oev_csrf_field()?><input type="hidden" name="unitid" value="<?=$id?>"><input type="hidden" name="a" value="review">
<div class="rs-wrap"><table>
<thead><tr><th scope="col">Setting</th><th scope="col">On the unit now</th><th scope="col">MU Manager record</th><th scope="col">Which one is right?</th></tr></thead>
<tbody>
<?php foreach ($d['items'] as $it) { ?>
<tr><th scope="row"><?=h($it['label'])?></th><td class="rs-have"><?=h($it['have'])?></td><td><?=h($it['want'])?></td><td>
<?php if ($it['rec'] !== '') { ?>
<label class="rs-opt"><input type="radio" name="c[<?=h($it['key'])?>]" value="unit" checked> <b>Update the unit</b><br><small><?=h($how[$it['fix']])?>: <?=h($it['want'])?>.<?=$it['note'] !== '' ? ' ' . h($it['note']) : ''?></small></label>
<label class="rs-opt"><input type="radio" name="c[<?=h($it['key'])?>]" value="records"> <b>Update our records</b><br><small><?=h($it['rec'])?> Nothing is sent to the unit.</small></label>
<?php } else { ?>
<p class="rs-only"><b>Update the unit</b> (the only option)<br><small><?=h($how[$it['fix']])?>.<?=$it['note'] !== '' ? ' ' . h($it['note']) : ''?> <?=h($it['why'])?></small></p>
<?php } ?>
</td></tr>
<?php } ?>
</tbody></table></div>
<p><button type="submit" class="rs-btn">Review</button></p>
</form>
<?php if ($queued) { ?><p class="rs-msg">A change is already queued for this unit and runs within a minute.</p><?php } ?>
<?php } ?>
<p class="rs-foot">Read from the unit at <?=h(date('g:i a T', $read_at))?>. <a href="<?=h($self)?>">Check again</a> &middot; <a href="unitlist.php">Unit List</a> &middot; <a href="unit.php?unitid=<?=$id?>">Unit page</a></p>
<?php if ($jobs) { ?>
<h3>Recent changes</h3>
<ul class="rs-jobs">
<?php foreach ($jobs as $j) { ?><li><?=h(date('M j, g:i a', (int)$j['created_at']))?>: <?=h($j['status'] === 'queued' ? 'queued, runs within a minute' : ($j['status'] === 'replaced' ? 'replaced by a newer request' : ($j['status'] === 'done' ? 'done' : ($j['status'] === 'running' ? 'running' : 'failed'))))?><?=($j['msg'] ?? '') !== '' ? '. ' . h($j['msg']) : ''?></li><?php } ?>
</ul>
<?php } ?>
</div>
<?=oev_home_footer()?>
</div></body></html>
