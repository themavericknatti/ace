<?php

namespace Ace\Ui;

/**
 * SpeedTracker — Development-only floating request speed badge rendered inside
 * an isolated Shadow DOM so it never interferes with project CSS or templates.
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

        if ($ms < 100) {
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
        $sessionInfo = (string) ($details['session'] ?? 'n/a');
        $opcacheEnabled = (bool) ($details['opcache'] ?? (function_exists('opcache_get_status') && filter_var(ini_get('opcache.enable'), FILTER_VALIDATE_BOOLEAN)));
        $requestId = (string) ($details['request_id'] ?? '');
        $routeInfo = (string) ($details['route'] ?? '');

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
        if ($routeInfo !== '') {
            $rows[] = ['label' => 'Route', 'value' => $routeInfo];
        }
        if ($requestId !== '') {
            $rows[] = ['label' => 'Request ID', 'value' => substr($requestId, 0, 12)];
        }

        $tips = [];
        if ($ms >= 700) {
            $tips[] = 'Slow response — check DB indexes, N+1 queries, or heavy loops.';
        } elseif ($ms >= 300) {
            $tips[] = 'Consider caching hot reads or using getArrays() for list endpoints.';
        }
        if (!$opcacheEnabled) {
            $tips[] = 'Enable OPcache in php.ini for much faster PHP execution.';
        }
        if (empty($tips)) {
            $tips[] = 'Looking snappy! Click Spark anytime to toggle page diagnostics.';
        }

        $escapedRows = array_map(static fn(array $r): array => [
            'label' => htmlspecialchars($r['label'], ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'),
            'value' => htmlspecialchars($r['value'], ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'),
        ], $rows);

        $escapedTips = array_map(
            static fn(string $t): string => htmlspecialchars($t, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'),
            $tips
        );

        $payload = json_encode([
            'mascot' => $mascotHtml,
            'message' => $safeMessage,
            'method' => $safeMethod,
            'path' => $safePath,
            'memory' => $safeMem,
            'accent' => $accent,
            'accentSoft' => $accentSoft,
            'ms' => $msLabel,
            'rows' => $escapedRows,
            'tips' => $escapedTips,
        ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_HEX_TAG | JSON_HEX_AMP);

        return <<<HTML
<div data-ace-speed-tracker style="all:initial;position:fixed;right:18px;bottom:16px;z-index:2147483647;pointer-events:none;"></div>
<script data-ace-speed-tracker-script>(function(){
  var host = document.querySelector('[data-ace-speed-tracker]');
  if (!host || !host.attachShadow || host.shadowRoot) return;
  var data = {$payload};
  var root = host.attachShadow({ mode: 'open' });

  var style = document.createElement('style');
  style.textContent = [
    ':host { all: initial; font-family: ui-sans-serif, system-ui, -apple-system, Segoe UI, Roboto, sans-serif; }',
    '.ace-st-wrap { pointer-events: auto; display: flex; flex-direction: column; align-items: flex-end; gap: 8px; animation: ace-st-in .35s cubic-bezier(.22,1,.36,1) both; }',
    '.ace-st-row { display: flex; align-items: flex-end; gap: 10px; }',
    '.ace-st-panel { display: none; width: 290px; background: #0b1220; color: #e2e8f0; border: 1px solid ' + data.accent + '66; border-radius: 14px; padding: 12px 14px; box-shadow: 0 18px 40px rgba(2,6,23,.55), 0 0 0 1px ' + data.accentSoft + '; }',
    '.ace-st-panel.is-open { display: block; animation: ace-st-in .2s ease both; }',
    '.ace-st-panel-head { display: flex; align-items: center; justify-content: space-between; margin-bottom: 8px; padding-bottom: 6px; border-bottom: 1px solid rgba(148,163,184,.18); }',
    '.ace-st-panel-title { font-size: 12px; font-weight: 700; color: ' + data.accent + '; letter-spacing: .02em; text-transform: uppercase; }',
    '.ace-st-grid { display: grid; grid-template-columns: auto 1fr; gap: 4px 10px; font-size: 11px; }',
    '.ace-st-k { color: #94a3b8; }',
    '.ace-st-v { color: #f8fafc; font-weight: 600; text-align: right; overflow: hidden; text-overflow: ellipsis; white-space: nowrap; }',
    '.ace-st-tips { margin-top: 9px; padding-top: 8px; border-top: 1px solid rgba(148,163,184,.18); font-size: 11px; line-height: 1.4; color: #cbd5e1; }',
    '.ace-st-tip + .ace-st-tip { margin-top: 4px; }',
    '.ace-st-hint { font-size: 10px; color: #64748b; margin-top: 4px; }',
    '.ace-st-wrap.is-hidden { opacity: 0; transform: translateY(18px); transition: opacity .2s ease, transform .2s ease; pointer-events: none; }',
    '.ace-st-card { position: relative; background: #0f172a; color: #f8fafc; border: 1px solid ' + data.accent + '66; border-radius: 14px; padding: 9px 30px 9px 12px; box-shadow: 0 12px 32px rgba(2,6,23,.45), 0 0 0 1px ' + data.accentSoft + '; min-width: 170px; max-width: 280px; }',
    '.ace-st-card::after { content: ""; position: absolute; right: -6px; bottom: 16px; width: 10px; height: 10px; background: #0f172a; border-right: 1px solid ' + data.accent + '66; border-bottom: 1px solid ' + data.accent + '66; transform: rotate(-45deg); }',
    '.ace-st-msg { font-size: 13px; font-weight: 700; color: ' + data.accent + '; letter-spacing: -.01em; line-height: 1.25; }',
    '.ace-st-meta { margin-top: 3px; font-size: 11px; color: #94a3b8; display: flex; align-items: center; gap: 6px; white-space: nowrap; overflow: hidden; text-overflow: ellipsis; }',
    '.ace-st-pill { background: ' + data.accentSoft + '; color: ' + data.accent + '; padding: 1px 6px; border-radius: 999px; font-weight: 600; font-size: 10px; }',
    '.ace-st-close { position: absolute; top: 6px; right: 7px; border: 0; background: transparent; color: #64748b; cursor: pointer; font-size: 15px; line-height: 1; padding: 2px 4px; border-radius: 6px; }',
    '.ace-st-close:hover { color: #f8fafc; background: rgba(148,163,184,.15); }',
    '.ace-mascot-stage { position: relative; width: 64px; height: 68px; flex: 0 0 auto; }',
    '.ace-mascot { all: unset; cursor: pointer; display: block; width: 64px; height: 68px; position: relative; animation: ace-st-float 3.2s ease-in-out infinite; }',
    '.ace-mascot-aura { position: absolute; inset: 8px 6px 10px; border-radius: 50%; background: ' + data.accentSoft + '; filter: blur(10px); }',
    '.ace-mascot-svg { position: relative; width: 64px; height: 68px; display: block; color: ' + data.accent + '; }',
    '.am-grad-a { stop-color: #334155; }',
    '.am-grad-b { stop-color: ' + data.accent + '; }',
    '.am-shadow { fill: rgba(2,6,23,.35); }',
    '.am-ear { fill: #1e293b; stroke: ' + data.accent + '; stroke-width: 2; }',
    '.am-body-highlight { fill: rgba(255,255,255,.16); }',
    '.am-body-outline { fill: none; stroke: rgba(255,255,255,.22); stroke-width: 2; }',
    '.am-screen-outline { fill: none; stroke: ' + data.accent + '66; stroke-width: 1.5; }',
    '.am-antenna-core { fill: #fff; }',
    '.am-eye-white { fill: #f8fafc; }',
    '.am-eyelid { fill: #0f172a; opacity: 0; }',
    '.am-cheek { fill: ' + data.accent + '; opacity: .28; }',
    '.am-brows, .am-mouth, .am-lock-panel, .am-zzz { display: none; fill: none; stroke: #f8fafc; stroke-width: 3; stroke-linecap: round; }',
    '.am-bolt path { fill: ' + data.accent + '; }',
    '.am-sparks path, .am-sparks circle { stroke: ' + data.accent + '; fill: ' + data.accent + '; stroke-width: 2.5; stroke-linecap: round; opacity: .75; }',
    '[data-mood="happy"] .am-mouth-smile, [data-mood="neutral"] .am-mouth-smile { display: block; }',
    '[data-mood="curious"] .am-mouth-o, [data-mood="curious"] .am-brows-worried { display: block; }',
    '[data-mood="error"] .am-mouth-frown, [data-mood="error"] .am-brows-sad { display: block; }',
    '@keyframes ace-st-in { from { opacity: 0; transform: translateY(16px) scale(.96); } to { opacity: 1; transform: translateY(0) scale(1); } }',
    '@keyframes ace-st-float { 0%,100% { transform: translateY(0); } 50% { transform: translateY(-4px); } }',
    '@media (prefers-reduced-motion: reduce) { .ace-st-wrap, .ace-mascot { animation: none; } }'
  ].join('\\n');

  var wrap = document.createElement('div');
  wrap.className = 'ace-st-wrap';
  wrap.setAttribute('role', 'status');
  wrap.setAttribute('aria-live', 'polite');

  var rowsHtml = (data.rows || []).map(function (r) {
    return '<div class="ace-st-k">' + r.label + '</div><div class="ace-st-v">' + r.value + '</div>';
  }).join('');
  var tipsHtml = (data.tips || []).map(function (t) {
    return '<div class="ace-st-tip">&bull; ' + t + '</div>';
  }).join('');

  wrap.innerHTML =
    '<div class="ace-st-panel" data-ace-st-panel aria-hidden="true">' +
      '<div class="ace-st-panel-head">' +
        '<span class="ace-st-panel-title">Page Insights</span>' +
        '<button type="button" class="ace-st-close" data-ace-st-panel-close aria-label="Close insights">&times;</button>' +
      '</div>' +
      '<div class="ace-st-grid">' + rowsHtml + '</div>' +
      '<div class="ace-st-tips">' + tipsHtml + '</div>' +
    '</div>' +
    '<div class="ace-st-row">' +
      '<div class="ace-st-card">' +
        '<button type="button" class="ace-st-close" data-ace-st-dismiss aria-label="Dismiss speed tracker">&times;</button>' +
        '<div class="ace-st-msg">' + data.message + '</div>' +
        '<div class="ace-st-meta"><span class="ace-st-pill">' + data.method + '</span><span>' + data.path + '</span><span>&middot; ' + data.memory + '</span></div>' +
        '<div class="ace-st-hint">Click Spark for details</div>' +
      '</div>' +
      data.mascot +
    '</div>';

  var panel = wrap.querySelector('[data-ace-st-panel]');
  var mascotBtn = wrap.querySelector('[data-ace-mascot]');
  var panelClose = wrap.querySelector('[data-ace-st-panel-close]');
  var dismissBtn = wrap.querySelector('[data-ace-st-dismiss]');

  function togglePanel(force) {
    if (!panel) return;
    var open = typeof force === 'boolean' ? force : !panel.classList.contains('is-open');
    panel.classList.toggle('is-open', open);
    panel.setAttribute('aria-hidden', open ? 'false' : 'true');
  }

  if (mascotBtn) {
    mascotBtn.addEventListener('click', function () { togglePanel(); });
  }
  if (panelClose) {
    panelClose.addEventListener('click', function () { togglePanel(false); });
  }
  if (dismissBtn) {
    dismissBtn.addEventListener('click', function () {
      wrap.classList.add('is-hidden');
      setTimeout(function () { host.remove(); }, 220);
    });
  }
  document.addEventListener('keydown', function (e) {
    if (e.key === 'Escape') togglePanel(false);
  });

  root.appendChild(style);
  root.appendChild(wrap);
})();</script>
HTML;
    }
}
