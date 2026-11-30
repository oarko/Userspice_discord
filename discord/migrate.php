<?php
// Idempotent schema setup for the Discord plugin. Safe to run repeatedly.
include __DIR__ . "/plugin_info.php";
if (isset($user) && $user->isLoggedIn() && in_array($user->data()->id, $master_account)) {
    require_once __DIR__ . '/classes/UsDiscordSchema.php';
    $usd_errors = UsDiscordSchema::apply(DB::getInstance());
    if ($usd_errors) {
        usError('Discord: schema errors: ' . implode(' | ', $usd_errors));
    }
    logger($user->data()->id, "USPlugins", $plugin_name . ($usd_errors ? " schema errors: " . implode(' | ', $usd_errors) : " schema checked"));
}
