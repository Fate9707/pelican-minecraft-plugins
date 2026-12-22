<?php

namespace FateFighter\MinecraftPlugins;

use App\Contracts\Plugins\HasPluginSettings;
use App\Traits\EnvironmentWriterTrait;
use FateFighter\MinecraftPlugins\Support\PluginSources;
use BladeUI\Icons\Factory as BladeIconsFactory;
use Filament\Contracts\Plugin;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Notifications\Notification;
use Filament\Panel;

class MinecraftPlugins implements HasPluginSettings, Plugin
{
    use EnvironmentWriterTrait;

    public function getId(): string
    {
        return 'pelican-minecraft-plugins';
    }

    public function register(Panel $panel): void
    {
        $id = str($panel->getId())->title();

        $panel->discoverPages(
            plugin_path($this->getId(), "src/Filament/$id/Pages"),
            "FateFighter\\MinecraftPlugins\\Filament\\$id\\Pages"
        );

        app(BladeIconsFactory::class)->add('mcloader', [
            'path' => plugin_path($this->getId(), 'resources/icons/loaders'),
            'prefix' => 'mcloader',
        ]);

        app(BladeIconsFactory::class)->add('mcbrand', [
            'path' => plugin_path($this->getId(), 'resources/icons/brands'),
            'prefix' => 'mcbrand',
        ]);
    }

    public function boot(Panel $panel): void
    {
    }

    public function getSettingsFormData(): array
    {
        $data = [
            'latest_minecraft_version' => config(
                'pelican-minecraft-modrinth.latest_minecraft_version',
                '1.21.11'
            ),
            'nav_sort' => env('MINECRAFT_MODRINTH_NAV_SORT', 11),
        ];

        foreach (PluginSources::ENVIRONMENT_KEYS as $source => $key) {
            $data['source_'.$source] = PluginSources::enabled($source);
        }

        return $data;
    }

    public function getSettingsForm(): array
    {
        $fields = [
            TextInput::make('latest_minecraft_version')
                ->label(trans('pelican-minecraft-plugins::strings.settings.latest_minecraft_version'))
                ->required()
                ->default(fn () => config(
                    'pelican-minecraft-modrinth.latest_minecraft_version',
                    '1.21.11'
                )),

            TextInput::make('nav_sort')
                ->label(trans('pelican-minecraft-plugins::strings.settings.nav_sort'))
                ->helperText(trans('pelican-minecraft-plugins::strings.settings.nav_sort_helper'))
                ->numeric()
                ->default(env('MINECRAFT_MODRINTH_NAV_SORT', 11)),
        ];

        foreach (array_keys(PluginSources::ENVIRONMENT_KEYS) as $source) {
            $fields[] = Toggle::make('source_'.$source)
                ->label(ucfirst($source))
                ->helperText(trans('pelican-minecraft-plugins::strings.settings.source_'.$source.'_helper'))
                ->default(false);
        }

        return $fields;
    }

    public function saveSettings(array $data): void
    {
        $environment = [
            'LATEST_MINECRAFT_VERSION' => $data['latest_minecraft_version'],
            'MINECRAFT_MODRINTH_NAV_SORT' => $data['nav_sort'],
        ];

        foreach (PluginSources::ENVIRONMENT_KEYS as $source => $key) {
            $environment[$key] = !empty($data['source_'.$source]) ? 'true' : 'false';
        }

        $this->writeToEnvironment($environment);

        Notification::make()
            ->title(trans('pelican-minecraft-plugins::strings.settings.settings_saved'))
            ->success()
            ->send();
    }
}
