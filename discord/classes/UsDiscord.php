<?php
/**
 * UsDiscord — public API of the Discord plugin. Every public method is documented in DOCS.md.
 *
 *   usDiscord('github-pull', $payload);                     // fire an event (shortcut for UsDiscord::trigger)
 *   UsDiscord::defineEvent('github-pull', [...]);           // developer: declare an event + its variables
 *   UsDiscord::defineRule('github-pull', 'opened', [...]);  // developer: prebuild a rule
 *   echo UsDiscord::panel('events', [...]);                 // developer: let a user edit (a subset of) events
 *   echo UsDiscord::panel('logs', [...]);                   // developer: let a user view the delivery log
 *   UsDiscord::defineFile('logo', __DIR__ . '/logo.png');   // developer: put a file in the library ("file:logo")
 *   echo UsDiscord::panel('files', [...]);                  // developer: let a user manage the file library
 *
 * Authorization is the calling application's job: the plugin never decides who may edit what. A panel only
 * allows what the developer passed in its options when rendering it, enforced server-side (see panel()).
 */
class UsDiscord
{
    public const NAME_PATTERN = '/^[a-z0-9][a-z0-9._\-]{0,99}$/';
    public const SEND_ATTEMPTS = 3;
    public const RETRY_DELAY_SECONDS = 1;
    public const MAX_RATE_LIMIT_WAIT = 5;   // seconds; a longer 429 wait fails the message (use Retry later)
    public const MAX_SAMPLE_BYTES = 65535;
    public const MAX_TOTAL_UPLOAD = 26214400; // 25 MB per message request
    public const CACHE_TTL = 300;
    public const DM_PATTERN = '/^(\d{5,20}|.*\$\{[^}]+\}.*)$/s';   // a user id, or a template that renders to one
    /** Bot permissions for the invite link: View Channel, Send Messages, Embed Links, Attach Files,
     *  Read Message History, Use External Emojis, Send Polls. */
    public const INVITE_PERMISSIONS = '562949953801216';

    private static ?object $settingsRow = null;

    /* ============================================================== TRIGGER */

    /**
     * Fires an event. Never throws: problems are returned and logged, so a Discord outage never breaks
     * the page that called it.
     *
     * @param array $options ['files' => [ 'logo' (library key), ['key' => 'logo'], '/abs/path', ['path' => .., 'name' => ..],
     *                                     ['name' => .., 'data' => bytes, 'mime' => ..] ],
     *                        'user_id' => int (logged as the trigger; default: current user)]
     * @return array ['ok' => bool, 'status' => sent|partial|failed|no_match|no_rules|unconfigured|disabled|invalid|not_ready,
     *                'messages' => [['id', 'rule_id', 'status', 'error']], 'error' => ?string]
     */
    public static function trigger(string $event, array $data = [], array $options = []): array
    {
        try {
            return self::doTrigger($event, $data, $options);
        } catch (\Throwable $e) {
            self::audit('trigger_exception', 'Discord: usDiscord(' . UsDiscordTemplate::truncate($event, 100) . ') failed: ' . $e->getMessage(), 'error');
            return ['ok' => false, 'status' => 'failed', 'messages' => [], 'error' => 'Internal error: ' . $e->getMessage()];
        }
    }

    private static function doTrigger(string $event, array $data, array $options): array
    {
        $res = fn(string $status, bool $ok = false, array $messages = [], ?string $error = null)
            => ['ok' => $ok, 'status' => $status, 'messages' => $messages, 'error' => $error];
        $db = DB::getInstance();
        if (!UsDiscordSchema::isCurrent($db)) return $res('not_ready', false, [], 'The Discord plugin tables are missing; activate the plugin.');
        $name = self::normalizeName($event);
        if ($name === null) return $res('invalid', false, [], 'Invalid event name.');

        self::maybePurge();
        $now = date('Y-m-d H:i:s');
        $set = self::settingsRow();
        $sample = (int)$set->store_samples === 1 ? self::encodeSample($data) : null;

        $ev = $db->query("SELECT id, status FROM plg_discord_events WHERE name = ?", [$name])->first();
        if (!$ev) {
            $db->insert('plg_discord_events', ['name' => $name, 'status' => 'discovered', 'sample' => $sample,
                'trigger_count' => 1, 'last_triggered_at' => $now, 'created_at' => $now, 'updated_at' => $now]);
            if (!$db->error()) self::audit('event_discovered', "Discord: new unconfigured event '{$name}'", 'notice');
            return $res('unconfigured', false, [], "Event '{$name}' is not configured yet.");
        }
        $upd = "UPDATE plg_discord_events SET trigger_count = trigger_count + 1, last_triggered_at = ?";
        $params = [$now];
        if ($sample !== null) { $upd .= ", sample = ?"; $params[] = $sample; }
        $params[] = (int)$ev->id;
        $db->query($upd . " WHERE id = ?", $params);

        if ($ev->status !== 'active') return $res($ev->status === 'discovered' ? 'unconfigured' : 'disabled');

        $rules = $db->query("SELECT * FROM plg_discord_rules WHERE event_id = ? AND enabled = 1 ORDER BY sort, id", [(int)$ev->id])->results(true);
        if (!$rules) return $res('no_rules');

        $vars = UsDiscordTemplate::withBuiltins($data, $name);
        $uid = isset($options['user_id']) ? (int)$options['user_id'] : self::currentUserId();
        $callFiles = null;   // stored lazily, only when a rule matches
        $messages = [];
        foreach ($rules as $rule) {
            $filters = json_decode((string)$rule['filters'], true) ?: [];
            if (!UsDiscordTemplate::passes($filters, $vars)) continue;
            if ($callFiles === null) {
                try {
                    $callFiles = self::storeCallFiles((array)($options['files'] ?? []));
                } catch (\Throwable $e) {
                    $callFiles = [];
                    $messages[] = self::logFailure((int)$ev->id, $name, $rule, $uid, 'call', 'Attachment error: ' . $e->getMessage());
                    continue;
                }
            }
            $messages[] = self::queueAndSend((int)$ev->id, $name, $rule, $vars, $callFiles, $uid, 'call');
        }
        if (!$messages) return $res('no_match', true);
        $sent = count(array_filter($messages, fn($m) => $m['status'] === 'sent'));
        $status = $sent === count($messages) ? 'sent' : ($sent > 0 ? 'partial' : 'failed');
        $firstErr = null;
        foreach ($messages as $m) if ($m['error']) { $firstErr = $m['error']; break; }
        return $res($status, $status === 'sent', $messages, $firstErr);
    }

    /** Builds one rule's message, logs it and sends it (up to 3 attempts). */
    private static function queueAndSend(int $eventId, string $eventName, array $rule, array $vars, array $callFileIds, ?int $uid, string $source): array
    {
        $db = DB::getInstance();
        try {
            $def = UsDiscordMessage::normalize(json_decode((string)$rule['message'], true) ?: []);
            $dmUser = null;
            if (trim((string)($rule['dm_user'] ?? '')) !== '') {
                $dmUser = trim(UsDiscordTemplate::render((string)$rule['dm_user'], $vars));
                if (!preg_match('/^\d{5,20}$/', $dmUser)) {
                    throw new RuntimeException('The direct message recipient (' . UsDiscordTemplate::truncate((string)$rule['dm_user'], 60) . ') is not a Discord user id' . ($dmUser === '' ? ' (it rendered empty).' : ": '" . UsDiscordTemplate::truncate($dmUser, 40) . "'."));
                }
            } elseif ($rule['channel_id'] === '') {
                throw new RuntimeException('The rule has no channel selected.');
            }
            $att = self::resolveAttachments($def, $vars, $callFileIds);
            $payload = UsDiscordMessage::build($def, $vars, $att['list']);
            $fileIds = array_column($att['list'], 'id');
        } catch (\Throwable $e) {
            return self::logFailure($eventId, $eventName, $rule, $uid, $source, $e->getMessage());
        }
        $db->insert('plg_discord_messages', [
            'event_id' => $eventId, 'event_name' => $eventName, 'rule_id' => (int)$rule['id'],
            'rule_name' => UsDiscordTemplate::truncate((string)$rule['name'], 100),
            'guild_id' => $dmUser === null ? (string)$rule['guild_id'] : '', 'channel_id' => $dmUser === null ? (string)$rule['channel_id'] : '',
            'dm_user_id' => $dmUser,
            'payload' => json_encode($payload, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE),
            'status' => 'pending', 'attempts' => 0, 'source' => $source, 'user_id' => $uid,
            'created_at' => date('Y-m-d H:i:s'),
        ]);
        if ($db->error()) {
            return ['id' => null, 'rule_id' => (int)$rule['id'], 'status' => 'failed', 'error' => 'Could not write the message log: ' . $db->errorString()];
        }
        $mid = (int)$db->lastId();
        foreach ($fileIds as $pos => $fid) {
            $db->query("INSERT IGNORE INTO plg_discord_message_files (message_id, file_id, position) VALUES (?, ?, ?)", [$mid, (int)$fid, $pos]);
        }
        $r = self::deliver($mid);
        return ['id' => $mid, 'rule_id' => (int)$rule['id'], 'status' => $r['status'], 'error' => $r['error']];
    }

    private static function logFailure(int $eventId, string $eventName, array $rule, ?int $uid, string $source, string $error): array
    {
        $db = DB::getInstance();
        $now = date('Y-m-d H:i:s');
        $db->insert('plg_discord_messages', [
            'event_id' => $eventId, 'event_name' => $eventName, 'rule_id' => (int)$rule['id'],
            'rule_name' => UsDiscordTemplate::truncate((string)$rule['name'], 100),
            'guild_id' => trim((string)($rule['dm_user'] ?? '')) === '' ? (string)$rule['guild_id'] : '',
            'channel_id' => trim((string)($rule['dm_user'] ?? '')) === '' ? (string)$rule['channel_id'] : '',
            'payload' => null, 'status' => 'failed', 'attempts' => 0, 'error' => UsDiscordTemplate::truncate($error, 480),
            'source' => $source, 'user_id' => $uid, 'created_at' => $now, 'last_attempt_at' => $now,
        ]);
        return ['id' => $db->error() ? null : (int)$db->lastId(), 'rule_id' => (int)$rule['id'], 'status' => 'failed', 'error' => $error];
    }

    /**
     * The files one message carries, in upload order: the rule's attachments, then library images its embeds use
     * ("file:key"), then the call's files. Call files keep their own filenames (a developer may reference them as
     * attachment://name); a library file whose name is taken gets a "-2" suffix, which its file:key references follow.
     * @return array ['list' => [['id', 'key', 'filename', 'mime', 'size', 'is_image']], 'missing' => [library keys not found]]
     */
    private static function resolveAttachments(array $def, array $vars, array $callFileIds): array
    {
        $keys = UsDiscordMessage::fileKeys($def, $vars);
        $want = array_merge($keys['attach'], $keys['embed']);
        $lib = UsDiscordFiles::byKeys($want);
        $call = UsDiscordFiles::info($callFileIds);
        $callIds = array_column($call, 'id');
        $taken = [];
        $claim = function (string $name) use (&$taken) {
            $n = $name;
            $ext = pathinfo($name, PATHINFO_EXTENSION);
            $base = $ext !== '' ? substr($name, 0, -strlen($ext) - 1) : $name;
            for ($i = 2; isset($taken[strtolower($n)]); $i++) $n = $base . '-' . $i . ($ext !== '' ? '.' . $ext : '');
            $taken[strtolower($n)] = true;
            return $n;
        };
        $pick = fn(array $f, string $name) => ['id' => $f['id'], 'key' => $f['key'], 'filename' => $name, 'mime' => $f['mime'],
                                               'size' => $f['size'], 'is_image' => $f['is_image']];
        $callList = [];
        foreach ($call as $f) $callList[] = $pick($f, $claim($f['filename']));
        $libList = [];
        $missing = [];
        foreach ($want as $k) {
            if (!isset($lib[$k])) { $missing[] = $k; continue; }
            if (in_array($lib[$k]['id'], $callIds, true)) continue;   // also passed in the call: sent once
            $libList[] = $pick($lib[$k], $claim($lib[$k]['filename']));
        }
        $list = array_merge($libList, $callList);
        if (count($list) > UsDiscordMessage::MAX_FILES) throw new RuntimeException('A message can carry at most ' . UsDiscordMessage::MAX_FILES . ' files (this one has ' . count($list) . ').');
        if (array_sum(array_column($list, 'size')) > self::MAX_TOTAL_UPLOAD) throw new RuntimeException('The attachments exceed 25 MB in total.');
        return ['list' => $list, 'missing' => $missing];
    }

    /** @return int[] ids of the call's files (library files by key, everything else stored as a call file) */
    private static function storeCallFiles(array $files): array
    {
        if (!$files) return [];
        $maxFile = self::maxFileBytes();
        $ids = [];
        $total = 0;
        foreach (array_slice($files, 0, UsDiscordMessage::MAX_FILES) as $f) {
            $libKey = null;
            if (is_string($f) && stripos($f, 'file:') === 0) $libKey = substr($f, 5);
            elseif (is_string($f) && UsDiscordFiles::validKey($f)) $libKey = $f;   // a key never contains '/' or '.'
            elseif (is_array($f) && isset($f['key'])) $libKey = (string)$f['key'];
            if ($libKey !== null) {
                $lf = UsDiscordFiles::byKey($libKey);
                if ($lf === null) throw new InvalidArgumentException("There is no file '{$libKey}' in the file library.");
                $ids[] = $lf['id'];
                continue;
            }
            if (is_string($f)) $f = ['path' => $f];
            if (!is_array($f)) throw new InvalidArgumentException('Each file must be a library key, a path or an array.');
            if (isset($f['data'])) {
                $bytes = (string)$f['data'];
                $name = (string)($f['name'] ?? 'file');
            } else {
                $path = (string)($f['path'] ?? '');
                if ($path === '' || !is_file($path) || !is_readable($path)) throw new InvalidArgumentException('File not found or not readable: ' . basename($path));
                if (filesize($path) > $maxFile) throw new InvalidArgumentException(basename($path) . ' is larger than ' . self::formatBytes($maxFile) . '.');
                $bytes = (string)file_get_contents($path);
                $name = (string)($f['name'] ?? basename($path));
            }
            if (strlen($bytes) > $maxFile) throw new InvalidArgumentException(UsDiscordFiles::cleanName($name) . ' is larger than ' . self::formatBytes($maxFile) . '.');
            $total += strlen($bytes);
            if ($total > self::MAX_TOTAL_UPLOAD) throw new InvalidArgumentException('Attachments exceed 25 MB in total.');
            $ids[] = UsDiscordFiles::store($bytes, $name, 'call', null, isset($f['mime']) ? (string)$f['mime'] : null);
        }
        return $ids;
    }

    /**
     * Sends a logged message: up to SEND_ATTEMPTS attempts, RETRY_DELAY_SECONDS apart (a short Discord
     * rate-limit wait is honoured instead). Errors that retrying can't fix (bad token, missing permission,
     * invalid message) stop at once.
     */
    private static function deliver(int $messageId): array
    {
        $db = DB::getInstance();
        $m = $db->query("SELECT * FROM plg_discord_messages WHERE id = ?", [$messageId])->first(true);
        if (!$m) return ['status' => 'failed', 'error' => 'Message not found.'];
        $fail = function (string $err, int $attempts, ?int $http = null) use ($db, $messageId) {
            $db->query("UPDATE plg_discord_messages SET status = 'failed', attempts = attempts + ?, http_status = ?, error = ?, last_attempt_at = ? WHERE id = ?",
                [$attempts, $http, UsDiscordTemplate::truncate($err, 480), date('Y-m-d H:i:s'), $messageId]);
            return ['status' => 'failed', 'error' => $err];
        };
        $payload = json_decode((string)$m['payload'], true);
        if (!is_array($payload)) return $fail('This message has no stored payload (it failed before it could be built).', 0);
        $token = self::token();
        if ($token === null) return $fail('No bot token is set (Discord plugin settings).', 0);
        $channel = (string)$m['channel_id'];
        if ((string)($m['dm_user_id'] ?? '') !== '') {
            try {
                $channel = self::dmChannel((string)$m['dm_user_id']);
            } catch (\Throwable $e) {
                return $fail('Could not open a direct message with user ' . $m['dm_user_id'] . ': ' . $e->getMessage(), 1);
            }
        }
        if (!preg_match('/^\d{5,20}$/', $channel)) return $fail('Invalid channel.', 0);

        $files = [];
        foreach ($db->query("SELECT file_id, position FROM plg_discord_message_files WHERE message_id = ? ORDER BY position", [$messageId])->results() as $mf) {
            $f = UsDiscordFiles::load((int)$mf->file_id);
            if ($f === null) return $fail('A file of this message was deleted from the file library (or is damaged), so it can\'t be resent as it was.', 0);
            // The name the payload refers to (attachments[n].filename / attachment://name), even if the file was renamed since.
            $f['filename'] = (string)($payload['attachments'][(int)$mf->position]['filename'] ?? $f['filename']);
            $files[] = $f;
        }

        $client = new UsDiscordClient($token);
        $attempts = 0;
        $r = null;
        while ($attempts < self::SEND_ATTEMPTS) {
            $attempts++;
            $r = $client->request('POST', '/channels/' . $channel . '/messages', $payload, $files);
            if ($r['status'] >= 200 && $r['status'] < 300) {
                $db->query("UPDATE plg_discord_messages SET status = 'sent', attempts = attempts + ?, http_status = ?, error = NULL,
                            discord_message_id = ?, last_attempt_at = ?, sent_at = ? WHERE id = ?",
                    [$attempts, $r['status'], isset($r['body']['id']) ? (string)$r['body']['id'] : null, date('Y-m-d H:i:s'), date('Y-m-d H:i:s'), $messageId]);
                return ['status' => 'sent', 'error' => null];
            }
            if (!$r['retriable'] || $attempts >= self::SEND_ATTEMPTS) break;
            $wait = (float)self::RETRY_DELAY_SECONDS;
            if ($r['retry_after'] !== null) {
                if ($r['retry_after'] > self::MAX_RATE_LIMIT_WAIT) {
                    $r['error'] .= ' Discord asked to wait ' . ceil($r['retry_after']) . ' s; use Retry later.';
                    break;
                }
                $wait = max($wait, $r['retry_after']);
            }
            usleep((int)($wait * 1000000));
        }
        return $fail($r['error'] ?: 'Unknown error.', $attempts, $r['status'] ?: null);
    }

    /* ============================================================== LOG */

    /**
     * Delivery log, newest first.
     * @param array $filter ['status' => sent|failed|pending, 'event' => name, 'events' => [names], 'rule_id' => int,
     *                       'search' => text (matches event, rule, error)]
     * @return array ['total' => int, 'rows' => [...]] (rows without the payload; see logEntry())
     */
    public static function logs(array $filter = [], int $limit = 50, int $offset = 0): array
    {
        $db = DB::getInstance();
        [$where, $params] = self::logWhere($filter);
        $limit = max(1, min(200, $limit));
        $offset = max(0, $offset);
        $total = (int)$db->query("SELECT COUNT(*) AS n FROM plg_discord_messages m $where", $params)->first()->n;
        $rows = $db->query("SELECT m.id, m.event_name, m.rule_id, m.rule_name, m.guild_id, m.channel_id, m.dm_user_id, m.status, m.attempts,
                                   m.http_status, m.error, m.discord_message_id, m.source, m.user_id, m.created_at,
                                   m.last_attempt_at, m.sent_at, u.username, (m.payload IS NOT NULL) AS has_payload,
                                   (SELECT COUNT(*) FROM plg_discord_message_files mf LEFT JOIN plg_discord_files f ON f.id = mf.file_id
                                     WHERE mf.message_id = m.id AND f.id IS NULL) AS files_missing
                              FROM plg_discord_messages m LEFT JOIN users u ON u.id = m.user_id
                             $where ORDER BY m.id DESC LIMIT $limit OFFSET $offset", $params)->results(true);
        return ['total' => $total, 'rows' => array_map([self::class, 'castLog'], $rows)];
    }

    /** One log entry with its payload and attachment list. $filter limits which entries are visible (same keys as logs()). */
    public static function logEntry(int $id, array $filter = []): ?array
    {
        $db = DB::getInstance();
        [$where, $params] = self::logWhere($filter);
        $where .= ($where === '' ? 'WHERE' : ' AND') . ' m.id = ?';
        $params[] = $id;
        $row = $db->query("SELECT m.*, u.username FROM plg_discord_messages m LEFT JOIN users u ON u.id = m.user_id $where", $params)->first(true);
        if (!$row) return null;
        $out = self::castLog($row);
        $out['payload'] = json_decode((string)$row['payload'], true);
        $fids = array_map(fn($r) => (int)$r->file_id, $db->query("SELECT file_id FROM plg_discord_message_files WHERE message_id = ? ORDER BY position", [$id])->results());
        $out['files'] = UsDiscordFiles::info($fids);
        $out['files_missing'] = count($fids) - count($out['files']);
        $out['retryable'] = $out['status'] !== 'sent' && is_array($out['payload']) && $out['files_missing'] === 0;
        return $out;
    }

    /** Resends a failed log entry exactly as it was built (same text, same files). */
    public static function retry(int $messageId, array $filter = []): array
    {
        $row = self::logEntry($messageId, $filter);
        if (!$row) return ['ok' => false, 'status' => 'failed', 'error' => 'Message not found.'];
        if ($row['status'] === 'sent') return ['ok' => false, 'status' => 'sent', 'error' => 'This message was already sent.'];
        if ($row['files_missing']) return ['ok' => false, 'status' => 'failed', 'error' => 'A file of this message was deleted from the file library, so it can\'t be resent as it was.'];
        $r = self::deliver($messageId);
        self::audit('message_retry', "Discord: retried message #{$messageId} ({$row['event_name']}): {$r['status']}", 'notice', ['message_id' => $messageId]);
        return ['ok' => $r['status'] === 'sent', 'status' => $r['status'], 'error' => $r['error']];
    }

    private static function logWhere(array $f): array
    {
        $w = [];
        $p = [];
        if (!empty($f['status']) && in_array($f['status'], ['sent', 'failed', 'pending'], true)) { $w[] = 'm.status = ?'; $p[] = $f['status']; }
        if (!empty($f['event'])) { $w[] = 'm.event_name = ?'; $p[] = (string)$f['event']; }
        if (array_key_exists('events', $f) && $f['events'] !== null) {
            $names = array_values(array_filter((array)$f['events'], 'is_string'));
            if (!$names) { $w[] = '1 = 0'; }
            else { $w[] = 'm.event_name IN (' . implode(',', array_fill(0, count($names), '?')) . ')'; array_push($p, ...$names); }
        }
        if (!empty($f['rule_id'])) { $w[] = 'm.rule_id = ?'; $p[] = (int)$f['rule_id']; }
        if (isset($f['search']) && trim((string)$f['search']) !== '') {
            $s = '%' . addcslashes(trim((string)$f['search']), '%_\\') . '%';
            $w[] = '(m.event_name LIKE ? OR m.rule_name LIKE ? OR m.error LIKE ?)';
            array_push($p, $s, $s, $s);
        }
        return [$w ? 'WHERE ' . implode(' AND ', $w) : '', $p];
    }

    private static function castLog(array $r): array
    {
        foreach (['id', 'rule_id', 'attempts', 'http_status', 'user_id', 'event_id', 'files_missing'] as $k) {
            if (array_key_exists($k, $r)) $r[$k] = $r[$k] === null ? null : (int)$r[$k];
        }
        if (array_key_exists('has_payload', $r)) {
            $r['retryable'] = $r['status'] !== 'sent' && (int)$r['has_payload'] === 1 && (int)$r['files_missing'] === 0;
            unset($r['has_payload']);
        }
        unset($r['payload']);
        return $r;
    }

    /* ============================================================== EVENTS */

    /**
     * Declares an event from code (idempotent; call it from an install script or a page that runs often).
     * Keeps whatever an admin changed (status, rules); updates description/variables when given.
     * @param array $def ['description' => '', 'variables' => ['path.to.value' => 'Label', ...], 'sample' => array,
     *                    'status' => 'active'|'disabled' (only used when the event is created)]
     */
    public static function defineEvent(string $name, array $def = []): int
    {
        $n = self::normalizeName($name);
        if ($n === null) throw new InvalidArgumentException("Invalid event name '{$name}'. Use a-z, 0-9, '.', '_' and '-' (max 100).");
        $db = DB::getInstance();
        $now = date('Y-m-d H:i:s');
        $vars = isset($def['variables']) ? self::normalizeVariables($def['variables']) : null;
        $ev = $db->query("SELECT id, status, sample FROM plg_discord_events WHERE name = ?", [$n])->first();
        if (!$ev) {
            $db->insert('plg_discord_events', [
                'name' => $n, 'description' => UsDiscordTemplate::truncate((string)($def['description'] ?? ''), 255),
                'status' => ($def['status'] ?? 'active') === 'disabled' ? 'disabled' : 'active',
                'variables' => $vars !== null ? json_encode($vars, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) : null,
                'sample' => isset($def['sample']) && is_array($def['sample']) ? self::encodeSample($def['sample']) : null,
                'defined_in_code' => 1, 'created_at' => $now, 'updated_at' => $now,
            ]);
            if ($db->error()) throw new RuntimeException('Could not create event: ' . $db->errorString());
            return (int)$db->lastId();
        }
        $set = ['defined_in_code' => 1];
        if (isset($def['description'])) $set['description'] = UsDiscordTemplate::truncate((string)$def['description'], 255);
        if ($vars !== null) $set['variables'] = json_encode($vars, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        if ($ev->sample === null && isset($def['sample']) && is_array($def['sample'])) $set['sample'] = self::encodeSample($def['sample']);
        if ($ev->status === 'discovered') $set['status'] = 'active';
        $current = $db->query("SELECT description, variables, defined_in_code, sample, status FROM plg_discord_events WHERE id = ?", [(int)$ev->id])->first(true);
        if (array_diff_assoc(array_map('strval', $set), array_map('strval', array_intersect_key($current, $set)))) {
            $set['updated_at'] = $now;
            $db->update('plg_discord_events', (int)$ev->id, $set);
        }
        return (int)$ev->id;
    }

    /** All events (or only $names), with rule counts. */
    public static function events(?array $names = null): array
    {
        $db = DB::getInstance();
        $sql = "SELECT e.id, e.name, e.description, e.status, e.defined_in_code, e.trigger_count, e.last_triggered_at, e.created_at,
                       (SELECT COUNT(*) FROM plg_discord_rules r WHERE r.event_id = e.id) AS rule_count,
                       (SELECT COUNT(*) FROM plg_discord_rules r WHERE r.event_id = e.id AND r.enabled = 1) AS active_rules
                  FROM plg_discord_events e";
        $params = [];
        if ($names !== null) {
            $names = array_values(array_filter($names, 'is_string'));
            if (!$names) return [];
            $sql .= ' WHERE e.name IN (' . implode(',', array_fill(0, count($names), '?')) . ')';
            $params = $names;
        }
        $rows = $db->query($sql . " ORDER BY e.status = 'discovered' DESC, e.name", $params)->results(true);
        foreach ($rows as &$r) {
            foreach (['id', 'defined_in_code', 'trigger_count', 'rule_count', 'active_rules'] as $k) $r[$k] = (int)$r[$k];
        }
        return $rows;
    }

    /** One event with variables (declared + from the last sample + built-ins), sample and rules. */
    public static function event(string $name): ?array
    {
        $n = self::normalizeName($name);
        if ($n === null) return null;
        $e = DB::getInstance()->query("SELECT * FROM plg_discord_events WHERE name = ?", [$n])->first(true);
        if (!$e) return null;
        $e['id'] = (int)$e['id'];
        $e['defined_in_code'] = (int)$e['defined_in_code'];
        $e['trigger_count'] = (int)$e['trigger_count'];
        $declared = json_decode((string)$e['variables'], true) ?: [];
        $sample = json_decode((string)$e['sample'], true);
        $e['sample'] = is_array($sample) ? $sample : null;
        $e['variables'] = $declared;
        $e['variable_list'] = self::variableList($declared, $e['sample']);
        $e['rules'] = self::rules($n);
        return $e;
    }

    /**
     * Creates or updates an event from user input.
     * @param array $e ['name' (create only), 'description', 'status' => active|disabled, 'variables' => [path => label]]
     */
    public static function saveEvent(array $e): int
    {
        $db = DB::getInstance();
        $n = self::normalizeName((string)($e['name'] ?? ''));
        if ($n === null) throw new InvalidArgumentException("Event name must use a-z, 0-9, '.', '_' and '-' (max 100 characters).");
        $row = $db->query("SELECT id, status FROM plg_discord_events WHERE name = ?", [$n])->first();
        $now = date('Y-m-d H:i:s');
        $fields = ['updated_at' => $now];
        if (array_key_exists('description', $e)) $fields['description'] = UsDiscordTemplate::truncate(trim((string)$e['description']), 255);
        if (isset($e['status'])) {
            if (!in_array($e['status'], ['active', 'disabled'], true)) throw new InvalidArgumentException('Status must be active or disabled.');
            $fields['status'] = $e['status'];
        }
        if (array_key_exists('variables', $e)) $fields['variables'] = json_encode(self::normalizeVariables($e['variables']), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        if ($row) {
            $db->update('plg_discord_events', (int)$row->id, $fields);
            if ($db->error()) throw new RuntimeException('Could not save event: ' . $db->errorString());
            self::audit('event_saved', "Discord: event '{$n}' updated", 'notice');
            return (int)$row->id;
        }
        $db->insert('plg_discord_events', $fields + ['name' => $n, 'status' => $fields['status'] ?? 'active', 'created_at' => $now]);
        if ($db->error()) throw new RuntimeException('Could not create event: ' . $db->errorString());
        self::audit('event_saved', "Discord: event '{$n}' created", 'notice');
        return (int)$db->lastId();
    }

    /** Deletes an event and its rules (rule files are removed unless logged messages still need them). */
    public static function deleteEvent(string $name): bool
    {
        $db = DB::getInstance();
        $n = self::normalizeName($name);
        $ev = $n === null ? null : $db->query("SELECT id FROM plg_discord_events WHERE name = ?", [$n])->first();
        if (!$ev) return false;
        foreach ($db->query("SELECT id FROM plg_discord_rules WHERE event_id = ?", [(int)$ev->id])->results() as $r) {
            self::deleteRule((int)$r->id, false);
        }
        $db->query("DELETE FROM plg_discord_events WHERE id = ?", [(int)$ev->id]);
        self::audit('event_deleted', "Discord: event '{$n}' deleted", 'notice');
        return true;
    }

    /* ============================================================== RULES */

    /** Rules of an event, in send order. */
    public static function rules(string $event): array
    {
        $db = DB::getInstance();
        $n = self::normalizeName($event);
        if ($n === null) return [];
        $rows = $db->query("SELECT r.* FROM plg_discord_rules r JOIN plg_discord_events e ON e.id = r.event_id
                             WHERE e.name = ? ORDER BY r.sort, r.id", [$n])->results(true);
        return array_map([self::class, 'shapeRule'], $rows);
    }

    public static function rule(int $id): ?array
    {
        $r = DB::getInstance()->query("SELECT * FROM plg_discord_rules WHERE id = ?", [$id])->first(true);
        return $r ? self::shapeRule($r) : null;
    }

    /** Event name a rule belongs to (null when the rule doesn't exist). */
    public static function ruleEvent(int $ruleId): ?string
    {
        $r = DB::getInstance()->query("SELECT e.name FROM plg_discord_rules r JOIN plg_discord_events e ON e.id = r.event_id WHERE r.id = ?", [$ruleId])->first();
        return $r ? (string)$r->name : null;
    }

    /**
     * Creates (no 'id') or updates a rule. Only the keys you pass are changed on update.
     * @param array $r ['id', 'event' (name, create only), 'key' (developer key, create only), 'name', 'enabled', 'sort',
     *                  'guild_id', 'channel_id', 'dm_user' (Discord user id or ${variable}: send as a direct message instead), 'filters' => ['match' => all|any, 'conditions' => [...]],
     *                  'message' => definition (see UsDiscordMessage)]
     */
    public static function saveRule(array $r): int
    {
        $db = DB::getInstance();
        $now = date('Y-m-d H:i:s');
        $id = isset($r['id']) ? (int)$r['id'] : 0;
        $existing = $id ? self::rule($id) : null;
        if ($id && !$existing) throw new InvalidArgumentException('Rule not found.');

        $f = ['updated_at' => $now];
        if (array_key_exists('name', $r)) $f['name'] = UsDiscordTemplate::truncate(trim((string)$r['name']), 100);
        if (array_key_exists('enabled', $r)) $f['enabled'] = !empty($r['enabled']) ? 1 : 0;
        if (array_key_exists('sort', $r)) $f['sort'] = (int)$r['sort'];
        foreach (['guild_id', 'channel_id'] as $k) {
            if (!array_key_exists($k, $r)) continue;
            $v = trim((string)$r[$k]);
            if ($v !== '' && !preg_match('/^\d{5,20}$/', $v)) throw new InvalidArgumentException("Invalid {$k}.");
            $f[$k] = $v;
        }
        if (array_key_exists('dm_user', $r)) {
            $v = trim((string)$r['dm_user']);
            if ($v !== '' && (strlen($v) > 150 || !preg_match(self::DM_PATTERN, $v))) {
                throw new InvalidArgumentException('The direct message recipient must be a Discord user id (or a ${variable} that holds one).');
            }
            $f['dm_user'] = $v;
            if ($v !== '') $f['channel_id'] = '';   // a rule sends to a channel OR a user (the server stays, for custom emojis)
        }
        if (array_key_exists('filters', $r)) {
            $f['filters'] = json_encode(UsDiscordTemplate::normalizeFilters($r['filters']), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        }
        if (array_key_exists('message', $r)) {
            $msg = UsDiscordMessage::normalize($r['message']);
            $fk = UsDiscordMessage::fileKeys($msg);
            $known = UsDiscordFiles::byKeys(array_merge($fk['attach'], $fk['embed']));
            foreach (array_merge($fk['attach'], $fk['embed']) as $k) {
                if (!isset($known[$k])) throw new InvalidArgumentException("There is no file '{$k}' in the file library. Upload it first (Files tab or UsDiscord::defineFile()).");
            }
            $f['message'] = json_encode($msg, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        }

        if ($existing) {
            $db->update('plg_discord_rules', $id, $f);
            if ($db->error()) throw new RuntimeException('Could not save rule: ' . $db->errorString());
            self::audit('rule_saved', "Discord: rule #{$id} of '" . self::ruleEvent($id) . "' updated", 'notice');
            return $id;
        }

        $evName = self::normalizeName((string)($r['event'] ?? ''));
        $ev = $evName === null ? null : $db->query("SELECT id FROM plg_discord_events WHERE name = ?", [$evName])->first();
        if (!$ev) throw new InvalidArgumentException('Unknown event.');
        $key = isset($r['key']) && $r['key'] !== '' ? (string)$r['key'] : null;
        if ($key !== null && !preg_match('/^[A-Za-z0-9._\-]{1,100}$/', $key)) throw new InvalidArgumentException('Invalid rule key.');
        $f += [
            'event_id' => (int)$ev->id, 'rule_key' => $key, 'name' => '', 'enabled' => 1, 'guild_id' => '', 'channel_id' => '', 'dm_user' => '',
            'filters' => json_encode(UsDiscordTemplate::normalizeFilters([])),
            'message' => json_encode(UsDiscordMessage::blank()), 'created_at' => $now,
        ];
        if (!array_key_exists('sort', $r)) {
            $f['sort'] = 10 + (int)$db->query("SELECT COALESCE(MAX(sort), 0) AS s FROM plg_discord_rules WHERE event_id = ?", [(int)$ev->id])->first()->s;
        }
        $db->insert('plg_discord_rules', $f);
        if ($db->error()) throw new RuntimeException('Could not create rule: ' . $db->errorString());
        $newId = (int)$db->lastId();
        self::audit('rule_saved', "Discord: rule #{$newId} of '{$evName}' created", 'notice');
        return $newId;
    }

    /**
     * Developer: prebuilds a rule identified by $key (unique per event). Creates the event when needed.
     * An existing rule is left alone (so a user's edits survive) unless $overwrite is true.
     * $rule takes the same keys as saveRule() (without 'id'/'event'/'key').
     */
    public static function defineRule(string $event, string $key, array $rule, bool $overwrite = false): int
    {
        $db = DB::getInstance();
        $evId = self::defineEvent($event);
        $found = $db->query("SELECT id FROM plg_discord_rules WHERE event_id = ? AND rule_key = ?", [$evId, $key])->first();
        unset($rule['id'], $rule['event'], $rule['key']);
        if ($found) {
            if (!$overwrite) return (int)$found->id;
            return self::saveRule(['id' => (int)$found->id] + $rule);
        }
        return self::saveRule($rule + ['event' => $event, 'key' => $key]);
    }

    public static function deleteRule(int $id, bool $audit = true): bool
    {
        $db = DB::getInstance();
        $ev = self::ruleEvent($id);
        if ($ev === null) return false;
        $db->query("DELETE FROM plg_discord_rules WHERE id = ?", [$id]);   // library files stay; the Files tab shows them
        if ($audit) self::audit('rule_deleted', "Discord: rule #{$id} of '{$ev}' deleted", 'notice');
        return true;
    }

    /** Adds a file to the library (UsDiscord::addFile()) and attaches it to a rule. Returns the library file. */
    public static function addRuleFile(int $ruleId, string $bytes, string $filename, ?string $mime = null, ?string $key = null): array
    {
        $rule = self::rule($ruleId);
        if (!$rule) throw new InvalidArgumentException('Rule not found.');
        if (count($rule['message']['files']) >= UsDiscordMessage::MAX_FILES) throw new InvalidArgumentException('A message can carry at most 10 files.');
        $file = self::addFile($bytes, $filename, $key, $mime);
        $msg = $rule['message'];
        $msg['files'][] = $file['key'];
        self::saveRule(['id' => $ruleId, 'message' => $msg]);
        return $file;
    }

    /** Detaches a library file from a rule (the file stays in the library). */
    public static function removeRuleFile(int $ruleId, string $key): bool
    {
        $rule = self::rule($ruleId);
        if (!$rule || !in_array($key, $rule['message']['files'], true)) return false;
        $msg = $rule['message'];
        $msg['files'] = array_values(array_diff($msg['files'], [$key]));
        self::saveRule(['id' => $ruleId, 'message' => $msg]);
        return true;
    }

    /**
     * Renders a rule (saved, or an unsaved ['message' => ..., 'filters' => ...] array) without sending.
     * $data defaults to the event's last sample.
     * @return array ['ok', 'payload', 'passes' (filters), 'error', 'missing' (variables with no value),
     *                'attachments' (files it would send), 'missing_files' (library keys that don't exist)]
     */
    public static function previewRule($rule, string $event, ?array $data = null): array
    {
        try {
            if (is_int($rule)) $rule = self::rule($rule);
            if (!is_array($rule)) throw new InvalidArgumentException('Rule not found.');
            $ev = self::event($event);
            if (!$ev) throw new InvalidArgumentException('Unknown event.');
            $vars = UsDiscordTemplate::withBuiltins($data ?? ($ev['sample'] ?? []), $ev['name']);
            $def = UsDiscordMessage::normalize($rule['message'] ?? []);
            $filters = UsDiscordTemplate::normalizeFilters($rule['filters'] ?? []);
            $att = self::resolveAttachments($def, $vars, []);
            $missing = [];
            foreach (UsDiscordMessage::variables($def) as $v) {
                UsDiscordTemplate::lookup($vars, $v, $exists);
                if (!$exists) $missing[] = $v;
            }
            return ['ok' => true, 'payload' => UsDiscordMessage::build($def, $vars, $att['list']),
                    'passes' => UsDiscordTemplate::passes($filters, $vars), 'error' => null, 'missing' => $missing,
                    'attachments' => $att['list'], 'missing_files' => $att['missing']];
        } catch (\Throwable $e) {
            return ['ok' => false, 'payload' => null, 'passes' => null, 'error' => $e->getMessage(), 'missing' => [],
                    'attachments' => [], 'missing_files' => []];
        }
    }

    /** Sends a saved rule now (filters ignored), with $data or the event's last sample. Logged with source 'test'. */
    public static function testRule(int $ruleId, ?array $data = null): array
    {
        $db = DB::getInstance();
        $row = $db->query("SELECT r.*, e.name AS event_name, e.sample FROM plg_discord_rules r JOIN plg_discord_events e ON e.id = r.event_id WHERE r.id = ?", [$ruleId])->first(true);
        if (!$row) return ['ok' => false, 'status' => 'failed', 'error' => 'Rule not found.', 'message_id' => null];
        $sample = json_decode((string)$row['sample'], true);
        $vars = UsDiscordTemplate::withBuiltins($data ?? (is_array($sample) ? $sample : []), $row['event_name']);
        $m = self::queueAndSend((int)$row['event_id'], $row['event_name'], $row, $vars, [], self::currentUserId(), 'test');
        return ['ok' => $m['status'] === 'sent', 'status' => $m['status'], 'error' => $m['error'], 'message_id' => $m['id']];
    }

    /* ============================================================== FILE LIBRARY */

    /**
     * Lists files with what uses them.
     * @param array $filter ['scope' => 'library' (default) | 'call' (files that came in with usDiscord() calls),
     *                       'search' => text, 'images' => bool, 'keys' => null | [keys] (library: only these),
     *                       'events' => null | [names] (only rules of these events are named in used_by)]
     * @return array ['total', 'rows' => [[id, key, filename, mime, size, is_image, created_at, updated_at, uploaded_by_name,
     *                'messages' (log entries that sent it), 'used_by' => [[rule id, name, event]], 'used_by_hidden' => int]]]
     */
    public static function files(array $filter = [], int $limit = 50, int $offset = 0): array
    {
        $res = UsDiscordFiles::listing($filter, $limit, $offset);
        $usage = ($filter['scope'] ?? 'library') === 'library' ? self::fileUsageMap($filter['events'] ?? null) : [];
        foreach ($res['rows'] as &$r) {
            unset($r['sha256']);
            $u = $r['key'] !== null ? ($usage[$r['key']] ?? null) : null;
            $r['used_by'] = $u['rules'] ?? [];
            $r['used_by_hidden'] = $u['hidden'] ?? 0;
        }
        unset($r);
        return $res + ['stats' => UsDiscordFiles::stats()];
    }

    /** One file (library key, or id for any file) with its usage, or null. */
    public static function file($ref, ?array $events = null): ?array
    {
        $f = is_int($ref) ? UsDiscordFiles::byId($ref) : UsDiscordFiles::byKey((string)$ref);
        if (!$f) return null;
        unset($f['sha256']);
        $u = $f['key'] !== null ? self::fileUsage($f['key'], $events) : ['rules' => [], 'hidden' => 0];
        return $f + ['used_by' => $u['rules'], 'used_by_hidden' => $u['hidden'], 'messages' => UsDiscordFiles::messageCount($f['id'])];
    }

    /** A file's content: ['id', 'key', 'filename', 'mime', 'size', 'data'] or null. */
    public static function fileData($ref): ?array
    {
        $f = is_int($ref) ? UsDiscordFiles::byId($ref) : UsDiscordFiles::byKey((string)$ref);
        return $f ? UsDiscordFiles::load($f['id']) : null;
    }

    /**
     * Adds a file to the library. $key defaults to one made from the filename ("Company Logo.png" → company-logo).
     * Keys are permanent (rules reference them); to change a file, use replaceFile().
     * @return array the stored file (see file())
     */
    public static function addFile(string $bytes, string $filename, ?string $key = null, ?string $mime = null): array
    {
        self::checkBytes($bytes, $filename);
        if ($key !== null && trim($key) !== '') {
            $key = strtolower(trim($key));
            if (!UsDiscordFiles::validKey($key)) throw new InvalidArgumentException('File keys use a-z, 0-9, - and _ (max 64, at least one letter).');
            if (UsDiscordFiles::byKey($key)) throw new InvalidArgumentException("A file with the key '{$key}' already exists. Replace it instead.");
        } else {
            $key = UsDiscordFiles::suggestKey($filename);
        }
        $id = UsDiscordFiles::store($bytes, $filename, 'library', $key, $mime, self::currentUserId());
        self::audit('file_added', "Discord: file '{$key}' added to the library (" . self::formatBytes(strlen($bytes)) . ')', 'info', ['key' => $key]);
        return self::file($id);
    }

    /**
     * Developer: makes sure the library has $key, loaded from $path (idempotent; call it from an install script or
     * any page). An existing file is left alone, so an admin's replacement survives, unless $overwrite is true
     * (then it is replaced when the content differs).
     */
    public static function defineFile(string $key, string $path, bool $overwrite = false): array
    {
        $existing = UsDiscordFiles::byKey($key);
        if ($existing && !$overwrite) return self::file($key);
        if (!is_file($path) || !is_readable($path)) throw new InvalidArgumentException('File not found or not readable: ' . basename($path));
        $bytes = (string)file_get_contents($path);
        if (!$existing) return self::addFile($bytes, basename($path), $key);
        if (!hash_equals($existing['sha256'], hash('sha256', $bytes))) return self::replaceFile($key, $bytes, basename($path));
        return self::file($key);
    }

    /** Replaces a library file's content; every rule using its key sends the new version from now on. */
    public static function replaceFile(string $key, string $bytes, ?string $filename = null, ?string $mime = null): array
    {
        $f = UsDiscordFiles::byKey($key);
        if (!$f) throw new InvalidArgumentException("There is no file '{$key}' in the file library.");
        $filename = $filename !== null && trim($filename) !== '' ? $filename : $f['filename'];
        self::checkBytes($bytes, $filename);
        UsDiscordFiles::replace($f['id'], $bytes, $filename, $mime);
        self::audit('file_replaced', "Discord: library file '{$key}' replaced (" . self::formatBytes(strlen($bytes)) . ')', 'info', ['key' => $key]);
        return self::file($key);
    }

    /**
     * Deletes a file: a library key, or a file id (any file, e.g. one that came in with a usDiscord() call).
     * A library file that rules use is not deleted unless $force (which also removes it from those rules).
     * Logged messages that sent the file can't be retried afterwards.
     * @return array ['deleted' => true, 'messages' => logged messages that had sent it, 'rules' => rules it was removed from]
     */
    public static function deleteFile($ref, bool $force = false): array
    {
        $f = is_int($ref) ? UsDiscordFiles::byId($ref) : UsDiscordFiles::byKey((string)$ref);
        if (!$f) throw new InvalidArgumentException('File not found.');
        $removed = 0;
        if ($f['key'] !== null) {
            $u = self::fileUsage($f['key']);
            if ($u['rules'] && !$force) {
                $names = array_map(fn($r) => "'" . ($r['name'] !== '' ? $r['name'] : '#' . $r['id']) . "' ({$r['event']})", $u['rules']);
                throw new InvalidArgumentException("'{$f['key']}' is used by " . count($u['rules']) . ' rule' . (count($u['rules']) > 1 ? 's' : '')
                    . ': ' . implode(', ', array_slice($names, 0, 5)) . (count($names) > 5 ? ', …' : '') . '. Remove it from those rules first.');
            }
            foreach ($u['rules'] as $r) { self::detachKey((int)$r['id'], $f['key']); $removed++; }
        }
        $messages = UsDiscordFiles::messageCount($f['id']);
        UsDiscordFiles::delete($f['id']);
        $label = $f['key'] !== null ? "library file '{$f['key']}'" : "file #{$f['id']} ({$f['filename']})";
        self::audit('file_deleted', "Discord: {$label} deleted" . ($removed ? ", removed from {$removed} rule(s)" : ''), 'notice');
        return ['deleted' => true, 'messages' => $messages, 'rules' => $removed];
    }

    /**
     * Rules that use a library file (as an attachment or as "file:key" in an embed image).
     * References built from a ${variable} can't be known in advance and aren't counted.
     * @return array ['rules' => [['id', 'name', 'event', 'enabled']], 'hidden' => rules outside $events]
     */
    public static function fileUsage(string $key, ?array $events = null): array
    {
        return self::fileUsageMap($events, $key)[$key] ?? ['rules' => [], 'hidden' => 0];
    }

    /** key => ['rules' => [...], 'hidden' => n] for every key a rule uses literally. */
    private static function fileUsageMap(?array $events = null, ?string $only = null): array
    {
        $sql = "SELECT r.id, r.name, r.enabled, r.message, e.name AS event FROM plg_discord_rules r JOIN plg_discord_events e ON e.id = r.event_id";
        $params = [];
        if ($only !== null) {   // keys are [a-z0-9_-] only, so a LIKE prefilter is exact enough; parsed below
            $sql .= " WHERE r.message LIKE ? OR r.message LIKE ?";
            $params = ['%"' . $only . '"%', '%file:' . $only . '"%'];
        }
        $out = [];
        foreach (DB::getInstance()->query($sql . " ORDER BY e.name, r.sort, r.id", $params)->results() as $r) {
            $def = json_decode((string)$r->message, true);
            if (!is_array($def)) continue;
            $fk = UsDiscordMessage::fileKeys($def);
            foreach (array_unique(array_merge($fk['attach'], $fk['embed'])) as $k) {
                if ($only !== null && $k !== $only) continue;
                $out[$k] ??= ['rules' => [], 'hidden' => 0];
                if ($events !== null && !in_array($r->event, $events, true)) { $out[$k]['hidden']++; continue; }
                $out[$k]['rules'][] = ['id' => (int)$r->id, 'name' => (string)$r->name, 'event' => (string)$r->event, 'enabled' => (int)$r->enabled === 1];
            }
        }
        return $out;
    }

    /** Removes a key from a rule's attachments and embed image fields. */
    private static function detachKey(int $ruleId, string $key): void
    {
        $db = DB::getInstance();
        $row = $db->query("SELECT message FROM plg_discord_rules WHERE id = ?", [$ruleId])->first();
        $def = $row ? json_decode((string)$row->message, true) : null;
        if (!is_array($def)) return;
        $def['files'] = array_values(array_filter((array)($def['files'] ?? []), fn($k) => $k !== $key));
        foreach ((array)($def['embeds'] ?? []) as $i => $e) {
            foreach (UsDiscordMessage::IMAGE_FIELDS as $k) {
                if (trim((string)($e[$k] ?? '')) === 'file:' . $key) $def['embeds'][$i][$k] = '';
            }
        }
        $db->query("UPDATE plg_discord_rules SET message = ?, updated_at = ? WHERE id = ?",
            [json_encode($def, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), date('Y-m-d H:i:s'), $ruleId]);
    }

    private static function checkBytes(string $bytes, string $filename): void
    {
        if ($bytes === '') throw new InvalidArgumentException('The file is empty.');
        if (strlen($bytes) > self::maxFileBytes()) {
            throw new InvalidArgumentException(UsDiscordFiles::cleanName($filename) . ' is larger than ' . self::formatBytes(self::maxFileBytes()) . ' (see Settings).');
        }
    }

    /* ============================================================== DISCORD LOOKUPS */

    /** Servers the bot is in: [['id', 'name', 'icon']]. Cached 5 minutes. */
    public static function guilds(bool $refresh = false): array
    {
        return self::cached('guilds', $refresh, function (UsDiscordClient $c) {
            $r = $c->request('GET', '/users/@me/guilds');
            if ($r['status'] !== 200) throw new RuntimeException($r['error']);
            $out = [];
            foreach ((array)$r['body'] as $g) {
                $out[] = ['id' => (string)$g['id'], 'name' => (string)$g['name'], 'icon' => self::cdn('icons', (string)$g['id'], $g['icon'] ?? null)];
            }
            usort($out, fn($a, $b) => strcasecmp($a['name'], $b['name']));
            return $out;
        });
    }

    /** Text and announcement channels of a server: [['id', 'name', 'type', 'category']]. Cached 5 minutes. */
    public static function channels(string $guildId, bool $refresh = false): array
    {
        if (!preg_match('/^\d{5,20}$/', $guildId)) throw new InvalidArgumentException('Invalid server id.');
        return self::cached('channels:' . $guildId, $refresh, function (UsDiscordClient $c) use ($guildId) {
            $r = $c->request('GET', '/guilds/' . $guildId . '/channels');
            if ($r['status'] !== 200) throw new RuntimeException($r['error']);
            $cats = [];
            foreach ((array)$r['body'] as $ch) if ((int)$ch['type'] === 4) $cats[(string)$ch['id']] = ['name' => (string)$ch['name'], 'pos' => (int)$ch['position']];
            $out = [];
            foreach ((array)$r['body'] as $ch) {
                if (!in_array((int)$ch['type'], [0, 5], true)) continue;   // 0 text, 5 announcement
                $pid = (string)($ch['parent_id'] ?? '');
                $out[] = ['id' => (string)$ch['id'], 'name' => (string)$ch['name'], 'type' => (int)$ch['type'],
                          'category' => $cats[$pid]['name'] ?? '', '_cp' => $cats[$pid]['pos'] ?? -1, '_p' => (int)$ch['position']];
            }
            usort($out, fn($a, $b) => [$a['_cp'], $a['_p']] <=> [$b['_cp'], $b['_p']]);
            return array_map(fn($x) => array_diff_key($x, ['_cp' => 1, '_p' => 1]), $out);
        });
    }

    /** Custom emojis of a server: [['id', 'name', 'animated', 'code' ("<:name:id>"), 'url']]. Cached 5 minutes. */
    public static function emojis(string $guildId, bool $refresh = false): array
    {
        if (!preg_match('/^\d{5,20}$/', $guildId)) throw new InvalidArgumentException('Invalid server id.');
        return self::cached('emojis:' . $guildId, $refresh, function (UsDiscordClient $c) use ($guildId) {
            $r = $c->request('GET', '/guilds/' . $guildId . '/emojis');
            if ($r['status'] !== 200) throw new RuntimeException($r['error']);
            $out = [];
            foreach ((array)$r['body'] as $e) {
                if (isset($e['available']) && !$e['available']) continue;
                $anim = !empty($e['animated']);
                $out[] = ['id' => (string)$e['id'], 'name' => (string)$e['name'], 'animated' => $anim,
                          'code' => '<' . ($anim ? 'a' : '') . ':' . $e['name'] . ':' . $e['id'] . '>',
                          'url' => 'https://cdn.discordapp.com/emojis/' . $e['id'] . '.' . ($anim ? 'gif' : 'png') . '?size=48'];
            }
            usort($out, fn($a, $b) => strcasecmp($a['name'], $b['name']));
            return $out;
        });
    }

    /** True when $channelId is a postable channel of $guildId. */
    public static function channelInGuild(string $guildId, string $channelId): bool
    {
        foreach (self::channels($guildId) as $c) if ($c['id'] === $channelId) return true;
        return false;
    }

    /**
     * Looks up a Discord user for a direct-message destination.
     * @return array ['id', 'username', 'global_name', 'avatar', 'bot' => bool,
     *                'shared_guilds' => [server names the bot shares with the user] | null (couldn't check)]
     */
    public static function discordUser(string $userId, bool $refresh = false): array
    {
        if (!preg_match('/^\d{5,20}$/', $userId)) throw new InvalidArgumentException('A Discord user id is a number (Developer Mode → right-click the user → Copy User ID).');
        $u = self::cached('user:' . $userId, $refresh, function (UsDiscordClient $c) use ($userId) {
            $r = $c->request('GET', '/users/' . $userId);
            if ($r['status'] === 404) throw new InvalidArgumentException('Discord has no user with id ' . $userId . '.');
            if ($r['status'] !== 200) throw new RuntimeException($r['error']);
            $b = $r['body'];
            return ['id' => (string)$b['id'], 'username' => (string)$b['username'], 'global_name' => (string)($b['global_name'] ?? ''),
                    'avatar' => self::cdn('avatars', (string)$b['id'], $b['avatar'] ?? null), 'bot' => !empty($b['bot'])];
        }, 86400);
        // Discord only delivers a bot's DM to someone who shares a server with it.
        $u['shared_guilds'] = self::cached('mutual:' . $userId, $refresh, function (UsDiscordClient $c) use ($userId) {
            $names = [];
            foreach (array_slice(self::guilds(), 0, 25) as $g) {
                $r = $c->request('GET', '/guilds/' . $g['id'] . '/members/' . $userId);
                if ($r['status'] === 200) $names[] = $g['name'];
                elseif ($r['status'] !== 404) return ['unknown' => true];
            }
            return $names;
        });
        if (isset($u['shared_guilds']['unknown'])) $u['shared_guilds'] = null;
        return $u;
    }

    /** The DM channel with a user (opened once, then cached for 30 days). */
    private static function dmChannel(string $userId): string
    {
        $c = self::cached('dm:' . $userId, false, function (UsDiscordClient $c) use ($userId) {
            $r = $c->request('POST', '/users/@me/channels', ['recipient_id' => $userId]);
            if ($r['status'] !== 200 || empty($r['body']['id'])) throw new RuntimeException($r['error'] ?: 'Discord did not return a channel.');
            return ['id' => (string)$r['body']['id']];
        }, 30 * 86400);
        return (string)$c['id'];
    }

    /* ============================================================== SETTINGS (admin) */

    /** Bot connected and tables present. */
    public static function isConfigured(): bool
    {
        return UsDiscordSchema::isCurrent(DB::getInstance()) && self::token() !== null;
    }

    /** Settings without the token. */
    public static function settings(): array
    {
        $s = self::settingsRow(true);
        return [
            'has_token' => !empty($s->bot_token_enc),
            'bot' => json_decode((string)$s->bot_user, true) ?: null,
            'retention_days' => (int)$s->retention_days,
            'store_samples' => (int)$s->store_samples === 1,
            'max_file_mb' => (int)$s->max_file_mb,
            'last_purge_at' => $s->last_purge_at,
            'invite_url' => self::inviteUrl(),
            'php_upload_limit' => self::phpUploadLimit(),
            'encryption' => self::encryptionStatus(),
        ];
    }

    /** Validates the token with Discord, then stores it encrypted (spiceEncrypt). */
    public static function setBotToken(string $token): array
    {
        $token = trim($token);
        if (stripos($token, 'Bot ') === 0) $token = trim(substr($token, 4));
        if (!preg_match('/^[A-Za-z0-9._\-]{50,100}$/', $token)) return ['ok' => false, 'error' => 'That does not look like a bot token.'];
        $es = self::encryptionStatus();
        if (!$es['ok']) return ['ok' => false, 'error' => $es['message']];
        $r = (new UsDiscordClient($token))->request('GET', '/users/@me');
        if ($r['status'] !== 200 || empty($r['body']['bot'])) {
            return ['ok' => false, 'error' => $r['status'] === 401 ? 'Discord rejected this token.' : ('Could not verify the token: ' . $r['error'])];
        }
        // spiceEncrypt() may try to create the key file; silence its warnings and check the result instead.
        $enc = @spiceEncrypt($token);
        if (!$enc || empty($enc['encrypted']) || @spiceDecrypt($enc['encrypted']) !== $token) {
            return ['ok' => false, 'error' => 'Could not encrypt the token: UserSpice could not create or read its encryption key file ('
                . self::encryptionStatus()['path'] . '). See the Encryption key box on the Settings tab.'];
        }
        $bot = self::botInfo($r['body']);
        DB::getInstance()->update('plg_discord_settings', 1, ['bot_token_enc' => $enc['encrypted'], 'bot_user' => json_encode($bot, JSON_UNESCAPED_UNICODE)]);
        self::clearCache();
        self::$settingsRow = null;
        self::audit('token_set', 'Discord: bot token set (bot ' . $bot['username'] . ' / ' . $bot['id'] . ')', 'warning');
        return ['ok' => true, 'bot' => $bot];
    }

    /**
     * Whether UserSpice's encryption key (used by spiceEncrypt for the bot token) is usable, without creating it.
     * @return array ['ok' => bool, 'state' => present|creatable|missing|unreadable|invalid, 'path' => string, 'message' => string]
     */
    public static function encryptionStatus(): array
    {
        if (!function_exists('spiceEnvPath') || !function_exists('spiceEncrypt')) {
            return ['ok' => false, 'state' => 'missing', 'path' => '', 'message' => 'This UserSpice version has no spiceEncrypt(); UserSpice 6.0 or newer is required.'];
        }
        $path = (string)spiceEnvPath();
        $out = fn(bool $ok, string $state, string $msg) => ['ok' => $ok, 'state' => $state, 'path' => $path, 'message' => $msg];
        if (@file_exists($path)) {
            if (!@is_readable($path)) return $out(false, 'unreadable', "The encryption key file exists but the web server can't read it: {$path}");
            $env = @parse_ini_file($path);
            if (!is_array($env) || !isset($env['ENCRYPTION_KEY'])) {
                return @is_writable($path)
                    ? $out(true, 'creatable', 'The key will be added to the existing file when the first secret is saved.')
                    : $out(false, 'invalid', "The file {$path} has no ENCRYPTION_KEY and the web server can't add one.");
            }
            if (!preg_match('/^[0-9a-fA-F]{64}$/', (string)$env['ENCRYPTION_KEY'])) return $out(false, 'invalid', "ENCRYPTION_KEY in {$path} must be 64 hex characters.");
            return $out(true, 'present', 'Encryption key found.');
        }
        if (@is_writable(dirname($path))) return $out(true, 'creatable', 'UserSpice will create the key file when the first secret is saved.');
        return $out(false, 'missing', "UserSpice has no encryption key yet and the web server can't create {$path} (the folder isn't writable).");
    }

    public static function clearBotToken(): void
    {
        DB::getInstance()->update('plg_discord_settings', 1, ['bot_token_enc' => null, 'bot_user' => null]);
        self::clearCache();
        self::$settingsRow = null;
        self::audit('token_cleared', 'Discord: bot token removed', 'warning');
    }

    /** Checks the stored token; refreshes the bot's name/avatar. */
    public static function testConnection(): array
    {
        $t = self::token();
        if ($t === null) return ['ok' => false, 'error' => 'No bot token is set.'];
        $r = (new UsDiscordClient($t))->request('GET', '/users/@me');
        if ($r['status'] !== 200) return ['ok' => false, 'error' => $r['error']];
        $bot = self::botInfo($r['body']);
        DB::getInstance()->update('plg_discord_settings', 1, ['bot_user' => json_encode($bot, JSON_UNESCAPED_UNICODE)]);
        self::$settingsRow = null;
        try { $guilds = count(self::guilds(true)); } catch (\Throwable $e) { $guilds = null; }
        return ['ok' => true, 'bot' => $bot, 'guilds' => $guilds];
    }

    /** @param array $s ['retention_days' 1-3650, 'store_samples' bool, 'max_file_mb' 1-500] */
    public static function saveSettings(array $s): void
    {
        $f = [];
        if (isset($s['retention_days'])) $f['retention_days'] = max(1, min(3650, (int)$s['retention_days']));
        if (isset($s['store_samples'])) $f['store_samples'] = !empty($s['store_samples']) ? 1 : 0;
        if (isset($s['max_file_mb'])) $f['max_file_mb'] = max(1, min(500, (int)$s['max_file_mb']));
        if (!$f) return;
        DB::getInstance()->update('plg_discord_settings', 1, $f);
        self::$settingsRow = null;
        self::audit('settings_saved', 'Discord: settings saved (' . json_encode($f) . ')', 'notice');
    }

    public static function inviteUrl(): ?string
    {
        $bot = json_decode((string)self::settingsRow()->bot_user, true);
        if (empty($bot['id'])) return null;
        return 'https://discord.com/oauth2/authorize?client_id=' . rawurlencode($bot['id']) . '&scope=bot&permissions=' . self::INVITE_PERMISSIONS;
    }

    /* ============================================================== PANELS */

    /**
     * Renders an embeddable UI panel. YOU decide who may see it: check your own permissions before calling.
     * The options are stored server-side in the session and enforced on every AJAX call the panel makes,
     * so a user can't widen them from the browser.
     *
     * $type 'events':
     *   'events'        => null (all) | ['github-pull', ...]   events the user can see
     *   'create_events' => false   'delete_events' => false
     *   'create_rules'  => true    'delete_rules'  => true    'test' => true (send test message)
     *   'editable'      => ['enabled','name','channel','filters','content','embeds','poll','files','mentions','options','event']
     *   'guilds'        => null (any server the bot is in) | ['guild id', ...]
     *   'dm'            => false   true = rules may also send a direct message to a Discord user id typed in the panel
     *   'logs'          => false   also show the log tab (with 'retry' => true)
     *   'library'       => null (pick any library file) | ['logo', ...] (only these) | false (no picking)
     *   'upload'        => true    upload new files from the rule editor (they go into the library)
     * $type 'logs':
     *   'events' => null | [...]   'retry' => true   'details' => true   'per_page' => 25
     * $type 'files' (the file library):
     *   'library' => null | [keys]   'upload' => true   'replace' => false   'delete' => false
     *   'call_files' => false (also list files that came in with usDiscord() calls)   'events' => null | [...]
     *   (only rules of these events are named in "used by")   'per_page' => 24
     */
    public static function panel(string $type, array $options = []): string
    {
        global $us_url_root, $userspice_nonce;
        if (!in_array($type, ['events', 'logs', 'files', 'admin'], true)) throw new InvalidArgumentException('Unknown panel type.');
        if ($type === 'admin' && !self::isAdmin()) return '';
        $scope = self::panelScope($type, $options);
        $pid = bin2hex(random_bytes(12));
        $panels = Session::get('usdiscord_panels');
        $panels = is_array($panels) ? $panels : [];
        $panels[$pid] = $scope + ['_uid' => self::currentUserId() ?? 0, '_t' => time()];
        if (count($panels) > 30) $panels = array_slice($panels, -30, null, true);
        Session::put('usdiscord_panels', $panels);

        $base = $us_url_root . 'usersc/plugins/discord/';
        $ver = (int)@filemtime(__DIR__ . '/../assets/discord.js');
        $nonce = htmlspecialchars((string)($userspice_nonce ?? ''), ENT_QUOTES, 'UTF-8');
        $html = '';
        static $assets = false;
        if (!$assets) {
            $assets = true;
            $html .= '<link rel="stylesheet" nonce="' . $nonce . '" href="' . htmlspecialchars($base . 'assets/discord.css?v=' . $ver, ENT_QUOTES) . '">';
            $html .= '<script nonce="' . $nonce . '" src="' . htmlspecialchars($base . 'assets/discord.js?v=' . $ver, ENT_QUOTES) . '" defer></script>';
        }
        $html .= '<div class="usd-panel" data-usd-panel="' . $pid . '" data-type="' . $type . '"'
            . ' data-endpoint="' . htmlspecialchars($base . 'parsers/panel.php', ENT_QUOTES) . '"'
            . ' data-token="' . htmlspecialchars(Token::generate(), ENT_QUOTES) . '">'
            . '<div class="text-muted small p-3">Loading Discord…</div></div>';
        return $html;
    }

    /** Normalised panel scope (also used by the AJAX handler). */
    public static function panelScope(string $type, array $o): array
    {
        $names = function ($v) {
            if ($v === null) return null;
            $out = [];
            foreach ((array)$v as $n) if (is_string($n) && ($x = self::normalizeName($n)) !== null) $out[] = $x;
            return $out;
        };
        $allEditable = ['enabled', 'name', 'channel', 'filters', 'content', 'embeds', 'poll', 'files', 'mentions', 'options', 'event'];
        if ($type === 'admin') {
            return ['type' => 'admin', 'events' => null, 'create_events' => true, 'delete_events' => true, 'create_rules' => true,
                    'delete_rules' => true, 'test' => true, 'editable' => $allEditable, 'guilds' => null, 'logs' => true,
                    'retry' => true, 'details' => true, 'per_page' => 25, 'admin' => true,
                    'library' => null, 'upload' => true, 'files_tab' => true, 'replace_files' => true, 'delete_files' => true,
                    'call_files' => true, 'files_per_page' => 24, 'dm' => true];
        }
        $library = $o['library'] ?? null;
        if ($library !== null && $library !== false) {
            $library = array_values(array_unique(array_filter(array_map('strval', (array)$library), [UsDiscordFiles::class, 'validKey'])));
        }
        if ($type === 'events' && $library === true) $library = null;
        $editable = $type === 'events' ? array_values(array_intersect((array)($o['editable'] ?? $allEditable), $allEditable)) : [];
        $isFiles = $type === 'files';
        // An events panel needs the library when it can edit attachments or embed images.
        $usesFiles = $type === 'events' && (in_array('files', $editable, true) || in_array('embeds', $editable, true));
        $guilds = null;
        if (isset($o['guilds']) && $o['guilds'] !== null) {
            $guilds = array_values(array_filter(array_map('strval', (array)$o['guilds']), fn($g) => preg_match('/^\d{5,20}$/', $g)));
        }
        return [
            'type' => $type,
            'events' => $names($o['events'] ?? null),
            'create_events' => $type === 'events' && !empty($o['create_events']) && !isset($o['events']),
            'delete_events' => $type === 'events' && !empty($o['delete_events']),
            'create_rules' => $type === 'events' && ($o['create_rules'] ?? true),
            'delete_rules' => $type === 'events' && ($o['delete_rules'] ?? true),
            'test' => $type === 'events' && ($o['test'] ?? true),
            'editable' => $editable,
            'guilds' => $guilds,
            // Direct messages: false = channels only; true = may also send to a Discord user id the panel user types.
            'dm' => $type === 'events' && !empty($o['dm']),
            'logs' => $type === 'logs' || !empty($o['logs']),
            'retry' => ($type === 'logs' || !empty($o['logs'])) && ($o['retry'] ?? true),
            'details' => $o['details'] ?? true,
            'per_page' => max(5, min(100, (int)($o['per_page'] ?? 25))),
            'admin' => false,
            // File library. 'library' false = no access; null = every library file; list = only these keys
            // (files uploaded through the panel are added to its list).
            'library' => $isFiles ? ($library === false ? [] : $library) : ($usesFiles ? $library : false),
            'upload' => ($isFiles || ($usesFiles && $library !== false)) && ($o['upload'] ?? true),
            'files_tab' => $isFiles,
            'replace_files' => $isFiles && !empty($o['replace']),
            'delete_files' => $isFiles && !empty($o['delete']),
            'call_files' => $isFiles && !empty($o['call_files']),
            'files_per_page' => max(6, min(96, (int)($o['per_page'] ?? 24))),
        ];
    }

    /** UserSpice admin: master account, Administrator permission, or access to the plugin manager. */
    public static function isAdmin(): bool
    {
        global $user;
        if (!isset($user) || !is_object($user) || !$user->isLoggedIn()) return false;
        return function_exists('checkAccess') && checkAccess('page', '_admin_plugins.php');
    }

    /* ============================================================== INTERNALS */

    public static function normalizeName(string $name): ?string
    {
        $n = strtolower(trim($name));
        return preg_match(self::NAME_PATTERN, $n) ? $n : null;
    }

    /** Declared variables + paths seen in the sample + built-ins: [['path', 'label', 'example']]. */
    public static function variableList(array $declared, ?array $sample): array
    {
        $flat = $sample ? UsDiscordTemplate::flatten($sample) : [];
        $out = [];
        foreach ($declared as $path => $label) $out[$path] = ['path' => $path, 'label' => (string)$label, 'example' => $flat[$path] ?? ''];
        foreach ($flat as $path => $ex) if (!isset($out[$path])) $out[$path] = ['path' => $path, 'label' => '', 'example' => $ex];
        foreach (['_event' => 'Event name', '_date' => 'Date (Y-m-d)', '_time' => 'Time (H:i:s)', '_iso' => 'ISO 8601 date/time',
                  '_timestamp' => 'Unix timestamp', '_site' => 'Site name'] as $p => $l) {
            if (!isset($out[$p])) $out[$p] = ['path' => $p, 'label' => $l, 'example' => '', 'builtin' => true];
        }
        return array_values($out);
    }

    private static function normalizeVariables($v): array
    {
        $out = [];
        if (!is_array($v)) return $out;
        foreach ($v as $k => $label) {
            if (is_int($k) && is_string($label)) { $k = $label; $label = ''; }   // ['a.b', 'c'] list form
            $k = trim((string)$k);
            if (!preg_match('/^[A-Za-z0-9_\-\.]{1,200}$/', $k)) throw new InvalidArgumentException("Invalid variable path '" . UsDiscordTemplate::truncate($k, 40) . "'.");
            $out[$k] = UsDiscordTemplate::truncate(trim((string)$label), 120);
            if (count($out) >= 200) break;
        }
        return $out;
    }

    /** Library files a rule definition uses: ['attach' => [file info in order], 'refs' => key => info (attachments + embed images)]. */
    private static function filesFor(array $msg): array
    {
        $fk = UsDiscordMessage::fileKeys($msg);
        $refs = UsDiscordFiles::byKeys(array_merge($fk['attach'], $fk['embed']));
        $attach = [];
        foreach ($fk['attach'] as $k) if (isset($refs[$k])) $attach[] = $refs[$k];
        return ['attach' => $attach, 'refs' => $refs];
    }

    private static function shapeRule(array $r): array
    {
        try {
            $msg = UsDiscordMessage::normalize(json_decode((string)$r['message'], true) ?: []);
        } catch (\InvalidArgumentException $e) {
            $msg = UsDiscordMessage::blank();   // unreadable (e.g. hand-edited) definition: show it empty rather than break the page
        }
        return [
            'id' => (int)$r['id'], 'event_id' => (int)$r['event_id'], 'key' => $r['rule_key'], 'name' => (string)$r['name'],
            'enabled' => (int)$r['enabled'] === 1, 'sort' => (int)$r['sort'], 'guild_id' => (string)$r['guild_id'],
            'channel_id' => (string)$r['channel_id'], 'dm_user' => (string)($r['dm_user'] ?? ''),
            'dm_user_info' => preg_match('/^\d{5,20}$/', (string)($r['dm_user'] ?? '')) ? self::cachedOnly('user:' . $r['dm_user']) : null,
            'filters' => UsDiscordTemplate::normalizeFilters(json_decode((string)$r['filters'], true) ?: []),
            'message' => $msg, 'files' => self::filesFor($msg),
            'created_at' => $r['created_at'], 'updated_at' => $r['updated_at'],
        ];
    }

    /** Sample stored for the variable picker / test sends: long strings and lists are cut to fit. */
    private static function encodeSample(array $data): string
    {
        $flags = JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PARTIAL_OUTPUT_ON_ERROR;
        $j = json_encode($data, $flags);
        if ($j !== false && strlen($j) <= self::MAX_SAMPLE_BYTES) return $j;
        foreach ([[20, 1000], [5, 300], [2, 120], [1, 60]] as [$items, $chars]) {
            $j = json_encode(self::prune($data, $items, $chars, 0), $flags);
            if ($j !== false && strlen($j) <= self::MAX_SAMPLE_BYTES) return $j;
        }
        return '{"_note":"sample too large to store"}';
    }

    private static function prune($v, int $items, int $chars, int $depth)
    {
        if (is_object($v)) $v = (array)$v;
        if (is_string($v)) return UsDiscordTemplate::truncate($v, $chars);
        if (!is_array($v)) return $v;
        if ($depth > 8) return null;
        $isList = $v === [] || array_keys($v) === range(0, count($v) - 1);
        if ($isList) $v = array_slice($v, 0, $items);
        foreach ($v as $k => $x) $v[$k] = self::prune($x, $items, $chars, $depth + 1);
        return $v;
    }

    private static function settingsRow(bool $fresh = false): object
    {
        if ($fresh || self::$settingsRow === null) {
            $r = DB::getInstance()->query("SELECT * FROM plg_discord_settings WHERE id = 1")->first();
            self::$settingsRow = $r ?: (object)['bot_token_enc' => null, 'bot_user' => null, 'retention_days' => 90,
                'store_samples' => 1, 'max_file_mb' => 10, 'last_purge_at' => null];
        }
        return self::$settingsRow;
    }

    /** Decrypted bot token, or null. Never returned to a browser or logged. */
    private static function token(): ?string
    {
        $enc = self::settingsRow()->bot_token_enc ?? null;
        if (!$enc) return null;
        $t = spiceDecrypt($enc);
        return is_string($t) && $t !== '' ? $t : null;
    }

    /** Largest upload PHP accepts here (upload_max_filesize / post_max_size), in bytes; 0 = no limit. A proxy (nginx
     *  client_max_body_size) can be lower still; the panel reports a 413 from it separately. */
    public static function phpUploadLimit(): int
    {
        $b = function ($v) {
            $v = trim((string)$v);
            if ($v === '' || $v === '-1' || $v === '0') return 0;
            $n = (float)$v;
            switch (strtolower(substr($v, -1))) { case 'g': $n *= 1024; case 'm': $n *= 1024; case 'k': $n *= 1024; }
            return (int)$n;
        };
        $limits = array_filter([$b(ini_get('upload_max_filesize')), $b(ini_get('post_max_size'))]);
        return $limits ? min($limits) : 0;
    }

    private static function maxFileBytes(): int
    {
        return max(1, (int)self::settingsRow()->max_file_mb) * 1048576;
    }

    private static function cached(string $key, bool $refresh, callable $fetch, int $ttl = self::CACHE_TTL): array
    {
        $db = DB::getInstance();
        if (!$refresh) {
            $c = $db->query("SELECT value FROM plg_discord_cache WHERE ckey = ? AND expires_at > NOW()", [$key])->first();
            if ($c && is_array($v = json_decode((string)$c->value, true))) return $v;
        }
        $t = self::token();
        if ($t === null) throw new RuntimeException('No bot token is set.');
        $v = $fetch(new UsDiscordClient($t));
        $db->query("REPLACE INTO plg_discord_cache (ckey, value, expires_at) VALUES (?, ?, ?)",
            [$key, json_encode($v, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), date('Y-m-d H:i:s', time() + $ttl)]);
        return $v;
    }

    /** A cached value without asking Discord (null when not cached). */
    private static function cachedOnly(string $key): ?array
    {
        $c = DB::getInstance()->query("SELECT value FROM plg_discord_cache WHERE ckey = ? AND expires_at > NOW()", [$key])->first();
        $v = $c ? json_decode((string)$c->value, true) : null;
        return is_array($v) ? $v : null;
    }

    private static function clearCache(): void
    {
        DB::getInstance()->query("DELETE FROM plg_discord_cache");
    }

    /** Log retention without cron: runs at most once a day, piggybacking on usDiscord() calls. */
    private static function maybePurge(): void
    {
        $s = self::settingsRow();
        if ($s->last_purge_at !== null && strtotime((string)$s->last_purge_at) > time() - 86400) return;
        $db = DB::getInstance();
        $db->query("UPDATE plg_discord_settings SET last_purge_at = NOW() WHERE id = 1");
        self::$settingsRow = null;
        $cutoff = date('Y-m-d H:i:s', time() - max(1, (int)$s->retention_days) * 86400);
        for ($i = 0; $i < 20; $i++) {   // at most 10k rows per run, in batches
            $ids = array_map(fn($r) => (int)$r->id, $db->query("SELECT id FROM plg_discord_messages WHERE created_at < ? ORDER BY id LIMIT 500", [$cutoff])->results());
            if (!$ids) break;
            $in = implode(',', $ids);   // integers only
            $db->query("DELETE FROM plg_discord_message_files WHERE message_id IN ($in)");
            $db->query("DELETE FROM plg_discord_messages WHERE id IN ($in)");
        }
        UsDiscordFiles::purgeOrphans();
        $db->query("DELETE FROM plg_discord_cache WHERE expires_at < NOW()");
    }

    private static function botInfo(array $b): array
    {
        return ['id' => (string)$b['id'], 'username' => (string)$b['username'],
                'avatar' => self::cdn('avatars', (string)$b['id'], $b['avatar'] ?? null)];
    }

    private static function cdn(string $kind, string $id, ?string $hash): ?string
    {
        if (!$hash || !preg_match('/^(a_)?[a-f0-9]{32}$/', $hash)) return null;
        return 'https://cdn.discordapp.com/' . $kind . '/' . $id . '/' . $hash . '.png?size=64';
    }

    private static function currentUserId(): ?int
    {
        global $user;
        return isset($user) && is_object($user) && $user->isLoggedIn() ? (int)$user->data()->id : null;
    }

    public static function formatBytes(int $b): string
    {
        return $b >= 1048576 ? round($b / 1048576, 1) . ' MB' : ($b >= 1024 ? round($b / 1024) . ' KB' : $b . ' B');
    }

    /** UserSpice log + Advanced Log (when active). Never pass secrets here. */
    private static function audit(string $event, string $note, string $level = 'notice', array $ctx = []): void
    {
        $uid = self::currentUserId() ?? 0;
        if (function_exists('logger')) logger($uid, 'Discord', $note);
        if (function_exists('log_event')) log_event('discord_' . $event, $ctx, $level, 'discord', $note);
    }
}
