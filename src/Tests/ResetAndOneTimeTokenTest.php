<?php

namespace Pantono\Authentication\Tests;

use Doctrine\DBAL\DriverManager;
use Pantono\Authentication\Model\LoginOneTimeLink;
use Pantono\Authentication\Model\User;
use Pantono\Authentication\Model\UserPasswordReset;
use Pantono\Authentication\Repository\UserAuthenticationRepository;
use Pantono\Authentication\UserAuthentication;
use Pantono\Database\Adapter\Db;
use Pantono\Database\Query\PantonoQueryBuilder;
use Pantono\Hydrator\Hydrator;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class ResetAndOneTimeTokenTest extends TestCase
{
    private function authentication(UserAuthenticationRepository $repository, Hydrator $hydrator): UserAuthentication
    {
        $authentication = (new \ReflectionClass(UserAuthentication::class))->newInstanceWithoutConstructor();
        (new \ReflectionProperty(UserAuthentication::class, 'repository'))->setValue($authentication, $repository);
        (new \ReflectionProperty(UserAuthentication::class, 'hydrator'))->setValue($authentication, $hydrator);
        return $authentication;
    }

    public function testResetTokenIsUrlSafe(): void
    {
        $authentication = $this->authentication($this->createStub(UserAuthenticationRepository::class), $this->createStub(Hydrator::class));
        $method = new \ReflectionMethod(UserAuthentication::class, 'generateToken');
        for ($i = 0; $i < 20; $i++) {
            self::assertMatchesRegularExpression('/^[A-Za-z0-9_-]{67}$/', $method->invoke($authentication));
        }
    }

    public static function legacyTokens(): array
    {
        return [['A%2bb%2bc%3d'], ['A+b+c%3D'], ['A%2Bb%2Bc='], ['A+b+c=']];
    }

    #[DataProvider('legacyTokens')]
    public function testLegacyResetTokenNormalization(string $token): void
    {
        $repository = $this->createMock(UserAuthenticationRepository::class);
        $lookups = [];
        $repository->method('getPasswordResetByToken')->willReturnCallback(function (string $value) use (&$lookups): ?array {
            $lookups[] = $value;
            return $value === 'A%2Bb%2Bc%3D' ? ['id' => 1] : null;
        });
        $reset = new UserPasswordReset();
        $hydrator = $this->createStub(Hydrator::class);
        $hydrator->method('hydrate')->willReturnCallback(fn(string $class, ?array $row): ?object => $row === null ? null : $reset);
        self::assertSame($reset, $this->authentication($repository, $hydrator)->getPasswordResetByToken($token));
        self::assertSame([$token, 'A%2Bb%2Bc%3D'], $lookups);
    }

    public function testExactResetLookupDoesNotNormalize(): void
    {
        $repository = $this->createMock(UserAuthenticationRepository::class);
        $repository->expects(self::once())->method('getPasswordResetByToken')->with('A%2Bb%3D')->willReturn(['id' => 1]);
        $reset = new UserPasswordReset();
        $hydrator = $this->createStub(Hydrator::class);
        $hydrator->method('hydrate')->willReturn($reset);
        self::assertSame($reset, $this->authentication($repository, $hydrator)->getPasswordResetByToken('A%2Bb%3D'));
    }

    public static function methods(): array
    {
        return [['link_code'], ['user_input'], ['user_input_number']];
    }

    public function testActiveLinkQueryFiltersTokenAndExpiry(): void
    {
        $builder = new PantonoQueryBuilder(DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]));
        $db = $this->createMock(Db::class);
        $db->method('select')->willReturn($builder->select('uol.*'));
        $db->method('quoteTable')->willReturnCallback(fn(string $table): string => $table);
        $db->expects(self::once())->method('fetchRow')->willReturnCallback(function ($query): ?array {
            self::assertStringContainsString('uol.token = :token', $query->getSQL());
            self::assertStringContainsString('uol.date_expires > :date_expires', $query->getSQL());
            self::assertStringContainsString('uol.date_logged_in is null', $query->getSQL());
            self::assertSame('ABC123', $query->getParameter('token'));
            return null;
        });
        (new UserAuthenticationRepository($db))->getActiveOneTimeLinkByToken('ABC123');
    }

    #[DataProvider('methods')]
    public function testOneTimeCodesRetryCollisionsThenSave(string $method): void
    {
        $repository = $this->createMock(UserAuthenticationRepository::class);
        $calls = 0;
        $lookup = $method === 'link_code' ? 'getOneTimeLinkByToken' : 'getActiveOneTimeLinkByToken';
        $repository->method($lookup)->willReturnCallback(function () use (&$calls): ?array {
            if (++$calls > 2) {
                throw new \RuntimeException('Too many lookup attempts');
            }
            return $calls === 1 ? ['id' => 1] : null;
        });
        $repository->expects(self::once())->method('saveOneTimeLink');
        $hydrator = $this->createStub(Hydrator::class);
        $hydrator->method('hydrate')->willReturnCallback(fn(string $class, ?array $row): ?object => $row === null ? null : new LoginOneTimeLink());
        $link = $this->authentication($repository, $hydrator)->createOneTimeLinkForUser(new User(), new \DateTimeImmutable('+1 hour'), $method);
        self::assertSame(2, $calls);
        $pattern = match ($method) {
            'link_code' => '/^[A-Za-z0-9_-]{67}$/',
            'user_input' => '/^[A-Z0-9]{6}$/',
            default => '/^[0-9]{6}$/',
        };
        self::assertMatchesRegularExpression($pattern, $link->getToken());
    }
}