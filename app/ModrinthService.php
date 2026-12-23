<?php

namespace Pterodactyl\BlueprintFramework\Extensions\modpackinstaller;

use Illuminate\Support\Facades\Http;
use RuntimeException;

class ModrinthService
{
    private const API_BASE = 'https://api.modrinth.com/v2';
    private const USER_AGENT = 'Spidermint-ModpackInstaller/1.0.0 (pterodactyl-blueprint)';

    /**
     * Search Modrinth modpacks with optional query, loader, MC version, and sort order.
     */
    public function searchModpacks(
        string $query = '',
        string $loader = '',
        string $mcVersion = '',
        string $sort = 'downloads',
        int $offset = 0,
        int $limit = 18
    ): array {
        $facets = [
            ['project_type:modpack'],
            ['server_side:required', 'server_side:optional'],
        ];

        $allowedLoaders = ['fabric', 'forge', 'neoforge', 'quilt'];
        $loader = strtolower(trim($loader));
        if ($loader !== '' && in_array($loader, $allowedLoaders, true)) {
            $facets[] = ['categories:' . $loader];
        }

        $mcVersion = trim($mcVersion);
        if ($mcVersion !== '') {
            $facets[] = ['versions:' . $mcVersion];
        }

        $allowedSorts = ['relevance', 'downloads', 'follows', 'newest', 'updated'];
        if (!in_array($sort, $allowedSorts, true)) {
            $sort = 'downloads';
        }

        $response = Http::withHeaders([
            'User-Agent' => self::USER_AGENT,
        ])->timeout(15)->get(self::API_BASE . '/search', [
            'query' => $query,
            'facets' => json_encode($facets),
            'index' => $sort,
            'offset' => max(0, $offset),
            'limit' => max(1, min(30, $limit)),
        ]);

        if (!$response->successful()) {
            throw new RuntimeException('Modrinth search failed (HTTP ' . $response->status() . ').');
        }

        return $response->json();
    }

    /**
     * Fetch versions for a specific Modrinth project.
     */
    public function getProjectVersions(string $projectId, string $loader = '', string $mcVersion = ''): array
    {
        $params = [];

        $loader = strtolower(trim($loader));
        if ($loader !== '') {
            $params['loaders'] = json_encode([$loader]);
        }

        $mcVersion = trim($mcVersion);
        if ($mcVersion !== '') {
            $params['game_versions'] = json_encode([$mcVersion]);
        }

        $response = Http::withHeaders([
            'User-Agent' => self::USER_AGENT,
        ])->timeout(15)->get(self::API_BASE . '/project/' . urlencode($projectId) . '/version', $params);

        if (!$response->successful()) {
            throw new RuntimeException('Failed to fetch modpack versions (HTTP ' . $response->status() . ').');
        }

        return $response->json();
    }

    /**
     * Fetch a single Modrinth project by ID or slug.
     */
    public function getProject(string $projectId): array
    {
        $response = Http::withHeaders([
            'User-Agent' => self::USER_AGENT,
        ])->timeout(15)->get(self::API_BASE . '/project/' . urlencode($projectId));

        if (!$response->successful()) {
            throw new RuntimeException('Failed to fetch modpack details (HTTP ' . $response->status() . ').');
        }

        return $response->json();
    }

    /**
     * Fetch a single Modrinth version by ID.
     */
    public function getVersion(string $versionId): array
    {
        $response = Http::withHeaders([
            'User-Agent' => self::USER_AGENT,
        ])->timeout(15)->get(self::API_BASE . '/version/' . urlencode($versionId));

        if (!$response->successful()) {
            throw new RuntimeException('Failed to fetch modpack version (HTTP ' . $response->status() . ').');
        }

        return $response->json();
    }

    /**
     * Download a .mrpack file to a local temporary path and return the file path.
     */
    public function downloadMrpack(string $url): string
    {
        $tmpPath = tempnam(sys_get_temp_dir(), 'mrpack_');
        if ($tmpPath === false) {
            throw new RuntimeException('Unable to create temporary file for modpack download.');
        }

        $response = Http::withHeaders([
            'User-Agent' => self::USER_AGENT,
        ])->timeout(120)->sink($tmpPath)->get($url);

        if (!$response->successful()) {
            @unlink($tmpPath);
            throw new RuntimeException('Failed to download .mrpack archive (HTTP ' . $response->status() . ').');
        }

        return $tmpPath;
    }
}
