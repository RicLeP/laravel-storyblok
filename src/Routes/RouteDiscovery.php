<?php

namespace Riclep\Storyblok\Routes;

use Illuminate\Support\Str;
use Storyblok\Api\StoryblokClientInterface;
use Throwable;

class RouteDiscovery
{
    protected const PER_PAGE = 100;

    public function __construct(protected ?StoryblokClientInterface $client = null) {}

    /**
     * Fetches every story and builds the path-to-metadata map. Any failure
     * fails the whole discovery; there are no retries.
     */
    public function discover(): RefreshResult
    {
        $stories = [];
        $fetched = 0;

        try {
            if ($this->client === null) {
                $clientDraft = config('storyblok.client_draft');

                if (is_bool($clientDraft) && $clientDraft !== (bool) config('storyblok.draft')) {
                    return RefreshResult::failure('The Storyblok client draft mode does not match the requested draft mode.');
                }

                $client = resolve('Storyblok\\Api\\StoryblokClient');
            } else {
                $client = $this->client;
            }

            $page = 1;
            $totalPages = 1;
            $total = 0;

            do {
                $response = $client->request('GET', '/v2/cdn/stories', ['query' => $this->query($page)]);

                $status = $response->getStatusCode();

                if ($status < 200 || $status >= 300) {
                    return RefreshResult::failure("Storyblok returned HTTP {$status} for page {$page}.", $fetched);
                }

                if ($page === 1) {
                    $total = $this->totalFromHeaders($response->getHeaders(false));

                    if ($total === null) {
                        return RefreshResult::failure('Storyblok response is missing a valid total header.');
                    }

                    $totalPages = max(1, (int) ceil($total / self::PER_PAGE));
                }

                $body = $response->toArray(false);

                if (! isset($body['stories']) || ! is_array($body['stories'])) {
                    return RefreshResult::failure("Storyblok response for page {$page} has no stories list.", $fetched);
                }

                foreach ($body['stories'] as $story) {
                    $stories[] = $story;
                }

                $fetched += count($body['stories']);
                $page++;
            } while ($page <= $totalPages);
        } catch (Throwable $e) {
            return RefreshResult::failure('Route discovery failed: '.$e->getMessage(), $fetched);
        }

        if ($fetched !== $total) {
            return RefreshResult::failure("Fetched {$fetched} stories but Storyblok reported {$total}.", $fetched);
        }

        return $this->build($stories);
    }

    /**
     * @return array<string, mixed>
     */
    protected function query(int $page): array
    {
        $query = [
            'version' => config('storyblok.draft') ? 'draft' : 'published',
            'per_page' => self::PER_PAGE,
            'page' => $page,
        ];

        $contentTypes = array_values(array_filter((array) config('storyblok.routes.content_types')));

        if ($contentTypes !== []) {
            $query['filter_query'] = ['component' => ['in' => implode(',', $contentTypes)]];
        }

        return $query;
    }

    /**
     * @param  array<string, array<int, string>>  $headers
     */
    protected function totalFromHeaders(array $headers): ?int
    {
        $headers = array_change_key_case($headers);
        $value = $headers['total'][0] ?? null;

        return is_numeric($value) && (int) $value >= 0 ? (int) $value : null;
    }

    /**
     * @param  array<int, mixed>  $stories
     */
    protected function build(array $stories): RefreshResult
    {
        $routes = [];
        $filtered = 0;
        $exclude = array_values(array_filter(array_map(static function (mixed $pattern): string {
            $pattern = (string) $pattern;

            if ($pattern === '' || str_starts_with($pattern, '/')) {
                return $pattern;
            }

            return '/'.$pattern;
        }, (array) config('storyblok.routes.exclude'))));

        foreach ($stories as $story) {
            if (! is_array($story) || ! empty($story['is_folder'])) {
                $filtered++;

                continue;
            }

            $path = $this->extractPath($story);

            if ($path === null || Str::is($exclude, $path) || isset($routes[$path])) {
                $filtered++;

                continue;
            }

            $content = $story['content'] ?? null;

            $routes[$path] = [
                'name' => $this->stringOrNull($story['name'] ?? null),
                'component' => is_array($content) ? $this->stringOrNull($content['component'] ?? null) : null,
                'created_at' => $this->stringOrNull($story['created_at'] ?? null),
                'first_published_at' => $this->stringOrNull($story['first_published_at'] ?? null),
                'published_at' => $this->stringOrNull($story['published_at'] ?? null),
                'updated_at' => $this->stringOrNull($story['updated_at'] ?? null),
            ];
        }

        return RefreshResult::success($routes, count($stories), $filtered);
    }

    /**
     * @param  array<string, mixed>  $story
     */
    protected function extractPath(array $story): ?string
    {
        $raw = $this->stringOrNull($story['path'] ?? null) ?? $this->stringOrNull($story['full_slug'] ?? null);

        if ($raw === null) {
            return null;
        }

        $path = RoutePath::normalise($raw);

        return $path === '/home' ? '/' : $path;
    }

    protected function stringOrNull(mixed $value): ?string
    {
        return is_string($value) && $value !== '' ? $value : null;
    }
}
