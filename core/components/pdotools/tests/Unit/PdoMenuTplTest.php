<?php

namespace ModxPro\PdoTools\Tests\Unit;

use ModxPro\PdoTools\Tests\TestCase;

class PdoMenuTplTest extends TestCase
{
    /**
     * @param int $hereId
     * @param int[] $parentTreeIds
     * @param array $config extra snippet config
     * @return \pdoMenu
     */
    protected function makeMenu($hereId, array $parentTreeIds, array $config = array())
    {
        $tools = $this->makePdoTools(array_merge(array(
            'hereClass' => 'active',
            'useWeblinkUrl' => true,
            'hereId' => $hereId,
            'tpl' => 'baseTpl',
            'tplParentRowActive' => 'parentActiveTpl',
            'tplParentRowHere' => 'parentHereTpl',
            'tplHere' => 'hereTpl',
            'tplInnerHere' => 'innerHereTpl',
            'displayStart' => 0,
        ), $config));

        return $this->makePdoMenu($tools, $parentTreeIds);
    }

    /**
     * @param array $override
     * @return array
     */
    protected function weblinkRow(array $override = array())
    {
        return array_merge(array(
            'id' => 10,
            'content' => '21',
            'class_key' => 'modWebLink',
            'idx' => 2,
            'last' => false,
            'level' => 1,
            'children' => 1,
            'link_attributes' => '',
        ), $override);
    }

    public function testParentRowActiveForWeblinkAncestor()
    {
        // Current page is another child of the weblink: tplParentRowActive
        // must be selected via the weblink's own id in the parent tree.
        $menu = $this->makeMenu(22, array(22, 10, 1));
        $this->assertSame('parentActiveTpl', $menu->getTpl($this->weblinkRow()));
    }

    public function testParentRowHereForWeblinkSelf()
    {
        // hereId is the weblink itself: the parent-row-here branch must
        // win via $isSelfRow, although its target is another resource.
        $menu = $this->makeMenu(10, array(10, 1));
        $this->assertSame('parentHereTpl', $menu->getTpl($this->weblinkRow()));
    }

    public function testHereTplForWeblinkTarget()
    {
        $menu = $this->makeMenu(21, array(21, 10, 1));
        $row = $this->weblinkRow(array('children' => 0));
        $this->assertSame('hereTpl', $menu->getTpl($row));
    }

    public function testHereTplForWeblinkSelfWithoutChildren()
    {
        $menu = $this->makeMenu(10, array(10, 1));
        $row = $this->weblinkRow(array('children' => 0));
        $this->assertSame('hereTpl', $menu->getTpl($row));
    }

    public function testBaseTplForUnrelatedWeblink()
    {
        $menu = $this->makeMenu(99, array(99, 1));
        $this->assertSame('baseTpl', $menu->getTpl($this->weblinkRow()));
    }

    public function testInnerHereForNestedSelf()
    {
        $menu = $this->makeMenu(10, array(10, 1));
        // No children: tplParentRowHere (higher priority) requires them.
        $row = $this->weblinkRow(array('level' => 2, 'children' => 0));
        $this->assertSame('innerHereTpl', $menu->getTpl($row));
    }
}
