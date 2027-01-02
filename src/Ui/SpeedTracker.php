<?php

namespace Ace\Ui;

/**
 * SpeedTracker — Development-only floating request speed badge rendered inside
 * an isolated Shadow DOM so it never interferes with project CSS or templates.
 *
 * Features:
 *  - Pointer eye tracking (--mx/--my), micro-blinks, click boop, idle sleep mode
 *  - Streak counter for consecutive fast loads & late-night greeting
 *  - Draggable corner snapping & mini-pill mode (persisted in localStorage)
 *  - Light/dark theme sync (prefers-color-scheme) with manual toggle
 *  - Keyboard shortcut (Alt+S) to toggle Page Insights
 *  - Quick actions: Copy Request ID, Theme, Mini-mode, Hide for session
 *  - DB query & Cache hit/miss badges
 *  - Unified compiler error/warning badge (opens CompilerOverlay on click)
 */
class SpeedTracker
{
    /**
     * Decide whether the tracker should be injected into the given response body.
     */
    public static function shouldInject(string $body, string $env, bool $isApiRequest = false): bool
    {
        if ($isApiRequest || PHP_SAPI === 'cli') {
            return false;
        }

        $env = strtolower(trim($env));
        if (!in_array($env, ['local', 'development', 'dev'], true)) {
            return false;
        }

        // Only inject into HTML documents
        if ($body === '' || (!str_contains(strtolower($body), '</body>') && !str_contains(strtolower($body), '<html'))) {
            return false;
        }

        // Avoid double-injection
        if (str_contains($body, 'data-ace-speed-tracker')) {
            return false;
        }

        return true;
    }

    /**
     * Inject the tracker markup before </body> (or append if missing).
     *
     * @param array<string, mixed> $details Optional diagnostic metadata shown when clicking the mascot
     */
    public static function inject(
        string $body,
        float $durationMs,
        string $method = 'GET',
        string $path = '/',
        array $details = []
    ): string {
        $snippet = self::render($durationMs, $method, $path, null, $details);
        $pos = strripos($body, '</body>');
        if ($pos !== false) {
            return substr($body, 0, $pos) . $snippet . substr($body, $pos);
        }

        return $body . $snippet;
    }

    /**
     * Render the isolated Shadow DOM widget containing Spark the mascot.
     *
     * @param array<string, mixed> $details Optional diagnostic metadata shown when clicking the mascot
     */
    public static function render(
        float $durationMs,
        string $method = 'GET',
        string $path = '/',
        ?int $memoryBytes = null,
        array $details = []
    ): string {
        $ms = max(0.0, $durationMs);
        $msLabel = $ms < 10 ? number_format($ms, 2) . ' ms' : number_format($ms, 1) . ' ms';
        $memMb = number_format(($memoryBytes ?? memory_get_peak_usage(true)) / 1048576, 1) . ' MB';

        $compileErrors = (int) ($details['compile_errors'] ?? 0);
        $compileWarnings = (int) ($details['compile_warnings'] ?? 0);
        $rawCompileIssues = array_values(array_filter((array) ($details['compile_issues'] ?? []), 'is_array'));
        if ($compileErrors === 0 && $compileWarnings === 0) {
            foreach ($rawCompileIssues as $issue) {
                if (strtolower((string) ($issue['severity'] ?? 'error')) === 'error') {
                    $compileErrors++;
                } else {
                    $compileWarnings++;
                }
            }
        }
        $compileIssues = [];
        foreach (array_slice($rawCompileIssues, 0, 8) as $issue) {
            $severity = strtolower((string) ($issue['severity'] ?? 'error'));
            $file = str_replace('\\', '/', trim((string) ($issue['file'] ?? '')));
            $line = (int) ($issue['line'] ?? 0);
            $location = $file;
            if ($line > 0) {
                $location .= ($location !== '' ? ':' : 'Line ') . $line;
            }
            $compileIssues[] = [
                'severity' => htmlspecialchars($severity, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'),
                'category' => htmlspecialchars(strtoupper((string) ($issue['category'] ?? 'check')), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'),
                'location' => htmlspecialchars($location !== '' ? $location : 'Source location unavailable', ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'),
                'source_uri' => htmlspecialchars(self::sourceUri($file, $line, (string) ($details['project_root'] ?? '')) ?? '', ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'),
                'message' => htmlspecialchars(trim((string) ($issue['message'] ?? 'No diagnostic message was provided.')), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'),
                'hint' => htmlspecialchars(trim((string) ($issue['hint'] ?? '')), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'),
            ];
        }
        $dbQueries = isset($details['db_queries']) ? (int) $details['db_queries'] : null;
        $cacheHits = isset($details['cache_hits']) ? (int) $details['cache_hits'] : null;
        $cacheMisses = isset($details['cache_misses']) ? (int) $details['cache_misses'] : null;
        $queryTrackingEnabled = (bool) ($details['query_tracking_enabled'] ?? true);
        $requestTimings = array_filter((array) ($details['request_timings'] ?? []), 'is_numeric');
        $queries = array_values(array_filter((array) ($details['queries'] ?? []), 'is_array'));
        $normalizedQueries = [];
        foreach (array_slice($queries, 0, 20) as $query) {
            $normalizedQueries[] = [
                'sql' => (string) ($query['sql'] ?? 'Query text unavailable'),
                'duration_ms' => round(max(0.0, (float) ($query['duration_ms'] ?? 0)), 2),
                'success' => (bool) ($query['success'] ?? true),
            ];
        }

        if ($compileErrors > 0) {
            $mood = 'error';
            $accent = '#f43f5e';
            $accentSoft = 'rgba(244, 63, 94, 0.18)';
            $message = "{$compileErrors} compile error" . ($compileErrors === 1 ? '' : 's');
            if ($compileWarnings > 0) {
                $message .= " · {$compileWarnings} compiler warning" . ($compileWarnings === 1 ? '' : 's');
            }
            $message .= " · {$msLabel}";
        } elseif ($compileWarnings > 0) {
            $mood = 'warning';
            $accent = '#f59e0b';
            $accentSoft = 'rgba(245, 158, 11, 0.18)';
            $message = "{$compileWarnings} compiler warning" . ($compileWarnings === 1 ? '' : 's') . " · {$msLabel}";
        } elseif ($ms < 100) {
            $mood = 'happy';
            $accent = '#10b981';
            $accentSoft = 'rgba(16, 185, 129, 0.16)';
            $message = "Blazing! {$msLabel}";
        } elseif ($ms < 300) {
            $mood = 'neutral';
            $accent = '#38bdf8';
            $accentSoft = 'rgba(56, 189, 248, 0.16)';
            $message = "Smooth: {$msLabel}";
        } elseif ($ms < 700) {
            $mood = 'curious';
            $accent = '#f59e0b';
            $accentSoft = 'rgba(245, 158, 11, 0.18)';
            $message = "Warming up: {$msLabel}";
        } else {
            $mood = 'error';
            $accent = '#f43f5e';
            $accentSoft = 'rgba(244, 63, 94, 0.18)';
            $message = "Slow load: {$msLabel}";
        }

        $mascotHtml = Mascot::render($mood, 64, null);
        $safeMethod = htmlspecialchars(strtoupper($method), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
        $safePath = htmlspecialchars($path, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
        $safeMessage = htmlspecialchars($message, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
        $safeMem = htmlspecialchars($memMb, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');

        $statusCode = (int) ($details['status'] ?? (http_response_code() ?: 200));
        $env = (string) ($details['env'] ?? ($_ENV['APP_ENV'] ?? 'development'));
        $phpVersion = (string) ($details['php'] ?? PHP_VERSION);
        $cacheDriver = (string) ($details['cache'] ?? 'file');
        $dbInfo = (string) ($details['db'] ?? 'n/a');
        $dbConnected = array_key_exists('db_connected', $details)
            ? (bool) $details['db_connected']
            : (!in_array(strtolower($dbInfo), ['none', 'n/a', 'lazy (unopened)'], true) || $dbQueries !== null || $normalizedQueries !== []);
        $sessionInfo = (string) ($details['session'] ?? 'n/a');
        $opcacheEnabled = (bool) ($details['opcache'] ?? (function_exists('opcache_get_status') && filter_var(ini_get('opcache.enable'), FILTER_VALIDATE_BOOLEAN)));
        $requestId = (string) ($details['request_id'] ?? '');
        $routeInfo = (string) ($details['route'] ?? '');
        $routeFlight = (array) ($details['route_flight'] ?? []);
        $routeTimings = (array) ($routeFlight['timings'] ?? []);
        $routeMiddlewareTimings = array_values(array_filter((array) ($routeFlight['middleware_timings'] ?? []), 'is_array'));
        $routeMiddleware = array_values(array_filter((array) ($routeFlight['middleware'] ?? []), 'is_string'));
        $soundEnabled = filter_var($details['sound'] ?? false, FILTER_VALIDATE_BOOLEAN);

        $rows = [
            ['label' => 'Status', 'value' => (string) $statusCode],
            ['label' => 'Response', 'value' => $msLabel],
            ['label' => 'Memory', 'value' => $memMb],
            ['label' => 'Environment', 'value' => $env],
            ['label' => 'PHP', 'value' => $phpVersion],
            ['label' => 'OPcache', 'value' => $opcacheEnabled ? 'Enabled' : 'Disabled'],
            ['label' => 'Cache', 'value' => $cacheDriver],
            ['label' => 'Database', 'value' => $dbInfo],
            ['label' => 'Session', 'value' => $sessionInfo],
        ];
        if ($dbQueries !== null) {
            if ($dbConnected && !$queryTrackingEnabled) {
                $dbQueriesLabel = $dbQueries > 0
                    ? $dbQueries . '+ (partial)'
                    : 'Unavailable (persistent PDO)';
            } else {
                $dbQueriesLabel = (string) $dbQueries;
            }
            $rows[] = ['label' => 'DB Queries', 'value' => $dbQueriesLabel];
        }
        if ($cacheHits !== null || $cacheMisses !== null) {
            $rows[] = ['label' => 'Cache I/O', 'value' => ($cacheHits ?? 0) . ' hit / ' . ($cacheMisses ?? 0) . ' miss'];
        }
        if ($routeInfo !== '') {
            $rows[] = ['label' => 'Route', 'value' => $routeInfo];
            foreach ([
                'resolution_ms' => 'Route Match',
                'binding_ms' => 'Route Binding',
                'middleware_ms' => 'Middleware',
                'handler_ms' => 'Handler',
                'total_ms' => 'Route Total',
            ] as $timingKey => $label) {
                if (isset($routeTimings[$timingKey])) {
                    $rows[] = ['label' => $label, 'value' => number_format((float) $routeTimings[$timingKey], 2) . ' ms'];
                }
            }
            if ($routeMiddleware !== []) {
                $rows[] = ['label' => 'Middleware Stack', 'value' => implode(', ', array_slice($routeMiddleware, 0, 5))];
            }
        }
        if ($requestId !== '') {
            $rows[] = ['label' => 'Request ID', 'value' => substr($requestId, 0, 12)];
        }

        $slowQueries = [];
        foreach ($normalizedQueries as $query) {
            if ($query['duration_ms'] >= 100) {
                $slowQueries[] = $query;
            }
        }
        usort($slowQueries, static fn(array $a, array $b): int => $b['duration_ms'] <=> $a['duration_ms']);
        $slowQueries = array_slice($slowQueries, 0, 5);

        $slowQueryCount = count($slowQueries);
        $tips = [];
        if ($compileErrors > 0) {
            $tips[] = "Compiler reported {$compileErrors} error(s) — open Spark's insights for the message and suggested fix, or click the badge for the full report.";
        } elseif ($compileWarnings > 0) {
            $tips[] = "Compiler reported {$compileWarnings} warning(s) — open Spark's insights for the message and suggested fix.";
            if ($rawCompileIssues === []) {
                $tips[] = 'No issue details are available yet. Reload the page to refresh the development compiler report.';
            }
        }
        if ($slowQueryCount > 0) {
            $tips[] = "{$slowQueryCount} slow database " . ($slowQueryCount === 1 ? 'query' : 'queries') . ' exceeded 100 ms — inspect Slow queries below.';
        }
        if ($ms >= 700) {
            $tips[] = 'Slow response — check DB indexes, N+1 queries, or heavy loops.';
        } elseif ($ms >= 300) {
            $tips[] = 'Consider caching hot reads or using getArrays() for list endpoints.';
        }
        if (!$opcacheEnabled) {
            $tips[] = 'Enable OPcache in php.ini for much faster PHP execution.';
        }
        if (empty($tips)) {
            $tips[] = 'Looking snappy! Press Alt+S or click Spark anytime to toggle insights.';
        }

        $escapedRows = array_map(static fn(array $r): array => [
            'label' => htmlspecialchars($r['label'], ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'),
            'value' => htmlspecialchars($r['value'], ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'),
        ], $rows);

        $escapedTips = array_map(
            static fn(string $t): string => htmlspecialchars($t, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'),
            $tips
        );

        $timeline = [];
        foreach ($requestTimings as $name => $duration) {
            $timeline[] = ['label' => (string) $name, 'duration_ms' => (float) $duration];
        }
        foreach ([
            'resolution_ms' => 'Route match',
            'binding_ms' => 'Route binding',
            'middleware_ms' => 'Route middleware',
            'handler_ms' => 'Route handler',
        ] as $key => $label) {
            if (isset($routeTimings[$key])) {
                $timeline[] = ['label' => $label, 'duration_ms' => (float) $routeTimings[$key]];
            }
        }
        foreach ($routeMiddlewareTimings as $middlewareTiming) {
            if (isset($middlewareTiming['name'], $middlewareTiming['duration_ms'])) {
                $timeline[] = [
                    'label' => 'Middleware: ' . (string) $middlewareTiming['name'],
                    'duration_ms' => (float) $middlewareTiming['duration_ms'],
                ];
            }
        }
        $timeline = array_slice($timeline, 0, 20);

        $compilerIssueCount = count($rawCompileIssues);

        $badges = [];
        $slowBadgeCount = 0;
        if ($dbQueries !== null) {
            if ($dbConnected && !$queryTrackingEnabled) {
                $badges[] = $dbQueries > 0 ? "DB: {$dbQueries}q+" : 'DB: untracked';
            } else {
                $badges[] = "DB: {$dbQueries}q";
            }
        }
        if ($slowQueryCount > 0) {
            $slowBadgeCount = $slowQueryCount;
        }
        if ($cacheHits !== null || $cacheMisses !== null) {
            $badges[] = 'Cache: ' . ($cacheHits ?? 0) . 'h/' . ($cacheMisses ?? 0) . 'm';
        }

        $liveReload = (bool) ($details['live_reload'] ?? false);
        $liveFingerprint = (string) ($details['live_fingerprint'] ?? '');

        $payload = json_encode([
            'mascot' => $mascotHtml,
            'mood' => $mood,
            'isFast' => $ms < 100 && $compileErrors === 0 && $compileWarnings === 0,
            'message' => $safeMessage,
            'method' => $safeMethod,
            'path' => $safePath,
            'memory' => $safeMem,
            'accent' => $accent,
            'accentSoft' => $accentSoft,
            'ms' => $msLabel,
            'msShort' => ($ms < 10 ? number_format($ms, 1) : (string) round($ms)) . ' ms',
            'requestId' => htmlspecialchars($requestId, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'),
            'compileErrors' => $compileErrors,
            'compileWarnings' => $compileWarnings,
            'compileIssues' => $compileIssues,
            'compilerIssueCount' => $compilerIssueCount,
            'timeline' => $timeline,
            'dbInfo' => $dbInfo,
            'dbConnected' => $dbConnected,
            'dbQueries' => $dbQueries,
            'queries' => $normalizedQueries,
            'slowQueries' => $slowQueries,
            'slowBadgeCount' => $slowBadgeCount,
            'cacheStats' => ['hits' => $cacheHits ?? 0, 'misses' => $cacheMisses ?? 0],
            'queryTrackingEnabled' => $queryTrackingEnabled,
            'routeKey' => $routeInfo,
            'msValue' => round($ms, 2),
            'status' => (int) ($details['status'] ?? 200),
            'liveReload' => $liveReload,
            'liveFingerprint' => $liveFingerprint,
            'badges' => $badges,
            'rows' => $escapedRows,
            'tips' => $escapedTips,
            'sound' => $soundEnabled,
        ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_HEX_TAG | JSON_HEX_AMP | JSON_INVALID_UTF8_SUBSTITUTE);

        return <<<HTML
<div data-ace-speed-tracker style="all:initial;position:fixed;right:18px;bottom:16px;z-index:2147483647;pointer-events:none;"></div>
<script data-ace-speed-tracker-script>(function(){
  try { if (sessionStorage.getItem('ace_st_hidden') === '1') return; } catch (e) {}
  var host = document.querySelector('[data-ace-speed-tracker]');
  if (!host || !host.attachShadow || host.shadowRoot) return;
  var data = {$payload};
  var root = host.attachShadow({ mode: 'open' });

  function getStore(k, d) { try { var v = localStorage.getItem(k); return v === null ? d : v; } catch (e) { return d; } }
  function setStore(k, v) { try { localStorage.setItem(k, v); } catch (e) {} }

  var corner = getStore('ace_st_corner', 'br');
  var isMini = getStore('ace_st_mini', '0') === '1';
  var themePref = getStore('ace_st_theme', 'auto');

  function applyCorner(c) {
    corner = c;
    setStore('ace_st_corner', c);
    host.style.top = (c === 'tl' || c === 'tr') ? '16px' : 'auto';
    host.style.bottom = (c === 'bl' || c === 'br') ? '16px' : 'auto';
    host.style.left = (c === 'tl' || c === 'bl') ? '18px' : 'auto';
    host.style.right = (c === 'tr' || c === 'br') ? '18px' : 'auto';
  }
  applyCorner(corner);

  function resolvedTheme() {
    if (themePref === 'light' || themePref === 'dark') return themePref;
    return (window.matchMedia && window.matchMedia('(prefers-color-scheme: light)').matches) ? 'light' : 'dark';
  }

  // Fast reload streak tracking
  var streakText = '';
  try {
    var prevStreak = parseInt(getStore('ace_st_streak', '0'), 10) || 0;
    if (data.isFast) {
      prevStreak += 1;
      setStore('ace_st_streak', String(prevStreak));
      if (prevStreak >= 3) streakText = prevStreak + 'x blazing loads in a row';
    } else {
      setStore('ace_st_streak', '0');
    }
  } catch (e) {}

  // Late-night greeting
  var hour = new Date().getHours();
  var greeting = (hour >= 0 && hour < 5) ? 'Late night coding!' : '';

  // Optional soft sound when compile recovers from errors
  try {
    var hadCompileErr = getStore('ace_st_had_err', '0') === '1';
    if (data.compileErrors > 0) {
      setStore('ace_st_had_err', '1');
    } else if (hadCompileErr) {
      setStore('ace_st_had_err', '0');
      if (data.sound && window.AudioContext) {
        var ctx = new AudioContext();
        var osc = ctx.createOscillator();
        var gain = ctx.createGain();
        osc.type = 'sine';
        osc.frequency.setValueAtTime(660, ctx.currentTime);
        osc.frequency.exponentialRampToValueAtTime(880, ctx.currentTime + 0.12);
        gain.gain.setValueAtTime(0.05, ctx.currentTime);
        gain.gain.exponentialRampToValueAtTime(0.001, ctx.currentTime + 0.25);
        osc.connect(gain); gain.connect(ctx.destination);
        osc.start(); osc.stop(ctx.currentTime + 0.25);
      }
    }
  } catch (e) {}

  var style = document.createElement('style');
  style.textContent = [
    ':host { all: initial; font-family: ui-sans-serif, system-ui, -apple-system, Segoe UI, Roboto, sans-serif; }',
    '.ace-st-wrap { --st-bg: #0f172a; --st-panel-bg: #0b1220; --st-fg: #f8fafc; --st-muted: #94a3b8; --st-border: rgba(148,163,184,.2); --st-shadow: rgba(2,6,23,.5); pointer-events: auto; display: flex; flex-direction: column; align-items: flex-end; gap: 8px; animation: ace-st-in .35s cubic-bezier(.22,1,.36,1) both; }',
    '.ace-st-wrap[data-theme="light"] { --st-bg: #ffffff; --st-panel-bg: #f8fafc; --st-fg: #0f172a; --st-muted: #475569; --st-border: rgba(15,23,42,.14); --st-shadow: rgba(15,23,42,.16); }',
    '.ace-st-wrap[data-corner="bl"], .ace-st-wrap[data-corner="tl"] { align-items: flex-start; }',
    '.ace-st-wrap[data-corner="bl"] .ace-st-row, .ace-st-wrap[data-corner="tl"] .ace-st-row { flex-direction: row-reverse; }',
    '.ace-st-wrap[data-corner="tl"], .ace-st-wrap[data-corner="tr"] { flex-direction: column-reverse; }',
    '.ace-st-row { display: flex; align-items: flex-end; gap: 10px; }',
    '.ace-st-mini { display: none; align-items: center; gap: 7px; border: 1px solid ' + data.accent + '88; background: var(--st-bg); color: var(--st-fg); border-radius: 999px; padding: 6px 12px; font-size: 12px; font-weight: 700; cursor: pointer; box-shadow: 0 10px 24px var(--st-shadow); }',
    '.ace-st-mini-dot { width: 8px; height: 8px; border-radius: 50%; background: ' + data.accent + '; box-shadow: 0 0 8px ' + data.accent + '; }',
    '.ace-st-wrap.is-mini .ace-st-row { display: none; }',
    '.ace-st-wrap.is-mini .ace-st-mini { display: inline-flex; }',
    '.ace-st-panel { display: none; width: min(370px, calc(100vw - 28px)); max-height: min(72vh, 680px); overflow: auto; background: var(--st-panel-bg); color: var(--st-fg); border: 1px solid ' + data.accent + '66; border-radius: 14px; padding: 12px 14px; box-shadow: 0 18px 40px var(--st-shadow), 0 0 0 1px ' + data.accentSoft + '; }',
    '.ace-st-panel.is-open { display: block; animation: ace-st-in .2s ease both; }',
    '.ace-st-panel-head { display: flex; align-items: center; justify-content: space-between; margin-bottom: 8px; padding-bottom: 6px; border-bottom: 1px solid var(--st-border); }',
    '.ace-st-panel-title { font-size: 12px; font-weight: 700; color: ' + data.accent + '; letter-spacing: .02em; text-transform: uppercase; }',
    '.ace-st-grid { display: grid; grid-template-columns: auto 1fr; gap: 4px 10px; font-size: 11px; }',
    '.ace-st-k { color: var(--st-muted); }',
    '.ace-st-v { color: var(--st-fg); font-weight: 600; text-align: right; overflow: hidden; text-overflow: ellipsis; white-space: nowrap; }',
    '.ace-st-actions { display: flex; flex-wrap: wrap; gap: 6px; margin-top: 10px; padding-top: 8px; border-top: 1px solid var(--st-border); }',
    '.ace-st-act { border: 1px solid var(--st-border); background: transparent; color: var(--st-fg); border-radius: 7px; padding: 4px 8px; font-size: 10.5px; font-weight: 600; cursor: pointer; }',
    '.ace-st-act:hover { border-color: ' + data.accent + '; color: ' + data.accent + '; }',
    '.ace-st-tips { margin-top: 9px; padding-top: 8px; border-top: 1px solid var(--st-border); font-size: 11px; line-height: 1.4; color: var(--st-muted); }',
    '.ace-st-tip + .ace-st-tip { margin-top: 4px; }',
    '.ace-st-diagnostics { margin-top: 9px; padding-top: 8px; border-top: 1px solid var(--st-border); max-height: 190px; overflow: auto; }',
    '.ace-st-diagnostics-head { display: flex; justify-content: space-between; gap: 8px; margin-bottom: 6px; font-size: 10px; font-weight: 800; color: var(--st-fg); text-transform: uppercase; letter-spacing: .04em; }',
    '.ace-st-diag { padding: 6px 7px; border: 1px solid var(--st-border); border-left: 2px solid #f59e0b; border-radius: 7px; }',
    '.ace-st-diag.is-error { border-left-color: #f43f5e; }',
    '.ace-st-diag + .ace-st-diag { margin-top: 5px; }',
    '.ace-st-diag-meta { display: flex; gap: 6px; align-items: center; flex-wrap: wrap; font-size: 9px; color: var(--st-muted); }',
    '.ace-st-diag-severity { font-weight: 800; text-transform: uppercase; color: #fcd34d; }',
    '.ace-st-diag.is-error .ace-st-diag-severity { color: #fda4af; }',
    '.ace-st-diag-location { overflow-wrap: anywhere; font-family: ui-monospace, SFMono-Regular, Menlo, Consolas, monospace; }',
    '.ace-st-diag-message, .ace-st-diag-fix { margin-top: 4px; font-size: 10.5px; line-height: 1.35; color: var(--st-fg); overflow-wrap: anywhere; }',
    '.ace-st-diag-fix { color: var(--st-muted); }',
    '.ace-st-diag-empty { font-size: 10.5px; line-height: 1.4; color: var(--st-muted); }',
    '.ace-st-diag-location a { color: ' + data.accent + '; text-decoration: underline; text-underline-offset: 2px; }',
    '.ace-st-diag-open { margin-top: 6px; border: 0; padding: 0; background: transparent; color: ' + data.accent + '; font-size: 10px; font-weight: 700; cursor: pointer; }',
    '.ace-st-section { margin-top: 10px; padding-top: 8px; border-top: 1px solid var(--st-border); }',
    '.ace-st-section-title { display: flex; justify-content: space-between; gap: 8px; margin-bottom: 6px; font-size: 10px; font-weight: 800; color: var(--st-fg); text-transform: uppercase; letter-spacing: .04em; }',
    '.ace-st-timeline-row { display: grid; grid-template-columns: minmax(75px, 1fr) 1.5fr auto; align-items: center; gap: 7px; margin: 4px 0; font-size: 10px; }',
    '.ace-st-timeline-label { color: var(--st-muted); overflow: hidden; text-overflow: ellipsis; white-space: nowrap; }',
    '.ace-st-timeline-track { height: 5px; border-radius: 5px; background: rgba(148,163,184,.16); overflow: hidden; }',
    '.ace-st-timeline-bar { height: 100%; background: ' + data.accent + '; border-radius: inherit; }',
    '.ace-st-timeline-value { color: var(--st-fg); font-variant-numeric: tabular-nums; }',
    '.ace-st-diagnostic-list { display: grid; gap: 4px; max-height: 120px; overflow: auto; }',
    '.ace-st-diagnostic-item { padding: 5px 7px; border: 1px solid var(--st-border); border-radius: 7px; color: var(--st-fg); font-size: 10px; line-height: 1.35; overflow-wrap: anywhere; }',
    '.ace-st-diagnostic-item.is-slow { border-left: 2px solid #f59e0b; }',
    '.ace-st-diagnostic-item.is-failed { border-left: 2px solid #f43f5e; }',
    '.ace-st-diagnostic-item small { color: var(--st-muted); display: block; margin-top: 2px; }',
    '.ace-st-card { position: relative; background: var(--st-bg); color: var(--st-fg); border: 1px solid ' + data.accent + '66; border-radius: 14px; padding: 9px 30px 9px 12px; box-shadow: 0 12px 32px var(--st-shadow), 0 0 0 1px ' + data.accentSoft + '; min-width: 178px; max-width: 290px; cursor: grab; user-select: none; }',
    '.ace-st-card:active { cursor: grabbing; }',
    '.ace-st-msg { font-size: 13px; font-weight: 700; color: ' + data.accent + '; letter-spacing: -.01em; line-height: 1.25; }',
    '.ace-st-meta { margin-top: 3px; font-size: 11px; color: var(--st-muted); display: flex; align-items: center; gap: 6px; flex-wrap: wrap; }',
    '.ace-st-pill { background: ' + data.accentSoft + '; color: ' + data.accent + '; padding: 1px 6px; border-radius: 999px; font-weight: 600; font-size: 10px; }',
    '.ace-st-badges { display: flex; gap: 5px; flex-wrap: wrap; margin-top: 5px; }',
    '.ace-st-badge { font-size: 10px; font-weight: 600; padding: 1px 6px; border-radius: 6px; background: rgba(148,163,184,.14); color: var(--st-muted); }',
    '.ace-st-badge.is-err { background: rgba(244,63,94,.2); color: #fda4af; cursor: pointer; border: 0; }',
    '.ace-st-badge.is-warn { background: rgba(245,158,11,.2); color: #fcd34d; cursor: pointer; border: 0; }',
    '.ace-st-hint { font-size: 10px; color: var(--st-muted); margin-top: 4px; opacity: .85; }',
    '.ace-st-close { position: absolute; top: 6px; right: 7px; border: 0; background: transparent; color: var(--st-muted); cursor: pointer; font-size: 15px; line-height: 1; padding: 2px 4px; border-radius: 6px; }',
    '.ace-st-panel-head .ace-st-close { position: static; }',
    '.ace-st-close:hover { color: var(--st-fg); background: rgba(148,163,184,.15); }',
    '.ace-st-wrap.is-hidden { opacity: 0; transform: translateY(18px); transition: opacity .2s ease, transform .2s ease; pointer-events: none; }',
    '.ace-st-mascot-box { position: relative; flex: 0 0 auto; }',
    '.ace-st-count { position: absolute; top: -4px; right: -4px; min-width: 19px; height: 19px; border-radius: 999px; background: #f43f5e; color: #fff; font-size: 10px; font-weight: 800; display: flex; align-items: center; justify-content: center; padding: 0 5px; box-shadow: 0 2px 8px rgba(244,63,94,.6); cursor: pointer; border: 0; z-index: 2; }',
    '.ace-st-count.is-warn { background: #f59e0b; box-shadow: 0 2px 8px rgba(245,158,11,.5); }',
    '.ace-mascot-stage { position: relative; width: 64px; height: 68px; flex: 0 0 auto; }',
    '.ace-mascot { all: unset; cursor: pointer; display: block; width: 64px; height: 68px; position: relative; animation: ace-st-float 3.2s ease-in-out infinite; }',
    '.ace-mascot.is-boop { animation: ace-st-boop .36s cubic-bezier(.22,1,.36,1); }',
    '.ace-mascot-aura { position: absolute; inset: 8px 6px 10px; border-radius: 50%; background: ' + data.accentSoft + '; filter: blur(10px); }',
    '.ace-mascot-svg { position: relative; width: 64px; height: 68px; display: block; color: ' + data.accent + '; overflow: visible; }',
    '.am-grad-a { stop-color: #334155; }',
    '.am-grad-b { stop-color: ' + data.accent + '; }',
    '.am-shadow { fill: rgba(2,6,23,.35); }',
    '.am-body-group { transform-origin: 90px 100px; transition: transform .18s ease; transform: translate(calc(var(--mx, 0) * 2.5px), calc(var(--my, 0) * 2px)) rotate(calc(var(--mx, 0) * 3deg)); }',
    '.am-pupil { transition: transform .12s ease; transform: translate(calc(var(--mx, 0) * 4.5px), calc(var(--my, 0) * 3px)); }',
    '.am-antenna { transform-origin: 90px 44px; transition: transform .2s ease; transform: rotate(calc(var(--mx, 0) * 9deg)); }',
    '.am-ear { fill: #1e293b; stroke: ' + data.accent + '; stroke-width: 2; }',
    '.am-body-highlight { fill: rgba(255,255,255,.16); }',
    '.am-body-outline { fill: none; stroke: rgba(255,255,255,.22); stroke-width: 2; }',
    '.am-screen-outline { fill: none; stroke: ' + data.accent + '66; stroke-width: 1.5; }',
    '.am-antenna-core { fill: #fff; }',
    '.am-eye-white { fill: #f8fafc; }',
    '.am-eyelid { fill: #0f172a; opacity: 0; transition: opacity .08s ease; }',
    '.ace-mascot.is-blink .am-eyelid, [data-mood="sleep"] .am-eyelid { opacity: 1; }',
    '.am-cheek { fill: ' + data.accent + '; opacity: .28; }',
    '.am-brows, .am-mouth, .am-lock-panel, .am-zzz { display: none; fill: none; stroke: #f8fafc; stroke-width: 3; stroke-linecap: round; }',
    '.am-bolt path { fill: ' + data.accent + '; }',
    '.am-sparks path, .am-sparks circle { stroke: ' + data.accent + '; fill: ' + data.accent + '; stroke-width: 2.5; stroke-linecap: round; opacity: .75; }',
    '.am-zzz { fill: ' + data.accent + '; stroke: none; font-weight: 800; font-size: 16px; }',
    '[data-mood="happy"] .am-mouth-smile, [data-mood="neutral"] .am-mouth-smile, [data-mood="celebrate"] .am-mouth-smile { display: block; }',
    '[data-mood="curious"] .am-mouth-o, [data-mood="curious"] .am-brows-worried, [data-mood="warning"] .am-mouth-flat { display: block; }',
    '[data-mood="error"] .am-mouth-frown, [data-mood="error"] .am-brows-sad { display: block; }',
    '[data-mood="sleep"] .am-mouth-flat, [data-mood="sleep"] .am-zzz { display: block; animation: ace-st-zzz 2.2s ease-in-out infinite; }',
    '[data-mood="celebrate"] .am-sparks { opacity: 1; animation: ace-st-sparkle .8s ease-in-out infinite alternate; }',
    '@keyframes ace-st-in { from { opacity: 0; transform: translateY(16px) scale(.96); } to { opacity: 1; transform: translateY(0) scale(1); } }',
    '@keyframes ace-st-float { 0%,100% { transform: translateY(0); } 50% { transform: translateY(-4px); } }',
    '@keyframes ace-st-boop { 0% { transform: scale(1); } 35% { transform: scale(1.14, .88) translateY(3px); } 65% { transform: scale(.94, 1.08) translateY(-6px); } 100% { transform: scale(1); } }',
    '@keyframes ace-st-zzz { 0%,100% { transform: translateY(0); opacity: .45; } 50% { transform: translateY(-5px); opacity: 1; } }',
    '@keyframes ace-st-sparkle { from { opacity: .5; transform: scale(.96); } to { opacity: 1; transform: scale(1.06); } }',
    '@media (prefers-reduced-motion: reduce) { .ace-st-wrap, .ace-mascot, .am-zzz { animation: none !important; } }'
  ].join('\\n');

  var rowsHtml = (data.rows || []).map(function (r) {
    return '<div class="ace-st-k">' + r.label + '</div><div class="ace-st-v">' + r.value + '</div>';
  }).join('');
  var tipsHtml = (data.tips || []).map(function (t) {
    return '<div class="ace-st-tip">&bull; ' + t + '</div>';
  }).join('');
  if (streakText) tipsHtml += '<div class="ace-st-tip">&bull; ' + streakText + '</div>';
  if (greeting) tipsHtml += '<div class="ace-st-tip">&bull; ' + greeting + '</div>';

  var compilerDiagnosticsHtml = '';
  var diagnosticCount = data.compileErrors + data.compileWarnings;
  if (diagnosticCount > 0) {
    var diagnosticSummary = [];
    if (data.compileErrors > 0) diagnosticSummary.push(data.compileErrors + ' error' + (data.compileErrors === 1 ? '' : 's'));
    if (data.compileWarnings > 0) diagnosticSummary.push(data.compileWarnings + ' warning' + (data.compileWarnings === 1 ? '' : 's'));
    var diagnosticItemsHtml = (data.compileIssues || []).map(function (issue) {
      var sourceLocation = issue.source_uri
        ? '<a href="' + issue.source_uri + '" target="_blank" rel="noopener noreferrer" title="Open source in VS Code">' + issue.location + '</a>'
        : issue.location;
      return '<article class="ace-st-diag is-' + issue.severity + '">' +
        '<div class="ace-st-diag-meta"><span class="ace-st-diag-severity">' + issue.severity + '</span><span>' + issue.category + '</span><span class="ace-st-diag-location">' + sourceLocation + '</span></div>' +
        '<div class="ace-st-diag-message">' + issue.message + '</div>' +
        (issue.hint ? '<div class="ace-st-diag-fix"><strong>Suggested fix:</strong> ' + issue.hint + '</div>' : '') +
      '</article>';
    }).join('');
    if (!diagnosticItemsHtml) {
      diagnosticItemsHtml = '<div class="ace-st-diag-empty">The compiler report lists ' + diagnosticSummary.join(' and ') + ', but has no source details. Reload the page to refresh it.</div>';
    } else if (data.compilerIssueCount > data.compileIssues.length) {
      diagnosticItemsHtml += '<div class="ace-st-diag-empty">Showing ' + data.compileIssues.length + ' of ' + data.compilerIssueCount + ' diagnostics.</div>';
    }
    compilerDiagnosticsHtml = '<section class="ace-st-diagnostics" aria-label="Compiler diagnostics">' +
      '<div class="ace-st-diagnostics-head"><span>Compiler diagnostics</span><span>' + diagnosticSummary.join(' · ') + '</span></div>' +
      diagnosticItemsHtml +
      '<button type="button" class="ace-st-diag-open" data-ace-st-open-compiler>Open full compiler report</button>' +
    '</section>';
  }

  var badgesHtml = (data.badges || []).map(function (b) {
    return '<span class="ace-st-badge">' + b + '</span>';
  }).join('');
  if (data.slowBadgeCount > 0) {
    badgesHtml += '<button type="button" class="ace-st-badge is-warn" data-ace-st-open-insights>' + data.slowBadgeCount + (data.slowBadgeCount === 1 ? ' slow query' : ' slow queries') + '</button>';
  }
  if (data.compileErrors > 0) {
    badgesHtml += '<button type="button" class="ace-st-badge is-err" data-ace-st-open-compiler>' + data.compileErrors + ' compile error' + (data.compileErrors === 1 ? '' : 's') + '</button>';
  } else if (data.compileWarnings > 0) {
    badgesHtml += '<button type="button" class="ace-st-badge is-warn" data-ace-st-open-compiler>' + data.compileWarnings + ' compiler warning' + (data.compileWarnings === 1 ? '' : 's') + '</button>';
  }

  var countBadgeHtml = '';
  if (data.compileErrors > 0) {
    countBadgeHtml = '<button type="button" class="ace-st-count" data-ace-st-open-compiler title="View compiler errors">' + data.compileErrors + '</button>';
  } else if (data.compileWarnings > 0) {
    countBadgeHtml = '<button type="button" class="ace-st-count is-warn" data-ace-st-open-compiler title="View compiler warnings">' + data.compileWarnings + '</button>';
  }

  var wrap = document.createElement('div');
  wrap.className = 'ace-st-wrap' + (isMini ? ' is-mini' : '');
  wrap.setAttribute('data-theme', resolvedTheme());
  wrap.setAttribute('data-corner', corner);
  wrap.setAttribute('role', 'status');
  wrap.setAttribute('aria-live', 'polite');

  wrap.innerHTML =
    '<div class="ace-st-panel" data-ace-st-panel aria-hidden="true">' +
      '<div class="ace-st-panel-head">' +
        '<span class="ace-st-panel-title">Page Insights</span>' +
        '<button type="button" class="ace-st-close" data-ace-st-panel-close aria-label="Close insights">&times;</button>' +
      '</div>' +
      '<div class="ace-st-grid">' + rowsHtml + '</div>' +
      compilerDiagnosticsHtml +
      '<section class="ace-st-section"><div class="ace-st-section-title"><span>Request timeline</span><span>ms</span></div><div class="ace-st-diagnostic-list" data-ace-st-timeline></div></section>' +
      '<section class="ace-st-section"><div class="ace-st-section-title"><span>Slow queries</span><span data-ace-st-slow-count>100 ms+</span></div><div class="ace-st-diagnostic-list" data-ace-st-slow-queries></div></section>' +
      '<section class="ace-st-section"><div class="ace-st-section-title"><span>Database queries</span><span data-ace-st-db-query-count>0</span></div><div class="ace-st-diagnostic-list" data-ace-st-db-queries></div></section>' +
      '<section class="ace-st-section"><div class="ace-st-section-title"><span>Browser errors and API calls</span><span data-ace-st-browser-count>0</span></div><div class="ace-st-diagnostic-list" data-ace-st-browser-events></div></section>' +
      '<section class="ace-st-section"><div class="ace-st-section-title"><span>Recent requests</span><span>last 12</span></div><div class="ace-st-diagnostic-list" data-ace-st-history></div></section>' +
      '<div class="ace-st-actions">' +
        (data.requestId ? '<button type="button" class="ace-st-act" data-ace-st-copy-id>Copy Req ID</button>' : '') +
        '<button type="button" class="ace-st-act" data-ace-st-copy-report>Copy diagnostic report</button>' +
        '<button type="button" class="ace-st-act" data-ace-st-theme-toggle>Theme</button>' +
        '<button type="button" class="ace-st-act" data-ace-st-mini-toggle>Mini Mode</button>' +
        '<button type="button" class="ace-st-act" data-ace-st-hide-session>Hide Session</button>' +
      '</div>' +
      '<div class="ace-st-tips">' + tipsHtml + '</div>' +
    '</div>' +
    '<button type="button" class="ace-st-mini" data-ace-st-mini-open title="Expand Spark">' +
      '<span class="ace-st-mini-dot"></span><span>' + data.msShort + '</span>' +
    '</button>' +
    '<div class="ace-st-row">' +
      '<div class="ace-st-card" data-ace-st-drag title="Drag to move corner">' +
        '<button type="button" class="ace-st-close" data-ace-st-dismiss aria-label="Dismiss speed tracker">&times;</button>' +
        '<div class="ace-st-msg">' + data.message + '</div>' +
        '<div class="ace-st-meta"><span class="ace-st-pill">' + data.method + '</span><span>' + data.path + '</span><span>&middot; ' + data.memory + '</span></div>' +
        (badgesHtml ? '<div class="ace-st-badges">' + badgesHtml + '</div>' : '') +
        '<div class="ace-st-hint">Click Spark for details</div>' +
      '</div>' +
      '<div class="ace-st-mascot-box">' + countBadgeHtml + data.mascot + '</div>' +
    '</div>';

  var panel = wrap.querySelector('[data-ace-st-panel]');
  var mascotBtn = wrap.querySelector('[data-ace-mascot]');
  var panelClose = wrap.querySelector('[data-ace-st-panel-close]');
  var dismissBtn = wrap.querySelector('[data-ace-st-dismiss]');
  var dragCard = wrap.querySelector('[data-ace-st-drag]');
  var timelineTarget = wrap.querySelector('[data-ace-st-timeline]');
  var slowQueriesTarget = wrap.querySelector('[data-ace-st-slow-queries]');
  var slowQueriesCount = wrap.querySelector('[data-ace-st-slow-count]');
  var dbQueriesTarget = wrap.querySelector('[data-ace-st-db-queries]');
  var dbQueriesCount = wrap.querySelector('[data-ace-st-db-query-count]');
  var browserTarget = wrap.querySelector('[data-ace-st-browser-events]');
  var browserCount = wrap.querySelector('[data-ace-st-browser-count]');
  var historyTarget = wrap.querySelector('[data-ace-st-history]');

  function diagnosticItem(target, text, secondary, extraClass) {
    if (!target) return;
    var item = document.createElement('div');
    item.className = 'ace-st-diagnostic-item' + (extraClass ? ' ' + extraClass : '');
    item.textContent = text;
    if (secondary) {
      var small = document.createElement('small');
      small.textContent = secondary;
      item.appendChild(small);
    }
    target.appendChild(item);
  }

  function renderTimeline() {
    if (!timelineTarget) return;
    var items = (data.timeline || []).slice(0, 20);
    if (!items.length) {
      diagnosticItem(timelineTarget, 'No route or middleware timings were recorded.');
      return;
    }
    var max = Math.max.apply(null, items.map(function (item) { return Number(item.duration_ms) || 0; }).concat([1]));
    items.forEach(function (item) {
      var row = document.createElement('div');
      row.className = 'ace-st-timeline-row';
      var label = document.createElement('span');
      label.className = 'ace-st-timeline-label';
      label.textContent = item.label;
      var track = document.createElement('span');
      track.className = 'ace-st-timeline-track';
      var bar = document.createElement('span');
      bar.className = 'ace-st-timeline-bar';
      bar.style.display = 'block';
      bar.style.width = Math.max(2, Math.min(100, (Number(item.duration_ms) / max) * 100)) + '%';
      track.appendChild(bar);
      var value = document.createElement('span');
      value.className = 'ace-st-timeline-value';
      value.textContent = (Number(item.duration_ms) || 0).toFixed(2);
      row.append(label, track, value);
      timelineTarget.appendChild(row);
    });
  }

  renderTimeline();
  function dbUnavailableMessage() {
    if (!data.dbConnected) {
      return 'No database connection was opened on this request.';
    }
    if ((data.dbQueries || 0) > 0) {
      return 'Some database connections use persistent PDO, so query timing is partial.';
    }
    return 'Query timing is unavailable while persistent PDO connections are enabled.';
  }
  if (slowQueriesTarget) {
    var slowList = data.slowQueries || [];
    if (slowQueriesCount) {
      slowQueriesCount.textContent = slowList.length ? ('100 ms+ · ' + slowList.length) : '100 ms+';
    }
    if (!slowList.length) {
      diagnosticItem(slowQueriesTarget, (data.dbConnected && data.queryTrackingEnabled)
        ? 'No executed query exceeded 100 ms.'
        : dbUnavailableMessage());
    } else {
      slowList.forEach(function (query) {
        diagnosticItem(
          slowQueriesTarget,
          query.sql,
          Number(query.duration_ms).toFixed(2) + ' ms' + (query.success ? '' : ' · failed'),
          query.success ? 'is-slow' : 'is-failed'
        );
      });
    }
  }
  if (dbQueriesTarget) {
    var allQueries = data.queries || [];
    if (dbQueriesCount) {
      if (data.dbConnected && !data.queryTrackingEnabled) {
        dbQueriesCount.textContent = (data.dbQueries || 0) > 0 ? (data.dbQueries + '+') : 'n/a';
      } else {
        dbQueriesCount.textContent = String(data.dbQueries !== null ? data.dbQueries : allQueries.length);
      }
    }
    if (!allQueries.length) {
      diagnosticItem(dbQueriesTarget, (data.dbConnected && data.queryTrackingEnabled)
        ? 'No database queries were executed on this request.'
        : dbUnavailableMessage());
    } else {
      allQueries.forEach(function (query) {
        var duration = Number(query.duration_ms) || 0;
        var cls = !query.success ? 'is-failed' : (duration >= 100 ? 'is-slow' : '');
        diagnosticItem(
          dbQueriesTarget,
          query.sql,
          duration.toFixed(2) + ' ms' + (query.success ? '' : ' · failed'),
          cls
        );
      });
    }
  }

  var browserEvents = [];
  function safeMessage(value) {
    return String(value || 'Details unavailable')
      .replace(/https?:\/\/[^\s)]+/gi, '[url]')
      .replace(/(token|password|secret|authorization)\s*[:=]\s*([^&\s]+)/gi, '$1=[redacted]')
      .replace(/bearer\s+[^\s,]+/gi, 'Bearer [redacted]')
      .slice(0, 180);
  }
  function safePath(value) {
    try { return new URL(String(value || ''), window.location.href).pathname; } catch (e) { return 'unknown'; }
  }
  function recordBrowserEvent(kind, message) {
    browserEvents.unshift({ kind: kind, message: safeMessage(message), at: new Date().toISOString() });
    browserEvents = browserEvents.slice(0, 8);
    if (browserCount) browserCount.textContent = String(browserEvents.length);
    if (browserTarget) {
      browserTarget.replaceChildren();
      browserEvents.forEach(function (event) { diagnosticItem(browserTarget, event.kind + ': ' + event.message, event.at); });
    }
  }

  window.addEventListener('error', function (event) {
    var source = event.filename ? ' · ' + safePath(event.filename) + ':' + (event.lineno || 0) : '';
    recordBrowserEvent('JavaScript error', (event.message || 'Script error') + source);
  });
  window.addEventListener('unhandledrejection', function (event) {
    var reason = event.reason && event.reason.message ? event.reason.message : event.reason;
    recordBrowserEvent('Unhandled promise', reason || 'Promise rejected');
  });

  if (typeof window.fetch === 'function') {
    var originalFetch = window.fetch;
    window.fetch = function (input, options) {
      var requestUrl = input && input.url ? input.url : input;
      var requestPath = safePath(requestUrl);
      var method = String((options && options.method) || (input && input.method) || 'GET').toUpperCase();
      var startedAt = performance.now();
      return originalFetch.apply(this, arguments).then(function (response) {
        if (requestPath.indexOf('/api/') === 0 || response.status >= 400) {
          recordBrowserEvent('Fetch ' + method, requestPath + ' · HTTP ' + response.status + ' · ' + (performance.now() - startedAt).toFixed(1) + ' ms');
        }
        return response;
      }, function () {
        recordBrowserEvent('Fetch ' + method, requestPath + ' · network failure');
        throw arguments[0];
      });
    };
  }

  if (window.XMLHttpRequest) {
    var originalXhrOpen = XMLHttpRequest.prototype.open;
    XMLHttpRequest.prototype.open = function (method, url) {
      this._aceRequestMethod = String(method || 'GET').toUpperCase();
      this._aceRequestPath = safePath(url);
      return originalXhrOpen.apply(this, arguments);
    };
    var originalXhrSend = XMLHttpRequest.prototype.send;
    XMLHttpRequest.prototype.send = function () {
      var xhr = this;
      var startedAt = performance.now();
      xhr.addEventListener('loadend', function () {
        if ((xhr._aceRequestPath || '') === '/api' || (xhr._aceRequestPath || '').indexOf('/api/') === 0 || xhr.status === 0 || xhr.status >= 400) {
          recordBrowserEvent('XHR ' + (xhr._aceRequestMethod || 'GET'), (xhr._aceRequestPath || 'unknown') + ' · HTTP ' + xhr.status + ' · ' + (performance.now() - startedAt).toFixed(1) + ' ms');
        }
      }, { once: true });
      return originalXhrSend.apply(this, arguments);
    };
  }

  if (historyTarget && data.routeKey) {
    var requestHistory = [];
    try {
      var savedHistory = JSON.parse(getStore('ace_st_recent_requests', '[]'));
      if (Array.isArray(savedHistory)) requestHistory = savedHistory.filter(function (item) { return item && typeof item.route === 'string' && Number.isFinite(Number(item.ms)); });
    } catch (e) {}
    var previous = requestHistory.find(function (item) { return item.route === data.routeKey; });
    requestHistory.unshift({ route: data.routeKey, ms: data.msValue, at: Date.now() });
    requestHistory = requestHistory.slice(0, 12);
    setStore('ace_st_recent_requests', JSON.stringify(requestHistory));
    var comparison = previous
      ? ' · previous: ' + Number(previous.ms).toFixed(2) + ' ms · change: ' + (Number(data.msValue) - Number(previous.ms) >= 0 ? '+' : '') + (Number(data.msValue) - Number(previous.ms)).toFixed(2) + ' ms'
      : ' · first recorded request';
    diagnosticItem(historyTarget, data.routeKey, 'This request: ' + Number(data.msValue).toFixed(2) + ' ms' + comparison);
    requestHistory.slice(1, 5).forEach(function (item) {
      diagnosticItem(historyTarget, item.route, Number(item.ms).toFixed(2) + ' ms');
    });
  } else {
    diagnosticItem(historyTarget, 'Recent requests are recorded after a route is matched.');
  }

  if (data.liveReload && data.liveFingerprint && typeof window.fetch === 'function') {
    var currentFingerprint = data.liveFingerprint;
    window.setInterval(function () {
      if (document.hidden) return;
      window.fetch('/.ace/live-reload', { cache: 'no-store', headers: { 'Accept': 'application/json' } })
        .then(function (response) { return response.ok ? response.json() : null; })
        .then(function (result) {
          if (result && result.fingerprint && result.fingerprint !== currentFingerprint) window.location.reload();
        })
        .catch(function () {});
    }, 2200);
  }

  function togglePanel(force) {
    if (!panel) return;
    var open = typeof force === 'boolean' ? force : !panel.classList.contains('is-open');
    panel.classList.toggle('is-open', open);
    panel.setAttribute('aria-hidden', open ? 'false' : 'true');
  }

  function boop() {
    if (!mascotBtn) return;
    mascotBtn.classList.remove('is-boop');
    void mascotBtn.offsetWidth;
    mascotBtn.classList.add('is-boop');
  }

  function openCompiler() {
    window.dispatchEvent(new CustomEvent('ace:open-compiler-overlay'));
  }

  if (mascotBtn) {
    mascotBtn.addEventListener('click', function () {
      boop();
      togglePanel();
    });
  }
  wrap.querySelectorAll('[data-ace-st-open-compiler]').forEach(function (el) {
    el.addEventListener('click', function (e) { e.stopPropagation(); openCompiler(); });
  });
  wrap.querySelectorAll('[data-ace-st-open-insights]').forEach(function (el) {
    el.addEventListener('click', function (e) { e.stopPropagation(); boop(); togglePanel(true); });
  });
  if (panelClose) panelClose.addEventListener('click', function () { togglePanel(false); });
  if (dismissBtn) {
    dismissBtn.addEventListener('click', function (e) {
      e.stopPropagation();
      wrap.classList.add('is-hidden');
      setTimeout(function () { host.remove(); }, 220);
    });
  }

  // Quick actions
  var copyBtn = wrap.querySelector('[data-ace-st-copy-id]');
  if (copyBtn && navigator.clipboard) {
    copyBtn.addEventListener('click', function () {
      navigator.clipboard.writeText(data.requestId).then(function () {
        copyBtn.textContent = 'Copied!';
        setTimeout(function () { copyBtn.textContent = 'Copy Req ID'; }, 1200);
      });
    });
  }
  var copyReportBtn = wrap.querySelector('[data-ace-st-copy-report]');
  if (copyReportBtn && navigator.clipboard) {
    copyReportBtn.addEventListener('click', function () {
      var report = {
        request_id: data.requestId,
        route: data.routeKey || data.method + ' ' + safePath(data.path),
        method: data.method,
        path: safePath(data.path),
        status: data.status,
        response_ms: data.msValue,
        memory: data.memory,
        cache: data.cacheStats,
        database: {
          driver: data.dbInfo,
          connected: data.dbConnected,
          query_count: data.dbQueries,
          query_tracking_enabled: data.queryTrackingEnabled,
          queries: data.queries || []
        },
        timeline: data.timeline || [],
        slow_queries: data.slowQueries || [],
        compiler: { errors: data.compileErrors, warnings: data.compileWarnings },
        browser_events: browserEvents,
        generated_at: new Date().toISOString()
      };
      navigator.clipboard.writeText(JSON.stringify(report, null, 2)).then(function () {
        copyReportBtn.textContent = 'Report copied';
        setTimeout(function () { copyReportBtn.textContent = 'Copy diagnostic report'; }, 1400);
      }).catch(function () {
        copyReportBtn.textContent = 'Copy unavailable';
      });
    });
  }
  var themeBtn = wrap.querySelector('[data-ace-st-theme-toggle]');
  if (themeBtn) {
    themeBtn.addEventListener('click', function () {
      var next = wrap.getAttribute('data-theme') === 'light' ? 'dark' : 'light';
      themePref = next;
      setStore('ace_st_theme', next);
      wrap.setAttribute('data-theme', next);
    });
  }
  var miniBtn = wrap.querySelector('[data-ace-st-mini-toggle]');
  var miniOpen = wrap.querySelector('[data-ace-st-mini-open]');
  function setMini(m) {
    isMini = m;
    setStore('ace_st_mini', m ? '1' : '0');
    wrap.classList.toggle('is-mini', m);
    if (m) togglePanel(false);
  }
  if (miniBtn) miniBtn.addEventListener('click', function () { setMini(true); });
  if (miniOpen) miniOpen.addEventListener('click', function () { setMini(false); });
  var hideBtn = wrap.querySelector('[data-ace-st-hide-session]');
  if (hideBtn) {
    hideBtn.addEventListener('click', function () {
      try { sessionStorage.setItem('ace_st_hidden', '1'); } catch (e) {}
      host.remove();
    });
  }

  // Drag card to snap to any corner
  if (dragCard) {
    var dragging = false;
    dragCard.addEventListener('pointerdown', function (e) {
      if (e.target.closest('button')) return;
      dragging = true;
      dragCard.setPointerCapture(e.pointerId);
    });
    dragCard.addEventListener('pointerup', function (e) {
      if (!dragging) return;
      dragging = false;
      var c = (e.clientY < window.innerHeight / 2 ? 't' : 'b') + (e.clientX < window.innerWidth / 2 ? 'l' : 'r');
      applyCorner(c);
      wrap.setAttribute('data-corner', c);
    });
  }

  // Pointer eye tracking + idle sleep mode
  var idleTimer = null;
  var originalMood = data.mood;
  function resetIdle() {
    if (mascotBtn && mascotBtn.getAttribute('data-mood') === 'sleep') {
      mascotBtn.setAttribute('data-mood', originalMood);
    }
    clearTimeout(idleTimer);
    idleTimer = setTimeout(function () {
      if (mascotBtn) mascotBtn.setAttribute('data-mood', 'sleep');
    }, 25000);
  }
  resetIdle();

  document.addEventListener('pointermove', function (e) {
    resetIdle();
    if (!mascotBtn) return;
    var rect = mascotBtn.getBoundingClientRect();
    var cx = rect.left + rect.width / 2;
    var cy = rect.top + rect.height / 2;
    var dx = Math.max(-1, Math.min(1, (e.clientX - cx) / 220));
    var dy = Math.max(-1, Math.min(1, (e.clientY - cy) / 220));
    mascotBtn.style.setProperty('--mx', dx.toFixed(2));
    mascotBtn.style.setProperty('--my', dy.toFixed(2));
  }, { passive: true });

  // Random micro-blinks
  function scheduleBlink() {
    setTimeout(function () {
      if (mascotBtn && mascotBtn.getAttribute('data-mood') !== 'sleep') {
        mascotBtn.classList.add('is-blink');
        setTimeout(function () { mascotBtn.classList.remove('is-blink'); }, 130);
      }
      scheduleBlink();
    }, 2800 + Math.random() * 3800);
  }
  scheduleBlink();

  // Keyboard shortcuts: Alt+S toggles Page Insights, Escape closes
  document.addEventListener('keydown', function (e) {
    if (e.key === 'Escape') togglePanel(false);
    if (e.altKey && (e.key === 's' || e.key === 'S')) {
      e.preventDefault();
      if (isMini) setMini(false);
      togglePanel();
    }
  });

  root.appendChild(style);
  root.appendChild(wrap);
})();</script>
HTML;
    }

    private static function sourceUri(string $file, int $line, string $projectRoot): ?string
    {
        $root = realpath($projectRoot);
        if ($root === false || $file === '') {
            return null;
        }

        $candidate = preg_match('/^(?:[A-Za-z]:[\\\\\/]|\/)/', $file)
            ? $file
            : $root . DIRECTORY_SEPARATOR . str_replace(['/', '\\'], DIRECTORY_SEPARATOR, $file);
        $resolved = realpath($candidate);
        if ($resolved === false || !is_file($resolved)) {
            return null;
        }

        $prefix = rtrim($root, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR;
        if (strncasecmp($resolved, $prefix, strlen($prefix)) !== 0) {
            return null;
        }

        $encodedPath = rawurlencode(str_replace('\\', '/', $resolved));
        $encodedPath = str_replace(['%2F', '%3A'], ['/', ':'], $encodedPath);
        return 'vscode://file/' . $encodedPath . ($line > 0 ? ':' . $line : '');
    }
}
