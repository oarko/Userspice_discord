<?php
require_once("init.php");
if (in_array($user->data()->id, $master_account)) {
    include "plugin_info.php";
    include __DIR__ . "/migrate.php";   // schema changes are idempotent
    err($plugin_name . ' updated');
}
