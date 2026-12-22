<?php

namespace Ace;

use Ace\Exceptions\AuthorizationException;

/**
 * Gate — Central authorization manager that resolves abilities to policies.
 *
 * Policy auto-discovery:
 *   App\Models\Post  =>  App\Policies\PostPolicy
 *   (override via config/policies.php or Gate::policy())
 *
 * Quick usage:
 *   Gate::allows('update', $post);          // bool
 *   Gate::denies('delete', $post);          // bool
 *   Gate::authorize('create', Post::class); // throws AuthorizationException (403)
 *   Gate::define('manage-settings', fn($user) => $user?->is_admin == 1);
 *   Gate::any(['update', 'delete'], $post);
 *   Gate::withUser($user, fn() => Gate::allows('view', $post));
 */
class Gate
{
    /** @var array<string, class-string<Policy>> explicit model => policy map */
    protected static array $policies = [];

    /** @var array<string, callable> global closure-based abilities */
    protected static array $abilities = [];

    /** Default namespace used when auto-discovering policies. */
    protected static string $policyNamespace = 'App\\Policies';

    protected static bool $hasActorOverride = false;
    protected static mixed $actorOverride = null;

    /**
     * Explicitly map a model class to a policy class.
     */
    public static function policy(string $modelClass, string $policyClass): void
    {
        static::$policies[ltrim($modelClass, '\\')] = ltrim($policyClass, '\\');
    }

    /**
     * Register multiple model => policy mappings.
     */
    public static function policies(array $map): void
    {
        foreach ($map as $modelClass => $policyClass) {
            if (is_string($modelClass) && is_string($policyClass) && $modelClass !== '' && $policyClass !== '') {
                static::policy($modelClass, $policyClass);
            }
        }
    }

    /**
     * Set the namespace used for policy auto-discovery.
     */
    public static function policyNamespace(string $namespace): void
    {
        $namespace = trim($namespace, '\\');
        if ($namespace !== '') {
            static::$policyNamespace = $namespace;
        }
    }

    /**
     * Define a global ability that is not tied to a model/policy.
     */
    public static function define(string $ability, callable $callback): void
    {
        static::$abilities[$ability] = $callback;
    }

    /**
     * Clear all registered policies, abilities, namespace and actor override.
     */
    public static function reset(): void
    {
        static::$policies = [];
        static::$abilities = [];
        static::$policyNamespace = 'App\\Policies';
        static::$hasActorOverride = false;
        static::$actorOverride = null;
    }

    /**
     * Resolve the current actor (user). Uses Actor override if set.
     */
    public static function user(): mixed
    {
        if (static::$hasActorOverride) {
            return static::$actorOverride;
        }
        return isset(Application::$app) ? Application::$app->user : null;
    }

    /**
     * Run a callback with a specific actor, restoring the previous actor afterwards.
     */
    public static function withUser(mixed $user, callable $callback): mixed
    {
        $previousHasOverride = static::$hasActorOverride;
        $previousActor = static::$actorOverride;

        static::$hasActorOverride = true;
        static::$actorOverride = $user;

        try {
            return $callback();
        } finally {
            static::$hasActorOverride = $previousHasOverride;
            static::$actorOverride = $previousActor;
        }
    }

    /**
     * Determine if the current actor is allowed to perform the ability.
     */
    public static function allows(string $ability, mixed ...$arguments): bool
    {
        return static::allowsFor(static::user(), $ability, ...$arguments);
    }

    /**
     * Determine if the current actor is denied the ability.
     */
    public static function denies(string $ability, mixed ...$arguments): bool
    {
        return !static::allows($ability, ...$arguments);
    }

    /**
     * Determine if a specific actor is allowed to perform the ability.
     */
    public static function allowsFor(mixed $user, string $ability, mixed ...$arguments): bool
    {
        return static::evaluate($user, $ability, $arguments);
    }

    /**
     * Determine if a specific actor is denied the ability.
     */
    public static function deniesFor(mixed $user, string $ability, mixed ...$arguments): bool
    {
        return !static::allowsFor($user, $ability, ...$arguments);
    }

    /**
     * Determine if any ability in the list is allowed.
     */
    public static function any(array $abilities, mixed ...$arguments): bool
    {
        foreach ($abilities as $ability) {
            if (is_string($ability) && static::allows($ability, ...$arguments)) {
                return true;
            }
        }
        return false;
    }

    /**
     * Determine if none of the abilities in the list is allowed.
     */
    public static function none(array $abilities, mixed ...$arguments): bool
    {
        return !static::any($abilities, ...$arguments);
    }

    /**
     * Authorize the current actor or throw AuthorizationException (403).
     */
    public static function authorize(string $ability, mixed ...$arguments): true
    {
        static::authorizeFor(static::user(), $ability, ...$arguments);
        return true;
    }

    /**
     * Authorize a specific actor or throw AuthorizationException (403).
     */
    public static function authorizeFor(mixed $user, string $ability, mixed ...$arguments): true
    {
        if (!static::evaluate($user, $ability, $arguments)) {
            $subject = $arguments[0] ?? null;
            throw AuthorizationException::forAbility(
                $ability,
                is_object($subject) || is_string($subject) ? $subject : null
            );
        }
        return true;
    }

    /**
     * Find the policy instance responsible for the given model instance or class.
     */
    public static function getPolicyFor(object|string $model): ?Policy
    {
        $modelClass = is_object($model) ? get_class($model) : ltrim($model, '\\');

        if (!class_exists($modelClass)) {
            return null;
        }

        $class = $modelClass;
        while ($class !== '') {
            $policyClass = static::resolvePolicyClass($class);
            if ($policyClass !== null) {
                if (!class_exists($policyClass)) {
                    throw new \RuntimeException("Policy class [{$policyClass}] for model [{$modelClass}] does not exist.");
                }

                $policy = new $policyClass();
                if (!$policy instanceof Policy) {
                    throw new \RuntimeException("Policy [{$policyClass}] must extend " . Policy::class . '.');
                }
                return $policy;
            }

            $parent = get_parent_class($class);
            $class = $parent ?: '';
        }

        return null;
    }

    /**
     * Core evaluation pipeline: global ability -> policy before() -> policy method.
     */
    protected static function evaluate(mixed $user, string $ability, array $arguments): bool
    {
        if (isset(static::$abilities[$ability])) {
            $result = (static::$abilities[$ability])($user, ...$arguments);
            if ($result !== null) {
                return (bool) $result;
            }
        }

        $policy = null;
        $policyArguments = $arguments;
        $first = $arguments[0] ?? null;

        if (is_object($first)) {
            $policy = static::getPolicyFor($first);
        } elseif (is_string($first) && class_exists($first)) {
            $policy = static::getPolicyFor($first);
            if ($policy !== null) {
                // Class-string was used only to locate the policy (create/viewAny).
                array_shift($policyArguments);
            }
        }

        if ($policy === null) {
            return false;
        }

        if (is_callable([$policy, 'before'])) {
            $before = $policy->before($user, $ability, ...$arguments);
            if ($before !== null) {
                return (bool) $before;
            }
        }

        $method = static::resolvePolicyMethod($policy, $ability);
        if ($method === null) {
            return false;
        }

        return (bool) $policy->{$method}($user, ...$policyArguments);
    }

    /**
     * Resolve the policy class for a model class via map or convention.
     */
    protected static function resolvePolicyClass(string $modelClass): ?string
    {
        if (isset(static::$policies[$modelClass])) {
            return static::$policies[$modelClass];
        }

        $lastSeparator = strrpos($modelClass, '\\');
        $shortName = $lastSeparator === false ? $modelClass : substr($modelClass, $lastSeparator + 1);
        if ($shortName === '' || $shortName === 'Model') {
            return null;
        }

        $candidates = [];

        // App\Models\Post => App\Policies\PostPolicy
        if (str_contains($modelClass, '\\Models\\')) {
            $candidates[] = str_replace('\\Models\\', '\\Policies\\', $modelClass) . 'Policy';
        }

        // App\Models\Post => <configured namespace>\PostPolicy
        $candidates[] = static::$policyNamespace . '\\' . $shortName . 'Policy';

        // App\Domain\Post => App\Domain\Policies\PostPolicy
        if ($lastSeparator !== false) {
            $namespace = substr($modelClass, 0, $lastSeparator);
            $candidates[] = $namespace . '\\Policies\\' . $shortName . 'Policy';
        }

        foreach (array_unique($candidates) as $candidate) {
            if (class_exists($candidate)) {
                return $candidate;
            }
        }

        return null;
    }

    /**
     * Resolve a policy method considering exact and kebab/snake-cased abilities.
     */
    protected static function resolvePolicyMethod(Policy $policy, string $ability): ?string
    {
        $ability = trim($ability);
        if ($ability === '') {
            return null;
        }

        $camel = preg_replace_callback(
            '/[-_ ]+([a-zA-Z0-9])/',
            static fn(array $m): string => strtoupper($m[1]),
            $ability
        ) ?? $ability;

        $candidates = array_unique([$ability, $camel, lcfirst($camel)]);

        foreach ($candidates as $candidate) {
            if (!method_exists($policy, $candidate)) {
                continue;
            }
            try {
                $reflection = new \ReflectionMethod($policy, $candidate);
                if ($reflection->isPublic() && !$reflection->isStatic()) {
                    return $candidate;
                }
            } catch (\ReflectionException) {
                continue;
            }
        }

        return null;
    }
}
