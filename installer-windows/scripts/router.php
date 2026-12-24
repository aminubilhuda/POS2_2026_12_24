<?php

/**
 * TokoKu POS Desktop Built-in Router
 * Serves static assets from app/public directly and routes all SPA/API requests through Laravel index.php
 * without writing to php://stdout (prevents Windows background pipe stalls).
 */
$publicPath = dirname(__DIR__).DIRECTORY_SEPARATOR.'app'.DIRECTORY_SEPARATOR.'public';

$uri = urldecode(
    parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH) ?? '/'
);

if ($uri !== '/' && is_file($publicPath.$uri)) {
    return false;
}

chdir($publicPath);
$_SERVER['SCRIPT_FILENAME'] = $publicPath.DIRECTORY_SEPARATOR.'index.php';
$_SERVER['SCRIPT_NAME'] = '/index.php';
$_SERVER['PHP_SELF'] = '/index.php';

require_once $publicPath.DIRECTORY_SEPARATOR.'index.php';
