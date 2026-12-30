<?php

namespace Ace;

final class RequestContext
{
    private static ?self $instance = null;

    public string $requestId;
    public ?int $userId = null;
    public ?int $vendorId = null;
    public ?string $role = null;
    /** @var string[] */
    public array $abilities = [];
    public ?int $tokenId = null;
    /** @var array<string, mixed>|null */
    public ?array $user = null;
    /** @var array<string, mixed>|null */
    public ?array $store = null;
    public ?string $ipAddress = null;
    public ?string $userAgent = null;

    public function __construct(?string $requestId = null, ?Request $request = null)
    {
        $headerRequestId = $_SERVER['HTTP_X_REQUEST_ID'] ?? null;

        if ($requestId !== null) {
            $this->requestId = $requestId;
        } elseif (is_string($headerRequestId) && preg_match('/^[A-Za-z0-9._-]{8,64}$/', $headerRequestId)) {
            $this->requestId = $headerRequestId;
        } elseif (function_exists('request_id') && ($currentRequestId = request_id())) {
            $this->requestId = (string) $currentRequestId;
        } else {
            $this->requestId = bin2hex(random_bytes(12));
        }

        $this->ipAddress = isset($_SERVER['REMOTE_ADDR'])
            ? ($request?->ip() ?? (string) $_SERVER['REMOTE_ADDR'])
            : null;
        $this->userAgent = isset($_SERVER['HTTP_USER_AGENT'])
            ? substr((string) $_SERVER['HTTP_USER_AGENT'], 0, 255)
            : null;
    }

    public static function current(): self
    {
        if (self::$instance === null) {
            self::$instance = new self();
        }

        return self::$instance;
    }

    public static function reset(?string $requestId = null, ?Request $request = null): self
    {
        self::$instance = new self($requestId, $request);
        return self::$instance;
    }

    public function isAuthenticated(): bool
    {
        return $this->userId !== null;
    }

    public function isGuest(): bool
    {
        return !$this->isAuthenticated();
    }

    public function isAdmin(): bool
    {
        return in_array($this->role, ['admin_operations', 'admin_finance', 'super_admin'], true);
    }

    public function hasRole(string $role): bool
    {
        return $this->role === $role;
    }

    public function hasAbility(string $ability): bool
    {
        if ($this->role === 'super_admin') {
            return true;
        }

        if (in_array('*', $this->abilities, true)) {
            return true;
        }

        return in_array($ability, $this->abilities, true);
    }
}