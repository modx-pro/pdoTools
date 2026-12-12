<?php

namespace ModxPro\PdoTools\Tests;

use PHPUnit\Framework\TestCase as PhpUnitTestCase;
use ReflectionClass;
use ReflectionProperty;

abstract class TestCase extends PhpUnitTestCase
{
    /**
     * @param object $object
     */
    protected function setProperty($object, $name, $value)
    {
        $property = null;
        $class = new ReflectionClass($object);
        while ($class) {
            if ($class->hasProperty($name)) {
                $property = $class->getProperty($name);
                break;
            }
            $class = $class->getParentClass();
        }
        if ($property === null) {
            $this->fail('Property ' . $name . ' not found on ' . get_class($object));
        }
        $property->setAccessible(true);
        $property->setValue($object, $value);
    }

    /**
     * Legacy pdoTools without constructor; only config/modx are wired,
     * which is enough for the pure index/config helpers under test.
     *
     * @param array $config
     * @return \pdoTools
     */
    protected function makePdoTools(array $config = array())
    {
        $tools = (new ReflectionClass('pdoTools'))->newInstanceWithoutConstructor();
        $tools->config = array_merge(array('offset' => 0), $config);
        $tools->modx = new \modX();

        return $tools;
    }

    /**
     * @param array $config
     * @param \xPDOQuery $query
     * @param string $pk
     * @param mixed $modx
     * @return \pdoFetch
     */
    protected function makePdoFetch(array $config, $query, $pk = 'id', $modx = null)
    {
        $fetch = (new ReflectionClass('pdoFetch'))->newInstanceWithoutConstructor();
        $fetch->config = array_merge(array(
            'class' => 'modResource',
            'sortby' => '',
            'sortdir' => 'DESC',
            'sortbyTV' => '',
            'sortbyTVType' => '',
            'tvsJoin' => array(),
            'offset' => 0,
            'select' => '',
        ), $config);
        $fetch->modx = $modx !== null ? $modx : new \modX();
        $this->setProperty($fetch, 'query', $query);
        $this->setProperty($fetch, 'pk', $pk);

        return $fetch;
    }

    /**
     * @param \pdoTools $pdoTools
     * @param int[] $parentTreeIds ids of hereId and its ancestors
     * @return \pdoMenu
     */
    protected function makePdoMenu($pdoTools, array $parentTreeIds = array())
    {
        $menu = (new ReflectionClass('pdoMenu'))->newInstanceWithoutConstructor();
        $menu->pdoTools = $pdoTools;
        $menu->modx = $pdoTools->modx;
        $parentTree = array();
        foreach ($parentTreeIds as $id) {
            $parentTree[$id] = true;
        }
        $this->setProperty($menu, 'parentTree', $parentTree);

        return $menu;
    }

    /**
     * @param bool $withJoins
     * @return \xPDOQuery
     */
    protected function makeQuery($withJoins = false)
    {
        if (!class_exists('xPDOQuery', false) && defined('MODX_CORE_PATH')) {
            $baseQueryFile = MODX_CORE_PATH . 'xpdo/om/xpdoquery.class.php';
            if (is_file($baseQueryFile)) {
                require_once $baseQueryFile;
            }
        }
        // The real xPDOQuery constructor needs a live xPDO instance and
        // the base class is abstract (driver subclasses are concrete);
        // addSort() only touches the public $query array and the static
        // isValidClause() probed via reflection.
        $queryClass = 'xPDOQuery';
        $reflection = new ReflectionClass($queryClass);
        if ($reflection->isAbstract() && defined('MODX_CORE_PATH')) {
            $driverFile = MODX_CORE_PATH . 'xpdo/om/mysql/xpdoquery.class.php';
            if (is_file($driverFile)) {
                require_once $driverFile;
                $queryClass = 'xPDOQuery_mysql';
                $reflection = new ReflectionClass($queryClass);
            }
        }
        $query = $reflection->newInstanceWithoutConstructor();
        $query->query = array(
            'sortby' => array(),
            'from' => array(),
            'columns' => array(),
        );
        if ($withJoins) {
            $query->query['from']['joins'] = array(array('class' => 'modUser'));
        }

        return $query;
    }

    /**
     * @param \xPDOQuery $query
     * @return string[]
     */
    protected function sortedColumns($query)
    {
        $columns = array();
        foreach ($query->query['sortby'] as $sort) {
            $columns[] = $sort['column'];
        }

        return $columns;
    }
}
