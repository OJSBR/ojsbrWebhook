<?php

/**
 * @file plugins/generic/ojsbrWebhook/OjsbrWebhookSettingsForm.php
 *
 * Copyright (c) 2026 OJSBR (https://ojsbr.com)
 * Distributed under the GNU GPL v3. For full terms see the file docs/COPYING.
 *
 * @class OjsbrWebhookSettingsForm
 *
 * @brief The webhook endpoints of a journal: URL, secret, events and state of each
 *        one, and the latest deliveries.
 */

namespace APP\plugins\generic\ojsbrWebhook;

use APP\template\TemplateManager;
use PKP\form\Form;
use PKP\form\validation\FormValidatorCSRF;
use PKP\form\validation\FormValidatorCustom;
use PKP\form\validation\FormValidatorPost;

class OjsbrWebhookSettingsForm extends Form
{
    protected OjsbrWebhookPlugin $plugin;
    protected int $contextId;

    public function __construct(OjsbrWebhookPlugin $plugin, int $contextId)
    {
        parent::__construct($plugin->getTemplateResource('settings.tpl'));
        $this->plugin = $plugin;
        $this->contextId = $contextId;

        $this->addCheck(new FormValidatorPost($this));
        $this->addCheck(new FormValidatorCSRF($this));
        $this->addCheck(new FormValidatorCustom(
            $this,
            'endpointUrl',
            FormValidatorCustom::FORM_VALIDATOR_OPTIONAL_VALUE,
            'plugins.generic.ojsbrWebhook.settings.invalidUrl',
            [self::class, 'allUrlsAllowed']
        ));
        $this->addCheck(new FormValidatorCustom(
            $this,
            'endpointUrl',
            FormValidatorCustom::FORM_VALIDATOR_OPTIONAL_VALUE,
            'plugins.generic.ojsbrWebhook.settings.missingEvents',
            fn ($urls) => self::everyUrlHasEvents((array) $urls, (array) $this->getData('endpointEvents'))
        ));
    }

    /**
     * Whether every URL filled in is an absolute http(s) URL.
     */
    public static function allUrlsAllowed($urls): bool
    {
        foreach ((array) $urls as $url) {
            if (trim((string) $url) !== '' && !WebhookSender::isAllowedUrl((string) $url)) {
                return false;
            }
        }

        return true;
    }

    /**
     * Whether every row with a URL has an event: such a row would otherwise be dropped
     * without a word.
     */
    public static function everyUrlHasEvents(array $urls, array $events): bool
    {
        foreach ($urls as $row => $url) {
            if (trim((string) $url) !== '' && !WebhookEvents::normalize((array) ($events[$row] ?? []))) {
                return false;
            }
        }

        return true;
    }

    /**
     * @copydoc Form::initData()
     */
    public function initData()
    {
        $this->setData('endpoints', $this->plugin->getEndpoints($this->contextId));
        parent::initData();
    }

    /**
     * @copydoc Form::readInputData()
     */
    public function readInputData()
    {
        $this->readUserVars(['endpointUrl', 'endpointSecret', 'endpointEvents', 'endpointActive']);
        // Shown again as typed when the form is refused, rows without events included.
        $this->setData('endpoints', $this->rowsFromInput());
    }

    /**
     * The submitted rows that have a URL.
     *
     * @return array<int, array{url: string, secret: string, events: string[], active: bool}>
     */
    public function rowsFromInput(): array
    {
        $secrets = (array) $this->getData('endpointSecret');
        $events = (array) $this->getData('endpointEvents');
        $active = (array) $this->getData('endpointActive');
        $rows = [];
        foreach ((array) $this->getData('endpointUrl') as $row => $url) {
            if (trim((string) $url) !== '') {
                $rows[] = [
                    'url' => trim((string) $url),
                    'secret' => trim((string) ($secrets[$row] ?? '')),
                    'events' => WebhookEvents::normalize((array) ($events[$row] ?? [])),
                    'active' => isset($active[$row]),
                ];
            }
        }

        return $rows;
    }

    /**
     * The endpoints of the submitted rows; a row without URL or without events is dropped.
     *
     * @return array<int, array{url: string, secret: string, events: string[], active: bool}>
     */
    public function endpointsFromInput(): array
    {
        return array_values(array_filter($this->rowsFromInput(), fn (array $row) => (bool) $row['events']));
    }

    /**
     * @copydoc Form::fetch()
     *
     * @param null|mixed $template
     */
    public function fetch($request, $template = null, $display = false)
    {
        $groups = [];
        $labels = [];
        foreach (WebhookEvents::GROUPS as $groupKey => $events) {
            foreach ($events as $event => $labelKey) {
                $labels[$event] = __($labelKey);
            }
            $groups[] = ['label' => __($groupKey), 'events' => array_intersect_key($labels, $events)];
        }

        $templateMgr = TemplateManager::getManager($request);
        $templateMgr->assign([
            'pluginName' => $this->plugin->getName(),
            // A blank row to fill in, after the saved endpoints. A new endpoint starts with
            // the event most integrations want: the submission that reached the journal.
            'endpointRows' => array_merge((array) $this->getData('endpoints'), [['url' => '', 'secret' => '', 'events' => [WebhookEvents::SUBMISSION_SUBMITTED, WebhookEvents::PUBLICATION_CREATED], 'active' => true]]),
            'eventGroups' => $groups,
            'eventLabels' => $labels,
            'eventAll' => WebhookEvents::ALL,
            'deliveries' => $this->contextId ? DeliveryLog::entries($this->contextId) : [],
            'settingsScriptUrl' => $request->getBaseUrl() . '/' . $this->plugin->getPluginPath() . '/js/settings.js',
        ]);

        return parent::fetch($request, $template, $display);
    }

    /**
     * @copydoc Form::execute()
     */
    public function execute(...$functionArgs)
    {
        $this->plugin->updateSetting(
            $this->contextId,
            OjsbrWebhookPlugin::SETTING_ENDPOINTS,
            json_encode($this->endpointsFromInput(), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
            'string'
        );

        parent::execute(...$functionArgs);
    }
}
