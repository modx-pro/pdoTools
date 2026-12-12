<?php

namespace ModxPro\PdoTools\Tests\Integration;

class FenomCacheBlockTest extends ModxTestCase
{
    /**
     * @var string[]
     */
    protected $cacheKeys = array(
        '__test_357_main',
        '__test_357_zero',
        '__test_357_empty',
        '__test_357_options',
        '__test_357_varname',
    );

    protected function setUp(): void
    {
        parent::setUp();
        foreach ($this->cacheKeys as $key) {
            $this->modx()->cacheManager->delete($key);
        }
    }

    protected function tearDown(): void
    {
        foreach ($this->cacheKeys as $key) {
            $this->modx()->cacheManager->delete($key);
        }
        parent::tearDown();
    }

    /**
     * @param string $name
     * @param string $content
     * @return \pdotools
     */
    protected function makeChunk($name, $content)
    {
        // NOTE: set() per field, not fromArray(), and content last:
        // set('snippet', ...) after set('content', ...) resets the
        // content to 0 on modChunk (modElement::set behaviour).
        $chunk = $this->modx()->newObject('modChunk');
        $chunk->set('name', $name);
        $chunk->set('snippet', 0);
        $chunk->set('locked', 0);
        $chunk->set('content', $content);
        $this->assertTrue($chunk->save(), 'Failed to save test chunk ' . $name);
        $this->created[] = array('modChunk', (int)$chunk->get('id'));

        return new \pdotools($this->modx(), array('useFenom' => true));
    }

    public function testCacheBlockHitServesStoredOutput()
    {
        $tools = $this->makeChunk('__test_357_main_tpl', "{cache '__test_357_main' lifetime=3600}VAL{\$x}{/cache}");

        $this->assertSame('VALONE', $tools->getChunk('__test_357_main_tpl', array('x' => 'ONE')));
        $this->assertSame('VALONE', $this->modx()->cacheManager->get('__test_357_main'));

        // Second render with another value must come from the cache.
        $this->assertSame('VALONE', $tools->getChunk('__test_357_main_tpl', array('x' => 'TWO')));
    }

    public function testFalsyContentsAreCachedStrictly()
    {
        $tools = $this->makeChunk('__test_357_zero_tpl', "{cache '__test_357_zero' lifetime=3600}{\$x}{/cache}");
        $this->assertSame('0', $tools->getChunk('__test_357_zero_tpl', array('x' => '0')));
        $this->assertSame('0', $this->modx()->cacheManager->get('__test_357_zero'));
        $this->assertSame('0', $tools->getChunk('__test_357_zero_tpl', array('x' => 'ZZZ')));

        $tools = $this->makeChunk('__test_357_empty_tpl', "{cache '__test_357_empty' lifetime=3600}{\$x}{/cache}");
        $this->assertSame('', $tools->getChunk('__test_357_empty_tpl', array('x' => '')));
        $this->assertSame('', $this->modx()->cacheManager->get('__test_357_empty'));
    }

    public function testOptionsParameterIsAcceptedButIgnored()
    {
        $tools = $this->makeChunk(
            '__test_357_options_tpl',
            "{cache '__test_357_options' lifetime=3600 options='something'}OPT{\$x}{/cache}"
        );

        $this->assertSame('OPTONE', $tools->getChunk('__test_357_options_tpl', array('x' => 'ONE')));
        $this->assertSame('OPTONE', $this->modx()->cacheManager->get('__test_357_options'));
    }

    public function testSlashCacheNameIsRejected()
    {
        $tools = $this->makeChunk('__test_357_slash_tpl', "{cache '__test_357/../escape357'}SL{\$x}{/cache}");

        // Names with path separators are rejected at compile time:
        // nothing renders and nothing is cached under the slashed key.
        $this->assertSame('', (string)$tools->getChunk('__test_357_slash_tpl', array('x' => 'ONE')));
        $cached = $this->modx()->cacheManager->get('__test_357/../escape357');
        $this->assertTrue($cached === false || $cached === null);
    }

    public function testVariableCacheNameIsRejected()
    {
        $tools = $this->makeChunk('__test_357_varname_tpl', "{cache \$x}VAR{\$x}{/cache}");

        // Compilation fails inside pdoTools (logged, empty template):
        // nothing is rendered and nothing is cached under the variable.
        $this->assertSame('', (string)$tools->getChunk('__test_357_varname_tpl', array('x' => 'sneaky357')));
        $cached = $this->modx()->cacheManager->get('sneaky357');
        $this->assertTrue($cached === false || $cached === null);
    }
}
