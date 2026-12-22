<?php
// Sign-in via LecAuth, the site-wide sign-in (github.com/Phaethon-net/LecAuth).
//
// config.ini:
//   [auth]
//   guard = "D:/WebRoot/auth/lib/guard.php"   ; default when the section is missing
//   guard = ""                                 ; no sign-in (anyone who can reach Hamlet)

/**
 * Returns the signed-in user, or stops the request: pages go to the sign-in page,
 * $api requests (PDF fetches) get a 401. Returns null when sign-in is turned off.
 */
function hamlet_require_user(bool $api = false): ?array
{
    global $ini;
    $guard = (string)($ini['auth']['guard'] ?? 'D:/WebRoot/auth/lib/guard.php');
    if ($guard === '') {
        return null;
    }
    if (!is_file($guard)) {
        error_log("Hamlet: sign-in component missing: $guard");
        http_response_code(500);
        header('Content-Type: text/plain; charset=utf-8');
        exit('Hamlet is set to require sign-in, but the sign-in component is missing. Please tell IT.');
    }
    require_once $guard;
    return lec_auth_require(['api' => $api]);
}
