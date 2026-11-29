<?php

/**
 * @file plugins/generic/ojsbrWebhook/WebhookEvents.php
 *
 * Copyright (c) 2026 OJSBR (https://ojsbr.com)
 * Distributed under the GNU GPL v3. For full terms see the file docs/COPYING.
 *
 * @class WebhookEvents
 *
 * @brief The events the plugin can send, grouped as the settings form shows them.
 */

namespace APP\plugins\generic\ojsbrWebhook;

class WebhookEvents
{
    /** Every event, including the ones of future versions of the plugin. */
    public const ALL = '*';

    // Submission
    public const SUBMISSION_CREATED = 'submission.created';
    public const SUBMISSION_SUBMITTED = 'submission.submitted';
    public const SUBMISSION_STATUS_CHANGED = 'submission.status_changed';
    public const SUBMISSION_DELETED = 'submission.deleted';
    public const SUBMISSION_FILE_UPLOADED = 'submission.file_uploaded';

    // Editorial workflow
    public const DECISION_RECORDED = 'decision.recorded';
    public const DECISION_RECOMMENDED = 'decision.recommended';
    public const PARTICIPANT_ASSIGNED = 'participant.assigned';
    public const PARTICIPANT_REMOVED = 'participant.removed';

    // Review
    public const REVIEW_ASSIGNED = 'review.assigned';
    public const REVIEW_ACCEPTED = 'review.accepted';
    public const REVIEW_DECLINED = 'review.declined';
    public const REVIEW_SUBMITTED = 'review.submitted';
    public const REVIEW_CANCELLED = 'review.cancelled';
    public const REVIEW_REINSTATED = 'review.reinstated';
    public const REVIEW_CONFIRMED = 'review.confirmed';

    // Publication
    public const PUBLICATION_CREATED = 'publication.created';
    public const PUBLICATION_UNPUBLISHED = 'publication.unpublished';
    public const PUBLICATION_VERSION_CREATED = 'publication.version_created';

    // Issues
    public const ISSUE_PUBLISHED = 'issue.published';
    public const ISSUE_UNPUBLISHED = 'issue.unpublished';

    /**
     * The groups of the settings form: locale key of the group => event => locale key of the event.
     *
     * @var array<string, array<string, string>>
     */
    public const GROUPS = [
        'plugins.generic.ojsbrWebhook.group.submission' => [
            self::SUBMISSION_CREATED => 'plugins.generic.ojsbrWebhook.event.submissionCreated',
            self::SUBMISSION_SUBMITTED => 'plugins.generic.ojsbrWebhook.event.submissionSubmitted',
            self::SUBMISSION_STATUS_CHANGED => 'plugins.generic.ojsbrWebhook.event.submissionStatusChanged',
            self::SUBMISSION_FILE_UPLOADED => 'plugins.generic.ojsbrWebhook.event.submissionFileUploaded',
            self::SUBMISSION_DELETED => 'plugins.generic.ojsbrWebhook.event.submissionDeleted',
        ],
        'plugins.generic.ojsbrWebhook.group.editorial' => [
            self::DECISION_RECORDED => 'plugins.generic.ojsbrWebhook.event.decisionRecorded',
            self::DECISION_RECOMMENDED => 'plugins.generic.ojsbrWebhook.event.decisionRecommended',
            self::PARTICIPANT_ASSIGNED => 'plugins.generic.ojsbrWebhook.event.participantAssigned',
            self::PARTICIPANT_REMOVED => 'plugins.generic.ojsbrWebhook.event.participantRemoved',
        ],
        'plugins.generic.ojsbrWebhook.group.review' => [
            self::REVIEW_ASSIGNED => 'plugins.generic.ojsbrWebhook.event.reviewAssigned',
            self::REVIEW_ACCEPTED => 'plugins.generic.ojsbrWebhook.event.reviewAccepted',
            self::REVIEW_DECLINED => 'plugins.generic.ojsbrWebhook.event.reviewDeclined',
            self::REVIEW_SUBMITTED => 'plugins.generic.ojsbrWebhook.event.reviewSubmitted',
            self::REVIEW_CONFIRMED => 'plugins.generic.ojsbrWebhook.event.reviewConfirmed',
            self::REVIEW_CANCELLED => 'plugins.generic.ojsbrWebhook.event.reviewCancelled',
            self::REVIEW_REINSTATED => 'plugins.generic.ojsbrWebhook.event.reviewReinstated',
        ],
        'plugins.generic.ojsbrWebhook.group.publication' => [
            self::PUBLICATION_CREATED => 'plugins.generic.ojsbrWebhook.event.publicationCreated',
            self::PUBLICATION_UNPUBLISHED => 'plugins.generic.ojsbrWebhook.event.publicationUnpublished',
            self::PUBLICATION_VERSION_CREATED => 'plugins.generic.ojsbrWebhook.event.publicationVersionCreated',
        ],
        'plugins.generic.ojsbrWebhook.group.issue' => [
            self::ISSUE_PUBLISHED => 'plugins.generic.ojsbrWebhook.event.issuePublished',
            self::ISSUE_UNPUBLISHED => 'plugins.generic.ojsbrWebhook.event.issueUnpublished',
        ],
    ];

    /**
     * Every concrete event, in the order of the form.
     *
     * @return string[]
     */
    public static function all(): array
    {
        return array_merge(...array_map('array_keys', array_values(self::GROUPS)));
    }

    /**
     * Whether an endpoint may subscribe to the value: a known event or the wildcard.
     */
    public static function isSubscribable(string $event): bool
    {
        return $event === self::ALL || in_array($event, self::all(), true);
    }

    /**
     * Whether the events of an endpoint include the event.
     *
     * @param string[] $subscribed
     */
    public static function matches(array $subscribed, string $event): bool
    {
        return in_array(self::ALL, $subscribed, true) || in_array($event, $subscribed, true);
    }

    /**
     * The known events of a list, wildcard first, in the order of the form and without repetition.
     *
     * @return string[]
     */
    public static function normalize(array $events): array
    {
        $events = array_map('strval', array_filter($events, 'is_scalar'));
        $known = array_values(array_intersect(self::all(), $events));

        return in_array(self::ALL, $events, true) ? array_merge([self::ALL], $known) : $known;
    }
}
