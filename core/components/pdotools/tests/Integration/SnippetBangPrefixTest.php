<?php

namespace ModxPro\PdoTools\Tests\Integration;

class SnippetBangPrefixTest extends ModxTestCase
{
    /**
     * @var int
     */
    protected $previousLogLevel = 1;

    protected function setUp(): void
    {
        parent::setUp();

        // The once-per-process warning flag must not leak between tests.
        $flag = new \ReflectionProperty('pdotools', 'warnedBangPrefix');
        $flag->setAccessible(true);
        $flag->setValue(null, false);

        // The bang-prefix notice is WARN level (not written to error.log
        // at the default level); raise the threshold to observe it.
        $this->previousLogLevel = $this->modx()->getLogLevel();
        $this->modx()->setLogLevel(\xPDO::LOG_LEVEL_WARN);
    }

    protected function tearDown(): void
    {
        $this->modx()->setLogLevel($this->previousLogLevel);
        parent::tearDown();
    }

    /**
     * @return int number of bang-prefix warnings currently in error.log
     */
    protected function warningCount()
    {
        $logFile = MODX_CORE_PATH . 'cache/logs/error.log';
        $contents = is_file($logFile) ? (string)file_get_contents($logFile) : '';

        return substr_count($contents, 'does not defer execution');
    }

    /**
     * A '!' prefix must warn (once per process) that it does not defer
     * execution to the uncacheable pass (#402), including via the
     * Fenom snippet modifier syntax from the issue.
     */
    public function testBangPrefixLogsWarningOnce()
    {
        $this->createObject('modSnippet', array(
            'name' => '__test402counter',
            'content' => "return 'CNT402';",
        ));

        $tools = new \pdotools($this->modx(), array('useFenom' => true));

        // Plain call: works, no warning.
        $warnings = $this->warningCount();
        $this->assertSame('CNT402', $tools->runSnippet('__test402counter'));
        $this->assertSame($warnings, $this->warningCount());

        // Fenom syntax from the issue: works, warns exactly once.
        $this->assertSame(
            'CNT402',
            $tools->getChunk('@INLINE {\'!__test402counter\' | snippet}')
        );
        $this->assertSame($warnings + 1, $this->warningCount());

        // Second bang call, even on a fresh instance: no new warning
        // (the flag is per-process, not per-instance).
        $otherTools = new \pdotools($this->modx(), array('useFenom' => true));
        $this->assertSame(
            'CNT402',
            $otherTools->getChunk('@INLINE {\'!__test402counter\' | snippet}')
        );
        $this->assertSame($warnings + 1, $this->warningCount());
    }
}
