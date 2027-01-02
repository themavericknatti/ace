# Ace PHP MVC Framework — AI & Developer Guide

> **PURPOSE OF THIS FILE**: This document is the single source of truth for how the
> Ace Framework operates. It defines the standard architecture, data flow, naming
> conventions, file structure, and code patterns that MUST be followed by both
> human developers and AI/agentic coding assistants when building applications
> with this framework. **AI agents MUST read and follow this guide before generating
> any code**, even if the user's prompt does not explicitly mention it.

---

## Table of Contents

1. [Architecture Overview](#1-architecture-overview)
2. [Directory Structure](#2-directory-structure)
3. [Standard Data Flow](#3-standard-data-flow)
4. [Layer Responsibilities](#4-layer-responsibilities)
5. [Routing](#5-routing)
6. [Controllers](#6-controllers)
7. [FormRequest & Validation](#7-formrequest--validation)
8. [Models](#8-models)
9. [Repositories](#9-repositories)
10. [Services](#10-services)
11. [Views & Templates](#11-views--templates)
12. [Response Patterns](#12-response-patterns)
13. [Middleware](#13-middleware)
14. [Events & Listeners](#14-events--listeners)
15. [Database & Migrations](#15-database--migrations)
16. [CLI Commands](#16-cli-commands)
17. [Naming Conventions](#17-naming-conventions)
18. [Enterprise Example: Full Feature](#18-enterprise-example-full-feature)
19. [API-First Development & Frontend Integration](#19-api-first-development--frontend-integration)
20. [Background Job Queue](#20-background-job-queue)
21. [ActiveRecord Relationships](#21-activerecord-relationships)
22. [Interactive Console (Tinker)](#22-interactive-console-tinker)
23. [Multi-Template Presentation Layer](#23-multi-template-presentation-layer)
24. [API Idempotency & Mutation Deduplication](#24-api-idempotency--mutation-deduplication)
25. [Multi-Gateway Payments & Webhook Idempotency](#25-multi-gateway-payments--webhook-idempotency)
26. [Enterprise Operations, Querying & Caching](#26-enterprise-operations-querying--caching)
27. [Authorization: Policies & Gate](#27-authorization-policies--gate)
28. [Schema & Model-Driven Databases](#28-schema--model-driven-databases)
29. [Debug Dump UI & Error Pages](#29-debug-dump-ui--error-pages)
30. [Database Performance & Fast Queries](#30-database-performance--fast-queries)
31. [Runtime, Boot & Cache Optimizations](#31-runtime-boot--cache-optimizations)
32. [Framework Compiler & Dev Speed Tracker](#32-framework-compiler--dev-speed-tracker)
33. [Built-In Utility Helpers](#33-built-in-utility-helpers)
34. [HTTP Tests, Route Binding & API Pagination](#34-http-tests-route-binding--api-pagination)
35. [Ace Live Partial Requests](#35-ace-live-partial-requests)

---



## 1. Architecture Overview

Ace follows a **layered MVC + Service + Repository** architecture designed for
enterprise-scale PHP applications while remaining simple to understand:

```
Request → Route → Middleware → Controller → FormRequest (Validation)
                                    ↓
                               Service (Business Logic)
                                    ↓
                            Repository (Data Access)
                                    ↓
                               Model (Database)
                                    ↓
                          Response (View or JSON)
```

**Key Principles:**
- **Separation of Concerns**: Each layer has ONE job. Controllers don't query databases. Models don't contain business logic. Services don't render views.
- **Thin Controllers**: Controllers orchestrate — they call services, pass validated data, and return responses. No business logic inside controllers.
- **Fat Services**: All business logic, calculations, and multi-step workflows live in Service classes.
- **Repository Pattern**: All database queries and data access go through Repository classes, never directly in Controllers or Services.
- **Validated Input**: All user input is validated before it reaches any Service or Repository. Use FormRequest classes or `$this->validate()` in controllers.

---

## 2. Directory Structure

```
project-root/
├── app/                        # Application code (developer writes here)
│   ├── Controllers/            # HTTP Controllers
│   ├── Models/                 # ActiveRecord Models (database tables)
│   ├── Services/               # Business logic layer
│   ├── Repositories/           # Data access abstraction layer
│   ├── Requests/               # FormRequest validation classes
│   ├── Policies/               # Authorization policies (Gate / Policy)
│   ├── Middlewares/            # Custom middleware classes
│   ├── Actions/                # Single-purpose action classes
│   ├── Events/                 # Event classes
│   └── Listeners/              # Event listener classes
├── config/
│   ├── app.php                 # Application configuration
│   ├── cors.php                # Cross-Origin Resource Sharing (React/Next/Nuxt)
│   ├── database.php            # Database configuration
│   └── settings.json           # Dynamic runtime settings
├── migrations/                 # Database schema migrations
├── seeds/                      # Database seeders
├── public/                     # Web server document root
│   ├── assets/                 # CSS, JS, images
│   ├── uploads/                # User-uploaded files
│   ├── .htaccess               # URL rewrite rules
│   └── index.php               # Single entry point (front controller)
├── routes/
│   ├── web.php                 # Web routes (HTML views)
│  └── api.php                 # API routes (/api prefix, CORS, API key auth by default)
├── src/                        # Core Ace Framework source (DO NOT MODIFY)
├── storage/                    # Logs, compiled views cache
├── tests/                      # PHPUnit test suites
│   ├── Feature/                # Integration/feature tests
│   └── Unit/                   # Unit tests
├── views/                      # Blade-like view templates
│   ├── layouts/                # Layout templates (main.php, admin.php, etc.)
│   ├── components/             # Reusable component partials
│   ├── errors/                 # Error pages (404.php, 500.php, 503.php)
│   └── [feature]/              # Feature-specific views (users/, products/, etc.)
├── .env                        # Environment variables (never commit)
├── .env.example                # Environment template
├── ace                         # CLI command runner
├── composer.json               # Dependencies & PSR-4 autoloading
└── GUIDE.md                    # THIS FILE — Framework guide
```

**PSR-4 Autoloading Namespaces:**
- `App\` → `app/` (Controllers, Models, Services, Repositories, Requests, etc.)
- `Ace\` → `src/` (Core framework — do not modify)

---

## 3. Standard Data Flow

### Web Request (HTML Form Submission)
```
1. Browser sends POST /users
2. Router matches route → UserController@store
3. Middleware runs (CSRF, Auth, etc.)
4. Controller calls FormRequest OR $this->validate() to validate input
5. Controller passes validated data to UserService
6. UserService executes business logic, calls UserRepository
7. UserRepository uses User Model to persist data
8. Controller redirects with flash message OR renders view
```

### API Request (JSON)
```
1. Client sends POST /api/users with JSON body
2. Router matches route → UserController@store
3. Middleware runs (Auth, RateLimit, etc.)
4. Controller validates input
5. Controller passes to Service → Repository → Model
6. Controller returns JSON response via $this->json() or $this->success()
```

### Read/Display Flow
```
1. GET /users → UserController@index
2. Controller calls UserService or UserRepository to fetch data
3. Repository returns paginated Paginator instance
4. Controller passes data to view: return $this->render('users/index', ['users' => $users])
5. View renders with @foreach, @paginate, {{ }} directives
```

---

## 4. Layer Responsibilities

| Layer | Location | Responsibility | Does NOT Do |
|-------|----------|---------------|-------------|
| **Route** | `routes/web.php` | Maps URL → Controller method | Logic, validation, queries |
| **Middleware** | `app/Middlewares/` | Auth checks, CSRF, rate limiting | Business logic, rendering |
| **Policy / Gate** | `app/Policies/` + `Ace\Gate` | Who can do what on a model (`update`, `delete`, ...) | Business logic, DB queries, rendering |
| **Controller** | `app/Controllers/` | Orchestrates request → response | Direct DB queries, complex logic |
| **FormRequest** | `app/Requests/` | Validates & authorizes input | Business logic, DB operations |
| **Service** | `app/Services/` | Business logic, workflows, calculations | Direct DB queries, rendering |
| **Repository** | `app/Repositories/` | Data access, queries, CRUD | Business logic, validation |
| **Model** | `app/Models/` | Table mapping, relationships, rules, optional schema (`defineSchema`) | Business logic, rendering |
| **Schema** | `src/Schema/` + `Ace\Schema` | Cross-platform table creation, introspection, diff/check, safe sync | Business logic, authorization |
| **View** | `views/` | HTML rendering, template directives | Logic, DB queries, data mutation |

---

## 5. Routing

Routes are defined in `routes/web.php`. The `$router` variable is available automatically.

```php
use App\Controllers\UserController;
use App\Controllers\ProductController;

// Basic routes
$router->get('/', [HomeController::class, 'index'])->name('home');
$router->get('/about', [HomeController::class, 'about'])->name('about');

// RESTful routes with parameters
$router->get('/users', [UserController::class, 'index'])->name('users.index');
$router->get('/users/{id}', [UserController::class, 'show'])->name('users.show');
$router->post('/users', [UserController::class, 'store'])->name('users.store');
$router->put('/users/{id}', [UserController::class, 'update'])->name('users.update');
$router->delete('/users/{id}', [UserController::class, 'destroy'])->name('users.destroy');

// Single-action (invokable) controller
$router->get('/reports', ReportController::class);

// Middleware on routes
$router->get('/dashboard', [DashboardController::class, 'index'])
    ->name('dashboard')
    ->middleware([AuthMiddleware::class]);

// Route groups with shared prefix and middleware
$router->group('/account', function ($router) {
    $router->get('/profile', [ProfileController::class, 'edit'])->name('profile.edit');
    $router->put('/profile', [ProfileController::class, 'update'])->name('profile.update');
}, [AuthMiddleware::class]);

// Parameter constraints (inline or fluent)
$router->get('/users/{id:\d+}', [UserController::class, 'show'])->name('users.show');
$router->get('/posts/{slug}', [PostController::class, 'show'])
    ->where('slug', '[a-z0-9-]+')
    ->name('posts.show');
```

**Router behavior:**
- A controller extending `Ace\Controller` with a public `__invoke()` method can be registered directly by class name for a single-action route; injected request and route parameters work as they do for regular controller actions.
- Static routes use a direct hash lookup; dynamic routes are indexed by literal prefix before regex matching, keeping dispatch fast as route count grows.
- Controller and closure reflection metadata is cached after first dispatch to reduce repeated route invocation overhead.
- Inline constraints (`{id:\d+}`) and `->where('param', 'regex')` restrict parameter matching; optional parameters (`{slug?}`) are also supported with constraints.
- `HEAD` requests automatically fall back to the matching `GET` route when no explicit `HEAD` route exists.
- Register an explicit `HEAD` route with `$router->head('/health', $callback)` (takes precedence over the GET fallback).
- `php ace route:list` lists all registered routes; GET routes display `GET|HEAD` when using the implicit HEAD fallback. Filter with `--method=HEAD`, `--path=/api`, or output JSON with `--json`.
- Method mismatches return `405` with an `Allow` header; unmatched paths return `404`.

**JSON APIs:**
- JSON request bodies are available through `$request->getBody()` / `$request->all()` for every HTTP method, including vendor media types such as `application/merge-patch+json`.
- Use `$request->isJson()` to inspect the request body media type and `$request->expectsJson()` to check whether a JSON response is appropriate.
- Return a response value to set the status and headers without terminating the request:

```php
$router->post('/api/v1/articles', function (\Ace\Request $request, \Ace\Response $response) {
    return $response->jsonResponse(
        ['data' => $request->all()],
        201,
        ['Location' => '/api/v1/articles/42']
    );
});
```

Arrays and `JsonSerializable` route results continue to be encoded as JSON automatically. The existing `$response->json()` helper remains available for immediate output.

**OpenAPI 3.1: route metadata, export, and development docs:**
- Ace generates an OpenAPI 3.1 JSON document from `/api` routes and explicitly annotated routes, including path constraints, API-key middleware, and common string-based `FormRequest::rules()` without invoking route handlers or request constructors.
- Add metadata that cannot be inferred with `->openApi([...])`; supported operation fields include `summary`, `description`, `tags`, `operationId`, `parameters`, `requestBody`, `responses`, `security`, `deprecated`, and `externalDocs`.

```php
$router->post('/api/v1/users', [UserController::class, 'store'])
    ->openApi([
        'summary' => 'Create a user',
        'tags' => ['Users'],
        'responses' => [
            '201' => ['description' => 'User created'],
        ],
    ]);
```

- Export the complete document to `storage/openapi.json` with `php ace openapi:export`. Use `--path=/api` to filter routes, `--output=public/openapi.json` to select a file, or `--stdout` to print JSON.
- The interactive Swagger UI is disabled by default. To enable it in local development only, add `config/openapi.php`:

```php
<?php

return [
    'info' => ['title' => 'My API', 'version' => '1.0.0'],
    'docs' => ['enabled' => true], // /api/docs and /api/docs/openapi.json
];
```

The framework refuses to register these browser routes in production even if the option is enabled. Swagger UI assets load from the unpkg CDN when the development docs page is opened.

**URL Generation in Views:**
```php
route('users.show', $user->id)  // → /users/42
route('users.index')             // → /users
asset('css/style.css')           // → /assets/css/style.css
url('/custom/path')              // → http://domain.com/custom/path
```

For project CSS and JavaScript, put files under `public/assets/` and use `asset()` in the layout:

```php
<link rel="stylesheet" href="<?= e(asset('css/app.css')) ?>">
<script src="<?= e(asset('js/app.js')) ?>" defer></script>
```

`asset()` creates a same-origin URL and automatically keeps the app's mounted subdirectory (for example, `/ace/assets/css/app.css` in an XAMPP subfolder). It does not hard-code `APP_URL`, so changing domains, switching between HTTP and HTTPS, or using a local hostname does not leave asset links pointing at a different host. `APP_URL` remains useful for absolute canonical URLs via `url()`. For Apache/XAMPP, configure the site to serve the project's `public/` directory, or ensure the public front controller and rewrite rules are reachable; URL generation cannot work around a server-level `403` or a missing file.

---

## 6. Controllers

Controllers live in `app/Controllers/` and extend `Ace\Controller`.

**Generate:** `php ace make:controller User`

**Standard Controller Pattern:**
```php
<?php

namespace App\Controllers;

use Ace\Controller;
use Ace\Request;
use App\Services\UserService;
use App\Requests\StoreUserRequest;
use App\Requests\UpdateUserRequest;

class UserController extends Controller
{
    private UserService $userService;

    public function __construct()
    {
        $this->userService = new UserService();
    }

    // GET /users — List all users (paginated)
    public function index(Request $request): string
    {
        $users = $this->userService->getAllPaginated(
            perPage: $request->getInt('per_page', 15)
        );

        return $this->render('users/index', [
            'users' => $users,
            'title' => 'All Users',
        ]);
    }

    // GET /users/{id} — Show single user
    public function show(Request $request, string $id): string
    {
        $user = $this->userService->findById($id);

        return $this->render('users/show', [
            'user'  => $user,
            'title' => $user->name,
        ]);
    }

    // GET /users/create — Show creation form
    public function create(Request $request): string
    {
        return $this->render('users/create', [
            'title' => 'Create User',
        ]);
    }

    // POST /users — Store new user
    public function store(Request $request): void
    {
        // Option A: Inline validation
        $data = $this->validate([
            'name'     => 'required|min:2|max:100',
            'email'    => 'required|email|unique:users,email',
            'password' => 'required|min:8|confirmed',
            'role'     => 'required|in:admin,user,editor',
        ]);

        // Option B: FormRequest (preferred for complex forms)
        // $formRequest = new StoreUserRequest();
        // $data = $formRequest->validate();

        $this->userService->createUser($data);

        $this->redirect('/users', 302, [
            'success' => 'User created successfully!'
        ]);
    }

    // GET /users/{id}/edit — Show edit form
    public function edit(Request $request, string $id): string
    {
        $user = $this->userService->findById($id);

        return $this->render('users/edit', [
            'user'  => $user,
            'title' => 'Edit ' . $user->name,
        ]);
    }

    // PUT /users/{id} — Update existing user
    public function update(Request $request, string $id): void
    {
        $data = $this->validate([
            'name'  => 'required|min:2|max:100',
            'email' => "required|email|unique:users,email,{$id}",
            'role'  => 'required|in:admin,user,editor',
        ]);

        $this->userService->updateUser($id, $data);

        $this->redirect("/users/{$id}", 302, [
            'success' => 'User updated successfully!'
        ]);
    }

    // DELETE /users/{id} — Delete user
    public function destroy(Request $request, string $id): void
    {
        $this->userService->deleteUser($id);

        $this->redirect('/users', 302, [
            'success' => 'User deleted.'
        ]);
    }
}
```

**Controller Methods Available:**
| Method | Purpose |
|--------|---------|
| `$this->render($view, $params)` | Render a Blade-like view template |
| `$this->validate($rules)` | Validate input, auto-redirect on failure |
| `$this->json($data, $code)` | Return JSON response |
| `$this->success($msg, $data)` | Return `{status: "success", ...}` JSON |
| `$this->error($msg, $code)` | Return `{status: "error", ...}` JSON |
| `$this->redirect($url, $code, $flash)` | Redirect with optional flash data |
| `$this->back($code, $flash)` | Redirect back to previous page |

---

## 7. FormRequest & Validation

### Standalone Validator (in Controllers)
```php
$data = $this->validate([
    'name'     => 'required|min:2|max:100',
    'email'    => 'required|email|unique:users,email',
    'age'      => 'numeric|min:18',
    'role'     => 'required|in:admin,user',
    'password' => 'required|min:8|confirmed',
    'website'  => 'url',
    'bio'      => 'max:500',
]);
```

### FormRequest Classes (Recommended for Enterprise)

**Generate:** `php ace make:request StoreUser`

```php
<?php
// app/Requests/StoreUserRequest.php

namespace App\Requests;

use Ace\FormRequest;

class StoreUserRequest extends FormRequest
{
    public function authorize(): bool
    {
        // Policy-driven authorization (see Section 27):
        // return $this->can('create', \App\Models\User::class);
        return !Application::isGuest();
    }

    public function rules(): array
    {
        return [
            'name'     => 'required|min:2|max:100',
            'email'    => 'required|email|unique:users,email',
            'password' => 'required|min:8|confirmed',
            'role'     => 'required|in:admin,user,editor',
        ];
    }

    public function messages(): array
    {
        return [
            'email.unique' => 'This email address is already registered.',
            'password.min' => 'Password must be at least 8 characters.',
        ];
    }

    public function attributes(): array
    {
        return [
            'email' => 'Email Address',
            'name'  => 'Full Name',
        ];
    }
}
```

**Using in Controller:**
```php
public function store(Request $request): void
{
    $formRequest = new StoreUserRequest();
    $data = $formRequest->validate(); // Auto-redirects back on failure

    $this->userService->createUser($data);
    $this->redirect('/users', 302, ['success' => 'User created!']);
}
```

### Available Validation Rules

| Rule | Syntax | Description |
|------|--------|-------------|
| `required` | `'required'` | Field must not be empty |
| `email` | `'email'` | Must be valid email |
| `min` | `'min:3'` | Minimum length (string) or value (numeric; precision-safe) |
| `max` | `'max:255'` | Maximum length or value (numeric; precision-safe) |
| `numeric` | `'numeric'` | Must be a number (int, finite float, or numeric string; rejects booleans/arrays) |
| `integer` | `'integer'` | Must be an integer (int or signed digit string; rejects floats/booleans) |
| `decimal` | `'decimal'`, `'decimal:2'`, `'decimal:1,2'` | Must be a decimal number with optional exact or min/max decimal places |
| `boolean` | `'boolean'` | Must be true/false/0/1 |
| `url` | `'url'` | Must be valid URL |
| `date` | `'date'` | Must be parsable date |
| `in` | `'in:a,b,c'` | Value must be one of listed options |
| `not_in` | `'not_in:x,y'` | Value must NOT be listed |
| `confirmed` | `'confirmed'` | Must match `{field}_confirmation` |
| `same` | `'same:other_field'` | Must match another field |
| `different` | `'different:other'` | Must differ from another field |
| `regex` | `'regex:/^[A-Z]+$/'` | Must match regex pattern |
| `alpha` | `'alpha'` | Letters only |
| `alpha_num` | `'alpha_num'` | Letters and numbers only |
| `unique` | `'unique:table,column,except_id'` | Must be unique in database table |
| `exists` | `'exists:table,column'` | Must exist in database table |

Rules can be combined with pipes: `'required|email|max:255|unique:users,email'`

---

## 8. Models

Models live in `app/Models/` and extend `Ace\Model`. Each model maps to a database table.

Models can optionally declare their table schema with `defineSchema(Blueprint $table)`.
The schema becomes the single source of truth for cross-platform table creation,
casts, validation, and live database checks (`php ace schema:check` / `schema:sync`).
See **Section 28** for the full Schema reference.

**Generate:** `php ace make:model Product`

```php
<?php

namespace App\Models;

use Ace\Model;

class Product extends Model
{
    public static function tableName(): string
    {
        return 'products'; // Database table name
    }

    public function primaryKey(): string
    {
        return 'id';
    }

    // Mass-assignment protection
    protected array $fillable = [
        'name', 'description', 'price', 'category_id', 'status'
    ];

    // Fields hidden from serialization (toArray/JSON)
    protected array $hidden = [];

    // Fields that skip XSS sanitization (e.g. rich text)
    protected array $rawFields = ['description'];

    // Auto timestamps (created_at, updated_at)
    public bool $timestamps = true;

    // Enable soft deletes (uses deleted_at column)
    protected bool $softDelete = true;

    // Validation rules for the model
    public function rules(): array
    {
        return [
            'name'        => [self::RULE_REQUIRED, [self::RULE_MAX, 'max' => 255]],
            'price'       => [self::RULE_REQUIRED, self::RULE_NUMERIC],
            'category_id' => [self::RULE_REQUIRED, [self::RULE_EXISTS, 'table' => 'categories', 'column' => 'id']],
            'status'      => [self::RULE_REQUIRED, [self::RULE_IN, 'values' => ['active', 'draft', 'archived']]],
        ];
    }

    // Relationships
    public function category(): ?Model
    {
        return $this->belongsTo(Category::class, 'category_id');
    }

    public function reviews(): array
    {
        return $this->hasMany(Review::class, 'product_id');
    }
}
```

**Key Model Methods:**
| Method | Purpose |
|--------|---------|
| `Product::find(['status' => 'active'])` | Find records by criteria |
| `Product::findOne(['id' => 5])` | Find single record |
| `Product::paginate(15)` | Paginate all records |
| `Product::count(['status' => 'active'])` | Count matching records |
| `Product::query()->where(...)->get()` | Fluent QueryBuilder |
| `$product->save()` | Insert or update record |
| `$product->delete()` | Delete (or soft-delete) |
| `$product->loadData($array)` | Mass-assign attributes |
| `$product->validate()` | Run model validation rules |
| `$product->toArray()` | Convert to array (respects $hidden) |

---

## 9. Repositories

Repositories abstract data access. They contain all database queries so Services never talk to the database directly.

**Generate:** `php ace make:repository User`

```php
<?php

namespace App\Repositories;

use Ace\Repository;
use Ace\Paginator;
use App\Models\User;

class UserRepository extends Repository
{
    protected string $modelClass = User::class;

    // Custom query methods specific to this entity
    public function findByEmail(string $email): ?User
    {
        return $this->findBy('email', $email);
    }

    public function findActiveUsers(int $perPage = 15): Paginator
    {
        return $this->query()
            ->where('status', 'active')
            ->orderBy('created_at', 'DESC')
            ->paginate($perPage);
    }

    public function findByRole(string $role): array
    {
        return $this->allWhere(['role' => $role], 'name', 'ASC');
    }
}
```

**Inherited Repository Methods:**
| Method | Purpose |
|--------|---------|
| `$repo->all()` | Get all records |
| `$repo->find($id)` | Find by primary key |
| `$repo->findOrFail($id)` | Find or throw exception |
| `$repo->findBy($col, $val)` | Find by column |
| `$repo->allWhere($criteria)` | Get all matching criteria |
| `$repo->paginate($perPage)` | Paginated results |
| `$repo->create($data)` | Insert new record |
| `$repo->update($id, $data)` | Update by ID |
| `$repo->delete($id)` | Delete by ID |
| `$repo->count($criteria)` | Count records |
| `$repo->exists($criteria)` | Check existence |
| `$repo->query()` | Get fluent QueryBuilder |

---

## 10. Services

Services contain business logic. They coordinate between repositories, perform calculations, validate business rules, and handle multi-step workflows.

**Generate:** `php ace make:service Order`

```php
<?php

namespace App\Services;

use Ace\Service;
use Ace\Hash;
use App\Repositories\UserRepository;

class UserService extends Service
{
    private UserRepository $userRepo;

    public function __construct()
    {
        $this->userRepo = new UserRepository();
    }

    public function getAllPaginated(int $perPage = 15): \Ace\Paginator
    {
        return $this->userRepo->findActiveUsers($perPage);
    }

    public function findById(string $id): \App\Models\User
    {
        return $this->userRepo->findOrFail($id);
    }

    public function createUser(array $data): \App\Models\User
    {
        // Business logic: hash password, set defaults
        $data['password'] = Hash::make($data['password']);
        $data['status'] = 'active';

        return $this->transaction(function () use ($data) {
            $user = $this->userRepo->create($data);

            // Dispatch event for side effects
            $this->dispatch('user.registered', $user);

            return $user;
        });
    }

    public function updateUser(string $id, array $data): bool
    {
        // Business logic: don't update password if not provided
        if (empty($data['password'])) {
            unset($data['password']);
        } else {
            $data['password'] = Hash::make($data['password']);
        }

        return $this->userRepo->update($id, $data);
    }

    public function deleteUser(string $id): bool
    {
        return $this->userRepo->delete($id);
    }
}
```

**Service Base Methods:**
| Method | Purpose |
|--------|---------|
| `$this->transaction($callback)` | Run callback inside DB transaction |
| `$this->dispatch($event, ...$args)` | Fire application event |
| `$this->log($message, $level)` | Log information |

---

## 11. Views & Templates

Views live in `views/` and use a **Blade-like template syntax** compiled to PHP.

### Template Directives Reference

| Directive | Purpose | Example |
|-----------|---------|---------|
| `{{ $var }}` | Escaped output | `{{ $user->name }}` |
| `{!! $html !!}` | Raw unescaped output | `{!! $content !!}` |
| `@extends('layout')` | Set parent layout | `@extends('layouts/main')` |
| `@section('name')` | Start section block | `@section('content')` |
| `@endsection` | End section block | |
| `@yield('name')` | Output section in layout | `@yield('content')` |
| `@include('partial')` | Include sub-view | `@include('components/card')` |
| `@if(cond)` | Conditional start | `@if($user->isAdmin())` |
| `@elseif(cond)` | Else-if | `@elseif($user->isEditor())` |
| `@else` | Else | `@else` |
| `@endif` | End conditional | |
| `@foreach($arr as $item)` | Loop | `@foreach($users as $user)` |
| `@endforeach` | End loop | |
| `@auth` | If user is logged in | |
| `@endauth` | End auth block | |
| `@guest` | If user is guest | |
| `@endguest` | End guest block | |
| `@csrf` | CSRF hidden input field | `@csrf` |
| `@method('PUT')` | HTTP method spoofing | `@method('DELETE')` |
| `@error('field')` | Validation error block | `@error('email') {{ $message }} @enderror` |
| `@isset($var)` | If variable is set | `@isset($subtitle)` |
| `@empty($var)` | If variable is empty | `@empty($items)` |
| `@toasts` | Render toast notifications | `@toasts` |
| `@paginate($var)` | Render pagination links | `@paginate($users)` |
| `@url(expr)` | Safe URL output | `@url(route('home'))` |
| `@tailwind` | Tailwind CSS CDN (Zero npm) | `@tailwind` |
| `@bootstrap` | Bootstrap 5.3 CSS + JS Bundle (Zero npm) | `@bootstrap` |
| `@bootstrapCss` | Bootstrap 5.3 CSS only | `@bootstrapCss` |
| `@bootstrapJs` | Bootstrap 5.3 JS only | `@bootstrapJs` |
| `@css` | Load configured framework from .env | `@css` or `@css('tailwind')` |
| `@component('name')` | Start component | `@component('components/modal')` |
| `@endcomponent` | End component | |
| `@slot('name')` | Named slot content | `@slot('footer')` |
| `@endslot` | End slot | |
| `@props([...])` | Component prop defaults | `@props(['type' => 'info'])` |
| `@includeIf('view')` | Include when the view exists | |
| `@includeWhen($cond, 'view', [...])` | Conditional include | |
| `@includeUnless($cond, 'view', [...])` | Conditional include (negated) | |
| `@includeFirst(['a', 'b'], [...])` | Include the first view that exists | `@includeFirst(['admin/nav', 'nav'])` |
| `@lang('key', [...])` | Translate a key with the active locale | `@lang('messages.welcome', ['app' => 'Ace'])` |
| `@vite('entry')` | Render Vite dev/build asset tags | `@vite('resources/css/app.css')` |
| `@viteReactRefresh` | React Fast Refresh preamble (dev only) | `@viteReactRefresh` |
| `@each('view', $items, 'item', 'empty-view')` | Render each item | |
| `@unless($cond)` / `@endunless` | Negated conditional | |
| `@switch($v)` / `@case($x)` / `@default` / `@endswitch` | Switch blocks | |
| `@for(...)` / `@endfor`, `@while(...)` / `@endwhile` | Raw loops | |
| `@break`, `@continue` | Loop/switch control | |
| `@forelse($items as $item)` ... `@empty` ... `@endforelse` | Loop with empty state | |
| `@php` / `@endphp`, `@php($x = 1)` | Inline PHP block | |
| `@json($data)` | Script-safe JSON output | |
| `@class([...])` | Conditional CSS classes | `@class(['card', 'active' => $on])` |
| `@style([...])` | Conditional inline styles | `@style(['color' => $color])` |
| `@checked/@selected/@disabled/@readonly/@required(cond)` | Boolean HTML attributes | |
| `@push('scripts')` / `@endpush` | Push content to a layout stack | |
| `@prepend('styles')` / `@endprepend` | Prepend content to a layout stack | |
| `@stack('scripts')` | Render a pushed stack | |
| `@once` / `@endonce` | Render block only once per request | |
| `@show`, `@stop`, `@append`, `@overwrite` | Section closing variants | |
| `@can('ability', $model)` / `@canany([...])` | Authorization blocks | |
| `@env('local')` / `@endenv`, `@production` / `@endproduction` | Environment blocks | |
| `@dump($x)`, `@dd($x)` | Inline dump / dump-and-die | |
| `{{-- comment --}}` | Removed at compile time | |
| `@verbatim` / `@endverbatim` | Output raw without compiling | |
| `@@` | Escape literal @ | Renders as `@` |

> `{{ $value }}` escapes with `Ace\View::escape()` (handles arrays, enums, and `Stringable` safely).
> Wrap trusted HTML in `Ace\HtmlString` (or the `html('...')` helper) to echo it via `{{ }}` without escaping.

### Advanced View Engine

- **`$loop` metadata** inside `@foreach` / `@forelse`: `$loop->index`, `iteration`, `count`, `remaining`, `first`, `last`, `even`, `odd`, `depth`, and `parent` (restored after nested loops).
- **Push stacks & `@once`**: layouts can expose `@stack('styles')` and `@stack('scripts')`; partials can `@push('scripts')` safely once with `@once`.
- **Components with defaults**: component views declare `@props(['type' => 'info'])`; named slots (`@slot('header')`) are available alongside `$slot`.
- **Shared data & composers**:
  ```php
  View::share('siteName', 'Ace');
  View::composer('layouts/*', fn(array $data, string $view) => ['currentYear' => date('Y')]);
  ```
- **Clean scope**: templates only see supplied view data and `$this`; internal renderer variables never leak into `@include` partials.
- **Safer `@error`**: reads Model validation errors, an `$errors` variable, and the session flash error bag (dot notation supported, e.g. `@error('user.email')`). `old()` supports both `_old_input` and `old` flash bags plus dot notation.
- **Nested renders**: calling `render()` inside a view (e.g. paginator partials) preserves the outer layout and section state.
- **Compiler extensions**: register app-specific directives on the view instance; callbacks receive the raw argument expression and return PHP code without PHP tags:
  ```php
  $app->view->directive('upper', static fn(string $expression): string =>
      'echo \\Ace\\View::escape(strtoupper(' . $expression . '));'
  );
  // Use in a template: @upper($user->name)
  ```
- **Compiled cache**: source-content and compiler-directive fingerprints prevent stale output when timestamps are preserved; cache writes use an atomic replacement, compiler-version changes invalidate old artifacts, and `php ace view:clear` clears the cache for deployments.
- **Directory-independent directives**: raw PHP blocks (`<?php ... ?>`), `@verbatim`, and unknown at-rules (`@media`, `@keyframes`, `@click`) pass through untouched.

### Ready-made UI Component Kit

Ace ships optional reusable view components in three visual presets. Install one into your project with:

```bash
php ace ui:install                          # Ace-default styles (the default)
php ace ui:install tailwind                 # Tailwind utility classes
php ace ui:install bootstrap                # Bootstrap 5 classes
```

The component templates are bundled in `src/Ui/ComponentKitTemplates.php`; no view or stylesheet files are added to the skeleton until you run the installer. It copies `navbar.php`, `footer.php`, `button.php`, `badge.php`, `alert.php`, `card.php`, `input.php`, `textarea.php`, and `nav-link.php` to `views/components/ui/`. The `ace` preset also generates `public/assets/css/ace-ui.css`. Existing files are preserved by default; use `--force` to replace installed kit files, for example `php ace ui:install tailwind --force`. Review local edits before using `--force`.

The component names and public props are the same in each preset, so views can use one API:

```php
@component('components/ui/button', ['variant' => 'primary', 'size' => 'lg', 'type' => 'submit'])
    Save changes
@endcomponent

@component('components/ui/badge', ['tone' => 'success'])
    Active
@endcomponent

@component('components/ui/alert', ['type' => 'warning', 'title' => 'Review required'])
    Check the highlighted fields before saving.
@endcomponent

@component('components/ui/navbar', ['brand' => config('app.name', 'Ace'), 'href' => '/'])
    @component('components/ui/nav-link', ['href' => '/dashboard', 'active' => true])Dashboard@endcomponent
    @slot('actions')
        @component('components/ui/button', ['variant' => 'outline'])Sign in@endcomponent
    @endslot
@endcomponent

@component('components/ui/card', ['title' => 'Account', 'subtitle' => 'Profile settings'])
    @component('components/ui/input', ['name' => 'email', 'label' => 'Email address', 'type' => 'email', 'required' => true])
    @endcomponent
    @slot('footer')
        @component('components/ui/button', ['variant' => 'primary', 'type' => 'submit'])Save@endcomponent
    @endslot
@endcomponent

@component('components/ui/textarea', ['name' => 'bio', 'label' => 'Biography', 'error' => $errors['bio'] ?? null])
@endcomponent

@component('components/ui/nav-link', ['href' => '/dashboard', 'active' => true])
    Dashboard
@endcomponent

@component('components/ui/footer', ['text' => '© 2026 Ace'])
    Privacy · Terms
@endcomponent
```

Supported button variants are `primary`, `secondary`, `success`, `danger`, `outline`, and `ghost`; sizes are `sm`, `md`, and `lg`. Badge tones are `info`, `success`, `warning`, `danger`, and `neutral`. Inputs and textareas accept `name`, `label`, `value`, `placeholder`, `help`, `error`, `required`, `id`, and `class`; errors are escaped and shown next to the field. Cards accept `title` and `subtitle` props plus optional `header` and `footer` named slots. Components escape text and attribute values; their slots use Ace's normal slot behavior.

The `ace` preset copies `public/assets/css/ace-ui.css`; add `<link rel="stylesheet" href="<?= e(asset('css/ace-ui.css')) ?>">` to the page layout to activate it. Its signature deep-teal, citrus-lime, and warm-coral palette is deliberately distinct from the Bootstrap and Tailwind defaults. Gradient buttons, lifted cards, a jewel-toned navbar, animated hover/press states, and clear keyboard-focus rings give the components a polished identity; transitions are disabled or simplified when the visitor requests reduced motion. Fields use fluid widths, and navbar/footer content wraps on narrower screens. Bootstrap and Tailwind variants only provide component markup/classes and do not create or download a stylesheet: load the framework in the layout with `@css` (configured by `CSS_FRAMEWORK`), `@css('tailwind')`, or `@css('bootstrap')`; `@tailwind` and `@bootstrap` are also available. The Ace kit provides fluid/wrapping layouts rather than a collapsible hamburger menu or a complete page grid, so add your own responsive layout where needed. Tailwind classes can be extended with responsive utilities through each component's `class` prop.

### View Linting (`view:lint`)

Check templates for unbalanced or misplaced directives before runtime:

```bash
php ace view:lint               # check views/
php ace view:lint views/admin   # check a folder or file
php ace view:lint --json        # machine-readable output for CI
```

The linter catches unclosed `@if`/`@foreach`/`@section`/`@component`/`@push` blocks, stray closing directives, misplaced `@else`/`@case`/`@empty`, duplicate `@extends`, `@forelse` without `@empty`, and unclosed `@php`/`@verbatim`/comment blocks.

### Editor Experience (VS Code)

A lightweight extension lives in `tools/vscode-ace-blade/`:

```bash
python tools/vscode-ace-blade/build_vsix.py
code --install-extension tools/vscode-ace-blade/ace-blade-0.2.2.vsix --force
```

- Colours Ace directives, `{{ }}` echoes, `{!! !!}` raw echoes, and `{{-- --}}` comments inside existing `views/**/*.php` files (injection grammar) while keeping PHP/HTML highlighting intact.
- Use **Ace: Open Framework Guide** and **Ace: Open Framework README** from the Command Palette to read bundled documentation offline.
- Use **Ace: Open View Template** to search and open a `.php` or `.ace` template, or **Ace: Reveal Views Folder** to show the folder in Explorer.
- Adds a dedicated `ace-blade` language for `.ace` and `.ace.php` files.
- Ships snippets for sections, loops, components, props, slots, stacks, conditional attributes, validation errors, authorization, forms, and `@dd`.
- Provides indentation rules between opening/closing block directives.

After installing or updating the VSIX, run **Developer: Reload Window**. Existing `.php` files should remain in PHP language mode; if directive scopes do not appear, use **Developer: Inspect Editor Tokens and Scopes** to check that the extension is enabled and the file is recognized as PHP.

### Zero-NPM Custom CSS Frameworks (Tailwind & Bootstrap)

Ace requires **no Node.js, npm, or build step** for frontend styling:
- **Tailwind CSS**: Use `@tailwind` or `@extends('layouts/tailwind')`. Works instantly via the official Tailwind Play CDN.
- **Bootstrap 5**: Use `@bootstrap` or `@extends('layouts/bootstrap')`. Works instantly via the official Bootstrap 5 CDN.
- **Auto-Configured**: Set `CSS_FRAMEWORK=tailwind` or `CSS_FRAMEWORK=bootstrap` in `.env`.
  - `tailwind` / `tailwindcss` → renders `<script src="https://cdn.tailwindcss.com"></script>`.
  - `bootstrap` / `bootstrap5` → renders the Bootstrap 5 CSS `<link>` and JS bundle `<script>`.
  - `none` (or any unknown/empty value) → renders nothing; no framework CSS or JS tags are output.
- **CSP Ready**: The default `SecurityHeadersMiddleware` policy allows `https://cdn.tailwindcss.com` in `script-src` and the Bootstrap CDNs (`cdn.jsdelivr.net`, `maxcdn.bootstrapcdn.com`), so `@css`/`@tailwind`/`@bootstrap` work without extra CSP config. Set `CSP_POLICY` or `config/security.php` → `csp.policy` to override.
- **Automatic Pagination Sync**: When `@tailwind` or `@bootstrap` is used, `@paginate` automatically switches to match that framework's design!
- **Generate Layouts**: `php ace make:layout admin --framework=tailwind`

### Vite Asset Pipeline (`@vite`)

`@vite` renders asset tags for a Vite build. It works in three modes:

| Condition | Output |
|---|---|
| `public/hot` exists (dev server running) | `@vite/client` plus one tag per entry pointing at the dev server |
| A Vite manifest exists | Hashed files from the manifest (`<script type="module">` + CSS `<link>` tags) |
| Neither | Plain references to the entry paths (useful while scaffolding) |

```html
<head>
    @viteReactRefresh
    @vite('resources/css/app.css', 'resources/js/app.js')
</head>
```

Configuration lives in `config/vite.php` (env overrides in parentheses):

| Key | Env | Default | Purpose |
|-----|-----|---------|---------|
| `hot_file` | `VITE_HOT_FILE` | `public/hot` | Dev-server hot file (absolute or root-relative) |
| `build_directory` | `VITE_BUILD_DIR` | `build` | Build output directory under `public/` |
| `manifest` | `VITE_MANIFEST` | `null` | Explicit manifest path (otherwise `manifest.json` / `.vite/manifest.json` in the build dir) |
| `assets_url` | `VITE_ASSETS_URL` | `/<build_directory>` | Public URL prefix for built assets (e.g. a CDN) |
| `dev_url` | `VITE_DEV_URL` | `http://localhost:5173` | Fallback when `public/hot` is empty |
| `entries` | `VITE_ENTRIES` | `[]` | Default entrypoints used when `@vite` is called with no arguments |
| `react_refresh` | `VITE_REACT_REFRESH` | `false` | Auto-prepend the React Fast Refresh preamble in dev mode |
| `nonce` | `VITE_NONCE` | `null` | CSP nonce added to generated tags (also settable at runtime via `View::setViteNonce($nonce)`) |

- In dev mode the React preamble is emitted only while a dev server is running; `@viteReactRefresh` renders nothing in production.
- When a manifest exists but a requested entry is missing, a `Ace\Exceptions\ViteManifestException` is thrown (run the build or fix the entry path).
- The `vite(...)` helper is an alias for `View::renderVite(...)`.

### Localization (`@lang`, `trans()`)

Translations are plain PHP arrays in `lang/{locale}/{file}.php` (dotted keys) and optional flat JSON files in `lang/{locale}.json`:

```php
// lang/en/messages.php
return [
    'welcome' => 'Welcome to :app',
    'auth' => ['failed' => 'These credentials do not match our records.'],
];
```

```php
// lang/fr/messages.php
return [
    'welcome' => 'Bienvenue sur :app',
];
```

```php
trans('messages.welcome', ['app' => 'Ace']);   // "Welcome to Ace"
trans('messages.auth.failed');                  // nested dot notation
Lang::setLocale('fr');                          // switch locale at runtime
Lang::has('messages.welcome');                  // existence check
```

In views: `@lang('messages.welcome', ['app' => 'Ace'])`. Missing keys fall back to `fallback_locale`, and unresolved keys return the key itself.

- `APP_LOCALE` and `APP_FALLBACK_LOCALE` in `.env` set the defaults (see `config/app.php`); `Ace\Lang::configure($locale, $fallback, $langDir)` is called automatically on boot.
- Placeholders support `:name` and `:Name`; both replace with the supplied value.

### Task Scheduler (`schedule:run`)

Register recurring tasks in `routes/console.php` (the file receives `$schedule` and `$rootDir`):

```php
<?php
/** @var \Ace\Scheduler $schedule */

$schedule->command('queue:work --stop-when-empty')->everyMinute()->withoutOverlapping();

$schedule->call(function () {
    \Ace\Cache::flush();
}, 'Flush cache')->dailyAt('02:30');

$schedule->exec('npm run build')->weeklyOn(0, '03:00')->timezone('Africa/Lagos');
```

```bash
php ace schedule:list          # list tasks + next run time
php ace schedule:run           # run tasks that are due now
php ace schedule:run --force   # run every registered task regardless of schedule
```

- Frequencies: `everyMinute()`, `everyFiveMinutes()`, `everyFifteenMinutes()`, `everyThirtyMinutes()`, `hourly()`, `hourlyAt($minute)`, `daily()`, `dailyAt('02:30')`, `twiceDaily()`, `weekly()`, `weeklyOn($day, '03:00')`, `monthly()`, `monthlyOn($day)`, `quarterly()`, `yearly()`, `weekdays()`, `cron('0 3 * * *')`.
- Modifiers: `when(fn() => ...)`, `withoutOverlapping($minutes)`, `timezone('...')`, `name('...')`.
- Cron expressions use standard 5-field syntax (`*`, lists, ranges, steps, day-of-week `0-7`) and are validated when registered (`Ace\CronExpression`).
- Add to crontab: `* * * * * cd /path/to/app && php ace schedule:run >> /dev/null 2>&1`.
- Task results (success / failure / skipped) are written through `Ace\Logger`.

### View Example

```html
@extends('layouts/main')

@section('title', 'Users')

@section('content')
<div class="container">
    <h1>Users</h1>

    @if($users->total() > 0)
        <table>
            <thead>
                <tr>
                    <th>Name</th>
                    <th>Email</th>
                    <th>Role</th>
                    <th>Actions</th>
                </tr>
            </thead>
            <tbody>
                @foreach($users as $user)
                <tr>
                    <td>{{ $user->name }}</td>
                    <td>{{ $user->email }}</td>
                    <td>{{ $user->role }}</td>
                    <td>
                        <a href="@url(route('users.show', $user->id))">View</a>
                        <a href="@url(route('users.edit', $user->id))">Edit</a>
                    </td>
                </tr>
                @endforeach
            </tbody>
        </table>

        @paginate($users)
    @else
        <p>No users found.</p>
    @endif
</div>
@endsection
```

### Form Example with Validation Errors

```html
<form action="@url(route('users.store'))" method="POST">
    @csrf

    <div class="form-group">
        <label>Name</label>
        <input type="text" name="name" value="{{ old('name') }}" />
        @error('name')
            <span class="error">{{ $message }}</span>
        @enderror
    </div>

    <div class="form-group">
        <label>Email</label>
        <input type="email" name="email" value="{{ old('email') }}" />
        @error('email')
            <span class="error">{{ $message }}</span>
        @enderror
    </div>

    <div class="form-group">
        <label>Password</label>
        <input type="password" name="password" />
        @error('password')
            <span class="error">{{ $message }}</span>
        @enderror
    </div>

    <div class="form-group">
        <label>Confirm Password</label>
        <input type="password" name="password_confirmation" />
    </div>

    <button type="submit">Create User</button>
</form>
```

---

## 12. Response Patterns

### Web Response (HTML)
```php
// Render view
return $this->render('users/index', ['users' => $users]);

// Redirect with flash
$this->redirect('/users', 302, ['success' => 'User created!']);

// Redirect back
$this->back(302, ['error' => 'Something went wrong.']);
```

### API/JSON Response
```php
// Generic JSON (accepts arrays, models, paginators, JsonSerializable)
$this->json(['users' => $data], 200);

// Standardized success: { success, status, message, data }
$this->success('User created', ['id' => $user->id], 201);

// Standardized error: { success, status, message, code, errors }
$this->error('Validation failed', 422, $errors);

// Validation failures on AJAX / API requests return 422 JSON automatically
$validated = $this->validate([
    'email' => 'required|email',
    'name'  => 'required|max:255',
]);

// Using JsonResource for API transformation (models, collections, paginators)
return (new UserResource($user))->toResponse($request);
return UserResource::collectionResponse($users);

// Paginator responses include data + meta + links
$users = User::query()->paginate(15);
return JsonResource::collectionResponse($users);
```

`JsonResource::toArray(Request $request)` defines the representation. `resolve()` returns the usual `data` envelope; `resolveData()` returns only the transformed fields. Resources also support `toJson()`, `jsonSerialize()`, read-only property forwarding to the wrapped model, and nested resources, collections, and dates.

Conditional fields are omitted when their condition is not met, rather than serialized as `null`. `whenLoaded()` only reads relations already loaded on an Ace model, so it will not trigger lazy-loading queries:

```php
public function toArray(Request $request): array
{
    return [
        'id' => $this->id,
        'name' => $this->whenHas('name'),
        'email' => $this->when($request->get('include_email', false), fn() => $this->email),
        'posts' => $this->whenLoaded('posts', fn($posts) => PostResource::collection($posts)),
        'posts_count' => $this->whenCounted('posts'),
        'votes_sum' => $this->whenAggregated('votes', 'amount', 'sum'),
        $this->mergeWhen($request->get('include_internal', false), fn() => ['internal_note' => $this->internal_note]),
    ];
}
```

`when()` accepts an optional fallback; `whenHas()` and `whenLoaded()` can transform their present value with a callback. `whenNotNull()`, `whenCounted()`, and `whenAggregated()` provide common conditional cases. Use `merge()` or `mergeWhen()` to insert multiple top-level fields together.

The legacy `UserResource::collection($users)` continues to return an array. For fluent collection metadata or paginator envelopes, use `resourceCollection()` (or its `collect()` alias):

```php
return UserResource::resourceCollection($users)
    ->additional(['meta' => ['source' => 'admin']])
    ->toResponse($request);
```

Resource collections accept arrays, `Ace\Collection`, any iterable, and `Paginator`; paginator collections automatically include `meta` and `links`. Use `additional([...])` on an individual resource or collection to add top-level response data.

Every API/JSON error (including 404/405/429/validation errors) uses the same JSON envelope:
`{ success: false, status: "error", message, code, errors?, errorId?, request_id? }`.

### Search, Filter, Sort & Pagination (`QueryFilter`)
```php
use Ace\QueryFilter;

// GET /api/users?search=jane&filter[status]=active&filter[created_at][gte]=2026-01-01&sort=-created_at,name&per_page=25&page=2
$filter = QueryFilter::for($request)
    ->filters(['status', 'created_at'])        // whitelist (required for safety)
    ->searchable(['name', 'email'])            // ?search= or ?q=
    ->sortable(['name', 'created_at'])         // ?sort=name,-created_at
    ->defaultSort('-created_at')
    ->perPage(15, 100);                        // default, max

$users = $filter->apply(User::query())->paginate();
```

Supported filter operators: `eq`, `ne`, `gt`, `gte`, `lt`, `lte`, `like`, `in`, `not_in`, `null`, `not_null`.
Unknown/disallowed filter or sort keys return `422` validation errors.

---

## 13. Middleware

Middleware intercepts requests before they reach controllers.

**Generate:** `php ace make:middleware Admin`

```php
<?php

namespace App\Middlewares;

use Ace\Middleware;
use Ace\Application;

class AdminMiddleware extends Middleware
{
    protected function run(): void
    {
        $user = Application::currentUser();
        if (!$user || $user->role !== 'admin') {
            redirect('/login', 302, ['error' => 'Admin access required.']);
        }
    }
}
```

**Built-in Middleware:**
- `AuthMiddleware` — Redirects guests to login
- `GuestMiddleware` — Redirects authenticated users away
- `CsrfMiddleware` — Validates CSRF tokens (automatically bypassed for `/api/*` routes)
- `CorsMiddleware` — Handles CORS headers and OPTIONS preflights for frontend clients
- `ApiKeyMiddleware` — Validates API keys from `Authorization: Bearer` or `X-Api-Key` headers (applied to all `/api` routes by default)
- `ApiPermissionMiddleware` — Enforces a permission on an API route: `->middleware(new \Ace\Middlewares\ApiPermissionMiddleware('users:read'))`
- `RateLimitMiddleware` — Throttles requests
- `SecurityHeadersMiddleware` — Sets security HTTP headers

---

## 14. Events & Listeners

```php
// Dispatch an event
Event::dispatch('user.registered', $user);
Event::dispatch('order.completed', $order, $payment);

// Register listeners (in config/app.php or bootstrap)
Event::listen('user.registered', [SendWelcomeEmail::class, 'handle']);
Event::listen('user.registered', [CreateDefaultProfile::class, 'handle']);
```

---

## 15. Database & Migrations

**Generate migration:** `php ace make:migration create_products_table`

```php
<?php

use Ace\Migration;

class m_20261016_create_products_table extends Migration
{
    public function up(): string
    {
        return "CREATE TABLE products (
            id INT AUTO_INCREMENT PRIMARY KEY,
            name VARCHAR(255) NOT NULL,
            description TEXT,
            price DECIMAL(10, 2) NOT NULL DEFAULT 0.00,
            category_id INT,
            status ENUM('active', 'draft', 'archived') DEFAULT 'draft',
            created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
            updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
            deleted_at TIMESTAMP NULL,
            FOREIGN KEY (category_id) REFERENCES categories(id) ON DELETE SET NULL
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;";
    }

    public function down(): string
    {
        return "DROP TABLE IF EXISTS products;";
    }
}
```

**CLI Commands:**
```bash
php ace migrate              # Run pending migrations
php ace migrate:rollback     # Rollback last batch
php ace migrate:status       # Show migration status
```

---

## 16. CLI Commands

| Command | Description |
|---------|-------------|
| `php ace serve` | Start development server |
| `php ace test` | Run PHPUnit test suite |
| `php ace route:list [--method=X] [--path=X] [--json]` | List registered routes (GET routes include implicit HEAD) |
| `php ace inspect [--json]` | Statically inspect application source for likely issues and architecture suggestions |
| `php ace make:controller <Name>` | Generate Controller |
| `php ace make:model <Name>` | Generate Model |
| `php ace make:service <Name>` | Generate Service |
| `php ace make:repository <Name>` | Generate Repository |
| `php ace make:policy <Name>` | Generate Policy |
| `php ace make:request <Name>` | Generate FormRequest |
| `php ace schema:check [--model=X]` | Compare live database tables against model schemas |
| `php ace schema:sync [--model=X] [--drop-extra]` | Create missing schema tables/columns/indexes (safe, non-destructive) |
| `php ace schema:sql <Model> [--driver=mysql\|sqlite\|pgsql]` | Print CREATE SQL for a model schema |
| `php ace make:apikey <Name>` | Generate secure API key for frontend (React/Next/Nuxt) |
| `php ace apikey:list` | List all registered API keys |
| `php ace apikey:revoke <prefix>` | Deactivate an API key by prefix |
| `php ace make:middleware <Name>` | Generate Middleware |
| `php ace make:action <Name>` | Generate Action |
| `php ace make:event <Name>` | Generate Event |
| `php ace make:listener <Name>` | Generate Listener |
| `php ace make:migration <name>` | Generate Migration |
| `php ace make:seeder <Name>` | Generate Seeder |
| `php ace migrate` | Run pending migrations |
| `php ace migrate:rollback` | Rollback last batch |
| `php ace migrate:status` | Show migration status |
| `php ace db:seed` | Run database seeders |
| `php ace view:clear` | Clear compiled view cache |
| `php ace view:lint [path] [--json]` | Lint view templates for unbalanced directives |
| `php ace ui:install [ace\|bootstrap\|tailwind] [--variant=NAME] [--force]` | Install ready-made view components for a CSS style |
| `php ace config:cache` | Cache resolved configuration for production |
| `php ace config:clear` | Remove cached configuration |
| `php ace cache:clear` | Flush application cache entries |
| `php ace schedule:list` | List registered scheduled tasks and next run times |
| `php ace schedule:run [--force]` | Run due scheduled tasks (`--force` runs all) |
| `php ace health` | Run environment, storage, and database health checks |
| `php ace down` | Enable maintenance mode |
| `php ace up` | Disable maintenance mode |

`php ace inspect` is a read-only source scan. It reports likely unused controllers/actions and named routes, missing controller actions and views, unresolved model relationship targets, import-based dependency cycles, query calls inside loops, exact duplicate method bodies, unreferenced services/configuration files, and large/query-heavy controllers. Use `--json` for a machine-readable report. Because PHP supports dynamic registration and resolution, usage and architecture findings are heuristics; query performance findings are static risk signals, not measured timings.

---

## 17. Naming Conventions

| Item | Convention | Example |
|------|-----------|---------|
| **Controller** | PascalCase + `Controller` | `UserController`, `ProductController` |
| **Model** | PascalCase, singular | `User`, `Product`, `OrderItem` |
| **Service** | PascalCase + `Service` | `UserService`, `PaymentService` |
| **Repository** | PascalCase + `Repository` | `UserRepository`, `OrderRepository` |
| **FormRequest** | PascalCase + `Request` | `StoreUserRequest`, `UpdateProductRequest` |
| **Policy** | PascalCase + `Policy` | `PostPolicy`, `UserPolicy` |
| **Middleware** | PascalCase + `Middleware` | `AuthMiddleware`, `AdminMiddleware` |
| **Migration** | snake_case description | `create_users_table`, `add_role_to_users` |
| **Database Table** | snake_case, plural | `users`, `products`, `order_items` |
| **Database Column** | snake_case | `first_name`, `created_at`, `category_id` |
| **View File** | lowercase/kebab | `views/users/index.php`, `views/users/edit.php` |
| **Route Name** | dot notation | `users.index`, `users.show`, `admin.dashboard` |
| **Event** | PascalCase, past tense | `UserRegistered`, `OrderCompleted` |
| **Listener** | PascalCase, action | `SendWelcomeEmail`, `NotifyAdmin` |

---

## 18. Enterprise Example: Full Feature

Building a complete "Product Management" feature end-to-end:

### Step 1: Migration
```bash
php ace make:migration create_products_table
```

### Step 2: Model
```bash
php ace make:model Product
```

### Step 3: Repository
```bash
php ace make:repository Product
```

### Step 4: Service
```bash
php ace make:service Product
```

### Step 5: FormRequests
```bash
php ace make:request StoreProduct
php ace make:request UpdateProduct
```

### Step 6: Controller
```bash
php ace make:controller Product
```

### Step 7: Routes (`routes/web.php`)
```php
$router->get('/products', [ProductController::class, 'index'])->name('products.index');
$router->get('/products/create', [ProductController::class, 'create'])->name('products.create');
$router->post('/products', [ProductController::class, 'store'])->name('products.store');
$router->get('/products/{id}', [ProductController::class, 'show'])->name('products.show');
$router->get('/products/{id}/edit', [ProductController::class, 'edit'])->name('products.edit');
$router->put('/products/{id}', [ProductController::class, 'update'])->name('products.update');
$router->delete('/products/{id}', [ProductController::class, 'destroy'])->name('products.destroy');
```

### Step 8: Views
```
views/
  products/
    index.php    — List all products with pagination
    show.php     — Display single product details
    create.php   — Product creation form
    edit.php     — Product edit form
```

### Data Flow Summary for `POST /products`:
```
1. Browser submits form → POST /products
2. Router → ProductController@store
3. StoreProductRequest validates input (auto-redirect on failure)
4. Controller passes validated data → ProductService@createProduct
5. ProductService applies business logic → ProductRepository@create
6. ProductRepository uses Product Model → INSERT INTO products
7. Controller redirects to /products with success flash message
```

---

## 19. API-First Development & Frontend Integration

Ace provides first-class support for **API-first project development**, enabling frontend frameworks like **React, Next.js, Nuxt.js, and Vue** to communicate securely with the Ace backend via **API keys**.

### Architecture of API-First in Ace

```
Frontend (React / Next.js / Nuxt.js)
  │
  │  HTTP Request + Headers:
  │  Authorization: Bearer <api_key>   (or X-Api-Key: <api_key>)
  │
  ▼
public/index.php
  │
  ▼
routes/api.php  (auto-prefixed with /api)
  │
  ├── CorsMiddleware          (Handles Access-Control headers & OPTIONS preflight)
  ├── ApiKeyMiddleware        (Authenticates API key from database, checks expiry/status)
  │                           (Applied by default to /api/*; opt out with ->public())
  ▼
Controller (orchestrates request)
  │
  ├── FormRequest / validate()  (Returns 422 JSON on validation failure)
  ├── Service                   (Domain business logic)
  ├── Repository                (Data access abstraction)
  └── Model                     (Database mapping)
  │
  ▼
Response ($this->success(), $this->error(), or $this->json())
```

### 1. Generating API Keys

Use the Ace CLI to generate secure, cryptographically random 64-character API keys:

```bash
# Generate key for React app
php ace make:apikey "React Frontend"

# Generate key with specific permissions and 90-day expiry
php ace make:apikey "Next.js App" --expires=90 --permissions=events:read,tickets:create

# List all registered keys
php ace apikey:list

# Revoke an API key by prefix
php ace apikey:revoke a1b2c3d4
```

> **Security**: The raw key is displayed **once** in the CLI upon generation. Only a SHA-256 hash is stored in the database.

### 2. Defining API Routes (`routes/api.php`)

All routes in `routes/api.php` are automatically:
- Prefixed with `/api`
- Protected with CORS headers
- Protected with API key authentication (`ApiKeyMiddleware`) — opt out per route with `->public()`
- CSRF-exempt
- Stateless (no session is started)

```php
<?php

/** @var \Ace\Router $router */

use App\Controllers\Api\EventController;
use App\Controllers\Api\TicketController;

// Public health check (explicit opt-out from API key auth)
$router->get('/health', fn() => ['success' => true, 'status' => 'ok'])->public();

// Authenticated API routes (already protected by ApiKeyMiddleware globally)
$router->get('/events', [EventController::class, 'index']);
$router->get('/events/{id}', [EventController::class, 'show']);
$router->post('/events', [EventController::class, 'store']);
$router->put('/events/{id}', [EventController::class, 'update']);
$router->delete('/events/{id}', [EventController::class, 'destroy']);

// Require an API key permission on specific routes
$router->post('/tickets/book', [TicketController::class, 'book'])
    ->middleware(new \Ace\Middlewares\ApiPermissionMiddleware('tickets:create'));

// Conventional resource routes (index/store/show/update/destroy)
$router->apiResource('/events', EventController::class);

// Versioned API group: /api/v1/*
$router->group('/v1', function($router) {
    $router->get('/events', [EventController::class, 'index']);
});
```

### 3. Connecting Frontend Frameworks

#### A. React (Vite / CRA)

In your React app `.env`:
```env
VITE_API_URL=http://localhost:8000/api
VITE_API_KEY=your_generated_64_character_api_key
```

API Client utility (`src/api/client.js`):
```javascript
const API_URL = import.meta.env.VITE_API_URL;
const API_KEY = import.meta.env.VITE_API_KEY;

export async function apiClient(endpoint, options = {}) {
  const { headers, ...customConfig } = options;

  const config = {
    method: options.method || 'GET',
    headers: {
      'Content-Type': 'application/json',
      'Authorization': `Bearer ${API_KEY}`,
      // Or alternatively: 'X-Api-Key': API_KEY,
      ...headers,
    },
    ...customConfig,
  };

  const response = await fetch(`${API_URL}${endpoint}`, config);
  const data = await response.json();

  if (!response.ok) {
    throw new Error(data.message || 'API request failed');
  }

  return data;
}

// Example usage in a component:
// const events = await apiClient('/events');
// const newEvent = await apiClient('/events', { method: 'POST', body: JSON.stringify(formData) });
```

#### B. Next.js (App Router)

In your Next.js `.env.local`:
```env
ACE_API_URL=http://localhost:8000/api
ACE_API_KEY=your_generated_64_character_api_key
```

Server Component (`app/events/page.tsx`):
```typescript
async function getEvents() {
  const res = await fetch(`${process.env.ACE_API_URL}/events`, {
    headers: {
      'Authorization': `Bearer ${process.env.ACE_API_KEY}`,
      'Accept': 'application/json',
    },
    next: { revalidate: 60 },
  });

  if (!res.ok) throw new Error('Failed to fetch events');
  const result = await res.json();
  return result.data;
}

export default async function EventsPage() {
  const events = await getEvents();
  return (
    <div>
      {events.map((event: any) => (
        <div key={event.id}>
          <h2>{event.title}</h2>
          <p>{event.description}</p>
        </div>
      ))}
    </div>
  );
}
```

#### C. Nuxt.js 3

In your `nuxt.config.ts`:
```typescript
export default defineNuxtConfig({
  runtimeConfig: {
    public: {
      apiUrl: process.env.ACE_API_URL || 'http://localhost:8000/api',
      apiKey: process.env.ACE_API_KEY,
    }
  }
});
```

Composable (`composables/useAceApi.ts`):
```typescript
export const useAceApi = () => {
  const config = useRuntimeConfig();

  const fetchApi = async <T>(endpoint: string, options = {}) => {
    return await $fetch<T>(`${config.public.apiUrl}${endpoint}`, {
      headers: {
        'Authorization': `Bearer ${config.public.apiKey}`,
        'Content-Type': 'application/json',
      },
      ...options,
    });
  };

  return { fetchApi };
};
```

### 4. CORS Configuration (`config/cors.php`)

Configure allowed origins for local development and production frontends in `.env`:

```env
# Allow local React, Next.js, and Nuxt development ports:
CORS_ALLOWED_ORIGINS=http://localhost:3000,http://localhost:5173,http://localhost:8080
CORS_ALLOWED_METHODS=GET,HEAD,POST,PUT,PATCH,DELETE,OPTIONS
CORS_ALLOWED_HEADERS=Content-Type,Authorization,X-Api-Key,X-Requested-With,Accept
CORS_MAX_AGE=86400
CORS_ALLOW_CREDENTIALS=false
```

### 5. Accessing API Key in Controllers

When `ApiKeyMiddleware` authenticates a request, the key information is available directly on `$request`:

```php
namespace App\Controllers\Api;

use Ace\Controller;
use Ace\Request;

class EventController extends Controller
{
    public function index(Request $request): void
    {
        // Access authenticated API key information:
        $keyName = $request->apiKeyName();          // e.g. "React Frontend"
        $keyRecord = $request->apiKey();            // Full record array
        
        // Permission checking:
        if (!$request->hasPermission('events:read')) {
            $this->error('Forbidden. Missing events:read permission.', 403);
            return;
        }

        $events = $this->eventService->getAll();
        $this->success('Events retrieved', $events);
    }
}
```

### 6. Standardized API Response Format

Always return consistent JSON from API controllers:

```json
// Success Response: $this->success('Events retrieved', $data)
{
  "status": "success",
  "message": "Events retrieved",
  "data": [ ... ]
}

// Error Response: $this->error('Event not found', 404)
{
  "status": "error",
  "message": "Event not found",
  "errors": []
}

// Validation Failure Response (Automatic 422 from FormRequest / $this->validate())
{
  "message": "The given data was invalid.",
  "errors": {
    "title": ["The title field is required."],
    "price": ["This field must be a number."]
  }
}
```

For API errors, Ace can also return an RFC 9457-style Problem Details document.
`ProblemDetails::render()` returns a normal `JsonResponse`, so it works with
route/controller return values and retains the standard status/header handling:

```php
use Ace\ApiException;
use Ace\ProblemDetails;

$router->get('/api/v1/books/{id}', function (string $id) {
    $book = findBook($id);
    if ($book === null) {
        throw new ApiException(
            httpStatus: 404,
            errorCode: 'BOOK_NOT_FOUND',
            detail: 'The requested book was not found.',
            meta: ['resource' => 'book'],
        );
    }

    return ['data' => $book];
});

// From a controller action, return a problem response explicitly when needed:
return ProblemDetails::render(
    status: 422,
    code: 'INVALID_INPUT',
    detail: 'One or more fields are invalid.',
    errors: ['title' => ['The title field is required.']],
);
```

An uncaught `ApiException` is automatically converted to the same
`application/problem+json` response. The payload includes a request ID in
`meta.request_id` and the `X-Request-ID` header; `instance` defaults to the
current request path without its query string. Set `API_PROBLEM_BASE_URL` (or
`api.problem_base_url` in configuration) to use your own problem type URI base;
the default is `urn:ace:problems`. Custom response headers can be passed through
the exception or `ProblemDetails::render()`, except that the framework keeps
the problem content type and request ID authoritative.

`ApiException` includes factories for common API failures, so handlers can
throw a clear, consistent error without repeating status codes and titles:

```php
use Ace\ApiException;

if ($book === null) {
    throw ApiException::notFound('The requested book was not found.');
}

if (!$context->hasAbility('books.update')) {
    throw ApiException::forbidden('BOOK_UPDATE_FORBIDDEN');
}

throw ApiException::validation([
    'title' => ['The title field is required.'],
]);

throw ApiException::rateLimited(30); // Adds a Retry-After: 30 header.
```

Available factories are `validation()`, `invalidQuery()`, `unauthorized()`,
`forbidden()`, `notFound()`, `conflict()`, `rateLimited()`, and `badRequest()`.
They return `ApiException` instances and can be thrown to use Ace's automatic
Problem Details handling. Pass a custom error code/detail where supported, or
use the constructor directly for an application-specific status and metadata.

For a concise HTTP error in either a web route or an API route, use the global
`abort()` helper. It throws immediately; Ace's exception handler sets the HTTP
status and renders its normal HTML error page for browser requests or JSON for
API requests. The optional third argument supplies response headers:

```php
$router->get('/books/{id}', function (string $id) {
    $book = findBook($id);
    if ($book === null) {
        abort(404, 'The requested book was not found.');
    }

    return view('books/show', ['book' => $book]);
});

abort(429, 'Please try again later.', ['Retry-After' => 30]);
```

The status must be between `400` and `599`; if no message is supplied, Ace
uses the standard reason phrase where available. Use `ApiException` instead
when you need a custom Problem Details code, title, errors, or metadata.

---

> **AI AGENTS**: When generating code for an Ace Framework project, ALWAYS follow
> this layered architecture. Generate Services, Repositories, FormRequests, and
> proper Views — even if the user only asks for "a CRUD page". The framework is
> designed for enterprise scale and consistency.

---

## 20. Background Job Queue

Ace includes a **database-backed asynchronous job queue** for offloading
long-running tasks (emails, image processing, reports) to background workers.
No Redis or external daemons required — pure PHP + PDO.

### Creating a Job

```bash
php ace make:job SendWelcomeEmail
```

This generates `app/Jobs/SendWelcomeEmailJob.php`:

```php
<?php
namespace App\Jobs;

use Ace\Job;

class SendWelcomeEmailJob extends Job
{
    public function handle(): void
    {
        $userId = $this->data['user_id'];
        // Send welcome email...
    }

    // Optional: called if job fails after all retries
    public function failed(?\Throwable $e = null): void
    {
        // Log or notify about the failure
    }
}
```

### Dispatching Jobs

```php
use App\Jobs\SendWelcomeEmailJob;
use Ace\Queue;

// Static dispatch (recommended)
SendWelcomeEmailJob::dispatch(['user_id' => 42]);

// Delayed dispatch (60 seconds)
SendWelcomeEmailJob::dispatchLater(60, ['user_id' => 42]);

// Direct Queue::push()
Queue::push(SendWelcomeEmailJob::class, ['user_id' => 42]);

// Global helper
dispatch(SendWelcomeEmailJob::class, ['user_id' => 42]);
```

### Running the Queue Worker

```bash
# Default: processes 'default' queue
php ace queue:work

# With options
php ace queue:work --queue=emails --sleep=5 --tries=5 --stop-when-empty
```

### Queue Management Commands

| Command                       | Description                                      |
|-------------------------------|--------------------------------------------------|
| `php ace make:job <Name>`     | Generate a new background Job class              |
| `php ace queue:work`          | Start processing queued jobs                     |
| `php ace queue:failed`        | List all permanently failed jobs                 |
| `php ace queue:retry <id>`    | Retry a specific failed job                      |
| `php ace queue:retry all`     | Retry all failed jobs                            |
| `php ace queue:clear [queue]` | Delete all pending jobs from a queue             |

### Migration

Run `php ace migrate` — the `m2026_01_01_000003_create_jobs_table.php`
migration creates both `jobs` and `failed_jobs` tables automatically.

### Sync Mode

Set `QUEUE_DRIVER=sync` in `.env` to execute jobs immediately (useful for
development and testing). When no database is configured, jobs also run synchronously.

### Scheduled Tasks

For time-based triggering (instead of dispatching), use the task scheduler:

```php
// routes/console.php
/** @var \Ace\Scheduler $schedule */
$schedule->command('queue:work --stop-when-empty')->everyMinute();
$schedule->call(fn() => \App\Services\ReportService::buildMonthly(), 'Monthly report')->monthlyOn(1, '03:00');
```

```bash
php ace schedule:list   # inspect tasks and next run times
php ace schedule:run    # run tasks that are due (call from cron every minute)
```

See [Task Scheduler](#task-scheduler-schedulerun) for the full frequency list.

---

## 21. ActiveRecord Relationships

Ace models support four relationship types via fluent **Relation** objects
that wrap the QueryBuilder for chainable, lazy-loaded queries.

### Defining Relationships

```php
use Ace\Model;
use Ace\Relations\HasOne;
use Ace\Relations\HasMany;
use Ace\Relations\BelongsTo;
use Ace\Relations\BelongsToMany;

class User extends Model
{
    // One-to-One: User has one Profile
    public function profile(): HasOne
    {
        return $this->hasOne(Profile::class);
        // Convention: profiles.user_id → users.id
    }

    // One-to-Many: User has many Posts
    public function posts(): HasMany
    {
        return $this->hasMany(Post::class);
        // Convention: posts.user_id → users.id
    }

    // Many-to-Many: User has many Roles via pivot table
    public function roles(): BelongsToMany
    {
        return $this->belongsToMany(Role::class, 'role_user');
        // Pivot: role_user.user_id, role_user.role_id
    }
}

class Post extends Model
{
    // Inverse: Post belongs to a User
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
        // Convention: posts.user_id → users.id
    }
}
```

### Usage

```php
// Property access — executes query and caches result
$user->profile;  // Profile|null
$user->posts;    // array of Post
$user->roles;    // array of Role

// Method call — returns Relation for chaining
$user->posts()->where('status', 'published')->orderBy('id', 'DESC')->get();
$user->roles()->where('name', 'admin')->first();

// Many-to-Many pivot operations
$user->roles()->attach($roleId);
$user->roles()->detach($roleId);
$result = $user->roles()->sync([1, 2, 3]); // transaction-safe diff: attached/detached/updated
$user->roles()->syncWithoutDetaching([4]);

// Eager loading (nested paths + pivot relations)
$users = User::query()->with(['posts.comments', 'profile', 'roles'])->get();

// Relationship filters & counts
$users = User::query()
    ->whereHas('posts', fn($q) => $q->where('status', 'published'))
    ->whereHas('roles', fn($q) => $q->where('name', 'Admin'))
    ->whereDoesntHave('bannedRecords')
    ->withCount([
        'posts',
        'posts as published_posts' => fn($q) => $q->where('status', 'published'),
    ])
    ->get();

// Count-based relation filter
$activeUsers = User::query()->whereHas('posts', null, '>=', 3)->get();
```

### Convention Defaults

| Relationship    | Foreign Key Convention        | Local Key |
|-----------------|-------------------------------|-----------|
| `hasOne`        | `{model}_id` on related table | `id`      |
| `hasMany`       | `{model}_id` on related table | `id`      |
| `belongsTo`     | `{related}_id` on this table  | `id`      |
| `belongsToMany` | `{model}_id` on pivot table   | `id`      |

All keys are customizable via method parameters.

---

## 22. Interactive Console (Tinker)

Ace includes an interactive **REPL** (Read-Eval-Print Loop) console for
live debugging, database queries, and quick prototyping — similar to Laravel's Tinker.

### Starting the Console

```bash
php ace tinker
```

### Example Session

```
💬 Ace Interactive Console (Tinker)
--------------------------------------------------------
>>> 1 + 1
=> 2

>>> "Hello " . "World"
=> 'Hello World'

>>> User::count()
=> 42

>>> User::first()
=> App\Models\User {"id":1,"name":"John","email":"john@example.com"}

>>> Queue::size()
=> 3

>>> exit
Goodbye!
```

### Features

- **Auto-aliases**: All `app/Models/*.php` classes are aliased to root namespace
  (`User` instead of `App\Models\User`).
- **Model pretty-printing**: Model instances are displayed as class name + JSON.
- **Error handling**: Exceptions are caught gracefully with file/line info.
- **Commands**: `exit`/`quit`/`q` to leave, `clear`/`cls` to clear screen.
- **Full framework boot**: Database, config, helpers, and all services are available.

---

## 23. Multi-Template Presentation Layer

The **Multi-Template Layer** allows a single Ace application to render multiple visual designs (e.g. `minimal`, `premium`, `creative`) using the exact same underlying controllers, services, repositories, database models, carts, and authentication state.

Switching templates changes **only the presentation**; no session data, authentication credentials, customer shopping cart, or backend business logic is touched or reset.

### Directory Structure

Templates integrate cleanly with the existing `views/` directory:

```text
views/
├── templates/
│   ├── minimal/
│   │   ├── layouts/
│   │   │   └── main.php
│   │   └── shop/
│   │       └── index.php
│   ├── premium/
│   │   ├── layouts/
│   │   │   └── main.php
│   │   └── shop/
│   │       └── index.php
│   └── creative/
│       ├── layouts/
│       │   └── main.php
│       └── shop/
│           └── index.php
├── layouts/
│   └── main.php          (Shared fallback layout)
├── shop/
│   └── index.php         (Shared fallback view)
└── home.php
```

### View Resolution Order

When `TEMPLATES_ENABLED=true`:
1. **Active Template View**: `views/templates/{active}/{view}.php`
2. **Fallback Template View**: `views/templates/{fallback}/{view}.php` (if distinct from active)
3. **Shared / Root View**: `views/{view}.php`

If a template only customizes certain pages (e.g. storefront), all other views (admin panels, auth pages, errors) automatically fall back to standard root views without duplicating code.

### Configuration (`config/templates.php`)

```php
return [
    'enabled' => env('TEMPLATES_ENABLED', true),
    'default' => 'minimal',
    'strategy' => 'session', // 'session', 'visit', 'persistent', 'random', or 'fixed'
    'available' => [
        'minimal',
        'premium',
        'creative',
    ],
    'fallback' => 'minimal',
    'allow_overrides' => true,
    'allow_customer_selection' => false,
];
```

### Supported Selection Policies

| Policy | Strategy Identifier | Description |
|---|---|---|
| **Policy A** | `session` | Assigned once per new session; stable across requests for that session. |
| **Policy B** | `visit` | Assigned per visit; uses a 30-minute inactivity cookie to track navigation. |
| **Policy C** | `persistent` | Retained across sessions via 1-year first-party cookie or user account preference. |
| **Policy D** | `random` | Random selection per request (useful for testing layouts; preserves all data). |
| **Policy E** | `fixed` | Always uses the configured `default` template. |

### Controller & View API

Controllers don't need to know which template is active:

```php
class ProductController extends Controller
{
    public function index(): string
    {
        $products = $this->productService->getAll();
        $cart = $this->cartService->getCart();

        // Standard render call — automatically routed through active template!
        return view('shop.products.index', [
            'products' => $products,
            'cart' => $cart,
        ]);
    }

    // Optional: Explicit template override for a specific action/landing page
    public function specialLanding(): string
    {
        return $this->render('promo', ['data' => $data], 'creative');
    }
}
```

### Blade Directives & Helpers

- `@activeTemplate` — outputs the current active template identifier (e.g. `minimal`).
- `@template('creative') ... @endtemplate` — conditional block rendered only under a specific template.
- `@templateAsset('css/theme.css')` — loads template-specific asset or falls back to shared asset.
- `active_template()` — returns active template string.
- `template('premium')` — switches or inspects `TemplateManager`.

### CLI Generator

Generate a new visual template scaffold with one command:

```bash
php ace make:template modern
```

---

## 24. API Idempotency & Mutation Deduplication

Ace implements **Stripe-standard Idempotency-Key support** for mutation endpoints (`POST`, `PUT`, `PATCH`, `DELETE`). This prevents duplicate transactions, accidental double-orders, and payment collisions caused by network retries or client double-submits.

### How It Works

1. Client sends an HTTP mutation with the `Idempotency-Key` or `X-Idempotency-Key` header (typically a UUIDv4):
   ```http
   POST /api/orders HTTP/1.1
   Host: example.com
   Authorization: Bearer ace_key_...
   Idempotency-Key: 9b1deb4d-3b7d-4bad-9bdd-2b0d7b3dcb6d
   Content-Type: application/json

   {"plan_id": 12, "amount": 99.00}
   ```
2. **First Request**: The `IdempotencyMiddleware` locks the key as `pending`, hashes the request method, URI, and JSON payload, runs your controller/service, captures the HTTP response (status + body), and stores it for 24 hours.
3. **Subsequent Retries**: If the same key arrives with the exact same payload, the controller is **not re-executed**. The cached response is replayed immediately with the header `Idempotent-Replayed: true`.
4. **Concurrent Requests**: If two threads send the same key simultaneously, the second receives `409 Conflict` (`Retry-After: 2`) until the first completes.
5. **Payload Mismatch Protection**: If an attacker or client re-uses an existing key with a different payload (e.g. altered amount), Ace rejects it with `422 Unprocessable Entity`.

### Route Registration

Apply `IdempotencyMiddleware` to sensitive mutation endpoints in `routes/api.php` or `routes/web.php`:

```php
use Ace\Middlewares\ApiKeyMiddleware;
use Ace\Middlewares\IdempotencyMiddleware;

// Require idempotency on payment/order routes
$router->post('/api/orders', [OrderController::class, 'store'], [
    ApiKeyMiddleware::class,
    IdempotencyMiddleware::class,
]);
```

### CLI Maintenance

Purge expired idempotency keys from the database (ideal for recurring cron jobs):

```bash
php ace idempotency:purge
```




## 25. Multi-Gateway Payments & Webhook Idempotency

Ace ships with a unified multi-gateway payment system supporting **Paystack**, **Flutterwave**, **Stripe**, and **Cryptocurrency** (NOWPayments / Coinbase Commerce) out of the box — all with built-in idempotency protection to prevent duplicate charges or double-crediting accounts.

### Configuration

All gateway credentials live in `config/payment.php`. Set the following `.env` keys:

```bash
# Default driver
PAYMENT_DEFAULT_DRIVER=paystack

# Paystack
PAYSTACK_PUBLIC_KEY=pk_test_xxx
PAYSTACK_SECRET_KEY=sk_test_xxx

# Flutterwave
FLW_PUBLIC_KEY=FLWPUBK_TEST-xxx
FLW_SECRET_KEY=FLWSECK_TEST-xxx
FLW_SECRET_HASH=your_webhook_secret_hash

# Stripe
STRIPE_PUBLIC_KEY=pk_test_xxx
STRIPE_SECRET_KEY=sk_test_xxx
STRIPE_WEBHOOK_SECRET=whsec_xxx

# Cryptocurrency (NOWPayments / Coinbase)
CRYPTO_PROVIDER=nowpayments   # or "coinbase"
CRYPTO_API_KEY=xxx
CRYPTO_IPN_SECRET=xxx
```

### Quick Start — Using the `payment()` Helper

```php
// Initialize a Paystack payment (default driver)
$result = payment()->initialize(
    email: 'customer@example.com',
    amount: 5000.00,
    callbackUrl: url('/payment/callback'),
);
// Redirect: $result['checkout_url']

// Verify a transaction
$verification = payment()->verify($reference);
if ($verification['status'] === 'success') {
    // Credit the user's account
}
```

### Switching Gateways

```php
// Use Stripe
$result = payment('stripe')->initialize('user@app.com', 29.99, url('/callback'));

// Use Flutterwave
$result = payment('flutterwave')->initialize('user@app.com', 5000, url('/callback'));

// Use Crypto (NOWPayments)
$result = payment('crypto')->initialize('user@app.com', 100.0, url('/callback'), null, [
    'pay_currency' => 'BTC',
    'price_currency' => 'USD',
]);
```

### Static Facade Syntax

```php
use Ace\Payment;

$result = Payment::driver('stripe')->initialize('user@app.com', 29.99, url('/callback'));
$status = Payment::verify($reference);
```

### Idempotent Payment Initialization

Prevents duplicate charges when the client retries (network timeout, browser refresh, etc.):

```php
// Same idempotency key = same checkout session returned, never a double charge
$result = payment()->idempotentInitialize(
    idempotencyKey: $request->header('Idempotency-Key'),
    email: 'customer@example.com',
    amount: 5000.00,
    callbackUrl: url('/payment/callback'),
);

if ($result['_idempotent_replay'] ?? false) {
    // This was a cached replay, not a new transaction
}
```

### Idempotent Webhook Processing

Prevents double-crediting accounts when payment gateways retry webhooks:

```php
// In your webhook controller:
public function handlePaystackWebhook()
{
    $payload = file_get_contents('php://input');
    $signature = $_SERVER['HTTP_X_PAYSTACK_SIGNATURE'] ?? '';

    if (!payment('paystack')->verifyWebhookSignature($payload, $signature)) {
        return response()->json(['error' => 'Invalid signature'], 403);
    }

    $event = json_decode($payload, true);
    $eventId = $event['data']['reference'];

    $result = payment()->idempotentWebhook($eventId, function() use ($event) {
        // This closure only executes ONCE per unique event
        $verification = payment()->verify($event['data']['reference']);
        if ($verification['status'] === 'success') {
            // Credit user balance, issue ticket, fulfill order...
            return ['credited' => true, 'amount' => $verification['amount']];
        }
        return ['credited' => false];
    });

    // $result['replayed'] === true means this webhook was already processed
    return response()->json(['ok' => true]);
}
```

### Paystack Transfers / Payouts

```php
$paystack = payment('paystack');

// Create a transfer recipient
$recipient = $paystack->createTransferRecipient(
    name: 'John Doe',
    accountNumber: '0123456789',
    bankCode: '058', // GTBank
);

// Initiate a payout
$transfer = $paystack->initiateTransfer(
    amount: 50000.00,
    recipientCode: $recipient['recipient_code'],
    reason: 'Event host payout',
);
```

### Custom Gateway Drivers

Register your own payment gateway at runtime:

```php
payment()->extend('momo', function() {
    return new MoMoGateway();
});

$result = payment('momo')->initialize('user@app.com', 500, url('/callback'));
```

### Webhook Signature Verification by Provider

| Gateway      | Header                       | Algorithm     |
|--------------|------------------------------|---------------|
| Paystack     | `X-Paystack-Signature`       | HMAC-SHA512   |
| Flutterwave  | `verif-hash`                 | Secret Hash   |
| Stripe       | `Stripe-Signature`           | HMAC-SHA256   |
| NOWPayments  | `x-nowpayments-sig`          | HMAC-SHA512   |
| Coinbase     | `X-CC-Webhook-Signature`     | HMAC-SHA256   |

---

## 26. Enterprise Operations, Querying & Caching

### Advanced QueryBuilder

```php
// Reporting: grouping, aggregates, and HAVING
$rows = Order::query()
    ->selectRaw('customer_id, SUM(total) AS revenue')
    ->where('status', 'paid')
    ->groupBy('customer_id')
    ->havingRaw('SUM(total) > :minimum', ['minimum' => 1000])
    ->orderBy('revenue', 'DESC')
    ->get();

$total = Order::query()->where('status', 'paid')->sum('total');
$avg = Order::query()->avg('total');
$ids = Order::query()->orderBy('id')->pluck('id');
$names = User::query()->pluck('name', 'id');

// Atomic counter updates
Order::query()->where('id', 42)->increment('retry_count');
Account::query()->where('id', 7)->decrement('credits', 5, ['updated_at' => date('Y-m-d H:i:s')]);

// Explicit row locking (ignored automatically on SQLite)
$account = Account::query()->where('id', 7)->lockForUpdate()->first();

// Aliases, distinct, computed columns, subqueries, joins
$posts = Post::query()
    ->select('title as post_title', 'views')
    ->addSelect('user_id')
    ->distinct()
    ->selectSub(
        fn($q) => $q->from('comments')->selectRaw('COUNT(*)')->whereColumn('comments.post_id', '=', 'posts.id'),
        'comments_count'
    )
    ->whereColumn('posts.user_id', '=', 'users.id')
    ->joinSub($commentCounts, 'cc', 'cc.post_id', '=', 'posts.id')
    ->get();

// EXISTS / NOT EXISTS subqueries
Post::query()
    ->whereExists(fn($q) => $q->from('comments')->selectRaw('1')
        ->whereColumn('comments.post_id', '=', 'posts.id')->where('approved', 1))
    ->get();

// Large datasets: stream or keyset-chunk instead of OFFSET paging
foreach (Post::query()->cursor() as $post) { /* one model at a time */ }
Post::query()->chunkById(500, function ($posts) { /* batch */ });
foreach (Post::query()->lazy(1000) as $post) { /* chunked generator */ }

// Full-table mutation protection (throws LogicException unless opted in)
Order::query()->where('id', 42)->update(['status' => 'paid']);
Order::query()->allowFullTableMutations()->update(['archived' => 1]);
```

- `selectRaw()`, `groupByRaw()`, `havingRaw()` accept named bindings.
- `lockForUpdate()` and `lockShared()` emit `FOR UPDATE` / `FOR SHARE` or
  `LOCK IN SHARE MODE` based on the active driver (`pgsql` vs MySQL/MariaDB).
- Parameter binding preserves integer, boolean, and null types.
- Identifier quoting is driver-aware (MySQL/SQLite backticks, PostgreSQL double quotes)
  across the QueryBuilder, Model CRUD, and relationship pivot operations.
- `update()`, `delete()`, `increment()`, and `decrement()` refuse to run without a
  `WHERE` condition unless `allowFullTableMutations()` is explicitly called.
- `whereColumn()`, `whereExists()`, `whereNotExists()`, `joinSub()`, `crossJoin()`,
  `selectSub()`, `addSelect()`, `addSelectRaw()`, `distinct()`, `whereHas()`,
  `whereDoesntHave()`, `withCount()`, `chunkById()`, `cursor()`, and `lazy()` are
  available for enterprise querying.

### Application Cache

```php
use Ace\Cache;

Cache::put('settings.currencies', $data, 3600);
$value = Cache::get('settings.currencies', []);
$value = Cache::remember('reports.monthly', 300, fn() => buildReport());
Cache::increment('rate.hits', 1, 60);
Cache::forget('settings.currencies');
```

Files are stored in `storage/cache` with atomic writes and TTL support.

Tag-scoped caching lets you invalidate groups of keys at once:

```php
Cache::tags('users')->put('users.all', $users, 300);
Cache::tags(['users', 'dashboard'])->remember('dashboard.stats', 60, fn() => buildStats());

Cache::tags('users')->flush();   // drops every key recorded under the "users" tag
```

Keys written through a tagged cache are tracked in tag index files (`ace_tags_*.json`); `Cache::flush()` clears them too. Unrelated keys are never touched by a tagged flush.

### Configuration Auto-Loading & Feature Toggles

Every PHP file under `config/` is loaded automatically by `Ace\Config::load()`
(`config/foo.php` becomes `config('foo.*')`; `config/database.php` maps to
`config('db.*')`; `config/events.php` remains reserved for event listeners).
Settings in `.env` override defaults, and feature toggles can be disabled from
`config/security.php`, `config/logging.php`, `config/cache.php`, or `.env`:

```env
REQUEST_ID_ENABLED=true
LOG_ENABLED=true
LOG_FORMAT=text          # text | json
LOG_LEVEL=debug          # debug|info|warning|error|critical
LOG_FILE=storage/logs/app.log
CACHE_PATH=storage/cache

FIREWALL_ENABLED=true
FIREWALL_MODE=block      # block | monitor
SECURITY_HEADERS_ENABLED=true
RATE_LIMIT_ENABLED=true
RATE_LIMIT_LIMIT=60
RATE_LIMIT_WINDOW=60
CORS_ENABLED=true
CSRF_ENABLED=true
MAINTENANCE_CHECK_ENABLED=true
```

All features work by default; set any toggle to `false` to disable it. The
`Application` boot process automatically configures `Logger`, `Cache`,
`Firewall`, rate limiting, and request IDs from these config values.

### Structured Logs & Request Correlation

- Every `Application` instance generates/accepts `X-Request-Id` and echoes it
  back on the response (unless `REQUEST_ID_ENABLED=false`). Use `request_id()`
  in controllers/views.
- `Ace\RequestContext::current()` exposes the per-application context, also
  available as `$app->requestContext` or through the container. It carries the
  request ID, trusted client IP, user agent, and optional identity/ability data;
  your authentication middleware should populate `userId`, `role`, `abilities`,
  and related fields after validating credentials. Use `hasRole('editor')` with
  any role name defined by your project, `isGuest()` or `isAuthenticated()` for
  authentication state, and `hasAbility()` for permission checks. `isAdmin()`
  remains an optional shortcut for the framework's common admin role names.

- `Logger` is wired to `config/logging.php` automatically: set `LOG_FORMAT=json`
  for newline-delimited JSON logs, `LOG_LEVEL` for minimum severity, or
  `LOG_ENABLED=false` to disable file logging.
- `Logger::info($message, $context)`, `warning`, `error`, `debug`, and
  `exception` include the request ID automatically.
- 5xx exceptions handled by the framework are logged automatically through
  `Logger::exception()`.

For example, authentication middleware can populate the context after it has
validated the session or token; controllers and other services can then use
the same request-scoped identity and permission data:

```php
use Ace\RequestContext;

$context = RequestContext::current();
$context->userId = (int) $user['id'];
$context->role = (string) ($user['role'] ?? 'user');
$context->abilities = $user['abilities'] ?? [];

if ($context->isAuthenticated() && $context->hasAbility('profile.update')) {
    // Allow the profile update.
}
```

Use your application's role and ability names; a project that does not use
roles can rely on abilities alone. Leave `userId` unset for an unauthenticated
request, for which `isGuest()` returns `true`.

### Health Checks and Config Cache

```bash
php ace health         # checks PHP/extensions, storage dirs, database connection
php ace config:cache   # caches resolved config to storage/framework/config.php
php ace config:clear   # removes cached config
php ace cache:clear    # flushes application cache entries
```

`public/index.php` and the CLI use `Ace\Config::load()`, which automatically
prefers the cached config when present. Clear and rebuild after deploying new
environment values.

### Production Checklist

- Deploy behind nginx + PHP-FPM or FrankenPHP/RoadRunner; never use `php -S`.
- Enable OPcache (and preload where supported); build with
  `composer install --no-dev --optimize-autoloader --classmap-authoritative`.
- Run `php ace config:cache` and `php ace view:clear` after deploy.
- Run `php ace health` as a deploy smoke check and expose `/health` using
  `Ace\HealthCheck::run()`.
- Do not auto-run migrations in production; run `php ace migrate` in the deploy
  pipeline. Set `APP_AUTO_MIGRATE=false` to force-disable web auto-migrations.
- Ship logs to a central collector (JSON format is ready for this).
- Keep backups and test restores; use HTTPS and secure cookies.


---

## 27. Authorization: Policies & Gate

Policies keep authorization rules in dedicated classes instead of scattering
`if ($user->role === 'admin')` checks across Controllers, Services, or Views.
They fit naturally beside the other layers:

| Layer | Role in authorization |
|-------|-----------------------|
| **Model** (`app/Models/`) | The resource being acted on (`Post`, `Order`, ...) |
| **Policy** (`app/Policies/`) | Answers "can this user do this to this model?" |
| **Gate** (`Ace\Gate`) | Resolves abilities to policies and global callbacks |
| **Controller** | Calls `$this->authorize(...)` / `$this->can(...)` early in the action |
| **FormRequest** | Checks authorization inside `authorize()` with `$this->can(...)` |
| **Middleware** (`CanMiddleware`) | Optional route-level guard for global or model abilities |
| **View** | `@can` / `@cannot` / `can()` / `cannot()` / `$model->can()` |
| **Service / Repository** | Stay focused on business logic and data access (no auth checks) |

### 1. Create a Policy

```bash
php ace make:policy Post
# Creates app/Policies/PostPolicy.php
```

Policies are auto-discovered by convention:

```
App\Models\Post  =>  App\Policies\PostPolicy
```

Override the mapping in `config/policies.php` (or `Gate::policy()`):

```php
// config/policies.php
return [
    'namespace' => 'App\\Policies',
    'map' => [
        \App\Models\Post::class => \App\Policies\PostPolicy::class,
    ],
];
```

```php
<?php

namespace App\Policies;

use Ace\Model;
use Ace\Policy;
use App\Models\Post;

class PostPolicy extends Policy
{
    // Optional: runs before every ability. Return true = allow all,
    // false = deny all, null = continue to the specific ability method.
    public function before(?Model $user, string $ability, mixed ...$arguments): ?bool
    {
        return $this->hasRole($user, 'super-admin') ? true : null;
    }

    public function viewAny(?Model $user): bool
    {
        return $user !== null;
    }

    public function view(?Model $user, Post $post): bool
    {
        return $this->allow(); // or return true;
    }

    public function create(?Model $user): bool
    {
        return $user !== null;
    }

    public function update(?Model $user, Post $post): bool
    {
        return $this->isOwner($user, $post) || $this->hasRole($user, 'editor');
    }

    public function delete(?Model $user, Post $post): bool
    {
        return $this->isOwner($user, $post) || $this->hasRole($user, 'admin');
    }

    public function restore(?Model $user, Post $post): bool
    {
        return $this->delete($user, $post);
    }

    public function forceDelete(?Model $user, Post $post): bool
    {
        return $this->hasRole($user, 'admin');
    }
}
```

Ability methods are plain `bool` methods. The first argument is always the
actor (`$user`, nullable for guests). Data arguments follow:
`Gate::allows('create', Post::class)` calls `create($user)` while
`Gate::allows('update', $post)` calls `update($user, $post)`.
Kebab/snake abilities are normalized: `'publish-post'` → `publishPost($user, $post)`.

### 2. Policy Base Helpers

| Helper | Purpose |
|--------|---------|
| `$this->allow()` / `$this->deny()` | Readable boolean returns |
| `$this->isAuthenticated($user)` | `$user !== null` |
| `$this->isOwner($user, $model, 'user_id')` | Compare user ID with an owner column |
| `$this->owns($user, $model)` | Checks `user_id`, falls back to `author_id` |
| `$this->hasRole($user, 'admin', 'editor')` | Uses `$user->hasRole()` or the `roles` attribute |
| `$this->hasPermission($user, 'posts:publish')` | Uses `$user->hasPermission()` or `permissions` attribute |

### 3. Gate API (Main Functions)

| Method | Description |
|--------|-------------|
| `Gate::allows($ability, ...$args)` | `bool` for the current user |
| `Gate::denies($ability, ...$args)` | Inverse of `allows()` |
| `Gate::allowsFor($user, $ability, ...$args)` | `bool` for a specific user |
| `Gate::any([$a, $b], ...$args)` / `none(...)` | Check multiple abilities |
| `Gate::authorize($ability, ...$args)` | Throws `AuthorizationException` (HTTP 403) if denied |
| `Gate::authorizeFor($user, $ability, ...$args)` | Authorize a specific user |
| `Gate::define($ability, callable $callback)` | Global ability not tied to a model |
| `Gate::policy($modelClass, $policyClass)` | Explicit model → policy mapping |
| `Gate::policies(array $map)` | Register multiple mappings |
| `Gate::getPolicyFor($modelOrClass)` | Resolve the policy instance |
| `Gate::withUser($user, fn() => ...)` | Run a callback as a specific actor |
| `Gate::user()` | Current actor (explicit `$app->user`) |
| `Gate::reset()` | Clear registry (used by tests / app boot) |

Global abilities (not tied to a model):

```php
Gate::define('manage-settings', fn($user) => $user && $user->is_admin == 1);

if (Gate::allows('manage-settings')) {
    // ...
}
```

### 4. Using Policies in the Application

**Controller** — authorize at the top of the action:

```php
public function update(Request $request, int $id): void
{
    $post = $this->postService->find($id);

    $this->authorize('update', $post);   // 403 if denied (JSON 403 for API/AJAX)
    // or $this->can('update', $post) for conditionals

    $data = $this->validate(['title' => 'required|string|max:255']);
    $this->postService->update($post, $data);
}
```

Class-level abilities use the model class name:

```php
$this->authorize('create', Post::class);
$this->authorize('viewAny', Post::class);
```

**FormRequest** — check authorization before validation:

```php
public function authorize(): bool
{
    return $this->can('update', Post::class); // or pass a model instance
}
```

**Model** — quick instance checks:

```php
$post->can('update');           // uses current user
$post->can('update', $user);    // uses a specific user
$post->cannot('delete');
```

**Route middleware** — optional route-level guard:

```php
use Ace\Middlewares\CanMiddleware;

// Global ability
$router->get('/settings', [SettingsController::class, 'index'])
    ->middleware(new CanMiddleware('manage-settings'));

// Class-level ability
$router->post('/posts', [PostController::class, 'store'])
    ->middleware(new CanMiddleware('create', Post::class));

// Model ability — resolves {id} (or {post}) via Post::query()->findOrFail(...)
$router->put('/posts/{id}', [PostController::class, 'update'])
    ->middleware(new CanMiddleware('update', Post::class, 'id'));
```

**Views** — Blade-like directives and helpers:

```php
@can('update', $post)
    <a href="/posts/{{ $post->id }}/edit">Edit</a>
@else
    <span>Read only</span>
@endcan

@cannot('delete', $post)
    <span>Protected</span>
@endcannot

@if(can('create', \App\Models\Post::class))
    <a href="/posts/create">New Post</a>
@endif
```

**API requests** — `Gate::authorize()` failures are returned as the standard JSON
error envelope with HTTP 403 when the request is `/api/*` or expects JSON.
API-key permissions remain a separate concern via `ApiPermissionMiddleware`
(`$request->hasPermission('users:read')`).

### 5. How a check is evaluated

1. If a global ability is defined with `Gate::define()`, it runs first.
2. The policy is resolved from the first argument:
   - model instance → policy for that model class (parent classes are checked too)
   - class string (`Post::class`) → policy for that class (argument is not passed to the method)
3. If the policy defines `before()`, it runs next (true/false short-circuits; null continues).
4. The matching ability method runs (`update`, `viewAny`, `publishPost`, ...).
5. Any deny in `Gate::authorize()` throws `Ace\Exceptions\AuthorizationException` (code 403).

### 6. Testing

```php
Gate::withUser($user, function () use ($post) {
    $this->assertTrue(Gate::allows('update', $post));
});

Gate::allowsFor($user, 'update', $post); // no global state change
```

---

## 28. Schema & Model-Driven Databases

Ace's Schema layer lets you declare your database structure **once in PHP** and
use it to create tables, inspect the live database, detect drift, and derive
model casting/validation — consistently across **MySQL/MariaDB, SQLite and
PostgreSQL**.

### Why

- **Cross-platform SQL**: the same `Blueprint` compiles to the correct SQL for
  each driver (auto-increment PKs, booleans, JSON, enums, UUIDs, timestamps, FKs).
- **Checks in the model**: `defineSchema()` gives models schema-derived casts
  and validation rules automatically, and lets you verify the real table.
- **Easy creation & sync**: `Schema::create()` in migrations or
  `php ace schema:sync` to add missing tables/columns/indexes safely.
- **Drift detection**: `php ace schema:check` tells you if the live database
  differs from the declared schema (missing/extra columns, type/nullability/
  default/index/foreign-key mismatches).

### 1. Declaring a Schema on a Model

```php
<?php

namespace App\Models;

use Ace\Model;
use Ace\Schema\Blueprint;

class Post extends Model
{
    public static function tableName(): string { return 'posts'; }
    public function primaryKey(): string { return 'id'; }
    public function rules(): array { return []; }

    public static function defineSchema(Blueprint $table): void
    {
        $table->id();                                  // PK auto-increment
        $table->string('title', 200);
        $table->string('slug', 100)->unique();
        $table->text('body')->nullable();
        $table->decimal('price', 10, 2)->default(0);
        $table->boolean('published')->default(false);
        $table->enum('status', ['draft', 'published'])->default('draft');
        $table->json('meta')->nullable();
        $table->timestamp('published_at')->nullable();
        $table->foreignId('user_id')->constrained()->cascadeOnDelete();
        $table->timestamps();                          // created_at + updated_at
        $table->index(['status', 'published']);
    }
}
```

When a model declares `defineSchema()`:

- **Casts** are derived automatically (`integer` → `int`, `decimal/float` → `float`,
  `boolean` → `bool`, `json/jsonb` → `array`, dates → `datetime`, others → `string`).
  Explicit `$casts` entries still win.
- **Validation rules** are derived (required/nullable based on nullability + default,
  string `max:length`, `integer`/`numeric`/`boolean`/`date`, `in:` for enums, and
  `unique:table,column` for single-column unique indexes). Explicit `rules()` entries
  override per attribute. Both are merged in `Model::validate()`.
- **Column list for saves** comes from the schema (no `DESCRIBE` query needed).
- `Post::ensureSchema()` creates/syncs the table.
- `Post::checkSchema()` returns a `SchemaDiff`.

### 2. Schema Blueprint API

**Columns**

| Method | Example | Notes |
|--------|---------|-------|
| `id()` | `$table->id()` | Big auto-increment primary key |
| `increments()` / `bigIncrements()` | `$table->increments('id')` | Int / big int auto-increment PK |
| `string($name, $length = 255)` | `$table->string('name', 120)` | `VARCHAR` |
| `char($name, $length = 255)` | | `CHAR` |
| `text()` / `mediumText()` / `longText()` | | Text types |
| `integer()` / `bigInteger()` / `smallInteger()` / `tinyInteger()` | | Integer types |
| `decimal($name, $p = 10, $s = 2)` | `$table->decimal('price', 10, 2)` | Precision/scale |
| `float()` / `double()` | | Floating point |
| `boolean($name)` | | Boolean |
| `json()` / `jsonb()` | | JSON (`JSON` MySQL, `JSONB` PG, `TEXT` SQLite) |
| `uuid($name = 'uuid')` | | `UUID` PG, `CHAR(36)` MySQL/SQLite |
| `date()` / `dateTime()` / `timestamp()` / `time()` | | Date/time types |
| `binary()` | | `BLOB` / `BYTEA` |
| `enum($name, array $values)` | `$table->enum('status', ['a','b'])` | MySQL `ENUM`, others `VARCHAR` + `CHECK` |
| `foreignId($name)` | `$table->foreignId('user_id')` | Unsigned big int for FKs |
| `timestamps($nullable = true)` | `$table->timestamps()` | `created_at`, `updated_at` |
| `softDeletes($name = 'deleted_at')` | | Nullable timestamp |
| `rememberToken()` | | Nullable string(100) |

**Column modifiers (chainable)**

`->nullable()`, `->default($value)`, `->defaultRaw('CURRENT_TIMESTAMP')`,
`->useCurrent()`, `->unique()`, `->index()`, `->primary()`, `->autoIncrement()`,
`->unsigned()`, `->comment('...')`,
`->constrained(?$table, $column = 'id')`,
`->references($column)->on($table)`, `->onDelete('cascade')`, `->onUpdate(...)`,
`->cascadeOnDelete()`, `->nullOnDelete()`.

**Table-level indexes / keys**

```php
$table->primary(['a', 'b']);
$table->unique('email');                // or $table->unique(['tenant_id', 'email'], 'custom_name')
$table->index(['status', 'created_at']);
$table->foreign('user_id')->references('id')->on('users')->onDelete('cascade');
```

### 3. Creating Tables in Migrations

`Ace\Migration` provides `createTable()`, `dropTable()`, `syncTable()` and
`schema()` helpers bound to the migration's PDO connection:

```php
<?php

use Ace\Migration;
use Ace\Schema\Blueprint;

class m2026_12_22_000001_create_posts_table extends Migration
{
    public function up(): void
    {
        $this->createTable('posts', function (Blueprint $table) {
            $table->id();
            $table->string('title', 200);
            $table->text('body')->nullable();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->timestamps();
            $table->index('title');
        });
    }

    public function down(): void
    {
        $this->dropTable('posts');
    }
}
```

Existing raw-SQL migrations continue to work unchanged.

### 4. Schema Facade

```php
use Ace\Schema;
use Ace\Schema\Blueprint;

// Create (executes SQL for the active driver)
Schema::create('posts', function (Blueprint $table) {
    $table->id();
    $table->string('title');
    $table->timestamps();
});

// Preview SQL without executing (for any driver)
$mysqlSql  = Schema::toSql('posts', fn(Blueprint $t) => ..., 'mysql');
$sqliteSql = Schema::toSql('posts', fn(Blueprint $t) => ..., 'sqlite');
$pgsqlSql  = Schema::toSql('posts', fn(Blueprint $t) => ..., 'pgsql');

// Model-driven SQL
$sql = Schema::sqlForModel(Post::class, 'mysql');

// Inspect the live database
$table = Schema::describe('posts');       // normalized columns/indexes/foreign_keys
Schema::hasTable('posts');
Schema::getColumnListing('posts');

// Diff / check
$diff = Schema::check('posts', fn(Blueprint $t) => ...);
$diff = Schema::checkModel(Post::class);
if (!$diff->isEmpty()) {
    foreach ($diff->summary() as $line) { echo $line . PHP_EOL; }
}

// Safe sync: creates missing table, adds missing columns/indexes (and FKs on MySQL/PgSQL)
$result = Schema::syncModel(Post::class);
// $result = ['created' => bool, 'added_columns' => [...], 'added_indexes' => [...],
//            'dropped_columns' => [...], 'sql' => [...], 'diff' => SchemaDiff]

// Optionally drop columns present in DB but not in the schema
Schema::syncModel(Post::class, dropExtra: true);
```

### 5. SchemaDiff

`Schema::check()` / `checkModel()` returns `Ace\Schema\SchemaDiff`:

| Property / method | Meaning |
|-------------------|---------|
| `$diff->tableMissing` | Table does not exist |
| `$diff->missingColumns` | Columns in blueprint but not in DB |
| `$diff->extraColumns` | Columns in DB but not in blueprint |
| `$diff->mismatchedColumns` | Type/nullability/default/primary differences with `issues[]` |
| `$diff->missingIndexes` | Indexes expected but not present |
| `$diff->extraIndexes` | Indexes present but not expected |
| `$diff->missingForeignKeys` | Foreign keys expected but not present |
| `$diff->isEmpty()` | `true` when the database matches exactly |
| `$diff->isRepairable()` | `true` when safe sync can add missing objects |
| `$diff->unresolvedIssues()` | Extra columns, type mismatches, extra indexes, missing FKs |
| `$diff->summary()` | Human-readable lines |

`sync` is **non-destructive** by default: type changes and extra columns are
reported for a manual migration rather than altered/dropped automatically.
Pass `--drop-extra` (CLI) or `dropExtra: true` to drop extra columns.

### 6. CLI Workflow

```bash
php ace make:model Post            # scaffolds a model with defineSchema()
php ace make:migration create_posts_table
php ace schema:sql Post --driver=mysql   # inspect compile output
php ace schema:check               # check all App\Models with defineSchema()
php ace schema:check --model=Post
php ace schema:sync                # create missing tables/columns/indexes
php ace schema:sync --model=Post [--drop-extra]
```

### 7. Cross-Platform Notes

- **Primary keys**: MySQL `AUTO_INCREMENT`, SQLite `INTEGER PRIMARY KEY AUTOINCREMENT`,
  PostgreSQL `BIGSERIAL`/`SERIAL`.
- **Booleans**: MySQL `TINYINT(1)`, SQLite `INTEGER`, PostgreSQL `BOOLEAN`.
- **Enums**: MySQL native `ENUM`; SQLite/PostgreSQL `VARCHAR(255)` + `CHECK`.
- **JSON**: MySQL `JSON`, PostgreSQL `JSONB`, SQLite `TEXT`.
- **Type comparison** normalizes vendor-specific type names, so semantically
  equivalent columns do not report false drift (e.g. MySQL `INT` vs SQLite `INTEGER`).
- **SQLite limitations**: adding a `NOT NULL` column without a default to an
  existing table is rejected during sync with a clear error — give it a default
  or make it nullable. Primary/auto-increment columns cannot be added to an
  existing SQLite table via sync.


## 29. Debug Dump UI & Error Pages

Ace includes a self-contained debug and error interface under `Ace\Ui` — no npm,
CDN, or build step required. Everything is scoped under `.ace-ui` so inline
dump output never leaks styles into application pages.

### 1. `dd()` and `dump()`

- `dd($var, ...)` — renders the rich debug page (web) or ANSI output (CLI) and halts with exit code 1.
- `dump($var, ...)` — renders an inline debug card (web) or ANSI output (CLI) without halting.
- Caller file, line, enclosing function, request context, memory usage, and environment are captured automatically.
- Values render as a safe collapsible tree: strings, numbers, booleans, arrays, objects, enums, dates, closures, and resources.
- Object properties show visibility badges (`protected` / `private`); cycles are detected and marked `(recursion detected)`.
- Large values are bounded by `DumpFormatter::MAX_DEPTH`, `MAX_CHILDREN`, and `MAX_STRING_PREVIEW`, with a `Show all` toggle for long strings.
- Toolbar actions: live filter (`/` or `Ctrl/Cmd+K`), Expand all, Collapse all, Copy all, and per-variable Copy.
- All output is HTML-escaped (XSS-safe). In CLI, output uses ANSI colors and is not HTML-escaped.
- When debug mode is disabled, the page/terminal shows a warning to remove `dd()`/`dump()` calls before deploying.

```php
$user = User::find(42);
dd($user, ['request' => $request->all()]); // halts
dump($user);                                // continues
```

### 2. Error Pages

`views/errors/403.php`, `404.php`, `500.php`, and `503.php` share the same UI kit:

```php
<?= \Ace\Ui\Assets::errorStyles() ?>   <!-- scoped CSS -->
<?= \Ace\Ui\Mascot::render('locked', 150, 'That area is locked to me.') ?>
<?= \Ace\Ui\Assets::scripts() ?>       <!-- pointer tracking, blink, copy -->
```

- `403` uses the `locked` mood (`amber` accent); `404` uses `sad` (`emerald`);
  `500` uses `error` (`rose`); `503` uses `sleep` (`amber`).
- Shared `.ace-error-card` layout is responsive, keyboard accessible, and honors
  `prefers-reduced-motion`.
- `500` shows an incident reference in production, and adds exception details,
  sanitized stack trace, copy button, and deployment hints in debug mode.
- Styles are inline (no external fonts/assets) so error pages work even when the
  frontend build, CDN, or database is unavailable.

### 3. Mascot ("Spark")

```php
\Ace\Ui\Mascot::render(string $mood = 'neutral', int $size = 140, ?string $bubble = null);
```

Moods: `neutral`, `happy`, `curious`, `debug`, `sad`, `error`, `locked`, `sleep`.
The SVG mascot tracks the pointer with its eyes and body (CSS variables `--mx`
and `--my`), blinks at random intervals, floats, reacts to clicks with a "boop"
and a speech bubble, and stops motion when the user prefers reduced motion.
Set the page accent with `<body class="ace-ui ace-error-page" data-accent="amber">`.

### 4. UI Classes

| Class | Responsibility |
|-------|----------------|
| `Ace\Ui\Mascot` | Renders the interactive SVG mascot in any mood with an optional bubble |
| `Ace\Ui\DumpFormatter` | Converts values to safe HTML trees and ANSI terminal output |
| `Ace\Ui\DebugPage` | Full-page / inline `dd()` and `dump()` renderer, caller metadata, CLI dump |
| `Ace\Ui\Assets` | Scoped CSS and interaction JS for error pages, debug pages, and mascots |

---

## 30. Database Performance & Fast Queries

Ace includes built-in read and write optimizations to keep database access fast by default.

### 1. Timestamp Columns Skipped by Default on Reads

When `QueryBuilder` executes a default `SELECT *` query with **no joins** and **no explicit `select(...)`**, it automatically resolves the table's column list (from `$model->attributes()`, `schemaColumnNames()`, or the cached `getTableColumns()`) and excludes `created_at` and `updated_at`.

To include timestamps on a query, opt in with `withTimestamps()`:

```php
// Default: skips created_at and updated_at when the table schema is known
$users = User::query()->where('status', 'active')->get();

// Include timestamps when you actually need them
$users = User::query()
    ->withTimestamps()
    ->where('status', 'active')
    ->get();

// Explicitly disable again on a shared query builder
$users = $query->withoutTimestamps()->get();
```

> **Note:** On `JOIN` queries or queries with an explicit `->select(...)`, Ace leaves your column list untouched to avoid ambiguous column errors. On `UPDATE`, `Model::save()` only updates `updated_at` and no longer rewrites `created_at`.

### 2. Lean Array Reads (`getArrays()` / `raw()`)

`get()` hydrates every row into a full `Model` object. For read-only lists, exports, and high-throughput API endpoints, skip hydration and fetch plain associative arrays instead:

```php
$rows = User::query()
    ->select('id', 'name', 'email')
    ->where('status', 'active')
    ->getArrays();

// Alias
$rows = User::query()->where('status', 'active')->raw();
```

### 3. Batch Inserts (`insertMany()`)

Avoid calling `Model::create()` or `save()` in a loop for bulk writes. Use `insertMany()` to execute chunked multi-row `INSERT INTO ... VALUES (...), (...)` statements inside a transaction (automatically handling timestamps, mass-assignment guards, input sanitization, and casts):

```php
$inserted = User::insertMany([
    ['name' => 'Ada', 'email' => 'ada@example.com'],
    ['name' => 'Linus', 'email' => 'linus@example.com'],
    ['name' => 'Grace', 'email' => 'grace@example.com'],
]);

// Custom chunk size (default: 500 rows per INSERT)
$inserted = User::insertMany($largeDataset, chunkSize: 1000);
```

### 4. Connection & Caching Defaults

| Setting / Feature | Default | Notes |
|-------------------|---------|-------|
| Persistent PDO (`DB_PERSISTENT`) | `true` (MySQL / PostgreSQL) | Reuses connections across requests to skip TCP/auth handshakes. Development with Spark enabled disables persistence so SQL can be timed; otherwise set `DB_PERSISTENT=false` to disable. SQLite is never persistent. |
| Schema Cache (`DB_SCHEMA_CACHE`) | `true` outside `testing` | Caches table column lists in `storage/framework/schema_cache.php` and is cleared automatically by `MigrationManager` after migrations/rollbacks. |
| Prepared Statement Cache | Enabled per connection (limit 128) | Reuses prepared `\PDOStatement` objects by SQL string within a request. Call `$db->clearStatementCache()` if needed in long-running workers. |
| `Model::save()` existence probe | `SELECT 1 ... LIMIT 1` | Replaces `SELECT COUNT(*)` when saving a fresh model with a manually assigned primary key. |

### 5. Checklist for Maximum Throughput

- **Add indexes** on every column used in `WHERE`, `JOIN`, and `ORDER BY`.
- **Use eager loading** (`->with(['relation'])`) to prevent N+1 queries.
- **Select only what you need** on tables with large `TEXT`, `JSON`, or `BLOB` columns.
- **Paginate** with `limit()` or keyset pagination (`WHERE id > :last_id ORDER BY id LIMIT 50`) instead of `Model::all()` or high `OFFSET`.
- **Cache hot reads** with `Cache` or `TagCache`.
- **Enable PHP OPcache** (`opcache.enable=1` in `php.ini`) in local and production environments.

---

## 31. Runtime, Boot & Cache Optimizations

Beyond database queries, Ace minimizes per-request boot, session, cache, and runtime overhead.

### 1. OPcache & JIT (Production `php.ini`)

PHP does **not** allow scripts to force-enable `opcache.enable`, `opcache.validate_timestamps`, or `opcache.jit` at runtime — they must be set in `php.ini`:

```ini
opcache.enable=1
opcache.enable_cli=0
opcache.validate_timestamps=0
opcache.memory_consumption=256
opcache.max_accelerated_files=20000
opcache.jit=tracing
opcache.jit_buffer_size=128M
```

> **Note:** With `opcache.validate_timestamps=0`, reload PHP-FPM/Apache after each deploy so updated files are picked up.

You can verify the live runtime configuration with `HealthCheck::opcacheStatus()`:

```php
$status = \Ace\HealthCheck::opcacheStatus();
// ['enabled' => true, 'validate_timestamps' => false, 'jit' => 'tracing', 'recommended_ok' => true]
```

And optimize Composer's autoloader on deploy:

```bash
composer dump-autoload --optimize --classmap-authoritative
```

### 2. Single Config Load, Lazy Boot & Opt-In Auto-Migrations

- **Single `Config::load()`:** `public/index.php` passes `configLoaded: true` to `new Application($rootDir, $config, true)` so `config/*.php` is loaded only once per request. `config/settings.json` is also cached in memory by file mtime.
- **Opt-in auto-migrations:** `APP_AUTO_MIGRATE` now defaults to `false` in all environments. Run `php ace migrate` during dev/deploy, or explicitly set `APP_AUTO_MIGRATE=true` in `.env` if you want automatic migrations.
- **Smart `Session` (web vs. API):** On web routes, the PHP session starts automatically by default so **both** `$app->session->set(...)` and raw `$_SESSION['user_id'] = 23` work seamlessly. API routes (`/api/*`) stay stateless with no session cookie or file lock. Set `SESSION_LAZY=true` in `.env` if you only use `$app->session` and want `session_start()` deferred until first read/write.
- **Lazy `Database`:** Set `DB_LAZY=true` in `.env` (or `'lazy' => true` in `config/database.php`) to defer opening the PDO connection until the first `$app->getDb()` / `Database::connection()` call.

### 3. Self-Cleaning File Cache & Easy Redis Switch

Ace keeps the zero-dependency file cache as the default, with automatic bounded garbage collection so it stays clean without slowing requests down:

```env
CACHE_DRIVER=file
CACHE_PATH=storage/cache
CACHE_MAX_FILES=1000       # Evict oldest entries down to 80% when exceeded
CACHE_GC_INTERVAL=300      # At most once every 5 minutes across requests
CACHE_GC_PROBABILITY=2     # 2% chance per write to trigger the interval check
```

To trigger cleanup manually (e.g. from a cron job or CLI script):

```php
$deleted = \Ace\Cache::prune(force: true);
```

To switch to **Redis** later (requires `ext-redis`), update `.env` — no application code changes needed:

```env
CACHE_DRIVER=redis
REDIS_HOST=127.0.0.1
REDIS_PORT=6379
REDIS_PASSWORD=
REDIS_DB=0
CACHE_PREFIX=ace_cache:
```

---

## 32. Framework Compiler & Dev Speed Tracker

Ace ships with an incremental static analyzer (`Ace\FrameworkCompiler`) and two isolated Shadow DOM developer tools powered by **Spark** (the Ace mascot).

### 1. CLI Commands

```bash
# Run an incremental compile check (uses mtime + size cache)
php ace compile

# Force a full rescan without cache
php ace compile --fresh

# Fail on warnings as well as errors (great for CI)
php ace compile --strict

# Machine-readable JSON output
php ace compile --json

# Pause on errors, wait for fixes, recompile, and continue once resolved
php ace compile --wait

# Production build: fresh strict compile + config cache + OPcache/autoload tips
php ace compile --prod

# Continuously watch app/, routes/, config/, and views/
php ace compile:watch --interval=1
```

### 2. What the Compiler Checks

| Area | Checks |
|------|--------|
| **PHP syntax & PSR-4** | In-process `token_get_all(..., TOKEN_PARSE)`, file readability, namespace and class-filename matching across `app/*` |
| **Routes & Controllers** | Verifies `[Controller::class, 'method']` targets in `routes/*.php` exist (ignoring comments) |
| **View Templates** | Full linting via `Ace\ViewLinter` across `views/` |
| **Models & ORM** | Checks `$fillable`/`$guarded`, required `tableName()`, and `primaryKey()` on `Model` subclasses |
| **Cross-Component** | Verifies `view('...')` / `render('...')` calls match existing templates under `views/` |
| **Variables & Code Quality** | Detects unused local variables, undefined variables, unreachable code after `return`/`throw`/`break`/`continue`, duplicate array keys, leftover `dd()`/`dump()`/`var_dump()`, and unbounded `::all()` |
| **Security** | Flags `eval`, `exec`, `shell_exec`, `system`, `passthru`, and `unserialize()` missing `allowed_classes` |
| **Caching** | Uses content hashes in `storage/framework/compiler_cache.php` and writes `storage/framework/compile_report.json` |

### 3. Browser Dev Overlay & Unified Spark Speed Tracker

Both tools run **only in `local` / `development` / `dev` mode**, are skipped on API/CLI requests, and render inside isolated **Shadow DOM** roots (`:host { all: initial; }`) so they never affect your app's CSS or templates:

- **Compiler Overlay (`Ace\Ui\CompilerOverlay`):** Shows every error/warning with a 3-line focused code excerpt, a direct `Fix:` hint, a **`Copy`** button, and an **`Open in VS Code`** (`vscode://file/...`) link. Full development HTML requests refresh the report against current source contents, so fixed or removed diagnostics disappear on the next page load without `php ace compile --fresh`; when source hashes are unchanged, Ace reuses the saved report without rerunning cross-file analysis or rewriting cache files. Fragment/API responses skip this work. When the Speed Tracker is active, the overlay starts hidden and opens when you click the error/warning count badge or **Open full compiler report** in Spark's insights. Press `ESC` or click **Dismiss** to close.
- **Unified Speed Tracker (`Ace\Ui\SpeedTracker`):** Floating draggable badge displaying request time (`ms`), HTTP method, path, peak memory (`MB`), live `DB: Xq` / `Cache: Xh/Ym` hit/miss badges, compiler error/warning count badge, and **Spark**'s live reactions (pointer eye tracking, micro-blinks, click boop, idle `sleep` mode after 25s, fast-reload streak counter, and late-night greeting). Page Insights includes a request waterfall for global/route middleware, route matching/binding/handler, and template rendering; it also highlights slow SQL and shows recent route timings.
  - **Drag** the card to snap it to any corner (persisted in `localStorage`).
  - **Click Spark** (or press **`Alt+S`**) to open **Page Insights** with request/runtime details, compiler diagnostic messages, clickable in-project source locations, suggested fixes, a **Copy diagnostic report** action, light/dark **Theme** toggle (`prefers-color-scheme` sync), **Mini Mode**, and **Hide Session**. The report includes sanitized SQL and no bound values.
  - The browser panel records JavaScript errors, rejected promises, failed fetch/XHR calls, and API response statuses locally in the page; request query strings, bodies, and headers are not captured. It keeps at most 12 recent route timing summaries in browser `localStorage`.
  - In development, Spark polls `/.ace/live-reload` every 2.2 seconds and reloads when watched paths, file timestamps, or file sizes change under `app/`, `config/`, `routes/`, `src/`, `views/`, or `public/assets/`. This lightweight metadata fingerprint avoids reading every file on each poll; the compiler still uses content hashes for accurate diagnostics. Disable reload with `devtools.live_reload=false`; the probe is unavailable outside development and does not change API responses.
  - Moods: `happy` (`< 100 ms`), `neutral` (`100–300 ms`), `curious` (`300–700 ms`), `error` (`>= 700 ms` or compile errors), `warning` (compile warnings, prioritized over latency), `sleep` (idle), and `celebrate`.

```env
SPEED_TRACKER_ENABLED=true
SPEED_TRACKER_SOUND=false   # Optional soft chime when compile errors are fixed
```

Cache hit/miss counters are reset at the start of each `Application::run()` and
count actual `Cache::get()` lookups, including reads made by `Cache::has()` and
`Cache::remember()`. `Cache::put()` itself is not a hit or miss. File-cache
memory hits count as hits too, so the badge reflects request-level cache usage
instead of stale totals from earlier requests.

Database execution timings use a bounded, 20-entry SQL log with quoted literals
and numeric literals redacted. Persistent PDO connections cannot use Ace's
statement instrumentation, so development with Spark enabled (the default)
disables persistence for the default and config-defined named connections, even
when `db.persistent` or `DB_PERSISTENT` is explicitly set. Disable Spark with
`speed_tracker=false` or `SPEED_TRACKER_ENABLED=false` when you need to test
persistent PDO behavior in development; production persistence settings are
unchanged.

---

## 33. Built-In Utility Helpers

Ace includes 11 zero-dependency helper classes under the `Ace\` namespace (PHP 8.2–8.5+).

### `Ace\DateTimeHelper`

```php
use Ace\DateTimeHelper;

$now = DateTimeHelper::now();                        // DateTimeImmutable
$sql = DateTimeHelper::toSql($now);                  // '2026-12-27 14:30:00'
DateTimeHelper::format($sql, 'M j, Y');              // 'Dec 27, 2026'
DateTimeHelper::humanDiff('2026-12-27 10:00');       // '2 hours ago'
DateTimeHelper::addDays($now, 7);                    // immutable +7 days
DateTimeHelper::startOfDay($now);                    // 00:00:00
DateTimeHelper::endOfDay($now);                      // 23:59:59
DateTimeHelper::diffInDays('2026-12-01', $now);      // 26
DateTimeHelper::isBetween($now, '2026-12-01', '2026-12-31'); // true
DateTimeHelper::age('1998-05-12');                   // full years
DateTimeHelper::isValid('2026-02-30', 'Y-m-d');      // false
```

### `Ace\Str`

```php
use Ace\Str;

Str::slug('Hello, World! 2026');          // 'hello-world-2026'
Str::limit('Long description...', 20);    // truncated with ellipsis
Str::words('one two three four', 2);      // 'one two…'
Str::studly('user_profile');              // 'UserProfile'
Str::camel('user-profile');               // 'userProfile'
Str::snake('UserProfile');                // 'user_profile'
Str::mask('abcdef', '*', 2, 2);           // 'ab**ef'
Str::random(16);                          // cryptographically random hex string
Str::uuid();                              // UUID v4
Str::contains('Hello Ace', 'ace', true);  // true
Str::excerpt('<p>Hello <b>world</b></p>', 50); // 'Hello world'
```

### `Ace\Arr`

```php
use Ace\Arr;

$data = ['user' => ['name' => 'Ada']];
Arr::get($data, 'user.name');             // 'Ada'
Arr::set($data, 'user.role', 'admin');
Arr::has($data, 'user.role');             // true
Arr::forget($data, 'user.role');
Arr::only($data, ['user']);
Arr::except($data, ['password']);
Arr::flatten([1, [2, [3, 4]]]);           // [1, 2, 3, 4]
Arr::groupBy($orders, 'status');
Arr::pluck($users, 'email', 'id');
Arr::first($items); / Arr::last($items); / Arr::wrap($value); / Arr::isAssoc($items);
```

### `Ace\Number` & `Ace\Money`

```php
use Ace\Number;
use Ace\Money;

Number::format(1234.5, 2);                // '1,234.50'
Number::abbreviate(1_500_000);            // '1.5M'
Number::fileSize(1024 * 1024);            // '1.00 MB'
Number::percent(75);                      // '75%'
Number::ratioPercent(1, 4);               // 25.0
Number::clamp(120, 0, 100);               // 100
Number::ordinal(21);                      // '21st'

$price = Money::fromMajor(10.25, 'USD');
$fee   = Money::fromMinor(250, 'USD');
$total = $price->add($fee);               // integer minor units (1275)
echo $total->format();                    // '$12.75'
echo Money::formatAmount(1500, 'NGN');    // '₦1,500.00'
```

### `Ace\Url`

```php
use Ace\Url;

$url = Url::build('https://example.com/search', ['q' => 'ace'], 'top');
$next = Url::withQuery($url, ['page' => 2]);
$clean = Url::withoutQuery($next, ['q']);
Url::isAbsolute($url);                    // true
Url::isSameHost($url, 'https://example.com/about'); // true
Url::sanitize('javascript:alert(1)');     // ''

$signed = Url::signed('https://example.com/file?id=1', $secret, 3600);
Url::verifySigned($signed, $secret);      // true (false if expired/tampered)
```

### `Ace\Geo` & `Ace\Unit`

```php
use Ace\Geo;
use Ace\Unit;

$km = Geo::distance(6.5244, 3.3792, 9.0765, 7.3986, 'km');
$within = Geo::isWithinRadius(6.5244, 3.3792, 6.53, 3.38, 5, 'km');
$box = Geo::boundingBox(6.5244, 3.3792, 10.0);

Unit::weight(1, 'kg', 'lb');              // ~2.2046
Unit::length(1, 'km', 'mi');              // ~0.6214
Unit::temperature(100, 'C', 'F');         // 212.0
Unit::duration(3665);                     // '1h 1m 5s'
```

### `Ace\Export` (CSV & Excel `.xlsx`)

Zero-dependency CSV and Excel (`.xlsx` via built-in `ZipArchive` + OpenXML) export with spreadsheet formula-injection protection enabled by default:

```php
use Ace\Export;

// CSV
$csv = Export::toCsv($rows, ['Name', 'Score']);
Export::toCsvFile('storage/app/results.csv', $rows, ['Name', 'Score']);
$parsed = Export::fromCsv($csv);

// Excel (.xlsx) — bold header row, native numeric cells
$xlsx = Export::toXlsx($rows, ['Name', 'Score'], sheetName: 'Results');
Export::toXlsxFile('storage/app/results.xlsx', $rows, ['Name', 'Score'], sheetName: 'Results');
```

### `Ace\Retry`

```php
use Ace\Retry;

$response = Retry::times(
    attempts: 3,
    callback: fn(int $attempt) => Http::get('https://api.example.com/data'),
    sleepMs: 150,
    exponential: true,
    when: fn(\Throwable $e, int $attempt) => $e instanceof \RuntimeException
);
```

### `Ace\Crypto`

```php
use Ace\Crypto;

// Authenticated AES-256-GCM encryption (uses APP_KEY when $key is omitted)
$token = Crypto::encrypt('sensitive data', $key);
$plain = Crypto::decrypt($token, $key);   // null if tampered or wrong key

$sig = Crypto::hmacSign('payload', $key);
Crypto::hmacVerify('payload', $sig, $key); // true

$otp = Crypto::otp(6);                    // e.g. '482910'
$apiToken = Crypto::token(32);            // URL-safe random token
```

---

## 34. HTTP Tests, Route Binding & API Pagination

Ace includes a few opt-in conveniences that make APIs easier to build and test
without hiding the normal request pipeline.

### 1. Explicit Route Model Binding

Typed model parameters already support implicit primary-key lookup. For a route
that uses a slug, UUID, or another lookup key, register an explicit binding:

```php
use App\Models\Book;

$router->get('/api/books/{book}', fn(Book $book) => $book->toArray())
    ->bind('book', Book::class, 'slug');
```

The model class is queried by its primary key when the field is omitted. A
missing model follows Ace's normal not-found handling, including a JSON error
response for API/JSON requests. A custom resolver can also return a transformed
value or a domain object; it receives the raw route value and the current
`Request`, and returning `null` produces a `404`:

```php
$router->get('/api/categories/{category}', fn(string $category) => ['category' => $category])
    ->bind('category', fn(string $slug) => strtolower($slug));
```

### 2. Consistent API Pagination

API pagination has built-in defaults and can be customized in the optional
project-owned `config/api.php`. With no explicit page size, `paginate()` reads
the configured `per_page` and `page` query parameters, uses the default when
`per_page` is absent/invalid, and clamps requests to the configured maximum:

```php
// config/api.php
return [
    'pagination' => [
        'default_per_page' => 20,
        'max_per_page' => 100,
        'page_parameter' => 'page',
        'per_page_parameter' => 'per_page',
    ],
];
```

```php
$books = Book::query()->paginate();       // Reads ?page=2&per_page=30
$books = Book::query()->paginate(25);     // Explicit page size, still reads the page number
```

The existing top-level `pagination.max_per_page` setting remains supported for
backward compatibility; a value in `api.pagination` takes precedence.

### 3. In-Process HTTP Test Client

`$app->test()` sends a request through `Application::run()`, including the
application and route middleware, without opening a network socket. It restores
the PHP request superglobals after each call and returns an inspectable response:

```php
$response = $app->test()->postJson('/api/books?source=test', [
    'title' => 'A Framework Guide',
]);

$response->assertStatus(201)
    ->assertHeader('Content-Type', 'application/json; charset=utf-8')
    ->assertJsonPath('data.title', 'A Framework Guide');

$body = $response->json();
```

The client supports `get()`, `head()`, `options()`, `post()`, `put()`,
`patch()`, and `delete()`, plus JSON variants (`getJson()`, `postJson()`,
`putJson()`, `patchJson()`, `deleteJson()`, and the `headJson()`/
`optionsJson()` helpers). Responses expose `status()`, `statusCode()`,
`headers()`, `header()`, `body()`, `content()`, and fluent assertions for
status, headers, JSON paths/subsets, and visible text.

### 4. Spark Request Flight Details

On development HTML pages, Spark's Page Insights adds the matched route
template, global and route middleware timings, route matching/binding/handler
phases, and template-render duration. It reports cache hits and misses from the
current application dispatch, and lists executed SQL slower than 100 ms.
Bound SQL values are never included in the log; SQL text is redacted and the
log is capped at 20 entries. With Spark active in development, Ace disables
persistence for configured database connections so PDO can attach the statement
tracker. Outside development (or when Spark is disabled), explicitly enabled
persistent PDO connections remain untracked.

The panel also captures browser JavaScript errors, unhandled promise rejections,
fetch/XHR failures, and API response statuses, without collecting request bodies,
headers, or URL query strings. Recent route timing summaries (up to 12) stay in
browser `localStorage`. Compiler locations open existing source files under the
project root with the `vscode://file/...` handler, and **Copy diagnostic report**
copies the current request's safe diagnostic summary. In development, a
fingerprint-only `/.ace/live-reload` endpoint is polled every 2.2 seconds to
reload after content changes in `app/`, `config/`, `routes/`, `src/`, `views/`,
or `public/assets/`; set `devtools.live_reload` to `false` to disable it.
These tools are not injected into API responses or production pages.

---

## 35. Ace Live Partial Requests

Ace Live is a small, optional browser helper for server-rendered interactions.
It uses `fetch()` and HTML fragments rather than a client-side component runtime:
routes, controllers, validation, middleware, models, and database access remain
ordinary Ace code. The browser script is kept in core until a project installs
it:

```bash
php ace live:install
```

Add `@aceLive` near the end of the layout, before `</body>`. Existing assets are
preserved by default; `php ace live:install --force` replaces the installed
script. If using a CSRF meta tag, place it in the document `<head>`:

```php
<meta name="csrf-token" content="<?= e(csrf_token()) ?>">
```

### Fetch a route into a container

Mark a link or form with a method attribute and name the target with a CSS
selector. The link still has a normal `href`, so it works as a regular
navigation link if JavaScript is unavailable:

```php
<a href="/posts/7/preview" data-ace-get data-ace-target="#post-preview">Preview</a>
<section id="post-preview"></section>

<form action="/comments" method="post" data-ace-post data-ace-target="#comments">
    @csrf
    <input name="body" required>
    <button type="submit">Add comment</button>
</form>
<div id="comments"></div>
```

The route should return the HTML fragment intended for the target, not a full
layout. Ace Live replaces the target's contents by default. Supported methods
are `data-ace-get`, `data-ace-post`, `data-ace-put`, `data-ace-patch`, and
`data-ace-delete`; buttons can put the URL in the attribute value, for example
`data-ace-post="/posts/7/like"`. A form can use `@method('DELETE')` and
`data-ace-delete` for a normal no-JavaScript POST fallback as well.

### Loading states and polling

Show a small loading message while requests for a target are in flight. Set the
indicator's `data-ace-loading` value to the same target selector and start it
hidden; Ace Live reveals it for the request and restores its original hidden
state afterward, including when a request fails:

```php
<form action="/comments" method="post" data-ace-post data-ace-target="#comments">
    @csrf
    <input name="body" required>
    <button type="submit">Add comment</button>
</form>
<span data-ace-loading="#comments" hidden aria-live="polite">Saving comment…</span>
<div id="comments"></div>
```

For read-only content that should refresh periodically, add `data-ace-poll` to
an element that also has a GET method and target. Durations use seconds (`5s`),
milliseconds (`5000ms`), or a plain millisecond number; accepted intervals range
from 1 second to 24 hours. Polling pauses while the tab is hidden, skips a tick
if its trigger or target is already busy, and also starts for polling elements
inserted later by a partial response. Polls use the same fragment request,
authorization, and server-rendered response path as ordinary Ace Live GETs.

```php
<div data-ace-get="/dashboard/stats"
     data-ace-target="#dashboard-stats"
     data-ace-poll="5s"></div>
<section id="dashboard-stats">
    <?= $this->render('dashboard/partials/stats', ['stats' => $stats]) ?>
</section>
```

Polling is GET-only; use normal explicit actions for mutations. Ace Live does
not poll while JavaScript is unavailable.

### Stateful PHP Live Components

Ace Live can also hydrate a small PHP component for an explicitly registered
POST endpoint. The component state is carried in a JSON-safe, integrity-signed
form field; only methods listed in the component's `$actions` may be called.
The state is visible to the browser, so keep secrets out of it and treat IDs
from it as untrusted input in every action.

Register the endpoint in `routes/web.php` and render the component in a view:

```php
// routes/web.php
$router->liveComponent('/live/counter', \App\Live\Counter::class);

// In a view
<?= live_component(\App\Live\Counter::class, ['startingCount' => 0], 'counter-main') ?>
```

The component returns the HTML to swap into its generated form. The form
includes the CSRF field and Ace Live target attributes; its buttons name the
action they request:

```php
<?php

namespace App\Live;

use Ace\LiveComponent;

final class Counter extends LiveComponent
{
    protected array $state = ['count' => 0];
    protected array $actions = ['increment'];

    protected function mount(array $props): void
    {
        $this->state['count'] = (int) ($props['startingCount'] ?? 0);
    }

    public function increment(): void
    {
        $this->state['count']++;
    }

    public function render(): string
    {
        return $this->view('live/counter', ['count' => $this->state['count']]);
    }
}
```

```php
<!-- views/live/counter.php -->
<span><?= e($count) ?></span>
<button type="submit" name="_ace_live_action" value="increment">+1</button>
```

Ace constructs the component through the container, so constructor and action
dependencies can use the existing dependency-injection services. Actions should
still do their own authorization, validation, and explicit model/database work;
Ace does not infer a database operation from a button. If JavaScript is absent,
the generated form submits as a normal POST and redirects back to its same-origin
referrer. When you pass the component a stable third-argument ID, Ace also
restores its updated JSON-safe state for that redirected render; automatically
generated IDs are request-local and do not persist ephemeral state across a
full-page navigation. Database-backed changes can be shown by the page's normal
render either way.
Ordinary links and forms elsewhere remain untouched: the browser script only
intercepts elements carrying Ace Live method attributes such as
`data-ace-get` or `data-ace-post`.

The framework skeleton includes a runnable counter demo on the home page and a
fuller `/live-demo` page. It exercises signed state hydration and allowlisted
increment, decrement, and reset actions, and the same component works through a
normal POST redirect when JavaScript is unavailable. The example uses a stable
component ID so the redirect fallback can restore its state. `@aceLive` is
included only on those two pages, and component classes are not resolved while
routes are registered; they are created only when the component is rendered or
its endpoint receives a request. Ordinary application routes therefore do not
pay component-instantiation or component-template costs.

### Navigation links, page titles, and browser history

Ordinary `data-ace-get` links remain fragment actions: they do not change the
address bar or create history entries. For a link that represents moving to a
different page, add `data-ace-navigate` as well as a stable target. Ace Live
updates the URL only after a successful HTML response, sets the page title,
scrolls to the top, and moves focus to the target heading (or the target itself).
Back and Forward re-fetch the saved fragment and restore that entry's title and
scroll position. The target should remain present across page swaps.

```php
<main id="page-content">
    <!-- current page content -->
</main>

<a href="/posts/7" data-ace-navigate data-ace-target="#page-content">View post</a>
```

Set `X-Ace-Title` on the response to provide a page-specific title; otherwise
Ace Live uses the link's optional `data-ace-title`, then keeps the current
title:

```php
app()->response->setHeader('X-Ace-Title', $post->title);
return $this->render('posts/partials/show', ['post' => $post]);
```

Navigation is GET-only and same-origin. A link without a target, a modified
click, a new-tab link, or a same-page hash link keeps normal browser navigation.
If the fetch fails or returns a non-HTML response, Ace Live falls back to a full
page load. POST/PUT/PATCH/DELETE actions never create navigation history.

### Database-backed like counter

Add an integer `likes` column to the `posts` model schema/migration, initialize
it to `0`, and register an ordinary POST route:

```php
$router->post('/posts/{post}/likes', [PostController::class, 'like']);
```

The controller can atomically update the model and return a small view for an
Ace Live request, while returning the full page for a regular request:

```php
use Ace\Controller;
use Ace\Request;
use App\Models\Post;

class PostController extends Controller
{
    public function like(Request $request, string $postId): string
    {
        Post::query()->where('id', $postId)->increment('likes');
        $post = Post::findOrFail($postId);

        if ($request->isFragmentRequest()) {
            return $this->render('posts/partials/like-count', [
                'likes' => $post->likes,
            ]);
        }

        return $this->render('posts/show', ['post' => $post]);
    }
}
```

The partial can render the updated value:

```php
<!-- views/posts/partials/like-count.php -->
<?= e($likes) ?>
```

Then a view can update that count without reloading:

```php
<button type="button"
        data-ace-post="/posts/<?= e($post->id) ?>/likes"
        data-ace-target="#like-count">Like</button>
<span id="like-count"><?= e($post->likes) ?></span>
```

`@aceLive` sends `X-Ace-Request: fragment`, and the framework exposes it as
`$request->isFragmentRequest()`. Mutation forms use same-origin credentials,
send the CSRF token from the meta tag or `csrf_token` form field in
`X-CSRF-Token`, and use Ace's `X-HTTP-Method-Override` for PUT/PATCH/DELETE so
PHP form parsing and the framework's method spoofing stay compatible.

### Swap modes, confirmations, and events

The default `data-ace-swap="inner"` replaces target contents. Other modes are
`outer`, `beforeend`, `afterbegin`, `beforebegin`, `afterend`, `text`, and
`none`. The `text` mode writes plain text instead of HTML. Add
`data-ace-confirm="Delete this item?"` to ask before sending a request.

Ace Live emits bubbling `ace:before`, `ace:success`, `ace:error`, and
`ace:after` events on the triggering element. Application code can listen for
these to show toasts, handle JSON APIs, or customize errors. A JSON success
event includes its parsed payload as `event.detail.data`; by default JSON is
not inserted into an HTML target. Requests are restricted to the current
origin, and failed responses do not replace the target.

```javascript
document.addEventListener('ace:error', (event) => {
    console.error('Ace Live request failed', event.detail.response?.status);
});
```
