<?php
/******************************************************************************
 * tls_lib.php - HTTPS units (Address starting https://): which certificate file a unit is trusted by.
 * No curl here (include.php applies it); also used by Settings > Units to show the state.
 * Trust files are public PEM files in private/certs/ (web-blocked by private/.htaccess; see private/certs/README.md).
 ******************************************************************************/
if (realpath($_SERVER['SCRIPT_FILENAME'] ?? '') === __FILE__) { http_response_code(404); exit; }
if (!defined('EVSE_CERT_DIR')) define('EVSE_CERT_DIR', __DIR__ . '/private/certs');
if (!defined('EVSE_TLS_EXTRA')) define('EVSE_TLS_EXTRA', 3);   // seconds added to the connect and total timeouts of https:// units (the TLS handshake)
function evse_url_is_https($url){ return strncasecmp((string)$url, 'https://', 8) === 0; }
function evse_tls_extra($url){ return evse_url_is_https($url) ? EVSE_TLS_EXTRA : 0; }
// file-name part for an address: lower case, only a-z 0-9 . - _ (IPv6 colons become _), or '' if it has anything else
function evse_cert_host($url){
	$h = strtolower(trim((string)parse_url((string)$url, PHP_URL_HOST), '[]'));
	$h = str_replace(':', '_', $h);
	return ($h !== '' && preg_match('/^[a-z0-9._-]+$/', $h) && $h[0] !== '.') ? $h : '';
}
// the trust files to look for, most specific first (names only)
function evse_cert_names($url){
	$h = evse_cert_host($url); $n = array();
	if ($h !== '') {
		$port = (int)parse_url((string)$url, PHP_URL_PORT);
		if ($port > 0 && $port !== 443) $n[] = $h . '_' . $port . '.pem';
		$n[] = $h . '.pem';
	}
	$n[] = 'trust.pem';
	return $n;
}
// the PEM file that is trusted for this address, or null (then the system's public CAs apply)
function evse_cert_file($url){
	foreach (evse_cert_names($url) as $n) { $f = EVSE_CERT_DIR . '/' . $n; if (is_file($f) && is_readable($f)) return $f; }
	return null;
}
// fingerprint of the trust file in use ('' = none): a handle that is kept for reuse is tied to it, so a replaced or removed file is never
// answered from an old connection or TLS session (curl keys its session cache by the file's name, not its contents)
function evse_cert_sig($url){ $f = evse_cert_file($url); return $f === null ? '' : (string)@sha1_file($f); }
// What Settings shows for an https:// address: array('file' => path or null, 'name' => file name or '', 'host' => name part, 'expires' => unix time or null, 'want' => the file name to create)
function evse_cert_info($url){
	$h = evse_cert_host($url); $f = evse_cert_file($url);
	$o = array('file' => $f, 'name' => $f !== null ? basename($f) : '', 'host' => $h, 'expires' => null, 'want' => ($h !== '' ? $h : 'ADDRESS') . '.pem');
	if ($f !== null && function_exists('openssl_x509_read') && ($c = @openssl_x509_read((string)@file_get_contents($f))) && ($i = @openssl_x509_parse($c)) && isset($i['validTo_time_t'])) $o['expires'] = (int)$i['validTo_time_t'];
	return $o;
}
