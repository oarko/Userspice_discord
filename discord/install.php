<?php
require_once("init.php");
if (in_array($user->data()->id, $master_account)) {
    $db = DB::getInstance();
    include "plugin_info.php";
    if ($db->query("SELECT id FROM us_plugins WHERE plugin = ?", [$plugin_name])->count() === 0) {
        $db->insert('us_plugins', ['plugin' => $plugin_name, 'status' => 'installed']);
        if ($db->error()) {
            err($plugin_name . ' was not installed. Error: ' . $db->errorString());
            logger($user->data()->id, "USPlugins", "Failed to insert plugin record. Error: " . $db->errorString());
            return;
        }
        err($plugin_name . ' installed');
        logger($user->data()->id, "USPlugins", $plugin_name . " installed");
    }
    include __DIR__ . "/migrate.php";
}
