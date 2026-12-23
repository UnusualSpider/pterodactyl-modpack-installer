# Modpack Installer (Blueprint Extension for Pterodactyl)

A custom Pterodactyl **Blueprint** extension that lets you search, install, and update **Modrinth** and **CurseForge** Minecraft modpacks directly from your server panel.

## Features
- **Modrinth & CurseForge support** — switch between Modrinth (no API key required) and CurseForge (powered by the official CurseForge v1 API).
- **Search & filter** modpacks by Minecraft version, mod loader (Fabric, Forge, NeoForge, Quilt), and sort order.
- **Background queued installs** — runs in Pterodactyl's Redis queue worker with a live progress bar so large 250+ mod packs never hit reverse-proxy timeouts.
- **Official CurseForge server packs & `manifest.json` support** — prefers official server packs when bundled, falls back to batch-resolving `manifest.json` mod files, and strictly respects author distribution opt-outs (`allowModDistribution`).
- **Server-safe installs** — automatically skips client-only mods (`env.server === "unsupported"` plus known untagged client-only jars).
- **Safe clean-wipe toggle** — optionally clears `mods/`, `config/`, `defaultconfigs/`, `kubejs/`, `scripts/`, `shaderpacks/`, and `resourcepacks/` while keeping `world*`, `server.properties`, `ops.json`, `whitelist.json`, and `eula.txt` untouched.
- **Installed modpack tracker & one-click updates** — saves `.modpack-installer.json` in the server root and checks Modrinth or CurseForge for newer releases.

## Configure CurseForge API Key
Once you have an API key from the [CurseForge Developer Console](https://console.curseforge.com/):
- **Option 1 (Panel UI):** Go to **Admin → Extensions → Modpack Installer** and save your API key. It is stored in Pterodactyl's database settings and never exposed to browser clients.
- **Option 2 (Environment Variable):** Set `CURSEFORGE_API_KEY` on your `ptero-panel` container in `compose.yaml`.

## Build the `.blueprint` package
```bash
chmod +x build.sh
./build.sh
```
This produces `modpackinstaller.blueprint`.

## Install / Update on your Docker Pterodactyl Panel
1. Copy the package to your server's Blueprint extensions directory:
   ```bash
   scp modpackinstaller.blueprint root@<server-ip>:/opt/stacks/pterodactyl-panel/extensions/
   ```
2. Install it inside your `ptero-panel` container and restart the queue worker:
   ```bash
   docker exec ptero-panel cp /blueprint_extensions/modpackinstaller.blueprint /app/
   docker exec -it ptero-panel blueprint -i modpackinstaller
   docker exec ptero-panel php artisan queue:restart
   ```
3. If Blueprint warns about `target` version mismatch, check your installed Blueprint version with `docker exec ptero-panel blueprint -v` and update `target:` in `conf.yml`, then re-run `./build.sh`.
