<?php
// Toggle the OD/OS pane order preference for this session and redirect back.
require __DIR__ . '/config.php';
require_once __DIR__ . '/lib/auth.php';
hamlet_require_user();

$_SESSION['od_first'] = !($_SESSION['od_first'] ?? false);

// Redirect back to wherever the user came from. Basic host check ensures we
// only ever redirect within this application.
$back = $_SERVER['HTTP_REFERER'] ?? '';
if ($back !== '') {
    $host = parse_url($back, PHP_URL_HOST);
    if ($host !== ($_SERVER['HTTP_HOST'] ?? '')) $back = '';
}
header('Location: ' . ($back !== '' ? $back : $file));
exit;
