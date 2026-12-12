<?php

namespace ModxPro\PdoTools\Tests\Integration;

class SnippetPdoPageSetMetaTest extends ModxTestCase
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
                'pagetitle' => '__test_setmeta_parent',
                'alias' => '__test-setmeta',
                'parent' => 0,
            ));
            $this->parentId = (int)$parent->get('id');
            foreach (range(1, 5) as $index) {
                $this->createDocument(array(
                    'pagetitle' => 'SetMetaItem' . $index,
                    'alias' => '__test-setmeta-item-' . $index,
                    'parent' => $this->parentId,
                    'menuindex' => $index,
                ));
            }
        } catch (\Throwable $e) {
            // PHPUnit does not call tearDown() after a failed setUp().
            $this->cleanupCreated();
            throw $e;
        }
    }

    /**
     * Runs pdoPage with setMeta and returns the registered startup HTML
     * blocks (canonical/prev/next link tags live there).
     *
     * @param int $page
     * @param array $extra extra snippet properties
     * @return string
     */
    protected function runSetMeta($page, array $extra = array())
    {
        $modx = $this->modx();
        // Reset both the script list and MODX's dedupe registry,
        // otherwise an identical canonical tag is skipped on re-call.
        $modx->sjscripts = array();
        $modx->loadedjscripts = array();
        $previousRequest = isset($_REQUEST) ? $_REQUEST : array();
        $previousGet = isset($_GET) ? $_GET : array();
        // Page 1 must be requested without the parameter: an explicit
        // ?page=1 trips strictMode's redirect-to-first (which exits).
        if ($page > 1) {
            $_REQUEST['page'] = $page;
            $_GET['page'] = $page;
        } else {
            unset($_REQUEST['page'], $_GET['page']);
        }
        try {
            $this->runSnippet('pdoPage', array_merge(array(
                'element' => 'pdoResources',
                'parents' => $this->parentId,
                'limit' => 2,
                'sortby' => 'menuindex',
                'sortdir' => 'ASC',
                'tpl' => '@INLINE [[+pagetitle]]',
                'setMeta' => 1,
            ), $extra));

            return (string)$modx->getRegisteredClientStartupScripts();
        } finally {
            $_REQUEST = $previousRequest;
            $_GET = $previousGet;
        }
    }

    public function testSetMetaLinkTagsHaveNoTrailingSlash()
    {
        $page2 = $this->runSetMeta(2);
        $this->assertMatchesRegularExpression('/<link rel="canonical" href="[^"]*">/', $page2);
        $this->assertMatchesRegularExpression('/<link rel="prev" href="[^"]*">/', $page2);
        $this->assertMatchesRegularExpression('/<link rel="next" href="[^"]*">/', $page2);
        $this->assertDoesNotMatchRegularExpression('/<link[^>]*\/>/', $page2);

        $page1 = $this->runSetMeta(1);
        $this->assertMatchesRegularExpression('/<link rel="canonical" href="[^"]*">/', $page1);
        $this->assertMatchesRegularExpression('/<link rel="next" href="[^"]*">/', $page1);
        $this->assertStringNotContainsString('rel="prev"', $page1);
        $this->assertDoesNotMatchRegularExpression('/<link[^>]*\/>/', $page1);
    }

    public function testWithoutSetMetaNoLinkTagsAreRegistered()
    {
        $scripts = $this->runSetMeta(2, array('setMeta' => 0));
        $this->assertStringNotContainsString('<link rel="canonical"', $scripts);
        $this->assertStringNotContainsString('<link rel="prev"', $scripts);
        $this->assertStringNotContainsString('<link rel="next"', $scripts);
    }
}
