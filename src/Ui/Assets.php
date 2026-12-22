<?php

namespace Ace\Ui;

/**
 * Assets — Self-contained CSS and JS for Ace error pages and debug dumps.
 *
 * Everything is scoped under `.ace-ui` so inline dump() output never leaks
 * styles into host application pages.
 */
class Assets
{
    public static function errorStyles(): string
    {
        return '<style>' . self::baseCss() . self::mascotCss() . self::errorCss() . '</style>';
    }

    public static function debugStyles(): string
    {
        return '<style>' . self::baseCss() . self::mascotCss() . self::debugCss() . '</style>';
    }

    public static function scripts(): string
    {
        return '<script>' . self::js() . '</script>';
    }

    protected static function baseCss(): string
    {
        return <<<'CSS'
.ace-ui {
    --ace-bg: #060a14;
    --ace-bg-2: #0b1220;
    --ace-panel: rgba(15, 23, 42, 0.72);
    --ace-panel-solid: #0d1628;
    --ace-panel-2: #111c31;
    --ace-border: rgba(148, 163, 184, 0.16);
    --ace-border-strong: rgba(148, 163, 184, 0.3);
    --ace-text: #e8eef8;
    --ace-muted: #94a3b8;
    --ace-faint: #64748b;
    --ace-accent: #818cf8;
    --ace-accent-2: #38bdf8;
    --ace-accent-rgb: 129, 140, 248;
    --ace-sans: "Plus Jakarta Sans", ui-sans-serif, system-ui, -apple-system, "Segoe UI", Roboto, "Helvetica Neue", Arial, sans-serif;
    --ace-mono: "JetBrains Mono", ui-monospace, SFMono-Regular, Menlo, Monaco, Consolas, "Liberation Mono", "Courier New", monospace;
    color: var(--ace-text);
    font-family: var(--ace-sans);
    font-size: 16px;
    line-height: 1.5;
    -webkit-font-smoothing: antialiased;
    -moz-osx-font-smoothing: grayscale;
    text-rendering: optimizeLegibility;
}
.ace-ui *, .ace-ui *::before, .ace-ui *::after { box-sizing: border-box; }
.ace-ui[data-accent="emerald"] { --ace-accent: #34d399; --ace-accent-2: #2dd4bf; --ace-accent-rgb: 52, 211, 153; }
.ace-ui[data-accent="rose"] { --ace-accent: #fb7185; --ace-accent-2: #fb923c; --ace-accent-rgb: 251, 113, 133; }
.ace-ui[data-accent="amber"] { --ace-accent: #fbbf24; --ace-accent-2: #f59e0b; --ace-accent-rgb: 251, 191, 36; }
.ace-ui[data-accent="violet"] { --ace-accent: #818cf8; --ace-accent-2: #38bdf8; --ace-accent-rgb: 129, 140, 248; }

body.ace-ui {
    margin: 0;
    min-height: 100vh;
    background: var(--ace-bg);
    color: var(--ace-text);
}
.ace-ui a { color: inherit; }
.ace-ui button, .ace-ui input { font: inherit; }

.ace-backdrop { position: fixed; inset: 0; z-index: 0; overflow: hidden; pointer-events: none; }
.ace-backdrop::before {
    content: "";
    position: absolute;
    inset: 0;
    background-image:
        linear-gradient(rgba(148, 163, 184, 0.055) 1px, transparent 1px),
        linear-gradient(90deg, rgba(148, 163, 184, 0.055) 1px, transparent 1px);
    background-size: 56px 56px;
    -webkit-mask-image: radial-gradient(ellipse 80% 70% at 50% 30%, #000 20%, transparent 78%);
    mask-image: radial-gradient(ellipse 80% 70% at 50% 30%, #000 20%, transparent 78%);
}
.ace-backdrop .ace-blob { position: absolute; border-radius: 50%; filter: blur(90px); opacity: 0.32; }
.ace-backdrop .ace-blob:nth-child(1) { width: 520px; height: 520px; top: -180px; left: -140px; background: rgba(var(--ace-accent-rgb), 0.55); animation: aceDrift 18s ease-in-out infinite alternate; }
.ace-backdrop .ace-blob:nth-child(2) { width: 460px; height: 460px; bottom: -200px; right: -120px; background: rgba(56, 189, 248, 0.28); animation: aceDrift 22s ease-in-out infinite alternate-reverse; }
.ace-backdrop .ace-blob:nth-child(3) { width: 300px; height: 300px; top: 38%; left: 58%; background: rgba(var(--ace-accent-rgb), 0.22); animation: aceDrift 26s ease-in-out infinite alternate; }

@keyframes aceDrift {
    from { transform: translate3d(0, 0, 0) scale(1); }
    to { transform: translate3d(40px, -30px, 0) scale(1.08); }
}
@keyframes aceRise {
    from { opacity: 0; transform: translateY(16px) scale(0.985); }
    to { opacity: 1; transform: translateY(0) scale(1); }
}
CSS;
    }

    protected static function mascotCss(): string
    {
        return <<<'CSS'
.ace-mascot-stage { display: inline-flex; align-items: center; justify-content: center; gap: 6px; max-width: 100%; }
.ace-mascot {
    position: relative;
    display: block;
    width: var(--mascot-size, 140px);
    height: calc(var(--mascot-size, 140px) * 1.0556);
    padding: 0;
    margin: 0;
    border: 0;
    background: none;
    cursor: pointer;
    color: #a5b4fc;
    -webkit-tap-highlight-color: transparent;
    animation: aceMascotFloat 5.4s ease-in-out infinite;
}
.ace-mascot:focus-visible { outline: 2px solid var(--ace-accent); outline-offset: 6px; border-radius: 26px; }
.ace-mascot-svg { display: block; width: 100%; height: 100%; overflow: visible; }
.ace-mascot-aura {
    position: absolute;
    inset: 8% 2% 2%;
    z-index: -1;
    border-radius: 50%;
    background: radial-gradient(circle at 50% 46%, rgba(var(--ace-mascot-glow, 129, 140, 248), 0.5), transparent 68%);
    filter: blur(20px);
    opacity: 0.65;
    pointer-events: none;
    transition: opacity 0.3s ease;
}
.ace-mascot:hover .ace-mascot-aura { opacity: 1; }

.ace-mascot[data-mood="neutral"], .ace-mascot[data-mood="happy"], .ace-mascot[data-mood="curious"] {
    --ace-mascot-a: #6366f1; --ace-mascot-b: #22d3ee; --ace-mascot-glow: 99, 102, 241; color: #a5b4fc;
}
.ace-mascot[data-mood="debug"] { --ace-mascot-a: #818cf8; --ace-mascot-b: #38bdf8; --ace-mascot-glow: 129, 140, 248; color: #a5b4fc; }
.ace-mascot[data-mood="sad"] { --ace-mascot-a: #34d399; --ace-mascot-b: #2dd4bf; --ace-mascot-glow: 52, 211, 153; color: #6ee7b7; }
.ace-mascot[data-mood="error"] { --ace-mascot-a: #fb7185; --ace-mascot-b: #fb923c; --ace-mascot-glow: 251, 113, 133; color: #fda4af; }
.ace-mascot[data-mood="locked"] { --ace-mascot-a: #fbbf24; --ace-mascot-b: #f59e0b; --ace-mascot-glow: 251, 191, 36; color: #fcd34d; }
.ace-mascot[data-mood="sleep"] { --ace-mascot-a: #64748b; --ace-mascot-b: #f59e0b; --ace-mascot-glow: 245, 158, 11; color: #94a3b8; }

.ace-mascot .am-grad-a { stop-color: var(--ace-mascot-a, #6366f1); }
.ace-mascot .am-grad-b { stop-color: var(--ace-mascot-b, #22d3ee); }
.ace-mascot .am-shadow { fill: rgba(0, 0, 0, 0.35); filter: blur(3px); }
.ace-mascot .am-antenna {
    transform-box: fill-box;
    transform-origin: 50% 100%;
    transform: rotate(calc(var(--mx, 0) * 9deg));
    transition: transform 0.2s ease-out;
    color: #cbd5e1;
}
.ace-mascot .am-antenna-core { fill: #fef9c3; }
.ace-mascot .am-body-group {
    transform-box: fill-box;
    transform-origin: 50% 82%;
    transform: translate(calc(var(--mx, 0) * 2.5px), calc(var(--my, 0) * 2px)) rotate(calc(var(--mx, 0) * 4.5deg));
    transition: transform 0.2s cubic-bezier(0.2, 0.8, 0.2, 1);
}
.ace-mascot .am-ear { fill: #1e293b; stroke: rgba(255, 255, 255, 0.14); stroke-width: 1.5; }
.ace-mascot .am-body-outline { fill: none; stroke: rgba(255, 255, 255, 0.18); stroke-width: 2; }
.ace-mascot .am-body-highlight { fill: rgba(255, 255, 255, 0.22); }
.ace-mascot .am-screen-outline { fill: none; stroke: rgba(255, 255, 255, 0.1); stroke-width: 2; }
.ace-mascot .am-eye-white { fill: #f8fafc; }
.ace-mascot .am-pupil {
    transform-box: fill-box;
    transform-origin: center;
    transform: translate(calc(var(--mx, 0) * 4.5px), calc(var(--my, 0) * 3px));
    transition: transform 0.12s linear;
}
.ace-mascot .am-eyelid {
    fill: #0a1020;
    transform-box: fill-box;
    transform-origin: top center;
    transform: scaleY(0);
    transition: transform 0.1s ease;
}
.ace-mascot.is-blinking .am-eyelid { transform: scaleY(1); }
.ace-mascot[data-mood="sad"] .am-eyelid { transform: scaleY(0.3); }
.ace-mascot[data-mood="locked"] .am-eyelid { transform: scaleY(0.52); }
.ace-mascot[data-mood="sleep"] .am-eyelid { transform: scaleY(1); }
.ace-mascot[data-mood="error"] .am-eye-white { animation: aceEyeWide 1.8s ease-in-out infinite; }
.ace-mascot .am-cheek { fill: rgba(255, 255, 255, 0.16); }
.ace-mascot .am-bolt { transition: opacity 0.2s ease; }
.ace-mascot .am-bolt path { fill: #fef08a; filter: drop-shadow(0 0 6px rgba(254, 240, 138, 0.45)); }
.ace-mascot[data-mood="locked"] .am-bolt { opacity: 0; }
.ace-mascot .am-lock-panel { opacity: 0; transition: opacity 0.2s ease; }
.ace-mascot .am-lock-panel rect, .ace-mascot .am-lock-panel path { fill: none; stroke: var(--ace-mascot-b, #22d3ee); stroke-width: 3; stroke-linecap: round; }
.ace-mascot .am-lock-panel circle { fill: #fef08a; }
.ace-mascot[data-mood="locked"] .am-lock-panel { opacity: 1; }
.ace-mascot .am-brows { opacity: 0; transition: opacity 0.2s ease; }
.ace-mascot .am-brows path { fill: none; stroke: #e2e8f0; stroke-width: 3.5; stroke-linecap: round; }
.ace-mascot[data-mood="sad"] .am-brows-sad,
.ace-mascot[data-mood="error"] .am-brows-worried { opacity: 0.9; }
.ace-mascot .am-mouth { opacity: 0; transition: opacity 0.2s ease; fill: none; stroke: #f8fafc; stroke-width: 3.5; stroke-linecap: round; }
.ace-mascot .am-mouth-o { fill: #f8fafc; stroke: none; }
.ace-mascot[data-mood="neutral"] .am-mouth-smile,
.ace-mascot[data-mood="happy"] .am-mouth-smile,
.ace-mascot[data-mood="curious"] .am-mouth-smile,
.ace-mascot[data-mood="debug"] .am-mouth-smile { opacity: 1; }
.ace-mascot[data-mood="sad"] .am-mouth-frown { opacity: 1; }
.ace-mascot[data-mood="error"] .am-mouth-o { opacity: 1; }
.ace-mascot[data-mood="locked"] .am-mouth-flat { opacity: 1; }
.ace-mascot[data-mood="sleep"] .am-mouth-o { opacity: 1; transform-box: fill-box; transform-origin: center; transform: scale(0.72); }
.ace-mascot .am-sparks { opacity: 0; transition: opacity 0.25s ease; }
.ace-mascot .am-sparks path { stroke: var(--ace-mascot-b, #22d3ee); stroke-width: 3; stroke-linecap: round; fill: none; }
.ace-mascot .am-sparks circle { fill: var(--ace-mascot-b, #22d3ee); }
.ace-mascot[data-mood="error"] .am-sparks { opacity: 1; animation: aceErrorSpark 1.3s ease-in-out infinite; }
.ace-mascot .am-zzz { opacity: 0; transition: opacity 0.25s ease; }
.ace-mascot .am-zzz text { fill: var(--ace-mascot-b, #f59e0b); font-family: var(--ace-mono); font-weight: 700; font-size: 15px; }
.ace-mascot .am-zzz text:nth-child(2) { font-size: 13px; opacity: 0.8; }
.ace-mascot .am-zzz text:nth-child(3) { font-size: 17px; opacity: 0.9; }
.ace-mascot[data-mood="sleep"] .am-zzz { opacity: 1; animation: aceZzz 3.2s ease-in-out infinite; }
.ace-mascot[data-mood="error"] { animation: aceMascotFloat 5.4s ease-in-out infinite, aceMascotShake 6.5s ease-in-out infinite; }
.ace-mascot[data-mood="sleep"] { animation-duration: 7.5s; }
.ace-mascot.is-booped .ace-mascot-svg { animation: aceMascotBoop 0.55s cubic-bezier(0.3, 1.5, 0.4, 1); }
.ace-mascot.is-idle { animation-duration: 7s; }

.ace-mascot-bubble {
    position: relative;
    max-width: 240px;
    padding: 9px 13px;
    border-radius: 14px 14px 14px 4px;
    background: #101b31;
    border: 1px solid var(--ace-border-strong);
    color: #dbeafe;
    font-family: var(--ace-sans);
    font-size: 0.78rem;
    line-height: 1.45;
    font-weight: 500;
    box-shadow: 0 14px 34px -14px rgba(0, 0, 0, 0.7);
    animation: aceBubbleIn 0.5s 0.25s cubic-bezier(0.2, 0.8, 0.2, 1) both;
}
.ace-mascot-bubble::before {
    content: "";
    position: absolute;
    left: -6px;
    bottom: 13px;
    width: 11px;
    height: 11px;
    background: #101b31;
    border-left: 1px solid var(--ace-border-strong);
    border-bottom: 1px solid var(--ace-border-strong);
    transform: rotate(45deg);
    border-radius: 0 0 0 3px;
}
.ace-mascot-stage.is-talking .ace-mascot-bubble { animation: aceBubblePop 0.45s ease; }

@keyframes aceMascotFloat {
    0%, 100% { transform: translateY(0); }
    50% { transform: translateY(-6px); }
}
@keyframes aceMascotShake {
    0%, 90%, 100% { translate: 0 0; }
    92% { translate: -2px 1px; }
    94% { translate: 2px -1px; }
    96% { translate: -1.5px 0; }
    98% { translate: 1.5px 1px; }
}
@keyframes aceMascotBoop {
    0% { transform: scale(1); }
    35% { transform: scale(1.12, 0.9) translateY(4px); }
    70% { transform: scale(0.96, 1.06) translateY(-4px); }
    100% { transform: scale(1); }
}
@keyframes aceEyeWide {
    0%, 100% { transform: scale(1); }
    50% { transform: scale(1.06); }
}
@keyframes aceErrorSpark {
    0%, 100% { opacity: 0.25; }
    50% { opacity: 1; }
}
@keyframes aceZzz {
    0%, 100% { transform: translateY(2px); opacity: 0.35; }
    50% { transform: translateY(-3px); opacity: 1; }
}
@keyframes aceBubbleIn {
    from { opacity: 0; transform: translateY(6px) scale(0.94); }
    to { opacity: 1; transform: translateY(0) scale(1); }
}
@keyframes aceBubblePop {
    0% { transform: scale(1); }
    40% { transform: scale(1.06); }
    100% { transform: scale(1); }
}
CSS;
    }

    protected static function errorCss(): string
    {
        return <<<'CSS'
body.ace-error-page {
    background:
        radial-gradient(1100px 750px at 50% -12%, rgba(var(--ace-accent-rgb), 0.16), transparent 62%),
        linear-gradient(160deg, #050912 0%, #0a1122 55%, #070b16 100%);
    overflow-x: hidden;
}
.ace-error-shell {
    position: relative;
    z-index: 1;
    width: 100%;
    min-width: 0;
    min-height: 100vh;
    display: grid;
    place-items: center;
    padding: clamp(1.25rem, 4vw, 3rem);
    overflow-x: hidden;
}
.ace-error-card {
    position: relative;
    width: min(660px, 100%);
    max-width: 100%;
    min-width: 0;
    padding: clamp(1.75rem, 4vw, 3rem);
    border-radius: 28px;
    background: linear-gradient(180deg, rgba(20, 31, 54, 0.88), rgba(10, 16, 30, 0.92));
    border: 1px solid var(--ace-border);
    box-shadow: 0 30px 80px -22px rgba(0, 0, 0, 0.75), inset 0 1px 0 rgba(255, 255, 255, 0.05);
    backdrop-filter: blur(18px);
    -webkit-backdrop-filter: blur(18px);
    text-align: center;
    animation: aceRise 0.55s cubic-bezier(0.2, 0.8, 0.2, 1) both;
}
.ace-error-card::before {
    content: "";
    position: absolute;
    inset: 0;
    border-radius: inherit;
    padding: 1px;
    background: linear-gradient(140deg, rgba(var(--ace-accent-rgb), 0.6), transparent 34%, transparent 66%, rgba(var(--ace-accent-rgb), 0.22));
    -webkit-mask: linear-gradient(#000 0 0) content-box, linear-gradient(#000 0 0);
    -webkit-mask-composite: xor;
    mask: linear-gradient(#000 0 0) content-box, linear-gradient(#000 0 0);
    mask-composite: exclude;
    pointer-events: none;
}
.ace-error-card-wide { width: min(860px, 100%); max-width: 100%; }
.ace-error-top { display: flex; justify-content: center; margin-bottom: 0.75rem; }
.ace-kicker {
    display: inline-flex;
    align-items: center;
    gap: 8px;
    padding: 6px 12px;
    border-radius: 999px;
    background: rgba(var(--ace-accent-rgb), 0.12);
    border: 1px solid rgba(var(--ace-accent-rgb), 0.28);
    color: var(--ace-accent);
    font-size: 0.68rem;
    font-weight: 800;
    letter-spacing: 0.14em;
    text-transform: uppercase;
}
.ace-kicker::before { content: ""; width: 6px; height: 6px; border-radius: 50%; background: var(--ace-accent); box-shadow: 0 0 10px var(--ace-accent); }
.ace-error-code {
    margin-top: 0.9rem;
    font-family: var(--ace-mono);
    font-size: clamp(3.8rem, 12vw, 6.2rem);
    font-weight: 800;
    line-height: 0.95;
    letter-spacing: -0.06em;
    background: linear-gradient(180deg, #ffffff 8%, var(--ace-accent) 120%);
    -webkit-background-clip: text;
    background-clip: text;
    -webkit-text-fill-color: transparent;
    color: transparent;
}
.ace-error-card h1 { margin: 0.6rem 0 0.65rem; font-size: clamp(1.35rem, 3.6vw, 1.9rem); font-weight: 800; letter-spacing: -0.02em; line-height: 1.2; }
.ace-error-lede { margin: 0 auto 1.75rem; max-width: 54ch; color: var(--ace-muted); font-size: 0.96rem; line-height: 1.65; }
.ace-error-lede code { font-family: var(--ace-mono); font-size: 0.84em; padding: 2px 6px; border-radius: 6px; background: rgba(148, 163, 184, 0.1); border: 1px solid var(--ace-border); color: #cbd5e1; }
.ace-error-actions { display: flex; gap: 0.75rem; justify-content: center; flex-wrap: wrap; }
.ace-btn {
    display: inline-flex;
    align-items: center;
    justify-content: center;
    gap: 8px;
    min-height: 44px;
    padding: 0 20px;
    border-radius: 12px;
    border: 1px solid transparent;
    font-family: inherit;
    font-size: 0.9rem;
    font-weight: 700;
    text-decoration: none;
    cursor: pointer;
    transition: transform 0.16s ease, box-shadow 0.16s ease, background 0.16s ease, border-color 0.16s ease;
}
.ace-btn:focus-visible { outline: 2px solid var(--ace-accent); outline-offset: 2px; }
.ace-btn:active { transform: translateY(0) scale(0.98); }
.ace-btn-primary {
    color: #07101f;
    background: linear-gradient(135deg, var(--ace-accent), var(--ace-accent-2));
    box-shadow: 0 12px 28px -10px rgba(var(--ace-accent-rgb), 0.75);
}
.ace-btn-primary:hover { transform: translateY(-2px); box-shadow: 0 16px 34px -10px rgba(var(--ace-accent-rgb), 0.85); }
.ace-btn-ghost { color: var(--ace-text); background: rgba(148, 163, 184, 0.07); border-color: var(--ace-border); }
.ace-btn-ghost:hover { background: rgba(148, 163, 184, 0.13); border-color: var(--ace-border-strong); transform: translateY(-2px); }
.ace-error-meta {
    margin-top: 1.5rem;
    padding-top: 1rem;
    border-top: 1px solid var(--ace-border);
    display: flex;
    gap: 10px;
    flex-wrap: wrap;
    justify-content: center;
    align-items: center;
    color: var(--ace-faint);
    font-size: 0.74rem;
}
.ace-error-meta code { font-family: var(--ace-mono); font-size: 0.72rem; padding: 3px 8px; border-radius: 6px; background: rgba(148, 163, 184, 0.08); border: 1px solid var(--ace-border); color: #cbd5e1; }

.ace-info-panel { margin-top: 1.25rem; max-width: 100%; min-width: 0; text-align: left; border-radius: 16px; border: 1px solid var(--ace-border); background: rgba(8, 13, 25, 0.66); overflow: hidden; }
.ace-info-panel summary {
    list-style: none;
    cursor: pointer;
    padding: 12px 16px;
    display: flex;
    align-items: center;
    gap: 9px;
    font-size: 0.8rem;
    font-weight: 700;
    color: var(--ace-text);
    user-select: none;
}
.ace-info-panel summary::-webkit-details-marker { display: none; }
.ace-info-panel summary::after { content: "▾"; margin-left: auto; color: var(--ace-faint); transition: transform 0.2s ease; }
.ace-info-panel[open] summary::after { transform: rotate(180deg); }
.ace-info-body { padding: 0 16px 16px; min-width: 0; color: var(--ace-muted); font-size: 0.84rem; overflow-wrap: anywhere; }
.ace-hint { display: flex; gap: 10px; padding: 11px 13px; border-radius: 12px; background: rgba(251, 191, 36, 0.06); border: 1px solid rgba(251, 191, 36, 0.18); margin-top: 10px; }
.ace-hint-title { color: #fcd34d; font-weight: 700; font-size: 0.8rem; }
.ace-hint-text { color: #cbd5e1; font-size: 0.78rem; line-height: 1.55; margin-top: 2px; }
.ace-kv { display: grid; grid-template-columns: 110px minmax(0, 1fr); gap: 8px 12px; margin: 10px 0 0; font-size: 0.8rem; }
.ace-kv dt { color: var(--ace-faint); font-weight: 600; }
.ace-kv dd { margin: 0; color: #dbe3ef; font-family: var(--ace-mono); font-size: 0.76rem; overflow-wrap: anywhere; }
.ace-trace-toolbar { display: flex; align-items: center; justify-content: space-between; gap: 8px; flex-wrap: wrap; margin-top: 14px; }
.ace-trace-title { font-size: 0.76rem; font-weight: 700; color: #cbd5e1; }
.ace-trace {
    margin: 8px 0 0;
    padding: 13px;
    border-radius: 12px;
    background: #050a14;
    border: 1px solid var(--ace-border);
    color: #cbd5e1;
    font-family: var(--ace-mono);
    font-size: 0.72rem;
    line-height: 1.65;
    max-width: 100%;
    max-height: 320px;
    overflow: auto;
    white-space: pre;
    tab-size: 4;
}
.ace-chip-btn {
    display: inline-flex;
    align-items: center;
    gap: 6px;
    padding: 5px 10px;
    border-radius: 8px;
    border: 1px solid var(--ace-border);
    background: rgba(148, 163, 184, 0.07);
    color: #cbd5e1;
    font-family: var(--ace-sans);
    font-size: 0.68rem;
    font-weight: 700;
    cursor: pointer;
    transition: background 0.15s ease, border-color 0.15s ease, color 0.15s ease;
}
.ace-chip-btn:hover { background: rgba(148, 163, 184, 0.14); border-color: var(--ace-border-strong); color: #fff; }
.ace-chip-btn.is-copied { color: #6ee7b7; border-color: rgba(52, 211, 153, 0.35); background: rgba(52, 211, 153, 0.1); }

@media (max-width: 640px) {
    .ace-error-card { padding: 1.6rem 1.15rem; border-radius: 22px; }
    .ace-mascot-stage { flex-direction: column; gap: 8px; }
    .ace-mascot-bubble { max-width: 100%; text-align: center; border-radius: 12px; }
    .ace-mascot-bubble::before { left: 50%; top: -6px; bottom: auto; transform: translateX(-50%) rotate(135deg); }
    .ace-kv { grid-template-columns: 1fr; gap: 2px 0; }
    .ace-kv dt { margin-top: 6px; }
    .ace-error-actions .ace-btn { flex: 1 1 100%; }
}
CSS;
    }

    protected static function debugCss(): string
    {
        return <<<'CSS'
body.ace-debug-page {
    background:
        radial-gradient(1100px 700px at 12% -10%, rgba(var(--ace-accent-rgb), 0.17), transparent 62%),
        radial-gradient(900px 600px at 96% 0%, rgba(56, 189, 248, 0.09), transparent 60%),
        linear-gradient(165deg, #050912 0%, #0a1222 60%, #060a14 100%);
    overflow-x: hidden;
}
.ace-dd-shell { position: relative; z-index: 1; max-width: 1240px; margin: 0 auto; padding: clamp(1rem, 3vw, 2.25rem) clamp(1rem, 3vw, 2rem) 3rem; }
.ace-dd-hero {
    position: relative;
    display: flex;
    align-items: center;
    justify-content: space-between;
    gap: 1.25rem;
    flex-wrap: wrap;
    padding: 1.1rem 1.25rem;
    margin-bottom: 1rem;
    border-radius: 22px;
    background: linear-gradient(180deg, rgba(20, 31, 54, 0.88), rgba(10, 16, 30, 0.92));
    border: 1px solid var(--ace-border);
    box-shadow: 0 24px 60px -26px rgba(0, 0, 0, 0.8);
}
.ace-dd-brand { display: flex; align-items: center; gap: 1rem; min-width: 0; }
.ace-dd-eyebrow { font-size: 0.66rem; font-weight: 800; letter-spacing: 0.18em; text-transform: uppercase; color: var(--ace-accent); }
.ace-dd-hero h1 { margin: 0.1rem 0 0.15rem; font-size: clamp(1.35rem, 3vw, 1.9rem); font-weight: 800; letter-spacing: -0.03em; line-height: 1.15; }
.ace-dd-hero h1 span { background: linear-gradient(135deg, var(--ace-accent), var(--ace-accent-2)); -webkit-background-clip: text; background-clip: text; -webkit-text-fill-color: transparent; }
.ace-dd-sub { color: var(--ace-muted); font-size: 0.8rem; }
.ace-dd-hero-meta { display: flex; gap: 8px; flex-wrap: wrap; justify-content: flex-end; align-items: center; }
.ace-dd-badge {
    display: inline-flex;
    align-items: center;
    padding: 5px 10px;
    border-radius: 8px;
    font-family: var(--ace-mono);
    font-size: 0.7rem;
    font-weight: 600;
    background: rgba(148, 163, 184, 0.08);
    border: 1px solid var(--ace-border);
    color: #cbd5e1;
    max-width: 100%;
    overflow-wrap: anywhere;
}
.ace-dd-badge-file { color: #7dd3fc; border-color: rgba(56, 189, 248, 0.25); background: rgba(56, 189, 248, 0.08); }
.ace-dd-badge-count { color: #c4b5fd; border-color: rgba(167, 139, 250, 0.25); background: rgba(167, 139, 250, 0.08); }
.ace-dd-badge-mem { color: #6ee7b7; border-color: rgba(52, 211, 153, 0.25); background: rgba(52, 211, 153, 0.08); }
.ace-dd-warn {
    display: flex;
    align-items: center;
    gap: 9px;
    padding: 10px 14px;
    margin-bottom: 1rem;
    border-radius: 12px;
    background: rgba(244, 63, 94, 0.1);
    border: 1px solid rgba(244, 63, 94, 0.3);
    color: #fda4af;
    font-size: 0.8rem;
    font-weight: 600;
}
.ace-dd-meta-grid {
    display: grid;
    grid-template-columns: repeat(auto-fit, minmax(150px, 1fr));
    gap: 1px;
    margin-bottom: 1rem;
    border: 1px solid var(--ace-border);
    border-radius: 16px;
    overflow: hidden;
    background: var(--ace-border);
}
.ace-dd-meta-item { background: rgba(11, 18, 33, 0.94); padding: 10px 14px; min-width: 0; }
.ace-dd-meta-label { font-size: 0.6rem; font-weight: 700; letter-spacing: 0.13em; text-transform: uppercase; color: var(--ace-faint); margin-bottom: 2px; }
.ace-dd-meta-value { font-family: var(--ace-mono); font-size: 0.74rem; color: #dbe3ef; overflow-wrap: anywhere; }
.ace-dd-toolbar { display: flex; align-items: center; gap: 10px; flex-wrap: wrap; margin-bottom: 1rem; }
.ace-dd-search { position: relative; flex: 1 1 240px; min-width: 200px; }
.ace-dd-search input {
    width: 100%;
    height: 42px;
    padding: 0 14px 0 38px;
    border-radius: 12px;
    border: 1px solid var(--ace-border);
    background: rgba(8, 13, 25, 0.78);
    color: var(--ace-text);
    font-family: var(--ace-sans);
    font-size: 0.84rem;
    outline: none;
    transition: border-color 0.2s ease, box-shadow 0.2s ease;
}
.ace-dd-search input::placeholder { color: var(--ace-faint); }
.ace-dd-search input:focus { border-color: rgba(var(--ace-accent-rgb), 0.65); box-shadow: 0 0 0 3px rgba(var(--ace-accent-rgb), 0.16); }
.ace-dd-search::before {
    content: "";
    position: absolute;
    left: 15px;
    top: 50%;
    width: 13px;
    height: 13px;
    border: 2px solid var(--ace-faint);
    border-radius: 50%;
    transform: translateY(-62%);
    pointer-events: none;
}
.ace-dd-search::after {
    content: "";
    position: absolute;
    left: 26px;
    top: calc(50% + 3px);
    width: 7px;
    height: 2px;
    border-radius: 2px;
    background: var(--ace-faint);
    transform: rotate(45deg);
    pointer-events: none;
}
.ace-dd-btn {
    height: 42px;
    padding: 0 14px;
    border-radius: 12px;
    border: 1px solid var(--ace-border);
    background: rgba(148, 163, 184, 0.07);
    color: #cbd5e1;
    font-family: var(--ace-sans);
    font-size: 0.78rem;
    font-weight: 700;
    cursor: pointer;
    transition: background 0.18s ease, border-color 0.18s ease, transform 0.18s ease, color 0.18s ease;
}
.ace-dd-btn:hover { background: rgba(148, 163, 184, 0.13); border-color: var(--ace-border-strong); color: #fff; transform: translateY(-1px); }
.ace-dd-btn:focus-visible, .ace-dd-copy:focus-visible, .dd-toggle:focus-visible, .dd-str-toggle:focus-visible { outline: 2px solid var(--ace-accent); outline-offset: 2px; }
.ace-dd-btn-primary { background: linear-gradient(135deg, var(--ace-accent), var(--ace-accent-2)); color: #07101f; border-color: transparent; }
.ace-dd-btn-primary:hover { color: #07101f; background: linear-gradient(135deg, var(--ace-accent-2), var(--ace-accent)); }
.ace-dd-result { margin-left: auto; font-family: var(--ace-mono); font-size: 0.72rem; color: var(--ace-faint); }
.ace-dd-list { display: flex; flex-direction: column; gap: 0.9rem; }
.ace-dd-item {
    max-width: 100%;
    min-width: 0;
    border-radius: 18px;
    border: 1px solid var(--ace-border);
    background: rgba(11, 18, 33, 0.88);
    overflow: hidden;
    box-shadow: 0 16px 40px -26px rgba(0, 0, 0, 0.85);
}
.ace-dd-item.is-hidden { display: none; }
.ace-dd-item-head {
    display: flex;
    align-items: center;
    gap: 10px;
    flex-wrap: wrap;
    padding: 10px 14px;
    background: linear-gradient(180deg, rgba(20, 31, 54, 0.72), rgba(15, 23, 42, 0.36));
    border-bottom: 1px solid var(--ace-border);
}
.ace-dd-index { font-family: var(--ace-mono); font-size: 0.72rem; font-weight: 700; color: var(--ace-faint); }
.ace-type-chip {
    display: inline-flex;
    align-items: center;
    padding: 2px 8px;
    border-radius: 6px;
    font-family: var(--ace-mono);
    font-size: 0.64rem;
    font-weight: 700;
    text-transform: uppercase;
    letter-spacing: 0.04em;
    border: 1px solid transparent;
    white-space: nowrap;
}
.ace-type-string { color: #6ee7b7; background: rgba(52, 211, 153, 0.1); border-color: rgba(52, 211, 153, 0.22); }
.ace-type-int, .ace-type-float { color: #7dd3fc; background: rgba(56, 189, 248, 0.1); border-color: rgba(56, 189, 248, 0.22); }
.ace-type-bool { color: #fdba74; background: rgba(251, 146, 60, 0.1); border-color: rgba(251, 146, 60, 0.22); }
.ace-type-null { color: #94a3b8; background: rgba(148, 163, 184, 0.1); border-color: rgba(148, 163, 184, 0.22); }
.ace-type-array { color: #c4b5fd; background: rgba(167, 139, 250, 0.1); border-color: rgba(167, 139, 250, 0.22); }
.ace-type-object { color: #f9a8d4; background: rgba(244, 114, 182, 0.1); border-color: rgba(244, 114, 182, 0.22); }
.ace-type-resource { color: #fde047; background: rgba(250, 204, 21, 0.1); border-color: rgba(250, 204, 21, 0.22); }
.ace-dd-item-actions { margin-left: auto; display: flex; gap: 6px; flex-wrap: wrap; }
.ace-dd-copy {
    border: 1px solid var(--ace-border);
    background: rgba(148, 163, 184, 0.07);
    color: #cbd5e1;
    border-radius: 8px;
    font-family: var(--ace-sans);
    font-size: 0.68rem;
    font-weight: 700;
    padding: 5px 10px;
    cursor: pointer;
    transition: background 0.15s ease, border-color 0.15s ease, color 0.15s ease;
}
.ace-dd-copy:hover { background: rgba(148, 163, 184, 0.14); border-color: var(--ace-border-strong); color: #fff; }
.ace-dd-copy.is-copied { color: #6ee7b7; border-color: rgba(52, 211, 153, 0.35); background: rgba(52, 211, 153, 0.1); }
.ace-dd-item-body {
    max-width: 100%;
    min-width: 0;
    padding: 12px 14px 14px;
    font-family: var(--ace-mono);
    font-size: 0.78rem;
    line-height: 1.7;
    color: #dbe3ef;
    overflow-x: auto;
}
.ace-dd-item-body .dd-row { display: flex; flex-wrap: wrap; align-items: flex-start; gap: 0 6px; padding: 1px 0; min-width: 0; }
.dd-node { position: relative; }
.dd-node-head { display: inline-flex; align-items: center; gap: 6px; flex-wrap: wrap; vertical-align: middle; }
.dd-toggle {
    display: inline-flex;
    align-items: center;
    justify-content: center;
    width: 20px;
    height: 20px;
    padding: 0;
    flex: none;
    border-radius: 6px;
    border: 1px solid transparent;
    background: rgba(148, 163, 184, 0.09);
    color: var(--ace-muted);
    cursor: pointer;
    transition: background 0.15s ease, color 0.15s ease;
}
.dd-toggle:hover { background: rgba(148, 163, 184, 0.17); color: var(--ace-text); }
.dd-toggle .dd-caret { display: inline-block; font-size: 0.66rem; line-height: 1; transition: transform 0.18s ease; }
.dd-node.is-collapsed > .dd-node-head .dd-caret { transform: rotate(-90deg); }
.dd-node.is-collapsed > .dd-children { display: none; }
.dd-children { margin-left: 9px; margin-top: 3px; padding-left: 14px; border-left: 1px dashed rgba(148, 163, 184, 0.22); }
.dd-node-meta { margin-left: 2px; font-size: 0.68rem; color: var(--ace-faint); }
.dd-key { color: #e2e8f0; }
.dd-key-int { color: #fb7185; }
.dd-key-string { color: #93c5fd; }
.dd-colon { color: #475569; }
.dd-value { min-width: 0; }
.dd-val { white-space: pre-wrap; overflow-wrap: anywhere; word-break: break-word; }
.dd-val-string { color: #6ee7b7; }
.dd-val-number { color: #7dd3fc; }
.dd-val-bool { color: #fdba74; font-weight: 700; }
.dd-val-null { color: #64748b; font-style: italic; }
.dd-val-object { color: #f9a8d4; font-weight: 600; }
.dd-val-resource { color: #fde047; }
.dd-vis { font-size: 0.6rem; font-weight: 700; padding: 1px 5px; border-radius: 4px; margin-right: 2px; }
.dd-vis-protected { color: #fcd34d; background: rgba(251, 191, 36, 0.1); }
.dd-vis-private { color: #fda4af; background: rgba(251, 113, 133, 0.1); }
.dd-str-rest.is-hidden { display: none; }
.dd-str-toggle {
    margin-left: 4px;
    padding: 2px 8px;
    border-radius: 999px;
    border: 1px solid rgba(56, 189, 248, 0.25);
    background: rgba(56, 189, 248, 0.08);
    color: #7dd3fc;
    font-family: var(--ace-sans);
    font-size: 0.64rem;
    font-weight: 700;
    cursor: pointer;
}
.dd-str-toggle:hover { background: rgba(56, 189, 248, 0.16); }
.dd-meta { margin-left: 4px; font-size: 0.66rem; color: var(--ace-faint); }
.dd-note { font-size: 0.72rem; font-style: italic; color: var(--ace-faint); }
.dd-empty { font-style: italic; color: var(--ace-faint); }
.dd-row-more { padding-top: 4px; font-style: italic; color: var(--ace-faint); }
.ace-dd-empty-state { padding: 2.5rem 1rem; text-align: center; color: var(--ace-muted); border: 1px dashed var(--ace-border); border-radius: 16px; }
.ace-dd-footer { margin-top: 1.5rem; padding-top: 1rem; border-top: 1px solid var(--ace-border); display: flex; justify-content: space-between; gap: 10px; flex-wrap: wrap; color: var(--ace-faint); font-family: var(--ace-mono); font-size: 0.7rem; }

.ace-dump-embed {
    margin: 16px 0;
    padding: 18px;
    border-radius: 20px;
    background: radial-gradient(700px 300px at 10% 0%, rgba(var(--ace-accent-rgb), 0.14), transparent 60%), #070b15;
    border: 1px solid var(--ace-border);
    box-shadow: 0 18px 45px -24px rgba(0, 0, 0, 0.75);
}
.ace-dump-embed .ace-dd-shell { max-width: none; margin: 0; padding: 0; }
.ace-dump-embed .ace-dd-hero { padding: 0.8rem 1rem; margin-bottom: 0.8rem; box-shadow: none; }
.ace-dump-embed .ace-dd-sub { display: none; }
.ace-dump-embed .ace-dd-footer { margin-top: 1rem; }

@media (max-width: 640px) {
    .ace-dd-hero { padding: 1rem; }
    .ace-dd-hero-meta { justify-content: flex-start; }
    .ace-dd-toolbar { align-items: stretch; }
    .ace-dd-result { width: 100%; margin-left: 0; }
    .dd-children { margin-left: 6px; padding-left: 10px; }
    .ace-dump-embed { padding: 12px; border-radius: 16px; }
    .ace-mascot-stage { flex-direction: column; gap: 8px; }
    .ace-mascot-bubble { max-width: 100%; text-align: center; border-radius: 12px; }
    .ace-mascot-bubble::before { left: 50%; top: -6px; bottom: auto; transform: translateX(-50%) rotate(135deg); }
}
CSS;
    }

    protected static function js(): string
    {
        return <<<'JS'
(function () {
    'use strict';

    if (window.AceUI && window.AceUI.__ready) {
        window.AceUI.init(document);
        return;
    }

    function clamp(value, min, max) {
        return Math.max(min, Math.min(max, value));
    }

    function initMascot(el) {
        if (!el || el.dataset.aceReady) {
            return;
        }
        el.dataset.aceReady = '1';

        var stage = el.parentElement;
        var bubble = stage ? stage.querySelector('[data-ace-mascot-bubble]') : null;
        var originalBubble = bubble ? bubble.textContent : '';
        var reduceMotion = !!(window.matchMedia && window.matchMedia('(prefers-reduced-motion: reduce)').matches);

        var rect = el.getBoundingClientRect();
        var rafId = null;
        var pendingCoords = null;
        var idleTimer = null;

        function refreshRect() {
            rect = el.getBoundingClientRect();
        }

        function applyPointer(clientX, clientY) {
            pendingCoords = { x: clientX, y: clientY };
            if (rafId !== null) {
                return;
            }
            rafId = window.requestAnimationFrame(function () {
                rafId = null;
                if (!pendingCoords) {
                    return;
                }
                var cx = rect.left + rect.width / 2;
                var cy = rect.top + rect.height * 0.47;
                var rangeX = Math.max(220, window.innerWidth * 0.28);
                var rangeY = Math.max(180, window.innerHeight * 0.24);
                var nx = clamp((pendingCoords.x - cx) / rangeX, -1, 1);
                var ny = clamp((pendingCoords.y - cy) / rangeY, -1, 1);
                el.style.setProperty('--mx', nx.toFixed(3));
                el.style.setProperty('--my', ny.toFixed(3));
            });
        }

        if (!reduceMotion) {
            window.addEventListener('resize', refreshRect, { passive: true });
            window.addEventListener('scroll', refreshRect, { passive: true, capture: true });

            window.addEventListener('pointermove', function (event) {
                el.classList.remove('is-idle');
                applyPointer(event.clientX, event.clientY);
                if (idleTimer) {
                    window.clearTimeout(idleTimer);
                }
                idleTimer = window.setTimeout(function () {
                    el.classList.add('is-idle');
                }, 3600);
            }, { passive: true });

            function scheduleBlink() {
                var delay = 2600 + Math.random() * 3800;
                window.setTimeout(function () {
                    if (document.hidden) {
                        scheduleBlink();
                        return;
                    }
                    el.classList.add('is-blinking');
                    window.setTimeout(function () {
                        el.classList.remove('is-blinking');
                        scheduleBlink();
                    }, 140);
                }, delay);
            }
            scheduleBlink();
        }

        var funLines = [
            'Beep boop! Debug mode engaged.',
            'I caught something interesting!',
            'Ace to the rescue!',
            'Everything is under inspection.',
            'Let me point you to the truth.'
        ];

        el.addEventListener('click', function () {
            el.classList.remove('is-booped');
            void el.offsetWidth;
            el.classList.add('is-booped');
            window.setTimeout(function () {
                el.classList.remove('is-booped');
            }, 650);

            if (!bubble) {
                return;
            }
            bubble.textContent = funLines[Math.floor(Math.random() * funLines.length)];
            if (stage) {
                stage.classList.add('is-talking');
                window.setTimeout(function () {
                    stage.classList.remove('is-talking');
                }, 600);
            }
            if (bubble._restoreTimer) {
                window.clearTimeout(bubble._restoreTimer);
            }
            bubble._restoreTimer = window.setTimeout(function () {
                bubble.textContent = originalBubble;
            }, 1900);
        });
    }

    function copyText(text, button) {
        function markCopied() {
            if (!button) {
                return;
            }
            var previous = button.textContent;
            button.textContent = 'Copied!';
            button.classList.add('is-copied');
            window.setTimeout(function () {
                button.textContent = previous;
                button.classList.remove('is-copied');
            }, 1400);
        }

        function fallback() {
            var area = document.createElement('textarea');
            area.value = text;
            area.setAttribute('readonly', '');
            area.style.position = 'fixed';
            area.style.top = '-1000px';
            area.style.opacity = '0';
            document.body.appendChild(area);
            area.select();
            try {
                document.execCommand('copy');
            } catch (e) {
                // ignore clipboard errors
            }
            document.body.removeChild(area);
        }

        if (navigator.clipboard && window.isSecureContext) {
            navigator.clipboard.writeText(text).then(markCopied).catch(function () {
                fallback();
                markCopied();
            });
        } else {
            fallback();
            markCopied();
        }
    }

    function setNodeCollapsed(node, collapsed) {
        if (!node) {
            return;
        }
        node.classList.toggle('is-collapsed', collapsed);
        var toggle = node.querySelector(':scope > .dd-node-head > .dd-toggle');
        if (toggle) {
            toggle.setAttribute('aria-expanded', collapsed ? 'false' : 'true');
        }
    }

    function scopeRoot(element) {
        return element.closest('.ace-dd-scope') || document;
    }

    function applyDumpFilter(input) {
        var root = input.closest('.ace-dd-scope') || document;
        var items = root.querySelectorAll('[data-dd-item]');
        var query = (input.value || '').trim().toLowerCase();
        var shown = 0;

        items.forEach(function (item) {
            var text = (item.textContent || '').toLowerCase();
            var match = query === '' || text.indexOf(query) !== -1;
            item.classList.toggle('is-hidden', !match);
            if (match) {
                shown++;
                if (query !== '') {
                    item.querySelectorAll('.dd-node').forEach(function (node) {
                        setNodeCollapsed(node, false);
                    });
                }
            }
        });

        var result = root.querySelector('[data-ace-dump-result]');
        if (result) {
            if (query === '') {
                result.textContent = '';
            } else {
                result.textContent = shown === 0 ? 'No matches' : shown + ' of ' + items.length + ' shown';
            }
        }

        var emptyState = root.querySelector('[data-ace-dump-empty]');
        if (emptyState) {
            emptyState.hidden = !(query !== '' && shown === 0);
        }
    }

    document.addEventListener('click', function (event) {
        var target = event.target;
        if (!target || !target.closest) {
            return;
        }

        var toggle = target.closest('.dd-toggle');
        if (toggle) {
            var node = toggle.closest('.dd-node');
            if (node) {
                setNodeCollapsed(node, !node.classList.contains('is-collapsed'));
            }
            return;
        }

        var strToggle = target.closest('[data-ace-str-toggle]');
        if (strToggle) {
            var row = strToggle.closest('.dd-value') || strToggle.parentElement;
            var rest = row ? row.querySelector('.dd-str-rest') : null;
            if (rest) {
                var hidden = rest.classList.toggle('is-hidden');
                if (!strToggle.dataset.label) {
                    strToggle.dataset.label = strToggle.textContent;
                }
                strToggle.textContent = hidden ? strToggle.dataset.label : 'Show less';
            }
            return;
        }

        var copyButton = target.closest('[data-ace-copy]');
        if (copyButton) {
            var selector = copyButton.getAttribute('data-ace-copy');
            var source = selector ? document.querySelector(selector) : null;
            if (source) {
                copyText(source.innerText || source.textContent || '', copyButton);
            }
            return;
        }

        var actionButton = target.closest('[data-ace-dd-action]');
        if (actionButton) {
            var action = actionButton.getAttribute('data-ace-dd-action');
            var actionRoot = scopeRoot(actionButton);

            if (action === 'expand' || action === 'collapse') {
                actionRoot.querySelectorAll('.dd-node').forEach(function (node) {
                    setNodeCollapsed(node, action === 'collapse');
                });
                return;
            }

            if (action === 'copy-all') {
                var blocks = actionRoot.querySelectorAll('[data-dd-item] .ace-dd-item-body');
                var parts = [];
                blocks.forEach(function (block, index) {
                    parts.push('--- #' + index + ' ---\n' + (block.innerText || block.textContent || '').trim());
                });
                copyText(parts.join('\n\n'), actionButton);
                return;
            }
        }
    });

    document.addEventListener('input', function (event) {
        var input = event.target;
        if (input && input.matches && input.matches('[data-ace-dump-search]')) {
            applyDumpFilter(input);
        }
    });

    document.addEventListener('keydown', function (event) {
        var target = event.target;
        var typing = target && (target.tagName === 'INPUT' || target.tagName === 'TEXTAREA' || target.isContentEditable);

        if ((event.key === '/' && !typing) || ((event.ctrlKey || event.metaKey) && event.key.toLowerCase() === 'k')) {
            var search = document.querySelector('[data-ace-dump-search]');
            if (search) {
                event.preventDefault();
                search.focus();
                search.select();
            }
        }
    });

    function init(root) {
        var scope = root || document;
        if (scope.querySelectorAll) {
            scope.querySelectorAll('[data-ace-mascot]').forEach(initMascot);
        }
    }

    window.AceUI = { init: init, __ready: true };

    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', function () {
            init(document);
        });
    } else {
        init(document);
    }

    if (window.MutationObserver) {
        var observer = new MutationObserver(function (mutations) {
            mutations.forEach(function (mutation) {
                mutation.addedNodes.forEach(function (node) {
                    if (!node || node.nodeType !== 1) {
                        return;
                    }
                    if (node.matches && node.matches('[data-ace-mascot]')) {
                        initMascot(node);
                    }
                    if (node.querySelectorAll) {
                        node.querySelectorAll('[data-ace-mascot]').forEach(initMascot);
                    }
                });
            });
        });
        observer.observe(document.documentElement, { childList: true, subtree: true });
    }
})();
JS;
    }
}
