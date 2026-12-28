<?php

namespace App\Providers;

use App\Domain\Parsing\PageReader;
use App\Domain\Parsing\TextConverter;
use App\Infrastructure\Parsing\LocalPageReader;
use App\Infrastructure\Parsing\LocalTextConverter;
use App\Lib\DB\SQLiteGrammar;
use App\Lib\LLM\AiProvider;
use App\Lib\LLM\Codex;
use App\Lib\LLM\OpenAI;
use App\Lib\Pii\PdfRedactor;
use App\Lib\Pii\PyMuPdfRedactor;
use App\Models\User;
use App\Support\ClientIp;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        $this->app->scoped(\App\Application\Decisions\Authorization::class);
        $this->app->bind(\App\Domain\Documents\ObjectStore::class, \App\Infrastructure\Publication\R2Objects::class);
        // Model provider for the PII extraction pipeline; tests bind a fake.
        $this->app->bind(AiProvider::class, fn() => match (config('pii.driver')) {
            'openai' => new OpenAI(config('pii.model')),
            'codex' => new Codex(config('pii.model'), config('services.codex.binary'), config('services.codex.timeout')),
            default => throw new \InvalidArgumentException('Unknown AI_DRIVER. Use openai or codex.'),
        });
        $this->app->bind(PdfRedactor::class, PyMuPdfRedactor::class);
        $this->app->bind(TextConverter::class, LocalTextConverter::class);
        $this->app->bind(PageReader::class, LocalPageReader::class);
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        app('db.connection')->setQueryGrammar(new SQLiteGrammar());

        // Guests can still submit public requests when the portal is open.
        Gate::define('submit-takedowns', fn (?User $user) => !$user || $user->can('manage-portal'));
        Gate::define('track-takedowns', fn (?User $user) => !$user || $user->can('view-compliance'));

        RateLimiter::for('login', fn (Request $request) => Limit::perMinute(5)->by(ClientIp::of($request)));

        RateLimiter::for('api', function (Request $request) {
            return (new Limit($request->ip(), 10, 10))->response(function () {
                return response()->json([
                    'error' => 'Too Many Requests',
                    'message' => 'Rate limit exceeded. The API allows at most 10 requests per 10 seconds per IP.',
                ], 429);
            });
        });
    }
}
