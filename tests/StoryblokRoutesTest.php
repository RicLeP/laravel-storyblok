<?php

namespace Riclep\Storyblok\Tests;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Riclep\Storyblok\Routes\RefreshResult;
use Riclep\Storyblok\Routes\RouteDiscovery;
use Riclep\Storyblok\Routes\RouteLookup;
use Riclep\Storyblok\Routes\RouteManifestStore;
use Riclep\Storyblok\Routes\StoryblokRoutes;
use Storyblok\Api\StoryblokClient;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;

class StoryblokRoutesTest extends TestCase
{
    protected int $httpRequests = 0;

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

    /**
     * Builds a service whose HTTP client counts requests.
     *
     * @param  array<int, MockResponse>  $responses
     */
    protected function service(array $responses = []): StoryblokRoutes
    {
        $this->httpRequests = 0;

        $httpClient = new MockHttpClient(function () use (&$responses) {
            $this->httpRequests++;

            return array_shift($responses) ?? new MockResponse('{}', ['http_code' => 500]);
        }, 'https://api.storyblok.com');

        $client = (new StoryblokClient('https://api.storyblok.com', 'testing'))->withHttpClient($httpClient);

        return new StoryblokRoutes(new RouteManifestStore, new RouteDiscovery($client));
    }

    public function test_it_is_resolvable_from_the_container(): void
    {
        $this->assertInstanceOf(StoryblokRoutes::class, resolve(StoryblokRoutes::class));
    }

    public function test_all_and_entries_return_null_without_a_manifest(): void
    {
        $service = $this->service();

        $this->assertNull($service->all());
        $this->assertNull($service->entries());
        $this->assertNull($service->entry('/about'));
    }

    public function test_all_returns_a_list_of_paths(): void
    {
        $this->seedManifest('/', '/about-us');

        $this->assertSame(['/', '/about-us'], $this->service()->all());
    }

    public function test_entries_returns_path_to_metadata(): void
    {
        $this->seedManifest('/about-us');

        $this->assertSame($this->routes('/about-us'), $this->service()->entries());
    }

    public function test_entry_returns_metadata_or_null(): void
    {
        $this->seedManifest('/about-us');
        $service = $this->service();

        $this->assertSame('page', $service->entry('/about-us')['component']);
        $this->assertNull($service->entry('/missing'));
    }

    public function test_exists_and_entry_normalise_paths_consistently(): void
    {
        $this->seedManifest('/', '/blog/post');
        $service = $this->service();

        foreach (['blog/post', '/blog/post/', '//blog//post', '/blog/post?page=2'] as $path) {
            $this->assertTrue($service->exists($path), $path);
            $this->assertNotNull($service->entry($path), $path);
            $this->assertSame(RouteLookup::Found, $service->lookup($path), $path);
        }

        $this->assertTrue($service->exists(''));
        $this->assertFalse($service->exists('/Blog/Post'));
    }

    public function test_lookup_has_three_states(): void
    {
        $service = $this->service();
        $this->assertSame(RouteLookup::NoManifest, $service->lookup('/a'));

        $this->seedManifest('/a');
        $service = $this->service();

        $this->assertSame(RouteLookup::Found, $service->lookup('/a'));
        $this->assertSame(RouteLookup::NotFound, $service->lookup('/b'));
    }

    public function test_an_empty_manifest_is_not_treated_as_missing(): void
    {
        $this->seedManifest();
        $service = $this->service();

        $this->assertSame([], $service->all());
        $this->assertSame(RouteLookup::NotFound, $service->lookup('/a'));
        $this->assertFalse($service->exists('/a'));
    }

    public function test_exists_without_a_manifest_follows_the_failure_setting(): void
    {
        $service = $this->service();

        config(['storyblok.routes.failure' => 'allow']);
        $this->assertTrue($service->exists('/a'));

        config(['storyblok.routes.failure' => 'deny']);
        $this->assertFalse($service->exists('/a'));
    }

    public function test_unknown_failure_setting_denies_when_no_manifest_exists(): void
    {
        config(['storyblok.routes.failure' => 'unexpected']);

        $this->assertFalse($this->service()->exists('/a'));
    }

    public function test_failed_cache_write_returns_a_failed_refresh_result(): void
    {
        $store = \Mockery::mock(RouteManifestStore::class);
        $store->shouldReceive('put')->once()->andReturn(false);
        $story = ['name' => 'About', 'full_slug' => 'about', 'content' => ['component' => 'page']];
        $httpClient = new MockHttpClient([
            new MockResponse(json_encode(['stories' => [$story]]), [
                'response_headers' => ['total' => '1'],
            ]),
        ], 'https://api.storyblok.com');
        $client = (new StoryblokClient('https://api.storyblok.com', 'testing'))->withHttpClient($httpClient);
        $service = new StoryblokRoutes($store, new RouteDiscovery($client));
        Log::spy();

        $result = $service->refresh();

        $this->assertFalse($result->success);
        $this->assertStringContainsString('cache', $result->error);
        Log::shouldHaveReceived('error')->once();
    }

    public function test_failure_setting_does_not_affect_a_loaded_manifest(): void
    {
        $this->seedManifest('/a');
        config(['storyblok.routes.failure' => 'deny']);
        $service = $this->service();

        $this->assertTrue($service->exists('/a'));
        $this->assertFalse($service->exists('/b'));

        config(['storyblok.routes.failure' => 'allow']);
        $this->assertFalse($service->exists('/b'));
    }

    public function test_current_uses_the_request_path(): void
    {
        $this->seedManifest('/about us');
        $service = $this->service();

        $this->app->instance('request', Request::create('/about%20us/?x=1'));
        $this->assertTrue($service->current());

        $this->app->instance('request', Request::create('/nope'));
        $this->assertFalse($service->current());
    }

    public function test_current_without_a_manifest_follows_the_failure_setting(): void
    {
        $service = $this->service();
        $this->app->instance('request', Request::create('/anything'));

        config(['storyblok.routes.failure' => 'deny']);
        $this->assertFalse($service->current());

        config(['storyblok.routes.failure' => 'allow']);
        $this->assertTrue($service->current());
    }

    public function test_draft_is_read_at_call_time(): void
    {
        config(['storyblok.draft' => false]);
        $this->seedManifest('/published-only');
        $service = $this->service();

        $this->assertTrue($service->exists('/published-only'));

        config(['storyblok.draft' => true]);
        $this->assertNull($service->entries());

        $this->seedManifest('/draft-only');
        $service = $this->service();
        $this->assertTrue($service->exists('/draft-only'));
        $this->assertFalse($service->exists('/published-only'));

        config(['storyblok.draft' => false]);
        $this->assertTrue($service->exists('/published-only'));
    }

    public function test_the_manifest_is_memoised_per_service_instance(): void
    {
        $this->seedManifest('/a');
        $service = $this->service();
        $service->all();

        Cache::flush();

        $this->assertSame(['/a'], $service->all());
    }

    public function test_the_service_is_scoped_so_octane_gets_a_fresh_instance(): void
    {
        $first = resolve(StoryblokRoutes::class);

        $this->assertSame($first, resolve(StoryblokRoutes::class));

        $this->app->forgetScopedInstances();

        $this->assertNotSame($first, resolve(StoryblokRoutes::class));
    }

    public function test_lookups_never_make_http_requests(): void
    {
        $service = $this->service();

        $service->all();
        $service->entries();
        $service->entry('/a');
        $service->lookup('/a');
        $service->exists('/a');
        $this->app->instance('request', Request::create('/a'));
        $service->current();

        $this->seedManifest('/a');
        $service = $this->service();
        $service->all();
        $service->entries();
        $service->entry('/a');
        $service->lookup('/b');
        $service->exists('/a');
        $service->current();

        $this->assertSame(0, $this->httpRequests);
    }

    public function test_refresh_builds_the_manifest(): void
    {
        $story = ['name' => 'About', 'full_slug' => 'about', 'is_folder' => false, 'content' => ['component' => 'page']];
        $service = $this->service([
            new MockResponse(json_encode(['stories' => [$story], 'cv' => 1, 'rels' => [], 'links' => []]), ['response_headers' => ['total' => '1']]),
        ]);

        $result = $service->refresh();

        $this->assertTrue($result->success);
        $this->assertSame(1, $this->httpRequests);
        $this->assertSame(['/about'], $service->all());
        $this->assertSame(1, $this->httpRequests);
    }

    public function test_refresh_replaces_a_memoised_manifest(): void
    {
        $this->seedManifest('/old');
        $service = $this->service([
            new MockResponse(json_encode(['stories' => [], 'cv' => 1, 'rels' => [], 'links' => []]), ['response_headers' => ['total' => '0']]),
        ]);
        $this->assertTrue($service->exists('/old'));

        $this->assertTrue($service->refresh()->success);

        $this->assertSame([], $service->all());
    }

    public function test_failed_refresh_is_logged_and_keeps_the_old_manifest(): void
    {
        $this->seedManifest('/old');
        Log::shouldReceive('error')->once();
        $service = $this->service([new MockResponse('{}', ['http_code' => 429])]);

        $result = $service->refresh();

        $this->assertFalse($result->success);
        $this->assertNotNull($result->error);
        $this->assertSame(['/old'], $service->all());
    }

    public function test_clear_removes_only_the_manifest(): void
    {
        $this->seedManifest('/a');
        Cache::put('content-entry', 'keep');
        $service = $this->service();
        $this->assertSame(['/a'], $service->all());

        $service->clear();

        $this->assertNull($service->all());
        $this->assertSame('keep', Cache::get('content-entry'));
    }
}
