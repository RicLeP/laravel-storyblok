<?php

namespace Riclep\Storyblok\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Log;
use Riclep\Storyblok\Routes\RouteLookup;
use Riclep\Storyblok\Routes\StoryblokRoutes;

class ValidateStoryblokRoute
{
    public function handle(Request $request, Closure $next): Response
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

        if (config('storyblok.routes.failure', 'allow') !== 'deny') {
            return $next($request);
        }

        Log::error('Storyblok route validation is unavailable because no route manifest was found.', [
            'path' => $request->decodedPath(),
        ]);

        return new Response('Storyblok route manifest is unavailable.', Response::HTTP_SERVICE_UNAVAILABLE, [
            'Retry-After' => '60',
        ]);
    }
}
