<?php

namespace ModxPro\PdoTools\Tests\Integration;

class SnippetPdoPageTest extends ModxTestCase
{
    /**
     * @var int
     */
    protected $parentId;

    protected function setUp(): void
    {
        parent::setUp();

        try {
            $parent = $this->createDocument(array(
                'pagetitle' => '__test_pdoPage_parent',
                'alias' => '__test-pdopage',
                'parent' => 0,
            ));
            $this->parentId = (int)$parent->get('id');
            foreach (array('PageItem1', 'PageItem2', 'PageItem3') as $index => $title) {
                $this->createDocument(array(
                    'pagetitle' => $title,
                    'alias' => '__test-pdopage-' . strtolower($title),
                    'parent' => $this->parentId,
                    'menuindex' => $index + 1,
                ));
            }
        } catch (\Throwable $e) {
            // PHPUnit does not call tearDown() after a failed setUp().
            $this->cleanupCreated();
            throw $e;
        }
    }

    /**
     * Runs the ajax runner subprocess and returns its decoded JSON.
     *
     * @param int $page
     * @param string $ajaxMode
     * @param string $separator
     * @param string|int $showLog '__DEFAULT__' omits the property; a numeric value also enables the simulated manager session in the runner
     * @return array
     */
    protected function runAjax($page, $ajaxMode, $separator = '<hr>', $showLog = '__DEFAULT__')
    {
        $base = getenv('MODX_TEST_BASE');
        $runner = __DIR__ . '/ajax-pdopage-runner.php';
        $command = sprintf(
            'MODX_TEST_BASE=%s %s %s %d %d %s %s %s 2>&1',
            escapeshellarg(rtrim((string)$base, '/') . '/'),
            escapeshellarg(PHP_BINARY),
            escapeshellarg($runner),
            $this->parentId,
            $page,
            escapeshellarg($ajaxMode),
            escapeshellarg($separator),
            escapeshellarg((string)$showLog)
        );
        $output = array();
        $exitCode = 0;
        exec($command, $output, $exitCode);
        $this->assertSame(0, $exitCode, 'Ajax runner failed: ' . implode("\n", $output));

        $json = trim(implode("\n", $output));
        $start = strpos($json, '{');
        if ($start !== false) {
            $json = substr($json, $start);
        }
        $data = json_decode($json, true);
        $this->assertIsArray($data, 'Ajax runner did not return JSON: ' . $json);
        $this->assertArrayHasKey('output', $data);

        return $data;
    }

    /**
     * In append modes the JS appends the ajax output to the previous
     * page, so page 2 output must start with the separator (#354).
     */
    public function testAjaxButtonOutputStartsWithSeparator()
    {
        $data = $this->runAjax(2, 'button');
        $this->assertSame('<hr>PageItem3', $data['output']);
    }

    /**
     * In default (replace) mode no leading separator must be added.
     */
    public function testAjaxDefaultOutputHasNoLeadingSeparator()
    {
        $data = $this->runAjax(2, 'default');
        $this->assertSame('PageItem3', $data['output']);
    }

    /**
     * Page 1 appended by the client must not gain a leading separator.
     */
    public function testAjaxButtonFirstPageHasNoLeadingSeparator()
    {
        $data = $this->runAjax(1, 'button');
        $this->assertSame('PageItem1<hr>PageItem2', $data['output']);
    }

    /**
     * With showLog on a manager session the debug timings must not leak
     * into the ajax JSON output (#424) — neither pdoPage's own log nor
     * the element snippet's (pdoResources) log.
     */
    public function testAjaxShowLogDoesNotLeakIntoOutput()
    {
        $data = $this->runAjax(2, 'button', '<hr>', 1);
        $this->assertStringNotContainsString('pdoPageLog', $data['output']);
        $this->assertStringNotContainsString('pdoResourcesLog', $data['output']);
        $this->assertStringContainsString('PageItem3', $data['output']);
    }

    /**
     * Scroll mode appends exactly like button mode.
     */
    public function testAjaxScrollOutputStartsWithSeparator()
    {
        $data = $this->runAjax(2, 'scroll');
        $this->assertSame('<hr>PageItem3', $data['output']);
    }

    /**
     * Without an explicit outputSeparator the config default ("\n")
     * is used as the boundary separator.
     */
    public function testAjaxButtonDefaultSeparatorFallback()
    {
        $data = $this->runAjax(2, 'button', '__DEFAULT__');
        $this->assertSame("\nPageItem3", $data['output']);
    }
}
