<?php
/**
 * Test bootstrap, adapted from pdoTools3 for the legacy 2.x codebase:
 * classes are global (pdoTools/pdoFetch/pdoMenu) and are loaded by file,
 * MODX itself is only required for the Integration suite.
 */

$vendor = dirname(__DIR__) . '/vendor/autoload.php';
if (!is_file($vendor)) {
    fwrite(STDERR, "Run composer install in core/components/pdotools first.\n");
    exit(1);
}

require $vendor;

// Vendor Fenom 2.x and the legacy codebase emit deprecations on newer PHP.
error_reporting(E_ALL & ~E_DEPRECATED);

$component = dirname(__DIR__);
$tmp = __DIR__ . '/tmp';
if (!is_dir($tmp) && !mkdir($tmp, 0777, true) && !is_dir($tmp)) {
    fwrite(STDERR, "Cannot create {$tmp}\n");
    exit(1);
}

$modxBase = getenv('MODX_TEST_BASE');
if (is_string($modxBase) && $modxBase !== '') {
    $modxBase = rtrim($modxBase, '/') . '/';
    $config = $modxBase . 'config.core.php';
    if (!is_file($config)) {
        fwrite(STDERR, "MODX_TEST_BASE is set but {$config} is missing.\n");
        exit(1);
    }
    if (!defined('MODX_API_MODE')) {
        define('MODX_API_MODE', true);
    }
    require $config;
    if (!defined('MODX_CORE_PATH')) {
        define('MODX_CORE_PATH', $modxBase . 'core/');
    }
    // config.core.php only defines constants on MODX 2.x.
    if (!class_exists('modX', false)) {
        require_once MODX_CORE_PATH . 'model/modx/modx.class.php';
    }
    if (is_file(MODX_CORE_PATH . 'vendor/autoload.php')) {
        require MODX_CORE_PATH . 'vendor/autoload.php';
    }
} else {
    if (!defined('MODX_CORE_PATH')) {
        $core = $tmp . '/core/';
        if (!is_dir($core . 'cache') && !mkdir($core . 'cache', 0777, true) && !is_dir($core . 'cache')) {
            fwrite(STDERR, "Cannot create {$core}cache\n");
            exit(1);
        }
        define('MODX_CORE_PATH', $core);
    }
    if (!defined('MODX_ASSETS_PATH')) {
        define('MODX_ASSETS_PATH', $tmp . '/assets/');
    }
    if (!defined('MODX_BASE_PATH')) {
        define('MODX_BASE_PATH', $tmp . '/');
    }
    if (!defined('MODX_ASSETS_URL')) {
        define('MODX_ASSETS_URL', '/assets/');
    }

    define('PDOTOOLS_TEST_STUB_MODE', true);
    require __DIR__ . '/Stubs/ModxStub.php';
}

// Legacy global classes, loaded by file in both modes (unit tests exercise
// this checkout's code; integration snippet runs use the installed
// transport inside MODX).
require_once $component . '/model/pdotools/pdotools.class.php';
require_once $component . '/model/pdotools/pdofetch.class.php';
require_once $component . '/model/pdotools/pdomenu.class.php';
