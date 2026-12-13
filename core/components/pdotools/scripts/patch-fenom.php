<?php
/**
 * Applies patches/fenom-2.12.1-security.patch to the bundled Fenom 2.12.1.
 *
 * Runs automatically on composer install/update (post-install-cmd /
 * post-update-cmd) and can be re-run manually:
 *
 *     php scripts/patch-fenom.php
 *
 * Requires the `patch` command (Linux/macOS). The script is idempotent:
 * when both markers (Template::commentSafe and Provider::_isInside) are
 * already present it does nothing. A partially patched vendor tree is an
 * error — restore the pristine vendor files (composer reinstall) instead
 * of guessing which half is missing.
 */

$root = dirname(__DIR__);
$vendorDir = $root . '/vendor/fenom/fenom';
$patchFile = $root . '/patches/fenom-2.12.1-security.patch';
$templateDir = $vendorDir . '/src/Fenom';
$templateFile = $templateDir . '/Template.php';
$providerFile = $templateDir . '/Provider.php';

// `patch` drops .orig/.rej leftovers next to its targets on mismatch;
// they must never survive into a transport package.
$cleanupLeftovers = function () use ($templateDir) {
    foreach (array('*.orig', '*.rej') as $pattern) {
        foreach ((array)glob($templateDir . '/' . $pattern) as $leftover) {
            @unlink($leftover);
        }
    }
};

foreach (array($templateFile, $providerFile) as $file) {
    if (!is_file($file)) {
        fwrite(STDERR, "[patch-fenom] Vendored Fenom file not found: {$file}\nRun composer install first.\n");
        exit(1);
    }
}

$templatePatched = false;
$providerPatched = false;
$templateSource = file_get_contents($templateFile);
if (strpos($templateSource, 'function commentSafe') !== false
    && strpos($templateSource, 'self::commentSafe') !== false
) {
    $templatePatched = true;
}
$providerSource = file_get_contents($providerFile);
if (strpos($providerSource, 'function _isInside') !== false
    && strpos($providerSource, '$this->_isInside($path)') !== false
) {
    $providerPatched = true;
}

if ($templatePatched && $providerPatched) {
    $cleanupLeftovers();
    echo "[patch-fenom] Fenom 2.12.1 security patch already applied.\n";
    exit(0);
}
if ($templatePatched || $providerPatched) {
    fwrite(STDERR, "[patch-fenom] Partially patched vendor tree detected (Template::commentSafe="
        . ($templatePatched ? 'yes' : 'no') . ', Provider::_isInside=' . ($providerPatched ? 'yes' : 'no')
        . "). Restore pristine fenom/fenom 2.12.1 files (rm -rf vendor/fenom/fenom && composer install) and retry.\n");
    exit(1);
}

if (!is_file($patchFile)) {
    fwrite(STDERR, "[patch-fenom] Patch file not found: {$patchFile}\n");
    exit(1);
}

$patchBin = trim((string)@shell_exec('command -v patch'));
if ($patchBin === '') {
    fwrite(STDERR, "[patch-fenom] The 'patch' command is not available. Install it (e.g. apt-get install patch) or apply {$patchFile} manually inside {$vendorDir}.\n");
    exit(1);
}

$command = 'cd ' . escapeshellarg($vendorDir)
    . ' && ' . escapeshellarg($patchBin) . ' -p1 --batch < ' . escapeshellarg($patchFile) . ' 2>&1';
$output = array();
$exitCode = 0;
exec($command, $output, $exitCode);
$cleanupLeftovers();
if ($output) {
    echo implode("\n", $output) . "\n";
}
if ($exitCode !== 0) {
    fwrite(STDERR, "[patch-fenom] Failed to apply {$patchFile} (exit code {$exitCode}). "
        . "The vendored fenom/fenom version may have drifted from the pinned 2.12.1. "
        . "Restore pristine vendor files and check patches/fenom-2.12.1-security.patch against them.\n");
    exit(1);
}

$templateSource = file_get_contents($templateFile);
$providerSource = file_get_contents($providerFile);
if (strpos($templateSource, 'function commentSafe') === false
    || strpos($providerSource, 'function _isInside') === false
) {
    fwrite(STDERR, "[patch-fenom] Patch applied but security markers are still missing in the vendored files. Aborting.\n");
    exit(1);
}

echo "[patch-fenom] Fenom 2.12.1 security patch applied (CVE-2021-46433 / GHSA-674v-3g2w-84gx).\n";
