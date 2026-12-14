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

    /**
     * checkPermissions must use the class primary key, not a hardcoded
     * 'id' field (#448): modNamespace has PK 'name'.
     */
    public function testCheckPermissionsWithNonIdPrimaryKey()
    {
        $this->createObject('modNamespace', array('name' => '__test448_ns'));

        $output = $this->runSnippet('pdoResources', array(
            'class' => 'modNamespace',
            'where' => array('name' => '__test448_ns'),
            'checkPermissions' => 'load',
            'tpl' => '@INLINE [[+name]]',
        ));

        $this->assertSame('__test448_ns', $output);
    }

    /**
     * An absolute elementsPath outside MODX_BASE_PATH must be honoured
     * by @FILE loading (#313), like the Fenom file: provider does.
     */
    public function testFileOutsideBasePathLoads()
    {
        $base = rtrim(sys_get_temp_dir(), '/') . '/pdotools313_' . uniqid();
        $dir = $base . '/elements';
        mkdir($dir, 0755, true);
        $file = $dir . '/__test313.tpl';
        $secret = $base . '/__test313_secret.tpl';
        file_put_contents($file, 'X[[+v]]Y');
        file_put_contents($secret, 'SECRET313');
        try {
            // Absolute elementsPath outside the base path loads (#313).
            $tools = new \pdotools($this->modx(), array('elementsPath' => $dir));
            $this->assertSame('X313Y', $tools->parseChunk('@FILE __test313.tpl', array('v' => '313')));
            // ".." in the configured elementsPath is resolved.
            $tools = new \pdotools($this->modx(), array('elementsPath' => $base . '/sub/../elements'));
            $this->assertSame('X313Y', $tools->parseChunk('@FILE __test313.tpl', array('v' => '313')));
            // ".." in the per-call tpl suffix stays confined: the file
            // one level above the elements directory is not read.
            $result = $tools->parseChunk('@FILE ../__test313_secret.tpl', array('v' => '313'));
            $this->assertStringNotContainsString('SECRET313', $result);
        } finally {
            unlink($file);
            unlink($secret);
            rmdir($dir);
            rmdir($base);
        }
    }

    /**
     * FastField tags must render falsy field values (0, '0') instead of
     * dropping them (#450).
     */
    public function testFastFieldRendersZeroValues()
    {
        $doc = $this->createDocument(array(
            'pagetitle' => '0',
            'alias' => '__test450-zero',
            'parent' => 0,
            'menuindex' => 0,
        ));
        $this->refreshModx();

        $parser = new \pdoParser($this->modx());
        $content = '<[[#' . (int)$doc->get('id') . '.pagetitle]]><[[#' . (int)$doc->get('id') . '.menuindex]]>';
        $parser->processElementTags('', $content, false, false, '[[', ']]', array(), 3);

        $this->assertSame('<0><0>', $content);
    }

    /**
     * A boolean-false field must render empty, not leave the raw tag, when
     * processElementTags runs without removeUnprocessed (#527).
     */
    public function testFastFieldBooleanFalseWithoutRemoveUnprocessed()
    {
        $doc = $this->createDocument(array(
            'pagetitle' => '__test527_doc',
            'alias' => '__test527-doc',
            'parent' => 0,
            'published' => 0,
        ));
        $this->refreshModx();

        // Precondition: this driver must surface published=0 as boolean
        // false, otherwise the assertion below cannot tell fix from no-op.
        $this->assertFalse($this->modx()->getObject('modResource', (int)$doc->get('id'))->get('published'));

        $parser = new \pdoParser($this->modx());
        $content = '<[[#' . (int)$doc->get('id') . '.published]]>';
        $parser->processElementTags('', $content, false, false, '[[', ']]', array(), 3);

        $this->assertSame('<>', $content);
    }

    /**
     * &return is matched case-insensitively (#414): DATA must behave
     * exactly like data in the snippet gate, not fall back to chunks.
     */
    public function testReturnUppercaseData()
    {
        $parent = $this->createDocument(array(
            'pagetitle' => '__test414_parent',
            'alias' => '__test414-parent',
            'parent' => 0,
        ));
        $this->createDocument(array(
            'pagetitle' => '__test414_child',
            'alias' => '__test414-child',
            'parent' => (int)$parent->get('id'),
        ));
        $this->refreshModx();

        $data = $this->runSnippet('pdoResources', array(
            'parents' => (int)$parent->get('id'),
            'return' => 'DATA',
        ));
        $this->assertIsArray($data);
        $this->assertCount(1, $data);

        $tpl = (string)$this->runSnippet('pdoResources', array(
            'parents' => (int)$parent->get('id'),
            'return' => 'tpl',
            'tpl' => '@INLINE [[+pagetitle]]',
        ));
        $this->assertSame('__test414_child', $tpl);
    }

    /**
     * Content '0' is a valid chunk body (#447): parseChunk must return
     * it instead of the properties dump used for empty/missing chunks.
     */
    public function testParseChunkZeroContent()
    {
        $this->createChunk('__test447_zero', '0');
        $tools = new \pdotools($this->modx(), array());

        $this->assertSame('0', $tools->parseChunk('@INLINE 0', array('x' => 1)));
        $this->assertSame('0', $tools->parseChunk('__test447_zero', array('x' => 1)));
        // Genuinely empty content still dumps the properties (escaped).
        $this->assertStringContainsString('&#91;x&#93;', $tools->parseChunk('@INLINE ', array('x' => 1)));

        $file = MODX_CORE_PATH . 'elements/chunks/__test447_zero.tpl';
        $createdDir = false;
        if (!is_dir(dirname($file))) {
            $createdDir = mkdir(dirname($file), 0777, true);
        }
        file_put_contents($file, '0');
        try {
            $this->assertSame('0', $tools->parseChunk('@FILE chunks/__test447_zero.tpl', array('x' => 1)));
            $this->assertSame('0', $tools->getChunk('@FILE chunks/__test447_zero.tpl'));
        } finally {
            unlink($file);
            if ($createdDir) {
                rmdir(dirname($file));
            }
        }
    }

    /**
     * In data mode toPlaceholder must receive the rows array instead of
     * the snippet returning it directly (#431).
     */
    public function testDataToPlaceholder()
    {
        $parent = $this->createDocument(array(
            'pagetitle' => '__test431_parent',
            'alias' => '__test431-parent',
            'parent' => 0,
        ));
        $this->createDocument(array(
            'pagetitle' => '__test431_child',
            'alias' => '__test431-child',
            'parent' => (int)$parent->get('id'),
        ));
        $this->refreshModx();

        $returned = $this->runSnippet('pdoResources', array(
            'parents' => (int)$parent->get('id'),
            'return' => 'data',
            'toPlaceholder' => 'resourcesData431',
        ));

        $this->assertEmpty($returned);
        $rows = $this->modx()->getPlaceholder('resourcesData431');
        $this->assertIsArray($rows);
        $this->assertCount(1, $rows);
        $this->assertSame('__test431_child', $rows[0]['pagetitle']);
    }

    /**
     * A select without the primary key must not raise notices: pdoFetch
     * injects the PK so the row is still permission-checked (#515).
     */
    public function testCheckPermissionsWithoutPkInSelect()
    {
        $parent = $this->createDocument(array(
            'pagetitle' => '__test448_parent',
            'alias' => '__test448-parent',
            'parent' => 0,
        ));
        $this->createDocument(array(
            'pagetitle' => '__test448_child',
            'alias' => '__test448-child',
            'parent' => (int)$parent->get('id'),
        ));
        $this->refreshModx();

        $output = $this->runSnippet('pdoResources', array(
            'parents' => (int)$parent->get('id'),
            'select' => 'pagetitle',
            'checkPermissions' => 'load',
            'tpl' => '@INLINE [[+pagetitle]]',
        ));

        $this->assertSame('__test448_child', $output);
    }

    /**
     * DISTINCT with a function must not be qualified as a column (#516).
     */
    public function testDistinctWithFunctionIsNotQualified()
    {
        $sql = (string)$this->runSnippet('pdoResources', array(
            'parents' => 0,
            'select' => 'DISTINCT COUNT(*) AS cnt',
            'return' => 'sql',
        ));
        $this->assertStringContainsString('DISTINCT COUNT(*)', $sql);
        $this->assertStringNotContainsString('modResource.COUNT(*)', $sql);

        // A space before the parenthesis is still a function call.
        $sql = (string)$this->runSnippet('pdoResources', array(
            'parents' => 0,
            'select' => 'DISTINCT COUNT (*) AS cnt',
            'return' => 'sql',
        ));
        $this->assertStringNotContainsString('modResource.COUNT', $sql);

        // Any function name is left alone, not just COUNT.
        $sql = (string)$this->runSnippet('pdoResources', array(
            'parents' => 0,
            'select' => 'DISTINCT UPPER(pagetitle) AS u',
            'return' => 'sql',
        ));
        $this->assertStringNotContainsString('modResource.UPPER', $sql);

        // The original DISTINCT spelling is preserved and fields still qualify.
        $sql = (string)$this->runSnippet('pdoResources', array(
            'parents' => 0,
            'select' => 'distinct pagetitle',
            'return' => 'sql',
        ));
        $this->assertStringContainsString('distinct modResource.pagetitle', $sql);
    }

    public function testCheckPermissionsInjectsCompositePk()
    {
        $user = $this->createObject('modUser', array(
            'username' => '__test515_user',
            'password' => '__test515_pass',
            'active' => 1,
        ));
        $this->createObject('modUserSetting', array(
            'user' => (int)$user->get('id'),
            'key' => '__test515_key',
            'value' => 'v',
            'namespace' => 'pdotools',
        ));
        $this->refreshModx();

        $rows = $this->runSnippet('pdoResources', array(
            'class' => 'modUserSetting',
            'where' => array('modUserSetting.user' => (int)$user->get('id')),
            'select' => 'key',
            'checkPermissions' => 'load',
            'sortby' => 'modUserSetting.key',
            'sortdir' => 'ASC',
            'return' => 'data',
        ));

        $this->assertIsArray($rows);
        $this->assertNotEmpty($rows);
        $this->assertArrayHasKey('user', $rows[0]);
        $this->assertArrayHasKey('key', $rows[0]);
    }

    public function testCheckPermissionsDoesNotCountJoinedColumnAsPk()
    {
        $user = $this->modx()->getObject('modUser', array('username' => 'admin'));
        $userId = $user ? (int)$user->get('id') : 1;
        $rows = $this->runSnippet('pdoResources', array(
            'class' => 'modUserProfile',
            'where' => array('modUserProfile.internalKey' => $userId),
            'innerJoin' => array(
                'modUser' => array(
                    'alias' => 'User',
                    'on' => 'User.id = modUserProfile.internalKey',
                ),
            ),
            'select' => array('modUserProfile' => 'internalKey,User.id'),
            'checkPermissions' => 'load',
            'sortby' => 'modUserProfile.internalKey',
            'sortdir' => 'ASC',
            'return' => 'data',
        ));

        $this->assertIsArray($rows);
        $this->assertNotEmpty($rows);
        $this->assertArrayHasKey('id', $rows[0]);
    }

    public function testCheckPermissionsAggregateSelectFailsClosed()
    {
        $rows = $this->runSnippet('pdoResources', array(
            'class' => 'modResource',
            'where' => array('id' => (int)$this->modx()->resource->get('id')),
            'select' => 'COUNT(*) AS cnt',
            'checkPermissions' => 'load',
            'return' => 'data',
        ));

        $this->assertSame(array(), $rows);
    }

    public function testCheckPermissionsDropsRowsWithoutPkAndReindexes()
    {
        $tools = new \pdotools($this->modx(), array(
            'class' => 'modResource',
            'checkPermissions' => 'load',
        ));
        $rows = $tools->checkPermissions(array(
            0 => array('pagetitle' => 'no-pk'),
            1 => array('id' => (int)$this->modx()->getOption('site_start', null, 1), 'pagetitle' => 'with-pk'),
        ));

        $this->assertCount(1, $rows);
        $this->assertArrayHasKey(0, $rows);
        $this->assertArrayNotHasKey(1, $rows);
        $this->assertStringStartsWith('[', json_encode($rows));
    }
}
