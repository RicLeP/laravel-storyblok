<?php

namespace Riclep\Storyblok\Routes;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Date;

/**
 * Reads and writes the route manifest envelope in the cache.
 *
 * The cache key is derived from the configured base key, the draft or
 * published version and a hash of the content types, so manifests for
 * different versions or content types never share an entry. The draft setting
 * and content types are read on every call, never at construction. This class
 * never calls Storyblok.
 *
 * @phpstan-type Envelope array{meta: array{generated_at: string, version: string, content_types: array<int, string>, count: int}, routes: array<string, array<string, string|null>>}
 */
class RouteManifestStore
{
    /**
     * The cache key for the manifest matching the current configuration.
     */
    public function key(): string
    {
        return implode('.', [
            (string) config('storyblok.routes.cache.key', 'storyblok.routes'),
            $this->version(),
            hash('sha256', json_encode($this->contentTypes())),
        ]);
    }

    /**
     * The stored envelope, or null when there is no (valid) manifest. An empty
     * manifest is still an envelope, so it is distinct from no manifest.
     *
     * @return Envelope|null
     */
    public function get(): ?array
    {
        $envelope = Cache::get($this->key());

        if (! is_array($envelope) || ! is_array($envelope['meta'] ?? null) || ! is_array($envelope['routes'] ?? null)) {
            return null;
        }

        return $envelope;
    }

    /**
     * Replaces the stored manifest with a successful refresh in a single cache
     * write. A failed, partial or inconsistent result is never written, so the
     * existing manifest is left untouched. Returns whether the manifest was
     * replaced.
     */
    public function put(RefreshResult $result): bool
    {
        if (! $result->success || $result->error !== null || $result->discovered !== count($result->routes)) {
            return false;
        }

        $ttl = config('storyblok.routes.cache.ttl');

        if ($ttl !== null && (! is_numeric($ttl) || (int) $ttl <= 0)) {
            return false;
        }

        $envelope = [
            'meta' => [
                'generated_at' => Date::now()->toIso8601String(),
                'version' => $this->version(),
                'content_types' => $this->contentTypes(),
                'count' => count($result->routes),
            ],
            'routes' => $result->routes,
        ];

        $ttl = config('storyblok.routes.cache.ttl');

        if ($ttl === null) {
            return Cache::forever($this->key(), $envelope);
        }

        return Cache::put($this->key(), $envelope, (int) $ttl);
    }

    /**
     * Removes the manifest for the current configuration only.
     */
    public function forget(): void
    {
        Cache::forget($this->key());
    }

    protected function version(): string
    {
        return config('storyblok.draft') ? 'draft' : 'published';
    }

    /**
     * Sorted, de-duplicated content types. Null and an empty list both mean
     * all types.
     *
     * @return array<int, string>
     */
    protected function contentTypes(): array
    {
        $contentTypes = array_values(array_unique(array_map('strval', array_filter((array) config('storyblok.routes.content_types')))));

        sort($contentTypes);

        return $contentTypes;
    }
}
