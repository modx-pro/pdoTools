<?php

namespace ModxPro\PdoTools\Tests\Unit;

use Fenom\Provider;
use PHPUnit\Framework\TestCase;
use RuntimeException;

/**
 * Security backport regression tests for the vendored Fenom 2.12.1 (#511):
 * CVE-2021-46433 / GHSA-674v-3g2w-84gx comment breakout in compiled
 * templates and the Provider sibling-directory containment bypass.
 * Upstream fixes: fenom 3.1.1 (requires PHP 8.2).
 */
class FenomSecurityTest extends TestCase
{
    /** @var string */
    private $baseDir;
    /** @var string */
    private $templatesDir;
    /** @var string */
    private $evilDir;

    protected function setUp(): void
    {
        parent::setUp();
        $this->baseDir = sys_get_temp_dir() . '/pdotools-fenom-sec-' . str_replace('.', '', uniqid('', true));
        $this->templatesDir = $this->baseDir . '/templates';
        // Sibling whose name shares the templates/ prefix: the pre-backport
        // check compared paths without a trailing separator, so this passed.
        $this->evilDir = $this->baseDir . '/templates_evil';
        mkdir($this->templatesDir, 0777, true);
        mkdir($this->evilDir, 0777, true);
        file_put_contents($this->templatesDir . '/ok.tpl', 'OK {$x}');
        file_put_contents($this->evilDir . '/secret.tpl', 'SECRET');
    }

    protected function tearDown(): void
    {
        $this->removeDir($this->baseDir);
        parent::tearDown();
    }

    private function removeDir($dir)
    {
        if (!is_dir($dir)) {
            return;
        }
        $iterator = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::CHILD_FIRST
        );
        foreach ($iterator as $file) {
            if ($file->isLink() || $file->isFile()) {
                unlink($file->getPathname());
            } else {
                rmdir($file->getPathname());
            }
        }
        rmdir($dir);
    }

    private function makeFenom()
    {
        return new \Fenom(new Provider($this->templatesDir));
    }

    public function testCommentSafeEscapesTemplateName()
    {
        $code = $this->makeFenom()
            ->compileCode('{$x}', 'x */ echo "PWNED"; /*')
            ->getTemplateCode();

        // Header comment and per-tag comment must carry the escaped form.
        $this->assertStringContainsString("template 'x * / echo", $code);
        $this->assertStringContainsString('/* x * / echo', $code);
        $this->assertStringNotContainsString("template 'x */ echo", $code);
        $this->assertStringNotContainsString('/* x */ echo', $code);
    }

    public function testCommentSafeEscapesTagSource()
    {
        $code = $this->makeFenom()
            ->compileCode('{$x|truncate:"*/ echo PWN2 /*"}', 'plain')
            ->getTemplateCode();

        $this->assertStringContainsString('* / echo PWN2', $code);
        $this->assertStringNotContainsString(': {$x|truncate:"*/ echo', $code);
    }

    public function testCommentSafeDirect()
    {
        $this->assertSame('a * / b', \Fenom\Template::commentSafe('a */ b'));
        $this->assertSame('plain', \Fenom\Template::commentSafe('plain'));
    }

    public function testProviderBlocksSiblingDirectory()
    {
        $provider = new Provider($this->templatesDir);

        $this->assertFalse($provider->templateExists('../templates_evil/secret.tpl'));

        $time = null;
        try {
            $provider->getSource('../templates_evil/secret.tpl', $time);
            $this->fail('getSource() must reject a path outside the template directory');
        } catch (RuntimeException $e) {
            $this->assertStringContainsString('not found', $e->getMessage());
        }

        $secretTime = filemtime($this->evilDir . '/secret.tpl');
        $this->assertFalse($provider->verify(array('../templates_evil/secret.tpl' => $secretTime)));
    }

    public function testProviderBlocksSymlinkEscape()
    {
        $outsideFile = $this->baseDir . '/outside.tpl';
        file_put_contents($outsideFile, 'OUTSIDE');
        if (!@symlink($outsideFile, $this->templatesDir . '/link.tpl')) {
            $this->markTestSkipped('symlink() is not available');
        }

        $provider = new Provider($this->templatesDir);
        $this->assertFalse($provider->templateExists('link.tpl'));
    }

    public function testProviderInsideFileStillWorks()
    {
        $provider = new Provider($this->templatesDir);

        $this->assertTrue($provider->templateExists('ok.tpl'));

        $time = null;
        $source = $provider->getSource('ok.tpl', $time);
        $this->assertSame('OK {$x}', $source);
        $this->assertTrue($provider->verify(array('ok.tpl' => $time)));
    }
}
