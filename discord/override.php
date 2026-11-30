<?php
/**
 * Discord plugin: core function overrides. UserSpice includes an active plugin's override.php from
 * users/helpers/helpers.php BEFORE it loads users/helpers/us_helpers.php, whose functions are wrapped in
 * function_exists(), so a function defined here replaces the core one.
 *
 * logger() is an exact copy of the core function in users/helpers/us_helpers.php (UserSpice 6.1.7) plus ONE
 * added line that hands the new log entry to the plugin's log events (Settings → Log events). It only queues
 * the entry in memory; the database work and any Discord message happen when the request ends
 * (UsDiscordLogEvents::flush()), so logging never gets slower or fails because of Discord.
 *
 * If something else defines logger() first (usersc/includes/custom_functions.php, or a plugin listed earlier),
 * this file steps aside and log events stay inactive; the Settings tab says so. If a UserSpice update changes
 * core logger(), the Settings tab warns that this copy is out of date.
 */
if (!function_exists('logger')) {
  function logger($user_id = "", $logtype = "", $lognote = "", $metadata = null)
  {
    global $db, $user;

    if (!isset($user_id) || $user_id == "") {
      if (isset($user) && $user->isLoggedIn()) {
        $user_id = $user->data()->id;
      } else {
        $user_id = 0;
      }
    }
    if (is_array($lognote) || is_object($lognote)) {
      $lognote = json_encode($lognote);
    }
    if (is_array($metadata) || is_object($metadata)) {
      $metadata = json_encode($metadata);
    }

    $fields = [
      'user_id' => $user_id,
      'logdate' => date('Y-m-d H:i:s'),
      'logtype' => $logtype,
      'lognote' => $lognote,
      'ip' => ipCheck(),
      'metadata' => $metadata,
    ];

    if (cloakFrom() > 0) {
      $fields['cloak_from'] = cloakFrom();
    }

    $db->insert('logs', $fields);
    $lastId = $db->lastId();

    usd_log_event_capture($fields, $lastId);   // Discord plugin: the only line that differs from core

    return $lastId;
  }
  define('USD_LOGGER_OVERRIDE', __FILE__);
}

if (!function_exists('usd_log_event_capture')) {
  /** Queues a log entry for UsDiscordLogEvents::flush() at the end of the request. Never throws. */
  function usd_log_event_capture(array $fields, $logId): void
  {
    static $registered = false;
    if (!empty($GLOBALS['usd_log_events_flushing'])) return;           // entries the flush itself writes
    if ((string)($fields['logtype'] ?? '') === 'Discord') return;     // the plugin's own entries: never loop
    if (count($GLOBALS['usd_log_events_queue'] ?? []) >= 200) return; // a runaway loop can't eat memory
    $GLOBALS['usd_log_events_queue'][] = $fields + ['id' => (int)$logId];
    if (!$registered) {
      $registered = true;
      // Registered from inside a shutdown function, so it runs after every other shutdown function.
      register_shutdown_function(function () {
        register_shutdown_function(function () {
          if (class_exists('UsDiscordLogEvents')) {
            try { UsDiscordLogEvents::flush(); } catch (\Throwable $e) { /* never break the page */ }
          }
        });
      });
    }
  }
}
