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
}
