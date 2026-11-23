<?php

use dokuwiki\Extension\ActionPlugin;
use dokuwiki\Extension\AuthPlugin;
use dokuwiki\Extension\EventHandler;
use dokuwiki\Extension\Event;
use dokuwiki\plugin\twofactor\Manager;

/**
 * DokuWiki Plugin twofactor (Action Component)
 *
 * Asks for the second factor before a password reset starts. The first step of the reset shows a code form
 * for the user given in the reset form. After a correct code, the normal reset continues.
 *
 * @license GPL 2 http://www.gnu.org/licenses/gpl-2.0.html
 * @author  Andreas Gohr <dokuwiki@cosmocode.de>
 */
class action_plugin_twofactor_resendpwd extends ActionPlugin
{
    /** @inheritDoc */
    public function register(EventHandler $controller)
    {
        $controller->register_hook(
            'ACTION_ACT_PREPROCESS',
            'BEFORE',
            $this,
            'handleActionPreProcess',
            null,
            Manager::EVENT_PRIORITY - 1
        );

        $controller->register_hook(
            'TPL_ACT_UNKNOWN',
            'BEFORE',
            $this,
            'handleTplActUnknown',
            null,
            Manager::EVENT_PRIORITY - 1
        );
    }

    /**
     * Stop the reset until the user entered a correct code
     *
     * @param Event $event Event object
     * @param mixed $param optional parameter passed when event was registered
     * @return void
     */
    public function handleActionPreProcess(Event $event, $param)
    {
        if ($event->data !== 'resendpwd') return;

        /** @var AuthPlugin $auth */
        global $INPUT, $auth;
        if (!$auth) return;

        // token and user name are read like in core, so the plugin checks the user that core resets
        if (preg_replace('/[^a-f0-9]+/', '', $INPUT->str('pwauth')) !== '') return; // token phase of the reset
        if (!$INPUT->post->str('login')) return; // no user given yet, don't interrupt

        $user = trim($auth->cleanUser($INPUT->post->str('login')));
        $manager = Manager::getInstance();
        $manager->setUser($user);

        if (!$manager->isReady()) return; // 2fa is not available, don't interrupt
        if (!count($manager->getUserProviders())) return; // no 2fa for this user, don't interrupt

        $code = $INPUT->post->str('2fa_code');
        $providerID = $INPUT->post->str('2fa_provider');
        if ($code && $manager->verifyCode($code, $providerID, false)) {
            // drop the instance with the reset user, so later code gets a new instance
            Manager::destroyInstance();
            return;
        }

        // handleTplActUnknown() shows the code form
        $event->preventDefault();
        $event->stopPropagation();
    }

    /**
     * Show the code form in place of the reset form
     *
     * This runs only when handleActionPreProcess() stopped the reset.
     *
     * @param Event $event Event object
     * @param mixed $param optional parameter passed when event was registered
     * @return void
     */
    public function handleTplActUnknown(Event $event, $param)
    {
        if ($event->data !== 'resendpwd') return;
        $event->stopPropagation();
        $event->preventDefault();

        global $INPUT;

        $providerID = $INPUT->post->str('2fa_provider');

        $manager = Manager::getInstance();
        $form = $manager->getCodeForm($providerID);

        // overwrite form defaults, to redo the resendpwd action but with the code supplied
        $form->setHiddenField('do', 'resendpwd');
        $form->setHiddenField('login', $INPUT->post->str('login'));
        $form->setHiddenField('save', 1);


        echo '<div class="plugin_twofactor_login">';
        echo inlineSVG(__DIR__ . '/../admin.svg');
        echo $this->locale_xhtml('resendpwd');
        echo $form->toHTML();
        echo '</div>';
    }
}
