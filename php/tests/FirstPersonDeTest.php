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
