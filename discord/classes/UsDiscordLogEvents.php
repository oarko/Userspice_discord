<?php
/**
 * Log events: turns chosen UserSpice log types (rows written by logger(), e.g. "RateLimit") into Discord events
 * named "log.<type>" (log.ratelimit, log.user-manager, ...).
 *
 * How it works: the plugin's override.php replaces core logger() with an identical copy that queues each new
 * entry in memory. When the request ends, flush() handles the queue: entries of watched types are counted
 * per type, and at most one message per type is sent per throttle window. Entries inside the window are
 * counted and reported (${count}, ${ips}) with the next message. Nothing needs cron.
 *
 * The Discord request is made after the page has been sent to the browser where PHP-FPM / LiteSpeed allow
 * it (fastcgi_finish_request), so a blocked login doesn't wait for Discord.
 */
class UsDiscordLogEvents
{
    public const DEFAULT_THROTTLE = 15;      // minutes
    public const MAX_IPS = 20;
    /** Fingerprint of core logger() (users/helpers/us_helpers.php, UserSpice 6.1.7) that override.php copies. */
    public const CORE_LOGGER_SHA = 'deb8e737297071c8551b7c0c277f6f50271cc9b926df802f43fcd19dcc9c2a60';

    /** Variables every log event has (for the variable picker). */
    public const VARIABLES = [
        'logtype' => 'Log type', 'note' => 'Log note', 'date' => 'Date of the latest entry', 'log_id' => 'Log entry id',
        'user_id' => 'User id (0 = not logged in)', 'username' => 'Username', 'user.fname' => 'First name', 'user.lname' => 'Last name',
        'ip' => 'IP address', 'metadata' => 'Metadata (if any)',
        'count' => 'Entries this message covers', 'more' => 'Entries besides the latest one', 'first_at' => 'Date of the first entry',
        'ips' => 'IP addresses seen (comma separated)', 'throttle_minutes' => 'Throttle window (minutes)',
        'delayed' => 'true when sent after the window, for entries counted while throttled',
    ];

    private static $config = null;

    /* ============================================================== CONFIG */

    /** @return array ['enabled' => bool, 'types' => [log type, ...], 'throttle' => minutes (0 = every entry)] */
    public static function config(bool $fresh = false): array
    {
        if ($fresh || self::$config === null) {
            $r = DB::getInstance()->query("SELECT log_events FROM plg_discord_settings WHERE id = 1")->first();
            $c = json_decode((string)($r->log_events ?? ''), true);
            $c = is_array($c) ? $c : [];
            self::$config = [
                'enabled' => !empty($c['enabled']),
                'types' => array_values(array_filter(array_map('strval', (array)($c['types'] ?? [])), fn($t) => self::eventName($t) !== null)),
                'throttle' => isset($c['throttle']) ? max(0, min(1440, (int)$c['throttle'])) : self::DEFAULT_THROTTLE,
            ];
        }
        return self::$config;
    }

    /**
     * Saves the settings and makes sure every watched type has its event (log.<type>, with the variable list).
     * @param array $c ['enabled' => bool, 'types' => [log types], 'throttle' => 0-1440 minutes]
     */
    public static function saveConfig(array $c): array
    {
        $types = [];
        foreach ((array)($c['types'] ?? []) as $t) {
            $t = trim((string)$t);
            if ($t === '' || strlen($t) > 100) continue;
            if (strcasecmp($t, 'Discord') === 0) throw new InvalidArgumentException("The plugin's own log type (Discord) can't be watched: a failed send would log again and loop.");
            if (self::eventName($t) === null) throw new InvalidArgumentException("'{$t}' can't be used as a log type.");
            $types[strtolower($t)] = $t;   // one per spelling (Login / login share an event)
        }
        $cfg = ['enabled' => !empty($c['enabled']), 'types' => array_values($types),
                'throttle' => max(0, min(1440, (int)($c['throttle'] ?? self::DEFAULT_THROTTLE)))];
        $db = DB::getInstance();
        $db->update('plg_discord_settings', 1, ['log_events' => json_encode($cfg, JSON_UNESCAPED_UNICODE)]);
        if ($db->error()) throw new RuntimeException('Could not save: ' . $db->errorString());
        self::$config = null;
        foreach ($cfg['types'] as $t) {
            UsDiscord::defineEvent(self::eventName($t), [
                'description' => "UserSpice log entries of type \"{$t}\"",
                'variables' => self::VARIABLES,
            ]);
        }
        // Forget the counters of types that are no longer watched.
        $keys = array_map([self::class, 'eventName'], $cfg['types']);
        if ($keys) $db->query("DELETE FROM plg_discord_log_state WHERE logtype NOT IN (" . implode(',', array_fill(0, count($keys), '?')) . ")", $keys);
        else $db->query("DELETE FROM plg_discord_log_state");
        return self::config(true);
    }

    /** Event name of a log type: "RateLimit" → "log.ratelimit", "OAuth Client Error" → "log.oauth-client-error". */
    public static function eventName(string $type): ?string
    {
        $slug = trim(preg_replace('/[^a-z0-9]+/', '-', strtolower($type)), '-');
        return $slug === '' ? null : substr('log.' . $slug, 0, 100);
    }

    /**
     * Whether the logger() override is in effect.
     * @return array ['active' => bool, 'logger_file' => path relative to the site root, 'core_changed' => ?bool, 'message' => string]
     */
    public static function status(): array
    {
        global $abs_us_root, $us_url_root;
        $root = rtrim((string)$abs_us_root . (string)$us_url_root, '/') . '/';
        $rel = fn(?string $f) => $f && strpos($f, $root) === 0 ? substr($f, strlen($root)) : (string)$f;
        $file = null;
        if (function_exists('logger')) {
            try { $file = (new ReflectionFunction('logger'))->getFileName() ?: null; } catch (\Throwable $e) { $file = null; }
        }
        $active = defined('USD_LOGGER_OVERRIDE') && $file !== null && realpath($file) === realpath(USD_LOGGER_OVERRIDE);
        $core = @file_get_contents($root . 'users/helpers/us_helpers.php');
        $changed = null;
        if (is_string($core) && preg_match('/function logger\(.*?return \$lastId;\s*\}/s', $core, $m)) {
            $changed = hash('sha256', preg_replace('/\s+/', ' ', $m[0])) !== self::CORE_LOGGER_SHA;
        }
        if (!$active) {
            $msg = $file ? 'Inactive: logger() is defined in ' . $rel($file) . ', so the plugin can\'t add to it. Remove that definition, or call '
                . 'usd_log_event_capture($fields, $lastId) at the end of it (see DOCS.md).' : 'Inactive: logger() is not defined yet.';
        } else {
            $msg = 'Active: logger() comes from ' . $rel($file) . '.';
        }
        if ($changed) $msg .= ' Warning: core logger() in users/helpers/us_helpers.php has changed since this plugin copied it; update the plugin (or compare the two functions) so logging keeps working as UserSpice intends.';
        return ['active' => $active, 'logger_file' => $rel($file), 'core_changed' => $changed, 'message' => $msg];
    }

    /** Log types seen in the latest 20,000 log rows: [['type', 'count', 'last']], most frequent first. */
    public static function knownTypes(): array
    {
        $rows = DB::getInstance()->query("SELECT logtype, COUNT(*) AS n, MAX(logdate) AS last
                                            FROM (SELECT logtype, logdate FROM logs ORDER BY id DESC LIMIT 20000) t
                                           GROUP BY logtype ORDER BY n DESC LIMIT 300")->results();
        $out = [];
        foreach ($rows as $r) {
            $t = (string)$r->logtype;
            if ($t === '' || strcasecmp($t, 'Discord') === 0 || self::eventName($t) === null) continue;
            $out[] = ['type' => $t, 'count' => (int)$r->n, 'last' => $r->last];
        }
        return $out;
    }

    /** Pending (throttled) counts per event name. */
    public static function pending(): array
    {
        $out = [];
        foreach (DB::getInstance()->query("SELECT logtype, pending, last_sent_at FROM plg_discord_log_state")->results() as $r) {
            $out[$r->logtype] = ['pending' => (int)$r->pending, 'last_sent_at' => $r->last_sent_at];
        }
        return $out;
    }

    /* ============================================================== RUNTIME */

    /** Called once when a request that wrote log entries ends (see override.php). */
    public static function flush(): void
    {
        $queue = $GLOBALS['usd_log_events_queue'] ?? [];
        $GLOBALS['usd_log_events_queue'] = [];
        if (!$queue) return;
        $GLOBALS['usd_log_events_flushing'] = true;
        try {
            $db = DB::getInstance();
            if (!UsDiscordSchema::isCurrent($db)) return;
            $cfg = self::config(true);
            if (!$cfg['enabled'] || !$cfg['types']) return;
            $watched = [];
            foreach ($cfg['types'] as $t) $watched[strtolower($t)] = self::eventName($t);

            $send = [];
            foreach ($queue as $e) {
                $ev = $watched[strtolower((string)($e['logtype'] ?? ''))] ?? null;
                if ($ev === null) continue;
                $d = self::record($ev, $e, $cfg['throttle']);
                if ($d !== null) $send[] = [$ev, $d];
            }
            // Counts left over from earlier windows, whose type hasn't logged again since.
            foreach (self::due(array_values($watched), $cfg['throttle']) as $s) $send[] = $s;
            if (!$send) return;

            self::finishResponse();
            foreach ($send as [$ev, $data]) {
                UsDiscord::trigger($ev, $data, ['user_id' => $data['user_id'] ?: null]);
            }
        } finally {
            $GLOBALS['usd_log_events_flushing'] = false;
        }
    }

    /** Counts one entry. Returns the event data when a message is due now, else null. */
    private static function record(string $key, array $e, int $throttle): ?array
    {
        $db = DB::getInstance();
        $entry = [
            'log_id' => (int)($e['id'] ?? 0), 'logtype' => (string)$e['logtype'], 'note' => (string)($e['lognote'] ?? ''),
            'date' => (string)$e['logdate'], 'user_id' => (int)$e['user_id'], 'ip' => (string)($e['ip'] ?? ''),
            'metadata' => (string)($e['metadata'] ?? ''),
        ];
        $db->beginTransaction();
        try {
            $db->query("INSERT IGNORE INTO plg_discord_log_state (logtype, pending) VALUES (?, 0)", [$key]);
            $s = $db->query("SELECT * FROM plg_discord_log_state WHERE logtype = ? FOR UPDATE", [$key])->first(true);
            $pending = (int)$s['pending'] + 1;
            $first = $s['first_at'] ?: $entry['date'];
            $ips = self::addIp(json_decode((string)$s['ips'], true) ?: [], $entry['ip']);
            $due = $throttle === 0 || !$s['last_sent_at'] || strtotime((string)$s['last_sent_at']) <= time() - $throttle * 60;
            if ($due) {
                $db->query("UPDATE plg_discord_log_state SET pending = 0, first_at = NULL, ips = NULL, last_entry = NULL, last_sent_at = ? WHERE logtype = ?",
                    [date('Y-m-d H:i:s'), $key]);
            } else {
                $db->query("UPDATE plg_discord_log_state SET pending = ?, first_at = ?, ips = ?, last_entry = ? WHERE logtype = ?",
                    [$pending, $first, json_encode($ips), json_encode($entry, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PARTIAL_OUTPUT_ON_ERROR), $key]);
            }
            $db->commit();
        } catch (\Throwable $ex) {
            if ($db->inTransaction()) $db->rollBack();
            return null;
        }
        return $due ? self::data($entry, $pending, $first, $ips, $throttle, false) : null;
    }

    /** Claims counters whose window has ended (entries counted while throttled) and returns them as [[event, data]]. */
    private static function due(array $keys, int $throttle): array
    {
        if (!$keys) return [];
        $db = DB::getInstance();
        $cut = date('Y-m-d H:i:s', time() - $throttle * 60);
        $in = implode(',', array_fill(0, count($keys), '?'));
        $rows = $db->query("SELECT logtype FROM plg_discord_log_state WHERE pending > 0 AND (last_sent_at IS NULL OR last_sent_at <= ?) AND logtype IN ($in)",
            array_merge([$cut], $keys))->results();
        $out = [];
        foreach ($rows as $r) {
            $db->beginTransaction();
            try {
                $s = $db->query("SELECT * FROM plg_discord_log_state WHERE logtype = ? FOR UPDATE", [$r->logtype])->first(true);
                $ok = $s && (int)$s['pending'] > 0 && (!$s['last_sent_at'] || (string)$s['last_sent_at'] <= $cut);
                if ($ok) {
                    $db->query("UPDATE plg_discord_log_state SET pending = 0, first_at = NULL, ips = NULL, last_entry = NULL, last_sent_at = ? WHERE logtype = ?",
                        [date('Y-m-d H:i:s'), $r->logtype]);
                }
                $db->commit();
            } catch (\Throwable $ex) {
                if ($db->inTransaction()) $db->rollBack();
                continue;
            }
            $entry = $ok ? json_decode((string)$s['last_entry'], true) : null;
            if (is_array($entry)) {
                $out[] = [$r->logtype, self::data($entry, (int)$s['pending'], (string)$s['first_at'], json_decode((string)$s['ips'], true) ?: [], $throttle, true)];
            }
        }
        return $out;
    }

    private static function data(array $entry, int $count, string $first, array $ips, int $throttle, bool $delayed): array
    {
        $u = $entry['user_id'] > 0
            ? DB::getInstance()->query("SELECT username, fname, lname FROM users WHERE id = ?", [$entry['user_id']])->first(true)
            : null;
        $meta = json_decode($entry['metadata'], true);
        return [
            'logtype' => $entry['logtype'], 'note' => $entry['note'], 'date' => $entry['date'], 'log_id' => $entry['log_id'],
            'user_id' => $entry['user_id'], 'username' => (string)($u['username'] ?? ''),
            'user' => ['fname' => (string)($u['fname'] ?? ''), 'lname' => (string)($u['lname'] ?? '')],
            'ip' => $entry['ip'], 'metadata' => is_array($meta) ? $meta : $entry['metadata'],
            'count' => $count, 'more' => max(0, $count - 1), 'first_at' => $first,
            'ips' => implode(', ', $ips), 'ip_list' => $ips, 'throttle_minutes' => $throttle, 'delayed' => $delayed,
        ];
    }

    private static function addIp(array $ips, string $ip): array
    {
        if ($ip !== '' && !in_array($ip, $ips, true) && count($ips) < self::MAX_IPS) $ips[] = $ip;
        return $ips;
    }

    /** Sends the page to the browser now, where the server allows it, so Discord's response time isn't the visitor's. */
    private static function finishResponse(): void
    {
        static $done = false;
        if ($done || PHP_SAPI === 'cli') return;
        $done = true;
        ignore_user_abort(true);
        if (session_status() === PHP_SESSION_ACTIVE) session_write_close();   // don't hold the session lock while sending
        if (function_exists('fastcgi_finish_request')) fastcgi_finish_request();
        elseif (function_exists('litespeed_finish_request')) litespeed_finish_request();
    }
}
