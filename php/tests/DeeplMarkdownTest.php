<?php
declare(strict_types=1);

namespace Tds\Ext\BlogCms\Tests;

use PHPUnit\Framework\TestCase;
use Tds\Ext\BlogCms\Service\DeeplTranslator;

/** What DeepL may change in an article, and what must come back unchanged. */
final class DeeplMarkdownTest extends TestCase
{
    private const ARTICLE = <<<'MD'
        ## Preise & Umfang

        ![Eine Werkstatt](https://api.test/content/blog-media/0123456789abcdef01234567?size=1200x800)

        Mehr im [Shop](https://shop.test/go/hosting) mit `npm run`.

        {{produkt:website-check}}
        MD;

    public function testAddressesCodeAndShortcodesAreShielded(): void
    {
        $xml = (string) DeeplTranslator::toXml(self::ARTICLE);
        foreach (['](https://api.test/content/blog-media/0123456789abcdef01234567?size=1200x800)', '](https://shop.test/go/hosting)', '`npm run`', '{{produkt:website-check}}'] as $shielded) {
            self::assertStringContainsString('<x>' . $shielded . '</x>', $xml);
        }
    }

    public function testDescriptionsAndLinkTextsAreTranslated(): void
    {
        $translated = strtr((string) DeeplTranslator::toXml(self::ARTICLE), ['Eine Werkstatt' => 'A workshop', '[Shop' => '[store']);
        $markdown = (string) DeeplTranslator::fromXml($translated);
        self::assertStringContainsString('![A workshop](https://api.test/content/blog-media/', $markdown);
        self::assertStringContainsString('[store](https://shop.test/go/hosting)', $markdown);
    }

    public function testTheRoundTripChangesNothing(): void
    {
        self::assertSame(self::ARTICLE, DeeplTranslator::fromXml((string) DeeplTranslator::toXml(self::ARTICLE)));
    }
}
