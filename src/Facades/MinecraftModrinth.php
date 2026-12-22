<?php

namespace FateFighter\MinecraftPlugins\Facades;

use App\Models\Server;
use FateFighter\MinecraftPlugins\Enums\MinecraftLoader;
use FateFighter\MinecraftPlugins\Enums\ModrinthProjectType;
use FateFighter\MinecraftPlugins\Services\MinecraftModrinthService;
use Illuminate\Support\Facades\Facade;

/**
 * @method static ?string getMinecraftVersion(Server $server)
 * @method static ?string getServerDisplayVersion(Server $server, ?MinecraftLoader $loader)
 * @method static array<int, string> getPluginCategories()
 * @method static array<int, string> getMinecraftVersions()
 * @method static ?string getMinecraftLoader(Server $server)
 * @method static ?ModrinthProjectType getModrinthProjectType(Server $server)
 * @method static array{hits: array<int, array<string, mixed>>, total_hits: int} getModrinthProjects(Server $server, int $page = 1, ?string $search = null, ?ModrinthProjectType $type = null, ?string $category = null, string $sort = 'relevance', array $filters = [])
 * @method static array<int, mixed> getModrinthVersions(string $projectId, Server $server)
 * @method static ?array findProjectByName(Server $server, string $name, ?ModrinthProjectType $type = null)
 * @method static string getHashScanCacheKey(Server $server, ?ModrinthProjectType $type = null)
 * @method static string getProjectFolder(Server $server, \App\Repositories\Daemon\DaemonFileRepository $fileRepository, ?ModrinthProjectType $type = null)
 *
 * @see MinecraftModrinthService
 */
class MinecraftModrinth extends Facade
{
    protected static function getFacadeAccessor(): string
    {
        return MinecraftModrinthService::class;
    }
}
