<?php

declare(strict_types=1);

/**
 * /api/auth/* - login, logout, current user. All the authentication logic stays in
 * includes/auth.php; this controller only maps it to HTTP.
 */

require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/api.php';

final class AuthController
{
    /**
     * POST /api/auth/login  {"username": "...", "password": "..."}   (public)
     *
     * 200 {"data": {"token", "token_type", "expires_at", "expires_in", "user"}}
     * 401 one generic message for unknown user / wrong password / inactive / DB error,
     *     matching the HTML login page (no username enumeration).
     */
    public static function login(array $params): never
    {
        $body     = api_json_body();
        $username = $body['username'] ?? null;
        $password = $body['password'] ?? null;

        if (!is_string($username) || !is_string($password) || trim($username) === '' || $password === '') {
            throw ApiException::validation(['username and password are required strings.']);
        }

        // The password is passed through untouched (no trim) and is never logged.
        $result = auth_api_login(trim($username), $password);
        unset($password, $body);

        if ($result === null) {
            api_error(401, 'invalid_credentials', 'Invalid clinic credentials.');
        }

        api_json($result);
    }

    /**
     * POST /api/auth/logout
     *
     * Destroys the session and clears the auth cookie. JWTs are stateless: a Bearer token
     * already copied by a client stays valid until it expires (JWT_EXP).
     */
    public static function logout(array $params): never
    {
        auth_logout();
        api_json(['logged_out' => true]);
    }

    /**
     * GET /api/auth/me
     */
    public static function me(array $params): never
    {
        api_json(auth_current_profile());
    }
}
