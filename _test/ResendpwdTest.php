<?php

namespace dokuwiki\plugin\twofactor\test;

use dokuwiki\Extension\Event;
use dokuwiki\plugin\twofactor\Manager;
use DokuWikiTest;

/**
 * Tests for the 2fa check in the password reset
 *
 * @group plugin_twofactor
 * @group plugins
 */
class ResendpwdTest extends DokuWikiTest
{
    /** @inheritdoc */
    protected $pluginsEnabled = ['twofactor', 'attribute'];

    /**
     * Set up the test provider for testuser
     */
    public function setUp(): void
    {
        parent::setUp();
        Manager::destroyInstance();
        TestProvider::enable();
        TestProvider::setUpUser('testuser');
    }

    /** @inheritdoc */
    public function tearDown(): void
    {
        Manager::destroyInstance();
        parent::tearDown();
    }

    /**
     * Requests of the reset and the expected decision about the code form
     *
     * @return array[] POST parameters, GET parameters and true if the reset must stop
     */
    public function provideRequests()
    {
        return [
            'user with 2fa' => [['login' => 'testuser'], [], true],
            'user name with spaces' => [['login' => ' testuser '], [], true],
            'empty token' => [['login' => 'testuser', 'pwauth' => ''], [], true],
            'token without hex' => [['login' => 'testuser', 'pwauth' => 'xyz'], [], true],
            'login only in GET' => [[], ['login' => 'testuser'], false],
            'token phase' => [['pwauth' => 'abc123'], [], false],
            'user without 2fa' => [['login' => 'admin'], [], false],
        ];
    }

    /**
     * Check that the reset stops for the code form exactly when core would send a mail to a 2fa user
     *
     * @dataProvider provideRequests
     * @param array $post POST parameters
     * @param array $get GET parameters
     * @param bool $stopped true if the reset must stop for the code form
     */
    public function testHandleActionPreProcess($post, $get, $stopped)
    {
        global $INPUT;
        foreach ($post as $key => $value) $INPUT->post->set($key, $value);
        foreach ($get as $key => $value) $INPUT->get->set($key, $value);
        $INPUT->post->set('save', 1);

        $data = 'resendpwd';
        $event = new Event('ACTION_ACT_PREPROCESS', $data);
        plugin_load('action', 'twofactor_resendpwd')->handleActionPreProcess($event, null);

        $this->assertSame($stopped, !$event->mayRunDefault());
    }
}
