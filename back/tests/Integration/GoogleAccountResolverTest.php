<?php

declare(strict_types=1);

namespace SymSvel\Module\GoogleLogin\Tests\Integration;

use Doctrine\DBAL\Connection;
use Composer\InstalledVersions;
use Psr\Log\NullLogger;
use SymSvel\Module\Documents\DocumentService;
use SymSvel\Module\Documents\Persistence\DocumentRepository;
use SymSvel\Module\Documents\Storage\StorageOperatorInterface;
use SymSvel\Module\Documents\Storage\StorageUrlResolver;
use SymSvel\Module\Users\Service\UserAvatarRelations;
use SymSvel\Module\GoogleLogin\Tests\Support\IsolatedDatabase;
use Doctrine\DBAL\Schema\Schema;
use Doctrine\ORM\EntityManager;
use Doctrine\ORM\ORMSetup;
use Doctrine\ORM\Tools\SchemaTool;
use Doctrine\Persistence\ManagerRegistry;
use DoctrineMigrations\Version20261129103901;
use DoctrineMigrations\Version20261129104001;
use PHPUnit\Framework\TestCase;
use SymSvel\Module\Auth\Identity\TransactionalPrincipalStatus;
use SymSvel\Module\Auth\Identity\AppCredentialConfirmation;
use SymSvel\Module\Auth\Identity\AuthenticatedTokenResolver;
use SymSvel\Module\Auth\Identity\ContextIdentityProvider;
use SymSvel\Module\Auth\Identity\PasswordResetLimiter;
use SymSvel\Module\Auth\Identity\AppFactorConfirmation;
use SymSvel\Module\Auth\Identity\SecondFactorChallenge;
use SymSvel\Module\Auth\Identity\SecondFactorVerified;
use SymSvel\Module\Auth\Schema\AuthTokenSchema;
use SymSvel\Module\Auth\Schema\PasswordResetLimitSchema;
use SymSvel\Module\Auth\Token\TokenIssuer;
use SymSvel\Module\Auth\Token\TokenFactory;
use SymSvel\Module\Auth\Token\AccessTokenVerifier;
use SymSvel\Module\Users\Auth\UserIdentityProvider;
use SymSvel\Module\GoogleLogin\Identity\GoogleProfile;
use SymSvel\Module\Auth\Token\DbalTokenStore;
use SymSvel\Module\Auth\Token\TokenSessionRevoker;
use SymSvel\Module\Auth\Token\TokenSubject;
use SymSvel\Module\GoogleLogin\Authorization\GoogleAttemptStore;
use SymSvel\Module\GoogleLogin\Identity\GoogleAccountResolver;
use SymSvel\Module\GoogleLogin\Identity\GoogleIdentityStore;
use SymSvel\Module\GoogleLogin\Identity\GoogleSecurityContributor;
use SymSvel\Module\GoogleLogin\Oidc\GoogleIdentity;
use SymSvel\Module\GoogleLogin\Identity\GoogleExternalProvider;
use SymSvel\Module\GoogleLogin\Oidc\GoogleOidcClient;
use SymSvel\Module\GoogleLogin\Oidc\GoogleSignatureVerifier;
use SymSvel\Module\GoogleLogin\Settings\GoogleLoginSettings;
use SymSvel\Module\GoogleLogin\Settings\GoogleLoginSettingProvider;
use SymSvel\Module\Settings\Entity\Setting;
use SymSvel\Module\Settings\Repository\SettingRepository;
use SymSvel\Module\Settings\Service\SettingManager;
use SymSvel\Module\Settings\Service\SettingRegistry;
use SymSvel\Module\Settings\Service\SettingKeyQualifier;
use SymSvel\Module\Settings\Service\SettingSecretCipher;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;
use SymSvel\Module\Users\Auth\UserPasswordResetIdentity;
use SymSvel\Module\Users\Service\UserAdministration;

use SymSvel\Module\Auth\Browser\TrustedAppOrigin;
use SymSvel\Module\Auth\Controller\AppBrowserSessionController;
use SymSvel\Module\Auth\Identity\ExternalAppLogin;
use SymSvel\Module\Auth\Identity\ExternalAppProviders;
use SymSvel\Module\Auth\Identity\PasswordLogin;
use SymSvel\Module\Auth\Token\RefreshTokenGuard;
use SymSvel\Module\Auth\Token\TokenLogout;
use SymSvel\Module\Auth\Token\TokenRotation;
use SymSvel\Module\GoogleLogin\Controller\GoogleLoginController;
use SymSvel\Module\TwoFactor\Service\RecoveryCodeService;
use SymSvel\Module\TwoFactor\Service\SecretCipher;
use SymSvel\Module\TwoFactor\Service\TotpService;
use SymSvel\Module\TwoFactor\Service\TwoFactorManager;
use SymSvel\Module\TwoFactor\Service\TwoFactorSettingDefinitionProvider;
use SymSvel\Module\Users\Entity\User;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\JsonResponse;

final class GoogleAccountResolverTest extends TestCase
{
    private Connection $db;
    private ?IsolatedDatabase $database = null;
    private GoogleIdentityStore $identities;
    private GoogleAccountResolver $resolver;
    private UserAdministration $users;
    private UserAvatarRelations $avatars;
    private UserPasswordResetIdentity $mailboxes;
    private \DateTimeImmutable $now;

    protected function setUp(): void
    {
        $this->database = IsolatedDatabase::open();
        $this->db = $this->database->connection;
        $schema = new Schema();
        AuthTokenSchema::apply($schema);
        PasswordResetLimitSchema::apply($schema);
        $documentsPath = InstalledVersions::getInstallPath('symsvel-framework/module-documents');
        foreach (['20261202120000', '20261202140000'] as $version) {
            require_once $documentsPath.'/Migration/Version'.$version.'.php';
            $class = 'DoctrineMigrations\\Version'.$version;
            (new $class($this->db, new NullLogger()))->up($schema);
        }
        foreach (['20200101000230', '20261115000002', '20261117000002', '20261127134501', '20261128101501', '20261203160000'] as $version) {
            require_once dirname(__DIR__, 3).'/vendor/symsvel-framework/module-users/Migration/Version'.$version.'.php';
            $class = 'DoctrineMigrations\\Version'.$version;
            (new $class($this->db, new \Psr\Log\NullLogger()))->up($schema);
        }
        foreach (['20261129103901', '20261129104001', '20261129112001'] as $version) {
            require_once dirname(__DIR__, 3).'/Migration/Version'.$version.'.php';
            $class = 'DoctrineMigrations\\Version'.$version;
            (new $class($this->db, new \Psr\Log\NullLogger()))->up($schema);
        }
        foreach ($schema->toSql($this->db->getDatabasePlatform()) as $sql) $this->db->executeStatement($sql);
        $storage = $this->createMock(StorageOperatorInterface::class);
        $storage->expects(self::never())->method('delete');
        $this->avatars = new UserAvatarRelations($this->db, new DocumentService(
            new DocumentRepository($this->db), $storage,
            new StorageUrlResolver('', backendOrigin: 'https://api.example.test'),
        ));
        $this->users = new UserAdministration($this->db, new TokenSessionRevoker(new DbalTokenStore($this->db)), $this->avatars, new NullLogger());
        $this->mailboxes = new UserPasswordResetIdentity($this->db);
        $status = new class($this->db) implements TransactionalPrincipalStatus {
            public function __construct(private Connection $db) {}
            public function isActive(TokenSubject $subject): bool {
                return $subject->context === 'app' && $this->db->fetchOne('SELECT id FROM symsvel_users WHERE id = ? AND enabled = ? AND email_verified_at IS NOT NULL AND anonymized_at IS NULL', [$subject->id, true], [\Doctrine\DBAL\ParameterType::INTEGER, \Doctrine\DBAL\ParameterType::BOOLEAN]) !== false;
            }
            public function lockActive(TokenSubject $subject): bool {
                if (!$this->db->isTransactionActive()) throw new \LogicException('Missing owner transaction.');
                if ($subject->context !== 'app') return false;
                if ($this->db->getDatabasePlatform() instanceof \Doctrine\DBAL\Platforms\SQLitePlatform) {
                    $this->db->executeStatement('UPDATE symsvel_users SET id = id WHERE id = ?', [$subject->id]);
                    return $this->isActive($subject);
                }
                return $this->db->fetchOne('SELECT id FROM symsvel_users WHERE id = ? AND enabled = ? AND email_verified_at IS NOT NULL AND anonymized_at IS NULL FOR UPDATE',
                    [$subject->id, true], [\Doctrine\DBAL\ParameterType::INTEGER, \Doctrine\DBAL\ParameterType::BOOLEAN]) !== false;
            }
        };
        $this->identities = new GoogleIdentityStore($this->db);
        $this->resolver = new GoogleAccountResolver($this->db, $this->identities, $this->users, $this->mailboxes, $status);
        $this->now = new \DateTimeImmutable('2026-11-29T09:40:00Z');
    }

    protected function tearDown(): void
    {
        $this->database?->close();
    }

    private function identity(string $sub, string $email): GoogleIdentity
    {
        return GoogleIdentity::fromVerifiedClaims(['iss' => 'https://accounts.google.com', 'aud' => 'client', 'nonce' => 'nonce',
            'iat' => $this->now->getTimestamp(), 'exp' => $this->now->getTimestamp() + 3600, 'sub' => $sub,
            'email' => $email, 'email_verified' => true], 'client', 'nonce', $this->now);
    }

    private function login(GoogleIdentity $identity, bool $registration = true, bool $config = true): ?TokenSubject
    {
        return $this->resolver->resolve($identity, $registration, $this->now, static fn (): bool => $config);
    }

    public function testNewAccountAndStableSubjectWithoutImplicitEmailLink(): void
    {
        $identity = $this->identity('A', 'first@gmail.com');
        self::assertNull($this->login($identity, false));
        self::assertNull($this->login($identity, true, false));
        self::assertNull($this->login($this->identity('external', 'person@example.test')));
        $subject = $this->login($identity);
        self::assertNotNull($subject);
        $row = $this->db->fetchAssociative('SELECT * FROM symsvel_users WHERE id = ?', [$subject->id]);
        self::assertNotNull($row['email_verified_at']);
        self::assertSame(User::EXTERNAL_PENDING_PASSWORD, $row['password_hash']);
        self::assertFalse(password_verify(User::EXTERNAL_PENDING_PASSWORD, $row['password_hash']));
        self::assertEquals($subject, $this->login($this->identity('A', 'changed@gmail.com'), false));
        self::assertNull($this->login($this->identity('B', 'first@gmail.com')));
        self::assertSame(1, (int) $this->db->fetchOne('SELECT COUNT(*) FROM symsvel_users'));
        self::assertSame('first@gmail.com', $this->db->fetchOne('SELECT email FROM symsvel_users WHERE id = ?', [$subject->id]));
        self::assertNotSame('A', $this->db->fetchOne('SELECT subject_hash FROM symsvel_google_login_identities'));
        $this->db->update('symsvel_users', ['enabled' => false], ['id' => $subject->id], ['enabled' => \Doctrine\DBAL\ParameterType::BOOLEAN]);
        self::assertNull($this->login($identity));
        $this->db->update('symsvel_users', ['enabled' => true, 'anonymized_at' => '2026-11-29 00:00:00'], ['id' => $subject->id], ['enabled' => \Doctrine\DBAL\ParameterType::BOOLEAN]);
        self::assertNull($this->login($identity));
    }

    public function testExplicitAssociationRequiresActiveAccountAndAuthorization(): void
    {
        $id = $this->users->create('existing@gmail.com', 'local-password-123!', $this->now);
        $subject = new TokenSubject('app', $id);
        $identity = $this->identity('A', 'existing@gmail.com');
        self::assertNull($this->login($identity));
        self::assertFalse($this->resolver->associate($identity, $subject, $this->now, static fn () => true));
        self::assertTrue($this->mailboxes->confirmEmail($subject, hash('sha256', 'existing@gmail.com'), $this->now));
        self::assertNull($this->login($identity));
        self::assertFalse($this->resolver->associate($identity, new TokenSubject('bo', $id), $this->now, static fn () => true));
        self::assertFalse($this->resolver->associate($identity, $subject, $this->now, static fn () => false));
        self::assertTrue($this->resolver->associate($identity, $subject, $this->now, static fn () => true));
        self::assertEquals($subject, $this->login($identity));
        self::assertFalse($this->resolver->associate($this->identity('B', 'other@gmail.com'), $subject, $this->now, static fn () => true));
        $other = $this->login($this->identity('B', 'other@gmail.com'));
        self::assertNotNull($other);
        self::assertFalse($this->resolver->associate($identity, $other, $this->now, static fn () => true));
    }

    public function testErasureAndPhysicalDeleteCascade(): void
    {
        $subject = $this->login($this->identity('A', 'first@gmail.com'));
        $other = $this->login($this->identity('B', 'second@gmail.com'));
        self::assertNotNull($subject);
        self::assertNotNull($other);
        $attempts = new GoogleAttemptStore($this->db, str_repeat('s', 32));
        self::assertNotNull($attempts->start(str_repeat('a', 43), str_repeat('b', 64), '127.0.0.1', $this->now, 'link', $subject->id));
        self::assertNotNull($attempts->start(str_repeat('a', 43), str_repeat('b', 64), '::1', $this->now, 'link', $other->id));
        $contributor = new GoogleSecurityContributor($this->db);
        $this->db->transactional(function () use ($contributor, $subject): void {
            $contributor->eraseAppPrincipal($subject->id);
        });
        self::assertFalse($this->identities->hasIdentity($subject->id));
        self::assertTrue($this->identities->hasIdentity($other->id));
        self::assertSame(1, (int) $this->db->fetchOne('SELECT COUNT(*) FROM symsvel_google_login_attempts'));
        $this->db->delete('symsvel_users', ['id' => $other->id]);
        self::assertSame(0, (int) $this->db->fetchOne('SELECT COUNT(*) FROM symsvel_google_login_identities'));
        self::assertSame(0, (int) $this->db->fetchOne('SELECT COUNT(*) FROM symsvel_google_login_attempts'));
        $this->expectException(\LogicException::class);
        $contributor->eraseAppPrincipal($subject->id);
    }

    public function testGrantBindingSharesAccountTransactionAndExpires(): void
    {
        $attempts = new GoogleAttemptStore($this->db, str_repeat('s', 32));
        $proof = str_repeat('p', 43);
        $config = str_repeat('c', 64);
        $attempt = $attempts->start($proof, $config, '127.0.0.1', $this->now);
        self::assertNotNull($attempt);
        $state = $attempt->authorization->state;
        self::assertNotNull($attempts->consume($state, $proof, $config, $this->now));
        $identity = $this->identity('A', 'new@gmail.com');
        $hash = GoogleIdentityStore::key($identity);
        self::assertNull($this->resolver->resolve($identity, true, $this->now, static fn () => true, static fn () => false));
        self::assertSame(0, (int) $this->db->fetchOne('SELECT COUNT(*) FROM symsvel_users'));
        $reference = null;
        $subject = $this->resolver->resolve($identity, true, $this->now, static fn () => true,
            function (TokenSubject $subject) use ($attempts, $state, $config, $hash, &$reference): bool {
                $reference = $attempts->bindGrant($state, $config, $subject->id, $hash, $this->now);
                return $reference !== null;
            });
        self::assertNotNull($subject);
        self::assertNotNull($reference);
        self::assertNotSame($state, $reference);
        self::assertNull($attempts->consume($state, $proof, $config, $this->now));
        $this->db->transactional(function () use ($attempts, $subject, $reference, $config, $hash, $state): void {
            self::assertSame($hash, $attempts->grantIdentity($reference, $subject->id, $config, $this->now));
            self::assertNull($attempts->grantIdentity($reference, $subject->id + 1, $config, $this->now));
            self::assertNull($attempts->grantIdentity($reference, $subject->id, str_repeat('d', 64), $this->now));
            self::assertNull($attempts->grantIdentity($reference, $subject->id, $config, $this->now->modify('+300 seconds')));
            self::assertNull($attempts->bindGrant($state, $config, $subject->id, $hash, $this->now));
            (new GoogleSecurityContributor($this->db))->eraseAppPrincipal($subject->id);
            self::assertNull($attempts->grantIdentity($reference, $subject->id, $config, $this->now));
        });
    }

    public function testPersistedRevisionPreventsOldAttemptAndGrantRevival(): void
    {
        $configuration = ORMSetup::createAttributeMetadataConfiguration(
            paths: [dirname((new \ReflectionClass(Setting::class))->getFileName())],
            isDevMode: true,
        );
        $configuration->enableNativeLazyObjects(true);
        $em = new EntityManager($this->db, $configuration);
        (new SchemaTool($em))->createSchema([$em->getClassMetadata(Setting::class)]);
        $doctrine = $this->createMock(ManagerRegistry::class);
        $doctrine->method('getManagerForClass')->willReturn($em);
        $registry = new SettingRegistry([]);
        $registry->registerOwned(new GoogleLoginSettingProvider(), 'google-login', new SettingKeyQualifier());
        $manager = new SettingManager($registry, new SettingRepository($doctrine), $em, new SettingSecretCipher('settings-fixture-secret'));
        $settings = new GoogleLoginSettings($manager, 'prod', 'https://app.example.test');
        self::assertNull($settings->current());
        foreach (['enabled' => '1', 'client_id' => '123-abc.apps.googleusercontent.com', 'client_secret' => 'test-secret', 'registration_enabled' => '1'] as $key => $value) {
            $manager->set('google-login.'.$key, $value);
        }
        $manager->flush();
        $initial = $settings->current();
        self::assertNotNull($initial);
        $attempts = new GoogleAttemptStore($this->db, str_repeat('s', 32));
        $proof = str_repeat('p', 43);
        $attempt = $attempts->start($proof, $initial->fingerprint(), '127.0.0.1', $this->now);
        self::assertNotNull($attempt);
        $pending = $attempts->start($proof, $initial->fingerprint(), '127.0.0.2', $this->now);
        self::assertNotNull($pending);
        $verifier = new class implements GoogleSignatureVerifier {
            public array $claims = [];
            public function verify(string $jwt, string $clientId): ?array { return $this->claims; }
        };
        $verifier->claims = ['iss' => 'https://accounts.google.com', 'aud' => $initial->clientId,
            'nonce' => $attempt->authorization->nonce, 'sub' => 'google-fixture',
            'iat' => $this->now->getTimestamp(), 'exp' => $this->now->getTimestamp() + 3600,
            'email' => 'revision@gmail.com', 'email_verified' => true];
        $http = new MockHttpClient(new MockResponse('{"id_token":"fixture-token"}'));
        $provider = new GoogleExternalProvider($settings, $attempts, new GoogleOidcClient($http, $verifier), $this->resolver, $this->identities);
        $grant = $provider->redeem('code', $attempt->authorization->state, $proof, $this->now);
        self::assertNotNull($grant);
        $allowed = fn (): bool => $this->db->transactional(fn (): bool => $provider->allows($grant->subject, $grant->reference, $this->now));
        self::assertTrue($allowed());
        $manager->set('google-login.enabled', '0');
        $manager->flush();
        self::assertNull($settings->current());
        $manager->set('google-login.enabled', '1');
        $manager->flush();
        $restored = $settings->current();
        self::assertNotNull($restored);
        self::assertNotSame($initial->fingerprint(), $restored->fingerprint());
        self::assertFalse($allowed());
        self::assertNull($provider->redeem('code', $pending->authorization->state, $proof, $this->now));
        self::assertSame(1, (int) $this->db->fetchOne('SELECT COUNT(*) FROM symsvel_users'));
        self::assertSame(1, $http->getRequestsCount(), 'Old attempts must be rejected before network exchange.');
        $manager->set('google-login.enabled', '1');
        $manager->flush();
        self::assertSame($restored->fingerprint(), $settings->current()?->fingerprint());
    }

    public function testProfileLinkAndUnlinkRequireLocalCredentialsAndNeverIssueSession(): void
    {
        $configuration = ORMSetup::createAttributeMetadataConfiguration(
            paths: [dirname((new \ReflectionClass(Setting::class))->getFileName())], isDevMode: true,
        );
        $configuration->enableNativeLazyObjects(true);
        $em = new EntityManager($this->db, $configuration);
        (new SchemaTool($em))->createSchema([$em->getClassMetadata(Setting::class)]);
        $doctrine = $this->createMock(ManagerRegistry::class);
        $doctrine->method('getManagerForClass')->willReturn($em);
        $registry = new SettingRegistry([]);
        $registry->registerOwned(new GoogleLoginSettingProvider(), 'google-login', new SettingKeyQualifier());
        $manager = new SettingManager($registry, new SettingRepository($doctrine), $em, new SettingSecretCipher('settings-fixture-secret'));
        foreach (['enabled' => '1', 'client_id' => '123-abc.apps.googleusercontent.com', 'client_secret' => 'test-secret', 'registration_enabled' => '1'] as $key => $value) {
            $manager->set('google-login.'.$key, $value);
        }
        $manager->flush();
        $settings = new GoogleLoginSettings($manager, 'prod', 'https://app.example.test');
        $config = $settings->current();
        $id = $this->users->create('local@gmail.com', 'local-password', $this->now);
        $subject = new TokenSubject('app', $id);
        self::assertTrue($this->mailboxes->confirmEmail($subject, hash('sha256', 'local@gmail.com'), $this->now));
        $other = $this->login($this->identity('other', 'other@gmail.com'));
        self::assertNotNull($other);
        // Actual Users password adapter, without its ORM identity map.
        $owner = new UserIdentityProvider($em);
        $owners = new ContextIdentityProvider([$owner]);
        $tokens = new DbalTokenStore($this->db);
        $access = new AccessTokenVerifier($tokens);
        $factor = new class implements AppFactorConfirmation {
            public function begin(TokenSubject $subject, \DateTimeImmutable $now): ?SecondFactorChallenge { throw new \LogicException('No login.'); }
            public function complete(string $context, string $challenge, string $code, \DateTimeImmutable $now): ?SecondFactorVerified { throw new \LogicException('No login.'); }
            public function confirmAppFactor(TokenSubject $subject, ?string $code, \DateTimeImmutable $now): bool { return $code === '123456'; }
        };
        $confirmation = new AppCredentialConfirmation($access, $tokens, $owners,
            new PasswordResetLimiter($this->db, str_repeat('k', 32)), [$factor]);
        // Use the existing active-owner fixture for preflight; real Users is used under the mutation lock.
        $status = new class($this->db) implements \SymSvel\Module\Auth\Identity\PrincipalStatus {
            public function __construct(private Connection $db) {}
            public function isActive(TokenSubject $subject): bool {
                return $subject->context === 'app' && $this->db->fetchOne('SELECT id FROM symsvel_users WHERE id = ? AND enabled = ? AND email_verified_at IS NOT NULL AND anonymized_at IS NULL', [$subject->id, true], [\Doctrine\DBAL\ParameterType::INTEGER, \Doctrine\DBAL\ParameterType::BOOLEAN]) !== false;
            }
        };
        $attempts = new GoogleAttemptStore($this->db, str_repeat('s', 32));
        $verifier = new class implements GoogleSignatureVerifier {
            public array $claims = [];
            public function verify(string $jwt, string $clientId): ?array { return $this->claims; }
        };
        $http = new MockHttpClient(static fn () => new MockResponse('{"id_token":"fixture"}'));
        $profile = new GoogleProfile(new AuthenticatedTokenResolver($access, $status), $confirmation, $tokens, $settings,
            $attempts, new GoogleOidcClient($http, $verifier), $this->resolver, $this->identities, new GoogleSecurityContributor($this->db));
        $issuer = new TokenIssuer($tokens, new TokenFactory());
        $session = $issuer->issue($subject, $this->now)->access->raw;
        $otherSession = $issuer->issue($other, $this->now)->access->raw;
        $proof = str_repeat('p', 43);
        $ip = '127.0.0.1';
        $start = function (\DateTimeImmutable $at) use ($profile, $session, $proof, $ip, $verifier, $config): string {
            $url = $profile->start($session, $proof, $ip, $at);
            self::assertNotNull($url);
            parse_str((string) parse_url($url, PHP_URL_QUERY), $query);
            $verifier->claims = ['iss' => 'https://accounts.google.com', 'aud' => $config->clientId, 'nonce' => $query['nonce'],
                'sub' => 'linked-google', 'iat' => $at->getTimestamp(), 'exp' => $at->getTimestamp() + 3600,
                'email' => 'unrelated@example.test', 'email_verified' => true];
            return $query['state'];
        };
        self::assertSame(['enabled' => true, 'linked' => false], $profile->status($session, $this->now));
        $state = $start($this->now);
        self::assertFalse($profile->complete($otherSession, 'code', $state, $proof, 'local-password', '123456', $ip, $this->now));
        self::assertSame(0, $http->getRequestsCount());
        self::assertFalse($profile->complete($session, 'code', $state, $proof, 'wrong', '123456', $ip, $this->now));
        self::assertFalse($this->identities->hasIdentity($id));
        $later = $this->now->modify('+30 seconds');
        self::assertFalse($profile->complete($session, 'code', $state, $proof, 'local-password', '123456', $ip, $later));
        $state = $start($later);
        self::assertFalse($profile->complete($session, 'code', $state, $proof, 'local-password', null, $ip, $later));
        $later = $later->modify('+30 seconds');
        $state = $start($later);
        self::assertTrue($profile->complete($session, 'code', $state, $proof, 'local-password', '123456', $ip, $later));
        self::assertTrue($this->identities->hasIdentity($id));
        self::assertSame(['enabled' => true, 'linked' => true], $profile->status($session, $later));
        self::assertSame('local@gmail.com', $this->db->fetchOne('SELECT email FROM symsvel_users WHERE id = ?', [$id]));
        self::assertSame(2, (int) $this->db->fetchOne('SELECT COUNT(*) FROM symsvel_auth_access_tokens'));
        $manager->set('google-login.enabled', '0');
        $manager->flush();
        $later = $later->modify('+30 seconds');
        self::assertFalse($profile->unlink($session, 'wrong', '123456', $ip, $later));
        self::assertTrue($this->identities->hasIdentity($id));
        $later = $later->modify('+30 seconds');
        self::assertTrue($profile->unlink($session, 'local-password', '123456', $ip, $later));
        self::assertFalse($this->identities->hasIdentity($id));
        self::assertTrue($this->identities->hasIdentity($other->id));
        self::assertNull($access->verify($session, 'app', $later));
        self::assertNotNull($access->verify($otherSession, 'app', $later));
        self::assertSame(0, (int) $this->db->fetchOne('SELECT COUNT(*) FROM symsvel_google_login_attempts WHERE user_id = ?', [$id]));
    }

    private function realTwoFactorServices(bool $withGdpr = false): array
    {
        $schema = new Schema();
        foreach (['20200101000900', '20261129110001'] as $version) {
            require_once dirname(__DIR__, 3).'/vendor/symsvel-framework/module-two-factor/Migration/Version'.$version.'.php';
            $class = 'DoctrineMigrations\\Version'.$version;
            (new $class($this->db, new \Psr\Log\NullLogger()))->up($schema);
        }
        foreach ($schema->toSql($this->db->getDatabasePlatform()) as $sql) $this->db->executeStatement($sql);

        $metadata = ORMSetup::createAttributeMetadataConfiguration(
            paths: [dirname((new \ReflectionClass(Setting::class))->getFileName()), dirname((new \ReflectionClass(User::class))->getFileName())],
            isDevMode: true,
        );
        $metadata->enableNativeLazyObjects(true);
        $em = new EntityManager($this->db, $metadata);
        (new SchemaTool($em))->createSchema([$em->getClassMetadata(Setting::class)]);
        $doctrine = $this->createMock(ManagerRegistry::class);
        $doctrine->method('getManagerForClass')->willReturn($em);
        $registry = new SettingRegistry([]);
        $registry->registerOwned(new GoogleLoginSettingProvider(), 'google-login', new SettingKeyQualifier());
        $registry->registerOwned(new TwoFactorSettingDefinitionProvider(), 'two-factor', new SettingKeyQualifier());
        $requirements = null;
        if ($withGdpr) {
            $requirements = new \SymSvel\Module\Gdpr\Retention\AnonymizationRequirementRegistry([]);
            $registry->registerOwned(new \SymSvel\Module\Gdpr\Settings\GdprSettingDefinitionProvider($requirements), 'gdpr', new SettingKeyQualifier());
        }
        $manager = new SettingManager($registry, new SettingRepository($doctrine), $em, new SettingSecretCipher('settings-fixture-secret'));
        foreach (['enabled' => '1', 'client_id' => '123-abc.apps.googleusercontent.com', 'client_secret' => 'fixture-secret', 'registration_enabled' => '1'] as $key => $value) {
            $manager->set('google-login.'.$key, $value);
        }
        $manager->set('two-factor.app_required', '1');
        $manager->flush();

        $settings = new GoogleLoginSettings($manager, 'prod', 'https://app.example.test');
        $attempts = new GoogleAttemptStore($this->db, str_repeat('s', 32));
        $verifier = new class implements GoogleSignatureVerifier {
            public array $claims = [];
            public function verify(string $jwt, string $clientId): ?array { return $this->claims; }
        };
        $http = new MockHttpClient(static fn () => new MockResponse('{"id_token":"fixture"}'));
        $owners = new ContextIdentityProvider([new UserIdentityProvider($em)]);
        $resolver = new GoogleAccountResolver($this->db, $this->identities, $this->users, $this->mailboxes, $owners);
        $provider = new GoogleExternalProvider($settings, $attempts, new GoogleOidcClient($http, $verifier), $resolver, $this->identities);
        $providers = new ExternalAppProviders([$provider]);
        $tokens = new DbalTokenStore($this->db);
        $factory = new TokenFactory();
        $issuer = new TokenIssuer($tokens, $factory);
        $factor = new TwoFactorManager($this->db, $manager, new TotpService(), new SecretCipher('fixture-totp-crypto'),
            new RecoveryCodeService(), $owners, $issuer, $providers);
        $login = new PasswordLogin($owners, $issuer, [$factor]);
        $origin = new TrustedAppOrigin('prod', 'https://app.example.test');
        $google = new GoogleLoginController($origin, $settings, $attempts);
        $auth = new AppBrowserSessionController($origin, $login, new TokenRotation($tokens, $factory, new RefreshTokenGuard(), $owners),
            new TokenLogout($tokens), new ExternalAppLogin($login, $providers));

        return compact('em', 'manager', 'settings', 'attempts', 'verifier', 'http', 'owners', 'resolver', 'tokens', 'factory', 'issuer', 'factor', 'login', 'origin', 'google', 'auth', 'provider', 'requirements');
    }

    public function testHttpGoogleLoginWithRealTwoFactorAndRevokedPrimaryGrant(): void
    {
        ['manager' => $manager, 'verifier' => $verifier, 'http' => $http, 'google' => $google, 'auth' => $auth] = $this->realTwoFactorServices();

        $request = static fn (string $path, array $body, string $ip = '127.0.0.1', string $givenOrigin = 'https://app.example.test'): Request =>
            Request::create('https://api.example.test'.$path, 'POST', [], [], [],
                ['CONTENT_TYPE' => 'application/json', 'HTTP_ORIGIN' => $givenOrigin, 'REMOTE_ADDR' => $ip],
                json_encode($body, JSON_THROW_ON_ERROR));
        $decode = static fn (JsonResponse $response): array => json_decode((string) $response->getContent(), true, 16, JSON_THROW_ON_ERROR);
        $proof = str_repeat('p', 43);
        $startPath = '/apiopen/google-login/start';
        $externalPath = '/apiopen/auth/browser/external/google';
        $factorPath = '/apiopen/auth/browser/second-factor';
        $countTokens = fn (): int => (int) $this->db->fetchOne('SELECT COUNT(*) FROM symsvel_auth_access_tokens');
        self::assertSame(403, $google->start($request($startPath, ['browser_proof' => $proof], '127.0.0.1', 'https://other.example.test'))->getStatusCode());

        $begin = function (string $ip) use ($google, $auth, $request, $decode, $verifier, $proof, $startPath, $externalPath): array {
            $started = $google->start($request($startPath, ['browser_proof' => $proof], $ip));
            self::assertSame(200, $started->getStatusCode());
            self::assertSame('no-referrer', $started->headers->get('Referrer-Policy'));
            parse_str((string) parse_url($decode($started)['authorization_url'], PHP_URL_QUERY), $query);
            $time = time();
            $verifier->claims = ['iss' => 'https://accounts.google.com', 'aud' => '123-abc.apps.googleusercontent.com',
                'nonce' => $query['nonce'], 'sub' => 'real-factor-fixture', 'iat' => $time - 1, 'exp' => $time + 3600,
                'email' => 'real-factor@gmail.com', 'email_verified' => true];
            $body = ['code' => 'fixture-code', 'state' => $query['state'], 'browser_proof' => $proof];
            $challenge = $auth->external($request($externalPath, $body, $ip), 'google');
            self::assertSame(202, $challenge->getStatusCode());
            $data = $decode($challenge);
            self::assertTrue($data['second_factor_required']);
            self::assertArrayNotHasKey('access_token', $data);
            self::assertArrayNotHasKey('refresh_token', $data);
            self::assertSame(401, $auth->external($request($externalPath, $body, $ip), 'google')->getStatusCode());
            return $data;
        };

        $first = $begin('127.0.0.1');
        self::assertTrue($first['enrollment_required']);
        self::assertSame(0, $countTokens());
        $manager->set('google-login.enabled', '0');
        $manager->flush();
        $manager->set('google-login.enabled', '1');
        $manager->flush();
        $code = self::fixtureTotp($first['totp_secret'], time());
        self::assertSame(401, $auth->secondFactor($request($factorPath, ['challenge' => $first['challenge'], 'code' => $code]))->getStatusCode());
        self::assertSame(0, $countTokens());
        self::assertSame(0, (int) $this->db->fetchOne('SELECT enabled FROM symsvel_2fa_accounts'));

        $next = $begin('127.0.0.2');
        self::assertTrue($next['enrollment_required']);
        self::assertSame(0, $countTokens());
        $body = ['challenge' => $next['challenge'], 'code' => self::fixtureTotp($next['totp_secret'], time())];
        $completed = $auth->secondFactor($request($factorPath, $body));
        self::assertSame(200, $completed->getStatusCode());
        $session = $decode($completed);
        self::assertMatchesRegularExpression('/^[A-Za-z0-9_-]{43}$/D', $session['access_token']);
        self::assertArrayNotHasKey('refresh_token', $session);
        self::assertCount(8, $session['recovery_codes']);
        $cookies = $completed->headers->getCookies();
        self::assertCount(1, $cookies);
        self::assertSame('__Host-symsvel-app-refresh', $cookies[0]->getName());
        self::assertTrue($cookies[0]->isHttpOnly());
        self::assertTrue($cookies[0]->isSecure());
        self::assertSame('strict', $cookies[0]->getSameSite());
        self::assertSame(1, $countTokens());
        self::assertSame(401, $auth->secondFactor($request($factorPath, $body))->getStatusCode());

        $third = $begin('127.0.0.3');
        self::assertFalse($third['enrollment_required']);
        $recovery = $session['recovery_codes'][0];
        self::assertSame(200, $auth->secondFactor($request($factorPath, ['challenge' => $third['challenge'], 'code' => $recovery]))->getStatusCode());
        $fourth = $begin('127.0.0.4');
        self::assertSame(401, $auth->secondFactor($request($factorPath, ['challenge' => $fourth['challenge'], 'code' => $recovery]))->getStatusCode());
        self::assertSame(2, $countTokens());
        self::assertSame(1, (int) $this->db->fetchOne('SELECT COUNT(*) FROM symsvel_users'));
        self::assertSame(4, $http->getRequestsCount());
    }

    public function testSocialRegistrationUsesNativeFirstPasswordRecoveryBeforeUnlink(): void
    {
        ['manager' => $manager, 'settings' => $settings, 'attempts' => $attempts, 'verifier' => $verifier,
            'http' => $http, 'owners' => $owners, 'resolver' => $resolver, 'tokens' => $tokens,
            'issuer' => $issuer, 'factor' => $factor, 'login' => $login, 'em' => $em] = $this->realTwoFactorServices();
        $manager->set('two-factor.app_required', '0');
        $manager->flush();
        $identity = $this->identity('social-only', 'social-only@gmail.com');
        $subject = $this->login($identity);
        self::assertNotNull($subject);
        $schema = new Schema();
        \SymSvel\Module\Auth\Schema\PasswordResetSchema::apply($schema);
        foreach ($schema->toSql($this->db->getDatabasePlatform()) as $sql) $this->db->executeStatement($sql);

        $session = $issuer->issue($subject, $this->now)->access->raw;
        $access = new AccessTokenVerifier($tokens);
        $confirmation = new AppCredentialConfirmation($access, $tokens, $owners,
            new PasswordResetLimiter($this->db, str_repeat('k', 32)), [$factor]);
        $profile = new GoogleProfile(new AuthenticatedTokenResolver($access, $owners), $confirmation, $tokens, $settings,
            $attempts, new GoogleOidcClient($http, $verifier), $resolver, $this->identities, new GoogleSecurityContributor($this->db));
        self::assertNull($login->login('app', 'social-only@gmail.com', User::EXTERNAL_PENDING_PASSWORD, $this->now));
        self::assertFalse($profile->unlink($session, User::EXTERNAL_PENDING_PASSWORD, null, '127.0.0.1', $this->now));
        self::assertTrue($this->identities->hasIdentity($subject->id));

        // Simulate receipt of the actual one-time native reset token by the verified mailbox.
        self::assertSame('social-only@gmail.com', $this->mailboxes->recoveryEmail($subject));
        $resets = new \SymSvel\Module\Auth\Token\DbalPasswordResetStore($this->db);
        $token = \SymSvel\Module\Auth\Token\PasswordResetToken::issue('app', $this->now);
        $resets->save($subject, $token, $this->now);
        $completion = new \SymSvel\Module\Auth\Identity\PasswordResetCompletion(
            $this->db, $resets, new \SymSvel\Module\Auth\Identity\ContextPasswordResetIdentity([$this->mailboxes]), $tokens);
        $password = 'First-local-password-123!';
        $later = $this->now->modify('+30 seconds');
        self::assertTrue($completion->complete('app', $token->raw, $password, $later));
        self::assertFalse($completion->complete('app', $token->raw, $password, $later));
        self::assertNull($access->verify($session, 'app', $later));
        self::assertTrue($this->identities->hasIdentity($subject->id));
        self::assertTrue(password_verify($password, (string) $this->db->fetchOne('SELECT password_hash FROM symsvel_users WHERE id = ?', [$subject->id])));
        // DBAL reset and subsequent login are separate HTTP requests in production.
        $em->clear();
        $newSession = $login->login('app', 'social-only@gmail.com', $password, $later);
        self::assertInstanceOf(\SymSvel\Module\Auth\Token\TokenPair::class, $newSession);
        self::assertTrue($profile->unlink($newSession->access->raw, $password, null, '127.0.0.1', $later));
        self::assertFalse($this->identities->hasIdentity($subject->id));
        self::assertNull($access->verify($newSession->access->raw, 'app', $later));
        self::assertInstanceOf(\SymSvel\Module\Auth\Token\TokenPair::class,
            $login->login('app', 'social-only@gmail.com', $password, $later));
    }

    public function testProfileAssociationWithRealFactorAndRevocationOfNativeSessions(): void
    {
        ['manager' => $manager, 'settings' => $settings, 'attempts' => $attempts, 'verifier' => $verifier,
            'http' => $http, 'owners' => $owners, 'resolver' => $resolver, 'tokens' => $tokens,
            'factory' => $factory, 'issuer' => $issuer, 'factor' => $factor, 'login' => $login] = $this->realTwoFactorServices();
        $password = 'local-fixture-password';
        $id = $this->users->create('local-factor@gmail.com', $password, $this->now);
        $subject = new TokenSubject('app', $id);
        self::assertTrue($this->mailboxes->confirmEmail($subject, hash('sha256', 'local-factor@gmail.com'), $this->now));
        $challenge = $login->login('app', 'local-factor@gmail.com', $password, $this->now);
        self::assertInstanceOf(SecondFactorChallenge::class, $challenge);
        self::assertTrue($challenge->enrollmentRequired);
        $enrolled = $login->completeSecondFactor('app', $challenge->challenge,
            self::fixtureTotp((string) $challenge->totpSecret, $this->now->getTimestamp()), $this->now);
        self::assertNotNull($enrolled);
        $session = $enrolled->tokens->access->raw;
        $refresh = $enrolled->tokens->refresh->raw;
        $recovery = $enrolled->recoveryCodes;
        self::assertCount(8, $recovery);
        $anotherSession = $issuer->issue($subject, $this->now);
        $other = $this->login($this->identity('other-factor', 'other-factor@gmail.com'));
        self::assertNotNull($other);
        $otherSession = $issuer->issue($other, $this->now);
        $access = new AccessTokenVerifier($tokens);
        $confirmation = new AppCredentialConfirmation($access, $tokens, $owners,
            new PasswordResetLimiter($this->db, str_repeat('k', 32)), [$factor]);
        $profile = new GoogleProfile(new AuthenticatedTokenResolver($access, $owners), $confirmation, $tokens, $settings,
            $attempts, new GoogleOidcClient($http, $verifier), $resolver, $this->identities, new GoogleSecurityContributor($this->db));
        $proof = str_repeat('p', 43);
        $ip = '127.0.0.1';
        $start = function (\DateTimeImmutable $at) use ($profile, $session, $proof, $ip, $verifier): string {
            $url = $profile->start($session, $proof, $ip, $at);
            self::assertNotNull($url);
            parse_str((string) parse_url($url, PHP_URL_QUERY), $query);
            $verifier->claims = ['iss' => 'https://accounts.google.com', 'aud' => '123-abc.apps.googleusercontent.com',
                'nonce' => $query['nonce'], 'sub' => 'local-linked-fixture', 'iat' => $at->getTimestamp(),
                'exp' => $at->getTimestamp() + 3600, 'email' => 'unrelated@example.test', 'email_verified' => true];
            return $query['state'];
        };

        $at = $this->now->modify('+30 seconds');
        // The enrolled factor remains mandatory even when the global policy is disabled.
        $manager->set('two-factor.app_required', '0');
        $manager->flush();
        $state = $start($at);
        self::assertFalse($profile->complete($session, 'code', $state, $proof, 'wrong-password', $recovery[0], $ip, $at));
        self::assertFalse($this->identities->hasIdentity($id));
        $at = $at->modify('+30 seconds');
        $state = $start($at);
        self::assertFalse($profile->complete($session, 'code', $state, $proof, $password, null, $ip, $at));
        self::assertFalse($this->identities->hasIdentity($id));

        $at = $at->modify('+30 seconds');
        $state = $start($at);
        self::assertTrue($profile->complete($session, 'code', $state, $proof, $password, $recovery[0], $ip, $at));
        self::assertSame(['enabled' => true, 'linked' => true], $profile->status($session, $at));
        self::assertSame('local-factor@gmail.com', $this->db->fetchOne('SELECT email FROM symsvel_users WHERE id = ?', [$id]));
        self::assertSame(3, (int) $this->db->fetchOne('SELECT COUNT(*) FROM symsvel_auth_access_tokens'));
        self::assertSame(3, (int) $this->db->fetchOne('SELECT COUNT(*) FROM symsvel_auth_refresh_tokens'));
        self::assertSame(3, $http->getRequestsCount());

        $manager->set('google-login.enabled', '0');
        $manager->flush();
        $at = $at->modify('+30 seconds');
        self::assertSame(['enabled' => false, 'linked' => true], $profile->status($session, $at));
        self::assertFalse($profile->unlink($session, $password, $recovery[0], $ip, $at), 'A recovery code consumed by linking cannot unlink.');
        self::assertTrue($this->identities->hasIdentity($id));
        self::assertNotNull($access->verify($session, 'app', $at));
        $at = $at->modify('+30 seconds');
        self::assertTrue($profile->unlink($session, $password, $recovery[1], $ip, $at));
        self::assertFalse($this->identities->hasIdentity($id));
        self::assertTrue($this->identities->hasIdentity($other->id));
        self::assertNull($access->verify($session, 'app', $at));
        self::assertNull($access->verify($anotherSession->access->raw, 'app', $at));
        self::assertNotNull($access->verify($otherSession->access->raw, 'app', $at));
        $rotation = new TokenRotation($tokens, $factory, new RefreshTokenGuard(), $owners);
        self::assertNull($rotation->rotate($refresh, 'app', $at)->pair);
        self::assertNull($rotation->rotate($anotherSession->refresh->raw, 'app', $at)->pair);
        self::assertSame(0, (int) $this->db->fetchOne('SELECT COUNT(*) FROM symsvel_google_login_attempts WHERE user_id = ?', [$id]));
        self::assertSame(3, (int) $this->db->fetchOne('SELECT COUNT(*) FROM symsvel_auth_access_tokens'));
        self::assertSame(3, (int) $this->db->fetchOne('SELECT COUNT(*) FROM symsvel_auth_refresh_tokens'));
        self::assertSame(3, $http->getRequestsCount());
    }

    public function testGdprAnonymizationErasesGoogleGrantAndNativeSecurityData(): void
    {
        $this->assertGdprErasure('anonymize');
    }

    public function testGdprPhysicalDeletionErasesGoogleGrantAndNativeSecurityData(): void
    {
        $this->assertGdprErasure('delete');
    }

    private function assertGdprErasure(string $mode): void
    {
        ['manager' => $manager, 'settings' => $settings, 'attempts' => $attempts, 'verifier' => $verifier,
            'http' => $http, 'provider' => $provider, 'tokens' => $tokens, 'issuer' => $issuer, 'factor' => $factor,
            'requirements' => $requirements] = $this->realTwoFactorServices(true);
        $schema = new Schema();
        \SymSvel\Module\Auth\Schema\EmailVerificationSchema::apply($schema);
        \SymSvel\Module\Auth\Schema\PasswordResetSchema::apply($schema);
        \SymSvel\Module\Auth\Schema\ProfileEmailChangeSchema::apply($schema);
        \SymSvel\Module\Auth\Schema\AppInvitationSchema::apply($schema);
        require_once dirname(__DIR__, 3).'/vendor/symsvel-framework/module-gdpr/Migration/Version20261128084501.php';
        (new \DoctrineMigrations\Version20261128084501($this->db, new \Psr\Log\NullLogger()))->up($schema);
        foreach ($schema->toSql($this->db->getDatabasePlatform()) as $sql) $this->db->executeStatement($sql);

        foreach (['gdpr.enabled' => '1', 'gdpr.inactivity_enabled' => '1', 'gdpr.inactivity_months' => '12',
            'gdpr.inactivity_warning_days' => '7', 'gdpr.deletion_mode' => $mode] as $key => $value) {
            $manager->set($key, $value);
        }
        $manager->flush();
        $now = $this->now;
        $activity = $now->modify('-13 months');
        $subject = $this->login($this->identity('gdpr-owner', 'gdpr-owner@gmail.com'));
        $other = $this->login($this->identity('gdpr-other', 'gdpr-other@gmail.com'));
        self::assertNotNull($subject);
        self::assertNotNull($other);
        $this->db->update('symsvel_users', ['created_at' => $activity->format('Y-m-d H:i:s.u'), 'last_login' => null], ['id' => $subject->id]);
        $configuration = $settings->current();
        self::assertNotNull($configuration);
        $proof = str_repeat('p', 43);
        $attempt = $attempts->start($proof, $configuration->fingerprint(), '127.0.0.1', $now);
        self::assertNotNull($attempt);
        $verifier->claims = ['iss' => 'https://accounts.google.com', 'aud' => $configuration->clientId,
            'nonce' => $attempt->authorization->nonce, 'sub' => 'gdpr-owner', 'iat' => $now->getTimestamp(),
            'exp' => $now->getTimestamp() + 3600, 'email' => 'gdpr-owner@gmail.com', 'email_verified' => true];
        $grant = $provider->redeem('fixture-code', $attempt->authorization->state, $proof, $now);
        self::assertNotNull($grant);
        self::assertEquals($subject, $grant->subject);
        $challenge = $factor->beginExternal($grant, $now);
        self::assertInstanceOf(SecondFactorChallenge::class, $challenge);
        $otherChallenge = $factor->begin($other, $now);
        self::assertNotNull($otherChallenge);
        $pending = $attempts->start($proof, $configuration->fingerprint(), '127.0.0.2', $now, 'link', $subject->id);
        $otherPending = $attempts->start($proof, $configuration->fingerprint(), '127.0.0.3', $now, 'link', $other->id);
        self::assertNotNull($pending);
        self::assertNotNull($otherPending);
        $session = $issuer->issue($subject, $now);
        $otherSession = $issuer->issue($other, $now);

        $revoker = new TokenSessionRevoker($tokens);
        $security = new \SymSvel\Module\Auth\Token\AppPrincipalSecurityData($this->db, [
            new GoogleSecurityContributor($this->db), new \SymSvel\Module\TwoFactor\Service\TwoFactorSecurityData($this->db),
        ]);
        $owner = new \SymSvel\Module\Users\Gdpr\UserRetentionOwner(
            new \SymSvel\Module\Users\Service\InactiveUsers($this->db),
            new \SymSvel\Module\Users\Service\UserAnonymization($this->db, $revoker, $security, $this->avatars, new NullLogger()));
        $policy = new \SymSvel\Module\Gdpr\Retention\InactivityPolicy();
        $cycles = new \SymSvel\Module\Gdpr\Retention\InactivityCycle(str_repeat('c', 32));
        $notices = new \SymSvel\Module\Gdpr\Retention\InactivityNoticeRepository($this->db);
        $config = new \SymSvel\Module\Gdpr\Settings\GdprConfiguration($manager, $requirements,
            new \SymSvel\Module\Gdpr\Retention\PurgePolicy());
        $loader = new \Twig\Loader\FilesystemLoader();
        $loader->addPath(dirname(__DIR__, 3).'/vendor/symsvel-framework/module-gdpr/back/templates', 'Gdpr');
        $renderer = new \SymSvel\Module\Gdpr\Mail\InactivityNoticeRenderer(
            new \SymSvel\Module\Mails\Mail\RegisteredMailRenderer(
                new \SymSvel\Module\Mails\Mail\MailTemplateRegistry([new \SymSvel\Module\Gdpr\Mail\GdprMailTemplateProvider()]),
                new \Twig\Environment($loader)));
        $mailer = $this->createMock(\Symfony\Component\Mailer\MailerInterface::class);
        $mailer->expects(self::never())->method('send');
        $dispatch = new \SymSvel\Module\Gdpr\Retention\InactivityNoticeDispatch($policy, $cycles, $notices, $config,
            new \SymSvel\Module\Gdpr\Consent\TrustedConsentOrigin('https://app.example.test'), $renderer,
            new \SymSvel\Module\Mails\Mail\ConfiguredMailSender(new \SymSvel\Module\Mails\Mail\MailSender($mailer), $manager));
        $processor = new \SymSvel\Module\Gdpr\Retention\InactivityProcessor(
            new \SymSvel\Module\Gdpr\Retention\AccountRetentionOwnerRegistry([$owner]),
            new \SymSvel\Module\Gdpr\Retention\AccountErasureContributorRegistry($this->db, []),
            $config, $policy, $cycles, $notices, $dispatch);
        $cycle = $cycles->fingerprint($subject->id, 'gdpr-owner@gmail.com', $activity, 12, 7, $mode);
        $sentAt = $now->modify('-8 days');
        $notice = $notices->claim($subject->id, $cycle, $sentAt);
        self::assertNotNull($notice);
        self::assertTrue($notices->confirm($subject->id, $cycle, $notice, $sentAt));

        // Even with confirmed notice and old activity, a live session blocks erasure.
        self::assertSame(0, $processor->run($now, true)['counts']['treated']);
        self::assertTrue($this->identities->hasIdentity($subject->id));
        $revoker->revokeAll($subject, $now);
        self::assertSame(1, $processor->run($now, false)['counts']['erase']);
        self::assertTrue($this->identities->hasIdentity($subject->id));
        $report = $processor->run($now, true);
        self::assertSame(1, $report['counts']['treated']);
        self::assertSame(0, $report['counts']['errors']);
        self::assertNull($notices->find($subject->id, $cycle));

        $row = $this->db->fetchAssociative('SELECT * FROM symsvel_users WHERE id = ?', [$subject->id]);
        if ($mode === 'delete') {
            self::assertFalse($row);
        } else {
            self::assertIsArray($row);
            self::assertNotNull($row['anonymized_at']);
            self::assertFalse((bool) $row['enabled']);
            self::assertNull($row['email_verified_at']);
            self::assertStringEndsWith('@example.invalid', $row['email']);
        }
        self::assertFalse($this->identities->hasIdentity($subject->id));
        self::assertTrue($this->identities->hasIdentity($other->id));
        self::assertSame(0, (int) $this->db->fetchOne('SELECT COUNT(*) FROM symsvel_google_login_attempts WHERE user_id = ?', [$subject->id]));
        self::assertSame(1, (int) $this->db->fetchOne('SELECT COUNT(*) FROM symsvel_google_login_attempts WHERE user_id = ?', [$other->id]));
        foreach (['symsvel_2fa_accounts', 'symsvel_2fa_challenges', 'symsvel_auth_access_tokens', 'symsvel_auth_refresh_tokens'] as $table) {
            self::assertSame(0, (int) $this->db->fetchOne('SELECT COUNT(*) FROM '.$table.' WHERE context = ? AND principal_id = ?', ['app', $subject->id]));
            self::assertSame(1, (int) $this->db->fetchOne('SELECT COUNT(*) FROM '.$table.' WHERE context = ? AND principal_id = ?', ['app', $other->id]));
        }
        self::assertFalse($this->db->transactional(fn (): bool => $provider->allows($subject, $grant->reference, $now)));
        self::assertNull($provider->redeem('fixture-code', $attempt->authorization->state, $proof, $now));
        self::assertNull($attempts->consume($pending->authorization->state, $proof, $configuration->fingerprint(), $now, 'link', $subject->id));
        self::assertNull($factor->complete('app', $challenge->challenge,
            self::fixtureTotp((string) $challenge->totpSecret, $now->getTimestamp()), $now));
        $access = new AccessTokenVerifier($tokens);
        self::assertNull($access->verify($session->access->raw, 'app', $now));
        self::assertNotNull($access->verify($otherSession->access->raw, 'app', $now));
        self::assertSame(1, $http->getRequestsCount());
    }

    /** Independent RFC 6238 fixture, never used by production code. */
    private static function fixtureTotp(string $secret, int $time): string
    {
        $bits = '';
        foreach (str_split($secret) as $char) {
            $bits .= str_pad(decbin((int) strpos('ABCDEFGHIJKLMNOPQRSTUVWXYZ234567', $char)), 5, '0', STR_PAD_LEFT);
        }
        $key = '';
        foreach (str_split($bits, 8) as $chunk) {
            if (strlen($chunk) === 8) $key .= chr(bindec($chunk));
        }
        $counter = intdiv($time, 30);
        $hash = hash_hmac('sha1', pack('N2', ($counter >> 32) & 0xFFFFFFFF, $counter & 0xFFFFFFFF), $key, true);
        $offset = ord($hash[19]) & 0x0F;
        $binary = unpack('Nvalue', substr($hash, $offset, 4))['value'] & 0x7FFFFFFF;
        return str_pad((string) ($binary % 1000000), 6, '0', STR_PAD_LEFT);
    }
}
