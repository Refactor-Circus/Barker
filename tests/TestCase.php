<?php

declare(strict_types=1);

namespace RefactorCircus\Barker\Tests;

use Illuminate\Support\Facades\Http;
use Laravel\Mcp\Server\McpServiceProvider;
use Laravel\Passport\Bridge\AccessToken;
use Laravel\Passport\Passport;
use Laravel\Passport\PassportServiceProvider;
use Orchestra\Testbench\TestCase as Orchestra;
use RefactorCircus\Barker\BarkerServiceProvider;
use RefactorCircus\Guardian\GuardianServiceProvider;
use RefactorCircus\Keen\KeenServiceProvider;
use RefactorCircus\Roster\RosterServiceProvider;
use RuntimeException;
use Workbench\App\Models\User;

/**
 * Barker as a host installs it: with Passport, laravel/mcp, Roster, Keen
 * and Guardian (which package discovery loads once Barker is required), on
 * an in-memory SQLite database with Passport's keys made in memory.
 *
 * The shop lives at https://shop.test, so the derived extension namespace
 * is `test.shop`. No test reaches the network: stray HTTP calls fail.
 */
abstract class TestCase extends Orchestra
{
    /**
     * Config the next application boots with, set after the suite's own:
     * for what Barker reads at register or boot time, such as route
     * switches or the values boot validates. A test that sets it refreshes
     * the application and empties it again.
     *
     * @var array<string, mixed>
     */
    public static array $config = [];

    /**
     * The RSA key pair Passport signs and checks access tokens with, made
     * once per process (`passport:keys` writes one to storage/).
     *
     * @var array{private: string, public: string}|null
     */
    private static ?array $passportKeys = null;

    protected function setUp(): void
    {
        parent::setUp();

        Http::preventStrayRequests();
    }

    /**
     * @return array<int, class-string>
     */
    protected function getPackageProviders($app): array
    {
        return [
            PassportServiceProvider::class,
            McpServiceProvider::class,
            RosterServiceProvider::class,
            KeenServiceProvider::class,
            GuardianServiceProvider::class,
            BarkerServiceProvider::class,
        ];
    }

    /**
     * Providers register before `defineEnvironment()`: set what they read
     * while registering first, as an app's config file would.
     */
    protected function resolveApplicationConfiguration($app): void
    {
        parent::resolveApplicationConfiguration($app);

        $app['config']->set('app.url', 'https://shop.test');
        $app['config']->set('auth.providers.users.model', User::class);
    }

    protected function defineEnvironment($app): void
    {
        $app['config']->set('app.key', 'base64:'.base64_encode(str_repeat('a', 32)));
        $app['config']->set('app.url', 'https://shop.test');
        $app['config']->set('database.default', 'testing');
        $app['config']->set('database.connections.testing.foreign_key_constraints', true);
        $app['config']->set('cache.default', 'array');
        $app['config']->set('hashing.bcrypt.rounds', 4);
        $app['config']->set('roster.users.model', User::class);

        // Passport's install: the API's `auth:api` guard on the `passport`
        // driver, and the keys `passport:keys` would write.
        $keys = self::passportKeys();

        $app['config']->set('auth.guards.api', ['driver' => 'passport', 'provider' => 'users']);
        $app['config']->set('passport.private_key', $keys['private']);
        $app['config']->set('passport.public_key', $keys['public']);

        // Barker's surface is public; the siblings' own authorization is
        // not what these tests cover.
        $app['config']->set('roster.authorization', false);
        $app['config']->set('guardian.authorization.enabled', false);

        foreach (self::$config as $key => $value) {
            $app['config']->set($key, $value);
        }
    }

    protected function defineDatabaseMigrations(): void
    {
        $vendor = dirname(__DIR__).'/vendor';

        $this->loadLaravelMigrations();
        $this->loadMigrationsFrom($vendor.'/laravel/passport/database/migrations');
        $this->loadMigrationsFrom($vendor.'/refactor-circus/roster/database/migrations');
        $this->loadMigrationsFrom($vendor.'/refactor-circus/keen/database/migrations');
        // Guardian's tables, without the upgrade from Roster's SSO and SCIM,
        // which this Roster never shipped.
        $this->loadMigrationsFrom(['--path' => array_values(array_filter(
            [...(array) glob($vendor.'/refactor-circus/guardian/database/migrations/*.php'), ...(array) glob($vendor.'/refactor-circus/guardian/database/migrations/roster/*.php')],
            fn (mixed $path): bool => is_string($path) && ! str_ends_with($path, '_upgrade_guardian_from_roster.php'),
        ))]);
    }

    protected function tearDown(): void
    {
        parent::tearDown();

        Passport::$scopes = [];
        Passport::useAccessTokenEntity(AccessToken::class);
    }

    /**
     * @return array{private: string, public: string}
     */
    private static function passportKeys(): array
    {
        if (self::$passportKeys !== null) {
            return self::$passportKeys;
        }

        $key = openssl_pkey_new(['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA]);
        $details = $key === false ? false : openssl_pkey_get_details($key);

        if ($key === false || $details === false || ! openssl_pkey_export($key, $private) || ! is_string($private) || ! is_string($details['key'] ?? null)) {
            throw new RuntimeException('Could not make an RSA key pair for Passport: '.openssl_error_string());
        }

        return self::$passportKeys = ['private' => $private, 'public' => $details['key']];
    }
}
