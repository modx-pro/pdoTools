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
            $this->createObject('modUserProfile', array(
                'internalKey' => $this->userId,
                'email' => '__test418@example.com',
                'fullname' => '__Test418 User',
            ));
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

    public function testAliasedSelectPasswordIsStripped()
    {
        $rows = $this->users(array(
            'select' => 'id,username,password AS pwd',
            'return' => 'data',
        ));

        $this->assertIsArray($rows);
        $this->assertCount(1, $rows);
        $this->assertArrayNotHasKey('pwd', $rows[0]);
        $this->assertArrayNotHasKey('password', $rows[0]);
        $this->assertSame('__test418_user', $rows[0]['username']);
    }

    public function testQuotedAliasedSelectPasswordIsStripped()
    {
        $rows = $this->users(array(
            'select' => 'id,username,`password` AS `x`',
            'return' => 'data',
        ));

        $this->assertIsArray($rows);
        $this->assertArrayNotHasKey('x', $rows[0]);
    }

    public function testJoinedUserPasswordIsStripped()
    {
        $rows = $this->runSnippet('pdoResources', array(
            'class' => 'modUserProfile',
            'where' => array('modUserProfile.internalKey' => $this->userId),
            'innerJoin' => array(
                'modUser' => array(
                    'alias' => 'User',
                    'on' => 'User.id = modUserProfile.internalKey',
                ),
            ),
            'select' => array(
                'modUserProfile' => 'internalKey,email',
                'User' => 'password AS secret',
            ),
            'sortby' => 'modUserProfile.internalKey',
            'sortdir' => 'ASC',
            'return' => 'data',
        ));

        $this->assertIsArray($rows);
        $this->assertNotEmpty($rows);
        $this->assertArrayNotHasKey('secret', $rows[0]);
    }

    public function testPdoUsersAliasedSelectPasswordIsStripped()
    {
        $json = (string)$this->runSnippet('pdoUsers', array(
            'users' => $this->userId,
            'select' => 'password AS pwd',
            'return' => 'json',
        ));

        $this->assertStringNotContainsString('"pwd"', $json);
        $this->assertStringNotContainsString('__test418_secret_hash', $json);
    }

    public function testWildcardSelectIsStripped()
    {
        $rows = $this->users(array(
            'select' => 'modUser.*',
            'return' => 'data',
        ));

        $this->assertIsArray($rows);
        $this->assertArrayHasKey('username', $rows[0]);
        $this->assertArrayNotHasKey('password', $rows[0]);
        $this->assertArrayNotHasKey('cachepwd', $rows[0]);
    }

    public function testDistinctQualifiedPasswordIsStripped()
    {
        $rows = $this->users(array(
            'select' => 'DISTINCT modUser.password AS secret',
            'return' => 'data',
        ));

        $this->assertIsArray($rows);
        $this->assertArrayNotHasKey('secret', $rows[0]);
    }

    public function testSubqueryPasswordIsStripped()
    {
        $resource = $this->modx()->resource;
        $rows = $this->runSnippet('pdoResources', array(
            'class' => 'modResource',
            'parents' => (int)$resource->get('parent'),
            'where' => array('id' => (int)$resource->get('id')),
            'select' => 'id,(SELECT password FROM modUser WHERE id = ' . (int)$this->userId . ') AS secret',
            'return' => 'data',
        ));

        $this->assertIsArray($rows);
        $this->assertNotEmpty($rows);
        $this->assertArrayNotHasKey('secret', $rows[0]);
    }

    public function testSubqueryLocalAliasPasswordIsStripped()
    {
        $resource = $this->modx()->resource;
        $rows = $this->runSnippet('pdoResources', array(
            'class' => 'modResource',
            'parents' => (int)$resource->get('parent'),
            'where' => array('id' => (int)$resource->get('id')),
            'select' => 'id,(SELECT u.password FROM modUser u WHERE u.id = ' . (int)$this->userId . ') AS secret',
            'return' => 'data',
        ));

        $this->assertIsArray($rows);
        $this->assertNotEmpty($rows);
        $this->assertArrayNotHasKey('secret', $rows[0]);
    }

    public function testSelectArrayAliasIsStripped()
    {
        // xPDO array select is "alias => column": the alias really is applied.
        $rows = $this->runSnippet('pdoResources', array(
            'class' => 'modUser',
            'where' => array('username' => '__test418_user'),
            'select' => array('modUser' => array('pwd' => 'password')),
            'return' => 'data',
        ));

        $this->assertIsArray($rows);
        $this->assertArrayHasKey('id', $rows[0]);
        $this->assertArrayNotHasKey('pwd', $rows[0]);
    }

    public function testUnderscoreJoinedKeysAreStripped()
    {
        $tools = new \pdotools($this->modx(), array('class' => 'modUserProfile'));
        $rows = $tools->cleanJoinedSensitiveUserFields(array(array(
            'internalKey' => 1,
            'modUser_password' => 'x',
            'User_cachepwd' => 'y',
            'modUser_remote_data' => 'z',
            'modUser_username' => 'admin',
            'foo_password' => 'not-a-user-secret',
        )), array('moduser', 'user'));

        $this->assertSame(
            array('internalKey' => 1, 'modUser_username' => 'admin', 'foo_password' => 'not-a-user-secret'),
            $rows[0]
        );
    }

    public function testFenomUserModifierStripsSensitiveFields()
    {
        $tools = new \pdotools($this->modx(), array('useFenom' => true));
        $modifier = $tools->getFenom()->getModifier('user');

        $this->assertSame('', (string)$modifier($this->userId, 'password'));
        $this->assertSame('__test418_user', (string)$modifier($this->userId, 'username'));
        // Profile fields are loaded through the lazy relation.
        $this->assertSame('__Test418 User', (string)$modifier($this->userId, 'fullname'));
    }

    public function testFenomUserModifierWorksWithoutProfile()
    {
        $user = $this->createObject('modUser', array(
            'username' => '__test418_noprofile',
            'password' => '__test418_noprofile_pass',
            'active' => 1,
        ));
        $this->refreshModx();

        $tools = new \pdotools($this->modx(), array('useFenom' => true));
        $modifier = $tools->getFenom()->getModifier('user');
        $this->assertSame('__test418_noprofile', (string)$modifier((int)$user->get('id'), 'username'));
        $this->assertSame('', (string)$modifier((int)$user->get('id'), 'password'));
    }

    public function testFenomUserModifierHonoursOptOut()
    {
        $modx = $this->modx();
        $previous = $modx->getOption('pdotools_remove_user_sensitive_data', null, true);
        $modx->setOption('pdotools_remove_user_sensitive_data', false);
        try {
            $tools = new \pdotools($modx, array('useFenom' => true));
            $modifier = $tools->getFenom()->getModifier('user');
            $this->assertNotSame('', (string)$modifier($this->userId, 'password'));
        } finally {
            $modx->setOption('pdotools_remove_user_sensitive_data', $previous);
        }
    }

    public function testMicroModxUserHidesSensitiveFields()
    {
        if (!class_exists('microMODX', false)) {
            require_once MODX_CORE_PATH . 'components/pdotools/model/pdotools/_micromodx.php';
        }
        $tools = new \pdotools($this->modx(), array('useFenom' => true));
        $micro = new \microMODX($tools);
        $data = $micro->user;

        $this->assertIsArray($data);
        $this->assertArrayHasKey('username', $data);
        $this->assertArrayNotHasKey('password', $data);
        $this->assertArrayNotHasKey('sessionid', $data);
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
        $previous = $modx->getOption('pdotools_remove_user_sensitive_data', null, true);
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
