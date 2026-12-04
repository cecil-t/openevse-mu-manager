<?php
// The MQTT login file (secrets/mqtt_users.json, owner-only): one copy of the load/save code,
// used by collector/jobs.php and the tools here. $lb = the loadbalancer/ folder. Never prints a password.
function lb_users_load($lb){ $j = @json_decode((string)@file_get_contents("$lb/secrets/mqtt_users.json"), true); return is_array($j) ? $j : array(); }
function lb_users_save($lb, $u){ $f = "$lb/secrets/mqtt_users.json"; $t = "$f.tmp"; file_put_contents($t, json_encode($u, JSON_PRETTY_PRINT)); chmod($t, 0600); rename($t, $f); }

// Unit-facing MQTT target from loadbalancer/.env.
// If MQTT_HOST and MQTT_TLS_PORT are both set, v5 units use mqtts to that host:port
// (mqtt_reject_unauthorized true). Otherwise v5 uses plain mqtt to MQTT_BIND:MQTT_PORT
// (same as 2.x). MQTT_BIND and MQTT_PORT stay as they are for compose and the coordinator.
function lb_env_val($lb, $key){
	foreach (@file($lb . '/.env', FILE_IGNORE_NEW_LINES) ?: array() as $l) {
		if (preg_match('/^' . preg_quote($key, '/') . '=(.*)$/', $l, $m)) return trim($m[1]);
	}
	return '';
}
function lb_broker_ip($lb){
	$v = lb_env_val($lb, 'MQTT_BIND');
	return filter_var($v, FILTER_VALIDATE_IP) ? $v : '';
}
function lb_broker_port($lb){
	$v = lb_env_val($lb, 'MQTT_PORT');
	return preg_match('/^\d+$/', $v) && (int)$v >= 1 && (int)$v <= 65535 ? (int)$v : 1883;
}
function lb_mqtts_host($lb){
	$v = lb_env_val($lb, 'MQTT_HOST');
	if ($v === '' || strlen($v) > 253 || !preg_match('/^[A-Za-z0-9][A-Za-z0-9.-]*[A-Za-z0-9]$|^[A-Za-z0-9]$/', $v)) return '';
	return $v;
}
function lb_mqtts_port($lb){
	$v = lb_env_val($lb, 'MQTT_TLS_PORT');
	return preg_match('/^\d+$/', $v) && (int)$v >= 1 && (int)$v <= 65535 ? (int)$v : 0;
}
function lb_mqtts_on($lb){ return lb_mqtts_host($lb) !== '' && lb_mqtts_port($lb) > 0; }

// Fields to POST to a v5 unit to turn MQTT on. $fallback_server/$fallback_port are used
// only when MQTTS is unset (setup_units.php passes the CLI broker IP). Returns false if
// there is no usable target.
function lb_v5_mqtt_on_fields($lb, $user, $topic, $pass, $fallback_server = null, $fallback_port = null){
	if (lb_mqtts_on($lb)) {
		return array(
			'mqtt_enabled' => true,
			'mqtt_protocol' => 'mqtts',
			'mqtt_server' => lb_mqtts_host($lb),
			'mqtt_port' => lb_mqtts_port($lb),
			'mqtt_topic' => $topic,
			'mqtt_user' => $user,
			'mqtt_pass' => $pass,
			'mqtt_retained' => false,
			'mqtt_reject_unauthorized' => true,
		);
	}
	$server = $fallback_server !== null && $fallback_server !== '' ? $fallback_server : lb_broker_ip($lb);
	$port = $fallback_port !== null ? (int)$fallback_port : lb_broker_port($lb);
	if (!filter_var($server, FILTER_VALIDATE_IP) || $port < 1 || $port > 65535) return false;
	return array(
		'mqtt_enabled' => true,
		'mqtt_protocol' => 'mqtt',
		'mqtt_server' => $server,
		'mqtt_port' => $port,
		'mqtt_topic' => $topic,
		'mqtt_user' => $user,
		'mqtt_pass' => $pass,
		'mqtt_retained' => false,
	);
}
