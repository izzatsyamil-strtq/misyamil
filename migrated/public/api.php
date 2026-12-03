<?php

declare(strict_types=1);

/**
 * MedCare CRM - API gateway front controller.
 *
 * Apache rewrites /api and /api/* to this file (docker/apache/api-gateway.conf).
 * /api.php/... also works without the rewrite. Routes live in routes/routes.php.
 *
 * The HTML pages in public/ are unchanged and keep working side by side. Both share
 * the same login: a JWT from POST /api/auth/login is also set as the HttpOnly cookie,
 * and a token from the HTML login is accepted by the API.
 */

// The legacy config/config.php turns display_errors on. A JSON API must never print
// PHP warnings into a response body, so switch it off before loading anything.
ini_set('display_errors', '0');

require_once __DIR__ . '/../config/config.php';
ini_set('display_errors', '0');

require_once __DIR__ . '/../includes/api.php';
require_once __DIR__ . '/../classes/ApiRouter.php';

set_exception_handler('api_handle_exception');

api_send_common_headers();

$method = api_request_method();

if (api_handle_cors($method)) {
    exit; // CORS preflight answered.
}

try {
    // includes/auth.php starts the session; loaded inside try so a DB/JWT config error
    // still returns the JSON error envelope.
    require_once __DIR__ . '/../includes/auth.php';

    $router = new ApiRouter();
    require __DIR__ . '/../routes/routes.php';

    $router->dispatch($method, api_request_path());
} catch (Throwable $e) {
    api_handle_exception($e);
}
