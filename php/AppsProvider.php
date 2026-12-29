<?php

declare(strict_types=1);

namespace Apps;

use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Translation\FileLoader;
use Pterodactyl\Extensions\ExtensionProvider;
use Pterodactyl\Models\Server;
use Pterodactyl\Models\User;
use Pterodactyl\Services\Extensions\ExtensionSettingsDefinition;

final class AppsProvider extends ExtensionProvider
{
    public function boot(): void
    {
        Named::orStop($this->id(), $this->extensionPath());
        $this->loadExtensionTranslations();
        $this->loadExtensionMigrations();
        // The activity log of the panel only reads its own language files. This adds ours.
        $loader = $this->app->make('translator')->getLoader();
        if (method_exists($loader, 'addPath') || $loader instanceof FileLoader) {
            $loader->addPath($this->extensionPath('resources', 'activity'));
        }
        $rights = [];
        foreach (Rights::ALL as $key) {
            $rights[$key] = (string) trans("ext-apps::settings.right_$key");
        }
        $this->registerPermissions((string) trans('ext-apps::settings.rights'), $rights);
        $this->registerSettings(new ExtensionSettingsDefinition($this->settings(), Rules::form()));
        // Only for our own addresses: routes nobody asks for make every page of the panel slower.
        if (OwnRoutes::needed($this->id())) {
            $this->registerApiRoutes();
        }
        // The menu of every server asks this: it goes along with the panel's own answer.
        Along::with($this->id(), fn (User $user, Server $server): array => ['show' => Project::fits($server)]);
        if (OwnRoutes::needed($this->id())) {
            $this->registerWebRoutes($this->extensionPath('routes', 'web.php'));
        }
        $this->registerSchedule(function (Schedule $schedule): void {
            // It asks nodes and repositories: the planner only asks our tables and hands the work to the queue.
            $schedule->call(static function (): void {
                Look::dispatch();
            })->everyMinute()->name('apps:tick')->when(Tick::waits(...))->withoutOverlapping(5);
            $schedule->call(Tick::tidy(...))->dailyAt('04:20')->when(Tick::holds(...))->name('apps:tidy');
        });
    }
}
