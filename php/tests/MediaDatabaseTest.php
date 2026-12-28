<?php
declare(strict_types=1);

namespace Tds\Ext\BlogCms\Tests;

use DI\Container;
use PDO;
use Phinx\Config\Config;
use Phinx\Migration\Manager;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\ResponseInterface;
use Slim\App;
use Slim\Factory\AppFactory;
use Slim\Psr7\Factory\ServerRequestFactory;
use Slim\Psr7\Factory\StreamFactory;
use Slim\Psr7\UploadedFile;
use Symfony\Component\Console\Input\StringInput;
use Symfony\Component\Console\Output\NullOutput;
use Tds\Ext\BlogCms\BlogCmsModule;
use Tds\Frontend\Contract\ModuleRegistry;
use Tds\Frontend\Contract\SiteConnectionIdentity;
use Tds\Frontend\Contract\UserContext;

/**
 * An article image from upload to delete, through the real routes and against a
 * real MySQL with the schema built by this module's migrations.
 *
 * Set TDS_TEST_DB_DSN (+ _USER/_PASS) to run; skipped otherwise. The database
 * must be empty: the test creates and drops its own tables.
 */
final class MediaDatabaseTest extends TestCase
{
    private const TABLES = ['blog_newsletter_delivery', 'blog_newsletter_issue', 'blog_newsletter_subscriber',
        'blog_media', 'blog_post', 'blog_author', 'blog_topic', 'blog', 'blog_media_phinxlog'];

    private PDO $pdo;
    private App $app;

    protected function setUp(): void
    {
        $dsn = getenv('TDS_TEST_DB_DSN') ?: '';
        if ($dsn === '') {
            self::markTestSkipped('Set TDS_TEST_DB_DSN to run the image test.');
        }
        $this->pdo = new PDO($dsn, getenv('TDS_TEST_DB_USER') ?: null, getenv('TDS_TEST_DB_PASS') ?: null, [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        ]);
        $this->dropTables();
        preg_match('/dbname=([^;]+)/', $dsn, $m);
        (new Manager(new Config([
            'paths' => ['migrations' => __DIR__ . '/../db/migrations'],
            'environments' => [
                'default_migration_table' => 'blog_media_phinxlog',
                'default_environment' => 'test',
                'test' => ['adapter' => 'mysql', 'connection' => $this->pdo, 'name' => $m[1] ?? 'test'],
            ],
        ]), new StringInput(' '), new NullOutput()))->migrate('test');
        $this->pdo->exec("INSERT INTO blog (blog_key, name) VALUES ('test', 'Test')");

        $user = $this->createMock(UserContext::class);
        $user->method('isAuthenticated')->willReturn(true);
        $user->method('has')->willReturn(true);
        $container = new Container([
            PDO::class => $this->pdo,
            UserContext::class => $user,
            // The core binds the site that asks; here the one that shows this blog.
            SiteConnectionIdentity::class => new SiteConnectionIdentity(1, 'blog', 'blog', 'test'),
        ]);
        $this->app = AppFactory::create(null, $container);
        $this->app->addBodyParsingMiddleware();
        (new ModuleRegistry([new BlogCmsModule()]))->registerAll($this->app);
    }

    protected function tearDown(): void
    {
        if (isset($this->pdo)) {
            $this->dropTables();
        }
    }

    private function dropTables(): void
    {
        $this->pdo->exec('SET FOREIGN_KEY_CHECKS = 0');
        foreach (self::TABLES as $table) {
            $this->pdo->exec("DROP TABLE IF EXISTS {$table}");
        }
        $this->pdo->exec('SET FOREIGN_KEY_CHECKS = 1');
    }

    private static function png(): string
    {
        return (string) base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNk+M9QDwADhgGAWjR9awAAAABJRU5ErkJggg==', true);
    }

    private function upload(string $bytes, string $alt = ''): ResponseInterface
    {
        $stream = (new StreamFactory())->createStream($bytes);
        return $this->app->handle((new ServerRequestFactory())->createServerRequest('POST', '/blogs/test/media')
            ->withUploadedFiles(['file' => new UploadedFile($stream, 'Mein Bild.png', 'image/svg+xml', strlen($bytes))])
            ->withParsedBody(['alt' => $alt]));
    }

    private function call(string $method, string $path, array $body = []): ResponseInterface
    {
        return $this->app->handle((new ServerRequestFactory())->createServerRequest($method, $path)->withParsedBody($body));
    }

    /** @return array<string,mixed> */
    private static function json(ResponseInterface $res): array
    {
        return json_decode((string) $res->getBody(), true);
    }

    public function testAnUploadedImageIsServedByteForByte(): void
    {
        $res = $this->upload(self::png(), "Eine [helle]\nHalle");
        self::assertSame(201, $res->getStatusCode(), (string) $res->getBody());
        $media = self::json($res)['media'];
        self::assertSame(['Mein_Bild.png', 'Eine helle Halle', 1, 1], [$media['filename'], $media['alt'], $media['width'], $media['height']]);

        $file = $this->call('GET', '/content/blog-media/' . $media['key']);
        self::assertSame(200, $file->getStatusCode());
        self::assertSame(self::png(), (string) $file->getBody());
        self::assertSame('image/png', $file->getHeaderLine('Content-Type'));
        self::assertSame('nosniff', $file->getHeaderLine('X-Content-Type-Options'));
    }

    public function testRefusesWhatIsNoImageOrTooLarge(): void
    {
        self::assertSame(415, $this->upload('<svg/>')->getStatusCode());
        self::assertSame(413, $this->upload(self::png() . str_repeat('0', 3 * 1024 * 1024))->getStatusCode());
        self::assertSame(400, $this->call('POST', '/blogs/test/media')->getStatusCode());
        self::assertSame([], self::json($this->call('GET', '/blogs/test/media'))['media']);
    }

    public function testAnImageInUseCannotBeDeleted(): void
    {
        $cover = self::json($this->upload(self::png()))['media']['key'];
        $inText = self::json($this->upload(self::png()))['media']['key'];
        $unused = self::json($this->upload(self::png()))['media']['key'];
        $saved = $this->call('PUT', '/blogs/test/posts/hallo', [
            'lang' => 'de', 'title' => 'Hallo', 'category' => 'web', 'draft' => true,
            'body' => "![x](https://api.test/content/blog-media/{$inText}?size=1x1)",
            'cover_hint' => "https://api.test/content/blog-media/{$cover}?size=1x1",
        ]);
        self::assertSame(200, $saved->getStatusCode(), (string) $saved->getBody());

        $used = array_column(self::json($this->call('GET', '/blogs/test/media'))['media'], 'usedIn', 'key');
        self::assertEquals([$cover => ['hallo'], $inText => ['hallo'], $unused => []], $used);
        self::assertSame(409, $this->call('DELETE', "/blogs/test/media/{$cover}")->getStatusCode());
        self::assertSame(409, $this->call('DELETE', "/blogs/test/media/{$inText}")->getStatusCode());
        self::assertSame(200, $this->call('DELETE', "/blogs/test/media/{$unused}")->getStatusCode());
        self::assertSame(404, $this->call('GET', "/content/blog-media/{$unused}")->getStatusCode());
    }

    public function testTheAiMarkReachesArticlesWrittenBeforeIt(): void
    {
        $ai = self::json($this->upload(self::png(), 'Halle'))['media']['key'];
        $photo = self::json($this->upload(self::png()))['media']['key'];
        $url = static fn (string $key): string => "https://api.test/content/blog-media/{$key}?size=1x1";
        $this->call('PUT', '/blogs/test/posts/hallo', [
            'lang' => 'de', 'title' => 'Hallo', 'category' => 'web', 'draft' => false,
            'body' => "![x]({$url($ai)}) ![y]({$url($photo)})", 'cover_hint' => $url($ai),
        ]);
        $read = fn (string $path): array => self::json($this->app->handle(
            (new ServerRequestFactory())->createServerRequest('GET', $path)->withQueryParams(['lang' => 'de', 'blog' => 'test']),
        ));
        self::assertSame($url($ai), $read('/content/blog/hallo')['post']['coverHint']);

        $this->call('PUT', "/blogs/test/media/{$ai}", ['aiGenerated' => true]);
        $listed = array_column(self::json($this->call('GET', '/blogs/test/media'))['media'], null, 'key');
        self::assertSame([true, 'Halle'], [$listed[$ai]['aiGenerated'], $listed[$ai]['alt']]);
        self::assertFalse($listed[$photo]['aiGenerated']);
        $post = $read('/content/blog/hallo')['post'];
        self::assertSame($url($ai) . '&ai=1', $post['coverHint']);
        self::assertSame("![x]({$url($ai)}&ai=1) ![y]({$url($photo)})", $post['body']);
        self::assertSame($url($ai) . '&ai=1', $read('/content/blog')['posts'][0]['coverHint']);

        // Correcting the description leaves the mark alone.
        $this->call('PUT', "/blogs/test/media/{$ai}", ['alt' => 'Neu']);
        self::assertSame($url($ai) . '&ai=1', $read('/content/blog/hallo')['post']['coverHint']);
        $this->call('PUT', "/blogs/test/media/{$ai}", ['aiGenerated' => false]);
        self::assertSame($url($ai), $read('/content/blog/hallo')['post']['coverHint']);
    }

    public function testADescriptionCanBeCorrected(): void
    {
        $key = self::json($this->upload(self::png()))['media']['key'];
        self::assertSame(200, $this->call('PUT', "/blogs/test/media/{$key}", ['alt' => 'Neu'])->getStatusCode());
        self::assertSame(200, $this->call('PUT', "/blogs/test/media/{$key}", ['alt' => 'Neu'])->getStatusCode());
        self::assertSame('Neu', self::json($this->call('GET', '/blogs/test/media'))['media'][0]['alt']);
    }
}
