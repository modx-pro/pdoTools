<?php

namespace ModxPro\PdoTools\Tests\Integration;

class UserSensitiveDataTest extends ModxTestCase
{
    /**
     * @var int
     */
    protected $userId;

    protected function setUp(): void
    {
        parent::setUp();

        try {
            $user = $this->createObject('modUser', array(
                'username' => '__test418_user',
                'password' => '__test418_secret_hash',
                'cachepwd' => '__test418_cache',
                'salt' => '__test418_salt',
            ));
            $this->userId = (int)$user->get('id');
            $this->refreshModx();
        } catch (\Throwable $e) {
            $this->cleanupCreated();
            throw $e;
        }
    }

    /**
     * @param array $properties
     * @return mixed
     */
    protected function users(array $properties)
    {
        return $this->runSnippet('pdoResources', array_merge(array(
            'class' => 'modUser',
            'where' => array('username' => '__test418_user'),
            'select' => '*',
        ), $properties));
    }

    public function testSensitiveFieldsRemovedFromDataOutput()
    {
        $rows = $this->users(array('return' => 'data'));

        $this->assertIsArray($rows);
        $this->assertCount(1, $rows);
        $this->assertArrayNotHasKey('password', $rows[0]);
        $this->assertArrayNotHasKey('cachepwd', $rows[0]);
        $this->assertArrayNotHasKey('salt', $rows[0]);
        $this->assertSame('__test418_user', $rows[0]['username']);
    }

    public function testSensitiveFieldsRemovedFromChunks()
    {
        $output = (string)$this->users(array(
            'tpl' => '@INLINE [[+username]]:[[+password]]',
        ));

        $this->assertStringStartsWith('__test418_user:', $output);
        $this->assertStringNotContainsString('__test418_secret_hash', $output);
    }

    public function testSensitiveFieldsRemovedFromJsonAndSerialize()
    {
        $json = (string)$this->users(array('return' => 'json'));
        $this->assertStringNotContainsString('__test418_secret_hash', $json);
        $this->assertStringNotContainsString('"password"', $json);

        $serialized = (string)$this->users(array('return' => 'serialize'));
        $this->assertStringNotContainsString('__test418_secret_hash', $serialized);
    }

    public function testExplicitSelectPasswordIsStripped()
    {
        $rows = $this->users(array(
            'select' => 'id,username,password',
            'return' => 'data',
        ));

        $this->assertIsArray($rows);
        $this->assertArrayNotHasKey('password', $rows[0]);
    }

    public function testIdsReturnUnaffected()
    {
        $ids = (string)$this->users(array('return' => 'ids'));
        $this->assertSame((string)$this->userId, trim($ids));
    }

    public function testGetCollectionPathIsCleaned()
    {
        // pdoField goes through getObject()/getCollection(), not run().
        $output = (string)$this->runSnippet('pdoField', array(
            'class' => 'modUser',
            'id' => $this->userId,
            'field' => 'password',
        ));

        $this->assertSame('', $output);
    }

    public function testAliasedAndCasedKeysAreStripped()
    {
        $tools = new \pdotools($this->modx(), array('class' => 'modUser'));
        $clean = $tools->cleanSensitiveUserFields(array(array(
            'id' => 1,
            'modUser.password' => 'x',
            'Password' => 'y',
            'username' => '__test418_user',
        )));

        $this->assertSame(array('id' => 1, 'username' => '__test418_user'), $clean[0]);
    }

    public function testNonUserClassRowsUntouched()
    {
        $tools = new \pdotools($this->modx(), array('class' => 'modResource'));
        $rows = array(array('id' => 1, 'password' => 'custom-field'));

        $this->assertSame($rows, $tools->cleanSensitiveUserFields($rows));
    }

    public function testProtectionCanBeDisabledByOption()
    {
        $modx = $this->modx();
        $previous = $modx->getOption('pdotools_remove_user_sensitive_data');
        $modx->setOption('pdotools_remove_user_sensitive_data', false);
        try {
            $rows = $this->users(array('return' => 'data'));
            $this->assertIsArray($rows);
            $this->assertArrayHasKey('password', $rows[0]);
        } finally {
            $modx->setOption('pdotools_remove_user_sensitive_data', $previous);
        }
    }
}
