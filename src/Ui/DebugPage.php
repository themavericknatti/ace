<?php

namespace Ace\Ui;

use Ace\Application;

/**
 * DebugPage — Renders the polished web UI (and terminal output) for dd()/dump().
 */
class DebugPage
{
    private static int $renderCount = 0;
    private static bool $embedStylesEmitted = false;
    private static bool $embedScriptsEmitted = false;

    /**
     * Build the dump page/snippet for the given variables.
     *
     * @param array<int, mixed> $vars
     * @param array<string, mixed> $meta
     */
    public static function render(array $vars, array $meta = [], bool $standalone = true): string
    {
        $meta = self::context($meta);

        $renderId = ++self::$renderCount;
        $varCount = count($vars);
        $modeLabel = $standalone ? 'Debug Dump' : 'dump()';
        $titleHtml = $standalone
            ? 'Dump <span>&amp; Die</span>'
            : 'Dump <span>snapshot</span>';
        $subtitle = $standalone
            ? 'Inspect the evidence, copy what you need, then remove the dd() call.'
            : 'Non-halting variable snapshot.';

        $mascot = Mascot::render(
            'debug',
            $standalone ? 96 : 72,
            $standalone ? 'I caught the bug! Here is the evidence.' : 'Peeking at your variables…'
        );

        $badges = '';
        $badges .= '<span class="ace-dd-badge ace-dd-badge-file">'
            . self::e((string) $meta['file']) . ':' . (int) $meta['line'] . '</span>';
        $badges .= '<span class="ace-dd-badge ace-dd-badge-count">'
            . $varCount . ' ' . ($varCount === 1 ? 'variable' : 'variables') . '</span>';
        $badges .= '<span class="ace-dd-badge ace-dd-badge-mem">'
            . self::e((string) $meta['memory']) . ' / ' . self::e((string) $meta['peak']) . ' peak</span>';
        if (!empty($meta['caller'])) {
            $badges .= '<span class="ace-dd-badge">' . self::e((string) $meta['caller']) . '</span>';
        }

        $warning = '';
        if (empty($meta['is_dev'])) {
            $warning = '<div class="ace-dd-warn" role="alert"><span aria-hidden="true">⚠</span>'
                . '<span>Debug dump is visible outside a development environment. Remove dd()/dump() calls before deploying.</span></div>';
        }

        $metaItems = '';
        $metaItems .= self::metaItem('Method', (string) $meta['method']);
        $metaItems .= self::metaItem('URI', (string) $meta['uri']);
        $metaItems .= self::metaItem('IP', (string) $meta['ip']);
        $metaItems .= self::metaItem('Environment', (string) $meta['env']);
        $metaItems .= self::metaItem('PHP', (string) $meta['php']);
        $metaItems .= self::metaItem('Time', (string) $meta['timestamp']);
        if (!empty($meta['request_id'])) {
            $metaItems .= self::metaItem('Request ID', (string) $meta['request_id']);
        }

        $items = '';
        if ($varCount === 0) {
            $items = '<div class="ace-dd-empty-state">No variables were passed to dd() / dump().</div>';
        }

        foreach ($vars as $index => $var) {
            $type = DumpFormatter::typeLabel($var);
            $typeClass = DumpFormatter::typeClass($var);
            $size = DumpFormatter::sizeInfo($var);
            $bodyId = 'ace-dd-body-' . $renderId . '-' . $index;
            $summary = self::valueSummary($var);

            $items .= '<article class="ace-dd-item" data-dd-item>';
            $items .= '<header class="ace-dd-item-head">';
            $items .= '<span class="ace-dd-index">#' . $index . '</span>';
            $items .= '<span class="ace-type-chip ace-type-' . self::e($typeClass) . '">' . self::e($type) . '</span>';
            if ($summary !== '') {
                $items .= '<span class="ace-dd-index">' . self::e($summary) . '</span>';
            }
            if ($size !== '') {
                $items .= '<span class="dd-node-meta">' . self::e($size) . '</span>';
            }
            $items .= '<span class="ace-dd-item-actions">';
            $items .= '<button type="button" class="ace-dd-copy" data-ace-copy="#' . self::e($bodyId) . '">Copy</button>';
            $items .= '</span>';
            $items .= '</header>';
            $items .= '<div class="ace-dd-item-body" id="' . self::e($bodyId) . '">'
                . DumpFormatter::render($var) . '</div>';
            $items .= '</article>';
        }

        $version = self::e(Application::VERSION);
        $timestamp = self::e((string) $meta['timestamp']);
        $memory = self::e((string) $meta['memory']);
        $peak = self::e((string) $meta['peak']);

        $shell = '<div class="ace-dd-shell">'
            . '<header class="ace-dd-hero">'
            . '<div class="ace-dd-brand">' . $mascot
            . '<div><div class="ace-dd-eyebrow">Ace Framework · ' . self::e($modeLabel) . '</div>'
            . '<h1>' . $titleHtml . '</h1>'
            . '<div class="ace-dd-sub">' . self::e($subtitle) . '</div></div>'
            . '</div>'
            . '<div class="ace-dd-hero-meta">' . $badges . '</div>'
            . '</header>'
            . $warning
            . '<section class="ace-dd-meta-grid" aria-label="Request context">' . $metaItems . '</section>'
            . '<section class="ace-dd-toolbar">'
            . '<label class="ace-dd-search">'
            . '<input type="search" data-ace-dump-search placeholder="Filter variables…  ( / or Ctrl+K )" '
            . 'autocomplete="off" spellcheck="false" aria-label="Filter dumped variables">'
            . '</label>'
            . '<button type="button" class="ace-dd-btn" data-ace-dd-action="expand">Expand all</button>'
            . '<button type="button" class="ace-dd-btn" data-ace-dd-action="collapse">Collapse all</button>'
            . '<button type="button" class="ace-dd-btn ace-dd-btn-primary" data-ace-dd-action="copy-all">Copy all</button>'
            . '<span class="ace-dd-result" data-ace-dump-result aria-live="polite"></span>'
            . '</section>'
            . '<main class="ace-dd-list">' . $items . '</main>'
            . '<div class="ace-dd-empty-state" data-ace-dump-empty hidden>No variables match your filter.</div>'
            . '<footer class="ace-dd-footer">'
            . '<span>Ace Framework v' . $version . ' · ' . self::e($modeLabel) . '</span>'
            . '<span>' . $timestamp . ' · ' . $memory . ' / peak ' . $peak . '</span>'
            . '</footer>'
            . '</div>';

        if (!$standalone) {
            $prefix = '';
            if (!self::$embedStylesEmitted) {
                $prefix = Assets::debugStyles();
                self::$embedStylesEmitted = true;
            }
            $suffix = '';
            if (!self::$embedScriptsEmitted) {
                $suffix = Assets::scripts();
                self::$embedScriptsEmitted = true;
            }
            return $prefix
                . '<div class="ace-ui ace-dd-scope ace-dump-embed" data-accent="violet">' . $shell . '</div>'
                . $suffix;
        }

        return '<!DOCTYPE html>'
            . '<html lang="en"><head>'
            . '<meta charset="utf-8">'
            . '<meta name="viewport" content="width=device-width, initial-scale=1.0">'
            . '<meta name="robots" content="noindex">'
            . '<title>dd() — Ace Debug Dump</title>'
            . Assets::debugStyles()
            . '</head>'
            . '<body class="ace-ui ace-debug-page ace-dd-scope" data-accent="violet">'
            . '<div class="ace-backdrop" aria-hidden="true"><span class="ace-blob"></span><span class="ace-blob"></span><span class="ace-blob"></span></div>'
            . $shell
            . Assets::scripts()
            . '</body></html>';
    }

    /**
     * Render terminal output for dd()/dump().
     *
     * @param array<int, mixed> $vars
     * @param array<string, mixed> $meta
     */
    public static function cliDump(array $vars, array $meta = []): string
    {
        $meta = self::context($meta);
        $caller = !empty($meta['caller']) ? ' · ' . $meta['caller'] : '';

        $out = "\n\033[1;95m⚡ Ace Debug Dump\033[0m\033[90m{$caller}\033[0m\n";
        $out .= "\033[90m   Source: \033[0m" . $meta['file'] . ':' . $meta['line'] . "\n";
        $out .= "\033[90m   Time:   \033[0m" . $meta['timestamp']
            . "\033[90m | Memory: \033[0m" . $meta['memory'] . ' (peak ' . $meta['peak'] . ")\n";
        if (empty($meta['is_dev'])) {
            $out .= "\033[1;31m   ⚠ WARNING: Debug dump active outside a development environment!\033[0m\n";
        }
        $out .= "\033[90m   " . str_repeat('─', 68) . "\033[0m\n";

        if (empty($vars)) {
            $out .= "\033[90m   (no variables passed)\033[0m\n";
        }

        foreach ($vars as $index => $var) {
            $type = DumpFormatter::typeLabel($var);
            $size = DumpFormatter::sizeInfo($var);
            $out .= "\033[1;96m   #{$index}\033[0m \033[90m" . $type
                . ($size !== '' ? ' · ' . $size : '') . "\033[0m\n";
            $rendered = DumpFormatter::renderCli($var);
            $out .= '   ' . str_replace("\n", "\n   ", $rendered) . "\n\n";
        }

        return $out;
    }

    /**
     * Collect runtime context for the dump.
     *
     * @return array<string, mixed>
     */
    public static function context(array $overrides = []): array
    {
        $app = Application::$app ?? null;
        $env = (string) ($app?->config['env'] ?? ($_ENV['APP_ENV'] ?? (getenv('APP_ENV') ?: 'production')));
        $isDev = $app !== null
            ? (bool) ($app->config['debug'] ?? false)
            : in_array(strtolower($env), ['local', 'development', 'testing'], true);

        $isCli = php_sapi_name() === 'cli' || php_sapi_name() === 'phpdbg';
        $requestId = $app?->requestId ?: null;
        if ($requestId === '' || $requestId === null) {
            $requestId = \Ace\Logger::getRequestId();
        }

        $file = (string) ($overrides['file'] ?? ($isCli ? ($_SERVER['SCRIPT_FILENAME'] ?? '') : ($_SERVER['SCRIPT_FILENAME'] ?? '')));
        $line = (int) ($overrides['line'] ?? 0);

        $defaults = [
            'file' => self::relativePath($file),
            'line' => $line,
            'method' => $isCli ? 'CLI' : (string) ($_SERVER['REQUEST_METHOD'] ?? '—'),
            'uri' => $isCli
                ? (isset($_SERVER['argv']) && is_array($_SERVER['argv']) ? implode(' ', $_SERVER['argv']) : '—')
                : (string) ($_SERVER['REQUEST_URI'] ?? '—'),
            'ip' => $isCli ? '—' : (string) ($_SERVER['REMOTE_ADDR'] ?? '—'),
            'env' => $env,
            'php' => PHP_VERSION,
            'timestamp' => date('Y-m-d H:i:s T'),
            'memory' => number_format(round(memory_get_usage(true) / 1048576, 2), 2) . ' MB',
            'peak' => number_format(round(memory_get_peak_usage(true) / 1048576, 2), 2) . ' MB',
            'request_id' => $requestId,
            'is_dev' => $isDev,
            'caller' => null,
        ];

        $resolved = array_merge($defaults, $overrides);
        $resolved['file'] = self::relativePath((string) ($overrides['file'] ?? $file));
        $resolved['line'] = (int) ($overrides['line'] ?? $line);

        return $resolved;
    }

    protected static function metaItem(string $label, string $value): string
    {
        return '<div class="ace-dd-meta-item">'
            . '<div class="ace-dd-meta-label">' . self::e($label) . '</div>'
            . '<div class="ace-dd-meta-value">' . self::e($value) . '</div>'
            . '</div>';
    }

    protected static function valueSummary(mixed $value): string
    {
        if ($value instanceof \UnitEnum) {
            return get_class($value) . '::' . $value->name;
        }
        if (is_object($value)) {
            return get_class($value);
        }
        return '';
    }

    protected static function relativePath(string $path): string
    {
        if ($path === '') {
            return 'unknown';
        }

        $normalized = str_replace('\\', '/', $path);
        $roots = [];
        if (class_exists(Application::class) && isset(Application::$ROOT_DIR)) {
            $roots[] = Application::$ROOT_DIR;
        }
        if (defined('ROOT_DIR')) {
            $roots[] = (string) constant('ROOT_DIR');
        }
        if (defined('ACE_PUBLIC_DIR')) {
            $roots[] = (string) constant('ACE_PUBLIC_DIR');
        }

        foreach ($roots as $rootDir) {
            $root = rtrim(str_replace('\\', '/', $rootDir), '/') . '/';
            if ($root !== '/' && str_starts_with($normalized, $root)) {
                return substr($normalized, strlen($root));
            }
        }

        return $normalized;
    }

    protected static function e(string $value): string
    {
        return htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }
}
