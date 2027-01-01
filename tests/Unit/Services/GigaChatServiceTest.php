<?php

use App\Contracts\LlmServiceInterface;
use App\Dto\AdvicePayload;
use App\Enums\AdviceSource;
use App\Integrations\GigaChat\GigaChatOAuthConnector;
use App\Integrations\GigaChat\Requests\ChatCompletionRequest;
use App\Integrations\GigaChat\Requests\GetAccessTokenRequest;
use App\Services\FakeLlmService;
use App\Services\GigaChatService;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Saloon\Config;
use Saloon\Exceptions\Request\FatalRequestException;
use Saloon\Http\Faking\MockClient;
use Saloon\Http\Faking\MockResponse;
use Saloon\Http\PendingRequest;

/**
 * @param  list<MockResponse>  $responses
 * @return Closure(PendingRequest): MockResponse
 */
function gigaChatSequence(array $responses): Closure
{
    return function () use (&$responses): MockResponse {
        return array_shift($responses) ?? throw new LogicException('No more fake GigaChat responses');
    };
}

beforeEach(function () {
    Cache::flush();
    MockClient::destroyGlobal();
    Config::sleepUsing(fn (): null => null);

    $this->fallbackService = new FakeLlmService;

    $this->payload = new AdvicePayload(
        ruleKey: 'category_spike',
        title: 'Рост расходов в категории',
        body: 'Расходы выросли',
        basisData: [
            'category_name' => 'Кафе',
            'current_total' => 1500000,
            'avg_monthly' => 1000000,
            'growth_percent' => 50,
        ],
    );

    $this->mockOAuthResponse = MockResponse::make([
        'access_token' => 'sample-test-access-token',
        'expires_at' => (time() + 3600) * 1000,
    ], 200);
});

afterEach(function () {
    MockClient::destroyGlobal();
    Config::sleepUsing(null);
});

describe('GigaChatService', function () {
    it('generates advice text using GigaChat when API returns valid json', function () {
        $completionResponse = MockResponse::make([
            'choices' => [
                [
                    'message' => [
                        'content' => json_encode([
                            'title' => 'Оптимизируйте расходы в «Кафе»',
                            'body' => 'В этом месяце вы потратили 15 000 ₽ на кафе. Попробуйте готовить дома.',
                        ]),
                    ],
                ],
            ],
        ], 200);

        $mockClient = MockClient::global([
            GetAccessTokenRequest::class => $this->mockOAuthResponse,
            ChatCompletionRequest::class => $completionResponse,
        ]);

        $service = new GigaChatService(
            fallbackService: $this->fallbackService,
            clientId: 'client-id-123',
            clientSecret: 'client-secret-456',
        );

        $result = $service->generateAdviceText($this->payload);

        expect($result['source'])->toBe(AdviceSource::Llm)
            ->and($result['title'])->toBe('Оптимизируйте расходы в «Кафе»')
            ->and($result['body'])->toBe('В этом месяце вы потратили 15 000 ₽ на кафе. Попробуйте готовить дома.');

        $mockClient->assertSent(GetAccessTokenRequest::class);
        $mockClient->assertSent(ChatCompletionRequest::class);
    });

    it('parses json wrapped in markdown code blocks', function () {
        $markdownContent = "```json\n".json_encode([
            'title' => 'Заголовок из markdown',
            'body' => 'Текст совета из блока markdown кода.',
        ], JSON_UNESCAPED_UNICODE)."\n```";

        MockClient::global([
            GetAccessTokenRequest::class => $this->mockOAuthResponse,
            ChatCompletionRequest::class => MockResponse::make([
                'choices' => [
                    ['message' => ['content' => $markdownContent]],
                ],
            ], 200),
        ]);

        $service = new GigaChatService(
            fallbackService: $this->fallbackService,
            clientId: 'client-id-123',
            clientSecret: 'client-secret-456',
        );

        $result = $service->generateAdviceText($this->payload);

        expect($result['title'])->toBe('Заголовок из markdown')
            ->and($result['body'])->toBe('Текст совета из блока markdown кода.');
    });

    it('extracts embedded json from chat response', function () {
        $rawText = 'Вот ваш персональный совет: {"title": "Внимание на кафе", "body": "Траты выросли на 50%."} Надеемся, это поможет.';

        MockClient::global([
            GetAccessTokenRequest::class => $this->mockOAuthResponse,
            ChatCompletionRequest::class => MockResponse::make([
                'choices' => [
                    ['message' => ['content' => $rawText]],
                ],
            ], 200),
        ]);

        $service = new GigaChatService(
            fallbackService: $this->fallbackService,
            clientId: 'client-id-123',
            clientSecret: 'client-secret-456',
        );

        $result = $service->generateAdviceText($this->payload);

        expect($result['title'])->toBe('Внимание на кафе')
            ->and($result['body'])->toBe('Траты выросли на 50%.');
    });

    it('caches access token and reuses it for subsequent requests', function () {
        $mockClient = MockClient::global([
            GetAccessTokenRequest::class => $this->mockOAuthResponse,
            ChatCompletionRequest::class => MockResponse::make([
                'choices' => [
                    ['message' => ['content' => json_encode(['title' => 'T1', 'body' => 'B1'])]],
                ],
            ], 200),
        ]);

        $service = new GigaChatService(
            fallbackService: $this->fallbackService,
            clientId: 'client-id-123',
            clientSecret: 'client-secret-456',
        );

        $service->generateAdviceText($this->payload);
        $service->generateAdviceText($this->payload);

        $mockClient->assertSentCount(1, GetAccessTokenRequest::class);
        $mockClient->assertSentCount(2, ChatCompletionRequest::class);
    });

    it('falls back to FakeLlmService when credentials are missing', function () {
        $service = new GigaChatService(
            fallbackService: $this->fallbackService,
            clientId: '',
            clientSecret: '',
        );

        $result = $service->generateAdviceText($this->payload);

        expect($result['source'])->toBe(AdviceSource::Template)
            ->and($result['title'])->toBe('Расходы в категории «Кафе» растут')
            ->and($result['body'])->toContain('15 000 ₽ в категории «Кафе»');
    });

    it('falls back to FakeLlmService when OAuth request fails', function () {
        MockClient::global([
            GetAccessTokenRequest::class => MockResponse::make(['error' => 'invalid_client'], 401),
        ]);

        $service = new GigaChatService(
            fallbackService: $this->fallbackService,
            clientId: 'client-id-123',
            clientSecret: 'bad-secret',
        );

        $result = $service->generateAdviceText($this->payload);

        expect($result['source'])->toBe(AdviceSource::Template)
            ->and($result['title'])->toBe('Расходы в категории «Кафе» растут');
    });

    it('falls back to FakeLlmService when chat completion fails with server error', function () {
        MockClient::global([
            GetAccessTokenRequest::class => $this->mockOAuthResponse,
            ChatCompletionRequest::class => MockResponse::make(['error' => 'server_error'], 500),
        ]);

        $service = new GigaChatService(
            fallbackService: $this->fallbackService,
            clientId: 'client-id-123',
            clientSecret: 'client-secret-456',
        );

        $result = $service->generateAdviceText($this->payload);

        expect($result['source'])->toBe(AdviceSource::Template)
            ->and($result['title'])->toBe('Расходы в категории «Кафе» растут');
    });

    it('retries the chat request once after a server error', function () {
        $mockClient = MockClient::global([
            GetAccessTokenRequest::class => $this->mockOAuthResponse,
            ChatCompletionRequest::class => gigaChatSequence([
                MockResponse::make('<html>502 Bad Gateway</html>', 502),
                MockResponse::make([
                    'choices' => [
                        ['message' => ['content' => json_encode(['title' => 'T1', 'body' => 'B1'])]],
                    ],
                ], 200),
            ]),
        ]);

        $service = new GigaChatService(
            fallbackService: $this->fallbackService,
            clientId: 'client-id-123',
            clientSecret: 'client-secret-456',
        );

        $result = $service->generateAdviceText($this->payload);

        expect($result['source'])->toBe(AdviceSource::Llm)
            ->and($result['title'])->toBe('T1');

        $mockClient->assertSentCount(2, ChatCompletionRequest::class);
    });

    it('falls back after the retry also gets a server error', function () {
        Log::spy();

        $mockClient = MockClient::global([
            GetAccessTokenRequest::class => $this->mockOAuthResponse,
            ChatCompletionRequest::class => MockResponse::make('<html>502 Bad Gateway</html>', 502),
        ]);

        $service = new GigaChatService(
            fallbackService: $this->fallbackService,
            clientId: 'client-id-123',
            clientSecret: 'client-secret-456',
        );

        $result = $service->generateAdviceText($this->payload);

        expect($result['source'])->toBe(AdviceSource::Template);

        $mockClient->assertSentCount(2, ChatCompletionRequest::class);
        Log::shouldHaveReceived('warning')->once()->with(
            Mockery::pattern('/API error response/'),
            Mockery::on(fn (array $context): bool => $context['status'] === 502),
        );
    });

    it('does not retry the chat request after a client error', function () {
        $mockClient = MockClient::global([
            GetAccessTokenRequest::class => $this->mockOAuthResponse,
            ChatCompletionRequest::class => MockResponse::make(['message' => 'Payment Required'], 402),
        ]);

        $service = new GigaChatService(
            fallbackService: $this->fallbackService,
            clientId: 'client-id-123',
            clientSecret: 'client-secret-456',
        );

        $result = $service->generateAdviceText($this->payload);

        expect($result['source'])->toBe(AdviceSource::Template);

        $mockClient->assertSentCount(1, ChatCompletionRequest::class);
    });

    it('retries the chat request once after a connection error', function () {
        MockClient::global([
            GetAccessTokenRequest::class => $this->mockOAuthResponse,
            ChatCompletionRequest::class => gigaChatSequence([
                MockResponse::make()->throw(fn (PendingRequest $pending) => new FatalRequestException(
                    new RuntimeException('cURL error 28: Operation timed out'),
                    $pending,
                )),
                MockResponse::make([
                    'choices' => [
                        ['message' => ['content' => json_encode(['title' => 'T1', 'body' => 'B1'])]],
                    ],
                ], 200),
            ]),
        ]);

        $service = new GigaChatService(
            fallbackService: $this->fallbackService,
            clientId: 'client-id-123',
            clientSecret: 'client-secret-456',
        );

        expect($service->generateAdviceText($this->payload)['source'])->toBe(AdviceSource::Llm);

    });

    it('retries the OAuth request once after a server error', function () {
        $mockClient = MockClient::global([
            GetAccessTokenRequest::class => gigaChatSequence([
                MockResponse::make('<html>503</html>', 503),
                $this->mockOAuthResponse,
            ]),
            ChatCompletionRequest::class => MockResponse::make([
                'choices' => [
                    ['message' => ['content' => json_encode(['title' => 'T1', 'body' => 'B1'])]],
                ],
            ], 200),
        ]);

        $service = new GigaChatService(
            fallbackService: $this->fallbackService,
            clientId: 'client-id-123',
            clientSecret: 'client-secret-456',
        );

        expect($service->generateAdviceText($this->payload)['source'])->toBe(AdviceSource::Llm);

        $mockClient->assertSentCount(2, GetAccessTokenRequest::class);
    });

    it('falls back to FakeLlmService when response cannot be parsed as advice json', function () {
        MockClient::global([
            GetAccessTokenRequest::class => $this->mockOAuthResponse,
            ChatCompletionRequest::class => MockResponse::make([
                'choices' => [
                    ['message' => ['content' => 'Извините, произошла внутренняя ошибка нейросети.']],
                ],
            ], 200),
        ]);

        $service = new GigaChatService(
            fallbackService: $this->fallbackService,
            clientId: 'client-id-123',
            clientSecret: 'client-secret-456',
        );

        $result = $service->generateAdviceText($this->payload);

        expect($result['source'])->toBe(AdviceSource::Template)
            ->and($result['title'])->toBe('Расходы в категории «Кафе» растут');
    });

    it('resolves GigaChatService or FakeLlmService from container based on config', function () {
        config(['services.llm.driver' => 'gigachat']);
        $service = app(LlmServiceInterface::class);
        expect($service)->toBeInstanceOf(GigaChatService::class);

        config(['services.llm.driver' => 'fake']);
        $service = app(LlmServiceInterface::class);
        expect($service)->toBeInstanceOf(FakeLlmService::class);
    });
});

describe('GigaChat configuration', function () {
    function gigaChatVerification(): bool|string
    {
        $service = app(GigaChatService::class);

        return (new ReflectionProperty($service, 'verifySsl'))->getValue($service);
    }

    beforeEach(function () {
        config([
            'services.gigachat.verify_ssl' => true,
            'services.gigachat.ca_bundle' => resource_path('certs/russian-trusted-ca.pem'),
        ]);
    });

    it('verifies TLS against the bundled Russian CA file by default', function () {
        expect(gigaChatVerification())->toBe(resource_path('certs/russian-trusted-ca.pem'));
    });

    it('can turn verification off explicitly', function () {
        config(['services.gigachat.verify_ssl' => false]);

        expect(gigaChatVerification())->toBeFalse();
    });

    it('accepts a custom CA file', function () {
        $path = tempnam(sys_get_temp_dir(), 'ca-');
        config(['services.gigachat.ca_bundle' => $path]);

        expect(gigaChatVerification())->toBe($path);

        unlink($path);
    });

    it('uses the system store when the CA file is missing', function () {
        config(['services.gigachat.ca_bundle' => '/nonexistent/bundle.pem']);

        expect(gigaChatVerification())->toBeTrue();
    });

    it('sends chat requests to the configured base url', function () {
        config(['services.gigachat.base_url' => 'https://gigachat.example.test/api/v1']);

        $service = app(GigaChatService::class);

        expect((new ReflectionProperty($service, 'baseUrl'))->getValue($service))->toBe('https://gigachat.example.test/api/v1');
    });

    it('uses the new GigaChat host when no base url is configured', function () {
        config(['services.gigachat.base_url' => null]);

        $service = app(GigaChatService::class);

        expect((new ReflectionProperty($service, 'baseUrl'))->getValue($service))->toBe('https://api.giga.chat/v1');
    });

    it('uses a model the new GigaChat host serves when no model is configured', function () {
        config(['services.gigachat.model' => null]);

        $service = app(GigaChatService::class);

        expect((new ReflectionProperty($service, 'model'))->getValue($service))->toBe('GigaChat-2');
    });

    it('sends the configured model in the chat request', function () {
        config([
            'services.gigachat.client_id' => 'id',
            'services.gigachat.client_secret' => 'secret',
            'services.gigachat.model' => 'GigaChat-2-Pro',
        ]);

        $mockClient = MockClient::global([
            GetAccessTokenRequest::class => $this->mockOAuthResponse,
            ChatCompletionRequest::class => MockResponse::make(['choices' => [['message' => ['content' => json_encode(['title' => 't', 'body' => 'b'])]]]], 200),
        ]);

        app(GigaChatService::class)->generateAdviceText($this->payload);

        $mockClient->assertSent(fn ($request): bool => $request instanceof ChatCompletionRequest
            && $request->body()->get('model') === 'GigaChat-2-Pro');
    });

    it('defaults the chat request to GigaChat-2', function () {
        expect((new ChatCompletionRequest(messages: []))->body()->get('model'))->toBe('GigaChat-2');
    });

    it('passes the CA file to both connectors', function () {
        $connector = new GigaChatOAuthConnector('id', 'secret', gigaChatVerification());

        expect($connector->config()->get('verify'))->toBe(resource_path('certs/russian-trusted-ca.pem'));
    });
});

describe('GigaChat missing credentials warning', function () {
    it('warns once an hour that templates are used instead of the model', function () {
        Log::spy();

        $service = new GigaChatService(fallbackService: new FakeLlmService, clientId: '', clientSecret: '');

        $service->generateAdviceText($this->payload);
        $service->generateAdviceText($this->payload);
        $service->generateAdviceText($this->payload);

        Log::shouldHaveReceived('warning')->once()->with(Mockery::pattern('/credentials are not set/'));
    });

    it('does not warn about credentials when they are set', function () {
        Log::spy();

        MockClient::global([
            GetAccessTokenRequest::class => $this->mockOAuthResponse,
            ChatCompletionRequest::class => MockResponse::make(['choices' => [['message' => ['content' => json_encode(['title' => 't', 'body' => 'b'])]]]], 200),
        ]);

        (new GigaChatService(fallbackService: new FakeLlmService, clientId: 'id', clientSecret: 'secret'))->generateAdviceText($this->payload);

        Log::shouldNotHaveReceived('warning', [Mockery::pattern('/credentials are not set/')]);
    });
});

describe('GigaChat prompt money units', function () {
    it('sends amounts in rubles and says so in the instructions', function () {
        $mock = MockClient::global([
            GetAccessTokenRequest::class => $this->mockOAuthResponse,
            ChatCompletionRequest::class => MockResponse::make(['choices' => [['message' => ['content' => json_encode(['title' => 't', 'body' => 'b'])]]]], 200),
        ]);

        (new GigaChatService(fallbackService: new FakeLlmService, clientId: 'id', clientSecret: 'secret'))->generateAdviceText($this->payload);

        $mock->assertSent(function ($request) {
            if (! $request instanceof ChatCompletionRequest) {
                return false;
            }

            $system = $request->messages[0]['content'];
            $user = $request->messages[1]['content'];

            return str_contains($system, 'указаны в рублях')
                && str_contains($user, '"current_total": 15000')
                && str_contains($user, '"avg_monthly": 10000')
                && ! str_contains($user, '1500000');
        });
    });
});
