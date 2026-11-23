<?php

namespace dokuwiki\plugin\twofactor;

use dokuwiki\Extension\AuthPlugin;
use dokuwiki\Extension\Event;
use dokuwiki\Extension\Plugin;
use dokuwiki\Form\Form;

/**
 * Access to the 2fa providers and the 2fa state of the current user
 */
class Manager extends Plugin
{
    /**
     * Event priority that runs the 2fa handlers before the handlers of other plugins
     */
    public const EVENT_PRIORITY = -5000;

    /**
     * Number of failed code verifications before the user is locked out
     */
    public const MAX_FAILURES = 5;

    /**
     * Seconds after the last failed code verification until the failure count resets
     */
    public const LOCK_TIME = 300;

    /** @var Manager|null the singleton instance */
    protected static $instance;

    /** @var bool true when the attribute plugin and at least one provider are available */
    protected $ready = false;

    /** @var Provider[] registered providers, keyed by provider ID */
    protected $providers;

    /** @var bool true after the providers were initialized for the user */
    protected $providersInitialized;

    /** @var string login of the user the 2fa state is handled for */
    protected $user;

    /**
     * Load the providers and check the requirements
     */
    protected function __construct()
    {
        global $auth;

        // without an auth backend there is no login to protect
        if (!$auth) return;

        $attribute = plugin_load('helper', 'attribute');
        if ($attribute === null) {
            msg('The attribute plugin is not available, 2fa disabled', -1);
            return;
        }

        $this->loadProviders();
        if (!count($this->providers)) {
            msg('No suitable 2fa providers found, 2fa disabled', -1);
            return;
        }

        $this->ready = true;
    }

    /**
     * Return the plugin name, because the class name does not follow the plugin naming scheme
     *
     * @inheritdoc
     */
    public function getPluginName()
    {
        return 'twofactor';
    }

    /**
     * Get the instance of this singleton
     *
     * @return Manager
     */
    public static function getInstance()
    {
        if (self::$instance === null) {
            self::$instance = new Manager();
        }
        return self::$instance;
    }

    /**
     * Destroy the singleton instance
     */
    public static function destroyInstance()
    {
        self::$instance = null;
    }

    /**
     * Check if 2fa can be used: the requirements are met and a user is known
     *
     * @return bool
     */
    public function isReady()
    {
        if (!$this->ready) return false;
        try {
            $this->getUser();
        } catch (\Exception) {
            return false;
        }

        return true;
    }

    /**
     * Check if the user must use 2fa
     *
     * @return bool
     */
    public function isRequired()
    {
        $set = $this->getConf('optinout');
        if ($set === 'mandatory') {
            return true;
        }
        if ($set === 'optout') {
            $setting = new Settings('twofactor', $this->getUser());
            if ($setting->get('state') !== 'optout') {
                return true;
            }
        }

        return false;
    }

    /**
     * Get the user the 2fa state is handled for
     *
     * Defaults to the logged in user.
     *
     * @return string
     * @throws \RuntimeException when no user is known
     */
    public function getUser()
    {
        if ($this->user === null) {
            /** @var AuthPlugin $auth */
            global $INPUT, $auth;
            $this->user = $auth->cleanUser($INPUT->server->str('REMOTE_USER'));
        }

        if (!$this->user) {
            throw new \RuntimeException('2fa user specifics used before user available');
        }
        return $this->user;
    }

    /**
     * Set the current user
     *
     * This is only needed for users who are not logged in, e.g. during password reset.
     *
     * @param string $user
     * @throws \RuntimeException when a user is already set
     */
    public function setUser($user)
    {
        /** @var AuthPlugin $auth */
        global $auth;
        if ($this->user) {
            throw new \RuntimeException('2fa user already set, cannot be changed');
        }
        $this->user = $auth->cleanUser($user);
    }

    /**
     * Get or set the user opt-out state
     *
     * Outside of the opt-out mode, users cannot opt out and the state is always false.
     *
     * @param bool|null $set the new state, null to only read the state
     * @return bool true if the user opted out
     */
    public function userOptOutState($set = null)
    {
        if ($this->getConf('optinout') !== 'optout') return false;

        $settings = new Settings('twofactor', $this->getUser());

        if ($set === null) {
            $current = $settings->get('state');
            return $current === 'optout';
        }

        if ($set) {
            $settings->set('state', 'optout');
        } else {
            $settings->delete('state');
        }
        return $set;
    }

    /**
     * Get the random key that is part of all 2fa cookies of the user
     *
     * Deleting the key from the user's settings invalidates all 2fa cookies of the user.
     *
     * @return string
     */
    public function getCookieKey()
    {
        $settings = new Settings('twofactor', $this->getUser());
        $key = $settings->get('cookiekey');
        if (!$key) {
            $key = bin2hex(random_bytes(16));
            $settings->set('cookiekey', $key);
        }
        return $key;
    }

    /**
     * Get all available providers, initialized for the user
     *
     * @return Provider[] keyed by provider ID
     */
    public function getAllProviders()
    {
        $user = $this->getUser();

        if (!$this->providersInitialized) {
            // key the providers by their real ID and initialize them for the user
            foreach ($this->providers as $providerID => $provider) {
                if ($providerID !== $provider->getProviderID()) {
                    $this->providers[$provider->getProviderID()] = $provider;
                    unset($this->providers[$providerID]);
                }
                $provider->init($user);
            }
            $this->providersInitialized = true;
        }

        return $this->providers;
    }

    /**
     * Get all providers the user has set up
     *
     * @param bool $configured false to get the providers the user has not set up yet
     * @return Provider[] keyed by provider ID
     */
    public function getUserProviders($configured = true)
    {
        $list = $this->getAllProviders();
        $list = array_filter(
            $list,
            fn($provider) => $configured ? $provider->isConfigured() : !$provider->isConfigured()
        );

        return $list;
    }

    /**
     * Get a provider the user has set up
     *
     * @param string $providerID
     * @return Provider
     * @throws \Exception when the user has not set up this provider
     */
    public function getUserProvider($providerID)
    {
        $providers = $this->getUserProviders();
        if (isset($providers[$providerID])) return $providers[$providerID];
        throw new \Exception('Uncofigured provider requested');
    }

    /**
     * Get the user's default provider
     *
     * When the stored default is not set up, the first set up provider becomes the new default.
     *
     * @return Provider|null null when the user has not set up any provider
     */
    public function getUserDefaultProvider()
    {
        $setting = new Settings('twofactor', $this->getUser());
        $default = $setting->get('defaultmod');
        $providers = $this->getUserProviders();

        if (isset($providers[$default])) return $providers[$default];
        $first = array_shift($providers);
        if ($first !== null) {
            $this->setUserDefaultProvider($first);
        }
        return $first;
    }

    /**
     * Set the default provider for the user
     *
     * @param Provider $provider
     * @return void
     */
    public function setUserDefaultProvider($provider)
    {
        $setting = new Settings('twofactor', $this->getUser());
        $setting->set('defaultmod', $provider->getProviderID());
    }

    /**
     * Collect the providers that register with the PLUGIN_TWOFACTOR_PROVIDER_REGISTER event
     *
     * @return Provider[] keyed by provider ID
     */
    protected function loadProviders()
    {
        $this->providers = [];
        $event = new Event('PLUGIN_TWOFACTOR_PROVIDER_REGISTER', $this->providers);
        $event->advise_before(false);
        $event->advise_after();
        return $this->providers;
    }


    /**
     * Verify a given code
     *
     * With the limit, MAX_FAILURES failed attempts lock the user out until LOCK_TIME seconds after the last failure.
     *
     * @param string $code
     * @param string $providerID
     * @param bool $limit apply the attempt limit
     * @return bool
     * @throws \Exception when the user has not set up the provider
     */
    public function verifyCode($code, $providerID, $limit = true)
    {
        if (!$code) return false;
        if (!$providerID) return false;
        $provider = $this->getUserProvider($providerID);
        if (!$limit) return $provider->checkCode($code);

        $settings = new Settings('twofactor', $this->getUser());
        [$count, $last] = $settings->get('failures', [0, 0]);
        if ($last < time() - self::LOCK_TIME) $count = 0;
        if ($count >= self::MAX_FAILURES) {
            msg($this->getLang('locked'), -1);
            return false;
        }

        // count before the check to limit parallel requests
        $settings->set('failures', [$count + 1, time()]);
        if (!$provider->checkCode($code)) return false;
        $settings->delete('failures');
        return true;
    }

    /**
     * Get the form to enter a code for a given provider
     *
     * Calling this will generate a new code and transmit it.
     *
     * @param string $providerID the provider to use, the default provider if the user has not set it up
     * @return Form
     */
    public function getCodeForm($providerID)
    {
        global $INPUT;

        $providers = $this->getUserProviders();
        $provider = $providers[$providerID] ?? $this->getUserDefaultProvider();
        // the other providers are offered as alternatives
        unset($providers[$provider->getProviderID()]);

        $form = new Form(['method' => 'POST']);

        // avoid triggering 2fa for non-document requests (like missing images that get rewritten as page)
        if ($INPUT->server->has('HTTP_SEC_FETCH_DEST') && $INPUT->server->str('HTTP_SEC_FETCH_DEST') !== 'document') {
            $form->addHTML('<p>Not a document request. Not initiating two factor auth</p>');
            return $form;
        }

        $form->setHiddenField('do', 'twofactor_login');
        $form->setHiddenField('2fa_provider', $provider->getProviderID());

        $form->addFieldsetOpen($provider->getLabel());
        try {
            $code = $provider->generateCode();
            $info = $provider->transmitMessage($code);
            $form->addHTML('<p>' . hsc($info) . '</p>');
            $form->addElement(new OtpField('2fa_code'));
            $form->addTagOpen('div')->addClass('buttons');
            $form->addButton('2fa', $this->getLang('btn_confirm'))->attr('type', 'submit');
            $form->addTagClose('div');
        } catch (\Exception $e) {
            msg(hsc($e->getMessage()), -1); // FIXME better handling
        }
        $form->addFieldsetClose();

        if (count($providers)) {
            $form->addFieldsetOpen('Alternative methods')->addClass('list');
            foreach ($providers as $prov) {
                $form->addButton('2fa_provider', $prov->getLabel())
                    ->attr('type', 'submit')
                    ->attr('value', $prov->getProviderID());
            }
            $form->addFieldsetClose();
        }

        return $form;
    }
}
