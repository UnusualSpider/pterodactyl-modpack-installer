@if(session('success'))
  <div class="alert alert-success">
    {{ session('success') }}
  </div>
@endif

<div class="row">
  <div class="col-md-7 col-xs-12">
    <div class="box box-primary">
      <div class="box-header with-border">
        <h3 class="box-title">CurseForge API Configuration</h3>
        <div class="box-tools pull-right">
          @if(!empty($curseforge_configured))
            <span class="label label-success">Configured</span>
          @else
            <span class="label label-warning">Not Configured</span>
          @endif
        </div>
      </div>
      <form method="POST" action="{{ url()->current() }}">
        @csrf
        @method('PATCH')
        <div class="box-body">
          <p class="text-muted">
            Enter your CurseForge 3rd-party API key (<code>$2a$10$...</code>) from the
            <a href="https://console.curseforge.com/" target="_blank" rel="noopener noreferrer">CurseForge Developer Console</a>
            to enable searching and installing CurseForge modpacks alongside Modrinth.
          </p>

          @if(!empty($curseforge_configured))
            <div class="form-group">
              <label>Active Key</label>
              <p class="form-control-static">
                <code>{{ $curseforge_masked_key }}</code>
                @if(!empty($curseforge_from_env))
                  <span class="label label-info" style="margin-left: 6px;">From CURSEFORGE_API_KEY env</span>
                @endif
              </p>
            </div>
          @endif

          <div class="form-group">
            <label for="curseforge_api_key">New CurseForge API Key</label>
            <input
              type="password"
              id="curseforge_api_key"
              name="curseforge_api_key"
              class="form-control"
              autocomplete="off"
              placeholder="Paste your CurseForge API key here..."
            />
            <p class="help-block">
              Stored securely in Pterodactyl's database settings and never exposed to browser clients.
              You can alternatively set <code>CURSEFORGE_API_KEY</code> in your panel container environment.
            </p>
          </div>
        </div>
        <div class="box-footer">
          <button type="submit" class="btn btn-primary btn-sm">Save API Key</button>
          @if(!empty($curseforge_configured) && empty($curseforge_from_env))
            <button
              type="submit"
              name="clear_curseforge_api_key"
              value="1"
              class="btn btn-danger btn-sm pull-right"
              onclick="return confirm('Remove the saved CurseForge API key?');"
            >
              Clear Saved Key
            </button>
          @endif
        </div>
      </form>
    </div>
  </div>

  <div class="col-md-5 col-xs-12">
    <div class="box box-default">
      <div class="box-header with-border">
        <h3 class="box-title">About Modpack Installer</h3>
      </div>
      <div class="box-body">
        <p>
          <strong>Modpack Installer</strong> adds a <strong>Modpacks</strong> tab to every server's navigation bar,
          allowing users with file permissions to browse, install, and update <strong>Modrinth</strong> and
          <strong>CurseForge</strong> modpacks directly.
        </p>
        <ul>
          <li><strong>Modrinth</strong> &mdash; enabled out of the box with no API key required.</li>
          <li><strong>CurseForge</strong> &mdash; supports official server packs and <code>manifest.json</code> packs; strictly respects author distribution opt-outs (<code>allowModDistribution</code>).</li>
          <li><strong>Server-safe installs</strong> &mdash; automatically skips client-only mods.</li>
          <li><strong>Safe clean-wipe option</strong> &mdash; optionally clears old <code>mods/</code>, <code>config/</code>, <code>defaultconfigs/</code>, <code>kubejs/</code>, and <code>scripts/</code> while preserving <code>world*</code>, <code>server.properties</code>, <code>ops.json</code>, <code>whitelist.json</code>, and <code>eula.txt</code>.</li>
          <li><strong>Update tracking</strong> &mdash; stores metadata in <code>.modpack-installer.json</code> inside each server root.</li>
        </ul>
      </div>
    </div>
  </div>
</div>
