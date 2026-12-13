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
}
