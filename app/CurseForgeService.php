<?php

namespace Pterodactyl\BlueprintFramework\Extensions\modpackinstaller;

use Illuminate\Support\Facades\Http;
use Pterodactyl\Contracts\Repository\SettingsRepositoryInterface;
use RuntimeException;

class CurseForgeService
{
    private const API_BASE = 'https://api.curseforge.com/v1';
    private const GAME_ID_MINECRAFT = 432;
    private const CLASS_ID_MODPACKS = 4471;
    private const USER_AGENT = 'Spidermint-ModpackInstaller/1.1.0 (pterodactyl-blueprint)';
    public const SETTING_KEY = 'modpackinstaller::curseforge_api_key';

    private const LOADER_MAP = [
        'forge' => 1,
        'cauldron' => 2,
        'liteloader' => 3,
        'fabric' => 4,
        'quilt' => 5,
        'neoforge' => 6,
    ];

    private const LOADER_NAMES = [
        1 => 'forge',
        2 => 'cauldron',
        3 => 'liteloader',
        4 => 'fabric',
        5 => 'quilt',
        6 => 'neoforge',
    ];

    public function __construct(
        private SettingsRepositoryInterface $settings
    ) {
    }

    /**
     * Resolve the configured CurseForge API key (Panel DB setting first, then env fallback).
     */
    public function getApiKey(): string
    {
        try {
            $dbKey = trim((string) $this->settings->get(self::SETTING_KEY, ''));
            if ($dbKey !== '') {
                return $dbKey;
            }
        } catch (\Throwable $e) {
            // Fall through to env
        }

        return trim((string) env('CURSEFORGE_API_KEY', ''));
    }

    public function isConfigured(): bool
    {
        return $this->getApiKey() !== '';
    }

    private function headers(): array
    {
        $apiKey = $this->getApiKey();
        if ($apiKey === '') {
            throw new RuntimeException('CurseForge API key is not configured. Add it in Admin -> Extensions -> Modpack Installer.');
        }

        return [
            'x-api-key' => $apiKey,
            'Accept' => 'application/json',
            'User-Agent' => self::USER_AGENT,
        ];
    }

    /**
     * Search CurseForge modpacks and normalize results to the shared frontend hit format.
     */
    public function searchModpacks(
        string $query = '',
        string $loader = '',
        string $mcVersion = '',
        string $sort = 'downloads',
        int $offset = 0,
        int $limit = 18
    ): array {
        $sortMap = [
            'downloads' => 6, // TotalDownloads
            'relevance' => 2, // Popularity
            'updated' => 3,   // LastUpdated
            'newest' => 11,   // ReleasedDate
        ];
        $sortField = $sortMap[$sort] ?? 6;

        $pageSize = max(1, min(50, $limit));
        $index = max(0, min(10000 - $pageSize, $offset));

        $params = [
            'gameId' => self::GAME_ID_MINECRAFT,
            'classId' => self::CLASS_ID_MODPACKS,
            'sortField' => $sortField,
            'sortOrder' => 'desc',
            'index' => $index,
            'pageSize' => $pageSize,
        ];

        $query = trim($query);
        if ($query !== '') {
            $params['searchFilter'] = $query;
        }

        $loaderKey = strtolower(trim($loader));
        if ($loaderKey !== '' && isset(self::LOADER_MAP[$loaderKey])) {
            $params['modLoaderType'] = self::LOADER_MAP[$loaderKey];
        }

        $mcVersion = trim($mcVersion);
        if ($mcVersion !== '') {
            $params['gameVersion'] = $mcVersion;
        }

        $response = Http::withHeaders($this->headers())
            ->timeout(15)
            ->get(self::API_BASE . '/mods/search', $params);

        if ($response->status() === 403) {
            throw new RuntimeException('CurseForge rejected the API key (HTTP 403). Check your key in Admin -> Extensions -> Modpack Installer.');
        }
        if (!$response->successful()) {
            throw new RuntimeException('CurseForge search failed (HTTP ' . $response->status() . ').');
        }

        $payload = $response->json();
        $mods = $payload['data'] ?? [];
        $pagination = $payload['pagination'] ?? [];

        $hits = array_map(static function (array $mod): array {
            $loaders = [];
            $versions = [];
            foreach ($mod['latestFilesIndexes'] ?? [] as $idx) {
                if (!empty($idx['gameVersion'])) {
                    $versions[] = (string) $idx['gameVersion'];
                }
                $loaderId = $idx['modLoader'] ?? null;
                if ($loaderId !== null && isset(self::LOADER_NAMES[(int) $loaderId])) {
                    $loaders[] = self::LOADER_NAMES[(int) $loaderId];
                }
            }

            $author = 'Unknown';
            if (!empty($mod['authors'][0]['name'])) {
                $author = (string) $mod['authors'][0]['name'];
            }

            return [
                'source' => 'curseforge',
                'project_id' => (string) $mod['id'],
                'slug' => (string) ($mod['slug'] ?? $mod['id']),
                'title' => (string) ($mod['name'] ?? 'Modpack'),
                'description' => (string) ($mod['summary'] ?? ''),
                'author' => $author,
                'icon_url' => $mod['logo']['thumbnailUrl'] ?? ($mod['logo']['url'] ?? null),
                'downloads' => (int) ($mod['downloadCount'] ?? 0),
                'categories' => array_values(array_unique($loaders)),
                'versions' => array_values(array_unique($versions)),
                'date_modified' => (string) ($mod['dateModified'] ?? ''),
                'website_url' => $mod['links']['websiteUrl'] ?? null,
            ];
        }, $mods);

        // CurseForge caps pagination index + pageSize at 10,000
        $totalCount = min(10000, (int) ($pagination['totalCount'] ?? count($hits)));

        return [
            'hits' => $hits,
            'total_hits' => $totalCount,
            'offset' => $index,
            'limit' => $pageSize,
        ];
    }

    /**
     * Fetch a single CurseForge modpack project by numeric ID.
     */
    public function getProject(string $modId): array
    {
        $response = Http::withHeaders($this->headers())
            ->timeout(15)
            ->get(self::API_BASE . '/mods/' . urlencode($modId));

        if (!$response->successful()) {
            throw new RuntimeException('Failed to fetch CurseForge modpack details (HTTP ' . $response->status() . ').');
        }

        $data = $response->json()['data'] ?? null;
        if (!is_array($data)) {
            throw new RuntimeException('Invalid CurseForge modpack response.');
        }

        return $data;
    }

    /**
     * Fetch files (versions) for a CurseForge modpack.
     */
    public function getProjectFiles(string $modId, string $loader = '', string $mcVersion = '', int $pageSize = 40): array
    {
        $params = [
            'pageSize' => max(1, min(50, $pageSize)),
            'index' => 0,
        ];

        $loaderKey = strtolower(trim($loader));
        if ($loaderKey !== '' && isset(self::LOADER_MAP[$loaderKey])) {
            $params['modLoaderType'] = self::LOADER_MAP[$loaderKey];
        }

        $mcVersion = trim($mcVersion);
        if ($mcVersion !== '') {
            $params['gameVersion'] = $mcVersion;
        }

        $response = Http::withHeaders($this->headers())
            ->timeout(15)
            ->get(self::API_BASE . '/mods/' . urlencode($modId) . '/files', $params);

        if (!$response->successful()) {
            throw new RuntimeException('Failed to fetch CurseForge modpack versions (HTTP ' . $response->status() . ').');
        }

        return $response->json()['data'] ?? [];
    }

    /**
     * Fetch a single CurseForge file by mod ID and file ID.
     */
    public function getFile(string $modId, string $fileId): array
    {
        $response = Http::withHeaders($this->headers())
            ->timeout(15)
            ->get(self::API_BASE . '/mods/' . urlencode($modId) . '/files/' . urlencode($fileId));

        if (!$response->successful()) {
            throw new RuntimeException('Failed to fetch CurseForge file metadata (HTTP ' . $response->status() . ').');
        }

        $data = $response->json()['data'] ?? null;
        if (!is_array($data)) {
            throw new RuntimeException('Invalid CurseForge file response.');
        }

        return $data;
    }

    /**
     * Batch-resolve multiple CurseForge file IDs (up to 100 per request).
     * Returns an associative array keyed by file ID.
     */
    public function getFilesByIds(array $fileIds): array
    {
        $resolved = [];
        $uniqueIds = array_values(array_unique(array_map('intval', $fileIds)));

        foreach (array_chunk($uniqueIds, 100) as $chunk) {
            if (empty($chunk)) {
                continue;
            }

            $response = Http::withHeaders($this->headers())
                ->timeout(30)
                ->post(self::API_BASE . '/mods/files', [
                    'fileIds' => $chunk,
                ]);

            if (!$response->successful()) {
                throw new RuntimeException('Failed to resolve CurseForge mod files (HTTP ' . $response->status() . ').');
            }

            foreach ($response->json()['data'] ?? [] as $file) {
                if (isset($file['id'])) {
                    $resolved[(int) $file['id']] = $file;
                }
            }
        }

        return $resolved;
    }

    /**
     * Download a CurseForge archive (modpack zip or server pack zip) to a local temp file.
     */
    public function downloadArchive(string $url): string
    {
        $tmpPath = tempnam(sys_get_temp_dir(), 'cfpack_');
        if ($tmpPath === false) {
            throw new RuntimeException('Unable to create temporary file for CurseForge archive download.');
        }

        $response = Http::withHeaders([
            'User-Agent' => self::USER_AGENT,
        ])->timeout(180)->sink($tmpPath)->get($url);

        if (!$response->successful()) {
            @unlink($tmpPath);
            throw new RuntimeException('Failed to download CurseForge archive (HTTP ' . $response->status() . ').');
        }

        return $tmpPath;
    }

    /**
     * Format a CurseForge file object into the shared frontend version format.
     */
    public static function formatVersion(array $file): array
    {
        $knownLoaders = ['forge', 'fabric', 'neoforge', 'quilt'];
        $gameVersions = [];
        $loaders = [];

        foreach ($file['gameVersions'] ?? [] as $gv) {
            $gvStr = (string) $gv;
            $lower = strtolower($gvStr);
            if (in_array($lower, $knownLoaders, true)) {
                $loaders[] = $lower;
            } elseif (preg_match('/^\d+\.\d+/', $gvStr)) {
                $gameVersions[] = $gvStr;
            }
        }

        $releaseTypeMap = [
            1 => 'release',
            2 => 'beta',
            3 => 'alpha',
        ];

        $hasServerPack = !empty($file['serverPackFileId']);
        $hasDownload = !empty($file['downloadUrl']) || $hasServerPack;

        return [
            'id' => (string) $file['id'],
            'name' => (string) ($file['displayName'] ?? $file['fileName'] ?? $file['id']),
            'version_number' => (string) ($file['displayName'] ?? $file['fileName'] ?? $file['id']),
            'version_type' => $releaseTypeMap[(int) ($file['releaseType'] ?? 1)] ?? 'release',
            'game_versions' => array_values(array_unique($gameVersions)),
            'loaders' => array_values(array_unique($loaders)),
            'date_published' => $file['fileDate'] ?? null,
            'changelog' => '',
            'file_size' => (int) ($file['fileLength'] ?? 0),
            'installable' => $hasDownload,
            'has_server_pack' => $hasServerPack,
        ];
    }
}
