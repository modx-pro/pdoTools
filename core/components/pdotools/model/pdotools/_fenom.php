<?php

if (!class_exists('Fenom')) {
    require dirname(dirname(dirname(__FILE__))) . '/vendor/autoload.php';
    Fenom::registerAutoload();
}

class FenomX extends Fenom
{
    /** @var pdoTools $pdoTools */
    protected $pdoTools;
    /** @var modX $modx */
    protected $modx;


    /**
     * FenomX constructor.
     *
     * @param pdoTools $pdoTools
     */
    public function __construct(pdoTools $pdoTools)
    {
        if (!class_exists('modChunkProvider')) {
            require dirname(dirname(__FILE__)) . '/fenom/Providers/ModChunk.php';
            require dirname(dirname(__FILE__)) . '/fenom/Providers/ModTemplate.php';
            require dirname(dirname(__FILE__)) . '/fenom/Providers/ModFile.php';
        }
        $provider = new modChunkProvider($pdoTools);

        parent::__construct($provider);

        $this->setCompileDir(rtrim($pdoTools->config['cachePath'], '/') . '/file');
        // Versioned compile id: templates compiled by pre-backport Fenom
        // 2.12.1 carry breakable comments and must not be reused (#511).
        $this->setCompileId('2141_');
        $this->addProvider('template', new modTemplateProvider($pdoTools));
        $this->addProvider('file', new modFileProvider($pdoTools));

        $default_options = array(
            'disable_cache' => !$pdoTools->config['useFenomCache'],
            'force_compile' => !$pdoTools->config['useFenomCache'],
            'force_include' => !$pdoTools->config['useFenomCache'],
            'auto_reload' => $pdoTools->config['useFenomCache'],
        );
        if ($options = json_decode($pdoTools->modx->getOption('pdotools_fenom_options'), true)) {
            $options = array_merge($default_options, $options);
        } else {
            $options = $default_options;
        }
        if (!$pdoTools->config['useFenomPHP']) {
            $this->removeAccessor('php');
            $options['disable_native_funcs'] = true;
        }
        $this->setOptions($options);

        $this->pdoTools = $pdoTools;
        $this->modx = $pdoTools->modx;

        $this->_addDefaultModifiers();

        $this->modx->invokeEvent(
            'pdoToolsOnFenomInit',
            array(
                'fenom' => $this,
                'config' => $pdoTools->config,
            )
        );
    }


    /**
     * Set compile directory
     *
     * @param string $dir directory to store compiled templates in
     *
     * @throws LogicException
     * @return Fenom
     */
    public function setCompileDir($dir)
    {
        // Use the given directory as is: rebuilding it under
        // MODX_CORE_PATH silently moved compile dirs outside the core
        // (e.g. /var/cache/pdotools) back inside it, ignoring the
        // pdotools_cache_path setting (#452). Relative paths keep the
        // historical core-anchored meaning.
        $windowsAbsolute = (bool)preg_match('#^([a-zA-Z]:[\\\\/]|\\\\)#', $dir);
        if (!$windowsAbsolute && (strpos($dir, '/') !== 0 || strpos(trim($dir, '/'), '/') === false)) {
            // Relative paths (and a pathological root-only "/file" from
            // an empty cachePath) keep the historical core anchor.
            $dir = MODX_CORE_PATH . ltrim($dir, '/');
        }
        if (!is_dir($dir) && !@mkdir($dir, 0755, true) && !is_dir($dir)) {
            // Creation failed (permissions/race): the parent check
            // below reports it as not writable.
        }

        return parent::setCompileDir($dir);
    }


    /**
     * Add default modifiers
     */
    protected function _addDefaultModifiers()
    {
        $modx = $this->modx;
        $pdo = $this->pdoTools;
        $fenom = $this;
        if (!$micro = $pdo->getStore('microMODX')) {
            if (!class_exists('microMODX')) {
                require '_micromodx.php';
            }
            $micro = new microMODX($pdo);
            $pdo->setStore('microMODX', $micro);
        }

        // PHP Functions
        $this->_allowed_funcs = array_merge(
            $this->_allowed_funcs,
            array(
                'rand' => 1,
                'number_format' => 1,
                'array_merge' => 1,
            )
        );

        $this->_modifiers = array_merge(
            $this->_modifiers,
            array(
                'md5' => 'md5',
                'sha1' => 'sha1',
                'crc32' => 'crc32',
                'urldecode' => 'urldecode',
                'urlencode' => 'urlencode',
                'rawurldecode' => 'rawurldecode',
                'base64_decode' => 'base64_decode',
                'base64_encode' => 'base64_encode',
                'http_build_query' => 'http_build_query',
                'print_r' => 'print_r',
                'var_dump' => 'var_dump',
                'dump' => 'var_dump',
                'nl2br' => 'nl2br',
                'ellipsis' => 'Fenom\Modifier::truncate',
                'len' => 'Fenom\Modifier::length',
                'length' => 'Fenom\Modifier::length',
                'strlen' => 'Fenom\Modifier::length',
                'number_format' => 'number_format',
                'number' => 'number_format',
                'reset' => 'reset',
                'end' => 'end',
            )
        );

        // String Modifiers

        $this->_modifiers['lower'] =
        $this->_modifiers['low'] =
        $this->_modifiers['lcase'] =
        $this->_modifiers['lowercase'] =
        $this->_modifiers['strtolower'] = function ($string, $enc = 'utf-8') {
            return function_exists('mb_strtolower')
                ? mb_strtolower($string, $enc)
                : strtolower($string);
        };

        $this->_modifiers['upper'] =
        $this->_modifiers['up'] =
        $this->_modifiers['ucase'] =
        $this->_modifiers['uppercase'] =
        $this->_modifiers['strtoupper'] = function ($string, $enc = 'utf-8') {
            return function_exists('mb_strtoupper')
                ? mb_strtoupper($string, $enc)
                : strtoupper($string);
        };

        $this->_modifiers['ucwords'] = function ($string, $enc = 'utf-8') {
            return function_exists('mb_convert_case')
                ? mb_convert_case($string, MB_CASE_TITLE, $enc)
                : ucwords($string);
        };

        $this->_modifiers['ucfirst'] = function ($string, $enc = 'utf-8') {
            return function_exists('mb_strtoupper')
                ? mb_strtoupper(mb_substr($string, 0, 1, $enc), $enc)
                . mb_strtolower(mb_substr($string, 1, null, $enc), $enc)
                : ucfirst($string);
        };

        $this->_modifiers['htmlent'] =
        $this->_modifiers['htmlentities'] = function ($string, $enc = 'utf-8') {
            return htmlentities($string, ENT_QUOTES, $enc);
        };

        $this->_modifiers['limit'] = function ($string, $limit = 100, $enc = 'utf-8') {
            $string = html_entity_decode($string, ENT_COMPAT, $enc);

            return function_exists('mb_substr')
                ? mb_substr($string, 0, $limit, $enc)
                : substr($string, 0, $limit);
        };

        $this->_modifiers['esc'] =
        $this->_modifiers['tag'] = function ($string) {
            $string = preg_replace('/&amp;(#[0-9]+|[a-z]+);/i', '&$1;', htmlspecialchars($string));

            return str_replace(
                array('[', ']', '`', '{', '}'),
                array('&#91;', '&#93;', '&#96;', '&#123;', '&#125;'),
                $string
            );
        };

        $this->_modifiers['notags'] =
        $this->_modifiers['striptags'] =
        $this->_modifiers['stripTags'] =
        $this->_modifiers['strip_tags'] = function ($string, $allowable_tags = null) {
            return strip_tags($string, $allowable_tags);
        };

        $this->_modifiers['stripmodxtags'] = function ($string) {
            return preg_replace("/\\[\\[([^\\[\\]]++|(?R))*?\\]\\]/s", '', $string);
        };

        $this->_modifiers['cdata'] = function ($string, $enc = 'utf-8') {
            if (function_exists('mb_strlen')) {
                $len = mb_strlen($string, $enc);
                if (mb_strpos($string, '[', 0, $enc) === 0) {
                    $string = ' ' . $string;
                }
                if (mb_strpos($string, ']', 0, $enc) === $len) {
                    $string = $string . ' ';
                }
            } else {
                $len = strlen($string);
                if (strpos($string, '[') === 0) {
                    $string = ' ' . $string;
                }
                if (strpos($string, ']') === $len) {
                    $string = $string . ' ';
                }
            }

            return "<![CDATA[{$string}]]>";
        };


        $this->_modifiers['reverse'] =
        $this->_modifiers['strrev'] = function ($string) {
            if (is_array($string)) {
                $string = array_reverse($string);
            } else {
                $ar = array();
                preg_match_all('/(\d+)?./us', $string, $ar);
                $string = join('', array_reverse($ar[0]));
            }

            return $string;
        };

        $this->_modifiers['wordwrap'] = function ($string, $width = null, $break = "<br />\n ") {
            if (!$width) {
                $width = 70;
            }

            return wordwrap($string, $width, $break, false);
        };

        $this->_modifiers['wordwrapcut'] = function ($string, $width = null, $break = "<br />\n ") {
            if (!$width) {
                $width = 70;
            }

            return wordwrap($string, $width, $break, true);
        };

        $this->_modifiers['fuzzydate'] = function ($date, $format = '%b %e') use ($modx, $pdo) {
            $output = '&mdash;';

            if (!empty($date)) {
                if (empty($modx->lexicon)) {
                    $modx->getService('lexicon', 'modLexicon');
                }
                $modx->lexicon->load('filters');
                $time = !is_numeric($date)
                    ? strtotime($date)
                    : $date;
                if ($time >= strtotime('today')) {
                    $output = $modx->lexicon('today_at', array('time' => $pdo->formatDate('%I:%M %p', $time)));
                } elseif ($time >= strtotime('yesterday')) {
                    $output = $modx->lexicon('yesterday_at', array('time' => $pdo->formatDate('%I:%M %p', $time)));
                } else {
                    $output = $pdo->formatDate($format, $time);
                }
            }

            return $output;
        };

        // Conditional Operators

        $this->_modifiers['ismember'] =
        $this->_modifiers['memberof'] =
        $this->_modifiers['mo'] = function ($id, $groups = array(), $matchAll = false) use ($modx, $pdo) {
            $pdo->debugParserModifier($id, 'ismember', $groups);
            if (is_string($groups)) {
                $groups = array_map('trim', explode(',', $groups));
            }

            /** @var $user modUser */
            if (empty($id)) {
                $id = $modx->user->get('id');
                $user = $modx->user;
            } else {
                $user = $modx->getObject('modUser', ['id' => intval($id)]);
            }
            $member = is_object($user) ? $user->isMember($groups, $matchAll) : false;
            $pdo->debugParserModifier($id, 'ismember', $groups);

            return $member;
        };

        $this->_modifiers['isloggedin'] = function ($ctx = null) use ($modx) {
            if (empty($ctx)) {
                $ctx = $modx->context->get('key');
            }

            return $modx->user->isAuthenticated($ctx);
        };

        $this->_modifiers['isnotloggedin'] = function ($ctx = null) use ($modx) {
            if (empty($ctx)) {
                $ctx = $modx->context->get('key');
            }

            return !$modx->user->isAuthenticated($ctx);
        };

        // Custom modifiers

        $this->_modifiers['declension'] =
        $this->_modifiers['decl'] = function ($amount, $variants, $number = false, $delimiter = '|') use ($modx) {
            $variants = explode($delimiter, $variants);
            if (count($variants) < 2) {
                $variants = array_fill(0, 3, $variants[0]);
            } elseif (count($variants) < 3) {
                $variants[2] = $variants[1];
            }
            $modulusOneHundred = $amount % 100;
            switch ($amount % 10) {
                case 1:
                    $text = $modulusOneHundred == 11
                        ? $variants[2]
                        : $variants[0];
                    break;
                case 2:
                case 3:
                case 4:
                    $text = ($modulusOneHundred > 10) && ($modulusOneHundred < 20)
                        ? $variants[2]
                        : $variants[1];
                    break;
                default:
                    $text = $variants[2];
            }

            return $number
                ? $amount . ' ' . $text
                : $text;
        };

        // MODX Functions

        $this->_modifiers['url'] = function ($id, $options = array(), $args = array()) use ($pdo) {
            $properties = array_merge($options, $args);
            $pdo->debugParserModifier($id, 'url', $properties);
            $url = $pdo->makeUrl($id, $options, $args);
            $pdo->debugParserModifier($id, 'url', $properties);

            return $url;
        };

        $this->_modifiers['lexicon'] = function ($key, $params = array(), $language = '') use ($modx) {
            return $modx->lexicon($key, $params, $language);
        };

        $this->_modifiers['user'] =
        $this->_modifiers['userinfo'] = function ($id, $field = 'username') use ($modx, $pdo) {
            $pdo->debugParserModifier($id, 'user', $field);
            if (empty($id)) {
                $id = $modx->user->get('id');
            }
            $output = '';
            $data = array();
            /** @var modUser $user */
            if ($user = $modx->getObject('modUser', $id)) {
                $data = $user->toArray();
                /** @var modUserProfile $profile */
                if ($profile = $user->Profile) {
                    $tmp = $profile->toArray();
                    unset($tmp['id']);
                    $data = array_merge($data, $tmp);
                }
                $data = $pdo->stripSensitiveUserData($data);
            }
            if (!empty($data)) {
                if (strpos($field, 'extended.') === 0 && isset($data['extended'][substr($field, 9)])) {
                    $output = $data['extended'][substr($field, 9)];
                } elseif (strpos($field, 'remote_data.') === 0 && isset($data['remote_data'][substr($field, 12)])) {
                    $output = $data['remote_data'][substr($field, 12)];
                } elseif (isset($data[$field])) {
                    $output = $data[$field];
                }
            }
            $pdo->debugParserModifier($id, 'user', $field);

            return $output;
        };

        $this->_modifiers['resource'] = function ($id, $field = null) use ($pdo, $modx, $fenom) {
            $pdo->debugParserModifier($id, 'resource');
            /** @var modResource $resource */
            if (empty($id)) {
                $resource = $modx->resource;
            } elseif (!is_numeric($id)) {
                $field = $id;
                $resource = $modx->resource;
            } elseif (!$resource = $pdo->getStore($id, 'resource')) {
                $resource = $modx->getObject('modResource', ['id' => intval($id)]);
                $pdo->setStore($id, $resource, 'resource');
            }

            $output = '';
            if (!empty($resource)) {
                if (!empty($field)) {
                    if (strtolower($field) == 'content') {
                        $output = $resource->getContent();
                    } else {
                        $output = $resource->get($field);
                        if (is_null($output)) {
                            $output = $resource->getTVValue(preg_replace('#^tv\.#i', '', $field));
                        }
                    }
                } else {
                    $output = $resource->toArray();
                }
            }
            $pdo->debugParserModifier($id, 'resource');

            return $output;
        };

        // Note: a '!' prefix on $name does not defer execution to the
        // uncacheable pass and does not make the output uncacheable
        // across requests; within one request it only skips the
        // element-output cache. See the warning logged once per
        // process by pdoTools::_loadElement().
        $this->_modifiers['snippet'] = function ($name, $params = array()) use ($pdo) {
            $pdo->debugParserModifier($name, 'snippet', $params);
            $result = $pdo->runSnippet($name, $params);
            $pdo->debugParserModifier($name, 'snippet', $params);

            return $result;
        };

        $this->_modifiers['chunk'] = function ($name, $params = array()) use ($pdo) {
            $pdo->debugParserModifier($name, 'chunk', $params);
            $result = $pdo->getChunk($name, $params);
            $pdo->debugParserModifier($name, 'chunk', $params);

            return $result;
        };

        // Developer Functions

        $this->_modifiers['print'] = function ($var, $wrap = true) use ($fenom) {
            $output = print_r($var, true);
            $output = $fenom->_modifiers['esc']($output);
            if ($wrap) {
                $output = '<pre>' . $output . '</pre>';
            }

            return $output;
        };

        $this->_modifiers['setPlaceholder'] =
        $this->_modifiers['toPlaceholder'] = function ($value, $key) use ($modx) {
            $modx->toPlaceholder($key, $value);
        };

        $this->_modifiers['placeholder'] =
        $this->_modifiers['fromPlaceholder'] = function ($key) use ($modx) {
            return $modx->getPlaceholder($key);
        };

        $this->_modifiers['cssToHead'] = function ($string, $media = null) use ($micro) {
            $micro->regClientCSS($string, $media);
        };

        $this->_modifiers['htmlToHead'] = function ($string) use ($micro) {
            $micro->regClientStartupHTMLBlock($string);
        };

        $this->_modifiers['htmlToBottom'] = function ($string) use ($micro) {
            $micro->regClientHTMLBlock($string);
        };

        $this->_modifiers['jsToHead'] = function ($string, $plaintext = false) use ($micro) {
            $micro->regClientStartupScript($string, $plaintext);
        };

        $this->_modifiers['jsToBottom'] = function ($string, $plaintext = false) use ($micro) {
            $micro->regClientScript($string, $plaintext);
        };

        $this->_modifiers['json_encode'] =
        $this->_modifiers['toJSON'] = function ($array, $options = 0, $depth = 512) use ($modx) {
            return PHP_VERSION_ID < 50500
                ? json_encode($array, $options)
                : json_encode($array, $options, $depth);
        };

        $this->_modifiers['json_decode'] =
        $this->_modifiers['fromJSON'] = function ($string, $assoc = true, $depth = 512, $options = 0) use ($modx) {
            return PHP_VERSION_ID < 50400
                ? json_decode($string, $assoc, $depth)
                : json_decode($string, $assoc, $depth, $options);
        };

        $this->_modifiers['setOption'] = function ($var, $key) use ($modx) {
            $this->modx->log(modX::LOG_LEVEL_ERROR, '[pdoTools] The setOption modifier is deprecated and will be removed in the next version.');
            $modx->setOption($key, $var);
        };

        $this->_modifiers['getOption'] =
        $this->_modifiers['option'] =
        $this->_modifiers['config'] = function ($key) use ($modx) {
            return $modx->getOption($key);
        };


        // PCRE Modifiers
        // Took from https://github.com/jasny/twig-extensions/blob/master/src/Jasny/Twig/PcreExtension.php

        $this->_modifiers['preg_quote'] = function ($value, $delimiter = '/') {
            return preg_quote($value, $delimiter);
        };

        $this->_modifiers['preg_match'] = function ($value, $pattern) use ($fenom) {
            if (PHP_VERSION_ID < 50400) {
                $method = new ReflectionMethod($fenom, '_assertNoEval');
                $method->setAccessible(true);
                $method->invoke($fenom, $pattern);
            } else {
                $fenom->_assertNoEval($pattern);
            }

            return preg_match($pattern, $value);
        };

        $this->_modifiers['preg_get'] = function ($value, $pattern, $group = 0) use ($fenom) {
            if (PHP_VERSION_ID < 50400) {
                $method = new ReflectionMethod($fenom, '_assertNoEval');
                $method->setAccessible(true);
                $method->invoke($fenom, $pattern);
            } else {
                $fenom->_assertNoEval($pattern);
            }
            if (!preg_match($pattern, $value, $matches)) {
                return null;
            }

            return isset($matches[$group])
                ? $matches[$group]
                : null;
        };

        $this->_modifiers['preg_get_all'] = function ($value, $pattern, $group = 0) use ($fenom) {
            if (PHP_VERSION_ID < 50400) {
                $method = new ReflectionMethod($fenom, '_assertNoEval');
                $method->setAccessible(true);
                $method->invoke($fenom, $pattern);
            } else {
                $fenom->_assertNoEval($pattern);
            }
            if (!preg_match_all($pattern, $value, $matches, PREG_PATTERN_ORDER)) {
                return array();
            }

            return isset($matches[$group])
                ? $matches[$group]
                : array();
        };

        $this->_modifiers['preg_grep'] = function ($value, $pattern, $flags = '') use ($fenom) {
            $fenom->_assertNoEval($pattern);
            if (is_string($flags)) {
                $flags = $flags == 'invert'
                    ? PREG_GREP_INVERT
                    : 0;
            }

            return preg_grep($pattern, $value, $flags);
        };

        $this->_modifiers['preg_replace'] = function ($value, $pattern, $replacement = '', $limit = -1) use ($fenom) {
            if (PHP_VERSION_ID < 50400) {
                $method = new ReflectionMethod($fenom, '_assertNoEval');
                $method->setAccessible(true);
                $method->invoke($fenom, $pattern);
            } else {
                $fenom->_assertNoEval($pattern);
            }

            return preg_replace($pattern, $replacement, $value, $limit);
        };

        $this->_modifiers['preg_filter'] = function ($value, $pattern, $replacement = '', $limit = -1) use ($fenom) {
            if (PHP_VERSION_ID < 50400) {
                $method = new ReflectionMethod($fenom, '_assertNoEval');
                $method->setAccessible(true);
                $method->invoke($fenom, $pattern);
            } else {
                $fenom->_assertNoEval($pattern);
            }

            return preg_filter($pattern, $replacement, $value, $limit);
        };

        $this->_modifiers['preg_split'] = function ($value, $pattern) use ($fenom) {
            if (PHP_VERSION_ID < 50400) {
                $method = new ReflectionMethod($fenom, '_assertNoEval');
                $method->setAccessible(true);
                $method->invoke($fenom, $pattern);
            } else {
                $fenom->_assertNoEval($pattern);
            }

            return preg_split($pattern, $value);
        };

        // {cache 'name' lifetime=60}...{/cache} — memoize the block
        // output in the MODX cache under 'fenomcache/<context>/<name>',
        // so the same block name cannot serve another context (#519).
        // Names are static string literals; a leading '/', '..' segments
        // and backslashes are rejected, an internal '/' is allowed. A cache
        // miss is checked strictly (=== false || === null), so empty
        // and '0' contents are cached correctly too. `lifetime` is in
        // seconds (0 = no expiry) and may be given positionally.
        // get()/set() are fail-open: a broken cache must not break the page.
        $this->_actions['cache'] = [
            'type'  => self::BLOCK_COMPILER,
            'open'  => static function ($tokens, $scope) {
                $name = false;
                $scope->tpl->parsePlainArg($tokens, $name);
                $params = [
                    'lifetime' => 0,
                ];
                $params = $scope->tpl->parseParams($tokens, $params);
                if (isset($params[0])) {
                    $params['lifetime'] = $params[0];
                }

                if ($name === false || $name === '' || $name[0] === '/'
                    || preg_match('#\\\\#', $name) || preg_match('#(^|/)\.\.(/|$)#', $name)
                    || preg_match('/[\x00-\x1F\x7F]/', $name)
                ) {
                    throw new \RuntimeException("Invalid cache name");
                }

                // Emit the validated name as a PHP literal instead of the
                // raw template token, so escape sequences in the token
                // cannot smuggle separators into the runtime key.
                $scope['name'] = $scope->tpl->tmpVar();
                $scope['params'] = $params;
                $scope['var'] = $scope->tpl->tmpVar();
                $scope['context'] = $scope->tpl->tmpVar();
                $nameLiteral = var_export('/' . $name, true);

                // The context key is hashed: it comes from the DB and may
                // contain path separators, which must not shape the cache path.
                return "{$scope['context']} = md5((string)\$var[\"_modx\"]->context_key);\n"
                    . "{$scope['name']} = 'fenomcache/' . {$scope['context']} . {$nameLiteral};\n"
                    . "{$scope['var']} = null;\n"
                    . "try {\n"
                    . "{$scope['var']} = \$var[\"_modx\"]->cacheManager->get({$scope['name']});\n"
                    . "} catch (\\Throwable \$e) {\n"
                    . "}\n"
                    . "if ({$scope['var']} === false || {$scope['var']} === null) {\n"
                    . "ob_start();\n"
                    . "try {\n";
            },
            'close' => static function ($tokens, $scope) {
                return "} catch (\\Throwable \$e) {\n"
                    . "ob_end_clean();\n"
                    . "throw \$e;\n"
                    . "}\n"
                    . "{$scope['var']} = ob_get_clean();\n"
                    . "try {\n"
                    . "\$var[\"_modx\"]->cacheManager->set({$scope['name']}, {$scope['var']}, (int)({$scope['params']['lifetime']}));\n"
                    . "} catch (\\Throwable \$e) {\n"
                    . "}\n"
                    . "}\n"
                    . "echo {$scope['var']};\n";
            },
        ];

    }


    /**
     * Check that the regex doesn't use the eval modifier
     *
     * @param $pattern
     *
     * @throws Exception
     */
    protected function _assertNoEval($pattern)
    {
        if (is_array($pattern)) {
            foreach ($pattern as $item) {
                $this->_assertNoEval($item);
            }
        } elseif (preg_match('/(.).*\1(.+)$/', trim($pattern), $match) && strpos($match[2], 'e') !== false) {
            throw new LogicException("Using the eval modifier for regular expressions is not allowed: \"$pattern\"");
        }
    }


    /**
     * Modifier autoloader
     *
     * @param string $name
     * @param \Fenom\Template $template
     *
     * @return Closure
     */
    protected function _loadModifier($name, $template)
    {
        $modx = $this->modx;
        $pdo = $this->pdoTools;

        return function ($input, $options = null) use ($name, $modx, $pdo) {
            $pdo->debugParserModifier($input, $name, $options);
            $result = $pdo->runSnippet($name, array(
                'input' => $input,
                'options' => $options,
                'pdoTools' => $pdo,
            ));
            $pdo->debugParserModifier($input, $name, $options);

            return $result === false
                ? $input
                : $result;
        };
    }

}
