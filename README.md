# Discord — UserSpice plugin

Send messages from [UserSpice](https://userspice.com) to Discord channels and users with your own bot.

- Call `usDiscord('event-name', $data)` from any page or plugin.
- Rules decide which events are sent where, as channel posts or direct messages, with optional filters.
- Messages can have text, embeds, polls, attachments and custom emojis, filled in with `${variables}`.
- A file library holds the logos, banners and documents your messages use.
- Every message is in a delivery log, and failed ones can be retried.
- Selected UserSpice log entries can be sent to Discord.
- Panels let you give users limited access to events, logs and files in your own pages.

| | |
|---|---|
| Version | 0.3.0 (2026-11-29) |
| Tested on | UserSpice 6.1.7 |
| Requires | PHP 8.1+ with the cURL extension |
| Folder | `usersc/plugins/discord/` |
| Settings page | Admin → Plugins → **Discord** |

## Installation

1. Download `discord.zip` from the [latest release](https://github.com/oarko/Userspice_discord/releases/latest)
   and extract it into `usersc/plugins/`, so the files are in `usersc/plugins/discord/`.
   Or copy the `discord` folder from this repository there.
2. Signed in with a master account, open **Admin → Plugins**, then **Install** and **Activate** "Discord".
   Installing creates the `plg_discord_*` tables.
3. Follow [Setup](#1-setup-admin) below to connect your bot.

The `.htaccess` files in the plugin block direct access to its internal files. They only work on Apache with
`.htaccess` overrides enabled. On other servers (e.g. NGINX), add equivalent rules: only `assets/`, the PHP
files in `parsers/` and `logo.png` need to be reachable from a browser.

## How it works

The plugin is **event driven**. Your code fires an event with some data; the plugin looks up the event's
**rules** and posts one Discord message per matching rule.

```
usDiscord('github-pull', $payload)
        │
        ├─ event "github-pull" (unknown? → saved as "new" with a sample of $payload, nothing sent)
        │
        ├─ rule "Opened PRs"   filters: action = opened        → #project-pull-requests
        └─ rule "Merged"       filters: pull_request.merged = true → #project-releases
                 │
                 └─ message: text + embeds + poll + files, ${variables} filled from $payload
                        → sent (up to 3 attempts, 1 s apart) → delivery log (Retry button if it failed)
```

Nothing needs cron. The log cleans itself up (once a day, when an event fires).

---

## 1. Setup (admin)

1. Activate the plugin in **Admin → Plugins** and open **Discord**.
2. **Settings** tab: paste a bot token from the [Discord Developer Portal](https://discord.com/developers/applications)
   (Application → Bot → Reset Token). The token is checked with Discord, then stored encrypted with
   `spiceEncrypt()`. It is never shown again or sent to a browser.
3. Click **Invite bot to a server**. The link asks for: View Channel, Send Messages, Embed Links, Attach Files,
   Read Message History, Use External Emojis and Send Polls.
4. **Events** tab: add rules to your events (or let them appear by calling `usDiscord()`).

Back up the UserSpice encryption key (`.env` outside the web root). Without it the stored token can't be
decrypted, and you have to paste the token again.

---

## 2. Firing events

### `usDiscord(string $event, array $data = [], array $options = []): array`

Shortcut for `UsDiscord::trigger()`. Safe to call anywhere: it **never throws**, so a Discord outage can't
break your page. It returns a result you can inspect or ignore.

```php
usDiscord('github-pull', $payload);

usDiscord('order-paid', [
    'order'    => ['id' => 1042, 'total' => '59.00'],
    'customer' => ['name' => $name],
]);

// With attachments (copied into the database, so Retry can resend them later)
usDiscord('nightly-report', $stats, ['files' => [
    'report-header',                                                // a file library key (section 5)
    '/var/reports/2026-11-29.pdf',                                  // a path
    ['path' => '/tmp/chart.png', 'name' => 'chart.png'],            // a path with a different name
    ['name' => 'data.csv', 'data' => $csvString, 'mime' => 'text/csv'], // bytes from memory
]]);
```

**Event names** use lowercase `a-z`, `0-9`, `.`, `_` and `-`, up to 100 characters. Names are lowercased.

**Options**

| Key | Meaning |
|---|---|
| `files` | Up to 10 attachments: a library key (`'logo'`, `'file:logo'` or `['key' => 'logo']`), a path, `['path' => .., 'name' => ..]`, or `['name' => .., 'data' => bytes, 'mime' => ..]`. A string with no `/` or `.` is read as a key. Sent with every matching rule, after the rule's own files. Embeds can show them with `attachment://name`; the name is kept as given. |
| `user_id` | User recorded as the trigger in the log (default: the logged-in user, or none). |

**Result**

```php
[
  'ok'       => true,             // true when every matching rule was sent (or none matched)
  'status'   => 'sent',           // sent | partial | failed | no_match | no_rules | unconfigured | disabled | invalid | not_ready
  'messages' => [['id' => 12, 'rule_id' => 3, 'status' => 'sent', 'error' => null]],
  'error'    => null,             // first error, if any
]
```

**Delivery.** Each message is tried up to **3 times, 1 second apart**. If Discord returns a short rate-limit
wait (up to 5 s), the plugin waits that long instead. Errors that retrying can't fix stop at once: a bad
token, a missing permission, or an invalid message. So a failing call adds at most about 3 seconds to your
page. Every message is in the **delivery log**, and failed ones get a **Retry** button.

**$data** can be any array, e.g. a decoded webhook payload. Values are used as-is. If your values came
through `Input::get()` they are HTML-encoded; decode them first (`html_entity_decode`) if you want the raw text.

---

## 3. Templates

Every text field of a message can use variables:

| Syntax | Result |
|---|---|
| `${pull_request.title}` | Dot path into `$data`. List items by index: `${commits.0.message}` |
| `${pull_request.body\|No description}` | Fallback when the value is missing, `null` or empty |
| `\${literal}` | The text `${literal}` |
| `${_event}` `${_date}` `${_time}` `${_iso}` `${_timestamp}` `${_site}` | Built-ins: event name, date, time, ISO 8601, Unix time, site name |

Booleans become `true` / `false`. Arrays and objects become JSON.

Templates are **plain substitution**. Nothing in a template or in `$data` is ever run as code, so letting a
user edit templates can't lead to code injection. Mentions are also safe by default:
`allowed_mentions` is empty unless the rule allows users, roles or `@everyone`. So text like
`@everyone` inside `$data` can't ping anyone.

Custom server emojis are written `<:name:id>` (animated: `<a:name:id>`). The composer's emoji picker inserts them for you.

---

## 4. Messages (what a rule can send)

A rule's message is a definition array. The composer edits it, and you can build it in code.

```php
[
  'content' => '🚀 **${repository.name}** ${release.tag_name} is out!',   // up to 2000 chars after filling in
  'embeds'  => [[
      'title' => '${release.name}',          'url' => '${release.html_url}',
      'description' => '${release.body|No release notes.}',
      'color' => '#5865F2',
      'author_name' => '${sender.login}',     'author_url' => '${sender.html_url}', 'author_icon' => '${sender.avatar_url}',
      'thumbnail' => 'file:logo',            // image fields: https://…, file:<library key>, or attachment://<call file name>
      'image' => '',
      'footer_text' => '${repository.full_name}', 'footer_icon' => 'file:logo',
      'timestamp' => 'now',                   // '' | 'now' | '${release.published_at}'
      'fields' => [['name' => 'Tag', 'value' => '${release.tag_name}', 'inline' => true]],
  ]],
  'poll' => [                                  // or null
      'question' => 'Upgrade this week?',
      'answers'  => [['text' => 'Yes', 'emoji' => '👍'], ['text' => 'No', 'emoji' => '<:nope:123456789012345678>']],
      'duration' => 24,                        // hours, 1-768
      'multiselect' => false,
  ],
  'files'           => ['release-banner'],     // file library keys to attach (section 5)
  'mentions'        => ['users' => false, 'roles' => false, 'everyone' => false],
  'silent'          => false,                  // no push notification
  'suppress_embeds' => false,                  // no link previews
  'escape_vars'     => false,                  // show markdown characters in ${values} literally
]
```

Discord's limits are applied when the message is built. Over-long text is cut and ends with `…`.
Invalid URLs are dropped, because Discord rejects the whole message otherwise. Embeds without content are
skipped. A message that ends up empty is logged as failed.

**Filters** (all or any must match; no conditions = always send):

```php
['match' => 'all', 'conditions' => [
    ['path' => 'action', 'op' => 'equals', 'value' => 'closed'],
    ['path' => 'pull_request.merged', 'op' => 'equals', 'value' => 'true'],
]]
```

Operators: `equals`, `not_equals`, `contains`, `not_contains`, `starts_with`, `ends_with`, `in`, `not_in`
(comma-separated list), `exists`, `not_exists`, `empty`, `not_empty`, `gt`, `lt`. Comparisons ignore case
unless the condition has `'case' => true`.

---

## 5. The file library

Files a rule sends (logos, banners, PDFs) live in **one library**, stored in the database. Each file has a
short **key** such as `logo`, and rules and code refer to it by that key. Upload a file once and every rule can use it.

- **Attach it**: the rule's `files` list, e.g. `'files' => ['logo']`. Discord shows it under the message.
- **Show it in an embed**: put `file:logo` in an image field (`thumbnail`, `image`, `author_icon`,
  `footer_icon`). The plugin attaches the file to the message itself and points the embed at it, so the image doesn't
  need a public URL. Discord doesn't list it again under the message.
- **From a variable**: `file:${repo}-logo` picks a library image per event (e.g. `myapp-logo`). A key that doesn't
  exist just leaves the image out; the preview warns about it.

Keys use `a-z`, `0-9`, `-` and `_` (max 64, at least one letter). **A key is permanent.** To update a logo,
**replace** the file: every rule using `logo` sends the new version from then on. Discord displays PNG, JPEG, GIF and
WebP inline; other files (SVG, PDF, ZIP, …) are sent as downloads. The **Max attachment size** setting applies.

**Admin UI.** The **Files** tab lists the library with thumbnails, size, uploader and the rules that use each file.
You can upload, replace, download and delete files there. **From events** lists files that came in with `usDiscord()` calls; they
are removed automatically with their log entries. In the rule editor, **📁** next to each embed image field and
**From library** under Attachments open a picker with an **Upload new…** button. Uploads made there go into
the library too.

**Deleting.** A file that rules still use can't be deleted until it is removed from them; the Files tab lists
them. Deleting a file that logged messages have sent is allowed, but those messages can no longer be retried
(the log shows "can't retry"). References built from `${variables}` can't be known in advance and don't block a delete.

### `UsDiscord::defineFile(string $key, string $path, bool $overwrite = false): array`

Puts a file from your codebase into the library. It is idempotent, so run it from an install script or the
page that fires the event. An existing file is left alone, so an admin's replacement survives, unless
`$overwrite` is true; then it is replaced when the content differs.

```php
UsDiscord::defineFile('logo', $abs_us_root . $us_url_root . 'usersc/images/logo.png');
UsDiscord::defineRule('github-release', 'announce', [
    'name' => 'Announce releases',
    'message' => [
        'content' => '🚀 ${release.tag_name} is out',
        'embeds'  => [['title' => '${release.name}', 'thumbnail' => 'file:logo']],
    ],
]);
```

`saveRule()` / `defineRule()` throw when a rule names a key that isn't in the library, so define files first.

---

## 6. Prebuilding events and rules in code

Define what your application needs, then decide what users may change (section 8). Both calls are
**idempotent**: run them from an install script, a bootstrap file, or the page that fires the event.

### `UsDiscord::defineEvent(string $name, array $def = []): int`

Creates the event, or updates its description and variables. It never resets what an admin changed
(status, rules).

```php
UsDiscord::defineEvent('github-release', [
    'description' => 'A GitHub release was published',
    'variables'   => [                         // shown in the variable picker, with these labels
        'release.tag_name' => 'Tag',
        'release.html_url' => 'Release page',
        'repository.full_name' => 'Repository',
    ],
    'sample' => $exampleWebhookPayload,        // optional: used for previews until a real call comes in
]);
```

### `UsDiscord::defineRule(string $event, string $key, array $rule, bool $overwrite = false): int`

Creates a rule identified by `$key` (unique per event). If the rule already exists it is left alone, so a
user's edits survive, unless `$overwrite` is `true`. It creates the event when needed.

```php
UsDiscord::defineRule('github-release', 'announce', [
    'name'       => 'Announce releases',
    'guild_id'   => '111111111111111111',
    'channel_id' => '222222222222222222',      // #project-releases
    'filters'    => ['match' => 'all', 'conditions' => [['path' => 'action', 'op' => 'equals', 'value' => 'published']]],
    'message'    => ['content' => '📦 ${repository.name} ${release.tag_name}: ${release.html_url}'],
]);
```

To find server and channel IDs, turn on Discord's Developer Mode, then right-click → Copy ID. Or build
the rule in the admin UI and read it back with `UsDiscord::rules('github-release')`.

#### Direct messages

A rule can send a **direct message** to one Discord user instead of posting in a channel. Set `dm_user` to the
user's Discord ID (Developer Mode → right-click the user → Copy User ID), or to a `${variable}` that holds one:

```php
UsDiscord::defineRule('order-shipped', 'dm-customer', [
    'dm_user'  => '${customer.discord_id}',   // filled in from $data when the event fires
    'guild_id' => '111111111111111111',       // optional: only used by the composer's custom emoji picker
    'message'  => ['content' => 'Your order #${order.id} is on its way 📦'],
]);
```

Discord only delivers a bot's DM when the user **shares a server with the bot** and allows direct messages from
members of that server (the server's Privacy Settings). Otherwise the send fails with code 50007, and the log says why.
In the rule editor, **Check user** shows the user's name and which of the bot's servers you share. A `${variable}`
that doesn't fill in to a user ID fails that message (it shows in the log) and the other rules still send. Setting
`dm_user` clears the rule's channel; set `dm_user` to `''` (and give a `channel_id`) to post in a channel again.
Don't use DMs for bulk messages: Discord limits and may flag bots that DM many users.

---

## 7. Log events: UserSpice log entries → Discord

Admins can turn chosen UserSpice log types into events (**Settings → Log events**). For example, tick
`RateLimit` and give the event `log.ratelimit` a rule that DMs you, so you hear about rate limiting
blocking someone (failed logins, password resets, …).

- Each ticked type becomes an event `log.<type>`: `RateLimit` → `log.ratelimit`, `User Manager` →
  `log.user-manager`. Add rules to it like any other event (channel or DM, filters, embeds).
- **Throttle:** at most one message per type every *N* minutes (default 15; 0 = every entry). Entries
  logged in the meantime are counted and reported with the next message, so an attack produces a summary,
  not a flood. A count left over when the window ends is sent with the next log entry written on the site
  (any type), flagged `${delayed}` = `true`. There is no cron, so a completely idle site sends it later.
- The message is sent **after the page has gone to the browser** where the server supports it (PHP-FPM
  `fastcgi_finish_request`, LiteSpeed). On other setups the request that logged the entry waits for Discord
  (normally well under a second; at most 3 attempts).

Variables of every log event:

| Variable | Value |
|---|---|
| `${logtype}` `${note}` `${date}` `${log_id}` | The latest entry: its type, note, time and id in the `logs` table |
| `${user_id}` `${username}` `${user.fname}` `${user.lname}` | The user the entry is about (`0` / empty when not logged in) |
| `${ip}` `${metadata}` | IP address; metadata (decoded JSON, so `${metadata.some_key}` works) |
| `${count}` `${more}` | Entries this message covers (including the latest) / how many besides the latest |
| `${first_at}` `${ips}` `${ip_list}` | Time of the first covered entry; IPs seen (comma separated, up to 20) / as a list |
| `${throttle_minutes}` `${delayed}` | The window; `true` when sent after the window for entries counted while throttled |

Example rule message: `🚫 Rate limit: ${note} (${count} in the last ${throttle_minutes} min, from ${ips})`.

**How it hooks in.** UserSpice has no hook for log entries, but its helper functions are overridable: an
active plugin's `override.php` is loaded before `users/helpers/us_helpers.php`, which only defines `logger()`
if it doesn't exist yet. The plugin's `override.php` defines `logger()` as an **exact copy of the core
function (UserSpice 6.1.7) plus one line** that queues the entry. The queue is handled when the request ends.
Things to know:

- Only one `logger()` can exist. If `usersc/includes/custom_functions.php` or an earlier plugin defines it,
  the plugin steps aside and Settings shows **Inactive** with the file that defines it. To keep your own
  version, add `if (function_exists('usd_log_event_capture')) usd_log_event_capture($fields, $lastId);`
  before its `return` (with `$fields` being the row it inserted).
- If a UserSpice update changes core `logger()`, Settings warns that the plugin's copy is out of date.
- Entries written without `logger()` can't trigger events. UserSpice core writes the normal "User logged in."
  entries directly (`User.php`, `users.php`), and so do some plugins.
- The plugin's own type `Discord` can't be watched: a failed send writes a `Discord` entry, which would loop.

From code: `UsDiscordLogEvents::saveConfig(['enabled' => true, 'types' => ['RateLimit'], 'throttle' => 15])`
does the same as the Settings card (it also defines the events). `UsDiscordLogEvents::config()` reads it,
`UsDiscordLogEvents::eventName('RateLimit')` returns `log.ratelimit`, and `UsDiscordLogEvents::status()` says
whether the override is active.

---

## 8. Letting users manage events — panels

The plugin has **no permission system of its own**. Your application decides who may do what, and then
renders a panel with exactly that scope:

```php
<?php
require_once '../users/init.php';
require_once $abs_us_root . $us_url_root . 'users/includes/template/prep.php';
if (!securePage(Server::get('PHP_SELF'))) die();

if (hasPerm([5])) {   // YOUR rule, e.g. a "Project lead" permission level
    echo UsDiscord::panel('events', [
        'events'   => ['github-release', 'github-pull'],   // only these events
        'guilds'   => ['111111111111111111'],              // only channels of this server
        'editable' => ['enabled', 'channel', 'content', 'embeds', 'files'],   // no filters, poll, mentions
        'create_rules' => false, 'delete_rules' => false,
        'logs' => true,                                     // add the delivery-log tab
    ]);
}
require_once $abs_us_root . $us_url_root . 'users/includes/html_footer.php';
```

The options are stored **server-side in the session**, bound to the user who saw the page, and enforced on
every request the panel makes. A user can't widen them from the browser. Panels need the CSRF token, which
the panel handles itself.

### `UsDiscord::panel('events', $options): string`

| Option | Default | Meaning |
|---|---|---|
| `events` | `null` (all) | Event names the user can see |
| `create_events` | `false` | May add events (only when `events` is `null`) |
| `delete_events` | `false` | May delete events |
| `create_rules` / `delete_rules` | `true` | May add / delete rules (new rules start disabled) |
| `test` | `true` | May send test messages |
| `editable` | all | Parts the user may change: `enabled`, `name`, `channel`, `filters`, `content`, `embeds`, `poll`, `files`, `mentions`, `options`, `event` (event description and variables) |
| `guilds` | `null` (any) | Server IDs the user may pick channels from |
| `dm` | `false` | May send rules as a direct message to a Discord user ID they type (not a `${variable}`: admins only). A recipient set by you stays usable even when `false` |
| `logs` | `false` | Also show the delivery log (with `retry`) |
| `library` | `null` (all) | Library files the user may pick for attachments and embed images: `null` = all, `['logo', …]` = only these, `false` = none. Only applies when `files` or `embeds` is editable. Files already on a rule stay usable |
| `upload` | `true` | May upload new files from the rule editor (they go into the library and are added to this panel's `library` list) |

### `UsDiscord::panel('logs', $options): string`

| Option | Default | Meaning |
|---|---|---|
| `events` | `null` (all) | Only messages of these events |
| `retry` | `true` | Show the Retry button on failed messages |
| `details` | `true` | Allow opening a message (preview, raw payload, files) |
| `per_page` | `25` | Rows per page (5-100) |

### `UsDiscord::panel('files', $options): string`

The file library on its own, e.g. for a user who maintains the project's logos.

| Option | Default | Meaning |
|---|---|---|
| `library` | `null` (all) | Files the user can see: `null` = all, `['logo', …]` = only these (plus what they upload) |
| `upload` | `true` | May upload new files |
| `replace` | `false` | May replace a file's content (affects every rule using it) |
| `delete` | `false` | May delete files that no rule uses |
| `call_files` | `false` | Also show **From events** (files from `usDiscord()` calls) |
| `events` | `null` (all) | Only rules of these events are named under "used by" (others are counted) |
| `per_page` | `24` | Files per page |

Thumbnails and downloads are served by `parsers/file.php`. It uses the same session-bound panel id, so only
files in the panel's scope can be fetched. Only PNG/JPEG/GIF/WebP are shown inline; every other type is sent
as a download, so an uploaded SVG or HTML file can never run as a page on your site.

The admin page uses the same panel with the full scope plus the Files and Settings tabs. That scope (`'admin'`) is
only granted to users with access to the plugin manager.

---

## 9. PHP API reference

All methods are static. Methods that change data throw `InvalidArgumentException` (bad input) or
`RuntimeException` (database or Discord problem). `trigger()` / `usDiscord()` never throw.

**Firing and the log**

| Method | Returns |
|---|---|
| `trigger(string $event, array $data = [], array $options = [])` | Result array (see section 2) |
| `logs(array $filter = [], int $limit = 50, int $offset = 0)` | `['total', 'rows']`. Filter: `status`, `event`, `events` (list), `rule_id`, `search` |
| `logEntry(int $id, array $filter = [])` | One entry with `payload`, `files`, `files_missing` and `retryable`, or `null` (`logs()` rows also carry `retryable`) |
| `retry(int $messageId, array $filter = [])` | `['ok', 'status', 'error']`. Resends exactly what was built before |

**Events**

| Method | Returns |
|---|---|
| `defineEvent(string $name, array $def = [])` | Event id (see section 6) |
| `events(?array $names = null)` | List with `rule_count`, `active_rules`, `trigger_count`, `status` (`active` / `disabled` / `discovered`) |
| `event(string $name)` | Event with `variables`, `variable_list`, `sample`, `rules`, or `null` |
| `saveEvent(array $e)` | Event id. Keys: `name`, `description`, `status`, `variables` |
| `deleteEvent(string $name)` | `bool`. Also deletes its rules |

**Rules**

| Method | Returns |
|---|---|
| `defineRule(string $event, string $key, array $rule, bool $overwrite = false)` | Rule id |
| `rules(string $event)` | Rules in send order (`id`, `key`, `name`, `enabled`, `guild_id`, `channel_id`, `dm_user`, `filters`, `message`, `files` = `['attach' => [file], 'refs' => [key => file]]`) |
| `rule(int $id)` / `ruleEvent(int $id)` | Rule array / event name, or `null` |
| `saveRule(array $r)` | Rule id. Without `id` it creates (needs `event`, optional `key`); with `id` only the given keys change. `dm_user` = send as a direct message (see section 6) |
| `discordUser(string $userId, bool $refresh = false)` | `['id', 'username', 'global_name', 'avatar', 'bot', 'shared_guilds']` (servers the bot shares with that user, or `null` if unknown) |
| `deleteRule(int $id)` | `bool` |
| `addRuleFile(int $ruleId, string $bytes, string $filename, ?string $mime = null, ?string $key = null)` | Adds the file to the library and attaches it to the rule; returns the file |
| `removeRuleFile(int $ruleId, string $key)` | `bool`. Detaches it; the file stays in the library |
| `previewRule(int\|array $rule, string $event, ?array $data = null)` | `['ok', 'payload', 'passes', 'error', 'missing', 'attachments', 'missing_files']`. Nothing is sent |
| `testRule(int $ruleId, ?array $data = null)` | Sends now (filters ignored) with `$data` or the last sample; logged as `test` |

**File library** (section 5). `$ref` is a library key, or an `int` file id for any file

| Method | Returns |
|---|---|
| `files(array $filter = [], int $limit = 50, int $offset = 0)` | `['total', 'rows', 'stats']`. Filter: `scope` (`library` / `call`), `search`, `images` (bool), `keys` (list), `events` (list, for `used_by`). Rows: `id`, `key`, `filename`, `mime`, `size`, `is_image`, `created_at`, `updated_at`, `uploaded_by_name`, `messages`, `used_by`, `used_by_hidden` |
| `file(string\|int $ref, ?array $events = null)` | One file with `used_by` and `messages`, or `null` |
| `fileData(string\|int $ref)` | `['id', 'fkey', 'filename', 'mime', 'size', 'data']` (bytes), or `null` |
| `addFile(string $bytes, string $filename, ?string $key = null, ?string $mime = null)` | The new file. The key defaults to one made from the filename |
| `defineFile(string $key, string $path, bool $overwrite = false)` | The file (see section 5) |
| `replaceFile(string $key, string $bytes, ?string $filename = null, ?string $mime = null)` | The file; same key and id |
| `deleteFile(string\|int $ref, bool $force = false)` | `['deleted', 'messages', 'rules']`. Throws if rules use it, unless `$force` (then it is removed from them) |
| `fileUsage(string $key, ?array $events = null)` | `['rules' => [[id, name, event, enabled]], 'hidden' => int]` |

**Discord lookups** (cached for 5 minutes; pass `true` to refresh)

| Method | Returns |
|---|---|
| `guilds(bool $refresh = false)` | Servers the bot is in: `id`, `name`, `icon` |
| `channels(string $guildId, bool $refresh = false)` | Text and announcement channels: `id`, `name`, `type`, `category` |
| `emojis(string $guildId, bool $refresh = false)` | Custom emojis: `id`, `name`, `animated`, `code` (`<:name:id>`), `url` |
| `channelInGuild(string $guildId, string $channelId)` | `bool` |

**Settings** (meant for admin code; the admin page uses these)

| Method | Returns |
|---|---|
| `isConfigured()` | `bool`: tables present and a bot token set |
| `settings()` | `has_token`, `bot`, `retention_days`, `store_samples`, `max_file_mb`, `invite_url` (never the token) |
| `setBotToken(string $token)` / `clearBotToken()` / `testConnection()` | `['ok', ...]` |
| `saveSettings(array $s)` | `retention_days`, `store_samples`, `max_file_mb` |
| `panel(string $type, array $options = [])` | HTML (see section 8) |

---

## 10. Example: GitHub webhooks (later milestone)

A receiver at e.g. `/webhooks/github` only needs to verify GitHub's signature and pass the event on:

```php
// Verify X-Hub-Signature-256 against the RAW body with your webhook secret first, then:
$event   = preg_replace('/[^a-z_]/', '', strtolower(Server::get('HTTP_X_GITHUB_EVENT')));
$payload = json_decode($rawBody, true) ?: [];
usDiscord('github-' . $event, $payload);   // github-release, github-pull_request, github-push, ...
```

Each event shows up in the Events tab the first time it fires, with its payload available as variables.
You can then route `github-release` to `#project-releases` and `github-pull_request` to a private
`#project-pull-requests` channel.

---

## 11. Data and security notes

- Tables: `plg_discord_settings`, `_events`, `_rules`, `_messages`, `_message_files`, `_files`, `_file_chunks`, `_cache`,
  `_log_state` (log event counters).
  Uninstalling keeps them; drop them manually to remove everything.
- Files are stored in the database in 256 KB chunks, so they work under any `max_allowed_packet`.
  Library files stay until deleted; call files are removed with the log entries that use them. Include the
  tables in your database backups; the Files tab shows how much space they use.
- Upgrading from 0.1.0 (schema 1): files uploaded to a rule become library files with a key made from their
  filename, and `attachment://name` in that rule's embeds becomes `file:key`. This runs on activate/update, or when
  the admin page is opened.
- The last `$data` of every event is stored as a sample (variable picker, previews, test sends). Turn this
  off in Settings if your event data contains personal information.
- Configuration changes, retries and new events are written to the UserSpice log (type `Discord`), and to
  Advanced Log when it is active. The token is never logged.
- `override.php` replaces core `logger()` with an identical copy plus a queue (section 7). It never changes
  what is written to the `logs` table, and Discord problems can't make logging fail. Log notes can contain
  text from visitors (e.g. a username tried at login); mentions in messages stay off unless a rule allows them.
- The plugin only connects to `https://discord.com`. No URL from settings, rules or `$data` is ever fetched
  by the server. Image URLs in embeds are fetched by Discord, not by your server.
