<?php

namespace Riclep\Storyblok\Tests;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Date;
use Riclep\Storyblok\Routes\RefreshResult;
use Riclep\Storyblok\Routes\RouteDiscovery;
use Riclep\Storyblok\Routes\RouteManifestStore;
use Storyblok\Api\StoryblokClient;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;

class RouteManifestStoreTest extends TestCase
{
    /**
     * @param  array<string, array<string, string|null>>  $routes
     */
    protected function successfulResult(array $routes = [], int $filtered = 0): RefreshResult
    {
        return RefreshResult::success($routes, count($routes) + $filtered, $filtered);
    }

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
                'updated_at' => '2024-01-04T00:00:00.000Z',
            ];
        }

        return $routes;
    }

    /**
     * @param  array<int, MockResponse>  $responses
     */
    protected function discovery(array $responses): RouteDiscovery
    {
        $httpClient = new MockHttpClient(function () use (&$responses) {
            return array_shift($responses) ?? new MockResponse('{}', ['http_code' => 500]);
        }, 'https://api.storyblok.com');

        return new RouteDiscovery((new StoryblokClient('https://api.storyblok.com', 'testing'))->withHttpClient($httpClient));
    }

    /**
     * @param  array<int, array<string, mixed>>  $stories
     */
    protected function page(array $stories, int $total): MockResponse
    {
        return new MockResponse(
            json_encode(['stories' => $stories, 'cv' => 1, 'rels' => [], 'links' => []]),
            ['response_headers' => ['total' => (string) $total]]
        );
    }

    public function test_key_is_derived_from_the_configured_base_key(): void
    {
        config(['storyblok.routes.cache.key' => 'my.manifest']);

        $this->assertStringStartsWith('my.manifest.', (new RouteManifestStore)->key());
    }

    public function test_draft_and_published_keys_differ(): void
    {
        $store = new RouteManifestStore;

        config(['storyblok.draft' => false]);
        $publishedKey = $store->key();

        config(['storyblok.draft' => true]);
        $draftKey = $store->key();

        $this->assertNotSame($publishedKey, $draftKey);
        $this->assertStringContainsString('published', $publishedKey);
        $this->assertStringContainsString('draft', $draftKey);
    }

    public function test_draft_setting_is_read_at_call_time_not_construction(): void
    {
        config(['storyblok.draft' => false]);
        $store = new RouteManifestStore;

        config(['storyblok.draft' => true]);

        $this->assertStringContainsString('draft', $store->key());
    }

    public function test_different_content_types_have_different_keys(): void
    {
        $store = new RouteManifestStore;

        config(['storyblok.routes.content_types' => ['page']]);
        $pageKey = $store->key();

        config(['storyblok.routes.content_types' => ['article']]);
        $articleKey = $store->key();

        config(['storyblok.routes.content_types' => null]);
        $allKey = $store->key();

        $this->assertCount(3, array_unique([$pageKey, $articleKey, $allKey]));
    }

    public function test_content_type_prefixes_do_not_collide(): void
    {
        $store = new RouteManifestStore;

        config(['storyblok.routes.content_types' => ['page', 'article']]);
        $combinedKey = $store->key();

        config(['storyblok.routes.content_types' => ['pagearticle']]);

        $this->assertNotSame($combinedKey, $store->key());
    }

    public function test_content_type_order_and_duplicates_do_not_change_the_key(): void
    {
        $store = new RouteManifestStore;

        config(['storyblok.routes.content_types' => ['page', 'article']]);
        $key = $store->key();

        config(['storyblok.routes.content_types' => ['article', 'page', 'page']]);

        $this->assertSame($key, $store->key());
    }

    public function test_null_and_empty_content_types_share_a_key(): void
    {
        $store = new RouteManifestStore;

        config(['storyblok.routes.content_types' => null]);
        $nullKey = $store->key();

        config(['storyblok.routes.content_types' => []]);

        $this->assertSame($nullKey, $store->key());
    }

    public function test_get_returns_null_when_there_is_no_manifest(): void
    {
        $this->assertNull((new RouteManifestStore)->get());
    }

    public function test_stores_the_envelope(): void
    {
        Date::setTestNow('2026-01-02 03:04:05');
        config(['storyblok.draft' => false, 'storyblok.routes.content_types' => ['page', 'article']]);
        $routes = $this->routes('/about-us', '/contact');

        $stored = (new RouteManifestStore)->put($this->successfulResult($routes));

        $this->assertTrue($stored);
        $this->assertSame([
            'meta' => [
                'generated_at' => Date::now()->toIso8601String(),
                'version' => 'published',
                'content_types' => ['article', 'page'],
                'count' => 2,
            ],
            'routes' => $routes,
        ], (new RouteManifestStore)->get());
    }

    public function test_non_positive_ttl_does_not_replace_an_existing_manifest(): void
    {
        $store = new RouteManifestStore;
        $store->put($this->successfulResult($this->routes('/keep-me')));
        $existingManifest = $store->get();

        foreach ([0, -1] as $ttl) {
            config(['storyblok.routes.cache.ttl' => $ttl]);

            $this->assertFalse($store->put($this->successfulResult($this->routes('/replacement'))));
            $this->assertSame($existingManifest, $store->get());
        }
    }

    public function test_date_interval_ttl_is_supported(): void
    {
        config(['storyblok.routes.cache.ttl' => new \DateInterval('PT30S')]);

        $stored = (new RouteManifestStore)->put($this->successfulResult($this->routes('/about')));

        $this->assertTrue($stored);
        $this->assertSame(['/about'], array_keys((new RouteManifestStore)->get()['routes']));
    }

    public function test_envelope_records_draft_version_and_all_content_types(): void
    {
        config(['storyblok.draft' => true, 'storyblok.routes.content_types' => null]);

        (new RouteManifestStore)->put($this->successfulResult($this->routes('/a')));

        $manifest = (new RouteManifestStore)->get();

        $this->assertSame('draft', $manifest['meta']['version']);
        $this->assertSame([], $manifest['meta']['content_types']);
    }

    public function test_the_envelope_is_stored_under_the_derived_key(): void
    {
        $store = new RouteManifestStore;

        $store->put($this->successfulResult($this->routes('/a')));

        $this->assertTrue(Cache::has($store->key()));
        $this->assertFalse(Cache::has('storyblok.routes'));
    }

    public function test_draft_and_published_manifests_never_share_an_entry(): void
    {
        $store = new RouteManifestStore;

        config(['storyblok.draft' => false]);
        $store->put($this->successfulResult($this->routes('/published-only')));

        config(['storyblok.draft' => true]);
        $this->assertNull($store->get());

        $store->put($this->successfulResult($this->routes('/draft-only')));

        $this->assertSame(['/draft-only'], array_keys($store->get()['routes']));

        config(['storyblok.draft' => false]);
        $this->assertSame(['/published-only'], array_keys($store->get()['routes']));
    }

    public function test_different_content_types_never_share_an_entry(): void
    {
        $store = new RouteManifestStore;

        config(['storyblok.routes.content_types' => ['page']]);
        $store->put($this->successfulResult($this->routes('/page-only')));

        config(['storyblok.routes.content_types' => ['article']]);
        $this->assertNull($store->get());

        $store->put($this->successfulResult($this->routes('/article-only')));

        $this->assertSame(['/article-only'], array_keys($store->get()['routes']));

        config(['storyblok.routes.content_types' => ['page']]);
        $this->assertSame(['/page-only'], array_keys($store->get()['routes']));
    }

    public function test_failed_refresh_preserves_the_existing_manifest(): void
    {
        $store = new RouteManifestStore;
        $store->put($this->successfulResult($this->routes('/keep-me')));
        $before = $store->get();

        $stored = $store->put(RefreshResult::failure('Storyblok returned HTTP 500 for page 1.'));

        $this->assertFalse($stored);
        $this->assertSame($before, $store->get());
    }

    public function test_failed_refresh_with_routes_still_preserves_the_existing_manifest(): void
    {
        $store = new RouteManifestStore;
        $store->put($this->successfulResult($this->routes('/keep-me')));
        $before = $store->get();

        $stored = $store->put(new RefreshResult(false, 5, 0, 1, 'partial', $this->routes('/partial')));

        $this->assertFalse($stored);
        $this->assertSame($before, $store->get());
    }

    public function test_inconsistent_success_result_is_not_stored(): void
    {
        $store = new RouteManifestStore;
        $store->put($this->successfulResult($this->routes('/keep-me')));
        $before = $store->get();

        $stored = $store->put(new RefreshResult(true, 3, 0, 3, null, $this->routes('/only-one')));

        $this->assertFalse($stored);
        $this->assertSame($before, $store->get());
    }

    public function test_failed_refresh_does_not_create_a_manifest(): void
    {
        $store = new RouteManifestStore;

        $store->put(RefreshResult::failure('boom'));

        $this->assertNull($store->get());
        $this->assertFalse(Cache::has($store->key()));
    }

    public function test_mid_pagination_failure_preserves_the_existing_manifest(): void
    {
        $store = new RouteManifestStore;
        $store->put($this->successfulResult($this->routes('/keep-me')));
        $before = $store->get();

        $result = $this->discovery([
            $this->page($this->makeStories(100), 150),
            new MockResponse('{}', ['http_code' => 503]),
        ])->discover();

        $this->assertFalse($store->put($result));
        $this->assertSame($before, $store->get());
    }

    public function test_count_mismatch_preserves_the_existing_manifest(): void
    {
        $store = new RouteManifestStore;
        $store->put($this->successfulResult($this->routes('/keep-me')));
        $before = $store->get();

        $result = $this->discovery([$this->page($this->makeStories(3), 5)])->discover();

        $this->assertFalse($store->put($result));
        $this->assertSame($before, $store->get());
    }

    public function test_rate_limited_refresh_preserves_the_existing_manifest(): void
    {
        $store = new RouteManifestStore;
        $store->put($this->successfulResult($this->routes('/keep-me')));
        $before = $store->get();

        $result = $this->discovery([new MockResponse('{}', ['http_code' => 429])])->discover();

        $this->assertFalse($store->put($result));
        $this->assertSame($before, $store->get());
    }

    public function test_successful_refresh_replaces_the_existing_manifest(): void
    {
        $store = new RouteManifestStore;
        $store->put($this->successfulResult($this->routes('/old')));

        $result = $this->discovery([$this->page($this->makeStories(2), 2)])->discover();

        $this->assertTrue($store->put($result));
        $this->assertSame(['/story-1', '/story-2'], array_keys($store->get()['routes']));
        $this->assertSame(2, $store->get()['meta']['count']);
    }

    public function test_successful_refresh_with_zero_stories_replaces_the_manifest(): void
    {
        $store = new RouteManifestStore;
        $store->put($this->successfulResult($this->routes('/old', '/older')));

        $result = $this->discovery([$this->page([], 0)])->discover();

        $this->assertTrue($result->success);
        $this->assertTrue($store->put($result));

        $manifest = $store->get();

        $this->assertNotNull($manifest);
        $this->assertSame([], $manifest['routes']);
        $this->assertSame(0, $manifest['meta']['count']);
    }

    public function test_empty_success_creates_a_manifest_distinct_from_no_manifest(): void
    {
        $store = new RouteManifestStore;

        $this->assertNull($store->get());

        $store->put($this->successfulResult());

        $this->assertNotNull($store->get());
    }

    public function test_corrupt_cache_entries_are_treated_as_no_manifest(): void
    {
        $store = new RouteManifestStore;

        foreach (['a string', ['routes' => []], ['meta' => [], 'routes' => 'nope']] as $value) {
            Cache::forever($store->key(), $value);

            $this->assertNull($store->get());
        }
    }

    public function test_null_ttl_stores_forever(): void
    {
        config(['storyblok.routes.cache.ttl' => null]);
        $store = new RouteManifestStore;

        $store->put($this->successfulResult($this->routes('/a')));

        $this->travel(10)->years();

        $this->assertNotNull($store->get());
    }

    public function test_configured_ttl_is_applied_in_seconds(): void
    {
        config(['storyblok.routes.cache.ttl' => 60]);
        $store = new RouteManifestStore;

        $store->put($this->successfulResult($this->routes('/a')));

        $this->travel(30)->seconds();
        $this->assertNotNull($store->get());

        $this->travel(60)->seconds();
        $this->assertNull($store->get());
    }

    public function test_forget_removes_only_the_current_manifest(): void
    {
        $store = new RouteManifestStore;

        config(['storyblok.draft' => false]);
        $store->put($this->successfulResult($this->routes('/published')));
        config(['storyblok.draft' => true]);
        $store->put($this->successfulResult($this->routes('/draft')));
        Cache::forever('storyblok.something-else', 'content cache');

        $store->forget();

        $this->assertNull($store->get());
        config(['storyblok.draft' => false]);
        $this->assertNotNull($store->get());
        $this->assertSame('content cache', Cache::get('storyblok.something-else'));
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    protected function makeStories(int $count): array
    {
        return array_map(fn (int $i) => ['name' => 'Story '.$i, 'full_slug' => 'story-'.$i, 'content' => ['component' => 'page']], range(1, $count));
    }
}
