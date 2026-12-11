<?php

namespace Riclep\Storyblok\Console;

use Illuminate\Console\Command;
use Riclep\Storyblok\Routes\RouteManifestStore;

class RoutesListCommand extends Command
{
    /**
     * The name and signature of the console command.
     *
     * @var string
     */
    protected $signature = 'ls:routes:list';

    /**
     * The console command description.
     *
     * @var string
     */
    protected $description = 'List the paths in the cached Storyblok route manifest without refreshing it';

    /**
     * Execute the console command. Reads the cache only and never calls Storyblok.
     */
    public function handle(RouteManifestStore $store): int
    {
        if (! config('storyblok.routes.enabled', false)) {
            $this->error('Storyblok route manifest is disabled.');

            return Command::FAILURE;
        }

        $envelope = $store->get();

        if ($envelope === null) {
            $this->line('No manifest found. Run `ls:routes:refresh`.');

            return Command::SUCCESS;
        }

        $this->info("Version: {$envelope['meta']['version']}");
        $this->info("Generated: {$envelope['meta']['generated_at']}");
        $this->info("Count: {$envelope['meta']['count']}");

        foreach (array_keys($envelope['routes']) as $path) {
            $this->line((string) $path);
        }

        return Command::SUCCESS;
    }
}
