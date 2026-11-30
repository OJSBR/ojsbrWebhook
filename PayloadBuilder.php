<?php

/**
 * @file plugins/generic/ojsbrWebhook/PayloadBuilder.php
 *
 * Copyright (c) 2026 OJSBR (https://ojsbr.com)
 * Distributed under the GNU GPL v3. For full terms see the file docs/COPYING.
 *
 * @class PayloadBuilder
 *
 * @brief The JSON document of an event: who, where, which submission, what happened,
 *        and the raw data of the object, as version 1 of the plugin sent it.
 */

namespace APP\plugins\generic\ojsbrWebhook;

use APP\core\Application;
use APP\facades\Repo;
use APP\issue\Issue;
use APP\publication\Publication;
use APP\submission\Submission;
use PKP\context\Context;
use PKP\core\PKPApplication;
use PKP\submission\reviewAssignment\ReviewAssignment;
use PKP\submissionFile\SubmissionFile;
use PKP\user\User;
use Throwable;

class PayloadBuilder
{
    /** Version of the structure of the document; 1 had only event, occurredAt, contextId, baseUrl and object. */
    public const PAYLOAD_VERSION = 2;

    public const SUBMISSION_STATUSES = [
        Submission::STATUS_QUEUED => 'queued',
        Submission::STATUS_PUBLISHED => 'published',
        Submission::STATUS_DECLINED => 'declined',
        Submission::STATUS_SCHEDULED => 'scheduled',
    ];

    public const STAGES = [
        WORKFLOW_STAGE_ID_SUBMISSION => 'submission',
        WORKFLOW_STAGE_ID_INTERNAL_REVIEW => 'internalReview',
        WORKFLOW_STAGE_ID_EXTERNAL_REVIEW => 'review',
        WORKFLOW_STAGE_ID_EDITING => 'copyediting',
        WORKFLOW_STAGE_ID_PRODUCTION => 'production',
    ];

    public const REVIEW_METHODS = [
        ReviewAssignment::SUBMISSION_REVIEW_METHOD_ANONYMOUS => 'anonymous',
        ReviewAssignment::SUBMISSION_REVIEW_METHOD_DOUBLEANONYMOUS => 'doubleAnonymous',
        ReviewAssignment::SUBMISSION_REVIEW_METHOD_OPEN => 'open',
    ];

    public const REVIEW_RECOMMENDATIONS = [
        ReviewAssignment::SUBMISSION_REVIEWER_RECOMMENDATION_ACCEPT => 'accept',
        ReviewAssignment::SUBMISSION_REVIEWER_RECOMMENDATION_PENDING_REVISIONS => 'pendingRevisions',
        ReviewAssignment::SUBMISSION_REVIEWER_RECOMMENDATION_RESUBMIT_HERE => 'resubmitHere',
        ReviewAssignment::SUBMISSION_REVIEWER_RECOMMENDATION_RESUBMIT_ELSEWHERE => 'resubmitElsewhere',
        ReviewAssignment::SUBMISSION_REVIEWER_RECOMMENDATION_DECLINE => 'decline',
        ReviewAssignment::SUBMISSION_REVIEWER_RECOMMENDATION_SEE_COMMENTS => 'seeComments',
    ];

    public const FILE_STAGES = [
        SubmissionFile::SUBMISSION_FILE_SUBMISSION => 'submission',
        SubmissionFile::SUBMISSION_FILE_NOTE => 'note',
        SubmissionFile::SUBMISSION_FILE_REVIEW_FILE => 'reviewFile',
        SubmissionFile::SUBMISSION_FILE_REVIEW_ATTACHMENT => 'reviewAttachment',
        SubmissionFile::SUBMISSION_FILE_FINAL => 'final',
        SubmissionFile::SUBMISSION_FILE_COPYEDIT => 'copyedit',
        SubmissionFile::SUBMISSION_FILE_PROOF => 'proof',
        SubmissionFile::SUBMISSION_FILE_PRODUCTION_READY => 'productionReady',
        SubmissionFile::SUBMISSION_FILE_ATTACHMENT => 'attachment',
        SubmissionFile::SUBMISSION_FILE_REVIEW_REVISION => 'reviewRevision',
        SubmissionFile::SUBMISSION_FILE_DEPENDENT => 'dependent',
        SubmissionFile::SUBMISSION_FILE_QUERY => 'query',
        SubmissionFile::SUBMISSION_FILE_INTERNAL_REVIEW_FILE => 'internalReviewFile',
        SubmissionFile::SUBMISSION_FILE_INTERNAL_REVIEW_REVISION => 'internalReviewRevision',
    ];

    /**
     * The whole document of an event.
     *
     * @param ?object $object The object of version 1 of the payload, sent again in "object".
     * @param array $extra Blocks of the event ("decision", "review"...), merged at the top level.
     */
    public static function build(string $event, int $contextId, ?Submission $submission = null, ?object $object = null, array $extra = [], bool $test = false): array
    {
        $request = Application::get()->getRequest();
        $context = self::context($contextId);

        $payload = [
            'id' => self::uuid(),
            'event' => $event,
            'payloadVersion' => self::PAYLOAD_VERSION,
            'occurredAt' => gmdate('c'),
            'test' => $test,
            'contextId' => $contextId ?: null,
            'baseUrl' => self::attempt(fn () => $request->getBaseUrl()),
            'context' => $context ? self::contextData($context) : null,
            'actor' => self::actor(),
            'submission' => $submission ? self::submissionData($submission, $context) : null,
        ];
        $payload = array_merge($payload, $extra);

        $object ??= $submission;
        $payload['object'] = $object ? self::objectData($object, $contextId) : null;

        return $payload;
    }

    /**
     * The object as version 1 sent it: id, class and all of its data.
     */
    public static function objectData(object $object, int $contextId): array
    {
        return [
            'id' => method_exists($object, 'getId') ? $object->getId() : null,
            'class' => get_class($object),
            'submissionId' => method_exists($object, 'getData') ? (self::int($object->getData('submissionId')) ?: null) : null,
            'contextId' => $contextId ?: null,
            'data' => method_exists($object, 'getAllData') ? $object->getAllData() : [],
        ];
    }

    public static function contextData(Context $context): array
    {
        $request = Application::get()->getRequest();

        return [
            'id' => (int) $context->getId(),
            'path' => $context->getPath(),
            'name' => $context->getLocalizedName(),
            'acronym' => $context->getLocalizedData('acronym'),
            'url' => self::attempt(fn () => $request->getDispatcher()->url($request, PKPApplication::ROUTE_PAGE, $context->getPath())),
        ];
    }

    /**
     * Who did it: the user of the request, or nobody for scheduled tasks and the CLI.
     */
    public static function actor(): ?array
    {
        $user = self::attempt(fn () => Application::get()->getRequest()->getUser());

        return $user instanceof User ? self::userData($user) : null;
    }

    public static function userData(User $user): array
    {
        return [
            'id' => (int) $user->getId(),
            'username' => $user->getUsername(),
            'fullName' => $user->getFullName(),
            'email' => $user->getEmail(),
            'orcid' => $user->getData('orcid') ?: null,
        ];
    }

    /**
     * The submission as an integration needs it: where it is, its title, its authors and its links.
     */
    public static function submissionData(Submission $submission, ?Context $context = null): array
    {
        $publication = $submission->getCurrentPublication();
        $status = self::int($submission->getData('status'));
        $stageId = self::int($submission->getData('stageId'));
        $progress = (string) $submission->getData('submissionProgress');

        return [
            'id' => (int) $submission->getId(),
            'contextId' => self::int($submission->getData('contextId')),
            'locale' => $submission->getData('locale'),
            'status' => $status,
            'statusName' => self::SUBMISSION_STATUSES[$status] ?? null,
            'stageId' => $stageId,
            'stageName' => self::STAGES[$stageId] ?? null,
            // Empty once the author has finished the wizard; the step of the wizard otherwise.
            'submissionProgress' => $progress,
            'isSubmitted' => $progress === '',
            'dateSubmitted' => $submission->getData('dateSubmitted'),
            'dateLastActivity' => $submission->getData('dateLastActivity'),
            'sectionId' => $publication ? self::int($publication->getData('sectionId')) : null,
            'title' => $publication ? self::attempt(fn () => $publication->getLocalizedFullTitle(null, 'text')) : null,
            'titles' => $publication ? $publication->getData('title') : null,
            'currentPublication' => $publication ? self::publicationData($publication) : null,
            'authors' => $publication ? self::authors($publication) : [],
            'urls' => $context ? self::submissionUrls($submission, $context) : null,
        ];
    }

    public static function publicationData(Publication $publication): array
    {
        return [
            'id' => (int) $publication->getId(),
            'version' => self::int($publication->getData('version')),
            'status' => self::int($publication->getData('status')),
            'statusName' => self::SUBMISSION_STATUSES[self::int($publication->getData('status'))] ?? null,
            'datePublished' => $publication->getData('datePublished'),
            'issueId' => self::int($publication->getData('issueId')),
            'sectionId' => self::int($publication->getData('sectionId')),
            'doi' => self::attempt(fn () => $publication->getDoi()),
            'title' => self::attempt(fn () => $publication->getLocalizedFullTitle(null, 'text')),
            'urlPath' => $publication->getData('urlPath'),
        ];
    }

    /**
     * @return array<int, array>
     */
    public static function authors(Publication $publication): array
    {
        $authors = [];
        foreach ($publication->getData('authors') ?? [] as $author) {
            $authors[] = [
                'id' => (int) $author->getId(),
                'givenName' => $author->getLocalizedGivenName(),
                'familyName' => $author->getLocalizedFamilyName(),
                'fullName' => $author->getFullName(),
                'email' => $author->getData('email'),
                'orcid' => $author->getData('orcid') ?: null,
                'affiliation' => self::attempt(fn () => $author->getLocalizedAffiliationNamesAsString()) ?: null,
                'country' => $author->getData('country') ?: null,
                'isPrimaryContact' => (int) $author->getId() === self::int($publication->getData('primaryContactId')),
                'includeInBrowse' => (bool) $author->getData('includeInBrowse'),
            ];
        }

        return $authors;
    }

    /**
     * Links to the submission in the back end and, when it is public, on the site.
     */
    public static function submissionUrls(Submission $submission, Context $context): ?array
    {
        return self::attempt(function () use ($submission, $context) {
            $request = Application::get()->getRequest();
            $dispatcher = $request->getDispatcher();
            if (!$dispatcher) {
                return null;
            }
            $id = (int) $submission->getId();
            $url = fn (string $page, string $op, array $path) => $dispatcher->url($request, PKPApplication::ROUTE_PAGE, $context->getPath(), $page, $op, $path);

            return [
                'workflow' => $url('workflow', 'access', [$id]),
                'authorDashboard' => $url('authorDashboard', 'submission', [$id]),
                'public' => (int) $submission->getData('status') === Submission::STATUS_PUBLISHED
                    ? $url('article', 'view', [$submission->getBestId()])
                    : null,
            ];
        });
    }

    public static function reviewData(ReviewAssignment $review): array
    {
        $reviewer = Repo::user()->get((int) $review->getReviewerId(), true);
        $method = self::int($review->getReviewMethod());
        $recommendation = self::int($review->getRecommendation());

        return [
            'id' => (int) $review->getId(),
            'reviewRoundId' => self::int($review->getReviewRoundId()),
            'round' => self::int($review->getRound()),
            'stageId' => self::int($review->getStageId()),
            'stageName' => self::STAGES[self::int($review->getStageId())] ?? null,
            'reviewMethod' => $method,
            'reviewMethodName' => self::REVIEW_METHODS[$method] ?? null,
            'status' => self::int($review->getStatus()),
            'recommendation' => $recommendation,
            'recommendationName' => self::REVIEW_RECOMMENDATIONS[$recommendation] ?? null,
            'declined' => (bool) $review->getDeclined(),
            'cancelled' => (bool) $review->getCancelled(),
            'dateAssigned' => $review->getDateAssigned(),
            'dateResponseDue' => $review->getDateResponseDue(),
            'dateDue' => $review->getDateDue(),
            'dateConfirmed' => $review->getDateConfirmed(),
            'dateCompleted' => $review->getDateCompleted(),
            'dateAcknowledged' => $review->getDateAcknowledged(),
            'reviewer' => $reviewer ? self::userData($reviewer) : null,
        ];
    }

    public static function fileData(SubmissionFile $file): array
    {
        $stage = self::int($file->getData('fileStage'));

        return [
            'id' => (int) $file->getId(),
            'submissionId' => self::int($file->getData('submissionId')),
            'fileStage' => $stage,
            'fileStageName' => self::FILE_STAGES[$stage] ?? null,
            'name' => $file->getLocalizedData('name'),
            'genreId' => self::int($file->getData('genreId')),
            'mimetype' => $file->getData('mimetype'),
            'uploaderUserId' => self::int($file->getData('uploaderUserId')),
            'sourceSubmissionFileId' => self::int($file->getData('sourceSubmissionFileId')),
            'assocType' => self::int($file->getData('assocType')),
            'assocId' => self::int($file->getData('assocId')),
            'createdAt' => $file->getData('createdAt'),
        ];
    }

    public static function issueData(Issue $issue, ?Context $context = null): array
    {
        return [
            'id' => (int) $issue->getId(),
            'volume' => self::int($issue->getVolume()),
            'number' => $issue->getNumber(),
            'year' => self::int($issue->getYear()),
            'title' => $issue->getLocalizedTitle(),
            'identification' => self::attempt(fn () => $issue->getIssueIdentification()),
            'published' => (bool) $issue->getPublished(),
            'datePublished' => $issue->getDatePublished(),
            'doi' => self::attempt(fn () => $issue->getDoi()),
            'url' => $context ? self::attempt(function () use ($issue, $context) {
                $request = Application::get()->getRequest();
                return $request->getDispatcher()->url($request, PKPApplication::ROUTE_PAGE, $context->getPath(), 'issue', 'view', [$issue->getBestIssueId()]);
            }) : null,
        ];
    }

    public static function context(int $contextId): ?Context
    {
        if (!$contextId) {
            return null;
        }
        $context = self::attempt(fn () => Application::get()->getRequest()->getContext());
        if ($context instanceof Context && (int) $context->getId() === $contextId) {
            return $context;
        }

        return self::attempt(fn () => Application::getContextDAO()->getById($contextId));
    }

    /**
     * A random UUID (version 4): the same for every endpoint of one event, so a
     * receiver can recognise a repeated delivery.
     */
    public static function uuid(): string
    {
        $bytes = random_bytes(16);
        $bytes[6] = chr((ord($bytes[6]) & 0x0f) | 0x40);
        $bytes[8] = chr((ord($bytes[8]) & 0x3f) | 0x80);

        return vsprintf('%s%s-%s-%s-%s-%s%s%s', str_split(bin2hex($bytes), 4));
    }

    protected static function int($value): ?int
    {
        return $value === null || $value === '' ? null : (int) $value;
    }

    /**
     * Runs a part of the document that may fail outside of a web request (queue, CLI):
     * a missing link must not cost the whole delivery.
     */
    protected static function attempt(callable $callback)
    {
        try {
            return $callback();
        } catch (Throwable $e) {
            return null;
        }
    }
}
