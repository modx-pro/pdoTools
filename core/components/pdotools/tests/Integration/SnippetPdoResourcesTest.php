<?php

namespace ModxPro\PdoTools\Tests\Integration;

class SnippetPdoResourcesTest extends ModxTestCase
{
    public function testBasicOutput()
    {
        $parent = $this->createDocument(array(
            'pagetitle' => '__test_resources_parent',
            'alias' => '__test-resources',
            'parent' => 0,
        ));
        foreach (array('Item1', 'Item2', 'Item3') as $index => $title) {
            $this->createDocument(array(
                'pagetitle' => $title,
                'alias' => '__test-resources-item-' . $title,
                'parent' => (int)$parent->get('id'),
                'menuindex' => $index + 1,
            ));
        }

        $output = $this->runSnippet('pdoResources', array(
            'parents' => (int)$parent->get('id'),
            'sortby' => 'menuindex',
            'sortdir' => 'ASC',
            'tpl' => '@INLINE [[+pagetitle]]',
            'outputSeparator' => ',',
        ));

        $this->assertSame('Item1,Item2,Item3', $output);
    }

    /**
     * Default sortby is `publishedon`; classes without that field must
     * still return rows instead of an SQL error (#368).
     */
    public function testClassWithoutPublishedonStillReturnsRows()
    {
        $this->createChunk('__test_368_a', 'A');
        $this->createChunk('__test_368_b', 'B');

        $output = $this->runSnippet('pdoResources', array(
            'class' => 'modChunk',
            'where' => json_encode(array('name:IN' => array('__test_368_a', '__test_368_b'))),
            'tpl' => '@INLINE [[+name]]',
            'outputSeparator' => ',',
        ));

        // Fallback sorts by PK with the snippet default direction (DESC).
        $this->assertSame('__test_368_b,__test_368_a', $output);
    }
}
