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
     * A named prepareTVs list without includeTVs must auto-include
     * those TVs (#449), otherwise the fields are absent from rows.
     */
    public function testNamedPrepareTVsAutoIncludes()
    {
        $rows = $this->runSnippet('pdoResources', array(
            'parents' => 0,
            'where' => array('id' => $this->targetId),
            'prepareTVs' => 'tileImage395x',
            'return' => 'data',
        ));

        $this->assertIsArray($rows);
        $this->assertCount(1, $rows);
        $this->assertArrayHasKey('tv.tileImage395x', $rows[0]);
    }

    /**
     * Explicit prepareTVs=1/processTVs=1 without includeTVs must not
     * invent TV fields (#449/#513).
     */
    public function testExplicitPrepareOnesWithoutIncludeTVsAddsNoFields()
    {
        $rows = $this->runSnippet('pdoResources', array(
            'parents' => 0,
            'where' => array('id' => $this->targetId),
            'prepareTVs' => '1',
            'return' => 'data',
        ));

        $this->assertIsArray($rows);
        $this->assertCount(1, $rows);
        $this->assertArrayNotHasKey('tv.tileImage395x', $rows[0]);

        $rows = $this->runSnippet('pdoResources', array(
            'parents' => 0,
            'where' => array('id' => $this->targetId),
            'processTVs' => '1',
            'return' => 'data',
        ));

        $this->assertIsArray($rows);
        $this->assertCount(1, $rows);
        $this->assertArrayNotHasKey('tv.tileImage395x', $rows[0]);
    }

    /**
     * With the default (empty) prepareTVs, included TVs still reach data
     * (#513). Checked on the data, not on the showLog output: the log is
     * only appended for a manager session (#526). That the prepare pass
     * itself runs is covered by testDefaultPrepareTVsHitsPrepareListInPrepareRows.
     */
    public function testDefaultPrepareTVsValuePresentInData()
    {
        $rows = $this->runSnippet('pdoResources', array(
            'parents' => 0,
            'where' => array('id' => $this->targetId),
            'includeTVs' => 'tileImage395x',
            'return' => 'data',
        ));

        $this->assertIsArray($rows);
        $this->assertCount(1, $rows);
        $this->assertArrayHasKey('tv.tileImage395x', $rows[0]);
        $this->assertSame('TILE395_IMAGE_VALUE', $rows[0]['tv.tileImage395x']);
    }

    /**
     * The empty prepareTVs default must land in the prepare list of
     * prepareRows() itself (#513): the TV object gets fetched and
     * stored, which only happens past the prepare/process guard.
     */
    public function testDefaultPrepareTVsHitsPrepareListInPrepareRows()
    {
        $tools = new \pdotools($this->modx(), array(
            'includeTVs' => 'tileImage395x',
            'prepareTVs' => '',
            'processTVs' => '',
        ));

        $tools->prepareRows(array(array(
            'id' => $this->targetId,
            'tv.tileImage395x' => 'VAL513',
        )));

        $this->assertNotEmpty($tools->getStore('tileImage395x', 'tv'));
    }

    /**
     * Explicit prepareTVs=1/processTVs=1 without includeTVs logs the
     * notice at ERROR exactly once per process (#449/#513).
     */
    public function testExplicitPrepareOnesLogsErrorOnce()
    {
        // The once-per-process flag must not leak between tests.
        $flag = new \ReflectionProperty('pdoFetch', 'warnedPrepareTvAll');
        $flag->setAccessible(true);
        $flag->setValue(null, false);

        $logFile = MODX_CORE_PATH . 'cache/logs/error.log';
        $countWarnings = static function () use ($logFile) {
            $contents = is_file($logFile) ? (string)file_get_contents($logFile) : '';

            return array(
                substr_count($contents, 'prepareTVs/processTVs=1 without includeTVs'),
                strpos($contents, '(ERROR @') !== false,
            );
        };

        list($beforeCount) = $countWarnings();
        $this->runSnippet('pdoResources', array(
            'parents' => 0,
            'where' => array('id' => $this->targetId),
            'prepareTVs' => '1',
            'return' => 'data',
        ));
        list($afterCount, $hasError) = $countWarnings();
        $this->assertSame($beforeCount + 1, $afterCount);
        $this->assertTrue($hasError);

        // Second call (other param, same process): no new line.
        $this->runSnippet('pdoResources', array(
            'parents' => 0,
            'where' => array('id' => $this->targetId),
            'processTVs' => '1',
            'return' => 'data',
        ));
        list($finalCount) = $countWarnings();
        $this->assertSame($afterCount, $finalCount);
    }

    /**
     * includeTVList together with includeTVs must union both lists
     * instead of silently dropping the alias values (#414).
     */
    public function testIncludeTVListUnionsWithIncludeTVs()
    {
        $parent = $this->createDocument(array(
            'pagetitle' => '__test414_parent',
            'alias' => '__test414-parent',
            'parent' => 0,
        ));
        $child = $this->createDocument(array(
            'pagetitle' => '__test414_child',
            'alias' => '__test414-child',
            'parent' => (int)$parent->get('id'),
        ));
        $childId = (int)$child->get('id');
        $tvA = $this->makeTv('probe414x437a');
        $tvB = $this->makeTv('probe414x437b');
        foreach (array(array($tvA, 'VAL_A'), array($tvB, 'VAL_B')) as $pair) {
            $this->createObject('modTemplateVarResource', array(
                'contentid' => $childId,
                'tmplvarid' => $pair[0],
                'value' => $pair[1],
            ));
        }
        $this->refreshModx();

        $rows = $this->runSnippet('pdoResources', array(
            'parents' => (int)$parent->get('id'),
            'includeTVs' => 'probe414x437a',
            'includeTVList' => 'probe414x437b',
            'return' => 'data',
        ));

        $this->assertIsArray($rows);
        $this->assertCount(1, $rows);
        $this->assertSame('VAL_A', $rows[0]['tv.probe414x437a']);
        $this->assertSame('VAL_B', $rows[0]['tv.probe414x437b']);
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
        // A top value that is not an ancestor id means steps, also with
        // ultimate (#439): top=1 climbs exactly one level.
        $this->assertSame('__test438_mid', (string)$this->runSnippet('pdoField', array(
            'id' => $leafId,
            'field' => 'pagetitle',
            'ultimate' => 1,
            'top' => 1,
        )));
        // Without ultimate the own field is returned.
        $this->assertSame('__test438_leaf', (string)$this->runSnippet('pdoField', array(
            'id' => $leafId,
            'field' => 'pagetitle',
        )));
    }
}
