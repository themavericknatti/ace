<?php

namespace Ace\Ui;

/**
 * Mascot — Renders "Spark", the Ace Framework debug/error mascot.
 *
 * The mascot is an interactive SVG that tracks the pointer with its eyes and
 * body, blinks, reacts to clicks, and changes expression per mood:
 *   neutral | happy | curious | debug | sad | error | locked | sleep | celebrate | warning
 *
 * Usage:
 *   echo Mascot::render('sad', 150, 'I searched every orbit…');
 */
class Mascot
{
    private static int $instance = 0;

    public static function render(string $mood = 'neutral', int $size = 140, ?string $bubble = null): string
    {
        $allowedMoods = ['neutral', 'happy', 'curious', 'debug', 'sad', 'error', 'locked', 'sleep', 'celebrate', 'warning'];
        $mood = strtolower(trim($mood));
        if (!in_array($mood, $allowedMoods, true)) {
            $mood = 'neutral';
        }

        $size = max(64, min(260, $size));
        $uid = 'ace-mascot-' . (++self::$instance);
        $label = 'Ace mascot';

        $svg = <<<SVG
<svg class="ace-mascot-svg" viewBox="0 0 180 190" xmlns="http://www.w3.org/2000/svg" role="img" aria-label="{$label}" focusable="false">
    <defs>
        <linearGradient id="{$uid}-body" x1="30" y1="42" x2="150" y2="158" gradientUnits="userSpaceOnUse">
            <stop class="am-grad-a" offset="0"/>
            <stop class="am-grad-b" offset="1"/>
        </linearGradient>
        <linearGradient id="{$uid}-screen" x1="44" y1="64" x2="136" y2="122" gradientUnits="userSpaceOnUse">
            <stop offset="0" stop-color="#0a1020"/>
            <stop offset="1" stop-color="#111c33"/>
        </linearGradient>
        <radialGradient id="{$uid}-orb" cx="0.5" cy="0.5" r="0.5">
            <stop offset="0" stop-color="#ffffff" stop-opacity="0.95"/>
            <stop offset="0.45" class="am-grad-b"/>
            <stop offset="1" class="am-grad-b" stop-opacity="0.15"/>
        </radialGradient>
    </defs>

    <ellipse class="am-shadow" cx="90" cy="174" rx="44" ry="7"/>

    <g class="am-antenna">
        <line x1="90" y1="44" x2="90" y2="27" stroke="currentColor" stroke-width="4" stroke-linecap="round"/>
        <circle class="am-antenna-orb" cx="90" cy="20" r="7" fill="url(#{$uid}-orb)"/>
        <circle class="am-antenna-core" cx="90" cy="20" r="2.6"/>
    </g>

    <g class="am-body-group">
        <rect class="am-ear" x="14" y="80" width="17" height="34" rx="8"/>
        <rect class="am-ear" x="149" y="80" width="17" height="34" rx="8"/>

        <rect class="am-body" x="30" y="42" width="120" height="116" rx="38" fill="url(#{$uid}-body)"/>
        <rect class="am-body-highlight" x="48" y="52" width="84" height="14" rx="7"/>
        <rect class="am-body-outline" x="30" y="42" width="120" height="116" rx="38"/>

        <rect class="am-screen" x="44" y="64" width="92" height="58" rx="25" fill="url(#{$uid}-screen)"/>
        <rect class="am-screen-outline" x="44" y="64" width="92" height="58" rx="25"/>

        <g class="am-brows am-brows-sad">
            <path d="M60 74 L84 68"/>
            <path d="M120 74 L96 68"/>
        </g>
        <g class="am-brows am-brows-worried">
            <path d="M60 69 Q72 63 84 70"/>
            <path d="M120 69 Q108 63 96 70"/>
        </g>

        <g class="am-eye am-eye-left">
            <circle class="am-eye-white" cx="76" cy="90" r="12"/>
            <g class="am-pupil">
                <circle cx="76" cy="90" r="5.6" fill="#08101f"/>
                <circle cx="77.8" cy="88.1" r="1.8" fill="#ffffff" opacity="0.92"/>
            </g>
            <rect class="am-eyelid" x="63" y="76" width="26" height="28" rx="12"/>
        </g>

        <g class="am-eye am-eye-right">
            <circle class="am-eye-white" cx="104" cy="90" r="12"/>
            <g class="am-pupil">
                <circle cx="104" cy="90" r="5.6" fill="#08101f"/>
                <circle cx="105.8" cy="88.1" r="1.8" fill="#ffffff" opacity="0.92"/>
            </g>
            <rect class="am-eyelid" x="91" y="76" width="26" height="28" rx="12"/>
        </g>

        <circle class="am-cheek" cx="60" cy="108" r="5"/>
        <circle class="am-cheek" cx="120" cy="108" r="5"/>

        <path class="am-mouth am-mouth-smile" d="M77 106 Q90 117 103 106"/>
        <path class="am-mouth am-mouth-frown" d="M77 114 Q90 103 103 114"/>
        <line class="am-mouth am-mouth-flat" x1="78" y1="109" x2="102" y2="109"/>
        <circle class="am-mouth am-mouth-o" cx="90" cy="110" r="5.5"/>

        <g class="am-bolt">
            <path d="M94 126 L82 142 H89 L85 153 L103 134 H95 L99 126 Z"/>
        </g>

        <g class="am-lock-panel" transform="translate(117 126)">
            <rect x="0" y="8" width="22" height="17" rx="4"/>
            <path d="M5 8 V4 a6 6 0 0 1 12 0 V8"/>
            <circle cx="11" cy="16" r="2.2"/>
        </g>
    </g>

    <g class="am-sparks" aria-hidden="true">
        <path d="M146 48 l8 -9"/>
        <path d="M154 64 l11 -3"/>
        <path d="M32 56 l-9 -6"/>
        <circle cx="150" cy="38" r="2.2"/>
        <circle cx="24" cy="68" r="1.8"/>
    </g>

    <g class="am-zzz" aria-hidden="true">
        <text x="126" y="44">z</text>
        <text x="140" y="29">z</text>
        <text x="155" y="13">Z</text>
    </g>
</svg>
SVG;

        $bubbleHtml = '';
        if ($bubble !== null && trim($bubble) !== '') {
            $bubbleHtml = '<div class="ace-mascot-bubble" data-ace-mascot-bubble>' . self::escape($bubble) . '</div>';
        }

        return '<div class="ace-mascot-stage">'
            . '<button type="button" class="ace-mascot" data-ace-mascot data-mood="' . self::escape($mood) . '"'
            . ' style="--mascot-size:' . $size . 'px" aria-label="' . self::escape($label) . ' — click to interact">'
            . '<span class="ace-mascot-aura" aria-hidden="true"></span>'
            . $svg
            . '</button>'
            . $bubbleHtml
            . '</div>';
    }

    private static function escape(string $value): string
    {
        return htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }
}
