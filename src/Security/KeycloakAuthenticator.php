<?php

namespace App\Security;

use App\Entity\User;
use App\Repository\UserRepository;
use App\Service\KeycloakJwtDecoder;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Security\Core\Authentication\Token\TokenInterface;
use Symfony\Component\Security\Core\Exception\AuthenticationException;
use Symfony\Component\Security\Http\Authenticator\AbstractAuthenticator;
use Symfony\Component\Security\Http\Authenticator\Passport\Badge\UserBadge;
use Symfony\Component\Security\Http\Authenticator\Passport\Passport;
use Symfony\Component\Security\Http\Authenticator\Passport\SelfValidatingPassport;
use Symfony\Component\Security\Http\Authenticator\Token\PostAuthenticationToken;
use Symfony\Component\Security\Http\EntryPoint\AuthenticationEntryPointInterface;

class KeycloakAuthenticator extends AbstractAuthenticator implements AuthenticationEntryPointInterface
{
    public const SCOPE_READ_COLLECTION  = 'read-collection';
    public const SCOPE_WRITE_COLLECTION = 'write-collection';

    public const ROLE_SCOPE_READ_COLLECTION  = 'ROLE_SCOPE_READ_COLLECTION';
    public const ROLE_SCOPE_WRITE_COLLECTION = 'ROLE_SCOPE_WRITE_COLLECTION';

    private const PASSPORT_SCOPE_ROLES_ATTR = '_keycloak_scope_roles';

    /** @var list<string> */
    private readonly array $trustedWriteClients;

    public function __construct(
        private readonly UserRepository         $userRepository,
        private readonly EntityManagerInterface $em,
        private readonly KeycloakJwtDecoder     $jwtDecoder,
        string                                  $trustedWriteClients = 'main-site',
    ) {
        $clients = [];
        foreach (explode(',', $trustedWriteClients) as $client) {
            $trimmed = trim($client);
            if ($trimmed !== '') {
                $clients[] = $trimmed;
            }
        }
        $this->trustedWriteClients = array_values(array_unique($clients));
    }

    public function supports(Request $request): ?bool
    {
        $authHeader = $request->headers->get('Authorization', '');

        return $request->headers->has('Authorization')
            && is_string($authHeader)
            && stripos($authHeader, 'Bearer ') === 0;
    }

    public function authenticate(Request $request): Passport
    {
        $token = trim(substr((string) $request->headers->get('Authorization', ''), 7));
        if ($token === '') {
            throw new AuthenticationException('Empty bearer token.');
        }

        try {
            $decoded = $this->jwtDecoder->decode($token);
        } catch (\Throwable $e) {
            throw new AuthenticationException('Invalid token: ' . $e->getMessage());
        }

        $keycloakId = $decoded->sub ?? null;
        if (
            !is_string($keycloakId)
            || trim($keycloakId) === ''
            || str_contains($keycloakId, "\0")
            || !mb_check_encoding($keycloakId, 'UTF-8')
            || strlen($keycloakId) > 255
        ) {
            throw new AuthenticationException('Token missing valid sub claim.');
        }

        $scopeRoles = $this->resolveScopeRoles($decoded);

        $passport = new SelfValidatingPassport(
            new UserBadge($keycloakId, function (string $keycloakId) use ($decoded, $scopeRoles): User {
                // Avoid writing to the database when the token holds no collection scopes at all;
                // Symfony's access_control will immediately reject the request with 403 Forbidden.
                if ($scopeRoles === []) {
                    $transient = new User();
                    $transient->setKeycloakId($keycloakId);

                    return $transient;
                }

                return $this->findOrCreateUser($keycloakId, $decoded);
            })
        );
        $passport->setAttribute(self::PASSPORT_SCOPE_ROLES_ATTR, $scopeRoles);

        return $passport;
    }

    public function createToken(Passport $passport, string $firewallName): TokenInterface
    {
        /** @var list<string> $scopeRoles */
        $scopeRoles = $passport->getAttribute(self::PASSPORT_SCOPE_ROLES_ATTR, []);
        $roles      = array_values(array_unique(array_merge($passport->getUser()->getRoles(), $scopeRoles)));

        return new PostAuthenticationToken($passport->getUser(), $firewallName, $roles);
    }

    public function onAuthenticationSuccess(Request $request, TokenInterface $token, string $firewallName): ?Response
    {
        return null;
    }

    public function onAuthenticationFailure(Request $request, AuthenticationException $exception): Response
    {
        return new JsonResponse(
            ['error' => $exception->getMessageKey()],
            Response::HTTP_UNAUTHORIZED,
            ['WWW-Authenticate' => 'Bearer'],
        );
    }

    public function start(Request $request, ?AuthenticationException $authException = null): Response
    {
        return new JsonResponse(
            ['error' => 'Authentication required.'],
            Response::HTTP_UNAUTHORIZED,
            ['WWW-Authenticate' => 'Bearer'],
        );
    }

    /**
     * Map OAuth2 `scope` (and trusted first-party `azp`) claims to Symfony security roles.
     *
     * - `read-collection` grants read access (`ROLE_SCOPE_READ_COLLECTION`).
     * - `write-collection` grants write access (`ROLE_SCOPE_WRITE_COLLECTION`).
     * - Trusted first-party BFF clients configured in `KEYCLOAK_TRUSTED_WRITE_CLIENTS`
     *   (default `main-site`, matching `AlteredOwnership` and `AlteredAuth/dev/realm-export.json`
     *   where `main-site` intentionally carries `read-collection` without `write-collection`)
     *   are also granted write access when carrying `read-collection`.
     *
     * @return list<string>
     */
    private function resolveScopeRoles(object $decoded): array
    {
        $rawScope = $decoded->scope ?? null;
        if (!is_string($rawScope) || trim($rawScope) === '') {
            return [];
        }

        $scopes = preg_split('/\s+/', trim($rawScope), -1, PREG_SPLIT_NO_EMPTY) ?: [];
        $hasRead  = in_array(self::SCOPE_READ_COLLECTION, $scopes, true);
        $hasWrite = in_array(self::SCOPE_WRITE_COLLECTION, $scopes, true);

        $azp = isset($decoded->azp) && is_string($decoded->azp) ? trim($decoded->azp) : '';
        $isTrustedWriteClient = $azp !== '' && in_array($azp, $this->trustedWriteClients, true);

        $roles = [];
        if ($hasRead) {
            $roles[] = self::ROLE_SCOPE_READ_COLLECTION;
        }
        if ($hasWrite || ($hasRead && $isTrustedWriteClient)) {
            $roles[] = self::ROLE_SCOPE_WRITE_COLLECTION;
        }

        return $roles;
    }

    private function findOrCreateUser(string $keycloakId, object $decoded): User
    {
        $user = $this->userRepository->findByKeycloakId($keycloakId);

        if (!$user) {
            $user = new User();
            $user->setKeycloakId($keycloakId);
            $this->em->persist($user);
        }

        $user->setEmail($this->sanitizeClaimString($decoded->email ?? null, 255));

        $rawUsername = isset($decoded->preferred_username) && is_string($decoded->preferred_username)
            ? $decoded->preferred_username
            : (isset($decoded->name) && is_string($decoded->name) ? $decoded->name : null);
        $user->setUsername($this->sanitizeClaimString($rawUsername, 100));
        $user->setUpdatedAt(new \DateTimeImmutable());

        $this->em->flush();

        return $user;
    }

    private function sanitizeClaimString(mixed $value, int $maxLength): ?string
    {
        if (!is_string($value)) {
            return null;
        }
        if (str_contains($value, "\0") || !mb_check_encoding($value, 'UTF-8')) {
            return null;
        }

        return mb_substr($value, 0, $maxLength);
    }
}
