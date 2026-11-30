<?php
require_once("init.php");
if (in_array($user->data()->id, $master_account)) {
    $db = DB::getInstance();
    include "plugin_info.php";
    $check = $db->query("SELECT id FROM us_plugins WHERE plugin = ?", [$plugin_name])->first();
    if ($check) {
        $db->update('us_plugins', $check->id, ['status' => 'active']);
        err($plugin_name . ($db->error() ? ' was not activated' : ' activated'));
        logger($user->data()->id, "USPlugins", $plugin_name . ($db->error() ? " failed to activate: " . $db->errorString() : " activated"));
        include __DIR__ . "/migrate.php";   // idempotent; picks up schema added in newer plugin versions
    } else {
        err($plugin_name . ' is not installed yet.');
    }
}
