<?php

namespace Riclep\Storyblok\Tests;

use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Route;
use Riclep\Storyblok\Http\Middleware\ValidateStoryblokRoute;
use Riclep\Storyblok\Routes\RefreshResult;
use Riclep\Storyblok\Routes\RouteDiscovery;
use Riclep\Storyblok\Routes\RouteManifestStore;
use Riclep\Storyblok\Routes\StoryblokRoutes;
use Riclep\Storyblok\StoryblokServiceProvider;
use Storyblok\Api\StoryblokClient;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;

class ValidateStoryblokRouteTest extends TestCase
{
    /**
     * @return array<string, array<string, string|null>>
     */
    protected function routes(string ...$paths): array
    {
        $routes = [];

        foreach ($paths as $path) {
            $routes[$path] = [
                'name' => 'Name of '.$path,
                'component' => 'page',
                'created_at' => '2024-01-01T00:00:00.000Z',
                'first_published_at' => null,
                'published_at' => null,
                'updated_at' => null,
            ];
        }

        return $routes;
    }

    protected function seedManifest(string ...$paths): void
    {
        $routes = $this->routes(...$paths);

        resolve(RouteManifestStore::class)->put(RefreshResult::success($routes, count($routes), 0));
    }

    protected function registerProtectedRoute(string $path = '/protected'): void
    {
        Route::get($path, fn (): string => 'ok')->middleware(ValidateStoryblokRoute::class);
    }

    protected function registerEditorRequest(string $timestamp, ?string $token = null): void
    {
        $spaceId = '12345';
        $previewKey = 'preview-key';
        $token ??= sha1($spaceId.':'.$previewKey.':'.$timestamp);

        config([
            'storyblok.api_preview_key' => $previewKey,
            'storyblok.edit_mode' => false,
            'storyblok.draft' => false,
        ]);

        $request = Request::create('/', 'GET', [
            '_storyblok_tk' => [
                'space_id' => $spaceId,
                'timestamp' => $timestamp,
                'token' => $token,
            ],
        ]);

        $this->app->instance('request', $request);

        (new StoryblokServiceProvider($this->app))->register();
    }

    protected function serviceWithFailedRefresh(): StoryblokRoutes
    {
        $client = (new StoryblokClient('https://api.storyblok.com', 'testing'))
            ->withHttpClient(new MockHttpClient([
                new MockResponse('{}', ['http_code' => 500]),
            ], 'https://api.storyblok.com'));
        $service = new StoryblokRoutes(new RouteManifestStore, new RouteDiscovery($client));

        $this->assertFalse($service->refresh()->success);

        return $service;
    }

    public function test_it_allows_valid_paths_and_returns_404_for_invalid_paths(): void
    {
        config(['storyblok.routes.enabled' => true]);
        $this->seedManifest('/known');
        $this->registerProtectedRoute('/known');
        $this->registerProtectedRoute('/missing');

        $this->get('/known')->assertOk();
        $this->get('/missing')->assertNotFound();
    }

    public function test_it_passes_redirect_responses_through_the_middleware(): void
    {
        config(['storyblok.routes.enabled' => true]);
        $this->seedManifest('/redirect');
        Route::get('/redirect', fn (): RedirectResponse => redirect('/destination'))
            ->middleware(ValidateStoryblokRoute::class);

        $this->get('/redirect')->assertRedirect('/destination');
    }

    public function test_middleware_decodes_encoded_paths_for_manifest_lookup(): void
    {
        config(['storyblok.routes.enabled' => true]);
        $this->seedManifest('/encoded/known path');
        Route::get('/encoded/{slug}', fn (): string => 'ok')
            ->middleware(ValidateStoryblokRoute::class);

        $this->get('/encoded/known%20path')->assertOk();
        $this->get('/encoded/missing%20path')->assertNotFound();
    }

    public function test_it_continues_when_the_feature_is_disabled(): void
    {
        config([
            'storyblok.routes.enabled' => false,
            'storyblok.routes.failure' => 'deny',
        ]);
        $this->registerProtectedRoute();

        $this->get('/protected')->assertOk();
        $this->assertFalse($this->app->resolved(StoryblokRoutes::class));
    }

    public function test_only_routes_with_the_middleware_are_validated(): void
    {
        config([
            'storyblok.routes.enabled' => true,
            'storyblok.routes.failure' => 'deny',
        ]);
        Route::get('/unprotected', fn (): string => 'ok');
        $this->registerProtectedRoute();

        $this->get('/unprotected')->assertOk();
        $this->get('/protected')->assertServiceUnavailable();
    }

    public function test_edit_mode_bypasses_manifest_access_when_draft_is_true(): void
    {
        config([
            'storyblok.routes.enabled' => true,
            'storyblok.routes.failure' => 'deny',
            'storyblok.edit_mode' => true,
            'storyblok.draft' => true,
        ]);
        Cache::shouldReceive('get')->never();
        Cache::shouldReceive('put')->never();
        Cache::shouldReceive('forever')->never();
        $this->registerProtectedRoute();

        $this->get('/protected')->assertOk();
        $this->assertFalse($this->app->resolved(StoryblokRoutes::class));
    }

    public function test_a_valid_editor_token_is_detected_by_the_existing_provider_and_bypasses_validation(): void
    {
        config([
            'storyblok.routes.enabled' => true,
            'storyblok.routes.failure' => 'deny',
        ]);
        $this->registerEditorRequest((string) time());
        $this->registerProtectedRoute();

        $this->assertTrue(config('storyblok.edit_mode'));
        $this->assertTrue(config('storyblok.draft'));
        $this->get('/protected')->assertOk();
    }

    public function test_an_invalid_editor_token_is_not_treated_as_preview(): void
    {
        config([
            'storyblok.routes.enabled' => true,
            'storyblok.routes.failure' => 'deny',
        ]);
        $this->registerEditorRequest((string) time(), 'invalid-token');
        $this->registerProtectedRoute();

        $this->assertFalse(config('storyblok.edit_mode'));
        $this->get('/protected')->assertServiceUnavailable();
    }

    public function test_an_expired_editor_token_is_not_treated_as_preview(): void
    {
        config([
            'storyblok.routes.enabled' => true,
            'storyblok.routes.failure' => 'deny',
        ]);
        $this->registerEditorRequest((string) (time() - 3601));
        $this->registerProtectedRoute();

        $this->assertFalse(config('storyblok.edit_mode'));
        $this->get('/protected')->assertServiceUnavailable();
    }

    public function test_missing_manifest_allows_requests_when_failure_mode_is_allow(): void
    {
        config([
            'storyblok.routes.enabled' => true,
            'storyblok.routes.failure' => 'allow',
        ]);
        $this->registerProtectedRoute();

        $this->get('/protected')->assertOk();
    }

    public function test_missing_manifest_returns_503_with_retry_after_and_logs_the_cause_when_denying(): void
    {
        config([
            'storyblok.routes.enabled' => true,
            'storyblok.routes.failure' => 'deny',
        ]);
        Log::spy();
        $this->registerProtectedRoute();

        $this->get('/protected')
            ->assertServiceUnavailable()
            ->assertHeader('Retry-After', '60');

        Log::shouldHaveReceived('error')
            ->once()
            ->with('Storyblok route validation is unavailable because no route manifest was found.', ['path' => 'protected']);
    }

    public function test_unknown_failure_setting_denies_when_no_manifest_exists(): void
    {
        config([
            'storyblok.routes.enabled' => true,
            'storyblok.routes.failure' => 'unexpected',
        ]);
        $this->registerProtectedRoute();

        $this->get('/protected')->assertServiceUnavailable();
    }

    public function test_deny_mode_logs_only_once_during_the_retry_after_window(): void
    {
        config([
            'storyblok.routes.enabled' => true,
            'storyblok.routes.failure' => 'deny',
        ]);
        Cache::flush();
        Log::spy();
        $this->registerProtectedRoute();

        $this->get('/protected')->assertServiceUnavailable();
        $this->get('/protected')->assertServiceUnavailable();

        Log::shouldHaveReceived('error')->once();
    }

    public function test_api_failure_is_not_reported_as_404_when_failure_mode_denies(): void
    {
        config([
            'storyblok.routes.enabled' => true,
            'storyblok.routes.failure' => 'deny',
        ]);
        $this->app->instance(StoryblokRoutes::class, $this->serviceWithFailedRefresh());
        $this->registerProtectedRoute();

        $this->get('/protected')
            ->assertServiceUnavailable()
            ->assertHeader('Retry-After', '60');
    }

    public function test_api_failure_is_not_reported_as_404_when_failure_mode_allows(): void
    {
        config([
            'storyblok.routes.enabled' => true,
            'storyblok.routes.failure' => 'allow',
        ]);
        $this->app->instance(StoryblokRoutes::class, $this->serviceWithFailedRefresh());
        $this->registerProtectedRoute();

        $this->get('/protected')->assertOk();
    }
}
