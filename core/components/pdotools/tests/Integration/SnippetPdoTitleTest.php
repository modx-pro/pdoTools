<?php

namespace ModxPro\PdoTools\Tests\Integration;

class SnippetPdoTitleTest extends ModxTestCase
{
    /**
     * @var int
     */
    protected $resourceId;

    protected function setUp(): void
    {
        parent::setUp();

        try {
            $doc = $this->createDocument(array(
                'pagetitle' => '__test415_page',
                'longtitle' => '__test415_title',
                'alias' => '__test415-page',
                'parent' => 0,
            ));
            $this->resourceId = (int)$doc->get('id');
            $this->refreshModx();
        } catch (\Throwable $e) {
            $this->cleanupCreated();
            throw $e;
        }
    }

    protected function tearDown(): void
    {
        unset($_GET['page'], $_GET['query'], $_GET['search415']);
        if ($this->modx()) {
            $this->modx()->setPlaceholder('total', '');
            $this->modx()->setPlaceholder('pageCount', '');
        }
        parent::tearDown();
    }

    public function testDefaultTplPagesRendersPageCount()
    {
        $_GET['page'] = 2;

        $output = (string)$this->runSnippet('pdoTitle', array(
            'id' => $this->resourceId,
            'total' => 9,
            'limit' => 3,
        ));

        $this->assertStringContainsString('__test415_title', $output);
        $this->assertStringNotContainsString('[[+pageCount]]', $output);
        $this->assertMatchesRegularExpression('/2\\s+\\S+\\s+3/', $output);
    }

    public function testCustomTplPagesReceivesPaginationValues()
    {
        $_GET['page'] = 2;

        $output = (string)$this->runSnippet('pdoTitle', array(
            'id' => $this->resourceId,
            'total' => 9,
            'limit' => 3,
            'tplPages' => '@INLINE p[[+page]]/[[+pageCount]] t[[+total]] l[[+limit]]',
            'cache' => 0,
        ));

        $this->assertStringContainsString('p2/3 t9 l3', $output);
    }

    public function testDefaultTplSearchUsesQueryVar()
    {
        $_GET['query'] = 'abcde';

        $output = (string)$this->runSnippet('pdoTitle', array(
            'id' => $this->resourceId,
        ));

        $this->assertStringContainsString('«abcde»', $output);
        $this->assertStringNotContainsString('[[+mse2_query]]', $output);
    }

    public function testCustomQueryVarKeyInDefaultTplSearch()
    {
        $_GET['search415'] = 'customquery';

        $output = (string)$this->runSnippet('pdoTitle', array(
            'id' => $this->resourceId,
            'queryVarKey' => 'search415',
            'tplSearch' => '',
        ));

        $this->assertStringContainsString('«customquery»', $output);
    }

    /**
     * Array query parameters must be ignored, not passed to mb_strlen (#520).
     */
    public function testArrayQueryParameterIsIgnored()
    {
        $_GET['query'] = array('abcde');
        try {
            $output = (string)$this->runSnippet('pdoTitle', array(
                'id' => $this->resourceId,
                'cache' => 0,
            ));
        } finally {
            unset($_GET['query']);
        }

        $this->assertIsString($output);
        $this->assertStringNotContainsString('«abcde»', $output);
    }

    /**
     * Array page parameters must be ignored, not cast into the pagination chunk.
     */
    public function testArrayPageParameterIsIgnored()
    {
        $_GET['page'] = array('2');
        try {
            $output = (string)$this->runSnippet('pdoTitle', array(
                'id' => $this->resourceId,
                'tplPages' => '@INLINE PAGESEG[[+page]]',
                'cache' => 0,
            ));
        } finally {
            unset($_GET['page']);
        }

        $this->assertIsString($output);
        $this->assertStringNotContainsString('PAGESEG', $output);
    }

    public function testPageCountFromPlaceholderTotal()
    {
        $_GET['page'] = 2;
        $this->modx()->setPlaceholder('total', 9);

        $output = (string)$this->runSnippet('pdoTitle', array(
            'id' => $this->resourceId,
            'limit' => 3,
            'tplPages' => '@INLINE p[[+page]]/[[+pageCount]]',
            'cache' => 0,
        ));

        $this->assertStringContainsString('p2/3', $output);
    }

    /**
     * minQuery counts characters, not bytes (#441): a 2-char Cyrillic
     * query (4 bytes) stays below the default minimum of 3.
     */
    public function testMinQueryCountsCharactersNotBytes()
    {
        $_GET['query'] = 'аб';

        $output = (string)$this->runSnippet('pdoTitle', array(
            'id' => $this->resourceId,
        ));
        $this->assertStringNotContainsString('«аб»', $output);

        $_GET['query'] = 'абв';
        $output = (string)$this->runSnippet('pdoTitle', array(
            'id' => $this->resourceId,
        ));
        $this->assertStringContainsString('«абв»', $output);
    }

    public function testPageCountVarPlaceholderWins()
    {
        $_GET['page'] = 2;
        $this->modx()->setPlaceholder('pageCount', 7);

        $output = (string)$this->runSnippet('pdoTitle', array(
            'id' => $this->resourceId,
            'total' => 9,
            'limit' => 3,
            'tplPages' => '@INLINE p[[+page]]/[[+pageCount]]',
            'cache' => 0,
        ));

        $this->assertStringContainsString('p2/7', $output);
    }
}
