<?php

namespace dokuwiki\plugin\twofactor\test;

use dokuwiki\Extension\Event;
use dokuwiki\plugin\twofactor\Manager;
use DokuWikiTest;

/**
 * Tests for the 2fa cookie
 *
 * @group plugin_twofactor
 * @group plugins
 */
class CookieTest extends DokuWikiTest
{
    /** @inheritdoc */
    protected $pluginsEnabled = ['twofactor', 'attribute'];

    /**
     * Log in testuser with the test provider
     */
    public function setUp(): void
    {
        parent::setUp();
        Manager::destroyInstance();
        TestProvider::enable();
        TestProvider::setUpUser('testuser');

        global $INPUT;
        $INPUT->server->set('REMOTE_USER', 'testuser');
    }

    /** @inheritdoc */
    public function tearDown(): void
    {
        unset($_COOKIE[\action_plugin_twofactor_login::TWOFACTOR_COOKIE]);
        Manager::destroyInstance();
        parent::tearDown();
    }

    /**
     * Set a 2fa cookie for testuser that was issued at the given time
     *
     * @param int $issued
     */
    protected function setCookie($issued)
    {
        $login = plugin_load('action', 'twofactor_login');
        $provider = Manager::getInstance()->getUserProvider(TestProvider::ID);
        $hash = $this->callInaccessibleMethod($login, 'cookieHash', [$provider, $issued]);
        $_COOKIE[\action_plugin_twofactor_login::TWOFACTOR_COOKIE] = TestProvider::ID . "|$issued|$hash";
    }

    /**
     * Check if the current 2fa cookie is accepted
     *
     * @return bool
     */
    protected function isAuthed()
    {
        return $this->callInaccessibleMethod(plugin_load('action', 'twofactor_login'), 'isAuthed', []);
    }

    /**
     * Check that cookies are only accepted within their lifetime
     */
    public function testLifetime()
    {
        $lifetime = \action_plugin_twofactor_login::COOKIE_LIFETIME;

        $this->setCookie(time() - 60);
        $this->assertTrue($this->isAuthed());

        $this->setCookie(time() - $lifetime - 60);
        $this->assertFalse($this->isAuthed());

        $this->setCookie(time() + 60);
        $this->assertFalse($this->isAuthed());
    }

    /**
     * Check that the issue time cannot be changed without the hash
     */
    public function testChangedIssueTime()
    {
        $this->setCookie(time() - 120);
        $data = explode('|', $_COOKIE[\action_plugin_twofactor_login::TWOFACTOR_COOKIE]);
        $data[1] = time() - 60;
        $_COOKIE[\action_plugin_twofactor_login::TWOFACTOR_COOKIE] = implode('|', $data);

        $this->assertFalse($this->isAuthed());
    }

    /**
     * Malformed cookie values
     *
     * @return array[]
     */
    public function provideMalformedCookies()
    {
        return [
            'array' => [['x']],
            'empty' => [''],
            'no separator' => ['twofactortest'],
            'time not a number' => ['twofactortest|x|abc'],
            'unknown provider' => ['unknown|' . time() . '|abc'],
            'empty provider' => ['|' . time() . '|abc'],
        ];
    }

    /**
     * Check that malformed cookies are rejected without errors
     *
     * @dataProvider provideMalformedCookies
     * @param mixed $cookie
     */
    public function testMalformedCookie($cookie)
    {
        $_COOKIE[\action_plugin_twofactor_login::TWOFACTOR_COOKIE] = $cookie;
        $this->assertFalse($this->isAuthed());
    }

    /**
     * Data of AUTH_USER_CHANGE events and if they must invalidate the cookies of testuser
     *
     * @return array[]
     */
    public function provideUserChanges()
    {
        return [
            'password change' => ['modify', ['testuser', ['pass' => 'new']], true, true],
            'password change of other spelling' => ['modify', [' TestUser ', ['pass' => 'new']], true, true],
            'failed password change' => ['modify', ['testuser', ['pass' => 'new']], false, false],
            'name change' => ['modify', ['testuser', ['name' => 'New Name']], true, false],
            'password change of other user' => ['modify', ['admin', ['pass' => 'new']], true, false],
            'user creation' => ['create', ['testuser', 'pass', 'Name', 'mail@example.com'], true, false],
        ];
    }

    /**
     * Check that only a successful password change of the user invalidates the user's cookies
     *
     * @dataProvider provideUserChanges
     * @param string $type
     * @param array $params
     * @param bool $result
     * @param bool $invalidated
     */
    public function testUserChange($type, $params, $result, $invalidated)
    {
        $this->setCookie(time());
        $this->assertTrue($this->isAuthed());

        $data = ['type' => $type, 'params' => $params, 'modification_result' => $result];
        $event = new Event('AUTH_USER_CHANGE', $data);
        plugin_load('action', 'twofactor_login')->handleUserChange($event);

        $this->assertSame(!$invalidated, $this->isAuthed());
    }
}
