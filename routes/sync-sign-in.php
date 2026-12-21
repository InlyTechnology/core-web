<?php

use Illuminate\Support\Facades\Route;
use Inly\CoreWeb\ContentSync\SyncLimits;
use Inly\CoreWeb\ContentSync\SyncSignInController;

// In `web`, unlike the sync endpoints: a person opens it, and it reads whether they are signed in.
Route::middleware(['web', 'throttle:'.SyncLimits::REQUESTS])
    ->get(trim((string) config('statamic.routes.action', '!'), '/').'/core-web/sync/sign-in', SyncSignInController::class)
    ->name('core-web.sync.sign-in');
