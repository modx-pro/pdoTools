<?php

namespace ModxPro\PdoTools\Tests\Integration;

class SnippetPdoNeighborsTest extends ModxTestCase
{
    /**
     * @var array<string,int>
     */
    protected $ids = array();

    protected function setUp(): void
    {
        parent::setUp();

        try {
            $parent = $this->createDocument(array(
                'pagetitle' => '__test435_parent',
                'alias' => '__test435-parent',
                'parent' => 0,
            ));
            $this->ids['parent'] = (int)$parent->get('id');

            foreach (array('one', 'two', 'three') as $index => $suffix) {
                $doc = $this->createDocument(array(
                    'pagetitle' => '__test435_' . $suffix,
                    'alias' => '__test435-' . $suffix,
                    'parent' => $this->ids['parent'],
                    'menuindex' => $index + 1,
                ));
                $this->ids[$suffix] = (int)$doc->get('id');
            }
            $this->refreshModx();
        } catch (\Throwable $e) {
            $this->cleanupCreated();
            throw $e;
        }
    }

    /**
     * @param array $properties
     * @return mixed
     */
    protected function neighbors(array $properties)
    {
        return $this->runSnippet('pdoNeighbors', array_merge(array(
            'id' => $this->ids['two'],
            'tplPrev' => '@INLINE [[+pagetitle]]',
            'tplUp' => '@INLINE [[+pagetitle]]',
            'tplNext' => '@INLINE [[+pagetitle]]',
            'outputSeparator' => '|',
        ), $properties));
    }

    public function testChunksDefault()
    {
        $output = (string)$this->neighbors(array());
        $this->assertStringContainsString('__test435_one', $output);
        $this->assertStringContainsString('__test435_parent', $output);
        $this->assertStringContainsString('__test435_three', $output);
        $this->assertStringNotContainsString('Array', $output);
    }

    public function testDataReturn()
    {
        $data = $this->neighbors(array('return' => 'data'));
        $this->assertIsArray($data);
        $this->assertArrayHasKey('prev', $data);
        $this->assertArrayHasKey('up', $data);
        $this->assertArrayHasKey('next', $data);
        $this->assertSame($this->ids['one'], (int)$data['prev'][0]['id']);
        $this->assertSame($this->ids['parent'], (int)$data['up'][0]['id']);
        $this->assertSame($this->ids['three'], (int)$data['next'][0]['id']);
    }

    public function testJsonReturn()
    {
        $decoded = json_decode((string)$this->neighbors(array('return' => 'json')), true);
        $this->assertIsArray($decoded);
        $this->assertStringContainsString('__test435_one', $decoded['prev']);
        $this->assertStringContainsString('__test435_three', $decoded['next']);
    }

    public function testSqlReturn()
    {
        $sql = (string)$this->neighbors(array('return' => 'sql'));
        $this->assertStringStartsWith('SELECT', $sql);
        $this->assertStringContainsString('site_content', $sql);
    }

    public function testIdsReturn()
    {
        $ids = (string)$this->neighbors(array('return' => 'ids'));
        $expected = implode(',', array($this->ids['one'], $this->ids['three'], $this->ids['parent']));
        $this->assertSame($expected, $ids);
    }

    public function testUnknownReturnFallsBackToChunks()
    {
        $output = (string)$this->neighbors(array('return' => 'bogus'));
        $this->assertStringContainsString('__test435_one', $output);
    }

    public function testParentsAsArray()
    {
        // Programmatic callers pass parents as an array; this used to
        // reach explode() in pdoFetch and TypeError on PHP 8 (#436).
        $output = (string)$this->neighbors(array('parents' => array($this->ids['parent'])));
        $this->assertStringContainsString('__test435_one', $output);
        $this->assertStringContainsString('__test435_three', $output);
    }

    public function testSerializeReturn()
    {
        $decoded = unserialize((string)$this->neighbors(array('return' => 'serialize')));
        $this->assertIsArray($decoded);
        $this->assertStringContainsString('__test435_one', $decoded['prev']);
        $this->assertStringContainsString('__test435_three', $decoded['next']);
    }

    public function testJsonWithSeparatePlaceholdersDoesNotCorrupt()
    {
        // String modes must not be treated as the placeholder array.
        $json = (string)$this->neighbors(array(
            'return' => 'json',
            'toSeparatePlaceholders' => 'neighbors435',
        ));

        $decoded = json_decode($json, true);
        $this->assertIsArray($decoded);
        $this->assertStringContainsString('__test435_one', $decoded['prev']);
    }

    /**
     * limit=0 means unlimited neighbours per side, as everywhere else
     * in pdoTools (#433), not the historical silent fallback to 1.
     */
    public function testLimitZeroMeansUnlimited()
    {
        $parent = $this->createDocument(array(
            'pagetitle' => '__test433_parent',
            'alias' => '__test433-parent',
            'parent' => 0,
        ));
        $childIds = array();
        foreach (array('c1', 'c2', 'c3', 'c4', 'c5') as $index => $suffix) {
            $doc = $this->createDocument(array(
                'pagetitle' => '__test433_' . $suffix,
                'alias' => '__test433-' . $suffix,
                'parent' => (int)$parent->get('id'),
                'menuindex' => $index + 1,
            ));
            $childIds[$suffix] = (int)$doc->get('id');
        }
        $this->refreshModx();

        $data = $this->runSnippet('pdoNeighbors', array(
            'id' => $childIds['c3'],
            'limit' => 0,
            'return' => 'data',
        ));

        $this->assertIsArray($data);
        $this->assertCount(2, $data['prev']);
        $this->assertCount(2, $data['next']);
        $this->assertSame($childIds['c1'], (int)$data['prev'][0]['id']);
        $this->assertSame($childIds['c5'], (int)$data['next'][1]['id']);
    }

    /**
     * loop fills a short side from the opposite end up to limit (#434):
     * the first child wraps to the last siblings, and a lone child has
     * no neighbours at all instead of itself as prev.
     */
    public function testLoopFillsShortSideUpToLimit()
    {
        $parent434 = $this->createDocument(array(
            'pagetitle' => '__test434_parent',
            'alias' => '__test434-parent',
            'parent' => 0,
        ));
        $childIds434 = array();
        foreach (array('c1', 'c2', 'c3', 'c4', 'c5') as $index434 => $suffix434) {
            $doc434 = $this->createDocument(array(
                'pagetitle' => '__test434_' . $suffix434,
                'alias' => '__test434-' . $suffix434,
                'parent' => (int)$parent434->get('id'),
                'menuindex' => $index434 + 1,
            ));
            $childIds434[$suffix434] = (int)$doc434->get('id');
        }
        $this->refreshModx();

        // First child wraps to the two last siblings (deduplicated
        // against the already-selected next side).
        $data = $this->runSnippet('pdoNeighbors', array(
            'id' => $childIds434['c1'],
            'limit' => 2,
            'loop' => 1,
            'return' => 'data',
        ));
        $this->assertIsArray($data);
        $this->assertCount(2, $data['prev']);
        $this->assertSame($childIds434['c4'], (int)$data['prev'][0]['id']);
        $this->assertSame($childIds434['c5'], (int)$data['prev'][1]['id']);
        $this->assertCount(2, $data['next']);
        $this->assertSame($childIds434['c2'], (int)$data['next'][0]['id']);

        $parent = $this->createDocument(array(
            'pagetitle' => '__test434_parent',
            'alias' => '__test434-parent',
            'parent' => 0,
        ));
        $solo = $this->createDocument(array(
            'pagetitle' => '__test434_solo',
            'alias' => '__test434-solo',
            'parent' => (int)$parent->get('id'),
        ));
        $this->refreshModx();

        $soloData = $this->runSnippet('pdoNeighbors', array(
            'id' => (int)$solo->get('id'),
            'loop' => 1,
            'return' => 'data',
        ));
        $this->assertIsArray($soloData);
        $this->assertCount(0, $soloData['prev']);
        $this->assertCount(0, $soloData['next']);
    }

    public function testBothToPlaceholderAndSeparatePlaceholders()
    {
        $returned = $this->neighbors(array(
            'toPlaceholder' => 'neighbors437whole',
            'toSeparatePlaceholders' => 'neighbors437.',
        ));

        $this->assertEmpty($returned);
        $whole = (string)$this->modx()->getPlaceholder('neighbors437whole');
        $this->assertStringContainsString('__test435_one', $whole);
        $this->assertStringContainsString('__test435_three', $whole);
        $this->assertStringContainsString('__test435_one', (string)$this->modx()->getPlaceholder('neighbors437.prev'));
        $this->assertStringContainsString('__test435_three', (string)$this->modx()->getPlaceholder('neighbors437.next'));
    }

    public function testBothPlaceholdersWithDataReturn()
    {
        $returned = $this->neighbors(array(
            'return' => 'data',
            'toPlaceholder' => 'neighbors437data',
            'toSeparatePlaceholders' => 'neighbors437d.',
        ));

        $this->assertEmpty($returned);
        $whole = $this->modx()->getPlaceholder('neighbors437data');
        $this->assertIsArray($whole);
        $this->assertSame($this->ids['one'], (int)$whole['prev'][0]['id']);
        // MODX toPlaceholders() recurses into arrays with an empty
        // separator: separate data placeholders land on glued leaf
        // keys like prev0id.
        $this->assertSame((string)$this->ids['one'], (string)$this->modx()->getPlaceholder('neighbors437d.prev0id'));
    }
}
