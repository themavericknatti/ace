# Ace Blade — Views (VS Code extension)

Colourful syntax highlighting and snippets for **Ace PHP MVC** view templates.

## What it does

- **Works automatically in your existing `views/**/*.php` files** — an injection grammar colours Ace directives, `{{ }}` echoes, `{!! !!}` raw echoes, and `{{-- --}}` comments inside regular PHP/HTML files. Your normal PHP highlighting stays intact.
- **Dedicated `ace-blade` language** for `.ace` and `.ace.php` files.
- **Snippets** for `@extends`, `@section`, `@foreach`, `@forelse`, `@component`, `@props`, `@push`, `@once`, `@class`, `@error`, `@can`, `@csrf`, forms, and more.
- **Smart indentation** between block directives and their closing directives.
- **No runtime dependencies, no telemetry.**

## Install (local build)

Build the `.vsix` (already generated next to this README):

```bash
python tools/vscode-ace-blade/build_vsix.py
```

Install it into VS Code:

```bash
code --install-extension tools/vscode-ace-blade/ace-blade-0.1.0.vsix
```

Or in VS Code: **Extensions → … → Install from VSIX…** and pick the file.

Then reload VS Code. Open any `views/**/*.php` file — directives should now be bright and readable.

## Using `.ace` files

New templates can use the `.ace` extension and get the full `ace-blade` language automatically. Or force a language on any file with **Change Language Mode** (`Ctrl+K M`).

## Snippets

Type `@` followed by a directive name in a view:

| Prefix | Inserts |
|--------|---------|
| `@extends` | `@extends('layouts/main')` |
| `@section` | `@section('content') … @endsection` |
| `@if` / `@ifelse` | `@if(…) … @endif` / `@if … @else … @endif` |
| `@foreach` / `@forelse` | loops (with `$loop` metadata) |
| `@component` / `@props` / `@slot` | components and slots |
| `@push` / `@once` | layout stacks and one-time blocks |
| `@class` / `@style` | conditional attributes |
| `@error` / `@can` / `@csrf` / `@form` | validation, authorization, forms |
| `@dd` | interactive Ace debug dump |

## Keeping views in sync

Pair the extension with the framework linter:

```bash
php ace view:lint          # checks views/ for unbalanced directives
php ace view:lint --json   # machine-readable output for CI
```

## Syntax scopes

The grammar uses standard TextMate scopes (`keyword.control.directive.ace`,
`meta.embedded.ace.echo`, `comment.block.ace`, etc.), so it adapts to any
VS Code colour theme.
