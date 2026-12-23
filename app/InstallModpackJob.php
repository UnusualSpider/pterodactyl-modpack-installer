<?php

namespace Pterodactyl\BlueprintFramework\Extensions\modpackinstaller;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Pterodactyl\Models\Server;
use Pterodactyl\Repositories\Wings\DaemonFileRepository;
use RuntimeException;
use Throwable;
use ZipArchive;

class InstallModpackJob implements ShouldQueue
{
    use Dispatchable;
    use InteractsWithQueue;
    use Queueable;
    use SerializesModels;

    public int $timeout = 900;
    public int $tries = 1;

    private const METADATA_FILE = '.modpack-installer.json';
    private const USER_AGENT = 'Spidermint-ModpackInstaller/1.1.0 (pterodactyl-blueprint)';

    private const WIPE_TARGETS = [
        'mods',
        'config',
        'defaultconfigs',
        'kubejs',
        'scripts',
        'shaderpacks',
        'resourcepacks',
    ];

    /**
     * Files inside CurseForge server packs that we should never overwrite on a Pterodactyl server.
     */
    private const SERVER_PACK_PROTECTED = [
        'server.properties',
        'eula.txt',
        'ops.json',
        'whitelist.json',
        'banned-ips.json',
        'banned-players.json',
        'start.sh',
        'start.bat',
        'run.sh',
        'run.bat',
        'user_jvm_args.txt',
    ];

    /**
     * Normalized (lowercase alphanumeric) filename substrings for known client-only
     * mods that pack authors frequently forget to mark as client-only.
     */
    private const CLIENT_ONLY_PATTERNS = [
        'missingmodschecker',
        'entitytexturefeatures',
        'entitymodelfeatures',
        'audioimprovements',
        'particlecore',
        'particleeffects',
        'continuity',
        'oculus',
        'xenon',
        'sodiumdynamiclights',
        'sodiumoptionsapi',
        'sodiumoptionsmodcompat',
        'immediatelyfast',
        'euphoriapatcher',
        'irisshaderfolder',
        'fancymenu',
        'drippyloadingscreen',
        'darkwindowbar',
        'colorwheel',
        'vanillin',
        'wakes',
        'packanalytics',
    ];

    private static function isClientOnlyMod(string $path): bool
    {
        $lower = strtolower($path);
        if (!str_ends_with($lower, '.jar')) {
            return false;
        }
        $normalized = preg_replace('/[^a-z0-9]/', '', strtolower(basename($path)));
        foreach (self::CLIENT_ONLY_PATTERNS as $pattern) {
            if (str_contains($normalized, $pattern)) {
                return true;
            }
        }
        return false;
    }

    public function __construct(
        public int $serverId,
        public string $serverUuid,
        public string $projectId,
        public string $versionId,
        public bool $wipeMods,
        public string $source = 'modrinth'
    ) {
    }

    public static function cacheKey(string $serverUuid): string
    {
        return 'modpackinstaller:job:' . $serverUuid;
    }

    private function updateStatus(array $data): void
    {
        Cache::put(
            self::cacheKey($this->serverUuid),
            array_merge([
                'source' => $this->source,
                'project_id' => $this->projectId,
                'version_id' => $this->versionId,
                'updated_at' => now()->toIso8601String(),
            ], $data),
            now()->addMinutes(30)
        );
    }

    public function handle(
        ModrinthService $modrinth,
        CurseForgeService $curseforge,
        DaemonFileRepository $fileRepository
    ): void {
        @set_time_limit(0);

        $server = Server::find($this->serverId);
        if (!$server) {
            $this->updateStatus([
                'state' => 'failed',
                'stage' => 'error',
                'message' => 'Server not found.',
                'progress' => 0,
            ]);
            return;
        }

        try {
            $repo = $fileRepository->setServer($server);

            if ($this->source === 'curseforge') {
                $this->installCurseForge($curseforge, $repo);
            } else {
                $this->installModrinth($modrinth, $repo);
            }
        } catch (Throwable $e) {
            $this->updateStatus([
                'state' => 'failed',
                'stage' => 'error',
                'message' => $e->getMessage(),
                'progress' => 0,
            ]);
        }
    }

    /**
     * Optionally wipe mod/config directories while keeping world folders & server config safe.
     */
    private function wipeOldFiles(DaemonFileRepository $repo): array
    {
        if (!$this->wipeMods) {
            return [];
        }

        $this->updateStatus([
            'state' => 'running',
            'stage' => 'wiping',
            'message' => 'Clearing old mods and configs (keeping world & server.properties)...',
            'progress' => 12,
        ]);

        $rootEntries = $repo->getDirectory('/');
        $existingNames = array_map(static fn ($entry) => $entry['name'] ?? '', $rootEntries);
        $toDelete = array_values(array_intersect(self::WIPE_TARGETS, $existingNames));
        if (!empty($toDelete)) {
            $repo->deleteFiles('/', $toDelete);
            return $toDelete;
        }

        return [];
    }

    /**
     * Download a single mod jar to Wings reliably via foreground pull + Panel HTTP fallback.
     */
    private function downloadModFile(DaemonFileRepository $repo, string $relativePath, array $urls): bool
    {
        $dir = dirname($relativePath);
        $targetDir = ($dir === '.' || $dir === '') ? '/' : '/' . $dir;
        $filename = basename($relativePath);

        foreach ($urls as $url) {
            for ($attempt = 1; $attempt <= 2; $attempt++) {
                try {
                    $repo->pull($url, $targetDir, [
                        'filename' => $filename,
                        'use_header' => false,
                        'foreground' => true,
                    ]);
                    return true;
                } catch (Throwable $e) {
                    usleep(200000);
                }
            }
        }

        foreach ($urls as $url) {
            try {
                $resp = Http::withHeaders([
                    'User-Agent' => self::USER_AGENT,
                ])->timeout(60)->get($url);
                if ($resp->successful()) {
                    $repo->putContent('/' . $relativePath, $resp->body());
                    return true;
                }
            } catch (Throwable $e) {
                // Try next URL
            }
        }

        return false;
    }

    private function installModrinth(ModrinthService $modrinth, DaemonFileRepository $repo): void
    {
        $tmpZip = null;
        try {
            $this->updateStatus([
                'state' => 'running',
                'stage' => 'downloading',
                'message' => 'Fetching Modrinth metadata & downloading .mrpack archive...',
                'progress' => 5,
            ]);

            $project = $modrinth->getProject($this->projectId);
            $version = $modrinth->getVersion($this->versionId);

            $mrpackFile = null;
            foreach ($version['files'] ?? [] as $file) {
                if (str_ends_with(strtolower($file['filename'] ?? ''), '.mrpack')) {
                    $mrpackFile = $file;
                    if (!empty($file['primary'])) {
                        break;
                    }
                }
            }

            if ($mrpackFile === null || empty($mrpackFile['url'])) {
                throw new RuntimeException('Selected version does not contain a valid .mrpack archive.');
            }

            $tmpZip = $modrinth->downloadMrpack($mrpackFile['url']);

            $zip = new ZipArchive();
            if ($zip->open($tmpZip) !== true) {
                throw new RuntimeException('Unable to open downloaded .mrpack archive.');
            }

            $indexRaw = $zip->getFromName('modrinth.index.json');
            if ($indexRaw === false) {
                $zip->close();
                throw new RuntimeException('Invalid .mrpack archive: missing modrinth.index.json.');
            }

            $index = json_decode($indexRaw, true);
            if (!is_array($index)) {
                $zip->close();
                throw new RuntimeException('Invalid modrinth.index.json format.');
            }

            $wipedDirs = $this->wipeOldFiles($repo);

            $overrideEntries = [];
            foreach (['overrides/', 'server-overrides/'] as $prefix) {
                for ($i = 0; $i < $zip->numFiles; $i++) {
                    $entryName = $zip->getNameIndex($i);
                    if ($entryName === false || !str_starts_with($entryName, $prefix) || str_ends_with($entryName, '/')) {
                        continue;
                    }
                    $relativePath = substr($entryName, strlen($prefix));
                    if ($relativePath === '' || str_contains($relativePath, '..')) {
                        continue;
                    }
                    if (self::isClientOnlyMod($relativePath)) {
                        continue;
                    }
                    $overrideEntries[] = ['index' => $i, 'path' => '/' . ltrim($relativePath, '/')];
                }
            }

            $totalOverrides = count($overrideEntries);
            $overridesWritten = 0;
            foreach ($overrideEntries as $idx => $entry) {
                $contents = $zip->getFromIndex($entry['index']);
                if ($contents === false) {
                    continue;
                }
                $repo->putContent($entry['path'], $contents);
                $overridesWritten++;

                if ($idx % 10 === 0 || $idx + 1 === $totalOverrides) {
                    $pct = 15 + (int) round(($overridesWritten / max(1, $totalOverrides)) * 35);
                    $this->updateStatus([
                        'state' => 'running',
                        'stage' => 'overrides',
                        'message' => "Writing config/override files ({$overridesWritten} / {$totalOverrides})...",
                        'progress' => $pct,
                    ]);
                }
            }

            $zip->close();

            $serverFiles = [];
            $filesSkipped = 0;
            foreach ($index['files'] ?? [] as $file) {
                $serverEnv = $file['env']['server'] ?? 'required';
                if ($serverEnv === 'unsupported') {
                    $filesSkipped++;
                    continue;
                }
                $path = ltrim((string) ($file['path'] ?? ''), '/');
                $downloads = $file['downloads'] ?? [];
                if ($path === '' || str_contains($path, '..') || empty($downloads)) {
                    $filesSkipped++;
                    continue;
                }
                if (self::isClientOnlyMod($path)) {
                    $filesSkipped++;
                    continue;
                }
                $serverFiles[] = ['path' => $path, 'urls' => $downloads];
            }

            $totalMods = count($serverFiles);
            $filesPulled = 0;
            $failedFiles = [];

            foreach ($serverFiles as $idx => $file) {
                if ($this->downloadModFile($repo, $file['path'], $file['urls'])) {
                    $filesPulled++;
                } else {
                    $failedFiles[] = $file['path'];
                }

                if ($idx % 5 === 0 || $idx + 1 === $totalMods) {
                    $pct = 50 + (int) round((($idx + 1) / max(1, $totalMods)) * 45);
                    $this->updateStatus([
                        'state' => 'running',
                        'stage' => 'mods',
                        'message' => 'Downloading server mods (' . ($idx + 1) . " / {$totalMods})...",
                        'progress' => $pct,
                    ]);
                }
            }

            $deps = $index['dependencies'] ?? [];
            $mcVersion = $deps['minecraft'] ?? ($version['game_versions'][0] ?? 'unknown');
            $loader = 'unknown';
            $loaderVersion = '';

            if (!empty($deps['neoforge'])) {
                $loader = 'neoforge';
                $loaderVersion = $deps['neoforge'];
            } elseif (!empty($deps['forge'])) {
                $loader = 'forge';
                $loaderVersion = $deps['forge'];
            } elseif (!empty($deps['fabric-loader'])) {
                $loader = 'fabric';
                $loaderVersion = $deps['fabric-loader'];
            } elseif (!empty($deps['quilt-loader'])) {
                $loader = 'quilt';
                $loaderVersion = $deps['quilt-loader'];
            } elseif (!empty($version['loaders'][0])) {
                $loader = $version['loaders'][0];
            }

            $slug = $project['slug'] ?? $project['id'];
            $metadata = [
                'source' => 'modrinth',
                'project_id' => $project['id'],
                'project_slug' => $slug,
                'project_title' => $project['title'] ?? ($index['name'] ?? 'Modpack'),
                'icon_url' => $project['icon_url'] ?? null,
                'website_url' => 'https://modrinth.com/modpack/' . $slug,
                'version_id' => $version['id'],
                'version_number' => $version['version_number'] ?? $version['name'] ?? $version['id'],
                'mc_version' => $mcVersion,
                'loader' => $loader,
                'loader_version' => $loaderVersion,
                'installed_at' => now()->toIso8601String(),
                'files_pulled' => $filesPulled,
                'overrides_written' => $overridesWritten,
            ];

            $repo->putContent('/' . self::METADATA_FILE, json_encode($metadata, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));

            $this->updateStatus([
                'state' => 'completed',
                'stage' => 'done',
                'message' => 'Modpack installation complete!',
                'progress' => 100,
                'installed' => $metadata,
                'summary' => [
                    'files_pulled' => $filesPulled,
                    'files_skipped_client_only' => $filesSkipped,
                    'overrides_written' => $overridesWritten,
                    'wiped_directories' => $wipedDirs,
                    'failed_files' => $failedFiles,
                    'restricted_files' => [],
                ],
            ]);
        } finally {
            if ($tmpZip !== null && file_exists($tmpZip)) {
                @unlink($tmpZip);
            }
        }
    }

    private function installCurseForge(CurseForgeService $curseforge, DaemonFileRepository $repo): void
    {
        $tmpFiles = [];
        try {
            $this->updateStatus([
                'state' => 'running',
                'stage' => 'downloading',
                'message' => 'Fetching CurseForge modpack metadata...',
                'progress' => 5,
            ]);

            $project = $curseforge->getProject($this->projectId);
            $file = $curseforge->getFile($this->projectId, $this->versionId);
            $formattedVersion = CurseForgeService::formatVersion($file);

            // Try official CurseForge server pack first if available and contains mods/*.jar
            if (!empty($file['serverPackFileId'])) {
                try {
                    $serverPackFile = $curseforge->getFile($this->projectId, (string) $file['serverPackFileId']);
                    if (!empty($serverPackFile['downloadUrl'])) {
                        $this->updateStatus([
                            'state' => 'running',
                            'stage' => 'downloading',
                            'message' => 'Downloading official CurseForge server pack...',
                            'progress' => 8,
                        ]);

                        $serverZipPath = $curseforge->downloadArchive($serverPackFile['downloadUrl']);
                        $tmpFiles[] = $serverZipPath;

                        $serverResult = $this->tryInstallCurseForgeServerPack($serverZipPath, $repo);
                        if ($serverResult !== null) {
                            $mcVersion = $formattedVersion['game_versions'][0] ?? 'unknown';
                            $loader = $formattedVersion['loaders'][0] ?? 'unknown';

                            $metadata = [
                                'source' => 'curseforge',
                                'project_id' => (string) $project['id'],
                                'project_slug' => (string) ($project['slug'] ?? $project['id']),
                                'project_title' => (string) ($project['name'] ?? 'Modpack'),
                                'icon_url' => $project['logo']['thumbnailUrl'] ?? ($project['logo']['url'] ?? null),
                                'website_url' => $project['links']['websiteUrl'] ?? null,
                                'version_id' => (string) $file['id'],
                                'version_number' => (string) ($file['displayName'] ?? $file['fileName'] ?? $file['id']),
                                'mc_version' => $mcVersion,
                                'loader' => $loader,
                                'loader_version' => '',
                                'installed_at' => now()->toIso8601String(),
                                'files_pulled' => $serverResult['files_pulled'],
                                'overrides_written' => $serverResult['overrides_written'],
                            ];

                            $repo->putContent(
                                '/' . self::METADATA_FILE,
                                json_encode($metadata, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES)
                            );

                            $this->updateStatus([
                                'state' => 'completed',
                                'stage' => 'done',
                                'message' => 'CurseForge server pack installation complete!',
                                'progress' => 100,
                                'installed' => $metadata,
                                'summary' => [
                                    'files_pulled' => $serverResult['files_pulled'],
                                    'files_skipped_client_only' => $serverResult['files_skipped_client_only'],
                                    'overrides_written' => $serverResult['overrides_written'],
                                    'wiped_directories' => $serverResult['wiped_directories'],
                                    'failed_files' => [],
                                    'restricted_files' => [],
                                ],
                            ]);
                            return;
                        }
                    }
                } catch (Throwable $e) {
                    // Fall back to standard manifest.json install if server pack fails
                }
            }

            if (empty($file['downloadUrl'])) {
                $url = $project['links']['websiteUrl'] ?? 'https://www.curseforge.com/minecraft/modpacks';
                throw new RuntimeException(
                    "The author of this CurseForge modpack has disabled 3rd-party API downloads. Please download it manually from {$url}."
                );
            }

            $this->updateStatus([
                'state' => 'running',
                'stage' => 'downloading',
                'message' => 'Downloading CurseForge modpack archive...',
                'progress' => 10,
            ]);

            $tmpZip = $curseforge->downloadArchive($file['downloadUrl']);
            $tmpFiles[] = $tmpZip;

            $zip = new ZipArchive();
            if ($zip->open($tmpZip) !== true) {
                throw new RuntimeException('Unable to open downloaded CurseForge modpack archive.');
            }

            $manifestRaw = $zip->getFromName('manifest.json');
            if ($manifestRaw === false) {
                $zip->close();
                throw new RuntimeException('Invalid CurseForge modpack archive: missing manifest.json.');
            }

            $manifest = json_decode($manifestRaw, true);
            if (!is_array($manifest)) {
                $zip->close();
                throw new RuntimeException('Invalid manifest.json format.');
            }

            $wipedDirs = $this->wipeOldFiles($repo);

            // Extract overrides folder
            $overridesDir = trim((string) ($manifest['overrides'] ?? 'overrides'), '/');
            $overridePrefix = $overridesDir !== '' ? $overridesDir . '/' : 'overrides/';
            $overrideEntries = [];
            $filesSkipped = 0;

            for ($i = 0; $i < $zip->numFiles; $i++) {
                $entryName = $zip->getNameIndex($i);
                if ($entryName === false || !str_starts_with($entryName, $overridePrefix) || str_ends_with($entryName, '/')) {
                    continue;
                }
                $relativePath = substr($entryName, strlen($overridePrefix));
                if ($relativePath === '' || str_contains($relativePath, '..')) {
                    continue;
                }
                if (self::isClientOnlyMod($relativePath)) {
                    $filesSkipped++;
                    continue;
                }
                $overrideEntries[] = ['index' => $i, 'path' => '/' . ltrim($relativePath, '/')];
            }

            $totalOverrides = count($overrideEntries);
            $overridesWritten = 0;
            foreach ($overrideEntries as $idx => $entry) {
                $contents = $zip->getFromIndex($entry['index']);
                if ($contents === false) {
                    continue;
                }
                $repo->putContent($entry['path'], $contents);
                $overridesWritten++;

                if ($idx % 10 === 0 || $idx + 1 === $totalOverrides) {
                    $pct = 15 + (int) round(($overridesWritten / max(1, $totalOverrides)) * 30);
                    $this->updateStatus([
                        'state' => 'running',
                        'stage' => 'overrides',
                        'message' => "Writing config/override files ({$overridesWritten} / {$totalOverrides})...",
                        'progress' => $pct,
                    ]);
                }
            }

            $zip->close();

            // Resolve manifest mod files in batches via POST /v1/mods/files
            $manifestFiles = $manifest['files'] ?? [];
            $fileIds = [];
            foreach ($manifestFiles as $mf) {
                if (!empty($mf['fileID'])) {
                    $fileIds[] = (int) $mf['fileID'];
                }
            }

            $this->updateStatus([
                'state' => 'running',
                'stage' => 'resolving',
                'message' => 'Resolving ' . count($fileIds) . ' mod files via CurseForge API...',
                'progress' => 48,
            ]);

            $resolvedFiles = $curseforge->getFilesByIds($fileIds);

            $filesPulled = 0;
            $failedFiles = [];
            $restrictedFiles = [];
            $totalMods = count($manifestFiles);

            foreach ($manifestFiles as $idx => $mf) {
                $fileId = (int) ($mf['fileID'] ?? 0);
                $modProjectId = (int) ($mf['projectID'] ?? 0);
                $cfFile = $resolvedFiles[$fileId] ?? null;

                if ($cfFile === null) {
                    $failedFiles[] = "project:{$modProjectId}/file:{$fileId}";
                    continue;
                }

                $fileName = (string) ($cfFile['fileName'] ?? '');
                if ($fileName === '' || str_contains($fileName, '..') || str_contains($fileName, '/')) {
                    continue;
                }

                if (self::isClientOnlyMod($fileName)) {
                    $filesSkipped++;
                    continue;
                }

                $downloadUrl = trim((string) ($cfFile['downloadUrl'] ?? ''));
                if ($downloadUrl === '') {
                    // Author opted out of 3rd-party API distribution — respect CurseForge TOS
                    $restrictedFiles[] = $fileName . " (project #{$modProjectId})";
                    continue;
                }

                if ($this->downloadModFile($repo, 'mods/' . $fileName, [$downloadUrl])) {
                    $filesPulled++;
                } else {
                    $failedFiles[] = 'mods/' . $fileName;
                }

                if ($idx % 5 === 0 || $idx + 1 === $totalMods) {
                    $pct = 50 + (int) round((($idx + 1) / max(1, $totalMods)) * 45);
                    $this->updateStatus([
                        'state' => 'running',
                        'stage' => 'mods',
                        'message' => 'Downloading server mods (' . ($idx + 1) . " / {$totalMods})...",
                        'progress' => $pct,
                    ]);
                }
            }

            // Parse MC version & loader from manifest.json
            $mcVersion = (string) ($manifest['minecraft']['version'] ?? ($formattedVersion['game_versions'][0] ?? 'unknown'));
            $loader = $formattedVersion['loaders'][0] ?? 'unknown';
            $loaderVersion = '';

            $modLoaders = $manifest['minecraft']['modLoaders'] ?? [];
            $primaryLoader = null;
            foreach ($modLoaders as $ml) {
                if (!empty($ml['primary'])) {
                    $primaryLoader = $ml;
                    break;
                }
            }
            if ($primaryLoader === null && !empty($modLoaders)) {
                $primaryLoader = $modLoaders[0];
            }
            if (!empty($primaryLoader['id'])) {
                $loaderId = (string) $primaryLoader['id'];
                if (str_contains($loaderId, '-')) {
                    [$parsedLoader, $parsedVer] = explode('-', $loaderId, 2);
                    $loader = strtolower($parsedLoader);
                    $loaderVersion = $parsedVer;
                } else {
                    $loader = strtolower($loaderId);
                }
            }

            $metadata = [
                'source' => 'curseforge',
                'project_id' => (string) $project['id'],
                'project_slug' => (string) ($project['slug'] ?? $project['id']),
                'project_title' => (string) ($project['name'] ?? ($manifest['name'] ?? 'Modpack')),
                'icon_url' => $project['logo']['thumbnailUrl'] ?? ($project['logo']['url'] ?? null),
                'website_url' => $project['links']['websiteUrl'] ?? null,
                'version_id' => (string) $file['id'],
                'version_number' => (string) ($file['displayName'] ?? $manifest['version'] ?? $file['id']),
                'mc_version' => $mcVersion,
                'loader' => $loader,
                'loader_version' => $loaderVersion,
                'installed_at' => now()->toIso8601String(),
                'files_pulled' => $filesPulled,
                'overrides_written' => $overridesWritten,
            ];

            $repo->putContent('/' . self::METADATA_FILE, json_encode($metadata, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));

            $this->updateStatus([
                'state' => 'completed',
                'stage' => 'done',
                'message' => 'CurseForge modpack installation complete!',
                'progress' => 100,
                'installed' => $metadata,
                'summary' => [
                    'files_pulled' => $filesPulled,
                    'files_skipped_client_only' => $filesSkipped,
                    'overrides_written' => $overridesWritten,
                    'wiped_directories' => $wipedDirs,
                    'failed_files' => $failedFiles,
                    'restricted_files' => $restrictedFiles,
                ],
            ]);
        } finally {
            foreach ($tmpFiles as $tmp) {
                if (file_exists($tmp)) {
                    @unlink($tmp);
                }
            }
        }
    }

    /**
     * Extract a CurseForge official server pack if it directly bundles mods/*.jar.
     * Returns null if the archive is only a thin installer script without bundled mod jars.
     */
    private function tryInstallCurseForgeServerPack(string $zipPath, DaemonFileRepository $repo): ?array
    {
        $zip = new ZipArchive();
        if ($zip->open($zipPath) !== true) {
            return null;
        }

        try {
            // Detect whether all entries share a single top-level directory wrapper
            $topDirs = [];
            $allFiles = [];
            for ($i = 0; $i < $zip->numFiles; $i++) {
                $name = $zip->getNameIndex($i);
                if ($name === false || str_ends_with($name, '/')) {
                    continue;
                }
                $clean = ltrim($name, '/');
                if ($clean === '' || str_contains($clean, '..')) {
                    continue;
                }
                $parts = explode('/', $clean, 2);
                $topDirs[$parts[0]] = true;
                $allFiles[] = ['index' => $i, 'name' => $clean];
            }

            $stripPrefix = '';
            if (count($topDirs) === 1) {
                $onlyTop = (string) array_key_first($topDirs);
                // Only strip if the single top dir isn't itself "mods" or "config"
                if (!in_array(strtolower($onlyTop), ['mods', 'config', 'defaultconfigs', 'kubejs', 'scripts'], true)) {
                    $stripPrefix = $onlyTop . '/';
                }
            }

            $entries = [];
            $jarCount = 0;
            $filesSkipped = 0;

            foreach ($allFiles as $item) {
                $rel = $stripPrefix !== '' && str_starts_with($item['name'], $stripPrefix)
                    ? substr($item['name'], strlen($stripPrefix))
                    : $item['name'];

                if ($rel === '' || str_contains($rel, '..')) {
                    continue;
                }

                $lowerRel = strtolower($rel);
                if (str_starts_with($lowerRel, 'world/') || str_starts_with($lowerRel, 'libraries/')) {
                    continue;
                }
                if (in_array(strtolower(basename($rel)), self::SERVER_PACK_PROTECTED, true)) {
                    continue;
                }
                if (self::isClientOnlyMod($rel)) {
                    $filesSkipped++;
                    continue;
                }

                if (str_starts_with($lowerRel, 'mods/') && str_ends_with($lowerRel, '.jar')) {
                    $jarCount++;
                }

                $entries[] = ['index' => $item['index'], 'rel' => $rel];
            }

            // Require bundled mod jars; otherwise let the caller fall back to manifest.json
            if ($jarCount === 0) {
                return null;
            }

            $wipedDirs = $this->wipeOldFiles($repo);

            $total = count($entries);
            $modsWritten = 0;
            $otherWritten = 0;

            foreach ($entries as $idx => $entry) {
                $contents = $zip->getFromIndex($entry['index']);
                if ($contents === false) {
                    continue;
                }
                $repo->putContent('/' . ltrim($entry['rel'], '/'), $contents);

                if (str_starts_with(strtolower($entry['rel']), 'mods/') && str_ends_with(strtolower($entry['rel']), '.jar')) {
                    $modsWritten++;
                } else {
                    $otherWritten++;
                }

                if ($idx % 10 === 0 || $idx + 1 === $total) {
                    $pct = 15 + (int) round((($idx + 1) / max(1, $total)) * 80);
                    $this->updateStatus([
                        'state' => 'running',
                        'stage' => 'extracting',
                        'message' => 'Extracting CurseForge server pack (' . ($idx + 1) . " / {$total})...",
                        'progress' => $pct,
                    ]);
                }
            }

            return [
                'files_pulled' => $modsWritten,
                'overrides_written' => $otherWritten,
                'files_skipped_client_only' => $filesSkipped,
                'wiped_directories' => $wipedDirs,
            ];
        } finally {
            $zip->close();
        }
    }
}
