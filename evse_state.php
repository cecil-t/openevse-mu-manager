<?php
/******************************************************************************
 * evse_state.php - unit status labels and pill titles.
 * The home-page dashboard and the home-screen widget share these so the words
 * and colours stay the same. No unit calls, no database.
 ******************************************************************************/
function evse_state_text($code){
	switch ((int)$code) {
		case 0:   return 'Starting';
		case 1:   return 'Ready';
		case 2:   return 'Not Charging';
		case 3:   return 'Charging';
		case 4:   return 'Error: Vent Required';
		case 5:   return 'Error: Diode Check';
		case 6:   return 'Error: GFCI Fault';
		case 7:   return 'Error: Earth Ground';
		case 8:   return 'Error: Stuck Relay';
		case 9:   return 'Error: GFCI Test Failed';
		case 10:  return 'Error: Over Temperature';
		case 11:  return 'Error: Over Current';
		case 254: return 'Sleeping';
		case 255: return 'Disabled';
	}
	return 'Error';
}

// short tooltip for the home-page state pill (and unit.php); keeps fault text as-is
function evse_state_tip($code){
	switch ((int)$code) {
		case 0:   return 'Starting up';
		case 1:   return 'Available to charge';
		case 2:   return 'Plug is in but car is not asking for power yet';
		case 3:   return 'Actively supplying power';
		case 254: return 'EVSE sleep mode';
		case 255: return 'Not enabled for charging';
		case -1:  return 'Not responding';
	}
	return evse_state_text($code);   // faults already say what went wrong
}

// title on the status pill: paused by the load balancer, else the state tip
function evse_pill_title($code, $paused = false){
	if ($paused) return 'Load balancer temporarily disabled it to free electrical capacity';
	return evse_state_tip($code);
}

