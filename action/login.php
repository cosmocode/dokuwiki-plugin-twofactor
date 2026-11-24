<?php

use dokuwiki\Extension\ActionPlugin;
use dokuwiki\Extension\AuthPlugin;
use dokuwiki\Extension\EventHandler;
use dokuwiki\Extension\Event;
use dokuwiki\Ip;
use dokuwiki\JWT;
use dokuwiki\plugin\twofactor\Manager;
use dokuwiki\plugin\twofactor\Provider;
use dokuwiki\plugin\twofactor\Settings;

/**
 * DokuWiki Plugin twofactor (Action Component)
 *
 * Asks for the second factor after login and removes the login on all entry points until the user passed it.
 *
 * @license GPL 2 http://www.gnu.org/licenses/gpl-2.0.html
 */
class action_plugin_twofactor_login extends ActionPlugin
{
    /**
     * Name of the cookie that marks a browser as authenticated with the second factor
     */
    public const TWOFACTOR_COOKIE = '2FA' . DOKU_COOKIE;

    /**
     * Seconds a 2fa cookie stays valid after the code was entered
     */
    public const COOKIE_LIFETIME = 60 * 60 * 24 * 30 * 3;

    /** @inheritDoc */
    public function register(EventHandler $controller)
    {
        // check 2fa requirements and either move to profile or login handling
        $controller->register_hook(
            'ACTION_ACT_PREPROCESS',
            'BEFORE',
            $this,
            'handleActionPreProcess',
            null,
            Manager::EVENT_PRIORITY
        );

        $controller->register_hook(
            'TPL_ACT_UNKNOWN',
            'BEFORE',
            $this,
            'handleLoginDisplay'
        );

        // disable user in all non-main screens (media, detail, ajax, ...)
        $controller->register_hook(
            'DOKUWIKI_INIT_DONE',
            'BEFORE',
            $this,
            'handleInitDone'
        );

        // invalidate the 2fa cookies on password change
        $controller->register_hook(
            'AUTH_USER_CHANGE',
            'AFTER',
            $this,
            'handleUserChange'
        );
    }

    /**
     * Decide if any 2fa handling needs to be done for the current user
     *
     * @param Event $event
     */
    public function handleActionPreProcess(Event $event)
    {
        if ($event->data === 'resendpwd') {
            // this is completely handled in resendpwd.php
            return;
        }

        $manager = Manager::getInstance();
        if (!$manager->isReady()) return;

        global $INPUT;

        // code submitted with the 2fa login form
        if ($event->data === 'twofactor_login' && count($manager->getUserProviders())) {
            if (
                checkSecurityToken() &&
                $this->verify(
                    $INPUT->post->str('2fa_code'),
                    $INPUT->post->str('2fa_provider'),
                    $this->isSticky()
                )
            ) {
                $event->data = 'show';
                return;
            }
            // wrong code, show the form again
            $event->preventDefault();
            return;
        }

        // clear cookie on logout
        if ($event->data === 'logout') {
            $this->deAuth();
            return;
        }

        if ($this->isAuthed()) {
            return;
        }

        if (count($manager->getUserProviders())) {
            // the user has set up 2fa and must enter a code before anything else
            $event->data = 'twofactor_login';
            $event->preventDefault();
            $event->stopPropagation();
            return;
        }

        if ($manager->isRequired()) {
            // 2fa is required, action/profile.php asks the user to set it up
            $event->data = 'twofactor_profile';
        }
    }

    /**
     * Show a 2fa login screen
     *
     * @param Event $event
     */
    public function handleLoginDisplay(Event $event)
    {
        if ($event->data !== 'twofactor_login') return;
        $manager = Manager::getInstance();
        if (!$manager->isReady()) return;

        $event->preventDefault();
        $event->stopPropagation();

        global $INPUT;
        $providerID = $INPUT->str('2fa_provider');

        echo '<div class="plugin_twofactor_login">';
        echo inlineSVG(__DIR__ . '/../admin.svg');
        echo $this->locale_xhtml('login');
        echo $manager->getCodeForm($providerID)->toHTML();
        echo '</div>';
    }

    /**
     * Remove user info from non-main entry points while we wait for 2fa
     *
     * @param Event $event
     */
    public function handleInitDone(Event $event)
    {
        global $INPUT;

        $manager = Manager::getInstance();
        if (!$manager->isReady()) return;
        if ($this->isCurrentScript(DOKU_SCRIPT)) return;
        if ($this->isAuthed()) return;

        if (!$manager->isRequired() && empty($manager->getUserProviders())) return;

        if ($this->isTokenEndpoint() && $this->hasValidTokenAuth()) return;

        // remove the login for this request only
        $INPUT->server->remove('REMOTE_USER');
        unset($_SESSION[DOKU_COOKIE]['auth']);
        unset($GLOBALS['USERINFO']);
    }

    /**
     * Invalidate all 2fa cookies of a user whose password was changed
     *
     * @param Event $event
     */
    public function handleUserChange(Event $event)
    {
        /** @var AuthPlugin $auth */
        global $auth;

        if ($event->data['type'] !== 'modify') return;
        if (empty($event->data['params'][1]['pass'])) return;
        if (!$event->data['modification_result']) return;
        if (plugin_load('helper', 'attribute') === null) return;

        $user = $auth->cleanUser($event->data['params'][0]);
        (new Settings('twofactor', $user))->delete('cookiekey');
    }

    /**
     * Check if the user has passed the second factor or comes from a trusted network
     *
     * @return bool
     */
    protected function isAuthed()
    {
        $ip = clientIP(true);
        foreach ((array)$this->getConf('trustedNetworks') as $network) {
            if (Ip::ipMatches($ip, $network)) return true;
        }

        $cookie = $_COOKIE[self::TWOFACTOR_COOKIE] ?? null;
        if (!is_string($cookie)) return false;
        [$providerID, $issued, $hash] = sexplode('|', $cookie, 3, '');
        $issued = (int)$issued;
        if ($issued > time() || $issued < time() - self::COOKIE_LIFETIME) return false;

        try {
            $provider = (Manager::getInstance())->getUserProvider($providerID);
            return hash_equals($this->cookieHash($provider, $issued), $hash);
        } catch (Exception) {
            return false;
        }
    }

    /**
     * Check if the user chose to stay logged in
     *
     * @return bool
     */
    protected function isSticky()
    {
        if (!isset($_COOKIE[DOKU_COOKIE])) {
            return false;
        }
        list(, $sticky,) = explode('|', $_COOKIE[DOKU_COOKIE], 3);
        return (bool)$sticky;
    }

    /**
     * Delete the 2fa cookie
     *
     * @return void
     */
    protected function deAuth()
    {
        global $conf;

        $cookieDir = empty($conf['cookiedir']) ? DOKU_REL : $conf['cookiedir'];
        $time = time() - 60 * 60 * 24 * 365; // one year in the past
        setcookie(self::TWOFACTOR_COOKIE, null, [
            'expires' => $time,
            'path' => $cookieDir,
            'domain' => '',
            'secure' => $conf['securecookie'] && Ip::isSsl(),
            'httponly' => true,
            'samesite' => $conf['samesitecookie'],
        ]);
    }

    /**
     * Verify a code and mark the browser as authenticated with the second factor
     *
     * @param string $code
     * @param string $providerID
     * @param bool $sticky keep the cookie for three months instead of the browser session
     * @return bool
     */
    protected function verify($code, $providerID, $sticky)
    {
        global $conf;

        $manager = Manager::getInstance();
        if (!$manager->verifyCode($code, $providerID)) return false;

        $provider = (Manager::getInstance())->getUserProvider($providerID);

        $issued = time();
        $hash = $this->cookieHash($provider, $issued);
        $data = implode('|', [$providerID, $issued, $hash]);
        $cookieDir = empty($conf['cookiedir']) ? DOKU_REL : $conf['cookiedir'];
        $time = $sticky ? ($issued + self::COOKIE_LIFETIME) : 0;
        setcookie(self::TWOFACTOR_COOKIE, $data, [
            'expires' => $time,
            'path' => $cookieDir,
            'domain' => '',
            'secure' => $conf['securecookie'] && Ip::isSsl(),
            'httponly' => true,
            'samesite' => $conf['samesitecookie'],
        ]);

        return true;
    }

    /**
     * Create a hash that validates the cookie
     *
     * @param Provider $provider
     * @param int $issued time when the code was entered
     * @return string
     */
    protected function cookieHash($provider, $issued)
    {
        $manager = Manager::getInstance();
        return sha1(implode("\n", [
            $provider->getProviderID(),
            $manager->getUser(),
            $manager->getCookieKey(),
            $issued,
            $provider->getSecret(),
            $this->getConf("useinternaluid") ? auth_browseruid() : $_SERVER['HTTP_USER_AGENT'],
            auth_cookiesalt(!$this->isSticky(), true), // bind non-sticky cookies to the session, like core
        ]));
    }

    /**
     * Check if the current script is one of the endpoints where token logins skip the second factor
     *
     * @return bool
     */
    protected function isTokenEndpoint()
    {
        foreach ((array)$this->getConf('tokenEndpoints') as $endpoint) {
            if ($this->isCurrentScript($endpoint)) return true;
        }
        return false;
    }

    /**
     * Check if the current request runs the given script
     *
     * @param string $path path of the script, relative to the DokuWiki directory
     * @return bool
     */
    protected function isCurrentScript($path)
    {
        global $INPUT;
        $script = $INPUT->server->str('SCRIPT_FILENAME');
        if ($script === '' || $path === '') return false;

        $script = realpath($script);
        return $script !== false && $script === realpath(DOKU_INC . ltrim($path, '/'));
    }

    /**
     * Check if the request contains a valid API token of the logged in user
     *
     * The token lookup duplicates auth_tokenlogin(), because core does not provide access to the token.
     *
     * @return bool
     */
    protected function hasValidTokenAuth()
    {
        $headers = [];

        if (function_exists('getallheaders')) {
            $headers = getallheaders();
            if (is_array($headers)) {
                $headers = array_change_key_case($headers);
            }
        }

        // fallback when getallheaders() is not available
        if (!$headers) {
            foreach ($_SERVER as $key => $value) {
                if (str_starts_with($key, 'HTTP_')) {
                    // underscores in $_SERVER keys stand for dashes in the header name
                    $headers[strtolower(strtr(substr($key, 5), '_', '-'))] = $value;
                }
            }
        }

        if (isset($headers['authorization'])) {
            [$type, $token] = sexplode(' ', $headers['authorization'], 2);
            if ($type !== 'Bearer') $token = '';
        }

        if (isset($headers['x-dokuwiki-token'])) {
            $token = $headers['x-dokuwiki-token'];
        }

        if (empty($token)) return false;

        try {
            $jwt = JWT::validate($token);
        } catch (Exception) {
            return false;
        }

        // core falls back to the session login when the token user is unknown
        global $INPUT;
        return $jwt->getUser() === $INPUT->server->str('REMOTE_USER');
    }
}
