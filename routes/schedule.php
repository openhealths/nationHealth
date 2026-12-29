<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Route;

/*
|--------------------------------------------------------------------------
| Schedule Routes
|--------------------------------------------------------------------------
|
| Pages rendered by React from the ui-library submodule, included in the main route group.
|
*/

Route::prefix('schedule')->name('schedule.')->group(static function (): void {
    Route::view('/', 'react.schedule')->name('index');
});
