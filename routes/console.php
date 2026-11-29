<?php

use App\Console\Commands\PruneChatUploads;
use App\Console\Commands\UpdateGeoIpDatabase;
use App\Console\Commands\WithholdUnpublishedMedia;
use App\Jobs\RollUpAnalytics;
use Illuminate\Support\Facades\Schedule;

// Chat attachments uploaded but never sent are removed after a day.
Schedule::command(PruneChatUploads::class)->hourly()->withoutOverlapping();

// Pictures and videos of drafts and trashed records stay off the public disk: a move that failed
// when the record changed (a full disk, a locked file) is tried again every hour.
Schedule::command(WithholdUnpublishedMedia::class)->hourly()->withoutOverlapping();

// Analytics: roll up yesterday's page views and apply the retention rules every night,
// and refresh the GeoLite2 country database once a week.
Schedule::job(new RollUpAnalytics)->dailyAt('00:30')->withoutOverlapping();
Schedule::command(UpdateGeoIpDatabase::class)->weekly()->wednesdays()->at('03:15')->withoutOverlapping();
