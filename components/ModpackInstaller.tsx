import React, { useCallback, useEffect, useState } from 'react';
import http from '@/api/http';
import { ServerContext } from '@/state/server';
import ServerContentBlock from '@/components/elements/ServerContentBlock';
import Spinner from '@/components/elements/Spinner';

const API_BASE = '/api/client/extensions/modpackinstaller';

type ModpackSource = 'modrinth' | 'curseforge';

interface ProviderAvailability {
    modrinth: boolean;
    curseforge: boolean;
}

interface ModpackHit {
    source?: ModpackSource;
    project_id: string;
    slug: string;
    title: string;
    description: string;
    author: string;
    icon_url?: string | null;
    downloads: number;
    categories: string[];
    versions: string[];
    date_modified: string;
    website_url?: string | null;
}

interface ModpackVersion {
    id: string;
    name: string;
    version_number: string;
    version_type: string;
    game_versions: string[];
    loaders: string[];
    date_published: string | null;
    changelog: string;
    file_size: number;
    has_mrpack?: boolean;
    installable?: boolean;
    has_server_pack?: boolean;
}

interface InstalledModpack {
    source?: ModpackSource;
    project_id: string;
    project_slug: string;
    project_title: string;
    icon_url?: string | null;
    website_url?: string | null;
    version_id: string;
    version_number: string;
    mc_version: string;
    loader: string;
    loader_version?: string;
    installed_at: string;
    files_pulled?: number;
    overrides_written?: number;
}

interface UpdateInfo {
    id: string;
    name: string;
    version_number: string;
    game_versions: string[];
    loaders: string[];
    date_published: string | null;
}

interface InstallSummary {
    files_pulled: number;
    files_skipped_client_only: number;
    overrides_written: number;
    wiped_directories: string[];
    failed_files: string[];
    restricted_files?: string[];
}

interface JobStatus {
    state: 'running' | 'completed' | 'failed';
    source?: ModpackSource;
    stage?: string;
    message: string;
    progress: number;
    installed?: InstalledModpack;
    summary?: InstallSummary;
}

const LOADERS = [
    { value: '', label: 'All Loaders' },
    { value: 'fabric', label: 'Fabric' },
    { value: 'forge', label: 'Forge' },
    { value: 'neoforge', label: 'NeoForge' },
    { value: 'quilt', label: 'Quilt' },
];

const MC_VERSIONS = [
    '',
    '1.21.4',
    '1.21.1',
    '1.21',
    '1.20.4',
    '1.20.1',
    '1.19.4',
    '1.19.2',
    '1.18.2',
    '1.16.5',
    '1.12.2',
];

const SORTS = [
    { value: 'downloads', label: 'Most Downloads' },
    { value: 'relevance', label: 'Relevance / Popularity' },
    { value: 'updated', label: 'Recently Updated' },
    { value: 'newest', label: 'Newest' },
];

const PAGE_SIZE = 18;

const formatDownloads = (count: number): string => {
    if (count >= 1_000_000) return `${(count / 1_000_000).toFixed(1)}M`;
    if (count >= 1_000) return `${(count / 1_000).toFixed(1)}K`;
    return String(count);
};

const formatDate = (iso?: string | null): string => {
    if (!iso) return '';
    try {
        return new Date(iso).toLocaleDateString();
    } catch {
        return '';
    }
};

const extractLoaders = (categories: string[]): string[] => {
    const known = ['fabric', 'forge', 'neoforge', 'quilt'];
    return categories.filter((c) => known.includes(c.toLowerCase()));
};

const sourceLabel = (src?: ModpackSource): string => (src === 'curseforge' ? 'CurseForge' : 'Modrinth');

const ModpackInstaller: React.FC = () => {
    const serverUuid = ServerContext.useStoreState((state) => state.server.data?.uuid || '');

    // Provider availability
    const [providers, setProviders] = useState<ProviderAvailability>({
        modrinth: true,
        curseforge: false,
    });
    const [source, setSource] = useState<ModpackSource>('modrinth');

    // Installed modpack + update check state
    const [installed, setInstalled] = useState<InstalledModpack | null>(null);
    const [updateAvailable, setUpdateAvailable] = useState<UpdateInfo | null>(null);
    const [checkingInstalled, setCheckingInstalled] = useState<boolean>(true);

    // Search & filter state
    const [query, setQuery] = useState<string>('');
    const [loader, setLoader] = useState<string>('');
    const [mcVersion, setMcVersion] = useState<string>('');
    const [sort, setSort] = useState<string>('downloads');
    const [page, setPage] = useState<number>(0);
    const [results, setResults] = useState<ModpackHit[]>([]);
    const [totalHits, setTotalHits] = useState<number>(0);
    const [searching, setSearching] = useState<boolean>(false);
    const [searchError, setSearchError] = useState<string | null>(null);

    // Version modal state
    const [selectedPack, setSelectedPack] = useState<ModpackHit | null>(null);
    const [versions, setVersions] = useState<ModpackVersion[]>([]);
    const [loadingVersions, setLoadingVersions] = useState<boolean>(false);
    const [selectedVersionId, setSelectedVersionId] = useState<string>('');
    const [wipeMods, setWipeMods] = useState<boolean>(true);

    // Install status state
    const [installing, setInstalling] = useState<boolean>(false);
    const [jobStatus, setJobStatus] = useState<JobStatus | null>(null);
    const [installError, setInstallError] = useState<string | null>(null);
    const [installSuccess, setInstallSuccess] = useState<{
        installed: InstalledModpack;
        summary: InstallSummary;
    } | null>(null);

    useEffect(() => {
        http.get(`${API_BASE}/providers`)
            .then(({ data }) => {
                if (data?.providers) {
                    setProviders({
                        modrinth: Boolean(data.providers.modrinth ?? true),
                        curseforge: Boolean(data.providers.curseforge ?? false),
                    });
                }
            })
            .catch(() => undefined);
    }, []);

    const fetchInstalled = useCallback(async () => {
        if (!serverUuid) return;
        setCheckingInstalled(true);
        try {
            const { data } = await http.get(`${API_BASE}/servers/${serverUuid}/installed`);
            setInstalled(data.installed || null);
            setUpdateAvailable(data.update_available || null);
        } catch {
            setInstalled(null);
            setUpdateAvailable(null);
        } finally {
            setCheckingInstalled(false);
        }
    }, [serverUuid]);

    const fetchSearch = useCallback(
        async (targetPage: number) => {
            if (source === 'curseforge' && !providers.curseforge) {
                setResults([]);
                setTotalHits(0);
                setSearching(false);
                setSearchError(null);
                return;
            }
            setSearching(true);
            setSearchError(null);
            try {
                const { data } = await http.get(`${API_BASE}/search`, {
                    params: {
                        source,
                        query,
                        loader,
                        mc_version: mcVersion,
                        sort,
                        offset: targetPage * PAGE_SIZE,
                        limit: PAGE_SIZE,
                    },
                });
                setResults(data.hits || []);
                setTotalHits(data.total_hits || 0);
            } catch (err: any) {
                setSearchError(err?.response?.data?.error || `Failed to search ${sourceLabel(source)}.`);
            } finally {
                setSearching(false);
            }
        },
        [source, providers.curseforge, query, loader, mcVersion, sort]
    );

    useEffect(() => {
        fetchInstalled();
    }, [fetchInstalled]);

    // Check if an install is already running when the page opens
    useEffect(() => {
        if (!serverUuid) return;
        http.get(`${API_BASE}/servers/${serverUuid}/status`)
            .then(({ data }) => {
                const st: JobStatus | null = data?.status || null;
                if (st && st.state === 'running') {
                    setJobStatus(st);
                    setInstalling(true);
                }
            })
            .catch(() => undefined);
    }, [serverUuid]);

    // Poll background install progress while running
    useEffect(() => {
        if (!installing || !serverUuid) return;
        const interval = setInterval(async () => {
            try {
                const { data } = await http.get(`${API_BASE}/servers/${serverUuid}/status`);
                const st: JobStatus | null = data?.status || null;
                if (!st) return;
                setJobStatus(st);
                if (st.state === 'completed') {
                    setInstalling(false);
                    if (st.installed && st.summary) {
                        setInstallSuccess({ installed: st.installed, summary: st.summary });
                    }
                    await fetchInstalled();
                } else if (st.state === 'failed') {
                    setInstalling(false);
                    setInstallError(st.message || 'Modpack installation failed.');
                }
            } catch {
                // Keep polling on transient network errors
            }
        }, 1500);
        return () => clearInterval(interval);
    }, [installing, serverUuid, fetchInstalled]);

    useEffect(() => {
        const timer = setTimeout(() => {
            setPage(0);
            fetchSearch(0);
        }, 250);
        return () => clearTimeout(timer);
    }, [source, query, loader, mcVersion, sort, fetchSearch]);

    const openVersionModal = async (pack: ModpackHit) => {
        const packSource: ModpackSource = pack.source || source;
        setSelectedPack({ ...pack, source: packSource });
        setVersions([]);
        setSelectedVersionId('');
        setInstallError(null);
        setLoadingVersions(true);
        try {
            const { data } = await http.get(`${API_BASE}/project/${pack.project_id}/versions`, {
                params: {
                    source: packSource,
                    loader: loader || undefined,
                    mc_version: mcVersion || undefined,
                },
            });
            const list: ModpackVersion[] = (data.versions || []).filter(
                (v: ModpackVersion) => v.installable ?? v.has_mrpack ?? true
            );
            setVersions(list);
            if (list.length > 0) {
                setSelectedVersionId(list[0].id);
            }
        } catch (err: any) {
            setInstallError(err?.response?.data?.error || 'Failed to load versions.');
        } finally {
            setLoadingVersions(false);
        }
    };

    const runInstall = async (
        projectId: string,
        versionId: string,
        shouldWipe: boolean,
        packSource: ModpackSource
    ) => {
        if (!serverUuid) return;
        setInstalling(true);
        setInstallError(null);
        setInstallSuccess(null);
        setJobStatus({
            state: 'running',
            source: packSource,
            stage: 'queued',
            message: 'Starting modpack installation...',
            progress: 2,
        });
        try {
            const { data } = await http.post(`${API_BASE}/servers/${serverUuid}/install`, {
                source: packSource,
                project_id: projectId,
                version_id: versionId,
                wipe_mods: shouldWipe,
            });
            if (data?.status) {
                setJobStatus(data.status);
            }
            setSelectedPack(null);
        } catch (err: any) {
            setInstalling(false);
            setJobStatus(null);
            const msg =
                err?.response?.data?.error ||
                err?.response?.data?.message ||
                (err?.response?.status ? `HTTP ${err.response.status}` : err?.message) ||
                'Modpack installation failed.';
            setInstallError(msg);
        }
    };

    const totalPages = Math.max(1, Math.ceil(totalHits / PAGE_SIZE));
    const activeVersion = versions.find((v) => v.id === selectedVersionId) || null;

    return (
        <ServerContentBlock title={'Modpacks'}>
            <div className={'space-y-5'}>
                {/* Currently Installed Modpack Banner */}
                <div className={'bg-neutral-800 border border-neutral-700 rounded-lg p-4'}>
                    <div className={'flex flex-wrap items-center justify-between gap-4'}>
                        <div className={'flex items-center gap-3'}>
                            {installed?.icon_url ? (
                                <img
                                    src={installed.icon_url}
                                    alt={installed.project_title}
                                    className={'w-12 h-12 rounded-md object-cover bg-neutral-700'}
                                />
                            ) : (
                                <div
                                    className={
                                        'w-12 h-12 rounded-md bg-neutral-700 flex items-center justify-center text-neutral-400 text-lg font-bold'
                                    }
                                >
                                    MP
                                </div>
                            )}
                            <div>
                                <div className={'text-xs uppercase tracking-wider text-neutral-400'}>
                                    Installed Modpack
                                </div>
                                {checkingInstalled ? (
                                    <div className={'text-sm text-neutral-300'}>Checking server...</div>
                                ) : installed ? (
                                    <div>
                                        <div className={'flex items-center gap-2 flex-wrap'}>
                                            <span className={'text-base font-semibold text-neutral-100'}>
                                                {installed.project_title}
                                            </span>
                                            <span className={'text-xs font-normal text-neutral-400'}>
                                                {installed.version_number}
                                            </span>
                                            <span
                                                className={
                                                    installed.source === 'curseforge'
                                                        ? 'px-1.5 py-0.5 text-[10px] rounded bg-orange-800/80 text-orange-100 font-semibold'
                                                        : 'px-1.5 py-0.5 text-[10px] rounded bg-emerald-800/80 text-emerald-100 font-semibold'
                                                }
                                            >
                                                {sourceLabel(installed.source)}
                                            </span>
                                        </div>
                                        <div className={'text-xs text-neutral-400 mt-0.5'}>
                                            Minecraft {installed.mc_version} &bull;{' '}
                                            <span className={'capitalize'}>{installed.loader}</span>
                                            {installed.loader_version ? ` ${installed.loader_version}` : ''} &bull;
                                            Installed {formatDate(installed.installed_at)}
                                            {installed.website_url && (
                                                <>
                                                    {' '}
                                                    &bull;{' '}
                                                    <a
                                                        href={installed.website_url}
                                                        target={'_blank'}
                                                        rel={'noopener noreferrer'}
                                                        className={'text-blue-400 hover:underline'}
                                                    >
                                                        View Page
                                                    </a>
                                                </>
                                            )}
                                        </div>
                                    </div>
                                ) : (
                                    <div className={'text-sm text-neutral-300'}>
                                        No modpack tracked on this server yet.
                                    </div>
                                )}
                            </div>
                        </div>

                        <div className={'flex items-center gap-2'}>
                            {installed && updateAvailable && (
                                <button
                                    type={'button'}
                                    disabled={installing}
                                    onClick={() =>
                                        runInstall(
                                            installed.project_id,
                                            updateAvailable.id,
                                            true,
                                            installed.source || 'modrinth'
                                        )
                                    }
                                    className={
                                        'px-3 py-2 rounded bg-green-600 hover:bg-green-500 disabled:opacity-50 text-white text-xs font-semibold transition-colors'
                                    }
                                >
                                    {installing
                                        ? 'Updating...'
                                        : `Update to ${updateAvailable.version_number}`}
                                </button>
                            )}
                            <button
                                type={'button'}
                                disabled={checkingInstalled}
                                onClick={fetchInstalled}
                                className={
                                    'px-3 py-2 rounded bg-neutral-700 hover:bg-neutral-600 text-neutral-200 text-xs font-medium transition-colors'
                                }
                            >
                                Check Updates
                            </button>
                        </div>
                    </div>
                </div>

                {/* Live Install Progress Banner */}
                {installing && jobStatus && (
                    <div className={'bg-blue-900/40 border border-blue-700 rounded-lg p-4 text-sm text-blue-100'}>
                        <div className={'flex items-center justify-between gap-2'}>
                            <div className={'font-semibold'}>{jobStatus.message}</div>
                            <span className={'text-xs font-mono text-blue-200'}>{jobStatus.progress}%</span>
                        </div>
                        <div className={'mt-2 w-full h-2 bg-neutral-900 rounded overflow-hidden'}>
                            <div
                                className={'h-full bg-blue-500 transition-all duration-300'}
                                style={{ width: `${Math.max(2, Math.min(100, jobStatus.progress))}%` }}
                            />
                        </div>
                    </div>
                )}

                {/* Post-install Success Banner */}
                {installSuccess && (
                    <div className={'bg-green-900/40 border border-green-700 rounded-lg p-4 text-sm text-green-100'}>
                        <div className={'font-semibold text-base'}>
                            Installed {installSuccess.installed.project_title} (
                            {installSuccess.installed.version_number})
                        </div>
                        <p className={'mt-1 text-green-200'}>
                            Installed <strong>{installSuccess.summary.files_pulled}</strong> server mod files (
                            {installSuccess.summary.files_skipped_client_only} client-only skipped) and wrote{' '}
                            <strong>{installSuccess.summary.overrides_written}</strong> config/override files.
                            {installSuccess.summary.wiped_directories.length > 0 && (
                                <> Cleared: {installSuccess.summary.wiped_directories.join(', ')}.</>
                            )}
                        </p>
                        <p className={'mt-1 text-xs text-green-300'}>
                            Required server runtime: <strong>Minecraft {installSuccess.installed.mc_version}</strong>{' '}
                            with{' '}
                            <strong className={'capitalize'}>
                                {installSuccess.installed.loader}
                                {installSuccess.installed.loader_version
                                    ? ` ${installSuccess.installed.loader_version}`
                                    : ''}
                            </strong>
                            . Make sure your server Startup variables match, then restart your server.
                        </p>
                        {installSuccess.summary.restricted_files &&
                            installSuccess.summary.restricted_files.length > 0 && (
                                <p className={'mt-2 text-xs text-orange-200'}>
                                    <strong>{installSuccess.summary.restricted_files.length}</strong> mod(s) opted out
                                    of CurseForge 3rd-party API distribution and must be uploaded manually to{' '}
                                    <code>mods/</code>:{' '}
                                    {installSuccess.summary.restricted_files.slice(0, 6).join(', ')}
                                    {installSuccess.summary.restricted_files.length > 6 ? '...' : ''}
                                </p>
                            )}
                        {installSuccess.summary.failed_files.length > 0 && (
                            <p className={'mt-1 text-xs text-yellow-300'}>
                                Failed to pull {installSuccess.summary.failed_files.length} file(s):{' '}
                                {installSuccess.summary.failed_files.slice(0, 5).join(', ')}
                            </p>
                        )}
                    </div>
                )}

                {installError && !selectedPack && (
                    <div className={'bg-red-900/40 border border-red-700 rounded-lg p-3 text-sm text-red-200'}>
                        {installError}
                    </div>
                )}

                {/* Source Tabs + Search & Filters */}
                <div className={'bg-neutral-800 border border-neutral-700 rounded-lg p-4 space-y-3'}>
                    <div className={'flex flex-wrap items-center justify-between gap-2'}>
                        <div className={'inline-flex rounded-md bg-neutral-900 p-1 border border-neutral-700'}>
                            <button
                                type={'button'}
                                onClick={() => setSource('modrinth')}
                                className={
                                    source === 'modrinth'
                                        ? 'px-3 py-1.5 rounded text-xs font-semibold bg-emerald-600 text-white transition-colors'
                                        : 'px-3 py-1.5 rounded text-xs font-medium text-neutral-300 hover:text-white transition-colors'
                                }
                            >
                                Modrinth
                            </button>
                            <button
                                type={'button'}
                                onClick={() => setSource('curseforge')}
                                className={
                                    source === 'curseforge'
                                        ? 'px-3 py-1.5 rounded text-xs font-semibold bg-orange-600 text-white transition-colors'
                                        : 'px-3 py-1.5 rounded text-xs font-medium text-neutral-300 hover:text-white transition-colors'
                                }
                            >
                                CurseForge
                                {!providers.curseforge && (
                                    <span className={'ml-1.5 text-[10px] opacity-80'}>(API Key Needed)</span>
                                )}
                            </button>
                        </div>
                        <span className={'text-xs text-neutral-400'}>
                            Browsing <strong>{sourceLabel(source)}</strong> modpacks
                        </span>
                    </div>

                    <div className={'grid grid-cols-1 md:grid-cols-4 gap-3'}>
                        <input
                            type={'text'}
                            value={query}
                            onChange={(e) => setQuery(e.target.value)}
                            placeholder={`Search ${sourceLabel(source)} modpacks...`}
                            className={
                                'w-full px-3 py-2 rounded bg-neutral-900 border border-neutral-600 text-neutral-100 text-sm focus:outline-none focus:border-blue-500'
                            }
                        />
                        <select
                            value={loader}
                            onChange={(e) => setLoader(e.target.value)}
                            className={
                                'w-full px-3 py-2 rounded bg-neutral-900 border border-neutral-600 text-neutral-100 text-sm focus:outline-none focus:border-blue-500'
                            }
                        >
                            {LOADERS.map((l) => (
                                <option key={l.value} value={l.value}>
                                    {l.label}
                                </option>
                            ))}
                        </select>
                        <select
                            value={mcVersion}
                            onChange={(e) => setMcVersion(e.target.value)}
                            className={
                                'w-full px-3 py-2 rounded bg-neutral-900 border border-neutral-600 text-neutral-100 text-sm focus:outline-none focus:border-blue-500'
                            }
                        >
                            <option value={''}>All MC Versions</option>
                            {MC_VERSIONS.filter(Boolean).map((v) => (
                                <option key={v} value={v}>
                                    Minecraft {v}
                                </option>
                            ))}
                        </select>
                        <select
                            value={sort}
                            onChange={(e) => setSort(e.target.value)}
                            className={
                                'w-full px-3 py-2 rounded bg-neutral-900 border border-neutral-600 text-neutral-100 text-sm focus:outline-none focus:border-blue-500'
                            }
                        >
                            {SORTS.map((s) => (
                                <option key={s.value} value={s.value}>
                                    {s.label}
                                </option>
                            ))}
                        </select>
                    </div>
                </div>

                {/* CurseForge Not Configured Notice */}
                {source === 'curseforge' && !providers.curseforge && (
                    <div className={'bg-orange-900/30 border border-orange-700 rounded-lg p-4 text-sm text-orange-100'}>
                        <div className={'font-semibold'}>CurseForge API key not configured</div>
                        <p className={'mt-1 text-xs text-orange-200'}>
                            Ask a panel administrator to add a CurseForge API key in{' '}
                            <strong>Admin &rarr; Extensions &rarr; Modpack Installer</strong> (or set{' '}
                            <code>CURSEFORGE_API_KEY</code> in the panel container environment).
                        </p>
                    </div>
                )}

                {/* Results Grid */}
                {searchError && (
                    <div className={'bg-red-900/40 border border-red-700 rounded-lg p-3 text-sm text-red-200'}>
                        {searchError}
                    </div>
                )}

                {searching ? (
                    <div className={'py-12 flex justify-center'}>
                        <Spinner size={'large'} />
                    </div>
                ) : source === 'curseforge' && !providers.curseforge ? null : results.length === 0 ? (
                    <div className={'text-center py-12 text-neutral-400 text-sm'}>
                        No modpacks matched your filters.
                    </div>
                ) : (
                    <div className={'grid grid-cols-1 md:grid-cols-2 lg:grid-cols-3 gap-4'}>
                        {results.map((pack) => {
                            const packLoaders = extractLoaders(pack.categories || []);
                            const packSource = pack.source || source;
                            const isInstalledPack =
                                installed?.project_id === pack.project_id &&
                                (installed?.source || 'modrinth') === packSource;
                            return (
                                <div
                                    key={`${packSource}:${pack.project_id}`}
                                    className={
                                        'bg-neutral-800 border border-neutral-700 hover:border-neutral-500 rounded-lg p-4 flex flex-col justify-between transition-colors'
                                    }
                                >
                                    <div>
                                        <div className={'flex items-start gap-3'}>
                                            {pack.icon_url ? (
                                                <img
                                                    src={pack.icon_url}
                                                    alt={pack.title}
                                                    className={
                                                        'w-12 h-12 rounded-md object-cover bg-neutral-700 flex-shrink-0'
                                                    }
                                                />
                                            ) : (
                                                <div
                                                    className={
                                                        'w-12 h-12 rounded-md bg-neutral-700 flex items-center justify-center text-neutral-400 text-sm font-bold flex-shrink-0'
                                                    }
                                                >
                                                    MP
                                                </div>
                                            )}
                                            <div className={'min-w-0 flex-1'}>
                                                <div className={'flex items-center gap-2'}>
                                                    <h3 className={'text-sm font-semibold text-neutral-100 truncate'}>
                                                        {pack.title}
                                                    </h3>
                                                    {isInstalledPack && (
                                                        <span
                                                            className={
                                                                'px-1.5 py-0.5 text-[10px] rounded bg-green-700 text-green-100 font-semibold flex-shrink-0'
                                                            }
                                                        >
                                                            Installed
                                                        </span>
                                                    )}
                                                </div>
                                                <div className={'text-xs text-neutral-400'}>
                                                    by {pack.author} &bull; {formatDownloads(pack.downloads)} downloads
                                                </div>
                                            </div>
                                        </div>
                                        <p className={'mt-3 text-xs text-neutral-300 line-clamp-3'}>
                                            {pack.description}
                                        </p>
                                    </div>

                                    <div
                                        className={
                                            'mt-4 pt-3 border-t border-neutral-700 flex items-center justify-between gap-2'
                                        }
                                    >
                                        <div className={'flex flex-wrap items-center gap-1'}>
                                            {packLoaders.map((l) => (
                                                <span
                                                    key={l}
                                                    className={
                                                        'px-2 py-0.5 rounded bg-neutral-700 text-neutral-200 text-[11px] capitalize'
                                                    }
                                                >
                                                    {l}
                                                </span>
                                            ))}
                                            {pack.website_url && (
                                                <a
                                                    href={pack.website_url}
                                                    target={'_blank'}
                                                    rel={'noopener noreferrer'}
                                                    className={'text-[11px] text-neutral-400 hover:text-blue-400 ml-1'}
                                                >
                                                    Page ↗
                                                </a>
                                            )}
                                        </div>
                                        <button
                                            type={'button'}
                                            onClick={() => openVersionModal(pack)}
                                            className={
                                                'px-3 py-1.5 rounded bg-blue-600 hover:bg-blue-500 text-white text-xs font-semibold transition-colors flex-shrink-0'
                                            }
                                        >
                                            Install
                                        </button>
                                    </div>
                                </div>
                            );
                        })}
                    </div>
                )}

                {/* Pagination */}
                {totalHits > PAGE_SIZE && !(source === 'curseforge' && !providers.curseforge) && (
                    <div className={'flex items-center justify-between pt-2'}>
                        <button
                            type={'button'}
                            disabled={page === 0 || searching}
                            onClick={() => {
                                const next = Math.max(0, page - 1);
                                setPage(next);
                                fetchSearch(next);
                            }}
                            className={
                                'px-3 py-1.5 rounded bg-neutral-800 border border-neutral-700 hover:bg-neutral-700 disabled:opacity-40 text-neutral-200 text-xs'
                            }
                        >
                            Previous
                        </button>
                        <span className={'text-xs text-neutral-400'}>
                            Page {page + 1} of {totalPages} ({totalHits.toLocaleString()} modpacks)
                        </span>
                        <button
                            type={'button'}
                            disabled={page + 1 >= totalPages || searching}
                            onClick={() => {
                                const next = page + 1;
                                setPage(next);
                                fetchSearch(next);
                            }}
                            className={
                                'px-3 py-1.5 rounded bg-neutral-800 border border-neutral-700 hover:bg-neutral-700 disabled:opacity-40 text-neutral-200 text-xs'
                            }
                        >
                            Next
                        </button>
                    </div>
                )}
            </div>

            {/* Version Picker & Install Modal */}
            {selectedPack && (
                <div className={'fixed inset-0 z-50 bg-black/70 flex items-center justify-center p-4'}>
                    <div
                        className={
                            'bg-neutral-800 border border-neutral-600 rounded-lg max-w-lg w-full p-5 shadow-xl'
                        }
                    >
                        <div className={'flex items-start justify-between gap-3'}>
                            <div className={'flex items-center gap-3'}>
                                {selectedPack.icon_url && (
                                    <img
                                        src={selectedPack.icon_url}
                                        alt={selectedPack.title}
                                        className={'w-10 h-10 rounded-md object-cover'}
                                    />
                                )}
                                <div>
                                    <h2 className={'text-base font-semibold text-neutral-100'}>
                                        Install {selectedPack.title}
                                    </h2>
                                    <p className={'text-xs text-neutral-400'}>
                                        by {selectedPack.author} &bull; {sourceLabel(selectedPack.source)}
                                        {selectedPack.website_url && (
                                            <>
                                                {' '}
                                                &bull;{' '}
                                                <a
                                                    href={selectedPack.website_url}
                                                    target={'_blank'}
                                                    rel={'noopener noreferrer'}
                                                    className={'text-blue-400 hover:underline'}
                                                >
                                                    View on {sourceLabel(selectedPack.source)} ↗
                                                </a>
                                            </>
                                        )}
                                    </p>
                                </div>
                            </div>
                            <button
                                type={'button'}
                                disabled={installing}
                                onClick={() => setSelectedPack(null)}
                                className={'text-neutral-400 hover:text-neutral-200 text-sm px-2 py-1'}
                            >
                                ✕
                            </button>
                        </div>

                        <div className={'mt-4 space-y-4'}>
                            {loadingVersions ? (
                                <div className={'py-8 flex justify-center'}>
                                    <Spinner size={'base'} />
                                </div>
                            ) : versions.length === 0 ? (
                                <div className={'text-sm text-yellow-300 py-4'}>
                                    No installable versions found for the current filters. Try clearing your loader or
                                    MC version filter.
                                </div>
                            ) : (
                                <>
                                    <div>
                                        <label className={'block text-xs font-medium text-neutral-300 mb-1'}>
                                            Select Version
                                        </label>
                                        <select
                                            value={selectedVersionId}
                                            onChange={(e) => setSelectedVersionId(e.target.value)}
                                            disabled={installing}
                                            className={
                                                'w-full px-3 py-2 rounded bg-neutral-900 border border-neutral-600 text-neutral-100 text-sm'
                                            }
                                        >
                                            {versions.map((v) => (
                                                <option key={v.id} value={v.id}>
                                                    {v.version_number}
                                                    {v.game_versions.length > 0
                                                        ? ` — MC ${v.game_versions.join(', ')}`
                                                        : ''}
                                                    {v.loaders.length > 0 ? ` (${v.loaders.join(', ')})` : ''} [
                                                    {v.version_type}]
                                                    {v.has_server_pack ? ' [Server Pack]' : ''}
                                                </option>
                                            ))}
                                        </select>
                                    </div>

                                    {activeVersion?.changelog && (
                                        <div>
                                            <div className={'text-xs font-medium text-neutral-300 mb-1'}>
                                                Changelog
                                            </div>
                                            <div
                                                className={
                                                    'max-h-32 overflow-y-auto p-2.5 rounded bg-neutral-900 border border-neutral-700 text-xs text-neutral-300 whitespace-pre-wrap'
                                                }
                                            >
                                                {activeVersion.changelog}
                                            </div>
                                        </div>
                                    )}

                                    <label
                                        className={
                                            'flex items-start gap-2.5 p-3 rounded bg-neutral-900 border border-neutral-700 cursor-pointer'
                                        }
                                    >
                                        <input
                                            type={'checkbox'}
                                            checked={wipeMods}
                                            disabled={installing}
                                            onChange={(e) => setWipeMods(e.target.checked)}
                                            className={'mt-0.5'}
                                        />
                                        <div className={'text-xs'}>
                                            <div className={'font-medium text-neutral-200'}>
                                                Wipe old mods &amp; configs before installing
                                            </div>
                                            <div className={'text-neutral-400 mt-0.5'}>
                                                Clears <code>mods/</code>, <code>config/</code>,{' '}
                                                <code>defaultconfigs/</code>, <code>kubejs/</code>, and{' '}
                                                <code>scripts/</code>. Keeps your <code>world</code> folders and{' '}
                                                <code>server.properties</code> safe.
                                            </div>
                                        </div>
                                    </label>
                                </>
                            )}

                            {installError && (
                                <div className={'p-2.5 rounded bg-red-900/40 border border-red-700 text-xs text-red-200'}>
                                    {installError}
                                </div>
                            )}

                            <div className={'flex justify-end gap-2 pt-2'}>
                                <button
                                    type={'button'}
                                    disabled={installing}
                                    onClick={() => setSelectedPack(null)}
                                    className={
                                        'px-4 py-2 rounded bg-neutral-700 hover:bg-neutral-600 text-neutral-200 text-xs font-medium'
                                    }
                                >
                                    Cancel
                                </button>
                                <button
                                    type={'button'}
                                    disabled={installing || !selectedVersionId}
                                    onClick={() =>
                                        runInstall(
                                            selectedPack.project_id,
                                            selectedVersionId,
                                            wipeMods,
                                            selectedPack.source || source
                                        )
                                    }
                                    className={
                                        'px-4 py-2 rounded bg-blue-600 hover:bg-blue-500 disabled:opacity-50 text-white text-xs font-semibold'
                                    }
                                >
                                    {installing ? 'Installing Modpack...' : 'Install Modpack'}
                                </button>
                            </div>
                        </div>
                    </div>
                </div>
            )}
        </ServerContentBlock>
    );
};

export default ModpackInstaller;
