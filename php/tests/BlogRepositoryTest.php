<?php
declare(strict_types=1);

namespace Tds\Ext\BlogCms\Tests;

use PDO;
use PDOStatement;
use PHPUnit\Framework\TestCase;
use Tds\Ext\BlogCms\Domain\BlogRepository;

/** A PDO double that records the SELECTs without requiring a test database. */
final class RecordingBlogPdo extends PDO
{
    /** @var string[] */
    public array $queries = [];

    public function __construct()
    {
    }

    public function query(string $query, ?int $fetchMode = null, mixed ...$fetchModeArgs): PDOStatement|false
    {
        $this->queries[] = $query;
        return new RecordingBlogStatement();
    }

    public function prepare(string $query, array $options = []): PDOStatement|false
    {
        $this->queries[] = $query;
        return new RecordingBlogStatement();
    }
}

/** Returns the row shape the real blog table contains after migration 000008. */
final class RecordingBlogStatement extends PDOStatement
{
    /** @var array<string,mixed> */
    private array $row = [
        'id' => 1,
        'blog_key' => 'haupt',
        'name' => 'Hauptblog',
        'rebuild_repo' => null,
        'rebuild_workflow' => null,
        'cache_url' => 'https://blog.example',
        'updated_at' => '2026-08-25 00:00:00',
        // blog_post columns the scheduled run reads (migration 000034).
        'blog_id' => 1,
        'slug' => 'geplanter-beitrag',
        'lang' => 'de',
    ];

    public function execute(?array $params = null): bool
    {
        return true;
    }

    public function fetch(
        int $mode = PDO::FETCH_DEFAULT,
        int $cursorOrientation = PDO::FETCH_ORI_NEXT,
        int $cursorOffset = 0,
    ): mixed {
        return $this->row;
    }

    public function fetchAll(int $mode = PDO::FETCH_DEFAULT, mixed ...$args): array
    {
        return [$this->row];
    }
}

final class BlogRepositoryTest extends TestCase
{
    public function testRegistryReadsThePageCacheOrigin(): void
    {
        $pdo = new RecordingBlogPdo();
        $blogs = (new BlogRepository($pdo))->blogs();

        self::assertSame('https://blog.example', $blogs[0]['cache_url']);
        self::assertStringContainsString('cache_url', $pdo->queries[0]);
    }

    public function testFindBlogReadsTheOriginUsedBySaveAndManualRebuild(): void
    {
        $pdo = new RecordingBlogPdo();
        $blog = (new BlogRepository($pdo))->findBlog('haupt');

        self::assertSame('https://blog.example', $blog['cache_url'] ?? null);
        self::assertStringContainsString('cache_url', $pdo->queries[0]);
    }

    public function testPublicListSendsTheBodyLengthButNotTheBody(): void
    {
        $pdo = new RecordingBlogPdo();
        (new \Tds\Ext\BlogCms\Domain\BlogRepository($pdo))->publicPosts(1, 'de', 10, null);
        $sql = implode("
", $pdo->queries);
        self::assertStringContainsString('LENGTH(p.body) AS body_length', $sql);
        self::assertStringContainsString('p.updated_at', $sql);
        self::assertDoesNotMatchRegularExpression('/p\.body\s*,/', $sql);
    }

    public function testPublicReadsHideAPostScheduledForLater(): void
    {
        $pdo = new RecordingBlogPdo();
        $repo = new BlogRepository($pdo);
        $repo->publicPosts(1, 'de', 10, null);
        $repo->publicPost(1, 'geplanter-beitrag', 'de');

        self::assertCount(2, $pdo->queries);
        foreach ($pdo->queries as $sql) {
            self::assertStringContainsString('p.published_at <= :now', $sql);
        }
    }

    public function testASaveStampsTheAnnouncementOnlyWhenThePostIsAlreadyDue(): void
    {
        $pdo = new RecordingBlogPdo();
        (new BlogRepository($pdo))->upsertPost(1, 'geplanter-beitrag', 'de', [
            'category' => 'allgemein', 'title' => 'T', 'excerpt' => '', 'body' => 'B', 'cover_hint' => null,
            'draft' => false, 'published_at' => '2030-01-01 09:00:00',
        ]);

        $stamp = $pdo->queries[1] ?? '';
        self::assertStringContainsString('SET live_announced_at = CASE', $stamp);
        self::assertStringContainsString('published_at <= :now', $stamp);
        // Not due (draft, or scheduled later): cleared, so the scheduled run announces it.
        self::assertStringContainsString('ELSE NULL END', $stamp);
    }

    public function testDuePostsAreThePublishedOnesNeverAnnounced(): void
    {
        $pdo = new RecordingBlogPdo();
        $due = (new BlogRepository($pdo))->duePosts();

        self::assertSame([['blog_id' => 1, 'slug' => 'geplanter-beitrag', 'lang' => 'de']], $due);
        self::assertStringContainsString('live_announced_at IS NULL', $pdo->queries[0]);
        self::assertStringContainsString('published_at <= :now', $pdo->queries[0]);
        self::assertStringContainsString('draft = 0', $pdo->queries[0]);
    }

    public function testMarkAnnouncedNeverOverwritesAnEarlierStamp(): void
    {
        $pdo = new RecordingBlogPdo();
        (new BlogRepository($pdo))->markAnnounced(1, 'geplanter-beitrag', 'de');

        self::assertStringContainsString('AND live_announced_at IS NULL', $pdo->queries[0]);
    }

    public function testReadingMinutesRoundsAndNeverDropsBelowOne(): void
    {
        self::assertSame(1, \Tds\Ext\BlogCms\BlogCmsModule::readingMinutes(0));
        self::assertSame(1, \Tds\Ext\BlogCms\BlogCmsModule::readingMinutes(1500));
        self::assertSame(8, \Tds\Ext\BlogCms\BlogCmsModule::readingMinutes(6 * 220 * 8));
    }
}
