<?php

namespace dokuwiki\plugin\twofactor\test;

use dokuwiki\plugin\twofactor\Manager;
use DokuWikiTest;

/**
 * Tests for the 2fa manager
 *
 * @group plugin_twofactor
 * @group plugins
 */
class ManagerTest extends DokuWikiTest
{
    /** @inheritdoc */
    public function setUp(): void
    {
        parent::setUp();
        Manager::destroyInstance();
    }

    /** @inheritdoc */
    public function tearDown(): void
    {
        Manager::destroyInstance();
        parent::tearDown();
    }

    /**
     * Check that the logged in user name is cleaned by the auth backend
     */
    public function testGetUserCleansRemoteUser()
    {
        global $INPUT;
        $INPUT->server->set('REMOTE_USER', ' TestUser ');

        $this->assertSame('testuser', Manager::getInstance()->getUser());
    }

    /**
     * Check that a user name set for the password reset is cleaned by the auth backend
     */
    public function testSetUserCleansUser()
    {
        $manager = Manager::getInstance();
        $manager->setUser(' TestUser ');

        $this->assertSame('testuser', $manager->getUser());
    }
}
