<?php

namespace ModxPro\PdoTools\Tests\Unit;

use ModxPro\PdoTools\Tests\TestCase;

class DefineChunkTest extends TestCase
{
    /**
     * @param array $config
     * @param int $count
     * @return \pdoTools
     */
    protected function makeTools(array $config, $count)
    {
        $tools = $this->makePdoTools(array_merge(array(
            'tpl' => 'baseTpl',
            'tplFirst' => 'firstTpl',
            'tplLast' => 'lastTpl',
        ), $config));
        $this->setProperty($tools, 'count', $count);

        return $tools;
    }

    public function testTplFirstForFirstRowWithFirstParam()
    {
        $tools = $this->makeTools(array('first' => 3), 3);
        $this->assertSame('firstTpl', $tools->defineChunk(array('idx' => 3)));
        $this->assertSame('baseTpl', $tools->defineChunk(array('idx' => 4)));
    }

    public function testTplLastDefaultIsCountPlusFirstMinusOne()
    {
        $tools = $this->makeTools(array('first' => 3), 3);
        // Display idx of the last of 3 rows starting at 3 is 5.
        $this->assertSame('lastTpl', $tools->defineChunk(array('idx' => 5)));
    }

    public function testTplLastExplicit()
    {
        $tools = $this->makeTools(array('last' => 7), 3);
        $this->assertSame('lastTpl', $tools->defineChunk(array('idx' => 7)));
        $this->assertSame('baseTpl', $tools->defineChunk(array('idx' => 3)));
    }

    public function testTplByPositionWithOffset()
    {
        $tools = $this->makeTools(array('offset' => 2, 'tpl_2' => 'secondTpl'), 5);
        // Start idx is 3 due to offset; the 2nd rendered row has idx 4
        // and must select tpl_2 by position.
        $this->assertSame('secondTpl', $tools->defineChunk(array('idx' => 4)));
    }

    public function testTplOddFollowsPosition()
    {
        $tools = $this->makeTools(array('tplOdd' => 'oddTpl'), 5);
        $this->assertSame('oddTpl', $tools->defineChunk(array('idx' => 2)));
        $this->assertSame('baseTpl', $tools->defineChunk(array('idx' => 3)));
    }
}
