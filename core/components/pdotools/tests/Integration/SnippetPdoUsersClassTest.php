<?php

namespace ModxPro\PdoTools\Tests\Integration;

class SnippetPdoUsersClassTest extends ModxTestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        try {
            $user = $this->createObject('modUser', array(
                'username' => '__test412_user',
                'password' => '__test412_secret',
            ));
            // pdoUsers INNER JOINs the profile; a bare modUser has none.
            $this->createObject('modUserProfile', array(
                'internalKey' => (int)$user->get('id'),
                'username' => '__test412_user',
            ));
            $this->refreshModx();
        } catch (\Throwable $e) {
            $this->cleanupCreated();
            throw $e;
        }
    }

    /**
     * @param array $properties
     * @return string
     */
    protected function users(array $properties)
    {
        return (string)$this->runSnippet('pdoUsers', array_merge(array(
            'users' => '__test412_user',
            'tpl' => '@INLINE [[+username]]',
        ), $properties));
    }

    public function testDefaultClassFindsUser()
    {
        $this->assertSame('__test412_user', $this->users(array()));
    }

    public function testExplicitModUserClassWorks()
    {
        $this->assertSame('__test412_user', $this->users(array('class' => 'modUser')));
    }

    public function testNonUserClassFallsBackToModUser()
    {
        // modUserProfile is not a modUser subclass: the snippet used to
        // mix it into FROM with modUser joins and break the query.
        $this->assertSame('__test412_user', $this->users(array('class' => 'modUserProfile')));
    }

    public function testNonexistentClassFallsBackToModUser()
    {
        $this->assertSame('__test412_user', $this->users(array('class' => 'noSuchClass412')));
    }

    public function testSelectCsvStringLimitsUserFields()
    {
        $rows = $this->runSnippet('pdoUsers', array(
            'users' => '__test412_user',
            'select' => 'id,username',
            'return' => 'data',
        ));

        $this->assertIsArray($rows);
        $this->assertCount(1, $rows);
        $this->assertSame('__test412_user', $rows[0]['username']);
        $this->assertArrayNotHasKey('active', $rows[0]);
    }

    public function testSelectJsonObjectStringLimitsUserFields()
    {
        $rows = $this->runSnippet('pdoUsers', array(
            'users' => '__test412_user',
            'select' => '{"modUser":"id,username"}',
            'return' => 'data',
        ));

        $this->assertIsArray($rows);
        $this->assertArrayNotHasKey('active', $rows[0]);
    }

    /**
     * In data mode toPlaceholder must receive the rows array instead of
     * the snippet returning it directly (#431).
     */
    public function testDataToPlaceholder()
    {
        $returned = $this->runSnippet('pdoUsers', array(
            'users' => '__test412_user',
            'return' => 'data',
            'toPlaceholder' => 'usersData431',
        ));

        $this->assertEmpty($returned);
        $rows = $this->modx()->getPlaceholder('usersData431');
        $this->assertIsArray($rows);
        $this->assertCount(1, $rows);
        $this->assertSame('__test412_user', $rows[0]['username']);
    }

    public function testResourceParamsAreIgnoredForModUser()
    {
        $logFile = MODX_CORE_PATH . 'cache/logs/error.log';
        $warningsBefore = is_file($logFile)
            ? substr_count((string)file_get_contents($logFile), 'has no effect for modUser')
            : 0;

        $rows = $this->runSnippet('pdoUsers', array(
            'users' => '__test412_user',
            'includeTVs' => 'nonexistentTv',
            'includeTVList' => 'nonexistentTv2',
            'includeContent' => 1,
            'useWeblinkUrl' => 1,
            'sortbyTV' => 'nonexistentTv',
            'return' => 'data',
        ));

        $this->assertIsArray($rows);
        $this->assertCount(1, $rows);
        $this->assertSame('__test412_user', $rows[0]['username']);
        $this->assertArrayNotHasKey('link', $rows[0]);

        // Each stripped resource parameter is logged exactly once.
        $warningsAfter = is_file($logFile)
            ? substr_count((string)file_get_contents($logFile), 'has no effect for modUser')
            : 0;
        $this->assertSame($warningsBefore + 5, $warningsAfter);
    }

    public function testResourceParamsIgnoredInChunksToo()
    {
        // In chunk mode useWeblinkUrl used to build [[+link]] from the
        // user id; it must stay empty now.
        $output = (string)$this->runSnippet('pdoUsers', array(
            'users' => '__test412_user',
            'useWeblinkUrl' => 1,
            'tpl' => '@INLINE [[+username]]|[[+link]]',
        ));

        $this->assertSame('__test412_user|', $output);
    }

    public function testSelectJsonScalarStringLimitsUserFields()
    {
        $rows = $this->runSnippet('pdoUsers', array(
            'users' => '__test412_user',
            'select' => '"id,username"',
            'return' => 'data',
        ));

        $this->assertIsArray($rows);
        $this->assertArrayNotHasKey('active', $rows[0]);
    }
}
