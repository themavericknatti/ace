# ⚡ Ace Core Framework (`acex/core`)

[![Latest Stable Version](https://img.shields.io/packagist/v/acex/core.svg?style=flat-square)](https://packagist.org/packages/acex/core)
[![Total Downloads](https://img.shields.io/packagist/dt/acex/core.svg?style=flat-square)](https://packagist.org/packages/acex/core)
[![PHP Version](https://img.shields.io/badge/php-%3E%3D%208.2-blue.svg?style=flat-square)](https://php.net)
[![License: MIT](https://img.shields.io/badge/License-MIT-green.svg?style=flat-square)](LICENSE)

**Ace Core** is the high-performance, lightweight engine and library powering the **Ace PHP MVC Framework**. Inspired by modern PHP architecture patterns (Laravel, Symfony), it delivers enterprise capabilities without framework bloat:

- 🚀 **Zero Heavy Bloat**: Ultra-fast execution with minimal memory footprint.
- 🛡️ **Next-Gen Web Application Firewall (WAF)**: Built-in 8-layer security shield protecting against SQLi, RCE, XSS, Path Traversal, and Scanners.
- 🔒 **Airtight PHP2Shell Defense**: Complete mitigation for Windows CGI Argument Injection (CVE-2024-4577), soft-hyphen bypasses, and disguised web shell uploads.
- ⚡ **Future-Proof PHP 8.2 to 8.5+ Ready**: 100% compliant with PHP 8.2, 8.3, 8.4, and 8.5+ without deprecation warnings.
- 🧩 **Robust IoC / Dependency Injection Container**: Auto-wiring, singleton binding, and service locator patterns.
- 🌐 **Fluent HTTP Client**: Zero-dependency wrapper for consuming REST APIs with retry, bearer tokens, and JSON dot-notation parsing.
- 🗂️ **Unified Storage & Disks**: Driver-based filesystem abstraction (`local`, `public`, extensible to S3/R2).
- 🗄️ **ActiveRecord ORM with Soft Deletes & Nested Transactions**: Fluent queries, `withTrashed()`, `onlyTrashed()`, and savepoint-aware transactions.
- 🛡️ **Defensive Security & Validation**: Strict request validation via `FormRequest`, XSS sanitization, CSRF protection, and API key management.
- 🔐 **Policies & Gate Authorization**: Auto-discovered model policies (`app/Policies`), `Gate::allows/authorize`, `@can` view directives, route middleware, and controller/FormRequest helpers.
- ⚡ **Ace Live Interactions**: Lightweight, opt-in `data-ace-*` requests that swap server-rendered HTML into a target without a page reload, with GET/POST/PUT/PATCH/DELETE, CSRF support, lifecycle events, and optional navigation history.
- 🧱 **Model-Driven Cross-Platform Schema**: Fluent `Blueprint` definitions compiling to MySQL/SQLite/PostgreSQL, live schema diff/check, safe sync, derived casts/validation, and `schema:check`/`schema:sync`/`schema:sql` CLI commands.
- 🎨 **Multi-Template Presentation Layer**: Ace’s compiled view engine includes `@extends`/`@section`, components + `@props` + slots, a ready-made Tailwind/Bootstrap/Ace UI component kit, `@push`/`@stack`/`@once`, `$loop` metadata, `@class`/`@style`/`@json`, `@vite` (+ `@viteReactRefresh`), app-registered compiler directives, content-aware atomic cache, `view:lint`, and a VS Code highlighting/snippets extension.
- 🌍 **Localization**: File-based translations (`lang/{locale}/*.php`, `lang/{locale}.json`) with fallback locale, `:placeholder` replacement, `trans()`/`lang()` helpers, and `@lang`.
- ⏰ **Task Scheduler**: Cron-style scheduled tasks (`routes/console.php`) with fluent frequencies, `when()` guards, overlap locks, `php ace schedule:run` and `schedule:list`.
- 📦 **Background Job Queue**: File/Database-backed worker queues for asynchronous background task execution.
- 💳 **Unified Payments Engine**: Driver-based payment gateway integration (Paystack, Stripe, Flutterwave).
- 🔁 **API Idempotency Manager**: Mutation deduplication and duplicate-request protection for modern API backends.
- 🛣️ **API Routing & Testing**: Explicit route/model binding, configurable API pagination limits, and an in-process HTTP test client that runs the normal middleware pipeline.
- 📊 **Reporting-Ready QueryBuilder**: `groupBy`, `having`, aggregates, `pluck`, atomic increments, row-level locking, `whereHas`/`withCount`, subqueries/joins, `chunkById`/`cursor`/`lazy`, and full-table mutation protection.
- 📝 **Enterprise Observability**: Structured JSON logging, request correlation IDs (`X-Request-Id`), health checks, production config caching, and development-only Spark request waterfalls, real cache hit/miss counts, redacted slow-query diagnostics, browser errors/API statuses, recent-request comparisons, and live reload.
- ⚡ **Application Cache**: Dependency-free file cache with TTL, `remember()`, atomic writes, increment support, tag-based invalidation (`Cache::tags()`), bounded self-cleaning (`Cache::prune()`), and drop-in **Redis** switch (`CACHE_DRIVER=redis`).
- 🏎️ **Built-In Performance Defaults**: Persistent PDO connections, prepared statement caching, cross-request schema cache, `Model::insertMany()`, lean `getArrays()`/`raw()` reads, default timestamp skipping (`->withTimestamps()` to opt in), `DB_LAZY`, smart web/API `Session`, and `HealthCheck::opcacheStatus()`.
- 🔍 **Framework Compiler & Dev Overlay**: Fast incremental analyzer (`php ace compile`, `--wait`, `--prod`, `compile:watch`) checking syntax, PSR-4, routes, views, models, unused/undefined variables, unreachable code, duplicate keys, and security — paired with isolated Shadow DOM **Compiler Overlay** and **Speed Tracker** widgets featuring **Spark**.

---

## 📦 Installation

Install `acex/core` via [Composer](https://getcomposer.org/):

```bash
composer require acex/core
```

---

## 📋 Requirements

- **PHP**: `^8.2` or higher
- **Extensions**:
  - `pdo` (`pdo_mysql`, `pdo_sqlite`, or `pdo_pgsql`)
  - `curl`
  - `json`

---

## 🏗️ Core Architecture Overview

Ace Core organizes framework responsibilities into decoupled, reusable modules under the `Ace\` namespace:

| Module | Core Classes | Purpose |
| :--- | :--- | :--- |
| **Kernel & Container** | `Ace\Application`, `Ace\Container` | Application bootstrap lifecycle and dependency injection. |
| **HTTP & Routing** | `Ace\Router`, `Ace\Route`, `Ace\Request`, `Ace\Response`, `Ace\Exceptions\HttpException`, `Ace\HttpTestClient` | RESTful routing, explicit parameter binding, route groups, abortable HTTP errors, responses, and in-process application tests. |
| **HTTP Client** | `Ace\Http`, `Ace\HttpResponse` | Fluent REST client for consuming external web services and APIs. |
| **Storage & Disks** | `Ace\Storage`, `Ace\Storage\LocalStorageDriver` | Driver-based filesystem abstraction with public/local disks and URLs. |
| **Database & ORM** | `Ace\Database`, `Ace\Model`, `Ace\QueryBuilder`, `Ace\Relations\*`, `Ace\Schema` | PDO abstraction, Soft Deletes, savepoint transactions, relationships, and cross-platform schema blueprints/checks. |
| **Validation** | `Ace\Validator`, `Ace\FormRequest` | Strict input validation rules, custom error messages, and payload sanitization. |
| **Presentation** | `Ace\View`, `Ace\ViewData`, `Ace\ViewLoop`, `Ace\HtmlString`, `Ace\ViewLinter`, `Ace\TemplateManager`, `Ace\Ui\*` | Template compilation, layouts/components/stacks, `$loop`, safe escaping, Ace Live partial requests, interactive debug/error UI, dev Speed Tracker, and Compiler Overlay. |
| **Compiler** | `Ace\FrameworkCompiler` | Incremental static analysis for PHP syntax, PSR-4, routes, views, models, variables, and security (`php ace compile` / `compile:watch`). |
| **Queue & Worker** | `Ace\Queue`, `Ace\QueueWorker`, `Ace\Job` | Asynchronous task queues, worker daemon processing, and failure handling. |
| **Payments** | `Ace\Payment`, `Ace\Payments\*` | Unified payment driver abstraction for multiple gateways. |
| **Security & Firewall** | `Ace\Firewall`, `Ace\Middlewares\FirewallMiddleware`, `Ace\Guard`, `Ace\XssSanitizer` | Built-in WAF, CVE-2024-4577 / PHP2Shell armor, IP auto-banning, input & XSS sanitization. |
| **Auth & Sessions** | `Ace\ApiKey`, `Ace\Hash`, `Ace\Session`, `Ace\Gate`, `Ace\Policy` | Session handling, password hashing, API authentication, and policy-based authorization. |
| **Utilities** | `Ace\Collection`, `Ace\Paginator`, `Ace\Logger`, `Ace\Mail` | Fluent collections, data pagination, logging, and transactional email. |

---

## 💡 Quick Start Examples

### 1. Fluent HTTP Client (`Ace\Http`)

Consume third-party REST APIs cleanly without curl boilerplate:

```php
use Ace\Http;

// GET with query parameters
$response = Http::get('https://api.github.com/users/octocat');

// POST with Bearer token, JSON payload, and automatic retries
$response = Http::withToken('secret-api-token')
    ->timeout(10)
    ->retry(3, sleepMs: 100)
    ->post('https://api.example.com/orders', [
        'item_id' => 42,
        'quantity' => 2,
    ]);

if ($response->successful()) {
    $orderId = $response->json('data.order.id');
}
```

Global helper: `http()->withToken(...)->get(...)`.

---

### 2. Unified Filesystem Storage (`Ace\Storage`)

Store, retrieve, and generate URLs for files effortlessly:

```php
use Ace\Storage;

// Store on default local disk (storage/app)
Storage::put('reports/monthly.pdf', $pdfBinary);
$exists = Storage::exists('reports/monthly.pdf');
$content = Storage::get('reports/monthly.pdf');

// Store on public disk (storage/app/public) with accessible URL
Storage::disk('public')->put('avatars/user_1.png', $imageBinary);
$url = Storage::disk('public')->url('avatars/user_1.png'); // Returns: /storage/avatars/user_1.png
```

Global helper: `storage('public')->put(...)`.

---

### 3. Soft Deletes & Database Transactions

```php
use Ace\Model;
use Ace\Database;

class Article extends Model
{
    protected static string $table = 'articles';
    protected bool $softDelete = true; // Enables soft delete support
}

// 1. Soft delete and restoration
$article = Article::find(1);
$article->delete();                  // Sets deleted_at = now()
$article->trashed();                 // Returns true
$article->restore();                 // Restores deleted_at = null

// 2. Querying soft deleted records
$activeOnly  = Article::all();                    // Automatically excludes soft-deleted
$withDeleted = Article::withTrashed()->get();      // Includes soft-deleted
$onlyDeleted = Article::onlyTrashed()->get();      // Returns ONLY soft-deleted

// 3. Savepoint-Aware Database Transactions
Database::run(function () {
    $user = User::create(['name' => 'John']);
    Profile::create(['user_id' => $user->id, 'bio' => 'Hello']);
});
// or via global helper:
db_transaction(fn() => ...);
```

---

### 4. Database Partitioning, Multi-Connection & Legacy Schema Migration

Ace provides dynamic multi-database routing, sharded/partitioned table targeting, and full legacy schema support:

```php
use Ace\Database;
use Ace\Model;

// 1. Dynamic Multi-Connection / Database Sharding
Database::addConnection('tenant_uk', [
    'driver' => 'mysql',
    'host' => '127.0.0.1',
    'database' => 'tenant_uk_db',
    'username' => 'root',
    'password' => '',
]);

// Route model queries to another database connection dynamically:
$orders = Order::onConnection('tenant_uk')->where('status', 'paid')->get();

// 2. Table Partitioning (Time-based or Regional Sharding)
// Dynamically targets table 'orders_2026_q1':
$q1Orders = Order::partition('2026_q1')->where('amount', '>', 500)->get();

// Or target arbitrary table names at runtime:
$archive = Order::onTable('orders_archive')->get();

// 3. Relationships Inherit Parent Connection Automatically
$user = User::onConnection('tenant_uk')->find(1);
// Automatically executes on 'tenant_uk' connection:
$posts = $user->posts(); 

// 4. Legacy Schema Adaptation (Custom keys & non-standard conventions)
class LegacyMember extends Model
{
    protected static string $table = 'tbl_member_master';
    protected static string $primaryKey = 'member_guid';
    public static bool $incrementing = false; // String / UUID / Alphanumeric keys
    public static bool $timestamps = false;   // Disable default created_at / updated_at
}
```

---

### 5. Modern Vite & Template Directives

In your Blade templates (`views/**/*.php`):

```html
<head>
    <!-- Automatic Vite HMR in development & production manifest loading -->
    @viteReactRefresh
    @vite('resources/css/app.css', 'resources/js/app.js')
</head>
<body>
    <form method="POST" action="/profile">
        @csrf

        <!-- Clean boolean attribute directives -->
        <input type="checkbox" name="notifications" @checked($user->wants_notifications)>
        
        <select name="role">
            <option value="user" @selected($user->role === 'user')>User</option>
            <option value="admin" @selected($user->role === 'admin')>Admin</option>
        </select>

        <button type="submit" @disabled($user->is_suspended)>Save</button>
    </form>
</body>
```

#### New: expressive views, stacks, components & linting

```html
@extends('layouts/main')

@section('content')
    @forelse($products as $product)
        <article class="@class(['card', 'is-new' => $product->isNew()])">
            <h2>{{ $product->name }}</h2>
            <span>{{ $loop->iteration }} / {{ $loop->count }}</span>
        </article>
    @empty
        <p>No products yet.</p>
    @endforelse
@endsection

@push('scripts')
    <script>window.catalog = @json($catalog);</script>
@endpush
```

- `@props(['type' => 'info'])` declares component defaults; `$slot` and named `@slot('header')` work inside components.
- `@once` prevents duplicate script inclusion when partials are rendered repeatedly.
- `View::share('key', $value)` and `View::composer('layouts/*', ...)` inject shared data.
- `{{ $value }}` escapes strings, arrays, enums, and `Stringable` objects safely; wrap trusted HTML in `Ace\HtmlString` or `html('...')`.
- `@includeFirst(['admin/nav', 'nav'])` includes the first view that exists.
- `@lang('messages.welcome', ['app' => 'Ace'])` translates with the active locale (`lang/{locale}/*.php`).
- `php ace view:lint [path] [--json]` checks templates for unbalanced/duplicate directives.

#### Ready-made UI component kit

Install reusable navbar, footer, button, badge, alert, card, input, textarea, and navigation-link templates in the style your app uses:

```bash
php ace ui:install                              # Ace-default styles
php ace ui:install tailwind                     # Tailwind utility classes
php ace ui:install bootstrap                    # Bootstrap 5 classes
```

Every preset exposes the same component names and props:

```php
@component('components/ui/button', ['variant' => 'primary', 'size' => 'lg'])
    Save changes
@endcomponent

@component('components/ui/alert', ['type' => 'success', 'title' => 'Saved'])
    Your changes are ready.
@endcomponent

@component('components/ui/navbar', ['brand' => config('app.name', 'Ace'), 'href' => '/'])
    @component('components/ui/nav-link', ['href' => '/dashboard', 'active' => true])Dashboard@endcomponent
    @slot('actions')
        @component('components/ui/button', ['variant' => 'outline'])Sign in@endcomponent
    @endslot
@endcomponent

@component('components/ui/card', ['title' => 'Profile'])
    Account details
    @slot('footer')Updated just now@endslot
@endcomponent
```

The preset templates are bundled in Ace's `src/Ui` core and copied into the skeleton only when the command runs. It creates files under `views/components/ui/` and does not replace existing files unless `--force` is passed. The `ace` preset also installs `public/assets/css/ace-ui.css`; link it from your layout with `<link rel="stylesheet" href="<?= e(asset('css/ace-ui.css')) ?>">` so the URL follows the current host and app subdirectory. Ace has its own deep-teal, citrus-lime, and warm-coral palette—not Bootstrap or Tailwind's default look—with gradient buttons, lifted cards, glowing focus rings, and animated hover/press states. Motion is subtle and automatically reduced for visitors who prefer reduced motion; the fields are fluid and navbar/footer content wraps on narrow screens. Tailwind and Bootstrap presets install component markup/classes only—Tailwind does not create a stylesheet—and can use `@css('tailwind')` or `@css('bootstrap')` (or the matching framework directives) in your layout. The kit wraps content but does not provide a collapsible mobile menu or a complete page grid. See [GUIDE.md](GUIDE.md) for all props, form validation examples, responsive-layout details, and update behavior.

#### Vite asset pipeline

`config/vite.php` (or `.env`) controls the pipeline: `VITE_BUILD_DIR`, `VITE_MANIFEST`, `VITE_ASSETS_URL` (CDN prefix), `VITE_DEV_URL`, `VITE_ENTRIES` (default entrypoints so `@vite` can be called bare), `VITE_REACT_REFRESH`, and `VITE_NONCE` (CSP nonce; also `View::setViteNonce($nonce)`). A manifest entry that is missing throws `Ace\Exceptions\ViteManifestException` instead of silently rendering nothing.
- **VS Code**: build and install the local extension for template highlighting, snippets, offline docs, and view-file navigation:
  ```bash
  python tools/vscode-ace-blade/build_vsix.py
  code --install-extension tools/vscode-ace-blade/ace-blade-0.2.2.vsix --force
  ```
  After installation, run **Developer: Reload Window**. The Command Palette includes **Ace: Open Framework Guide**, **Ace: Open Framework README**, **Ace: Open View Template**, and **Ace: Reveal Views Folder**.

---

### API Routing, Pagination & In-Process HTTP Tests

Bind a route parameter to a model using its primary key or a chosen field such as a slug:

```php
use App\Models\Book;

$router->get('/api/books/{book}', fn(Book $book) => $book->toArray())
    ->bind('book', Book::class, 'slug');
```

`paginate()` can read the page and page-size query parameters, apply a default, and cap the requested size. These defaults are optional and can live in `config/api.php`:

```php
return [
    'pagination' => [
        'default_per_page' => 20,
        'max_per_page' => 100,
        'page_parameter' => 'page',
        'per_page_parameter' => 'per_page',
    ],
];
```

Then query using the configured values:

```php
$books = Book::query()->paginate(); // e.g. reads ?page=2&per_page=30
```

Test a route through the application and its middleware without starting a web server:

```php
$response = $app->test()->postJson('/api/books', ['title' => 'A Framework Guide']);

$response->assertStatus(201)
    ->assertJsonPath('data.title', 'A Framework Guide');
```

Use the global `abort()` helper to stop a route with an HTTP error. Ace renders
the normal HTML error page for browser requests and a JSON error for API
requests; use `ApiException` when an API needs the richer Problem Details format.

```php
if ($book === null) {
    abort(404, 'The requested book was not found.');
}
```

In development HTML pages, Spark Page Insights shows route and middleware timings, template-render and compiler time, cache hits/misses, redacted slow SQL, and browser errors/API response statuses. Ace Live fragment actions skip compiler refresh work, unchanged compiler reports are reused, and the reload probe checks lightweight file metadata rather than reading every file on each poll. Persistent PDO connections are respected when explicitly configured; query timing is unavailable for those handles. See [GUIDE.md](GUIDE.md) for privacy details, switches, custom resolvers, test-client methods/assertions, and pagination configuration.

---

### Ace Live: lightweight partial-page requests

Install the small browser script only when a project wants it:

```bash
php ace live:install
```

Include it in a layout with `@aceLive`. Put the CSRF meta tag in the document
`<head>`. A link can fetch a route and replace a specific container; forms and
buttons can do the same for mutations:

```html
<a href="/posts/7/preview" data-ace-get data-ace-target="#post-preview">Preview</a>
<section id="post-preview"></section>

<button type="button" data-ace-post="/posts/7/like" data-ace-target="#like-count">Like</button>
<span id="like-count">0</span>
```

Return a small HTML fragment from the route; Ace Live swaps that fragment into
the target. It also supports `data-ace-put`, `data-ace-patch`, and
`data-ace-delete`, `data-ace-confirm`, and swap modes such as `outer`,
`beforeend`, and `text`. It sends same-origin requests, carries CSRF tokens, and
marks them with `X-Ace-Request: fragment` so a controller can return a partial
view via `$request->isFragmentRequest()`. Successful JSON API responses are
available as parsed `event.detail.data` and are never inserted as HTML by
default. Without the script, ordinary links and forms retain their normal
browser behavior. Add `data-ace-navigate` to a GET link with a stable
`data-ace-target` to opt into URL/title updates, Back/Forward fragment loading,
and scroll restoration; provide the title with the `X-Ace-Title` response
header. Add `data-ace-loading="#target"` to a hidden indicator to show it while
that target is loading, or use `data-ace-poll="5s"` with a GET target for
visibility-aware periodic refreshes. Ordinary GET fragments and mutation
requests do not create history entries. See [GUIDE.md](GUIDE.md) for loading
states, polling, navigation, a database-backed counter, and form/delete usage.

For stateful PHP interactions, register a component endpoint with
`$router->liveComponent('/live/counter', Counter::class)` and render it with
`live_component(Counter::class, $props, 'counter-main')`. Components extend
`Ace\LiveComponent`, declare JSON-safe `$state` and an explicit `$actions`
allow-list, and can use container-injected services or models in their action
methods. Component forms carry signed state and CSRF data; normal links and
forms remain ordinary PHP/browser requests unless they use an Ace Live method
attribute. See [GUIDE.md](GUIDE.md) for a complete example and security notes.
This skeleton demonstrates the component on the home page and at `/live-demo`;
the browser script is included only by those two pages. Route registration
defers component loading until a component is rendered or called, so unrelated
routes do not instantiate it or load its component template.

---

### 7. Built-in Web Application Firewall (`Ace\Firewall`)

Ace includes an out-of-the-box 8-layer security shield that inspects every request before it reaches routes or controllers:

```php
// Inspect request manually or configure rules
use Ace\Firewall;

Firewall::configure([
    'enabled' => true,
    'mode' => 'block',              // 'block' or 'monitor'
    'auto_ban' => true,             // Auto-ban IPs that trigger >= 3 attacks
    'max_threat_score' => 3,
    'ban_duration' => 900,          // 15 minutes
    'whitelist_ips' => ['127.0.0.1'],
]);

// Unban an IP:
Firewall::unban('203.0.113.195');
```

- **CVE-2024-4577 Mitigation (PHP2Shell)**: Intercepts Windows CGI argument injections and `%ad` soft-hyphen tampering.
- **Web Shell Upload Armor**: Blocks executable scripts (`.php*`, `.phtml`, `.phar`, `.htaccess`), double extensions, and scans file headers for embedded PHP code.
- **SQLi & RCE Defense**: Automatically blocks `UNION SELECT`, time-based injections, chained bash/powershell commands, and reverse shell triggers.

---

## 🧪 Testing

Ace Core includes a comprehensive PHPUnit test suite:

```bash
composer test
```

---

## 📚 Complete Framework Guide

For exhaustive documentation on framework architecture, data flows, coding standards, and best practices, see [GUIDE.md](GUIDE.md).

---

## 🤝 Contributing & License

Contributions, bug reports, and pull requests are welcome on [GitHub](https://github.com/themavericknatti/ace-core).

The Ace Core Framework is open-sourced software licensed under the [MIT License](LICENSE).
