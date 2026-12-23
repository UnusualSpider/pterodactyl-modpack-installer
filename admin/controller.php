<?php

namespace Pterodactyl\Http\Controllers\Admin\Extensions\modpackinstaller;

use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\Factory as ViewFactory;
use Illuminate\View\View;
use Pterodactyl\Contracts\Repository\SettingsRepositoryInterface;
use Pterodactyl\Http\Controllers\Controller;
use Pterodactyl\BlueprintFramework\Extensions\modpackinstaller\CurseForgeService;

class modpackinstallerExtensionController extends Controller
{
    public function __construct(
        private ViewFactory $view,
        private SettingsRepositoryInterface $settings
    ) {
    }

    public function index(): View
    {
        $dbKey = trim((string) $this->settings->get(CurseForgeService::SETTING_KEY, ''));
        $envKey = trim((string) env('CURSEFORGE_API_KEY', ''));
        $activeKey = $dbKey !== '' ? $dbKey : $envKey;

        $maskedKey = '';
        if ($activeKey !== '') {
            $len = strlen($activeKey);
            $maskedKey = $len > 10
                ? substr($activeKey, 0, 6) . str_repeat('•', min(24, $len - 10)) . substr($activeKey, -4)
                : str_repeat('•', $len);
        }

        return $this->view->make('admin.extensions.modpackinstaller.index', [
            'curseforge_configured' => $activeKey !== '',
            'curseforge_masked_key' => $maskedKey,
            'curseforge_from_env' => $dbKey === '' && $envKey !== '',
        ]);
    }

    public function update(Request $request): RedirectResponse
    {
        $validated = $request->validate([
            'curseforge_api_key' => 'nullable|string|max:255',
            'clear_curseforge_api_key' => 'sometimes|boolean',
        ]);

        if (!empty($validated['clear_curseforge_api_key'])) {
            $this->settings->forget(CurseForgeService::SETTING_KEY);

            return redirect()->back()->with('success', 'CurseForge API key cleared.');
        }

        $key = trim((string) ($validated['curseforge_api_key'] ?? ''));
        if ($key !== '') {
            $this->settings->set(CurseForgeService::SETTING_KEY, $key);

            return redirect()->back()->with('success', 'CurseForge API key saved.');
        }

        return redirect()->back()->with('success', 'No changes made.');
    }
}
