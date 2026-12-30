<?php

namespace Ace\Ui;

use Ace\FrameworkCompiler;

/**
 * CompilerOverlay — Renders an isolated Shadow DOM overlay featuring Spark
 * when the Ace FrameworkCompiler reports diagnostics in development mode.
 */
class CompilerOverlay
{
    /**
     * Decide whether the overlay should be injected into the given HTML body.
     *
     * @param array<string, mixed>|null $report
     */
    public static function shouldInject(string $body, string $env, ?array $report, bool $isApiRequest = false): bool
    {
        if ($isApiRequest || PHP_SAPI === 'cli' || !is_array($report)) {
            return false;
        }

        $env = strtolower(trim($env));
        if (!in_array($env, ['local', 'development', 'dev'], true)) {
            return false;
        }

        if (!self::hasDiagnostics($report)) {
            return false;
        }

        if ($body === '' || (!str_contains(strtolower($body), '</body>') && !str_contains(strtolower($body), '<html'))) {
            return false;
        }

        if (str_contains($body, 'data-ace-compiler-overlay')) {
            return false;
        }

        return true;
    }

    /**
     * Whether a compiler report contains errors, warnings, or issue details.
     *
     * @param array<string, mixed>|null $report
     */
    public static function hasDiagnostics(?array $report): bool
    {
        if ($report === null) {
            return false;
        }

        if ((int) ($report['error_count'] ?? 0) > 0 || (int) ($report['warning_count'] ?? 0) > 0) {
            return true;
        }

        foreach ((array) ($report['issues'] ?? []) as $issue) {
            if (is_array($issue)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Inject the overlay markup before </body>.
     *
     * @param array<string, mixed> $report
     */
    public static function inject(string $body, array $report, bool $startHidden = false, ?string $rootDir = null): string
    {
        $snippet = self::render($report, $startHidden, $rootDir);
        $pos = strripos($body, '</body>');
        if ($pos !== false) {
            return substr($body, 0, $pos) . $snippet . substr($body, $pos);
        }
        return $body . $snippet;
    }

    /**
     * Render the isolated Shadow DOM compiler notification overlay.
     *
     * @param array<string, mixed> $report
     */
    public static function render(array $report, bool $startHidden = false, ?string $rootDir = null): string
    {
        $errorCount = (int) ($report['error_count'] ?? 0);
        $warningCount = (int) ($report['warning_count'] ?? 0);
        $reportIssues = array_values(array_filter((array) ($report['issues'] ?? []), 'is_array'));
        if ($errorCount === 0 && $warningCount === 0 && $reportIssues !== []) {
            foreach ($reportIssues as $issue) {
                if (($issue['severity'] ?? 'error') === 'error') {
                    $errorCount++;
                } else {
                    $warningCount++;
                }
            }
        }
        $checkedAt = (string) ($report['checked_at'] ?? '');
        $mascotHtml = Mascot::render($errorCount > 0 ? 'error' : 'warning', 78, null);
        $baseRoot = rtrim(str_replace('\\', '/', $rootDir ?? (\Ace\Application::$ROOT_DIR ?? '')), '/');
        $accent = $errorCount > 0 ? '#f43f5e' : '#f59e0b';
        $accentSoft = $errorCount > 0 ? 'rgba(244,63,94,.12)' : 'rgba(245,158,11,.12)';
        $accentLight = $errorCount > 0 ? '#fda4af' : '#fcd34d';

        $issues = [];
        foreach ($reportIssues as $issue) {
            $sev = strtolower((string) ($issue['severity'] ?? 'error'));
            $rawFile = str_replace('\\', '/', (string) ($issue['file'] ?? ''));
            $line = (int) ($issue['line'] ?? 0);
            $loc = $rawFile;
            if ($line > 0) {
                $loc .= ':' . $line;
            }
            $vscodeUrl = '';
            if ($baseRoot !== '' && $rawFile !== '') {
                $abs = ltrim($baseRoot . '/' . ltrim($rawFile, '/'), '/');
                $vscodeUrl = 'vscode://file/' . $abs . ($line > 0 ? ':' . $line : '');
            }
            $snippet = [];
            foreach ((array) ($issue['snippet'] ?? []) as $sLine) {
                $snippet[] = [
                    'num' => (int) ($sLine['num'] ?? 0),
                    'code' => htmlspecialchars((string) ($sLine['code'] ?? ''), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'),
                    'focus' => !empty($sLine['focus']),
                ];
            }
            $rawMsg = (string) ($issue['message'] ?? '');
            $rawHint = (string) ($issue['hint'] ?? '');
            $issues[] = [
                'severity' => htmlspecialchars($sev, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'),
                'category' => htmlspecialchars(strtoupper((string) ($issue['category'] ?? 'check')), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'),
                'location' => htmlspecialchars($loc, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'),
                'vscodeUrl' => htmlspecialchars($vscodeUrl, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'),
                'copyText' => htmlspecialchars("[{$sev}] {$loc} — {$rawMsg}" . ($rawHint !== '' ? " | Fix: {$rawHint}" : ''), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'),
                'message' => htmlspecialchars($rawMsg, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'),
                'hint' => htmlspecialchars($rawHint, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'),
                'snippet' => $snippet,
            ];
        }

        if ($issues === [] && ($errorCount > 0 || $warningCount > 0)) {
            $count = $errorCount + $warningCount;
            $issues[] = [
                'severity' => $errorCount > 0 ? 'error' : 'warning',
                'category' => 'report',
                'location' => 'No source location available',
                'vscodeUrl' => '',
                'copyText' => 'Compiler report has no diagnostic details. Run php ace compile --fresh to regenerate the report.',
                'message' => 'The compiler report lists ' . self::formatIssueCount($count, 'diagnostic') . ', but does not contain issue details.',
                'hint' => 'Run php ace compile --fresh to regenerate the report with current source locations and messages.',
                'snippet' => [],
            ];
        }

        if ($errorCount > 0 && $warningCount > 0) {
            $title = 'Spark found ' . self::formatIssueCount($errorCount, 'compile error')
                . ' and ' . self::formatIssueCount($warningCount, 'compiler warning');
            $subtitle = 'Fix the errors first, review the warnings below, then run php ace compile to verify.';
        } elseif ($errorCount > 0) {
            $title = 'Spark caught ' . self::formatIssueCount($errorCount, 'compile error');
            $subtitle = 'Review the error details below, fix them, then run php ace compile to verify.';
        } else {
            $title = 'Spark found ' . self::formatIssueCount($warningCount, 'compiler warning');
            $subtitle = $warningCount === 1
                ? 'This warning will not stop compilation, but may point to a bug or cleanup opportunity. Review the details below.'
                : 'These warnings will not stop compilation, but may point to bugs or cleanup opportunities. Review the details below.';
        }

        $payload = json_encode([
            'mascot' => $mascotHtml,
            'title' => htmlspecialchars($title, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'),
            'subtitle' => htmlspecialchars($subtitle, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'),
            'checkedAt' => htmlspecialchars($checkedAt, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'),
            'startHidden' => $startHidden,
            'hasErrors' => $errorCount > 0,
            'accent' => $accent,
            'accentSoft' => $accentSoft,
            'accentLight' => $accentLight,
            'issues' => $issues,
        ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_HEX_TAG | JSON_HEX_AMP);

        return <<<HTML
<div data-ace-compiler-overlay style="all:initial;position:fixed;inset:0;z-index:2147483646;pointer-events:none;"></div>
<script data-ace-compiler-overlay-script>(function(){
  var host = document.querySelector('[data-ace-compiler-overlay]');
  if (!host || !host.attachShadow || host.shadowRoot) return;
  var data = {$payload};
  var root = host.attachShadow({ mode: 'open' });

  var style = document.createElement('style');
  style.textContent = [
    ':host { all: initial; font-family: ui-sans-serif, system-ui, -apple-system, Segoe UI, Roboto, sans-serif; }',
    '.ace-co-backdrop { pointer-events: auto; position: fixed; inset: 0; background: rgba(2,6,23,.72); backdrop-filter: blur(6px); display: flex; align-items: center; justify-content: center; padding: 20px; }',
    '.ace-co-backdrop.is-hidden { display: none; }',
    '.ace-co-dialog { width: min(760px, 100%); max-height: 82vh; background: #0f172a; color: #f8fafc; border: 1px solid ' + data.accent + '73; border-radius: 18px; box-shadow: 0 28px 80px rgba(0,0,0,.6); display: flex; flex-direction: column; overflow: hidden; }',
    '.ace-co-head { display: flex; align-items: center; gap: 14px; padding: 16px 20px; background: ' + data.accentSoft + '; border-bottom: 1px solid ' + data.accent + '40; }',
    '.ace-co-title { margin: 0; font-size: 18px; font-weight: 800; color: ' + data.accentLight + '; }',
    '.ace-co-sub { margin: 3px 0 0; font-size: 12.5px; color: #cbd5e1; }',
    '.ace-co-close { margin-left: auto; border: 0; background: rgba(148,163,184,.16); color: #f8fafc; border-radius: 9px; padding: 6px 10px; font-size: 12px; font-weight: 600; cursor: pointer; }',
    '.ace-co-close:hover { background: ' + data.accentSoft + '; }',
    '.ace-co-body { padding: 14px 20px; overflow: auto; display: flex; flex-direction: column; gap: 10px; }',
    '.ace-co-item { background: #0b1220; border: 1px solid rgba(148,163,184,.18); border-left: 3px solid ' + data.accent + '; border-radius: 10px; padding: 10px 12px; }',
    '.ace-co-item.is-warning { border-left-color: #f59e0b; }',
    '.ace-co-meta { display: flex; align-items: center; gap: 8px; flex-wrap: wrap; margin-bottom: 4px; font-size: 11px; }',
    '.ace-co-badge { padding: 1px 7px; border-radius: 999px; font-weight: 700; font-size: 10px; text-transform: uppercase; background: ' + data.accentSoft + '; color: ' + data.accentLight + '; }',
    '.ace-co-item.is-warning .ace-co-badge { background: rgba(245,158,11,.2); color: #fcd34d; }',
    '.ace-co-cat { color: #94a3b8; font-weight: 600; }',
    '.ace-co-loc { font-family: ui-monospace, SFMono-Regular, Menlo, Consolas, monospace; color: #e2e8f0; }',
    '.ace-co-msg { font-size: 13px; color: #f8fafc; line-height: 1.45; }',
    '.ace-co-code { margin-top: 8px; background: #020617; border: 1px solid rgba(148,163,184,.18); border-radius: 8px; padding: 6px 0; font-family: ui-monospace, SFMono-Regular, Menlo, Consolas, monospace; font-size: 11.5px; overflow-x: auto; }',
    '.ace-co-line { display: flex; gap: 10px; padding: 1px 10px; white-space: pre; color: #94a3b8; }',
    '.ace-co-line.is-focus { background: ' + data.accentSoft + '; color: #fff1f2; border-left: 2px solid ' + data.accent + '; padding-left: 8px; }',
    '.ace-co-item.is-warning .ace-co-line.is-focus { background: rgba(245,158,11,.18); color: #fef3c7; border-left-color: #f59e0b; }',
    '.ace-co-num { min-width: 28px; text-align: right; color: #64748b; user-select: none; }',
    '.ace-co-hint { margin-top: 7px; font-size: 11.5px; color: #38bdf8; }',
    '.ace-co-item-actions { margin-left: auto; display: inline-flex; gap: 6px; }',
    '.ace-co-btn { border: 1px solid rgba(148,163,184,.25); background: transparent; color: #cbd5e1; border-radius: 6px; padding: 2px 7px; font-size: 10.5px; font-weight: 600; text-decoration: none; cursor: pointer; }',
    '.ace-co-btn:hover { border-color: #38bdf8; color: #38bdf8; }',
    '.ace-co-foot { padding: 10px 20px; border-top: 1px solid rgba(148,163,184,.15); font-size: 11px; color: #94a3b8; display: flex; justify-content: space-between; }',
    '.ace-mascot-stage { width: 78px; height: 82px; flex: 0 0 auto; }',
    '.ace-mascot { all: unset; display: block; width: 78px; height: 82px; }',
    '.ace-mascot-svg { width: 78px; height: 82px; color: ' + data.accent + '; }',
    '.am-grad-a { stop-color: #334155; }',
    '.am-grad-b { stop-color: ' + data.accent + '; }',
    '.am-shadow { fill: rgba(2,6,23,.4); }',
    '.am-ear { fill: #1e293b; stroke: ' + data.accent + '; stroke-width: 2; }',
    '.am-body-highlight { fill: rgba(255,255,255,.16); }',
    '.am-body-outline { fill: none; stroke: rgba(255,255,255,.22); stroke-width: 2; }',
    '.am-screen-outline { fill: none; stroke: ' + data.accent + '66; stroke-width: 1.5; }',
    '.am-antenna-core { fill: #fff; }',
    '.am-eye-white { fill: #f8fafc; }',
    '.am-eyelid { fill: #0f172a; opacity: 0; }',
    '.am-cheek { fill: ' + data.accent + '; opacity: .28; }',
    '.am-brows, .am-mouth, .am-lock-panel, .am-zzz { display: none; fill: none; stroke: #f8fafc; stroke-width: 3; stroke-linecap: round; }',
    '.am-mouth-frown, .am-brows-sad { display: ' + (data.hasErrors ? 'block' : 'none') + '; }',
    '.am-mouth-flat, .am-brows-worried { display: ' + (data.hasErrors ? 'none' : 'block') + '; }',
    '.am-bolt path { fill: ' + data.accent + '; }',
    '.am-sparks path, .am-sparks circle { stroke: ' + data.accent + '; fill: ' + data.accent + '; stroke-width: 2.5; opacity: .75; }'
  ].join('\\n');

  var itemsHtml = (data.issues || []).map(function (it, idx) {
    var cls = it.severity === 'warning' ? 'ace-co-item is-warning' : 'ace-co-item';
    var codeHtml = '';
    if (it.snippet && it.snippet.length) {
      codeHtml = '<div class="ace-co-code">' + it.snippet.map(function (s) {
        return '<div class="ace-co-line' + (s.focus ? ' is-focus' : '') + '"><span class="ace-co-num">' + s.num + '</span><span>' + (s.code || ' ') + '</span></div>';
      }).join('') + '</div>';
    }
    var hintHtml = it.hint ? '<div class="ace-co-hint">Fix: ' + it.hint + '</div>' : '';
    var vscodeLink = it.vscodeUrl ? '<a class="ace-co-btn" href="' + it.vscodeUrl + '">Open in VS Code</a>' : '';
    var copyBtn = '<button type="button" class="ace-co-btn" data-ace-co-copy="' + idx + '">Copy</button>';
    return '<div class="' + cls + '">' +
      '<div class="ace-co-meta">' +
        '<span class="ace-co-badge">' + it.severity + '</span>' +
        '<span class="ace-co-cat">' + it.category + '</span>' +
        '<span class="ace-co-loc">' + it.location + '</span>' +
        '<span class="ace-co-item-actions">' + vscodeLink + copyBtn + '</span>' +
      '</div>' +
      '<div class="ace-co-msg">' + it.message + '</div>' +
      codeHtml +
      hintHtml +
    '</div>';
  }).join('');

  var backdrop = document.createElement('div');
  backdrop.className = 'ace-co-backdrop' + (data.startHidden ? ' is-hidden' : '');
  backdrop.setAttribute('role', 'dialog');
  backdrop.setAttribute('aria-modal', 'true');
  backdrop.innerHTML =
    '<div class="ace-co-dialog' + (data.hasErrors ? ' has-errors' : ' has-warnings') + '">' +
      '<div class="ace-co-head">' +
        data.mascot +
        '<div><h2 class="ace-co-title">' + data.title + '</h2><p class="ace-co-sub">' + data.subtitle + '</p></div>' +
        '<button type="button" class="ace-co-close" data-ace-co-close>Dismiss (ESC)</button>' +
      '</div>' +
      '<div class="ace-co-body">' + itemsHtml + '</div>' +
      '<div class="ace-co-foot"><span>Ace Framework Compiler</span><span>' + data.checkedAt + '</span></div>' +
    '</div>';

  function open() { backdrop.classList.remove('is-hidden'); }
  function close() { backdrop.classList.add('is-hidden'); }
  backdrop.querySelector('[data-ace-co-close]').addEventListener('click', close);
  backdrop.querySelectorAll('[data-ace-co-copy]').forEach(function (btn) {
    btn.addEventListener('click', function () {
      var idx = parseInt(btn.getAttribute('data-ace-co-copy'), 10);
      var txt = (data.issues[idx] && data.issues[idx].copyText) || '';
      if (navigator.clipboard && txt) {
        navigator.clipboard.writeText(txt).then(function () {
          btn.textContent = 'Copied!';
          setTimeout(function () { btn.textContent = 'Copy'; }, 1200);
        });
      }
    });
  });
  window.addEventListener('ace:open-compiler-overlay', open);
  document.addEventListener('keydown', function (e) { if (e.key === 'Escape') close(); });

  // Pointer eye tracking for Spark inside the overlay
  var mascotBtn = backdrop.querySelector('[data-ace-mascot]');
  document.addEventListener('pointermove', function (e) {
    if (!mascotBtn || backdrop.classList.contains('is-hidden')) return;
    var rect = mascotBtn.getBoundingClientRect();
    var dx = Math.max(-1, Math.min(1, (e.clientX - (rect.left + rect.width / 2)) / 240));
    var dy = Math.max(-1, Math.min(1, (e.clientY - (rect.top + rect.height / 2)) / 240));
    mascotBtn.style.setProperty('--mx', dx.toFixed(2));
    mascotBtn.style.setProperty('--my', dy.toFixed(2));
  }, { passive: true });

  root.appendChild(style);
  root.appendChild(backdrop);
})();</script>
HTML;
    }

    private static function formatIssueCount(int $count, string $label): string
    {
        return $count . ' ' . $label . ($count === 1 ? '' : 's');
    }

    /**
     * Convenience helper to load the latest compiler report.
     */
    public static function fromReport(?string $rootDir = null): ?array
    {
        return FrameworkCompiler::loadReport($rootDir);
    }
}
