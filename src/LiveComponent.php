<?php

declare(strict_types=1);

namespace Ace;

use InvalidArgumentException;
use ReflectionMethod;

abstract class LiveComponent
{
    /** @var array<string, mixed> */
    protected array $state = [];

    /** @var string[] */
    protected array $actions = [];

    protected function mount(array $props): void
    {
    }

    abstract public function render(): string;

    final public function initialize(array $props): void
    {
        $this->mount($props);
        $this->snapshot();
    }

    final public function hydrate(array $state): void
    {
        foreach ($this->state as $key => $default) {
            if (array_key_exists($key, $state)) {
                $this->state[$key] = $state[$key];
            }
        }
        $this->snapshot();
    }

    /** @return array<string, mixed> */
    final public function snapshot(): array
    {
        if (!self::isSafeState($this->state)) {
            throw new InvalidArgumentException('Live component state must contain only JSON-safe values.');
        }

        $encoded = json_encode($this->state, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        if ($encoded === false || strlen($encoded) > 16384) {
            throw new InvalidArgumentException('Live component state must be valid JSON and no larger than 16 KB.');
        }

        return $this->state;
    }

    final public function invokeAction(string $action, array $parameters): void
    {
        if (!in_array($action, $this->actions, true)) {
            throw ApiException::forbidden('LIVE_ACTION_NOT_ALLOWED', 'This component action is not available.');
        }

        if (!preg_match('/^[A-Za-z_][A-Za-z0-9_]*$/', $action) || !method_exists($this, $action)) {
            throw ApiException::forbidden('LIVE_ACTION_NOT_ALLOWED', 'This component action is not available.');
        }

        $method = new ReflectionMethod($this, $action);
        if (!$method->isPublic() || $method->isStatic() || $method->isConstructor()
            || $method->getDeclaringClass()->getName() === self::class
            || str_starts_with($action, '__')
            || in_array($action, ['render', 'initialize', 'hydrate', 'snapshot', 'invokeAction'], true)) {
            throw ApiException::forbidden('LIVE_ACTION_NOT_ALLOWED', 'This component action is not available.');
        }

        Application::$app->container->call([$this, $action], $parameters);
        $this->snapshot();
    }

    protected function view(string $view, array $data = []): string
    {
        return Application::$app->view->render($view, array_replace($this->state, $data));
    }

    private static function isSafeState(mixed $value, int $depth = 0): bool
    {
        if ($depth > 8) {
            return false;
        }
        if ($value === null || is_scalar($value)) {
            return true;
        }
        if (!is_array($value)) {
            return false;
        }
        foreach ($value as $key => $item) {
            if (!is_string($key) && !is_int($key)) {
                return false;
            }
            if (!self::isSafeState($item, $depth + 1)) {
                return false;
            }
        }
        return true;
    }
}