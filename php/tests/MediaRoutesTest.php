<?php
declare(strict_types=1);

namespace Tds\Ext\BlogCms\Tests;

use PHPUnit\Framework\TestCase;
use Tds\Ext\BlogCms\BlogCmsModule;
use Tds\Ext\BlogCms\Support\MediaFile;

/** What counts as an article image, and who may load it. */
final class MediaRoutesTest extends TestCase
{
    /** A 1 x 1 pixel PNG. */
    private const PNG = 'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNk+M9QDwADhgGAWjR9awAAAABJRU5ErkJggg==';

    public function testReadsFormatAndSizeFromTheBytes(): void
    {
        self::assertSame(
            ['mime' => 'image/png', 'width' => 1, 'height' => 1],
            MediaFile::inspect((string) base64_decode(self::PNG, true)),
        );
    }

    public function testRefusesAnythingElse(): void
    {
        foreach (['', 'kein Bild', '<svg xmlns="http://www.w3.org/2000/svg" width="1" height="1"/>', "GIF89a\x01\x00\x01\x00\x00\x00\x00;"] as $bytes) {
            self::assertNull(MediaFile::inspect($bytes));
        }
    }

    public function testAFileNameCannotLeaveItsPlace(): void
    {
        self::assertSame('etc_passwd', MediaFile::sanitizeFilename('../../etc/passwd'));
        self::assertSame('bild', MediaFile::sanitizeFilename('…'));
    }

    /**
     * Readers' browsers have no site key. Under a protected prefix every image
     * would vanish the day the key is enforced.
     */
    public function testImagesStayOutsideTheSiteKey(): void
    {
        $path = '/content/blog-media/0123456789abcdef01234567';
        foreach ((new BlogCmsModule())->siteKeyRoutes() as $prefix) {
            self::assertFalse($path === $prefix || str_starts_with($path, $prefix . '/'), $prefix);
        }
    }
}
