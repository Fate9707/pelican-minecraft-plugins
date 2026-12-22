<?php

namespace FateFighter\MinecraftPlugins\Services;

use App\Models\Server;
use App\Repositories\Daemon\DaemonFileRepository;
use FateFighter\MinecraftPlugins\Enums\MinecraftLoader;
use FateFighter\MinecraftPlugins\Enums\ModrinthProjectType;
use Exception;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;

class MinecraftModrinthService
{
    /** @return array<int, string> */
    public function getMinecraftVersions(): array
    {
        return Cache::remember('modrinth_game_versions:stable_oldest_first:v2', now()->addHours(12), function (): array {
            try {
                $versions = Http::asJson()->timeout(5)->connectTimeout(5)->throw()
                    ->get('https://api.modrinth.com/v2/tag/game_version')->json();

                return collect(is_array($versions) ? $versions : [])
                    ->filter(fn ($entry) => is_array($entry)
                        && ($entry['version_type'] ?? '') === 'release'
                        && is_string($entry['version'] ?? null)
                        && is_string($entry['date'] ?? null)
                        && preg_match('/snapshot|pre[\s_-]*release|(?:^|[\s._+-])(?:pre|rc)(?:[\s._+-]*\d|$)/i', $entry['version']) !== 1)
                    ->sortBy('date')->pluck('version')->unique()->values()->all();
            } catch (\Throwable $exception) {
                report($exception);

                return [];
            }
        });
    }

    /** @return array<int, string> */
    public function getPluginCategories(): array
    {
        return Cache::remember('modrinth_plugin_categories:v1', now()->addHours(6), function (): array {
            try {
                $categories = Http::asJson()->timeout(5)->connectTimeout(5)->throw()
                    ->get('https://api.modrinth.com/v2/tag/category')->json();

                return collect(is_array($categories) ? $categories : [])
                    ->filter(fn ($category) => is_array($category) && ($category['project_type'] ?? '') === 'plugin'
                        && is_string($category['name'] ?? null))
                    ->pluck('name')->unique()->sort()->values()->all();
            } catch (\Throwable $exception) {
                report($exception);

                return [];
            }
        });
    }

    public function getServerDisplayVersion(Server $server, ?MinecraftLoader $loader): ?string
    {
        if (!$loader?->isProxy()) {
            return $this->getMinecraftVersion($server);
        }

        $versionVariables = match ($loader) {
            MinecraftLoader::Velocity => ['VELOCITY_VERSION'],
            MinecraftLoader::Waterfall => ['WATERFALL_VERSION'],
            MinecraftLoader::Bungeecord => ['BUNGEECORD_VERSION', 'BUNGEE_VERSION'],
            default => [],
        };
        $versionVariables = array_merge($versionVariables, ['PROXY_VERSION', 'SERVER_VERSION']);
        $variables = $server->variables()
            ->whereIn('env_variable', array_merge($versionVariables, ['SERVER_JARFILE', 'SERVER_JAR_FILE']))
            ->get()
            ->keyBy('env_variable');

        foreach ($versionVariables as $name) {
            $value = trim((string) ($variables->get($name)?->server_value ?? ''));
            if ($value !== '' && !in_array(strtolower($value), ['unknown', 'null'], true)) {
                return $value;
            }
        }

        // Some eggs only expose the executable filename, such as velocity-3.4.0-SNAPSHOT.jar.
        $names = match ($loader) {
            MinecraftLoader::Velocity => 'velocity',
            MinecraftLoader::Waterfall => 'waterfall',
            MinecraftLoader::Bungeecord => 'bungeecord|bungee',
            default => '',
        };
        foreach (['SERVER_JARFILE', 'SERVER_JAR_FILE'] as $name) {
            $filename = basename(str_replace('\\', '/', (string) ($variables->get($name)?->server_value ?? '')));
            if (preg_match('/^(?:'.$names.')[-_ ](\d[^\/]*?)\.jar$/i', $filename, $matches) === 1) {
                return $matches[1];
            }
        }

        return null;
    }

    public function getMinecraftVersion(Server $server): ?string
    {
        $version = $server->variables()->where(fn ($builder) => $builder->where('env_variable', 'MINECRAFT_VERSION')->orWhere('env_variable', 'MC_VERSION'))->first()?->server_value;

        if (!$version || $version === 'latest') {
            return config('pelican-minecraft-modrinth.latest_minecraft_version');
        }

        return $version;
    }

    /** @return array{hits: array<int, array<string, mixed>>, total_hits: int} */
    public function getModrinthProjects(Server $server, int $page = 1, ?string $search = null, ?ModrinthProjectType $type = null, ?string $category = null, string $sort = 'relevance', array $filters = []): array
    {
        $type ??= ModrinthProjectType::fromServer($server);

        if (!$type) {
            return [
                'hits' => [],
                'total_hits' => 0,
            ];
        }

        $minecraftLoader = $type->getModrinthLoader($server);
        $projectType = $type->value;
        // `plugin` is represented in all_project_types; project_type only
        // describes the primary type (for example mod/resourcepack/shader).
        $projectTypeFacet = $projectType === 'plugin' ? 'all_project_types' : 'project_type';
        // Proxy software has its own version scheme. Do not filter proxy
        // plugins by the backend Minecraft version or a configured default.
        $loader = MinecraftLoader::fromServer($server);
        $selectedVersion = $filters['gameVersion'] ?? 'server';
        $minecraftVersion = match (true) {
            $selectedVersion === 'all' => null,
            $selectedVersion === 'server' => $loader?->isProxy() ? null : $this->getMinecraftVersion($server),
            is_string($selectedVersion) && preg_match('/^[a-zA-Z0-9._+ \-]{1,100}$/', $selectedVersion) === 1 => $selectedVersion,
            default => null,
        };

        $facetList = [[$projectTypeFacet.':'.$projectType]];
        if ($minecraftLoader) {
            $facetList[] = ['categories:'.$minecraftLoader];
        }
        if ($minecraftVersion !== null) {
            $facetList[] = ['versions:'.$minecraftVersion];
        }
        if ($category !== null && preg_match('/^[a-z0-9_-]+$/', $category) === 1) {
            $facetList[] = ['categories:'.$category];
        }
        if (in_array($filters['updatedDays'] ?? '', ['30', '90', '365'], true)) {
            $since = now()->startOfDay()->subDays((int) $filters['updatedDays'])->timestamp;
            $facetList[] = ['modified_timestamp>='.$since];
        }
        $sort = in_array($sort, ['relevance', 'downloads', 'updated', 'newest'], true) ? $sort : 'relevance';
        $data = [
            'offset' => ($page - 1) * 20,
            'limit' => 20,
            'facets' => json_encode($facetList),
            'index' => $sort,
        ];

        $key = 'modrinth_projects:v3:'.md5(json_encode([$data, $projectType, $minecraftLoader, $minecraftVersion]));

        if ($search) {
            $data['query'] = $search;

            $key .= ":$search";
        }

        return cache()->remember($key, now()->addMinutes(30), function () use ($data) {
            try {
                return Http::asJson()
                    ->timeout(5)
                    ->connectTimeout(5)
                    ->throw()
                    ->get('https://api.modrinth.com/v2/search', $data)
                    ->json();
            } catch (Exception $exception) {
                report($exception);

                return [
                    'hits' => [],
                    'total_hits' => 0,
                ];
            }
        });
    }

    /** @return array<string, mixed>|null */
    public function findProjectByName(Server $server, string $name, ?ModrinthProjectType $type = null): ?array
    {
        $expected = preg_replace('/[^a-z0-9]+/', '', strtolower(trim($name))) ?? '';
        if ($expected === '') {
            return null;
        }

        $projectType = $type?->value ?? ModrinthProjectType::fromServer($server)?->value ?? 'plugin';
        $projects = Cache::remember('modrinth_find_name:v5:'.md5($expected.':'.$projectType), now()->addMinutes(10), function () use ($name, $projectType) {
            try {
                $projectTypeFacet = $projectType === 'plugin' ? 'all_project_types' : 'project_type';

                return Http::asJson()
                    ->timeout(10)
                    ->connectTimeout(5)
                    ->throw()
                    ->get('https://api.modrinth.com/v2/search', [
                        'query' => $name,
                        // Search responses are relevance-ranked. A common
                        // plugin can fall below the first page, so inspect
                        // the API's full supported search window before
                        // deciding that a project is absent.
                        'limit' => 100,
                        'facets' => '[ ["'.$projectTypeFacet.':'.$projectType.'" ] ]',
                    ])
                    ->json();
            } catch (Exception $exception) {
                report($exception);

                return ['hits' => []];
            }
        });
        $exactMatches = [];
        $prefixMatches = [];
        foreach (is_array($projects) ? ($projects['hits'] ?? []) : [] as $project) {
            if (!is_array($project)) {
                continue;
            }

            $title = preg_replace('/[^a-z0-9]+/', '', strtolower((string) ($project['title'] ?? ''))) ?? '';
            $slug = preg_replace('/[^a-z0-9]+/', '', strtolower((string) ($project['slug'] ?? ''))) ?? '';
            if ($title === $expected || $slug === $expected) {
                $exactMatches[(string) ($project['project_id'] ?? $project['id'] ?? $slug)] = $project;
            } elseif (strlen($expected) >= 5 && (
                str_starts_with($title, $expected)
                || str_starts_with($slug, $expected)
                || str_contains($title, $expected)
                || str_contains($slug, $expected)
            )) {
                $prefixMatches[(string) ($project['project_id'] ?? $project['id'] ?? $slug)] = $project;
            }
        }

        // Exact IDs/titles always win. Some projects add subtitles to their
        // marketplace title; only accept that case when one unique long-name
        // prefix match remains, avoiding guesses for short/common names.
        $matches = count($exactMatches) === 1 ? $exactMatches : (count($exactMatches) === 0 && count($prefixMatches) === 1 ? $prefixMatches : []);
        if ($matches !== []) {
            $project = reset($matches);
            $project['provider'] = 'modrinth';

            return $project;
        }

        return null;
    }

    /** @return array<string, mixed>|null */
    public function findProjectById(string $projectId): ?array
    {
        $projectId = trim($projectId);
        if ($projectId === '') {
            return null;
        }

        return Cache::remember('modrinth_project_by_id:v1:'.sha1($projectId), now()->addMinutes(30), function () use ($projectId) {
            try {
                $project = Http::asJson()
                    ->timeout(10)
                    ->connectTimeout(5)
                    ->throw()
                    ->get('https://api.modrinth.com/v2/project/'.rawurlencode($projectId))
                    ->json();

                if (!is_array($project) || empty($project['id'])) {
                    return null;
                }

                $project['project_id'] = $project['id'];
                $project['provider'] = 'modrinth';

                return $project;
            } catch (Exception $exception) {
                report($exception);

                return null;
            }
        });
    }

    /**
     * @param array<int, array{project_id: string, project_slug: string, project_title: string, version_id: string, version_number: string, filename: string, installed_at: string, author?: string}> $installedPlugins
     * @return array<int, array<string, mixed>>
     */
    public function getInstalledPluginsFromModrinth(array $installedPlugins, int $page = 1): array
    {
        if (empty($installedPlugins)) {
            return [];
        }

        $projectIds = collect($installedPlugins)->pluck('project_id')->unique()->values()->all();
        $perPage = 20;
        $offset = ($page - 1) * $perPage;
        $pageIds = array_slice($projectIds, $offset, $perPage);

        if (empty($pageIds)) {
            return [];
        }

        $pageModrinthIds = array_values(array_filter($pageIds, fn (string $projectId) => !str_contains($projectId, ':')));
        $idsParam = '["'.implode('","', $pageModrinthIds).'"]';
        $key = 'modrinth_bulk:'.md5($idsParam);

        $modrinthProjects = $pageModrinthIds === [] ? [] : cache()->remember($key, now()->addMinutes(30), function () use ($idsParam) {
            try {
                return Http::asJson()
                    ->timeout(10)
                    ->connectTimeout(5)
                    ->throw()
                    ->get('https://api.modrinth.com/v2/projects', [
                        'ids' => $idsParam,
                    ])
                    ->json();
            } catch (Exception $exception) {
                report($exception);

                return [];
            }
        });

        if (!is_array($modrinthProjects)) {
            $modrinthProjects = [];
        }

        $modrinthMap = [];
        foreach ($modrinthProjects as $project) {
            if (isset($project['id'])) {
                $modrinthMap[$project['id']] = $project;
            }
        }

        $hangarSlugs = array_values(array_filter(array_map(
            fn (string $projectId) => str_starts_with($projectId, 'hangar:') ? substr($projectId, 7) : null,
            $pageIds
        )));
        $hangarMap = $hangarSlugs !== []
            ? app(HangarService::class)->getProjectsBySlugs($hangarSlugs)
            : [];

        $results = [];
        foreach ($pageIds as $projectId) {
            $installedPlugin = null;
            foreach ($installedPlugins as $plugin) {
                if ($plugin['project_id'] === $projectId) {
                    $installedPlugin = $plugin;
                    break;
                }
            }

            if (!$installedPlugin) {
                continue;
            }

            if (isset($modrinthMap[$projectId])) {
                $project = $modrinthMap[$projectId];
                $project['project_id'] = $project['id'];
                $project['provider'] = 'modrinth';
                if (isset($project['updated']) && !isset($project['date_modified'])) {
                    $project['date_modified'] = $project['updated'];
                }
                if (isset($installedPlugin['author']) && !isset($project['author'])) {
                    $project['author'] = $installedPlugin['author'];
                }
                $results[] = $project;
            } elseif (isset($hangarMap[$projectId])) {
                $project = $hangarMap[$projectId];
                $project['project_id'] = $projectId;
                $project['provider'] = 'hangar';
                $results[] = $project;
            } else {
                $isHangar = str_starts_with((string) $projectId, 'hangar:');
                $isSpigot = str_starts_with((string) $projectId, 'spigot:');
                $results[] = [
                    'project_id' => $installedPlugin['project_id'],
                    'slug' => $installedPlugin['project_slug'],
                    'title' => $installedPlugin['project_title'],
                    'description' => ($isHangar || $isSpigot) ? null : trans('pelican-minecraft-plugins::strings.page.plugin_unavailable'),
                    'icon_url' => null,
                    'author' => $installedPlugin['author'] ?? '',
                    'downloads' => 0,
                    'date_modified' => $installedPlugin['installed_at'],
                    'project_type' => '',
                    'unavailable' => !($isHangar || $isSpigot),
                    'provider' => $isHangar ? 'hangar' : ($isSpigot ? 'spigot' : 'modrinth'),
                    'hangar_path' => $isHangar
                        ? trim(($installedPlugin['author'] ?? '').'/'.$installedPlugin['project_slug'], '/')
                        : null,
                ];
            }
        }

        return $results;
    }

    /** @return array<int, mixed> */
    public function getModrinthVersions(string $projectId, Server $server, ?ModrinthProjectType $type = null, bool $forSourceDetection = false): array
    {
        $type ??= ModrinthProjectType::fromServer($server);
        $minecraftLoader = $type?->getModrinthLoader($server);

        if (!$minecraftLoader) {
            return [];
        }

        $loader = MinecraftLoader::fromServer($server);
        $minecraftVersion = $loader?->isProxy() ? null : $this->getMinecraftVersion($server);

        $data = ['loaders' => json_encode([$minecraftLoader])];
        if ($minecraftVersion !== null && !$forSourceDetection) {
            $data['game_versions'] = json_encode([$minecraftVersion]);
        }

        $versionCacheKey = $forSourceDetection ? 'all' : ($minecraftVersion ?? 'any');

        return cache()->remember("modrinth_versions:v2:$projectId:$versionCacheKey:$minecraftLoader", now()->addMinutes(30), function () use ($projectId, $data) {
            try {
                $versions = Http::asJson()
                    ->timeout(5)
                    ->connectTimeout(5)
                    ->throw()
                    ->get("https://api.modrinth.com/v2/project/$projectId/version", $data)
                    ->json();

                if (!empty($versions) && is_array($versions) && isset($versions[0]['date_published'])) {
                    usort($versions, function ($a, $b) {
                        return strcmp($b['date_published'] ?? '', $a['date_published'] ?? '');
                    });
                }

                return $versions;
            } catch (Exception $exception) {
                report($exception);

                return [];
            }
        });
    }

    /**
     * @param array<string, string> $hashMap [filename => sha512hash]
     * @return array<string, mixed> [sha512hash => versionData]
     */
    public function lookupVersionsByHashes(array $hashMap): array
    {
        if (empty($hashMap)) {
            return [];
        }

        $hashes = array_values($hashMap);

        try {
            $result = Http::asJson()
                ->timeout(10)
                ->connectTimeout(5)
                ->throw()
                ->post('https://api.modrinth.com/v2/version_files', [
                    'hashes' => $hashes,
                    'algorithm' => 'sha512',
                ])
                ->json();

            return is_array($result) ? $result : [];
        } catch (Exception $exception) {
            report($exception);

            return [];
        }
    }

    /**
     * @param array<string> $projectIds
     * @return array<string, mixed> [projectId => projectData]
     *
     * @throws Exception
     */
    protected function fetchProjectsByIds(array $projectIds): array
    {
        if (empty($projectIds)) {
            return [];
        }

        $projectIds = array_values(array_unique($projectIds));
        $idsParam = '["'.implode('","', $projectIds).'"]';

        try {
            $projects = Http::asJson()
                ->timeout(10)
                ->connectTimeout(5)
                ->throw()
                ->get('https://api.modrinth.com/v2/projects', [
                    'ids' => $idsParam,
                ])
                ->json();

            if (!is_array($projects)) {
                return [];
            }

            $map = [];
            foreach ($projects as $project) {
                if (isset($project['id'])) {
                    $map[$project['id']] = $project;
                }
            }

            return $map;
        } catch (Exception $exception) {
            report($exception);

            throw new Exception('Modrinth projects lookup failed', previous: $exception);
        }
    }

    protected function resolveProjectAuthor(?array $project, array $versionData): ?string
    {
        if (is_string($project['author'] ?? null) && $project['author'] !== '') {
            return $project['author'];
        }

        if (is_string($project['team'] ?? null) && $project['team'] !== '') {
            $teamUsername = $this->fetchTeamPrimaryUsername($project['team']);
            if ($teamUsername !== null) {
                return $teamUsername;
            }
        }

        if (is_string($versionData['author_id'] ?? null) && $versionData['author_id'] !== '') {
            return $this->fetchUsernameByUserId($versionData['author_id']);
        }

        return null;
    }

    protected function fetchTeamPrimaryUsername(string $teamId): ?string
    {
        $cacheKey = 'modrinth_team_primary_user:'.$teamId;

        return cache()->remember($cacheKey, now()->addMinutes(30), function () use ($teamId) {
            try {
                $members = Http::asJson()
                    ->timeout(10)
                    ->connectTimeout(5)
                    ->throw()
                    ->get("https://api.modrinth.com/v2/team/{$teamId}/members")
                    ->json();

                if (!is_array($members) || empty($members)) {
                    return null;
                }

                foreach ($members as $member) {
                    $username = $member['user']['username'] ?? null;
                    if (is_string($username) && $username !== '') {
                        return $username;
                    }
                }

                return null;
            } catch (Exception $exception) {
                report($exception);

                return null;
            }
        });
    }

    protected function fetchUsernameByUserId(string $userId): ?string
    {
        $cacheKey = 'modrinth_user_username:'.$userId;

        return cache()->remember($cacheKey, now()->addMinutes(30), function () use ($userId) {
            try {
                $user = Http::asJson()
                    ->timeout(10)
                    ->connectTimeout(5)
                    ->throw()
                    ->get("https://api.modrinth.com/v2/user/{$userId}")
                    ->json();

                $username = $user['username'] ?? null;

                return is_string($username) && $username !== '' ? $username : null;
            } catch (Exception $exception) {
                report($exception);

                return null;
            }
        });
    }

    /**
     * Scans the plugin folder, hashes unknown JARs, looks them up on Modrinth,
     * imports matches into metadata, and returns filenames not found on Modrinth.
     *
     * @return array<string>  Filenames with no Modrinth match
     *
     * @throws Exception
     */
    public function scanAndImportPlugins(Server $server, DaemonFileRepository $fileRepository, ?ModrinthProjectType $type = null): array
    {
        $resolvedType = $type ?? ModrinthProjectType::fromServer($server);
        $cacheKey = $this->getHashScanCacheKey($server, $resolvedType);

        return cache()->remember($cacheKey, now()->addMinutes(10), function () use ($server, $fileRepository, $resolvedType) {
            return $this->performScan($server, $fileRepository, $resolvedType);
        });
    }

    public function getHashScanCacheKey(Server $server, ?ModrinthProjectType $type = null): string
    {
        $resolvedType = $type ?? ModrinthProjectType::fromServer($server);

        return "modrinth_hash_scan:{$server->id}:".($resolvedType?->value ?? 'unknown');
    }

    public function getProjectFolder(Server $server, DaemonFileRepository $fileRepository, ?ModrinthProjectType $type = null): string
    {
        $resolvedType = $type ?? ModrinthProjectType::fromServer($server);

        return $resolvedType?->getFolder($server) ?? 'plugins';
    }

    protected function performScan(Server $server, DaemonFileRepository $fileRepository, ?ModrinthProjectType $type = null): array
    {
        $type ??= ModrinthProjectType::fromServer($server);

        if (!$type) {
            return [];
        }

        try {
            $directoryContents = $fileRepository->setServer($server)->getDirectory($this->getProjectFolder($server, $fileRepository, $type));
        } catch (Exception $exception) {
            report($exception);

            return [];
        }

        if (!is_array($directoryContents) || isset($directoryContents['error'])) {
            return [];
        }

        $extension = $type->getFileExtension();

        $diskFiles = collect($directoryContents)
            ->filter(fn ($item) => is_array($item) && isset($item['name']) && str($item['name'])->lower()->endsWith($extension))
            ->pluck('name')
            ->values()
            ->toArray();

        $installedPluginsMetadata = $this->getInstalledPluginsMetadata($server, $fileRepository, $type);

        $diskFilesLower = array_flip(array_map('strtolower', $diskFiles));
        $filteredInstalledPluginsMetadata = array_values(array_filter(
            $installedPluginsMetadata,
            fn ($installedPlugin) => isset($diskFilesLower[strtolower($installedPlugin['filename'])])
        ));

        if (count($filteredInstalledPluginsMetadata) !== count($installedPluginsMetadata)) {
            $this->saveInstalledPluginsMetadata($server, $fileRepository, $filteredInstalledPluginsMetadata, $type);
        }

        $installedPluginsMetadata = $filteredInstalledPluginsMetadata;

        if (empty($diskFiles)) {
            return [];
        }

        $knownFilenames = [];
        foreach ($installedPluginsMetadata as $installedPlugin) {
            $knownFilenames[strtolower($installedPlugin['filename'])] = true;
        }

        $unknownFiles = array_values(
            array_filter($diskFiles, function ($name) use ($knownFilenames) {
                $normalizedName = strtolower($name);

                return !isset($knownFilenames[$normalizedName]);
            })
        );

        if (empty($unknownFiles)) {
            return [];
        }

        $folder = $this->getProjectFolder($server, $fileRepository, $type);
        $hashMap = []; // [filename => sha512hash]

        foreach ($unknownFiles as $filename) {
            try {
                $content = $fileRepository->setServer($server)->getContent("{$folder}/{$filename}");
                $hashMap[$filename] = hash('sha512', $content);
            } catch (Exception $exception) {
                report($exception);
            }
        }

        if (empty($hashMap)) {
            return $unknownFiles;
        }

        $versionsByHash = $this->lookupVersionsByHashes($hashMap);

        if (empty($versionsByHash)) {
            return $unknownFiles;
        }

        $hashToFilenames = [];
        foreach ($hashMap as $filename => $hash) {
            if (!isset($hashToFilenames[$hash])) {
                $hashToFilenames[$hash] = [];
            }

            $hashToFilenames[$hash][] = $filename;
        }

        $matchedVersions = []; // [filename => versionData]
        $projectIds = [];

        foreach ($versionsByHash as $hash => $versionData) {
            if (!isset($hashToFilenames[$hash]) || !is_array($versionData) || !isset($versionData['project_id'])) {
                continue;
            }

            foreach ($hashToFilenames[$hash] as $filename) {
                $matchedVersions[$filename] = $versionData;
            }

            $projectIds[] = $versionData['project_id'];
        }

        if (empty($matchedVersions)) {
            return $unknownFiles;
        }

        try {
            $projectsMap = $this->fetchProjectsByIds(array_unique($projectIds));
        } catch (Exception $exception) {
            report($exception);
            $projectsMap = [];
        }

        $matchedFilenames = [];

        foreach ($matchedVersions as $filename => $versionData) {
            if (!isset($versionData['project_id'], $versionData['id'], $versionData['version_number'])) {
                continue;
            }

            $projectId = $versionData['project_id'];
            $project = $projectsMap[$projectId] ?? null;

            $saved = $this->savePluginMetadata(
                server: $server,
                fileRepository: $fileRepository,
                projectId: $projectId,
                projectSlug: $project['slug'] ?? $projectId,
                projectTitle: $project['title'] ?? $projectId,
                versionId: $versionData['id'],
                versionNumber: $versionData['version_number'],
                filename: $filename,
                author: $this->resolveProjectAuthor($project, $versionData),
                type: $type
            );

            if ($saved) {
                $matchedFilenames[] = $filename;
            }
        }

        return array_values(
            array_filter($unknownFiles, fn ($name) => !in_array($name, $matchedFilenames, true))
        );
    }

    /**
     * @throws Exception
     */
    protected function getMetadataFilePath(Server $server, DaemonFileRepository $fileRepository, ?ModrinthProjectType $type = null): string
    {
        $type ??= ModrinthProjectType::fromServer($server);

        if (!$type) {
            throw new Exception("Server {$server->id} does not support Minecraft plugins");
        }

        return $this->getProjectFolder($server, $fileRepository, $type).'/.modrinth-metadata.json';
    }

    /** @return array<int, array{project_id: string, project_slug: string, project_title: string, version_id: string, version_number: string, filename: string, installed_at: string, author?: string}> */
    public function getInstalledPluginsMetadata(Server $server, DaemonFileRepository $fileRepository, ?ModrinthProjectType $type = null): array
    {
        try {
            $metadataPath = $this->getMetadataFilePath($server, $fileRepository, $type);
            $content = $fileRepository->setServer($server)->getContent($metadataPath);
            $metadata = json_decode($content, true);

            // Keep the historical key so existing plugin tracking data keeps working.
            if (!is_array($metadata) || !isset($metadata['installed_mods']) || !is_array($metadata['installed_mods'])) {
                return [];
            }

            $validInstalledPlugins = [];
            $requiredKeys = [
                'project_id',
                'project_slug',
                'project_title',
                'version_id',
                'version_number',
                'filename',
                'installed_at',
            ];

            $requiredKeysFlipped = array_flip($requiredKeys);

            foreach ($metadata['installed_mods'] as $entry) {
                if (!is_array($entry)) {
                    continue;
                }

                $missingKeys = array_diff_key($requiredKeysFlipped, $entry);
                if (empty($missingKeys)) {
                    $validInstalledPlugins[] = $entry;
                }
            }

            return $validInstalledPlugins;
        } catch (Exception $exception) {
            return [];
        }
    }

    public function savePluginMetadata(
        Server $server,
        DaemonFileRepository $fileRepository,
        string $projectId,
        string $projectSlug,
        string $projectTitle,
        string $versionId,
        string $versionNumber,
        string $filename,
        ?string $author = null,
        ?ModrinthProjectType $type = null
    ): bool {
        try {
            return Cache::lock("modrinth_metadata:{$server->id}", 10)->block(5, function () use ($server, $fileRepository, $projectId, $projectSlug, $projectTitle, $versionId, $versionNumber, $filename, $author, $type) {
                $metadata = [
                    'installed_mods' => $this->getInstalledPluginsMetadata($server, $fileRepository, $type),
                ];

                $metadata['installed_mods'] = collect($metadata['installed_mods'])
                    ->filter(fn ($plugin) => $plugin['project_id'] !== $projectId && strtolower($plugin['filename']) !== strtolower($filename))
                    ->values()
                    ->toArray();

                $pluginEntry = [
                    'project_id' => $projectId,
                    'project_slug' => $projectSlug,
                    'project_title' => $projectTitle,
                    'version_id' => $versionId,
                    'version_number' => $versionNumber,
                    'filename' => $filename,
                    'installed_at' => now()->toIso8601String(),
                ];

                if ($author !== null) {
                    $pluginEntry['author'] = $author;
                }

                $metadata['installed_mods'][] = $pluginEntry;

                $metadataPath = $this->getMetadataFilePath($server, $fileRepository, $type);
                $response = $fileRepository->setServer($server)->putContent(
                    $metadataPath,
                    json_encode($metadata, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES)
                );

                return !$response->failed();
            }) === true;
        } catch (Exception $exception) {
            report($exception);

            return false;
        }
    }

    /**
     * @param array<int, array{project_id: string, project_slug: string, project_title: string, version_id: string, version_number: string, filename: string, installed_at: string, author?: string}> $installedPlugins
     */
    protected function saveInstalledPluginsMetadata(Server $server, DaemonFileRepository $fileRepository, array $installedPlugins, ?ModrinthProjectType $type = null): bool
    {
        try {
            return Cache::lock("modrinth_metadata:{$server->id}", 10)->block(5, function () use ($server, $fileRepository, $installedPlugins, $type) {
                $metadataPath = $this->getMetadataFilePath($server, $fileRepository, $type);
                $response = $fileRepository->setServer($server)->putContent(
                    $metadataPath,
                    json_encode(['installed_mods' => array_values($installedPlugins)], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES)
                );

                return !$response->failed();
            }) === true;
        } catch (Exception $exception) {
            report($exception);

            return false;
        }
    }

    public function removePluginMetadata(Server $server, DaemonFileRepository $fileRepository, string $projectId, ?ModrinthProjectType $type = null): bool
    {
        try {
            return Cache::lock("modrinth_metadata:{$server->id}", 10)->block(5, function () use ($server, $fileRepository, $projectId, $type) {
                $metadata = [
                    'installed_mods' => $this->getInstalledPluginsMetadata($server, $fileRepository, $type),
                ];

                $metadata['installed_mods'] = collect($metadata['installed_mods'])
                    ->filter(fn ($plugin) => $plugin['project_id'] !== $projectId)
                    ->values()
                    ->toArray();

                $metadataPath = $this->getMetadataFilePath($server, $fileRepository, $type);
                $response = $fileRepository->setServer($server)->putContent(
                    $metadataPath,
                    json_encode($metadata, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES)
                );

                return !$response->failed();
            }) === true;
        } catch (Exception $exception) {
            report($exception);

            return false;
        }
    }

    public function removePluginMetadataByFilename(Server $server, DaemonFileRepository $fileRepository, string $filename, ?ModrinthProjectType $type = null): bool
    {
        try {
            return Cache::lock("modrinth_metadata:{$server->id}", 10)->block(5, function () use ($server, $fileRepository, $filename, $type) {
                $metadata = [
                    'installed_mods' => $this->getInstalledPluginsMetadata($server, $fileRepository, $type),
                ];

                $metadata['installed_mods'] = collect($metadata['installed_mods'])
                    ->reject(fn ($plugin) => strtolower((string) ($plugin['filename'] ?? '')) === strtolower($filename))
                    ->values()
                    ->all();

                $metadataPath = $this->getMetadataFilePath($server, $fileRepository, $type);
                $response = $fileRepository->setServer($server)->putContent(
                    $metadataPath,
                    json_encode($metadata, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES)
                );

                return !$response->failed();
            }) === true;
        } catch (Exception $exception) {
            report($exception);

            return false;
        }
    }

    /** @return array{project_id: string, project_slug: string, project_title: string, version_id: string, version_number: string, filename: string, installed_at: string, author?: string}|null */
    public function getInstalledMod(Server $server, DaemonFileRepository $fileRepository, string $projectId, ?ModrinthProjectType $type = null): ?array
    {
        $installedPlugins = $this->getInstalledPluginsMetadata($server, $fileRepository, $type);

        foreach ($installedPlugins as $plugin) {
            if ($plugin['project_id'] === $projectId) {
                return $plugin;
            }
        }

        return null;
    }

    /**
     * @param array{version_id: string, version_number: string} $installedPlugin
     * @param array<int, array{id: string, version_number: string}> $availableVersions
     */
    public function isUpdateAvailable(array $installedPlugin, array $availableVersions): bool
    {
        if (empty($availableVersions)) {
            return false;
        }

        $latestVersion = $availableVersions[0];

        return $installedPlugin['version_id'] !== $latestVersion['id'];
    }

    /**
     * @return array<string>
     */
    public function getInstalledPlugins(Server $server, DaemonFileRepository $fileRepository, ?ModrinthProjectType $type = null): array
    {
        $metadata = $this->getInstalledPluginsMetadata($server, $fileRepository, $type);

        return collect($metadata)
            ->pluck('filename')
            ->map(fn ($name) => strtolower($name))
            ->toArray();
    }
}
