<?php

namespace App\Providers;

use App\Contracts\AdminAlertServiceInterface;
use App\Contracts\AiAdviceServiceInterface;
use App\Contracts\AnalyticsServiceInterface;
use App\Contracts\CategoryServiceInterface;
use App\Contracts\CpiProviderInterface;
use App\Contracts\ExportServiceInterface;
use App\Contracts\GoalCalculationServiceInterface;
use App\Contracts\GoalForecastServiceInterface;
use App\Contracts\InflationPathServiceInterface;
use App\Contracts\InflationServiceInterface;
use App\Contracts\LlmServiceInterface;
use App\Contracts\PaymentGatewayInterface;
use App\Contracts\RecurringServiceInterface;
use App\Contracts\SmsServiceInterface;
use App\Contracts\SubscriptionServiceInterface;
use App\Contracts\VerificationCodeSenderInterface;
use App\Contracts\VerificationDeliveryCheckerInterface;
use App\Enums\VerificationChannel;
use App\Integrations\Emiss\EmissConnector;
use App\Integrations\Robokassa\RobokassaCredentials;
use App\Integrations\Rosstat\RosstatConnector;
use App\Integrations\SmsAero\SmsAeroConnector;
use App\Models\User;
use App\Services\AdminAlertService;
use App\Services\AiAdviceService;
use App\Services\AnalyticsService;
use App\Services\CategoryService;
use App\Services\ChainedCpiProvider;
use App\Services\EmissCpiService;
use App\Services\ExportService;
use App\Services\FakeLlmService;
use App\Services\GigaChatService;
use App\Services\GoalCalculationService;
use App\Services\GoalForecastService;
use App\Services\InflationPathService;
use App\Services\InflationService;
use App\Services\LogSmsService;
use App\Services\Payments\FakePaymentGateway;
use App\Services\Payments\RobokassaGateway;
use App\Services\RecurringService;
use App\Services\RosstatCpiService;
use App\Services\SmsAeroService;
use App\Services\SmsAeroTelegramService;
use App\Services\SubscriptionService;
use Illuminate\Contracts\Container\Container;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\ServiceProvider;
use Laravel\Pulse\Facades\Pulse;
use Laravel\Telescope\TelescopeApplicationServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    /** @var array<class-string, class-string> */
    public array $bindings = [
        InflationServiceInterface::class => InflationService::class,
        InflationPathServiceInterface::class => InflationPathService::class,
        GoalCalculationServiceInterface::class => GoalCalculationService::class,
        GoalForecastServiceInterface::class => GoalForecastService::class,
        AiAdviceServiceInterface::class => AiAdviceService::class,
        SubscriptionServiceInterface::class => SubscriptionService::class,
        ExportServiceInterface::class => ExportService::class,
        AnalyticsServiceInterface::class => AnalyticsService::class,
        AdminAlertServiceInterface::class => AdminAlertService::class,
        RecurringServiceInterface::class => RecurringService::class,
        CategoryServiceInterface::class => CategoryService::class,
    ];

    /**
     * @param  array<string, mixed>  $config
     */
    private function gigaChatTlsVerification(array $config): bool|string
    {
        if (! ($config['verify_ssl'] ?? true)) {
            return false;
        }

        $bundle = $config['ca_bundle'] ?? null;

        return is_string($bundle) && is_file($bundle) ? $bundle : true;
    }

    public function register(): void
    {
        $this->app->bind(GigaChatService::class, function (Container $app): GigaChatService {
            $config = config('services.gigachat', []);
            $clientId = is_array($config) && isset($config['client_id']) ? (string) $config['client_id'] : '';
            $clientSecret = is_array($config) && isset($config['client_secret']) ? (string) $config['client_secret'] : '';
            $scope = is_array($config) && isset($config['scope']) ? (string) $config['scope'] : 'GIGACHAT_API_PERS';
            $model = is_array($config) && isset($config['model']) ? (string) $config['model'] : 'GigaChat-2';
            $verifySsl = $this->gigaChatTlsVerification(is_array($config) ? $config : []);
            $timeout = is_array($config) && isset($config['timeout']) ? (float) $config['timeout'] : 30.0;
            $baseUrl = is_array($config) && ! empty($config['base_url']) ? (string) $config['base_url'] : 'https://api.giga.chat/v1';

            return new GigaChatService(
                fallbackService: $app->make(FakeLlmService::class),
                clientId: $clientId,
                clientSecret: $clientSecret,
                scope: $scope,
                model: $model,
                verifySsl: $verifySsl,
                timeout: $timeout,
                baseUrl: $baseUrl,
            );
        });

        $this->app->bind(RosstatConnector::class, fn (): RosstatConnector => new RosstatConnector(
            baseUrl: (string) config('services.rosstat.base_url'),
            timeout: (float) config('services.rosstat.timeout'),
            caBundle: config('services.rosstat.ca_bundle'),
        ));

        $this->app->bind(CpiProviderInterface::class, function (Container $app): CpiProviderInterface {
            return match (config('services.cpi.provider')) {
                'emiss' => $app->make(EmissCpiService::class),
                'rosstat' => $app->make(RosstatCpiService::class),
                default => new ChainedCpiProvider([
                    $app->make(EmissCpiService::class),
                    $app->make(RosstatCpiService::class),
                ]),
            };
        });

        $this->app->bind(EmissConnector::class, fn (): EmissConnector => new EmissConnector(
            baseUrl: (string) config('services.emiss.base_url'),
            timeout: (float) config('services.emiss.timeout'),
        ));

        $this->app->bind(LlmServiceInterface::class, function (Container $app): LlmServiceInterface {
            $driver = config('services.llm.driver', 'fake');

            return match ($driver) {
                'gigachat' => $app->make(GigaChatService::class),
                default => $app->make(FakeLlmService::class),
            };
        });

        $this->app->bind(RobokassaCredentials::class, fn (): RobokassaCredentials => new RobokassaCredentials(
            merchantLogin: (string) config('services.robokassa.merchant_login'),
            password1: (string) config('services.robokassa.password1'),
            password2: (string) config('services.robokassa.password2'),
            password3: (string) config('services.robokassa.password3'),
            testPassword1: (string) config('services.robokassa.test_password1'),
            testPassword2: (string) config('services.robokassa.test_password2'),
            testMode: config('services.robokassa.test_mode') === true,
            hashAlgorithm: (string) (config('services.robokassa.hash_algorithm') ?: 'md5'),
            sendReceipt: config('services.robokassa.send_receipt') === true,
        ));

        $this->app->bind(PaymentGatewayInterface::class, fn (Container $app): PaymentGatewayInterface => match (config('services.payments.driver')) {
            'robokassa' => $app->make(RobokassaGateway::class),
            default => $app->make(FakePaymentGateway::class),
        });

        $this->app->bind(SmsAeroConnector::class, function (): SmsAeroConnector {
            $email = config('services.sms_aero.email');
            $apiKey = config('services.sms_aero.api_key');

            return new SmsAeroConnector(
                email: is_string($email) ? $email : '',
                apiKey: is_string($apiKey) ? $apiKey : '',
            );
        });

        $this->app->bind(SmsAeroService::class, function (Container $app): SmsAeroService {
            $sign = config('services.sms_aero.sign');

            return new SmsAeroService(
                connector: $app->make(SmsAeroConnector::class),
                sign: is_string($sign) && $sign !== '' ? $sign : 'Entropiq',
                testMode: config('services.sms_aero.test_mode') === true,
            );
        });

        $this->app->bind(SmsServiceInterface::class, function (Container $app): SmsServiceInterface {
            $driver = config('services.sms.driver');

            if ($driver === 'sms_aero') {
                return $app->make(SmsAeroService::class);
            }

            return $app->make(LogSmsService::class);
        });

        $this->app->bind(VerificationCodeSenderInterface::class, fn (Container $app): VerificationCodeSenderInterface => match (VerificationChannel::current()) {
            VerificationChannel::Telegram => $app->make(SmsAeroTelegramService::class),
            VerificationChannel::Sms => $app->make(SmsServiceInterface::class),
        });

        $this->app->bind(VerificationDeliveryCheckerInterface::class, SmsAeroTelegramService::class);

        if ($this->app->environment('local') && class_exists(TelescopeApplicationServiceProvider::class)) {
            $this->app->register(TelescopeServiceProvider::class);
        }
    }

    public function boot(): void
    {
        Gate::define('viewPulse', fn (?User $user): bool => $user?->isAdmin() === true);

        Pulse::user(fn (User $user): array => [
            'name' => $user->name ?: $user->phone,
            'extra' => $user->phone,
        ]);
    }
}
