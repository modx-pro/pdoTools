<?php
/**
 * Minimal stand-ins for the MODX 2.x runtime, used by unit tests when no
 * live MODX tree is available (MODX_TEST_BASE unset). Integration mode
 * loads the real classes from a MODX 2.8.8 tree instead.
 */

if (!class_exists('modX', false)) {
    class modX
    {
        const LOG_LEVEL_FATAL = 1;
        const LOG_LEVEL_ERROR = 2;
        const LOG_LEVEL_WARN = 3;
        const LOG_LEVEL_INFO = 4;
        const LOG_LEVEL_DEBUG = 5;

        /** @var array<string,mixed> */
        public static $options = array();
        /** @var array<string,array> class => field name => meta */
        public static $fieldsMap = array();
        /** @var array[] captured log entries: [level, message] */
        public static $logs = array();

        public function getOption($key, $options = null, $default = null, $skipEmpty = false)
        {
            if (is_array($options) && array_key_exists($key, $options)) {
                $value = $options[$key];
            } elseif (array_key_exists($key, self::$options)) {
                $value = self::$options[$key];
            } else {
                $value = $default;
            }
            if ($skipEmpty && empty($value)) {
                return $default;
            }

            return $value;
        }

        public function getFields($class)
        {
            return isset(self::$fieldsMap[$class]) ? self::$fieldsMap[$class] : array('id' => array());
        }

        public function getAncestry($class)
        {
            return array($class);
        }

        public function getPK($class)
        {
            return 'id';
        }

        public function log($level, $message)
        {
            self::$logs[] = array($level, $message);
        }

        public function quote($string)
        {
            return "'" . str_replace("'", "''", (string)$string) . "'";
        }
    }
}

if (!class_exists('xPDO', false)) {
    class xPDO
    {
        const LOG_LEVEL_FATAL = 1;
        const LOG_LEVEL_ERROR = 2;
        const LOG_LEVEL_WARN = 3;
        const LOG_LEVEL_INFO = 4;
        const LOG_LEVEL_DEBUG = 5;
    }
}

if (!class_exists('xPDOQuery', false)) {
    class xPDOQuery
    {
        /** @var array */
        public $query = array(
            'sortby' => array(),
            'from' => array(),
            'columns' => array(),
        );

        /**
         * Mirrors the visibility/name of the real xPDOQuery method that
         * pdoFetch::addSort() probes via reflection.
         *
         * @param string $clause
         * @return bool
         */
        private function isValidClause($clause)
        {
            return $clause !== '';
        }
    }
}
