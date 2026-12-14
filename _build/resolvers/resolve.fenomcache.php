<?php

if ($object->xpdo) {
    /** @var $modx modX */
    $modx =& $object->xpdo;

    switch ($options[xPDOTransport::PACKAGE_ACTION]) {
        case xPDOTransport::ACTION_INSTALL:
        case xPDOTransport::ACTION_UPGRADE:
            // Drop templates compiled by pre-backport Fenom 2.12.1: a
            // breakable comment sequence in them can run as PHP
            // (CVE-2021-46433, #511). The compile dir mirrors this
            // branch's FenomX::setCompileDir(): the configured cache
            // path with relative parts anchored at MODX_CORE_PATH.
            // The Fenom compile id is versioned as well, so a failure
            // here degrades to recompiling, never to reusing old files.
            $corePath = defined('MODX_CORE_PATH') ? MODX_CORE_PATH : $modx->getOption('core_path');
            $assetsPath = defined('MODX_ASSETS_PATH') ? MODX_ASSETS_PATH : $modx->getOption('assets_path');
            $basePath = defined('MODX_BASE_PATH') ? MODX_BASE_PATH : $modx->getOption('base_path');
            try {
                $cachePath = $modx->getOption('pdotools_cache_path', null, '{core_path}cache/default/pdotools', true);
                // Mirror the placeholder expansion pdoTools::setConfig()
                // applies to cachePath: getOption() returns the raw
                // setting, both {placeholder} and [[+placeholder]] styles.
                $cachePath = str_replace(
                    array(
                        '{core_path}', '{assets_path}', '{base_path}',
                        '[[+core_path]]', '[[+assets_path]]', '[[+base_path]]',
                    ),
                    array(
                        $corePath, $assetsPath, $basePath,
                        $corePath, $assetsPath, $basePath,
                    ),
                    $cachePath
                );
                // Never delete through .. segments: the setting is
                // admin-controlled, but a typo must not turn the upgrade
                // cleanup into an arbitrary file deletion.
                $segments = explode('/', str_replace('\\', '/', $cachePath));
                if (in_array('..', $segments, true)) {
                    $modx->log(modX::LOG_LEVEL_WARN, '[pdoTools] Refusing to clear Fenom compiled templates: pdotools_cache_path contains ".." segments (#511).');
                    break;
                }
                // Mirror FenomX::setCompileDir() exactly: the predicate
                // runs on cachePath . '/file' (the constructor appends it),
                // Windows-absolute paths are used as-is, multi-segment
                // absolute paths are used as-is, relative and root-only
                // paths are anchored at MODX_CORE_PATH (#452, #511).
                $dir = rtrim(str_replace('\\', '/', $cachePath), '/') . '/file';
                $windowsAbsolute = (bool)preg_match('#^([a-zA-Z]:[\\\\/]|\\\\)#', $cachePath);
                if (!$windowsAbsolute && (strpos($dir, '/') !== 0 || strpos(trim($dir, '/'), '/') === false)) {
                    $dir = rtrim($corePath, '/') . '/' . ltrim($dir, '/');
                }
                $path = rtrim($dir, '/');
                if (is_dir($path)) {
                    $deleted = 0;
                    $failed = 0;
                    $iterator = new RecursiveIteratorIterator(
                        new RecursiveDirectoryIterator($path, FilesystemIterator::SKIP_DOTS),
                        RecursiveIteratorIterator::CHILD_FIRST
                    );
                    foreach ($iterator as $file) {
                        if ($file->isFile()) {
                            if (@unlink($file->getPathname())) {
                                $deleted++;
                            } else {
                                $failed++;
                            }
                        }
                    }
                    if ($failed > 0) {
                        $modx->log(modX::LOG_LEVEL_WARN, '[pdoTools] Cleared ' . $deleted . ' Fenom compiled templates in "' . $path . '", but ' . $failed . ' file(s) could not be deleted (#511).');
                    } else {
                        $modx->log(modX::LOG_LEVEL_INFO, '[pdoTools] Cleared Fenom compiled templates in "' . $path . '" (' . $deleted . ' file(s)) on install/upgrade (#511).');
                    }
                }
            } catch (Exception $e) {
                $modx->log(modX::LOG_LEVEL_WARN, '[pdoTools] Could not clear Fenom compiled templates: ' . $e->getMessage());
            }
            break;

        case xPDOTransport::ACTION_UNINSTALL:
            break;
    }
}
return true;
