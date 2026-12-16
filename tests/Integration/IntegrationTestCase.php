<?php

declare(strict_types=1);

namespace Tests\Integration;

use App\Core\Auth;
use App\Core\Config;
use App\Core\Container;
use App\Core\Database;
use App\Core\Kernel;
use App\Core\Migrator;
use App\Core\Request;
use App\Core\Response;
use App\Core\Seeder;
use App\Core\Session;
use App\Core\TenantContext;
use App\Repositories\SchoolRepository;
use App\Repositories\UserRepository;
use App\Services\PermissionLoader;
use App\Services\SchoolService;
use Monolog\Handler\TestHandler;
use PHPUnit\Framework\TestCase;

/**
 * Tests that use a real database. The schema is migrated and seeded once per
 * run; each test then runs inside a transaction that is rolled back, so tests
 * don't see each other's rows.
 */
abstract class IntegrationTestCase extends TestCase
{
    protected const PASSWORD = 'correct-horse-battery';

    private static ?Kernel $sharedKernel = null;

    protected static ?TestHandler $logs = null;

    protected Kernel $kernel;
    protected Database $db;

    /** @var array<string, mixed> */
    protected array $sessionData = [];

    private static int $counter = 0;

    public static function basePath(): string
    {
        return dirname(__DIR__, 2);
    }

    protected static function sharedKernel(): Kernel
    {
        if (self::$sharedKernel === null) {
            $config = Config::load(self::basePath());
            $db = Database::fromConfig($config);
            (new Migrator($db, self::basePath() . '/database/migrations'))->migrate();
            (new Seeder($db, self::basePath() . '/database/seeds'))->run();
            self::$sharedKernel = Kernel::create(self::basePath(), $config, $db);
            self::$sharedKernel->logger->pushHandler(self::$logs = new TestHandler());
        }
        return self::$sharedKernel;
    }

    protected function setUp(): void
    {
        $this->kernel = self::sharedKernel();
        $this->db = $this->kernel->db;
        $this->db->begin();
        $this->sessionData = [];
        self::$logs?->clear();
    }

    /** Asserts a status and shows the logged error when a page crashed. */
    protected function assertStatus(int $expected, Response $response, string $what = ''): void
    {
        $detail = '';
        if ($response->status !== $expected) {
            foreach (self::$logs?->getRecords() ?? [] as $record) {
                $exception = $record->context['exception'] ?? null;
                $detail .= "\n" . $record->message . ($exception instanceof \Throwable ? ' at ' . $exception->getFile() . ':' . $exception->getLine() : '');
            }
            $detail .= "\n" . mb_substr(strip_tags($response->body), 0, 400);
        }
        self::assertSame($expected, $response->status, trim($what . $detail));
    }

    protected function tearDown(): void
    {
        while ($this->db->inTransaction()) {
            $this->db->rollBack();
        }
    }

    protected function container(?Request $request = null): Container
    {
        $session = new Session($this->sessionData);
        return $this->kernel->container($request ?? new Request('GET', '/', [], [], [], ['REMOTE_ADDR' => '127.0.0.1']), $session);
    }

    /**
     * Creates a school with fake details.
     * @return array{school_id: int, branch_id: int, owner_id: int, slug: string, roles: array<string, int>}
     */
    protected function createSchool(string $name = 'Test School'): array
    {
        $n = ++self::$counter . random_int(100, 999);
        return $this->container()->get(SchoolService::class)->create([
            'name' => $name,
            'slug' => 'test-' . $n,
            'owner' => [
                'first_name' => 'Owner', 'last_name' => 'Person' . $n,
                'phone' => '0700' . str_pad(substr($n, -6), 6, '0', STR_PAD_LEFT),
                'email' => "owner{$n}@example.test", 'password' => self::PASSWORD,
            ],
        ]);
    }

    /** A container acting as the given user inside their school, as the middleware would set it up. */
    protected function actingAs(int $userId, ?Request $request = null): Container
    {
        $c = $this->container($request);
        $user = $c->get(UserRepository::class)->findForSessionAcrossSchools($userId) ?? throw new \RuntimeException('No such user');
        $c->get(TenantContext::class)->set($c->get(SchoolRepository::class)->findByIdAcrossSchoolsForPlatform((int) $user['school_id']) ?? []);
        $c->get(Auth::class)->login($user, $c->get(PermissionLoader::class)->forUser($user));
        return $c;
    }

    /** Signs the user in through the session, as after a real login. */
    protected function signIn(int $userId): void
    {
        $this->sessionData['user_id'] = $userId;
        // A real sign-in stamps the session afresh; switching users in a test does the same.
        unset($this->sessionData['pw_stamp'], $this->sessionData['last_seen']);
    }

    /** @param array<string, mixed> $body */
    protected function request(string $method, string $path, array $body = [], array $headers = []): Response
    {
        if ($method !== 'GET' && !array_key_exists('_token', $body)) {
            $body['_token'] = $this->csrfToken();
        }
        $session = new Session($this->sessionData);
        return $this->kernel->handle(new Request($method, $path, [], $body, $headers, ['REMOTE_ADDR' => '127.0.0.1']), $session);
    }

    protected function get(string $path, array $headers = []): Response
    {
        $query = [];
        $parts = explode('?', $path, 2);
        if (isset($parts[1])) {
            parse_str($parts[1], $query);
        }
        $session = new Session($this->sessionData);
        return $this->kernel->handle(new Request('GET', $parts[0], $query, [], $headers, ['REMOTE_ADDR' => '127.0.0.1']), $session);
    }

    protected function csrfToken(): string
    {
        $session = new Session($this->sessionData);
        return (new \App\Core\Csrf($session))->token();
    }
}
