<?php

namespace Riclep\Storyblok\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Riclep\Storyblok\Routes\RouteLookup;
use Riclep\Storyblok\Routes\StoryblokRoutes;
use Symfony\Component\HttpFoundation\Response as SymfonyResponse;

class ValidateStoryblokRoute
{
    public function handle(Request $request, Closure $next): SymfonyResponse
    {
        if (! config('storyblok.routes.enabled', false)) {
            return $next($request);
        }

        if (config('storyblok.edit_mode', false)) {
            return $next($request);
        }

        $lookup = resolve(StoryblokRoutes::class)->lookup($request->decodedPath());

        if ($lookup === RouteLookup::Found) {
            return $next($request);
        }

        if ($lookup === RouteLookup::NotFound) {
            abort(Response::HTTP_NOT_FOUND);
        }

        if (config('storyblok.routes.failure', 'allow') === 'allow') {
            return $next($request);
        }

        $logKey = config('storyblok.routes.cache.key', 'storyblok.routes').'.validation-unavailable';

        if (Cache::add($logKey, true, 60)) {
            Log::error('Storyblok route validation is unavailable because no route manifest was found.', [
                'path' => $request->decodedPath(),
            ]);
        }

        return new Response('Storyblok route manifest is unavailable.', Response::HTTP_SERVICE_UNAVAILABLE, [
            'Retry-After' => '60',
        ]);
    }
}
