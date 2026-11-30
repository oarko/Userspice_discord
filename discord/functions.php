<?php
// Loaded by UserSpice (users/helpers/helpers.php) on every request while the plugin is active.
// Keep this file light: it only registers the classes and the usDiscord() shortcut.
require_once __DIR__ . '/classes/UsDiscordSchema.php';
require_once __DIR__ . '/classes/UsDiscordTemplate.php';
require_once __DIR__ . '/classes/UsDiscordMessage.php';
require_once __DIR__ . '/classes/UsDiscordClient.php';
require_once __DIR__ . '/classes/UsDiscordFiles.php';
require_once __DIR__ . '/classes/UsDiscord.php';
require_once __DIR__ . '/classes/UsDiscordLogEvents.php';

if (!function_exists('usDiscord')) {
    /**
     * Fire a Discord event. Shortcut for UsDiscord::trigger(); see DOCS.md.
     *   usDiscord('github-pull', $payload);
     *   usDiscord('build-done', $data, ['files' => ['/path/report.pdf']]);
     */
    function usDiscord(string $event, array $data = [], array $options = []): array
    {
        return UsDiscord::trigger($event, $data, $options);
    }
}
