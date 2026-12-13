<?php

namespace ModxPro\PdoTools\Tests\Integration;

class SnippetPdoSitemapTest extends ModxTestCase
{
    /**
     * @var int
     */
    protected $parentId;

    /**
     * @var int
     */
    protected $searchableId;

    /**
     * @var int
     */
    protected $unsearchableId;

    protected function setUp(): void
    {
        parent::setUp();

        try {
            $parent = $this->createDocument(array(
                'pagetitle' => '__test_sitemap_parent',
                'alias' => '__test-sitemap',
                'parent' => 0,
            ));
            $this->parentId = (int)$parent->get('id');

            $searchable = $this->createDocument(array(
                'pagetitle' => '__test_sitemap_searchable',
                'alias' => '__test-sitemap-searchable',
                'parent' => $this->parentId,
                'searchable' => 1,
            ));
            $this->searchableId = (int)$searchable->get('id');

            $unsearchable = $this->createDocument(array(
                'pagetitle' => '__test_sitemap_unsearchable',
                'alias' => '__test-sitemap-unsearchable',
                'parent' => $this->parentId,
                'searchable' => 0,
            ));
            $this->unsearchableId = (int)$unsearchable->get('id');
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
    protected function sitemap(array $properties)
    {
        return (string)$this->runSnippet('pdoSitemap', array_merge(array(
            'parents' => $this->parentId,
            'cache' => 0,
            'forceXML' => 0,
        ), $properties));
    }

    public function testDefaultHidesUnsearchable()
    {
        $output = $this->sitemap(array());
        $this->assertStringContainsString('id=' . $this->searchableId, $output);
        $this->assertStringNotContainsString('id=' . $this->unsearchableId, $output);
    }

    public function testSearchableZeroIncludesUnsearchable()
    {
        $output = $this->sitemap(array('searchable' => 0));
        $this->assertStringContainsString('id=' . $this->searchableId, $output);
        $this->assertStringContainsString('id=' . $this->unsearchableId, $output);
    }

    public function testSearchableOneHidesUnsearchable()
    {
        $output = $this->sitemap(array('searchable' => 1));
        $this->assertStringContainsString('id=' . $this->searchableId, $output);
        $this->assertStringNotContainsString('id=' . $this->unsearchableId, $output);
    }

    public function testHideUnsearchablePropertyStillWorks()
    {
        $output = $this->sitemap(array('hideUnsearchable' => 0));
        $this->assertStringContainsString('id=' . $this->searchableId, $output);
        $this->assertStringContainsString('id=' . $this->unsearchableId, $output);
    }

    public function testDataReturnWithForceXmlReturnsArray()
    {
        // return=data used to exit($output) with an array when forceXML
        // was on (the snippet default): data mode must always return.
        $data = $this->runSnippet('pdoSitemap', array(
            'parents' => $this->parentId,
            'cache' => 0,
            'forceXML' => 1,
            'return' => 'data',
        ));

        $this->assertIsArray($data);
        $this->assertNotEmpty($data);
        $url = array_keys($data)[0];
        $this->assertStringContainsString('id=' . $this->searchableId, $url);
        $this->assertArrayHasKey('url', $data[$url]);
    }

    public function testSearchableStringFormsFromInlineTag()
    {
        // Real inline calls pass strings, not ints.
        $output = $this->sitemap(array('searchable' => '0'));
        $this->assertStringContainsString('id=' . $this->unsearchableId, $output);

        $output = $this->sitemap(array('searchable' => '1'));
        $this->assertStringNotContainsString('id=' . $this->unsearchableId, $output);
    }

    public function testSearchableWinsOverHideUnsearchable()
    {
        // Legacy alias takes precedence when both are given (same
        // precedence as hideDeleted/published conversions).
        $output = $this->sitemap(array('searchable' => 0, 'hideUnsearchable' => 1));
        $this->assertStringContainsString('id=' . $this->unsearchableId, $output);

        $output = $this->sitemap(array('searchable' => 1, 'hideUnsearchable' => 0));
        $this->assertStringNotContainsString('id=' . $this->unsearchableId, $output);
    }
}
