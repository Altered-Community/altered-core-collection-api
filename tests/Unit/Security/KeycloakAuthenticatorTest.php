<?php

namespace App\Tests\Unit\Security;

use App\Entity\User;
use App\Repository\UserRepository;
use App\Security\ApiAccessDeniedHandler;
use App\Security\KeycloakAuthenticator;
use App\Service\KeycloakJwtDecoder;
use Doctrine\ORM\EntityManagerInterface;
use Firebase\JWT\JWT;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Security\Core\Exception\AccessDeniedException;
use Symfony\Component\Security\Core\Exception\AuthenticationException;
use Symfony\Contracts\Cache\CacheInterface;
use Symfony\Contracts\HttpClient\HttpClientInterface;

class KeycloakAuthenticatorTest extends TestCase
{
    private const APP_SECRET = 'test-hs256-secret-key-at-least-32-bytes!!';

    private UserRepository         $userRepository;
    private EntityManagerInterface $em;
    private KeycloakJwtDecoder     $jwtDecoder;

    protected function setUp(): void
    {
        $this->userRepository = $this->createMock(UserRepository::class);
        $this->em             = $this->createMock(EntityManagerInterface::class);
        $this->jwtDecoder     = new KeycloakJwtDecoder(
            $this->createMock(HttpClientInterface::class),
            $this->createMock(CacheInterface::class),
            'https://auth.example.test',
            'players',
            self::APP_SECRET,
            true,
            'test',
        );
    }

    private function createAuthenticator(string $trustedWriteClients = 'main-site'): KeycloakAuthenticator
    {
        return new KeycloakAuthenticator(
            $this->userRepository,
            $this->em,
            $this->jwtDecoder,
            $trustedWriteClients,
        );
    }

    private function requestWithClaims(array $claims): Request
    {
        $token = JWT::encode(array_merge([
            'sub' => '11111111-1111-1111-1111-111111111111',
            'iss' => 'dev',
            'exp' => time() + 300,
        ], $claims), self::APP_SECRET, 'HS256');

        $request = Request::create('/api/collection');
        $request->headers->set('Authorization', 'Bearer ' . $token);

        return $request;
    }

    public function testSupportsBearerHeaderCaseInsensitive(): void
    {
        $auth = $this->createAuthenticator();

        $req1 = Request::create('/api/collection');
        $req1->headers->set('Authorization', 'Bearer abc');
        $this->assertTrue($auth->supports($req1));

        $req2 = Request::create('/api/collection');
        $req2->headers->set('Authorization', 'bearer abc');
        $this->assertTrue($auth->supports($req2));

        $req3 = Request::create('/api/collection');
        $req3->headers->set('Authorization', 'Basic dXNlcjpwYXNz');
        $this->assertFalse($auth->supports($req3));

        $this->assertFalse($auth->supports(Request::create('/api/collection')));
    }

    public function testEntryPointReturns401Json(): void
    {
        $auth     = $this->createAuthenticator();
        $response = $auth->start(Request::create('/api/collection'));

        $this->assertSame(Response::HTTP_UNAUTHORIZED, $response->getStatusCode());
        $this->assertSame('Bearer', $response->headers->get('WWW-Authenticate'));
        $this->assertSame(['error' => 'Authentication required.'], json_decode($response->getContent(), true));
    }

    public function testAccessDeniedHandlerReturns403JsonWithInsufficientScopeHeader(): void
    {
        $handler  = new ApiAccessDeniedHandler();
        $response = $handler->handle(Request::create('/api/collection'), new AccessDeniedException());

        $this->assertSame(Response::HTTP_FORBIDDEN, $response->getStatusCode());
        $this->assertSame('Bearer error="insufficient_scope"', $response->headers->get('WWW-Authenticate'));
        $this->assertSame(['error' => 'Insufficient scope.'], json_decode($response->getContent(), true));
    }

    public function testOpenIdOnlyTokenGetsNoCollectionScopeRolesAndDoesNotWriteToDb(): void
    {
        $this->userRepository->expects($this->never())->method('findByKeycloakId');
        $this->em->expects($this->never())->method('persist');
        $this->em->expects($this->never())->method('flush');

        $auth     = $this->createAuthenticator();
        $passport = $auth->authenticate($this->requestWithClaims([
            'scope' => 'openid profile email',
            'azp'   => 'main-site',
        ]));
        $token = $auth->createToken($passport, 'api');

        $this->assertNotContains(KeycloakAuthenticator::ROLE_SCOPE_READ_COLLECTION, $token->getRoleNames());
        $this->assertNotContains(KeycloakAuthenticator::ROLE_SCOPE_WRITE_COLLECTION, $token->getRoleNames());
        $this->assertContains('ROLE_USER', $token->getRoleNames());
    }

    public function testMainSiteWithReadCollectionGetsBothReadAndWriteScopeRoles(): void
    {
        $existing = (new User())->setKeycloakId('11111111-1111-1111-1111-111111111111');
        $this->userRepository->method('findByKeycloakId')->willReturn($existing);
        $this->em->expects($this->once())->method('flush');

        $auth     = $this->createAuthenticator('main-site');
        $passport = $auth->authenticate($this->requestWithClaims([
            'scope' => 'openid profile email read-decks write-deck read-collection bga-game-history',
            'azp'   => 'main-site',
        ]));
        $token = $auth->createToken($passport, 'api');

        $this->assertContains(KeycloakAuthenticator::ROLE_SCOPE_READ_COLLECTION, $token->getRoleNames());
        $this->assertContains(KeycloakAuthenticator::ROLE_SCOPE_WRITE_COLLECTION, $token->getRoleNames());
    }

    public function testThirdPartyClientWithReadCollectionOnlyGetsReadRoleNotWrite(): void
    {
        $existing = (new User())->setKeycloakId('11111111-1111-1111-1111-111111111111');
        $this->userRepository->method('findByKeycloakId')->willReturn($existing);
        $this->em->expects($this->once())->method('flush');

        $auth     = $this->createAuthenticator('main-site');
        $passport = $auth->authenticate($this->requestWithClaims([
            'scope' => 'openid read-collection',
            'azp'   => 'third-party-client',
        ]));
        $token = $auth->createToken($passport, 'api');

        $this->assertContains(KeycloakAuthenticator::ROLE_SCOPE_READ_COLLECTION, $token->getRoleNames());
        $this->assertNotContains(KeycloakAuthenticator::ROLE_SCOPE_WRITE_COLLECTION, $token->getRoleNames());
    }

    public function testMainSiteWithoutTrustedClientsListGetsOnlyReadRole(): void
    {
        $existing = (new User())->setKeycloakId('11111111-1111-1111-1111-111111111111');
        $this->userRepository->method('findByKeycloakId')->willReturn($existing);

        $auth     = $this->createAuthenticator('');
        $passport = $auth->authenticate($this->requestWithClaims([
            'scope' => 'openid read-collection',
            'azp'   => 'main-site',
        ]));
        $token = $auth->createToken($passport, 'api');

        $this->assertContains(KeycloakAuthenticator::ROLE_SCOPE_READ_COLLECTION, $token->getRoleNames());
        $this->assertNotContains(KeycloakAuthenticator::ROLE_SCOPE_WRITE_COLLECTION, $token->getRoleNames());
    }

    public function testWriteCollectionScopeGrantsWriteRole(): void
    {
        $existing = (new User())->setKeycloakId('11111111-1111-1111-1111-111111111111');
        $this->userRepository->method('findByKeycloakId')->willReturn($existing);

        $auth     = $this->createAuthenticator('main-site');
        $passport = $auth->authenticate($this->requestWithClaims([
            'scope' => 'openid write-collection',
            'azp'   => 'ownership-frontend',
        ]));
        $token = $auth->createToken($passport, 'api');

        $this->assertContains(KeycloakAuthenticator::ROLE_SCOPE_WRITE_COLLECTION, $token->getRoleNames());
        $this->assertNotContains(KeycloakAuthenticator::ROLE_SCOPE_READ_COLLECTION, $token->getRoleNames());
    }

    public function testRejectsEmptyBearerToken(): void
    {
        $auth    = $this->createAuthenticator();
        $request = Request::create('/api/collection');
        $request->headers->set('Authorization', 'Bearer   ');

        $this->expectException(AuthenticationException::class);

        $auth->authenticate($request);
    }

    public function testRejectsTokenMissingOrInvalidSubClaim(): void
    {
        $auth = $this->createAuthenticator();

        foreach ([null, '', '   ', ['arr'], "bad\0sub", str_repeat('a', 256)] as $badSub) {
            try {
                $auth->authenticate($this->requestWithClaims(['sub' => $badSub, 'scope' => 'read-collection']));
                $this->fail('Expected AuthenticationException for invalid sub claim.');
            } catch (AuthenticationException) {
                $this->addToAssertionCount(1);
            }
        }
    }

    public function testSanitizesNonStringOrOversizedUserProfileClaims(): void
    {
        $existing = (new User())->setKeycloakId('11111111-1111-1111-1111-111111111111');
        $this->userRepository->method('findByKeycloakId')->willReturn($existing);

        $auth     = $this->createAuthenticator();
        $passport = $auth->authenticate($this->requestWithClaims([
            'scope'              => 'read-collection',
            'email'              => "bad\0@example.test",
            'preferred_username' => str_repeat('x', 150),
        ]));
        $auth->createToken($passport, 'api');

        $this->assertNull($existing->getEmail());
        $this->assertSame(100, strlen($existing->getUsername()));
    }
}
