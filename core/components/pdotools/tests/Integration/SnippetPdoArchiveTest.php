<?php

namespace ModxPro\PdoTools\Tests\Integration;

class SnippetPdoArchiveTest extends ModxTestCase
{
    /**
     * By default the content column is excluded from data-like results
     * even with useWeblinkUrl on (#444); includeContent=1 brings it back
     * regardless of useWeblinkUrl.
     */
    public function testIncludeContentHonoursExplicitSetting()
    {
        $parent = $this->createDocument(array(
            'pagetitle' => '__test444_parent',
            'alias' => '__test444-parent',
            'parent' => 0,
        ));
        $this->createDocument(array(
            'pagetitle' => '__test444_child',
            'alias' => '__test444-child',
            'parent' => (int)$parent->get('id'),
            'content' => 'CONTENT444TEXT',
        ));
        $this->refreshModx();

        $base = array(
            'parents' => (int)$parent->get('id'),
            'tpl' => '@INLINE [[+pagetitle]]::[[+content]];',
            'cache' => 0,
        );

        $without = (string)$this->runSnippet('pdoArchive', $base);
        $this->assertStringNotContainsString('CONTENT444TEXT', $without);

        $with = (string)$this->runSnippet('pdoArchive', array_merge($base, array(
            'includeContent' => 1,
            'useWeblinkUrl' => 0,
        )));
        $this->assertStringContainsString('CONTENT444TEXT', $with);
    }

    /**
     * Direct include (no modSnippet $this) must classify additional
     * placeholders using pdoArchive's own property list (#416):
     * archive-only props (dateFormat) stay literals in tplYear, while
     * genuinely custom props become placeholders.
     */
    public function testDirectIncludeUsesArchivePropertiesFallback()
    {
        $parent = $this->createDocument(array(
            'pagetitle' => '__test416_parent',
            'alias' => '__test416-parent',
            'parent' => 0,
        ));
        $this->createDocument(array(
            'pagetitle' => '__test416_child',
            'alias' => '__test416-child',
            'parent' => (int)$parent->get('id'),
        ));
        $this->refreshModx();

        $modx = $this->modx();
        $scriptProperties = array(
            'parents' => (string)$parent->get('id'),
            'dateFormat' => 'H:i',
            'archiveCustom416' => 'MARK416',
            'tplYear' => '@INLINE YM[[+archiveCustom416]]/[[+dateFormat]]',
            'tplWrapper' => '@INLINE [[+output]]',
        );
        $snippetFile = MODX_CORE_PATH . 'components/pdotools/elements/snippets/snippet.pdoarchive.php';
        $output = include $snippetFile;

        $this->assertIsString($output);
        // Custom property resolved through additionalPlaceholders...
        $this->assertStringContainsString('YM', $output);
        $this->assertStringContainsString('MARK416', $output);
        // ...while the archive-native dateFormat stays a literal
        // placeholder instead of being substituted with its value.
        $this->assertStringContainsString('[[+dateFormat]]', $output);
    }

    /**
     * A standalone call with &totalVar must set that placeholder (#442):
     * the snippet enables setTotal internally unless opted out.
     */
    public function testTotalVarSetInStandaloneCall()
    {
        $parent = $this->createDocument(array(
            'pagetitle' => '__test442_parent',
            'alias' => '__test442-parent',
            'parent' => 0,
        ));
        foreach (array('2024-01-15 10:00:00', '2023-06-20 10:00:00') as $index => $createdon) {
            $this->createDocument(array(
                'pagetitle' => '__test442_child' . $index,
                'alias' => '__test442-child' . $index,
                'parent' => (int)$parent->get('id'),
                'createdon' => $createdon,
            ));
        }
        $this->refreshModx();

        $this->runSnippet('pdoArchive', array(
            'parents' => (int)$parent->get('id'),
            'totalVar' => 'archiveTotal442',
            'cache' => 0,
        ));
        $this->assertSame('2', (string)$this->modx()->getPlaceholder('archiveTotal442'));

        // With a limit the total still counts every archive item.
        $this->modx()->setPlaceholder('archiveTotal442', '');
        $this->runSnippet('pdoArchive', array(
            'parents' => (int)$parent->get('id'),
            'totalVar' => 'archiveTotal442',
            'limit' => 1,
            'cache' => 0,
        ));
        $this->assertSame('2', (string)$this->modx()->getPlaceholder('archiveTotal442'));

        // Explicit opt-out keeps the placeholder unset.
        $this->modx()->setPlaceholder('archiveTotal442', '');
        $this->runSnippet('pdoArchive', array(
            'parents' => (int)$parent->get('id'),
            'totalVar' => 'archiveTotal442',
            'setTotal' => 0,
            'cache' => 0,
        ));
        $this->assertSame('', (string)$this->modx()->getPlaceholder('archiveTotal442'));
    }
}
