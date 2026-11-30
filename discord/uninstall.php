<?php
// Removes the plugin registration only. The plg_discord_* tables (events, rules, delivery log, files)
// are KEPT so a reinstall loses nothing. Drop them manually if you really want them gone.
require_once("init.php");
if (in_array($user->data()->id, $master_account)) {
    $db = DB::getInstance();
    include "plugin_info.php";
    $db->query("DELETE FROM us_plugins WHERE plugin = ?", [$plugin_name]);
    err($plugin_name . ($db->error() ? ' was not uninstalled' : ' uninstalled (plg_discord_* tables kept)'));
    logger($user->data()->id, "USPlugins", $plugin_name . " uninstalled; tables kept");
}
