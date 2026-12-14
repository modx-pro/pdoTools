<?php

namespace ModxPro\PdoTools\Tests\Integration;

class SnippetPdoUsersGroupsTest extends ModxTestCase
{
    /**
     * @var int
     */
    protected $group1Id;

    /**
     * @var int
     */
    protected $group2Id;

    /**
     * @var int
     */
    protected $role1Id;

    /**
     * @var array<string,int>
     */
    protected $userIds = array();

    protected function setUp(): void
    {
        parent::setUp();

        try {
            $users = array();
            foreach (array('u1', 'u2', 'u3', 'u4') as $suffix) {
                $user = $this->createObject('modUser', array(
                    'username' => '__test427_' . $suffix,
                    'password' => '__test427_secret',
                ));
                $users[$suffix] = (int)$user->get('id');
                $this->userIds[$suffix] = $users[$suffix];
                $this->createObject('modUserProfile', array(
                    'internalKey' => $users[$suffix],
                    'username' => '__test427_' . $suffix,
                ));
            }

            $g1 = $this->createObject('modUserGroup', array('name' => '__test427_g1'));
            $this->group1Id = (int)$g1->get('id');
            $g2 = $this->createObject('modUserGroup', array('name' => '__test427_g2'));
            $this->group2Id = (int)$g2->get('id');
            $r1 = $this->createObject('modUserGroupRole', array('name' => '__test427_r1'));
            $this->role1Id = (int)$r1->get('id');

            $r2 = $this->createObject('modUserGroupRole', array('name' => '__test427_r2'));
            $role2Id = (int)$r2->get('id');

            // u1: g1+r1, u2: g1+g2+r1, u3: g2+r2, u4: none.
            $memberships = array(
                array('u1', $this->group1Id, $this->role1Id),
                array('u2', $this->group1Id, $this->role1Id),
                array('u2', $this->group2Id, $this->role1Id),
                array('u3', $this->group2Id, $role2Id),
            );
            foreach ($memberships as $membership) {
                list($suffix, $groupId, $roleId) = $membership;
                $this->createObject('modUserGroupMember', array(
                    'user_group' => $groupId,
                    'member' => $users[$suffix],
                    'role' => $roleId,
                ));
            }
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
            'tpl' => '@INLINE [[+username]];',
            // Accumulated stand fixtures can exceed the default page of 10.
            'limit' => 1000,
        ), $properties));
    }

    public function testPositiveGroupFilter()
    {
        $output = $this->users(array('groups' => '__test427_g1'));
        $this->assertStringContainsString('__test427_u1;', $output);
        $this->assertStringContainsString('__test427_u2;', $output);
        $this->assertStringNotContainsString('__test427_u3;', $output);
        $this->assertStringNotContainsString('__test427_u4;', $output);
    }

    public function testNegativeGroupByNameExcludesUsers()
    {
        $output = $this->users(array('groups' => '-__test427_g1'));
        $this->assertStringNotContainsString('__test427_u1;', $output);
        $this->assertStringNotContainsString('__test427_u2;', $output);
        $this->assertStringContainsString('__test427_u3;', $output);
        $this->assertStringContainsString('__test427_u4;', $output);
    }

    public function testNegativeGroupByIdExcludesUsers()
    {
        $output = $this->users(array('groups' => '-' . $this->group1Id));
        $this->assertStringNotContainsString('__test427_u1;', $output);
        $this->assertStringNotContainsString('__test427_u2;', $output);
        $this->assertStringContainsString('__test427_u3;', $output);
        $this->assertStringContainsString('__test427_u4;', $output);
    }

    public function testNegativeRoleByNameExcludesUsers()
    {
        $output = $this->users(array('roles' => '-__test427_r1'));
        $this->assertStringNotContainsString('__test427_u1;', $output);
        $this->assertStringNotContainsString('__test427_u2;', $output);
        $this->assertStringContainsString('__test427_u3;', $output);
        $this->assertStringContainsString('__test427_u4;', $output);
    }

    public function testNegativeUsersAndGroupCombine()
    {
        // Both exclusions apply: u3 by &users, u1/u2 by &groups.
        $output = $this->users(array(
            'users' => '-' . $this->userIds['u3'],
            'groups' => '-__test427_g1',
        ));
        $this->assertStringNotContainsString('__test427_u1;', $output);
        $this->assertStringNotContainsString('__test427_u2;', $output);
        $this->assertStringNotContainsString('__test427_u3;', $output);
        $this->assertStringContainsString('__test427_u4;', $output);
    }

    public function testUnknownGroupNameReturnsEmpty()
    {
        $output = $this->users(array('groups' => '__test427_no_such_group'));
        $this->assertStringNotContainsString('__test427_u', $output);
    }

    public function testUnknownUserNameReturnsEmpty()
    {
        $output = $this->users(array('users' => '__test427_no_such_user'));
        $this->assertStringNotContainsString('__test427_u', $output);
    }

    public function testUnknownRoleNameReturnsEmpty()
    {
        $output = $this->users(array('roles' => '__test427_no_such_role'));
        $this->assertStringNotContainsString('__test427_u', $output);
    }

    public function testMixedKnownAndUnknownGroupNames()
    {
        $output = $this->users(array('groups' => '__test427_g1,__test427_no_such_group'));
        $this->assertStringContainsString('__test427_u1;', $output);
        $this->assertStringContainsString('__test427_u2;', $output);
        $this->assertStringNotContainsString('__test427_u3;', $output);
        $this->assertStringNotContainsString('__test427_u4;', $output);
    }

    public function testGroupNameCaseVariantResolves()
    {
        $output = $this->users(array('groups' => '__TEST427_G1'));
        $this->assertStringContainsString('__test427_u1;', $output);
        $this->assertStringContainsString('__test427_u2;', $output);
        $this->assertStringNotContainsString('__test427_u3;', $output);
    }

    public function testUnknownNegativeNameExcludesNobody()
    {
        $output = $this->users(array('groups' => '-__test427_no_such_group'));
        $this->assertStringContainsString('__test427_u4;', $output);
    }
}
