<?php

/**
 * @file plugins/generic/ojsbrWebhook/jobs/SendWebhook.php
 *
 * Copyright (c) 2026 OJSBR (https://ojsbr.com)
 * Distributed under the GNU GPL v3. For full terms see the file docs/COPYING.
 *
 * @class SendWebhook
 *
 * @brief Delivers a webhook from the job queue, so the request that created the
 *        submission or published the article does not wait for the endpoint.
 */

namespace APP\plugins\generic\ojsbrWebhook\jobs;

use APP\plugins\generic\ojsbrWebhook\DeliveryLog;
use APP\plugins\generic\ojsbrWebhook\WebhookSender;
use PKP\job\exceptions\JobException;
use PKP\jobs\BaseJob;

class SendWebhook extends BaseJob
{
    /** An endpoint that is down gets four more tries, five minutes apart. */
    public const TRIES = 5;
    public const BACKOFF = 300;

    protected string $url;
    protected string $secret;
    protected string $event;
    protected string $body;
    protected string $userAgent;
    // With defaults: a job queued by 4.0.0.0, without them, is still delivered after the update.
    protected int $contextId = 0;
    protected string $deliveryId = '';

    public function __construct(string $url, string $secret, string $event, string $body, string $userAgent, int $contextId = 0, string $deliveryId = '')
    {
        parent::__construct();
        $this->tries = self::TRIES;
        $this->backoff = self::BACKOFF;
        // A failed attempt throws: without this, the third exception ends the job before the last tries.
        $this->maxExceptions = self::TRIES;
        $this->url = $url;
        $this->secret = $secret;
        $this->event = $event;
        $this->body = $body;
        $this->userAgent = $userAgent;
        $this->contextId = $contextId;
        $this->deliveryId = $deliveryId;
    }

    public function handle(): void
    {
        // 1 outside of a worker (tests), where there is no queued job behind it.
        $attempt = (int) $this->attempts();
        $result = WebhookSender::send($this->url, $this->secret, $this->event, $this->body, $this->userAgent, $this->deliveryId, $attempt);
        if ($this->contextId) {
            DeliveryLog::record($this->contextId, $this->deliveryId, $this->event, $this->url, $result, $attempt);
        }
        if (!$result['ok']) {
            // Failing the attempt makes the queue try again, and keeps the last failure.
            throw new JobException(sprintf('%s webhook to %s: status %d %s', $this->event, WebhookSender::logTarget($this->url), $result['statusCode'], $result['error']));
        }
    }
}
