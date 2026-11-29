<?php

use App\Constants\ChatSettings;

return [

    /*
    |--------------------------------------------------------------------------
    | Community chat
    |--------------------------------------------------------------------------
    |
    | The chat refreshes with wire:poll and needs nothing else. Clients fetch
    | from their own message cursor on every poll, so nothing is missed or
    | duplicated; the interval is in seconds.
    |
    */

    'chat' => [
        'poll_interval' => (int) env('COMMUNITY_CHAT_POLL_INTERVAL', ChatSettings::POLL_INTERVAL_SECONDS),
    ],

];
