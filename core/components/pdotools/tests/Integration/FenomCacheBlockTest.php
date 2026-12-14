<?php

namespace ModxPro\PdoTools\Tests\Integration;

class FenomCacheBlockTest extends ModxTestCase
{
    /**
     * Stored keys are the template names under the fenomcache/ prefix.
     *
     * @var string[]
     */
    protected $cacheKeys = array(
        '__test_357_main',
        '__test_357_zero',
        '__test_357_empty',
        '__test_357_outer',
        '__test_357_inner',
        '__test_357_life1',
        '__test_357_pos',
        '0',
        'app/block357',
    );

    protected function setUp(): void
    {
        parent::setUp();
        foreach ($this->cacheKeys as $key) {
            $this->modx()->cacheManager->delete($this->prefixed($key));
        }
    }

    protected function tearDown(): void
    {
        foreach ($this->cacheKeys as $key) {
            $this->modx()->cacheManager->delete($this->prefixed($key));
        }
        parent::tearDown();
    }

    /**
     * @param string $name chunk name in DB
     * @param string $content
     * @param string $cacheKey bare cache name (context prefix added at runtime)
     */
    protected function makeChunk($name, $content, $cacheKey)
    {
        // NOTE: set() per field, not fromArray(), and content last:
        // set('snippet', ...) after set('content', ...) resets the
        // content to 0 on modChunk (modElement::set behaviour), and
        // fromArray() with raw values mangles strings starting '{'.
        $chunk = $this->modx()->newObject('modChunk');
        $chunk->set('name', $name);
        $chunk->set('snippet', 0);
        $chunk->set('locked', 0);
        $chunk->set('content', $content);
        $this->assertTrue($chunk->save(), 'Failed to save test chunk ' . $name);
        $this->created[] = array('modChunk', (int)$chunk->get('id'));
        $this->cacheKeys[] = $cacheKey;

        return new \pdotools($this->modx(), array('useFenom' => true));
    }

    /**
     * Context-scoped cache key used by the {cache} block (#519).
     *
     * @param string $name
     * @return string
     */
    protected function prefixed($name)
    {
        return 'fenomcache/' . md5((string)$this->modx()->context->get('key')) . '/' . $name;
    }

    /**
     * @param string $name bare cache name
     * @return mixed
     */
    protected function cachedValue($name)
    {
        return $this->modx()->cacheManager->get($this->prefixed($name));
    }

    /**
     * setCompileDir must honour absolute directories outside the core
     * instead of rebuilding them under MODX_CORE_PATH (#452).
     */
    public function testCompileDirOutsideCoreIsKept()
    {
        $tools = new \pdotools($this->modx(), array('useFenom' => true));
        $fenom = $tools->getFenom();

        $dir = rtrim(sys_get_temp_dir(), '/') . '/pdotools452_' . uniqid() . '/file';
        try {
            $fenom->setCompileDir($dir);
            $ref = new \ReflectionProperty('Fenom', '_compile_dir');
            $ref->setAccessible(true);
            $this->assertSame($dir, rtrim($ref->getValue($fenom), '/'));
            $this->assertDirectoryExists($dir);
        } finally {
            $created = dirname($dir);
            if (is_dir($created)) {
                foreach (glob($created . '/*') as $file) {
                    if (is_file($file)) {
                        unlink($file);
                    }
                }
                rmdir($dir);
                rmdir($created);
            }
        }
    }

    /**
     * Relative compile dirs keep the historical core anchor (#452).
     */
    public function testCompileDirRelativeAnchorsToCore()
    {
        $tools = new \pdotools($this->modx(), array('useFenom' => true));
        $fenom = $tools->getFenom();

        $rel = 'cache/default/pdotools452rel/file';
        $abs = MODX_CORE_PATH . $rel;
        try {
            $fenom->setCompileDir($rel);
            $ref = new \ReflectionProperty('Fenom', '_compile_dir');
            $ref->setAccessible(true);
            $this->assertSame($abs, rtrim($ref->getValue($fenom), '/'));
            $this->assertDirectoryExists($abs);
        } finally {
            if (is_dir($abs)) {
                rmdir($abs);
                rmdir(dirname($abs));
            }
        }
    }

    /**
     * A missing elements directory must be created, not silently
     * substituted with the core cache directory (#453): a template
     * existing only under core/cache must not be picked up.
     */
    public function testMissingElementsDirIsCreatedNotCacheFallback()
    {
        $base = rtrim(sys_get_temp_dir(), '/') . '/pdotools453_' . uniqid();
        $dir = $base . '/elements';
        $cacheFile = MODX_CORE_PATH . 'cache/pdotools453_' . uniqid() . '.tpl';
        file_put_contents($cacheFile, 'WRONGFILE453');
        $tools = new \pdotools($this->modx(), array(
            'useFenom' => true,
            'elementsPath' => $dir,
        ));

        try {
            $tools->getFenom();
            $this->assertDirectoryExists($dir);
            // file: includes in the fresh dir fail visibly; the
            // same-named file in core/cache is not read instead.
            $name = basename($cacheFile);
            $this->assertSame('', (string)$tools->getChunk('@INLINE {include "file:' . $name . '"}'));
        } finally {
            unlink($cacheFile);
            if (is_dir($dir)) {
                rmdir($dir);
            }
            if (is_dir($base)) {
                rmdir($base);
            }
        }
    }

    /**
     * The same block name in another context must not serve the first
     * context's output (#519).
     */
    public function testCacheKeyIsScopedToContext()
    {
        $webTools = $this->makeChunk('__test_357_ctx_tpl', "{cache '__test_357_ctx' lifetime=3600}CTX{\$x}{/cache}", '__test_357_ctx');

        $ctxKey = 'fenomcache/' . md5('mgr') . '/__test_357_ctx';
        try {
            $this->assertSame('CTXONE', $webTools->getChunk('__test_357_ctx_tpl', array('x' => 'ONE')));
            $this->assertSame('CTXONE', $this->cachedValue('__test_357_ctx'));

            // Same instance: the context key must be read fresh (#519).
            $this->modx()->switchContext('mgr');
            $this->assertSame('CTXTWO', $webTools->getChunk('__test_357_ctx_tpl', array('x' => 'TWO')));
            $this->assertSame('CTXTWO', $this->modx()->cacheManager->get($ctxKey));

            $this->modx()->switchContext('web');
            $this->assertSame('CTXONE', $webTools->getChunk('__test_357_ctx_tpl', array('x' => 'THREE')));
        } finally {
            $this->modx()->switchContext('web');
            $this->modx()->cacheManager->delete($ctxKey);
        }
    }

    /**
     * A throwing cache handler must not break the rendered block: get()
     * is fail-open like set() (#519).
     */
    public function testCacheFailuresAreFailOpen()
    {
        $tools = $this->makeChunk('__test_357_failopen_tpl', "{cache '__test_357_failopen' lifetime=3600}OPEN{\$x}{/cache}", '__test_357_failopen');
        $modx = $this->modx();
        $original = $modx->cacheManager;
        $modx->cacheManager = new class($modx) extends \modCacheManager {
            public function get($key, $options = array())
            {
                throw new \RuntimeException('cache get failed');
            }

            public function set($key, &$var, $lifetime = 0, $options = array())
            {
                throw new \RuntimeException('cache set failed');
            }
        };
        try {
            $this->assertSame('OPENONE', $tools->getChunk('__test_357_failopen_tpl', array('x' => 'ONE')));
        } finally {
            $modx->cacheManager = $original;
        }
    }

    public function testCacheBlockHitServesStoredOutput()
    {
        $tools = $this->makeChunk('__test_357_main_tpl', "{cache '__test_357_main' lifetime=3600}VAL{\$x}{/cache}", '__test_357_main');

        $this->assertSame('VALONE', $tools->getChunk('__test_357_main_tpl', array('x' => 'ONE')));
        $this->assertSame('VALONE', $this->cachedValue('__test_357_main'));

        // Second render with another value must come from the cache.
        $this->assertSame('VALONE', $tools->getChunk('__test_357_main_tpl', array('x' => 'TWO')));
    }

    public function testFalsyContentsAreCachedStrictly()
    {
        $tools = $this->makeChunk('__test_357_zero_tpl', "{cache '__test_357_zero' lifetime=3600}{\$x}{/cache}", '__test_357_zero');
        $this->assertSame('0', $tools->getChunk('__test_357_zero_tpl', array('x' => '0')));
        $this->assertSame('0', $this->cachedValue('__test_357_zero'));
        $this->assertSame('0', $tools->getChunk('__test_357_zero_tpl', array('x' => 'ZZZ')));

        $tools = $this->makeChunk('__test_357_empty_tpl', "{cache '__test_357_empty' lifetime=3600}{\$x}{/cache}", '__test_357_empty');
        $this->assertSame('', $tools->getChunk('__test_357_empty_tpl', array('x' => '')));
        $this->assertSame('', $this->cachedValue('__test_357_empty'));
        // Hit, not re-render: a new x still renders the stored empty string.
        $this->assertSame('', $tools->getChunk('__test_357_empty_tpl', array('x' => 'ZZZ')));
    }

    public function testOptionsParameterIsRejected()
    {
        // `options` is not part of the tag API (cacheManager set() drops
        // it for security): like any unknown Fenom parameter it fails
        // compilation loudly instead of being silently ignored, and
        // pdoTools renders the chunk empty.
        $tools = $this->makeChunk(
            '__test_357_options_tpl',
            "{cache '__test_357_options' lifetime=3600 options='something'}OPT{\$x}{/cache}",
            '__test_357_options'
        );

        $this->assertSame('', (string)$tools->getChunk('__test_357_options_tpl', array('x' => 'ONE')));
        $cached = $this->cachedValue('__test_357_options');
        $this->assertTrue($cached === false || $cached === null);
    }

    public function testVariableCacheNameIsRejected()
    {
        $tools = $this->makeChunk('__test_357_varname_tpl', "{cache \$x}VAR{\$x}{/cache}", 'sneaky357');

        // Compilation fails inside pdoTools (logged, empty template):
        // nothing is rendered and nothing is cached under the variable.
        $this->assertSame('', (string)$tools->getChunk('__test_357_varname_tpl', array('x' => 'sneaky357')));
        $cached = $this->cachedValue('sneaky357');
        $this->assertTrue($cached === false || $cached === null);
    }

    public function testSlashCacheNameIsRejected()
    {
        $tools = $this->makeChunk('__test_357_slash_tpl', "{cache '__test_357/../escape357'}SL{\$x}{/cache}", '__test_357/../escape357');

        // Names with '..' segments are rejected at compile time:
        // nothing renders and nothing is cached under the slashed key.
        $this->assertSame('', (string)$tools->getChunk('__test_357_slash_tpl', array('x' => 'ONE')));
        $cached = $this->cachedValue('__test_357/../escape357');
        $this->assertTrue($cached === false || $cached === null);
    }

    public function testNestedCacheBlocks()
    {
        $tools = $this->makeChunk(
            '__test_357_nested_tpl',
            "{cache '__test_357_outer' lifetime=3600}OUT[{cache '__test_357_inner' lifetime=3600}IN{\$x}{/cache}]{/cache}",
            '__test_357_outer'
        );
        $this->cacheKeys[] = '__test_357_inner';

        $this->assertSame('OUT[INONE]', $tools->getChunk('__test_357_nested_tpl', array('x' => 'ONE')));
        $this->assertSame('OUT[INONE]', $tools->getChunk('__test_357_nested_tpl', array('x' => 'TWO')));
        $this->assertSame('OUT[INONE]', $this->cachedValue('__test_357_outer'));
        $this->assertSame('INONE', $this->cachedValue('__test_357_inner'));
    }

    public function testExceptionInsideBlockDoesNotLeakOutputBuffer()
    {
        $tools = $this->makeChunk(
            '__test_357_throw_tpl',
            "BEFORE[{cache '__test_357_throw' lifetime=3600}BODY{\$x|preg_split:'/a/e'}{/cache}]AFTERMARKER",
            '__test_357_throw'
        );
        $plain = $this->makeChunk('__test_357_throwplain_tpl', "BEFOREP[{\$x|preg_split:'/a/e'}]AFTERP", '__test_357_throwplain');

        $before = ob_get_level();
        $tools->getChunk('__test_357_throw_tpl', array('x' => 'aaa'));
        $deltaCache = ob_get_level() - $before;

        $before = ob_get_level();
        $plain->getChunk('__test_357_throwplain_tpl', array('x' => 'aaa'));
        $deltaPlain = ob_get_level() - $before;

        // The cache block must not leave its own buffer open: same delta
        // as the genuinely throwing template without {cache}.
        $this->assertSame($deltaPlain, $deltaCache);
        $cached = $this->cachedValue('__test_357_throw');
        $this->assertTrue($cached === false || $cached === null);
    }

    public function testLifetimeExpiry()
    {
        $tools = $this->makeChunk('__test_357_life1_tpl', "{cache '__test_357_life1' lifetime=1}L1{\$x}{/cache}", '__test_357_life1');

        $this->assertSame('L1ONE', $tools->getChunk('__test_357_life1_tpl', array('x' => 'ONE')));
        sleep(2);
        $this->assertSame('L1TWO', $tools->getChunk('__test_357_life1_tpl', array('x' => 'TWO')));
    }

    public function testPositionalLifetimeZeroNameAndInternalSlash()
    {
        $tools = $this->makeChunk('__test_357_pos_tpl', "{cache '__test_357_pos' 3600}POS{\$x}{/cache}", '__test_357_pos');
        $this->assertSame('POSONE', $tools->getChunk('__test_357_pos_tpl', array('x' => 'ONE')));
        $this->assertSame('POSONE', $this->cachedValue('__test_357_pos'));

        $tools = $this->makeChunk('__test_357_zeroname_tpl', "{cache '0'}ZERO{\$x}{/cache}", '0');
        $this->assertSame('ZEROONE', $tools->getChunk('__test_357_zeroname_tpl', array('x' => 'ONE')));
        $this->assertSame('ZEROONE', $this->cachedValue('0'));

        $tools = $this->makeChunk('__test_357_slashok_tpl', "{cache 'app/block357'}SLASH{\$x}{/cache}", 'app/block357');
        $this->assertSame('SLASHONE', $tools->getChunk('__test_357_slashok_tpl', array('x' => 'ONE')));
        $this->assertSame('SLASHONE', $this->cachedValue('app/block357'));
    }
}
