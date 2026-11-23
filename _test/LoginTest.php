<?php

namespace dokuwiki\plugin\twofactor\test;

use dokuwiki\JWT;
use DokuWikiTest;

/**
 * Tests for the 2fa login handling
 *
 * @group plugin_twofactor
 * @group plugins
 */
class LoginTest extends DokuWikiTest
{
    /** @inheritdoc */
    protected $pluginsEnabled = ['twofactor'];

    /** @inheritdoc */
    public function tearDown(): void
    {
        unset($_SERVER['HTTP_X_DOKUWIKI_TOKEN']);
        parent::tearDown();
    }

    /**
     * Endpoints and the expected result of the token endpoint check
     *
     * @return array[]
     */
    public function provideEndpoints()
    {
        return [
            'jsonrpc' => [DOKU_INC . 'lib/exe/jsonrpc.php', true],
            'xmlrpc' => [DOKU_INC . 'lib/exe/xmlrpc.php', true],
            'path with dots' => [DOKU_INC . 'lib/exe/../exe/jsonrpc.php', true],
            'ajax' => [DOKU_INC . 'lib/exe/ajax.php', false],
            'same name elsewhere' => [DOKU_INC . 'lib/plugins/twofactor/jsonrpc.php', false],
            'missing file' => [DOKU_INC . 'lib/exe/missing.php', false],
            'empty' => ['', false],
        ];
    }

    /**
     * Check that endpoints are matched by their full path
     *
     * @dataProvider provideEndpoints
     * @param string $script
     * @param bool $expected
     */
    public function testIsTokenEndpoint($script, $expected)
    {
        global $INPUT;
        $INPUT->server->set('SCRIPT_FILENAME', $script);

        $login = plugin_load('action', 'twofactor_login');
        $this->assertSame($expected, $this->callInaccessibleMethod($login, 'isTokenEndpoint', []));
    }

    /**
     * Check that the main script is recognized by its full path
     */
    public function testIsCurrentScript()
    {
        global $INPUT;
        $login = plugin_load('action', 'twofactor_login');

        $INPUT->server->set('SCRIPT_FILENAME', DOKU_INC . 'doku.php');
        $this->assertTrue($this->callInaccessibleMethod($login, 'isCurrentScript', [DOKU_SCRIPT]));

        $INPUT->server->set('SCRIPT_FILENAME', DOKU_INC . 'lib/plugins/twofactor/doku.php');
        $this->assertFalse($this->callInaccessibleMethod($login, 'isCurrentScript', [DOKU_SCRIPT]));

        // realpath('') resolves to the working directory
        chdir(DOKU_INC);
        $INPUT->server->set('SCRIPT_FILENAME', '');
        $this->assertFalse($this->callInaccessibleMethod($login, 'isCurrentScript', ['']));
    }

    /**
     * Check that only a valid token of the logged in user is accepted
     */
    public function testHasValidTokenAuth()
    {
        global $INPUT;
        $login = plugin_load('action', 'twofactor_login');

        $jwt = JWT::fromUser('testuser');
        $jwt->save();

        $_SERVER['HTTP_X_DOKUWIKI_TOKEN'] = $jwt->getToken();
        $INPUT->server->set('REMOTE_USER', 'testuser');
        $this->assertTrue($this->callInaccessibleMethod($login, 'hasValidTokenAuth', []));

        $INPUT->server->set('REMOTE_USER', 'otheruser');
        $this->assertFalse($this->callInaccessibleMethod($login, 'hasValidTokenAuth', []));

        $_SERVER['HTTP_X_DOKUWIKI_TOKEN'] = $jwt->getToken() . 'x';
        $INPUT->server->set('REMOTE_USER', 'testuser');
        $this->assertFalse($this->callInaccessibleMethod($login, 'hasValidTokenAuth', []));
    }
}
