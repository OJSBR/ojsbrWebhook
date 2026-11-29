<?php

/**
 * @file plugins/generic/ojsbrWebhook/tests/WebhookTest.php
 *
 * Copyright (c) 2026 OJSBR (https://ojsbr.com)
 * Distributed under the GNU GPL v3. For full terms see the file docs/COPYING.
 *
 * @class WebhookTest
 *
 * @brief Where webhooks may go and how they are signed, delivered, queued and
 *        configured.
 */

namespace APP\plugins\generic\ojsbrWebhook\tests;

use APP\plugins\generic\ojsbrWebhook\jobs\SendWebhook;
use APP\plugins\generic\ojsbrWebhook\OjsbrWebhookPlugin;
use APP\plugins\generic\ojsbrWebhook\OjsbrWebhookSettingsForm;
use APP\plugins\generic\ojsbrWebhook\PayloadBuilder;
use APP\plugins\generic\ojsbrWebhook\WebhookEvents;
use APP\plugins\generic\ojsbrWebhook\WebhookSender;
use APP\publication\Publication;
use APP\submission\Submission;
use GuzzleHttp\Client;
use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use GuzzleHttp\Psr7\Request as PsrRequest;
use GuzzleHttp\Psr7\Response;
use Illuminate\Support\Facades\Bus;
use PKP\core\PKPRequest;
use PKP\core\Registry;
use PKP\form\validation\FormValidatorCSRF;
use PKP\form\validation\FormValidatorPost;
use PKP\job\exceptions\JobException;
use PKP\observers\events\SubmissionSubmitted;
use PKP\tests\PKPTestCase;

class WebhookTest extends PKPTestCase
{
    /** @var array<int, array> Requests the mocked HTTP client received. */
    protected array $sent = [];

    /**
     * Answers the next requests of the application's HTTP client with the given responses.
     */
    protected function mockHttp(array $responses): void
    {
        $this->sent = [];
        $stack = HandlerStack::create(new MockHandler($responses));
        $stack->push(Middleware::history($this->sent));
        $client = new Client(['handler' => $stack]);
        Registry::set(PKPTestCase::MOCKED_GUZZLE_CLIENT_NAME, $client);
    }

    public function testOnlyAbsoluteHttpUrlsReceiveWebhooks(): void
    {
        $this->assertTrue(WebhookSender::isAllowedUrl('https://hooks.example.org/ojs?token=abc'));
        $this->assertTrue(WebhookSender::isAllowedUrl(' http://10.0.0.5:3333/webhook/ojs '));
        $this->assertFalse(WebhookSender::isAllowedUrl('file:///etc/passwd'));
        $this->assertFalse(WebhookSender::isAllowedUrl('gopher://example.org/'));
        $this->assertFalse(WebhookSender::isAllowedUrl('//example.org/hook'));
        $this->assertFalse(WebhookSender::isAllowedUrl('example.org/hook'));
        $this->assertFalse(WebhookSender::isAllowedUrl(''));
    }

    public function testADeliveryIsSignedAndPostedWithoutFollowingRedirects(): void
    {
        $this->mockHttp([new Response(204)]);
        $body = '{"event":"submission.created"}';

        $result = WebhookSender::send('https://hooks.example.org/ojs', 's3cret', 'submission.created', $body, 'OJSBR-Webhook/1.1.0.0');

        $this->assertSame(['ok' => true, 'statusCode' => 204, 'error' => ''], $result);
        $this->assertCount(1, $this->sent);
        /** @var PsrRequest $request */
        $request = $this->sent[0]['request'];
        $this->assertSame('POST', $request->getMethod());
        $this->assertSame('https://hooks.example.org/ojs', (string) $request->getUri());
        $this->assertSame($body, (string) $request->getBody());
        $this->assertSame('sha256=' . hash_hmac('sha256', $body, 's3cret'), $request->getHeaderLine('X-OJSBR-Webhook-Signature'));
        $this->assertSame('submission.created', $request->getHeaderLine('X-OJSBR-Webhook-Event'));
        $this->assertSame('application/json', $request->getHeaderLine('Content-Type'));
        $this->assertFalse($this->sent[0]['options']['allow_redirects']);
    }

    /**
     * A entrega é feita pelo worker da fila, e lá a requisição não tem router.
     * Montar o cliente HTTP da aplicação lê a versão instalada, que lê o contexto
     * pelo router: sem ele, o job morria com "Call to a member function
     * getContext() on null" e a carga nunca saía — sem erro visível para a
     * revista, só um job falhado.
     *
     * Aqui não há cliente simulado de propósito: o que se quer é justamente o
     * caminho que monta um cliente de verdade. O destino não escuta, então a
     * entrega falha por conexão — o que importa é que ela devolve um resultado
     * em vez de derrubar o processo.
     */
    public function testADeliveryIsAttemptedWhenTheRequestHasNoRouter(): void
    {
        // O registro é de toda a suíte: o que for trocado aqui volta no fim,
        // senão os testes seguintes herdam uma requisição sem router.
        $clienteAnterior = Registry::get(PKPTestCase::MOCKED_GUZZLE_CLIENT_NAME);
        $requisicaoAnterior = Registry::get('request');

        try {
            $semCliente = null;
            Registry::set(PKPTestCase::MOCKED_GUZZLE_CLIENT_NAME, $semCliente);
            $requisicao = new PKPRequest();
            Registry::set('request', $requisicao);
            $this->assertNull($requisicao->getRouter(), 'a requisição do teste não tem router');

            $resultado = WebhookSender::send('http://127.0.0.1:9/ojsbr-webhook-test', '', 'test.event', '{}', 'OJSBR-test/1.0');

            $this->assertIsArray($resultado, 'a entrega devolveu um resultado em vez de derrubar o processo');
            $this->assertFalse($resultado['ok'], 'nada escuta na porta 9');
            $this->assertSame(0, $resultado['statusCode']);
        } finally {
            Registry::set(PKPTestCase::MOCKED_GUZZLE_CLIENT_NAME, $clienteAnterior);
            Registry::set('request', $requisicaoAnterior);
        }
    }

    public function testWithoutASecretNothingIsSigned(): void
    {
        $this->assertArrayNotHasKey('X-OJSBR-Webhook-Signature', WebhookSender::headers('', 'publication.created', '{}', 'UA'));
    }

    public function testNonHttpEndpointsAreNeverRequested(): void
    {
        $this->mockHttp([new Response(200)]);
        $this->assertFalse(WebhookSender::send('file:///etc/passwd', '', 'submission.created', '{}', 'UA')['ok']);
        $this->assertCount(0, $this->sent);
    }

    public function testErrorsNameTheHostOnly(): void
    {
        // An endpoint URL can carry a token in its path or query string.
        $this->assertSame('hooks.example.org', WebhookSender::logTarget('https://hooks.example.org/ojs/SECRET?token=abc'));
        $this->mockHttp([new ConnectException('Could not reach https://hooks.example.org/ojs/SECRET', new PsrRequest('POST', 'https://hooks.example.org/ojs/SECRET'))]);

        $result = WebhookSender::send('https://hooks.example.org/ojs/SECRET', '', 'submission.created', '{}', 'UA');

        $this->assertFalse($result['ok']);
        $this->assertStringNotContainsString('SECRET', $result['error']);
    }

    public function testAFailedDeliveryFailsTheJobSoTheQueueTriesAgain(): void
    {
        $this->mockHttp([new Response(500)]);
        $job = new SendWebhook('https://hooks.example.org/ojs?token=SECRET', '', 'submission.created', '{}', 'UA');

        try {
            $job->handle();
            $this->fail('A 500 answer did not fail the job.');
        } catch (JobException $e) {
            $this->assertStringContainsString('status 500', $e->getMessage());
            $this->assertStringNotContainsString('SECRET', $e->getMessage());
        }
    }

    public function testEndpointsWithoutHttpUrlOrKnownEventsAreDropped(): void
    {
        $json = json_encode([
            ['url' => 'https://a.example.org', 'secret' => 's', 'events' => ['publication.created', 'unknown', 'submission.created']],
            ['url' => '', 'events' => ['submission.created']],
            ['url' => 'ftp://c.example.org', 'events' => ['submission.created']],
            ['url' => 'https://b.example.org', 'events' => ['unknown']],
            ['url' => 'https://d.example.org', 'events' => ['review.submitted', '*'], 'active' => false],
            'not an endpoint',
        ]);

        // Saved before "active" existed: active. Events in the order of the form, wildcard first.
        $this->assertSame([
            ['url' => 'https://a.example.org', 'secret' => 's', 'events' => ['submission.created', 'publication.created'], 'active' => true],
            ['url' => 'https://d.example.org', 'secret' => '', 'events' => ['*', 'review.submitted'], 'active' => false],
        ], OjsbrWebhookPlugin::normalizeEndpoints($json));
        $this->assertSame([], OjsbrWebhookPlugin::normalizeEndpoints('not json'));
    }

    public function testEveryEventHasALabelAndTheWildcardMatchesAll(): void
    {
        $this->assertCount(21, WebhookEvents::all());
        $this->assertSame(WebhookEvents::all(), array_values(array_unique(WebhookEvents::all())));
        $this->assertTrue(WebhookEvents::matches(['*'], WebhookEvents::ISSUE_PUBLISHED));
        $this->assertTrue(WebhookEvents::matches(['submission.submitted'], 'submission.submitted'));
        $this->assertFalse(WebhookEvents::matches(['submission.created'], 'submission.submitted'));
        $this->assertTrue(WebhookEvents::isSubscribable('*'));
        $this->assertFalse(WebhookEvents::isSubscribable('submission.unknown'));
    }

    public function testTheSettingsFormChecksThePostTheTokenAndTheUrls(): void
    {
        $form = new OjsbrWebhookSettingsForm($this->plugin(), 1);
        $checks = array_map('get_class', $form->_checks);
        $this->assertContains(FormValidatorPost::class, $checks);
        $this->assertContains(FormValidatorCSRF::class, $checks);

        $this->assertTrue(OjsbrWebhookSettingsForm::allUrlsAllowed(['https://a.example.org', '', '  ']));
        $this->assertFalse(OjsbrWebhookSettingsForm::allUrlsAllowed(['https://a.example.org', 'file:///etc/passwd']));
    }

    public function testTheSettingsFormKeepsRowsWithAUrlAndAnEvent(): void
    {
        $form = new OjsbrWebhookSettingsForm($this->plugin(), 1);
        $form->setData('endpointUrl', ['0' => ' https://a.example.org ', '1' => 'https://b.example.org', 'new1' => '']);
        $form->setData('endpointSecret', ['0' => ' s ', '1' => '']);
        $form->setData('endpointEvents', ['0' => ['publication.created', 'submission.submitted', 'bogus'], 'new1' => ['submission.created']]);
        $form->setData('endpointActive', ['0' => '1']);

        $this->assertSame([
            ['url' => 'https://a.example.org', 'secret' => 's', 'events' => ['submission.submitted', 'publication.created'], 'active' => true],
        ], $form->endpointsFromInput());
        // The row without events is kept to be shown again, and refused.
        $this->assertCount(2, $form->rowsFromInput());
        $this->assertFalse(OjsbrWebhookSettingsForm::everyUrlHasEvents((array) $form->getData('endpointUrl'), (array) $form->getData('endpointEvents')));
        $this->assertTrue(OjsbrWebhookSettingsForm::everyUrlHasEvents(['https://a.example.org', ''], [['*']]));
    }

    public function testEventsAreQueuedOnlyWhereThePluginIsOn(): void
    {
        Bus::fake();
        $plugin = $this->plugin([7 => true, 8 => false]);
        $submission = new Submission();
        $submission->setId(10);
        $submission->setData('contextId', 7);

        $plugin->handleSubmissionAdd('Submission::add', [$submission]);
        // Once per request, whatever calls the hook again.
        $plugin->handleSubmissionAdd('Submission::add', [$submission]);
        Bus::assertDispatched(SendWebhook::class, 3);

        $elsewhere = new Submission();
        $elsewhere->setId(11);
        $elsewhere->setData('contextId', 8);
        $plugin->handleSubmissionAdd('Submission::add', [$elsewhere]);
        Bus::assertDispatched(SendWebhook::class, 3);
    }

    public function testOnlyPublicationsThatBecomePublicAreAnnounced(): void
    {
        Bus::fake();
        $plugin = $this->plugin([7 => true]);
        $submission = new Submission();
        $submission->setData('contextId', 7);
        $scheduled = new Publication();
        $scheduled->setId(20);
        $scheduled->setData('status', Submission::STATUS_SCHEDULED);

        $plugin->handlePublicationPublish('Publication::publish', [$scheduled, $scheduled, $submission]);
        Bus::assertNotDispatched(SendWebhook::class);

        $published = new Publication();
        $published->setId(21);
        $published->setData('status', Submission::STATUS_PUBLISHED);
        $plugin->handlePublicationPublish('Publication::publish', [$published, $scheduled, $submission]);
        // Only the endpoints that receive publication.created: "b" has every event, "c" the wildcard.
        Bus::assertDispatched(SendWebhook::class, 2);
    }

    public function testTheAuthorFinishingTheSubmissionIsAnEventOfItsOwn(): void
    {
        Bus::fake();
        $plugin = $this->plugin([7 => true]);
        $submission = new Submission();
        $submission->setId(30);
        $submission->setData('contextId', 7);
        $submission->setData('submissionProgress', '');
        $context = new \APP\journal\Journal();
        $context->setId(7);

        $plugin->handleSubmissionSubmitted(new SubmissionSubmitted($submission, $context));

        // Only the endpoints that receive submission.submitted: "b" has every event, "c" the wildcard.
        Bus::assertDispatched(SendWebhook::class, 2);
        Bus::assertDispatched(SendWebhook::class, function (SendWebhook $job) {
            $payload = json_decode($this->property($job, 'body'), true);
            return $payload['event'] === 'submission.submitted'
                && $payload['payloadVersion'] === 2
                && $payload['submission']['isSubmitted'] === true
                && $payload['id'] === $this->property($job, 'deliveryId');
        });
    }

    public function testAStatusChangeIsSentOnlyWhenTheStatusChanges(): void
    {
        Bus::fake();
        $plugin = $this->plugin([7 => true]);
        $submission = new Submission();
        $submission->setId(31);
        $submission->setData('contextId', 7);
        $submission->setData('status', Submission::STATUS_QUEUED);

        $same = Submission::STATUS_QUEUED;
        $plugin->handleSubmissionUpdateStatus('Submission::updateStatus', [&$same, Submission::STATUS_QUEUED, $submission]);
        Bus::assertNotDispatched(SendWebhook::class);

        $declined = Submission::STATUS_DECLINED;
        $plugin->handleSubmissionUpdateStatus('Submission::updateStatus', [&$declined, Submission::STATUS_QUEUED, $submission]);
        Bus::assertDispatched(SendWebhook::class, function (SendWebhook $job) {
            $payload = json_decode($this->property($job, 'body'), true);
            return $payload['event'] === 'submission.status_changed'
                && $payload['statusChange']['previousStatusName'] === 'queued'
                && $payload['statusChange']['statusName'] === 'declined'
                && $payload['submission']['statusName'] === 'declined';
        });
    }

    public function testAnInactiveEndpointReceivesNothing(): void
    {
        Bus::fake();
        $plugin = $this->plugin([7 => true], [
            ['url' => 'https://off.example.org', 'secret' => '', 'events' => ['*'], 'active' => false],
        ]);
        $submission = new Submission();
        $submission->setId(32);
        $submission->setData('contextId', 7);

        $plugin->handleSubmissionAdd('Submission::add', [$submission]);
        Bus::assertNotDispatched(SendWebhook::class);
    }

    public function testADeliveryCarriesItsIdAndAttempt(): void
    {
        $headers = WebhookSender::headers('', 'review.submitted', '{}', 'UA', 'abc-123', 3);
        $this->assertSame('abc-123', $headers['X-OJSBR-Webhook-Delivery']);
        $this->assertSame('3', $headers['X-OJSBR-Webhook-Attempt']);
        $this->assertMatchesRegularExpression('/^\d+$/', $headers['X-OJSBR-Webhook-Timestamp']);
        $this->assertMatchesRegularExpression('/^[0-9a-f]{8}-[0-9a-f]{4}-4[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/', PayloadBuilder::uuid());
    }

    protected function property(object $object, string $name)
    {
        $property = new \ReflectionProperty($object, $name);
        $property->setAccessible(true);
        return $property->getValue($object);
    }

    public function testOnlyHooksThatExistInOjs34AreUsed(): void
    {
        preg_match_all("/Hook::add\\('([^']+)'/", (string) file_get_contents(dirname(__DIR__) . '/OjsbrWebhookPlugin.php'), $m);
        $this->assertSame([
            'Submission::add',
            'Submission::updateStatus',
            'Submission::delete::before',
            'SubmissionFile::add',
            'EventLog::add',
            'Publication::publish',
            'Publication::unpublish',
            'Publication::version',
            'IssueGridHandler::publishIssue',
            'IssueGridHandler::unpublishIssue',
        ], $m[1]);
        // And the application events, which have no hook.
        $this->assertTrue(class_exists(SubmissionSubmitted::class));
        $this->assertTrue(class_exists(\PKP\observers\events\DecisionAdded::class));
    }

    /**
     * A plugin on in the given journals, whose endpoints are one per event plus one for both.
     */
    protected function plugin(array $enabled = [], ?array $endpoints = null): OjsbrWebhookPlugin
    {
        return new class ($enabled, $endpoints) extends OjsbrWebhookPlugin {
            public function __construct(private array $enabledIn, private ?array $endpointList)
            {
                parent::__construct();
            }

            public function getEnabled($contextId = null)
            {
                return $this->enabledIn[$contextId] ?? false;
            }

            public function getEndpoints(int $contextId): array
            {
                return $this->endpointList ?? [
                    ['url' => 'https://a.example.org', 'secret' => '', 'events' => [WebhookEvents::SUBMISSION_CREATED], 'active' => true],
                    ['url' => 'https://b.example.org', 'secret' => 's', 'events' => WebhookEvents::all(), 'active' => true],
                    ['url' => 'https://c.example.org', 'secret' => '', 'events' => [WebhookEvents::ALL], 'active' => true],
                    ['url' => 'https://d.example.org', 'secret' => '', 'events' => [WebhookEvents::ALL], 'active' => false],
                ];
            }

            public function getTemplateResource($template = null, $inCore = false)
            {
                return (string) $template;
            }

            public function getCurrentVersion()
            {
                return null;
            }
        };
    }
}
