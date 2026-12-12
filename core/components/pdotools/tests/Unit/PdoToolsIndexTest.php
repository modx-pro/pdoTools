<?php

namespace ModxPro\PdoTools\Tests\Unit;

use ModxPro\PdoTools\Tests\TestCase;

class PdoToolsIndexTest extends TestCase
{
    /**
     * @dataProvider firstProvider
     */
    public function testGetFirst($config, $expected)
    {
        $tools = $this->makePdoTools($config);
        $this->assertSame($expected, $tools->getFirst());
    }

    public function firstProvider()
    {
        return array(
            'positive int' => array(array('first' => 3), 3),
            'positive string' => array(array('first' => '5'), 5),
            'zero' => array(array('first' => 0), 0),
            'string zero' => array(array('first' => '0'), 0),
            'negative' => array(array('first' => -2), 0),
            'non-numeric' => array(array('first' => 'abc'), 0),
            'absent' => array(array(), 0),
        );
    }

    /**
     * @dataProvider startIdxProvider
     */
    public function testGetStartIdx($config, $expected)
    {
        $tools = $this->makePdoTools($config);
        $this->assertSame($expected, $tools->getStartIdx());
    }

    public function startIdxProvider()
    {
        return array(
            'default' => array(array('offset' => 0), 1),
            'offset only' => array(array('offset' => 2), 3),
            'first only' => array(array('first' => 5), 5),
            // `first` is the index of the first rendered row: it replaces
            // the offset-based start instead of being added to it (#299).
            'first plus offset' => array(array('first' => 5, 'offset' => 2), 5),
            'explicit idx plus offset' => array(array('idx' => 2, 'offset' => 3), 5),
            // An explicit numeric idx takes precedence over `first`.
            'idx over first' => array(array('idx' => 5, 'first' => 3), 5),
            'invalid first falls back to offset start' => array(array('first' => 'abc', 'offset' => 2), 3),
            'invalid idx falls back to first' => array(array('idx' => 'x', 'first' => 4), 4),
        );
    }

    public function testFetchConstructorInitializesIdxFromStartIdx()
    {
        if (!defined('PDOTOOLS_TEST_STUB_MODE')) {
            $this->markTestSkipped('Constructor test needs the modX stub (run Unit suite without MODX_TEST_BASE).');
        }

        // pdoTools::__construct takes modX by reference.
        $modx = new \modX();
        $fetch = new \pdoFetch($modx, array('first' => 5, 'offset' => 2));
        $this->assertSame(5, $fetch->idx);

        $modx = new \modX();
        $fetch = new \pdoFetch($modx, array('idx' => 2, 'offset' => 3));
        $this->assertSame(5, $fetch->idx);
    }
}
