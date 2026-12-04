<?php
require __DIR__ . '/inc/bootstrap.php';
require_login();
require_role('operator');

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_check();
    $b = $_POST;
    $accent = trim((string) ($b['accent'] ?? '#e3261c'));
    if (!preg_match('/^#[0-9a-fA-F]{6}$/', $accent)) {
        $accent = '#e3261c';
    }
    setting_set('overlay.pos_x',        (string) max(0, (int) ($b['pos_x'] ?? 24)));
    setting_set('overlay.pos_y',        (string) max(0, (int) ($b['pos_y'] ?? 24)));
    setting_set('overlay.anchor',       ($b['anchor'] ?? 'bottom') === 'top' ? 'top' : 'bottom');
    setting_set('overlay.accent',       $accent);
    setting_set('overlay.show_server',  isset($b['show_server'])  ? '1' : '0');
    setting_set('overlay.show_map',     isset($b['show_map'])     ? '1' : '0');
    setting_set('overlay.show_connect', isset($b['show_connect']) ? '1' : '0');
    setting_set('overlay.show_players', isset($b['show_players']) ? '1' : '0');
    setting_set('overlay.show_stats',   isset($b['show_stats'])   ? '1' : '0');
    setting_set('overlay.show_follow',  isset($b['show_follow'])  ? '1' : '0');
    setting_set('overlay.token',        trim((string) ($b['token'] ?? '')));
    setting_set('overlay.scale',        (string) max(50, min(200, (int) ($b['scale'] ?? 100))));
    setting_set('overlay.opacity',      (string) max(20, min(100, (int) ($b['opacity'] ?? 86))));
    $logo = trim((string) ($b['logo_url'] ?? ''));
    if ($logo !== '' && !preg_match('#^(https?://|/|assets/)#i', $logo)) {
        $logo = '';   // only web URLs; no javascript:/data: tricks in the OBS source
        flash('warn', 'Logo URL must start with http(s):// — ignored.');
    }
    setting_set('overlay.logo_url',     $logo);
    setting_set('overlay.logo_mode',    in_array($b['logo_mode'] ?? '', ['badge', 'text', 'image'], true) ? $b['logo_mode'] : 'badge');
    setting_set('overlay.footer_text',  trim((string) ($b['footer_text'] ?? 'Wolffiles.eu · 24/7 ET broadcast')));
    setting_set('overlay.refresh_sec',  (string) max(3, min(120, (int) ($b['refresh_sec'] ?? 10))));
    setting_set('overlay.cycle',        isset($b['cycle']) ? '1' : '0');
    setting_set('overlay.cycle_every',  (string) max(30, min(3600, (int) ($b['cycle_every'] ?? 300))));
    setting_set('overlay.cycle_show',   (string) max(5, min(120, (int) ($b['cycle_show'] ?? 20))));
    setting_set('overlay.show_motw',    isset($b['show_motw']) ? '1' : '0');
    setting_set('overlay.motw_map',     trim((string) ($b['motw_map'] ?? '')));
    activity('overlay settings updated by ' . actor());
    flash('ok', 'Overlay saved — OBS picks it up on its next refresh.');
    redirect('overlay-settings.php');
}

$oc  = overlay_config();
$tok = overlay_token();
// build the OBS URL from the panel's own host
$scheme = is_https() ? 'https' : 'http';
$dir    = rtrim(dirname($_SERVER['PHP_SELF']), '/');
$overlayUrl = $scheme . '://' . ($_SERVER['HTTP_HOST'] ?? '') . $dir . '/overlay.php'
            . ($tok !== '' ? '?token=' . rawurlencode($tok) : '') . cam_param($tok !== '' ? '&' : '?');

page_head('Overlay');
?>
<div class="card">
  <h2>Overlay settings</h2>
  <p class="dim">The overlay is a browser source in OBS. Set it up once in OBS,
     then tune position, colour and which parts show here — changes apply on the
     next overlay refresh (~10 s), no OBS restart.</p>

  <div class="btnrow" style="margin-bottom:16px">
    <input class="mono" style="flex:1;min-width:0" id="url" readonly value="<?= h($overlayUrl) ?>">
    <button class="sec" type="button" onclick="navigator.clipboard.writeText(document.getElementById('url').value)">Copy URL</button>
    <a class="btn sec" href="<?= h($overlayUrl) ?>" target="_blank" rel="noopener">Open</a>
  </div>

  <form method="post">
    <?= csrf_field() ?>
    <table><tbody>
      <tr><th style="width:200px">Anchor</th><td>
        <label style="margin-right:16px"><input type="radio" name="anchor" value="bottom" <?= $oc['anchor']==='bottom'?'checked':'' ?>> Bottom</label>
        <label><input type="radio" name="anchor" value="top" <?= $oc['anchor']==='top'?'checked':'' ?>> Top</label>
      </td></tr>
      <tr><th>Position X <span class="dim">(px from left)</span></th>
        <td><input class="mono" type="number" name="pos_x" value="<?= (int)$oc['pos_x'] ?>" style="width:120px"></td></tr>
      <tr><th>Position Y <span class="dim">(px from edge)</span></th>
        <td><input class="mono" type="number" name="pos_y" value="<?= (int)$oc['pos_y'] ?>" style="width:120px"></td></tr>
      <tr><th>Accent colour</th>
        <td><input type="color" name="accent" value="<?= h($oc['accent']) ?>" style="width:60px;height:34px;vertical-align:middle;padding:2px">
            <span class="dim mono" style="margin-left:8px"><?= h($oc['accent']) ?></span></td></tr>
      <tr><th>Show</th><td>
        <label style="display:block;margin:4px 0"><input type="checkbox" name="show_server"  <?= $oc['show_server']?'checked':'' ?>> Server name</label>
        <label style="display:block;margin:4px 0"><input type="checkbox" name="show_map"     <?= $oc['show_map']?'checked':'' ?>> Map</label>
        <label style="display:block;margin:4px 0"><input type="checkbox" name="show_players" <?= $oc['show_players']?'checked':'' ?>> Player count</label>
        <label style="display:block;margin:4px 0"><input type="checkbox" name="show_connect" <?= $oc['show_connect']?'checked':'' ?>> /connect address</label>
        <label style="display:block;margin:4px 0"><input type="checkbox" name="show_stats"   <?= $oc['show_stats']?'checked':'' ?>> Online statistics line</label>
        <label style="display:block;margin:4px 0"><input type="checkbox" name="show_follow"  <?= $oc['show_follow']?'checked':'' ?>> Player on air (bar at the top: team flag + name, needs agent v1.13.0)</label>
      </td></tr>
      <tr><th>Size <span class="dim">(%)</span></th>
        <td><input class="mono" type="number" name="scale" min="50" max="200" value="<?= (int)$oc['scale'] ?>" style="width:100px"> <span class="dim">50–200</span></td></tr>
      <tr><th>Background opacity <span class="dim">(%)</span></th>
        <td><input class="mono" type="number" name="opacity" min="20" max="100" value="<?= (int)$oc['opacity'] ?>" style="width:100px"></td></tr>
      <tr><th>Logo</th><td>
        <label style="margin-right:16px"><input type="radio" name="logo_mode" value="badge" <?= $oc['logo_mode']==='badge'?'checked':'' ?>> WolfTV badge</label>
        <label style="margin-right:16px"><input type="radio" name="logo_mode" value="text" <?= $oc['logo_mode']==='text'?'checked':'' ?>> WOLFTV text</label>
        <label><input type="radio" name="logo_mode" value="image" <?= $oc['logo_mode']==='image'?'checked':'' ?>> Custom image</label>
      </td></tr>
      <tr><th>Custom logo URL <span class="dim">(optional)</span></th>
        <td><input class="mono" type="text" name="logo_url" value="<?= h($oc['logo_url']) ?>" style="width:100%;max-width:420px" placeholder="https://…/logo.png">
            <div class="dim" style="font-size:11px;margin-top:3px">Used with “Custom image”. ~34px tall works best.</div></td></tr>
      <tr><th>Footer text</th>
        <td><input class="mono" type="text" name="footer_text" value="<?= h($oc['footer_text']) ?>" style="width:100%;max-width:420px"></td></tr>
      <tr><th>Data refresh <span class="dim">(sec)</span></th>
        <td><input class="mono" type="number" name="refresh_sec" min="3" max="120" value="<?= (int)$oc['refresh_sec'] ?>" style="width:100px"></td></tr>
      <tr><th>Auto show/hide</th><td>
        <label style="display:block;margin:4px 0"><input type="checkbox" name="cycle" <?= $oc['cycle']?'checked':'' ?>> Pulse in and out instead of staying visible</label>
        <div class="dim" style="font-size:12px;margin-top:4px">
          Show for <input class="mono" type="number" name="cycle_show" min="5" max="120" value="<?= (int)$oc['cycle_show'] ?>" style="width:70px"> s,
          every <input class="mono" type="number" name="cycle_every" min="30" max="3600" value="<?= (int)$oc['cycle_every'] ?>" style="width:80px"> s
        </div>
      </td></tr>
      <tr><th>Map of the Week</th><td>
        <label style="display:block;margin:4px 0"><input type="checkbox" name="show_motw" <?= $oc['show_motw']?'checked':'' ?>> Show map-of-the-week widget</label>
        <input class="mono" type="text" name="motw_map" value="<?= h($oc['motw_map']) ?>" style="width:100%;max-width:300px;margin-top:4px" placeholder="map name, e.g. supply">
      </td></tr>
      <tr><th>Access token <span class="dim">(optional)</span></th>
        <td><input class="mono" type="text" name="token" value="<?= h($tok) ?>" style="width:100%;max-width:360px" placeholder="blank = no token">
            <div class="dim" style="font-size:11px;margin-top:3px">If set, the overlay URL must include <span class="mono">?token=…</span> — keeps it from being guessable.</div></td></tr>
    </tbody></table>
    <div class="btnrow" style="margin-top:12px"><button type="submit">Save</button></div>
  </form>
</div>

<div class="card">
  <h2>Live preview</h2>
  <p class="dim">Rendered exactly as OBS sees it, on a checkerboard standing in
     for the transparent background.</p>
  <div style="background:
       repeating-conic-gradient(#2a2f38 0% 25%, #232830 0% 50%) 0/24px 24px;
       border-radius:10px;position:relative;width:640px;max-width:100%;aspect-ratio:16/9;overflow:hidden">
    <iframe src="<?= h($overlayUrl) ?>" style="border:0;position:absolute;top:0;left:0;width:1920px;height:1080px;transform:scale(0.3333);transform-origin:top left" title="overlay preview"></iframe>
  </div>
  <p class="dim" style="font-size:11px;margin-top:6px">Full 1920×1080 frame at 1/3 scale — the bar shows wherever you anchored it.</p>
</div>
<?php
page_foot();