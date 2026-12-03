<?php

declare(strict_types=1);

namespace Siro\Core\Tests\Unit;

use InvalidArgumentException;
use RuntimeException;
use Siro\Core\Database;
use Siro\Core\DB\ApiQueryFilter;
use Siro\Core\DB\Blueprint;
use Siro\Core\DB\EagerLoader;
use Siro\Core\DB\QueryBuilder;
use Siro\Core\Env;
use Siro\Core\Model;
use Siro\Core\Request;
use Siro\Core\Tests\TestCase;

/**
 * Coverage for DB/Blueprint.php, DB/ApiQueryFilter.php, DB/EagerLoader.php
 * and the MySQL arm of QueryBuilder::upsert().
 *
 * @covers \Siro\Core\DB\Blueprint
 * @covers \Siro\Core\DB\ApiQueryFilter
 * @covers \Siro\Core\DB\EagerLoader
 * @covers \Siro\Core\DB\QueryBuilder
 */
final class CoverageDbAiBlueprintApiFilterEagerTest extends TestCase
{
    public static function setUpBeforeClass(): void
    {
        parent::setUpBeforeClass();
        // Local fixture models live in their own files (one class per
        // file, per the coding standard); load them explicitly.
        require_once __DIR__ . '/CoverageDbAiCovc2Book.php';
        require_once __DIR__ . '/CoverageDbAiCovc2Comment.php';
        require_once __DIR__ . '/CoverageDbAiCovc2Owner.php';
        require_once __DIR__ . '/CoverageDbAiCovc2Post.php';
        require_once __DIR__ . '/CoverageDbAiCovc2Profile.php';
        require_once __DIR__ . '/CoverageDbAiCovc2User.php';
    }

    /** @var array<string, mixed> */
    private array $config = [
        'filterable' => ['status', 'category_id', 'price', 'name'],
        'sortable' => ['created_at', 'price', 'name'],
        'includable' => ['category'],
        'fields' => ['id', 'name', 'price', 'status', 'created_at'],
        'per_page' => 15,
    ];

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
        $pdo->exec('CREATE TABLE api_filter_categories (id INTEGER PRIMARY KEY, name TEXT)');
        $pdo->exec('CREATE TABLE api_filter_products (id INTEGER PRIMARY KEY, name TEXT, price REAL, status TEXT, category_id INTEGER, created_at TEXT)');
        $pdo->exec('CREATE TABLE covc2_users (id INTEGER PRIMARY KEY, name TEXT)');
        $pdo->exec('CREATE TABLE covc2_profiles (id INTEGER PRIMARY KEY, user_id INTEGER, bio TEXT)');
        $pdo->exec('CREATE TABLE covc2_books (id INTEGER PRIMARY KEY, author_id INTEGER, title TEXT)');
        $pdo->exec('CREATE TABLE covc2_comments (id INTEGER PRIMARY KEY, commentable_type TEXT, commentable_id INTEGER, body TEXT)');
        $pdo->exec('CREATE TABLE covc2_posts (id INTEGER PRIMARY KEY, user_id INTEGER, title TEXT)');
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
        $pdo->exec("INSERT INTO api_filter_categories (id, name) VALUES (1, 'Shoes'), (2, 'Hats')");
        $pdo->exec("INSERT INTO api_filter_products (id, name, price, status, category_id, created_at) VALUES "
            . "(1, 'Runner', 50, 'active', 1, '2024-01-01'), (2, 'Cap', 20, 'draft', 2, '2024-02-01'), "
            . "(3, 'Sneaker', 80, 'active', 1, '2024-03-01')");
        $pdo->exec("INSERT INTO covc2_users (id, name) VALUES (1, 'Ann')");
        $pdo->exec("INSERT INTO covc2_profiles (id, user_id, bio) VALUES (1, 1, 'ann bio')");
        $pdo->exec("INSERT INTO covc2_books (id, author_id, title) VALUES (1, 1, 'B1')");
        $pdo->exec("INSERT INTO covc2_comments (id, commentable_type, commentable_id, body) VALUES (1, 'Siro\\Core\\Tests\\Unit\\Covc2User', 1, 'nice')");
        $pdo->exec("INSERT INTO covc2_posts (id, user_id, title) VALUES (1, 1, 'Hello')");
    }

    private function request(array $query): Request
    {
        return new Request('GET', '/products', $query);
    }

    /** @return \PDO|null MySQL PDO on localhost/covc_lane_c, or null when unavailable. */
    private function mysqlPdo(): ?\PDO
    {
        try {
            $admin = new \PDO(
                'mysql:host=localhost',
                'root',
                '',
                [\PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION]
            );
            $admin->exec('CREATE DATABASE IF NOT EXISTS covc_lane_c');
            return new \PDO(
                'mysql:host=localhost;dbname=covc_lane_c',
                'root',
                '',
                [\PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION]
            );
        } catch (\Throwable) {
            return null;
        }
    }

    private function requireMysql(): \PDO
    {
        $pdo = $this->mysqlPdo();
        if ($pdo === null) {
            $this->markTestSkipped('MySQL unavailable on this VM.');
        }
        Database::purgeAll();
        Database::configure([
            'driver' => 'mysql',
            'host' => 'localhost',
            'username' => 'root',
            'password' => '',
            'database' => 'covc_lane_c',
        ]);
        return Database::connection();
    }

    // ------------------------------------------------------------------
    // Blueprint
    // ------------------------------------------------------------------

    public function testBlueprintCompileCreateSqlite(): void
    {
        $bp = new Blueprint('users');
        $bp->id();
        $bp->string('name');
        $sql = implode("\n", $bp->compileCreate());
        $this->assertStringContainsString('CREATE TABLE IF NOT EXISTS `users`', $sql);
        $this->assertStringContainsString('`id` INTEGER PRIMARY KEY AUTOINCREMENT', $sql);
        $this->assertStringContainsString('`name` TEXT NOT NULL', $sql);
    }

    public function testBlueprintCompileCreatePgsqlTypes(): void
    {
        $bp = new Blueprint('t', 'pgsql');
        $bp->bigint('amount');
        $bp->timestamp('ts');
        $bp->datetime('dt');
        $bp->json('payload');
        $bp->jsonb('data');
        $sql = implode("\n", $bp->compileCreate());
        $this->assertStringContainsString('BIGINT', $sql);
        $this->assertStringContainsString('TIMESTAMP', $sql);
        $this->assertStringContainsString('JSONB', $sql);
    }

    public function testBlueprintCompileCommandAsSqlReturnsNullForUnknownType(): void
    {
        // No public caller passes an unknown command type, so the defensive
        // null return is only reachable via reflection.
        $bp = new Blueprint('t', 'mysql');
        $ref = new \ReflectionClass($bp);
        $method = $ref->getMethod('compileCommandAsSql');
        $method->setAccessible(true);
        $this->assertNull($method->invoke($bp, ['type' => 'bogus'], true));
    }

    public function testBlueprintDropForeignByColumnSkippedOnSqlite(): void
    {
        $bp = new Blueprint('t');
        $bp->dropForeignByColumn('user_id');
        $sql = $bp->compileAlter();
        foreach ($sql as $part) {
            $this->assertStringNotContainsString('DROP FOREIGN KEY', $part);
        }
        $this->assertTrue(true);
    }

    public function testBlueprintCompileCreateWithForeignKey(): void
    {
        $bp = new Blueprint('posts');
        $bp->id();
        $bp->integer('user_id');
        $bp->foreign('user_id')->references('id')->on('users')->onDelete('CASCADE');
        $sql = implode("\n", $bp->compileCreate());
        $this->assertStringContainsString('FOREIGN KEY (`user_id`) REFERENCES `users` (`id`)', $sql);
        $this->assertStringContainsString('ON DELETE CASCADE', $sql);
    }

    public function testBlueprintCompileAlterForeignMysql(): void
    {
        $bp = new Blueprint('posts', 'mysql');
        $bp->integer('user_id');
        $bp->foreign('user_id')->references('id')->on('users')->onUpdate('CASCADE');
        $sql = $bp->compileAlter();
        // compileAlter emits one ADD COLUMN per column plus the FK command.
        $this->assertCount(2, $sql);
        $this->assertStringContainsString('ALTER TABLE `posts` ADD COLUMN `user_id`', $sql[0]);
        $this->assertStringContainsString('ALTER TABLE `posts` ADD FOREIGN KEY', $sql[1]);
        $this->assertStringContainsString('REFERENCES `users` (`id`)', $sql[1]);
        $this->assertStringContainsString('ON UPDATE CASCADE', $sql[1]);
    }

    public function testBlueprintCompileAlterForeignSkippedOnSqlite(): void
    {
        $bp = new Blueprint('posts');
        $bp->integer('user_id');
        $bp->foreign('user_id')->references('id')->on('users');
        // SQLite cannot ADD FOREIGN KEY: only the ADD COLUMN part is emitted.
        $sql = $bp->compileAlter();
        $this->assertCount(1, $sql);
        $this->assertStringContainsString('ADD COLUMN `user_id`', $sql[0]);
    }

    public function testBlueprintNotNullColumn(): void
    {
        $bp = new Blueprint('t');
        $bp->string('name')->nullable(false);
        $sql = implode("\n", $bp->compileCreate());
        $this->assertStringContainsString('`name` TEXT NOT NULL', $sql);
    }

    public function testBlueprintCompileAlterIgnoresUnknownCommand(): void
    {
        $bp = new Blueprint('t', 'mysql');
        $ref = new \ReflectionClass($bp);
        $prop = $ref->getProperty('commands');
        $prop->setAccessible(true);
        $prop->setValue($bp, [['type' => 'bogus']]);
        $this->assertSame([], $bp->compileAlter());
    }

    public function testBlueprintDropForeignByColumnEmptyThrows(): void
    {
        $bp = new Blueprint('t', 'mysql');
        $bp->dropForeignByColumn('');
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('Foreign-key column cannot be empty.');
        $bp->compileAlter();
    }

    public function testBlueprintDropForeignByColumnMysql(): void
    {
        $pdo = $this->requireMysql();
        $pdo->exec('DROP TABLE IF EXISTS covc_orders');
        $pdo->exec('DROP TABLE IF EXISTS covc_users');
        $pdo->exec('CREATE TABLE covc_users (id INT AUTO_INCREMENT PRIMARY KEY, name VARCHAR(100))');
        $pdo->exec('CREATE TABLE covc_orders (id INT AUTO_INCREMENT PRIMARY KEY, user_id INT, '
            . 'CONSTRAINT covc_orders_user_id_foreign FOREIGN KEY (user_id) REFERENCES covc_users(id))');

        $bp = new Blueprint('covc_orders', 'mysql');
        $bp->dropForeignByColumn('user_id');
        $sql = $bp->compileAlter();
        $this->assertCount(1, $sql);
        $this->assertStringContainsString('DROP FOREIGN KEY `covc_orders_user_id_foreign`', $sql[0]);

        $pdo->exec($sql[0]);
        $stmt = $pdo->prepare(
            'SELECT COUNT(*) FROM information_schema.KEY_COLUMN_USAGE '
            . 'WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = :table AND COLUMN_NAME = :column '
            . 'AND REFERENCED_TABLE_NAME IS NOT NULL'
        );
        $stmt->execute(['table' => 'covc_orders', 'column' => 'user_id']);
        $this->assertSame(0, (int) $stmt->fetchColumn());

        $pdo->exec('DROP TABLE covc_orders');
        $pdo->exec('DROP TABLE covc_users');
    }

    public function testBlueprintDropForeignByColumnMysqlNoFkThrows(): void
    {
        $pdo = $this->requireMysql();
        $pdo->exec('DROP TABLE IF EXISTS covc_plain');
        $pdo->exec('CREATE TABLE covc_plain (id INT AUTO_INCREMENT PRIMARY KEY, user_id INT)');

        $bp = new Blueprint('covc_plain', 'mysql');
        $bp->dropForeignByColumn('user_id');
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('No foreign key found for covc_plain.user_id.');
        try {
            $bp->compileAlter();
        } finally {
            $pdo->exec('DROP TABLE covc_plain');
        }
    }

    // ------------------------------------------------------------------
    // QueryBuilder::upsert — MySQL arm
    // ------------------------------------------------------------------

    public function testUpsertMysqlOnDuplicateKeyUpdate(): void
    {
        $pdo = $this->requireMysql();
        $pdo->exec('DROP TABLE IF EXISTS covc_upsert');
        $pdo->exec('CREATE TABLE covc_upsert (id INT AUTO_INCREMENT PRIMARY KEY, code VARCHAR(50) UNIQUE, val INT)');
        try {
            $qb = new QueryBuilder('covc_upsert');
            $qb->insert(['code' => 'A', 'val' => 1]);
            $qb->upsert(['code' => 'A', 'val' => 2], ['code', 'val']);
            $rows = $qb->select('val')->get();
            $this->assertCount(1, $rows);
            $this->assertSame(2, (int) $rows[0]['val']);
        } finally {
            $pdo->exec('DROP TABLE covc_upsert');
        }
    }

    // ------------------------------------------------------------------
    // ApiQueryFilter::apply()
    // ------------------------------------------------------------------

    public function testApplyEqAndGteFilters(): void
    {
        $parsed = ApiQueryFilter::parse(
            $this->request(['filter' => ['status' => 'active', 'price' => ['gte' => '40']]]),
            ApiFilterProduct::class,
            $this->config
        );
        $rows = ApiQueryFilter::apply(ApiFilterProduct::query(), $parsed)->orderBy('id')->get();
        $this->assertCount(2, $rows);
        $this->assertSame('Runner', $rows[0]->getAttribute('name'));
        $this->assertSame('Sneaker', $rows[1]->getAttribute('name'));
    }

    public function testApplyInAndNinFilters(): void
    {
        $parsed = ApiQueryFilter::parse(
            $this->request(['filter' => ['status' => ['in' => 'active,draft']]]),
            ApiFilterProduct::class,
            $this->config
        );
        $this->assertCount(3, ApiQueryFilter::apply(ApiFilterProduct::query(), $parsed)->get());

        $parsed = ApiQueryFilter::parse(
            $this->request(['filter' => ['status' => ['nin' => ['draft']]]]),
            ApiFilterProduct::class,
            $this->config
        );
        $rows = ApiQueryFilter::apply(ApiFilterProduct::query(), $parsed)->orderBy('id')->get();
        $this->assertCount(2, $rows);
        $this->assertSame('Runner', $rows[0]->getAttribute('name'));
    }

    public function testApplyComparisonOperators(): void
    {
        $cases = [
            [['price' => ['ne' => '50']], ['Cap', 'Sneaker'], 'ne'],
            [['price' => ['lt' => '50']], ['Cap'], 'lt'],
            [['price' => ['lte' => '50']], ['Runner', 'Cap'], 'lte'],
            [['price' => ['gt' => '50']], ['Sneaker'], 'gt'],
            [['name' => ['like' => 'nne']], ['Runner'], 'like'],
        ];
        foreach ($cases as [$filter, $expectedNames, $op]) {
            $parsed = ApiQueryFilter::parse(
                $this->request(['filter' => $filter]),
                ApiFilterProduct::class,
                $this->config
            );
            $rows = ApiQueryFilter::apply(ApiFilterProduct::query(), $parsed)->orderBy('id')->get();
            $names = array_map(fn(Model $m): string => (string) $m->getAttribute('name'), $rows);
            $this->assertSame($expectedNames, $names, "operator {$op}");
        }
    }

    public function testApplySortsIncludesFieldsAndPagination(): void
    {
        $parsed = ApiQueryFilter::parse(
            $this->request(['sort' => '-price', 'include' => 'category', 'fields' => 'id,name,price']),
            ApiFilterProduct::class,
            $this->config
        );
        $rows = ApiQueryFilter::apply(ApiFilterProduct::query(), $parsed)->get();
        $this->assertCount(3, $rows);
        $this->assertSame('Sneaker', $rows[0]->getAttribute('name'));
        $category = $rows[0]->getRelation('category');
        $this->assertInstanceOf(ApiFilterCategory::class, $category);
        $this->assertSame('Shoes', $category->getAttribute('name'));

        // apply() deliberately does not paginate: the caller applies the
        // parsed page/per_page via limit/offset.
        $parsed = ApiQueryFilter::parse(
            $this->request(['page' => '2', 'per_page' => '2']),
            ApiFilterProduct::class,
            $this->config
        );
        $rows = ApiQueryFilter::apply(ApiFilterProduct::query(), $parsed)
            ->orderBy('id')
            ->limit($parsed['per_page'])
            ->offset(($parsed['page'] - 1) * $parsed['per_page'])
            ->get();
        $this->assertCount(1, $rows);
        $this->assertSame('Sneaker', $rows[0]->getAttribute('name'));
    }

    // ------------------------------------------------------------------
    // ApiQueryFilter::parse() validation edges
    // ------------------------------------------------------------------

    public function testParseConfigWhitelistNonArrayThrows(): void
    {
        $bad = $this->config;
        $bad['filterable'] = 'status';
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage("config 'filterable' must be an array");
        ApiQueryFilter::parse($this->request([]), ApiFilterProduct::class, $bad);
    }

    public function testParseConfigPerPageInvalidThrows(): void
    {
        foreach ([0, 101, '15'] as $badPerPage) {
            $bad = $this->config;
            $bad['per_page'] = $badPerPage;
            try {
                ApiQueryFilter::parse($this->request([]), ApiFilterProduct::class, $bad);
                $this->fail('Expected InvalidArgumentException for per_page=' . var_export($badPerPage, true));
            } catch (InvalidArgumentException $e) {
                $this->assertStringContainsString('per_page', $e->getMessage());
            }
        }
        $this->assertTrue(true);
    }

    public function testParseInValuesInvalidThrows(): void
    {
        $cases = [
            ['filter' => ['status' => ['in' => 123]]],
            ['filter' => ['status' => ['in' => [['x']]]]],
            ['filter' => ['status' => ['in' => implode(',', range(1, 101))]]],
        ];
        foreach ($cases as $query) {
            try {
                ApiQueryFilter::parse($this->request($query), ApiFilterProduct::class, $this->config);
                $this->fail('Expected InvalidArgumentException for ' . json_encode($query));
            } catch (InvalidArgumentException) {
                $this->assertTrue(true);
            }
        }
    }

    public function testParseSortsNonStringThrows(): void
    {
        $this->expectException(InvalidArgumentException::class);
        ApiQueryFilter::parse($this->request(['sort' => 123]), ApiFilterProduct::class, $this->config);
    }

    public function testParseSortsSkipsEmptyParts(): void
    {
        $parsed = ApiQueryFilter::parse(
            $this->request(['sort' => 'name,,price']),
            ApiFilterProduct::class,
            $this->config
        );
        $this->assertSame([
            ['field' => 'name', 'direction' => 'asc'],
            ['field' => 'price', 'direction' => 'asc'],
        ], $parsed['sorts']);
    }

    public function testParseIncludesNonStringThrows(): void
    {
        $this->expectException(InvalidArgumentException::class);
        ApiQueryFilter::parse($this->request(['include' => 123]), ApiFilterProduct::class, $this->config);
    }

    public function testParseIncludesSkipsEmptyPartsAndDedupes(): void
    {
        $parsed = ApiQueryFilter::parse(
            $this->request(['include' => 'category,,category']),
            ApiFilterProduct::class,
            $this->config
        );
        $this->assertSame(['category'], $parsed['includes']);
    }

    public function testParseFieldsNonStringThrows(): void
    {
        $this->expectException(InvalidArgumentException::class);
        ApiQueryFilter::parse($this->request(['fields' => 123]), ApiFilterProduct::class, $this->config);
    }

    public function testParseFieldsSkipsEmptyParts(): void
    {
        $parsed = ApiQueryFilter::parse(
            $this->request(['fields' => 'id,,name']),
            ApiFilterProduct::class,
            $this->config
        );
        $this->assertSame(['id', 'name'], $parsed['fields']);
    }

    public function testParsePageIntRawAndZeroThrows(): void
    {
        $parsed = ApiQueryFilter::parse(
            $this->request(['page' => 2, 'per_page' => 5]),
            ApiFilterProduct::class,
            $this->config
        );
        $this->assertSame(2, $parsed['page']);
        $this->assertSame(5, $parsed['per_page']);

        $this->expectException(InvalidArgumentException::class);
        ApiQueryFilter::parse($this->request(['page' => 0]), ApiFilterProduct::class, $this->config);
    }

    // ------------------------------------------------------------------
    // EagerLoader
    // ------------------------------------------------------------------

    public function testEagerLoadHasOneEmptyLocalIds(): void
    {
        $ghost = ElUser::hydrate(['name' => 'Ghost']);
        (new EagerLoader(ElUser::class))->load($ghost, ['profile' => ['*']]);
        $this->assertNull($ghost->getRelation('profile'));
    }

    public function testEagerLoadHasOneCustomColumns(): void
    {
        $users = ElUser::query()->eagerLoad('profile', ['bio'])->orderBy('id')->get();
        $profile = $users[0]->getRelation('profile');
        $this->assertInstanceOf(ElProfile::class, $profile);
        $this->assertSame('ann bio', $profile->getAttribute('bio'));
        $this->assertNull($users[1]->getRelation('profile'));
    }

    public function testEagerLoadHasOneArrayParentId(): void
    {
        $good = ElUser::query()->where('id', 1)->get()[0];
        $ghost = ElUser::hydrate(['id' => ['x'], 'name' => 'Ghost']);
        (new EagerLoader(ElUser::class))->loadBatch([$good, $ghost], ['profile' => ['*']]);
        $this->assertInstanceOf(ElProfile::class, $good->getRelation('profile'));
        $this->assertNull($ghost->getRelation('profile'));
    }

    public function testEagerLoadHasOneRowForeignKeyArray(): void
    {
        // Covc2Profile's user_id accessor returns an array, so the row-side
        // foreign key is non-scalar and the profile cannot be matched.
        $user = Covc2User::query()->where('id', 1)->get()[0];
        (new EagerLoader(Covc2User::class))->load($user, ['profile' => ['*']]);
        $this->assertNull($user->getRelation('profile'));
    }

    public function testEagerLoadBelongsToManyEmptyLocalIds(): void
    {
        $ghost = ElUser::hydrate(['name' => 'Ghost']);
        (new EagerLoader(ElUser::class))->load($ghost, ['roles' => ['*']]);
        $this->assertNull($ghost->getRelation('roles'));
    }

    public function testEagerLoadBelongsToManyCustomColumns(): void
    {
        $users = ElUser::query()->eagerLoad('roles', ['name'])->orderBy('id')->get();
        /** @var array<int, array<string, mixed>> $roles */
        $roles = $users[0]->getRelation('roles');
        $this->assertCount(2, $roles);
        $this->assertSame('admin', $roles[0]['name']);
        $this->assertSame('editor', $roles[1]['name']);
    }

    public function testEagerLoadHasManyEmptyLocalIds(): void
    {
        $ghost = HMAuthor::hydrate(['name' => 'Ghost']);
        (new EagerLoader(HMAuthor::class))->load($ghost, ['books' => ['*']]);
        $this->assertNull($ghost->getRelation('books'));
    }

    public function testEagerLoadHasManyCustomColumns(): void
    {
        $authors = HMAuthor::query()->eagerLoad('books', ['title'])->orderBy('id')->get();
        /** @var array<int, HMBook> $books */
        $books = $authors[0]->getRelation('books');
        $this->assertCount(3, $books);
        $this->assertSame('B1', $books[0]->getAttribute('title'));
    }

    public function testEagerLoadHasManyArrayParentId(): void
    {
        $good = HMAuthor::query()->where('id', 1)->get()[0];
        $ghost = HMAuthor::hydrate(['id' => ['x'], 'name' => 'Ghost']);
        (new EagerLoader(HMAuthor::class))->loadBatch([$good, $ghost], ['books' => ['*']]);
        $this->assertCount(3, $good->getRelation('books'));
        $this->assertSame([], $ghost->getRelation('books'));
    }

    public function testEagerLoadHasManyRowForeignKeyArray(): void
    {
        $user = Covc2User::query()->where('id', 1)->get()[0];
        (new EagerLoader(Covc2User::class))->load($user, ['books' => ['*']]);
        $this->assertSame([], $user->getRelation('books'));
    }

    public function testEagerLoadMorphManyEmptyLocalIds(): void
    {
        $ghost = ElUser::hydrate(['name' => 'Ghost']);
        (new EagerLoader(ElUser::class))->load($ghost, ['comments' => ['*']]);
        $this->assertNull($ghost->getRelation('comments'));
    }

    public function testEagerLoadMorphManyCustomColumns(): void
    {
        $users = ElUser::query()->eagerLoad('comments', ['body'])->orderBy('id')->get();
        /** @var array<int, ElComment> $comments */
        $comments = $users[1]->getRelation('comments');
        $this->assertCount(1, $comments);
        $this->assertSame('hi', $comments[0]->getAttribute('body'));
    }

    public function testEagerLoadMorphManyRowIdArray(): void
    {
        $user = Covc2User::query()->where('id', 1)->get()[0];
        (new EagerLoader(Covc2User::class))->load($user, ['comments' => ['*']]);
        $this->assertSame([], $user->getRelation('comments'));
    }

    public function testEagerLoadMorphToEmpty(): void
    {
        $ghost = ElComment::hydrate(['body' => 'Ghost']);
        (new EagerLoader(ElComment::class))->load($ghost, ['commentable' => ['*']]);
        $this->assertNull($ghost->getRelation('commentable'));
    }

    public function testEagerLoadMorphToUnknownClass(): void
    {
        Database::connection()->exec(
            "INSERT INTO comments (id, commentable_type, commentable_id, body) VALUES (3, 'App\\Nope', 1, 'x'), (4, 'Siro\\Core\\Tests\\Unit\\ElUser', 1, 'y')"
        );
        $comments = ElComment::query()->eagerLoad('commentable')->orderBy('id')->get();
        $this->assertInstanceOf(ElPost::class, $comments[0]->getRelation('commentable'));
        // Unknown morph type must not inherit another type's owner with the
        // same id (loadMorphTo used to key resolved owners by id alone).
        $this->assertNull($comments[2]->getRelation('commentable'));
        // Same id under a different type resolves to that type's owner.
        $this->assertInstanceOf(ElUser::class, $comments[3]->getRelation('commentable'));
        $this->assertSame(1, $comments[3]->getRelation('commentable')->getAttribute('id'));
    }

    public function testEagerLoadMorphToCustomColumns(): void
    {
        $comments = ElComment::query()->eagerLoad('commentable', ['id'])->orderBy('id')->get();
        $this->assertInstanceOf(ElPost::class, $comments[0]->getRelation('commentable'));
        $this->assertSame(1, $comments[0]->getRelation('commentable')->getAttribute('id'));
        $this->assertInstanceOf(ElUser::class, $comments[1]->getRelation('commentable'));
    }

    public function testEagerLoadBelongsToEmpty(): void
    {
        $ghost = ElPost::hydrate(['title' => 'Ghost']);
        (new EagerLoader(ElPost::class))->load($ghost, ['owner' => ['*']]);
        $this->assertNull($ghost->getRelation('owner'));
    }

    public function testEagerLoadBelongsToCustomColumns(): void
    {
        $posts = ElPost::query()->eagerLoad('owner', ['name'])->orderBy('id')->get();
        $owner = $posts[0]->getRelation('owner');
        $this->assertInstanceOf(ElUser::class, $owner);
        $this->assertSame('Ann', $owner->getAttribute('name'));
    }

    public function testEagerLoadBelongsToArrayForeignKey(): void
    {
        $good = ElPost::query()->where('id', 1)->get()[0];
        $ghost = ElPost::hydrate(['id' => 99, 'user_id' => ['x'], 'title' => 'Ghost']);
        (new EagerLoader(ElPost::class))->loadBatch([$good, $ghost], ['owner' => ['*']]);
        $this->assertInstanceOf(ElUser::class, $good->getRelation('owner'));
        $this->assertNull($ghost->getRelation('owner'));
    }

    public function testEagerLoadBelongsToRowOwnerKeyArray(): void
    {
        $post = Covc2Post::query()->where('id', 1)->get()[0];
        (new EagerLoader(Covc2Post::class))->load($post, ['owner' => ['*']]);
        $this->assertNull($post->getRelation('owner'));
    }
}
