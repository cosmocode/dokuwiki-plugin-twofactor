<?php

namespace dokuwiki\plugin\twofactor;

use dokuwiki\Extension\EventHandler;
use dokuwiki\Extension\Event;
use dokuwiki\Extension\ActionPlugin;
use dokuwiki\Extension\AuthPlugin;
use dokuwiki\Form\Form;
use dokuwiki\Utf8\PhpString;

/**
 * Baseclass for all second factor providers
 */
abstract class Provider extends ActionPlugin
{
    /** @var Settings settings of this provider for the user */
    protected $settings;

    /** @var string cached result of getProviderID() */
    protected $providerID;

    /** @inheritdoc */
    public function register(EventHandler $controller)
    {
        $controller->register_hook(
            'PLUGIN_TWOFACTOR_PROVIDER_REGISTER',
            'AFTER',
            $this,
            'registerSelf',
            null,
            Manager::EVENT_PRIORITY - 1 // register before other handlers of this event run
        );
    }

    /**
     * Register this class as a twofactor provider
     *
     * @param Event $event
     * @return void
     */
    public function registerSelf(Event $event)
    {
        $event->data[$this->getProviderID()] = $this;
    }

    /**
     * Initialize the provider for the given user
     *
     * @param string $user login of the user
     */
    public function init($user)
    {
        $this->settings = new Settings($this->getProviderID(), $user);
    }

    // region Introspection methods

    /**
     * Get the auth backend data of the user
     *
     * @return array (user=>'login', name=>'full name', mail=>'user@example.com', grps=>['group1', 'group2',...])
     * @throws \RuntimeException when the auth backend has no data for the user
     */
    public function getUserData()
    {
        /** @var AuthPlugin $auth */
        global $auth;
        $user = $this->settings->getUser();
        $userdata = $auth->getUserData($user);
        if (!$userdata) throw new \RuntimeException('2fa: Failed to get user details from auth backend');
        $userdata['user'] = $user;
        return $userdata;
    }

    /**
     * Get the ID of this provider
     *
     * @return string the plugin name
     */
    public function getProviderID()
    {
        if (!$this->providerID) {
            $this->providerID = $this->getPluginName();
        }

        return $this->providerID;
    }

    /**
     * Get the name of this provider as shown to users
     *
     * @return string
     */
    public function getLabel()
    {
        return PhpString::ucfirst($this->providerID);
    }

    // endregion
    // region Configuration methods

    /**
     * Remove all settings of this provider for the user
     */
    public function reset()
    {
        $this->settings->purge();
    }

    /**
     * Check if the user has set up and verified this provider, so it can be used for login
     *
     * @return bool
     */
    abstract public function isConfigured();

    /**
     * Render the configuration form
     *
     * This method should add the needed form elements to (re)configure the provider.
     * The contents of the form may change depending on the current settings.
     * The main plugin adds the submit button.
     *
     * @param Form $form The initial form to add elements to
     * @return Form
     */
    abstract public function renderProfileForm(Form $form);

    /**
     * Process the submitted profile form
     *
     * @return void
     */
    abstract public function handleProfileForm();

    // endregion
    // region OTP methods

    /**
     * Create and store a new secret for this provider
     *
     * @return string the new secret
     * @throws \Exception when no suitable random source is available
     */
    public function initSecret()
    {
        $ga = new TOTP();
        $secret = $ga->createSecret();

        $this->settings->set('secret', $secret);
        return $secret;
    }

    /**
     * Get the secret for this provider
     *
     * @return string|null null when no secret is set
     */
    public function getSecret()
    {
        return $this->settings->get('secret');
    }

    /**
     * Get the code for the current time slice
     *
     * @return string
     * @throws \Exception when the provider has no secret
     */
    public function generateCode()
    {
        $secret = $this->settings->get('secret');
        if (!$secret) throw new \Exception('No secret for provider ' . $this->getProviderID());

        $ga = new TOTP();
        return $ga->getCode($secret);
    }

    /**
     * Check the given code
     *
     * Each code is accepted only once. Codes from the time step of the last accepted code or earlier are rejected.
     *
     * @param string $code
     * @param bool $usermessage show a message to the user when the code is wrong
     * @return bool
     * @throws \RuntimeException when the provider has no secret
     */
    public function checkCode($code, $usermessage = true)
    {
        $secret = $this->settings->get('secret');
        if (!$secret) throw new \RuntimeException('No secret for provider ' . $this->getProviderID());

        $ga = new TOTP();
        $laststep = (int)$this->settings->get('laststep', 0);
        $step = $ga->verifyCode($secret, (string)$code, $this->getTolerance(), $laststep + 1);
        if ($step !== false) {
            $this->settings->set('laststep', $step);
            return true;
        }

        if ($usermessage) {
            msg((Manager::getInstance())->getLang('codefail'), -1);
        }
        return false;
    }

    /**
     * Get the number of accepted 30 second time slices before and after the current one
     *
     * Providers can override this method to allow more or less time drift. A value of 8 means 4 minutes.
     *
     * @return int
     */
    public function getTolerance()
    {
        return 2;
    }

    /**
     * Send the code to the user
     *
     * Providers that do not send codes, like TOTP apps, only return the message.
     *
     * @param string $code The code to transmit
     * @return string Informational message for the user
     * @throws \Exception when the message can't be sent
     */
    abstract public function transmitMessage($code);

    // endregion
}
