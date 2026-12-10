<?php

declare(strict_types=1);

namespace Tests\Unit\Plugins\Hospital\Support;

use AlfacodeTeam\PhpServicePlatform\Kernel\Http\Request;
use AlfacodeTeam\PhpServicePlatform\Kernel\Http\Response;
use AlfacodeTeam\PhpServicePlatform\Kernel\Kernel;
use AlfacodeTeam\PhpServicePlatform\Kernel\Ports\CachePort;
use AlfacodeTeam\PhpServicePlatform\Kernel\Ports\DatabasePort;
use AlfacodeTeam\PhpServicePlatform\Kernel\Ports\Lock;
use AlfacodeTeam\PhpServicePlatform\Kernel\Security\Contracts\SecurityLayerContract;
use AlfacodeTeam\PhpServicePlatform\Kernel\Security\SecurityVerdict;
use Plugins\Database\Infrastructure\Drivers\SQLiteConfiguration;
use Plugins\Database\Infrastructure\Persistence\MultiDriverDatabaseAdapter;

/**
 * A real kernel, booted with this module, serving real requests.
 *
 * WHY THIS EXISTS SEPARATELY FROM {@see HospitalHarness}
 * ------------------------------------------------------
 * That harness drives the services through a container. This one boots the
 * KERNEL — so it compiles the route manifest, registers the filter aliases,
 * and pushes a `Request` through `HttpPipeline` exactly as PHP-FPM would.
 *
 * It exists because that layer had a defect nothing else could see. A route
 * declaring `"requires": ["http.client"]` to mark an optional dependency
 * instead FAILED THE WHOLE BOOT on any deployment without that plugin — the
 * kernel validates route-level requires at boot. Every service test passed;
 * the application would not have started.
 */
final class KernelProbe
{
    private function __construct(
        public readonly Kernel $kernel,
        public readonly DatabasePort $db,
        private readonly string $project,
        private readonly string $dbFile,
    ) {
    }

    public static function boot(): self
    {
        $project = sys_get_temp_dir() . '/hms_kernel_' . bin2hex(random_bytes(4));
        mkdir($project . '/var/cache/manifests', 0777, true);

        $plugin = \dirname(__DIR__, 2);
        $dbFile = $project . '/hms.sqlite';

        \AlfaCode\LetMigrate\MigrationServiceFactory::fromConfig([
            'default'        => 'probe',
            'connections'    => ['probe' => ['driver' => 'sqlite', 'database' => $dbFile]],
            'paths'          => [$plugin . '/database/tenant-template'],
            'tracking_table' => 'let_migrations',
            'transactional'  => true,
        ])->run();

        // The Database plugin REBINDS DatabasePort per request from its own
        // DB_* settings, which take precedence over the core binding below.
        // Both have to name the same file, or the module writes to one
        // database and reads from another — which is exactly what happened the
        // first time this probe was run, and it surfaced as a 500 with no
        // explanation.
        foreach ([
            'DB_DRIVER'       => 'sqlite',
            'DB_DATABASE'     => $dbFile,
            'HMS_BRANCH_CODE' => 'RS',
            'APP_KEY'         => str_repeat('k', 32),
        ] as $key => $value) {
            $_ENV[$key]    = $value;
            $_SERVER[$key] = $value;
        }

        $db = new MultiDriverDatabaseAdapter(new SQLiteConfiguration($dbFile));

        $kernel = Kernel::configure()
            ->withBasePath($project)
            ->withProjectPath($project)
            ->withPorts([
                DatabasePort::class => $db,
                // The kernel's BindSecurityStage requires one; nothing in this
                // module uses a cache.
                CachePort::class    => new NullCache(),
            ])
            // This module authenticates in a route filter, not in the gateway
            // — see AuthenticateStage for why. The gateway passes everything
            // through to the pipeline.
            ->withSecurity([new AllowAllLayer()])
            ->withModules([
                \Plugins\Database\Provider::class,
                \Plugins\Hospital\Provider::class,
            ])
            ->build();

        return new self($kernel, $db, $project, $dbFile);
    }

    /** @param array<string, mixed> $body */
    public function send(string $method, string $path, array $body = [], ?string $token = null, array $headers = []): Response
    {
        $request = Request::create($path, $method, $body);

        if ($token !== null) {
            $request = $request->withHeader('Authorization', 'Bearer ' . $token);
        }

        foreach ($headers as $name => $value) {
            $request = $request->withHeader($name, $value);
        }

        return $this->kernel->http()->handle($request);
    }

    /** @return array<string, mixed> */
    public function json(Response $response): array
    {
        $decoded = json_decode((string) $response->getContent(), true);

        return \is_array($decoded) ? $decoded : [];
    }

    public function destroy(): void
    {
        // Removes exactly what boot() created, by the name it minted. Nothing
        // is enumerated and nothing is removed by exclusion.
        if (!str_contains($this->project, 'hms_kernel_')) {
            throw new \LogicException('Refusing to remove a directory this probe did not create.');
        }

        if (method_exists($this->db, 'close')) {
            $this->db->close();
        }

        self::remove($this->project);
    }

    private static function remove(string $dir): void
    {
        foreach (scandir($dir) ?: [] as $entry) {
            if ($entry === '.' || $entry === '..') {
                continue;
            }

            $path = $dir . '/' . $entry;

            if (is_dir($path) && !is_link($path)) {
                self::remove($path);
                continue;
            }

            @unlink($path);
        }

        @rmdir($dir);
    }
}

/** @internal */
final class AllowAllLayer implements SecurityLayerContract
{
    public function check(Request $request): SecurityVerdict
    {
        return SecurityVerdict::allow($request);
    }
}

/** @internal */
final class NullCache implements CachePort
{
    /** @var array<string, mixed> */
    private array $store = [];

    public function get(string $key): mixed { return $this->store[$key] ?? null; }
    public function set(string $key, mixed $value, ?int $ttl = null): bool { $this->store[$key] = $value; return true; }
    public function delete(string $key): bool { unset($this->store[$key]); return true; }
    public function has(string $key): bool { return \array_key_exists($key, $this->store); }
    public function remember(string $key, int $ttl, callable $callback): mixed { return $this->store[$key] ??= $callback(); }
    public function increment(string $key, int $by = 1): int { return $this->store[$key] = ((int) ($this->store[$key] ?? 0)) + $by; }
    public function deletePattern(string $pattern): int { $this->store = []; return 0; }
    public function flush(): bool { $this->store = []; return true; }

    public function lock(string $name, int $seconds = 0, ?string $owner = null): Lock
    {
        throw new \RuntimeException('This module takes no cache locks.');
    }

    public function restoreLock(string $name, string $owner): Lock
    {
        throw new \RuntimeException('This module takes no cache locks.');
    }
}
