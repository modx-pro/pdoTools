<?php

namespace ModxPro\PdoTools\Tests\Unit;

use ModxPro\PdoTools\Tests\TestCase;

class PdoMenuClassesTest extends TestCase
{
    /**
     * @param int $hereId
     * @param int[] $parentTreeIds hereId and its ancestors
     * @return \pdoMenu
     */
    protected function makeMenu($hereId, array $parentTreeIds)
    {
        $tools = $this->makePdoTools(array(
            'hereClass' => 'active',
            'selfClass' => 'selfcls',
            'firstClass' => 'first',
            'lastClass' => 'last',
            'webLinkClass' => 'weblinkcls',
            'useWeblinkUrl' => true,
            'hereId' => $hereId,
        ));
        $tools->idx = 1;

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

    protected function assertClassToken($token, $classes)
    {
        $this->assertContains($token, explode(' ', $classes), 'Expected class "' . $token . '" in "' . $classes . '"');
    }

    protected function assertNoClassToken($token, $classes)
    {
        $this->assertNotContains($token, explode(' ', $classes), 'Unexpected class "' . $token . '" in "' . $classes . '"');
    }

    public function testWeblinkAncestorGetsHereClassByOwnId()
    {
        // Current page is another child of the weblink (id 22, not its
        // target 21), but the weblink itself is an ancestor (#369).
        $menu = $this->makeMenu(22, array(22, 10, 1));
        $classes = $menu->getClasses($this->weblinkRow());
        $this->assertClassToken('active', $classes);
        $this->assertNoClassToken('selfcls', $classes);
    }

    public function testWeblinkTargetGetsHereAndSelfClasses()
    {
        $menu = $this->makeMenu(21, array(21, 10, 1));
        $classes = $menu->getClasses($this->weblinkRow());
        $this->assertClassToken('active', $classes);
        $this->assertClassToken('selfcls', $classes);
    }

    public function testWeblinkUnrelatedGetsNoHereClass()
    {
        $menu = $this->makeMenu(99, array(99, 1));
        $classes = $menu->getClasses($this->weblinkRow());
        $this->assertNoClassToken('active', $classes);
        $this->assertNoClassToken('selfcls', $classes);
        $this->assertClassToken('weblinkcls', $classes);
    }

    public function testWeblinkSelfByOwnId()
    {
        $menu = $this->makeMenu(10, array(10, 1));
        $classes = $menu->getClasses($this->weblinkRow());
        $this->assertClassToken('active', $classes);
        $this->assertClassToken('selfcls', $classes);
    }

    public function testRegularParentGetsHereClass()
    {
        $menu = $this->makeMenu(23, array(23, 20, 1));
        $row = $this->weblinkRow(array('id' => 20, 'content' => '', 'class_key' => 'modDocument'));
        $classes = $menu->getClasses($row);
        $this->assertClassToken('active', $classes);
        $this->assertNoClassToken('selfcls', $classes);
    }

    public function testFirstAndLastClasses()
    {
        $menu = $this->makeMenu(99, array(99, 1));
        $first = $menu->getClasses($this->weblinkRow(array('idx' => 1, 'last' => false)));
        $this->assertClassToken('first', $first);

        $last = $menu->getClasses($this->weblinkRow(array('idx' => 5, 'last' => true)));
        $this->assertClassToken('last', $last);
    }

    public function testFirstClassFollowsFirstParam()
    {
        $tools = $this->makePdoTools(array(
            'firstClass' => 'first',
            'lastClass' => 'last',
            'hereClass' => 'active',
            'first' => 3,
            'hereId' => 99,
        ));
        $menu = $this->makePdoMenu($tools, array(99, 1));

        $atThree = $menu->getClasses($this->weblinkRow(array('idx' => 3, 'last' => false)));
        $this->assertClassToken('first', $atThree);

        $atOne = $menu->getClasses($this->weblinkRow(array('idx' => 1, 'last' => false)));
        $this->assertNoClassToken('first', $atOne);
    }

    public function testTemplateTreeAssignsIdxAndLastFromStartIdx()
    {
        // Fake pdoTools: captures every row handed to getChunk() so the
        // idx/last assignment in templateTree()/templateBranch() (the
        // #299 start-index path) can be asserted directly.
        $tools = new class {
            public $config = array(
                'plPrefix' => '',
                'outerClass' => 'outer',
                'innerClass' => 'inner',
                'tplOuter' => 'outerTpl',
                'tplInner' => 'innerTpl',
                'tpl' => 'baseTpl',
                'hideSubMenus' => 0,
                'countChildren' => 0,
                'showHidden' => 1,
                'showUnpublished' => 1,
                'useWeblinkUrl' => false,
                'titleOfLinks' => '',
                'fastMode' => false,
                'hereClass' => 'active',
                'selfClass' => '',
                'firstClass' => 'first',
                'lastClass' => 'last',
                'rowClass' => '',
                'levelClass' => '',
                'parentClass' => '',
                'webLinkClass' => '',
                'hereId' => 0,
                'rowIdPrefix' => '',
            );
            public $idx = 5;
            public $captured = array();

            public function addTime($message = '', $time = null)
            {
            }

            public function parseChunk($tpl, $placeholders = array())
            {
                return isset($placeholders['wrapper']) ? $placeholders['wrapper'] : '';
            }

            public function makeUrl($id, $row = array())
            {
                return '/' . $id;
            }

            public function defineChunk($row = array())
            {
                return 'baseTpl';
            }

            public function getStartIdx()
            {
                return $this->idx;
            }

            public function getChunk($tpl, $row = array(), $fastMode = false)
            {
                $this->captured[$row['id']] = $row;

                return $row['pagetitle'];
            }
        };

        $menu = (new \ReflectionClass('pdoMenu'))->newInstanceWithoutConstructor();
        $menu->pdoTools = $tools;
        $menu->modx = new \modX();

        $row = function ($id, $title, $children = array()) {
            return array(
                'id' => $id,
                'pagetitle' => $title,
                'content' => '',
                'class_key' => 'modDocument',
                'level' => 1,
                'children' => $children,
                'link_attributes' => '',
            );
        };
        $tree = array(
            $row(11, 'A', array($row(111, 'A1'), $row(112, 'A2'))),
            $row(12, 'B'),
            $row(13, 'C'),
        );

        $menu->templateTree($tree);

        // Top level starts at the start idx (5): 5, 6, 7 with last on 7.
        $this->assertSame(5, $tools->captured[11]['idx']);
        $this->assertFalse($tools->captured[11]['last']);
        $this->assertSame(6, $tools->captured[12]['idx']);
        $this->assertFalse($tools->captured[12]['last']);
        $this->assertSame(7, $tools->captured[13]['idx']);
        $this->assertTrue($tools->captured[13]['last']);
        // Nested branch restarts from the same start idx: 5, 6.
        $this->assertSame(5, $tools->captured[111]['idx']);
        $this->assertFalse($tools->captured[111]['last']);
        $this->assertSame(6, $tools->captured[112]['idx']);
        $this->assertTrue($tools->captured[112]['last']);
    }

    /**
     * @param array $config
     * @return \pdoMenu
     */
    protected function makeMenuForTpl(array $config)
    {
        $tools = $this->makePdoTools(array_merge(array(
            'hereId' => 99,
            'tpl' => 'baseTpl',
        ), $config));

        return $this->makePdoMenu($tools, array(99, 1));
    }

    /**
     * @param array $override
     * @return array
     */
    protected function folderRow(array $override = array())
    {
        return array_merge(array(
            'id' => 10,
            'level' => 1,
            'children' => 1,
            'template' => 1,
            'class_key' => 'modDocument',
            'content' => '',
            'link_attributes' => '',
        ), $override);
    }

    public function testCategoryFolderAtStringStart()
    {
        $menu = $this->makeMenuForTpl(array('tplCategoryFolder' => 'catTpl'));
        $this->assertSame('catTpl', $menu->getTpl($this->folderRow(array('link_attributes' => 'category folder'))));
    }

    public function testCategoryFolderInMiddle()
    {
        $menu = $this->makeMenuForTpl(array('tplCategoryFolder' => 'catTpl'));
        $this->assertSame('catTpl', $menu->getTpl($this->folderRow(array('link_attributes' => 'rel="category"'))));
    }

    public function testCategoryFolderAliasAtStringStart()
    {
        $menu = $this->makeMenuForTpl(array('tplCategoryFolders' => 'catsTpl'));
        $this->assertSame('catsTpl', $menu->getTpl($this->folderRow(array('link_attributes' => 'category folder'))));
    }

    public function testCategoryFolderWithEmptyTemplate()
    {
        $menu = $this->makeMenuForTpl(array('tplCategoryFolder' => 'catTpl'));
        $this->assertSame('catTpl', $menu->getTpl($this->folderRow(array('template' => 0, 'link_attributes' => ''))));
    }

    public function testMissingLinkAttributesKeyDoesNotWarn()
    {
        $menu = $this->makeMenuForTpl(array('tplCategoryFolder' => 'catTpl'));
        $row = $this->folderRow();
        unset($row['link_attributes']);
        // Falls through to defineChunk fallback ('baseTpl' via stub modx tools).
        $this->assertNotSame('catTpl', $menu->getTpl($row));
    }

    public function testPlainFolderUsesBaseTemplate()
    {
        $menu = $this->makeMenuForTpl(array('tplCategoryFolder' => 'catTpl'));
        $this->assertNotSame('catTpl', $menu->getTpl($this->folderRow()));
    }
}
