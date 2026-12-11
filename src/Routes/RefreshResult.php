<?php

namespace Riclep\Storyblok\Routes;

/**
 * The outcome of discovering routes from the Content Delivery API.
 *
 * `fetched` is the number of stories retrieved, `filtered` the number of those
 * skipped (folders, excluded paths and duplicates) and `discovered` the number
 * of unique routes kept.
 */
final readonly class RefreshResult
{
    /**
     * @param  array<string, array<string, string|null>>  $routes  Path-to-metadata, empty on failure
     */
    public function __construct(
        public bool $success,
        public int $fetched = 0,
        public int $filtered = 0,
        public int $discovered = 0,
        public ?string $error = null,
        public array $routes = [],
    ) {}

    /**
     * @param  array<string, array<string, string|null>>  $routes
     */
    public static function success(array $routes, int $fetched, int $filtered): self
    {
        return new self(true, $fetched, $filtered, count($routes), null, $routes);
    }

    public static function failure(string $error, int $fetched = 0): self
    {
        return new self(false, $fetched, 0, 0, $error);
    }
}
