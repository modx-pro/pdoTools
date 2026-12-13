<?php

namespace ModxPro\PdoTools\Tests\Integration;

class SnippetPdoCrumbsTest extends ModxTestCase
{
    /**
     * @var array<string,int>
     */
    protected $ids = array();

    /**
     * @var mixed
     */
    protected $previousResource;

    protected function setUp(): void
    {
        parent::setUp();

        try {
            $root = $this->createDocument(array(
                'pagetitle' => '__test426_root',
                'alias' => '__test426-root',
                'parent' => 0,
            ));
            $this->ids['root'] = (int)$root->get('id');

            $mid = $this->createDocument(array(
                'pagetitle' => '__test426_mid',
                'alias' => '__test426-mid',
                'parent' => $this->ids['root'],
            ));
            $this->ids['mid'] = (int)$mid->get('id');

            $leaf = $this->createDocument(array(
                'pagetitle' => '__test426_leaf',
                'alias' => '__test426-leaf',
                'parent' => $this->ids['mid'],
            ));
            $this->ids['leaf'] = (int)$leaf->get('id');

            $this->refreshModx();
            $this->previousResource = $this->modx()->resource;
            $this->modx()->resource = $this->modx()->getObject('modResource', $this->ids['leaf']);
        } catch (\Throwable $e) {
            $this->cleanupCreated();
            throw $e;
        }
    }

    protected function tearDown(): void
    {
        $this->modx()->resource = $this->previousResource;
        parent::tearDown();
    }

    public function testDefaultCrumbsFromParentsChain()
    {
        $output = (string)$this->runSnippet('pdoCrumbs', array());
        $this->assertStringContainsString('__test426_root', $output);
        $this->assertStringContainsString('__test426_mid', $output);
        $this->assertStringContainsString('__test426_leaf', $output);
        // Chain order: root before mid before leaf.
        $this->assertLessThan(strpos($output, '__test426_mid'), strpos($output, '__test426_root'));
        $this->assertLessThan(strpos($output, '__test426_leaf'), strpos($output, '__test426_mid'));
    }

    public function testParentsStringWithSpacesIsParsed()
    {
        $output = (string)$this->runSnippet('pdoCrumbs', array(
            'parents' => $this->ids['root'] . ', ' . $this->ids['mid'],
        ));
        $this->assertStringContainsString('__test426_root', $output);
        $this->assertStringContainsString('__test426_mid', $output);
    }

    public function testParentsAsIntIsParsed()
    {
        $output = (string)$this->runSnippet('pdoCrumbs', array(
            'parents' => $this->ids['mid'],
        ));
        $this->assertStringContainsString('__test426_mid', $output);
        $this->assertStringNotContainsString('__test426_root', $output);
    }

    public function testCustomParentsWinOverStringParents()
    {
        // customParents has priority over the plain parents parameter.
        $output = (string)$this->runSnippet('pdoCrumbs', array(
            'parents' => (string)$this->ids['mid'],
            'customParents' => (string)$this->ids['root'],
        ));
        $this->assertStringContainsString('__test426_root', $output);
        $this->assertStringNotContainsString('__test426_mid', $output);
    }

    public function testParentsAsStringIsParsed()
    {
        $output = (string)$this->runSnippet('pdoCrumbs', array(
            'parents' => $this->ids['root'] . ',' . $this->ids['mid'],
        ));
        $this->assertStringContainsString('__test426_root', $output);
        $this->assertStringContainsString('__test426_mid', $output);
    }

    public function testParentsAsStringWithShowHomeDoesNotFatal()
    {
        $output = (string)$this->runSnippet('pdoCrumbs', array(
            'parents' => $this->ids['root'] . ',' . $this->ids['mid'],
            'showHome' => 1,
        ));
        $this->assertStringContainsString('__test426_root', $output);
        $this->assertStringContainsString('__test426_leaf', $output);
    }

    /**
     * tplMax must appear only when the chain is longer than limit
     * (#425): a chain of exactly limit items stays untruncated.
     */
    public function testTplMaxThreshold()
    {
        // Chain is root > mid > leaf (3 items).
        $atLimit = (string)$this->runSnippet('pdoCrumbs', array(
            'limit' => 3,
            'tplMax' => '@INLINE MAXMARK;',
        ));
        $this->assertStringNotContainsString('MAXMARK;', $atLimit);

        $overLimit = (string)$this->runSnippet('pdoCrumbs', array(
            'limit' => 2,
            'tplMax' => '@INLINE MAXMARK;',
        ));
        $this->assertStringContainsString('MAXMARK;', $overLimit);

        // Duplicate parents must not inflate the count past the limit.
        $duplicated = (string)$this->runSnippet('pdoCrumbs', array(
            'limit' => 3,
            'tplMax' => '@INLINE MAXMARK;',
            'parents' => $this->ids['root'] . ',' . $this->ids['root'] . ',' . $this->ids['mid'],
        ));
        $this->assertStringNotContainsString('MAXMARK;', $duplicated);
    }

    public function testParentsAsArrayStillWorks()
    {
        $output = (string)$this->runSnippet('pdoCrumbs', array(
            'parents' => array($this->ids['root'], $this->ids['mid']),
            'showHome' => 1,
        ));
        $this->assertStringContainsString('__test426_mid', $output);
    }
}
