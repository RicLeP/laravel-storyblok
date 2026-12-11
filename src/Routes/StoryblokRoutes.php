<?php

namespace Riclep\Storyblok\Routes;

use Illuminate\Support\Facades\Log;

/**
 * Reads the cached route manifest. Lookups only read the cache and never call
 * Storyblok; only refresh() does.
 *
 * @phpstan-import-type Envelope from RouteManifestStore
 */
class StoryblokRoutes
{
    /**
     * The manifest loaded during this request, keyed by its cache key so a
     * change to the draft setting or content types is never served stale.
     *
     * @var array{key: string, envelope: Envelope|null}|null
     */
    protected ?array $loaded = null;

    public function __construct(
        protected RouteManifestStore $store,
        protected RouteDiscovery $discovery,
    ) {}

    /**
     * @return array<int, string>|null
     */
    public function all(): ?array
    {
        $entries = $this->entries();

        return $entries === null ? null : array_map('strval', array_keys($entries));
    }

    /**
     * @return array<string, array<string, string|null>>|null
     */
    public function entries(): ?array
    {
        return $this->manifest()['routes'] ?? null;
    }

    /**
     * @return array<string, string|null>|null
     */
    public function entry(string $path): ?array
    {
        return $this->entries()[RoutePath::normalise($path)] ?? null;
    }

    /**
     * Distinguishes an invalid path from a manifest that cannot validate.
     */
    public function lookup(string $path): RouteLookup
    {
        $entries = $this->entries();

        if ($entries === null) {
            return RouteLookup::NoManifest;
        }

        return isset($entries[RoutePath::normalise($path)]) ? RouteLookup::Found : RouteLookup::NotFound;
    }

    /**
     * With no manifest the `failure` setting decides: allow is true, deny is
     * false.
     */
    public function exists(string $path): bool
    {
        return match ($this->lookup($path)) {
            RouteLookup::Found => true,
            RouteLookup::NotFound => false,
            RouteLookup::NoManifest => config('storyblok.routes.failure', 'allow') === 'allow',
        };
    }

    public function current(): bool
    {
        return $this->exists(request()->decodedPath());
    }

    /**
     * Rebuilds the manifest. The existing manifest is only replaced after a
     * fully successful refresh. Failures are logged.
     */
    public function refresh(): RefreshResult
    {
        $result = $this->discovery->discover();

        if ($result->success && ! $this->store->put($result)) {
            $result = RefreshResult::failure('The route manifest could not be written to the cache; verify the cache configuration and TTL.', $result->fetched);
        }

        $this->loaded = null;

        if (! $result->success) {
            Log::error('Storyblok route manifest refresh failed: '.$result->error);
        }

        return $result;
    }

    /**
     * Removes this manifest only, not content cache entries.
     */
    public function clear(): void
    {
        $this->store->forget();
        $this->loaded = null;
    }

    /**
     * @return Envelope|null
     */
    protected function manifest(): ?array
    {
        $key = $this->store->key();

        if ($this->loaded === null || $this->loaded['key'] !== $key) {
            $this->loaded = ['key' => $key, 'envelope' => $this->store->get()];
        }

        return $this->loaded['envelope'];
    }
}
