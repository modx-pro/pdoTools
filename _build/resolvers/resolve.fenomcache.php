<?php

if ($object->xpdo) {
    /** @var $modx modX */
    $modx =& $object->xpdo;

    switch ($options[xPDOTransport::PACKAGE_ACTION]) {
        case xPDOTransport::ACTION_INSTALL:
        case xPDOTransport::ACTION_UPGRADE:
            // Drop templates compiled by pre-backport Fenom 2.12.1: a
            // breakable comment sequence in them can run as PHP
            // (CVE-2021-46433, #511). The compile dir mirrors
            // FenomX::setCompileDir() on this branch: the configured
            // cache path with relative parts anchored at MODX_CORE_PATH.
            // The Fenom compile id is versioned as well, so a failure
            // here degrades to recompiling, never to reusing old files.
            $cachePath = $modx->getOption('pdotools_cache_path', null, '{core_path}cache/default/pdotools', true);
            $dir = str_replace(MODX_CORE_PATH, '', rtrim($cachePath, '/') . '/file');
            $path = MODX_CORE_PATH;
            foreach (explode('/', trim($dir, '/')) as $part) {
                if ($part !== '') {
                    $path .= $part . '/';
                }
            }
            $path = rtrim($path, '/');
            if (is_dir($path)) {
                try {
                    $iterator = new RecursiveIteratorIterator(
                        new RecursiveDirectoryIterator($path, FilesystemIterator::SKIP_DOTS),
                        RecursiveIteratorIterator::CHILD_FIRST
                    );
                    foreach ($iterator as $file) {
                        if ($file->isFile()) {
                            @unlink($file->getPathname());
                        }
                    }
                    $modx->log(modX::LOG_LEVEL_INFO, '[pdoTools] Cleared Fenom compiled templates in "' . $path . '" on install/upgrade (#511).');
                } catch (Exception $e) {
                    $modx->log(modX::LOG_LEVEL_WARN, '[pdoTools] Could not clear Fenom compiled templates in "' . $path . '": ' . $e->getMessage());
                }
            }
            break;

        case xPDOTransport::ACTION_UNINSTALL:
            break;
    }
}
return true;
