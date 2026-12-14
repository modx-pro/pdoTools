<?php

namespace ModxPro\PdoTools\Tests\Integration;

use PHPUnit\Framework\TestCase;

abstract class ModxTestCase extends TestCase
{
    /** @var \modX|null */
    protected static $modx;

    /** @var array[] created objects as [class, id] in creation order */
    protected $created = array();

    public static function setUpBeforeClass(): void
    {
        parent::setUpBeforeClass();

        $base = getenv('MODX_TEST_BASE');
        if (!is_string($base) || $base === '' || !defined('MODX_CORE_PATH') || !class_exists('modX', false)) {
            return;
        }

        $modx = new \modX();
        $modx->initialize('web');
        $siteStart = (int)$modx->getOption('site_start', null, 1);
        $resource = $modx->getObject('modResource', $siteStart);
        if ($resource) {
            $modx->resource = $resource;
        }
        self::$modx = $modx;
    }

    protected function setUp(): void
    {
        parent::setUp();
        if (!self::$modx instanceof \modX) {
            $this->markTestSkipped('Set MODX_TEST_BASE to a live MODX 2.8 root to run integration tests.');
        }
        $this->assertNotEmpty(
            self::$modx->getObject('modSnippet', array('name' => 'pdoResources')),
            'pdoTools snippets are not installed'
        );
    }

    protected function tearDown(): void
    {
        $this->cleanupCreated();
        parent::tearDown();
    }

    /**
     * Deletes objects created by the test; also usable from a setUp()
     * that fails midway (PHPUnit does not call tearDown() in that case).
     */
    protected function cleanupCreated()
    {
        if (!self::$modx instanceof \modX) {
            $this->created = array();
            return;
        }
        foreach (array_reverse($this->created) as $created) {
            list($class, $id) = $created;
            $object = self::$modx->getObject($class, $id);
            if ($object) {
                $object->remove();
            }
        }
        $this->created = array();
    }

    /**
     * @return \modX
     */
    protected function modx()
    {
        return self::$modx;
    }

    /**
     * Re-initialize modX so its resource map sees objects created by
     * the test itself (pdoMenu tree building relies on the map).
     */
    protected function refreshModx()
    {
        if (self::$modx) {
            self::$modx->cacheManager->refresh();
        }
        $modx = new \modX();
        $modx->initialize('web');
        $siteStart = (int)$modx->getOption('site_start', null, 1);
        $resource = $modx->getObject('modResource', $siteStart);
        if ($resource) {
            $modx->resource = $resource;
        }
        self::$modx = $modx;
    }

    /**
     * @param string $class
     * @param array $fields
     * @return \xPDOObject
     */
    protected function createObject($class, array $fields)
    {
        // A leftover object from an aborted run owns the same natural key
        // (TV name, alias, …) and would make save() fail with a duplicate
        // entry on the next run: reuse it instead of creating a second one.
        // Composite-PK objects are looked up by the full field set instead.
        $lookup = array();
        $isResource = $class === 'modResource' || is_a($class, 'modResource', true);
        foreach (array('name', 'username', 'alias') as $naturalKey) {
            if (isset($fields[$naturalKey]) && is_string($fields[$naturalKey]) && $fields[$naturalKey] !== '') {
                $lookup = array($naturalKey => $fields[$naturalKey]);
                if ($isResource) {
                    $lookup['parent'] = isset($fields['parent']) ? $fields['parent'] : 0;
                }
                break;
            }
            // TV values are unique per (tmplvarid, contentid) pair.
            if (!$lookup && $class === 'modTemplateVarResource'
                && isset($fields['tmplvarid'], $fields['contentid'])
            ) {
                $lookup = array('tmplvarid' => $fields['tmplvarid'], 'contentid' => $fields['contentid']);
            }
        }
        if (!$lookup) {
            $pk = self::$modx->getPK($class);
            if (is_array($pk)) {
                $withAllPk = true;
                foreach ($pk as $pkField) {
                    if (!array_key_exists($pkField, $fields)) {
                        $withAllPk = false;
                        break;
                    }
                }
                if ($withAllPk) {
                    $lookup = array_intersect_key($fields, array_flip($pk));
                }
            }
        }
        if ($lookup) {
            $object = self::$modx->getObject($class, $lookup);
            if ($object) {
                $isResourceClass = ($class === 'modResource' || is_a($class, 'modResource', true));
                // Only test-owned leftovers may be removed: a real resource
                // that happens to share an alias must not be touched.
                $isTestOwned = strpos((string)$object->get('pagetitle'), '__test') === 0
                    || strpos((string)$object->get('alias'), '__test') === 0
                    || strpos((string)$object->get('name'), '__test') === 0
                    || strpos((string)$object->get('username'), '__test') === 0;
                if ($isResourceClass && !$isTestOwned) {
                    // Not ours: fall through and create a fresh object.
                } elseif ($isResourceClass) {
                    // Resources carry a whole tree: remove leftovers (with
                    // descendants) so exact-tree assertions stay deterministic
                    // across repeated runs on a dirty database.
                    $this->deleteObjectTree($object);
                } else {
                    $object->fromArray($fields, '', true, true);
                    $this->assertTrue($object->save(), 'Failed to save reused test object of class ' . $class);
                    $pk = self::$modx->getPK($class);
                    if (is_array($pk)) {
                        $pkValue = array();
                        foreach ($pk as $pkField) {
                            $pkValue[$pkField] = $object->get($pkField);
                        }
                    } else {
                        $pkValue = $object->get($pk);
                    }
                    $this->created[] = array($class, $pkValue);

                    return $object;
                }
            }
        }
        $object = self::$modx->newObject($class);
        $object->fromArray($fields, '', true, true);
        $this->assertTrue($object->save(), 'Failed to save test object of class ' . $class);
        $pk = self::$modx->getPK($class);
        if (is_array($pk)) {
            $pkValue = array();
            foreach ($pk as $pkField) {
                $pkValue[$pkField] = $object->get($pkField);
            }
        } else {
            $pkValue = $object->get($pk);
        }
        $this->created[] = array($class, $pkValue);

        return $object;
    }

    /**
     * Deletes a resource and all of its descendants (MODX does not cascade).
     *
     * @param \modResource $object
     */
    protected function deleteObjectTree($object)
    {
        foreach ((array)self::$modx->getChildIds((int)$object->get('id'), 1000) as $childId) {
            $child = self::$modx->getObject('modResource', (int)$childId);
            if ($child) {
                $child->remove();
            }
        }
        $object->remove();
    }

    /**
     * @param array $fields
     * @return \modResource
     */
    protected function createDocument(array $fields)
    {
        return $this->createObject('modDocument', array_merge(array(
            'template' => 1,
            'published' => 1,
            'hidemenu' => 0,
            'cacheable' => 1,
            'contentType' => 1,
        ), $fields));
    }

    /**
     * @param string $name
     * @param string $content
     * @return \xPDOObject
     */
    protected function createChunk($name, $content)
    {
        return $this->createObject('modChunk', array(
            'name' => $name,
            'content' => $content,
            'snippet' => 0,
            'locked' => 0,
        ));
    }

    /**
     * @param string $name
     * @param mixed $properties
     * @return mixed
     */
    protected function runSnippet($name, $properties = array())
    {
        return self::$modx->runSnippet($name, $properties);
    }
}
