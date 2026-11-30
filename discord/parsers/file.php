<?php
/**
 * Serves a file from the Discord file library to a panel (thumbnails, previews, downloads).
 *
 *   GET file.php?pid=<panel id>&key=<library key>[&download=1]
 *   GET file.php?pid=<panel id>&id=<file id>[&download=1]     (files that came in with usDiscord() calls)
 *
 * Same access rule as parsers/panel.php: the panel id must be in this session, issued to this user, and its scope
 * must include the file. It is read-only, so (like an <img> URL) it carries no CSRF token.
 * Only PNG/JPEG/GIF/WebP are shown inline; everything else (SVG, HTML, ...) is sent as a download so it
 * can never run as a page on this site.
 */
require_once '../../../../users/init.php';

function usd_file_fail(int $status): void
{
    while (ob_get_level() > 0) ob_end_clean();
    http_response_code($status);
    header('Content-Type: text/plain; charset=utf-8');
    header('X-Content-Type-Options: nosniff');
    header('Cache-Control: no-store');
    echo $status === 404 ? 'Not found' : 'Forbidden';
    exit;
}

if (!class_exists('UsDiscord') || !pluginActive('discord', true)) usd_file_fail(404);
if (Server::get('REQUEST_METHOD') !== 'GET') usd_file_fail(403);

$pid = Input::get('pid');
$panels = Session::get('usdiscord_panels');
if (!preg_match('/^[a-f0-9]{24}$/', $pid) || !is_array($panels) || !isset($panels[$pid])) usd_file_fail(403);
$scope = $panels[$pid];
$uid = (isset($user) && $user->isLoggedIn()) ? (int)$user->data()->id : 0;
if ((int)$scope['_uid'] !== $uid) usd_file_fail(403);
if (!empty($scope['admin']) && !UsDiscord::isAdmin()) usd_file_fail(403);

$library = array_key_exists('library', $scope) ? $scope['library'] : false;   // null = all files (so not ??)
if ($library === false) usd_file_fail(403);
$key = strtolower(Input::get('key'));
$id = Input::get('id');
if ($key !== '') {
    if (!UsDiscordFiles::validKey($key)) usd_file_fail(404);
    if ($library !== null && !in_array($key, (array)$library, true)) usd_file_fail(404);
    $meta = UsDiscordFiles::byKey($key);
} elseif (ctype_digit($id)) {
    $meta = UsDiscordFiles::byId((int)$id);
    if ($meta && $meta['scope'] === 'call' && empty($scope['call_files'])) usd_file_fail(404);
    if ($meta && $meta['scope'] === 'library' && $library !== null && !in_array($meta['key'], (array)$library, true)) usd_file_fail(404);
} else {
    usd_file_fail(404);
}
if (!$meta) usd_file_fail(404);

$etag = '"' . substr($meta['sha256'], 0, 32) . '"';
if (trim((string)Server::get('HTTP_IF_NONE_MATCH')) === $etag) {
    while (ob_get_level() > 0) ob_end_clean();
    http_response_code(304);
    header('ETag: ' . $etag);
    exit;
}
$f = UsDiscordFiles::load($meta['id']);
if (!$f) usd_file_fail(404);

$inline = $meta['is_image'] && Input::get('download') !== '1';
while (ob_get_level() > 0) ob_end_clean();
header('Content-Type: ' . ($inline ? $meta['mime'] : 'application/octet-stream'));
header('Content-Length: ' . strlen($f['data']));
header('Content-Disposition: ' . ($inline ? 'inline' : 'attachment') . '; filename="' . $meta['filename'] . '"');   // cleanName(): [A-Za-z0-9._-] only
header('X-Content-Type-Options: nosniff');
header("Content-Security-Policy: default-src 'none'; sandbox");
header('Cache-Control: private, max-age=300');
header('ETag: ' . $etag);
echo $f['data'];
exit;
