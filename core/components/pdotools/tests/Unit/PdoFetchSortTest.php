<?php

namespace ModxPro\PdoTools\Tests\Unit;

use ModxPro\PdoTools\Tests\TestCase;

class PdoFetchSortTest extends TestCase
{
    /**
     * @var array class => field names (lowercase, like modX::getFields keys)
     */
    protected $fieldsMap = array(
        'modResource' => array('id' => array(), 'pagetitle' => array(), 'publishedon' => array(), 'menuindex' => array()),
        'modChunk' => array('id' => array(), 'name' => array(), 'description' => array(), 'content' => array()),
    );

    /**
     * Minimal modX stand-in: addSort() only needs getFields().
     *
     * @return object
     */
    protected function makeModxStub()
    {
        $fieldsMap = $this->fieldsMap;

        return new class($fieldsMap) {
            private $fieldsMap;

            public function __construct(array $fieldsMap)
            {
                $this->fieldsMap = $fieldsMap;
            }

            public function getFields($class)
            {
                return isset($this->fieldsMap[$class]) ? $this->fieldsMap[$class] : array('id' => array());
            }

            public function log($level, $message)
            {
            }
        };
    }

    /**
     * @param array $config
     * @param bool $withJoins
     * @return string[] sort columns added to the query
     */
    protected function sortColumns(array $config, $withJoins = false)
    {
        $query = $this->makeQuery($withJoins);
        $fetch = $this->makePdoFetch($config, $query, 'id', $this->makeModxStub());
        $fetch->addSort();

        return $this->sortedColumns($query);
    }

    public function testMissingBareFieldFallsBackToPk()
    {
        $columns = $this->sortColumns(array('class' => 'modChunk', 'sortby' => 'publishedon'));
        $this->assertSame(array('modChunk.id'), $columns);
    }

    public function testMissingQualifiedFieldFallsBackToPk()
    {
        $columns = $this->sortColumns(array('class' => 'modChunk', 'sortby' => 'modChunk.publishedon'));
        $this->assertSame(array('modChunk.id'), $columns);
    }

    public function testValidBareFieldIsPrefixedWithClass()
    {
        $columns = $this->sortColumns(array('class' => 'modResource', 'sortby' => 'pagetitle'));
        $this->assertSame(array('modResource.pagetitle'), $columns);
    }

    public function testCaseVariantOfValidFieldIsNotReplaced()
    {
        $columns = $this->sortColumns(array('class' => 'modResource', 'sortby' => 'PublishedOn'));
        $this->assertSame(array('PublishedOn'), $columns);
    }

    public function testNonexistentFieldOnResourceFallsBackToPk()
    {
        $columns = $this->sortColumns(array('class' => 'modResource', 'sortby' => 'nonexistentfield'));
        $this->assertSame(array('modResource.id'), $columns);
    }

    public function testSelectAliasIsPreserved()
    {
        $columns = $this->sortColumns(array(
            'class' => 'modResource',
            'sortby' => 'parity',
            'select' => 'id,pagetitle,(id % 2) AS parity',
        ));
        $this->assertSame(array('parity'), $columns);
    }

    public function testBareJoinedFieldIsPreservedWhenJoinsExist()
    {
        $columns = $this->sortColumns(array('class' => 'modResource', 'sortby' => 'username'), true);
        $this->assertSame(array('username'), $columns);
    }

    public function testOtherClassFieldIsPreserved()
    {
        $columns = $this->sortColumns(array('class' => 'modResource', 'sortby' => 'modUser.username'));
        $this->assertSame(array('modUser.username'), $columns);
    }

    public function testCompositeStringWithMissingFieldsFallsBack()
    {
        $columns = $this->sortColumns(array('class' => 'modChunk', 'sortby' => 'publishedon,menuindex'));
        // Each invalid term is replaced by the PK fallback.
        $this->assertSame(array('modChunk.id,modChunk.id'), $columns);
    }

    public function testBacktickedMissingFieldFallsBack()
    {
        $columns = $this->sortColumns(array('class' => 'modChunk', 'sortby' => '`modChunk`.`publishedon`'));
        $this->assertSame(array('modChunk.id'), $columns);
    }

    public function testEmptySortbyUsesPk()
    {
        $columns = $this->sortColumns(array('class' => 'modResource', 'sortby' => ''));
        $this->assertSame(array('modResource.id'), $columns);
    }
}
