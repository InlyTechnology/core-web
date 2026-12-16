<?php

use Illuminate\Support\Facades\Route;
use Inly\CoreWeb\StaffSignIn\StaffSignInController;

// Core Cloud registers the callback at core-auth on every hostname of the site, so these paths are fixed.
$prefix = trim((string) config('statamic.routes.action', '!'), '/').'/core-web/staff-sign-in';

Route::middleware(['web', 'throttle:core-web.staff-sign-in'])->group(function () use ($prefix): void {
    Route::get($prefix, [StaffSignInController::class, 'start'])->name('core-web.staff-sign-in');
    Route::get($prefix.'/callback', [StaffSignInController::class, 'callback'])->name('core-web.staff-sign-in.callback');
});
