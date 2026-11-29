<?php

namespace Pantono\Authentication\Tests;

use Pantono\Authentication\Event\PostUserLoginEvent;
use Pantono\Authentication\Event\PostUserLogoutEvent;
use Pantono\Authentication\Event\PostTwoFactorLoginInitiatedEvent;
use Pantono\Authentication\Exception\TwoFactorAuthRequired;
use Pantono\Authentication\Model\LoginProvider;
use Pantono\Authentication\Model\User;
use Pantono\Authentication\Model\UserTfaAttempt;
use Pantono\Authentication\Model\UserToken;
use Pantono\Authentication\Repository\UserAuthenticationRepository;
use Pantono\Authentication\UserAuthentication;
use Pantono\Authentication\Users;
use Pantono\Config\Config;
use Pantono\Config\File;
use Pantono\Contracts\Security\SecurityContextInterface;
use Pantono\Hydrator\Hydrator;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;
use Symfony\Component\EventDispatcher\EventDispatcher;
use Symfony\Component\HttpFoundation\Session\Session;
use Symfony\Component\HttpFoundation\Session\Storage\MockArraySessionStorage;

#[RunTestsInSeparateProcesses]
#[PreserveGlobalState(false)]
class UserAuthenticationHardeningTest extends TestCase
{
    protected function setUp(): void
    {
        require_once __DIR__ . '/Support/CookieCapture.php';
        $GLOBALS['authentication_test_cookies'] = [];
    }

    public function testFirstFactorMigratesBeforePendingIdentityIsWritten(): void
    {
        $session = new RecordingSession();
        $session->set('guest', 'keep');
        $oldId = $session->getId();
        $session->operations = [];
        $user = $this->user(true);
        $dispatcher = new EventDispatcher();
        $eventSession = null;
        $dispatcher->addListener(PostTwoFactorLoginInitiatedEvent::class, function (PostTwoFactorLoginInitiatedEvent $event) use (&$eventSession): void {
            $eventSession = $event->getSession();
        });

        try {
            $this->authentication($session, [], $dispatcher)->addSuccessfulLoginForUser($user, $this->provider());
            self::fail('Two-factor authentication should be required');
        } catch (TwoFactorAuthRequired) {
            self::assertNotSame($oldId, $session->getId());
            self::assertSame(42, $session->get('tfa_user_id'));
            self::assertNull($session->get('user_id'));
            self::assertSame('keep', $session->get('guest'));
            self::assertSame($session, $eventSession);
            $this->assertMigrationBeforeWrite($session, 'tfa_user_id');
        }
    }

    public static function completedLoginCases(): array
    {
        return ['without two factor' => [false], 'with two factor' => [true]];
    }

    #[DataProvider('completedLoginCases')]
    public function testCompletedLoginsMigrateBeforeUserIdentityIsWritten(bool $twoFactor): void
    {
        $session = new RecordingSession();
        $session->set('guest', 'keep');
        $oldId = $session->getId();
        $session->operations = [];
        $attempt = null;
        if ($twoFactor) {
            $attempt = new UserTfaAttempt();
            $attempt->setVerified(true);
            $attempt->setDummy(true);
        }
        $dispatcher = new EventDispatcher();
        $eventSession = null;
        $dispatcher->addListener(PostUserLoginEvent::class, function (PostUserLoginEvent $event) use (&$eventSession): void {
            $eventSession = $event->getSession();
        });
        $this->authentication($session, [], $dispatcher)->addSuccessfulLoginForUser($this->user($twoFactor), $this->provider(), $attempt);

        self::assertNotSame($oldId, $session->getId());
        self::assertSame(42, $session->get('user_id'));
        self::assertSame('keep', $session->get('guest'));
        self::assertSame($session, $eventSession);
        $this->assertMigrationBeforeWrite($session, 'user_id');
    }

    public function testLogoutRemovesIdentityBeforeMigrationAndPreservesGuestData(): void
    {
        $session = new RecordingSession();
        foreach (['user_id' => 42, 'login_provider' => 7, 'tfa_user_id' => 42, 'guest' => 'keep'] as $key => $value) {
            $session->set($key, $value);
        }
        $oldId = $session->getId();
        $session->operations = [];
        $dispatcher = new EventDispatcher();
        $eventSession = null;
        $dispatcher->addListener(PostUserLogoutEvent::class, function (PostUserLogoutEvent $event) use (&$eventSession): void {
            $eventSession = $event->getSession();
        });
        $this->authentication($session, [], $dispatcher)->processLogout();

        self::assertNotSame($oldId, $session->getId());
        $migration = array_search('migrate:true', $session->operations, true);
        self::assertNotFalse($migration);
        foreach (['user_id', 'login_provider', 'tfa_user_id'] as $key) {
            self::assertFalse($session->has($key));
            $removal = array_search('remove:' . $key, $session->operations, true);
            self::assertNotFalse($removal);
            self::assertLessThan($migration, $removal);
        }
        self::assertSame('keep', $session->get('guest'));
        self::assertSame($session, $eventSession);
    }

    public function testAnonymousLogoutAlsoMigrates(): void
    {
        $session = new RecordingSession();
        $session->set('guest', 'keep');
        $oldId = $session->getId();
        $session->operations = [];
        $this->authentication($session)->processLogout();
        self::assertNotSame($oldId, $session->getId());
        self::assertContains('migrate:true', $session->operations);
        self::assertSame('keep', $session->get('guest'));
    }

    public static function cookieCases(): array
    {
        return [
            'defaults' => [[], true, 'lax'],
            'overrides' => [['session' => ['cookie_secure' => 'false', 'cookie_samesite' => 'strict']], false, 'strict'],
        ];
    }

    #[DataProvider('cookieCases')]
    public function testTokenCookieSetAndClearUseMatchingDefaultsAndOverrides(array $config, bool $secure, string $sameSite): void
    {
        $GLOBALS['authentication_test_cookies'] = [];
        $session = new RecordingSession();
        $auth = $this->authentication($session, $config);
        $auth->addSuccessfulLoginForUser($this->user(false), $this->provider());
        $auth->processLogout();
        $cookies = $GLOBALS['authentication_test_cookies'];
        self::assertCount(2, $cookies);
        self::assertSame(UserAuthentication::COOKIE_NAME, $cookies[0][0]);
        self::assertSame('test-token', $cookies[0][1]);
        self::assertSame(UserAuthentication::COOKIE_NAME, $cookies[1][0]);
        self::assertSame('', $cookies[1][1]);
        self::assertCount(1, $cookies[0][2], 'Use the setcookie options-array form');
        self::assertCount(1, $cookies[1][2], 'Use the setcookie options-array form');
        $set = $cookies[0][2][0];
        $clear = $cookies[1][2][0];
        self::assertIsArray($set);
        self::assertIsArray($clear);
        self::assertGreaterThan(time(), $set['expires']);
        self::assertLessThan(time(), $clear['expires']);
        unset($set['expires'], $clear['expires']);
        self::assertSame($set, $clear);
        self::assertSame('/', $set['path']);
        self::assertSame($secure, $set['secure']);
        self::assertTrue($set['httponly']);
        self::assertSame($sameSite, strtolower($set['samesite']));
    }

    private function assertMigrationBeforeWrite(RecordingSession $session, string $key): void
    {
        $migration = array_search('migrate:true', $session->operations, true);
        $write = array_search('set:' . $key, $session->operations, true);
        self::assertNotFalse($migration);
        self::assertNotFalse($write);
        self::assertLessThan($write, $migration);
    }

    private function authentication(RecordingSession $session, array $settings = [], ?EventDispatcher $dispatcher = null): UserAuthentication
    {
        $config = $this->createMock(Config::class);
        $config->method('getApplicationConfig')->willReturn(new File($settings));
        $users = $this->createMock(Users::class);
        $users->method('getUserById')->willReturn($this->user(false));
        $auth = $this->getMockBuilder(UserAuthentication::class)
            ->setConstructorArgs([$this->createMock(UserAuthenticationRepository::class), $this->createMock(Hydrator::class), $users, $session, $config, $this->createMock(SecurityContextInterface::class), $dispatcher ?? new EventDispatcher()])
            ->onlyMethods(['addTokenForUser', 'addLogForProvider', 'getLoginProviderById'])
            ->getMock();
        $token = new UserToken();
        $token->setToken('test-token');
        $auth->method('addTokenForUser')->willReturn($token);
        $auth->method('getLoginProviderById')->willReturn($this->provider());
        return $auth;
    }

    private function user(bool $twoFactor): User
    {
        $user = new User();
        $user->setId(42);
        $user->setTfaEnabled($twoFactor);
        return $user;
    }

    private function provider(): LoginProvider
    {
        $provider = new LoginProvider();
        $provider->setId(7);
        return $provider;
    }
}

class RecordingSession extends Session
{
    public array $operations = [];

    public function __construct()
    {
        parent::__construct(new MockArraySessionStorage());
        $this->start();
    }

    public function migrate(bool $destroy = false, ?int $lifetime = null): bool
    {
        $this->operations[] = 'migrate:' . ($destroy ? 'true' : 'false');
        return parent::migrate($destroy, $lifetime);
    }

    public function set(string $name, mixed $value): void
    {
        $this->operations[] = 'set:' . $name;
        parent::set($name, $value);
    }

    public function remove(string $name): mixed
    {
        $this->operations[] = 'remove:' . $name;
        return parent::remove($name);
    }
}