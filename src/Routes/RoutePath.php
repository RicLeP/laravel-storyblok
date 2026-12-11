<?php

namespace Riclep\Storyblok\Routes;

class RoutePath
{
    /**
     * Single leading slash, no trailing slash (except `/`), repeated slashes
     * collapsed and any query string ignored. Case is preserved.
     */
    public static function normalise(string $path): string
    {
        $path = explode('?', $path, 2)[0];
        $path = preg_replace('#/+#', '/', '/'.$path);

        return $path === '/' ? '/' : rtrim($path, '/');
    }
}
