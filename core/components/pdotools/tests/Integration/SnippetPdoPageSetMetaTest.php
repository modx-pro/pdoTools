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

    /**
     * Canonical URL must not duplicate the base segment when the uri
     * already carries it and site_url contains it too (Babel-style web
     * context, #529); a base_url that is not a substring of site_url must
     * keep the URL absolute.
     */
    public function testCanonicalUrlDoesNotDuplicateBaseSegment()
    {
        $modx = $this->modx();
        $previousSiteUrl = $modx->getOption('site_url', null, null, true);
        $previousBaseUrl = $modx->getOption('base_url', null, null, true);
        $pdoPage = new \pdoPage($modx);
        try {
            $modx->setOption('site_url', 'https://example.com/de/');
            $modx->setOption('base_url', '/de/');
            $this->assertSame(
                'https://example.com/de/products/page/2',
                $pdoPage->getCanonicalUrl('/de/products/page/2')
            );
            // Uri without the base segment: site_url is kept whole.
            $this->assertSame(
                'https://example.com/de/products',
                $pdoPage->getCanonicalUrl('products')
            );
            // base_url not substring of site_url: still absolute.
            $modx->setOption('site_url', 'https://example.com/');
            $this->assertSame(
                'https://example.com/de/products',
                $pdoPage->getCanonicalUrl('/de/products')
            );
            // Homepage of the subdir context keeps its trailing slash.
            $modx->setOption('site_url', 'https://example.com/de/');
            $this->assertSame(
                'https://example.com/de/',
                $pdoPage->getCanonicalUrl('/de/')
            );
            $this->assertSame(
                'https://example.com/de/',
                $pdoPage->getCanonicalUrl('/de')
            );
            // site_url without a trailing slash: suffix strip still applies.
            $modx->setOption('site_url', 'https://example.com/de');
            $this->assertSame(
                'https://example.com/de/products',
                $pdoPage->getCanonicalUrl('/de/products')
            );
            // An already absolute uri (scheme=http/https) passes through.
            $this->assertSame(
                'https://example.com/de/products?page=2',
                $pdoPage->getCanonicalUrl('https://example.com/de/products?page=2')
            );
            // Query boundary counts as carrying the base segment.
            $modx->setOption('site_url', 'https://example.com/de/');
            $this->assertSame(
                'https://example.com/de?x=1',
                $pdoPage->getCanonicalUrl('/de?x=1')
            );
        } finally {
            $modx->setOption('site_url', $previousSiteUrl);
            $modx->setOption('base_url', $previousBaseUrl);
        }
    }

    public function testWithoutSetMetaNoLinkTagsAreRegistered()
    {
        $scripts = $this->runSetMeta(2, array('setMeta' => 0));
        $this->assertStringNotContainsString('<link rel="canonical"', $scripts);
        $this->assertStringNotContainsString('<link rel="prev"', $scripts);
        $this->assertStringNotContainsString('<link rel="next"', $scripts);
    }
}
