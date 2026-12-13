<?php
/**
 * Minimal test bootstrap for the 2.14.x security branch: the Unit suite
 * exercises the vendored Fenom directly and needs no live MODX tree.
 */

$vendor = dirname(__DIR__) . '/vendor/autoload.php';
if (!is_file($vendor)) {
    fwrite(STDERR, "Run composer install in core/components/pdotools first.\n");
    exit(1);
}

require $vendor;

// Vendor Fenom 2.x emits deprecations on newer PHP.
error_reporting(E_ALL & ~E_DEPRECATED);

$tmp = __DIR__ . '/tmp';
if (!is_dir($tmp) && !mkdir($tmp, 0777, true) && !is_dir($tmp)) {
    fwrite(STDERR, "Cannot create {$tmp}\n");
    exit(1);
}

if (!defined('MODX_CORE_PATH')) {
    define('MODX_CORE_PATH', $tmp . '/core/');
}
if (!defined('MODX_ASSETS_PATH')) {
    define('MODX_ASSETS_PATH', $tmp . '/assets/');
}
if (!defined('MODX_BASE_PATH')) {
    define('MODX_BASE_PATH', $tmp . '/');
}
