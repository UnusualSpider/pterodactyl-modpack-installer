<?php

namespace Pterodactyl\BlueprintFramework\Extensions\modpackinstaller;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Cache;
use Pterodactyl\Models\Server;
use Pterodactyl\Repositories\Wings\DaemonFileRepository;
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
     * Normalized (lowercase alphanumeric) filename substrings for known client-only
     * mods that pack authors frequently forget to mark as env.server="unsupported".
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
        public bool $wipeMods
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
                'project_id' => $this->projectId,
                'version_id' => $this->versionId,
                'updated_at' => now()->toIso8601String(),
            ], $data),
            now()->addMinutes(30)
        );
    }

    public function handle(ModrinthService $modrinth, DaemonFileRepository $fileRepository): void
    {
        @set_time_limit(0);

        $server = Server::find($this->serverId);
        if (!$server) {
            $this->updateStatus([
                'state' => 'failed',
                'message' => 'Server not found.',
                'progress' => 0,
            ]);
            return;
        }

        $tmpZip = null;
        try {
            $this->updateStatus([
                'state' => 'running',
                'stage' => 'downloading',
                'message' => 'Fetching modpack metadata & downloading .mrpack archive...',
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
                throw new \RuntimeException('Selected version does not contain a valid .mrpack archive.');
            }

            $tmpZip = $modrinth->downloadMrpack($mrpackFile['url']);

            $zip = new ZipArchive();
            if ($zip->open($tmpZip) !== true) {
                throw new \RuntimeException('Unable to open downloaded .mrpack archive.');
            }

            $indexRaw = $zip->getFromName('modrinth.index.json');
            if ($indexRaw === false) {
                $zip->close();
                throw new \RuntimeException('Invalid .mrpack archive: missing modrinth.index.json.');
            }

            $index = json_decode($indexRaw, true);
            if (!is_array($index)) {
                $zip->close();
                throw new \RuntimeException('Invalid modrinth.index.json format.');
            }

            $repo = $fileRepository->setServer($server);

            // 1. Optional clean wipe
            $wipedDirs = [];
            if ($this->wipeMods) {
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
                    $wipedDirs = $toDelete;
                }
            }

            // 2. Collect override entries first so we can report accurate progress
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

            // 3. Filter and download server-side mod files reliably (foreground + retry + fallback)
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
                // Skip known untagged client-only mods that crash dedicated servers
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
                $dir = dirname($file['path']);
                $targetDir = ($dir === '.' || $dir === '') ? '/' : '/' . $dir;
                $filename = basename($file['path']);
                $downloaded = false;

                // Try Wings foreground pull across available mirror URLs (up to 2 attempts each)
                foreach ($file['urls'] as $url) {
                    for ($attempt = 1; $attempt <= 2; $attempt++) {
                        try {
                            $repo->pull($url, $targetDir, [
                                'filename' => $filename,
                                'use_header' => false,
                                'foreground' => true,
                            ]);
                            $downloaded = true;
                            break 2;
                        } catch (Throwable $e) {
                            usleep(200000);
                        }
                    }
                }

                // Fallback: fetch via panel HTTP client and write directly to Wings
                if (!$downloaded) {
                    foreach ($file['urls'] as $url) {
                        try {
                            $resp = \Illuminate\Support\Facades\Http::withHeaders([
                                'User-Agent' => 'Spidermint-ModpackInstaller/1.0.0 (pterodactyl-blueprint)',
                            ])->timeout(60)->get($url);
                            if ($resp->successful()) {
                                $repo->putContent('/' . $file['path'], $resp->body());
                                $downloaded = true;
                                break;
                            }
                        } catch (Throwable $e) {
                            // Try next URL
                        }
                    }
                }

                if ($downloaded) {
                    $filesPulled++;
                } else {
                    $failedFiles[] = $file['path'];
                }

                if ($idx % 5 === 0 || $idx + 1 === $totalMods) {
                    $pct = 50 + (int) round((($idx + 1) / max(1, $totalMods)) * 45);
                    $this->updateStatus([
                        'state' => 'running',
                        'stage' => 'mods',
                        'message' => "Downloading server mods (" . ($idx + 1) . " / {$totalMods})...",
                        'progress' => $pct,
                    ]);
                }
            }

            // 4. Detect loader & MC version from dependencies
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

            $metadata = [
                'project_id' => $project['id'],
                'project_slug' => $project['slug'] ?? $project['id'],
                'project_title' => $project['title'] ?? ($index['name'] ?? 'Modpack'),
                'icon_url' => $project['icon_url'] ?? null,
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
                ],
            ]);
        } catch (Throwable $e) {
            $this->updateStatus([
                'state' => 'failed',
                'stage' => 'error',
                'message' => $e->getMessage(),
                'progress' => 0,
            ]);
        } finally {
            if ($tmpZip !== null && file_exists($tmpZip)) {
                @unlink($tmpZip);
            }
        }
    }
}
