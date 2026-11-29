<?php

/**
 * @file plugins/generic/ojsbrWebhook/DeliveryLog.php
 *
 * Copyright (c) 2026 OJSBR (https://ojsbr.com)
 * Distributed under the GNU GPL v3. For full terms see the file docs/COPYING.
 *
 * @class DeliveryLog
 *
 * @brief The latest delivery attempts of a journal, kept in a plugin setting so
 *        the settings form can show what was sent and what the endpoint answered.
 *        It is written from the queue worker too, where the plugin may not be
 *        loaded, so it goes through the settings DAO.
 */

namespace APP\plugins\generic\ojsbrWebhook;

use PKP\db\DAORegistry;
use PKP\plugins\PluginSettingsDAO;
use Throwable;

class DeliveryLog
{
    public const SETTING = 'deliveryLog';

    /** Name of the plugin in plugin_settings: the class name in lower case. */
    public const PLUGIN_NAME = 'ojsbrwebhookplugin';

    /** How many attempts are kept per journal. */
    public const MAX_ENTRIES = 50;

    /**
     * Records one attempt; a failure here never fails the delivery.
     */
    public static function record(int $contextId, string $deliveryId, string $event, string $url, array $result, int $attempt = 1, bool $test = false): void
    {
        try {
            $entries = self::entries($contextId);
            array_unshift($entries, [
                'deliveryId' => $deliveryId,
                'event' => $event,
                // Only the host: the path or the query of an endpoint can carry a token.
                'host' => WebhookSender::logTarget($url),
                'ok' => (bool) ($result['ok'] ?? false),
                'statusCode' => (int) ($result['statusCode'] ?? 0),
                'error' => (string) ($result['error'] ?? ''),
                'attempt' => $attempt,
                'test' => $test,
                'date' => gmdate('c'),
            ]);
            self::dao()->updateSetting($contextId, self::PLUGIN_NAME, self::SETTING, json_encode(array_slice($entries, 0, self::MAX_ENTRIES), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), 'string');
        } catch (Throwable $e) {
            error_log('[ojsbrWebhook] Could not record the delivery: ' . $e->getMessage());
        }
    }

    /**
     * The attempts of a journal, latest first.
     *
     * @return array<int, array>
     */
    public static function entries(int $contextId): array
    {
        $entries = json_decode((string) self::dao()->getSetting($contextId, self::PLUGIN_NAME, self::SETTING), true);

        return is_array($entries) ? array_values(array_filter($entries, 'is_array')) : [];
    }

    protected static function dao(): PluginSettingsDAO
    {
        return DAORegistry::getDAO('PluginSettingsDAO');
    }
}
