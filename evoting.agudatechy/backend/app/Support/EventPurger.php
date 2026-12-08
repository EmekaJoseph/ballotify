<?php

namespace App\Support;

use App\Http\Controllers\Api\CandidateController;
use App\Http\Controllers\Api\EventController;
use App\Models\Event;

/**
 * Removing an event for good: its uploaded files (logo, candidate photos), then the
 * row itself, which takes voters, votes, rounds and logs with it (database cascade).
 */
class EventPurger
{
    /** Deleted events stay in the bin this long before they're removed for good. */
    public const KEEP_DAYS = 30;

    public static function deleteFiles(Event $event): void
    {
        EventController::deleteLogoFile($event->brand_logo_path);
        foreach ($event->candidates()->pluck('image_path') as $path) {
            CandidateController::deleteImage($path);
        }
    }

    public static function purge(Event $event): void
    {
        self::deleteFiles($event);
        $event->forceDelete();
    }
}
