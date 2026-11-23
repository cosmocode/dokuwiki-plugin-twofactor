<?php

namespace dokuwiki\plugin\twofactor\test;

use dokuwiki\Extension\EventHandler;
use dokuwiki\Form\Form;
use dokuwiki\plugin\twofactor\Provider;
use dokuwiki\plugin\twofactor\Settings;
use dokuwiki\plugin\twofactor\TOTP;

/**
 * TOTP provider for the tests
 *
 * The provider is set up for a user when its settings contain a secret and the verified flag.
 */
class TestProvider extends Provider
{
    /** @var string ID of this provider */
    public const ID = 'twofactortest';

    /**
     * Register a new instance of the provider with the event handler of the current test
     *
     * @return void
     */
    public static function enable()
    {
        /** @var EventHandler $EVENT_HANDLER */
        global $EVENT_HANDLER;
        (new self())->register($EVENT_HANDLER);
    }

    /**
     * Set up the provider for a user
     *
     * @param string $user
     * @return string the secret of the user
     */
    public static function setUpUser($user)
    {
        $secret = (new TOTP())->createSecret();
        $settings = new Settings(self::ID, $user);
        $settings->set('secret', $secret);
        $settings->set('verified', true);
        return $secret;
    }

    /** @inheritdoc */
    public function getPluginName()
    {
        return self::ID;
    }

    /** @inheritdoc */
    public function isConfigured()
    {
        return (bool)$this->settings->get('verified');
    }

    /** @inheritdoc */
    public function renderProfileForm(Form $form)
    {
        return $form;
    }

    /** @inheritdoc */
    public function handleProfileForm()
    {
    }

    /** @inheritdoc */
    public function transmitMessage($code)
    {
        return '';
    }
}
