<?php

class modFileProvider extends \Fenom\Provider
{
    /** @var modX $modx */
    public $modx;
    /** @var pdoTools $pdoTools */
    public $pdoTools;
    /** @var boolean[] $warnedMissingDirs Configured elements paths already logged as missing in this process, keyed by path */
    private static $warnedMissingDirs = array();


    function __construct(pdoTools $pdoTools)
    {
        $dir = isset($pdoTools->config['elementsPath']) ? (string)$pdoTools->config['elementsPath'] : '';
        $effectiveDir = $dir === '' ? MODX_CORE_PATH . 'elements/' : $dir;

        if (!is_dir($effectiveDir) || $dir === '') {
            // The elements directory is missing (or the path is a
            // file): warn loudly instead of silently serving file:
            // templates from MODX_CORE_PATH . 'cache/' (#453). A
            // missing directory is created so file: includes fail
            // visibly as "template not found" instead of reading an
            // unrelated file from the core cache. If it cannot be
            // created, fall back to the default elements directory —
            // and as a last resort the core cache, loudly — rather
            // than letting the parent provider throw and take down
            // all of Fenom for this configuration mistake.
            if (!file_exists($effectiveDir)) {
                @mkdir($effectiveDir, 0755, true);
            }
            if (!is_dir($effectiveDir) && !file_exists($effectiveDir)) {
                $effectiveDir = MODX_CORE_PATH . 'elements/';
                if (!is_dir($effectiveDir) && !file_exists($effectiveDir)) {
                    @mkdir($effectiveDir, 0755, true);
                }
            }
            if (!is_dir($effectiveDir) && !file_exists($effectiveDir)) {
                $effectiveDir = MODX_CORE_PATH . 'cache/';
            }
            if (!isset(self::$warnedMissingDirs[$dir])) {
                self::$warnedMissingDirs[$dir] = true;
                $message = $dir === ''
                    ? '[pdoTools] Elements path is empty (using "' . $effectiveDir . '"). Check the pdotools_elements_path system setting.'
                    : '[pdoTools] Elements path "' . $dir . '" does not exist or is not a directory' . ($effectiveDir !== $dir && is_dir($effectiveDir) ? ' (using "' . $effectiveDir . '")' : '') . '. Check the pdotools_elements_path system setting.';
                $pdoTools->modx->log(modX::LOG_LEVEL_ERROR, $message);
                $pdoTools->addTime($message);
            }
        }

        parent::__construct($effectiveDir);
        $this->pdoTools = $pdoTools;
        $this->modx = $pdoTools->modx;
    }

}
