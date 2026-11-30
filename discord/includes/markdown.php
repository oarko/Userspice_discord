<?php
/**
 * Tiny Markdown → HTML for the plugin's own DOCS.md (headings, paragraphs, lists, tables, fenced code,
 * inline code, bold, links). Everything is HTML-escaped first; only the generated tags are markup.
 */
if (!function_exists('usd_markdown')) {
    function usd_markdown(string $md): string
    {
        $esc = fn(string $s) => htmlspecialchars($s, ENT_QUOTES, 'UTF-8');
        $inline = function (string $s) use ($esc): string {
            $parts = preg_split('/(`[^`]+`)/', $s, -1, PREG_SPLIT_DELIM_CAPTURE) ?: [$s];
            $out = '';
            foreach ($parts as $p) {
                if (strlen($p) > 1 && $p[0] === '`' && substr($p, -1) === '`') { $out .= '<code>' . $esc(substr($p, 1, -1)) . '</code>'; continue; }
                $t = $esc($p);
                $t = preg_replace('/\*\*(.+?)\*\*/', '<strong>$1</strong>', $t);
                $t = preg_replace_callback('/\[([^\]]+)\]\((https?:\/\/[^\s)]+|#[A-Za-z0-9_\-]+)\)/', fn($m) => '<a href="' . $m[2] . '" target="_blank" rel="noopener">' . $m[1] . '</a>', $t);
                $out .= $t;
            }
            return $out;
        };
        $lines = preg_split('/\r?\n/', $md);
        $html = '';
        $para = [];
        $list = null;
        $flush = function () use (&$para, &$html, &$list, $inline) {
            if ($para) { $html .= '<p>' . $inline(implode(' ', $para)) . '</p>'; $para = []; }
            if ($list) { $html .= "</{$list}>"; $list = null; }
        };
        for ($i = 0, $n = count($lines); $i < $n; $i++) {
            $l = $lines[$i];
            if (preg_match('/^```/', $l)) {
                $flush();
                $code = [];
                for ($i++; $i < $n && !preg_match('/^```/', $lines[$i]); $i++) $code[] = $lines[$i];
                $html .= '<pre class="bg-body-tertiary border rounded p-2 small"><code>' . $esc(implode("\n", $code)) . '</code></pre>';
                continue;
            }
            if (preg_match('/^(#{1,4})\s+(.*)$/', $l, $m)) {
                $flush();
                $lvl = strlen($m[1]) + 2;
                $id = trim(preg_replace('/[^a-z0-9]+/', '-', strtolower($m[2])), '-');
                $html .= "<h{$lvl} id=\"usd-{$id}\" class=\"mt-4\">" . $inline($m[2]) . "</h{$lvl}>";
                continue;
            }
            if (preg_match('/^\|(.+)\|\s*$/', $l) && isset($lines[$i + 1]) && preg_match('/^\|[\s:\-|]+\|\s*$/', $lines[$i + 1])) {
                $flush();
                // Cells split on unescaped pipes; "\|" is a literal pipe.
                $cells = fn($row) => array_map(fn($c) => str_replace('\\|', '|', trim($c)), preg_split('/(?<!\\\\)\\|/', trim(trim($row), '|')));
                $html .= '<div class="table-responsive"><table class="table table-sm table-bordered small"><thead><tr>';
                foreach ($cells($l) as $c) $html .= '<th>' . $inline($c) . '</th>';
                $html .= '</tr></thead><tbody>';
                for ($i += 2; $i < $n && preg_match('/^\|(.+)\|\s*$/', $lines[$i]); $i++) {
                    $html .= '<tr>';
                    foreach ($cells($lines[$i]) as $c) $html .= '<td>' . $inline($c) . '</td>';
                    $html .= '</tr>';
                }
                $i--;
                $html .= '</tbody></table></div>';
                continue;
            }
            if (preg_match('/^\s*([-*]|\d+\.)\s+(.*)$/', $l, $m)) {
                if ($para) { $html .= '<p>' . $inline(implode(' ', $para)) . '</p>'; $para = []; }
                $type = ctype_digit($m[1][0]) ? 'ol' : 'ul';
                if ($list !== $type) { if ($list) $html .= "</{$list}>"; $html .= "<{$type}>"; $list = $type; }
                $item = $m[2];
                // Indented lines right after an item continue it (wrapped list items).
                while (isset($lines[$i + 1]) && preg_match('/^\s{2,}\S/', $lines[$i + 1]) && !preg_match('/^\s*([-*]|\d+\.)\s+/', $lines[$i + 1])) {
                    $item .= ' ' . trim($lines[++$i]);
                }
                $html .= '<li>' . $inline($item) . '</li>';
                continue;
            }
            if (trim($l) === '' || preg_match('/^---+$/', $l)) { $flush(); continue; }
            if ($list) { $html .= "</{$list}>"; $list = null; }
            $para[] = trim(ltrim($l, '> '));
        }
        $flush();
        return $html;
    }
}
