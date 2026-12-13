<?php

$root = dirname(dirname(__FILE__)) . '/';
require_once $root . '_build/includes/functions.php';
$base = $root . 'core/components/pdotools/vendor/fenom/fenom/';

// The bundled Fenom 2.12.1 must carry the security backport
// (Template::commentSafe / Provider::_isInside, #511); refuse to build
// a transport package from an unpatched vendor tree.
$templateSource = is_file($base . 'src/Fenom/Template.php')
    ? file_get_contents($base . 'src/Fenom/Template.php')
    : '';
$providerSource = is_file($base . 'src/Fenom/Provider.php')
    ? file_get_contents($base . 'src/Fenom/Provider.php')
    : '';
if (strpos($templateSource, 'function commentSafe') === false
    || strpos($templateSource, 'self::commentSafe') === false
    || strpos($providerSource, 'function _isInside') === false
    || strpos($providerSource, '$this->_isInside($path)') === false
) {
    fwrite(STDERR, "Fenom security patch is not applied (Template::commentSafe / Provider::_isInside missing in {$base}). "
        . "Run composer install in core/components/pdotools or php scripts/patch-fenom.php; refusing to build the transport package (#511).\n");
    exit(1);
}

// Never ship patch leftovers that may sit next to the patched files.
foreach (array('*.orig', '*.rej') as $pattern) {
    foreach ((array)glob($base . 'src/Fenom/' . $pattern) as $leftover) {
        @unlink($leftover);
    }
}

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
