<?php
// Serves one exam file (PDF or XML) from a patient folder to signed-in users.
//   data.php?id=<patient folder>&f=<file name>
// Replaces fetching the files straight from the data_url web alias, which IIS
// served without any sign-in check.
require __DIR__ . '/config.php';
require_once __DIR__ . '/lib/auth.php';
session_write_close();         // don't hold the session lock while streaming
hamlet_require_user(true);      // 401 if not signed in (PDF.js shows an error; the page itself redirects)

function data_fail(int $code, string $msg): void
{
    http_response_code($code);
    header('Content-Type: text/plain; charset=utf-8');
    header('Cache-Control: no-store');
    exit($msg);
}

$id = isset($_GET['id']) ? (string)$_GET['id'] : '';
$f  = isset($_GET['f'])  ? (string)$_GET['f']  : '';
$ext = strtolower(pathinfo($f, PATHINFO_EXTENSION));
$types = ['pdf' => 'application/pdf', 'xml' => 'application/xml'];

if ($id === '' || $f === '' || !isset($types[$ext])
    || $id !== basename($id) || $f !== basename($f)
    || preg_match('/[\x00-\x1f\\\\\/:*?"<>|]/', $id . $f) || $id === '.' || $id === '..') {
    data_fail(400, 'Bad request.');
}

$root = realpath($path);
$real = realpath(rtrim($path, '/\\') . '/' . $id . '/' . $f);
if (!$root || !$real || !is_file($real)
    || strncasecmp($real, rtrim($root, '\\/') . DIRECTORY_SEPARATOR, strlen(rtrim($root, '\\/')) + 1) !== 0) {
    data_fail(404, 'Not found.');
}

$size = filesize($real);
header('Content-Type: ' . $types[$ext]);
header('Content-Length: ' . $size);
header("Content-Disposition: inline; filename*=UTF-8''" . rawurlencode($f));
header('Cache-Control: private, no-cache');
header('X-Content-Type-Options: nosniff');
readfile($real);
