<?php
/**
 * Discord plugin schema. Idempotent: safe to run on every install / activate / update.
 *
 * Files are stored base64-encoded in 256 KB chunks (plg_discord_file_chunks) so a single row stays far
 * below max_allowed_packet on every common MySQL/MariaDB setup (some hosts still run 1-4 MB), and so the
 * DB class's result arrays (json_encode'd internally) never see raw binary.
 */
class UsDiscordSchema
{
    public const VERSION = 3;

    /** @return string[] error strings (empty on success) */
    public static function apply(DB $db): array
    {
        $errors = [];
        $q = function (string $sql) use ($db, &$errors) {
            $db->query($sql);
            if ($db->error()) $errors[] = $db->errorString();
        };
        $opts = "ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci";

        $q("CREATE TABLE IF NOT EXISTS `plg_discord_settings` (
            `id`             int(11)      NOT NULL,
            `bot_token_enc`  text         NULL,
            `bot_user`       text         NULL,
            `retention_days` int(11)      NOT NULL DEFAULT 90,
            `store_samples`  tinyint(1)   NOT NULL DEFAULT 1,
            `max_file_mb`    int(11)      NOT NULL DEFAULT 10,
            `last_purge_at`  datetime     NULL,
            `schema_version` int(11)      NOT NULL DEFAULT 0,
            PRIMARY KEY (`id`)
        ) $opts");
        $q("INSERT IGNORE INTO `plg_discord_settings` (`id`) VALUES (1)");

        $q("CREATE TABLE IF NOT EXISTS `plg_discord_events` (
            `id`                int(11)      NOT NULL AUTO_INCREMENT,
            `name`              varchar(100) NOT NULL,
            `description`       varchar(255) NOT NULL DEFAULT '',
            `status`            varchar(12)  NOT NULL DEFAULT 'active',
            `variables`         mediumtext   NULL,
            `sample`            mediumtext   NULL,
            `defined_in_code`   tinyint(1)   NOT NULL DEFAULT 0,
            `trigger_count`     int(11)      NOT NULL DEFAULT 0,
            `last_triggered_at` datetime     NULL,
            `created_at`        datetime     NOT NULL,
            `updated_at`        datetime     NOT NULL,
            PRIMARY KEY (`id`),
            UNIQUE KEY `name_uq` (`name`)
        ) $opts");

        $q("CREATE TABLE IF NOT EXISTS `plg_discord_rules` (
            `id`         int(11)      NOT NULL AUTO_INCREMENT,
            `event_id`   int(11)      NOT NULL,
            `rule_key`   varchar(100) NULL,
            `name`       varchar(100) NOT NULL DEFAULT '',
            `enabled`    tinyint(1)   NOT NULL DEFAULT 1,
            `sort`       int(11)      NOT NULL DEFAULT 0,
            `guild_id`   varchar(20)  NOT NULL DEFAULT '',
            `channel_id` varchar(20)  NOT NULL DEFAULT '',
            `filters`    mediumtext   NULL,
            `message`    mediumtext   NULL,
            `created_at` datetime     NOT NULL,
            `updated_at` datetime     NOT NULL,
            PRIMARY KEY (`id`),
            KEY `event_idx` (`event_id`),
            UNIQUE KEY `event_key_uq` (`event_id`, `rule_key`)
        ) $opts");

        $q("CREATE TABLE IF NOT EXISTS `plg_discord_files` (
            `id`         int(11)      NOT NULL AUTO_INCREMENT,
            `scope`      varchar(10)  NOT NULL DEFAULT 'call',
            `rule_id`    int(11)      NULL,
            `filename`   varchar(255) NOT NULL,
            `mime`       varchar(100) NOT NULL DEFAULT 'application/octet-stream',
            `size`       int(11)      NOT NULL DEFAULT 0,
            `sha256`     char(64)     NOT NULL,
            `chunks`     int(11)      NOT NULL DEFAULT 0,
            `created_at` datetime     NOT NULL,
            PRIMARY KEY (`id`),
            KEY `rule_idx` (`rule_id`),
            KEY `scope_idx` (`scope`)
        ) $opts");

        $q("CREATE TABLE IF NOT EXISTS `plg_discord_file_chunks` (
            `file_id` int(11)  NOT NULL,
            `seq`     int(11)  NOT NULL,
            `data`    longtext CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
            PRIMARY KEY (`file_id`, `seq`)
        ) $opts");

        $q("CREATE TABLE IF NOT EXISTS `plg_discord_messages` (
            `id`                 int(11)      NOT NULL AUTO_INCREMENT,
            `event_id`           int(11)      NULL,
            `event_name`         varchar(100) NOT NULL DEFAULT '',
            `rule_id`            int(11)      NULL,
            `rule_name`          varchar(100) NOT NULL DEFAULT '',
            `guild_id`           varchar(20)  NOT NULL DEFAULT '',
            `channel_id`         varchar(20)  NOT NULL DEFAULT '',
            `payload`            mediumtext   NULL,
            `status`             varchar(10)  NOT NULL DEFAULT 'pending',
            `attempts`           int(11)      NOT NULL DEFAULT 0,
            `http_status`        int(11)      NULL,
            `error`              varchar(500) NULL,
            `discord_message_id` varchar(20)  NULL,
            `source`             varchar(10)  NOT NULL DEFAULT 'call',
            `user_id`            int(11)      NULL,
            `created_at`         datetime     NOT NULL,
            `last_attempt_at`    datetime     NULL,
            `sent_at`            datetime     NULL,
            PRIMARY KEY (`id`),
            KEY `created_idx` (`created_at`),
            KEY `status_idx` (`status`),
            KEY `event_idx` (`event_name`)
        ) $opts");

        $q("CREATE TABLE IF NOT EXISTS `plg_discord_message_files` (
            `message_id` int(11) NOT NULL,
            `file_id`    int(11) NOT NULL,
            `position`   int(11) NOT NULL DEFAULT 0,
            PRIMARY KEY (`message_id`, `file_id`),
            KEY `file_idx` (`file_id`)
        ) $opts");

        $q("CREATE TABLE IF NOT EXISTS `plg_discord_cache` (
            `ckey`       varchar(100) NOT NULL,
            `value`      mediumtext   NULL,
            `expires_at` datetime     NOT NULL,
            PRIMARY KEY (`ckey`)
        ) $opts");

        // ---- schema 2: file library (keys). Columns are checked first: MySQL has no ADD COLUMN IF NOT EXISTS.
        $addCol = function (string $table, string $col, string $ddl) use ($db, $q) {
            if (!$db->query("SHOW COLUMNS FROM `{$table}` LIKE '{$col}'")->count()) $q("ALTER TABLE `{$table}` ADD COLUMN {$ddl}");
        };
        $addCol('plg_discord_files', 'fkey', "`fkey` varchar(64) NULL AFTER `scope`");
        $addCol('plg_discord_files', 'uploaded_by', "`uploaded_by` int(11) NULL");
        $addCol('plg_discord_files', 'updated_at', "`updated_at` datetime NULL");
        if (!$db->query("SHOW INDEX FROM `plg_discord_files` WHERE Key_name = 'fkey_uq'")->count()) {
            $q("ALTER TABLE `plg_discord_files` ADD UNIQUE KEY `fkey_uq` (`fkey`)");
        }
        if (!$errors) $errors = array_merge($errors, self::migrateRuleFiles($db));

        // ---- schema 3: direct messages + log events
        // dm_user: a Discord user id, or a ${variable} that holds one (rules). The message log keeps the resolved id.
        $addCol('plg_discord_rules', 'dm_user', "`dm_user` varchar(150) NOT NULL DEFAULT '' AFTER `channel_id`");
        $addCol('plg_discord_messages', 'dm_user_id', "`dm_user_id` varchar(20) NULL AFTER `channel_id`");
        $addCol('plg_discord_settings', 'log_events', "`log_events` text NULL");
        // Throttle state of each watched UserSpice log type (see UsDiscordLogEvents).
        $q("CREATE TABLE IF NOT EXISTS `plg_discord_log_state` (
            `logtype`      varchar(100) NOT NULL,
            `pending`      int(11)      NOT NULL DEFAULT 0,
            `first_at`     datetime     NULL,
            `ips`          text         NULL,
            `last_entry`   mediumtext   NULL,
            `last_sent_at` datetime     NULL,
            PRIMARY KEY (`logtype`)
        ) $opts");

        // Later columns go here the same way ($addCol).

        if (!$errors) {
            $q("UPDATE plg_discord_settings SET schema_version = " . (int)self::VERSION . " WHERE id = 1");
        }
        return $errors;
    }

    /**
     * Schema 1 kept uploads per rule (scope 'rule', referenced by id). Schema 2 has one library referenced by key:
     * every rule file becomes a library file, and rules reference it by key ("attachment://name" in embeds becomes
     * "file:key"). Idempotent: only numeric references are converted.
     */
    private static function migrateRuleFiles(DB $db): array
    {
        $errors = [];
        $keyOf = [];   // file id => key
        foreach ($db->query("SELECT id, filename, rule_id FROM plg_discord_files WHERE scope = 'rule'")->results() as $f) {
            $key = UsDiscordFiles::suggestKey((string)$f->filename);
            $db->query("UPDATE plg_discord_files SET scope = 'library', fkey = ?, updated_at = created_at WHERE id = ?", [$key, (int)$f->id]);
            if ($db->error()) { $errors[] = $db->errorString(); continue; }
            $keyOf[(int)$f->id] = $key;
        }
        $db->query("UPDATE plg_discord_files SET updated_at = created_at WHERE updated_at IS NULL");
        foreach ($db->query("SELECT id, message FROM plg_discord_rules")->results() as $r) {
            $msg = json_decode((string)$r->message, true);
            if (!is_array($msg) || empty($msg['files'])) continue;
            $byName = [];
            $files = [];
            foreach ((array)$msg['files'] as $ref) {
                if (is_int($ref) || ctype_digit((string)$ref)) {
                    $id = (int)$ref;
                    $key = $keyOf[$id] ?? $db->query("SELECT fkey FROM plg_discord_files WHERE id = ? AND scope = 'library'", [$id])->first()->fkey ?? null;
                    if ($key === null) continue;
                    $name = $db->query("SELECT filename FROM plg_discord_files WHERE id = ?", [$id])->first()->filename ?? null;
                    if ($name !== null) $byName[$name] = $key;
                    $files[] = $key;
                } else {
                    $files[] = (string)$ref;
                }
            }
            $msg['files'] = array_values(array_unique($files));
            foreach ((array)($msg['embeds'] ?? []) as $i => $e) {
                foreach (['author_icon', 'thumbnail', 'image', 'footer_icon'] as $k) {
                    $v = trim((string)($e[$k] ?? ''));
                    if (strpos($v, 'attachment://') === 0 && isset($byName[substr($v, 13)])) $msg['embeds'][$i][$k] = 'file:' . $byName[substr($v, 13)];
                }
            }
            $db->query("UPDATE plg_discord_rules SET message = ? WHERE id = ?", [json_encode($msg, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), (int)$r->id]);
            if ($db->error()) $errors[] = $db->errorString();
        }
        return $errors;
    }

    public static function isCurrent(DB $db): bool
    {
        if (!$db->tableExists('plg_discord_settings')) return false;
        $r = $db->query("SELECT schema_version FROM plg_discord_settings WHERE id = 1")->first();
        return $r && (int)$r->schema_version >= self::VERSION;
    }
}
