<?php

namespace Tests\Unit;

use PHPUnit\Framework\TestCase;
use Ace\Application;
use Ace\Database;
use Ace\Model;
use Ace\Relations\BelongsTo;
use Ace\Relations\BelongsToMany;
use Ace\Relations\HasMany;

class EntUser extends Model
{
    protected array $fillable = ['name', 'email'];
    public static function tableName(): string { return 'ent_users'; }
    public function primaryKey(): string { return 'id'; }
    public function rules(): array { return []; }

    public function posts(): HasMany
    {
        return $this->hasMany(EntPost::class, 'user_id');
    }

    public function roles(): BelongsToMany
    {
        return $this->belongsToMany(EntRole::class, 'ent_role_user', 'user_id', 'role_id');
    }
}

class EntPost extends Model
{
    protected array $fillable = ['user_id', 'title', 'status', 'views'];
    public static function tableName(): string { return 'ent_posts'; }
    public function primaryKey(): string { return 'id'; }
    public function rules(): array { return []; }

    public function user(): BelongsTo
    {
        return $this->belongsTo(EntUser::class, 'user_id');
    }

    public function comments(): HasMany
    {
        return $this->hasMany(EntComment::class, 'post_id');
    }
}

class EntComment extends Model
{
    protected array $fillable = ['post_id', 'body', 'approved'];
    public static function tableName(): string { return 'ent_comments'; }
    public function primaryKey(): string { return 'id'; }
    public function rules(): array { return []; }

    public function post(): BelongsTo
    {
        return $this->belongsTo(EntPost::class, 'post_id');
    }
}

class EntRole extends Model
{
    protected array $fillable = ['name'];
    public static function tableName(): string { return 'ent_roles'; }
    public function primaryKey(): string { return 'id'; }
    public function rules(): array { return []; }

    public function users(): BelongsToMany
    {
        return $this->belongsToMany(EntUser::class, 'ent_role_user', 'role_id', 'user_id');
    }
}

class QueryBuilderEnterpriseTest extends TestCase
{
    protected ?Application $previousApp = null;
    protected Application $app;

    protected function setUp(): void
    {
        $this->previousApp = isset(Application::$app) ? Application::$app : null;
        $this->app = new Application(dirname(__DIR__, 2), [
            'db' => ['driver' => 'sqlite', 'database' => ':memory:'],
        ]);

        $pdo = $this->app->db->pdo;
        $pdo->exec('CREATE TABLE ent_users (id INTEGER PRIMARY KEY AUTOINCREMENT, name TEXT, email TEXT)');
        $pdo->exec('CREATE TABLE ent_posts (id INTEGER PRIMARY KEY AUTOINCREMENT, user_id INTEGER, title TEXT, status TEXT, views INTEGER)');
        $pdo->exec('CREATE TABLE ent_comments (id INTEGER PRIMARY KEY AUTOINCREMENT, post_id INTEGER, body TEXT, approved INTEGER DEFAULT 0)');
        $pdo->exec('CREATE TABLE ent_roles (id INTEGER PRIMARY KEY AUTOINCREMENT, name TEXT)');
        $pdo->exec('CREATE TABLE ent_role_user (user_id INTEGER, role_id INTEGER)');

        $pdo->exec("INSERT INTO ent_users (id, name, email) VALUES (1, 'Alice', 'alice@example.com'), (2, 'Bob', 'bob@example.com'), (3, 'Carol', 'carol@example.com')");
        $pdo->exec("INSERT INTO ent_posts (id, user_id, title, status, views) VALUES
            (1, 1, 'Alice Published 1', 'published', 100),
            (2, 1, 'Alice Draft', 'draft', 10),
            (3, 2, 'Bob Published 1', 'published', 200),
            (4, 2, 'Bob Published 2', 'published', 50),
            (5, 3, 'Carol No Comments', 'published', 0)");
        $pdo->exec("INSERT INTO ent_comments (id, post_id, body, approved) VALUES
            (1, 1, 'Great', 1),
            (2, 1, 'Nice', 1),
            (3, 3, 'Okay', 0),
            (4, 4, 'Approved', 1)");
        $pdo->exec("INSERT INTO ent_roles (id, name) VALUES (1, 'Admin'), (2, 'Editor'), (3, 'Viewer')");
        $pdo->exec("INSERT INTO ent_role_user (user_id, role_id) VALUES (1, 1), (1, 2), (2, 2)");
    }

    protected function tearDown(): void
    {
        if ($this->previousApp !== null) {
            Application::$app = $this->previousApp;
        }
        parent::tearDown();
    }

    public function test_select_aliases_add_select_distinct_and_where_column(): void
    {
        $sql = EntPost::query()
            ->select('title as post_title', 'views')
            ->addSelect('user_id')
            ->distinct()
            ->toSql();

        $this->assertStringContainsString('SELECT DISTINCT', $sql);
        $this->assertStringContainsString('`title` AS `post_title`', $sql);
        $this->assertStringContainsString('`user_id`', $sql);

        $first = EntPost::query()
            ->select('id', 'title as post_title')
            ->whereColumn('id', '=', 'id')
            ->where('id', 1)
            ->first();
        $this->assertNotNull($first);
        $this->assertEquals('Alice Published 1', $first->post_title);
    }

    public function test_where_exists_and_select_sub_and_join_sub(): void
    {
        $posts = EntPost::query()
            ->whereExists(function ($q) {
                $q->from('ent_comments')
                    ->selectRaw('1')
                    ->whereColumn('ent_comments.post_id', '=', 'ent_posts.id')
                    ->where('approved', 1);
            })
            ->orderBy('id')
            ->get();
        $this->assertEquals([1, 4], array_map(fn($p) => (int) $p->id, $posts));

        $counted = EntPost::query()
            ->select('id', 'title')
            ->selectSub(function ($q) {
                $q->from('ent_comments')
                    ->selectRaw('COUNT(*)')
                    ->whereColumn('ent_comments.post_id', '=', 'ent_posts.id')
                    ->where('approved', 1);
            }, 'approved_count')
            ->where('id', 1)
            ->first();
        $this->assertNotNull($counted);
        $this->assertEquals(2, (int) $counted->approved_count);

        $sub = EntComment::query()
            ->select('post_id')
            ->addSelectRaw('COUNT(*) AS cnt')
            ->where('approved', 1)
            ->groupBy('post_id');

        $joined = EntPost::query()
            ->joinSub($sub, 'c', 'c.post_id', '=', 'ent_posts.id')
            ->select('ent_posts.id', 'ent_posts.title')
            ->addSelectRaw('c.cnt')
            ->orderBy('ent_posts.id')
            ->get();
        $this->assertEquals([1, 4], array_map(fn($p) => (int) $p->id, $joined));
        $this->assertEquals(2, (int) $joined[0]->cnt);
    }

    public function test_where_has_doesnt_have_and_with_count(): void
    {
        $withApproved = EntPost::query()
            ->whereHas('comments', fn($q) => $q->where('approved', 1))
            ->orderBy('id')
            ->get();
        $this->assertEquals([1, 4], array_map(fn($p) => (int) $p->id, $withApproved));

        $withoutComments = EntPost::query()
            ->whereDoesntHave('comments')
            ->orderBy('id')
            ->get();
        $this->assertEquals([2, 5], array_map(fn($p) => (int) $p->id, $withoutComments));

        $atLeastTwo = EntPost::query()
            ->whereHas('comments', null, '>=', 2)
            ->get();
        $this->assertEquals([1], array_map(fn($p) => (int) $p->id, $atLeastTwo));

        $byBelongsTo = EntPost::query()
            ->whereHas('user', fn($q) => $q->where('name', 'Alice'))
            ->orderBy('id')
            ->get();
        $this->assertEquals([1, 2], array_map(fn($p) => (int) $p->id, $byBelongsTo));

        $byManyToMany = EntUser::query()
            ->whereHas('roles', fn($q) => $q->where('name', 'Admin'))
            ->get();
        $this->assertEquals([1], array_map(fn($u) => (int) $u->id, $byManyToMany));

        $users = EntUser::query()
            ->withCount([
                'posts',
                'posts as published_posts' => fn($q) => $q->where('status', 'published'),
            ])
            ->orderBy('id')
            ->get();

        $this->assertEquals(3, count($users));
        $this->assertEquals(2, (int) $users[0]->posts_count);
        $this->assertEquals(1, (int) $users[0]->published_posts);
        $this->assertEquals(2, (int) $users[1]->posts_count);
        $this->assertEquals(2, (int) $users[1]->published_posts);
        $this->assertEquals(1, (int) $users[2]->posts_count);
        $this->assertEquals(1, (int) $users[2]->published_posts);
    }

    public function test_nested_eager_loading_and_belongs_to_many_eager_loading(): void
    {
        $users = EntUser::query()->with(['posts.comments', 'roles'])->orderBy('id')->get();

        $this->assertCount(3, $users);
        $this->assertCount(2, $users[0]->posts);
        $this->assertCount(2, $users[0]->posts[0]->comments);
        $this->assertCount(2, $users[0]->roles);
        $names = array_map(fn($r) => $r->name, $users[0]->roles);
        sort($names);
        $this->assertEquals(['Admin', 'Editor'], $names);
        $this->assertCount(1, $users[1]->roles);
        $this->assertCount(0, $users[2]->roles);
        $this->assertArrayNotHasKey('__ace_pivot_parent', $users[0]->roles[0]->toArray());
    }

    public function test_belongs_to_many_sync_and_sync_without_detaching(): void
    {
        $user = EntUser::findOne(['id' => 1]);
        $this->assertNotNull($user);

        $result = $user->roles()->sync([2, 3]);
        $this->assertEquals(['3'], array_map('strval', $result['attached']));
        $this->assertEquals(['1'], array_map('strval', $result['detached']));
        $this->assertCount(2, $user->roles()->get());

        $same = $user->roles()->sync([2, 3]);
        $this->assertEquals([], $same['attached']);
        $this->assertEquals([], $same['detached']);

        $noDetach = $user->roles()->syncWithoutDetaching([1]);
        $this->assertEquals(['1'], array_map('strval', $noDetach['attached']));
        $this->assertEquals([], $noDetach['detached']);
        $this->assertCount(3, $user->roles()->get());
    }

    public function test_chunk_by_id_cursor_and_lazy(): void
    {
        $ids = [];
        $ok = EntPost::query()->chunkById(2, function ($items) use (&$ids) {
            foreach ($items as $item) {
                $ids[] = (int) $item->id;
            }
        });
        $this->assertTrue($ok);
        $this->assertEquals([1, 2, 3, 4, 5], $ids);

        $cursorIds = [];
        foreach (EntPost::query()->orderBy('id')->cursor() as $post) {
            $cursorIds[] = (int) $post->id;
        }
        $this->assertEquals([1, 2, 3, 4, 5], $cursorIds);

        $lazyIds = [];
        foreach (EntPost::query()->lazy(2) as $post) {
            $lazyIds[] = (int) $post->id;
        }
        $this->assertEquals([1, 2, 3, 4, 5], $lazyIds);

        // Stop early
        $stopped = EntPost::query()->chunkById(2, fn($items) => false);
        $this->assertFalse($stopped);
    }

    public function test_full_table_mutation_guard(): void
    {
        try {
            EntPost::query()->update(['status' => 'archived']);
            $this->fail('Expected full-table update to be refused.');
        } catch (\LogicException $e) {
            $this->assertStringContainsString('without a WHERE clause', $e->getMessage());
        }

        try {
            EntPost::query()->delete();
            $this->fail('Expected full-table delete to be refused.');
        } catch (\LogicException $e) {
            $this->assertStringContainsString('without a WHERE clause', $e->getMessage());
        }

        $updated = EntPost::query()->where('id', 1)->update(['status' => 'archived']);
        $this->assertEquals(1, $updated);

        $all = EntPost::query()->allowFullTableMutations()->update(['status' => 'archived']);
        $this->assertEquals(5, $all);

        $deleted = EntPost::query()->where('id', 5)->delete();
        $this->assertEquals(1, $deleted);
    }

    public function test_or_where_group_and_driver_aware_quoting(): void
    {
        $sql = EntPost::query()
            ->where('status', 'draft')
            ->orWhereGroup(fn($q) => $q->where('views', '>', 100)->where('user_id', 2))
            ->toSql();
        $this->assertStringContainsString('OR ((', $sql);

        $this->assertEquals('`users`', Database::quoteIdentifier('users', 'mysql'));
        $this->assertEquals('"users"', Database::quoteIdentifier('users', 'pgsql'));
    }

    public function test_exists_uses_short_circuit_query(): void
    {
        $this->assertTrue(EntPost::query()->where('status', 'published')->exists());
        $this->assertFalse(EntPost::query()->where('status', 'missing')->exists());

        $withoutComments = EntPost::query()
            ->whereNotExists(function ($q) {
                $q->from('ent_comments')
                    ->selectRaw('1')
                    ->whereColumn('ent_comments.post_id', '=', 'ent_posts.id');
            })
            ->orderBy('id')
            ->get();
        $this->assertEquals([2, 5], array_map(fn($p) => (int) $p->id, $withoutComments));
    }

    public function test_query_builder_uses_driver_aware_quoting_for_pgsql(): void
    {
        $driverDb = new class extends Database {
            public function __construct() {}
            public function getDriver(): string
            {
                return 'pgsql';
            }
        };
        $this->app->db = $driverDb;

        $sql = EntPost::query()
            ->where('status', 'published')
            ->where('title', 'like', 'Alice%')
            ->orderBy('id')
            ->toSql();

        $this->assertStringContainsString('FROM "ent_posts"', $sql);
        $this->assertStringContainsString('"status" = :p_0_status', $sql);
        $this->assertStringContainsString('"title" LIKE :p_1_title', $sql);
        $this->assertStringContainsString('ORDER BY "id" ASC', $sql);
    }
}
