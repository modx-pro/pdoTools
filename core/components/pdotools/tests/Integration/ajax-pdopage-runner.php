<?php
/**
 * Subprocess runner for the pdoPage ajax branch (#354): the snippet
 * terminates with exit(json_encode(...)), so it cannot be exercised
 * in the phpunit process itself.
 *
 * Usage: php ajax-pdopage-runner.php <parentId> <page> <ajaxMode> <outputSeparator> [showLog]
 * A numeric showLog argument also enables a simulated manager session.
 * Requires MODX_TEST_BASE pointing at an installed MODX 2.8 tree with
 * the pdoTools transport installed.
 */

$base = getenv('MODX_TEST_BASE');
if (!is_string($base) || $base === '') {
    fwrite(STDERR, "MODX_TEST_BASE is not set\n");
    exit(2);
}
$base = rtrim($base, '/') . '/';
if (!is_file($base . 'config.core.php')) {
    fwrite(STDERR, "MODX is not installed at {$base}\n");
    exit(2);
}

if (!defined('MODX_API_MODE')) {
    define('MODX_API_MODE', true);
}
require $base . 'config.core.php';
if (!defined('MODX_CORE_PATH')) {
    define('MODX_CORE_PATH', $base . 'core/');
}
if (!class_exists('modX', false)) {
    require_once MODX_CORE_PATH . 'model/modx/modx.class.php';
}
if (is_file(MODX_CORE_PATH . 'vendor/autoload.php')) {
    require MODX_CORE_PATH . 'vendor/autoload.php';
}

$modx = new modX();
$modx->initialize('web');
$siteStart = (int)$modx->getOption('site_start', null, 1);
$resource = $modx->getObject('modResource', $siteStart);
if ($resource) {
    $modx->resource = $resource;
}

$_SERVER['HTTP_X_REQUESTED_WITH'] = 'XMLHttpRequest';
$_REQUEST['page'] = isset($argv[2]) ? (int)$argv[2] : 1;
$_GET = $_REQUEST;
$_POST = array();

$properties = array(
    'element' => 'pdoResources',
    'parents' => isset($argv[1]) ? (int)$argv[1] : 0,
    'limit' => 2,
    'sortby' => 'menuindex',
    'sortdir' => 'ASC',
    'tpl' => '@INLINE [[+pagetitle]]',
    'ajaxMode' => isset($argv[3]) ? $argv[3] : 'button',
);
// '__DEFAULT__' omits the property entirely (config fallback path).
if (isset($argv[4]) && $argv[4] !== '__DEFAULT__') {
    $properties['outputSeparator'] = $argv[4];
}
if (isset($argv[5]) && $argv[5] !== '__DEFAULT__') {
    $properties['showLog'] = (int)$argv[5];
    // Simulate a manager session so showLog branches are taken (#424).
    // NOTE: the legacy mgrValidated flag alone recurses infinitely in
    // modUser::getSessionContexts(); set the context tokens directly.
    $_SESSION['modx.user.contextTokens'] = array('mgr' => 1);
    $mgrUser = $modx->getObject('modUser', 1);
    if ($mgrUser) {
        $modx->user = $mgrUser;
    }
}

$result = $modx->runSnippet('pdoPage', $properties);

// Reached only when the snippet did not handle the request as ajax.
echo $result;
