<?php
if (!defined('WHMCS')) { exit; }
require_once __DIR__ . '/lib/ApiClient.php';
spl_autoload_register(function ($class) {
    $prefix = 'WHMCS\\Module\\Server\\HetznerCloud\\';
    if (strpos($class, $prefix) !== 0) { return; }
    $short = substr($class, strlen($prefix));
    if (!preg_match('/^[A-Za-z]+$/D', $short)) { return; }
    $file = __DIR__ . '/lib/' . $short . '.php';
    if (is_file($file)) { require_once $file; }
});
require_once __DIR__ . '/lib/Helpers.php';
