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
