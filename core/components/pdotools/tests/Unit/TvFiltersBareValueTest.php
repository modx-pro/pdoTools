<?php

namespace ModxPro\PdoTools\Tests\Unit;

use ModxPro\PdoTools\Tests\TestCase;

class TvFiltersBareValueTest extends TestCase
{
    /**
     * @return object
     */
    protected function makeModxStub()
    {
        return new class {
            public function log($level, $message)
            {
            }

            public function quote($string)
            {
                return "'" . str_replace("'", "''", (string)$string) . "'";
            }

            public function getTableName($class)
            {
                return '`modx_site_tmplvar_contentvalues`';
            }
        };
    }

    /**
     * @param string $tvFilters
     * @return \pdoFetch
     */
    protected function makeFetch($tvFilters)
    {
        return $this->makePdoFetch(array(
            'class' => 'modResource',
            'tvFilters' => $tvFilters,
            'tvFiltersAndDelimiter' => ',',
            'tvFiltersOrDelimiter' => '||',
        ), $this->makeQuery(), 'id', $this->makeModxStub());
    }

    public function testBareValueBuildsExistsCondition()
    {
        $fetch = $this->makeFetch('red');
        $fetch->addTVFilters();

        $this->assertCount(1, $fetch->config['where']);
        $this->assertStringContainsString('EXISTS (SELECT 1 FROM `modx_site_tmplvar_contentvalues`', $fetch->config['where'][0]);
        $this->assertStringContainsString('`tvf`.`value` LIKE \'red\'', $fetch->config['where'][0]);
        // The bare value must not be registered as a TV name.
        $this->assertSame('', $fetch->config['includeTVs']);
    }

    public function testBareNumericValueBuildsExistsCondition()
    {
        $fetch = $this->makeFetch('42');
        $fetch->addTVFilters();

        $this->assertStringContainsString('`tvf`.`value` LIKE 42', $fetch->config['where'][0]);
    }

    public function testNamedFilterUnchanged()
    {
        $fetch = $this->makeFetch('color==red');
        $fetch->addTVFilters();

        $this->assertSame(array("color LIKE 'red'"), $fetch->config['where']);
        $this->assertSame('color', $fetch->config['includeTVs']);
    }

    public function testEmptySegmentsAreSkipped()
    {
        $fetch = $this->makeFetch('color==red,');
        $fetch->addTVFilters();

        $this->assertSame(array("color LIKE 'red'"), $fetch->config['where']);
    }

    public function testMixedNamedAndBareWithOrDelimiter()
    {
        $fetch = $this->makeFetch('price>>10||red');
        $fetch->addTVFilters();

        $this->assertCount(1, $fetch->config['where']);
        $this->assertStringContainsString('price > 10', $fetch->config['where'][0]);
        $this->assertStringContainsString('EXISTS', $fetch->config['where'][0]);
        $this->assertSame('price', $fetch->config['includeTVs']);
    }

    public function testOnlyEmptySegmentsAddNoCondition()
    {
        $fetch = $this->makeFetch(',');
        $fetch->addTVFilters();

        $this->assertSame(array(), $fetch->config['where']);
    }

    public function testBareInAndGroup()
    {
        $fetch = $this->makeFetch('color==red,blue');
        $fetch->addTVFilters();

        $this->assertStringContainsString("color LIKE 'red' AND EXISTS", $fetch->config['where'][0]);
        $this->assertSame('color', $fetch->config['includeTVs']);
    }

    public function testEmptyOrGroupSkipped()
    {
        $fetch = $this->makeFetch('red||');
        $fetch->addTVFilters();

        $this->assertCount(1, $fetch->config['where']);
        $this->assertStringContainsString('EXISTS', $fetch->config['where'][0]);
    }

    public function testLeadingOperatorSegmentIsBare()
    {
        $fetch = $this->makeFetch('!==red');
        $fetch->addTVFilters();

        $this->assertStringContainsString("`tvf`.`value` LIKE '!==red'", $fetch->config['where'][0]);
        $this->assertSame('', $fetch->config['includeTVs']);
    }

    public function testSubclassAliasInExists()
    {
        $fetch = $this->makePdoFetch(array(
            'class' => 'modDocument',
            'tvFilters' => 'red',
            'tvFiltersAndDelimiter' => ',',
            'tvFiltersOrDelimiter' => '||',
        ), $this->makeQuery(), 'id', $this->makeModxStub());
        $fetch->addTVFilters();

        $this->assertStringContainsString('`modDocument`.`id`', $fetch->config['where'][0]);
    }
}
