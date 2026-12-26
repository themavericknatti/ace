<?php

namespace Ace;

class Session
{
    protected const FLASH_KEY = 'flash_messages';

    /**
     * CSRF token lifetime in seconds (default: 2 hours)
     * After this period, the token is regenerated.
     */
    protected const CSRF_TOKEN_LIFETIME = 7200;

    protected bool $sessionStarted = false;
    protected bool $shouldStartSession = true;
    protected bool $flashMarked = false;

    public function __construct(bool $startSession = true, ?bool $lazy = null)
    {
        $this->shouldStartSession = $startSession;
        $isLazy = $lazy ?? filter_var($_ENV['SESSION_LAZY'] ?? 'false', FILTER_VALIDATE_BOOLEAN);

        if (!isset($_SESSION)) {
            $_SESSION = [];
        }

        // On web routes, auto-start by default so both $app->session and raw $_SESSION work.
        // API routes pass $startSession = false and remain stateless.
        // Set SESSION_LAZY=true to defer session_start() until first Session method call.
        if ($startSession && !$isLazy) {
            $this->ensureStarted();
        }
    }

    /**
     * Start the PHP session lazily on first real read/write.
     * Avoids session file locks and cookies on routes that never use session data.
     */
    protected function ensureStarted(): void
    {
        if ($this->sessionStarted) {
            return;
        }

        if ($this->shouldStartSession && php_sapi_name() !== 'cli' && !headers_sent()) {
            if (session_status() === PHP_SESSION_NONE) {
                // Set secure session cookie parameters
                session_set_cookie_params([
                    'lifetime' => 0,               // Session cookie (expires when browser closes)
                    'path'     => '/',
                    'domain'   => '',               // Current domain only
                    'secure'   => $this->isHttps(), // Only send over HTTPS in production
                    'httponly' => true,              // Prevents JavaScript access to session cookie
                    'samesite' => 'Lax',            // Prevents cross-site request forgery
                ]);

                // Use a custom session name (don't expose default 'PHPSESSID')
                session_name('ACE_SESSION');

                session_start();
                $this->sessionStarted = true;

                // Regenerate session ID periodically to prevent session fixation
                $this->preventSessionFixation();
            }
        } elseif (!isset($_SESSION)) {
            $_SESSION = [];
        }

        if (!$this->flashMarked) {
            $this->flashMarked = true;
            $flashMessages = $_SESSION[self::FLASH_KEY] ?? [];
            foreach ($flashMessages as $key => &$flashMessage) {
                $flashMessage['remove'] = true;
            }
            $_SESSION[self::FLASH_KEY] = $flashMessages;
        }
    }

    /**
     * Whether a real PHP session was started for this request.
     */
    public function isStarted(): bool
    {
        return $this->sessionStarted;
    }

    /**
     * Regenerate the session ID (call after privilege changes such as login).
     */
    public function regenerateId(): void
    {
        $this->ensureStarted();
        if ($this->sessionStarted && session_status() === PHP_SESSION_ACTIVE) {
            session_regenerate_id(true);
        }
    }

    /**
     * Set a flash message
     */
    public function setFlash(string $key, mixed $value): void
    {
        $this->ensureStarted();
        $_SESSION[self::FLASH_KEY][$key] = [
            'remove' => false,
            'value' => $value
        ];
    }

    /**
     * Get a flash message
     */
    public function getFlash(string $key): mixed
    {
        $this->ensureStarted();
        return $_SESSION[self::FLASH_KEY][$key]['value'] ?? false;
    }

    /**
     * Set a standard session variable
     */
    public function set(string $key, mixed $value): void
    {
        $this->ensureStarted();
        $_SESSION[$key] = $value;
    }

    /**
     * Get a session variable
     */
    public function get(string $key): mixed
    {
        $this->ensureStarted();
        return $_SESSION[$key] ?? null;
    }

    /**
     * Remove a session variable
     */
    public function remove(string $key): void
    {
        $this->ensureStarted();
        unset($_SESSION[$key]);
    }

    /**
     * Check if a session key exists
     */
    public function has(string $key): bool
    {
        $this->ensureStarted();
        return isset($_SESSION[$key]);
    }

    // -------------------------------------------------------
    //  CSRF Token Management
    // -------------------------------------------------------

    /**
     * Retrieve or generate a time-limited CSRF token.
     *
     * Token is regenerated when:
     * - No token exists yet (first visit)
     * - The token has exceeded its lifetime (expired)
     *
     * The token uses 256 bits of cryptographic randomness (bin2hex(random_bytes(32))).
     */
    public function getCsrfToken(): string
    {
        $token = $this->get('csrf_token');
        $createdAt = $this->get('csrf_token_time');
        $now = time();

        // Regenerate if token is missing or expired
        if (!$token || !$createdAt || ($now - $createdAt) > self::CSRF_TOKEN_LIFETIME) {
            $token = bin2hex(random_bytes(32));
            $this->set('csrf_token', $token);
            $this->set('csrf_token_time', $now);
        }

        return $token;
    }

    /**
     * Validate a submitted CSRF token against the session token.
     * Uses hash_equals() to prevent timing attacks.
     *
     * @return bool True if valid, false otherwise
     */
    public function validateCsrfToken(string $submittedToken): bool
    {
        $sessionToken = $this->get('csrf_token');
        $createdAt = $this->get('csrf_token_time');
        $now = time();

        // Token must exist
        if (empty($sessionToken) || empty($submittedToken)) {
            return false;
        }

        // Token must not be expired
        if (!$createdAt || ($now - $createdAt) > self::CSRF_TOKEN_LIFETIME) {
            // Force regeneration on next getCsrfToken() call
            $this->remove('csrf_token');
            $this->remove('csrf_token_time');
            return false;
        }

        // Timing-safe comparison
        return hash_equals($sessionToken, $submittedToken);
    }

    /**
     * Force-regenerate the CSRF token (e.g. after login to prevent session fixation)
     */
    public function regenerateCsrfToken(): string
    {
        $token = bin2hex(random_bytes(32));
        $this->set('csrf_token', $token);
        $this->set('csrf_token_time', time());
        return $token;
    }

    // -------------------------------------------------------
    //  Session Security
    // -------------------------------------------------------

    /**
     * Regenerate session ID periodically to prevent session fixation attacks.
     * Regenerates every 30 minutes.
     */
    protected function preventSessionFixation(): void
    {
        $regenerateInterval = 1800; // 30 minutes
        $lastRegenerated = $_SESSION['_session_regenerated_at'] ?? 0;

        if (time() - $lastRegenerated > $regenerateInterval) {
            session_regenerate_id(true); // Delete old session file
            $_SESSION['_session_regenerated_at'] = time();
        }
    }

    /**
     * Destroy the session entirely (e.g. on logout)
     */
    public function destroy(): void
    {
        if (!$this->sessionStarted && $this->shouldStartSession && isset($_COOKIE['ACE_SESSION'])) {
            $this->ensureStarted();
        }
        $_SESSION = [];

        if (ini_get('session.use_cookies') && session_status() === PHP_SESSION_ACTIVE) {
            $params = session_get_cookie_params();
            setcookie(session_name(), '', [
                'expires' => time() - 42000,
                'path' => $params['path'] ?? '/',
                'domain' => $params['domain'] ?? '',
                'secure' => (bool) ($params['secure'] ?? false),
                'httponly' => (bool) ($params['httponly'] ?? true),
                'samesite' => $params['samesite'] ?? 'Lax',
            ]);
        }

        if (session_status() === PHP_SESSION_ACTIVE) {
            session_destroy();
        }
    }

    /**
     * Check if connection is HTTPS
     */
    protected function isHttps(): bool
    {
        if ((!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off')
            || ($_SERVER['SERVER_PORT'] ?? 0) == 443) {
            return true;
        }

        // Only trust proxy headers from configured trusted proxies.
        $remote = $_SERVER['REMOTE_ADDR'] ?? '';
        $trusted = array_values(array_filter(array_map('trim', explode(',', $_ENV['TRUSTED_PROXIES'] ?? '127.0.0.1,::1'))));
        if (in_array($remote, $trusted, true)
            && strtolower((string) ($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '')) === 'https') {
            return true;
        }

        return false;
    }

    /**
     * Clean up expired flash messages at the end of the request lifecycle
     */
    public function __destruct()
    {
        if (!isset($_SESSION) || !$this->sessionStarted) {
            // For stateless/API and CLI requests there is no persistent session.
            if (php_sapi_name() !== 'cli') {
                return;
            }
        }
        if (!isset($_SESSION)) return;

        $flashMessages = $_SESSION[self::FLASH_KEY] ?? [];
        foreach ($flashMessages as $key => $flashMessage) {
            if ($flashMessage['remove']) {
                unset($flashMessages[$key]);
            }
        }
        $_SESSION[self::FLASH_KEY] = $flashMessages;
    }
}
