<?php
/******************************************************************************
 * evse_v5.php - is a unit's /config the WiFi v4/v5 JSON API?
 * Safe to include on its own (no database). Used by include_v5.php, jobs, and
 * Settings.
 ******************************************************************************/
if (!function_exists('evse_config_is_v5')) {
	// Version major 4+, or a local/dev build with no leading version number
	// that still has max_current_soft (e.g. local_pr1395_...).
	function evse_config_is_v5($c){
		return is_array($c) && ((int)ltrim((string)($c['version'] ?? ''), 'vV') >= 4 || isset($c['max_current_soft']));
	}
}

if (!function_exists('evse_ge_flags_hex')) {
	// $GE payload ("amps flags"), or null if it is not a settings reply.
	function evse_ge_flags_hex($reply){
		if (!is_string($reply) || $reply === '' || $reply === 'Error') return null;
		$t = preg_split('/\s+/', trim($reply));
		if (!isset($t[1]) || !preg_match('/^[0-9A-Fa-f]+$/', $t[1])) return null;
		return $t[1];
	}
}
if (!function_exists('evse_service_autolevel')) {
	// Auto vs Manual. Some WiFi builds report config 'service' as 0=auto, 1=L1,
	// 2=L2. Others (local_pr1395 and current upstream) put the live L1/L2 in
	// 'service', so 1 or 2 is ambiguous. When service is not 0, use the $GE
	// flag bit 5 (OPENEVSE_ECF_AUTO_SVC_LEVEL_DISABLED, 0x0020): set = Manual.
	function evse_service_autolevel($service, $ge_flags_hex = null){
		if ($service !== null && $service !== '' && (int)$service == 0) return 'Auto';
		if (is_string($ge_flags_hex) && preg_match('/^[0-9A-Fa-f]+$/', $ge_flags_hex))
			return (hexdec($ge_flags_hex) & 0x0020) ? 'Manual' : 'Auto';
		return 'Manual';
	}
}
