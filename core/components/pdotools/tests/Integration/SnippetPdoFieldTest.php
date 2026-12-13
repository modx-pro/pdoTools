<?php

namespace ModxPro\PdoTools\Tests\Integration;

class SnippetPdoFieldTest extends ModxTestCase
{
    /**
     * @var int
     */
    protected $targetId;

    protected function setUp(): void
    {
        parent::setUp();

        try {
            $target = $this->createDocument(array(
                'pagetitle' => 'Stand395Target',
                'alias' => '__test-395-target',
                'parent' => 0,
            ));
            $this->targetId = (int)$target->get('id');

            $this->setTvValue($this->makeTv('tileImage395x'), 'TILE395_IMAGE_VALUE');
            $this->setTvValue($this->makeTv('stand395lowerx'), 'LOWER395_VALUE');
        } catch (\Throwable $e) {
            // PHPUnit does not call tearDown() after a failed setUp().
            $this->cleanupCreated();
            throw $e;
        }
    }

    /**
     * @param string $name
     * @return int TV id
     */
    protected function makeTv($name)
    {
        $tv = $this->createObject('modTemplateVar', array(
            'name' => $name,
            'type' => 'textfield',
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
     * @param int $tvId
     * @param string $value
     */
    protected function setTvValue($tvId, $value)
    {
        $this->createObject('modTemplateVarResource', array(
            'contentid' => $this->targetId,
            'tmplvarid' => $tvId,
            'value' => $value,
        ));
    }

    /**
     * @param array $properties
     * @return string
     */
    protected function fetchField(array $properties)
    {
        return (string)$this->runSnippet('pdoField', array_merge(array('id' => $this->targetId), $properties));
    }

    public function testMixedCaseTvLookup()
    {
        $this->assertSame('TILE395_IMAGE_VALUE', $this->fetchField(array('field' => 'tileImage395x')));
        $this->assertSame('TILE395_IMAGE_VALUE', $this->fetchField(array('field' => 'tileimage395x')));
        $this->assertSame('TILE395_IMAGE_VALUE', $this->fetchField(array('field' => 'TILEIMAGE395X')));
        $this->assertSame('LOWER395_VALUE', $this->fetchField(array('field' => 'stand395lowerx')));
        $this->assertSame('Stand395Target', $this->fetchField(array('field' => 'PAGETITLE')));
        $this->assertSame(
            'TILE395_IMAGE_VALUE',
            $this->fetchField(array('field' => 'missingTv395', 'default' => 'tileImage395x'))
        );
        $this->assertSame(
            'N/A',
            $this->fetchField(array('field' => 'missingTv395', 'output' => 'N/A'))
        );
    }

    /**
     * On a case-sensitive (_bin) collation the snippet must resolve the
     * actual TV name instead of lowercasing the requested field (#395):
     * every case spelling of a mixed-case TV name returns its value.
     */
    public function testMixedCaseTvLookupOnBinaryCollation()
    {
        $modx = $this->modx();
        $table = $modx->getOption('table_prefix', null, 'modx_') . 'site_tmplvars';
        $stmt = $modx->query(
            'SELECT COLUMN_TYPE, COLLATION_NAME FROM INFORMATION_SCHEMA.COLUMNS'
            . ' WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ' . $modx->quote($table)
            . " AND COLUMN_NAME = 'name'"
        );
        $column = $stmt ? $stmt->fetch(\PDO::FETCH_ASSOC) : null;
        $this->assertNotEmpty($column, 'Cannot read modTemplateVar.name column definition');

        $type = $column['COLUMN_TYPE'];
        $originalCollation = $column['COLLATION_NAME'];
        try {
            $this->assertNotFalse(
                $modx->query("ALTER TABLE `{$table}` MODIFY `name` {$type} COLLATE utf8mb4_bin"),
                'Failed to switch name column to utf8mb4_bin'
            );

            $this->assertSame('TILE395_IMAGE_VALUE', $this->fetchField(array('field' => 'tileImage395x')));
            $this->assertSame('TILE395_IMAGE_VALUE', $this->fetchField(array('field' => 'tileimage395x')));
            $this->assertSame('TILE395_IMAGE_VALUE', $this->fetchField(array('field' => 'TILEIMAGE395X')));
            $this->assertSame('LOWER395_VALUE', $this->fetchField(array('field' => 'stand395lowerx')));
        } finally {
            $modx->query("ALTER TABLE `{$table}` MODIFY `name` {$type} COLLATE {$originalCollation}");
        }

        $stmt = $modx->query(
            'SELECT COLLATION_NAME FROM INFORMATION_SCHEMA.COLUMNS'
            . ' WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ' . $modx->quote($table)
            . " AND COLUMN_NAME = 'name'"
        );
        $this->assertSame(
            $originalCollation,
            $stmt ? $stmt->fetchColumn() : null,
            'Name column collation was not restored'
        );
    }

    /**
     * &ultimate without &top/&topLevel must climb to the root ancestor
     * instead of being silently ignored (#438).
     */
    public function testUltimateWithoutTopClimbsToRoot()
    {
        $root = $this->createDocument(array(
            'pagetitle' => '__test438_root',
            'alias' => '__test438-root',
            'parent' => 0,
        ));
        $mid = $this->createDocument(array(
            'pagetitle' => '__test438_mid',
            'alias' => '__test438-mid',
            'parent' => (int)$root->get('id'),
        ));
        $leaf = $this->createDocument(array(
            'pagetitle' => '__test438_leaf',
            'alias' => '__test438-leaf',
            'parent' => (int)$mid->get('id'),
        ));
        $this->refreshModx();

        $leafId = (int)$leaf->get('id');
        $this->assertSame('__test438_root', (string)$this->runSnippet('pdoField', array(
            'id' => $leafId,
            'field' => 'pagetitle',
            'ultimate' => 1,
        )));
        // With an explicit top ancestor, ultimate stops at its child.
        $this->assertSame('__test438_mid', (string)$this->runSnippet('pdoField', array(
            'id' => $leafId,
            'field' => 'pagetitle',
            'ultimate' => 1,
            'top' => (int)$root->get('id'),
        )));
        // Without ultimate the own field is returned.
        $this->assertSame('__test438_leaf', (string)$this->runSnippet('pdoField', array(
            'id' => $leafId,
            'field' => 'pagetitle',
        )));
    }
}
