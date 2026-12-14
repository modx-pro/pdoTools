<?php

namespace ModxPro\PdoTools\Tests\Integration;

/**
 * Broad smoke coverage: every core snippet renders end-to-end under
 * its main parameters and harmless variations. Deliberately coarse
 * (exact-output assertions only where the ordering is deterministic);
 * detailed behaviour lives in the dedicated integration tests.
 */
class SmokeTest extends ModxTestCase
{
    /**
     * @var int
     */
    protected $parentId;

    /**
     * @var array<string,int> pagetitle => resource id
     */
    protected $childIds = array();

    protected function setUp(): void
    {
        parent::setUp();

        try {
            $parent = $this->createDocument(array(
                'pagetitle' => '__test_smoke_parent',
                'alias' => '__test-smoke',
                'parent' => 0,
            ));
            $this->parentId = (int)$parent->get('id');

            $colorTv = $this->makeTv('smokeColor');
            $priceTv = $this->makeTv('smokePrice', 'number');

            $children = array(
                array('SmokeAlpha', 1, 'red', '30', 0),
                array('SmokeBeta', 2, 'blue', '10', 0),
                array('SmokeGamma', 3, 'red', '20', 0),
                array('SmokeHidden', 4, 'red', '40', 1),
            );
            foreach ($children as $child) {
                list($title, $menuindex, $color, $price, $hidemenu) = $child;
                $doc = $this->createDocument(array(
                    'pagetitle' => $title,
                    'alias' => '__test-smoke-' . strtolower($title),
                    'parent' => $this->parentId,
                    'menuindex' => $menuindex,
                    'hidemenu' => $hidemenu,
                ));
                $id = (int)$doc->get('id');
                $this->childIds[$title] = $id;
                $this->setTvValue($id, $colorTv, $color);
                $this->setTvValue($id, $priceTv, $price);
            }
            $this->refreshModx();
        } catch (\Throwable $e) {
            // PHPUnit does not call tearDown() after a failed setUp().
            $this->cleanupCreated();
            throw $e;
        }
    }

    /**
     * @param string $name
     * @param string $type
     * @return int TV id
     */
    protected function makeTv($name, $type = 'textfield')
    {
        $tv = $this->createObject('modTemplateVar', array(
            'name' => $name,
            'type' => $type,
            'caption' => $name,
            'default_text' => '',
        ));
        $this->createObject('modTemplateVarTemplate', array(
            'tmplvarid' => (int)$tv->get('id'),
            'templateid' => 1,
            'rank' => 0,
        ));

        return (int)$tv->get('id');
    }

    /**
     * @param int $resourceId
     * @param int $tvId
     * @param string $value
     */
    protected function setTvValue($resourceId, $tvId, $value)
    {
        $this->createObject('modTemplateVarResource', array(
            'contentid' => $resourceId,
            'tmplvarid' => $tvId,
            'value' => $value,
        ));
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

    public function testPdoResourcesParameterVariations()
    {
        // Sorted by menuindex, hidden child included by default
        // (&showHidden=1 is the snippet default).
        $this->assertSame(
            'SmokeAlpha,SmokeBeta,SmokeGamma,SmokeHidden',
            $this->resources(array())
        );

        // Hidden excluded on request.
        $this->assertSame(
            'SmokeAlpha,SmokeBeta,SmokeGamma',
            $this->resources(array('showHidden' => 0))
        );

        // Limit/offset paging over the same ordering.
        $this->assertSame('SmokeBeta,SmokeGamma', $this->resources(array('limit' => 2, 'offset' => 1)));

        // Reverse sort.
        $this->assertSame(
            'SmokeHidden,SmokeGamma,SmokeBeta,SmokeAlpha',
            $this->resources(array('sortdir' => 'DESC'))
        );

        // Sort by a TV value (numeric-aware): prices 40/30/20/10.
        $this->assertSame(
            'SmokeHidden,SmokeAlpha,SmokeGamma,SmokeBeta',
            $this->resources(array('sortbyTV' => 'smokePrice', 'sortdir' => 'DESC'))
        );

        // where alone (array and JSON-string forms), tvFilters alone,
        // and both together (#382).
        $this->assertSame(
            'SmokeAlpha',
            $this->resources(array('where' => array('pagetitle:LIKE' => '%Alpha%')))
        );
        $this->assertSame(
            'SmokeAlpha',
            $this->resources(array('where' => '{"pagetitle:LIKE":"%Alpha%"}'))
        );
        $this->assertSame(
            'SmokeAlpha,SmokeGamma,SmokeHidden',
            $this->resources(array('tvFilters' => 'smokeColor==red'))
        );
        $this->assertSame(
            'SmokeAlpha,SmokeGamma',
            $this->resources(array(
                'where' => array('pagetitle:LIKE' => '%Smoke%'),
                'tvFilters' => 'smokeColor==red',
                'showHidden' => 0,
            ))
        );

        // Explicit resource list keeps the requested ids.
        $this->assertSame(
            'SmokeGamma,SmokeAlpha',
            $this->resources(array(
                'resources' => $this->childIds['SmokeGamma'] . ',' . $this->childIds['SmokeAlpha'],
                'sortby' => 'resources',
            ))
        );

        // Return modes.
        $expectedIds = implode(',', array(
            $this->childIds['SmokeAlpha'],
            $this->childIds['SmokeBeta'],
            $this->childIds['SmokeGamma'],
            $this->childIds['SmokeHidden'],
        ));
        $this->assertSame($expectedIds, trim($this->resources(array('return' => 'ids'))));

        $json = json_decode($this->resources(array('return' => 'json')), true);
        $this->assertIsArray($json);
        $this->assertCount(4, $json);

        $data = $this->runSnippet('pdoResources', array(
            'parents' => $this->parentId,
            'sortby' => 'menuindex',
            'sortdir' => 'ASC',
            'return' => 'data',
        ));
        $this->assertIsArray($data);
        $this->assertCount(4, $data);
        $this->assertSame('SmokeAlpha', $data[0]['pagetitle']);

        $sql = $this->resources(array('return' => 'sql'));
        $this->assertStringStartsWith('SELECT', $sql);
        $this->assertStringContainsString('site_content', $sql);

        // setTotal exposes the full count through the total placeholder.
        $this->resources(array('setTotal' => 1, 'limit' => 2, 'totalVar' => 'smokeTotal'));
        $this->assertSame('4', (string)$this->modx()->getPlaceholder('smokeTotal'));
    }

    public function testPdoMenuParameterVariations()
    {
        // showHidden explicitly: the stored snippet default must not decide
        // whether SmokeHidden (hidemenu=1) is listed here.
        $base = array('parents' => $this->parentId, 'level' => 2, 'showHidden' => 1);

        $menu = (string)$this->runSnippet('pdoMenu', $base);
        $this->assertStringContainsString('SmokeAlpha', $menu);
        $this->assertStringContainsString('<ul', $menu);

        // Custom row template.
        $custom = (string)$this->runSnippet('pdoMenu', array_merge($base, array(
            'tpl' => '@INLINE <li class="smk">[[+pagetitle]]</li>',
            'tplOuter' => '@INLINE <ul>[[+wrapper]]</ul>',
            'tplInner' => '@INLINE <ul>[[+wrapper]]</ul>',
        )));
        $this->assertStringContainsString('<li class="smk">SmokeAlpha</li>', $custom);

        // hereId marks the current item active.
        $here = (string)$this->runSnippet('pdoMenu', array_merge($base, array(
            'hereId' => $this->childIds['SmokeBeta'],
            'hereClass' => 'smk-active',
        )));
        $this->assertMatchesRegularExpression('/<li[^>]*smk-active[^>]*>(?:\s*<[^>]+>\s*)*SmokeBeta/', $here);

        // Return modes (#375): ids in menu DFS order, data tree, json == data, sql text.
        $expectedIds = implode(',', array(
            $this->childIds['SmokeAlpha'],
            $this->childIds['SmokeBeta'],
            $this->childIds['SmokeGamma'],
            $this->childIds['SmokeHidden'],
        ));
        $this->assertSame($expectedIds, trim((string)$this->runSnippet('pdoMenu', array_merge($base, array('return' => 'ids')))));

        $data = $this->runSnippet('pdoMenu', array_merge($base, array('return' => 'data')));
        $this->assertIsArray($data);
        $this->assertCount(4, $data);

        $decoded = json_decode((string)$this->runSnippet('pdoMenu', array_merge($base, array('return' => 'json'))), true);
        $this->assertSame($data, $decoded);

        $sql = (string)$this->runSnippet('pdoMenu', array_merge($base, array('return' => 'sql')));
        $this->assertStringStartsWith('SELECT', $sql);
    }

    public function testPdoPageAndFieldSmoke()
    {
        // pdoField over a resource field, a TV, and a missing field fallback.
        $this->assertSame('SmokeBeta', (string)$this->runSnippet('pdoField', array(
            'id' => $this->childIds['SmokeBeta'],
            'field' => 'pagetitle',
        )));
        $this->assertSame('red', (string)$this->runSnippet('pdoField', array(
            'id' => $this->childIds['SmokeAlpha'],
            'field' => 'smokeColor',
        )));
        $this->assertSame('fallback', (string)$this->runSnippet('pdoField', array(
            'id' => $this->childIds['SmokeAlpha'],
            'field' => 'missingTvSmoke',
            'output' => 'fallback',
        )));

        // pdoPage renders page 1 and exposes pagination placeholders.
        $output = (string)$this->runSnippet('pdoPage', array(
            'element' => 'pdoResources',
            'parents' => $this->parentId,
            'limit' => 2,
            'sortby' => 'menuindex',
            'sortdir' => 'ASC',
            'tpl' => '@INLINE [[+pagetitle]]',
            'outputSeparator' => ',',
            'setTotal' => 1,
            // The stored pdoPage default is 'page.total'; ask for 'total'
            // explicitly so the assertion does not depend on stored props.
            'totalVar' => 'total',
        ));
        $this->assertSame('SmokeAlpha,SmokeBeta', $output);
        $this->assertSame('4', (string)$this->modx()->getPlaceholder('total'));
        $this->assertStringContainsString('page=2', (string)$this->modx()->getPlaceholder('page.nav'));
    }

    public function testNeighbouringSnippetsSmoke()
    {
        // pdoUsers lists the default admin.
        $users = (string)$this->runSnippet('pdoUsers', array('limit' => 5));
        $this->assertStringContainsString('admin', $users);

        // pdoSitemap renders a urlset for the children. forceXML=0: the
        // default exits the process with the XML body. Accept either URL
        // form: ?id=N with friendly_urls off, the alias path with it on.
        $sitemap = (string)$this->runSnippet('pdoSitemap', array(
            'parents' => $this->parentId,
            'forceXML' => 0,
        ));
        $this->assertStringContainsString('<urlset', $sitemap);
        $this->assertTrue(
            strpos($sitemap, 'id=' . $this->childIds['SmokeAlpha']) !== false
            || strpos($sitemap, '__test-smoke-smokealpha') !== false,
            'Sitemap must link SmokeAlpha by id or by alias'
        );

        // pdoCrumbs on the child resource shows its parent chain.
        $previousResource = $this->modx()->resource;
        $beta = $this->modx()->getObject('modResource', $this->childIds['SmokeBeta']);
        $this->modx()->resource = $beta;
        try {
            $crumbs = (string)$this->runSnippet('pdoCrumbs', array());
            $this->assertStringContainsString('SmokeBeta', $crumbs);
            $this->assertStringContainsString('__test_smoke_parent', $crumbs);

            // pdoNeighbors around the same resource.
            $neighbors = (string)$this->runSnippet('pdoNeighbors', array(
                'tpl' => '@INLINE [[+pagetitle]];',
            ));
            $this->assertStringContainsString('SmokeAlpha', $neighbors);
            $this->assertStringContainsString('SmokeGamma', $neighbors);
        } finally {
            $this->modx()->resource = $previousResource;
        }

        // pdoArchive groups the parent's children (same month).
        $archive = (string)$this->runSnippet('pdoArchive', array('parents' => $this->parentId));
        $this->assertStringContainsString('SmokeAlpha', $archive);
    }

    public function testFenomRenderingSmoke()
    {
        $tools = new \pdotools($this->modx(), array('useFenom' => true));

        $this->assertSame('plain text', $tools->getChunk('@INLINE plain text'));
        $this->assertSame('Hello Smoke', $tools->getChunk('@INLINE Hello {$name}', array('name' => 'Smoke')));
        $this->assertSame(
            'yes',
            $tools->getChunk('@INLINE {if $flag}yes{else}no{/if}', array('flag' => true))
        );
        $this->assertSame(
            'a-b-c-',
            $tools->getChunk('@INLINE {foreach $items as $item}{$item}-{/foreach}', array('items' => array('a', 'b', 'c')))
        );
    }
}
