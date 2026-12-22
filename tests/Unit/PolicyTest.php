<?php

namespace Tests\Unit\Models {
    class PolicyPost extends \Ace\Model
    {
        protected array $fillable = ['title', 'user_id', 'author_id'];
        public static function tableName(): string { return 'policy_posts'; }
        public function primaryKey(): string { return 'id'; }
        public function rules(): array { return []; }
    }

    class PolicyUser extends \Ace\Model
    {
        protected array $fillable = ['name', 'roles', 'permissions'];
        public static function tableName(): string { return 'policy_users'; }
        public function primaryKey(): string { return 'id'; }
        public function rules(): array { return []; }
    }
}

namespace Tests\Unit\Policies {
    use Ace\Model;
    use Ace\Policy;
    use Tests\Unit\Models\PolicyPost;

    class PolicyPostPolicy extends Policy
    {
        public function before(?Model $user, string $ability, mixed ...$arguments): ?bool
        {
            return $this->hasRole($user, 'super-admin') ? true : null;
        }

        public function viewAny(?Model $user): bool
        {
            return $user !== null;
        }

        public function view(?Model $user, PolicyPost $post): bool
        {
            return $this->allow();
        }

        public function create(?Model $user): bool
        {
            return $user !== null;
        }

        public function update(?Model $user, PolicyPost $post): bool
        {
            return $user !== null
                && ($this->isOwner($user, $post) || $this->hasRole($user, 'editor'));
        }

        public function delete(?Model $user, PolicyPost $post): bool
        {
            return $this->deny();
        }

        public function publishPost(?Model $user, PolicyPost $post): bool
        {
            return $this->hasPermission($user, 'posts:publish');
        }
    }
}

namespace Tests\Unit {
    use PHPUnit\Framework\TestCase;
    use Ace\Application;
    use Ace\Controller;
    use Ace\Exceptions\AuthorizationException;
    use Ace\FormRequest;
    use Ace\Gate;
    use Ace\Middlewares\CanMiddleware;
    use Ace\Model;
    use Ace\Policy;
    use Ace\Request;
    use Ace\Response;
    use Ace\Router;
    use Ace\View;
    use Tests\Unit\Models\PolicyPost;
    use Tests\Unit\Models\PolicyUser;
    use Tests\Unit\Policies\PolicyPostPolicy;

    class PolicyTestController extends Controller
    {
        public function allowUpdate(mixed $post): bool
        {
            return $this->can('update', $post);
        }

        public function requireDelete(mixed $post): void
        {
            $this->authorize('delete', $post);
        }
    }

    class PolicyTestFormRequest extends FormRequest
    {
        public function rules(): array { return []; }

        public function allowed(string $ability, mixed $model = null): bool
        {
            return $this->can($ability, $model);
        }
    }

    class PolicyTest extends TestCase
    {
        protected ?Application $previousApp = null;
        protected ?Application $app = null;

        protected function setUp(): void
        {
            $this->previousApp = isset(Application::$app) ? Application::$app : null;
            Gate::reset();
        }

        protected function tearDown(): void
        {
            Gate::reset();
            if ($this->previousApp !== null) {
                Application::$app = $this->previousApp;
            }
            parent::tearDown();
        }

        protected function makeUser(int $id, array $roles = [], array $permissions = []): PolicyUser
        {
            $user = new PolicyUser();
            $user->forceFill([
                'id' => $id,
                'name' => 'User ' . $id,
                'roles' => $roles,
                'permissions' => $permissions,
            ]);
            return $user;
        }

        protected function makePost(int $id = 1, int $userId = 1): PolicyPost
        {
            $post = new PolicyPost();
            $post->forceFill(['id' => $id, 'title' => 'Post', 'user_id' => $userId]);
            return $post;
        }

        public function test_policy_is_auto_discovered_and_model_abilities_work(): void
        {
            $owner = $this->makeUser(1);
            $other = $this->makeUser(2);
            $post = $this->makePost(10, 1);

            $this->assertInstanceOf(PolicyPostPolicy::class, Gate::getPolicyFor($post));

            $this->assertTrue(Gate::allowsFor($owner, 'update', $post));
            $this->assertFalse(Gate::allowsFor($other, 'update', $post));
            $this->assertTrue(Gate::allowsFor($owner, 'view', $post));
            $this->assertFalse(Gate::allowsFor($owner, 'delete', $post));
            $this->assertFalse(Gate::allowsFor(null, 'update', $post));
        }

        public function test_class_level_abilities_and_kebab_case_normalization(): void
        {
            $user = $this->makeUser(1, ['editor']);
            $post = $this->makePost();

            $this->assertTrue(Gate::allowsFor($user, 'create', PolicyPost::class));
            $this->assertTrue(Gate::allowsFor($user, 'viewAny', PolicyPost::class));
            $this->assertFalse(Gate::allowsFor(null, 'create', PolicyPost::class));

            // Editor role allows update even without ownership
            $this->assertTrue(Gate::allowsFor($user, 'update', $post));

            $publisher = $this->makeUser(3, [], ['posts:publish']);
            $this->assertTrue(Gate::allowsFor($publisher, 'publish-post', $post));
            $this->assertFalse(Gate::allowsFor($user, 'publish-post', $post));
        }

        public function test_before_hook_can_allow_everything(): void
        {
            $superAdmin = $this->makeUser(9, ['super-admin']);
            $post = $this->makePost(10, 1);

            $this->assertTrue(Gate::allowsFor($superAdmin, 'delete', $post));
            $this->assertTrue(Gate::allowsFor($superAdmin, 'anything', $post));
        }

        public function test_authorize_throws_authorization_exception(): void
        {
            $other = $this->makeUser(2);
            $post = $this->makePost(10, 1);

            $this->expectException(AuthorizationException::class);
            $this->expectExceptionCode(403);

            Gate::withUser($other, function () use ($post) {
                Gate::authorize('delete', $post);
            });
        }

        public function test_with_user_scopes_actor_and_restores_previous(): void
        {
            $owner = $this->makeUser(1);
            $other = $this->makeUser(2);
            $post = $this->makePost(10, 1);

            Gate::withUser($owner, function () use ($post, $other) {
                $this->assertTrue(Gate::allows('update', $post));
                $this->assertSame($other, Gate::withUser($other, fn() => Gate::user()));
                $this->assertTrue(Gate::allows('update', $post));
            });

            $this->assertNotSame($owner, Gate::user());
        }

        public function test_global_defined_abilities_and_any_none(): void
        {
            $admin = $this->makeUser(1, ['admin']);

            Gate::define('manage-settings', function ($user) {
                return $this->userHasRole($user, 'admin');
            });

            $this->assertTrue(Gate::allowsFor($admin, 'manage-settings'));
            $this->assertFalse(Gate::allowsFor(null, 'manage-settings'));

            $post = $this->makePost(10, 999);
            $this->assertTrue(Gate::withUser($admin, fn() => Gate::any(['delete', 'view'], $post)));
            $this->assertTrue(Gate::withUser($admin, fn() => Gate::none(['delete', 'update'], $post)));
        }

        protected function userHasRole(mixed $user, string $role): bool
        {
            if (!$user instanceof Model) {
                return false;
            }
            $roles = $user->raw('roles');
            return is_array($roles) && in_array($role, $roles, true);
        }

        public function test_explicit_policy_map_and_application_config(): void
        {
            $customPolicy = new class extends Policy {};
            $modelClass = get_class(new class extends Model {
                public static function tableName(): string { return 'fake'; }
                public function primaryKey(): string { return 'id'; }
                public function rules(): array { return []; }
            });

            $this->app = new Application(dirname(__DIR__, 2), [
                'policies' => [
                    'map' => [$modelClass => get_class($customPolicy)],
                    'namespace' => 'Tests\\Unit\\Policies',
                ],
            ]);

            $this->assertInstanceOf(get_class($customPolicy), Gate::getPolicyFor($modelClass));
        }

        public function test_controller_and_form_request_helpers(): void
        {
            $owner = $this->makeUser(1);
            $other = $this->makeUser(2);
            $post = $this->makePost(10, 1);

            $this->app = new Application(dirname(__DIR__, 2));
            $this->app->user = $owner;

            $controller = new PolicyTestController();
            $this->assertTrue($controller->allowUpdate($post));

            try {
                $controller->requireDelete($post);
                $this->fail('Expected AuthorizationException for denied delete.');
            } catch (AuthorizationException $e) {
                $this->assertEquals(403, $e->getCode());
            }

            $formRequest = new PolicyTestFormRequest(new Request());
            $this->assertTrue($formRequest->allowed('update', $post));
            $this->assertFalse($formRequest->allowed('delete', $post));

            $this->app->user = $other;
            $otherFormRequest = new PolicyTestFormRequest(new Request());
            $this->assertFalse($otherFormRequest->allowed('update', $post));
        }

        public function test_model_can_and_cannot_helpers(): void
        {
            $owner = $this->makeUser(1);
            $other = $this->makeUser(2);
            $post = $this->makePost(10, 1);

            $this->app = new Application(dirname(__DIR__, 2));
            $this->app->user = $owner;

            $this->assertTrue($post->can('update'));
            $this->assertTrue($post->cannot('delete'));
            $this->assertFalse($post->can('update', $other));
            $this->assertTrue($post->cannot('update', $other));
        }

        public function test_view_can_directives_compile(): void
        {
            $tempViews = sys_get_temp_dir() . '/ace_policy_views_' . uniqid();
            $tempCache = sys_get_temp_dir() . '/ace_policy_cache_' . uniqid();
            mkdir($tempViews, 0755, true);
            mkdir($tempCache, 0755, true);

            try {
                $view = new View($tempViews, $tempCache);
                $ref = new \ReflectionClass($view);
                $compile = $ref->getMethod('compileString');

                $compiled = $compile->invoke(
                    $view,
                    "@can('update', \$post)Edit@elseRead@endcan @cannot('delete', \$post)Locked@endcannot"
                );

                $this->assertStringContainsString("<?php if(can('update', \$post)): ?>", $compiled);
                $this->assertStringContainsString("<?php if(cannot('delete', \$post)): ?>", $compiled);
                $this->assertStringNotContainsString('@endcan', $compiled);
                $this->assertStringNotContainsString('@endcannot', $compiled);
                $this->assertSame(2, substr_count($compiled, 'endif;'));
            } finally {
                @unlink($tempViews . '/.gitkeep');
                @rmdir($tempViews);
                @rmdir($tempCache);
            }
        }

        public function test_can_middleware_resolves_model_ability_from_route_param(): void
        {
            $owner = $this->makeUser(1);
            $other = $this->makeUser(2);

            $this->app = new Application(dirname(__DIR__, 2), [
                'db' => ['driver' => 'sqlite', 'database' => ':memory:'],
            ]);
            $this->app->db->pdo->exec('CREATE TABLE policy_posts (id INTEGER PRIMARY KEY, title TEXT, user_id INTEGER)');
            $this->app->db->pdo->exec("INSERT INTO policy_posts (id, title, user_id) VALUES (7, 'Hello', 1)");

            $this->app->user = $owner;
            $this->app->router->put('/posts/{id}', fn() => 'updated')
                ->middleware(new CanMiddleware('update', PolicyPost::class, 'id'));

            $_SERVER['REQUEST_METHOD'] = 'PUT';
            $_SERVER['REQUEST_URI'] = '/posts/7';
            $this->assertEquals('updated', $this->app->router->resolve());

            $this->app->user = $other;
            try {
                $this->app->router->resolve();
                $this->fail('Expected AuthorizationException for non-owner update.');
            } catch (AuthorizationException $e) {
                $this->assertEquals(403, $e->getCode());
            }
        }

        public function test_can_middleware_authorizes_global_and_class_abilities(): void
        {
            $admin = $this->makeUser(1, ['admin']);
            $guest = $this->makeUser(2);
            $_SERVER['REQUEST_METHOD'] = 'GET';

            $this->app = new Application(dirname(__DIR__, 2));
            $this->app->user = $admin;

            Gate::define('manage-settings', fn($user) => is_object($user) && method_exists($user, 'raw') && in_array('admin', (array) $user->raw('roles'), true));

            $router = new Router(new Request(), new Response());
            $router->get('/settings', fn() => 'settings-ok')->middleware(new CanMiddleware('manage-settings'));
            $router->post('/posts', fn() => 'created')->middleware(new CanMiddleware('create', PolicyPost::class));

            $_SERVER['REQUEST_URI'] = '/settings';
            $this->assertEquals('settings-ok', $router->resolve());

            $_SERVER['REQUEST_METHOD'] = 'POST';
            $_SERVER['REQUEST_URI'] = '/posts';
            $this->assertEquals('created', $router->resolve());

            $this->app->user = $guest;
            $_SERVER['REQUEST_METHOD'] = 'GET';
            $_SERVER['REQUEST_URI'] = '/settings';

            $this->expectException(AuthorizationException::class);
            $router->resolve();
        }
    }
}
