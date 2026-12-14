<?php

class pdoTools
{
    /** @var modX $modx */
    public $modx;
    /** @var array $timings Array with query log */
    public $timings = array();
    /** @var array $config Array with class config */
    public $config = array();
    /** @var array $store Array for cache elements and user data */
    public $store = array(
        'chunk' => array(),
        'snippet' => array(),
        'tv' => array(),
        'data' => array(),
        'resource' => array(),
    );
    /** @var integer $idx Index of iterator of rows processing */
    public $idx = 1;
    /** @var integer $time Time of script start */
    protected $time;
    /** @var integer $count Total number of results for chunks processing */
    protected $count = 0;
    /** @var boolean $preparing Specifies that now is the preparation */
    protected $preparing = false;
    protected $start = 0;
    /** @var pdoParser $parser */
    public $parser;
    /** @var Fenom $fenom */
    public $fenom;
    private $tags = array();
    public $ignores = array();
    /** @var boolean $warnedBangPrefix Whether the '!' prefix warning was already logged in this process */
    private static $warnedBangPrefix = false;
    /** @var boolean $warnedSensitiveUserFields Whether the sensitive-field cleanup was already logged in this process */
    private static $warnedSensitiveUserFields = false;
    /** @var boolean $warnedReturnTpl Whether the deprecated return=tpl alias was already logged in this process */
    protected static $warnedReturnTpl = false;
    /** @var boolean $warnedPermissionsMissingPk Whether the missing-PK permission failure was already logged in this process */
    private static $warnedPermissionsMissingPk = false;
    /** @var boolean $warnedPermissionsNoPkClass Whether the no-PK-class permission failure was already logged in this process */
    private static $warnedPermissionsNoPkClass = false;
    /** @var boolean $warnedCacheKeyAlias Whether the cache_key+cacheKey conflict was already logged in this process */
    protected static $warnedCacheKeyAlias = false;
    /** @var array<string,IntlDateFormatter> Cached date formatters by locale|pattern */
    private static $dateFormatters = array();
    /** @var array Sensitive modUser fields stripped from result rows by default */
    const SENSITIVE_USER_FIELDS = array(
        'sessionid', 'password', 'cachepwd', 'salt',
        'session_stale', 'remote_key', 'remote_data', 'hash_class',
    );


    /**
     * @param modX $modx
     * @param array $config
     */
    public function __construct(modX & $modx, $config = array())
    {
        $this->modx = $modx;
        $this->time = $this->start = microtime(true);

        $this->setConfig($config);
    }


    /**
     * Set config from default values and given array.
     *
     * @param array $config
     * @param bool $clean_timings Clean timings array
     */
    public function setConfig(array $config = array(), $clean_timings = true)
    {
        $this->config = array_merge(array(
            'fastMode' => false,
            'nestedChunkPrefix' => 'pdotools_',
            'offset' => 0,

            'checkPermissions' => '',
            'loadModels' => '',
            'prepareSnippet' => '',
            'prepareTVs' => '',
            'processTVs' => '',

            'outputSeparator' => "\n",
            'decodeJSON' => true,
            'scheme' => '',
            'fenomSyntax' => $this->modx->getOption('pdotools_fenom_syntax', null, '#\{(\$|\/|\w+(\s|\(|\|)|\(|\')#', true),
            'elementsPath' => $this->modx->getOption('pdotools_elements_path', null, '{core_path}elements/', true),
            'cachePath' => $this->modx->getOption('pdotools_cache_path', null, '{core_path}cache/default/pdotools', true),
        ), $config);

        if (isset($this->config['return']) && is_string($this->config['return'])) {
            // Trim too: " data " must be the data mode in every gate.
            $this->config['return'] = strtolower(trim($this->config['return']));
        }

        if ($clean_timings) {
            $this->timings = array();
        }

        if (empty($this->config['scheme'])) {
            $this->config['scheme'] = $this->modx->getOption('link_tag_scheme');
        }
        if (is_numeric($this->config['scheme'])) {
            $this->config['scheme'] = (int)$this->config['scheme'];
        }
        $this->config['useFenom'] = $this->modx->getOption('pdotools_fenom_default', null, true);
        $this->config['useFenomParser'] = $this->modx->getOption('pdotools_fenom_parser', null, false);
        $this->config['useFenomCache'] = $this->modx->getOption('pdotools_fenom_cache', null, false);
        $this->config['useFenomMODX'] = $this->modx->getOption('pdotools_fenom_modx', null, false);
        $this->config['useFenomPHP'] = $this->modx->getOption('pdotools_fenom_php', null, false);

        // Chunk file extensions
        $this->config['chunkExtensions'] = explode(',', str_replace(' ', '', $this->modx->getOption('pdotools_file_chunk_extensions', null, 'html,tpl')));
        // Prepare paths
        $pl = array(
            'core_path' => MODX_CORE_PATH,
            'assets_path' => MODX_ASSETS_PATH,
            'base_path' => MODX_BASE_PATH,
        );
        $pl1 = $this->makePlaceholders($pl, '', '{', '}', false);
        $pl2 = $this->makePlaceholders($pl, '', '[[+', ']]', false);
        foreach (array('elementsPath', 'cachePath') as $k) {
            $this->config[$k] = str_replace($pl1['pl'], $pl1['vl'],
                str_replace($pl2['pl'], $pl2['vl'], $this->config[$k])
            );
        }
    }


    /**
     * Loads pdoTools parser
     *
     * @return pdoParser
     */
    protected function getParser()
    {
        $this->parser = $this->modx->getParser();
        if (!($this->parser instanceof pdoParser)) {
            if (!class_exists('pdoParser')) {
                require_once dirname(__FILE__) . '/pdoparser.class.php';
            }
            $this->parser = new pdoParser($this->modx);
        }

        return $this->parser;
    }


    /**
     * Loads template engine
     *
     * @return bool|Fenom
     */
    public function getFenom()
    {
        if (!$this->fenom) {
            try {
                if (!class_exists('FenomX')) {
                    require '_fenom.php';
                }
                $this->fenom = new FenomX($this);
            } catch (Exception $e) {
                $this->modx->log(xPDO::LOG_LEVEL_ERROR, $e->getMessage());

                return false;
            }
        }

        return $this->fenom;
    }


    /**
     * Add new record to time log
     *
     * @param $message
     * @param int|float|string|null $delta Explicit delta in seconds (0 is a real zero); null or non-numeric means measure it
     */
    public function addTime($message, $delta = null)
    {
        $time = microtime(true);
        // Only an absent/non-numeric delta means "measure it": an
        // explicit 0 is a real zero delta (#446).
        if (!is_numeric($delta)) {
            $delta = $time - $this->time;
        }

        $this->timings[] = array(
            'time' => number_format(round(($delta), 7), 7),
            'message' => $message,
        );
        $this->time = $time;
    }


    /**
     * Return a positive numeric value of the `first` config option.
     *
     * @return integer
     */
    public function getFirst()
    {
        if (!isset($this->config['first']) || !is_numeric($this->config['first'])) {
            return 0;
        }
        $first = (int)$this->config['first'];

        return $first > 0 ? $first : 0;
    }


    /**
     * Return the index of the first rendered row.
     * An explicit `idx` takes precedence over `first`.
     *
     * @return integer
     */
    public function getStartIdx()
    {
        $hasIdx = isset($this->config['idx']) && is_numeric($this->config['idx']);
        $first = $this->getFirst();
        if ($first && !$hasIdx) {
            return $first;
        }
        $idx = $hasIdx ? (int)$this->config['idx'] : 1;

        return $idx + (int)$this->config['offset'];
    }


    /**
     * Return timings log
     *
     * @param bool $string Return array or formatted string
     *
     * @return array|string
     */
    public function getTime($string = true)
    {
        // Summary rows are appended to a copy only: reading the timings
        // must not mutate them, so repeated calls stay idempotent (#445).
        $timings = $this->timings;
        $timings[] = array(
            'time' => number_format(round(microtime(true) - $this->start, 7), 7),
            'message' => '<b>Total time</b>',
        );
        $timings[] = array(
            'time' => number_format(round((memory_get_usage(true)), 2), 0, ',', ' '),
            'message' => '<b>Memory usage</b>',
        );

        if (!$string) {
            return $timings;
        } else {
            $res = '';
            foreach ($timings as $v) {
                $res .= $v['time'] . ': ' . $v['message'] . "\n";
            }

            return $res;
        }
    }


    /**
     * Set data to cache
     *
     * @param $name
     * @param $object
     * @param string $type
     */
    public function setStore($name, $object, $type = 'data')
    {
        $this->store[$type][$name] = $object;
    }


    /**
     * Get data from cache
     *
     * @param $name
     * @param string $type
     *
     * @return mixed|null
     */
    public function getStore($name, $type = 'data')
    {
        return isset($this->store[$type][$name])
            ? $this->store[$type][$name]
            : null;
    }


    /**
     * Loads specified list of packages models
     */
    public function loadModels()
    {
        if (empty($this->config['loadModels'])) {
            return;
        }

        $time = microtime(true);
        $models = array();
        if (strpos(ltrim($this->config['loadModels']), '{') === 0) {
            $tmp = json_decode($this->config['loadModels'], true);
            foreach ($tmp as $k => $v) {
                if (!is_array($v)) {
                    $v = array(
                        'path' => trim($v),
                    );
                }
                $v = array_merge(array(
                    'path' => MODX_CORE_PATH . 'components/' . strtolower($k) . '/model/',
                    'prefix' => null,
                ), $v);
                if (strpos($v['path'], MODX_CORE_PATH) === false) {
                    $v['path'] = MODX_CORE_PATH . ltrim($v['path'], '/');
                }
                $models[$k] = $v;
            }
        } else {
            $tmp = array_map('trim', explode(',', $this->config['loadModels']));
            foreach ($tmp as $v) {
                $parts = explode(':', $v, 2);
                $models[$parts[0]] = array(
                    'path' => MODX_CORE_PATH . 'components/' . strtolower($parts[0]) . '/model/',
                    'prefix' => count($parts) > 1 ? $parts[1] : null,
                );
            }
        }

        if (!empty($models)) {
            foreach ($models as $k => $v) {
                $t = '/' . str_replace(array(MODX_BASE_PATH, MODX_CORE_PATH), '', $v['path']);
                if ($this->modx->addPackage(strtolower($k), $v['path'], $v['prefix'])) {
                    $this->addTime('Loaded model "' . $k . '" from "' . $t . '"', microtime(true) - $time);
                } else {
                    $this->addTime('Could not load model "' . $k . '" from "' . $t . '"', microtime(true) - $time);
                }
                $time = microtime(true);
            }
        }

        $this->config['loadModels'] = '';
    }


    /**
     * Transform array to placeholders
     *
     * @param array $array
     * @param string $plPrefix
     * @param string $prefix
     * @param string $suffix
     * @param bool $uncacheable
     *
     * @return array
     */
    public function makePlaceholders(
        array $array = array(),
        $plPrefix = '',
        $prefix = '[[+',
        $suffix = ']]',
        $uncacheable = true
    ) {
        $result = array('pl' => array(), 'vl' => array());

        $uncached_prefix = str_replace('[[', '[[!', $prefix);
        foreach ($array as $k => $v) {
            if (is_array($v)) {
                $result = array_merge_recursive($result,
                    $this->makePlaceholders($v, $plPrefix . $k . '.', $prefix, $suffix, $uncacheable));
            } else {
                $pl = $plPrefix . $k;
                $result['pl'][$pl] = $prefix . $pl . $suffix;
                $result['vl'][$pl] = $v;
                if ($uncacheable) {
                    $result['pl']['!' . $pl] = $uncached_prefix . $pl . $suffix;
                    $result['vl']['!' . $pl] = $v;
                }
            }
        }

        return $result;
    }


    /**
     * Process and return the output from a snippet
     *
     * Note: a leading '!' in $name only skips the in-request
     * element-output cache; it does not defer execution to the
     * uncacheable pass, and the output is still page-cached on
     * cacheable resources (a warning is logged once per process,
     * see _loadElement()).
     *
     * @param string $name The name of the snippet.
     * @param array $properties An associative array of properties to pass them as snippet parameters.
     *
     * @return mixed The processed output of the Snippet.
     */
    public function runSnippet($name, array $properties = array())
    {
        $name = trim($name);
        /** @var array $data */
        if (!empty($name)) {
            $data = $this->_loadElement($name, 'modSnippet', $properties);
        }
        if (empty($data) || !($data['object'] instanceof modSnippet)) {
            $this->modx->log(modX::LOG_LEVEL_ERROR, "[pdoTools] Could not load snippet \"{$name}\"");

            return false;
        }

        /** @var modSnippet $snippet */
        $snippet = $data['object'];
        $snippet->_cacheable = $data['cacheable'];
        $snippet->_processed = false;
        $snippet->_propertyString = '';
        $snippet->_tag = '';
        if ($data['cacheable'] && !$this->modx->getParser()->isProcessingUncacheable()) {
            $scripts = array('jscripts', 'sjscripts', 'loadedjscripts');
            $regScriptsBefore = $regScriptsAfter = array();
            foreach ($scripts as $prop) {
                $regScriptsBefore[$prop] = count($this->modx->$prop);
            }
            $output = $snippet->process(array_merge($data['properties'], $properties));
            foreach ($scripts as $prop) {
                $regScriptsAfter[$prop] = count($this->modx->$prop);
            }
            if (!empty($this->modx->resource)) {
                if ($regScriptsBefore['loadedjscripts'] < $regScriptsAfter['loadedjscripts']) {
                    foreach ($scripts as $prop) {
                        if ($regScriptsBefore[$prop] != $regScriptsAfter[$prop]) {
                            $resProp = '_' . $prop;
                            foreach (array_slice($this->modx->{$prop}, $regScriptsBefore[$prop]) as $key => $value) {
                                if (!is_array($this->modx->resource->{$resProp})) {
                                    $this->modx->resource->{$resProp} = array();
                                }

                                if ($prop == 'loadedjscripts') {
                                    $this->modx->resource->{$resProp}[$key] = $value;
                                } else {
                                    array_push($this->modx->resource->{$resProp}, $value);
                                }
                            }
                        }
                    }
                }
            }

            return $output;
        }

        return $snippet->process(array_merge($data['properties'], $properties));
    }


    /**
     * Process and return the output from a Chunk by name.
     *
     * @param string $name The name of the chunk.
     * @param array $properties An associative array of properties to process the Chunk with, treated as placeholders within the scope of the Element.
     * @param boolean $fastMode If false, all MODX tags in chunk will be processed.
     *
     * @return mixed The processed output of the Chunk.
     */
    public function getChunk($name = '', array $properties = array(), $fastMode = false)
    {
        $properties = $this->prepareRow($properties);
        $name = trim($name);

        /** @var array $data */
        if (!empty($name)) {
            $data = $this->_loadElement($name, 'modChunk', $properties);
        }
        if (empty($name) || empty($data) || !($data['object'] instanceof modElement)) {
            return !empty($properties)
                ? str_replace(array('[', ']', '`'), array('&#91;', '&#93;', '&#96;'),
                    htmlentities(print_r($properties, true), ENT_QUOTES, 'UTF-8'))
                : '';
        }

        $properties = array_merge($data['properties'], $properties);
        $content = $this->config['useFenom']
            ? $this->fenom($data, $properties)
            : $data['content'];

        if (strpos($content, '[[') !== false) {
            // Processing quick placeholders
            if (!empty($data['placeholders'])) {
                $properties = $this->flattenArray($properties);
                $pl = $data['placeholders'];
                foreach ($pl as $k => $v) {
                    if ($k[0] == '!') {
                        if (empty($properties[substr($k, 1)])) {
                            $pl[substr($k, 1)] = $v;
                        }
                        unset($pl[$k]);
                    } elseif (empty($properties[$k])) {
                        $pl[$k] = '';
                    }
                }
                if (!empty($pl)) {
                    $pl = $this->makePlaceholders($pl);
                    $content = str_replace($pl['pl'], $pl['vl'], $content);
                }
            }

            // Processing given placeholders
            if (!empty($properties)) {
                $pl = $this->makePlaceholders($properties);
                $content = str_replace($pl['pl'], $pl['vl'], $content);
            }
        }

        // Processing other placeholders
        if (strpos($content, '[[') !== false) {
            if ($fastMode) {
                $content = $this->fastProcess($content, true);
            } else {
                /** @var modChunk $chunk */
                $chunk = $data['object'];
                $chunk->_cacheable = false;
                $chunk->_processed = false;
                $chunk->_content = '';

                $content = $chunk->process($properties, $content);
            }
        }

        return $content;
    }


    /**
     * Parse a chunk using an associative array of replacement variables.
     *
     * @param string $name The name of the chunk.
     * @param array $properties An array of properties to replace in the chunk.
     * @param string $prefix The placeholder prefix, defaults to [[+.
     * @param string $suffix The placeholder suffix, defaults to ]].
     *
     * @return string The processed chunk with the placeholders replaced.
     */
    public function parseChunk($name = '', array $properties = array(), $prefix = '[[+', $suffix = ']]')
    {
        $properties = $this->prepareRow($properties);
        $name = trim($name);

        /** @var array $chunk */
        if (!empty($name)) {
            $chunk = $this->_loadElement($name, 'modChunk', $properties);
        }
        if (empty($name) || !isset($chunk['content']) || $chunk['content'] === '') {
            return !empty($properties)
                ? str_replace(array('[', ']', '`'), array('&#91;', '&#93;', '&#96;'),
                    htmlentities(print_r($properties, true), ENT_QUOTES, 'UTF-8'))
                : '';
        }

        $properties = array_merge($chunk['properties'], $properties);
        $content = $this->config['useFenom']
            ? $this->fenom($chunk, $properties)
            : $chunk['content'];

        if (strpos($content, '[[') !== false) {
            $pl = $this->makePlaceholders($properties, '', $prefix, $suffix);
            $content = str_replace($pl['pl'], $pl['vl'], $content);
        }

        return $content;
    }


    /**
     * @param string|array $chunk
     * @param array $properties
     *
     * @return mixed|string
     */
    public function fenom($chunk, array $properties = array())
    {
        $content = is_array($chunk)
            ? trim($chunk['content'])
            : trim($chunk);
        if (empty($this->config['useFenom']) || !preg_match($this->config['fenomSyntax'], $content)) {
            return $content;
        }

        if ($fenom = $this->getFenom()) {
            $name = '';
            if (is_array($chunk)) {
                if (!empty($chunk['binding'])) {
                    $name = $chunk['binding'] . '/';
                }
                if (!empty($chunk['id'])) {
                    $name .= $chunk['id'];
                } elseif (!empty($chunk['name'])) {
                    $name .= $chunk['name'];
                } else {
                    $name .= md5($content);
                }
            } else {
                $name = md5($content);
            }
            /** @var Fenom\Template $tpl */
            if (!$tpl = $this->getStore($name, 'fenom')) {
                if (!empty($this->config['useFenomCache'])) {
                    $cache_options = array(
                        // Versioned cache key: pre-backport Fenom 2.12.1
                        // entries must not be reused (#511).
                        'cache_key' => 'pdotools/2141/' . $name,
                    );
                    if (!$cache = $this->getCache($cache_options)) {
                        if ($tpl = $this->_compileChunk($content, $name)) {
                            $this->setCache($tpl->getTemplateCode(), $cache_options);
                        }
                    } else {
                        $cache = preg_replace('#^<\?php#', '', $cache);
                        $tpl = eval($cache);
                    }
                } else {
                    $tpl = $this->_compileChunk($content, $name);
                }
                if ($tpl) {
                    $this->setStore($name, $tpl, 'fenom');
                }
            }

            if ($tpl instanceof Fenom\Render) {
                // Add system variables
                if (!$microMODX = $this->getStore('microMODX')) {
                    if (!class_exists('microMODX')) {
                        require '_micromodx.php';
                    }
                    $microMODX = new microMODX($this);
                    $this->setStore('microMODX', $microMODX);
                }
                $properties['_modx'] = $microMODX;
                $properties['_pls'] = $properties;

                // Add system objects
                if (!empty($this->config['useFenomMODX'])) {
                    $properties['modx'] = $this->modx;
                    $properties['pdoTools'] = $this;
                }
                try {
                    $content = $tpl->fetch($properties);
                } catch (Exception $e) {
                    $this->modx->log(modX::LOG_LEVEL_ERROR, $e->getMessage());
                    $this->modx->log(modX::LOG_LEVEL_INFO, $tpl->getTemplateCode());
                }
            }
        }

        return $content;
    }


    /**
     * Fast processing of MODX tags.
     *
     * @param string $content
     * @param bool $processUncacheable
     *
     * @return mixed
     */
    public function fastProcess($content, $processUncacheable = true)
    {
        $matches = array();
        $this->getParser()->collectElementTags($content, $matches);

        $unprocessed = $pl = $vl = array();
        foreach ($matches as $tag) {
            $tmp = $this->parser->processTag($tag, $processUncacheable);

            if ($tmp === $tag[0]) {
                $unprocessed[] = $tmp;
            } else {
                $pl[] = $tag[0];
                $vl[] = $tmp;
            }
        }

        $content = str_replace($pl, $vl, $content);
        $content = str_replace($unprocessed, '', $content);

        return $content;
    }


    /**
     * Method for define name of a chunk serving as resource template
     * This algorithm taken from snippet getResources by opengeek
     *
     * @param array $properties Resource fields
     *
     * @return mixed
     */
    public function defineChunk($properties = array())
    {
        $idx = isset($properties['idx']) ? (integer)$properties['idx'] : $this->idx++;
        $first = $this->getStartIdx();
        if (!empty($this->config['last'])) {
            $last = is_numeric($this->config['last']) ? (int)$this->config['last'] : 0;
        } else {
            $last = $this->count + $first - 1;
        }
        $hasIdx = isset($this->config['idx']) && is_numeric($this->config['idx']);
        $position = $this->getFirst() && !$hasIdx
            ? $idx - $first + 1
            : $idx - (integer)$this->config['offset'];

        $odd = !($position & 1);
        $resourceTpl = '';
        if ($idx == $first && !empty($this->config['tplFirst'])) {
            $resourceTpl = $this->config['tplFirst'];
        } else {
            if ($idx == $last && !empty($this->config['tplLast'])) {
                $resourceTpl = $this->config['tplLast'];
            } else {
                if (!empty($this->config['tpl_' . $position])) {
                    $resourceTpl = $this->config['tpl_' . $position];
                } else {
                    if ($position > 1) {
                        $divisors = array();
                        for ($i = $position; $i > 1; $i--) {
                            if (($position % $i) === 0) {
                                $divisors[] = $i;
                            }
                        }
                        if (!empty($divisors)) {
                            foreach ($divisors as $divisor) {
                                if (!empty($this->config['tpl_n' . $divisor])) {
                                    $resourceTpl = $this->config['tpl_n' . $divisor];
                                    break;
                                }
                            }
                        }
                    }
                }
            }
        }

        if (empty($resourceTpl) && $odd && !empty($this->config['tplOdd'])) {
            $resourceTpl = $this->config['tplOdd'];
        } else {
            if (empty($resourceTpl) && !empty($this->config['tplCondition']) && !empty($this->config['conditionalTpls'])) {
                $conTpls = json_decode($this->config['conditionalTpls'], true);
                if (isset($properties[$this->config['tplCondition']])) {
                    $subject = $properties[$this->config['tplCondition']];
                    $tplOperator = !empty($this->config['tplOperator'])
                        ? strtolower($this->config['tplOperator'])
                        : '=';
                    $tplCon = '';
                    foreach ($conTpls as $operand => $conditionalTpl) {
                        switch ($tplOperator) {
                            case '!=':
                            case 'neq':
                            case 'not':
                            case 'isnot':
                            case 'isnt':
                            case 'unequal':
                            case 'notequal':
                                $tplCon = (($subject != $operand) ? $conditionalTpl : $tplCon);
                                break;
                            case '<':
                            case 'lt':
                            case 'less':
                            case 'lessthan':
                                $tplCon = (($subject < $operand) ? $conditionalTpl : $tplCon);
                                break;
                            case '>':
                            case 'gt':
                            case 'greater':
                            case 'greaterthan':
                                $tplCon = (($subject > $operand) ? $conditionalTpl : $tplCon);
                                break;
                            case '<=':
                            case 'lte':
                            case 'lessthanequals':
                            case 'lessthanorequalto':
                                $tplCon = (($subject <= $operand) ? $conditionalTpl : $tplCon);
                                break;
                            case '>=':
                            case 'gte':
                            case 'greaterthanequals':
                            case 'greaterthanequalto':
                                $tplCon = (($subject >= $operand) ? $conditionalTpl : $tplCon);
                                break;
                            case 'isempty':
                            case 'empty':
                                $tplCon = empty($subject) ? $conditionalTpl : $tplCon;
                                break;
                            case '!empty':
                            case 'notempty':
                            case 'isnotempty':
                                $tplCon = !empty($subject) && $subject != '' ? $conditionalTpl : $tplCon;
                                break;
                            case 'isnull':
                            case 'null':
                                $tplCon = $subject == null || strtolower($subject) == 'null'
                                    ? $conditionalTpl
                                    : $tplCon;
                                break;
                            case 'inarray':
                            case 'in_array':
                            case 'ia':
                                $operand = explode(',', $operand);
                                $tplCon = in_array($subject, $operand) ? $conditionalTpl : $tplCon;
                                break;
                            case 'between':
                            case 'range':
                            case '>=<':
                            case '><':
                                $operand = explode(',', $operand);
                                $tplCon = ($subject >= min($operand) && $subject <= max($operand))
                                    ? $conditionalTpl
                                    : $tplCon;
                                break;
                            case 'contains':
                                $tplCon = is_string($subject) &&
                                    (strpos($subject, $operand) !== false ? $conditionalTpl : $tplCon);
                                break;
                            case '==':
                            case '=':
                            case 'eq':
                            case 'is':
                            case 'equal':
                            case 'equals':
                            case 'equalto':
                            default:
                                $tplCon = (($subject == $operand) ? $conditionalTpl : $tplCon);
                                break;
                        }
                    }
                }
                if (!empty($tplCon)) {
                    $resourceTpl = $tplCon;
                }
            }
        }

        if (empty($resourceTpl) && !empty($this->config['tpl'])) {
            $resourceTpl = $this->config['tpl'];
        }

        return $resourceTpl;
    }


    /**
     * Loads and returns chunk by various methods.
     *
     * @param string $name Name or binding
     * @param string $type Type of element
     * @param array $row Current row with results being processed
     *
     * @return array|bool
     */
    protected function _loadElement($name, $type, $row = array())
    {
        $binding = $content = $propertySet = '';

        $name = trim($name);
        if (preg_match('#^@([A-Z]+)#', $name, $matches)) {
            $binding = $matches[1];
            $content = substr($name, strlen($binding) + 1);
            $content = ltrim($content, ' :');
        }
        // Get property set
        if (!$binding && $pos = strpos($name, '@')) {
            $propertySet = substr($name, $pos + 1);
            $name = substr($name, 0, $pos);
        } elseif (in_array($binding, array('CHUNK', 'TEMPLATE', 'SNIPPET')) && $pos = strpos($content, '@')) {
            $propertySet = substr($content, $pos + 1);
            $content = substr($content, 0, $pos);
        }

        if ($type == 'modChunk' || $type == 'modTemplate') {
            // Replace inline tags in chunks
            $content = str_replace(array('{{', '}}'), array('[[', ']]'), $content);

            // Change name for empty TEMPLATE binding so will be used template of given row
            if ($binding == 'TEMPLATE' && empty($content) && isset($row['template'])) {
                $name = '@TEMPLATE ' . $row['template'];
                $content = $row['template'];
            }
        }

        $cache_name = !empty($binding) && !in_array($binding, array('CHUNK', 'SNIPPET'))
            ? md5($name)
            : $name;
        if (strpos($cache_name, '!') === 0) {
            $cache_name = substr($cache_name, 1);
            $cacheable = false;
            if (!self::$warnedBangPrefix
                && $cache_name !== '' && $cache_name[0] !== '!'
                && !$this->modx->getParser()->isProcessingUncacheable()
                && (empty($this->modx->resource) || !empty($this->modx->resource->cacheable))
            ) {
                self::$warnedBangPrefix = true;
                // WARN, not ERROR: this fires on every request when a
                // template uses {!element} calls (e.g. a header menu), and
                // an ERROR line per page view floods the log. Admins who
                // care can raise log_level to see it.
                $safeCacheName = str_replace(array("\r", "\n"), ' ', $cache_name);
                $this->modx->log(modX::LOG_LEVEL_WARN, "[pdoTools] The '!' prefix in element call \"{$safeCacheName}\" does not defer execution to the uncacheable pass, so on cacheable resources the output is still page-cached. Use [[!...]] tags or a cacheable=0 resource for uncacheable output.");
            }
        } else {
            $cacheable = true;
        }
        // Load from cache
        $cache_key = !empty($propertySet)
            ? $cache_name . '@' . $propertySet
            : $cache_name;
        if ($element = $this->getStore($cache_key, $type)) {
            $element['cacheable'] = $cacheable && empty($binding);

            return $element;
        }

        $properties = array();
        /** @var modElement $element */
        switch ($binding) {
            case 'CODE':
            case 'INLINE':
                $element = $this->modx->newObject($type, array('name' => $cache_name));
                if ($element instanceof modScript) {
                    if (empty($this->config['useFenomPHP']) || empty($this->config['useFenomMODX'])) {
                        $this->addTime('Could not create inline "' . $type . '" because of system settings.');

                        return false;
                    }
                    /** @var modScript $element */
                    $element->_scriptName = $element->getScriptName() . $cache_name;
                }
                $element->setContent($content);
                $this->addTime('Created inline "' . $type . '" with name "' . $cache_name . '"');
                $cacheable = false;
                break;
            case 'FILE':
                if (!empty($row['tplPath']) || !empty($row['elementsPath'])) {
                    // @Deprecated
                    $this->modx->log(modX::LOG_LEVEL_ERROR, '[pdoTools] The "tplPath" and "elementsPath" parameters are deprecated and will be removed in the next version.');
                    $path = !empty($row['tplPath']) ? $row['tplPath'] : $row['elementsPath'];
                } else {
                    $path = $this->config['elementsPath'];
                }

                // Absolute paths are used as given (#313): anchoring
                // them under MODX_BASE_PATH made an elementsPath
                // outside the base/core unreachable via @FILE, unlike
                // the Fenom file: provider which takes it as is. Only
                // relative paths keep the historical base anchor.
                $windowsDrive = '';
                if (preg_match('#^([a-zA-Z]:)[\\\\/]#', $path, $driveMatch)) {
                    $windowsDrive = $driveMatch[1];
                    $path = substr($path, 2);
                }
                $isUncPath = strpos($path, '\\\\') === 0 || strpos($path, '//') === 0;
                if (!$windowsDrive && !$isUncPath && strpos($path, '/') !== 0 && strpos($path, '\\') !== 0) {
                    $path = MODX_BASE_PATH . $path;
                }
                if (!$isUncPath) {
                    // Resolve "." and ".." in the configured directory
                    // part (a developer-supplied setting). The per-call
                    // tpl suffix below keeps the historical confinement:
                    // its dot segments are stripped, not resolved (#313).
                    $normalized = array();
                    foreach (explode('/', str_replace('\\', '/', $path)) as $segment) {
                        if ($segment === '' || $segment === '.') {
                            continue;
                        }
                        if ($segment === '..') {
                            array_pop($normalized);
                            continue;
                        }
                        $normalized[] = $segment;
                    }
                    $path = $windowsDrive . '/' . implode('/', $normalized) . '/';
                    // Let the OS resolve symlinks too, like the Fenom
                    // file: provider does via realpath (#313).
                    $realDir = realpath($path);
                    if ($realDir !== false) {
                        $path = rtrim(str_replace('\\', '/', $realDir), '/') . '/';
                    }
                } else {
                    $path = rtrim($path, '/\\') . '/';
                }
                $path .= preg_replace(["/\.*[\/|\\\\]/i", "/[\/|\\\\]+/i"], ['/', '/'], ltrim($content, '/'));
                $rel_path = str_replace(array(MODX_BASE_PATH, MODX_CORE_PATH), '', $path);
                if ($rel_path === $path) {
                    // Outside the MODX tree: keep the server path out of logs.
                    $rel_path = basename($path);
                }
                if (!file_exists($path)) {
                    $message = 'Could not find the element file "' . $rel_path . '".';
                    $this->modx->log(modX::LOG_LEVEL_ERROR, $message);
                    $this->addTime($message);

                    return false;
                }
                $fileExtension = pathinfo($path, PATHINFO_EXTENSION);
                if (!$this->isAllowedFileExtension($fileExtension, $type)) {
                    $message = 'File extension "' . $fileExtension . '" is not allowed for element type ' . $type . '!';
                    $this->modx->log(modX::LOG_LEVEL_ERROR, $message);
                    $this->addTime($message);

                    return false;
                }
                if (($content = file_get_contents($path)) !== false) {
                    $element = $this->modx->newObject($type, array('name' => $cache_name));
                    $element->setContent($content);
                    $element->setProperties($properties);
                    if ($element instanceof modScript) {
                        /** @var modScript $element */
                        $element->_scriptName = $element->getScriptName() . $cache_name;
                    }
                    //$element->set('static', true);
                    //$element->set('static_file', $path);
                    $this->addTime('Created "' . $type . '" from file "' . $rel_path . '"');
                }
                $cacheable = false;
                break;
            case 'TEMPLATE':
                if ($type != 'modSnippet') {
                    return $this->_loadElement($content, 'modTemplate', $row);
                }
                break;
            case 'CHUNK':
                if ($type == 'modChunk') {
                    return $this->_loadElement($content, 'modChunk', $row);
                }
                break;
            case 'SNIPPET':
                if ($type == 'modSnippet') {
                    return $this->_loadElement($content, 'modSnippet', $row);
                }
                break;
            default:
                $column = $type == 'modTemplate'
                    ? 'templatename'
                    : 'name';
                $c = filter_var($cache_name, FILTER_VALIDATE_INT) === false
                    ? array($column . ':=' => $cache_name)
                    : array('id:=' => $cache_name, 'OR:' . $column . ':=' => $cache_name);
                if ($element = $this->modx->getObject($type, $c)) {
                    $content = $element->getContent();
                    if (!empty($propertySet)) {
                        if ($tmp = $element->getPropertySet($propertySet)) {
                            $properties = $tmp;
                        }
                    } else {
                        $properties = $element->getProperties();
                    }
                    $this->addTime('Loaded "' . $type . '" with name "' . $cache_name . '"');
                }
        }

        if (!$element) {
            $this->addTime('Could not load or create "' . $type . '" with name "' . $name . '".');

            return false;
        }

        $placeholders = array();
        if (!($element instanceof modScript)) {
            // Preparing special tags
            if (strpos($content, '<!--' . $this->config['nestedChunkPrefix']) !== false) {
                preg_match_all(
                    '#\<!--' . $this->config['nestedChunkPrefix'] . '(.*?)[\s|\n|\r\n](.*?)-->#s',
                    $content,
                    $matches
                );
                $src = $dst = $placeholders = array();
                foreach ($matches[1] as $k => $v) {
                    $src[] = $matches[0][$k];
                    $dst[] = '';
                    $placeholders[$v] = $matches[2][$k];
                }
                if (!empty($src) && !empty($dst)) {
                    $content = str_replace($src, $dst, $content);
                }
            }
        }

        $data = array(
            'object' => $element,
            'content' => $content,
            'placeholders' => $placeholders,
            'properties' => $properties,
            'name' => $cache_name,
            'id' => (int)$element->get('id'),
            'binding' => strtolower($type),
            'cacheable' => $cacheable,
        );
        $this->setStore($cache_key, $data, $type);

        return $data;
    }


    /**
     * Compiles Fenom chunk
     *
     * @param $content
     * @param string $name
     *
     * @return bool|\Fenom\Template
     */
    protected function _compileChunk($content, $name = '')
    {
        $tpl = false;
        if ($fenom = $this->getFenom()) {
            if (empty($name)) {
                $name = md5($content);
            }
            try {
                $tpl = $fenom->getRawTemplate()->source($name, $content, true);
                $this->addTime('Compiled Fenom chunk with name "' . $name . '"');
            } catch (Exception $e) {
                $this->modx->log(modX::LOG_LEVEL_ERROR, $e->getMessage());
                $this->modx->log(modX::LOG_LEVEL_INFO, $content);
                if ($this->modx->getOption('pdotools_fenom_save_on_errors')) {
                    $this->setCache($content, array('cache_key' => 'pdotools/error/2141/' . $name));
                }
                $tpl = $fenom->getRawTemplate()->source($name, '', false);
                $this->addTime('Can`t compile Fenom chunk with name "' . $name . '": ' . $e->getMessage());
            }
        }

        return $tpl;
    }


    /**
     * Builds a hierarchical tree from given array
     *
     * @param array $tmp Array with rows
     * @param string $id Name of primary key
     * @param string $parent Name of parent key
     * @param array $roots Allowed roots of nodes
     *
     * @return array
     */
    public function buildTree($tmp = array(), $id = 'id', $parent = 'parent', array $roots = array())
    {
        $time = microtime(true);

        if (empty($id)) {
            $id = 'id';
        }
        if (empty($parent)) {
            $parent = 'parent';
        }

        if (count($tmp) == 1) {
            $row = current($tmp);
            $tree = array(
                $row[$parent] => array(
                    'children' => array(
                        $row[$id] => $row,
                    ),
                ),
            );
        } else {
            $rows = $tree = array();
            foreach ($tmp as $v) {
                $rows[$v[$id]] = $v;
            }

            foreach ($rows as $id => &$row) {
                if (empty($row[$parent]) || (!isset($rows[$row[$parent]]) && in_array($id, $roots))) {
                    $tree[$id] = &$row;
                } else {
                    $rows[$row[$parent]]['children'][$id] = &$row;
                }
            }
        }

        $this->addTime('Tree was built', microtime(true) - $time);

        return $tree;
    }


    /**
     * Prepares fetched rows and process template variables
     *
     * @param array $rows
     *
     * @return array
     */
    public function prepareRows(array $rows = array())
    {
        $time = microtime(true);
        $prepare = $process = $prepareTypes = array();
        // An empty prepareTVs is the snippet default since #513 and
        // means "prepare all included TVs" (the old '1' default); an
        // empty processTVs still means "process nothing".
        $prepareValue = isset($this->config['prepareTVs']) ? trim((string)$this->config['prepareTVs']) : '';
        $processValue = isset($this->config['processTVs']) ? trim((string)$this->config['processTVs']) : '';
        if (!empty($this->config['includeTVs'])) {
            $tvs = array_map('trim', explode(',', $this->config['includeTVs']));
            $prepare = ($prepareValue === '' || $prepareValue == 1)
                ? $tvs
                : array_map('trim', explode(',', $prepareValue));
            $prepareTypes = array_map('trim',
                explode(',', $this->modx->getOption('manipulatable_url_tv_output_types', null, 'image,file')));
            $process = ($processValue == 1)
                ? $tvs
                : ($processValue === '' ? array() : array_map('trim', explode(',', $processValue)));

            $prepare = array_flip($prepare);
            $prepareTypes = array_flip($prepareTypes);
            $process = array_flip($process);
        }

        foreach ($rows as & $row) {
            // Extract JSON fields
            if ($this->config['decodeJSON']) {
                foreach ($row as $k => $v) {
                    if (!empty($v) && is_string($v) && ($v[0] == '[' || $v[0] == '{')) {
                        $tmp = json_decode($v, true);
                        if (json_last_error() == JSON_ERROR_NONE) {
                            $row[$k] = $tmp;
                        }
                    }
                }
            }

            // Prepare and process TVs
            if (!empty($tvs)) {
                foreach ($tvs as $tv) {
                    if (!isset($process[$tv]) && !isset($prepare[$tv])) {
                        continue;
                    }

                    /** @var modTemplateVar $templateVar */
                    if (!$templateVar = $this->getStore($tv, 'tv')) {
                        if ($templateVar = $this->modx->getObject('modTemplateVar', array('name' => $tv))) {
                            $sourceCache = isset($prepareTypes[$templateVar->type])
                                ? $templateVar->getSourceCache($this->modx->context->get('key'))
                                : null;
                            $templateVar->set('sourceCache', $sourceCache);
                            $this->setStore($tv, $templateVar, 'tv');
                        } else {
                            $this->addTime('Could not process or prepare TV "' . $tv . '"');
                            continue;
                        }
                    }

                    $tvPrefix = !empty($this->config['tvPrefix']) ?
                        trim($this->config['tvPrefix'])
                        : '';
                    $key = $tvPrefix . $templateVar->name;
                    if (isset($process[$tv])) {
                        $row[$key] = $templateVar->renderOutput($row['id']);
                    } elseif (isset($prepare[$tv]) && is_string($row[$key]) && strpos($row[$key],
                            '://') === false && method_exists($templateVar, 'prepareOutput')
                    ) {
                        if (isset($templateVar->sourceCache) && $source = $templateVar->sourceCache) {
                            if ($source['class_key'] == 'modFileMediaSource') {
                                if (!empty($source['baseUrl']) && !empty($row[$key])) {
                                    $row[$key] = $source['baseUrl'] . $row[$key];
                                    if (isset($source['baseUrlRelative']) && !empty($source['baseUrlRelative'])) {
                                        $row[$key] = $this->modx->context->getOption('base_url', null,
                                                MODX_BASE_URL) . $row[$key];
                                    }
                                }
                            } else {
                                $row[$key] = $templateVar->prepareOutput($row[$key]);
                            }
                        }
                    }
                }
            }
        }

        if (!empty($tvs)) {
            $this->addTime('Prepared and processed TVs', microtime(true) - $time);
        }

        return $rows;
    }


    /**
     * Allow user to prepare single row by custom snippet before render chunk
     * This method was developed in cooperation with Agel_Nash
     *
     * @param array $row
     *
     * @return array
     */
    public function prepareRow($row = array())
    {
        if ($this->preparing) {
            return $row;
        }

        if (!empty($this->config['prepareSnippet'])) {
            $this->preparing = true;
            $name = trim($this->config['prepareSnippet']);

            array_walk_recursive($row, function (&$value) {
                $value = str_replace(
                    array('[', ']', '{', '}'),
                    array('*(*(*(*(*(*', '*)*)*)*)*)*', '~(~(~(~(~(~', '~)~)~)~)~)~'),
                    $value
                );
            });

            $tmp = $this->runSnippet($name, array_merge($this->config, array(
                'pdoTools' => $this,
                'pdoFetch' => $this,
                'row' => $row,
            )));

            if (!is_array($tmp)) {
                $tmp = ($tmp[0] == '[' || $tmp[0] == '{')
                    ? json_decode($tmp, true)
                    : unserialize($tmp);
            }

            if (!is_array($tmp)) {
                $this->addTime('Preparation snippet must return an array, instead of "' . gettype($tmp) . '"');
            } else {
                $row = array_merge($row, $tmp);
            }
            $this->preparing = false;

            array_walk_recursive($row, function (&$value) {
                $value = str_replace(
                    array('*(*(*(*(*(*', '*)*)*)*)*)*', '~(~(~(~(~(~', '~)~)~)~)~)~'),
                    array('[', ']', '{', '}'),
                    $value
                );
            });
        }

        return $row;
    }


    /**
     * Checks user permissions to view the results
     *
     * @param array $rows
     *
     * @return array
     */
    public function checkPermissions($rows = array())
    {
        $permissions = array();
        if (!empty($this->config['checkPermissions'])) {
            $tmp = array_map('trim', explode(',', $this->config['checkPermissions']));
            foreach ($tmp as $v) {
                $permissions[$v] = true;
            }
        } else {
            return $rows;
        }
        $total = !empty($this->config['totalVar'])
            ? $this->modx->getPlaceholder($this->config['totalVar'])
            : 0;

        if (empty($this->config['class'])) {
            $this->addTime('Permissions were not checked: no class configured');

            return $rows;
        }
        $pk = $this->modx->getPK($this->config['class']);
        $pkFields = $pk === null ? array() : (array)$pk;
        if (empty($pkFields)) {
            if (!self::$warnedPermissionsNoPkClass) {
                self::$warnedPermissionsNoPkClass = true;
                $this->modx->log(modX::LOG_LEVEL_ERROR, '[pdoTools] Permissions could not be checked: class "' . $this->config['class'] . '" has no primary key. Refusing to return unchecked rows.');
            }
            $this->addTime('Permissions were not checked: class has no primary key');
            if (!empty($this->config['totalVar']) && !empty($this->config['setTotal'])) {
                $this->modx->setPlaceholder($this->config['totalVar'], '0');
            }

            return array();
        }
        foreach ($rows as $key => $row) {
            if (is_array($row)) {
                $pkValues = array();
                $missing = false;
                foreach ($pkFields as $pkField) {
                    if (!array_key_exists($pkField, $row) || $row[$pkField] === null) {
                        $missing = true;
                        break;
                    }
                    $pkValues[$pkField] = $row[$pkField];
                }
                if ($missing) {
                    // No primary key in the row: the permission check cannot
                    // be performed, so the row must not be shown (#515).
                    if (!self::$warnedPermissionsMissingPk) {
                        self::$warnedPermissionsMissingPk = true;
                        $this->modx->log(modX::LOG_LEVEL_ERROR, '[pdoTools] Rows without the primary key (' . implode(',', $pkFields) . ') were excluded from results because their permissions could not be checked. Include the primary key in &select when using &checkPermissions.');
                    }
                    $this->addTime('Rows without the primary key (' . implode(',', $pkFields) . ') were excluded from results');
                    unset($rows[$key]);
                    $total = max(0, $total - 1);
                    continue;
                }
            } elseif (is_scalar($row) && count($pkFields) === 1) {
                // Scalar rows (e.g. an ids list) carry the PK value itself.
                $pkValues = array($pkFields[0] => $row);
            } else {
                // A composite PK cannot be reconstructed from a scalar row:
                // fail closed instead of returning it unchecked.
                unset($rows[$key]);
                $total = max(0, $total - 1);
                continue;
            }
            /** @var modAccessibleObject $object */
            $object = $this->modx->newObject($this->config['class']);
            foreach ($pkValues as $pkField => $pkValue) {
                $object->_fields[$pkField] = $pkValue;
            }
            if ($object instanceof modAccessibleObject && !$object->checkPolicy($permissions)) {
                unset($rows[$key]);
                $this->addTime($this->config['class'] . ' #' . implode(',', $pkValues) . ' was excluded from results, because you do not have enough permissions');
                $total = max(0, $total - 1);
            }
        }

        $this->addTime('Checked for permissions "' . implode(',', array_keys($permissions)) . '"');
        if (!empty($this->config['totalVar']) && !empty($this->config['setTotal'])) {
            $this->modx->setPlaceholder($this->config['totalVar'], (string)$total);
        }

        // Unset rows leave sparse keys, which json_encode() turns into an
        // object instead of a list (#515).
        return array_values($rows);
    }


    /**
     * Strip sensitive modUser fields (password hashes, salts, session
     * data) from result rows so they never reach chunks or raw data
     * output, unless pdotools_remove_user_sensitive_data is disabled.
     *
     * @param array $rows
     *
     * @return array
     */
    public function cleanSensitiveUserFields($rows = array())
    {
        return $this->cleanSensitiveUserRows($rows, false);
    }


    /**
     * Same as cleanSensitiveUserFields(), but also cleans when a modUser is
     * joined to a non-modUser main class (bare sensitive keys may then come
     * from it).
     *
     * @param array $rows
     * @param array $userAliases Lowercase aliases of modUser in the query,
     * used to recognise underscore-joined keys without over-stripping
     *
     * @return array
     */
    public function cleanJoinedSensitiveUserFields($rows = array(), array $userAliases = array())
    {
        return $this->cleanSensitiveUserRows($rows, true, $userAliases);
    }


    /**
     * @param array $rows
     * @param bool $joinedUser Whether a modUser is joined to the main class
     * @param array $userAliases Lowercase aliases of modUser in the query
     *
     * @return array
     */
    protected function cleanSensitiveUserRows($rows, $joinedUser, array $userAliases = array())
    {
        if (empty($rows)
            || empty($this->config['class'])
            || (!$joinedUser && !is_a($this->config['class'], 'modUser', true))
            || !$this->modx->getOption('pdotools_remove_user_sensitive_data', null, true)
        ) {
            return $rows;
        }

        $sensitive = array_flip(self::SENSITIVE_USER_FIELDS);
        $removed = false;
        foreach ($rows as $key => $row) {
            if (!is_array($row)) {
                continue;
            }
            foreach (array_keys($row) as $field) {
                // Match bare and aliased keys ("modUser.password") and
                // xPDO underscore-joined ones ("modUser_password",
                // "User_remote_data").
                $normalized = strtolower(str_replace('`', '', (string)$field));
                $dotPos = strrpos($normalized, '.');
                if ($dotPos !== false) {
                    $normalized = substr($normalized, $dotPos + 1);
                }
                $isSensitive = isset($sensitive[$normalized]);
                if (!$isSensitive) {
                    foreach (self::SENSITIVE_USER_FIELDS as $sensitiveField) {
                        $suffix = '_' . $sensitiveField;
                        if (substr($normalized, -strlen($suffix)) !== $suffix) {
                            continue;
                        }
                        // Only a known modUser alias may prefix the column:
                        // "foo_password" of another join is not a user secret.
                        $prefix = substr($normalized, 0, -strlen($suffix));
                        if (!empty($userAliases) && in_array($prefix, $userAliases, true)) {
                            $isSensitive = true;
                            break;
                        }
                    }
                }
                if ($isSensitive) {
                    unset($row[$field]);
                    $removed = true;
                }
            }
            $rows[$key] = $row;
        }
        if ($removed) {
            $this->addTime('Removed sensitive modUser fields from the results');
            if (!self::$warnedSensitiveUserFields) {
                self::$warnedSensitiveUserFields = true;
                $this->modx->log(modX::LOG_LEVEL_ERROR, '[pdoTools] Sensitive modUser fields were removed from the output. Set the pdotools_remove_user_sensitive_data system setting to 0 to disable this protection.');
            }
        }

        return $rows;
    }


    /**
     * Remove sensitive modUser fields from a data array when the protection
     * setting is enabled. Shared by the Fenom user surfaces.
     *
     * @param array $data
     *
     * @return array
     */
    public function stripSensitiveUserData($data)
    {
        if (!is_array($data)
            || !$this->modx->getOption('pdotools_remove_user_sensitive_data', null, true)
        ) {
            return $data;
        }
        foreach (self::SENSITIVE_USER_FIELDS as $field) {
            unset($data[$field]);
        }

        return $data;
    }



    /**
     * Format a timestamp with a strftime-style format string.
     *
     * strftime() is deprecated since PHP 8.1, so localized names are
     * produced via IntlDateFormatter when ext-intl is available and via
     * date() token conversion otherwise. A format without % placeholders
     * is treated as a date() format for backward compatibility.
     *
     * @param string $format strftime-style format (or date() format without %)
     * @param int $time Unix timestamp
     *
     * @return string
     */
    public function formatDate($format, $time)
    {
        // A null format would make strpos() a deprecation on PHP 8.1+.
        $format = (string)$format;
        $time = (int)$time;
        if (strpos($format, '%') === false) {
            return date($format, $time);
        }

        // Tokens without a padding-faithful equivalent in ICU/date() are
        // computed here and the remaining segments formatted recursively.
        $special = $this->findSpecialDateToken($format);
        if ($special !== false) {
            list($position, $token) = $special;
            $before = substr($format, 0, $position);
            $after = substr($format, $position + 2);

            // Segments without placeholders are literal text in a
            // strftime-style format, not date() formats.
            $beforeFormatted = strpos($before, '%') === false ? $before : $this->formatDate($before, $time);
            $afterFormatted = strpos($after, '%') === false ? $after : $this->formatDate($after, $time);

            return $beforeFormatted
                . $this->specialDateTokenValue($token, $time)
                . $afterFormatted;
        }

        if ($this->intlDateFormatterAvailable()) {
            $locale = $this->modx->getOption('cultureKey', null, 'en', true) ?: 'en';
            $pattern = $this->convertStrftimeToIcu($format);
            if ($pattern !== false) {
                try {
                    $timezone = date_default_timezone_get();
                    $key = $locale . '|' . $timezone . '|' . $pattern;
                    if (!isset(self::$dateFormatters[$key])) {
                        self::$dateFormatters[$key] = new IntlDateFormatter($locale, IntlDateFormatter::NONE, IntlDateFormatter::NONE, $timezone, null, $pattern);
                    }
                    $formatted = self::$dateFormatters[$key]->format($time);
                    if ($formatted !== false) {
                        return $formatted;
                    }
                } catch (Throwable $e) {
                    // Invalid cultureKey or pattern: fall through to date().
                }
            }
        }

        return date($this->convertStrftimeToDate($format), $time);
    }


    /**
     * Whether ext-intl date formatting can be used (test seam).
     *
     * @return bool
     */
    protected function intlDateFormatterAvailable()
    {
        return class_exists('IntlDateFormatter');
    }


    /**
     * Locate the first %e/%j/%U/%W token that is not an escaped %%.
     *
     * @param string $format
     *
     * @return array|false [position, token] or false
     */
    protected function findSpecialDateToken($format)
    {
        $length = strlen($format);
        for ($i = 0; $i + 1 < $length; $i++) {
            if ($format[$i] === '%' && $format[$i + 1] !== '%') {
                if (in_array($format[$i + 1], array('e', 'j', 'U', 'W'), true)) {
                    return array($i, $format[$i + 1]);
                }
                $i++;
            } elseif ($format[$i] === '%') {
                $i++;
            }
        }

        return false;
    }


    /**
     * Precomputed values for tokens handled outside ICU/date() conversion.
     *
     * @param string $token
     * @param int $time
     *
     * @return string
     */
    protected function specialDateTokenValue($token, $time)
    {
        $yday = (int)date('z', $time);
        $wday = (int)date('w', $time);
        switch ($token) {
            case 'e':
                $day = (int)date('j', $time);

                return ($day < 10 ? ' ' : '') . $day;
            case 'j':
                return str_pad((string)($yday + 1), 3, '0', STR_PAD_LEFT);
            case 'U':
                return str_pad((string)intdiv($yday - $wday + 7, 7), 2, '0', STR_PAD_LEFT);
            case 'W':
                $mondayOffset = ($wday + 6) % 7;

                return str_pad((string)intdiv($yday - $mondayOffset + 7, 7), 2, '0', STR_PAD_LEFT);
        }

        return '%' . $token;
    }


    /**
     * Convert a strftime format to an ICU pattern, or false when it uses
     * a token with no ICU equivalent.
     *
     * @param string $format
     *
     * @return string|false
     */
    protected function convertStrftimeToIcu($format)
    {
        $map = array(
            'Y' => 'yyyy', 'y' => 'yy', 'm' => 'MM', 'd' => 'dd',
            'H' => 'HH', 'I' => 'hh', 'M' => 'mm', 'S' => 'ss', 'p' => 'aa',
            'b' => 'MMM', 'B' => 'MMMM', 'a' => 'EEE', 'A' => 'EEEE',
        );
        $pattern = '';
        $literal = '';
        $flushLiteral = function () use (&$pattern, &$literal) {
            if ($literal !== '') {
                $pattern .= "'" . str_replace("'", "''", $literal) . "'";
                $literal = '';
            }
        };
        $length = strlen($format);
        for ($i = 0; $i < $length; $i++) {
            if ($format[$i] === '%' && $i + 1 < $length) {
                $token = $format[++$i];
                if ($token === '%') {
                    $literal .= '%';
                    continue;
                }
                if (!isset($map[$token])) {
                    return false;
                }
                $flushLiteral();
                $pattern .= $map[$token];
            } else {
                $literal .= $format[$i];
            }
        }
        $flushLiteral();

        return $pattern;
    }


    /**
     * Convert a strftime format to a date() format, escaping literal
     * characters so they survive date() token interpretation.
     *
     * @param string $format
     *
     * @return string
     */
    protected function convertStrftimeToDate($format)
    {
        $map = array(
            'Y' => 'Y', 'y' => 'y', 'm' => 'm', 'd' => 'd',
            'H' => 'H', 'I' => 'h', 'M' => 'i', 'S' => 's', 'p' => 'A',
            'b' => 'M', 'B' => 'F', 'a' => 'D', 'A' => 'l', 's' => 'U',
        );
        $converted = '';
        $length = strlen($format);
        for ($i = 0; $i < $length; $i++) {
            $char = $format[$i];
            if ($char === '%' && $i + 1 < $length) {
                $token = $format[++$i];
                if ($token === '%') {
                    $converted .= '%';
                } elseif (isset($map[$token])) {
                    $converted .= $map[$token];
                } else {
                    $converted .= '\\%' . (ctype_alpha($token) ? '\\' . $token : $token);
                }
            } elseif (ctype_alpha($char)) {
                $converted .= '\\' . $char;
            } elseif ($char === '\\') {
                $converted .= '\\\\';
            } else {
                $converted .= $char;
            }
        }

        return $converted;
    }


    /**
     * Returns data from cache
     *
     * @param mixed $options
     *
     * @return mixed
     */
    public function getCache($options = array())
    {
        $cacheKey = $this->getCacheKey($options);
        $cacheOptions = $this->getCacheOptions($options);

        $cached = '';
        if (!empty($cacheOptions) && !empty($cacheKey) && $this->modx->getCacheManager()) {
            if ($cached = $this->modx->cacheManager->get($cacheKey, $cacheOptions)) {
                $this->addTime('Retrieved data from cache "' . $cacheOptions[xPDO::OPT_CACHE_KEY] . '/' . $cacheKey . '"');
            } else {
                $this->addTime('No cached data for key "' . $cacheOptions[xPDO::OPT_CACHE_KEY] . '/' . $cacheKey . '"');
            }
        } else {
            $this->addTime('Could not check cached data for key "' . $cacheOptions[xPDO::OPT_CACHE_KEY] . '/' . $cacheKey . '"');
        }

        return $cached;
    }


    /**
     * Sets data to cache
     *
     * @param mixed $data
     * @param mixed $options
     *
     * @return string $cacheKey
     */
    public function setCache($data = array(), $options = array())
    {
        $cacheKey = $this->getCacheKey($options);
        $cacheOptions = $this->getCacheOptions($options);

        if (!empty($cacheKey) && !empty($cacheOptions) && $this->modx->getCacheManager()) {
            $this->modx->cacheManager->set(
                $cacheKey,
                $data,
                $cacheOptions[xPDO::OPT_CACHE_EXPIRES],
                $cacheOptions
            );
            $this->addTime('Saved data to cache "' . $cacheOptions[xPDO::OPT_CACHE_KEY] . '/' . $cacheKey . '"');
        }

        return $cacheKey;
    }


    /**
     * @return bool
     */
    public function clearFileCache()
    {
        $count = 0;
        $dir = rtrim($this->config['cachePath'], '/') . '/file';
        if (is_dir($dir)) {
            $list = scandir($dir);
            foreach ($list as $file) {
                if ($file[0] == '.') {
                    continue;
                } elseif (is_file($dir . '/' . $file)) {
                    @unlink($dir . '/' . $file);
                    $count++;
                }
            }
        }

        return $count > 0;
    }


    /**
     * @param $id
     * @param array $options
     * @param array $args
     *
     * @return mixed|string
     */
    public function makeUrl($id, $options = array(), $args = array())
    {
        $scheme = !empty($options['scheme'])
            ? $options['scheme']
            : $this->config['scheme'];
        if (strtolower($scheme) == 'uri' && !empty($options['uri'])) {
            $url = $options['uri'];
            if (!empty($args)) {
                if (is_array($args)) {
                    $args = rtrim(modX::toQueryString($args), '?&');
                }
                $url .= strpos($url, '?') !== false
                    ? '&'
                    : '?';
                $url .= ltrim(trim($args), '?&');
            }
        } else {
            if (!empty($options['context_key'])) {
                $context = $options['context_key'];
            } elseif (!empty($options['context'])) {
                $context = $options['context'];
            } else {
                $context = '';
            }
            if (strtolower($scheme) == 'uri') {
                $scheme = -1;
            }
            $url = $this->modx->makeUrl($id, $context, $args, $scheme, $options);
        }

        return $url;
    }


    /**
     * Returns array with options for cache
     *
     * @param $options
     *
     * @return array
     */
    protected function getCacheOptions($options = array())
    {
        if (empty($options)) {
            $options = $this->config;
        }

        $cacheOptions = array(
            xPDO::OPT_CACHE_KEY => !empty($options['cache_key']) || !empty($options['cacheKey'])
                ? 'default'
                : (!empty($this->modx->resource)
                    ? $this->modx->getOption('cache_resource_key', null, 'resource')
                    : 'default'),

            xPDO::OPT_CACHE_HANDLER => !empty($options['cache_handler'])
                ? $options['cache_handler']
                : $this->modx->getOption('cache_resource_handler', null, 'xPDOFileCache'),

            xPDO::OPT_CACHE_EXPIRES => isset($options['cacheTime']) && $options['cacheTime'] !== ''
                ? (integer)$options['cacheTime']
                : (integer)$this->modx->getOption('cache_resource_expires', null, 0),
        );

        return $cacheOptions;
    }


    /**
     * Returns key for cache of specified options
     *
     * @var mixed $options
     *
     * @return bool|string
     */
    protected function getCacheKey($options = array())
    {
        if (empty($options)) {
            $options = $this->config;
        }

        if (!empty($options['cache_key'])) {
            if (!empty($options['cacheKey']) && $options['cacheKey'] !== $options['cache_key'] && !self::$warnedCacheKeyAlias) {
                self::$warnedCacheKeyAlias = true;
                $this->modx->log(modX::LOG_LEVEL_ERROR, '[pdoTools] Both cacheKey and cache_key are set with different values: cache_key takes precedence. Use the canonical cacheKey only.');
            }

            return $options['cache_key'];
        } elseif (!empty($options['cacheKey'])) {
            return $options['cacheKey'];
        }

        $key = !empty($this->modx->resource)
            ? $this->modx->resource->getCacheKey()
            : '';
        if (is_array($options)) {
            $options['cache_user'] = isset($options['cache_user'])
                ? (integer)$options['cache_user']
                : $this->modx->user->id;
        }

        return $key . '/' . sha1(serialize($options));
    }


    /**
     * Flatten array of placeholders with nested arrays
     *
     * @param $array
     * @param string $plPrefix
     *
     * @return array
     */
    protected function flattenArray($array, $plPrefix = '')
    {
        $result = array();

        foreach ($array as $k => $v) {
            if (is_array($v)) {
                $result = array_merge($result, $this->flattenArray($v, $plPrefix . $k . '.'));
            } else {
                $result[$plPrefix . $k] = $v;
            }
        }

        return $result;
    }


    /**
     * Log Fenom modifier call
     *
     * @param $value
     * @param $filter
     * @param array $properties
     */
    public function debugParserModifier($value, $filter, $properties = array())
    {
        if (is_array($value)) {
            $value = trim(print_r($value, true));
        }
        if (!empty($properties)) {
            $properties = htmlentities(print_r($properties, true), ENT_QUOTES, 'UTF-8');
            $tag = '{' . $value . ' | ' . $filter . ' : ' . $properties . '}';
        } else {
            $tag = '{' . $value . ' | ' . $filter . '}';
        }

        $this->debugParser($tag);
    }


    /**
     * Log Fenom method call
     *
     * @param $method
     * @param $name
     * @param array $properties
     */
    public function debugParserMethod($method, $name, $properties = array())
    {
        if (is_array($name)) {
            $name = trim(print_r($name, true));
        }
        if (!empty($properties)) {
            $properties = htmlentities(print_r($properties, true), ENT_QUOTES, 'UTF-8');
            $tag = '{$_modx->' . $method . '("' . $name . '", ' . $properties . ')}';
        } else {
            $tag = '{$_modx->' . $method . '("' . $name . '")}';
        }

        $this->debugParser($tag);
    }


    /**
     * Pass data to debugParser
     *
     * @param $tag
     */
    protected function debugParser($tag)
    {
        if ($this->modx->parser instanceof debugPdoParser) {
            /** @var debugPdoParser $parser */
            $parser = $this->modx->parser;
            $hash = sha1($tag);

            if (!isset($this->tags[$hash])) {
                $this->tags[$hash] = array(
                    'queries' => $this->modx->executedQueries,
                    'queries_time' => $this->modx->queryTime,
                    'parse_time' => microtime(true),
                );
            } else {
                $queries = $this->modx->executedQueries - $this->tags[$hash]['queries'];
                $queries_time = number_format(round($this->modx->queryTime - $this->tags[$hash]['queries_time'], 7), 7);
                $parse_time = number_format(round(microtime(true) - $this->tags[$hash]['parse_time'], 7), 7);
                if (!isset($parser->tags[$hash])) {
                    $parser->tags[$hash] = array(
                        'tag' => $tag,
                        'attempts' => 1,
                        'queries' => $queries,
                        'queries_time' => $queries_time,
                        'parse_time' => $parse_time,
                    );
                } else {
                    $parser->tags[$hash]['attempts'] += 1;
                    $parser->tags[$hash]['queries'] += $queries;
                    $parser->tags[$hash]['queries_time'] += $queries_time;
                    $parser->tags[$hash]['parse_time'] += $parse_time;
                }
                unset($this->tags[$hash]);
            }
        }
    }

    /**
     * @param string $extension
     * @param string $type
     * @return bool
     */
    private function isAllowedFileExtension($extension, $type = '')
    {
        switch ($type) {
        	case 'modChunk':
                $result = in_array($extension, $this->config['chunkExtensions'], true);
        		break;
            case 'modSnippet':
                $result = $extension === 'php';
                break;
            default:
                $result = false;
        }

        return $result;
    }
}
