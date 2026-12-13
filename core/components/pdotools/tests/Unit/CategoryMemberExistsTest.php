<?php

namespace ModxPro\PdoTools\Tests\Unit;

use ModxPro\PdoTools\Tests\TestCase;

if (!class_exists('msProduct', false)) {
    // The capability gates on the class name only; a bare stub is enough
    // outside a real miniShop2 installation.
    eval('class msProduct {}');
}

class CategoryMemberExistsTest extends TestCase
{
    /**
     * @param array $config
     * @param bool $withMsCategory
     * @return \pdoFetch
     */
    protected function makeFetch(array $config = array(), $withMsCategory = true)
    {
        $classMap = array('modResource' => $withMsCategory ? array('msCategory') : array());
        $modx = new class($classMap) {
            public $classMap;

            public function __construct(array $classMap)
            {
                $this->classMap = $classMap;
            }

            public function log($level, $message)
            {
            }
        };

        return $this->makePdoFetch(array_merge(array('class' => 'msProduct'), $config), $this->makeQuery(), 'id', $modx);
    }

    public function testProductWithoutParentConditionIsSupported()
    {
        $this->assertTrue($this->makeFetch()->supportsCategoryMemberExists(array()));
        $this->assertTrue($this->makeFetch()->supportsCategoryMemberExists(array('pagetitle:LIKE' => '%x%')));
    }

    public function testNonProductClassIsNotSupported()
    {
        $this->assertFalse($this->makeFetch(array('class' => 'modResource'))->supportsCategoryMemberExists(array()));
    }

    public function testMissingMsCategoryClassIsNotSupported()
    {
        $this->assertFalse($this->makeFetch(array(), false)->supportsCategoryMemberExists(array()));
    }

    public function testDisableMS2IsNotSupported()
    {
        $this->assertFalse($this->makeFetch(array('disableMS2' => 1))->supportsCategoryMemberExists(array()));
    }

    public function testDisableConditionsIsNotSupported()
    {
        // additionalConditions() returns early under disableConditions,
        // so no EXISTS predicates are emitted either.
        $this->assertFalse($this->makeFetch(array('disableConditions' => 1))->supportsCategoryMemberExists(array()));
    }

    /**
     * Parent conditions that disable core parents processing must be
     * detected with the same shapes additionalConditions() accepts.
     */
    public function testParentConditionsDisableSupport()
    {
        $fetch = $this->makeFetch();
        $this->assertFalse($fetch->supportsCategoryMemberExists(array('parent:IN' => array(1))));
        $this->assertFalse($fetch->supportsCategoryMemberExists(array('msProduct.parent:IN' => array(1))));
        $this->assertFalse($fetch->supportsCategoryMemberExists(array('OR:msProduct.parent:IN' => array(1))));
        $this->assertFalse($fetch->supportsCategoryMemberExists(array(array('parent' => 1))));
        $this->assertFalse($fetch->supportsCategoryMemberExists(array('`msProduct`.`parent` = 1')));
    }

    public function testParentShapesCoreMissesKeepSupport()
    {
        // Exact parity with additionalConditions(): shapes its detector
        // misses (bare OR: prefix, nesting beyond one level) keep core
        // parents processing enabled, so support stays true.
        $fetch = $this->makeFetch();
        $this->assertTrue($fetch->supportsCategoryMemberExists(array('OR:parent:IN' => array(1))));
        $this->assertTrue($fetch->supportsCategoryMemberExists(array(array(array('parent' => 1)))));
    }

    public function testForeignParentRawStringKeepsSupport()
    {
        // Parity with additionalConditions(): a raw parent condition on
        // another class does not disable core parents processing.
        $this->assertTrue($this->makeFetch()->supportsCategoryMemberExists(array('`other`.`parent` = 1')));
    }
}
