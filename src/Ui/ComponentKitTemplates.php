<?php

declare(strict_types=1);

namespace Ace\Ui;

final class ComponentKitTemplates
{
    /** @return array<string, string> */
    public static function for(string $variant): array
    {
        return match ($variant) {
            'ace' => self::ace(),
            'bootstrap' => self::bootstrap(),
            'tailwind' => self::tailwind(),
            default => [],
        };
    }

    /** @return array<string, string> */
    private static function ace(): array
    {
        return [
            'components/alert.php' => <<<'TEMPLATE'
@props(['type' => 'info', 'title' => null, 'class' => ''])

@php
    $alertVariants = [
        'info' => 'ace-ui-alert--info',
        'success' => 'ace-ui-alert--success',
        'warning' => 'ace-ui-alert--warning',
        'danger' => 'ace-ui-alert--danger',
        'error' => 'ace-ui-alert--danger',
    ];
    $alertClass = $alertVariants[$type] ?? $alertVariants['info'];
@endphp

<div class="ace-ui-alert {{ $alertClass }} {{ $class }}" role="alert">
    @if($title !== null && $title !== '')
        <strong class="ace-ui-alert__title">{{ $title }}</strong>
    @endif
    <div>{{ $slot ?? '' }}</div>
</div>
TEMPLATE,
            'components/badge.php' => <<<'TEMPLATE'
@props(['tone' => 'info', 'class' => ''])

@php
    $badgeVariants = [
        'info' => 'ace-ui-badge--info',
        'success' => 'ace-ui-badge--success',
        'warning' => 'ace-ui-badge--warning',
        'danger' => 'ace-ui-badge--danger',
        'neutral' => 'ace-ui-badge--neutral',
    ];
    $badgeClass = $badgeVariants[$tone] ?? $badgeVariants['info'];
@endphp

<span class="ace-ui-badge {{ $badgeClass }} {{ $class }}">{{ $slot ?? '' }}</span>
TEMPLATE,
            'components/button.php' => <<<'TEMPLATE'
@props(['variant' => 'primary', 'size' => 'md', 'type' => 'button', 'disabled' => false, 'class' => ''])

@php
    $buttonVariants = [
        'primary' => 'ace-ui-button--primary',
        'secondary' => 'ace-ui-button--secondary',
        'success' => 'ace-ui-button--success',
        'danger' => 'ace-ui-button--danger',
        'outline' => 'ace-ui-button--outline',
        'ghost' => 'ace-ui-button--ghost',
    ];
    $buttonSizes = [
        'sm' => 'ace-ui-button--sm',
        'md' => 'ace-ui-button--md',
        'lg' => 'ace-ui-button--lg',
    ];
    $buttonClass = 'ace-ui-button ' . ($buttonVariants[$variant] ?? $buttonVariants['primary'])
        . ' ' . ($buttonSizes[$size] ?? $buttonSizes['md']);
@endphp

<button type="{{ $type }}" class="{{ $buttonClass }} {{ $class }}" @disabled($disabled)>{{ $slot ?? '' }}</button>
TEMPLATE,
            'components/card.php' => <<<'TEMPLATE'
@props(['title' => null, 'subtitle' => null, 'class' => ''])

<section class="ace-ui-card {{ $class }}">
    @if(isset($header) || $title !== null || $subtitle !== null)
        <header class="ace-ui-card__header">
            @if(isset($header))
                {{ $header }}
            @else
                @if($title !== null)
                    <h2 class="ace-ui-card__title">{{ $title }}</h2>
                @endif
                @if($subtitle !== null)
                    <p class="ace-ui-card__subtitle">{{ $subtitle }}</p>
                @endif
            @endif
        </header>
    @endif
    <div class="ace-ui-card__body">{{ $slot ?? '' }}</div>
    @if(isset($footer))
        <footer class="ace-ui-card__footer">{{ $footer }}</footer>
    @endif
</section>
TEMPLATE,
            'components/footer.php' => <<<'TEMPLATE'
@props(['text' => null, 'class' => ''])

<footer class="ace-ui-footer {{ $class }}">
    <div>{{ $slot ?? '' }}</div>
    @if($text !== null && $text !== '')
        <small>{{ $text }}</small>
    @endif
</footer>
TEMPLATE,
            'components/input.php' => <<<'TEMPLATE'
@props(['name' => '', 'label' => null, 'type' => 'text', 'value' => '', 'placeholder' => '', 'help' => null, 'error' => null, 'required' => false, 'id' => null, 'class' => ''])

@php
    $fieldId = $id ?? $name;
    $stateClass = $error ? 'ace-ui-input--invalid' : '';
@endphp

<div class="ace-ui-field">
    @if($label !== null)
        <label class="ace-ui-label" for="{{ $fieldId }}">{{ $label }}@if($required)<span aria-hidden="true"> *</span>@endif</label>
    @endif
    <input id="{{ $fieldId }}" class="ace-ui-input {{ $stateClass }} {{ $class }}" name="{{ $name }}" type="{{ $type }}" value="{{ $value }}" placeholder="{{ $placeholder }}" aria-invalid="{{ $error ? 'true' : 'false' }}" @if($error) aria-describedby="{{ $fieldId }}-error" @elseif($help) aria-describedby="{{ $fieldId }}-help" @endif @required($required)>
    @if($error)
        <p class="ace-ui-field__error" id="{{ $fieldId }}-error">{{ $error }}</p>
    @elseif($help)
        <p class="ace-ui-field__help" id="{{ $fieldId }}-help">{{ $help }}</p>
    @endif
</div>
TEMPLATE,
            'components/nav-link.php' => <<<'TEMPLATE'
@props(['href' => '#', 'active' => false, 'class' => ''])

<a href="{{ $href }}" class="ace-ui-nav-link{{ $active ? ' ace-ui-nav-link--active' : '' }} {{ $class }}" @if($active) aria-current="page" @endif>{{ $slot ?? '' }}</a>
TEMPLATE,
            'components/navbar.php' => <<<'TEMPLATE'
@props(['brand' => 'Ace', 'href' => '/', 'class' => ''])

<header class="ace-ui-navbar {{ $class }}">
    <nav class="ace-ui-navbar__inner" aria-label="Main navigation">
        <a class="ace-ui-navbar__brand" href="{{ $href }}">{{ $brand }}</a>
        <div class="ace-ui-navbar__links">{{ $slot ?? '' }}</div>
        @if(isset($actions))
            <div class="ace-ui-navbar__actions">{{ $actions }}</div>
        @endif
    </nav>
</header>
TEMPLATE,
            'components/textarea.php' => <<<'TEMPLATE'
@props(['name' => '', 'label' => null, 'value' => '', 'placeholder' => '', 'rows' => 4, 'help' => null, 'error' => null, 'required' => false, 'id' => null, 'class' => ''])

@php
    $fieldId = $id ?? $name;
    $stateClass = $error ? 'ace-ui-input--invalid' : '';
@endphp

<div class="ace-ui-field">
    @if($label !== null)
        <label class="ace-ui-label" for="{{ $fieldId }}">{{ $label }}@if($required)<span aria-hidden="true"> *</span>@endif</label>
    @endif
    <textarea id="{{ $fieldId }}" class="ace-ui-input ace-ui-textarea {{ $stateClass }} {{ $class }}" name="{{ $name }}" rows="{{ $rows }}" placeholder="{{ $placeholder }}" aria-invalid="{{ $error ? 'true' : 'false' }}" @if($error) aria-describedby="{{ $fieldId }}-error" @elseif($help) aria-describedby="{{ $fieldId }}-help" @endif @required($required)>{{ $value }}</textarea>
    @if($error)
        <p class="ace-ui-field__error" id="{{ $fieldId }}-error">{{ $error }}</p>
    @elseif($help)
        <p class="ace-ui-field__help" id="{{ $fieldId }}-help">{{ $help }}</p>
    @endif
</div>
TEMPLATE,
            'ace-ui.css' => <<<'TEMPLATE'
:root {
    --ace-ink: #172a2c;
    --ace-primary: #124f55;
    --ace-primary-deep: #0b383e;
    --ace-accent: #d9f36a;
    --ace-coral: #ff8066;
    --ace-paper: #fffdf6;
    --ace-line: #d8e5df;
    --ace-muted: #637777;
    --ace-focus: rgba(31, 137, 130, .3);
    --ace-lift: 0 18px 34px -22px rgba(18, 79, 85, .55);
}

.ace-ui-button {
    align-items: center;
    border: 1px solid transparent;
    border-radius: .8rem;
    cursor: pointer;
    display: inline-flex;
    font: inherit;
    font-weight: 700;
    justify-content: center;
    line-height: 1.25;
    position: relative;
    text-decoration: none;
    transition: background-color .2s ease, border-color .2s ease, box-shadow .2s ease, color .2s ease, transform .2s ease;
}
.ace-ui-button:hover:not(:disabled) { box-shadow: 0 9px 20px -12px rgba(11, 56, 62, .75); transform: translateY(-2px); }
.ace-ui-button:active:not(:disabled) { box-shadow: none; transform: translateY(0) scale(.98); }
.ace-ui-button:focus-visible, .ace-ui-nav-link:focus-visible, .ace-ui-input:focus-visible { outline: 3px solid var(--ace-focus); outline-offset: 3px; }
.ace-ui-button:disabled { cursor: not-allowed; opacity: .58; }
.ace-ui-button--sm { font-size: .82rem; padding: .5rem .8rem; }
.ace-ui-button--md { font-size: .92rem; padding: .68rem 1.05rem; }
.ace-ui-button--lg { font-size: 1rem; padding: .86rem 1.3rem; }
.ace-ui-button--primary { background: linear-gradient(135deg, var(--ace-primary), #19777a); box-shadow: 0 5px 12px -8px var(--ace-primary); color: #fff; }
.ace-ui-button--primary:hover:not(:disabled) { background: linear-gradient(135deg, var(--ace-primary-deep), var(--ace-primary)); box-shadow: 0 9px 20px -12px var(--ace-primary), 0 0 0 3px rgba(217, 243, 106, .38); }
.ace-ui-button--secondary { background: #edf3e9; border-color: #dce8d3; color: var(--ace-ink); }
.ace-ui-button--secondary:hover:not(:disabled) { background: #e4efcf; border-color: #c9dcaa; }
.ace-ui-button--success { background: #287452; color: #fff; }
.ace-ui-button--danger { background: #b74436; color: #fff; }
.ace-ui-button--outline { background: transparent; border-color: var(--ace-primary); color: var(--ace-primary); }
.ace-ui-button--outline:hover:not(:disabled) { background: var(--ace-primary); color: #fff; }
.ace-ui-button--ghost { background: transparent; color: var(--ace-primary); }
.ace-ui-button--ghost:hover:not(:disabled) { background: rgba(18, 79, 85, .08); color: var(--ace-primary-deep); }

.ace-ui-badge { align-items: center; border: 1px solid transparent; border-radius: 999px; display: inline-flex; font-size: .73rem; font-weight: 750; gap: .38rem; letter-spacing: .025em; line-height: 1; padding: .4rem .68rem; }
.ace-ui-badge::before { background: currentColor; border-radius: 50%; content: ""; height: .38rem; width: .38rem; }
.ace-ui-badge--info { background: #e1f3ef; border-color: #c7e8df; color: #145d63; }
.ace-ui-badge--success { background: #e5f2e7; border-color: #cbe4cf; color: #286341; }
.ace-ui-badge--warning { background: #fff2cc; border-color: #f4dfa0; color: #76530b; }
.ace-ui-badge--danger { background: #ffebe5; border-color: #f6cfc3; color: #963c31; }
.ace-ui-badge--neutral { background: #edf0e9; border-color: #dce2d7; color: #465858; }

.ace-ui-alert { border: 1px solid transparent; border-left-width: 4px; border-radius: .4rem 1rem 1rem .4rem; padding: .95rem 1.1rem; transition: box-shadow .2s ease, transform .2s ease; }
.ace-ui-alert:hover { box-shadow: 0 8px 18px -16px currentColor; transform: translateX(2px); }
.ace-ui-alert > div { margin-top: .2rem; }
.ace-ui-alert__title { display: block; margin-bottom: .2rem; }
.ace-ui-alert--info { background: #e8f5f2; border-color: #b9ded5; border-left-color: #168078; color: #164f50; }
.ace-ui-alert--success { background: #edf5e9; border-color: #d2e5c7; border-left-color: #4e8d55; color: #285838; }
.ace-ui-alert--warning { background: #fff7dc; border-color: #f1e2ae; border-left-color: #ca941f; color: #694d13; }
.ace-ui-alert--danger { background: #fff0eb; border-color: #f2d0c7; border-left-color: var(--ace-coral); color: #833a31; }

.ace-ui-card { background: var(--ace-paper); border: 1px solid var(--ace-line); border-radius: 1.15rem; box-shadow: 0 12px 30px -25px rgba(23, 42, 44, .7); color: var(--ace-ink); overflow: hidden; position: relative; transition: border-color .24s ease, box-shadow .24s ease, transform .24s ease; }
.ace-ui-card::before { background: linear-gradient(90deg, var(--ace-primary), #44a69a 55%, var(--ace-accent)); content: ""; height: 3px; inset: 0 0 auto; position: absolute; }
.ace-ui-card:hover { border-color: #b8d2c8; box-shadow: var(--ace-lift); transform: translateY(-3px); }
.ace-ui-card__header, .ace-ui-card__body, .ace-ui-card__footer { padding: 1rem 1.2rem; }
.ace-ui-card__header, .ace-ui-card__footer { border-bottom: 1px solid var(--ace-line); }
.ace-ui-card__footer { border-bottom: 0; border-top: 1px solid var(--ace-line); }
.ace-ui-card__title { font-size: 1.05rem; font-weight: 750; letter-spacing: -.015em; margin: 0; }
.ace-ui-card__subtitle { color: var(--ace-muted); font-size: .9rem; margin: .3rem 0 0; }

.ace-ui-field { display: grid; gap: .42rem; }
.ace-ui-label { color: var(--ace-ink); font-size: .9rem; font-weight: 700; }
.ace-ui-input { background: #fff; border: 1px solid #c9d8d1; border-radius: .75rem; color: var(--ace-ink); font: inherit; min-height: 2.8rem; padding: .65rem .85rem; transition: background-color .18s ease, border-color .18s ease, box-shadow .18s ease; width: 100%; }
.ace-ui-input:hover { border-color: #86aaa0; }
.ace-ui-input:focus { background: var(--ace-paper); border-color: #238a82; box-shadow: 0 0 0 4px var(--ace-focus); outline: 0; }
.ace-ui-input--invalid { border-color: #c94f43; }
.ace-ui-input--invalid:focus { border-color: #b74436; box-shadow: 0 0 0 4px rgba(255, 128, 102, .2); }
.ace-ui-textarea { min-height: 7rem; resize: vertical; }
.ace-ui-field__help, .ace-ui-field__error { font-size: .82rem; margin: 0; }
.ace-ui-field__help { color: var(--ace-muted); }
.ace-ui-field__error { color: #963c31; }

.ace-ui-nav-link { border-radius: .65rem; color: #d9e8e1; display: inline-flex; padding: .55rem .75rem; position: relative; text-decoration: none; transition: background-color .18s ease, color .18s ease, transform .18s ease; }
.ace-ui-nav-link:hover { background: rgba(255, 255, 255, .1); color: #fff; transform: translateY(-1px); }
.ace-ui-nav-link--active { background: var(--ace-accent); color: var(--ace-ink); font-weight: 700; }
.ace-ui-nav-link--active:hover { background: #e5f99a; color: var(--ace-ink); }
.ace-ui-navbar { background: linear-gradient(115deg, var(--ace-primary-deep), var(--ace-primary) 62%, #176a6c); box-shadow: 0 8px 24px -20px rgba(11, 56, 62, .9); color: #fff; }
.ace-ui-navbar__inner { align-items: center; display: flex; flex-wrap: wrap; gap: 1rem; justify-content: space-between; margin-inline: auto; max-width: 76rem; padding: .85rem 1rem; }
.ace-ui-navbar__brand { align-items: center; color: #fff; display: inline-flex; font-size: 1.05rem; font-weight: 800; gap: .55rem; letter-spacing: -.02em; text-decoration: none; }
.ace-ui-navbar__brand::before { background: var(--ace-accent); border-radius: .18rem .55rem .18rem .55rem; box-shadow: 0 0 14px rgba(217, 243, 106, .38); content: ""; height: .65rem; transform: rotate(-12deg); width: .65rem; }
.ace-ui-navbar__links, .ace-ui-navbar__actions { align-items: center; display: flex; flex-wrap: wrap; gap: .35rem; }
.ace-ui-footer { background: var(--ace-ink); border-top: 3px solid var(--ace-primary); color: #d9e8e1; display: flex; flex-wrap: wrap; gap: 1rem; justify-content: space-between; padding: 1.1rem; }
.ace-ui-footer small { color: #afc4bb; }

@media (max-width: 40rem) {
    .ace-ui-navbar__inner { align-items: flex-start; }
    .ace-ui-navbar__links, .ace-ui-navbar__actions { width: 100%; }
    .ace-ui-footer { align-items: flex-start; flex-direction: column; }
}

@media (prefers-reduced-motion: reduce) {
    .ace-ui-button, .ace-ui-alert, .ace-ui-card, .ace-ui-input, .ace-ui-nav-link { scroll-behavior: auto; transition: none; }
    .ace-ui-button:hover:not(:disabled), .ace-ui-card:hover, .ace-ui-alert:hover, .ace-ui-nav-link:hover { transform: none; }
}
TEMPLATE,
        ];
    }

    /** @return array<string, string> */
    private static function bootstrap(): array
    {
        return [
            'components/alert.php' => <<<'TEMPLATE'
@props(['type' => 'info', 'title' => null, 'class' => ''])

@php
    $alertVariants = [
        'info' => 'alert-info',
        'success' => 'alert-success',
        'warning' => 'alert-warning',
        'danger' => 'alert-danger',
        'error' => 'alert-danger',
    ];
    $alertClass = $alertVariants[$type] ?? $alertVariants['info'];
@endphp

<div class="alert {{ $alertClass }} {{ $class }}" role="alert">
    @if($title !== null && $title !== '')
        <strong>{{ $title }}</strong>
    @endif
    <div>{{ $slot ?? '' }}</div>
</div>
TEMPLATE,
            'components/badge.php' => <<<'TEMPLATE'
@props(['tone' => 'info', 'class' => ''])

@php
    $badgeVariants = [
        'info' => 'bg-info text-dark',
        'success' => 'bg-success text-white',
        'warning' => 'bg-warning text-dark',
        'danger' => 'bg-danger text-white',
        'neutral' => 'bg-secondary text-white',
    ];
    $badgeClass = $badgeVariants[$tone] ?? $badgeVariants['info'];
@endphp

<span class="badge rounded-pill {{ $badgeClass }} {{ $class }}">{{ $slot ?? '' }}</span>
TEMPLATE,
            'components/button.php' => <<<'TEMPLATE'
@props(['variant' => 'primary', 'size' => 'md', 'type' => 'button', 'disabled' => false, 'class' => ''])

@php
    $buttonVariants = [
        'primary' => 'btn-primary',
        'secondary' => 'btn-secondary',
        'success' => 'btn-success',
        'danger' => 'btn-danger',
        'outline' => 'btn-outline-primary',
        'ghost' => 'btn-link',
    ];
    $buttonSizes = [
        'sm' => 'btn-sm',
        'md' => '',
        'lg' => 'btn-lg',
    ];
    $buttonClass = 'btn ' . ($buttonVariants[$variant] ?? $buttonVariants['primary'])
        . ' ' . ($buttonSizes[$size] ?? $buttonSizes['md']);
@endphp

<button type="{{ $type }}" class="{{ $buttonClass }} {{ $class }}" @disabled($disabled)>{{ $slot ?? '' }}</button>
TEMPLATE,
            'components/card.php' => <<<'TEMPLATE'
@props(['title' => null, 'subtitle' => null, 'class' => ''])

<section class="card {{ $class }}">
    @if(isset($header) || $title !== null || $subtitle !== null)
        <div class="card-header">
            @if(isset($header))
                {{ $header }}
            @else
                @if($title !== null)<h2 class="h5 mb-0">{{ $title }}</h2>@endif
                @if($subtitle !== null)<p class="text-muted small mb-0 mt-1">{{ $subtitle }}</p>@endif
            @endif
        </div>
    @endif
    <div class="card-body">{{ $slot ?? '' }}</div>
    @if(isset($footer))
        <div class="card-footer">{{ $footer }}</div>
    @endif
</section>
TEMPLATE,
            'components/footer.php' => <<<'TEMPLATE'
@props(['text' => null, 'class' => ''])

<footer class="border-top py-3 {{ $class }}">
    <div class="container d-flex flex-wrap justify-content-between gap-3">
        <div>{{ $slot ?? '' }}</div>
        @if($text !== null && $text !== '')
            <small class="text-muted">{{ $text }}</small>
        @endif
    </div>
</footer>
TEMPLATE,
            'components/input.php' => <<<'TEMPLATE'
@props(['name' => '', 'label' => null, 'type' => 'text', 'value' => '', 'placeholder' => '', 'help' => null, 'error' => null, 'required' => false, 'id' => null, 'class' => ''])

@php($fieldId = $id ?? $name)

<div class="mb-3">
    @if($label !== null)
        <label class="form-label" for="{{ $fieldId }}">{{ $label }}@if($required)<span aria-hidden="true"> *</span>@endif</label>
    @endif
    <input id="{{ $fieldId }}" class="form-control{{ $error ? ' is-invalid' : '' }} {{ $class }}" name="{{ $name }}" type="{{ $type }}" value="{{ $value }}" placeholder="{{ $placeholder }}" aria-invalid="{{ $error ? 'true' : 'false' }}" @if($error) aria-describedby="{{ $fieldId }}-error" @elseif($help) aria-describedby="{{ $fieldId }}-help" @endif @required($required)>
    @if($error)
        <div class="invalid-feedback" id="{{ $fieldId }}-error">{{ $error }}</div>
    @elseif($help)
        <div class="form-text" id="{{ $fieldId }}-help">{{ $help }}</div>
    @endif
</div>
TEMPLATE,
            'components/nav-link.php' => <<<'TEMPLATE'
@props(['href' => '#', 'active' => false, 'class' => ''])

<a href="{{ $href }}" class="nav-link{{ $active ? ' active' : '' }} {{ $class }}" @if($active) aria-current="page" @endif>{{ $slot ?? '' }}</a>
TEMPLATE,
            'components/navbar.php' => <<<'TEMPLATE'
@props(['brand' => 'Ace', 'href' => '/', 'class' => ''])

<header class="{{ $class }}">
    <nav class="navbar navbar-expand-lg bg-light border-bottom" aria-label="Main navigation">
        <div class="container-fluid">
            <a class="navbar-brand fw-semibold" href="{{ $href }}">{{ $brand }}</a>
            <div class="d-flex flex-wrap align-items-center gap-2">{{ $slot ?? '' }}</div>
            @if(isset($actions))
                <div class="d-flex align-items-center gap-2">{{ $actions }}</div>
            @endif
        </div>
    </nav>
</header>
TEMPLATE,
            'components/textarea.php' => <<<'TEMPLATE'
@props(['name' => '', 'label' => null, 'value' => '', 'placeholder' => '', 'rows' => 4, 'help' => null, 'error' => null, 'required' => false, 'id' => null, 'class' => ''])

@php($fieldId = $id ?? $name)

<div class="mb-3">
    @if($label !== null)
        <label class="form-label" for="{{ $fieldId }}">{{ $label }}@if($required)<span aria-hidden="true"> *</span>@endif</label>
    @endif
    <textarea id="{{ $fieldId }}" class="form-control{{ $error ? ' is-invalid' : '' }} {{ $class }}" name="{{ $name }}" rows="{{ $rows }}" placeholder="{{ $placeholder }}" aria-invalid="{{ $error ? 'true' : 'false' }}" @if($error) aria-describedby="{{ $fieldId }}-error" @elseif($help) aria-describedby="{{ $fieldId }}-help" @endif @required($required)>{{ $value }}</textarea>
    @if($error)
        <div class="invalid-feedback" id="{{ $fieldId }}-error">{{ $error }}</div>
    @elseif($help)
        <div class="form-text" id="{{ $fieldId }}-help">{{ $help }}</div>
    @endif
</div>
TEMPLATE,
        ];
    }

    /** @return array<string, string> */
    private static function tailwind(): array
    {
        return [
            'components/alert.php' => <<<'TEMPLATE'
@props(['type' => 'info', 'title' => null, 'class' => ''])

@php
    $alertVariants = [
        'info' => 'border-sky-200 bg-sky-50 text-sky-900',
        'success' => 'border-emerald-200 bg-emerald-50 text-emerald-900',
        'warning' => 'border-amber-200 bg-amber-50 text-amber-900',
        'danger' => 'border-rose-200 bg-rose-50 text-rose-900',
        'error' => 'border-rose-200 bg-rose-50 text-rose-900',
    ];
    $alertClass = $alertVariants[$type] ?? $alertVariants['info'];
@endphp

<div class="rounded-xl border px-4 py-3 {{ $alertClass }} {{ $class }}" role="alert">
    @if($title !== null && $title !== '')
        <strong class="block font-semibold">{{ $title }}</strong>
    @endif
    <div class="mt-1">{{ $slot ?? '' }}</div>
</div>
TEMPLATE,
            'components/badge.php' => <<<'TEMPLATE'
@props(['tone' => 'info', 'class' => ''])

@php
    $badgeVariants = [
        'info' => 'bg-sky-100 text-sky-800',
        'success' => 'bg-emerald-100 text-emerald-800',
        'warning' => 'bg-amber-100 text-amber-900',
        'danger' => 'bg-rose-100 text-rose-800',
        'neutral' => 'bg-slate-100 text-slate-700',
    ];
    $badgeClass = $badgeVariants[$tone] ?? $badgeVariants['info'];
@endphp

<span class="inline-flex items-center rounded-full px-2.5 py-1 text-xs font-semibold {{ $badgeClass }} {{ $class }}">{{ $slot ?? '' }}</span>
TEMPLATE,
            'components/button.php' => <<<'TEMPLATE'
@props(['variant' => 'primary', 'size' => 'md', 'type' => 'button', 'disabled' => false, 'class' => ''])

@php
    $buttonVariants = [
        'primary' => 'bg-indigo-600 text-white hover:bg-indigo-700 focus-visible:ring-indigo-500',
        'secondary' => 'bg-slate-100 text-slate-900 hover:bg-slate-200 focus-visible:ring-slate-400',
        'success' => 'bg-emerald-600 text-white hover:bg-emerald-700 focus-visible:ring-emerald-500',
        'danger' => 'bg-rose-600 text-white hover:bg-rose-700 focus-visible:ring-rose-500',
        'outline' => 'border border-slate-300 bg-white text-slate-800 hover:bg-slate-50 focus-visible:ring-indigo-500',
        'ghost' => 'bg-transparent text-indigo-700 hover:bg-indigo-50 focus-visible:ring-indigo-500',
    ];
    $buttonSizes = [
        'sm' => 'px-3 py-1.5 text-sm',
        'md' => 'px-4 py-2 text-sm',
        'lg' => 'px-5 py-2.5 text-base',
    ];
    $buttonClass = 'inline-flex items-center justify-center rounded-lg font-semibold transition focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-offset-2 disabled:cursor-not-allowed disabled:opacity-60'
        . ' ' . ($buttonVariants[$variant] ?? $buttonVariants['primary'])
        . ' ' . ($buttonSizes[$size] ?? $buttonSizes['md']);
@endphp

<button type="{{ $type }}" class="{{ $buttonClass }} {{ $class }}" @disabled($disabled)>{{ $slot ?? '' }}</button>
TEMPLATE,
            'components/card.php' => <<<'TEMPLATE'
@props(['title' => null, 'subtitle' => null, 'class' => ''])

<section class="overflow-hidden rounded-2xl border border-slate-200 bg-white text-slate-900 shadow-sm {{ $class }}">
    @if(isset($header) || $title !== null || $subtitle !== null)
        <header class="border-b border-slate-200 px-5 py-4">
            @if(isset($header))
                {{ $header }}
            @else
                @if($title !== null)<h2 class="text-lg font-semibold">{{ $title }}</h2>@endif
                @if($subtitle !== null)<p class="mt-1 text-sm text-slate-500">{{ $subtitle }}</p>@endif
            @endif
        </header>
    @endif
    <div class="p-5">{{ $slot ?? '' }}</div>
    @if(isset($footer))
        <footer class="border-t border-slate-200 px-5 py-4">{{ $footer }}</footer>
    @endif
</section>
TEMPLATE,
            'components/footer.php' => <<<'TEMPLATE'
@props(['text' => null, 'class' => ''])

<footer class="border-t border-slate-200 px-4 py-4 text-slate-600 {{ $class }}">
    <div class="mx-auto flex max-w-7xl flex-wrap justify-between gap-3">
        <div>{{ $slot ?? '' }}</div>
        @if($text !== null && $text !== '')
            <small class="text-slate-500">{{ $text }}</small>
        @endif
    </div>
</footer>
TEMPLATE,
            'components/input.php' => <<<'TEMPLATE'
@props(['name' => '', 'label' => null, 'type' => 'text', 'value' => '', 'placeholder' => '', 'help' => null, 'error' => null, 'required' => false, 'id' => null, 'class' => ''])

@php
    $fieldId = $id ?? $name;
    $stateClass = $error ? 'border-rose-500 focus:border-rose-500 focus:ring-rose-500' : 'border-slate-300 focus:border-indigo-500 focus:ring-indigo-500';
@endphp

<div class="space-y-1.5">
    @if($label !== null)
        <label class="block text-sm font-medium text-slate-800" for="{{ $fieldId }}">{{ $label }}@if($required)<span aria-hidden="true"> *</span>@endif</label>
    @endif
    <input id="{{ $fieldId }}" class="block w-full rounded-lg border bg-white px-3 py-2 text-slate-900 shadow-sm outline-none transition focus:ring-2 {{ $stateClass }} {{ $class }}" name="{{ $name }}" type="{{ $type }}" value="{{ $value }}" placeholder="{{ $placeholder }}" aria-invalid="{{ $error ? 'true' : 'false' }}" @if($error) aria-describedby="{{ $fieldId }}-error" @elseif($help) aria-describedby="{{ $fieldId }}-help" @endif @required($required)>
    @if($error)
        <p class="text-sm text-rose-700" id="{{ $fieldId }}-error">{{ $error }}</p>
    @elseif($help)
        <p class="text-sm text-slate-500" id="{{ $fieldId }}-help">{{ $help }}</p>
    @endif
</div>
TEMPLATE,
            'components/nav-link.php' => <<<'TEMPLATE'
@props(['href' => '#', 'active' => false, 'class' => ''])

<a href="{{ $href }}" class="inline-flex rounded-lg px-3 py-2 text-sm font-medium transition{{ $active ? ' bg-indigo-50 text-indigo-700' : ' text-slate-600 hover:bg-slate-100 hover:text-slate-900' }} {{ $class }}" @if($active) aria-current="page" @endif>{{ $slot ?? '' }}</a>
TEMPLATE,
            'components/navbar.php' => <<<'TEMPLATE'
@props(['brand' => 'Ace', 'href' => '/', 'class' => ''])

<header class="border-b border-slate-200 bg-white text-slate-900 {{ $class }}">
    <nav class="mx-auto flex max-w-7xl flex-wrap items-center justify-between gap-4 px-4 py-3" aria-label="Main navigation">
        <a class="font-bold text-slate-900 no-underline" href="{{ $href }}">{{ $brand }}</a>
        <div class="flex flex-wrap items-center gap-1">{{ $slot ?? '' }}</div>
        @if(isset($actions))
            <div class="flex flex-wrap items-center gap-2">{{ $actions }}</div>
        @endif
    </nav>
</header>
TEMPLATE,
            'components/textarea.php' => <<<'TEMPLATE'
@props(['name' => '', 'label' => null, 'value' => '', 'placeholder' => '', 'rows' => 4, 'help' => null, 'error' => null, 'required' => false, 'id' => null, 'class' => ''])

@php
    $fieldId = $id ?? $name;
    $stateClass = $error ? 'border-rose-500 focus:border-rose-500 focus:ring-rose-500' : 'border-slate-300 focus:border-indigo-500 focus:ring-indigo-500';
@endphp

<div class="space-y-1.5">
    @if($label !== null)
        <label class="block text-sm font-medium text-slate-800" for="{{ $fieldId }}">{{ $label }}@if($required)<span aria-hidden="true"> *</span>@endif</label>
    @endif
    <textarea id="{{ $fieldId }}" class="block w-full rounded-lg border bg-white px-3 py-2 text-slate-900 shadow-sm outline-none transition focus:ring-2 {{ $stateClass }} {{ $class }}" name="{{ $name }}" rows="{{ $rows }}" placeholder="{{ $placeholder }}" aria-invalid="{{ $error ? 'true' : 'false' }}" @if($error) aria-describedby="{{ $fieldId }}-error" @elseif($help) aria-describedby="{{ $fieldId }}-help" @endif @required($required)>{{ $value }}</textarea>
    @if($error)
        <p class="text-sm text-rose-700" id="{{ $fieldId }}-error">{{ $error }}</p>
    @elseif($help)
        <p class="text-sm text-slate-500" id="{{ $fieldId }}-help">{{ $help }}</p>
    @endif
</div>
TEMPLATE,
        ];
    }
}