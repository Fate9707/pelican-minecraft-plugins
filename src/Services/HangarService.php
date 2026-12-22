<?php

namespace FateFighter\MinecraftPlugins\Services;

use App\Models\Server;
use FateFighter\MinecraftPlugins\Enums\MinecraftLoader;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;

class HangarService
{
    /** @return array<string, mixed>|null */
    public function findProjectByName(Server $server, string $name): ?array
    {
        $expected = $this->normalizeProjectName($name);
        if ($expected === '') {
            return null;
        }

        $cacheKey = 'hangar_find_project:v3:'.md5($expected);

        return cache()->remember($cacheKey, now()->addMinutes(10), function () use ($name, $expected) {
            try {
                $response = Http::acceptJson()
                    ->withUserAgent('pelican-minecraft-plugins')
                    ->timeout(10)
                    ->connectTimeout(5)
                    ->throw()
                    ->get('https://hangar.papermc.io/api/v1/projects', [
                        'limit' => 20,
                        'offset' => 0,
                        'query' => trim($name),
                    ])
                    ->json();

                if (!is_array($response)) {
                    return null;
                }

                $projects = array_values(array_filter(
                    $response['result'] ?? [],
                    fn ($project) => is_array($project) && !empty($project['name'])
                ));
                $exactMatches = array_values(array_filter(
                    $projects,
                    fn (array $project) => $this->normalizeProjectName((string) $project['name']) === $expected
                ));

                if (count($exactMatches) === 1) {
                    return $this->normalizeProject($exactMatches[0]);
                }

                if (count($exactMatches) > 1) {
                    return null;
                }
            } catch (\Throwable $exception) {
                report($exception);
            }

            return null;
        });
    }

    /** @param array<int, string> $projectSlugs
     *  @return array<string, array<string, mixed>> keyed by Hangar project ID
     */
    public function getProjectsBySlugs(array $projectSlugs): array
    {
        $projectSlugs = array_values(array_unique(array_filter(
            $projectSlugs,
            fn ($slug) => is_string($slug) && trim($slug) !== ''
        )));
        $missingSlugs = array_values(array_filter(
            $projectSlugs,
            fn (string $slug) => !cache()->has('hangar_project_details:v1:'.md5($slug))
        ));

        foreach (array_chunk($missingSlugs, 4) as $batch) {
            try {
                $responses = Http::pool(fn ($pool) => array_map(
                    fn (string $slug) => $pool->as(md5($slug))
                        ->acceptJson()
                        ->withUserAgent('pelican-minecraft-plugins')
                        ->timeout(10)
                        ->connectTimeout(5)
                        ->get('https://hangar.papermc.io/api/v1/projects/'.rawurlencode($slug)),
                    $batch
                ));

                foreach ($batch as $slug) {
                    $response = $responses[md5($slug)] ?? null;
                    $project = $response && $response->successful() && is_array($response->json())
                        ? $response->json()
                        : null;
                    cache()->put('hangar_project_details:v1:'.md5($slug), $project, now()->addMinutes(30));
                }
            } catch (\Throwable $exception) {
                report($exception);
            }
        }

        $projects = [];
        foreach ($projectSlugs as $slug) {
            $project = cache()->get('hangar_project_details:v1:'.md5($slug));
            if (is_array($project) && !empty($project['name'])) {
                $normalized = $this->normalizeProject($project);
                $projects[$normalized['project_id']] = $normalized;
            }
        }

        return $projects;
    }

    private function normalizeProjectName(string $name): string
    {
        return preg_replace('/[^a-z0-9]+/', '', strtolower($name)) ?? '';
    }

    /** @param array<string, mixed> $project
     *  @return array<string, mixed>
     */
    private function normalizeProject(array $project): array
    {
        $namespace = $project['namespace'] ?? [];
        $slug = $namespace['slug'] ?? $project['slug'] ?? $project['name'];
        $owner = $namespace['owner'] ?? $project['owner'] ?? '';

        return [
            'project_id' => 'hangar:'.$slug,
            'slug' => (string) $slug,
            'hangar_path' => trim($owner.'/'.$slug, '/'),
            'title' => $project['name'],
            'description' => $project['description'] ?? '',
            'icon_url' => $project['avatarUrl'] ?? null,
            'author' => $owner,
            'downloads' => $project['stats']['downloads'] ?? 0,
            'date_modified' => $project['lastUpdated'] ?? $project['createdAt'] ?? null,
            'date_created' => $project['createdAt'] ?? null,
            'project_type' => 'plugin',
            'provider' => 'hangar',
        ];
    }

    /** @return array{hits: array<int, array<string, mixed>>, total_hits: int} */
    public function getProjects(Server $server, int $page = 1, ?string $search = null, ?string $gameVersion = 'server', string $sort = 'relevance', ?string $category = null, ?string $updatedDays = null): array
    {
        $platform = $this->getPlatform($server) ?? 'PAPER';
        $data = [
            'limit' => 20,
            'offset' => ($page - 1) * 20,
            'sort' => match ($sort) {
                'updated' => '-updated',
                'newest' => '-newest',
                default => '-downloads',
            },
            'platform' => $platform,
        ];

        if ($search !== null && trim($search) !== '') {
            $data['q'] = trim($search);
        }
        if ($category !== null && in_array($category, ['admin_tools', 'chat', 'dev_tools', 'economy', 'gameplay', 'games', 'protection', 'role_playing', 'world_management', 'misc'], true)) {
            $data['category'] = $category;
        }

        $updatedDays = in_array($updatedDays, ['30', '90', '365'], true) ? $updatedDays : null;
        if ($updatedDays !== null || isset($data['category'])) {
            $categoryVersion = isset($data['category']) && !(MinecraftLoader::fromServer($server)?->isProxy() ?? false)
                && $gameVersion !== 'all'
                ? (($gameVersion === 'server' || $gameVersion === null)
                    ? app(MinecraftModrinthService::class)->getMinecraftVersion($server) : $gameVersion)
                : null;
            unset($data['offset']);
            $data['limit'] = 25;
            $key = 'hangar_filtered:v4:'.md5(json_encode([$data, $updatedDays, $categoryVersion, now()->toDateString()]));
            $matches = cache()->remember($key, now()->addMinutes(15), function () use ($data, $updatedDays, $categoryVersion, $server): array {
                $since = $updatedDays !== null ? now()->startOfDay()->subDays((int) $updatedDays)->timestamp : null;
                $matches = [];
                $offset = 0;
                $lastPageFingerprint = null;
                $fetchData = $since !== null ? array_merge($data, ['sort' => '-updated']) : $data;
                try {
                    do {
                        $response = Http::acceptJson()->withUserAgent('pelican-minecraft-plugins')->timeout(10)->connectTimeout(5)
                            ->throw()->get('https://hangar.papermc.io/api/v1/projects', array_merge($fetchData, ['offset' => $offset]))->json();
                        $projects = $response['result'] ?? [];
                        if (!is_array($projects) || $projects === []) {
                            break;
                        }
                        $fingerprint = md5(json_encode(array_map(fn ($project) => $project['namespace'] ?? $project['name'] ?? null, $projects)));
                        if ($fingerprint === $lastPageFingerprint) {
                            break;
                        }
                        $lastPageFingerprint = $fingerprint;
                        $compatibilities = $categoryVersion !== null ? $this->getPlatformCompatibilities(
                            array_values(array_filter(array_map(fn ($project) => is_array($project)
                                ? ($project['namespace']['slug'] ?? $project['slug'] ?? null) : null, $projects), 'is_string')),
                            $server, $categoryVersion, false
                        ) : [];
                        foreach ($projects as $project) {
                            if (!is_array($project) || empty($project['name'])) {
                                continue;
                            }
                            $projectCategory = $project['category'] ?? null;
                            $projectCategory = is_array($projectCategory) ? ($projectCategory['id'] ?? null) : $projectCategory;
                            if (isset($data['category']) && is_string($projectCategory) && !is_numeric($projectCategory)
                                && preg_replace('/[^a-z0-9]/', '', strtolower($projectCategory))
                                    !== preg_replace('/[^a-z0-9]/', '', $data['category'])) {
                                continue;
                            }
                            $normalized = $this->normalizeProject($project);
                            if (($compatibilities[$normalized['slug']] ?? null) === false) {
                                continue;
                            }
                            $date = strtotime((string) ($normalized['date_modified'] ?? ''));
                            if ($since === null || ($date !== false && $date >= $since)) {
                                $matches[$normalized['project_id']] ??= $normalized;
                            }
                        }
                        $offset += count($projects);
                        $last = end($projects);
                        $lastDate = is_array($last) ? strtotime((string) ($last['lastUpdated'] ?? $last['createdAt'] ?? '')) : false;
                        if ($since !== null && $lastDate !== false && $lastDate < $since) {
                            break;
                        }
                        $total = $response['pagination']['count'] ?? $response['pagination']['total'] ?? $response['pagination']['totalCount'] ?? null;
                        if (($total !== null && $offset >= (int) $total) || ($total === null && count($projects) < $data['limit'])) {
                            break;
                        }
                    } while (true);
                } catch (\Throwable $exception) {
                    report($exception);
                    return [];
                }
                $matches = array_values($matches);
                if ($data['sort'] === '-downloads') {
                    usort($matches, fn (array $a, array $b) => $b['downloads'] <=> $a['downloads']);
                } elseif ($data['sort'] === '-newest') {
                    usort($matches, fn (array $a, array $b) => strcmp($b['date_created'] ?? '', $a['date_created'] ?? ''));
                }
                return $matches;
            });
            return ['hits' => array_slice($matches, max(0, $page - 1) * 20, 20), 'total_hits' => count($matches)];
        }

        $cacheKey = 'hangar_projects:'.md5(json_encode($data));

        return cache()->remember($cacheKey, now()->addMinutes(30), function () use ($data) {
            try {
                $response = Http::acceptJson()
                    ->withUserAgent('pelican-minecraft-plugins')
                    ->timeout(10)
                    ->connectTimeout(5)
                    ->throw()
                    ->get('https://hangar.papermc.io/api/v1/projects', $data)
                    ->json();

                $hits = collect($response['result'] ?? [])
                    ->filter(fn ($project) => is_array($project) && !empty($project['name']))
                    ->map(fn (array $project): array => $this->normalizeProject($project))
                    ->unique('project_id')
                    ->values()
                    ->all();

                $pagination = $response['pagination'] ?? [];
                $total = $pagination['count']
                    ?? $pagination['total']
                    ?? $pagination['totalCount']
                    ?? count($hits);

                return [
                    'hits' => $hits,
                    'total_hits' => (int) $total,
                ];
            } catch (\Throwable $exception) {
                report($exception);

                return [
                    'hits' => [],
                    'total_hits' => 0,
                ];
            }
        });
    }

    /** @return array<int, array<string, mixed>> */
    public function getVersions(string $projectSlug, Server $server, ?string $platformOverride = null, ?string $proxyVersion = null): array
    {
        $platform = in_array($platformOverride, ['PAPER', 'VELOCITY', 'WATERFALL'], true)
            ? $platformOverride
            : ($this->getPlatform($server) ?? 'PAPER');

        $isProxy = MinecraftLoader::fromServer($server)?->isProxy() ?? false;
        $minecraftVersion = $isProxy ? null : app(MinecraftModrinthService::class)->getMinecraftVersion($server);
        // Bump the key so cached responses from earlier plugin versions are not
        // reused after changing the Hangar version-stat normalization.
        $cacheKey = 'hangar_versions:v5:'.md5(json_encode([$projectSlug, $platform, $minecraftVersion, $isProxy, $proxyVersion]));

        return cache()->remember($cacheKey, now()->addMinutes(5), function () use ($projectSlug, $platform, $minecraftVersion, $isProxy, $proxyVersion) {
            try {
                $releases = [];
                $offset = 0;
                $previousFingerprint = null;
                do {
                    $response = Http::acceptJson()
                        ->withUserAgent('pelican-minecraft-plugins')
                        ->timeout(10)
                        ->connectTimeout(5)
                        ->get('https://hangar.papermc.io/api/v1/projects/'.rawurlencode($projectSlug).'/versions', [
                            'limit' => 25,
                            'offset' => $offset,
                            'platform' => $platform,
                        ])->throw()->json();
                    $rows = $response['result'] ?? null;
                    if (!is_array($rows)) {
                        break;
                    }
                    $fingerprint = md5(serialize($rows));
                    if ($fingerprint === $previousFingerprint) {
                        break;
                    }
                    $previousFingerprint = $fingerprint;
                    array_push($releases, ...$rows);
                    $hasNext = $isProxy && $this->hasNextVersionPage($response, $offset, count($rows));
                    $offset += 25;
                } while ($hasNext);

                $versions = collect($releases)
                    ->filter(fn ($version) => is_array($version))
                    ->map(fn (array $version) => $this->normalizeVersion($version, $platform))
                    ->filter(fn (?array $version) => $version !== null)
                    ->filter(fn (array $version) => $isProxy
                        ? ($proxyVersion === null || $this->matchesProxyVersion($version['_platform_dependencies'] ?? [], $proxyVersion) !== false)
                        : $this->supportsMinecraftVersion($version['_platform_dependencies'] ?? [], $platform, $minecraftVersion))
                    ->map(function (array $version) use ($isProxy) {
                        if (!$isProxy) {
                            unset($version['_platform_dependencies']);
                        }

                        return $version;
                    })
                    ->values()
                    ->all();

                usort($versions, fn (array $a, array $b) => strcmp($b['date_published'] ?? '', $a['date_published'] ?? ''));

                return $versions;
            } catch (\Throwable $exception) {
                report($exception);

                return [];
            }
        });
    }

    /** @param array<int, string> $slugs
     *  @return array<string, bool|null>
     */
    public function getPlatformCompatibilities(array $slugs, Server $server, string $platformVersion, bool $isProxy = true): array
    {
        $platform = $this->getPlatform($server);
        if ($platform === null) {
            return [];
        }

        $results = [];
        $missing = [];
        foreach (array_unique($slugs) as $slug) {
            $key = 'hangar_platform_match:v3:'.md5(json_encode([$slug, $platform, $platformVersion, $isProxy]));
            $cached = cache()->get($key);
            if (is_array($cached)) {
                $results[$slug] = $cached['match'] ?? null;
            } else {
                $missing[$slug] = $key;
            }
        }

        $pending = [];
        foreach ($missing as $slug => $key) {
            $pending[$slug] = [
                'key' => $key, 'offset' => 0, 'fingerprint' => null,
                'incompatible' => false, 'unknown' => false,
            ];
        }

        while ($pending !== []) {
            foreach (array_chunk($pending, 5, true) as $batch) {
                try {
                    $responses = Http::pool(fn ($pool) => array_map(
                        fn (string $slug) => $pool->as(md5($slug))->acceptJson()
                            ->withUserAgent('pelican-minecraft-plugins')->timeout(6)->connectTimeout(3)
                            ->get('https://hangar.papermc.io/api/v1/projects/'.rawurlencode($slug).'/versions', [
                                'limit' => 25, 'offset' => $batch[$slug]['offset'], 'platform' => $platform,
                            ]),
                        array_keys($batch)
                    ));
                } catch (\Throwable $exception) {
                    report($exception);
                    $responses = [];
                }

                foreach ($batch as $slug => $state) {
                    $response = $responses[md5($slug)] ?? null;
                    $payload = $response instanceof Response && $response->successful() ? $response->json() : null;
                    $rows = is_array($payload) ? ($payload['result'] ?? null) : null;
                    if (!is_array($rows) || ($rows !== [] && md5(serialize($rows)) === $state['fingerprint'])) {
                        // Failed or repeated pages cannot establish incompatibility.
                        $results[$slug] = null;
                        unset($pending[$slug]);
                        continue;
                    }

                    $match = $this->matchPlatformVersions($rows, $platform, $platformVersion, $isProxy);
                    if ($match === true) {
                        $results[$slug] = true;
                        cache()->put($state['key'], ['match' => true], now()->addMinutes(15));
                        unset($pending[$slug]);
                        continue;
                    }

                    if ($rows !== []) {
                        $state['incompatible'] = $state['incompatible'] || $match === false;
                        $state['unknown'] = $state['unknown'] || $match === null;
                    }
                    if ($isProxy && $this->hasNextVersionPage($payload, $state['offset'], count($rows))) {
                        $state['fingerprint'] = md5(serialize($rows));
                        $state['offset'] += 25;
                        $pending[$slug] = $state;
                        continue;
                    }

                    $final = $state['incompatible'] && !$state['unknown'] ? false : null;
                    $results[$slug] = $final;
                    cache()->put($state['key'], ['match' => $final], now()->addMinutes(15));
                    unset($pending[$slug]);
                }
            }
        }

        return $results;
    }

    /** @param array<int, mixed> $versions */
    private function matchPlatformVersions(array $versions, string $platform, string $platformVersion, bool $isProxy): ?bool
    {
        $knownIncompatible = false;
        $unknown = false;
        foreach ($versions as $version) {
            $dependencies = is_array($version) ? ($version['platformDependencies'][$platform] ?? []) : [];
            $dependencies = is_array($dependencies) ? $dependencies : [];
            $match = $this->matchesProxyVersion($dependencies, $platformVersion);
            if (!$isProxy && $match !== true && $dependencies !== []
                && $this->supportsMinecraftVersion($dependencies, $platform, $platformVersion)) {
                $match = true;
            }
            if ($match === true) {
                return true;
            }
            $knownIncompatible = $knownIncompatible || $match === false;
            $unknown = $unknown || $match === null;
        }

        return $knownIncompatible && !$unknown ? false : null;
    }

    /** @param array<string, mixed> $response */
    private function hasNextVersionPage(array $response, int $offset, int $count): bool
    {
        if ($count < 25) {
            return false;
        }

        $total = $response['pagination']['count'] ?? $response['pagination']['total'] ?? null;

        return !is_numeric($total) || $offset + $count < (int) $total;
    }

    private function matchesProxyVersion(array $dependencies, string $proxyVersion): ?bool
    {
        if (preg_match('/\d+(?:\.\d+){1,3}/', $proxyVersion, $versionMatch) !== 1) {
            return null;
        }
        $version = $versionMatch[0];
        $recognized = false;
        $unknown = false;
        foreach ($dependencies as $dependency) {
            if (!is_string($dependency)) {
                $unknown = true;
                continue;
            }
            $dependency = trim($dependency);
            if (preg_match('/^(\d+(?:\.\d+){1,3})-(\d+(?:\.\d+){1,3})$/', $dependency, $match) === 1) {
                $recognized = true;
                if (version_compare($version, $match[1], '>=') && version_compare($version, $match[2], '<=')) {
                    return true;
                }
            } elseif (preg_match('/^(>=|<=|>|<|=)?\s*(\d+(?:\.\d+){1,3})(?:[-+][A-Za-z][A-Za-z0-9._+-]*)?$/', $dependency, $match) === 1) {
                $recognized = true;
                if (version_compare($version, $match[2], ($match[1] ?? '') ?: '==')) {
                    return true;
                }
            } elseif (preg_match('/^(\d+(?:\.\d+){0,2})\.x$/i', $dependency, $match) === 1) {
                $recognized = true;
                if (str_starts_with($version.'.', $match[1].'.')) {
                    return true;
                }
            } else {
                $unknown = true;
            }
        }

        return $recognized && !$unknown ? false : null;
    }

    public function getPlatform(Server $server): ?string
    {
        return match (MinecraftLoader::fromServer($server)) {
            MinecraftLoader::Paper, MinecraftLoader::Purpur, MinecraftLoader::Folia => 'PAPER',
            MinecraftLoader::Velocity => 'VELOCITY',
            MinecraftLoader::Waterfall, MinecraftLoader::Bungeecord => 'WATERFALL',
            default => null,
        };
    }

    /** @param array<string, mixed> $version
     *  @return array<string, mixed>|null
     */
    private function normalizeVersion(array $version, string $platform): ?array
    {
        $platformDownloads = $version['downloads'][$platform] ?? [];
        if (is_array($platformDownloads) && array_is_list($platformDownloads)) {
            $download = $platformDownloads[0] ?? null;
        } else {
            $download = $platformDownloads;
        }

        if (!is_array($download)) {
            return null;
        }

        $url = $download['downloadUrl'] ?? $download['externalUrl'] ?? null;
        if (!is_string($url) || !str_starts_with(strtolower($url), 'https://')) {
            return null;
        }

        $fileInfo = $download['fileInfo'] ?? [];
        $filename = $fileInfo['name']
            ?? $download['name']
            ?? basename((string) parse_url($url, PHP_URL_PATH));

        if (!is_string($filename) || $filename === '') {
            return null;
        }

        $dependencies = $version['platformDependencies'][$platform] ?? [];
        $stats = $version['stats'] ?? [];
        $downloads = $stats['totalDownloads']
            ?? $stats['downloads']
            ?? array_sum(is_array($stats['platformDownloads'] ?? null) ? $stats['platformDownloads'] : []);

        return [
            'id' => (string) ($version['name'] ?? $version['version'] ?? ''),
            'version_number' => (string) ($version['name'] ?? $version['version'] ?? ''),
            'version_type' => strtolower((string) ($version['channel']['name'] ?? 'release')),
            'downloads' => (int) $downloads,
            'date_published' => $version['createdAt'] ?? $version['publishedAt'] ?? null,
            'changelog' => $version['description'] ?? $version['notes'] ?? null,
            'featured' => false,
            'files' => [[
                'primary' => true,
                'filename' => $filename,
                'url' => $url,
            ]],
            '_platform_dependencies' => is_array($dependencies) ? $dependencies : [],
        ];
    }

    /** @param array<int, string> $dependencies */
    private function supportsMinecraftVersion(array $dependencies, string $platform, ?string $minecraftVersion): bool
    {
        if (!$minecraftVersion || $dependencies === []) {
            return true;
        }

        foreach ($dependencies as $dependency) {
            if (!is_string($dependency) || trim($dependency) === '') {
                continue;
            }

            $range = explode('-', $dependency, 2);
            $minimum = $range[0];
            $maximum = $range[1] ?? $range[0];

            if ($this->isWithinVersionRange($minecraftVersion, $minimum, $maximum)) {
                return true;
            }
        }

        return false;
    }

    private function isWithinVersionRange(string $version, string $minimum, string $maximum): bool
    {
        if ($version === $minimum || $version === $maximum) {
            return true;
        }

        // Hangar may express a family such as 1.21 while the panel reports 1.21.11.
        if (count(explode('.', $maximum)) < count(explode('.', $version)) && str_starts_with($version, $maximum.'.')) {
            return true;
        }

        return version_compare($version, $minimum, '>=') && version_compare($version, $maximum, '<=');
    }
}
