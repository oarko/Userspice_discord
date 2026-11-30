<?php
/**
 * Minimal Discord REST client (bot token transport).
 *
 * Only talks to the fixed host discord.com, so no URL from settings, rules or $data ever reaches curl
 * (no SSRF surface). The token is passed in by UsDiscord, which keeps it encrypted at rest.
 * Another transport (e.g. channel webhook URLs) can be added later next to this class.
 */
class UsDiscordClient
{
    public const API = 'https://discord.com/api/v10';
    public const VERSION = '0.1.0';

    private string $token;

    public function __construct(string $botToken)
    {
        $this->token = $botToken;
    }

    /**
     * @param array|null $json   JSON body
     * @param array      $files  [['name' => 'a.png', 'mime' => 'image/png', 'data' => bytes], ...] (multipart)
     * @return array ['status' => int (0 = network error), 'body' => array|null, 'error' => string,
     *                'retry_after' => float|null, 'retriable' => bool]
     */
    public function request(string $method, string $path, ?array $json = null, array $files = []): array
    {
        if (!preg_match('~^/[A-Za-z0-9/@_\-]+$~', $path)) {
            return self::result(0, null, 'Invalid API path.', null, false);
        }
        $ch = curl_init();
        $headers = [
            'Authorization: Bot ' . $this->token,
            'User-Agent: DiscordBot (https://userspice.com, ' . self::VERSION . ')',
        ];
        curl_setopt_array($ch, [
            CURLOPT_URL            => self::API . $path,
            CURLOPT_CUSTOMREQUEST  => $method,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_HEADER         => true,
            CURLOPT_CONNECTTIMEOUT => 5,
            CURLOPT_TIMEOUT        => 20,
            CURLOPT_SSL_VERIFYPEER => true,
            CURLOPT_SSL_VERIFYHOST => 2,
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_PROTOCOLS      => CURLPROTO_HTTPS,
        ]);
        if ($files) {
            $post = ['payload_json' => json_encode($json ?? new stdClass(), JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE)];
            foreach (array_values($files) as $i => $f) {
                $post["files[{$i}]"] = new CURLStringFile($f['data'], (string)($f['filename'] ?? $f['name'] ?? ('file' . $i)), $f['mime'] ?: 'application/octet-stream');
            }
            curl_setopt($ch, CURLOPT_POSTFIELDS, $post);   // curl sets the multipart boundary header
        } elseif ($json !== null) {
            $headers[] = 'Content-Type: application/json';
            curl_setopt($ch, CURLOPT_POSTFIELDS, json_encode($json, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));
        }
        curl_setopt($ch, CURLOPT_HTTPHEADER, $headers);

        $raw = curl_exec($ch);
        if ($raw === false) {
            $err = curl_error($ch);
            return self::result(0, null, 'Could not reach Discord: ' . $err, null, true);
        }
        $status = (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        $hsize = (int)curl_getinfo($ch, CURLINFO_HEADER_SIZE);
        $rawHeaders = substr($raw, 0, $hsize);
        $body = json_decode(substr($raw, $hsize), true);
        $body = is_array($body) ? $body : null;

        if ($status >= 200 && $status < 300) {
            return self::result($status, $body, '', null, false);
        }

        $retryAfter = null;
        if ($status === 429) {
            $retryAfter = isset($body['retry_after']) ? (float)$body['retry_after'] : null;
            if ($retryAfter === null && preg_match('/^retry-after:\s*([\d.]+)/mi', $rawHeaders, $m)) $retryAfter = (float)$m[1];
        }
        return self::result($status, $body, self::describe($status, $body), $retryAfter, $status === 429 || $status >= 500);
    }

    private static function result(int $status, ?array $body, string $error, ?float $retryAfter, bool $retriable): array
    {
        return compact('status', 'body', 'error') + ['retry_after' => $retryAfter, 'retriable' => $retriable];
    }

    /** Human-readable error, including Discord's nested field errors. Never includes the token. */
    public static function describe(int $status, ?array $body): string
    {
        $hints = [
            401 => 'The bot token is invalid or was reset.',
            403 => 'The bot is missing permissions in this channel (View Channel, Send Messages, Embed Links, Attach Files, Send Polls).',
            404 => 'Channel or server not found, or the bot is not in that server.',
            413 => 'The files are too large for this server.',
            429 => 'Rate limited by Discord.',
        ];
        $msg = $body['message'] ?? ($hints[$status] ?? 'Discord returned HTTP ' . $status . '.');
        if (isset($hints[$status]) && isset($body['message'])) $msg .= ' — ' . $hints[$status];
        if (isset($body['code'])) $msg .= ' (code ' . (int)$body['code'] . ')';
        $codeHints = [
            50007 => 'Discord refused the direct message: the user shares no server with the bot, has blocked it, or does not allow DMs from server members (Privacy Settings of the shared server).',
            50278 => 'Discord refused the direct message: the user does not accept DMs from this bot.',
        ];
        if (isset($body['code'], $codeHints[(int)$body['code']])) $msg .= ' — ' . $codeHints[(int)$body['code']];
        if (isset($body['errors']) && is_array($body['errors'])) {
            $details = [];
            $walk = function ($node, string $path) use (&$walk, &$details) {
                if (!is_array($node)) return;
                if (isset($node['_errors']) && is_array($node['_errors'])) {
                    foreach ($node['_errors'] as $e) $details[] = ltrim($path, '.') . ': ' . ($e['message'] ?? 'invalid');
                }
                foreach ($node as $k => $v) if ($k !== '_errors') $walk($v, $path . '.' . $k);
            };
            $walk($body['errors'], '');
            if ($details) $msg .= ' — ' . implode('; ', array_slice($details, 0, 5));
        }
        return UsDiscordTemplate::truncate($msg, 480);
    }
}
