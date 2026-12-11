<?php

namespace Riclep\Storyblok\Tests;

use Riclep\Storyblok\Routes\RouteDiscovery;
use Riclep\Storyblok\Routes\RoutePath;
use Riclep\Storyblok\StoryblokServiceProvider;
use Storyblok\Api\StoryblokClient;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;

class RouteDiscoveryTest extends TestCase
{
    /**
     * @var array<int, string>
     */
    protected array $requestedUrls = [];

    /**
     * @param  array<int, MockResponse>  $responses
     */
    protected function discovery(array $responses): RouteDiscovery
    {
        $this->requestedUrls = [];

        $httpClient = new MockHttpClient(function (string $method, string $url) use (&$responses) {
            $this->requestedUrls[] = urldecode($url);

            return array_shift($responses) ?? new MockResponse('{}', ['http_code' => 500]);
        }, 'https://api.storyblok.com');

        $client = (new StoryblokClient('https://api.storyblok.com', 'testing'))->withHttpClient($httpClient);

        return new RouteDiscovery($client);
    }

    /**
     * @param  array<int, array<string, mixed>>  $stories
     */
    protected function page(array $stories, int $total, int $status = 200): MockResponse
    {
        return new MockResponse(
            json_encode(['stories' => $stories, 'cv' => 1, 'rels' => [], 'links' => []]),
            ['http_code' => $status, 'response_headers' => ['total' => (string) $total]]
        );
    }

    protected function fixtureStories(): array
    {
        return json_decode(file_get_contents(__DIR__.'/Fixtures/routes-stories.json'), true)['stories'];
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    protected function makeStories(int $count, int $offset = 0): array
    {
        return array_map(fn (int $i) => ['name' => 'Story '.$i, 'full_slug' => 'story-'.$i, 'content' => ['component' => 'page']], range($offset + 1, $offset + $count));
    }

    public function test_routes_config_is_off_by_default(): void
    {
        $this->assertSame([
            'enabled' => false,
            'content_types' => null,
            'cache' => ['key' => 'storyblok.routes', 'ttl' => null],
            'failure' => 'allow',
            'exclude' => [],
        ], config('storyblok.routes'));
    }

    public function test_discovers_routes_skipping_folders_and_deduplicating(): void
    {
        $stories = $this->fixtureStories();

        $result = $this->discovery([$this->page($stories, count($stories))])->discover();

        $this->assertTrue($result->success);
        $this->assertNull($result->error);
        $this->assertSame(7, $result->fetched);
        $this->assertSame(2, $result->filtered);
        $this->assertSame(5, $result->discovered);
        $this->assertSame(['/', '/blog/post', '/custom/path', '/odd', '/blog/home'], array_keys($result->routes));
    }

    public function test_path_override_beats_full_slug(): void
    {
        $stories = $this->fixtureStories();

        $result = $this->discovery([$this->page($stories, count($stories))])->discover();

        $this->assertArrayHasKey('/custom/path', $result->routes);
        $this->assertArrayNotHasKey('/something-else', $result->routes);
    }

    public function test_root_home_maps_to_slash_but_nested_home_does_not(): void
    {
        $stories = $this->fixtureStories();

        $result = $this->discovery([$this->page($stories, count($stories))])->discover();

        $this->assertArrayHasKey('/', $result->routes);
        $this->assertArrayNotHasKey('/home', $result->routes);
        $this->assertArrayHasKey('/blog/home', $result->routes);
    }

    public function test_metadata_is_captured_and_tolerates_missing_content(): void
    {
        $stories = $this->fixtureStories();

        $result = $this->discovery([$this->page($stories, count($stories))])->discover();

        $this->assertSame([
            'name' => 'Home',
            'component' => 'page',
            'created_at' => '2024-01-01T00:00:00.000Z',
            'first_published_at' => '2024-01-02T00:00:00.000Z',
            'published_at' => '2024-01-03T00:00:00.000Z',
            'updated_at' => '2024-01-04T00:00:00.000Z',
        ], $result->routes['/']);

        $this->assertNull($result->routes['/odd']['component']);
        $this->assertNull($result->routes['/odd']['published_at']);
    }

    public function test_duplicates_keep_the_first_story(): void
    {
        $result = $this->discovery([$this->page([
            ['name' => 'First', 'full_slug' => 'about'],
            ['name' => 'Second', 'full_slug' => '/about/'],
        ], 2)])->discover();

        $this->assertSame(1, $result->discovered);
        $this->assertSame(1, $result->filtered);
        $this->assertSame('First', $result->routes['/about']['name']);
    }

    public function test_exclude_patterns_are_applied(): void
    {
        config(['storyblok.routes.exclude' => ['blog/*', '/odd']]);
        $stories = $this->fixtureStories();

        $result = $this->discovery([$this->page($stories, count($stories))])->discover();

        $this->assertSame(['/', '/custom/path'], array_keys($result->routes));
    }

    public function test_container_client_is_not_used_when_draft_mode_differs_from_its_token(): void
    {
        config(['storyblok.draft' => false]);
        (new StoryblokServiceProvider($this->app))->register();

        $this->assertFalse(config('storyblok.client_draft'));

        config([
            'storyblok.draft' => true,
        ]);

        $result = (new RouteDiscovery)->discover();

        $this->assertFalse($result->success);
        $this->assertStringContainsString('draft mode', $result->error);
    }

    public function test_paginates_through_every_page(): void
    {
        $result = $this->discovery([
            $this->page($this->makeStories(100), 250),
            $this->page($this->makeStories(100, 100), 250),
            $this->page($this->makeStories(50, 200), 250),
        ])->discover();

        $this->assertTrue($result->success);
        $this->assertSame(250, $result->fetched);
        $this->assertSame(250, $result->discovered);
        $this->assertCount(3, $this->requestedUrls);
        $this->assertStringContainsString('page=1', $this->requestedUrls[0]);
        $this->assertStringContainsString('page=3', $this->requestedUrls[2]);
        $this->assertStringContainsString('per_page=100', $this->requestedUrls[0]);
    }

    public function test_count_mismatch_fails(): void
    {
        $result = $this->discovery([$this->page($this->makeStories(3), 5)])->discover();

        $this->assertFalse($result->success);
        $this->assertStringContainsString('reported 5', $result->error);
        $this->assertSame([], $result->routes);
    }

    public function test_empty_success_is_not_a_failure(): void
    {
        $result = $this->discovery([$this->page([], 0)])->discover();

        $this->assertTrue($result->success);
        $this->assertSame(0, $result->discovered);
        $this->assertSame([], $result->routes);
    }

    public function test_error_response_fails(): void
    {
        $result = $this->discovery([new MockResponse('{"error":"boom"}', ['http_code' => 500])])->discover();

        $this->assertFalse($result->success);
        $this->assertStringContainsString('500', $result->error);
    }

    public function test_rate_limit_fails(): void
    {
        $result = $this->discovery([new MockResponse('{}', ['http_code' => 429])])->discover();

        $this->assertFalse($result->success);
        $this->assertStringContainsString('429', $result->error);
        $this->assertCount(1, $this->requestedUrls);
    }

    public function test_failure_mid_pagination_fails_whole_refresh(): void
    {
        $result = $this->discovery([
            $this->page($this->makeStories(100), 150),
            new MockResponse('{}', ['http_code' => 503]),
        ])->discover();

        $this->assertFalse($result->success);
        $this->assertStringContainsString('page 2', $result->error);
        $this->assertSame([], $result->routes);
    }

    public function test_transport_error_fails(): void
    {
        $result = $this->discovery([new MockResponse('', ['error' => 'timeout'])])->discover();

        $this->assertFalse($result->success);
        $this->assertNotNull($result->error);
    }

    public function test_missing_total_header_fails(): void
    {
        $result = $this->discovery([new MockResponse('{"stories":[],"cv":1,"links":[]}')])->discover();

        $this->assertFalse($result->success);
    }

    public function test_malformed_body_fails(): void
    {
        $result = $this->discovery([new MockResponse('{"nope":true}', ['response_headers' => ['total' => '1']])])->discover();

        $this->assertFalse($result->success);
    }

    public function test_content_types_filter_is_sent_to_the_api(): void
    {
        config(['storyblok.routes.content_types' => ['page', 'article']]);

        $this->discovery([$this->page([], 0)])->discover();

        $this->assertStringContainsString('filter_query[component][in]=page,article', $this->requestedUrls[0]);
    }

    public function test_no_content_type_filter_when_empty_or_null(): void
    {
        foreach ([null, []] as $contentTypes) {
            config(['storyblok.routes.content_types' => $contentTypes]);

            $this->discovery([$this->page([], 0)])->discover();

            $this->assertStringNotContainsString('filter_query', $this->requestedUrls[0]);
        }
    }

    public function test_published_version_is_requested_when_not_draft(): void
    {
        config(['storyblok.draft' => false]);

        $this->discovery([$this->page([], 0)])->discover();

        $this->assertStringContainsString('version=published', $this->requestedUrls[0]);
    }

    public function test_draft_version_is_requested_when_draft(): void
    {
        config(['storyblok.draft' => true]);

        $this->discovery([$this->page([], 0)])->discover();

        $this->assertStringContainsString('version=draft', $this->requestedUrls[0]);
    }

    public function test_normalisation(): void
    {
        $this->assertSame('/', RoutePath::normalise(''));
        $this->assertSame('/', RoutePath::normalise('/'));
        $this->assertSame('/', RoutePath::normalise('///'));
        $this->assertSame('/about-us', RoutePath::normalise('about-us'));
        $this->assertSame('/about-us', RoutePath::normalise('/about-us/'));
        $this->assertSame('/a/b', RoutePath::normalise('//a///b//'));
        $this->assertSame('/a/b', RoutePath::normalise('/a/b?x=1'));
        $this->assertSame('/About', RoutePath::normalise('About'));
    }
}
