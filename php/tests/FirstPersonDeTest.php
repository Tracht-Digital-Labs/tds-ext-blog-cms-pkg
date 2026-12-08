<?php
declare(strict_types=1);

namespace Tds\Ext\BlogCms\Tests;

use PHPUnit\Framework\TestCase;

/**
 * `BlogCmsFirstPersonDe` (2026-12-08): no German article sentence opens with
 * "Ich". A pair whose old sentence no seed or rewrite wrote replaces nothing,
 * with no error anywhere, so each one is held to the migrations' text.
 */
final class FirstPersonDeTest extends TestCase
{
    private const MIGRATIONS = __DIR__ . '/../db/migrations';

    public static function setUpBeforeClass(): void
    {
        require_once __DIR__ . '/stubs/PhinxAbstractMigration.php';
        require_once self::MIGRATIONS . '/20260728000032_blog_cms_first_person_de.php';
        require_once self::MIGRATIONS . '/20260728000033_blog_cms_first_person_de_retry.php';
    }

    public function test_the_retry_rewrites_every_body_holding_a_sentence_and_nothing_else(): void
    {
        $pdo = new \PDO('sqlite::memory:');
        $pdo->exec('CREATE TABLE blog_post (id INTEGER PRIMARY KEY, lang TEXT, body TEXT, updated_at TEXT)');
        $old = array_key_first(\BlogCmsFirstPersonDe::PAIRS);
        $insert = $pdo->prepare('INSERT INTO blog_post (id, lang, body, updated_at) VALUES (?, ?, ?, ?)');
        $insert->execute([1, 'de', "Schnelles WLAN?\n\n{$old} Danach entscheiden Sie.", '2026-01-01 00:00:00']);
        $insert->execute([2, 'de', 'Ich bleibe, weil kein Paar passt.', '2026-01-01 00:00:00']);
        $insert->execute([3, 'en', 'No German here.', '2026-01-01 00:00:00']);

        self::assertSame(1, \BlogCmsFirstPersonDeRetry::rewrite($pdo));

        $rows = $pdo->query('SELECT id, body, updated_at FROM blog_post ORDER BY id')->fetchAll(\PDO::FETCH_ASSOC);
        self::assertStringContainsString(\BlogCmsFirstPersonDe::PAIRS[$old], $rows[0]['body']);
        self::assertStringNotContainsString($old, $rows[0]['body']);
        self::assertNotSame('2026-01-01 00:00:00', $rows[0]['updated_at'], 'updated_at shows the run');
        self::assertSame('2026-01-01 00:00:00', $rows[1]['updated_at']);
        self::assertSame('2026-01-01 00:00:00', $rows[2]['updated_at']);
        self::assertSame(0, \BlogCmsFirstPersonDeRetry::rewrite($pdo), 'a second run changes nothing');
    }

    public function test_every_old_sentence_was_written_by_an_earlier_migration(): void
    {
        $earlier = '';
        foreach (glob(self::MIGRATIONS . '/*.php') ?: [] as $path) {
            if (!str_contains($path, 'first_person_de')) {
                $earlier .= file_get_contents($path);
            }
        }
        foreach (array_keys(\BlogCmsFirstPersonDe::PAIRS) as $old) {
            self::assertStringStartsWith('Ich ', $old);
            self::assertStringContainsString($old, $earlier, "Not seeded: {$old}");
        }
    }

    public function test_no_rewrite_opens_with_ich(): void
    {
        foreach (\BlogCmsFirstPersonDe::PAIRS as $new) {
            self::assertDoesNotMatchRegularExpression('/(?:^|[.!?:]\s+)Ich\b/u', $new, $new);
        }
    }
}
