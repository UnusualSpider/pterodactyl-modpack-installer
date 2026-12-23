<?php

namespace Pterodactyl\BlueprintFramework\Extensions\modpackinstaller;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Pterodactyl\Http\Controllers\Controller;
use Pterodactyl\Models\Server;
use Pterodactyl\Repositories\Wings\DaemonFileRepository;
use Throwable;

class ModpackController extends Controller
{
    private const METADATA_FILE = '.modpack-installer.json';

    public function __construct(
        private ModrinthService $modrinth,
        private CurseForgeService $curseforge,
        private DaemonFileRepository $fileRepository
    ) {
    }

    /**
     * GET /api/client/extensions/modpackinstaller/providers
     */
    public function providers(): JsonResponse
    {
        return response()->json([
            'providers' => [
                'modrinth' => true,
                'curseforge' => $this->curseforge->isConfigured(),
            ],
        ]);
    }

    /**
     * GET /api/client/extensions/modpackinstaller/search
     */
    public function search(Request $request): JsonResponse
    {
        $source = strtolower((string) $request->query('source', 'modrinth'));
        $query = (string) $request->query('query', '');
        $loader = (string) $request->query('loader', '');
        $mcVersion = (string) $request->query('mc_version', '');
        $sort = (string) $request->query('sort', 'downloads');
        $offset = (int) $request->query('offset', 0);
        $limit = (int) $request->query('limit', 18);

        try {
            if ($source === 'curseforge') {
                $result = $this->curseforge->searchModpacks(
                    $query,
                    $loader,
                    $mcVersion,
                    $sort,
                    $offset,
                    $limit
                );

                return response()->json($result);
            }

            $result = $this->modrinth->searchModpacks(
                $query,
                $loader,
                $mcVersion,
                $sort,
                $offset,
                $limit
            );

            $result['hits'] = array_map(static function (array $hit): array {
                $hit['source'] = 'modrinth';
                $slug = $hit['slug'] ?? $hit['project_id'] ?? '';
                $hit['website_url'] = $slug !== '' ? 'https://modrinth.com/modpack/' . $slug : null;

                return $hit;
            }, $result['hits'] ?? []);

            return response()->json($result);
        } catch (Throwable $e) {
            return response()->json(['error' => $e->getMessage()], 502);
        }
    }

    /**
     * GET /api/client/extensions/modpackinstaller/project/{projectId}/versions
     */
    public function versions(Request $request, string $projectId): JsonResponse
    {
        $source = strtolower((string) $request->query('source', 'modrinth'));
        $loader = (string) $request->query('loader', '');
        $mcVersion = (string) $request->query('mc_version', '');

        try {
            if ($source === 'curseforge') {
                $files = $this->curseforge->getProjectFiles($projectId, $loader, $mcVersion);
                $formatted = array_map(
                    static fn (array $f): array => CurseForgeService::formatVersion($f),
                    $files
                );

                return response()->json(['versions' => $formatted]);
            }

            $versions = $this->modrinth->getProjectVersions($projectId, $loader, $mcVersion);

            $formatted = array_map(static function (array $v): array {
                $primaryFile = null;
                foreach ($v['files'] ?? [] as $f) {
                    if (!empty($f['primary'])) {
                        $primaryFile = $f;
                        break;
                    }
                }
                if ($primaryFile === null && !empty($v['files'])) {
                    $primaryFile = $v['files'][0];
                }

                $hasMrpack = $primaryFile !== null && str_ends_with(strtolower($primaryFile['filename'] ?? ''), '.mrpack');

                return [
                    'id' => $v['id'],
                    'name' => $v['name'] ?? $v['version_number'],
                    'version_number' => $v['version_number'] ?? $v['id'],
                    'version_type' => $v['version_type'] ?? 'release',
                    'game_versions' => $v['game_versions'] ?? [],
                    'loaders' => $v['loaders'] ?? [],
                    'date_published' => $v['date_published'] ?? null,
                    'changelog' => $v['changelog'] ?? '',
                    'file_size' => $primaryFile['size'] ?? 0,
                    'has_mrpack' => $hasMrpack,
                    'installable' => $hasMrpack,
                    'has_server_pack' => false,
                ];
            }, $versions);

            return response()->json(['versions' => $formatted]);
        } catch (Throwable $e) {
            return response()->json(['error' => $e->getMessage()], 502);
        }
    }

    /**
     * GET /api/client/extensions/modpackinstaller/servers/{serverId}/installed
     */
    public function installed(Request $request, Server|string $serverId): JsonResponse
    {
        $server = $this->resolveAuthorizedServer($request, $serverId, false);
        if ($server instanceof JsonResponse) {
            return $server;
        }

        try {
            $raw = $this->fileRepository->setServer($server)->getContent(self::METADATA_FILE);
            $installed = json_decode($raw, true);
            if (!is_array($installed) || empty($installed['project_id'])) {
                return response()->json(['installed' => null, 'update_available' => null]);
            }
            if (empty($installed['source'])) {
                $installed['source'] = 'modrinth';
            }
        } catch (Throwable $e) {
            return response()->json(['installed' => null, 'update_available' => null]);
        }

        $updateAvailable = null;
        try {
            if ($installed['source'] === 'curseforge') {
                if ($this->curseforge->isConfigured()) {
                    $files = $this->curseforge->getProjectFiles(
                        (string) $installed['project_id'],
                        (string) ($installed['loader'] ?? ''),
                        '',
                        5
                    );
                    if (!empty($files)) {
                        $latest = CurseForgeService::formatVersion($files[0]);
                        if ($latest['id'] !== (string) ($installed['version_id'] ?? '')) {
                            $updateAvailable = [
                                'id' => $latest['id'],
                                'name' => $latest['name'],
                                'version_number' => $latest['version_number'],
                                'game_versions' => $latest['game_versions'],
                                'loaders' => $latest['loaders'],
                                'date_published' => $latest['date_published'],
                            ];
                        }
                    }
                }
            } else {
                $versions = $this->modrinth->getProjectVersions(
                    (string) $installed['project_id'],
                    (string) ($installed['loader'] ?? '')
                );

                if (!empty($versions)) {
                    $latest = $versions[0];
                    if (($latest['id'] ?? '') !== ($installed['version_id'] ?? '')) {
                        $updateAvailable = [
                            'id' => $latest['id'],
                            'name' => $latest['name'] ?? $latest['version_number'],
                            'version_number' => $latest['version_number'] ?? $latest['id'],
                            'game_versions' => $latest['game_versions'] ?? [],
                            'loaders' => $latest['loaders'] ?? [],
                            'date_published' => $latest['date_published'] ?? null,
                        ];
                    }
                }
            }
        } catch (Throwable $e) {
            // Ignore upstream lookup failures when checking for updates
        }

        return response()->json([
            'installed' => $installed,
            'update_available' => $updateAvailable,
        ]);
    }

    /**
     * GET /api/client/extensions/modpackinstaller/servers/{serverId}/status
     */
    public function status(Request $request, Server|string $serverId): JsonResponse
    {
        $server = $this->resolveAuthorizedServer($request, $serverId, false);
        if ($server instanceof JsonResponse) {
            return $server;
        }

        $status = Cache::get(InstallModpackJob::cacheKey($server->uuid));

        return response()->json(['status' => $status]);
    }

    /**
     * POST /api/client/extensions/modpackinstaller/servers/{serverId}/install
     * Queues the install job in the background so large modpacks never hit HTTP/nginx timeouts.
     */
    public function install(Request $request, Server|string $serverId): JsonResponse
    {
        $server = $this->resolveAuthorizedServer($request, $serverId, true);
        if ($server instanceof JsonResponse) {
            return $server;
        }

        $validated = $request->validate([
            'source' => 'sometimes|string|in:modrinth,curseforge',
            'project_id' => 'required|string|max:64',
            'version_id' => 'required|string|max:64',
            'wipe_mods' => 'sometimes|boolean',
        ]);

        $source = strtolower((string) ($validated['source'] ?? 'modrinth'));
        if ($source === 'curseforge' && !$this->curseforge->isConfigured()) {
            return response()->json([
                'error' => 'CurseForge API key is not configured. Add it in Admin -> Extensions -> Modpack Installer.',
            ], 400);
        }

        $wipeMods = (bool) ($validated['wipe_mods'] ?? false);

        $initialStatus = [
            'state' => 'running',
            'stage' => 'queued',
            'message' => 'Queued modpack installation...',
            'progress' => 2,
            'source' => $source,
            'project_id' => $validated['project_id'],
            'version_id' => $validated['version_id'],
            'updated_at' => now()->toIso8601String(),
        ];

        Cache::put(
            InstallModpackJob::cacheKey($server->uuid),
            $initialStatus,
            now()->addMinutes(30)
        );

        InstallModpackJob::dispatch(
            $server->id,
            $server->uuid,
            $validated['project_id'],
            $validated['version_id'],
            $wipeMods,
            $source
        );

        return response()->json([
            'queued' => true,
            'status' => $initialStatus,
        ], 202);
    }

    /**
     * Resolve a server by UUID or short UUID and verify the authenticated user has access.
     */
    private function resolveAuthorizedServer(Request $request, Server|string $serverId, bool $requireWrite): Server|JsonResponse
    {
        $user = $request->user();
        if (!$user) {
            return response()->json(['error' => 'Unauthenticated.'], 401);
        }

        if ($serverId instanceof Server) {
            $server = $serverId;
        } else {
            $server = Server::where('uuid', $serverId)
                ->orWhere('uuidShort', $serverId)
                ->first();
        }

        if (!$server) {
            return response()->json(['error' => 'Server not found.'], 404);
        }

        if ($user->root_admin || $server->owner_id === $user->id) {
            return $server;
        }

        $subuser = $server->subusers()->where('user_id', $user->id)->first();
        if (!$subuser) {
            return response()->json(['error' => 'You do not have permission to access this server.'], 403);
        }

        if ($requireWrite) {
            $permissions = $subuser->permissions ?? [];
            if (!in_array('file.update', $permissions, true) && !in_array('file.create', $permissions, true)) {
                return response()->json(['error' => 'You need file write permissions to install modpacks.'], 403);
            }
        }

        return $server;
    }
}
