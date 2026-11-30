<?php
/**
 * AJAX handler for UsDiscord::panel() panels (the admin page uses the same panel with the 'admin' scope).
 *
 * Every call must carry:
 *   pid    the panel id issued by UsDiscord::panel(); its scope (what the developer allowed) lives in the
 *          session, bound to the user who rendered it — the browser can't widen it
 *   token  the UserSpice CSRF token (Token::check)
 * Admin-scope actions additionally re-check UsDiscord::isAdmin() on every call.
 */
require_once '../../../../users/init.php';
header('Content-Type: application/json; charset=utf-8');
header('X-Content-Type-Options: nosniff');
header('Cache-Control: no-store');
// Buffer everything after init: a PHP warning/notice printed by anything we call (display_errors on)
// must not corrupt the JSON reply. usd_out() discards it and writes it to the UserSpice log instead.
$usd_ob_level = ob_get_level();
ob_start();

function usd_out(bool $ok, array $data = [], ?string $error = null, int $status = 200): void
{
    global $usd_ob_level;
    $stray = '';
    while (ob_get_level() > $usd_ob_level) $stray = ob_get_clean() . $stray;
    $stray = trim(preg_replace('/\s+/', ' ', strip_tags($stray)));
    if ($stray !== '' && function_exists('logger')) {
        logger(0, 'Discord', 'Panel request produced unexpected output: ' . substr($stray, 0, 500));
    }
    http_response_code($status);
    echo json_encode(['ok' => $ok, 'data' => $data, 'error' => $error], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PARTIAL_OUTPUT_ON_ERROR);
    exit;
}

if (!class_exists('UsDiscord') || !pluginActive('discord', true)) usd_out(false, [], 'The Discord plugin is not active.', 503);
if (Server::get('REQUEST_METHOD') !== 'POST') usd_out(false, [], 'POST required.', 405);

// Input: JSON body for normal calls; multipart for uploads. JSON is read raw (not HTML-encoded) and
// every field is validated below / by UsDiscord.
$ctype = (string)Server::get('CONTENT_TYPE');
if (stripos($ctype, 'application/json') !== false) {
    $raw = stream_get_contents(fopen('php://input', 'r'), 2097152);
    $in = json_decode((string)$raw, true);
    if (!is_array($in)) usd_out(false, [], 'Invalid JSON.', 400);
} else {
    // Multipart (uploads): only these short, pattern-checked fields are read.
    $in = ['pid' => Input::get('pid'), 'token' => Input::get('token'), 'action' => Input::get('action'), 'key' => Input::get('key')];
}
$str = fn(string $k, string $d = '') => isset($in[$k]) && is_scalar($in[$k]) ? (string)$in[$k] : $d;
$int = fn(string $k) => isset($in[$k]) && is_numeric($in[$k]) ? (int)$in[$k] : 0;

$pid = $str('pid');
$panels = Session::get('usdiscord_panels');
if (!preg_match('/^[a-f0-9]{24}$/', $pid) || !is_array($panels) || !isset($panels[$pid])) {
    usd_out(false, [], 'This panel has expired. Reload the page.', 403);
}
$scope = $panels[$pid];
$uid = (isset($user) && $user->isLoggedIn()) ? (int)$user->data()->id : 0;
if ((int)$scope['_uid'] !== $uid) usd_out(false, [], 'This panel belongs to another session. Reload the page.', 403);
if (!Token::check($str('token'))) usd_out(false, [], 'Your session token is invalid. Reload the page.', 403);
$isAdmin = !empty($scope['admin']);
if ($isAdmin && !UsDiscord::isAdmin()) usd_out(false, [], 'Admin access required.', 403);

$action = $str('action');
$editable = array_flip((array)$scope['editable']);
$can = fn(string $flag) => !empty($scope[$flag]);
$canEdit = fn(string $part) => isset($editable[$part]);
$needEvent = function (?string $name) use ($scope) {
    $n = $name === null ? null : UsDiscord::normalizeName($name);
    if ($n === null) usd_out(false, [], 'Unknown event.', 404);
    if ($scope['events'] !== null && !in_array($n, $scope['events'], true)) usd_out(false, [], 'Unknown event.', 404);
    return $n;
};
$needRule = function (int $id) use ($needEvent) {
    $ev = UsDiscord::ruleEvent($id);
    if ($ev === null) usd_out(false, [], 'Rule not found.', 404);
    $needEvent($ev);
    return UsDiscord::rule($id);
};
$needGuild = function (string $g) use ($scope) {
    if (!preg_match('/^\d{5,20}$/', $g)) usd_out(false, [], 'Invalid server.', 400);
    if ($scope['guilds'] !== null && !in_array($g, $scope['guilds'], true)) usd_out(false, [], 'That server is not available here.', 403);
    return $g;
};
$logFilter = fn() => ['events' => $scope['events']];
// File library: false = no access, null = every file, list = only these keys.
$library = array_key_exists('library', $scope) ? $scope['library'] : false;   // null = all files (so not ??)
$canSeeKey = fn(string $k) => $library !== false && ($library === null || in_array($k, (array)$library, true));
$needLibrary = function () use ($library) { if ($library === false) usd_out(false, [], 'The file library is not available here.', 403); };
$needKey = function (string $k) use ($canSeeKey) {
    $k = strtolower(trim($k));
    if (!UsDiscordFiles::validKey($k) || !$canSeeKey($k) || !UsDiscordFiles::byKey($k)) usd_out(false, [], 'File not found.', 404);
    return $k;
};
/** Library references in a message part the user sends: each must be visible here, or already be in the stored rule. */
$checkRefs = function (array $newMsg, array $oldMsg) use ($library, $canSeeKey) {
    $new = UsDiscordMessage::fileKeys($newMsg);
    $old = UsDiscordMessage::fileKeys($oldMsg);
    $had = array_merge($old['attach'], $old['embed']);
    foreach (array_merge($new['attach'], $new['embed']) as $k) {
        if (!in_array($k, $had, true) && !$canSeeKey($k)) usd_out(false, [], "The file '{$k}' is not available here.", 403);
    }
    // A key built from ${variables} could name any library file, so only an unrestricted panel may add one.
    if ($new['dynamic'] && $library !== null) {
        $dyn = function (array $m) {
            $out = [];
            foreach ((array)($m['embeds'] ?? []) as $e) foreach (UsDiscordMessage::IMAGE_FIELDS as $f) {
                $v = trim((string)($e[$f] ?? ''));
                if (stripos($v, 'file:') === 0 && strpos($v, '${') !== false) $out[] = $v;
            }
            return $out;
        };
        if (array_diff($dyn($newMsg), $dyn($oldMsg))) usd_out(false, [], 'Image references built from variables (file:${...}) are not allowed here.', 403);
    }
};
$readUpload = function () {
    $f = $_FILES['file'] ?? null;
    if (!is_array($f) || !isset($f['tmp_name']) || is_array($f['tmp_name'])) usd_out(false, [], 'No file received.', 400);
    if ((int)$f['error'] !== UPLOAD_ERR_OK) {
        usd_out(false, [], in_array((int)$f['error'], [UPLOAD_ERR_INI_SIZE, UPLOAD_ERR_FORM_SIZE], true)
            ? 'The file is larger than this server accepts (PHP upload_max_filesize / post_max_size).' : 'Upload failed.', 400);
    }
    if (!is_uploaded_file($f['tmp_name'])) usd_out(false, [], 'Upload failed.', 400);
    return ['bytes' => (string)file_get_contents($f['tmp_name']), 'name' => (string)$f['name']];
};
$publicScope = array_diff_key($scope, ['_uid' => 1, '_t' => 1]);

try {
    switch ($action) {

        /* ------------------------------------------------------------ bootstrap */
        case 'init':
            $settings = UsDiscord::settings();
            if (!$isAdmin) unset($settings['encryption']);   // contains a server path: admins only
            $data = [
                'scope' => $publicScope,
                'connected' => $settings['has_token'],
                'bot' => $settings['bot'],
                'events' => $scope['type'] === 'logs' ? [] : UsDiscord::events($scope['events']),
                'event_names' => array_column(UsDiscord::events($scope['events']), 'name'),
                'operators' => UsDiscordTemplate::OPERATORS,
                'max_file_mb' => $settings['max_file_mb'],
                'php_upload_limit' => $settings['php_upload_limit'],
            ];
            if ($isAdmin) $data['settings'] = $settings;
            usd_out(true, $data);

        /* ------------------------------------------------------------ events */
        case 'event_get':
            if ($scope['type'] === 'logs') usd_out(false, [], 'Not available.', 403);
            $ev = UsDiscord::event($needEvent($str('name')));
            if (!$ev) usd_out(false, [], 'Unknown event.', 404);
            usd_out(true, ['event' => $ev]);

        case 'event_create':
            if (!$can('create_events')) usd_out(false, [], 'Creating events is not allowed here.', 403);
            $n = UsDiscord::normalizeName($str('name'));
            if ($n === null) usd_out(false, [], "Event names use a-z, 0-9, '.', '_' and '-' (max 100).", 400);
            if (UsDiscord::event($n)) usd_out(false, [], 'An event with that name already exists.', 409);
            UsDiscord::saveEvent(['name' => $n, 'description' => $str('description'), 'status' => 'active']);
            usd_out(true, ['event' => UsDiscord::event($n)]);

        case 'event_save':
            $n = $needEvent($str('name'));
            $save = ['name' => $n];
            if ($canEdit('event')) {
                if (array_key_exists('description', $in)) $save['description'] = $str('description');
                if (isset($in['variables']) && is_array($in['variables'])) $save['variables'] = $in['variables'];
            }
            if ($canEdit('enabled') && isset($in['status'])) $save['status'] = $str('status');
            if (count($save) === 1) usd_out(false, [], 'Nothing you may change here.', 403);
            UsDiscord::saveEvent($save);
            usd_out(true, ['event' => UsDiscord::event($n)]);

        case 'event_delete':
            if (!$can('delete_events')) usd_out(false, [], 'Deleting events is not allowed here.', 403);
            UsDiscord::deleteEvent($needEvent($str('name')));
            usd_out(true);

        /* ------------------------------------------------------------ rules */
        case 'rule_create':
            if (!$can('create_rules')) usd_out(false, [], 'Adding rules is not allowed here.', 403);
            $n = $needEvent($str('event'));
            $name = trim($str('rule_name')) ?: 'New rule';
            // Created disabled: a half-built rule must not fire.
            $id = UsDiscord::saveRule(['event' => $n, 'name' => $name, 'enabled' => 0]);
            usd_out(true, ['rule' => UsDiscord::rule($id)]);

        case 'rule_save':
            $rule = $needRule($int('id'));
            $r = is_array($in['rule'] ?? null) ? $in['rule'] : [];
            $save = ['id' => $rule['id']];
            if ($canEdit('name') && array_key_exists('name', $r)) $save['name'] = (string)$r['name'];
            if ($canEdit('enabled') && array_key_exists('enabled', $r)) $save['enabled'] = !empty($r['enabled']);
            $dm = trim((string)($r['dm_user'] ?? ''));
            if ($canEdit('channel') && $dm !== '') {
                // Direct message. An unchanged recipient (e.g. set by the developer) may stay even where DMs aren't allowed.
                if ($dm !== $rule['dm_user']) {
                    if (!$can('dm')) usd_out(false, [], 'Direct messages are not allowed here.', 403);
                    if (!preg_match('/^\d{5,20}$/', $dm) && !$isAdmin) usd_out(false, [], 'Only an admin can use a ${variable} as the recipient.', 403);
                }
                $g = (string)($r['guild_id'] ?? '');
                if ($g !== '') $needGuild($g);   // optional here: only used for the custom emoji picker
                $save['dm_user'] = $dm;
                $save['guild_id'] = $g;
            } elseif ($canEdit('channel') && (array_key_exists('guild_id', $r) || array_key_exists('channel_id', $r) || array_key_exists('dm_user', $r))) {
                $g = (string)($r['guild_id'] ?? '');
                $c = (string)($r['channel_id'] ?? '');
                if ($g !== '' || $c !== '') {
                    $needGuild($g);
                    if (!UsDiscord::channelInGuild($g, $c)) usd_out(false, [], 'Pick a text channel of the selected server.', 400);
                }
                $save['guild_id'] = $g;
                $save['channel_id'] = $c;
                $save['dm_user'] = '';
            }
            if ($canEdit('filters') && array_key_exists('filters', $r)) $save['filters'] = $r['filters'];
            // Message: start from the stored definition and overlay only the parts this panel may edit.
            $msg = $rule['message'];
            $sub = is_array($r['message'] ?? null) ? $r['message'] : [];
            $changed = false;
            foreach (['content' => 'content', 'embeds' => 'embeds', 'poll' => 'poll', 'mentions' => 'mentions'] as $part => $key) {
                if ($canEdit($part) && array_key_exists($key, $sub)) { $msg[$key] = $sub[$key]; $changed = true; }
            }
            if ($canEdit('options')) {
                foreach (['suppress_embeds', 'silent', 'escape_vars'] as $k) {
                    if (array_key_exists($k, $sub)) { $msg[$k] = !empty($sub[$k]); $changed = true; }
                }
            }
            if ($canEdit('files') && isset($sub['files']) && is_array($sub['files'])) { $msg['files'] = $sub['files']; $changed = true; }
            if ($changed) {
                $checkRefs(UsDiscordMessage::normalize($msg), $rule['message']);
                $save['message'] = $msg;
            }
            if (count($save) === 1) usd_out(false, [], 'Nothing you may change here.', 403);
            UsDiscord::saveRule($save);
            usd_out(true, ['rule' => UsDiscord::rule($rule['id'])]);

        case 'rule_delete':
            if (!$can('delete_rules')) usd_out(false, [], 'Deleting rules is not allowed here.', 403);
            $rule = $needRule($int('id'));
            UsDiscord::deleteRule($rule['id']);
            usd_out(true);

        case 'rule_preview':
            $rule = $needRule($int('id'));
            $ev = UsDiscord::ruleEvent($rule['id']);
            // Preview what is on screen (unsaved). It has no side effects, so no editable checks needed.
            $r = is_array($in['rule'] ?? null) ? $in['rule'] : [];
            $draft = ['message' => is_array($r['message'] ?? null) ? $r['message'] : $rule['message'], 'filters' => $r['filters'] ?? $rule['filters']];
            $checkRefs(UsDiscordMessage::normalize($draft['message']), $rule['message']);
            usd_out(true, UsDiscord::previewRule($draft, $ev));

        case 'rule_test':
            if (!$can('test')) usd_out(false, [], 'Test messages are not allowed here.', 403);
            $rule = $needRule($int('id'));
            usd_out(true, UsDiscord::testRule($rule['id']));

        /* ------------------------------------------------------------ file library */
        case 'files_list':
            $needLibrary();
            $which = $str('scope') === 'call' ? 'call' : 'library';
            if ($which === 'call' && !$can('call_files')) usd_out(false, [], 'Not available.', 403);
            $per = (int)$scope['files_per_page'];
            $page = max(1, $int('page'));
            $f = ['scope' => $which, 'search' => $str('search'), 'images' => !empty($in['images']), 'events' => $scope['events']];
            if ($which === 'library') $f['keys'] = $library;
            $res = UsDiscord::files($f, $per, ($page - 1) * $per);
            if (!$isAdmin) unset($res['stats']['call']);
            usd_out(true, $res + ['page' => $page, 'per_page' => $per]);

        case 'file_upload':
            if (!$can('upload')) usd_out(false, [], 'Uploading files is not allowed here.', 403);
            $up = $readUpload();
            $key = trim($str('key'));
            $file = UsDiscord::addFile($up['bytes'], $up['name'], $key !== '' ? $key : null);
            if (is_array($library)) {   // a restricted panel can use what it uploaded
                $panels = Session::get('usdiscord_panels');
                $panels[$pid]['library'][] = $file['key'];
                Session::put('usdiscord_panels', $panels);
            }
            usd_out(true, ['file' => UsDiscord::file($file['key'], $scope['events'])]);

        case 'file_replace':
            if (!$can('replace_files')) usd_out(false, [], 'Replacing files is not allowed here.', 403);
            $key = $needKey($str('key'));
            $up = $readUpload();
            UsDiscord::replaceFile($key, $up['bytes'], $up['name']);
            usd_out(true, ['file' => UsDiscord::file($key, $scope['events'])]);

        case 'file_delete':
            if (!$can('delete_files')) usd_out(false, [], 'Deleting files is not allowed here.', 403);
            if ($str('key') !== '') {
                usd_out(true, UsDiscord::deleteFile($needKey($str('key'))));
            }
            if (!$can('call_files')) usd_out(false, [], 'Not available.', 403);
            $f = UsDiscord::file($int('id'));
            if (!$f || $f['scope'] !== 'call') usd_out(false, [], 'File not found.', 404);
            usd_out(true, UsDiscord::deleteFile($f['id']));

        /* ------------------------------------------------------------ Discord lookups */
        case 'guilds':
            $gs = UsDiscord::guilds(!empty($in['refresh']));
            if ($scope['guilds'] !== null) $gs = array_values(array_filter($gs, fn($g) => in_array($g['id'], $scope['guilds'], true)));
            usd_out(true, ['guilds' => $gs]);

        case 'channels':
            usd_out(true, ['channels' => UsDiscord::channels($needGuild($str('guild_id')), !empty($in['refresh']))]);

        case 'dm_user':
            if (!$can('dm') && !$isAdmin) usd_out(false, [], 'Direct messages are not allowed here.', 403);
            usd_out(true, ['user' => UsDiscord::discordUser($str('user_id'), !empty($in['refresh']))]);

        case 'emojis':
            usd_out(true, ['emojis' => UsDiscord::emojis($needGuild($str('guild_id')), !empty($in['refresh']))]);

        /* ------------------------------------------------------------ log */
        case 'logs':
            if (!$can('logs')) usd_out(false, [], 'The log is not available here.', 403);
            $f = $logFilter();
            foreach (['status', 'event', 'search'] as $k) if ($str($k) !== '') $f[$k] = $str($k);
            if ($int('rule_id')) $f['rule_id'] = $int('rule_id');
            $per = (int)$scope['per_page'];
            $page = max(1, $int('page'));
            usd_out(true, UsDiscord::logs($f, $per, ($page - 1) * $per) + ['page' => $page, 'per_page' => $per]);

        case 'log_get':
            if (!$can('logs') || !$can('details')) usd_out(false, [], 'Log details are not available here.', 403);
            $e = UsDiscord::logEntry($int('id'), $logFilter());
            if (!$e) usd_out(false, [], 'Not found.', 404);
            usd_out(true, ['entry' => $e]);

        case 'log_retry':
            if (!$can('logs') || !$can('retry')) usd_out(false, [], 'Retry is not allowed here.', 403);
            usd_out(true, UsDiscord::retry($int('id'), $logFilter()));

        /* ------------------------------------------------------------ admin only */
        case 'settings_save':
            if (!$isAdmin) usd_out(false, [], 'Admin access required.', 403);
            UsDiscord::saveSettings(['retention_days' => $int('retention_days'), 'store_samples' => !empty($in['store_samples']),
                                     'max_file_mb' => $int('max_file_mb')]);
            usd_out(true, ['settings' => UsDiscord::settings()]);

        case 'log_events_get':
        case 'log_events_save':
            if (!$isAdmin) usd_out(false, [], 'Admin access required.', 403);
            if ($action === 'log_events_save') {
                UsDiscordLogEvents::saveConfig(['enabled' => !empty($in['enabled']), 'throttle' => $int('throttle'),
                    'types' => array_values(array_filter((array)($in['types'] ?? []), 'is_string'))]);
            }
            $cfg = UsDiscordLogEvents::config(true);
            $names = array_map([UsDiscordLogEvents::class, 'eventName'], $cfg['types']);
            $events = [];
            foreach (UsDiscord::events($names) as $e) $events[$e['name']] = $e;
            usd_out(true, ['config' => $cfg, 'status' => UsDiscordLogEvents::status(), 'known' => UsDiscordLogEvents::knownTypes(),
                           'events' => $events, 'pending' => UsDiscordLogEvents::pending(),
                           'event_names' => array_column(UsDiscord::events(null), 'name')]);

        case 'token_set':
            if (!$isAdmin) usd_out(false, [], 'Admin access required.', 403);
            $r = UsDiscord::setBotToken($str('bot_token'));
            if (!$r['ok']) usd_out(false, [], $r['error'], 400);
            usd_out(true, ['settings' => UsDiscord::settings()]);

        case 'token_clear':
            if (!$isAdmin) usd_out(false, [], 'Admin access required.', 403);
            UsDiscord::clearBotToken();
            usd_out(true, ['settings' => UsDiscord::settings()]);

        case 'token_test':
            if (!$isAdmin) usd_out(false, [], 'Admin access required.', 403);
            $r = UsDiscord::testConnection();
            if (!$r['ok']) usd_out(false, [], $r['error'], 400);
            usd_out(true, $r + ['settings' => UsDiscord::settings()]);

        default:
            usd_out(false, [], 'Unknown action.', 400);
    }
} catch (InvalidArgumentException $e) {
    usd_out(false, [], $e->getMessage(), 400);
} catch (RuntimeException $e) {
    usd_out(false, [], $e->getMessage(), 502);
} catch (\Throwable $e) {
    if (function_exists('logger')) logger($uid, 'Discord', 'Panel error (' . $action . '): ' . get_class($e) . ' ' . $e->getMessage());
    usd_out(false, [], 'Something went wrong. The error was logged.', 500);
}
