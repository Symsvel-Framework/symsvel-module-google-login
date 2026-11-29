<?php

declare(strict_types=1);

namespace SymSvel\Module\GoogleLogin\Tests\Integration;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use Doctrine\DBAL\Schema\Schema;
use Doctrine\ORM\EntityManager;
use Doctrine\ORM\ORMSetup;
use Doctrine\ORM\Tools\SchemaTool;
use Doctrine\Persistence\ManagerRegistry;
use DoctrineMigrations\Version20261129103901;
use DoctrineMigrations\Version20261129104001;
use PHPUnit\Framework\TestCase;
use SymSvel\Module\Auth\Identity\TransactionalPrincipalStatus;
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

final class GoogleAccountResolverTest extends TestCase
{
    private Connection $db;
    private GoogleIdentityStore $identities;
    private GoogleAccountResolver $resolver;
    private UserAdministration $users;
    private UserPasswordResetIdentity $mailboxes;
    private \DateTimeImmutable $now;

    protected function setUp(): void
    {
        $this->db = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]);
        $this->db->executeStatement('PRAGMA foreign_keys = ON');
        $schema = new Schema();
        $table = $schema->createTable('symsvel_users');
        $table->addColumn('id', 'integer', ['autoincrement' => true]);
        $table->addColumn('email', 'string', ['length' => 254]);
        $table->addColumn('password_hash', 'string', ['length' => 255]);
        $table->addColumn('enabled', 'boolean');
        foreach (['language', 'email_verified_at', 'anonymized_at'] as $column) $table->addColumn($column, 'string', ['notnull' => false]);
        $table->addColumn('created_at', 'string');
        $table->setPrimaryKey(['id']);
        $table->addUniqueIndex(['email']);
        foreach (['20261129103901', '20261129104001', '20261129112001'] as $version) {
            require_once dirname(__DIR__, 3).'/Migration/Version'.$version.'.php';
            $class = 'DoctrineMigrations\\Version'.$version;
            (new $class($this->db, new \Psr\Log\NullLogger()))->up($schema);
        }
        foreach ($schema->toSql($this->db->getDatabasePlatform()) as $sql) $this->db->executeStatement($sql);
        $this->users = new UserAdministration($this->db, new TokenSessionRevoker(new DbalTokenStore($this->db)));
        $this->mailboxes = new UserPasswordResetIdentity($this->db);
        $status = new class($this->db) implements TransactionalPrincipalStatus {
            public function __construct(private Connection $db) {}
            public function isActive(TokenSubject $subject): bool {
                return $subject->context === 'app' && $this->db->fetchOne('SELECT id FROM symsvel_users WHERE id = ? AND enabled = 1 AND email_verified_at IS NOT NULL AND anonymized_at IS NULL', [$subject->id]) !== false;
            }
            public function lockActive(TokenSubject $subject): bool {
                if (!$this->db->isTransactionActive()) throw new \LogicException('Missing owner transaction.');
                $this->db->executeStatement('UPDATE symsvel_users SET id = id WHERE id = ?', [$subject->id]);
                return $this->isActive($subject);
            }
        };
        $this->identities = new GoogleIdentityStore($this->db);
        $this->resolver = new GoogleAccountResolver($this->db, $this->identities, $this->users, $this->mailboxes, $status);
        $this->now = new \DateTimeImmutable('2026-11-29T09:40:00Z');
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
        self::assertSame('argon2id', password_get_info($row['password_hash'])['algoName']);
        self::assertEquals($subject, $this->login($this->identity('A', 'changed@gmail.com'), false));
        self::assertNull($this->login($this->identity('B', 'first@gmail.com')));
        self::assertSame(1, (int) $this->db->fetchOne('SELECT COUNT(*) FROM symsvel_users'));
        self::assertSame('first@gmail.com', $this->db->fetchOne('SELECT email FROM symsvel_users WHERE id = ?', [$subject->id]));
        self::assertNotSame('A', $this->db->fetchOne('SELECT subject_hash FROM symsvel_google_login_identities'));
        $this->db->update('symsvel_users', ['enabled' => 0], ['id' => $subject->id]);
        self::assertNull($this->login($identity));
        $this->db->update('symsvel_users', ['enabled' => 1, 'anonymized_at' => '2026-11-29'], ['id' => $subject->id]);
        self::assertNull($this->login($identity));
    }

    public function testExplicitAssociationRequiresActiveAccountAndAuthorization(): void
    {
        $id = $this->users->invite('existing@gmail.com', $this->now);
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
}
