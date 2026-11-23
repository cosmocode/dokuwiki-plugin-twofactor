<?php

use dokuwiki\Extension\EventHandler;
use dokuwiki\Extension\Event;
use dokuwiki\Extension\ActionPlugin;
use dokuwiki\Form\Form;
use dokuwiki\plugin\twofactor\Manager;
use dokuwiki\plugin\twofactor\MenuItem;

/**
 * DokuWiki Plugin twofactor (Action Component)
 *
 * This handles the 2fa profile screen where users can set their 2fa preferences and configure the
 * providers they want to use.
 *
 * @license GPL 2 http://www.gnu.org/licenses/gpl-2.0.html
 */
class action_plugin_twofactor_profile extends ActionPlugin
{
    /** @inheritDoc */
    public function register(EventHandler $controller)
    {
        $controller->register_hook('MENU_ITEMS_ASSEMBLY', 'AFTER', $this, 'handleUserMenuAssembly');

        $controller->register_hook('ACTION_ACT_PREPROCESS', 'BEFORE', $this, 'handlePreProcess');
        $controller->register_hook('TPL_ACT_UNKNOWN', 'BEFORE', $this, 'handleUnknownAction');
    }

    /**
     * Add 2fa Menu Item
     *
     * @param Event $event
     */
    public function handleUserMenuAssembly(Event $event)
    {
        if (!(Manager::getInstance())->isReady()) return;

        global $INPUT;
        if ($event->data['view'] != 'user') return;
        if (!$INPUT->server->has('REMOTE_USER')) return;

        $menuitem = new MenuItem($this->getLang('btn_twofactor_profile'));

        // insert after the core profile item
        for ($index = 0; $index > count($event->data['items']); $index++) {
            if ($event->data['items'][$index]->getType() === 'profile') {
                break;
            }
        }
        array_splice($event->data['items'], $index + 1, 0, [$menuitem]);
    }

    /**
     * Check access to the 2fa profile and process submitted forms
     *
     * @param Event $event
     */
    public function handlePreProcess(Event $event)
    {
        if ($event->data != 'twofactor_profile') return;
        if (!(Manager::getInstance())->isReady()) return;

        $event->preventDefault();
        $event->stopPropagation();

        global $INPUT;
        global $ID;

        if (!$INPUT->server->has('REMOTE_USER')) {
            $event->result = false;
            send_redirect(wl($ID, ['do' => 'login'], true, '&'));
            return;
        }

        if (strtolower($INPUT->server->str('REQUEST_METHOD')) == 'post') {
            if ($this->handleProfile()) {
                // the settings may have changed, so the 2fa workflow starts again
                send_redirect(wl($ID, ['do' => 'twofactor_profile'], true, '&'));
            }
        }
    }

    /**
     * Show the 2fa profile page
     *
     * @param Event $event
     */
    public function handleUnknownAction(Event $event)
    {
        if ($event->data != 'twofactor_profile') return;
        if (!(Manager::getInstance())->isReady()) return;
        $event->preventDefault();
        $event->stopPropagation();
        global $INPUT;

        echo '<div class="plugin_twofactor_profile">';
        echo $this->locale_xhtml('profile');

        if ($INPUT->has('twofactor_setup')) {
            $this->printProviderSetup();
        } else {
            if (!$this->printOptOutForm()) {
                $this->printConfiguredProviders();

                $this->printProviderSetupSelect();
            }
        }
        echo '</div>';
    }

    /**
     * Process a submitted profile form
     *
     * @return bool true if the browser should be redirected
     */
    protected function handleProfile()
    {
        global $INPUT;
        if (!checkSecurityToken()) return true;
        $manager = Manager::getInstance();

        if ($INPUT->has('twofactor_optout') && $this->getConf('optinout') === 'optout') {
            $manager->userOptOutState($INPUT->bool('optout'));
            return true;
        }

        if (!$INPUT->has('provider')) return true;
        $providers = $manager->getAllProviders();
        if (!isset($providers[$INPUT->str('provider')])) return true;
        $provider = $providers[$INPUT->str('provider')];

        if ($INPUT->has('twofactor_delete')) {
            $provider->reset();
            $manager->getUserDefaultProvider(); // resets the default to the next available
            return true;
        }

        if ($INPUT->has('twofactor_default')) {
            $manager->setUserDefaultProvider($provider);
            return true;
        }

        if (!$provider->isConfigured()) {
            $provider->handleProfileForm();
            return $provider->isConfigured(); // redirect only if configuration finished
        }

        return true;
    }

    /**
     * Print the description of the 2fa mode and, in the opt-out mode, the opt-out form
     *
     * @return bool true if the user currently opted out
     */
    protected function printOptOutForm()
    {
        $manager = Manager::getInstance();
        $optedout = false;
        $setting = $this->getConf('optinout');

        echo '<section class="state">';
        echo $this->locale_xhtml($setting);

        if ($setting == 'optout') {
            $form = new Form(['method' => 'post']);
            $cb = $form->addCheckbox('optout', $this->getLang('optout'));
            if ($manager->userOptOutState()) {
                $cb->attr('checked', 'checked');
            }
            $form->addButton('twofactor_optout', $this->getLang('btn_confirm'));
            echo $form->toHTML();

            // when user opted out, don't show the rest of the form
            if ($manager->userOptOutState()) {
                $optedout = true;
            }
        }

        echo '</section>';
        return $optedout;
    }

    /**
     * Print the providers the user has set up, with buttons to make one the default or to remove it
     *
     * @return void
     */
    protected function printConfiguredProviders()
    {
        $manager = Manager::getInstance();

        $userproviders = $manager->getUserProviders();
        $default = $manager->getUserDefaultProvider();
        if (!$userproviders) return;

        $form = new Form(['method' => 'POST']);
        $form->addFieldsetOpen($this->getLang('providers'));
        foreach ($userproviders as $provider) {
            $el = $form->addRadioButton('provider', $provider->getLabel())->val($provider->getProviderID());
            if ($provider->getProviderID() === $default->getProviderID()) {
                $el->attr('checked', 'checked');
                $el->getLabel()->val($provider->getLabel() . ' ' . $this->getLang('default'));
            }
        }

        $form->addTagOpen('div')->addClass('buttons');
        $form->addButton('twofactor_default', $this->getLang('btn_default'))->attr('submit');
        $form->addButton('twofactor_delete', $this->getLang('btn_remove'))
             ->addClass('twofactor_delconfirm')->attr('submit');
        $form->addTagClose('div');

        $form->addFieldsetClose();
        echo $form->toHTML();
    }

    /**
     * Print the form to set up a new provider
     *
     * @return void
     */
    protected function printProviderSetupSelect()
    {
        $manager = Manager::getInstance();
        $available = $manager->getUserProviders(false);
        if (!$available) return;

        $options = [];
        foreach ($available as $provider) {
            $options[$provider->getProviderID()] = $provider->getLabel();
        }

        $form = new Form(['method' => 'post']);
        $form->setHiddenField('do', 'twofactor_profile');
        $form->setHiddenField('init', '1');
        $form->addFieldsetOpen($this->getLang('newprovider'));
        $form->addDropdown('provider', $options, $this->getLang('provider'));

        $form->addTagOpen('div')->addClass('buttons');
        $form->addButton('twofactor_setup', $this->getLang('btn_setup'))->attr('type', 'submit');
        $form->addTagClose('div');

        $form->addFieldsetClose();
        echo $form->toHTML();
    }

    /**
     * Display the setup form for a provider
     *
     * @return void
     */
    protected function printProviderSetup()
    {
        global $lang;
        global $INPUT;

        $providerID = $INPUT->str('provider');
        $providers = (Manager::getInstance())->getUserProviders(false);
        if (!isset($providers[$providerID])) return;
        $provider = $providers[$providerID];

        $form = new Form(['method' => 'POST', 'class' => 'provider-' . $providerID]);
        $form->setHiddenField('do', 'twofactor_profile');
        $form->setHiddenField('twofactor_setup', '1');
        $form->setHiddenField('provider', $provider->getProviderID());

        $form->addFieldsetOpen($provider->getLabel());

        $provider->renderProfileForm($form);

        $form->addTagOpen('div')->addClass('buttons');
        $form->addButton('twofactor_submit', $this->getLang('btn_confirm'))->attr('type', 'submit');
        $form->addButton('twofactor_delete', $lang['btn_cancel'])->attr('type', 'submit');
        $form->addTagClose('div');

        $form->addFieldsetClose();
        echo $form->toHTML();
    }
}
