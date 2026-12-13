<?php

namespace ModxPro\PdoTools\Tests\Integration;

class SnippetPdoMenuTest extends ModxTestCase
{
    /**
     * A weblink parent must get the active class when the current page
     * is any of its children, not only the link target itself (#369).
     */
    public function testWeblinkParentGetsActiveClassForAnyChild()
    {
        $link1 = $this->createDocument(array(
            'pagetitle' => 'MenuLink1',
            'alias' => '__test-menu-link1',
            'parent' => 0,
        ));
        $sub11 = $this->createDocument(array(
            'pagetitle' => 'MenuSub11',
            'alias' => '__test-menu-sub11',
            'parent' => (int)$link1->get('id'),
            'menuindex' => 1,
        ));
        $sub12 = $this->createDocument(array(
            'pagetitle' => 'MenuSub12',
            'alias' => '__test-menu-sub12',
            'parent' => (int)$link1->get('id'),
            'menuindex' => 2,
        ));

        // Turn the parent into a weblink pointing to its first child,
        // mirroring the reported scenario.
        $link1->set('class_key', 'modWebLink');
        $link1->set('content', (string)$sub11->get('id'));
        $link1->save();
        // Reclassify in place so reverse-order cleanup still deletes
        // children before their parent.
        foreach ($this->created as &$created) {
            if ($created[1] === (int)$link1->get('id')) {
                $created[0] = 'modWebLink';
            }
        }
        unset($created);
        $this->refreshModx();

        foreach (array($sub11, $sub12) as $current) {
            $output = $this->runSnippet('pdoMenu', array(
                'parents' => 0,
                'level' => 2,
                'hereId' => (int)$current->get('id'),
            ));
            $this->assertMatchesRegularExpression(
                '/<li[^>]*\bactive\b[^>]*>(?:\s*<[^>]+>\s*)*MenuLink1/',
                $output,
                'Weblink parent is not active for hereId=' . $current->get('id')
            );
        }
    }

    /**
     * All &return modes must work for pdoMenu (#375): chunks/data were
     * the only ones honoured before, the rest silently rendered HTML.
     */
    public function testReturnModes()
    {
        $root = $this->createDocument(array(
            'pagetitle' => 'MenuReturnRoot',
            'alias' => '__test-menu-return-root',
            'parent' => 0,
        ));
        $alpha = $this->createDocument(array(
            'pagetitle' => 'MenuAlpha',
            'alias' => '__test-menu-return-alpha',
            'parent' => (int)$root->get('id'),
            'menuindex' => 1,
        ));
        $beta = $this->createDocument(array(
            'pagetitle' => 'MenuBeta',
            'alias' => '__test-menu-return-beta',
            'parent' => (int)$root->get('id'),
            'menuindex' => 2,
        ));
        $alpha1 = $this->createDocument(array(
            'pagetitle' => 'MenuAlphaOne',
            'alias' => '__test-menu-return-alpha1',
            'parent' => (int)$alpha->get('id'),
            'menuindex' => 1,
        ));
        $alpha2 = $this->createDocument(array(
            'pagetitle' => 'MenuAlphaTwo',
            'alias' => '__test-menu-return-alpha2',
            'parent' => (int)$alpha->get('id'),
            'menuindex' => 2,
        ));
        $beta1 = $this->createDocument(array(
            'pagetitle' => 'MenuBetaOne',
            'alias' => '__test-menu-return-beta1',
            'parent' => (int)$beta->get('id'),
            'menuindex' => 1,
        ));
        $this->refreshModx();

        $base = array('parents' => (int)$root->get('id'), 'level' => 3);
        // Tree DFS order: Alpha, AlphaOne, AlphaTwo, Beta, BetaOne.
        $expectedIds = implode(',', array(
            (int)$alpha->get('id'),
            (int)$alpha1->get('id'),
            (int)$alpha2->get('id'),
            (int)$beta->get('id'),
            (int)$beta1->get('id'),
        ));

        // chunks (default) and data controls.
        $chunks = (string)$this->runSnippet('pdoMenu', $base);
        $this->assertStringContainsString('MenuAlpha', $chunks);
        $data = $this->runSnippet('pdoMenu', array_merge($base, array('return' => 'data')));
        $this->assertIsArray($data);
        // Root nodes form a plain list (snippet merges pseudo-root children).
        $this->assertCount(2, $data);
        $this->assertSame('MenuAlpha', $data[0]['pagetitle']);
        $this->assertSame('MenuBeta', $data[1]['pagetitle']);
        $this->assertArrayHasKey('children', $data[0]);
        $this->assertCount(2, $data[0]['children']);
        $betaChildren = array_values($data[1]['children']);
        $this->assertSame('MenuBetaOne', $betaChildren[0]['pagetitle']);

        // ids and its returnIds alias.
        $this->assertSame($expectedIds, (string)$this->runSnippet('pdoMenu', array_merge($base, array('return' => 'ids'))));
        $this->assertSame($expectedIds, (string)$this->runSnippet('pdoMenu', array_merge($base, array('returnIds' => 1))));

        // ids through toPlaceholder: snippet prints nothing, placeholder holds ids.
        $returned = $this->runSnippet('pdoMenu', array_merge($base, array(
            'return' => 'ids',
            'toPlaceholder' => 'menuReturnIds',
        )));
        $this->assertEmpty($returned);
        $this->assertSame($expectedIds, (string)$this->modx()->getPlaceholder('menuReturnIds'));

        // json/serialize expose the same tree as data.
        $json = (string)$this->runSnippet('pdoMenu', array_merge($base, array('return' => 'json')));
        $decoded = json_decode($json, true);
        $this->assertIsArray($decoded);
        $this->assertSame($data, $decoded);

        $serialized = (string)$this->runSnippet('pdoMenu', array_merge($base, array('return' => 'serialize')));
        $this->assertSame($data, unserialize($serialized));

        // sql: raw query text of the menu fetch, not executed output.
        $sql = (string)$this->runSnippet('pdoMenu', array_merge($base, array('return' => 'sql')));
        $this->assertStringStartsWith('SELECT', $sql);
        $this->assertStringContainsString('site_content', $sql);
        $this->assertStringNotContainsString('<li', $sql);

        // Empty tree: ids is '', json is '[]'.
        $empty = $this->createDocument(array(
            'pagetitle' => 'MenuReturnEmpty',
            'alias' => '__test-menu-return-empty',
            'parent' => 0,
        ));
        $this->refreshModx();
        $this->assertSame('', (string)$this->runSnippet('pdoMenu', array(
            'parents' => (int)$empty->get('id'),
            'level' => 3,
            'return' => 'ids',
        )));
        $this->assertSame('[]', (string)$this->runSnippet('pdoMenu', array(
            'parents' => (int)$empty->get('id'),
            'level' => 3,
            'return' => 'json',
        )));
    }

    /**
     * countChildren must count descendants beyond MODX's default
     * getChildIds() depth of 10 (#422).
     */
    public function testCountChildrenBeyondDepthTen()
    {
        $parentId = 0;
        $firstId = 0;
        for ($i = 1; $i <= 13; $i++) {
            $doc = $this->createDocument(array(
                'pagetitle' => '__test422_c' . $i,
                'alias' => '__test422-c' . $i,
                'parent' => $parentId,
                'menuindex' => 1,
            ));
            $parentId = (int)$doc->get('id');
            if ($i === 1) {
                $firstId = $parentId;
            }
        }
        $this->refreshModx();

        $output = (string)$this->runSnippet('pdoMenu', array(
            'parents' => $firstId,
            'level' => 2,
            'countChildren' => 1,
            'tplInner' => '@INLINE [[+pagetitle]]:[[+children]];',
            'tplOuter' => '@INLINE [[+wrapper]]',
        ));

        // The level-1 item has 11 descendants below it.
        $this->assertStringContainsString('__test422_c2:11', $output);
    }

    /**
     * Empty outer/inner classes must not render class="" on wrappers
     * (#423), while row classes keep working.
     */
    public function testEmptyWrapperClassesRenderNoClassAttribute()
    {
        $root = $this->createDocument(array(
            'pagetitle' => 'MenuClsRoot',
            'alias' => '__test423-root',
            'parent' => 0,
        ));
        $a1 = $this->createDocument(array(
            'pagetitle' => 'MenuClsA1',
            'alias' => '__test423-a1',
            'parent' => (int)$root->get('id'),
            'menuindex' => 1,
        ));
        $this->createDocument(array(
            'pagetitle' => 'MenuClsB1',
            'alias' => '__test423-b1',
            'parent' => (int)$a1->get('id'),
            'menuindex' => 1,
        ));
        $a2 = $this->createDocument(array(
            'pagetitle' => 'MenuClsA2',
            'alias' => '__test423-a2',
            'parent' => (int)$root->get('id'),
            'menuindex' => 2,
        ));
        $this->createDocument(array(
            'pagetitle' => 'MenuClsB2',
            'alias' => '__test423-b2',
            'parent' => (int)$a2->get('id'),
            'menuindex' => 1,
        ));
        $this->refreshModx();

        $output = (string)$this->runSnippet('pdoMenu', array(
            'parents' => (int)$root->get('id'),
            'level' => 2,
            'hereId' => (int)$a1->get('id'),
        ));

        $this->assertStringNotContainsString('class=""', $output);
        $this->assertStringContainsString('<li class="first active">', $output);
        $this->assertStringContainsString('<li class="last">', $output);

        // With classes configured, wrappers keep their attributes.
        $output = (string)$this->runSnippet('pdoMenu', array(
            'parents' => (int)$root->get('id'),
            'level' => 2,
            'outerClass' => 'outer423',
            'innerClass' => 'inner423',
            'hereId' => (int)$a1->get('id'),
        ));
        $this->assertStringContainsString('<ul class="outer423">', $output);
        $this->assertStringContainsString('<ul class="inner423">', $output);
    }

    /**
     * A folder whose link_attributes starts with "category" (offset 0)
     * must use tplCategoryFolder (#420): the loose strpos comparison
     * treated offset 0 as "not found".
     */
    public function testCategoryFolderAtStringStart()
    {
        $root = $this->createDocument(array(
            'pagetitle' => 'MenuCatRoot',
            'alias' => '__test-menu-cat-root',
            'parent' => 0,
        ));
        $start = $this->createDocument(array(
            'pagetitle' => 'MenuCatStart',
            'alias' => '__test-menu-cat-start',
            'parent' => (int)$root->get('id'),
            'link_attributes' => 'category folder',
            'menuindex' => 1,
        ));
        $this->createDocument(array(
            'pagetitle' => 'MenuCatStartChild',
            'alias' => '__test-menu-cat-start-child',
            'parent' => (int)$start->get('id'),
            'menuindex' => 1,
        ));
        $mid = $this->createDocument(array(
            'pagetitle' => 'MenuCatMid',
            'alias' => '__test-menu-cat-mid',
            'parent' => (int)$root->get('id'),
            'link_attributes' => 'rel="category"',
            'menuindex' => 2,
        ));
        $this->createDocument(array(
            'pagetitle' => 'MenuCatMidChild',
            'alias' => '__test-menu-cat-mid-child',
            'parent' => (int)$mid->get('id'),
            'menuindex' => 1,
        ));
        $plain = $this->createDocument(array(
            'pagetitle' => 'MenuCatPlain',
            'alias' => '__test-menu-cat-plain',
            'parent' => (int)$root->get('id'),
            'link_attributes' => '',
            'menuindex' => 3,
        ));
        $this->createDocument(array(
            'pagetitle' => 'MenuCatPlainChild',
            'alias' => '__test-menu-cat-plain-child',
            'parent' => (int)$plain->get('id'),
            'menuindex' => 1,
        ));
        $this->refreshModx();

        $output = (string)$this->runSnippet('pdoMenu', array(
            'parents' => (int)$root->get('id'),
            'level' => 2,
            'tplCategoryFolder' => '@INLINE [cat][[+pagetitle]]',
            'tpl' => '@INLINE [normal][[+pagetitle]]',
            'tplOuter' => '@INLINE <ul>[[+wrapper]]</ul>',
            'tplInner' => '@INLINE <ul>[[+wrapper]]</ul>',
        ));

        $this->assertStringContainsString('[cat]MenuCatStart', $output);
        $this->assertStringContainsString('[cat]MenuCatMid', $output);
        $this->assertStringContainsString('[normal]MenuCatPlain', $output);
    }
}
