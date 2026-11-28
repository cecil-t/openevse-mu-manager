<?php
// Home-screen widget feed (read only JSON, needs ?k=<widget key>). Everything is in ../widget_lib.php.
require_once __DIR__ . '/../widget_lib.php';
oev_widget_serve();
