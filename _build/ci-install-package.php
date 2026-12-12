<?php

/**
 * Builds the transport package against a CLI-installed MODX tree.
 * Used by .github/workflows/phpunit.yml so the workflow has no inline php -r.
 * (Adapted from pdoTools3; MODX_TEST_BASE is honoured when set.)
 */
$workspace = getenv('GITHUB_WORKSPACE');
if ($workspace === false || $workspace === '') {
    $workspace = dirname(__DIR__);
}

$modxBase = getenv('MODX_TEST_BASE');
if ($modxBase === false || $modxBase === '') {
    $modxBase = rtrim($workspace, '/') . '/modx/';
}

if (!is_file(rtrim($modxBase, '/') . '/config.core.php')) {
    fwrite(STDERR, "MODX is not installed at {$modxBase} (config.core.php missing); run the MODX CLI install step first\n");
    exit(1);
}

$_SERVER['MODX_BASE_PATH'] = rtrim($modxBase, '/') . '/';
chdir($workspace);
require $workspace . '/_build/build.transport.php';
