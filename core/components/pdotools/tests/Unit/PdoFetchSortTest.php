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

            public function quote($string)
            {
                return "'" . str_replace("'", "''", (string)$string) . "'";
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

    /**
     * A direction embedded in the sortby string itself is honoured
     * instead of getting a second defaulted one appended (#311).
     */
    public function testEmbeddedDirectionIsHonoured()
    {
        $query = $this->makeQuery();
        $fetch = $this->makePdoFetch(array(
            'class' => 'modResource',
            'sortby' => 'pagetitle desc',
            'sortdir' => '',
        ), $query, 'id', $this->makeModxStub());
        $fetch->addSort();

        $this->assertSame(
            array(array('column' => 'modResource.pagetitle', 'direction' => 'DESC')),
            $query->query['sortby']
        );
    }

    /**
     * An explicit sortdir wins over an embedded direction (#311).
     */
    public function testExplicitDirectionWinsOverEmbedded()
    {
        $query = $this->makeQuery();
        $fetch = $this->makePdoFetch(array(
            'class' => 'modResource',
            'sortby' => 'pagetitle desc',
            'sortdir' => 'ASC',
        ), $query, 'id', $this->makeModxStub());
        $fetch->addSort();

        $this->assertSame(
            array(array('column' => 'modResource.pagetitle', 'direction' => 'ASC')),
            $query->query['sortby']
        );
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

    /**
     * @param mixed $where
     * @return \pdoFetch
     */
    protected function makeFetchWithTvFilters($where)
    {
        return $this->makePdoFetch(array(
            'class' => 'modResource',
            'where' => $where,
            'tvFilters' => 'color==red',
            'tvFiltersAndDelimiter' => ',',
            'tvFiltersOrDelimiter' => '||',
        ), $this->makeQuery(), 'id', $this->makeModxStub());
    }

    public function testAddTvFiltersPreservesArrayWhere()
    {
        $fetch = $this->makeFetchWithTvFilters(array('pagetitle:LIKE' => '%Alpha%'));
        $fetch->addTVFilters();

        $this->assertSame(
            array('pagetitle:LIKE' => '%Alpha%', "color LIKE 'red'"),
            $fetch->config['where']
        );
    }

    public function testAddTvFiltersPreservesStringJsonWhere()
    {
        $fetch = $this->makeFetchWithTvFilters('{"pagetitle:LIKE":"%Alpha%"}');
        $fetch->addTVFilters();

        $this->assertSame(
            array('pagetitle:LIKE' => '%Alpha%', "color LIKE 'red'"),
            $fetch->config['where']
        );
    }

    public function testAddTvFiltersPreservesRawStringWhere()
    {
        $fetch = $this->makeFetchWithTvFilters("pagetitle LIKE '%Alpha%'");
        $fetch->addTVFilters();

        $this->assertSame(
            array("pagetitle LIKE '%Alpha%'", "color LIKE 'red'"),
            $fetch->config['where']
        );
    }

    public function testAddTvFiltersPreservesJsonArrayStringWhere()
    {
        $fetch = $this->makeFetchWithTvFilters('[{"pagetitle:LIKE":"%Alpha%"}]');
        $fetch->addTVFilters();

        $this->assertSame(
            array(array('pagetitle:LIKE' => '%Alpha%'), "color LIKE 'red'"),
            $fetch->config['where']
        );
    }

    public function testAddTvFiltersPreservesNestedOrWhere()
    {
        $where = array('OR' => array('pagetitle:LIKE' => '%Alpha%', 'menuindex' => 2));
        $fetch = $this->makeFetchWithTvFilters($where);
        $fetch->addTVFilters();

        $this->assertSame($where + array("color LIKE 'red'"), $fetch->config['where']);
        $this->assertSame('color', $fetch->config['includeTVs']);
    }

    public function testAddTvFiltersWithEmptyWhereOnlyAddsTvCondition()
    {
        $fetch = $this->makeFetchWithTvFilters('');
        $fetch->addTVFilters();

        $this->assertSame(array("color LIKE 'red'"), $fetch->config['where']);
    }

    public function testAddTvFiltersOrDelimiterWithWhere()
    {
        $fetch = $this->makePdoFetch(array(
            'class' => 'modResource',
            'where' => array('pagetitle:LIKE' => '%Alpha%'),
            'tvFilters' => 'color==red||size==xl',
            'tvFiltersAndDelimiter' => ',',
            'tvFiltersOrDelimiter' => '||',
        ), $this->makeQuery(), 'id', $this->makeModxStub());
        $fetch->addTVFilters();

        $this->assertSame('%Alpha%', $fetch->config['where']['pagetitle:LIKE']);
        $this->assertSame("((color LIKE 'red') OR (size LIKE 'xl'))", $fetch->config['where'][0]);
        $this->assertSame('color,size', $fetch->config['includeTVs']);
    }

    public function testAddTvFiltersIsIdempotent()
    {
        $fetch = $this->makeFetchWithTvFilters(array('pagetitle:LIKE' => '%Alpha%'));
        $fetch->addTVFilters();
        $first = $fetch->config['where'];
        $fetch->addTVFilters();

        $this->assertSame($first, $fetch->config['where']);
        $this->assertSame('color', $fetch->config['includeTVs']);
    }

    /**
     * @param array $config
     * @return array<string,string> column => direction
     */
    protected function sortsOf(array $config)
    {
        $query = $this->makeQuery();
        $fetch = $this->makePdoFetch($config, $query, 'id', $this->makeModxStub());
        $fetch->addSort();

        $sorts = array();
        foreach ($query->query['sortby'] as $sort) {
            $sorts[$sort['column']] = $sort['direction'];
        }

        return $sorts;
    }

    public function testSortbyJsonListOfFields()
    {
        $this->assertSame(
            array('modResource.menuindex' => 'DESC', 'modResource.pagetitle' => 'DESC'),
            $this->sortsOf(array('class' => 'modResource', 'sortby' => '["menuindex","pagetitle"]', 'sortdir' => 'DESC'))
        );
    }

    public function testSortbyJsonPropertyDirectionObjects()
    {
        $this->assertSame(
            array('modResource.menuindex' => 'DESC', 'modResource.pagetitle' => 'ASC'),
            $this->sortsOf(array(
                'class' => 'modResource',
                'sortby' => '[{"property":"menuindex","direction":"DESC"},{"property":"pagetitle","direction":"ASC"}]',
            ))
        );
    }

    public function testSortbyPhpArrayOfObjects()
    {
        $this->assertSame(
            array('modResource.menuindex' => 'DESC', 'modResource.pagetitle' => 'ASC'),
            $this->sortsOf(array(
                'class' => 'modResource',
                'sortby' => array(
                    array('property' => 'menuindex', 'direction' => 'DESC'),
                    array('pagetitle' => 'ASC'),
                ),
            ))
        );
    }

    public function testSortdirPairedJsonArray()
    {
        $this->assertSame(
            array('modResource.menuindex' => 'DESC', 'modResource.pagetitle' => 'ASC'),
            $this->sortsOf(array(
                'class' => 'modResource',
                'sortby' => '["menuindex","pagetitle"]',
                'sortdir' => '["DESC","ASC"]',
            ))
        );
    }

    public function testSortdirPairedPhpArray()
    {
        $this->assertSame(
            array('modResource.menuindex' => 'DESC', 'modResource.pagetitle' => 'ASC'),
            $this->sortsOf(array(
                'class' => 'modResource',
                'sortby' => array('menuindex', 'pagetitle'),
                'sortdir' => array('DESC', 'ASC'),
            ))
        );
    }
}
