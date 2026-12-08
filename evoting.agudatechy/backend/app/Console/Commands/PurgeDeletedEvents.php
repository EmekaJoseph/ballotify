<?php

namespace App\Console\Commands;

use App\Models\Event;
use App\Support\EventPurger;
use Illuminate\Console\Command;

/** Events deleted more than 30 days ago are removed for good (with their files). */
class PurgeDeletedEvents extends Command
{
    protected $signature = 'ballotify:purge-deleted-events';

    protected $description = 'Permanently remove events that have been in the bin for more than 30 days';

    public function handle(): int
    {
        $count = 0;
        Event::onlyTrashed()
            ->where('deleted_at', '<=', now()->subDays(EventPurger::KEEP_DAYS))
            ->chunkById(50, function ($events) use (&$count) {
                foreach ($events as $event) {
                    try {
                        EventPurger::purge($event);
                        $count++;
                    } catch (\Throwable $e) {
                        report($e); // one bad event must not stop the rest
                    }
                }
            });

        $this->info("Removed {$count} deleted event(s) for good.");

        return self::SUCCESS;
    }
}
