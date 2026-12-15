<?php
declare(strict_types=1);

namespace Tds\Ext\BlogCms\Tests;

use PHPUnit\Framework\TestCase;
use Tds\Ext\BlogCms\Domain\BlogRepository;
use Tds\Ext\BlogCms\Domain\PostAnswer;

/** The answer blocks of an article: short answer, fitting service, FAQ (2026-12-15). */
final class PostAnswerTest extends TestCase
{
    public function testEmptyFieldsAreStoredAsNothing(): void
    {
        self::assertSame(
            ['short_answer' => null, 'related_product' => null, 'faq' => []],
            PostAnswer::fromInput(['short_answer' => '  ', 'related_product' => '', 'faq' => [['question' => ' ', 'answer' => '']]]),
        );
        self::assertNull(PostAnswer::encodeFaq([]));
    }

    public function testAShortAnswerOverFourHundredCharactersIsRefused(): void
    {
        self::assertSame(str_repeat('ä', 400), PostAnswer::fromInput(['short_answer' => str_repeat('ä', 400)])['short_answer']);
        $this->expectException(\InvalidArgumentException::class);
        PostAnswer::fromInput(['short_answer' => str_repeat('a', 401)]);
    }

    public function testTheServiceIsASlugAndNothingElse(): void
    {
        self::assertSame('website-check', PostAnswer::fromInput(['related_product' => 'website-check'])['related_product']);
        $this->expectException(\InvalidArgumentException::class);
        PostAnswer::fromInput(['related_product' => 'https://shop.example/x']);
    }

    public function testTheFaqTakesAtMostSixCompletePairs(): void
    {
        $pair = ['question' => 'Frage?', 'answer' => 'Antwort.'];
        self::assertCount(6, PostAnswer::fromInput(['faq' => array_fill(0, 6, $pair)])['faq']);
        $this->expectException(\InvalidArgumentException::class);
        PostAnswer::fromInput(['faq' => array_fill(0, 7, $pair)]);
    }

    public function testAQuestionWithoutAnAnswerIsRefused(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        PostAnswer::fromInput(['faq' => [['question' => 'Frage?', 'answer' => '']]]);
    }

    public function testTheStoredFaqRoundTripsAndUnreadableValuesReadAsNone(): void
    {
        $faq = [['question' => 'Wie lange dauert es?', 'answer' => 'Zwei Wochen.']];
        self::assertSame($faq, PostAnswer::decodeFaq(PostAnswer::encodeFaq($faq)));
        self::assertSame([], PostAnswer::decodeFaq('{kaputt'));
        self::assertSame([], PostAnswer::decodeFaq(null));
        self::assertSame([], PostAnswer::decodeFaq('[{"question":1}]'));
    }

    public function testSaveAndReadsCarryTheAnswerColumns(): void
    {
        $pdo = new RecordingBlogPdo();
        $repo = new BlogRepository($pdo);
        $repo->upsertPost(1, 'artikel', 'de', [
            'category' => 'allgemein', 'title' => 'T', 'excerpt' => '', 'body' => 'B', 'cover_hint' => null,
            'draft' => true, 'published_at' => null,
            'short_answer' => 'Kurz.', 'related_product' => 'website-check', 'faq' => [],
        ]);
        $post = $repo->getPost(1, 'artikel', 'de');
        $repo->publicPost(1, 'artikel', 'de');

        foreach ([$pdo->queries[0], $pdo->queries[2], $pdo->queries[3]] as $sql) {
            self::assertStringContainsString('short_answer', $sql);
            self::assertStringContainsString('related_product', $sql);
            self::assertStringContainsString('faq', $sql);
        }
        self::assertSame([], $post['faq'] ?? null);
    }
}
