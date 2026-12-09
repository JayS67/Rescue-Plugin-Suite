<?php
// Built-in PHP server router for the disposable physical subdirectory install.
$path = rawurldecode(parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH));
if (is_file($_SERVER['DOCUMENT_ROOT'] . $path)) return false;
require getenv('RPS_WP_PATH') . '/index.php';
