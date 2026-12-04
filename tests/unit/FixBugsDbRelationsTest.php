<?php

declare(strict_types=1);

namespace Siro\Core\Tests\Unit;

use PDO;
use PHPUnit\Framework\TestCase;
use Siro\Core\Database;
use Siro\Core\DB\Blueprint;
use Siro\Core\DB\JoinClause;
use Siro\Core\DB\QueryBuilder;
use Siro\Core\DB\SqlCompiler;
use Siro\Core\Env;
use Siro\Core\Schema;

/**
 * Lane 1 (DB/relations) bug-fix round — failing tests first.
 *
 * BUG-1: withCount() silently drops counts (ModelQueryBuilder writes via
 *   Model::setAttribute(), which discards non-fillable keys).
 * BUG-2: JoinClause::where() emits broken SQL (literal `?` placeholders
 *   with bindings that are never substituted).
 * BUG-3: Blueprint::foreignId() compiles to a type incompatible with
 *   id() (VARCHAR(36)/TEXT), so a foreign key against id() fails on
 *   MySQL with error 3780.
 * BUG-4: QueryBuilder::upsert($data, $update) uses $update as BOTH the
 *   ON CONFLICT target and the SET columns, so a value-changing upsert
 *   on SQLite is impossible unless all updated columns are jointly unique.
 */
final class FixBugsDbRelationsTest extends TestCase
{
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
        $pdo->exec('CREATE TABLE mq_owners (id INTEGER PRIMARY KEY AUTOINCREMENT, name TEXT,'
            . ' created_at TEXT, updated_at TEXT, deleted_at TEXT)');
        $pdo->exec('CREATE TABLE mq_pets (id INTEGER PRIMARY KEY AUTOINCREMENT, owner_id INTEGER, name TEXT,'
            . ' created_at TEXT, updated_at TEXT, deleted_at TEXT)');
        $pdo->exec("INSERT INTO mq_owners (id, name) VALUES (1, 'Alice'), (2, 'Bob'), (3, 'Carol')");
        $pdo->exec("INSERT INTO mq_pets (id, owner_id, name) VALUES (1, 1, 'Rex'), (2, 1, 'Milo'), (3, 2, 'Buddy')");
        $pdo->exec('CREATE TABLE fb_users (id INTEGER PRIMARY KEY, name TEXT)');
        $pdo->exec('CREATE TABLE fb_posts (id INTEGER PRIMARY KEY, user_id INTEGER, title TEXT, status TEXT)');
        $pdo->exec("INSERT INTO fb_users (id, name) VALUES (1, 'Ann'), (2, 'Bob')");
        $pdo->exec("INSERT INTO fb_posts (id, user_id, title, status) VALUES (1, 1, 'Hello', 'active'),"
            . " (2, 1, 'Draft', 'draft'), (3, 2, 'Bob post', 'active')");
        $pdo->exec('CREATE TABLE fb_comments (id INTEGER PRIMARY KEY, post_id INTEGER, body TEXT, status TEXT)');
        $pdo->exec("INSERT INTO fb_comments (id, post_id, body, status) VALUES (1, 1, 'nice', 'active'),"
            . " (2, 1, 'spam', 'spam'), (3, 3, 'hi', 'active')");
        $pdo->exec('CREATE TABLE fb_upsert (id INTEGER PRIMARY KEY, code TEXT UNIQUE, val TEXT)');
    }

    protected function tearDown(): void
    {
        Database::purgeAll();
        Schema::resetPdo();
        parent::tearDown();
    }

    /** @return PDO|null MySQL PDO on localhost/fixbugs_lane1, or null when unavailable. */
    private function mysqlPdo(): ?PDO
    {
        try {
            $admin = new PDO(
                'mysql:host=localhost',
                'root',
                '',
                [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]
            );
            $admin->exec('CREATE DATABASE IF NOT EXISTS fixbugs_lane1');
            return new PDO(
                'mysql:host=localhost;dbname=fixbugs_lane1',
                'root',
                '',
                [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]
            );
        } catch (\Throwable) {
            return null;
        }
    }

    private function requireMysql(): PDO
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
            'database' => 'fixbugs_lane1',
        ]);
        return Database::connection();
    }

    // ── BUG-1: withCount() ──────────────────────────────────────────

    public function testWithCountReturnsCountValues(): void
    {
        // MQOwner::$fillable is ['name'] only — pets_count must still land.
        $owners = MQOwner::query()->withCount('pets')->orderBy('id')->get();
        $this->assertCount(3, $owners);
        $this->assertSame(2, $owners[0]->getAttribute('pets_count'));
        $this->assertSame(1, $owners[1]->getAttribute('pets_count'));
        $this->assertSame(0, $owners[2]->getAttribute('pets_count'));
    }

    public function testWithCountAliasReturnsCountValues(): void
    {
        $owners = MQOwner::query()->withCount('pets as pet_count')->orderBy('id')->get();
        $this->assertSame(2, $owners[0]->getAttribute('pet_count'));
        $this->assertSame(0, $owners[2]->getAttribute('pet_count'));
    }

    public function testWithCountCallbackReturnsCountValues(): void
    {
        $owners = MQOwner::query()->withCount('pets', static function ($q): void {
            $q->where('name', '!=', 'Buddy');
        })->orderBy('id')->get();
        $this->assertSame(2, $owners[0]->getAttribute('pets_count'));
        $this->assertSame(0, $owners[1]->getAttribute('pets_count'));
    }

    public function testWithCountModelCanStillBeSaved(): void
    {
        $owners = MQOwner::query()->withCount('pets')->orderBy('id')->get();
        $alice = $owners[0];
        $alice->name = 'Alicia';
        // Must not try to UPDATE a `pets_count` column (no such column).
        $this->assertTrue($alice->save());
        $fresh = MQOwner::find(1);
        $this->assertSame('Alicia', $fresh->name);
        $this->assertSame(2, $alice->getAttribute('pets_count'));
    }

    // ── BUG-2: JoinClause::where() ──────────────────────────────────

    public function testJoinWhereFiltersRows(): void
    {
        $rows = (new QueryBuilder('fb_users'))
            ->leftJoin('fb_posts', static function (JoinClause $j): void {
                $j->on('fb_users.id', '=', 'fb_posts.user_id')
                    ->where('fb_posts.status', '=', 'active');
            })
            ->select('fb_users.name', 'fb_posts.title')
            ->orderBy('fb_users.id')
            ->orderBy('fb_posts.id')
            ->get();
        // Ann has 1 active post (the draft must NOT join); Bob has 1.
        $this->assertCount(2, $rows);
        $this->assertSame('Hello', $rows[0]['title']);
        $this->assertSame('Bob post', $rows[1]['title']);
    }

    public function testJoinWhereCompiledSqlHasNamedBinding(): void
    {
        $qb = (new QueryBuilder('fb_users'))
            ->leftJoin('fb_posts', static function (JoinClause $j): void {
                $j->on('fb_users.id', '=', 'fb_posts.user_id')
                    ->where('fb_posts.status', '=', 'active');
            });
        [$sql, $bindings] = $qb->toCompiled();
        $this->assertStringNotContainsString('? = ?', $sql);
        $this->assertStringContainsString('`fb_posts`.`status` = :join_0', $sql);
        $this->assertSame(['join_0' => 'active'], $bindings);
    }

    public function testTwoJoinsWithWhereHaveDistinctBindings(): void
    {
        $rows = (new QueryBuilder('fb_users'))
            ->leftJoin('fb_posts', static function (JoinClause $j): void {
                $j->on('fb_users.id', '=', 'fb_posts.user_id')
                    ->where('fb_posts.status', '=', 'active');
            })
            ->leftJoin('fb_comments', static function (JoinClause $j): void {
                $j->on('fb_posts.id', '=', 'fb_comments.post_id')
                    ->where('fb_comments.status', '=', 'active');
            })
            ->select('fb_users.name', 'fb_posts.title', 'fb_comments.body')
            ->orderBy('fb_users.id')
            ->get();
        $this->assertCount(2, $rows);
        $this->assertSame('nice', $rows[0]['body']);
        $this->assertSame('hi', $rows[1]['body']);

        [$sql, $bindings] = (new QueryBuilder('fb_users'))
            ->leftJoin('fb_posts', static function (JoinClause $j): void {
                $j->on('fb_users.id', '=', 'fb_posts.user_id')
                    ->where('fb_posts.status', '=', 'active');
            })
            ->leftJoin('fb_comments', static function (JoinClause $j): void {
                $j->on('fb_posts.id', '=', 'fb_comments.post_id')
                    ->where('fb_comments.status', '=', 'active');
            })
            ->toCompiled();
        $this->assertSame(['join_0' => 'active', 'join_1' => 'active'], $bindings);
        $this->assertStringContainsString(':join_0', $sql);
        $this->assertStringContainsString(':join_1', $sql);
    }

    public function testJoinOrWhereFiltersRows(): void
    {
        $rows = (new QueryBuilder('fb_users'))
            ->leftJoin('fb_posts', static function (JoinClause $j): void {
                $j->on('fb_users.id', '=', 'fb_posts.user_id')
                    ->where('fb_posts.status', '=', 'active')
                    ->orWhere('fb_posts.title', '=', 'Draft');
            })
            ->select('fb_users.name', 'fb_posts.title')
            ->orderBy('fb_users.id')
            ->orderBy('fb_posts.id')
            ->get();
        // Ann: Hello (active) + Draft (orWhere); Bob: Bob post (active)
        // + Draft — standard SQL precedence: AND binds tighter than OR,
        // so the OR arm matches the Draft row for every user.
        $this->assertCount(4, $rows);
        $this->assertSame('Hello', $rows[0]['title']);
        $this->assertSame('Draft', $rows[1]['title']);
        $this->assertSame('Draft', $rows[2]['title']);
        $this->assertSame('Bob post', $rows[3]['title']);
    }

    public function testJoinWhereCombinedWithOuterWhere(): void
    {
        // Join bindings and outer WHERE bindings must both bind, in SQL order.
        $rows = (new QueryBuilder('fb_users'))
            ->leftJoin('fb_posts', static function (JoinClause $j): void {
                $j->on('fb_users.id', '=', 'fb_posts.user_id')
                    ->where('fb_posts.status', '=', 'active');
            })
            ->where('fb_users.name', '=', 'Ann')
            ->select('fb_users.name', 'fb_posts.title')
            ->get();
        $this->assertCount(1, $rows);
        $this->assertSame('Hello', $rows[0]['title']);
    }

    public function testJoinClauseCompileWithBindings(): void
    {
        $join = new JoinClause('left', 'fb_posts', new SqlCompiler());
        $join->on('fb_users.id', '=', 'fb_posts.user_id')
            ->where('fb_posts.status', '=', 'active');
        [$sql, $bindings, $next] = $join->compileWithBindings(0);
        $this->assertSame('`fb_users`.`id` = `fb_posts`.`user_id` AND `fb_posts`.`status` = :join_0', $sql);
        $this->assertSame(['join_0' => 'active'], $bindings);
        $this->assertSame(1, $next);
    }

    // ── BUG-3: Blueprint::foreignId() ───────────────────────────────

    public function testForeignIdCompilesToBigintUnsignedOnMysql(): void
    {
        $bp = new Blueprint('t', 'mysql');
        $bp->foreignId('user_id');
        $sql = implode("\n", $bp->compileCreate());
        $this->assertStringContainsString('`user_id` BIGINT UNSIGNED NOT NULL', $sql);
    }

    public function testForeignIdCompilesToBigintOnPgsql(): void
    {
        $bp = new Blueprint('t', 'pgsql');
        $bp->foreignId('user_id');
        $sql = implode("\n", $bp->compileCreate());
        $this->assertStringContainsString('"user_id" BIGINT NOT NULL', $sql);
    }

    public function testForeignIdCompilesToIntegerOnSqlite(): void
    {
        $bp = new Blueprint('t', 'sqlite');
        $bp->foreignId('user_id');
        $sql = implode("\n", $bp->compileCreate());
        $this->assertStringContainsString('`user_id` INTEGER NOT NULL', $sql);
    }

    public function testForeignIdForeignKeyWorksOnMysql(): void
    {
        $pdo = $this->requireMysql();
        Schema::connect($pdo);
        $pdo->exec('DROP TABLE IF EXISTS fb_child');
        $pdo->exec('DROP TABLE IF EXISTS fb_parent');
        try {
            Schema::create('fb_parent', static function (Blueprint $t): void {
                $t->id();
            });
            Schema::create('fb_child', static function (Blueprint $t): void {
                $t->id();
                $t->foreignId('parent_id');
                $t->foreign('parent_id')->references('id')->on('fb_parent');
            });
            $this->assertTrue(Schema::hasForeignKey('fb_child', 'parent_id'));
            $pdo->exec('INSERT INTO fb_parent (id) VALUES (1)');
            $pdo->exec('INSERT INTO fb_child (id, parent_id) VALUES (1, 1)');
            $this->assertSame('1', (string) $pdo->query('SELECT COUNT(*) FROM fb_child')->fetchColumn());
            // FK is actually enforced: an orphan must fail.
            $failed = false;
            try {
                $pdo->exec('INSERT INTO fb_child (id, parent_id) VALUES (2, 999)');
            } catch (\PDOException) {
                $failed = true;
            }
            $this->assertTrue($failed, 'FK against parent_id was not enforced.');
        } finally {
            $pdo->exec('DROP TABLE IF EXISTS fb_child');
            $pdo->exec('DROP TABLE IF EXISTS fb_parent');
        }
    }

    // ── BUG-4: upsert() conflict target vs update columns ───────────

    public function testUpsertWithSeparateConflictTargetUpdatesValueOnSqlite(): void
    {
        $qb = new QueryBuilder('fb_upsert');
        $this->assertSame(1, $qb->upsert(['code' => 'A', 'val' => 'x'], ['val'], ['code']));
        $rows = Database::select('SELECT val FROM fb_upsert WHERE code = \'A\'');
        $this->assertSame('x', $rows[0]['val']);
        // Value-changing upsert: same conflict key, new value.
        $this->assertSame(1, $qb->upsert(['code' => 'A', 'val' => 'y'], ['val'], ['code']));
        $rows = Database::select('SELECT val FROM fb_upsert WHERE code = \'A\'');
        $this->assertSame('y', $rows[0]['val']);
        $this->assertSame(1, Database::select('SELECT COUNT(*) c FROM fb_upsert')[0]['c']);
    }

    public function testUpsertTwoArgCallKeepsOldSemantics(): void
    {
        // No 3rd argument: $update doubles as the conflict target (BC).
        $qb = new QueryBuilder('fb_upsert');
        $this->assertSame(1, $qb->upsert(['code' => 'B', 'val' => 'x'], ['code']));
        $this->assertSame(1, $qb->upsert(['code' => 'B', 'val' => 'x'], ['code']));
        $this->assertSame(1, Database::select('SELECT COUNT(*) c FROM fb_upsert WHERE code = \'B\'')[0]['c']);
    }

    public function testUpsertWithSeparateConflictTargetOnMysql(): void
    {
        $pdo = $this->requireMysql();
        $pdo->exec('DROP TABLE IF EXISTS fb_upsert_m');
        $pdo->exec('CREATE TABLE fb_upsert_m (id INT AUTO_INCREMENT PRIMARY KEY,'
            . ' code VARCHAR(50) UNIQUE, val VARCHAR(50))');
        try {
            $qb = new QueryBuilder('fb_upsert_m');
            $this->assertSame(1, $qb->upsert(['code' => 'A', 'val' => 'x'], ['val'], ['code']));
            $this->assertSame(2, $qb->upsert(['code' => 'A', 'val' => 'y'], ['val'], ['code']));
            $rows = $qb->select('val')->get();
            $this->assertCount(1, $rows);
            $this->assertSame('y', $rows[0]['val']);
        } finally {
            $pdo->exec('DROP TABLE IF EXISTS fb_upsert_m');
        }
    }
}
