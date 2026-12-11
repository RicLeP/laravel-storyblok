<?php

namespace Riclep\Storyblok\Console;

use Illuminate\Console\Command;
use Riclep\Storyblok\Routes\StoryblokRoutes;

class RoutesRefreshCommand extends Command
{
    /**
     * The name and signature of the console command.
     *
     * @var string
     */
    protected $signature = 'ls:routes:refresh';

    /**
     * The console command description.
     *
     * @var string
     */
    protected $description = 'Rebuild the cached Storyblok route manifest from the Storyblok API';

    /**
     * Execute the console command.
     */
    public function handle(StoryblokRoutes $routes): int
    {
        if (! config('storyblok.routes.enabled', false)) {
            $this->error('Storyblok route manifest is disabled.');

            return Command::FAILURE;
        }

        $result = $routes->refresh();

        if (! $result->success) {
            $this->error('Route manifest refresh failed: '.$result->error);

            return Command::FAILURE;
        }

        $this->info("Retrieved: {$result->fetched}");
        $this->info("Filtered: {$result->filtered}");
        $this->info("Discovered: {$result->discovered}");

        return Command::SUCCESS;
    }
}
