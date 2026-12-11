<?php

namespace Riclep\Storyblok\Tests;

use Illuminate\Support\Facades\Cache;
use Riclep\Storyblok\Routes\RefreshResult;
use Riclep\Storyblok\Routes\RouteManifestStore;
use Storyblok\Api\StoryblokClient;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;

class RoutesCommandTest extends TestCase
{
    /**
     * @var array<int, string>
     */
    protected array $requestedUrls = [];

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'storyblok.draft' => false,
            'storyblok.routes.enabled' => true,
        ]);
    }

    /**
     * @param  array<int, MockResponse>  $responses
     */
    protected function bindStoryblokClient(array $responses): void
    {
        $this->requestedUrls = [];

        $httpClient = new MockHttpClient(function (string $method, string $url) use (&$responses) {
            $this->requestedUrls[] = urldecode($url);

            return array_shift($responses) ?? new MockResponse('{}', ['http_code' => 500]);
        }, 'https://api.storyblok.com');

        $client = (new StoryblokClient('https://api.storyblok.com', 'testing'))->withHttpClient($httpClient);

        $this->app->instance('Storyblok\Api\StoryblokClient', $client);
    }

    /**
     * @param  array<int, array<string, mixed>>  $stories
     */
    protected function storiesResponse(array $stories, int $total): MockResponse
    {
        return new MockResponse(
            json_encode(['stories' => $stories, 'cv' => 1, 'rels' => [], 'links' => []]),
            ['http_code' => 200, 'response_headers' => ['total' => (string) $total]]
        );
    }

    /**
     * @return array<string, mixed>
     */
    protected function story(string $slug, bool $isFolder = false): array
    {
        return [
            'name' => 'Name of '.$slug,
            'full_slug' => $slug,
            'path' => null,
            'is_folder' => $isFolder,
            'content' => ['component' => 'page'],
            'created_at' => '2024-01-01T00:00:00.000Z',
            'first_published_at' => null,
            'published_at' => null,
            'updated_at' => null,
        ];
    }

    protected function seedManifest(string ...$paths): void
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

        (new RouteManifestStore)->put(RefreshResult::success($routes, count($routes), 0));
    }

    public function test_refresh_prints_counts_and_succeeds(): void
    {
        $this->bindStoryblokClient([
            $this->storiesResponse([
                $this->story('about-us'),
                $this->story('blog', isFolder: true),
                $this->story('contact'),
            ], 3),
        ]);

        $this->artisan('ls:routes:refresh')
            ->expectsOutputToContain('Retrieved: 3')
            ->expectsOutputToContain('Filtered: 1')
            ->expectsOutputToContain('Discovered: 2')
            ->assertExitCode(0);

        $this->assertSame(['/about-us', '/contact'], array_keys((new RouteManifestStore)->get()['routes']));
    }

    public function test_refresh_failure_exits_non_zero_and_prints_error(): void
    {
        $this->bindStoryblokClient([
            new MockResponse('{}', ['http_code' => 500]),
        ]);

        $this->artisan('ls:routes:refresh')
            ->expectsOutputToContain('Route manifest refresh failed: ')
            ->assertExitCode(1);

        $this->assertNull((new RouteManifestStore)->get());
    }

    public function test_failed_refresh_keeps_existing_manifest(): void
    {
        $this->seedManifest('/about-us', '/contact');

        $this->bindStoryblokClient([
            new MockResponse('{}', ['http_code' => 429]),
        ]);

        $this->artisan('ls:routes:refresh')->assertExitCode(1);

        $this->assertSame(['/about-us', '/contact'], array_keys((new RouteManifestStore)->get()['routes']));
    }

    public function test_list_prints_version_generated_time_count_and_paths(): void
    {
        $this->seedManifest('/about-us', '/contact');

        $this->artisan('ls:routes:list')
            ->expectsOutputToContain('Version: published')
            ->expectsOutputToContain('Generated:')
            ->expectsOutputToContain('Count: 2')
            ->expectsOutputToContain('/about-us')
            ->expectsOutputToContain('/contact')
            ->assertExitCode(0);
    }

    public function test_list_with_no_manifest_prints_empty_state_and_succeeds(): void
    {
        $this->artisan('ls:routes:list')
            ->expectsOutput('No manifest found. Run `ls:routes:refresh`.')
            ->assertExitCode(0);
    }

    public function test_list_makes_no_http_request(): void
    {
        $this->bindStoryblokClient([
            $this->storiesResponse([$this->story('about-us')], 1),
        ]);

        $this->seedManifest('/about-us');

        $this->artisan('ls:routes:list')->assertExitCode(0);

        $this->assertSame([], $this->requestedUrls);
    }

    public function test_list_never_refreshes_when_no_manifest(): void
    {
        $this->bindStoryblokClient([
            $this->storiesResponse([$this->story('about-us')], 1),
        ]);

        $this->artisan('ls:routes:list')
            ->expectsOutput('No manifest found. Run `ls:routes:refresh`.')
            ->assertExitCode(0);

        $this->assertSame([], $this->requestedUrls);
        $this->assertNull((new RouteManifestStore)->get());
    }

    public function test_commands_fail_without_http_or_cache_access_when_feature_is_disabled(): void
    {
        config(['storyblok.routes.enabled' => false]);
        $this->bindStoryblokClient([
            $this->storiesResponse([$this->story('about-us')], 1),
        ]);
        Cache::shouldReceive('get')->never();

        $this->artisan('ls:routes:refresh')
            ->expectsOutput('Storyblok route manifest is disabled.')
            ->assertExitCode(1);
        $this->artisan('ls:routes:list')
            ->expectsOutput('Storyblok route manifest is disabled.')
            ->assertExitCode(1);

        $this->assertSame([], $this->requestedUrls);
    }
}
