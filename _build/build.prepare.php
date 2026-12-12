<?php

$root = dirname(dirname(__FILE__)) . '/';
require_once $root . '_build/includes/functions.php';
$base = $root . 'core/components/pdotools/vendor/fenom/fenom/';

// Clean base dir
if ($dirs = @scandir($base)) {
    foreach ($dirs as $dir) {
        if (!in_array($dir, array('src', 'config', 'vendor', '.', '..'))) {
            $path = $base . $dir;
            if (is_dir($path)) {
                removeDir($path);
            }
            else {
                unlink($path);
            }
        }
    }
}

// Clean vendors
// $base = $root . 'core/components/pdotools/vendor/fenom/fenom/vendor/';
// cleanPackages($base);

// Strip test harness from the transport (release builds only, gated by env
// so local/CI integration installs keep tests/ in the working tree).
if (getenv('PDOTOOLS_STRIP_TESTS')) {
    $component = $root . 'core/components/pdotools/';
    foreach (array($component . 'tests', $component . '.phpunit.cache', $component . 'coverage') as $path) {
        if (is_dir($path)) {
            removeDir($path);
        }
    }
    foreach (array($component . 'phpunit.xml.dist', $component . 'phpunit.xml', $component . '.phpunit.result.cache') as $path) {
        if (is_file($path)) {
            unlink($path);
        }
    }
}