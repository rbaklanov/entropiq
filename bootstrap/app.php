<?php

use App\Http\Middleware\CheckOnboarding;
use App\Http\Middleware\EnsurePhoneVerified;
use App\Http\Middleware\EnsurePremiumSubscription;
use App\Http\Middleware\SetLocale;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Livewire\Features\SupportFileUploads\MissingFileUploadsTraitException;
use Symfony\Component\HttpKernel\Exception\HttpException;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        api: __DIR__.'/../routes/api.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
    )
    ->withMiddleware(function (Middleware $middleware): void {
        $middleware->trustProxies(at: '*');

        $middleware->redirectGuestsTo('/login');

        $middleware->validateCsrfTokens(except: [
            'payments/robokassa/result',
            'payments/success',
            'payments/fail',
        ]);

        $middleware->web(append: [
            SetLocale::class,
        ]);

        $middleware->alias([
            'verified.phone' => EnsurePhoneVerified::class,
            'onboarding' => CheckOnboarding::class,
            'subscription' => EnsurePremiumSubscription::class,
        ]);
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        // Vulnerability scanners probe Livewire components with file uploads. Livewire refuses them; answer 400 instead of 500 and keep them out of the log.
        $exceptions->map(MissingFileUploadsTraitException::class, fn (MissingFileUploadsTraitException $e) => new HttpException(400, previous: $e));
    })->create();
