<?php

namespace Riclep\Storyblok\Routes;

/**
 * The three possible outcomes of looking up a path in the manifest.
 */
enum RouteLookup
{
    case Found;
    case NotFound;
    case NoManifest;
}
