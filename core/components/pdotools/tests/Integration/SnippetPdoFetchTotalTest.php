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

    /**
     * When column normalization is impossible, a minimal projection keeps the
     * count valid instead of failing on duplicate derived-table columns (#517).
     */
    public function testDuplicateColumnsFallBackToMinimalProjection()
    {
        $modx = $this->modx();
        $fetch = new class($modx, array(
            'class' => 'modResource',
            'parents' => $this->parentId,
            'innerJoin' => array('modUser' => array('alias' => 'User', 'on' => 'User.id = 1')),
            'select' => array('modResource' => 'id,pagetitle', 'User' => 'id'),
            'setTotal' => true,
            'totalVar' => 'testTotal517',
            'limit' => 2,
            'return' => 'data',
        )) extends \pdoFetch {
            protected function normalizeCountColumns($countQuery)
            {
                return false;
            }
        };
        $modx->setPlaceholder('testTotal517', '12345');
        $rows = $fetch->run();

        $this->assertIsArray($rows);
        $this->assertCount(2, $rows);
        $this->assertSame('5', (string)$modx->getPlaceholder('testTotal517'));
    }

    /**
     * Real path with duplicate wildcard columns from a join: either the
     * normalization or the minimal projection must produce a valid count.
     */
    public function testSetTotalWithDuplicateWildcardColumns()
    {
        $this->resources(array(
            'limit' => 2,
            'setTotal' => 1,
            'totalVar' => 'testTotal517dup',
            'innerJoin' => array('modUser' => array('alias' => 'User', 'on' => 'User.id = 1')),
            'select' => array('modResource' => '*', 'User' => '*'),
        ));

        $this->assertSame('5', (string)$this->modx()->getPlaceholder('testTotal517dup'));
    }

    /**
     * A failing count must reset the placeholder instead of leaving the total
     * of a previous snippet call (#517).
     */
    public function testFailedTotalResetsPlaceholder()
    {
        $modx = $this->modx();
        $fetch = new class($modx, array(
            'class' => 'modResource',
            'parents' => $this->parentId,
            'innerJoin' => array('modUser' => array('alias' => 'User', 'on' => 'User.id = 1')),
            'select' => array('modResource' => 'id,pagetitle', 'User' => 'id'),
            'setTotal' => true,
            'totalVar' => 'testTotal517fail',
            'limit' => 2,
            'return' => 'data',
        )) extends \pdoFetch {
            protected function normalizeCountColumns($countQuery)
            {
                return false;
            }

            protected function useMinimalCountProjection($countQuery)
            {
                return false;
            }
        };
        // First call succeeds and sets a real total...
        $this->resources(array(
            'limit' => 2,
            'setTotal' => 1,
            'totalVar' => 'testTotal517fail',
        ));
        $this->assertSame('5', (string)$modx->getPlaceholder('testTotal517fail'));

        // ...then a second call fails to count and must not leave it stale.
        $fetch->run();

        $this->assertSame('0', (string)$modx->getPlaceholder('testTotal517fail'));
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
