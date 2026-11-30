<?php
/**
 * File storage in the database (plg_discord_files + plg_discord_file_chunks).
 *
 * scope 'library' = the file library: uploaded once (admin Files tab, a rule editor, UsDiscord::addFile() /
 *                   defineFile()), identified by a short permanent key such as "logo", and used by any rule as
 *                   an attachment or as an embed image ("file:logo"). Never purged automatically.
 * scope 'call'    = passed to usDiscord() at call time; kept while a logged message references it, so Retry can
 *                   resend exactly the same files. Purged together with the log.
 *
 * Bytes are stored base64 in 256 KB chunks (see UsDiscordSchema). Nothing here checks permissions: that is
 * UsDiscord's / the panel handler's job.
 */
class UsDiscordFiles
{
    private const CHUNK = 262144;   // 256 KB raw per row (≈350 KB base64)

    /** Library keys: lowercase, digits, '-' and '_', at least one letter (so a key never looks like an id), max 64. */
    public const KEY_PATTERN = '/^(?=[a-z0-9_\-]*[a-z])[a-z0-9][a-z0-9_\-]{0,63}$/';

    /** Raster images browsers and Discord both display. SVG is deliberately not here (scripts; Discord won't render it). */
    public const IMAGE_MIMES = ['image/png', 'image/jpeg', 'image/gif', 'image/webp'];

    private const COLS = 'id, scope, fkey, filename, mime, size, sha256, uploaded_by, created_at, updated_at';

    /** Safe display/attachment filename: letters, digits, . _ - only. */
    public static function cleanName(string $name): string
    {
        $name = basename(str_replace('\\', '/', $name));
        $name = preg_replace('/[^A-Za-z0-9._\-]+/', '_', $name) ?? '';
        $name = trim($name, '._');
        if ($name === '') $name = 'file';
        if (strlen($name) > 120) {
            $ext = pathinfo($name, PATHINFO_EXTENSION);
            $name = substr($name, 0, 100) . ($ext !== '' ? '.' . substr($ext, 0, 10) : '');
        }
        return $name;
    }

    public static function detectMime(string $bytes, string $name): string
    {
        if (class_exists('finfo')) {
            $m = (new finfo(FILEINFO_MIME_TYPE))->buffer($bytes);
            if (is_string($m) && preg_match('~^[a-z]+/[A-Za-z0-9.+\-]+$~', $m)) return $m;
        }
        return 'application/octet-stream';
    }

    public static function isImage(string $mime): bool
    {
        return in_array($mime, self::IMAGE_MIMES, true);
    }

    public static function validKey(string $key): bool
    {
        return (bool)preg_match(self::KEY_PATTERN, $key);
    }

    /** A free library key derived from a filename: "Company Logo.png" → "company-logo" (then "-2", "-3", ...). */
    public static function suggestKey(string $filename): string
    {
        $base = strtolower(pathinfo(self::cleanName($filename), PATHINFO_FILENAME));
        $base = trim(preg_replace('/[^a-z0-9]+/', '-', $base) ?? '', '-_');
        $base = substr($base, 0, 56);
        if ($base === '' || !self::validKey($base)) $base = 'file' . ($base !== '' ? '-' . $base : '');
        $base = substr($base, 0, 56);
        $key = $base;
        for ($i = 2; self::byKey($key) !== null; $i++) $key = $base . '-' . $i;
        return $key;
    }

    /**
     * Stores bytes; returns the new file id. Throws on failure.
     * @param string $scope 'library' (needs $key) or 'call'
     */
    public static function store(string $bytes, string $name, string $scope, ?string $key = null, ?string $mime = null, ?int $uid = null): int
    {
        $db = DB::getInstance();
        $scope = $scope === 'library' ? 'library' : 'call';
        if ($scope === 'library' && ($key === null || !self::validKey($key))) throw new InvalidArgumentException('Invalid file key.');
        $name = self::cleanName($name);
        $mime = self::mimeFor($bytes, $name, $mime);
        $now = date('Y-m-d H:i:s');
        $db->beginTransaction();
        try {
            $db->insert('plg_discord_files', [
                'scope' => $scope, 'fkey' => $scope === 'library' ? $key : null, 'filename' => $name,
                'mime' => $mime, 'size' => strlen($bytes), 'sha256' => hash('sha256', $bytes), 'chunks' => 0,
                'uploaded_by' => $uid, 'created_at' => $now, 'updated_at' => $now,
            ]);
            if ($db->error()) {
                throw new RuntimeException(stripos($db->errorString(), 'Duplicate') !== false
                    ? "A file with the key '{$key}' already exists." : 'Could not store file: ' . $db->errorString());
            }
            $id = (int)$db->lastId();
            self::writeChunks($id, $bytes);
            $db->commit();
            return $id;
        } catch (\Throwable $e) {
            if ($db->inTransaction()) $db->rollBack();
            throw $e instanceof RuntimeException ? $e : new RuntimeException('Could not store file.');
        }
    }

    /** Replaces a file's content (same id and key, so every rule using it gets the new version). */
    public static function replace(int $id, string $bytes, string $name, ?string $mime = null): void
    {
        $db = DB::getInstance();
        $name = self::cleanName($name);
        $mime = self::mimeFor($bytes, $name, $mime);
        $db->beginTransaction();
        try {
            $db->query("DELETE FROM plg_discord_file_chunks WHERE file_id = ?", [$id]);
            self::writeChunks($id, $bytes);
            $db->query("UPDATE plg_discord_files SET filename = ?, mime = ?, size = ?, sha256 = ?, updated_at = ? WHERE id = ?",
                [$name, $mime, strlen($bytes), hash('sha256', $bytes), date('Y-m-d H:i:s'), $id]);
            if ($db->error()) throw new RuntimeException('Could not replace file: ' . $db->errorString());
            $db->commit();
        } catch (\Throwable $e) {
            if ($db->inTransaction()) $db->rollBack();
            throw $e instanceof RuntimeException ? $e : new RuntimeException('Could not replace file.');
        }
    }

    /** @return array|null ['id','fkey','filename','mime','size','data'] (data verified against its SHA-256) */
    public static function load(int $id): ?array
    {
        $db = DB::getInstance();
        $f = $db->query("SELECT id, fkey, filename, mime, size, sha256 FROM plg_discord_files WHERE id = ?", [$id])->first();
        if (!$f) return null;
        $data = '';
        // Objects (not first(true)/results(true)): the DB class json-encodes array results.
        foreach ($db->query("SELECT data FROM plg_discord_file_chunks WHERE file_id = ? ORDER BY seq", [$id])->results() as $c) {
            $data .= base64_decode($c->data);
        }
        if (!hash_equals($f->sha256, hash('sha256', $data))) return null;
        return ['id' => (int)$f->id, 'fkey' => $f->fkey, 'filename' => $f->filename, 'mime' => $f->mime, 'size' => (int)$f->size, 'data' => $data];
    }

    /** Metadata of the given ids, in the given order (missing ids are skipped). */
    public static function info(array $ids): array
    {
        $ids = array_values(array_filter(array_map('intval', $ids), fn($i) => $i > 0));
        if (!$ids) return [];
        $rows = DB::getInstance()->query("SELECT " . self::COLS . " FROM plg_discord_files WHERE id IN ("
            . implode(',', array_fill(0, count($ids), '?')) . ")", $ids)->results(true);
        $byId = [];
        foreach ($rows as $r) $byId[(int)$r['id']] = self::shape($r);
        $out = [];
        foreach ($ids as $i) if (isset($byId[$i])) $out[] = $byId[$i];
        return $out;
    }

    public static function byKey(string $key): ?array
    {
        if (!self::validKey($key)) return null;
        $r = DB::getInstance()->query("SELECT " . self::COLS . " FROM plg_discord_files WHERE scope = 'library' AND fkey = ?", [$key])->first(true);
        return $r ? self::shape($r) : null;
    }

    public static function byId(int $id): ?array
    {
        $r = DB::getInstance()->query("SELECT " . self::COLS . " FROM plg_discord_files WHERE id = ?", [$id])->first(true);
        return $r ? self::shape($r) : null;
    }

    /** @return array key => metadata, for the keys that exist */
    public static function byKeys(array $keys): array
    {
        $keys = array_values(array_unique(array_filter(array_map('strval', $keys), [self::class, 'validKey'])));
        if (!$keys) return [];
        $rows = DB::getInstance()->query("SELECT " . self::COLS . " FROM plg_discord_files WHERE scope = 'library' AND fkey IN ("
            . implode(',', array_fill(0, count($keys), '?')) . ")", $keys)->results(true);
        $out = [];
        foreach ($rows as $r) $out[$r['fkey']] = self::shape($r);
        return $out;
    }

    /**
     * Lists files.
     * @param array $f ['scope' => library|call, 'search' => text, 'images' => bool (only displayable images),
     *                  'keys' => null|[keys] (library only: restrict to these)]
     * @return array ['total' => int, 'rows' => [...]]
     */
    public static function listing(array $f = [], int $limit = 50, int $offset = 0): array
    {
        $db = DB::getInstance();
        $w = ['f.scope = ?'];
        $p = [($f['scope'] ?? 'library') === 'call' ? 'call' : 'library'];
        if (isset($f['search']) && trim((string)$f['search']) !== '') {
            $s = '%' . addcslashes(trim((string)$f['search']), '%_\\') . '%';
            $w[] = '(f.fkey LIKE ? OR f.filename LIKE ?)';
            array_push($p, $s, $s);
        }
        if (!empty($f['images'])) {
            $w[] = 'f.mime IN (' . implode(',', array_fill(0, count(self::IMAGE_MIMES), '?')) . ')';
            array_push($p, ...self::IMAGE_MIMES);
        }
        if (array_key_exists('keys', $f) && $f['keys'] !== null) {
            $keys = array_values(array_filter((array)$f['keys'], fn($k) => is_string($k) && self::validKey($k)));
            if (!$keys) return ['total' => 0, 'rows' => []];
            $w[] = 'f.fkey IN (' . implode(',', array_fill(0, count($keys), '?')) . ')';
            array_push($p, ...$keys);
        }
        $where = 'WHERE ' . implode(' AND ', $w);
        $limit = max(1, min(200, $limit));
        $offset = max(0, $offset);
        $total = (int)$db->query("SELECT COUNT(*) AS n FROM plg_discord_files f $where", $p)->first()->n;
        $order = $p[0] === 'library' ? 'f.fkey' : 'f.id DESC';
        $rows = $db->query("SELECT f.id, f.scope, f.fkey, f.filename, f.mime, f.size, f.sha256, f.uploaded_by, f.created_at, f.updated_at,
                                   u.username AS uploaded_by_name,
                                   (SELECT COUNT(*) FROM plg_discord_message_files m WHERE m.file_id = f.id) AS messages
                              FROM plg_discord_files f LEFT JOIN users u ON u.id = f.uploaded_by
                             $where ORDER BY $order LIMIT $limit OFFSET $offset", $p)->results(true);
        return ['total' => $total, 'rows' => array_map(fn($r) => self::shape($r) + [
            'uploaded_by_name' => $r['uploaded_by_name'], 'messages' => (int)$r['messages']], $rows)];
    }

    /** ['library' => ['count', 'bytes'], 'call' => ['count', 'bytes']] */
    public static function stats(): array
    {
        $out = ['library' => ['count' => 0, 'bytes' => 0], 'call' => ['count' => 0, 'bytes' => 0]];
        foreach (DB::getInstance()->query("SELECT scope, COUNT(*) AS n, COALESCE(SUM(size), 0) AS b FROM plg_discord_files GROUP BY scope")->results() as $r) {
            if (isset($out[$r->scope])) $out[$r->scope] = ['count' => (int)$r->n, 'bytes' => (int)$r->b];
        }
        return $out;
    }

    /** Number of logged messages that sent this file (their Retry needs it). */
    public static function messageCount(int $id): int
    {
        return (int)DB::getInstance()->query("SELECT COUNT(*) AS n FROM plg_discord_message_files WHERE file_id = ?", [$id])->first()->n;
    }

    /** Deletes the file and its data. Log entries keep their link rows, so they can tell the file is gone. */
    public static function delete(int $id): void
    {
        $db = DB::getInstance();
        $db->query("DELETE FROM plg_discord_file_chunks WHERE file_id = ?", [$id]);
        $db->query("DELETE FROM plg_discord_files WHERE id = ?", [$id]);
    }

    /** Deletes call files no logged message references any more (library files are never purged). */
    public static function purgeOrphans(): int
    {
        $db = DB::getInstance();
        $ids = $db->query("SELECT f.id FROM plg_discord_files f
                            WHERE f.scope = 'call'
                              AND NOT EXISTS (SELECT 1 FROM plg_discord_message_files m WHERE m.file_id = f.id)
                              AND f.created_at < (NOW() - INTERVAL 1 HOUR)")->results();
        foreach ($ids as $r) self::delete((int)$r->id);
        // Link rows of files that were deleted by hand, once their messages are gone, are removed with the messages.
        return count($ids);
    }

    /* ----------------------------------------------------------------- internals */

    private static function mimeFor(string $bytes, string $name, ?string $mime): string
    {
        return $mime && preg_match('~^[a-z]+/[A-Za-z0-9.+\-]+$~', $mime) ? $mime : self::detectMime($bytes, $name);
    }

    private static function writeChunks(int $id, string $bytes): void
    {
        $db = DB::getInstance();
        $chunks = str_split($bytes, self::CHUNK) ?: [''];
        foreach ($chunks as $i => $c) {
            $db->query("INSERT INTO plg_discord_file_chunks (file_id, seq, data) VALUES (?, ?, ?)", [$id, $i, base64_encode($c)]);
            if ($db->error()) throw new RuntimeException('Could not store file data: ' . $db->errorString());
        }
        $db->query("UPDATE plg_discord_files SET chunks = ? WHERE id = ?", [count($chunks), $id]);
    }

    private static function shape(array $r): array
    {
        return [
            'id' => (int)$r['id'], 'scope' => (string)$r['scope'], 'key' => $r['fkey'] ?? null, 'filename' => (string)$r['filename'],
            'mime' => (string)$r['mime'], 'size' => (int)$r['size'], 'is_image' => self::isImage((string)$r['mime']),
            'sha256' => (string)($r['sha256'] ?? ''), 'uploaded_by' => isset($r['uploaded_by']) ? (int)$r['uploaded_by'] : null,
            'created_at' => $r['created_at'] ?? null, 'updated_at' => $r['updated_at'] ?? null,
        ];
    }
}
