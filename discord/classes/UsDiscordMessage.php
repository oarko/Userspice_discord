<?php
/**
 * A rule's message definition (what the composer edits) and the Discord payload built from it.
 *
 * Definition (stored as JSON in plg_discord_rules.message):
 * [
 *   'content'         => 'text with ${vars}, markdown, links, <:emoji:id>',
 *   'embeds'          => [[ 'title','url','description','color' ('#5865F2'),'author_name','author_url',
 *                           'author_icon','thumbnail','image','footer_text','footer_icon',   (images: https://…,
 *                           attachment://name of a call file, or file:key of a library file)
 *                           'timestamp' ('' | 'now' | '${var}'), 'fields' => [['name','value','inline']] ]],
 *   'poll'            => null | ['question','answers' => [['text','emoji']], 'duration' => hours, 'multiselect' => bool],
 *   'files'           => [library file keys, attached to every message of the rule],
 *   'mentions'        => ['users' => bool, 'roles' => bool, 'everyone' => bool],
 *   'suppress_embeds' => bool,   // no link previews
 *   'silent'          => bool,   // @silent: no push/desktop notification
 *   'escape_vars'     => bool,   // escape Discord markdown inside ${var} values
 * ]
 */
class UsDiscordMessage
{
    // Discord API limits (https://discord.com/developers/docs/resources/message, .../poll)
    public const MAX_CONTENT = 2000;
    public const MAX_EMBEDS = 10;
    public const MAX_EMBED_TOTAL = 6000;
    public const MAX_TITLE = 256;
    public const MAX_DESCRIPTION = 4096;
    public const MAX_FIELDS = 25;
    public const MAX_FIELD_NAME = 256;
    public const MAX_FIELD_VALUE = 1024;
    public const MAX_FOOTER = 2048;
    public const MAX_AUTHOR = 256;
    public const MAX_FILES = 10;
    public const MAX_POLL_QUESTION = 300;
    public const MAX_POLL_ANSWERS = 10;
    public const MAX_POLL_ANSWER = 55;
    public const MAX_POLL_HOURS = 768;   // 32 days

    /** Embed fields that take an image (URL, attachment://name or file:key). */
    public const IMAGE_FIELDS = ['author_icon', 'thumbnail', 'image', 'footer_icon'];

    private const EMBED_KEYS = ['title' => 600, 'url' => 2000, 'description' => 8000, 'color' => 7,
        'author_name' => 600, 'author_url' => 2000, 'author_icon' => 2000, 'thumbnail' => 2000, 'image' => 2000,
        'footer_text' => 4000, 'footer_icon' => 2000, 'timestamp' => 200];

    public static function blank(): array
    {
        return ['content' => '', 'embeds' => [], 'poll' => null, 'files' => [],
                'mentions' => ['users' => false, 'roles' => false, 'everyone' => false],
                'suppress_embeds' => false, 'silent' => false, 'escape_vars' => false];
    }

    /** Validates and normalises a definition. Unknown keys are dropped. Throws InvalidArgumentException. */
    public static function normalize($def): array
    {
        if (is_string($def)) $def = json_decode($def, true);
        if (!is_array($def)) $def = [];
        $out = self::blank();

        $out['content'] = self::tpl($def['content'] ?? '', 4000, 'Message text');

        foreach (array_slice((array)($def['embeds'] ?? []), 0, self::MAX_EMBEDS) as $e) {
            if (!is_array($e)) continue;
            $n = [];
            foreach (self::EMBED_KEYS as $k => $max) {
                $n[$k] = self::tpl($e[$k] ?? '', $max, 'Embed ' . str_replace('_', ' ', $k));
            }
            if ($n['color'] !== '' && !preg_match('/^#[0-9a-fA-F]{6}$/', $n['color'])) {
                throw new InvalidArgumentException('Embed color must look like #5865F2.');
            }
            $n['fields'] = [];
            foreach (array_slice((array)($e['fields'] ?? []), 0, self::MAX_FIELDS) as $f) {
                if (!is_array($f)) continue;
                $n['fields'][] = [
                    'name'   => self::tpl($f['name'] ?? '', 600, 'Field name'),
                    'value'  => self::tpl($f['value'] ?? '', 2000, 'Field value'),
                    'inline' => !empty($f['inline']),
                ];
            }
            $out['embeds'][] = $n;
        }

        $p = $def['poll'] ?? null;
        if (is_array($p) && (trim((string)($p['question'] ?? '')) !== '' || !empty($p['answers']))) {
            $poll = [
                'question'    => self::tpl($p['question'] ?? '', 600, 'Poll question'),
                'answers'     => [],
                'duration'    => max(1, min(self::MAX_POLL_HOURS, (int)($p['duration'] ?? 24))),
                'multiselect' => !empty($p['multiselect']),
            ];
            foreach (array_slice((array)($p['answers'] ?? []), 0, self::MAX_POLL_ANSWERS) as $a) {
                if (!is_array($a)) continue;
                $poll['answers'][] = ['text' => self::tpl($a['text'] ?? '', 200, 'Poll answer'),
                                      'emoji' => self::tpl($a['emoji'] ?? '', 100, 'Poll answer emoji')];
            }
            $out['poll'] = $poll;
        }

        $files = [];
        foreach ((array)($def['files'] ?? []) as $key) {
            if (!is_string($key) || !UsDiscordFiles::validKey($key)) {
                throw new InvalidArgumentException('Attachments must be file library keys (a-z, 0-9, - and _).');
            }
            $files[] = $key;
        }
        $files = array_values(array_unique($files));
        if (count($files) > self::MAX_FILES) throw new InvalidArgumentException('A message can carry at most 10 files.');
        $out['files'] = $files;

        $m = (array)($def['mentions'] ?? []);
        foreach (['users', 'roles', 'everyone'] as $k) $out['mentions'][$k] = !empty($m[$k]);
        foreach (['suppress_embeds', 'silent', 'escape_vars'] as $k) $out[$k] = !empty($def[$k]);
        return $out;
    }

    /**
     * Builds the Discord "create message" payload.
     * @param array $attachments the files sent with it, in upload order (files[0], files[1], ...): each a filename
     *                           string or ['filename' => .., 'key' => library key|null]. "file:key" in an embed image
     *                           field becomes attachment://<that file's filename>; an unknown key drops the image.
     * @throws RuntimeException when the result can't be sent (empty, too large, ...)
     */
    public static function build(array $def, array $data, array $attachments = []): array
    {
        $fileNames = [];
        $byKey = [];
        foreach (array_values($attachments) as $a) {
            $n = is_array($a) ? (string)($a['filename'] ?? '') : (string)$a;
            $fileNames[] = $n;
            if (is_array($a) && !empty($a['key'])) $byKey[(string)$a['key']] = $n;
        }
        $esc = !empty($def['escape_vars']);
        $r = fn(string $t) => trim(UsDiscordTemplate::render($t, $data, $esc));
        $plain = fn(string $t) => trim(UsDiscordTemplate::render($t, $data, false));   // URLs, colors: never escaped
        $cut = [UsDiscordTemplate::class, 'truncate'];
        $payload = [];

        $content = $r($def['content'] ?? '');
        if ($content !== '') $payload['content'] = $cut($content, self::MAX_CONTENT);

        $embeds = [];
        foreach ((array)($def['embeds'] ?? []) as $e) {
            $x = [];
            if (($t = $r($e['title'] ?? '')) !== '') $x['title'] = $cut($t, self::MAX_TITLE);
            if (($u = self::url($plain($e['url'] ?? ''))) !== null) $x['url'] = $u;
            if (($d = $r($e['description'] ?? '')) !== '') $x['description'] = $cut($d, self::MAX_DESCRIPTION);
            if (($c = $plain($e['color'] ?? '')) !== '' && preg_match('/^#?([0-9a-fA-F]{6})$/', $c, $cm)) $x['color'] = hexdec($cm[1]);
            if (($an = $r($e['author_name'] ?? '')) !== '') {
                $x['author'] = ['name' => $cut($an, self::MAX_AUTHOR)];
                if (($au = self::url($plain($e['author_url'] ?? ''))) !== null) $x['author']['url'] = $au;
                if (($ai = self::url($plain($e['author_icon'] ?? ''), $byKey)) !== null) $x['author']['icon_url'] = $ai;
            }
            if (($th = self::url($plain($e['thumbnail'] ?? ''), $byKey)) !== null) $x['thumbnail'] = ['url' => $th];
            if (($im = self::url($plain($e['image'] ?? ''), $byKey)) !== null) $x['image'] = ['url' => $im];
            if (($ft = $r($e['footer_text'] ?? '')) !== '') {
                $x['footer'] = ['text' => $cut($ft, self::MAX_FOOTER)];
                if (($fi = self::url($plain($e['footer_icon'] ?? ''), $byKey)) !== null) $x['footer']['icon_url'] = $fi;
            }
            $ts = trim((string)($e['timestamp'] ?? ''));
            if ($ts === 'now') {
                $x['timestamp'] = gmdate('Y-m-d\TH:i:s\Z');
            } elseif ($ts !== '') {
                $tv = $plain($ts);
                $unix = ctype_digit($tv) ? (int)$tv : strtotime($tv);
                if ($unix) $x['timestamp'] = gmdate('Y-m-d\TH:i:s\Z', $unix);
            }
            $fields = [];
            foreach ((array)($e['fields'] ?? []) as $f) {
                $fn = $r($f['name'] ?? '');
                $fv = $r($f['value'] ?? '');
                if ($fn === '' && $fv === '') continue;
                // Discord requires both; a zero-width space keeps a half-filled field valid.
                $fields[] = ['name' => $fn === '' ? "\u{200B}" : $cut($fn, self::MAX_FIELD_NAME),
                             'value' => $fv === '' ? "\u{200B}" : $cut($fv, self::MAX_FIELD_VALUE),
                             'inline' => !empty($f['inline'])];
            }
            if ($fields) $x['fields'] = $fields;
            // An embed with only a color/url is rejected by Discord, so skip it.
            if (array_intersect_key($x, array_flip(['title', 'description', 'author', 'thumbnail', 'image', 'footer', 'fields']))) {
                $embeds[] = $x;
            }
        }
        if ($embeds) {
            $embeds = self::fitEmbeds($embeds);
            $payload['embeds'] = $embeds;
        }

        $p = $def['poll'] ?? null;
        if (is_array($p)) {
            $q = $r($p['question'] ?? '');
            $answers = [];
            foreach ((array)($p['answers'] ?? []) as $a) {
                $t = $r($a['text'] ?? '');
                $emoji = self::pollEmoji($plain($a['emoji'] ?? ''));
                if ($t === '' && $emoji === null) continue;
                $media = [];
                if ($t !== '') $media['text'] = $cut($t, self::MAX_POLL_ANSWER);
                if ($emoji !== null) $media['emoji'] = $emoji;
                $answers[] = ['poll_media' => $media];
            }
            if ($q !== '' && $answers) {
                $payload['poll'] = [
                    'question' => ['text' => $cut($q, self::MAX_POLL_QUESTION)],
                    'answers' => $answers,
                    'duration' => (int)$p['duration'],
                    'allow_multiselect' => !empty($p['multiselect']),
                    'layout_type' => 1,
                ];
            } elseif ($q !== '' || $answers) {
                throw new RuntimeException('Poll needs a question and at least one answer.');
            }
        }

        if ($fileNames) {
            $payload['attachments'] = [];
            foreach (array_values($fileNames) as $i => $n) $payload['attachments'][] = ['id' => $i, 'filename' => $n];
        }

        if (!isset($payload['content']) && !isset($payload['embeds']) && !isset($payload['poll']) && !$fileNames) {
            throw new RuntimeException('The message is empty after filling in the variables.');
        }

        $m = (array)($def['mentions'] ?? []);
        $parse = [];
        if (!empty($m['users'])) $parse[] = 'users';
        if (!empty($m['roles'])) $parse[] = 'roles';
        if (!empty($m['everyone'])) $parse[] = 'everyone';
        $payload['allowed_mentions'] = ['parse' => $parse];   // [] = nothing pings, even if $data contains @everyone

        $flags = 0;
        if (!empty($def['suppress_embeds'])) $flags |= 4;
        if (!empty($def['silent'])) $flags |= 4096;
        if ($flags) $payload['flags'] = $flags;
        return $payload;
    }

    /**
     * Library files a definition uses: ['attach' => keys in its attachment list, 'embed' => keys used as
     * "file:key" in embed image fields (not also attached), 'dynamic' => true when an image field builds its
     * key from a ${variable}]. With $data, templated references are resolved too; without, only literal ones count.
     */
    public static function fileKeys(array $def, ?array $data = null): array
    {
        $attach = array_values(array_filter((array)($def['files'] ?? []), 'is_string'));
        $embed = [];
        $dynamic = false;
        foreach ((array)($def['embeds'] ?? []) as $e) {
            foreach (self::IMAGE_FIELDS as $k) {
                $v = trim((string)($e[$k] ?? ''));
                if (stripos($v, 'file:') !== 0) continue;
                if (strpos($v, '${') !== false) {
                    $dynamic = true;
                    if ($data === null) continue;
                    $v = trim(UsDiscordTemplate::render($v, $data, false));
                }
                $key = substr($v, 5);
                if (UsDiscordFiles::validKey($key) && !in_array($key, $attach, true)) $embed[$key] = true;
            }
        }
        return ['attach' => $attach, 'embed' => array_keys($embed), 'dynamic' => $dynamic];
    }

    /** Variables used anywhere in a definition (for "missing variable" hints in the UI). */
    public static function variables(array $def): array
    {
        $all = [];
        array_walk_recursive($def, function ($v) use (&$all) {
            if (is_string($v)) foreach (UsDiscordTemplate::variablesIn($v) as $x) $all[$x] = true;
        });
        return array_keys($all);
    }

    /* ----------------------------------------------------------------- helpers */

    private static function tpl($v, int $max, string $label): string
    {
        if (!is_string($v) && !is_numeric($v)) $v = '';
        $v = str_replace("\r\n", "\n", (string)$v);
        if (UsDiscordTemplate::length($v) > $max) {
            throw new InvalidArgumentException("{$label} is too long (max {$max} characters).");
        }
        return $v;
    }

    /**
     * http(s) URL; for image fields ($files !== null) also attachment://name and file:key (→ attachment://, via $files
     * key => filename). Anything else is dropped (Discord rejects the whole message for one bad URL).
     */
    private static function url(string $u, ?array $files = null): ?string
    {
        if ($u === '') return null;
        if ($files !== null) {
            if (preg_match('~^attachment://[A-Za-z0-9._\-]{1,255}$~', $u)) return $u;
            if (stripos($u, 'file:') === 0) {
                $key = substr($u, 5);
                return isset($files[$key]) ? 'attachment://' . $files[$key] : null;
            }
        }
        // "arraybytes.com/page" → "https://arraybytes.com/page" (Discord needs the scheme and would drop it otherwise)
        if (preg_match('~^(?:[a-z0-9](?:[a-z0-9\-]*[a-z0-9])?\.)+[a-z]{2,}(?::\d+)?(?:[/?#]\S*)?$~i', $u)) $u = 'https://' . $u;
        if (strlen($u) > 2000 || !preg_match('~^https?://~i', $u) || filter_var($u, FILTER_VALIDATE_URL) === false) return null;
        return $u;
    }

    /** "<:name:id>" / "<a:name:id>" / "id" → ['id' => ...]; a unicode emoji → ['name' => ...]. */
    private static function pollEmoji(string $e): ?array
    {
        $e = trim($e);
        if ($e === '') return null;
        if (preg_match('/^<a?:[A-Za-z0-9_~]{1,32}:(\d{5,20})>$/', $e, $m)) return ['id' => $m[1]];
        if (preg_match('/^\d{5,20}$/', $e)) return ['id' => $e];
        if (UsDiscordTemplate::length($e) <= 8 && !preg_match('/[A-Za-z0-9<>:]/', $e)) return ['name' => $e];
        return null;
    }

    /** Keeps the combined embed text under Discord's 6000-character limit by shortening descriptions. */
    private static function fitEmbeds(array $embeds): array
    {
        $len = fn(?string $s) => $s === null ? 0 : UsDiscordTemplate::length($s);
        $total = function (array $es) use ($len) {
            $n = 0;
            foreach ($es as $e) {
                $n += $len($e['title'] ?? null) + $len($e['description'] ?? null) + $len($e['footer']['text'] ?? null)
                    + $len($e['author']['name'] ?? null);
                foreach ($e['fields'] ?? [] as $f) $n += $len($f['name']) + $len($f['value']);
            }
            return $n;
        };
        $over = $total($embeds) - self::MAX_EMBED_TOTAL;
        for ($i = count($embeds) - 1; $over > 0 && $i >= 0; $i--) {
            if (!isset($embeds[$i]['description'])) continue;
            $cur = $len($embeds[$i]['description']);
            $keep = max(0, $cur - $over - 1);
            $embeds[$i]['description'] = UsDiscordTemplate::truncate($embeds[$i]['description'], max(1, $keep));
            $over = $total($embeds) - self::MAX_EMBED_TOTAL;
        }
        if ($over > 0) throw new RuntimeException('The embeds are longer than Discord allows (6000 characters in total).');
        return $embeds;
    }
}
