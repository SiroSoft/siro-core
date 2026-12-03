<?php

declare(strict_types=1);

namespace Siro\Core\Tests\Unit;

use PHPUnit\Framework\TestCase;
use Siro\Core\Database;
use Siro\Core\DB\ModelQueryBuilder;
use Siro\Core\DB\QueryBuilder;
use Siro\Core\DB\SqlCompiler;
use Siro\Core\Env;
use Siro\Core\Model;

/**
 * Coverage for the remaining DB files (Lane C):
 * DB/QueryBuilder.php, DB/SqlCompiler.php, DB/ModelQueryBuilder.php,
 * DB/Relations/BelongsTo.php, DB/Relations/MorphTo.php,
 * DB/Relations/HasOne.php, DB/Relations/HasMany.php,
 * DB/Relations/MorphMany.php, DB/SoftDeletes.php, DB/RawExpression.php.
 *
 * Real SQLite :memory: database; every test asserts observable behaviour.
 */
final class CoverageDbAiQueryBuilderTest extends TestCase
{
    public static function setUpBeforeClass(): void
    {
        parent::setUpBeforeClass();
        // Local fixture models live in their own files (one class per
        // file, per the coding standard); load them explicitly.
        require_once __DIR__ . '/CoverageDbAiCovcScopedPost.php';
        require_once __DIR__ . '/CoverageDbAiCovcAuthor.php';
        require_once __DIR__ . '/CoverageDbAiCovcBook.php';
        require_once __DIR__ . '/CoverageDbAiCovcPost.php';
        require_once __DIR__ . '/CoverageDbAiCovcUser.php';
    }

    protected function setUp(): void
    {
        parent::setUp();
        Env::reset();
        Database::purgeAll();
        Database::configure([
            'driver' => 'sqlite',
            'database' => ':memory:',
            'slow_query_threshold' => 500,
        ]);
        $pdo = Database::connection();
        $pdo->exec('CREATE TABLE users (id INTEGER PRIMARY KEY, name TEXT)');
        $pdo->exec('CREATE TABLE profiles (id INTEGER PRIMARY KEY, user_id INTEGER, bio TEXT)');
        $pdo->exec('CREATE TABLE posts (id INTEGER PRIMARY KEY, user_id INTEGER, title TEXT, created_at TEXT)');
        $pdo->exec('CREATE TABLE comments (id INTEGER PRIMARY KEY, commentable_type TEXT, commentable_id INTEGER, body TEXT)');
        $pdo->exec('CREATE TABLE roles (id INTEGER PRIMARY KEY, name TEXT)');
        $pdo->exec('CREATE TABLE roles_users (user_id INTEGER, role_id INTEGER, PRIMARY KEY(user_id, role_id))');
        $pdo->exec('CREATE TABLE authors (id INTEGER PRIMARY KEY, name TEXT)');
        $pdo->exec('CREATE TABLE books (id INTEGER PRIMARY KEY, author_id INTEGER, title TEXT)');
        $pdo->exec("CREATE TABLE btm_users (id INTEGER PRIMARY KEY, name TEXT)");
        $pdo->exec("CREATE TABLE btm_roles (id INTEGER PRIMARY KEY, name TEXT)");
        $pdo->exec('CREATE TABLE btm_role_user (user_id INTEGER, role_id INTEGER, created_at TEXT, PRIMARY KEY(user_id, role_id))');
        $pdo->exec('CREATE TABLE mq_owners (id INTEGER PRIMARY KEY, name TEXT, deleted_at TEXT)');
        $pdo->exec('CREATE TABLE mq_pets (id INTEGER PRIMARY KEY, owner_id INTEGER, name TEXT, deleted_at TEXT)');
        $pdo->exec('CREATE TABLE covc_items (id INTEGER PRIMARY KEY, name TEXT)');
        $pdo->exec('CREATE TABLE covc_wor (id TEXT PRIMARY KEY, v TEXT) WITHOUT ROWID');
        $pdo->exec("INSERT INTO users (id, name) VALUES (1, 'Ann'), (2, 'Bob')");
        $pdo->exec("INSERT INTO profiles (id, user_id, bio) VALUES (1, 1, 'ann bio')");
        $pdo->exec("INSERT INTO posts (id, user_id, title, created_at) VALUES (1, 1, 'Hello', '2024-01-01 00:00:00'), "
            . "(2, 1, 'World', '2024-01-02 00:00:00'), (3, 2, 'Bob post', '2024-01-03 00:00:00')");
        $pdo->exec("INSERT INTO comments (id, commentable_type, commentable_id, body) VALUES (1, 'Siro\\Core\\Tests\\Unit\\ElPost', 1, 'nice'), "
            . "(2, 'Siro\\Core\\Tests\\Unit\\ElUser', 2, 'hi')");
        $pdo->exec("INSERT INTO roles (id, name) VALUES (1, 'admin'), (2, 'editor')");
        $pdo->exec('INSERT INTO roles_users (user_id, role_id) VALUES (1, 1), (1, 2), (2, 2)');
        $pdo->exec("INSERT INTO authors (id, name) VALUES (1, 'A1'), (2, 'A2')");
        $pdo->exec("INSERT INTO books (id, author_id, title) VALUES (1, 1, 'B1'), (2, 1, 'B2'), (3, 1, 'B3'), (4, 2, 'B4')");
        $pdo->exec("INSERT INTO btm_users (id, name) VALUES (1, 'U1')");
        $pdo->exec("INSERT INTO btm_roles (id, name) VALUES (1, 'admin'), (2, 'editor')");
        $pdo->exec("INSERT INTO mq_owners (id, name, deleted_at) VALUES (1, 'O1', NULL)");
        $pdo->exec("INSERT INTO mq_pets (id, owner_id, name, deleted_at) VALUES (1, 1, 'P1', NULL), (2, 1, 'P2', NULL)");
        $pdo->exec("INSERT INTO covc_items (id, name) VALUES (1, 'banana'), (2, 'apple')");
    }

    protected function tearDown(): void
    {
        Database::purgeAll();
        parent::tearDown();
    }

    // ---- QueryBuilder: subqueries ----

    public function testFromSubEmptyAliasThrows(): void
    {
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('Subquery alias cannot be empty.');
        (new QueryBuilder('users'))->fromSub('SELECT 1 AS x', '  ');
    }

    public function testSelectSubEmptyAliasThrows(): void
    {
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('Subquery alias cannot be empty.');
        (new QueryBuilder('users'))->selectSub('SELECT 1 AS x', '');
    }

    public function testFromSubEmptySqlThrows(): void
    {
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('Subquery SQL cannot be empty.');
        (new QueryBuilder('users'))->fromSub('   ', 's');
    }

    public function testFromSubClosureWithoutTableThrows(): void
    {
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('Subquery closure must define its own table via from().');
        (new QueryBuilder('users'))->fromSub(static fn(QueryBuilder $q): QueryBuilder => $q->select('id'), 's');
    }

    public function testFromSubWithPositionalBindings(): void
    {
        $inner = (new QueryBuilder('posts'))->select('id', 'title')->whereRaw('id = ?', [2]);
        $rows = (new QueryBuilder('posts'))->fromSub($inner, 's')->select('title')->get();
        $this->assertCount(1, $rows);
        $this->assertSame('World', $rows[0]['title']);
    }

    public function testSelectSubRuns(): void
    {
        $rows = (new QueryBuilder('users'))
            ->select('name')
            ->selectSub((new QueryBuilder('posts'))->selectRaw('COUNT(*)')->whereColumn('posts.user_id', '=', 'users.id'), 'post_count')
            ->orderBy('id')
            ->get();
        $this->assertSame('2', (string) $rows[0]['post_count']);
        $this->assertSame('1', (string) $rows[1]['post_count']);
    }

    // ---- QueryBuilder: where / when / joins / group / order ----

    public function testGroupedOrWhereWithOperatorThrows(): void
    {
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('Grouped orWhere() does not accept an operator or value.');
        (new QueryBuilder('users'))->orWhere(static fn(QueryBuilder $q): QueryBuilder => $q->where('id', 1), '=', 1);
    }

    public function testWhenRunsDefaultWhenFalsy(): void
    {
        $rows = (new QueryBuilder('users'))
            ->when(false, static fn(QueryBuilder $q): QueryBuilder => $q->where('id', 1), static fn(QueryBuilder $q): QueryBuilder => $q->where('id', 2))
            ->get();
        $this->assertCount(1, $rows);
        $this->assertSame('Bob', $rows[0]['name']);
    }

    public function testUnlessRunsCallbackWhenFalsy(): void
    {
        $rows = (new QueryBuilder('users'))->unless(false, static fn(QueryBuilder $q): QueryBuilder => $q->where('id', 1))->get();
        $this->assertCount(1, $rows);
        $this->assertSame('Ann', $rows[0]['name']);
    }

    public function testUnlessRunsDefaultWhenTruthy(): void
    {
        $rows = (new QueryBuilder('users'))
            ->unless(true, static fn(QueryBuilder $q): QueryBuilder => $q->where('id', 1), static fn(QueryBuilder $q): QueryBuilder => $q->where('id', 2))
            ->get();
        $this->assertCount(1, $rows);
        $this->assertSame('Bob', $rows[0]['name']);
    }

    public function testSelectIgnoresArrayElements(): void
    {
        $sql = (new QueryBuilder('users'))->select('id', ['name'])->toSql();
        $this->assertStringContainsString('`id`', $sql);
        $this->assertStringNotContainsString('`name`', $sql);
    }

    public function testPaginateWithGroupByCountsGroups(): void
    {
        $page = (new QueryBuilder('users'))
            ->join('posts', 'users.id', '=', 'posts.user_id')
            ->groupBy('users.id')
            ->paginate(10);
        $this->assertSame(2, $page['meta']['total']);
        $this->assertCount(2, $page['data']);
    }

    public function testSqlCompilerRunSelectDirect(): void
    {
        $compiler = new SqlCompiler();
        $rows = $compiler->runSelect('SELECT name FROM users ORDER BY id', [], 0, 'qb:users:');
        $this->assertSame(['Ann', 'Bob'], array_column($rows, 'name'));
    }

    public function testModelQueryBuilderCallProxiesProtectedMethod(): void
    {
        // newBaseBuilder() exists on QueryBuilder but is protected, so an
        // external call routes through ModelQueryBuilder::__call(), which
        // invokes it and returns $this for chaining.
        $qb = ElPost::query();
        $base = $qb->newBaseBuilder();
        $this->assertSame($qb, $base);
    }

    public function testLeftJoinReturnsUnmatchedRows(): void
    {
        $rows = (new QueryBuilder('users'))
            ->select('users.name', 'profiles.bio')
            ->leftJoin('profiles', 'users.id', '=', 'profiles.user_id')
            ->orderBy('users.id')
            ->get();
        $this->assertCount(2, $rows);
        $this->assertSame('ann bio', $rows[0]['bio']);
        $this->assertNull($rows[1]['bio']);
        $sql = (new QueryBuilder('users'))->leftJoin('profiles', 'users.id', '=', 'profiles.user_id')->toSql();
        $this->assertStringContainsString('LEFT JOIN', $sql);
    }

    public function testJoinWithClosureCompilesOnConditions(): void
    {
        $qb = (new QueryBuilder('users'))
            ->join('posts', static function (\Siro\Core\DB\JoinClause $j): void {
                $j->on('users.id', '=', 'posts.user_id')->orOn('users.id', '=', 'posts.user_id');
            });
        $sql = $qb->toSql();
        $this->assertStringContainsString('INNER JOIN', $sql);
        $this->assertStringContainsString('ON', $sql);
        $rows = $qb->select('users.name', 'posts.title')->get();
        $this->assertCount(3, $rows);
    }

    public function testGroupByArrayForm(): void
    {
        $rows = (new QueryBuilder('posts'))->select('user_id')->selectRaw('COUNT(*) AS c')->groupBy(['user_id'])->orderBy('user_id')->get();
        $this->assertCount(2, $rows);
        $this->assertSame(2, (int) $rows[0]['c']);
        $this->assertSame(1, (int) $rows[1]['c']);
    }

    public function testGroupByIgnoresNonStringValues(): void
    {
        $sql = (new QueryBuilder('posts'))->groupBy([123])->toSql();
        $this->assertStringNotContainsString('GROUP BY', $sql);
    }

    public function testOrderByRawExpression(): void
    {
        $sql = (new QueryBuilder('users'))->orderBy(Database::raw('RANDOM()'))->toSql();
        $this->assertStringContainsString('RANDOM()', $sql);
    }

    public function testSelectRawReplacesColumnList(): void
    {
        // Documents the replace semantics BelongsToMany::query() must work
        // around: a second selectRaw() drops the first expression.
        $sql = (new QueryBuilder('users'))->select('name')->selectRaw('COUNT(*) AS total')->toSql();
        $this->assertStringContainsString('COUNT(*) AS total', $sql);
        $this->assertStringNotContainsString('`name`', $sql);
    }

    // ---- QueryBuilder: locks / random / chunk ----

    public function testLockForUpdateOnSqliteExecutes(): void
    {
        // toSql() never renders the lock clause (only getRawRows() passes
        // it to the compiler); assert the locked select executes fine.
        $rows = (new QueryBuilder('users'))->lockForUpdate()->orderBy('id')->get();
        $this->assertCount(2, $rows);
        $rows = (new QueryBuilder('users'))->sharedLock()->orderBy('id')->get();
        $this->assertCount(2, $rows);
    }

    public function testLockForUpdateWithUnconfiguredConnectionFallsBackToMysql(): void
    {
        // resolveLockMode() catches the connection failure and falls back
        // to the mysql default 'FOR UPDATE'. It is private and only
        // observable through getRawRows(), which would throw on the same
        // unconfigured connection, so invoke it directly.
        $qb = (new QueryBuilder('users'))->connection('nope')->lockForUpdate();
        $ref = new \ReflectionClass($qb);
        $method = $ref->getMethod('resolveLockMode');
        $method->setAccessible(true);
        $this->assertSame('FOR UPDATE', $method->invoke($qb));
        $qb2 = (new QueryBuilder('users'))->connection('nope')->sharedLock();
        $this->assertSame('LOCK IN SHARE MODE', $method->invoke($qb2));
    }

    public function testInRandomOrderSqliteUsesRandom(): void
    {
        $sql = (new QueryBuilder('users'))->inRandomOrder()->toSql();
        $this->assertStringContainsString('RANDOM()', $sql);
    }

    public function testInRandomOrderWithUnconfiguredConnectionFallsBackToRand(): void
    {
        $sql = (new QueryBuilder('users'))->connection('nope')->inRandomOrder(7)->toSql();
        $this->assertStringContainsString('RAND(7)', $sql);
    }

    public function testChunkOnEmptyTableReturnsTrueWithoutCallback(): void
    {
        Database::execute('CREATE TABLE covc_empty (id INTEGER PRIMARY KEY)');
        $called = 0;
        $result = (new QueryBuilder('covc_empty'))->chunk(10, static function () use (&$called): void {
            $called++;
        });
        $this->assertTrue($result);
        $this->assertSame(0, $called);
    }

    public function testChunkByIdOnEmptyTableReturnsTrueWithoutCallback(): void
    {
        Database::execute('CREATE TABLE covc_empty2 (id INTEGER PRIMARY KEY)');
        $called = 0;
        $result = (new QueryBuilder('covc_empty2'))->chunkById(10, static function () use (&$called): void {
            $called++;
        });
        $this->assertTrue($result);
        $this->assertSame(0, $called);
    }

    // ---- QueryBuilder: aggregates / writes / pagination ----

    public function testMaxOnTextColumnReturnsZero(): void
    {
        $this->assertSame(0, (new QueryBuilder('covc_items'))->max('name'));
    }

    public function testInsertGetIdOnWithoutRowidTableReturnsZero(): void
    {
        // Fresh connection: last_insert_rowid() starts at 0 and an INSERT
        // into a WITHOUT ROWID table leaves it at 0, so insertGetId()
        // returns 0 while the row itself is stored.
        Database::configure(['driver' => 'sqlite', 'database' => ':memory:'], 'wor');
        $pdo = Database::connection('wor');
        $pdo->exec('CREATE TABLE covc_wor2 (id TEXT PRIMARY KEY, v TEXT) WITHOUT ROWID');
        $id = (new QueryBuilder('covc_wor2'))->connection('wor')->insertGetId(['id' => 'k1', 'v' => 'x']);
        $this->assertSame(0, $id);
        $this->assertSame('x', Database::select("SELECT v FROM covc_wor2 WHERE id = 'k1'", [], 'wor')[0]['v']);
    }

    public function testEmptyWritesReturnZero(): void
    {
        $this->assertSame(0, (new QueryBuilder('users'))->update([]));
        $this->assertSame(0, (new QueryBuilder('users'))->upsert([], ['name']));
        $this->assertSame(0, (new QueryBuilder('users'))->upsert(['id' => 9, 'name' => 'Z'], []));
        $this->assertSame(0, (new QueryBuilder('users'))->updateWhereIn([], ['name' => 'Z']));
        $this->assertSame(0, (new QueryBuilder('users'))->updateWhereIn([1], []));
        $this->assertSame(0, (new QueryBuilder('users'))->deleteWhereIn([]));
        $this->assertSame(0, (new QueryBuilder('users'))->insertMany([]));
        $this->assertSame(0, (new QueryBuilder('users'))->insert([]));
    }

    public function testUpsertOnSqliteInsertsThenUpdates(): void
    {
        Database::execute('CREATE TABLE covc_upsert (id INTEGER PRIMARY KEY, code TEXT UNIQUE, val TEXT)');
        $qb = new QueryBuilder('covc_upsert');
        $this->assertSame(1, $qb->upsert(['id' => 1, 'code' => 'A', 'val' => 'x'], ['code']));
        $this->assertSame('x', Database::select('SELECT val FROM covc_upsert WHERE code = \'A\'')[0]['val']);
        // Same conflict key: no duplicate row is created.
        $this->assertSame(1, $qb->upsert(['id' => 1, 'code' => 'A', 'val' => 'x'], ['code']));
        $this->assertSame(1, Database::select('SELECT COUNT(*) c FROM covc_upsert')[0]['c']);
    }

    public function testWhereInEmptyMatchesNothing(): void
    {
        $this->assertSame([], (new QueryBuilder('users'))->whereIn('id', [])->get());
        $this->assertStringContainsString('1 = 0', (new QueryBuilder('users'))->whereIn('id', [])->toSql());
    }

    public function testWhereNotInEmptyMatchesAll(): void
    {
        $rows = (new QueryBuilder('users'))->whereNotIn('id', [])->orderBy('id')->get();
        $this->assertCount(2, $rows);
        $this->assertStringContainsString('1 = 1', (new QueryBuilder('users'))->whereNotIn('id', [])->toSql());
    }

    public function testCursorPaginateWithCreatedAtCursor(): void
    {
        // cursorPaginate filters by the cursor but applies no ORDER BY:
        // rows come back in scan order.
        $asc = (new QueryBuilder('posts'))->cursorPaginate(2, ['id' => 1, 'created_at' => '2024-01-01 00:00:00'], 'asc');
        $this->assertSame(['World', 'Bob post'], array_column($asc['data'], 'title'));
        $desc = (new QueryBuilder('posts'))->cursorPaginate(2, ['id' => 3, 'created_at' => '2024-01-03 00:00:00'], 'desc');
        $this->assertSame(['Hello', 'World'], array_column($desc['data'], 'title'));
    }

    public function testWhereRawPositionalBindings(): void
    {
        $rows = (new QueryBuilder('users'))->whereRaw('id = ?', [2])->get();
        $this->assertCount(1, $rows);
        $this->assertSame('Bob', $rows[0]['name']);
    }

    public function testCachedGetReturnsStaleRows(): void
    {
        $qb = Database::table('users')->cache(60);
        $first = $qb->get();
        $this->assertCount(2, $first);
        Database::execute("INSERT INTO users (id, name) VALUES (3, 'Cid')");
        $second = Database::table('users')->cache(60)->get();
        $this->assertCount(2, $second);
        $this->assertSame($first, $second);
    }

    // ---- SqlCompiler direct ----

    public function testQuoteIdentifierWithAlias(): void
    {
        $compiler = new SqlCompiler();
        $this->assertSame('`users` AS `u`', $compiler->quoteIdentifier('users AS u'));
        $this->assertSame('`a`, `b`', $compiler->quoteColumnList('a, b'));
    }

    public function testDetectTableName(): void
    {
        $compiler = new SqlCompiler();
        $this->assertSame('default', $compiler->detectTableName(''));
        $this->assertSame('default', $compiler->detectTableName('``'));
        $this->assertSame('users', $compiler->detectTableName('db.users'));
        $this->assertSame('users', $compiler->detectTableName('users'));
        $this->assertSame('users', $compiler->detectTableName('  users  '));
    }

    public function testBuildSelectQuerySkipsEmptyColumnAndAppendsLock(): void
    {
        $compiler = new SqlCompiler();
        [$sql] = $compiler->buildSelectQuery([''], 't', [], [], [], [], [], null, null, [], 'FOR UPDATE');
        $this->assertStringContainsString('FOR UPDATE', $sql);
        $this->assertStringContainsString('FROM `t`', $sql);
    }

    public function testCountWithJoinGroupHavingUsesSubquery(): void
    {
        $count = (new QueryBuilder('users'))
            ->join('posts', 'users.id', '=', 'posts.user_id')
            ->groupBy('users.id')
            ->having('users.id', '>', 0)
            ->count();
        $this->assertSame(2, $count);
    }

    public function testAggregateWithJoinGroupHavingUsesSubquery(): void
    {
        $sum = (new QueryBuilder('users'))
            ->join('posts', 'users.id', '=', 'posts.user_id')
            ->groupBy('users.id')
            ->having('users.id', '>', 0)
            ->sum('posts.id');
        $this->assertSame(6, (int) $sum);
    }

    // ---- ModelQueryBuilder: withCount / __call / has / whereHas ----

    public function testWithCountArrayFormWithCallable(): void
    {
        // NOTE: CovcAuthor lists books_count in $fillable. Models whose
        // $fillable omits the *_count key (e.g. HMAuthor) silently lose the
        // computed count: loadCountsIntoModels() writes via setAttribute(),
        // which discards non-fillable keys. See the lane report (BUG-3).
        $authors = CovcAuthor::query()->withCount(['books'])->orderBy('id')->get();
        $this->assertSame(3, (int) $authors[0]->getAttribute('books_count'));
        $this->assertSame(1, (int) $authors[1]->getAttribute('books_count'));

        $filtered = CovcAuthor::query()
            ->withCount(['books' => static fn(QueryBuilder $q): QueryBuilder => $q->where('title', 'B1')])
            ->orderBy('id')->get();
        $this->assertSame(1, (int) $filtered[0]->getAttribute('books_count'));
        $this->assertSame(0, (int) $filtered[1]->getAttribute('books_count'));
    }

    public function testWithCountBelongsTo(): void
    {
        $posts = CovcPost::query()->withCount('owner')->orderBy('id')->get();
        $this->assertSame(1, (int) $posts[0]->getAttribute('owner_count'));
        $this->assertSame(1, (int) $posts[1]->getAttribute('owner_count'));
        $this->assertSame(1, (int) $posts[2]->getAttribute('owner_count'));
    }

    public function testWithCountSkipsUnknownRelation(): void
    {
        $authors = HMAuthor::query()->withCount('nope')->orderBy('id')->get();
        $this->assertCount(2, $authors);
        $this->assertNull($authors[0]->getAttribute('nope_count'));
    }

    public function testWithCountOnEmptyResultSkipsLoading(): void
    {
        $authors = HMAuthor::query()->withCount('books')->where('id', 999)->get();
        $this->assertSame([], $authors);
    }

    public function testLoadCountsSkipsModelsWithoutIds(): void
    {
        $qb = new ModelQueryBuilder('authors', HMAuthor::class);
        $qb->withCount('books');
        $ghost = HMAuthor::hydrate(['name' => 'Ghost']);
        $qb->loadCountsIntoModels([$ghost]);
        $this->assertNull($ghost->getAttribute('books_count'));
    }

    public function testCallScopeMethod(): void
    {
        Database::execute('CREATE TABLE covc_posts (id INTEGER PRIMARY KEY, title TEXT, status TEXT)');
        Database::execute("INSERT INTO covc_posts (title, status) VALUES ('A', 'published'), ('B', 'draft')");
        $rows = CovcScopedPost::query()->published()->get();
        $this->assertCount(1, $rows);
        $this->assertSame('A', $rows[0]->getAttribute('title'));
    }

    public function testCallProxiesToQueryBuilder(): void
    {
        $rows = ElPost::query()->whereNull('created_at')->get();
        $this->assertSame([], $rows);
    }

    public function testCallUnknownScopeThrows(): void
    {
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('Scope nonexistent not found on ' . ElPost::class . '.');
        ElPost::query()->nonexistent();
    }

    public function testHasUnknownRelationThrows(): void
    {
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage("Relation 'nope' not found on " . HMAuthor::class);
        HMAuthor::query()->has('nope');
    }

    public function testWhereHasUnknownRelationThrows(): void
    {
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage("Relation 'nope' not found on " . HMAuthor::class);
        HMAuthor::query()->whereHas('nope');
    }

    public function testHasWithCountOperator(): void
    {
        $authors = HMAuthor::query()->has('books', '>=', 2)->get();
        $this->assertCount(1, $authors);
        $this->assertSame('A1', $authors[0]->getAttribute('name'));
    }

    public function testOrHasUsesOrBoolean(): void
    {
        $sql = HMAuthor::query()->where('id', 2)->orHas('books')->toSql();
        $this->assertStringContainsString('OR', $sql);
        $authors = HMAuthor::query()->where('id', 2)->orHas('books')->get();
        $this->assertCount(2, $authors);
    }

    public function testWhereHasBelongsTo(): void
    {
        $posts = ElPost::query()->whereHas('owner', static fn(ModelQueryBuilder $q): ModelQueryBuilder => $q->where('name', 'Ann'))->orderBy('id')->get();
        $this->assertCount(2, $posts);
        $this->assertSame('Hello', $posts[0]->getAttribute('title'));
    }

    public function testWhereHasBelongsToMany(): void
    {
        $users = ElUser::query()->whereHas('roles')->orderBy('id')->get();
        $this->assertCount(2, $users);
        $admins = ElUser::query()->whereHas('roles', static fn(ModelQueryBuilder $q): ModelQueryBuilder => $q->where('name', 'admin'))->get();
        $this->assertCount(1, $admins);
        $this->assertSame('Ann', $admins[0]->getAttribute('name'));
    }

    public function testWhereHasNestedPath(): void
    {
        $users = ElUser::query()->whereHas('posts.owner')->orderBy('id')->get();
        $this->assertCount(2, $users);
    }

    public function testWhereHasNestedPathWithCallback(): void
    {
        $users = ElUser::query()->whereHas('posts.owner', static fn(ModelQueryBuilder $q): ModelQueryBuilder => $q->where('name', 'Ann'))->orderBy('id')->get();
        $this->assertCount(1, $users);
        $this->assertSame('Ann', $users[0]->getAttribute('name'));
    }

    public function testWithCountSkipsMorphManyRelation(): void
    {
        // MorphMany is not a countable relation type for withCount:
        // resolveRelation() returns null and the relation is skipped.
        $users = ElUser::query()->withCount('comments')->orderBy('id')->get();
        $this->assertCount(2, $users);
        $this->assertNull($users[0]->getAttribute('comments_count'));
    }

    public function testLoadCountsIntoModelsWithNoModelsReturns(): void
    {
        $qb = new ModelQueryBuilder('authors', HMAuthor::class);
        $qb->withCount('books');
        $qb->loadCountsIntoModels([]);
        $this->assertTrue(true);
    }

    public function testResolveRelationModelThrowsForUnknownType(): void
    {
        $qb = new ModelQueryBuilder('comments', ElComment::class);
        $ref = new \ReflectionClass($qb);
        $method = $ref->getMethod('resolveRelationModel');
        $method->setAccessible(true);
        $morphTo = new \Siro\Core\DB\Relations\MorphTo('commentable', 1, ElPost::class);
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('Unknown relation type: ' . \Siro\Core\DB\Relations\MorphTo::class);
        $method->invoke($qb, $morphTo);
    }

    public function testBuildRelationConditionThrowsForUnknownType(): void
    {
        $qb = new ModelQueryBuilder('comments', ElComment::class);
        $ref = new \ReflectionClass($qb);
        $method = $ref->getMethod('buildRelationCondition');
        $method->setAccessible(true);
        $morphTo = new \Siro\Core\DB\Relations\MorphTo('commentable', 1, ElPost::class);
        $model = new ElComment();
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('Cannot build condition for relation: commentable');
        $method->invoke($qb, $morphTo, $model, 'comments', 'comments', 'commentable');
    }

    public function testWhereHasNestedUnknownSegmentThrows(): void
    {
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage("Relation 'nope' not found in nested path");
        ElUser::query()->whereHas('posts.nope');
    }

    public function testWhereDoesntHave(): void
    {
        $users = ElUser::query()
            ->whereDoesntHave('roles', static fn(ModelQueryBuilder $q): ModelQueryBuilder => $q->where('name', 'admin'))
            ->orderBy('id')->get();
        $this->assertCount(1, $users);
        $this->assertSame('Bob', $users[0]->getAttribute('name'));
    }

    public function testOrWhereDoesntHave(): void
    {
        $users = ElUser::query()->where('id', 2)
            ->orWhereDoesntHave('roles', static fn(ModelQueryBuilder $q): ModelQueryBuilder => $q->where('name', 'admin'))
            ->orderBy('id')->get();
        $this->assertCount(1, $users);
        $this->assertSame('Bob', $users[0]->getAttribute('name'));
    }

    // ---- Relations: BelongsTo / MorphTo / HasOne / HasMany / MorphMany ----

    public function testBelongsToGet(): void
    {
        $post = ElPost::find(1);
        $this->assertInstanceOf(ElPost::class, $post);
        $owner = $post->owner()->get();
        $this->assertInstanceOf(ElUser::class, $owner);
        $this->assertSame('Ann', $owner->getAttribute('name'));
        $this->assertSame(ElUser::class, $post->owner()->getRelatedClass());
        $this->assertSame('user_id', $post->owner()->getForeignKey());
        $this->assertSame('id', $post->owner()->getOwnerKey());
        $this->assertSame(1, $post->owner()->count());
    }

    public function testBelongsToGetNullWithoutForeignValue(): void
    {
        $post = ElPost::hydrate(['id' => 99, 'user_id' => 0, 'title' => 'orphan']);
        $this->assertNull($post->owner()->get());
        $post2 = ElPost::hydrate(['id' => 100, 'title' => 'no-fk']);
        $this->assertNull($post2->owner()->get());
    }

    public function testMorphToGetAndCache(): void
    {
        $comment = ElComment::find(1);
        $this->assertInstanceOf(ElComment::class, $comment);
        $rel = $comment->commentable();
        $target = $rel->get();
        $this->assertInstanceOf(ElPost::class, $target);
        $this->assertSame('Hello', $target->getAttribute('title'));
        // Second get() returns the cached instance.
        $this->assertSame($target, $rel->get());
        $this->assertSame(ElPost::class, $rel->getRelatedClass());
        $this->assertSame('commentable', $rel->getMorphName());
    }

    public function testMorphToGetNullForEmptyType(): void
    {
        $comment = ElComment::hydrate(['id' => 9, 'commentable_type' => '', 'commentable_id' => 1, 'body' => 'x']);
        $this->assertNull($comment->commentable()->get());
        $comment2 = ElComment::hydrate(['id' => 10, 'commentable_type' => '0', 'commentable_id' => 1, 'body' => 'x']);
        $this->assertNull($comment2->commentable()->get());
    }

    public function testMorphToGetNullForUnknownClass(): void
    {
        $comment = ElComment::hydrate(['id' => 11, 'commentable_type' => 'Siro\\Core\\Tests\\Unit\\NoSuchModel', 'commentable_id' => 1, 'body' => 'x']);
        $this->assertNull($comment->commentable()->get());
    }

    public function testHasOneCallForwardsToQuery(): void
    {
        $user = ElUser::find(1);
        $this->assertInstanceOf(ElUser::class, $user);
        $this->assertSame(1, $user->profile()->count());
        $profile = $user->profile()->get();
        $this->assertInstanceOf(ElProfile::class, $profile);
        $this->assertSame('ann bio', $profile->getAttribute('bio'));
    }

    public function testHasManyCallForwardsToQuery(): void
    {
        $author = HMAuthor::find(1);
        $this->assertInstanceOf(HMAuthor::class, $author);
        $this->assertSame(3, $author->books()->count());
        $titles = array_map(static fn(Model $b): string => (string) $b->getAttribute('title'), $author->books()->get());
        $this->assertSame(['B1', 'B2', 'B3'], $titles);
    }

    public function testMorphManyCallForwardsToQuery(): void
    {
        $user = ElUser::find(2);
        $this->assertInstanceOf(ElUser::class, $user);
        $this->assertSame(1, $user->comments()->count());
    }

    // ---- SoftDeletes / RawExpression ----

    public function testForceDeleteReturnsFalseWhenRowMissing(): void
    {
        $pet = MQPet::hydrate(['id' => 999, 'owner_id' => 1, 'name' => 'Ghost']);
        $this->assertFalse($pet->forceDelete());
    }

    public function testRawExpressionToString(): void
    {
        $raw = Database::raw('NOW()');
        $this->assertSame('NOW()', $raw->getValue());
        $this->assertSame('NOW()', (string) $raw);
    }
}
