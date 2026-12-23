<div class="row">
  <div class="col-xs-12">
    <div class="box box-primary">
      <div class="box-header with-border">
        <h3 class="box-title">Modpack Installer (Modrinth)</h3>
      </div>
      <div class="box-body">
        <p>
          <strong>Modpack Installer</strong> adds a <strong>Modpacks</strong> tab to every server's navigation bar,
          allowing users with file permissions to browse, install, and update Modrinth <code>.mrpack</code> modpacks directly.
        </p>
        <ul>
          <li><strong>No API key required</strong> &mdash; powered by the public Modrinth v2 API.</li>
          <li><strong>Server-safe installs</strong> &mdash; automatically skips client-only mods (<code>env.server === "unsupported"</code>).</li>
          <li><strong>Safe clean-wipe option</strong> &mdash; optionally clears old <code>mods/</code>, <code>config/</code>, <code>defaultconfigs/</code>, <code>kubejs/</code>, and <code>scripts/</code> while preserving <code>world*</code>, <code>server.properties</code>, <code>ops.json</code>, <code>whitelist.json</code>, and <code>eula.txt</code>.</li>
          <li><strong>Update tracking</strong> &mdash; stores metadata in <code>.modpack-installer.json</code> inside each server root to detect newer compatible releases.</li>
        </ul>
      </div>
    </div>
  </div>
</div>
