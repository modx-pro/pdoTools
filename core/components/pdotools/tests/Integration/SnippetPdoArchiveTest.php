<?php

namespace ModxPro\PdoTools\Tests\Integration;

class SnippetPdoArchiveTest extends ModxTestCase
{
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
}
