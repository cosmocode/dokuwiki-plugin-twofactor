<?php

namespace dokuwiki\plugin\twofactor\test;

use dokuwiki\Extension\Event;
use dokuwiki\plugin\twofactor\Manager;
use dokuwiki\plugin\twofactor\Settings;
use DokuWikiTest;

/**
 * Tests for the login removal on entry points other than doku.php
 *
 * @group plugin_twofactor
 * @group plugins
 */
class InitDoneTest extends DokuWikiTest
{
    /** @inheritdoc */
    protected $pluginsEnabled = ['twofactor', 'attribute'];

    /**
     * Register the test provider and remove the 2fa state of testuser from earlier tests
     */
    public function setUp(): void
    {
        parent::setUp();
        Manager::destroyInstance();
        TestProvider::enable();
        (new Settings('twofactor', 'testuser'))->purge();
        (new Settings(TestProvider::ID, 'testuser'))->purge();
    }

    /** @inheritdoc */
    public function tearDown(): void
    {
        Manager::destroyInstance();
        parent::tearDown();
    }

    /**
     * Policies, user states and if the login must be removed
     *
     * @return array[] policy, 2fa state of the user, true if a provider is set up, true if the login is removed
     */
    public function provideStates()
    {
        return [
            'mandatory without provider' => ['mandatory', '', false, true],
            'mandatory with provider' => ['mandatory', '', true, true],
            'optout without choice' => ['optout', '', false, true],
            'optout opted out' => ['optout', 'optout', false, false],
            'optout with provider' => ['optout', '', true, true],
            'optin without provider' => ['optin', '', false, false],
            'optin with provider' => ['optin', '', true, true],
        ];
    }

    /**
     * Check that the login is removed on ajax.php exactly when doku.php asks for the second factor
     *
     * @dataProvider provideStates
     * @param string $policy value of the optinout setting
     * @param string $state 2fa state of the user
     * @param bool $provider true if the user has set up a provider
     * @param bool $removed true if the login must be removed
     */
    public function testHandleInitDone($policy, $state, $provider, $removed)
    {
        global $conf, $INPUT;
        $conf['plugin']['twofactor']['optinout'] = $policy;

        if ($state) (new Settings('twofactor', 'testuser'))->set('state', $state);
        if ($provider) TestProvider::setUpUser('testuser');

        $INPUT->server->set('SCRIPT_FILENAME', DOKU_INC . 'lib/exe/ajax.php');
        $INPUT->server->set('REMOTE_USER', 'testuser');

        $data = null;
        plugin_load('action', 'twofactor_login')->handleInitDone(new Event('DOKUWIKI_INIT_DONE', $data));

        $this->assertSame($removed, !$INPUT->server->has('REMOTE_USER'));
    }
}
