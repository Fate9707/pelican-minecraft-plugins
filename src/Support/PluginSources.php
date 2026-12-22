<?php

namespace FateFighter\MinecraftPlugins\Support;

class PluginSources
{
    public const ENVIRONMENT_KEYS = [
        'modrinth' => 'MINECRAFT_PLUGINS_SOURCE_MODRINTH',
        'hangar' => 'MINECRAFT_PLUGINS_SOURCE_HANGAR',
        'spigot' => 'MINECRAFT_PLUGINS_SOURCE_SPIGOT',
    ];

    public static function enabled(string $source): bool
    {
        $key = self::ENVIRONMENT_KEYS[$source] ?? null;

        return $key !== null && filter_var(env($key, false), FILTER_VALIDATE_BOOLEAN);
    }

    /** @return array<int, string> */
    public static function allEnabled(): array
    {
        return array_values(array_filter(array_keys(self::ENVIRONMENT_KEYS), self::enabled(...)));
    }
}
