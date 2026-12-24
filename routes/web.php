<?php

declare(strict_types=1);

use Apps\HookController;
use Illuminate\Support\Facades\Route;

// /extensions/apps/hook/{hook}: for GitHub, GitLab and Gitea. Nobody is signed in: the address is long and random, and every call is checked.
Route::withoutMiddleware('web')->middleware('throttle:30,1,apps-hook')->post('/hook/{hook}', HookController::class)->where('hook', '[A-Za-z0-9]{40}');
