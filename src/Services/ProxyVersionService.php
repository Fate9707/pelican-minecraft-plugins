<?php

namespace FateFighter\MinecraftPlugins\Services;

use App\Models\Server;
use FateFighter\MinecraftPlugins\Enums\MinecraftLoader;
use Illuminate\Support\Facades\Http;

class ProxyVersionService
{
    // Available even when the panel cannot reach the upstream download service.
    private const FALLBACK_VERSIONS = [
        'velocity' => [
            '1.0.10', '1.1.9', '3.1.0', '3.1.1', '3.3.0', '3.4.0', '3.5.0', '3.5.1',
            '4.0.0', '4.1.0', '4.1.1', '4.2.0', '4.2.1', '4.3.0', '4.3.1', '4.4.0', '4.4.1',
        ],
        'waterfall' => [
            '1.11', '1.12', '1.13', '1.14', '1.15', '1.16',
            '1.17', '1.18', '1.19', '1.20', '1.21',
        ],
    ];

    /** @param array<int, string> $versions
     *  @return array<int, string>
     */
    private function stableVersions(array $versions): array
    {
        return array_values(array_unique(array_filter($versions, static fn (string $version): bool =>
            preg_match('/(?:snapshot|(?:^|[-._])(?:rc|pre|alpha|beta)(?:\d|[-._]|$))/i', $version) !== 1
        )));
    }

    /**
     * Identify the proxy or fork before selecting its release source.
     */
    public function identify(Server $server, ?MinecraftLoader $loader): ?string
    {
        $server->loadMissing('egg');
        $tags = $server->egg?->tags ?? [];
        if (is_string($tags)) {
            $tags = json_decode($tags, true) ?: [];
        }
        $names = strtolower((string) ($server->egg?->name ?? '').' '.implode(' ', array_filter(is_array($tags) ? $tags : [], 'is_string')));

        foreach (['travertine', 'flamecord', 'hexacord', 'velocity', 'waterfall', 'bungeecord'] as $name) {
            if (str_contains($names, $name)) {
                return $name;
            }
        }

        return $loader?->isProxy() ? $loader->value : null;
    }

    public function isNativeHangarProxy(Server $server, ?MinecraftLoader $loader): bool
    {
        return in_array($this->identify($server, $loader), ['velocity', 'waterfall'], true);
    }

    /** @return array{versions: array<int, string>, complete: bool} */
    public function getVersions(?string $proxy): array
    {
        $empty = ['versions' => [], 'complete' => false];
        if (!in_array($proxy, ['velocity', 'waterfall', 'travertine', 'bungeecord', 'flamecord', 'hexacord'], true)) {
            return $empty;
        }

        $key = 'minecraft_proxy_versions:v2:'.$proxy;
        if (is_array($cached = cache()->get($key))) {
            return $cached;
        }

        $versions = [];
        try {
            $http = Http::acceptJson()
                ->withUserAgent('pelican-minecraft-plugins/1.1.10 (https://shadowcraft.hu)')
                ->timeout(8)
                ->connectTimeout(4);

            if (in_array($proxy, ['velocity', 'waterfall', 'travertine'], true)) {
                $data = $http->throw()->get('https://fill.papermc.io/v3/projects/'.$proxy)->json('versions');
                if (!is_array($data)) {
                    throw new \UnexpectedValueException('Invalid proxy version response.');
                }
                foreach ($data as $group) {
                    if (is_array($group)) {
                        array_push($versions, ...array_filter($group, 'is_string'));
                    }
                }
                usort($versions, 'version_compare');
            } else {
                $repo = match ($proxy) {
                    'bungeecord' => 'SpigotMC/BungeeCord',
                    'flamecord' => 'sammwyy/FlameCord',
                    'hexacord' => 'HexagonMC/BungeeCord',
                };
                $endpoint = $proxy === 'hexacord' ? 'tags' : 'releases';
                $page = 1;
                do {
                    $response = $http->throw()->get('https://api.github.com/repos/'.$repo.'/'.$endpoint, [
                        'per_page' => 100,
                        'page' => $page++,
                    ]);
                    $releases = $response->json();
                    if (!is_array($releases)) {
                        throw new \UnexpectedValueException('Invalid proxy release response.');
                    }
                    foreach ($releases as $release) {
                        $tag = $release[$endpoint === 'tags' ? 'name' : 'tag_name'] ?? null;
                        if (is_string($tag) && empty($release['draft'])) {
                            $versions[] = $tag;
                        }
                    }
                } while (str_contains((string) $response->header('Link'), 'rel="next"'));
                // GitHub returns releases newest first.
                $versions = array_reverse($versions);
            }

            $versions = $this->stableVersions($versions);
            if ($versions === []) {
                throw new \UnexpectedValueException('Empty proxy version response.');
            }
            $result = ['versions' => $versions, 'complete' => true];
            cache()->put($key, $result, now()->addHours(12));

            return $result;
        } catch (\Throwable $exception) {
            report($exception);
            // Preserve any pages already retrieved and retry after a short delay.
            $versions = array_merge(self::FALLBACK_VERSIONS[$proxy] ?? [], $versions);
            $versions = $this->stableVersions($versions);
            if ($versions !== [] && in_array($proxy, ['velocity', 'waterfall', 'travertine'], true)) {
                usort($versions, 'version_compare');
            }
            $result = ['versions' => $versions, 'complete' => false];
            cache()->put($key, $result, now()->addMinutes(5));

            return $result;
        }
    }
}
