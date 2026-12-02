<?php

namespace Pantono\Authentication;

use Pantono\Authentication\Repository\UserAuthenticationRepository;
use Pantono\Hydrator\Hydrator;
use Pantono\Authentication\Model\User;
use Pantono\Authentication\Model\UserToken;
use Pantono\Authentication\Provider\AbstractAuthenticationProvider;
use Pantono\Authentication\Model\LoginProvider;
use Pantono\Authentication\Model\LoginProviderUser;
use Pantono\Hydrator\Locator\StaticLocator;
use Pantono\Utilities\RequestHelper;
use Pantono\Authentication\Model\LoginProviderType;
use Symfony\Component\HttpFoundation\Session\Session;
use Pantono\Authentication\Exception\TwoFactorAuthRequired;
use Pantono\Authentication\Model\UserTfaAttempt;
use Firebase\JWT\JWT;
use Pantono\Config\Config;
use Pantono\Contracts\Security\SecurityContextInterface;
use Pantono\Authentication\Model\UserPasswordReset;
use Pantono\Authentication\Event\PreUserPasswordResetSaveSaveEvent;
use Pantono\Authentication\Event\PostUserPasswordResetSaveSaveEvent;
use Symfony\Component\EventDispatcher\EventDispatcher;
use Pantono\Authentication\Exception\PasswordReset\PasswordResetAlreadyCompleted;
use Pantono\Authentication\Exception\PasswordReset\PasswordResetExpired;
use Pantono\Utilities\StringUtilities;
use Pantono\Authentication\Filter\PasswordResetFilter;
use Pantono\Authentication\Event\JwtAuthenticationDataEvent;
use Pantono\Authentication\Model\LoginOneTimeLink;
use Pantono\Authentication\Event\PreLoginOneTimeLinkEvent;
use Pantono\Authentication\Event\PostLoginOneTimeLinkEvent;
use Pantono\Authentication\Event\PostUserLoginEvent;
use Pantono\Authentication\Event\PostUserLogoutEvent;
use Pantono\Authentication\Event\PostTwoFactorLoginInitiatedEvent;

class UserAuthentication
{
    private UserAuthenticationRepository $repository;
    private Hydrator $hydrator;
    private Users $users;
    private Session $session;
    private Config $config;
    private SecurityContextInterface $securityContext;

    public const COOKIE_NAME = 'pnto-token';
    private EventDispatcher $dispatcher;

    public function __construct(
        UserAuthenticationRepository $repository,
        Hydrator                     $hydrator,
        Users                        $users,
        Session                      $session,
        Config                       $config,
        SecurityContextInterface     $securityContext,
        EventDispatcher              $dispatcher
    )
    {
        $this->repository = $repository;
        $this->hydrator = $hydrator;
        $this->users = $users;
        $this->session = $session;
        $this->config = $config;
        $this->securityContext = $securityContext;
        $this->dispatcher = $dispatcher;
    }

    public function getUserTokenById(int $id): ?UserToken
    {
        return $this->hydrator->hydrate(UserToken::class, $this->repository->getUserTokenById($id));
    }

    public function getUserTokenByToken(string $token): ?UserToken
    {
        return $this->hydrator->hydrate(UserToken::class, $this->repository->getUserTokenByToken($token));
    }

    public function getProviderTypeById(int $id): ?LoginProviderType
    {
        return $this->hydrator->hydrate(LoginProviderType::class, $this->repository->getProviderTypeById($id));
    }

    public function addSuccessfulLoginForUser(User $user, LoginProvider $provider, ?UserTfaAttempt $twoFactorAuthAttempt = null): void
    {
        $isTfa = $twoFactorAuthAttempt && $twoFactorAuthAttempt->isVerified();
        $this->session->migrate(true);
        $this->session->set('login_provider', $provider->getId());
        if ($user->isTfaEnabled() && !$isTfa) {
            $this->session->set('tfa_user_id', $user->getId());
            $this->addLogForProvider($provider, 'First stage login completed, Two factor auth required', $user->getId(), $this->session->getId());
            $this->dispatcher->dispatch(new PostTwoFactorLoginInitiatedEvent($this->session));
            throw new TwoFactorAuthRequired();
        }
        $this->session->set('user_id', $user->getId());
        $token = $this->addTokenForUser($user, new \DateTimeImmutable('+1 year'));
        $this->securityContext->set('user_token', $token);
        setcookie(self::COOKIE_NAME, $token->getToken(), $this->getTokenCookieOptions(time() + (3600 * 24 * 365)));
        if ($isTfa && $twoFactorAuthAttempt->isDummy() === false) {
            $this->session->set('tfa_attempt_id', $twoFactorAuthAttempt->getId());
            $this->addLogForProvider($provider, 'Successfully logged in with two factor auth', $user->getId(), $this->session->getId());
        }
        $event = new PostUserLoginEvent();
        $event->setUser($user);
        $event->setProvider($provider);
        $event->setTfaAttempt($twoFactorAuthAttempt);
        $event->setSession($this->session);
        $this->dispatcher->dispatch($event);
        $this->addLogForProvider($provider, 'Successfully logged in', $user->getId(), $this->session->getId());
    }

    public function processLogout(): void
    {
        setcookie(self::COOKIE_NAME, '', $this->getTokenCookieOptions(time() - 3600));
        $userId = $this->session->get('user_id');
        $loginProvider = $this->session->get('login_provider');
        $this->session->remove('user_id');
        $this->session->remove('login_provider');
        $this->session->remove('tfa_user_id');
        $this->session->migrate(true);
        if ($userId) {
            $provider = null;
            if ($loginProvider) {
                $provider = $this->getLoginProviderById($loginProvider);
            }
            if ($provider) {
                $this->addLogForProvider($provider, 'Logged out', $userId, $this->session->getId());;
            }
            $user = $this->users->getUserById($userId);
            if ($user) {
                $event = new PostUserLogoutEvent();
                $event->setUser($user);
                $event->setProvider($provider);
                $event->setSession($this->session);
                $this->dispatcher->dispatch($event);
            }
        }
    }

    /** @return array{expires: int, path: string, secure: bool, httponly: bool, samesite: 'Lax'|'Strict'|'None'} */
    private function getTokenCookieOptions(int $expires): array
    {
        $config = $this->config->getApplicationConfig();
        $secure = $config->getBooleanValue('session.cookie_secure', true);
        $sameSite = strtolower((string) $config->getValue('session.cookie_samesite', 'lax'));
        if (!in_array($sameSite, ['lax', 'strict', 'none'], true)) {
            throw new \InvalidArgumentException('Invalid session.cookie_samesite value');
        }
        if ($sameSite === 'none' && !$secure) {
            throw new \InvalidArgumentException('SameSite=None requires a secure cookie');
        }

        return [
            'expires' => $expires,
            'path' => '/',
            'secure' => $secure,
            'httponly' => true,
            'samesite' => match ($sameSite) {
                'strict' => 'Strict',
                'none' => 'None',
                default => 'Lax',
            },
        ];
    }

    public function getAuthenticationProvider(LoginProvider $loginProvider): AbstractAuthenticationProvider
    {
        if (!$loginProvider->getType()) {
            throw new \RuntimeException('Authentication provider does not exist');
        }
        $providerClass = $loginProvider->getType()->getProviderClass();
        if (!class_exists($providerClass)) {
            throw new \RuntimeException('Authentication provider does not exist');
        }
        $provider = StaticLocator::getLocator()->getClassAutoWire($providerClass);
        if (!$provider instanceof AbstractAuthenticationProvider) {
            throw new \RuntimeException('Authentication provider does not exist');
        }
        $provider->setAuthentication($this);
        $provider->setProviderConfig($loginProvider);
        $provider->setUsers($this->users);
        return $provider;
    }


    public function addTokenForUser(User $user, ?\DateTimeImmutable $expires = null, ?int $apiTokenId = null): UserToken
    {
        if ($expires === null) {
            $expires = new \DateTimeImmutable('+1 day');
        }
        $id = $user->getId();
        if ($id === null) {
            throw new \RuntimeException('User must be saved first');
        }
        $token = new UserToken();
        $token->setUser($user);
        $token->setUserId($id);
        $token->setDateCreated(new \DateTimeImmutable());
        $token->setToken($this->getAvailableToken($user, $expires));
        $token->setDateExpires($expires);
        $token->setApiTokenId($apiTokenId);
        $token->setDateLastUsed(new \DateTimeImmutable());
        $this->repository->saveToken($token);
        return $token;
    }

    private function getAvailableToken(User $user, ?\DateTimeInterface $expiry = null): string
    {
        if ($expiry === null) {
            $expiry = new \DateTimeImmutable('+1 day');
        }
        $event = new JwtAuthenticationDataEvent($user);
        $event->setData([
            'iss' => 'https://pantono.com',
            'aud' => 'https://pantono.com/aud',
            'sub' => $user->getId(),
            'iat' => (new \DateTime)->format('U'),
            'exp' => $expiry->format('U'),
            'roles' => $user->getPermissionList(),
            'name' => $user->getName(),
            'groups' => $user->getGroupNames()
        ]);
        $this->dispatcher->dispatch($event);
        return JWT::encode($event->getData(), $this->getJwtSecret(), 'HS256');
    }

    private function getAvailablePasswordResetTaken(): string
    {
        $token = $this->generateToken();
        while ($this->repository->getPasswordResetByToken($token)) {
            $token = $this->generateToken();
        }
        return $token;
    }

    private function generateToken(int $bytes = 50): string
    {
        return StringUtilities::generateUrlSafeToken($bytes);
    }

    public function getLoginProviderById(int $id): ?LoginProvider
    {
        return $this->hydrator->hydrate(LoginProvider::class, $this->repository->getSocialProviderById($id));
    }

    /**
     * @return LoginProviderUser[]
     */
    public function getUserProviderLogins(User $user): array
    {
        return $this->hydrator->hydrateSet(LoginProviderUser::class, $this->repository->getSocialLoginsForUser($user));
    }

    public function saveLoginProviderUser(LoginProviderUser $loginProviderUser): void
    {
        $this->repository->saveLoginProviderUser($loginProviderUser);
    }

    public function getUserByProviderLogin(LoginProvider $provider, string $userId): ?User
    {
        return $this->hydrator->hydrate(User::class, $this->repository->getUserByProviderLogin($provider, $userId));
    }

    public function updateTokenLastSeen(UserToken $token): void
    {
        $this->repository->updateTokenLastSeen($token);
    }

    public function addLogForProvider(?LoginProvider $provider, string $entry, ?int $userId = null, ?string $sessionId = null, array $data = []): void
    {
        $ipAddress = RequestHelper::getIp();
        $this->repository->addLogForProvider($provider, $entry, $ipAddress, $userId, $sessionId, $data);
    }

    public function getProviderFromSession(): ?LoginProvider
    {
        if ($this->session->has('login_provider') === false) {
            return null;
        }
        return $this->getLoginProviderById($this->session->get('login_provider'));
    }

    public function getLoginProviderUserById(int $id): ?LoginProviderUser
    {
        return $this->hydrator->hydrate(LoginProviderUser::class, $this->repository->getLoginProviderUserById($id));
    }

    public function getPasswordResetByToken(string $token): ?UserPasswordReset
    {
        $reset = $this->repository->getPasswordResetByToken($token);
        if ($reset === null && strpbrk($token, '%+=') !== false) {
            $reset = $this->repository->getPasswordResetByToken(urlencode(rawurldecode($token)));
        }
        return $this->hydrator->hydrate(UserPasswordReset::class, $reset);
    }

    public function getPasswordResetById(int $id): ?UserPasswordReset
    {
        return $this->hydrator->hydrate(UserpasswordReset::class, $this->repository->getPasswordResetById($id));
    }

    public function createPasswordResetForUser(User $user): UserPasswordReset
    {
        $reset = new UserPasswordReset();
        $reset->setUser($user);
        $reset->setDateCreated(new \DateTimeImmutable('now'));
        $reset->setToken($this->getAvailablePasswordResetTaken());
        $reset->setDateExpires(new \DateTime('+1 hour'));
        $reset->setCompleted(false);
        $this->savePasswordReset($reset);
        return $reset;
    }

    public function processPasswordReset(UserPasswordReset $passwordReset, string $newPassword): void
    {
        if ($passwordReset->isCompleted() === true) {
            throw new PasswordResetAlreadyCompleted('Password reset has already been completed');
        }

        if ($passwordReset->isExpired()) {
            throw new PasswordResetExpired('Password reset has expired');
        }
        if (!$passwordReset->getUser()) {
            throw new \RuntimeException('User does not exist on password reset');
        }
        $this->users->updateUserPassword($passwordReset->getUser(), $newPassword);
        $passwordReset->setCompleted(true);
        $this->savePasswordReset($passwordReset);
    }

    public function savePasswordReset(UserPasswordReset $passwordReset): void
    {
        $event = new PreUserPasswordResetSaveSaveEvent();
        $previous = $passwordReset->getId() ? $this->getPasswordResetById($passwordReset->getId()) : null;
        $event->setCurrent($passwordReset);
        $event->setPrevious($previous);
        $this->dispatcher->dispatch($event);

        $this->repository->savePasswordReset($passwordReset);

        $event = new PostUserPasswordResetSaveSaveEvent();
        $event->setCurrent($passwordReset);
        $event->setPrevious($previous);
        $this->dispatcher->dispatch($event);
    }

    private function getJwtSecret(): string
    {
        $secret = $this->config->getApplicationConfig()->getValue('jwt.secret');
        if (!$secret) {
            throw new \RuntimeException('JWT secret not set');
        }
        return $secret;
    }

    public function getPasswordResetsByFilter(PasswordResetFilter $filter): array
    {
        return $this->hydrator->hydrateSet(UserPasswordReset::class, $this->repository->getPasswordResetsByFilter($filter));
    }

    public function expirePreviousPasswordResets(UserPasswordReset $reset): void
    {
        $filter = new PasswordResetFilter();
        $filter->setUser($reset->getUser());
        $filter->setCompleted(false);
        $filter->setDateExpiresStart(new \DateTimeImmutable('now'));
        $filter->setPerPage(999999);
        foreach ($this->getPasswordResetsByFilter($filter) as $previousReset) {
            if ($previousReset->getId() === $reset->getId()) {
                continue;
            }
            $previousReset->setCompleted(true);
            $previousReset->setDateExpires(new \DateTimeImmutable('now'));
            $this->savePasswordReset($previousReset);
        }
    }

    public function getOneTimeLinkByToken(string $token): ?LoginOneTimeLink
    {
        return $this->hydrator->hydrate(LoginOneTimeLink::class, $this->repository->getOneTimeLinkByToken($token));
    }

    public function getActiveOneTimeLinkByToken(string $token): ?LoginOneTimeLink
    {
        return $this->hydrator->hydrate(LoginOneTimeLink::class, $this->repository->getActiveOneTimeLinkByToken($token));
    }

    public function getOneTimeLinkById(int $id): ?LoginOneTimeLink
    {
        return $this->hydrator->hydrate(LoginOneTimeLink::class, $this->repository->getOneTimeLinkById($id));
    }

    public function createOneTimeLinkForUser(User $user, \DateTimeInterface $expiry, string $codeGenerationMethod = 'link_code'): LoginOneTimeLink
    {
        $link = new LoginOneTimeLink();
        $link->setUser($user);
        $link->setDateCreated(new \DateTimeImmutable());
        $link->setDateExpires($expiry);
        if ($codeGenerationMethod === 'link_code') {
            $token = StringUtilities::generateUrlSafeToken(50);
            while ($this->getOneTimeLinkByToken($token) !== null) {
                $token = StringUtilities::generateUrlSafeToken(50);
            }
        } elseif ($codeGenerationMethod === 'user_input') {
            $token = strtoupper(StringUtilities::generateRandomString(6));
            while ($this->getActiveOneTimeLinkByToken($token) !== null) {
                $token = strtoupper(StringUtilities::generateRandomString(6));
            }
        } elseif ($codeGenerationMethod === 'user_input_number') {
            $token = StringUtilities::generateRandomNumberString(6);
            while ($this->getActiveOneTimeLinkByToken($token) !== null) {
                $token = StringUtilities::generateRandomNumberString(6);
            }
        } else {
            throw new \Exception('Invalid code generation method');
        }

        $link->setToken($token);
        $link->setDeleted(false);
        $this->repository->saveOneTimeLink($link);
        return $link;
    }

    public function saveOneTomeLink(LoginOneTimeLink $link): void
    {
        $previous = $link->getId() ? $this->getOneTimeLinkById($link->getId()) : null;
        $event = new PreLoginOneTimeLinkEvent();
        $event->setCurrent($link);
        $event->setPrevious($previous);
        $this->dispatcher->dispatch($event);

        $this->repository->saveOneTimeLink($link);

        $event = new PostLoginOneTimeLinkEvent();
        $event->setCurrent($link);
        $event->setPrevious($previous);
        $this->dispatcher->dispatch($event);
    }
}
