<?php

namespace Inly\CoreWeb\Cloud;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Facade;
use Statamic\Contracts\Globals\GlobalVariablesRepository;
use Statamic\Facades\Blink;

/**
 * One content:import step, run in-process with nothing left on a queue: Cloud caches config at build, so a QUEUE_CONNECTION handed to the step's process is never read.
 */
class ImportStepCommand extends Command
{
    protected $signature = 'core-web:import-step {line : The artisan command line to run}
        {--with-search : Keep the search indexes, for a step that builds them}';

    protected $description = 'Run one content:import step without queueing (content:import runs it)';

    protected $hidden = true;

    public function handle(): int
    {
        config([
            'queue.default' => 'sync',
            'statamic.search.queue_connection' => 'sync',
            // The trees import queues a full save of every entry to set its order, which core-web:entry-order writes afterwards without events (docs/laravel-cloud.md, First deploy): Laravel's `null` connection drops the jobs.
            'statamic.eloquent-driver.collections.update_entry_order_connection' => 'null',
            'statamic.eloquent-driver.collections.update_entry_parent_connection' => 'sync',
        ]);

        // Every entry the steps save would otherwise update the indexes one by one; content:import builds them once at the end where they outlive the container.
        // Statamic adds a local `cp` index when the config names none, so a null `cp` is what leaves them all alone.
        if (! $this->option('with-search')) {
            config(['statamic.search.indexes' => ['cp' => ['driver' => 'null']]]);
        }

        // What boot read from the still-empty database, which import-globals would import instead of the files (docs/laravel-cloud.md, First deploy).
        Facade::clearResolvedInstance(GlobalVariablesRepository::class);
        Blink::flush();

        return Artisan::call($this->argument('line'), [], $this->output);
    }
}
