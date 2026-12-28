<?php
declare(strict_types=1);

namespace Tds\Ext\BlogCms\Tests;

use DI\Container;
use PDO;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\ResponseInterface;
use Slim\Factory\AppFactory;
use Slim\Psr7\Factory\ServerRequestFactory;
use Tds\Ext\BlogCms\BlogCmsModule;
use Tds\Ext\BlogCms\Newsletter\IssueRepository;
use Tds\Ext\BlogCms\Newsletter\NewsletterMail;
use Tds\Frontend\Contract\Email;
use Tds\Frontend\Contract\Mailer;
use Tds\Frontend\Contract\UserContext;

require_once __DIR__ . '/BlogCmsModuleTest.php';

/** Collects mails; refuses the addresses in `$refuse`. */
final class CollectingMailer implements Mailer
{
    /** @var list<Email> */
    public array $sent = [];
    /** @var list<string> */
    public array $refuse = [];
    public bool $configured = true;

    public function send(Email $email): void
    {
        if (in_array($email->toEmail, $this->refuse, true)) {
            throw new \RuntimeException('refused');
        }
        $this->sent[] = $email;
    }

    public function isConfigured(): bool
    {
        return $this->configured;
    }
}

/**
 * The newsletter from signup to unsubscribing. The database tests need MySQL:
 * set TDS_TEST_DB_DSN (+ _USER/_PASS) to an EMPTY test database, otherwise
 * they are skipped.
 */
final class NewsletterTest extends TestCase
{
    private const TABLES = ['blog_newsletter_delivery', 'blog_newsletter_issue', 'blog_newsletter_subscriber', 'blog_post', 'blog_author', 'blog'];
    private const PANEL = '/blogs/ratgeber/newsletter';

    private ?PDO $pdo = null;
    private CollectingMailer $mailer;
    private \Slim\App $app;
    private string|false $errorLog;

    protected function setUp(): void
    {
        // The routes log refused mails; keep that out of the test output.
        $this->errorLog = ini_set('error_log', '/dev/null');
        $this->mailer = new CollectingMailer();
        $this->app = $this->appFor(new FakeUser(perms: ['newsletter:read', 'newsletter:write']));
    }

    protected function tearDown(): void
    {
        ini_set('error_log', (string) $this->errorLog);
        if (isset($this->pdo)) {
            $this->dropTables();
        }
    }

    private function dropTables(): void
    {
        foreach (self::TABLES as $table) {
            $this->pdo->exec("DROP TABLE IF EXISTS {$table}");
        }
    }

    private function appFor(UserContext $user): \Slim\App
    {
        $container = new Container();
        $container->set(UserContext::class, $user);
        $container->set(Mailer::class, $this->mailer);
        if ($this->pdo !== null) {
            $container->set(PDO::class, $this->pdo);
        }
        $app = AppFactory::createFromContainer($container);
        $app->addRoutingMiddleware();
        (new BlogCmsModule())->register($app);
        return $app;
    }

    private function useDatabase(): void
    {
        $dsn = getenv('TDS_TEST_DB_DSN') ?: '';
        if ($dsn === '') {
            self::markTestSkipped('Set TDS_TEST_DB_DSN to run the newsletter database tests.');
        }
        // The options of the core's connection.
        $this->pdo = new PDO($dsn, getenv('TDS_TEST_DB_USER') ?: null, getenv('TDS_TEST_DB_PASS') ?: null, [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            PDO::ATTR_EMULATE_PREPARES => false,
        ]);
        $this->dropTables();
        // The columns the newsletter reads from the module's other tables.
        $this->pdo->exec('CREATE TABLE blog (id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY, blog_key VARCHAR(64), name VARCHAR(150), cache_url VARCHAR(200), updated_at DATETIME)');
        $this->pdo->exec('CREATE TABLE blog_author (id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY, name VARCHAR(150), avatar_url VARCHAR(500), bio VARCHAR(500))');
        $this->pdo->exec('CREATE TABLE blog_post (id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY, blog_id INT UNSIGNED, slug VARCHAR(120), lang VARCHAR(2),
            category VARCHAR(40), title VARCHAR(200), excerpt TEXT, meta_description TEXT, tags TEXT, body TEXT, short_answer TEXT, related_product TEXT, faq TEXT,
            cover_hint TEXT, published_at DATETIME, created_at DATETIME, updated_at DATETIME, machine_translated TINYINT DEFAULT 0, author_id INT UNSIGNED, draft TINYINT DEFAULT 0)');
        require_once __DIR__ . '/../db/migrations/20260728000039_create_blog_cms_newsletter.php';
        foreach (\CreateBlogCmsNewsletter::STATEMENTS as $sql) {
            $this->pdo->exec($sql);
        }
        $this->pdo->exec("INSERT INTO blog (blog_key, name, cache_url) VALUES ('ratgeber', 'Ratgeber', 'https://blog.example')");
        $this->pdo->exec("INSERT INTO blog_post (blog_id, slug, lang, title, excerpt, body, published_at, draft) VALUES
            (1, 'backup', 'de', 'Backup <richtig>', 'Drei Kopien', 'x', '2026-01-01', 0),
            (1, 'entwurf', 'de', 'Entwurf', '', 'x', NULL, 1)");
        $this->app = $this->appFor(new FakeUser(perms: ['newsletter:read', 'newsletter:write']));
    }

    /** @param array<string,mixed> $body */
    private function call(string $method, string $path, array $body = [], string $ip = '203.0.113.1'): ResponseInterface
    {
        parse_str((string) parse_url($path, PHP_URL_QUERY), $query);
        return $this->app->handle(
            (new ServerRequestFactory())->createServerRequest($method, $path, ['HTTP_X_FORWARDED_FOR' => "198.51.100.9, {$ip}"])
                ->withQueryParams($query)->withParsedBody($body)
        );
    }

    /** @return array<string,mixed> */
    private static function body(ResponseInterface $res): array
    {
        return json_decode((string) $res->getBody(), true);
    }

    private static function tokenIn(Email $mail, string $action): string
    {
        self::assertSame(1, preg_match("/#{$action}=([a-f0-9]+)/", (string) $mail->textBody, $m));
        return $m[1];
    }

    private function subscribed(string $email, string $lang = 'de', string $ip = '203.0.113.1'): void
    {
        self::assertSame(202, $this->call('POST', '/newsletter/subscribe', ['email' => $email, 'lang' => $lang], $ip)->getStatusCode());
        $token = self::tokenIn($this->mailer->sent[array_key_last($this->mailer->sent)], 'confirm');
        self::assertSame(200, $this->call('POST', '/newsletter/confirm', ['token' => $token])->getStatusCode());
    }

    /** Subscribers of `$count` different visitors, and an empty mailbox. */
    private function subscribers(int $count): void
    {
        for ($i = 1; $i <= $count; $i++) {
            $this->subscribed("leser{$i}@example.org", 'de', "203.0.113.{$i}");
        }
        $this->mailer->sent = [];
    }

    /** @param array<string,mixed> $fields */
    private function issue(array $fields = []): string
    {
        $res = $this->call('POST', self::PANEL . '/issues', $fields + ['subject' => 'Januar', 'intro' => 'Hallo', 'post_slugs' => ['backup']]);
        self::assertSame(201, $res->getStatusCode());
        return self::PANEL . '/issues/' . self::body($res)['id'];
    }

    public function testBlogPermissionsDoNotOpenTheSubscriberList(): void
    {
        $paths = [
            ['GET', self::PANEL . '/subscribers'], ['DELETE', self::PANEL . '/subscribers/1'], ['GET', '/newsletter/blogs'],
            ['GET', self::PANEL . '/posts'], ['GET', self::PANEL . '/issues'], ['POST', self::PANEL . '/issues'],
            ['PUT', self::PANEL . '/issues/1'], ['DELETE', self::PANEL . '/issues/1'], ['POST', self::PANEL . '/issues/1/test'],
            ['POST', self::PANEL . '/issues/1/start'], ['POST', self::PANEL . '/issues/1/batch'], ['POST', self::PANEL . '/issues/1/retry'],
        ];
        foreach ($paths as [$method, $path]) {
            $this->app = $this->appFor(new FakeUser(perms: ['blog:read', 'blog:write']));
            self::assertSame(403, $this->call($method, $path)->getStatusCode(), "{$method} {$path}");
            $this->app = $this->appFor(new FakeUser(auth: false));
            self::assertSame(401, $this->call($method, $path)->getStatusCode(), "{$method} {$path}");
            if ($method !== 'GET') {
                $this->app = $this->appFor(new FakeUser(perms: ['newsletter:read']));
                self::assertSame(403, $this->call($method, $path)->getStatusCode(), "{$method} {$path} with read only");
            }
        }
    }

    public function testNoSiteKeyPrefixCoversTheRoutesABrowserCalls(): void
    {
        foreach ((new BlogCmsModule())->siteKeyRoutes() as $prefix) {
            self::assertStringStartsNotWith($prefix, '/newsletter/subscribe');
        }
    }

    public function testRejectsAnInvalidAddressAndDropsBots(): void
    {
        self::assertSame(422, $this->call('POST', '/newsletter/subscribe', ['email' => 'kein-at'])->getStatusCode());
        self::assertSame(422, $this->call('POST', '/newsletter/subscribe', ['email' => ['a@example.org']])->getStatusCode());
        // No database is bound here: reaching it would fail.
        self::assertSame(202, $this->call('POST', '/newsletter/subscribe', ['email' => 'a@example.org', 'website' => 'x'])->getStatusCode());
        self::assertSame([], $this->mailer->sent);
    }

    public function testMailEscapesContentAndCarriesTheUnsubscribeLink(): void
    {
        $mail = (new NewsletterMail('https://blog.example'))->issue(
            'a@example.org', 'en', 'Tom & Co', "Hi <script>\n\nSecond", [['title' => 'A <b>', 'excerpt' => '', 'url' => 'https://blog.example/en/a']], 'abc',
        );
        self::assertStringNotContainsString('<script>', $mail->htmlBody);
        self::assertStringContainsString('the newsletter of blog.example.', $mail->htmlBody);
        self::assertStringContainsString('A &lt;b&gt;', $mail->htmlBody);
        self::assertStringContainsString('https://blog.example/en/newsletter#unsubscribe=abc', $mail->htmlBody);
        self::assertStringContainsString('https://blog.example/en/newsletter#unsubscribe=abc', (string) $mail->textBody);
        self::assertStringContainsString("Hi <script>\n\nSecond", (string) $mail->textBody);
    }

    public function testSignupNeedsConfirmationAndUnsubscribingDeletesTheAddress(): void
    {
        $this->useDatabase();
        self::assertSame(202, $this->call('POST', '/newsletter/subscribe', ['email' => ' Leser@Example.org '])->getStatusCode());
        self::assertCount(1, $this->mailer->sent);
        $mail = $this->mailer->sent[0];
        self::assertSame('leser@example.org', $mail->toEmail);
        self::assertSame(['pending' => 1, 'confirmed' => 0], array_slice(self::body($this->call('GET', self::PANEL . '/subscribers'))['counts'], 0, 2));

        $confirm = self::tokenIn($mail, 'confirm');
        self::assertSame(404, $this->call('POST', '/newsletter/confirm', ['token' => 'falsch'])->getStatusCode());
        self::assertSame(200, $this->call('POST', '/newsletter/confirm', ['token' => $confirm])->getStatusCode());
        self::assertSame(200, $this->call('POST', '/newsletter/confirm', ['token' => $confirm])->getStatusCode(), 'second click');
        self::assertSame(1, self::body($this->call('GET', self::PANEL . '/subscribers'))['counts']['confirmed']);

        $unsubscribe = self::tokenIn($mail, 'unsubscribe');
        self::assertSame(200, $this->call('POST', '/newsletter/unsubscribe', ['token' => $unsubscribe])->getStatusCode());
        self::assertSame(200, $this->call('POST', '/newsletter/unsubscribe', ['token' => $unsubscribe])->getStatusCode(), 'second click');
        self::assertSame(0, (int) $this->pdo->query('SELECT COUNT(*) FROM blog_newsletter_subscriber')->fetchColumn());
    }

    public function testRepeatedSignupsSendNoSecondMail(): void
    {
        $this->useDatabase();
        $this->call('POST', '/newsletter/subscribe', ['email' => 'a@example.org']);
        self::assertSame(202, $this->call('POST', '/newsletter/subscribe', ['email' => 'a@example.org'], '203.0.113.2')->getStatusCode());
        self::assertCount(1, $this->mailer->sent, 'pending address inside the cooldown');

        $this->pdo->exec("UPDATE blog_newsletter_subscriber SET mail_sent_at = '2026-01-01'");
        $this->call('POST', '/newsletter/subscribe', ['email' => 'a@example.org']);
        self::assertCount(2, $this->mailer->sent, 'after the cooldown the link is renewed');
        self::assertSame(404, $this->call('POST', '/newsletter/confirm', ['token' => self::tokenIn($this->mailer->sent[0], 'confirm')])->getStatusCode());
        self::assertSame(200, $this->call('POST', '/newsletter/confirm', ['token' => self::tokenIn($this->mailer->sent[1], 'confirm')])->getStatusCode());

        $this->pdo->exec("UPDATE blog_newsletter_subscriber SET mail_sent_at = '2026-01-01'");
        self::assertSame(202, $this->call('POST', '/newsletter/subscribe', ['email' => 'a@example.org'])->getStatusCode());
        self::assertCount(2, $this->mailer->sent, 'a confirmed address gets no mail');
    }

    public function testLimitsConfirmationMailsPerVisitor(): void
    {
        $this->useDatabase();
        for ($i = 0; $i < 5; $i++) {
            self::assertSame(202, $this->call('POST', '/newsletter/subscribe', ['email' => "a{$i}@example.org"])->getStatusCode());
        }
        self::assertSame(429, $this->call('POST', '/newsletter/subscribe', ['email' => 'a9@example.org'])->getStatusCode());
        self::assertSame(202, $this->call('POST', '/newsletter/subscribe', ['email' => 'a9@example.org'], '203.0.113.2')->getStatusCode());
    }

    public function testAMailThatDoesNotGoOutIsNoSuccessAndCanBeRepeated(): void
    {
        $this->useDatabase();
        $this->mailer->refuse = ['a@example.org'];
        self::assertSame(503, $this->call('POST', '/newsletter/subscribe', ['email' => 'a@example.org'])->getStatusCode());
        $this->mailer->refuse = [];
        self::assertSame(202, $this->call('POST', '/newsletter/subscribe', ['email' => 'a@example.org'])->getStatusCode());
        self::assertCount(1, $this->mailer->sent);

        $this->mailer->configured = false;
        self::assertSame(503, $this->call('POST', '/newsletter/subscribe', ['email' => 'b@example.org'])->getStatusCode());
    }

    public function testExpiredSignupsCannotBeConfirmedAndAreDeleted(): void
    {
        $this->useDatabase();
        $this->call('POST', '/newsletter/subscribe', ['email' => 'a@example.org']);
        $this->pdo->exec("UPDATE blog_newsletter_subscriber SET confirm_expires_at = '2026-01-01'");
        $token = self::tokenIn($this->mailer->sent[0], 'confirm');
        self::assertSame(404, $this->call('POST', '/newsletter/confirm', ['token' => $token])->getStatusCode());
        self::assertSame([], self::body($this->call('GET', self::PANEL . '/subscribers'))['subscribers']);
    }

    public function testPanelFindsAndRemovesASubscriber(): void
    {
        $this->useDatabase();
        $this->subscribers(3);
        $found = self::body($this->call('GET', self::PANEL . '/subscribers?q=leser2&status=confirmed'));
        self::assertSame(['leser2@example.org'], array_column($found['subscribers'], 'email'));
        self::assertSame(1, $found['matching']);
        self::assertSame(3, $found['counts']['confirmed_de']);
        self::assertSame(0, self::body($this->call('GET', self::PANEL . '/subscribers?q=%25'))['matching'], 'a wildcard is text');

        $path = self::PANEL . '/subscribers/' . $found['subscribers'][0]['id'];
        self::assertSame(200, $this->call('DELETE', $path)->getStatusCode());
        self::assertSame(404, $this->call('DELETE', $path)->getStatusCode());
        self::assertSame(2, self::body($this->call('GET', self::PANEL . '/subscribers'))['matching']);
    }

    public function testIssueReachesConfirmedSubscribersOfItsLanguageOnce(): void
    {
        $this->useDatabase();
        $this->subscribers(25);
        $this->subscribed('english@example.org', 'en', '203.0.113.100');
        $this->call('POST', '/newsletter/subscribe', ['email' => 'pending@example.org'], '203.0.113.101');
        $this->mailer->sent = [];

        $issue = $this->issue();
        self::assertSame(409, $this->call('POST', "{$issue}/batch")->getStatusCode(), 'not started');
        self::assertSame(['remaining' => 25], self::body($this->call('POST', "{$issue}/start")));
        self::assertSame(409, $this->call('POST', "{$issue}/start")->getStatusCode(), 'double click');
        self::assertSame(409, $this->call('PUT', $issue, ['subject' => 'Neu', 'intro' => 'x'])->getStatusCode());
        self::assertSame(409, $this->call('DELETE', $issue)->getStatusCode());

        self::assertSame(['sent' => 20, 'failed' => 0, 'remaining' => 5], self::body($this->call('POST', "{$issue}/batch")));
        self::assertSame(['sent' => 5, 'failed' => 0, 'remaining' => 0], self::body($this->call('POST', "{$issue}/batch")));
        self::assertSame(['sent' => 0, 'failed' => 0, 'remaining' => 0], self::body($this->call('POST', "{$issue}/batch")));

        $to = array_map(static fn (Email $m): string => $m->toEmail, $this->mailer->sent);
        self::assertCount(25, array_unique($to));
        self::assertCount(25, $to);
        self::assertNotContains('english@example.org', $to);
        self::assertNotContains('pending@example.org', $to);
        self::assertStringContainsString('https://blog.example/backup', $this->mailer->sent[0]->htmlBody);
        self::assertStringContainsString('Backup &lt;richtig&gt;', $this->mailer->sent[0]->htmlBody);

        // The link in the issue really unsubscribes, and the counts survive it.
        $this->call('POST', '/newsletter/unsubscribe', ['token' => self::tokenIn($this->mailer->sent[0], 'unsubscribe')]);
        self::assertSame(24, self::body($this->call('GET', self::PANEL . '/subscribers'))['counts']['confirmed_de']);
        $row = self::body($this->call('GET', self::PANEL . '/issues'))['issues'][0];
        self::assertSame('sent', $row['status']);
        self::assertSame(25, $row['deliveries']['sent']);
    }

    public function testTwoRequestsNeverHoldTheSameRecipient(): void
    {
        $this->useDatabase();
        $this->subscribers(2);
        $this->call('POST', $this->issue() . '/start');
        $issues = new IssueRepository($this->pdo);
        $claimed = [$issues->claimNext(1, '2026-12-01 10:00:00'), $issues->claimNext(1, '2026-12-01 10:00:00')];
        self::assertCount(2, array_unique(array_column($claimed, 'email')));
        self::assertNull($issues->claimNext(1, '2026-12-01 10:00:00'));
    }

    public function testSomebodyWhoLeavesDuringTheSendingGetsNoMail(): void
    {
        $this->useDatabase();
        $this->subscribers(2);
        $issue = $this->issue();
        $this->call('POST', "{$issue}/start");
        $this->call('DELETE', self::PANEL . '/subscribers/1');
        self::assertSame(['sent' => 1, 'failed' => 0, 'remaining' => 0], self::body($this->call('POST', "{$issue}/batch")));
        self::assertSame('leser2@example.org', $this->mailer->sent[0]->toEmail);
    }

    public function testRetriesRefusedMailsButNotInterruptedOnes(): void
    {
        $this->useDatabase();
        $this->subscribers(3);
        $issue = $this->issue();
        $this->call('POST', "{$issue}/start");
        // A request that died after claiming the first recipient.
        (new IssueRepository($this->pdo))->claimNext(1, '2026-01-01 00:00:00');
        $this->mailer->refuse = ['leser2@example.org'];
        self::assertSame(['sent' => 1, 'failed' => 1, 'remaining' => 0], self::body($this->call('POST', "{$issue}/batch")));

        $this->mailer->refuse = [];
        self::assertSame(['remaining' => 1], self::body($this->call('POST', "{$issue}/retry")));
        self::assertSame(['sent' => 1, 'failed' => 0, 'remaining' => 0], self::body($this->call('POST', "{$issue}/batch")));
        $row = self::body($this->call('GET', self::PANEL . '/issues'))['issues'][0];
        self::assertSame([2, 0, 1], [$row['deliveries']['sent'], $row['deliveries']['failed'], $row['deliveries']['unclear']]);
    }

    public function testIssueValidationTestMailAndEmptyList(): void
    {
        $this->useDatabase();
        self::assertSame(422, $this->call('POST', self::PANEL . '/issues', ['subject' => '', 'intro' => 'x'])->getStatusCode());
        self::assertSame(422, $this->call('POST', self::PANEL . '/issues', ['subject' => 'x'])->getStatusCode());
        self::assertSame(422, $this->call('POST', self::PANEL . '/issues', ['subject' => 'x', 'post_slugs' => ['../x']])->getStatusCode());

        $issue = $this->issue(['subject' => "Zeile\r\nBcc: x@example.org"]);
        self::assertSame(200, $this->call('POST', "{$issue}/test", ['email' => 'ich@example.org'])->getStatusCode());
        self::assertSame('[Test] Zeile Bcc: x@example.org', $this->mailer->sent[0]->subject);

        self::assertSame(422, $this->call('POST', "{$issue}/start")->getStatusCode(), 'nobody to send to');
        self::assertSame(200, $this->call('PUT', $issue, ['subject' => 'Neu', 'post_slugs' => ['entwurf']])->getStatusCode(), 'still a draft');
        self::assertSame(409, $this->call('POST', "{$issue}/start")->getStatusCode(), 'post is not published');
        self::assertSame(200, $this->call('DELETE', $issue)->getStatusCode());
        self::assertSame(404, $this->call('DELETE', $issue)->getStatusCode());
    }
}
