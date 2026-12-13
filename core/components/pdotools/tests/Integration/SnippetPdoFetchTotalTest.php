<?php

namespace ModxPro\PdoTools\Tests\Integration;

class SnippetPdoFetchTotalTest extends ModxTestCase
{
    /**
     * @var int
     */
    protected $parentId;

    protected function setUp(): void
    {
        parent::setUp();

        try {
            $parent = $this->createDocument(array(
                'pagetitle' => '__test_total_parent',
                'alias' => '__test-total',
                'parent' => 0,
            ));
            $this->parentId = (int)$parent->get('id');

            foreach (array('Alpha', 'Beta', 'Gamma', 'Delta', 'Epsilon') as $index => $title) {
                // Alternating templates A/B for the GROUP BY case.
                $this->createDocument(array(
                    'pagetitle' => 'Total' . $title,
                    'alias' => '__test-total-' . strtolower($title),
                    'parent' => $this->parentId,
                    'menuindex' => $index + 1,
                    'template' => $index % 2 === 0 ? 1 : 2,
                ));
            }
            $this->refreshModx();
        } catch (\Throwable $e) {
            $this->cleanupCreated();
            throw $e;
        }
    }

    /**
     * @param array $properties
     * @return string
     */
    protected function resources(array $properties)
    {
        return (string)$this->runSnippet('pdoResources', array_merge(array(
            'parents' => $this->parentId,
            'sortby' => 'menuindex',
            'sortdir' => 'ASC',
            'tpl' => '@INLINE [[+pagetitle]]',
            'outputSeparator' => ',',
        ), $properties));
    }

    public function testSetTotalCountsAllRowsNotJustPage()
    {
        $this->assertSame('TotalAlpha,TotalBeta', $this->resources(array(
            'limit' => 2,
            'setTotal' => 1,
            'totalVar' => 'testTotal406',
        )));
        $this->assertSame('5', (string)$this->modx()->getPlaceholder('testTotal406'));
    }

    public function testSetTotalPreservesWhereBindings()
    {
        // The where value is a bound parameter: the derived COUNT must
        // keep the bindings of the original query (#405 review thread).
        $this->assertSame('TotalBeta,TotalDelta', $this->resources(array(
            'limit' => 2,
            'setTotal' => 1,
            'totalVar' => 'testTotal406',
            'where' => array('pagetitle:IN' => array('TotalBeta', 'TotalDelta')),
        )));
        $this->assertSame('2', (string)$this->modx()->getPlaceholder('testTotal406'));
    }

    public function testSetTotalCountsGroupsWithGroupBy()
    {
        $rows = $this->runSnippet('pdoResources', array(
            'parents' => $this->parentId,
            'groupby' => 'template',
            'select' => 'template,COUNT(*) as cnt',
            'setTotal' => 1,
            'totalVar' => 'testTotal406',
            'tpl' => '@INLINE [[+template]]:[[+cnt]]',
            'outputSeparator' => ',',
        ));
        $this->assertIsString($rows);
        $this->assertSame('2', (string)$this->modx()->getPlaceholder('testTotal406'));
    }

    public function testSqlReturnContainsNoCalcFoundRows()
    {
        $sql = $this->resources(array(
            'limit' => 2,
            'setTotal' => 1,
            'return' => 'sql',
        ));
        $this->assertStringStartsWith('SELECT', $sql);
        $this->assertStringNotContainsString('SQL_CALC_FOUND_ROWS', $sql);
        $this->assertStringNotContainsString('FOUND_ROWS', $sql);
    }
}
