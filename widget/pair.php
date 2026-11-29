<?php
// The Android app gets a widget key for the admin logged in inside it (session + CSRF). Everything is in ../widget_lib.php.
require_once __DIR__ . '/../widget_lib.php';
oev_widget_pair_serve();
