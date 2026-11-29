<?php

/**
 * @file plugins/generic/ojsbrWebhook/OjsbrWebhookPlugin.php
 *
 * Copyright (c) 2026 OJSBR (https://ojsbr.com)
 * Distributed under the GNU GPL v3. For full terms see the file docs/COPYING.
 *
 * @class OjsbrWebhookPlugin
 *
 * @brief Sends webhooks on submission, review, editorial decision, publication and issue events.
 */

namespace APP\plugins\generic\ojsbrWebhook;

use APP\core\Application;
use APP\facades\Repo;
use APP\issue\Issue;
use APP\notification\NotificationManager;
use APP\plugins\generic\ojsbrWebhook\jobs\SendWebhook;
use APP\publication\Publication;
use APP\submission\Submission;
use Illuminate\Support\Facades\Event;
use PKP\core\JSONMessage;
use PKP\core\PKPApplication;
use PKP\db\DAORegistry;
use PKP\linkAction\LinkAction;
use PKP\linkAction\request\AjaxModal;
use PKP\log\event\EventLogEntry;
use PKP\log\event\PKPSubmissionEventLogEntry;
use PKP\observers\events\DecisionAdded;
use PKP\observers\events\SubmissionSubmitted;
use PKP\plugins\GenericPlugin;
use PKP\plugins\Hook;
use PKP\submission\reviewAssignment\ReviewAssignment;
use PKP\submissionFile\SubmissionFile;
use Throwable;

class OjsbrWebhookPlugin extends GenericPlugin
{
    /** The two events of the first versions; the full list is in WebhookEvents. */
    public const EVENT_SUBMISSION_CREATED = WebhookEvents::SUBMISSION_CREATED;
    public const EVENT_PUBLICATION_CREATED = WebhookEvents::PUBLICATION_CREATED;

    public const SETTING_ENDPOINTS = 'webhookEndpoints';

    /** Entries of the submission event log that become webhooks. */
    public const LOG_EVENTS = [
        PKPSubmissionEventLogEntry::SUBMISSION_LOG_REVIEW_ASSIGN => WebhookEvents::REVIEW_ASSIGNED,
        PKPSubmissionEventLogEntry::SUBMISSION_LOG_REVIEW_ACCEPT => WebhookEvents::REVIEW_ACCEPTED,
        PKPSubmissionEventLogEntry::SUBMISSION_LOG_REVIEW_DECLINE => WebhookEvents::REVIEW_DECLINED,
        PKPSubmissionEventLogEntry::SUBMISSION_LOG_REVIEW_READY => WebhookEvents::REVIEW_SUBMITTED,
        PKPSubmissionEventLogEntry::SUBMISSION_LOG_REVIEW_CONFIRMED => WebhookEvents::REVIEW_CONFIRMED,
        PKPSubmissionEventLogEntry::SUBMISSION_LOG_REVIEW_CLEAR => WebhookEvents::REVIEW_CANCELLED,
        PKPSubmissionEventLogEntry::SUBMISSION_LOG_REVIEW_REINSTATED => WebhookEvents::REVIEW_REINSTATED,
        PKPSubmissionEventLogEntry::SUBMISSION_LOG_ADD_PARTICIPANT => WebhookEvents::PARTICIPANT_ASSIGNED,
        PKPSubmissionEventLogEntry::SUBMISSION_LOG_REMOVE_PARTICIPANT => WebhookEvents::PARTICIPANT_REMOVED,
    ];

    /** @var array<string, bool> Events already queued in this request. */
    private array $queuedEvents = [];

    /** Laravel listeners are global: they are added once even if the plugin is registered again. */
    private static bool $listening = false;

    /**
     * @copydoc Plugin::register()
     *
     * @param null|mixed $mainContextId
     */
    public function register($category, $path, $mainContextId = null)
    {
        $success = parent::register($category, $path, $mainContextId);

        // Submissions and publications are also created by imports, the API and scheduled
        // tasks, where there is no journal in the request: the hooks are always added and
        // each callback checks whether the plugin is on in the journal of the entity.
        if ($success && !Application::isUnderMaintenance()) {
            Hook::add('Submission::add', [$this, 'handleSubmissionAdd']);
            Hook::add('Submission::updateStatus', [$this, 'handleSubmissionUpdateStatus']);
            Hook::add('Submission::delete::before', [$this, 'handleSubmissionDelete']);
            Hook::add('SubmissionFile::add', [$this, 'handleSubmissionFileAdd']);
            Hook::add('EventLog::add', [$this, 'handleEventLogAdd']);
            Hook::add('Publication::publish', [$this, 'handlePublicationPublish']);
            Hook::add('Publication::unpublish', [$this, 'handlePublicationUnpublish']);
            Hook::add('Publication::version', [$this, 'handlePublicationVersion']);
            Hook::add('IssueGridHandler::publishIssue', [$this, 'handleIssuePublish']);
            Hook::add('IssueGridHandler::unpublishIssue', [$this, 'handleIssueUnpublish']);
            $this->listen();
        }

        return $success;
    }

    /**
     * The application events that have no hook: the author finishing the submission and
     * the editorial decisions.
     */
    protected function listen(): void
    {
        if (self::$listening) {
            return;
        }
        self::$listening = true;
        Event::listen(SubmissionSubmitted::class, fn (SubmissionSubmitted $event) => $this->handleSubmissionSubmitted($event));
        Event::listen(DecisionAdded::class, fn (DecisionAdded $event) => $this->handleDecisionAdded($event));
    }

    /**
     * @copydoc Plugin::getDisplayName()
     */
    public function getDisplayName()
    {
        return __('plugins.generic.ojsbrWebhook.displayName');
    }

    /**
     * @copydoc Plugin::getDescription()
     */
    public function getDescription()
    {
        return __('plugins.generic.ojsbrWebhook.description');
    }

    /**
     * @copydoc Plugin::getActions()
     */
    public function getActions($request, $actionArgs)
    {
        $actions = parent::getActions($request, $actionArgs);
        if (!$this->getEnabled()) {
            return $actions;
        }

        $router = $request->getRouter();
        array_unshift($actions, new LinkAction(
            'settings',
            new AjaxModal(
                $router->url($request, null, null, 'manage', null, ['verb' => 'settings', 'plugin' => $this->getName(), 'category' => 'generic']),
                $this->getDisplayName()
            ),
            __('manager.plugins.settings')
        ));

        return $actions;
    }

    /**
     * @copydoc Plugin::manage()
     */
    public function manage($args, $request)
    {
        $context = $request->getContext();
        $contextId = $context ? (int) $context->getId() : Application::CONTEXT_SITE;

        switch ($request->getUserVar('verb')) {
            case 'settings':
                $form = new OjsbrWebhookSettingsForm($this, $contextId);
                if (!$request->getUserVar('save')) {
                    $form->initData();
                    return new JSONMessage(true, $form->fetch($request));
                }

                $form->readInputData();
                if (!$form->validate()) {
                    return new JSONMessage(true, $form->fetch($request));
                }

                $form->execute();
                (new NotificationManager())->createTrivialNotification($request->getUser()->getId());
                return new JSONMessage(true);

            case 'test':
                // Sends data out, so it must come from the settings form: a POST with its token.
                if (!$request->isPost() || !$request->checkCSRF()) {
                    return new JSONMessage(false, __('form.csrfInvalid'));
                }
                return $this->testEndpoint($request, $contextId);
        }

        return parent::manage($args, $request);
    }

    /**
     * Sends a sample of an event to one endpoint of the settings form and reports the
     * answer. The sample carries the latest submission of the journal, when there is one,
     * so the receiver sees real data in the shape of a real delivery.
     */
    protected function testEndpoint($request, int $contextId): JSONMessage
    {
        $url = trim((string) $request->getUserVar('url'));
        $event = (string) $request->getUserVar('event');
        if ($url === '') {
            return new JSONMessage(false, __('plugins.generic.ojsbrWebhook.settings.testMissingUrl'));
        }
        if (!WebhookSender::isAllowedUrl($url)) {
            return new JSONMessage(false, __('plugins.generic.ojsbrWebhook.settings.invalidUrl'));
        }
        if (!in_array($event, WebhookEvents::all(), true)) {
            $event = WebhookEvents::SUBMISSION_SUBMITTED;
        }

        $submission = null;
        if ($contextId) {
            try {
                $submission = Repo::submission()->getCollector()
                    ->filterByContextIds([$contextId])
                    ->orderBy(\APP\submission\Collector::ORDERBY_DATE_SUBMITTED)
                    ->limit(1)
                    ->getMany()
                    ->first();
            } catch (Throwable $e) {
                $submission = null;
            }
        }

        $payload = PayloadBuilder::build($event, $contextId, $submission, null, [
            'message' => __('plugins.generic.ojsbrWebhook.settings.testPayloadMessage'),
        ], true);
        $body = self::encode($payload);
        if ($body === null) {
            return new JSONMessage(false, __('plugins.generic.ojsbrWebhook.settings.testEncodeFailed'));
        }

        $result = WebhookSender::send($url, trim((string) $request->getUserVar('secret')), $event, $body, $this->userAgent(), $payload['id']);
        if ($contextId) {
            DeliveryLog::record($contextId, $payload['id'], $event, $url, $result, 1, true);
        }
        if ($result['ok']) {
            return new JSONMessage(true, __('plugins.generic.ojsbrWebhook.settings.testSentStatus', ['status' => $result['statusCode']]));
        }

        return new JSONMessage(false, __('plugins.generic.ojsbrWebhook.settings.testFailedStatus', ['status' => $result['statusCode'], 'error' => $result['error']]));
    }

    //
    // Submission
    //

    /**
     * Hook callback: Submission::add — the author started the wizard, or an import or the
     * API created the submission.
     *
     * @param array $args [Submission]
     */
    public function handleSubmissionAdd($hookName, $args)
    {
        $submission = $args[0] ?? null;
        if ($submission instanceof Submission) {
            $this->queue(WebhookEvents::SUBMISSION_CREATED, (int) $submission->getData('contextId'), 'submission:' . $submission->getId(), fn () => [$submission, null, []]);
        }

        return Hook::CONTINUE;
    }

    /**
     * Event listener: the author finished the wizard and the submission reached the journal.
     */
    public function handleSubmissionSubmitted(SubmissionSubmitted $event): void
    {
        $submission = $event->submission;
        $this->queue(WebhookEvents::SUBMISSION_SUBMITTED, (int) $event->context->getId(), 'submission:' . $submission->getId(), fn () => [$submission, null, []]);
    }

    /**
     * Hook callback: Submission::updateStatus — called before the new status is saved,
     * and also when it does not change.
     *
     * @param array $args [int &$newStatus, int $status, Submission $submission]
     */
    public function handleSubmissionUpdateStatus($hookName, $args)
    {
        $newStatus = (int) ($args[0] ?? 0);
        $status = (int) ($args[1] ?? 0);
        $submission = $args[2] ?? null;
        if (!$submission instanceof Submission || !$newStatus || $newStatus === $status) {
            return Hook::CONTINUE;
        }

        $this->queue(
            WebhookEvents::SUBMISSION_STATUS_CHANGED,
            (int) $submission->getData('contextId'),
            'submission:' . $submission->getId() . ':' . $status . '>' . $newStatus,
            function () use ($submission, $status, $newStatus) {
                $updated = clone $submission;
                $updated->setData('status', $newStatus);
                return [$updated, null, ['statusChange' => [
                    'previousStatus' => $status,
                    'previousStatusName' => PayloadBuilder::SUBMISSION_STATUSES[$status] ?? null,
                    'status' => $newStatus,
                    'statusName' => PayloadBuilder::SUBMISSION_STATUSES[$newStatus] ?? null,
                ]]];
            }
        );

        return Hook::CONTINUE;
    }

    /**
     * Hook callback: Submission::delete::before — the submission is still in the database.
     *
     * @param array $args [Submission &$submission]
     */
    public function handleSubmissionDelete($hookName, $args)
    {
        $submission = $args[0] ?? null;
        if ($submission instanceof Submission) {
            $this->queue(WebhookEvents::SUBMISSION_DELETED, (int) $submission->getData('contextId'), 'submission:' . $submission->getId(), fn () => [$submission, null, []]);
        }

        return Hook::CONTINUE;
    }

    /**
     * Hook callback: SubmissionFile::add — any file of the submission: of the author, of a
     * revision, of a reviewer, of a discussion, or a copy made when the file moves to the
     * next stage. "file.fileStageName" tells them apart.
     *
     * @param array $args [SubmissionFile]
     */
    public function handleSubmissionFileAdd($hookName, $args)
    {
        $file = $args[0] ?? null;
        if (!$file instanceof SubmissionFile) {
            return Hook::CONTINUE;
        }

        $submission = $this->submission((int) $file->getData('submissionId'));
        if ($submission) {
            $this->queue(WebhookEvents::SUBMISSION_FILE_UPLOADED, (int) $submission->getData('contextId'), 'file:' . $file->getId(), fn () => [$submission, $file, ['file' => PayloadBuilder::fileData($file)]]);
        }

        return Hook::CONTINUE;
    }

    //
    // Editorial workflow and review
    //

    /**
     * Event listener: an editorial decision or a recommendation was recorded.
     */
    public function handleDecisionAdded(DecisionAdded $event): void
    {
        $decision = $event->decision;
        $type = $event->decisionType;
        $isRecommendation = Repo::decision()->isRecommendation($type->getDecision());
        $submission = $this->submission((int) $event->submission->getId()) ?? $event->submission;
        $stageId = (int) $decision->getData('stageId');

        $this->queue(
            $isRecommendation ? WebhookEvents::DECISION_RECOMMENDED : WebhookEvents::DECISION_RECORDED,
            (int) $event->context->getId(),
            'decision:' . $decision->getId(),
            fn () => [$submission, $decision, ['decision' => [
                'id' => (int) $decision->getId(),
                'decision' => (int) $type->getDecision(),
                'type' => substr((string) strrchr('\\' . get_class($type), '\\'), 1),
                'label' => $type->getLabel(),
                'isRecommendation' => $isRecommendation,
                'stageId' => $stageId,
                'stageName' => PayloadBuilder::STAGES[$stageId] ?? null,
                'reviewRoundId' => $decision->getData('reviewRoundId') ? (int) $decision->getData('reviewRoundId') : null,
                'round' => $decision->getData('round') ? (int) $decision->getData('round') : null,
                'newStatus' => $type->getNewStatus(),
                'newStageId' => $this->attempt(fn () => $type->getNewStageId($submission, $decision->getData('reviewRoundId') ? (int) $decision->getData('reviewRoundId') : null)),
                'dateDecided' => $decision->getData('dateDecided'),
                'editor' => PayloadBuilder::userData($event->editor),
            ]]]
        );
    }

    /**
     * Hook callback: EventLog::add — the review steps and the participants of a submission
     * have no hook of their own, but each one is written to the submission event log.
     *
     * @param array $args [EventLogEntry]
     */
    public function handleEventLogAdd($hookName, $args)
    {
        $entry = $args[0] ?? null;
        if (!$entry instanceof EventLogEntry || (int) $entry->getData('assocType') !== PKPApplication::ASSOC_TYPE_SUBMISSION) {
            return Hook::CONTINUE;
        }
        $event = self::LOG_EVENTS[(int) $entry->getData('eventType')] ?? null;
        $submission = $event ? $this->submission((int) $entry->getData('assocId')) : null;
        if (!$event || !$submission) {
            return Hook::CONTINUE;
        }
        $contextId = (int) $submission->getData('contextId');

        if (str_starts_with($event, 'participant.')) {
            $this->queue($event, $contextId, 'log:' . $entry->getId(), function () use ($submission, $entry) {
                $user = $entry->getData('username') ? Repo::user()->getByUsername((string) $entry->getData('username'), true) : null;
                $userGroupName = $entry->getData('userGroupName');
                return [$submission, null, ['participant' => [
                    'user' => $user ? PayloadBuilder::userData($user) : null,
                    'fullName' => $entry->getData('userFullName'),
                    'username' => $entry->getData('username'),
                    'userGroupName' => is_array($userGroupName) ? $this->localized($userGroupName) : $userGroupName,
                    'userGroupNames' => is_array($userGroupName) ? $userGroupName : null,
                ]]];
            });
            return Hook::CONTINUE;
        }

        $review = $this->reviewAssignment($entry, $submission);
        if ($review) {
            $this->queue($event, $contextId, 'review:' . $review->getId(), fn () => [$submission, $review, ['review' => PayloadBuilder::reviewData($review)]]);
        }

        return Hook::CONTINUE;
    }

    /**
     * The review assignment of a log entry. The confirmation by the editor does not name
     * it: that one is the review of the round acknowledged last.
     */
    protected function reviewAssignment(EventLogEntry $entry, Submission $submission): ?ReviewAssignment
    {
        /** @var \PKP\submission\reviewAssignment\ReviewAssignmentDAO $dao */
        $dao = DAORegistry::getDAO('ReviewAssignmentDAO');
        $id = (int) ($entry->getData('reviewAssignmentId') ?: $entry->getData('reviewAssignment'));
        if ($id) {
            $review = $dao->getById($id);
            return $review instanceof ReviewAssignment && (int) $review->getSubmissionId() === (int) $submission->getId() ? $review : null;
        }

        $latest = null;
        foreach ($dao->getBySubmissionId($submission->getId()) as $review) {
            if (!$review->getDateAcknowledged() || ($entry->getData('round') && (int) $review->getRound() !== (int) $entry->getData('round'))) {
                continue;
            }
            if (!$latest || strtotime((string) $review->getDateAcknowledged()) >= strtotime((string) $latest->getDateAcknowledged())) {
                $latest = $review;
            }
        }

        return $latest;
    }

    //
    // Publication
    //

    /**
     * Hook callback: Publication::publish
     *
     * @param array $args [Publication $newPublication, Publication $publication, Submission $submission]
     */
    public function handlePublicationPublish($hookName, $args)
    {
        $publication = $args[0] ?? null;
        // Scheduled in a future issue: not public yet, so nothing to announce.
        if (!$publication instanceof Publication || (int) $publication->getData('status') !== Submission::STATUS_PUBLISHED) {
            return Hook::CONTINUE;
        }
        $this->queuePublication(WebhookEvents::PUBLICATION_CREATED, $publication, $args[2] ?? null);

        return Hook::CONTINUE;
    }

    /**
     * Hook callback: Publication::unpublish
     *
     * @param array $args [Publication $newPublication, Publication $publication, Submission $submission]
     */
    public function handlePublicationUnpublish($hookName, $args)
    {
        $publication = $args[0] ?? null;
        $previous = $args[1] ?? null;
        // Taking a scheduled article out of an issue that was never published is not news.
        if ($publication instanceof Publication && (!$previous instanceof Publication || (int) $previous->getData('status') === Submission::STATUS_PUBLISHED)) {
            $this->queuePublication(WebhookEvents::PUBLICATION_UNPUBLISHED, $publication, $args[2] ?? null);
        }

        return Hook::CONTINUE;
    }

    /**
     * Hook callback: Publication::version — a new version of a published article.
     *
     * @param array $args [Publication $newPublication, Publication $publication]
     */
    public function handlePublicationVersion($hookName, $args)
    {
        $publication = $args[0] ?? null;
        $previous = $args[1] ?? null;
        if ($publication instanceof Publication) {
            $this->queuePublication(WebhookEvents::PUBLICATION_VERSION_CREATED, $publication, null, [
                'previousPublicationId' => $previous instanceof Publication ? (int) $previous->getId() : null,
            ]);
        }

        return Hook::CONTINUE;
    }

    protected function queuePublication(string $event, Publication $publication, $submission, array $more = []): void
    {
        $submission = $submission instanceof Submission ? $submission : $this->submission((int) $publication->getData('submissionId'));
        if (!$submission) {
            return;
        }
        $this->queue($event, (int) $submission->getData('contextId'), 'publication:' . $publication->getId(), fn () => [
            $submission,
            $publication,
            ['publication' => array_merge(PayloadBuilder::publicationData($publication), $more)],
        ]);
    }

    //
    // Issues
    //

    /**
     * Hook callback: IssueGridHandler::publishIssue — the issue is about to be saved as
     * published. Each article it publishes sends its own "publication.created".
     *
     * @param array $args [Issue &$issue]
     */
    public function handleIssuePublish($hookName, $args)
    {
        $issue = $args[0] ?? null;
        if ($issue instanceof Issue) {
            $this->queueIssue(WebhookEvents::ISSUE_PUBLISHED, $issue, true);
        }

        return Hook::CONTINUE;
    }

    /**
     * Hook callback: IssueGridHandler::unpublishIssue — called before the issue is saved.
     *
     * @param array $args [Issue &$issue]
     */
    public function handleIssueUnpublish($hookName, $args)
    {
        $issue = $args[0] ?? null;
        if ($issue instanceof Issue) {
            $this->queueIssue(WebhookEvents::ISSUE_UNPUBLISHED, $issue, false);
        }

        return Hook::CONTINUE;
    }

    protected function queueIssue(string $event, Issue $issue, bool $published): void
    {
        $contextId = (int) $issue->getJournalId();
        $this->queue($event, $contextId, 'issue:' . $issue->getId(), fn () => [
            null,
            $issue,
            ['issue' => array_merge(PayloadBuilder::issueData($issue, PayloadBuilder::context($contextId)), ['published' => $published])],
        ]);
    }

    //
    // Delivery
    //

    /**
     * Queues one delivery per active endpoint of the journal that receives the event. The
     * document is only built when some endpoint wants it.
     *
     * @param callable(): array{0: ?Submission, 1: ?object, 2: array} $describe The submission,
     *        the object of the event and the blocks of the event.
     */
    protected function queue(string $event, int $contextId, string $key, callable $describe): void
    {
        $key = $event . ':' . $key;
        if (!$contextId || isset($this->queuedEvents[$key]) || !$this->getEnabled($contextId)) {
            return;
        }

        $endpoints = array_filter(
            $this->getEndpoints($contextId),
            fn (array $endpoint) => $endpoint['active'] && WebhookEvents::matches($endpoint['events'], $event)
        );
        if (!$endpoints) {
            return;
        }
        $this->queuedEvents[$key] = true;

        try {
            [$submission, $object, $extra] = $describe();
            $payload = PayloadBuilder::build($event, $contextId, $submission, $object, $extra);
        } catch (Throwable $e) {
            // A webhook must never break the editorial action that caused it.
            error_log('[ojsbrWebhook] Failed to build the payload of ' . $key . ': ' . $e->getMessage());
            return;
        }

        $body = self::encode($payload);
        if ($body === null) {
            error_log('[ojsbrWebhook] Failed to encode the payload of ' . $key . '.');
            return;
        }

        foreach ($endpoints as $endpoint) {
            dispatch(new SendWebhook($endpoint['url'], $endpoint['secret'], $event, $body, $this->userAgent(), $contextId, $payload['id']));
        }
    }

    /**
     * The endpoints of a journal, or the site-wide ones when the journal has none.
     *
     * @return array<int, array{url: string, secret: string, events: string[], active: bool}>
     */
    public function getEndpoints(int $contextId): array
    {
        $endpoints = self::normalizeEndpoints((string) ($this->getSetting($contextId, self::SETTING_ENDPOINTS) ?: $this->getSetting(Application::CONTEXT_SITE, self::SETTING_ENDPOINTS)));
        if ($endpoints) {
            return $endpoints;
        }

        // Settings of 1.0.0.0: one URL and secret, for the two events of that version.
        $url = trim((string) ($this->getSetting($contextId, 'webhookUrl') ?: $this->getSetting(Application::CONTEXT_SITE, 'webhookUrl')));
        if ($url === '' || !WebhookSender::isAllowedUrl($url)) {
            return [];
        }

        return [[
            'url' => $url,
            'secret' => (string) ($this->getSetting($contextId, 'webhookSecret') ?: $this->getSetting(Application::CONTEXT_SITE, 'webhookSecret')),
            'events' => [WebhookEvents::SUBMISSION_CREATED, WebhookEvents::PUBLICATION_CREATED],
            'active' => true,
        ]];
    }

    /**
     * The stored endpoints, without entries that have no http(s) URL or no known event.
     * Endpoints saved before "active" existed are active.
     *
     * @return array<int, array{url: string, secret: string, events: string[], active: bool}>
     */
    public static function normalizeEndpoints(string $json): array
    {
        $decoded = json_decode($json, true);
        $endpoints = [];
        foreach (is_array($decoded) ? $decoded : [] as $endpoint) {
            if (!is_array($endpoint) || !is_array($endpoint['events'] ?? null) || !WebhookSender::isAllowedUrl((string) ($endpoint['url'] ?? ''))) {
                continue;
            }
            $events = WebhookEvents::normalize($endpoint['events']);
            if ($events) {
                $endpoints[] = [
                    'url' => trim((string) $endpoint['url']),
                    'secret' => (string) ($endpoint['secret'] ?? ''),
                    'events' => $events,
                    'active' => (bool) ($endpoint['active'] ?? true),
                ];
            }
        }

        return $endpoints;
    }

    protected function submission(int $submissionId): ?Submission
    {
        return $submissionId ? $this->attempt(fn () => Repo::submission()->get($submissionId)) : null;
    }

    /**
     * The value of a multilingual field in the locale of the interface, or the first one.
     */
    protected function localized(array $values)
    {
        $locale = $this->attempt(fn () => \PKP\facades\Locale::getLocale());

        return $values[$locale] ?? (reset($values) ?: null);
    }

    protected function attempt(callable $callback)
    {
        try {
            return $callback();
        } catch (Throwable $e) {
            return null;
        }
    }

    protected function userAgent(): string
    {
        $version = $this->getCurrentVersion();

        return 'OJSBR-Webhook/' . ($version ? $version->getVersionString() : '1');
    }

    protected static function encode(array $payload): ?string
    {
        $body = json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE);

        return $body === false ? null : $body;
    }
}

if (!PKP_STRICT_MODE) {
    class_alias('\APP\plugins\generic\ojsbrWebhook\OjsbrWebhookPlugin', '\OjsbrWebhookPlugin');
}
