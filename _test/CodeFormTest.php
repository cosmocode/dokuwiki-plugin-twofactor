<?php

namespace dokuwiki\plugin\twofactor\test;

use dokuwiki\Extension\Event;
use dokuwiki\plugin\twofactor\Manager;
use dokuwiki\plugin\twofactor\Settings;
use dokuwiki\plugin\twofactor\TOTP;
use DokuWikiTest;

/**
 * Tests for the code submitted with the 2fa login form
 *
 * @group plugin_twofactor
 * @group plugins
 */
class CodeFormTest extends DokuWikiTest
{
    /** @inheritdoc */
    protected $pluginsEnabled = ['twofactor', 'attribute'];

    /** @var string secret of the test provider of testuser */
    protected $secret;

    /**
     * Log in testuser with a fresh test provider
     */
    public function setUp(): void
    {
        parent::setUp();
        Manager::destroyInstance();
        TestProvider::enable();
        (new Settings('twofactor', 'testuser'))->purge();
        (new Settings(TestProvider::ID, 'testuser'))->purge();
        $this->secret = TestProvider::setUpUser('testuser');

        global $INPUT;
        $INPUT->server->set('REMOTE_USER', 'testuser');
        if (!session_id()) session_id('twofactortest');
    }

    /** @inheritdoc */
    public function tearDown(): void
    {
        Manager::destroyInstance();
        parent::tearDown();
    }

    /**
     * Run the action handling for a submitted code form
     *
     * @return Event the ACTION_ACT_PREPROCESS event after the handling
     */
    protected function submit()
    {
        $data = 'twofactor_login';
        $event = new Event('ACTION_ACT_PREPROCESS', $data);
        plugin_load('action', 'twofactor_login')->handleActionPreProcess($event);
        return $event;
    }

    /**
     * Request parameters and if the code must be accepted
     *
     * @return array[] POST parameters, GET parameters and true if the code must be accepted
     */
    public function provideRequests()
    {
        return [
            'POST with token' => [['2fa_provider' => TestProvider::ID, 'sectok' => true], [], true],
            'GET with token' => [['sectok' => true], ['2fa_provider' => TestProvider::ID], false],
            'POST without token' => [['2fa_provider' => TestProvider::ID], [], false],
            'unknown provider' => [['2fa_provider' => 'unknown', 'sectok' => true], [], false],
        ];
    }

    /**
     * Check that a correct code is only accepted by POST, with a valid token and for a set up provider
     *
     * @dataProvider provideRequests
     * @param array $post POST parameters, the code is added to the parameters that contain the provider
     * @param array $get GET parameters, the code is added to the parameters that contain the provider
     * @param bool $accepted true if the code must be accepted
     */
    public function testSubmitCode($post, $get, $accepted)
    {
        global $INPUT;
        $code = (new TOTP())->getCode($this->secret);
        foreach (['post' => $post, 'get' => $get] as $method => $params) {
            if (isset($params['2fa_provider'])) $params['2fa_code'] = $code;
            if (isset($params['sectok'])) $params['sectok'] = getSecurityToken();
            foreach ($params as $key => $value) {
                $INPUT->$method->set($key, $value);
                $INPUT->set($key, $value);
            }
        }

        $event = $this->submit();
        $this->assertSame($accepted ? 'show' : 'twofactor_login', $event->data);
        $this->assertSame($accepted, $event->mayRunDefault());
    }

    /**
     * Check that a user without provider gets the normal page
     */
    public function testUserWithoutProvider()
    {
        (new Settings(TestProvider::ID, 'testuser'))->purge();

        $event = $this->submit();
        $this->assertTrue($event->mayRunDefault());
    }
}
