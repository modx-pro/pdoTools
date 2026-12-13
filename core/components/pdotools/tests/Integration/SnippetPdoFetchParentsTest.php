<?php

namespace ModxPro\PdoTools\Tests\Integration;

class SnippetPdoFetchParentsTest extends ModxTestCase
{
    /**
     * @var array<string,int>
     */
    protected $ids = array();

    protected function setUp(): void
    {
        parent::setUp();

        try {
            // Roots sit under a common container: pdoResources' default
            // top-level selection excludes parent=0 resources.
            $container = $this->createDocument(array(
                'pagetitle' => 'ParentsContainerFixture',
                'alias' => '__test-parents-container',
                'parent' => 0,
            ));
            $containerId = (int)$container->get('id');

            $rootA = $this->createDocument(array(
                'pagetitle' => '__test_parents_root_a',
                'alias' => '__test-parents-a',
                'parent' => $containerId,
                'menuindex' => 1,
            ));
            $this->ids['rootA'] = (int)$rootA->get('id');

            $rootB = $this->createDocument(array(
                'pagetitle' => '__test_parents_root_b',
                'alias' => '__test-parents-b',
                'parent' => $containerId,
                'menuindex' => 2,
            ));
            $this->ids['rootB'] = (int)$rootB->get('id');

            foreach (array(array('a1', 'rootA', 1), array('a2', 'rootA', 2), array('b1', 'rootB', 1)) as $child) {
                list($suffix, $parentKey, $menuindex) = $child;
                $doc = $this->createDocument(array(
                    'pagetitle' => '__test_parents_' . $suffix,
                    'alias' => '__test-parents-' . $suffix,
                    'parent' => $this->ids[$parentKey],
                    'menuindex' => $menuindex,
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
     * @return string
     */
    protected function resources(array $properties)
    {
        return (string)$this->runSnippet('pdoResources', array_merge(array(
            'sortby' => 'pagetitle',
            'sortdir' => 'ASC',
            'where' => array('pagetitle:LIKE' => '__test_parents_%'),
            'tpl' => '@INLINE [[+pagetitle]]',
            'outputSeparator' => ',',
        ), $properties));
    }

    public function testParentsInSelectsChildren()
    {
        $this->assertSame(
            '__test_parents_a1,__test_parents_a2',
            $this->resources(array('parents' => $this->ids['rootA']))
        );
    }

    public function testParentsOutExcludesChildren()
    {
        // The minus excludes the subtree below root_a, not root_a itself.
        $this->assertSame(
            '__test_parents_b1,__test_parents_root_a,__test_parents_root_b',
            $this->resources(array('parents' => '-' . $this->ids['rootA']))
        );
    }

    public function testIncludeParentsAddsParentItself()
    {
        $this->assertSame(
            '__test_parents_a1,__test_parents_a2,__test_parents_root_a',
            $this->resources(array(
                'parents' => $this->ids['rootA'],
                'includeParents' => 1,
            ))
        );
    }

    public function testParentsAsArray()
    {
        // Programmatic callers pass parents as an array; this used to
        // reach explode() in pdoFetch and TypeError on PHP 8 (#436).
        $this->assertSame(
            '__test_parents_a1,__test_parents_a2',
            $this->resources(array('parents' => array($this->ids['rootA'])))
        );

        // Negative element in array form.
        $this->assertSame(
            '__test_parents_b1,__test_parents_root_a,__test_parents_root_b',
            $this->resources(array('parents' => array('-' . $this->ids['rootA'])))
        );
    }
}
