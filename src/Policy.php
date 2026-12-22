<?php

namespace Ace;

/**
 * Policy — Base class for model authorization policies.
 *
 * A policy is a small class that answers "can this user perform this action
 * on this model?". Create one per model in `app/Policies/{Model}Policy.php`
 * and implement ability methods that return `bool`.
 *
 * Example ability methods:
 *   viewAny(?Model $user): bool
 *   view(?Model $user, Post $post): bool
 *   create(?Model $user): bool
 *   update(?Model $user, Post $post): bool
 *   delete(?Model $user, Post $post): bool
 *   restore(?Model $user, Post $post): bool
 *   forceDelete(?Model $user, Post $post): bool
 */
abstract class Policy
{
    /**
     * Optional global hook executed before any ability method.
     *
     * Define this method in a policy to bypass all abilities:
     *
     *   public function before(?Model $user, string $ability, mixed ...$arguments): ?bool
     *   {
     *       return $this->hasRole($user, 'super-admin') ? true : null;
     *   }
     *
     * Return true to allow everything, false to deny everything, or null to
     * continue to the specific ability method.
     */

    /**
     * Readability helpers for ability methods.
     */
    protected function allow(): bool
    {
        return true;
    }

    protected function deny(): bool
    {
        return false;
    }

    /**
     * Whether the user is authenticated.
     */
    protected function isAuthenticated(mixed $user): bool
    {
        return $user !== null;
    }

    /**
     * Whether the user has any of the given roles.
     *
     * Prefers $user->hasRole(), then declared `$roles` property, then the
     * model `roles` attribute (array, JSON string, or comma-separated string).
     */
    protected function hasRole(mixed $user, string ...$roles): bool
    {
        if ($user === null || empty($roles)) {
            return false;
        }

        if (is_object($user) && method_exists($user, 'hasRole')) {
            foreach ($roles as $role) {
                if ($user->hasRole($role)) {
                    return true;
                }
            }
            return false;
        }

        $userRoles = $this->normalizeList($this->userValue($user, 'roles'));
        foreach ($roles as $role) {
            if (in_array($role, $userRoles, true)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Whether the user has any of the given permissions.
     */
    protected function hasPermission(mixed $user, string ...$permissions): bool
    {
        if ($user === null || empty($permissions)) {
            return false;
        }

        if (is_object($user) && method_exists($user, 'hasPermission')) {
            foreach ($permissions as $permission) {
                if ($user->hasPermission($permission)) {
                    return true;
                }
            }
            return false;
        }

        $userPermissions = $this->normalizeList($this->userValue($user, 'permissions'));
        foreach ($permissions as $permission) {
            if (in_array($permission, $userPermissions, true)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Whether the given model belongs to the user via an owner column.
     *
     *   $this->isOwner($user, $post)                 // checks post.user_id
     *   $this->isOwner($user, $post, 'author_id')
     */
    protected function isOwner(mixed $user, mixed $model, string $ownerKey = 'user_id'): bool
    {
        if ($user === null || $model === null) {
            return false;
        }

        $userId = $this->userValue($user, 'id');
        if ($userId === null && is_object($user) && method_exists($user, 'primaryKey')) {
            $userId = $this->userValue($user, (string) $user->primaryKey());
        }

        $ownerId = $this->modelValue($model, $ownerKey);

        return $userId !== null && $ownerId !== null && (string) $userId === (string) $ownerId;
    }

    /**
     * Whether the user owns the model using the model's detected owner key.
     * Falls back to `user_id` then `author_id`.
     */
    protected function owns(mixed $user, mixed $model): bool
    {
        if ($this->isOwner($user, $model, 'user_id')) {
            return true;
        }
        if ($this->modelValue($model, 'user_id') === null && $this->modelValue($model, 'author_id') !== null) {
            return $this->isOwner($user, $model, 'author_id');
        }
        return false;
    }

    protected function userValue(mixed $user, string $key): mixed
    {
        if (is_array($user)) {
            return $user[$key] ?? null;
        }
        if ($user instanceof Model) {
            return $user->raw($key);
        }
        if (is_object($user)) {
            return $user->{$key} ?? null;
        }
        return null;
    }

    protected function modelValue(mixed $model, string $key): mixed
    {
        if (is_array($model)) {
            return $model[$key] ?? null;
        }
        if ($model instanceof Model) {
            return $model->raw($key);
        }
        if (is_object($model)) {
            try {
                return $model->{$key} ?? null;
            } catch (\Throwable) {
                return null;
            }
        }
        return null;
    }

    /**
     * Normalize array / JSON / comma-separated role & permission values.
     *
     * @return string[]
     */
    protected function normalizeList(mixed $value): array
    {
        if (is_array($value)) {
            return array_values(array_map('strval', $value));
        }
        if (is_string($value) && trim($value) !== '') {
            $trimmed = trim($value);
            if (str_starts_with($trimmed, '[')) {
                $decoded = json_decode($trimmed, true);
                if (is_array($decoded)) {
                    return array_values(array_map('strval', $decoded));
                }
            }
            return array_values(array_filter(array_map('trim', explode(',', $trimmed)), static fn($v) => $v !== ''));
        }
        return [];
    }
}
