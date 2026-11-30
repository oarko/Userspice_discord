<?php
// Included by users/admin.php (view=plugins_config), which has already checked access to the plugin
// manager. Never a page of its own.
if (!isset($user, $master_account) || !is_object($user)) { http_response_code(404); exit; }
if (!UsDiscord::isAdmin()) Redirect::to($us_url_root . 'users/admin.php');
include "plugin_info.php";
pluginActive($plugin_name);

// Plugin files updated without re-activating: bring the schema up to date (idempotent).
if (!UsDiscordSchema::isCurrent($db)) {
    $usd_errors = UsDiscordSchema::apply($db);
    if ($usd_errors) usError('Discord: schema errors: ' . implode(' | ', $usd_errors));
}
require_once __DIR__ . '/includes/markdown.php';
?>
<div class="container-fluid py-3">
  <div class="d-flex align-items-center gap-3 mb-3">
    <img src="<?= safeReturn($us_url_root) ?>usersc/plugins/discord/logo.png" alt="" width="40" height="40">
    <div>
      <h2 class="h4 mb-0">Discord</h2>
      <div class="text-muted small">Events from <code>usDiscord('event-name', $data)</code> → rules → Discord channels.</div>
    </div>
  </div>

  <?= UsDiscord::panel('admin') ?>

  <?php
  // The admin panel shows the docs on its own tabs: the setup section on Settings, the rest on Documentation.
  // Rendered here (server side, escaped by usd_markdown) and picked up by discord.js from these templates.
  $usd_md = (string)@file_get_contents(__DIR__ . '/DOCS.md');
  $usd_setup = '';
  if (preg_match('/^## 1\. Setup.*?(?=^---\s*$)/ms', $usd_md, $usd_m)) {
      $usd_setup = preg_replace('/^## .*\R/', '', $usd_m[0]);
      $usd_md = str_replace($usd_m[0], "## 1. Setup (admin)\n\nThe setup steps are on the **Settings** tab.\n\n", $usd_md);
  }
  ?>
  <template id="usd-setup-tpl"><?= usd_markdown($usd_setup) ?></template>
  <template id="usd-docs-tpl"><?= usd_markdown($usd_md) ?></template>
</div>
