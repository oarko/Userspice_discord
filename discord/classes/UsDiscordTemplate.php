<?php
/**
 * ${variable} templates and rule filters.
 *
 * Templates are plain text substitution only: nothing in a template or in $data is ever evaluated as
 * code, so a user who can edit templates can change wording but cannot run anything.
 *
 *   ${pull_request.title}          dot path into $data (list items by index: ${commits.0.message})
 *   ${pull_request.title|No title} fallback when the value is missing, null or ''
 *   \${not.a.variable}             literal "${not.a.variable}"
 *
 * Built-in variables (a key in $data with the same name wins): ${_event} ${_date} ${_time} ${_iso}
 * ${_timestamp} ${_site}
 */
class UsDiscordTemplate
{
    public const VAR_PATTERN = '/(\\\\)?\$\{\s*([A-Za-z0-9_\-\.]{1,200})\s*(?:\|([^}]*))?\}/';

    /** Adds the built-in ${_...} variables to $data (caller values win). */
    public static function withBuiltins(array $data, string $event): array
    {
        global $settings;
        $now = time();
        $builtins = [
            '_event'     => $event,
            '_date'      => date('Y-m-d', $now),
            '_time'      => date('H:i:s', $now),
            '_iso'       => date('c', $now),
            '_timestamp' => (string)$now,
            '_site'      => isset($settings->site_name) ? html_entity_decode((string)$settings->site_name, ENT_QUOTES, 'UTF-8') : '',
        ];
        return $data + $builtins;
    }

    public static function render(string $tpl, array $data, bool $escapeMarkdown = false): string
    {
        if ($tpl === '' || strpos($tpl, '${') === false) return $tpl;
        return preg_replace_callback(self::VAR_PATTERN, function ($m) use ($data, $escapeMarkdown) {
            if ($m[1] === '\\') {
                return substr($m[0], 1);
            }
            $found = self::lookup($data, $m[2], $exists);
            $val = $exists ? self::stringify($found) : '';
            if ($val === '' && isset($m[3])) {
                return $m[3];              // fallback text is template text, never escaped
            }
            return $escapeMarkdown ? self::escapeMarkdown($val) : $val;
        }, $tpl) ?? $tpl;
    }

    /** Value at a dot path; $exists tells "missing" from null. */
    public static function lookup(array $data, string $path, ?bool &$exists = null)
    {
        $exists = false;
        $cur = $data;
        foreach (explode('.', $path) as $seg) {
            if (is_array($cur) && array_key_exists($seg, $cur)) {
                $cur = $cur[$seg];
            } elseif (is_object($cur) && isset($cur->$seg)) {
                $cur = $cur->$seg;
            } else {
                return null;
            }
        }
        $exists = true;
        return $cur;
    }

    public static function stringify($v): string
    {
        if ($v === null) return '';
        if (is_bool($v)) return $v ? 'true' : 'false';
        if (is_scalar($v)) return (string)$v;
        if ($v instanceof \Stringable) return (string)$v;
        $j = json_encode($v, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PARTIAL_OUTPUT_ON_ERROR);
        return $j === false ? '' : $j;
    }

    /** Escapes Discord markdown so a value is shown literally. */
    public static function escapeMarkdown(string $s): string
    {
        $s = preg_replace('/([\\\\*_~`|>\[\]<@])/', '\\\\$1', $s) ?? $s;
        // Headings / list markers only matter at the start of a line.
        return preg_replace('/^(\s*)([#\-])/m', '$1\\\\$2', $s) ?? $s;
    }

    /** Names of the variables a template uses. */
    public static function variablesIn(string $tpl): array
    {
        preg_match_all(self::VAR_PATTERN, $tpl, $m, PREG_SET_ORDER);
        $out = [];
        foreach ($m as $x) if ($x[1] !== '\\') $out[$x[2]] = true;
        return array_keys($out);
    }

    /**
     * Flattens a sample payload into ['path' => 'example value'] for the variable picker.
     * Lists contribute their first item only (as path.0.*). Limited in depth and count.
     */
    public static function flatten($data, string $prefix = '', int $depth = 0, array &$out = []): array
    {
        if (count($out) >= 400 || $depth > 6) return $out;
        if (is_object($data)) $data = (array)$data;
        if (!is_array($data)) {
            if ($prefix !== '') $out[$prefix] = self::truncate(self::stringify($data), 80);
            return $out;
        }
        if ($data === []) {
            if ($prefix !== '') $out[$prefix] = '';
            return $out;
        }
        $isList = array_keys($data) === range(0, count($data) - 1);
        foreach ($data as $k => $v) {
            if (!preg_match('/^[A-Za-z0-9_\-]{1,100}$/', (string)$k)) continue;
            $p = $prefix === '' ? (string)$k : $prefix . '.' . $k;
            self::flatten($v, $p, $depth + 1, $out);
            if ($isList) break;
        }
        return $out;
    }

    /* ------------------------------------------------------------------ filters */

    public const OPERATORS = [
        'equals'       => 'equals',
        'not_equals'   => 'does not equal',
        'contains'     => 'contains',
        'not_contains' => 'does not contain',
        'starts_with'  => 'starts with',
        'ends_with'    => 'ends with',
        'in'           => 'is one of (comma separated)',
        'not_in'       => 'is not one of (comma separated)',
        'exists'       => 'exists',
        'not_exists'   => 'does not exist',
        'empty'        => 'is empty',
        'not_empty'    => 'is not empty',
        'gt'           => '> (number)',
        'lt'           => '< (number)',
    ];

    /** Normalises a filter definition: ['match' => 'all'|'any', 'conditions' => [[path, op, value, case]]]. */
    public static function normalizeFilters($f): array
    {
        $out = ['match' => 'all', 'conditions' => []];
        if (!is_array($f)) return $out;
        if (($f['match'] ?? '') === 'any') $out['match'] = 'any';
        foreach (array_slice((array)($f['conditions'] ?? []), 0, 25) as $c) {
            if (!is_array($c)) continue;
            $path = trim((string)($c['path'] ?? ''));
            $op = (string)($c['op'] ?? 'equals');
            if ($path === '' || !preg_match('/^[A-Za-z0-9_\-\.]{1,200}$/', $path)) {
                throw new InvalidArgumentException("Filter path '" . self::truncate($path, 40) . "' is not a valid variable path.");
            }
            if (!isset(self::OPERATORS[$op])) throw new InvalidArgumentException("Unknown filter operator '{$op}'.");
            $out['conditions'][] = [
                'path'  => $path,
                'op'    => $op,
                'value' => self::truncate((string)($c['value'] ?? ''), 500),
                'case'  => !empty($c['case']),   // true = case-sensitive
            ];
        }
        return $out;
    }

    /** True when $data passes the filters (no conditions = always passes). */
    public static function passes(array $filters, array $data): bool
    {
        $conds = $filters['conditions'] ?? [];
        if (!$conds) return true;
        $any = ($filters['match'] ?? 'all') === 'any';
        foreach ($conds as $c) {
            $ok = self::condition($c, $data);
            if ($any && $ok) return true;
            if (!$any && !$ok) return false;
        }
        return !$any;
    }

    private static function condition(array $c, array $data): bool
    {
        $raw = self::lookup($data, $c['path'], $exists);
        $val = $exists ? self::stringify($raw) : '';
        $want = (string)$c['value'];
        $cs = !empty($c['case']);
        $norm = fn(string $s) => $cs ? $s : strtolower($s);
        $v = $norm($val);
        $w = $norm($want);
        switch ($c['op']) {
            case 'equals':       return $exists && $v === $w;
            case 'not_equals':   return !$exists || $v !== $w;
            case 'contains':     return $exists && $w !== '' && strpos($v, $w) !== false;
            case 'not_contains': return !$exists || $w === '' || strpos($v, $w) === false;
            case 'starts_with':  return $exists && strncmp($v, $w, strlen($w)) === 0;
            case 'ends_with':    return $exists && ($w === '' || substr($v, -strlen($w)) === $w);
            case 'in':
            case 'not_in':
                $list = array_map(fn($x) => $norm(trim($x)), explode(',', $want));
                $hit = $exists && in_array($v, $list, true);
                return $c['op'] === 'in' ? $hit : !$hit;
            case 'exists':       return $exists;
            case 'not_exists':   return !$exists;
            case 'empty':        return !$exists || $val === '' || $raw === [] ;
            case 'not_empty':    return $exists && $val !== '' && $raw !== [];
            case 'gt':           return $exists && is_numeric($val) && is_numeric($want) && (float)$val > (float)$want;
            case 'lt':           return $exists && is_numeric($val) && is_numeric($want) && (float)$val < (float)$want;
        }
        return false;
    }

    /* ------------------------------------------------- UTF-8 helpers (no mbstring) */

    public static function length(string $s): int
    {
        $n = preg_match_all('/./us', $s);
        return $n === false ? strlen($s) : $n;
    }

    /** Cuts to $max characters, ending with "…" when shortened. */
    public static function truncate(string $s, int $max): string
    {
        if ($max <= 0) return '';
        if (strlen($s) <= $max) return $s;               // byte length ≤ max ⇒ char length ≤ max
        if (self::length($s) <= $max) return $s;
        if (preg_match('/^.{0,' . ($max - 1) . '}/us', $s, $m)) return $m[0] . '…';
        return substr($s, 0, $max - 1) . '…';
    }
}
