# Modpack Installer (Blueprint Extension for Pterodactyl)

A custom Pterodactyl **Blueprint** extension that lets you search, install, and update **Modrinth** `.mrpack` Minecraft modpacks directly from your server panel — with no API key required.

## Features
- **Search & filter** Modrinth modpacks by Minecraft version, mod loader (Fabric, Forge, NeoForge, Quilt), and sort order.
- **Version picker** with changelog preview and one-click install directly onto your Wings server.
- **Server-safe installs** — automatically skips client-only mods (`env.server === "unsupported"`).
- **Safe clean-wipe toggle** — optionally clears `mods/`, `config/`, `defaultconfigs/`, `kubejs/`, `scripts/`, `shaderpacks/`, and `resourcepacks/` while keeping `world*`, `server.properties`, `ops.json`, `whitelist.json`, and `eula.txt` untouched.
- **Installed modpack tracker & one-click updates** — saves `.modpack-installer.json` in the server root and checks Modrinth for newer compatible releases.

## Build the `.blueprint` package
```bash
chmod +x build.sh
./build.sh
```
This produces `modpackinstaller.blueprint`.

## Install on your Docker Pterodactyl Panel
1. Copy the package to your server's Blueprint extensions directory:
   ```bash
   scp modpackinstaller.blueprint root@<server-ip>:/opt/stacks/pterodactyl-panel/extensions/
   ```
2. Install it inside your `ptero-panel` container:
   ```bash
   docker exec -it ptero-panel blueprint -i modpackinstaller
   ```
   *(If `blueprint` looks in `/app` instead of `/blueprint_extensions`, run `docker exec ptero-panel cp /blueprint_extensions/modpackinstaller.blueprint /app/` first.)*

3. If Blueprint warns about `target` version mismatch, check your installed Blueprint version with `docker exec ptero-panel blueprint -v` and update `target:` in `conf.yml`, then re-run `./build.sh`.
