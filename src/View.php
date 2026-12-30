<?php

namespace Ace;

use Ace\Exceptions\ViteManifestException;
use Closure;
use Exception;

class View
{
    public const COMPILER_VERSION = '2.2';

    private string $viewsDir;
    private string $cacheDir;
    private ?TemplateManager $templates = null;

    private array $sections = [];
    private ?string $currentSection = null;
    private ?string $layout = null;
    private array $componentStack = [];
    private array $pushStack = [];
    private array $pushes = [];
    private array $renderedOnce = [];
    private array $loops = [];
    private int $renderDepth = 0;
    private float $renderDurationMs = 0.0;

    private array $resolvedViews = [];
    private array $compiledViews = [];
    private array $directives = [];
    private ?string $directiveCacheSignature = null;

    private static array $shared = [];
    private static array $composers = [];

    public function __construct(string $viewsDir, string $cacheDir, ?TemplateManager $templates = null)
    {
        $this->viewsDir = $viewsDir;
        $this->cacheDir = $cacheDir;
        $this->templates = $templates;
    }

    /**
     * Register a compiler directive. The callback receives the raw argument
     * expression and must return PHP code without opening or closing tags.
     */
    public function directive(string $name, callable $compiler): static
    {
        if (!preg_match('/^[A-Za-z_][A-Za-z0-9_]*$/', $name)) {
            throw new \InvalidArgumentException('View directive names must be valid identifiers.');
        }

        $this->directives[strtolower($name)] = $compiler;
        $this->directiveCacheSignature = null;
        $this->compiledViews = [];

        return $this;
    }

    // =========================================================================
    // Shared data & view composers
    // =========================================================================

    /**
     * Share data with every view rendered by the framework.
     */
    public static function share(string|array $key, mixed $value = null): void
    {
        if (is_array($key)) {
            foreach ($key as $k => $v) {
                self::$shared[$k] = $v;
            }
            return;
        }

        self::$shared[$key] = $value;
    }

    /**
     * Read shared view data (all data when key is null).
     */
    public static function shared(?string $key = null, mixed $default = null): mixed
    {
        if ($key === null) {
            return self::$shared;
        }

        return array_key_exists($key, self::$shared) ? self::$shared[$key] : $default;
    }

    /**
     * Register a view composer. The callback receives ($data, $viewName, $view)
     * and may return an array of variables to merge into the view.
     *
     * @param string|string[] $views View name(s), supports wildcards like "layouts/*"
     */
    public static function composer(string|array $views, callable $callback): void
    {
        foreach ((array) $views as $pattern) {
            self::$composers[(string) $pattern][] = $callback;
        }
    }

    /**
     * Reset shared data and composers (useful for tests and long-running workers).
     */
    public static function resetShared(): void
    {
        self::$shared = [];
        self::$composers = [];
    }

    // =========================================================================
    // View resolution & rendering
    // =========================================================================

    /**
     * Resolve view file path with multi-template layer support.
     *
     * Lookup Order:
     * 1. Active template specific view: views/templates/{active}/{view}.php
     * 2. Fallback template view: views/templates/{fallback}/{view}.php (if different)
     * 3. Root/Shared view: views/{view}.php
     */
    public function resolveViewFile(string $view): ?string
    {
        $cleanView = str_replace(['..', "\0"], '', $view);
        $cleanView = ltrim($cleanView, '/\\');

        $cacheKey = $cleanView;
        $activeTemplate = null;
        $fallback = null;
        if ($this->templates && $this->templates->isEnabled()) {
            $activeTemplate = $this->templates->resolve();
            $fallback = $this->templates->getFallback();
            $cacheKey .= '|' . $activeTemplate . '|' . $fallback;
        }

        if (array_key_exists($cacheKey, $this->resolvedViews)) {
            return $this->resolvedViews[$cacheKey];
        }

        $resolved = null;

        if ($this->templates && $this->templates->isEnabled()) {
            $templateView = $this->viewsDir . '/templates/' . $activeTemplate . '/' . $cleanView . '.php';
            if (file_exists($templateView)) {
                $resolved = $templateView;
            }

            if ($resolved === null && $fallback !== $activeTemplate) {
                $fallbackView = $this->viewsDir . '/templates/' . $fallback . '/' . $cleanView . '.php';
                if (file_exists($fallbackView)) {
                    $resolved = $fallbackView;
                }
            }
        }

        if ($resolved === null) {
            $standardView = $this->viewsDir . '/' . $cleanView . '.php';
            if (file_exists($standardView)) {
                $resolved = $standardView;
            }
        }

        return $this->resolvedViews[$cacheKey] = $resolved;
    }

    /**
     * Render a view and, when the view declares @extends(), its layout.
     */
    public function render(string $view, array $params = []): string
    {
        $isTopLevel = $this->renderDepth === 0;
        $renderStartedAt = $isTopLevel ? hrtime(true) : 0;

        if ($isTopLevel) {
            $this->resetState();

            $appEnv = strtolower((string) ($_ENV['APP_ENV'] ?? 'development'));
            if ($appEnv === 'development' && random_int(1, 100) === 1) {
                $this->garbageCollectCache();
            }
        }

        $savedLayout = $this->layout;
        $savedSection = $this->currentSection;
        $this->layout = null;
        $this->currentSection = null;
        $this->renderDepth++;

        try {
            return $this->renderView($view, $params);
        } finally {
            if ($isTopLevel) {
                $this->renderDurationMs += max(0, hrtime(true) - $renderStartedAt) / 1_000_000;
            }
            $this->renderDepth--;
            $this->layout = $savedLayout;
            $this->currentSection = $savedSection;

            if ($isTopLevel) {
                $this->resetState();
            }
        }
    }

    public function getRenderDurationMs(): float
    {
        return round($this->renderDurationMs, 2);
    }

    public function resetRenderDuration(): void
    {
        $this->renderDurationMs = 0.0;
    }

    private function renderView(string $view, array $params): string
    {
        $viewFile = $this->resolveViewFile($view);
        if (!$viewFile) {
            throw new Exception("View template '$view' not found.", 404);
        }

        $compiledViewFile = $this->compile($viewFile);
        $viewContent = $this->evaluate($compiledViewFile, $this->prepareData($view, $params));

        if ($this->layout === null) {
            return $viewContent;
        }

        $layoutName = $this->layout;
        $this->layout = null;

        $layoutFile = $this->resolveViewFile($layoutName);
        if (!$layoutFile) {
            throw new Exception("Layout '{$layoutName}' specified in '$view' not found.", 500);
        }

        if (!isset($this->sections['content'])) {
            $this->sections['content'] = $viewContent;
        }

        $compiledLayoutFile = $this->compile($layoutFile);
        return $this->evaluate($compiledLayoutFile, $this->prepareData($layoutName, $params));
    }

    /**
     * Execute a compiled template inside an isolated closure scope where only
     * the supplied view variables and `$this` (the View instance) are visible.
     */
    private function evaluate(string $compiledFile, array $data): string
    {
        $renderer = function (string $__aceViewFile, array $__aceData): void {
            extract($__aceData, EXTR_SKIP);
            include $__aceViewFile;
        };

        $bound = Closure::bind($renderer, $this, static::class);

        ob_start();
        try {
            $bound($compiledFile, $data);
            return (string) ob_get_clean();
        } catch (\Throwable $e) {
            if (ob_get_level() > 0) {
                ob_end_clean();
            }
            throw $e;
        }
    }

    private function prepareData(string $view, array $params): array
    {
        $data = self::$shared;
        foreach ($params as $key => $value) {
            $data[$key] = $value;
        }

        if (!empty(self::$composers)) {
            foreach (self::$composers as $pattern => $callbacks) {
                if (!$this->matchesViewPattern((string) $pattern, $view)) {
                    continue;
                }
                foreach ($callbacks as $callback) {
                    $extra = $callback($data, $view, $this);
                    if (is_array($extra)) {
                        $data = array_merge($data, $extra);
                    }
                }
            }
        }

        return $this->wrapParams($data);
    }

    private function matchesViewPattern(string $pattern, string $view): bool
    {
        if ($pattern === $view) {
            return true;
        }
        if (!str_contains($pattern, '*')) {
            return false;
        }
        $regex = '#^' . str_replace('\*', '.*', preg_quote($pattern, '#')) . '$#i';
        return (bool) preg_match($regex, $view);
    }

    /**
     * Wrap parameter values in ViewData so arrays and objects can be accessed
     * using both -> and [].
     */
    private function wrapParams(array $params): array
    {
        $wrapped = [];
        foreach ($params as $key => $value) {
            $wrapped[$key] = ViewData::wrap($value);
        }
        return $wrapped;
    }

    private function resetState(): void
    {
        $this->sections = [];
        $this->currentSection = null;
        $this->layout = null;
        $this->componentStack = [];
        $this->pushStack = [];
        $this->pushes = [];
        $this->renderedOnce = [];
        $this->loops = [];
    }

    // =========================================================================
    // Sections, layouts, push stacks & components
    // =========================================================================

    public function layout(string $layout): void
    {
        $this->layout = $layout;
    }

    public function startSection(string $name): void
    {
        $this->currentSection = $name;
        ob_start();
    }

    public function setSection(string $name, mixed $content): void
    {
        $this->sections[$name] = self::stringify($content);
    }

    /**
     * Close the current section. Pass true to also echo it (Blade @show).
     */
    public function endSection(bool $show = false): void
    {
        if ($this->currentSection === null) {
            return;
        }

        $content = (string) ob_get_clean();
        $name = $this->currentSection;
        $this->sections[$name] = $content;
        $this->currentSection = null;

        if ($show) {
            echo $content;
        }
    }

    public function endSectionAppend(): void
    {
        if ($this->currentSection === null) {
            return;
        }

        $content = (string) ob_get_clean();
        $name = $this->currentSection;
        $this->sections[$name] = ($this->sections[$name] ?? '') . $content;
        $this->currentSection = null;
    }

    public function endSectionOverwrite(): void
    {
        if ($this->currentSection === null) {
            return;
        }

        $content = (string) ob_get_clean();
        $name = $this->currentSection;
        $this->sections[$name] = $content;
        $this->currentSection = null;
    }

    public function yieldSection(string $name, mixed $default = ''): string
    {
        if (array_key_exists($name, $this->sections)) {
            return (string) $this->sections[$name];
        }

        return self::stringify($default);
    }

    // Push / stack support (@push, @prepend, @stack, @once)
    public function startPush(string $key, bool $prepend = false): void
    {
        $this->pushStack[] = ['key' => $key, 'prepend' => $prepend];
        ob_start();
    }

    public function endPush(): void
    {
        if (empty($this->pushStack)) {
            return;
        }

        $frame = array_pop($this->pushStack);
        $content = (string) ob_get_clean();

        $key = $frame['key'];
        $existing = $this->pushes[$key] ?? '';
        $this->pushes[$key] = $frame['prepend'] ? ($content . $existing) : ($existing . $content);
    }

    public function yieldPushContent(string $key, string $default = ''): string
    {
        return $this->pushes[$key] ?? $default;
    }

    public function shouldRenderOnce(string $id): bool
    {
        if (isset($this->renderedOnce[$id])) {
            return false;
        }
        $this->renderedOnce[$id] = true;
        return true;
    }

    // =========================================================================
    // Loop metadata ($loop)
    // =========================================================================

    public function startLoop(iterable $data): void
    {
        $count = null;
        if (is_array($data) || $data instanceof \Countable) {
            $count = count($data);
        }

        $this->loops[] = [
            'data' => $data,
            'count' => $count,
            'index' => -1,
            'ran' => false,
            'depth' => count($this->loops) + 1,
            'parent' => $this->currentLoop(),
        ];
    }

    public function loopData(): iterable
    {
        $index = count($this->loops) - 1;
        return $index >= 0 ? $this->loops[$index]['data'] : [];
    }

    public function nextLoop(): ViewLoop
    {
        $index = count($this->loops) - 1;
        if ($index < 0) {
            return new ViewLoop(0);
        }

        $this->loops[$index]['index']++;
        $this->loops[$index]['ran'] = true;
        $loop = $this->loops[$index];

        return new ViewLoop($loop['index'], $loop['count'], $loop['depth'], $loop['parent']);
    }

    public function popLoop(): void
    {
        array_pop($this->loops);
    }

    public function loopRan(): bool
    {
        $index = count($this->loops) - 1;
        return $index >= 0 && $this->loops[$index]['ran'];
    }

    public function currentLoop(): ?ViewLoop
    {
        $index = count($this->loops) - 1;
        if ($index < 0) {
            return null;
        }

        $loop = $this->loops[$index];
        if ($loop['index'] < 0) {
            return null;
        }

        return new ViewLoop($loop['index'], $loop['count'], $loop['depth'], $loop['parent']);
    }

    public static function iterable(mixed $value): iterable
    {
        return is_iterable($value) ? $value : [];
    }

    // =========================================================================
    // Includes & components
    // =========================================================================

    public function include(string $view, array $params = []): string
    {
        $savedLayout = $this->layout;
        $savedSection = $this->currentSection;
        $this->layout = null;
        $this->currentSection = null;

        try {
            return $this->renderSubView($view, $params);
        } finally {
            $this->layout = $savedLayout;
            $this->currentSection = $savedSection;
        }
    }

    public function includeIf(string $view, array $params = []): string
    {
        return $this->resolveViewFile($view) !== null ? $this->include($view, $params) : '';
    }

    /**
     * Include the first view that exists from the given list.
     *
     * @param array<int, string> $views
     */
    public function includeFirst(array $views, array $params = []): string
    {
        foreach ($views as $view) {
            if (is_string($view) && $view !== '' && $this->resolveViewFile($view) !== null) {
                return $this->include($view, $params);
            }
        }
        return '';
    }

    public function includeWhen(bool $condition, string $view, array $params = []): string
    {
        return $condition ? $this->include($view, $params) : '';
    }

    public function includeUnless(bool $condition, string $view, array $params = []): string
    {
        return $condition ? '' : $this->include($view, $params);
    }

    public function renderEach(string $view, iterable $items, string $itemKey, ?string $emptyView = null): string
    {
        $output = '';
        $index = 0;

        foreach ($items as $key => $item) {
            $output .= $this->include($view, [
                $itemKey => $item,
                'key' => $key,
                'index' => $index,
            ]);
            $index++;
        }

        if ($index === 0 && $emptyView !== null && $emptyView !== '') {
            $output .= $this->include($emptyView);
        }

        return $output;
    }

    private function renderSubView(string $view, array $params): string
    {
        $viewFile = $this->resolveViewFile($view);
        if (!$viewFile) {
            throw new Exception("Included view template '$view' not found.", 404);
        }

        $compiledViewFile = $this->compile($viewFile);
        return $this->evaluate($compiledViewFile, $this->prepareData($view, $params));
    }

    public function startComponent(string $view, array $params = []): void
    {
        $this->componentStack[] = [
            'view' => $view,
            'params' => $params,
            'slots' => [],
        ];
        ob_start();
    }

    public function endComponent(): string
    {
        if (empty($this->componentStack)) {
            return '';
        }

        $component = array_pop($this->componentStack);
        $slotContent = (string) ob_get_clean();

        $params = $component['params'];
        $params['slot'] = new HtmlString($slotContent);

        foreach ($component['slots'] as $name => $content) {
            $params[$name] = new HtmlString((string) $content);
        }

        return $this->include($component['view'], $params);
    }

    public function startSlot(string $name): void
    {
        ob_start();
        if (!empty($this->componentStack)) {
            $lastIndex = count($this->componentStack) - 1;
            $this->componentStack[$lastIndex]['active_slot'] = $name;
        }
    }

    public function endSlot(): void
    {
        if (empty($this->componentStack)) {
            ob_end_clean();
            return;
        }

        $lastIndex = count($this->componentStack) - 1;
        $activeSlot = $this->componentStack[$lastIndex]['active_slot'] ?? null;

        if ($activeSlot) {
            $this->componentStack[$lastIndex]['slots'][$activeSlot] = new HtmlString((string) ob_get_clean());
            unset($this->componentStack[$lastIndex]['active_slot']);
        } else {
            ob_end_clean();
        }
    }

    public function getTemplates(): ?TemplateManager
    {
        return $this->templates;
    }

    public function setTemplates(?TemplateManager $templates): self
    {
        $this->templates = $templates;
        $this->resolvedViews = [];
        return $this;
    }

    // =========================================================================
    // Template helpers available from compiled views
    // =========================================================================

    /**
     * Strip internal renderer variables from get_defined_vars() before passing
     * data to partials/components.
     *
     * @param array<string, mixed> $vars
     * @return array<string, mixed>
     */
    public static function scopeData(array $vars): array
    {
        unset($vars['this'], $vars['__aceViewFile'], $vars['__aceData']);

        foreach (array_keys($vars) as $key) {
            if (is_string($key) && str_starts_with($key, '__ace')) {
                unset($vars[$key]);
            }
        }

        return $vars;
    }

    public static function mergeData(array $base, mixed $extra = []): array
    {
        if ($extra instanceof ViewData) {
            $extra = $extra->unwrap();
        }
        if (is_array($extra)) {
            return array_merge($base, $extra);
        }
        return $base;
    }

    /**
     * Escape a value for HTML output. HtmlString is returned untouched.
     */
    public static function escape(mixed $value): string
    {
        if ($value === null) {
            return '';
        }
        if ($value instanceof HtmlString) {
            return (string) $value;
        }
        if (is_bool($value)) {
            return $value ? '1' : '';
        }
        if (is_int($value) || is_float($value)) {
            return (string) $value;
        }
        if (is_string($value)) {
            return htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
        }
        if ($value instanceof \BackedEnum) {
            return htmlspecialchars((string) $value->value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
        }
        if ($value instanceof \UnitEnum) {
            return htmlspecialchars($value->name, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
        }
        if ($value instanceof \Stringable) {
            return htmlspecialchars((string) $value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
        }
        if (is_array($value) || is_object($value)) {
            $json = json_encode($value, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
            return htmlspecialchars($json === false ? '' : $json, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
        }
        if (is_resource($value)) {
            return htmlspecialchars('resource(' . get_resource_type($value) . ')', ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
        }

        return htmlspecialchars((string) $value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }

    /**
     * Build a CSS class string from an array (@class directive).
     */
    public static function toClass(mixed $classes): string
    {
        if (is_string($classes)) {
            return self::escape($classes);
        }
        if (!is_array($classes)) {
            return '';
        }

        return htmlspecialchars(self::buildClassList($classes), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }

    private static function buildClassList(array $classes): string
    {
        $built = [];
        foreach ($classes as $key => $value) {
            if (is_int($key)) {
                if (is_string($value) && trim($value) !== '') {
                    $built[] = $value;
                } elseif (is_array($value)) {
                    $nested = self::buildClassList($value);
                    if ($nested !== '') {
                        $built[] = $nested;
                    }
                }
            } elseif ($value) {
                $built[] = (string) $key;
            }
        }
        return implode(' ', $built);
    }

    /**
     * Build an inline style string from an array (@style directive).
     */
    public static function toStyle(mixed $styles): string
    {
        if (is_string($styles)) {
            return self::escape($styles);
        }
        if (!is_array($styles)) {
            return '';
        }

        $built = [];
        foreach ($styles as $key => $value) {
            if (is_int($key)) {
                if (is_string($value) && trim($value) !== '') {
                    $built[] = rtrim(trim($value), ';') . ';';
                }
            } elseif ($value !== null && $value !== false && $value !== '') {
                $built[] = trim((string) $key) . ': ' . trim((string) $value) . ';';
            }
        }

        return htmlspecialchars(implode(' ', $built), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }

    /**
     * JSON-encode a value safely for inline script use (@json directive).
     */
    public static function toJson(mixed $value, int $flags = 0): string
    {
        $flags |= JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_AMP | JSON_HEX_QUOT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE;
        $json = json_encode($value, $flags);
        return $json === false ? 'null' : $json;
    }

    /**
     * Whether the application is running in one of the given environments (@env).
     */
    public static function environment(string ...$environments): bool
    {
        $env = Application::$app->config['env'] ?? null;
        if ($env === null) {
            $env = $_ENV['APP_ENV'] ?? (getenv('APP_ENV') ?: 'production');
        }
        $env = strtolower((string) $env);

        foreach ($environments as $candidate) {
            if (strtolower((string) $candidate) === $env) {
                return true;
            }
        }

        return false;
    }

    /**
     * Resolve the first validation error for a field from model errors,
     * a passed $errors bag, or the session flash bag (@error directive).
     *
     * @param array<string, mixed> $vars
     */
    public static function errorMessage(string $field, array $vars = []): ?string
    {
        foreach ($vars as $name => $value) {
            if ($value instanceof ViewData) {
                $value = $value->unwrap();
            }

            if ($value instanceof Model) {
                if ($value->hasError($field)) {
                    return $value->getFirstError($field);
                }
                continue;
            }

            if ($name === 'errors' && (is_array($value) || $value instanceof \ArrayAccess)) {
                $message = self::extractErrorMessage($value, $field);
                if ($message !== null) {
                    return $message;
                }
            }
        }

        $session = Application::$app->session ?? null;
        if ($session) {
            $flashErrors = $session->getFlash('errors');
            if (is_array($flashErrors)) {
                $message = self::extractErrorMessage($flashErrors, $field);
                if ($message !== null) {
                    return $message;
                }
            }
        }

        return null;
    }

    private static function extractErrorMessage(array|\ArrayAccess $errors, string $field): ?string
    {
        if (isset($errors[$field])) {
            $value = $errors[$field];
            if (is_array($value)) {
                return isset($value[0]) ? (string) $value[0] : null;
            }
            return (string) $value;
        }

        $current = $errors;
        foreach (explode('.', $field) as $segment) {
            if (is_array($current) && array_key_exists($segment, $current)) {
                $current = $current[$segment];
            } elseif ($current instanceof \ArrayAccess && isset($current[$segment])) {
                $current = $current[$segment];
            } else {
                return null;
            }
        }

        if (is_array($current)) {
            return isset($current[0]) ? (string) $current[0] : null;
        }

        return $current !== null ? (string) $current : null;
    }

    private static function stringify(mixed $value): string
    {
        if ($value === null) {
            return '';
        }
        if ($value instanceof \Stringable) {
            return (string) $value;
        }
        if (is_scalar($value)) {
            return (string) $value;
        }
        if (is_array($value)) {
            return implode(', ', array_map(static function ($item): string {
                return is_scalar($item) || $item instanceof \Stringable ? (string) $item : '';
            }, $value));
        }
        return '';
    }

    /**
     * Output a URL safely — keeps & intact for query strings,
     * but blocks dangerous schemes (javascript:, vbscript:, data:)
     */
    public static function safeUrl(string $url): string
    {
        $url = trim($url);
        $scheme = strtolower(parse_url($url, PHP_URL_SCHEME) ?? '');
        if (in_array($scheme, ['javascript', 'vbscript', 'data'], true)) {
            return '';
        }
        return filter_var($url, FILTER_SANITIZE_URL);
    }

    // =========================================================================
    // Static presentation helpers (@toasts, @css, @vite, ...)
    // =========================================================================

    public static function renderToasts(): string
    {
        $app = Application::$app ?? null;
        if ($app === null || !isset($app->session)) {
            return '';
        }
        $session = $app->session;

        $flashKeys = [
            'success' => '✅',
            'error'   => '❌',
            'warning' => '⚠️',
            'info'    => 'ℹ️',
        ];

        $hasToasts = false;
        foreach ($flashKeys as $key => $emoji) {
            if ($session->getFlash($key)) {
                $hasToasts = true;
                break;
            }
        }

        if (!$hasToasts) {
            return '';
        }

        $toastItems = '';
        foreach ($flashKeys as $key => $emoji) {
            $message = $session->getFlash($key);
            if ($message) {
                $safeMessage = self::escape((string) $message);
                $title = ucfirst($key);
                $toastItems .= '<div class="ace-toast ace-toast-' . $key . '" role="status">'
                    . '<div class="ace-toast-icon" aria-hidden="true">' . $emoji . '</div>'
                    . '<div class="ace-toast-content">'
                    . '<div class="ace-toast-title">' . $title . '</div>'
                    . '<div class="ace-toast-message">' . $safeMessage . '</div>'
                    . '</div>'
                    . '<button type="button" class="ace-toast-close" aria-label="Dismiss notification">&times;</button>'
                    . '</div>';
            }
        }

        return <<<HTML
        <style>
            .ace-toast-container{position:fixed;top:2rem;right:2rem;z-index:9999;display:flex;flex-direction:column;gap:.75rem;max-width:400px;width:calc(100vw - 4rem);pointer-events:none;font-family:system-ui,-apple-system,BlinkMacSystemFont,"Segoe UI",Roboto,sans-serif}
            .ace-toast{pointer-events:auto;background:rgba(18,24,36,.85);backdrop-filter:blur(12px);-webkit-backdrop-filter:blur(12px);border:1px solid rgba(255,255,255,.08);border-radius:1rem;padding:1rem 1.25rem;display:flex;align-items:center;gap:1rem;box-shadow:0 10px 25px -5px rgba(0,0,0,.3),0 8px 10px -6px rgba(0,0,0,.3);cursor:pointer;position:relative;overflow:hidden;color:#f1f5f9;animation:ace-toast-in .35s cubic-bezier(.16,1,.3,1) forwards;transition:transform .2s ease,opacity .2s ease,box-shadow .2s ease}
            .ace-toast:hover{transform:translateY(-2px);box-shadow:0 20px 25px -5px rgba(0,0,0,.4),0 10px 10px -5px rgba(0,0,0,.4);border-color:rgba(255,255,255,.15)}
            .ace-toast-success{border-left:4px solid #10b981}.ace-toast-error{border-left:4px solid #ef4444}.ace-toast-warning{border-left:4px solid #f59e0b}.ace-toast-info{border-left:4px solid #38bdf8}
            .ace-toast-icon{font-size:1.5rem;flex-shrink:0}.ace-toast-content{flex-grow:1}
            .ace-toast-title{font-weight:600;font-size:.95rem;margin-bottom:.15rem;color:#fff;text-align:left}
            .ace-toast-message{font-size:.875rem;color:#94a3b8;line-height:1.4;text-align:left}
            .ace-toast-close{background:none;border:none;color:#64748b;font-size:1.25rem;cursor:pointer;padding:.25rem;line-height:1;transition:color .2s ease}.ace-toast-close:hover{color:#fff}
            .ace-toast::after{content:"";position:absolute;bottom:0;left:0;height:3px;width:100%;transform-origin:left;animation:ace-toast-progress 5s linear forwards}
            .ace-toast-success::after{background:#10b981}.ace-toast-error::after{background:#ef4444}.ace-toast-warning::after{background:#f59e0b}.ace-toast-info::after{background:#38bdf8}
            @keyframes ace-toast-in{from{opacity:0;transform:translateX(100px)}to{opacity:1;transform:translateX(0)}}
            .ace-toast-fade-out{animation:ace-toast-out .3s cubic-bezier(.16,1,.3,1) forwards!important}
            @keyframes ace-toast-out{from{opacity:1;transform:scale(1) translateY(0)}to{opacity:0;transform:scale(.9) translateY(-10px)}}
            @keyframes ace-toast-progress{from{transform:scaleX(1)}to{transform:scaleX(0)}}
            @media(max-width:640px){.ace-toast-container{top:1rem;right:1rem;width:calc(100vw - 2rem)}}
        </style>
        <div class="ace-toast-container" id="ace-toast-container" role="status" aria-live="polite">
            {$toastItems}
        </div>
        <script>
            (function(){
                function dismiss(toast){ if(!toast){return;} toast.classList.add('ace-toast-fade-out'); setTimeout(function(){ toast.remove(); },300); }
                document.addEventListener('DOMContentLoaded',function(){
                    document.querySelectorAll('.ace-toast').forEach(function(toast){
                        toast.addEventListener('click',function(event){
                            if(event.target && event.target.closest('.ace-toast-close')){ event.stopPropagation(); dismiss(toast); return; }
                            dismiss(toast);
                        });
                        setTimeout(function(){ dismiss(toast); },5000);
                    });
                });
            })();
        </script>
HTML;
    }

    public static function renderCssFramework(?string $framework = null): string
    {
        if ($framework === null) {
            $framework = strtolower((string)($_ENV['CSS_FRAMEWORK'] ?? (isset(Application::$app) ? (Application::$app->config['css_framework'] ?? 'tailwind') : 'tailwind')));
        }

        return match (strtolower(trim($framework))) {
            'tailwind', 'tailwindcss' => static::renderTailwind(),
            'bootstrap', 'bootstrap5', 'bs' => static::renderBootstrap(),
            default => '',
        };
    }

    public static function renderAceLive(): string
    {
        $src = asset('js/ace-live.js');
        return '<script src="' . htmlspecialchars($src, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') . '" defer></script>';
    }

    public static function renderTailwind(): string
    {
        if (class_exists(Paginator::class)) {
            Paginator::useTailwind();
        }
        return '<script src="https://cdn.tailwindcss.com"></script>';
    }

    public static function renderBootstrap(): string
    {
        if (class_exists(Paginator::class)) {
            Paginator::useBootstrap();
        }
        return '<link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css" rel="stylesheet">' . "\n"
             . '<script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/js/bootstrap.bundle.min.js"></script>';
    }

    public static function renderBootstrapCss(): string
    {
        if (class_exists(Paginator::class)) {
            Paginator::useBootstrap();
        }
        return '<link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css" rel="stylesheet">';
    }

    public static function renderBootstrapJs(): string
    {
        return '<script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/js/bootstrap.bundle.min.js"></script>';
    }

    /** @var string|null Explicit CSP nonce applied to Vite-generated tags. */
    private static ?string $viteNonce = null;

    /**
     * Set (or clear) the CSP nonce embedded in Vite-generated tags.
     */
    public static function setViteNonce(?string $nonce): void
    {
        $nonce = $nonce !== null ? trim($nonce) : '';
        self::$viteNonce = $nonce !== '' ? $nonce : null;
    }

    public static function viteNonce(): ?string
    {
        if (self::$viteNonce !== null) {
            return self::$viteNonce;
        }

        $configured = self::viteConfig()['nonce'];
        return is_string($configured) && trim($configured) !== '' ? trim($configured) : null;
    }

    /**
     * Resolve Vite settings from config/vite.php with sensible defaults.
     *
     * @return array{hot_file: string, build_directory: string, manifest: ?string, assets_url: ?string, dev_url: string, entries: array, react_refresh: bool, nonce: ?string}
     */
    protected static function viteConfig(): array
    {
        $defaults = [
            'hot_file' => 'public/hot',
            'build_directory' => 'build',
            'manifest' => null,
            'assets_url' => null,
            'dev_url' => 'http://localhost:5173',
            'entries' => [],
            'react_refresh' => false,
            'nonce' => null,
        ];

        $configured = (isset(Application::$app) && is_array(Application::$app->config['vite'] ?? null))
            ? Application::$app->config['vite']
            : [];

        $configured = array_filter($configured, static fn($value) => $value !== null);
        return array_replace($defaults, $configured);
    }

    protected static function viteRootDir(): string
    {
        return isset(Application::$ROOT_DIR) ? Application::$ROOT_DIR : dirname(__DIR__);
    }

    protected static function viteHotFile(array $config): string
    {
        $hotFile = (string) $config['hot_file'];
        if ($hotFile === '') {
            return self::viteRootDir() . '/public/hot';
        }
        if (str_starts_with($hotFile, '/') || preg_match('/^[A-Za-z]:[\\\\\\/]/', $hotFile)) {
            return $hotFile;
        }
        return rtrim(self::viteRootDir(), '/\\') . '/' . ltrim($hotFile, '/\\');
    }

    protected static function viteDevUrl(array $config): string
    {
        $hotFile = self::viteHotFile($config);
        if (!file_exists($hotFile)) {
            return '';
        }

        $url = rtrim(trim((string) @file_get_contents($hotFile)), '/');
        return $url !== '' ? $url : rtrim((string) $config['dev_url'], '/');
    }

    protected static function viteNonceAttribute(): string
    {
        $nonce = self::viteNonce();
        return $nonce !== null ? ' nonce="' . self::escape($nonce) . '"' : '';
    }

    /**
     * React Fast Refresh preamble required by @vitejs/plugin-react.
     * Returns an empty string in production (no dev server running).
     */
    public static function renderViteReactRefresh(): string
    {
        $config = self::viteConfig();
        $devUrl = self::viteDevUrl($config);
        if ($devUrl === '') {
            return '';
        }

        $nonce = self::viteNonceAttribute();
        return <<<HTML
<script type="module"{$nonce}>
import RefreshRuntime from "{$devUrl}/@react-refresh";
RefreshRuntime.injectIntoGlobalHook(window);
window.\$RefreshReg\$ = () => {};
window.\$RefreshSig\$ = () => (type) => type;
window.__vite_plugin_react_preamble_installed__ = true;
</script>
HTML;
    }

    public static function renderVite(...$entrypoints): string
    {
        $config = self::viteConfig();

        $flattened = [];
        foreach ($entrypoints as $entry) {
            if (is_array($entry)) {
                foreach ($entry as $sub) {
                    $flattened[] = (string) $sub;
                }
            } elseif (is_string($entry) && trim($entry) !== '') {
                $flattened[] = $entry;
            }
        }

        if (empty($flattened)) {
            $flattened = array_values(array_map('strval', (array) ($config['entries'] ?? [])));
        }

        if (empty($flattened)) {
            return '';
        }

        $rootDir = self::viteRootDir();
        $publicDir = $rootDir . '/public';
        $nonce = self::viteNonceAttribute();
        $preamble = !empty($config['react_refresh']) ? self::renderViteReactRefresh() : '';

        $devUrl = self::viteDevUrl($config);
        if ($devUrl !== '') {
            $tags = [$preamble, "<script type=\"module\" src=\"{$devUrl}/@vite/client\"{$nonce}></script>"];
            foreach ($flattened as $entry) {
                $entryClean = ltrim($entry, '/');
                if (preg_match('/\.(css|scss|sass|less|styl)$/i', $entryClean)) {
                    $tags[] = "<link rel=\"stylesheet\" href=\"{$devUrl}/{$entryClean}\"{$nonce}>";
                } else {
                    $tags[] = "<script type=\"module\" src=\"{$devUrl}/{$entryClean}\"{$nonce}></script>";
                }
            }
            return implode("\n", array_filter($tags));
        }

        $buildDir = trim((string) $config['build_directory'], '/');
        $manifestPath = $config['manifest'] !== null
            ? (str_starts_with((string) $config['manifest'], '/') || preg_match('/^[A-Za-z]:[\\\\\\/]/', (string) $config['manifest'])
                ? (string) $config['manifest']
                : rtrim($rootDir, '/\\') . '/' . ltrim((string) $config['manifest'], '/\\'))
            : $publicDir . '/' . $buildDir . '/manifest.json';

        if ($config['manifest'] === null && !file_exists($manifestPath)) {
            $manifestPath = $publicDir . '/' . $buildDir . '/.vite/manifest.json';
        }

        if (file_exists($manifestPath)) {
            $manifest = json_decode((string) file_get_contents($manifestPath), true) ?: [];
            $assetsUrl = $config['assets_url'] !== null
                ? rtrim((string) $config['assets_url'], '/')
                : ($buildDir !== '' ? '/' . $buildDir : '');

            $tags = [];
            $missing = [];
            foreach ($flattened as $entry) {
                $entryClean = ltrim($entry, '/');
                if (!isset($manifest[$entryClean])) {
                    $missing[] = $entryClean;
                    continue;
                }

                $chunk = $manifest[$entryClean];
                $file = (string) ($chunk['file'] ?? '');
                if ($file !== '') {
                    if (preg_match('/\.(css|scss)$/i', $file)) {
                        $tags[] = "<link rel=\"stylesheet\" href=\"{$assetsUrl}/{$file}\"{$nonce}>";
                    } else {
                        $tags[] = "<script type=\"module\" src=\"{$assetsUrl}/{$file}\"{$nonce}></script>";
                    }
                }
                if (!empty($chunk['css'])) {
                    foreach ((array) $chunk['css'] as $cssFile) {
                        $tags[] = "<link rel=\"stylesheet\" href=\"{$assetsUrl}/{$cssFile}\"{$nonce}>";
                    }
                }
            }

            if (!empty($missing)) {
                throw new ViteManifestException(
                    'Vite manifest is missing entr' . (count($missing) === 1 ? 'y' : 'ies') . ': '
                    . implode(', ', $missing) . ". Run the Vite build or check your entrypoint paths (manifest: {$manifestPath})."
                );
            }

            if (!empty($tags)) {
                $tags = array_values(array_unique($tags));
                if ($preamble !== '') {
                    array_unshift($tags, $preamble);
                }
                return implode("\n", $tags);
            }
        }

        // No dev server and no manifest: emit plain references so developers can see the entrypoints.
        $tags = [];
        foreach ($flattened as $entry) {
            $entryClean = '/' . ltrim($entry, '/');
            if (preg_match('/\.(css|scss|sass|less|styl)$/i', $entry)) {
                $tags[] = "<link rel=\"stylesheet\" href=\"{$entryClean}\"{$nonce}>";
            } else {
                $tags[] = "<script type=\"module\" src=\"{$entryClean}\"{$nonce}></script>";
            }
        }
        if ($preamble !== '') {
            array_unshift($tags, $preamble);
        }
        return implode("\n", $tags);
    }

    // =========================================================================
    // Compilation & cache
    // =========================================================================

    private function compile(string $filePath): string
    {
        if (isset($this->compiledViews[$filePath])) {
            return $this->compiledViews[$filePath];
        }

        if (!is_dir($this->cacheDir)) {
            @mkdir($this->cacheDir, 0755, true);
        }

        $cacheFile = $this->cacheDir . '/' . md5($filePath . '|ace-view-' . self::COMPILER_VERSION) . '.php';
        $sourceHash = @hash_file('sha256', $filePath);
        if ($sourceHash === false) {
            throw new Exception("Unable to read view template '$filePath'.", 500);
        }

        $directiveSignature = $this->getDirectiveCacheSignature();
        $shouldCompile = !is_file($cacheFile)
            || filesize($cacheFile) === 0
            || !$this->compiledCacheIsFresh($cacheFile, $filePath, $sourceHash, $directiveSignature);

        if ($shouldCompile) {
            $content = @file_get_contents($filePath);
            if ($content === false) {
                throw new Exception("Unable to read view template '$filePath'.", 500);
            }

            $sourceHash = hash('sha256', $content);
            $sourceComment = "<?php // Source: " . str_replace('\\', '/', $filePath) . " ?>\n";
            $versionComment = "<?php // AceViewCompiler: " . self::COMPILER_VERSION . " ?>\n";
            $sourceHashComment = "<?php // AceViewSourceHash: {$sourceHash} ?>\n";
            $directiveComment = "<?php // AceViewDirectives: {$directiveSignature} ?>\n";
            $compiledContent = $sourceComment . $versionComment . $sourceHashComment . $directiveComment
                . $this->compileString($content, $filePath);

            $temporaryFile = @tempnam($this->cacheDir, 'ace-view-');
            if ($temporaryFile === false) {
                throw new Exception("Unable to create compiled view cache for '$filePath'.", 500);
            }

            try {
                $written = @file_put_contents($temporaryFile, $compiledContent, LOCK_EX);
                if ($written !== strlen($compiledContent) || !@rename($temporaryFile, $cacheFile)) {
                    throw new Exception("Unable to write compiled view cache for '$filePath'.", 500);
                }
            } finally {
                if (is_file($temporaryFile)) {
                    @unlink($temporaryFile);
                }
            }

            if (function_exists('opcache_invalidate')) {
                @opcache_invalidate($cacheFile, true);
            }
        }

        return $this->compiledViews[$filePath] = $cacheFile;
    }

    private function compiledCacheIsFresh(
        string $cacheFile,
        string $sourceFile,
        string $sourceHash,
        string $directiveSignature
    ): bool {
        $handle = @fopen($cacheFile, 'r');
        if ($handle === false) {
            return false;
        }

        $expectedHeaders = [
            '<?php // Source: ' . str_replace('\\', '/', $sourceFile) . ' ?>',
            '<?php // AceViewCompiler: ' . self::COMPILER_VERSION . ' ?>',
            '<?php // AceViewSourceHash: ' . $sourceHash . ' ?>',
            '<?php // AceViewDirectives: ' . $directiveSignature . ' ?>',
        ];

        try {
            foreach ($expectedHeaders as $expectedHeader) {
                $line = fgets($handle);
                if ($line === false || rtrim($line, "\r\n") !== $expectedHeader) {
                    return false;
                }
            }
        } finally {
            fclose($handle);
        }

        return true;
    }

    private function getDirectiveCacheSignature(): string
    {
        if ($this->directiveCacheSignature !== null) {
            return $this->directiveCacheSignature;
        }

        $signature = [];
        foreach ($this->directives as $name => $compiler) {
            if ($compiler instanceof Closure) {
                $reflection = new \ReflectionFunction($compiler);
            } elseif (is_array($compiler)) {
                $reflection = new \ReflectionMethod($compiler[0], $compiler[1]);
            } elseif (is_string($compiler) && str_contains($compiler, '::')) {
                [$class, $method] = explode('::', $compiler, 2);
                $reflection = new \ReflectionMethod($class, $method);
            } elseif (is_string($compiler)) {
                $reflection = new \ReflectionFunction($compiler);
            } else {
                $reflection = new \ReflectionMethod($compiler, '__invoke');
            }

            $file = $reflection->getFileName();
            $fileHash = is_string($file) && is_file($file) ? (hash_file('sha256', $file) ?: '') : '';
            $compilerState = [];
            if ($compiler instanceof Closure) {
                $compilerState = $this->normalizeDirectiveState($reflection->getStaticVariables());
            } elseif (is_array($compiler) && is_object($compiler[0] ?? null)) {
                $compilerState = $this->normalizeDirectiveState($compiler[0]);
            } elseif (is_object($compiler)) {
                $compilerState = $this->normalizeDirectiveState($compiler);
            }

            $signature[] = implode('|', [
                $name,
                $reflection->getName(),
                (string) $reflection->getStartLine(),
                (string) $reflection->getEndLine(),
                is_string($file) ? $file : '',
                $fileHash,
                hash('sha256', serialize($compilerState)),
            ]);
        }

        return $this->directiveCacheSignature = hash('sha256', implode("\n", $signature));
    }

    private function normalizeDirectiveState(mixed $value): mixed
    {
        if (is_array($value)) {
            foreach ($value as $key => $entry) {
                $value[$key] = $this->normalizeDirectiveState($entry);
            }
            return $value;
        }

        if (is_object($value)) {
            return ['object' => get_class($value), 'id' => spl_object_id($value)];
        }

        if (is_resource($value)) {
            return ['resource' => get_resource_type($value), 'id' => get_resource_id($value)];
        }

        return $value;
    }

    /**
     * Clear all compiled view cache files.
     *
     * @return int Number of cache files deleted
     */
    public function clearCache(): int
    {
        $this->compiledViews = [];
        $this->resolvedViews = [];

        if (!is_dir($this->cacheDir)) {
            return 0;
        }

        $count = 0;
        $files = glob($this->cacheDir . '/*.php');
        if ($files) {
            foreach ($files as $file) {
                if (is_file($file)) {
                    if (function_exists('opcache_invalidate')) {
                        @opcache_invalidate($file, true);
                    }
                    if (@unlink($file)) {
                        $count++;
                    }
                }
            }
        }

        return $count;
    }

    /**
     * Garbage collect compiled views whose source templates no longer exist.
     */
    public function garbageCollectCache(): void
    {
        if (!is_dir($this->cacheDir)) {
            return;
        }

        $files = glob($this->cacheDir . '/*.php');
        foreach ($files as $file) {
            if (file_exists($file)) {
                $handle = @fopen($file, 'r');
                if ($handle) {
                    $firstLine = fgets($handle);
                    $versionLine = fgets($handle);
                    fclose($handle);
                    if (preg_match('/\/\/ Source: (.+?) \?>/', (string) $firstLine, $matches)) {
                        $sourcePath = $matches[1];
                        $hasCurrentCompiler = preg_match(
                            '/\/\/ AceViewCompiler: ' . preg_quote(self::COMPILER_VERSION, '/') . ' \?>/',
                            (string) $versionLine
                        );
                        if (!file_exists($sourcePath) || ($versionLine !== false && !$hasCurrentCompiler)) {
                            @unlink($file);
                        }
                    }
                }
            }
        }
    }

    // =========================================================================
    // Template compiler
    // =========================================================================

    /**
     * Compile a template string into executable PHP.
     */
    public function compileString(string $content, string $salt = ''): string
    {
        $out = '';
        $len = strlen($content);
        $i = 0;
        $context = ['salt' => $salt, 'once' => 0];

        while ($i < $len) {
            $char = $content[$i];

            // Blade-style comments: {{-- ... --}}
            if ($char === '{' && substr($content, $i, 4) === '{{--') {
                $end = strpos($content, '--}}', $i + 4);
                if ($end !== false) {
                    $i = $end + 4;
                    continue;
                }
            }

            // Raw PHP blocks pass through untouched
            if ($char === '<') {
                $open = null;
                if (substr($content, $i, 5) === '<?php') {
                    $open = 5;
                } elseif (substr($content, $i, 3) === '<?=') {
                    $open = 3;
                }
                if ($open !== null) {
                    $end = strpos($content, '?>', $i + $open);
                    if ($end === false) {
                        $out .= substr($content, $i);
                        break;
                    }
                    $out .= substr($content, $i, $end + 2 - $i);
                    $i = $end + 2;
                    continue;
                }
            }

            // Raw echo: {!! $value !!}
            if ($char === '{' && substr($content, $i, 3) === '{!!') {
                $end = $this->findEchoEnd($content, $i + 3, '!!}');
                if ($end !== null) {
                    $expr = trim(substr($content, $i + 3, $end - $i - 3));
                    $out .= '<?php echo ' . $expr . '; ?>';
                    $i = $end + 3;
                    continue;
                }
            }

            // Legacy triple brace raw echo: {{{ $value }}}
            if ($char === '{' && substr($content, $i, 3) === '{{{') {
                $end = strpos($content, '}}}', $i + 3);
                if ($end !== false) {
                    $expr = trim(substr($content, $i + 3, $end - $i - 3));
                    $out .= '<?php echo ' . $expr . '; ?>';
                    $i = $end + 3;
                    continue;
                }
            }

            // Escaped echo: {{ $value }}
            if ($char === '{' && substr($content, $i, 2) === '{{') {
                $end = $this->findEchoEnd($content, $i + 2, '}}');
                if ($end !== null) {
                    $expr = trim(substr($content, $i + 2, $end - $i - 2));
                    $out .= '<?php echo \\Ace\\View::escape(' . $expr . '); ?>';
                    $i = $end + 2;
                    continue;
                }
            }

            if ($char !== '@') {
                $out .= $char;
                $i++;
                continue;
            }

            // Escaped "@"
            if (($content[$i + 1] ?? '') === '@') {
                $out .= '@';
                $i += 2;
                continue;
            }

            // Escaped "@{{"
            if (substr($content, $i + 1, 2) === '{{') {
                $out .= '{{';
                $i += 3;
                continue;
            }

            $nextChar = $content[$i + 1] ?? '';
            if ($nextChar === '' || !preg_match('/[A-Za-z_]/', $nextChar)) {
                $out .= '@';
                $i++;
                continue;
            }

            $j = $i + 1;
            while ($j < $len) {
                $c = $content[$j];
                if (ctype_alnum($c) || $c === '_') {
                    $j++;
                    continue;
                }
                break;
            }
            $name = substr($content, $i + 1, $j - $i - 1);

            // @verbatim ... @endverbatim
            if ($name === 'verbatim') {
                $endTag = '@endverbatim';
                $end = strpos($content, $endTag, $j);
                if ($end !== false) {
                    $out .= substr($content, $j, $end - $j);
                    $i = $end + strlen($endTag);
                    continue;
                }
            }

            // @php(...) or @php ... @endphp
            if ($name === 'php') {
                $k = $j;
                while ($k < $len && ctype_space($content[$k])) {
                    $k++;
                }
                if (($content[$k] ?? '') === '(') {
                    $parsed = $this->parseParenthesized($content, $k);
                    if ($parsed !== null) {
                        [$rawArgs, $after] = $parsed;
                        $out .= '<?php ' . trim($rawArgs) . '; ?>';
                        $i = $after;
                        continue;
                    }
                }

                $end = strpos($content, '@endphp', $j);
                if ($end !== false) {
                    $out .= '<?php ' . substr($content, $j, $end - $j) . ' ?>';
                    $i = $end + strlen('@endphp');
                    continue;
                }
            }

            $k = $j;
            while ($k < $len && ctype_space($content[$k])) {
                $k++;
            }
            $hasParen = ($content[$k] ?? '') === '(';

            if ($hasParen) {
                $parsed = $this->parseParenthesized($content, $k);
                if ($parsed !== null) {
                    [$rawArgs, $after] = $parsed;
                    $compiled = $this->compileArgumentDirective($name, trim($rawArgs), $context);
                    if ($compiled !== null) {
                        $out .= $compiled;
                    } else {
                        $out .= substr($content, $i, $after - $i);
                    }
                    $i = $after;
                    continue;
                }
            }

            $plain = $this->compilePlainDirective($name, $context);
            if ($plain !== null) {
                $out .= $plain;
                $i = $j;
                continue;
            }

            // Legacy compatibility: plain directives written directly before text
            // (e.g. "@elseRead") are still compiled, matching the previous behaviour.
            $prefix = $this->compilePlainDirectivePrefix($name, $context);
            if ($prefix !== null) {
                [$compiledPrefix, $consumed] = $prefix;
                $out .= $compiledPrefix;
                $i = $i + 1 + $consumed;
                continue;
            }

            // Unknown directives (CSS @media, Alpine @click, etc.) pass through untouched
            $out .= '@' . $name;
            $i = $j;
        }

        return $out;
    }

    /**
     * @param array{salt: string, once: int} $context
     */
    protected function compileArgumentDirective(string $name, string $args, array &$context): ?string
    {
        switch ($name) {
            case 'if':
                return '<?php if(' . $args . '): ?>';
            case 'elseif':
                return '<?php elseif(' . $args . '): ?>';
            case 'unless':
                return '<?php if(!(' . $args . ')): ?>';
            case 'isset':
                return '<?php if(isset(' . $args . ')): ?>';
            case 'empty':
                return '<?php if(empty(' . $args . ')): ?>';
            case 'can':
                return '<?php if(can(' . $args . ')): ?>';
            case 'cannot':
                return '<?php if(cannot(' . $args . ')): ?>';
            case 'canany':
                return '<?php if(canany(' . $args . ')): ?>';
            case 'env':
                return '<?php if(\\Ace\\View::environment(' . $args . ')): ?>';

            case 'foreach':
            case 'forelse':
                $split = self::splitForeachExpression($args);
                if ($split === null) {
                    return '<?php foreach(' . $args . '): ?>';
                }
                [$iterable, $rest] = $split;
                return '<?php $this->startLoop(\\Ace\\View::iterable(' . $iterable . ')); '
                    . 'foreach($this->loopData() as ' . $rest . '): $loop = $this->nextLoop(); ?>';
            case 'for':
                return '<?php for(' . $args . '): ?>';
            case 'while':
                return '<?php while(' . $args . '): ?>';
            case 'switch':
                return '<?php switch(' . $args . '): ?>';
            case 'case':
                return '<?php case ' . $args . ': ?>';

            case 'extends':
            case 'layout':
                $parts = self::splitArguments($args);
                if (empty($parts)) {
                    return null;
                }
                return '<?php $this->layout((string)(' . $parts[0] . ')); ?>';

            case 'section':
                $parts = self::splitArguments($args);
                if (count($parts) >= 2) {
                    return '<?php $this->setSection((string)(' . $parts[0] . '), ' . $parts[1] . '); ?>';
                }
                if (count($parts) === 1) {
                    return '<?php $this->startSection((string)(' . $parts[0] . ')); ?>';
                }
                return null;

            case 'yield':
                $parts = self::splitArguments($args);
                if (empty($parts)) {
                    return null;
                }
                $default = $parts[1] ?? "''";
                return '<?php echo $this->yieldSection((string)(' . $parts[0] . '), ' . $default . '); ?>';

            case 'include':
                return $this->compileInclude('include', $args, false);
            case 'includeIf':
                return $this->compileInclude('includeIf', $args, false);
            case 'includeFirst':
                return $this->compileInclude('includeFirst', $args, false);
            case 'includeWhen':
            case 'includeUnless':
                $parts = self::splitArguments($args);
                if (count($parts) < 2) {
                    return null;
                }
                $data = $this->compileScopedData($parts[2] ?? null);
                return '<?php echo $this->' . $name . '(' . $parts[0] . ', (string)(' . $parts[1] . '), ' . $data . '); ?>';
            case 'each':
                $parts = self::splitArguments($args);
                if (count($parts) < 3) {
                    return null;
                }
                $empty = isset($parts[3]) ? '(string)(' . $parts[3] . ')' : 'null';
                return '<?php echo $this->renderEach((string)(' . $parts[0] . '), '
                    . '\\Ace\\View::iterable(' . $parts[1] . '), (string)(' . $parts[2] . '), ' . $empty . '); ?>';
            case 'component':
                return $this->compileInclude('startComponent', $args, true);

            case 'slot':
                return '<?php $this->startSlot((string)(' . $args . ')); ?>';
            case 'push':
                return '<?php $this->startPush((string)(' . $args . ')); ?>';
            case 'prepend':
                return '<?php $this->startPush((string)(' . $args . '), true); ?>';
            case 'stack':
                return '<?php echo $this->yieldPushContent((string)(' . $args . ')); ?>';
            case 'props':
                return '<?php foreach ((array) (' . $args . ') as $__aceProp => $__aceDefault) { '
                    . 'if (!array_key_exists($__aceProp, get_defined_vars())) { $$__aceProp = $__aceDefault; } } '
                    . 'unset($__aceProp, $__aceDefault); ?>';

            case 'class':
                return '<?php echo \\Ace\\View::toClass(' . $args . '); ?>';
            case 'style':
                return '<?php echo \\Ace\\View::toStyle(' . $args . '); ?>';
            case 'json':
                return '<?php echo \\Ace\\View::toJson(' . $args . '); ?>';

            case 'checked':
                return "<?php if({$args}): echo 'checked'; endif; ?>";
            case 'selected':
                return "<?php if({$args}): echo 'selected'; endif; ?>";
            case 'disabled':
                return "<?php if({$args}): echo 'disabled'; endif; ?>";
            case 'readonly':
                return "<?php if({$args}): echo 'readonly'; endif; ?>";
            case 'required':
                return "<?php if({$args}): echo 'required'; endif; ?>";

            case 'method':
                return '<?php echo method_field(' . $args . '); ?>';
            case 'vite':
                return '<?php echo \\Ace\\View::renderVite(' . $args . '); ?>';
            case 'viteReactRefresh':
                return '<?php echo \\Ace\\View::renderViteReactRefresh(); ?>';
            case 'lang':
                return '<?php echo trans(' . $args . '); ?>';
            case 'css':
                return '<?php echo \\Ace\\View::renderCssFramework(' . $args . '); ?>';
            case 'aceLive':
                return '<?php echo \\Ace\\View::renderAceLive(); ?>';
            case 'paginate':
                return '<?php echo paginate_links(' . $args . '); ?>';
            case 'url':
                return '<?php echo \\Ace\\View::safeUrl((string)(' . $args . ')); ?>';
            case 'session':
                return '<?php if($value = \\Ace\\Application::$app->session->getFlash(' . $args . ')): ?>';
            case 'error':
                return '<?php if ($message = \\Ace\\View::errorMessage((string)(' . $args . '), get_defined_vars())): ?>';
            case 'template':
                return '<?php if(active_template() === ' . $args . '): ?>';
            case 'templateAsset':
                return '<?php echo template_asset(' . $args . '); ?>';
            case 'dd':
                return '<?php dd(' . $args . '); ?>';
            case 'dump':
                return '<?php dump(' . $args . '); ?>';
        }

        return $this->compileCustomDirective($name, $args);
    }

    /**
     * @param array{salt: string, once: int} $context
     */
    protected function compilePlainDirective(string $name, array &$context): ?string
    {
        switch ($name) {
            case 'else':
                return '<?php else: ?>';
            case 'endif':
            case 'endunless':
            case 'endisset':
            case 'endempty':
            case 'endauth':
            case 'endguest':
            case 'endcan':
            case 'endcannot':
            case 'endcanany':
            case 'endenv':
            case 'endproduction':
            case 'endonce':
            case 'endtemplate':
            case 'endsession':
            case 'enderror':
                return '<?php endif; ?>';

            case 'empty':
                // @empty inside @forelse (argument form is handled separately)
                return '<?php endforeach; if(!$this->loopRan()): ?>';
            case 'endforeach':
                return '<?php endforeach; $this->popLoop(); $loop = $this->currentLoop(); ?>';
            case 'endforelse':
                return '<?php $this->popLoop(); $loop = $this->currentLoop(); endif; ?>';
            case 'endfor':
                return '<?php endfor; ?>';
            case 'endwhile':
                return '<?php endwhile; ?>';
            case 'endswitch':
                return '<?php endswitch; ?>';
            case 'default':
                return '<?php default: ?>';
            case 'break':
                return '<?php break; ?>';
            case 'continue':
                return '<?php continue; ?>';

            case 'auth':
                return '<?php if(!\\Ace\\Application::isGuest()): ?>';
            case 'guest':
                return '<?php if(\\Ace\\Application::isGuest()): ?>';
            case 'production':
                return '<?php if(\\Ace\\View::environment(\'production\')): ?>';
            case 'once':
                $id = substr(md5(($context['salt'] ?? '') . '|once|' . (++$context['once'])), 0, 12);
                return "<?php if(\$this->shouldRenderOnce('{$id}')): ?>";

            case 'csrf':
                return '<?php echo csrf_field(); ?>';
            case 'endsection':
            case 'stop':
                return '<?php $this->endSection(); ?>';
            case 'show':
                return '<?php $this->endSection(true); ?>';
            case 'append':
                return '<?php $this->endSectionAppend(); ?>';
            case 'overwrite':
                return '<?php $this->endSectionOverwrite(); ?>';
            case 'endcomponent':
                return '<?php echo $this->endComponent(); ?>';
            case 'endslot':
                return '<?php $this->endSlot(); ?>';
            case 'endpush':
            case 'endprepend':
                return '<?php $this->endPush(); ?>';

            case 'toasts':
                return '<?php echo \\Ace\\View::renderToasts(); ?>';
            case 'tailwind':
                return '<?php echo \\Ace\\View::renderTailwind(); ?>';
            case 'bootstrapCss':
                return '<?php echo \\Ace\\View::renderBootstrapCss(); ?>';
            case 'bootstrapJs':
                return '<?php echo \\Ace\\View::renderBootstrapJs(); ?>';
            case 'bootstrap':
                return '<?php echo \\Ace\\View::renderBootstrap(); ?>';
            case 'css':
                return '<?php echo \\Ace\\View::renderCssFramework(); ?>';
            case 'aceLive':
                return '<?php echo \\Ace\\View::renderAceLive(); ?>';

            case 'vite':
                return '<?php echo \\Ace\\View::renderVite(); ?>';
            case 'viteReactRefresh':
                return '<?php echo \\Ace\\View::renderViteReactRefresh(); ?>';
            case 'activeTemplate':
                return '<?php echo active_template(); ?>';
            case 'dd':
                return '<?php dd(); ?>';
            case 'dump':
                return '<?php dump(); ?>';
        }

        return $this->compileCustomDirective($name, '');
    }

    private function compileCustomDirective(string $name, string $arguments): ?string
    {
        $compiler = $this->directives[strtolower($name)] ?? null;
        if ($compiler === null) {
            return null;
        }

        $code = $compiler($arguments);
        if (!is_string($code)) {
            throw new \UnexpectedValueException("View directive '@{$name}' must return PHP code as a string.");
        }

        return '<?php ' . $code . ' ?>';
    }

    /**
     * Match a plain directive at the start of a longer identifier (legacy behaviour).
     *
     * @param array{salt: string, once: int} $context
     * @return array{0: string, 1: int}|null [compiled, consumedNameLength]
     */
    protected function compilePlainDirectivePrefix(string $name, array &$context): ?array
    {
        static $candidates = [
            'endproduction', 'activeTemplate', 'bootstrapCss', 'bootstrapJs', 'endprepend',
            'aceLive',
            'endtemplate', 'endsession', 'endforelse', 'endcomponent', 'endcannot', 'endcanany',
            'endempty', 'endpush', 'endslot', 'endunless', 'endwhile', 'endswitch', 'endsection',
            'endguest', 'endisset', 'enderror', 'endonce', 'endcan', 'endif', 'endauth', 'endfor',
            'else', 'auth', 'guest', 'csrf', 'stop', 'show', 'append', 'overwrite', 'default',
            'break', 'continue', 'production', 'tailwind', 'bootstrap', 'toasts', 'css', 'dd', 'dump',
        ];

        if ($name === 'elseif') {
            return null;
        }

        foreach ($candidates as $candidate) {
            if (strlen($name) <= strlen($candidate) || !str_starts_with($name, $candidate)) {
                continue;
            }
            $compiled = $this->compilePlainDirective($candidate, $context);
            if ($compiled !== null) {
                return [$compiled, strlen($candidate)];
            }
        }

        return null;
    }

    protected function compileInclude(string $method, string $args, bool $component): string
    {
        $parts = self::splitArguments($args);
        if (empty($parts)) {
            return '';
        }

        $viewExpr = '(string)(' . $parts[0] . ')';
        $dataExpr = $this->compileScopedData($parts[1] ?? null);

        if ($method === 'includeFirst') {
            return '<?php echo $this->includeFirst((array)(' . $parts[0] . '), ' . $dataExpr . '); ?>';
        }

        if ($method === 'startComponent') {
            return '<?php $this->startComponent(' . $viewExpr . ', ' . $dataExpr . '); ?>';
        }

        return '<?php echo $this->' . $method . '(' . $viewExpr . ', ' . $dataExpr . '); ?>';
    }

    protected function compileScopedData(?string $extra): string
    {
        $scope = '\\Ace\\View::scopeData(get_defined_vars())';
        if ($extra === null || trim($extra) === '') {
            return $scope;
        }
        return '\\Ace\\View::mergeData(' . $scope . ', ' . $extra . ')';
    }

    /**
     * @return array{0: string, 1: int}|null [innerArgs, nextOffsetAfterClosingParen]
     */
    protected function parseParenthesized(string $content, int $openPos): ?array
    {
        $len = strlen($content);
        if (($content[$openPos] ?? '') !== '(') {
            return null;
        }

        $depth = 0;
        $quote = null;
        $i = $openPos;
        while ($i < $len) {
            $char = $content[$i];
            if ($quote !== null) {
                if ($char === '\\') {
                    $i += 2;
                    continue;
                }
                if ($char === $quote) {
                    $quote = null;
                }
                $i++;
                continue;
            }
            if ($char === '"' || $char === "'") {
                $quote = $char;
                $i++;
                continue;
            }
            if ($char === '(') {
                $depth++;
                $i++;
                continue;
            }
            if ($char === ')') {
                $depth--;
                if ($depth === 0) {
                    return [substr($content, $openPos + 1, $i - $openPos - 1), $i + 1];
                }
            }
            $i++;
        }

        return null;
    }

    protected function findEchoEnd(string $content, int $offset, string $closing): ?int
    {
        $len = strlen($content);
        $closingLen = strlen($closing);
        $quote = null;
        $depth = 0;
        $i = $offset;

        while ($i < $len) {
            $char = $content[$i];
            if ($quote !== null) {
                if ($char === '\\') {
                    $i += 2;
                    continue;
                }
                if ($char === $quote) {
                    $quote = null;
                }
                $i++;
                continue;
            }
            if ($char === '"' || $char === "'") {
                $quote = $char;
                $i++;
                continue;
            }
            if ($closing === '}}') {
                if ($char === '{') {
                    $depth++;
                    $i++;
                    continue;
                }
                if ($char === '}') {
                    if ($depth > 0) {
                        $depth--;
                        $i++;
                        continue;
                    }
                    if (substr($content, $i, 2) === '}}') {
                        return $i;
                    }
                }
            } elseif (substr($content, $i, $closingLen) === $closing) {
                return $i;
            }
            $i++;
        }

        return null;
    }

    /**
     * Split a comma-separated argument list at the top level.
     *
     * @return string[]
     */
    protected static function splitArguments(string $args): array
    {
        $parts = [];
        $current = '';
        $len = strlen($args);
        $depth = 0;
        $quote = null;

        for ($i = 0; $i < $len; $i++) {
            $char = $args[$i];
            if ($quote !== null) {
                $current .= $char;
                if ($char === '\\' && $i + 1 < $len) {
                    $current .= $args[++$i];
                    continue;
                }
                if ($char === $quote) {
                    $quote = null;
                }
                continue;
            }
            if ($char === '"' || $char === "'") {
                $quote = $char;
                $current .= $char;
                continue;
            }
            if ($char === '(' || $char === '[' || $char === '{') {
                $depth++;
                $current .= $char;
                continue;
            }
            if ($char === ')' || $char === ']' || $char === '}') {
                $depth--;
                $current .= $char;
                continue;
            }
            if ($char === ',' && $depth === 0) {
                $parts[] = trim($current);
                $current = '';
                continue;
            }
            $current .= $char;
        }

        if (trim($current) !== '' || !empty($parts)) {
            $parts[] = trim($current);
        }

        return $parts;
    }

    /**
     * Split "iterable as value" into [iterableExpression, foreachTarget].
     *
     * @return array{0: string, 1: string}|null
     */
    protected static function splitForeachExpression(string $expr): ?array
    {
        $len = strlen($expr);
        $depth = 0;
        $quote = null;

        for ($i = 0; $i < $len; $i++) {
            $char = $expr[$i];
            if ($quote !== null) {
                if ($char === '\\') {
                    $i++;
                    continue;
                }
                if ($char === $quote) {
                    $quote = null;
                }
                continue;
            }
            if ($char === '"' || $char === "'") {
                $quote = $char;
                continue;
            }
            if ($char === '(' || $char === '[' || $char === '{') {
                $depth++;
                continue;
            }
            if ($char === ')' || $char === ']' || $char === '}') {
                $depth--;
                continue;
            }
            if ($depth === 0
                && $i > 0
                && ctype_space($expr[$i - 1])
                && strtolower(substr($expr, $i, 2)) === 'as'
                && $i + 2 < $len
                && ctype_space($expr[$i + 2])
            ) {
                return [trim(substr($expr, 0, $i)), trim(substr($expr, $i + 2))];
            }
        }

        return null;
    }

    // =========================================================================
    // Linting
    // =========================================================================

    /**
     * Lint a template string for unbalanced or misplaced directives.
     *
     * @return array<int, array{line: int, directive: string, message: string, severity: string}>
     */
    public static function lint(string $content, string $source = ''): array
    {
        return ViewLinter::lint($content, $source);
    }

    /**
     * Lint a template file.
     *
     * @return array<int, array{line: int, directive: string, message: string, severity: string}>
     */
    public static function lintFile(string $file): array
    {
        return ViewLinter::lintFile($file);
    }
}
