<?php

namespace App\Controller;

use Firebase\JWT\JWT;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

class DevAuthController extends AbstractController
{
    private const ALLOWED_ENVS  = ['dev', 'test'];
    private const DEFAULT_SCOPE = 'openid read-collection write-collection';

    public function __construct(
        private readonly string $appSecret,
        private readonly bool   $devAuthEnabled,
        private readonly string $appEnv = 'prod',
    ) {}

    #[Route('/api/dev/auth', name: 'dev_auth', methods: ['POST'])]
    public function __invoke(Request $request): JsonResponse
    {
        // Hard-block unconditionally outside dev/test (e.g. prod), even if DEV_AUTH_ENABLED=true.
        if (!in_array($this->appEnv, self::ALLOWED_ENVS, true) || !$this->devAuthEnabled) {
            return new JsonResponse(['error' => 'Not found.'], Response::HTTP_NOT_FOUND);
        }

        $content = $request->getContent();
        if (trim($content) === '') {
            $body = [];
        } else {
            $body = json_decode($content, true);
            if (!is_array($body) || (array_is_list($body) && $body !== [])) {
                return new JsonResponse(['error' => 'Invalid JSON body.'], Response::HTTP_BAD_REQUEST);
            }
        }

        $sub = $body['sub'] ?? ('dev-user-' . uniqid());
        if (!is_string($sub) || trim($sub) === '' || str_contains($sub, "\0") || !mb_check_encoding($sub, 'UTF-8') || strlen($sub) > 255) {
            return new JsonResponse(['error' => '"sub" must be a valid non-empty string.'], Response::HTTP_BAD_REQUEST);
        }

        $email = $body['email'] ?? null;
        if ($email !== null && (!is_string($email) || str_contains($email, "\0") || !mb_check_encoding($email, 'UTF-8') || strlen($email) > 255)) {
            return new JsonResponse(['error' => '"email" must be a valid string or null.'], Response::HTTP_BAD_REQUEST);
        }

        $username = $body['username'] ?? 'dev-user';
        if (!is_string($username) || str_contains($username, "\0") || !mb_check_encoding($username, 'UTF-8') || strlen($username) > 100) {
            return new JsonResponse(['error' => '"username" must be a valid string.'], Response::HTTP_BAD_REQUEST);
        }

        $scope = $body['scope'] ?? self::DEFAULT_SCOPE;
        if (!is_string($scope) || str_contains($scope, "\0") || !mb_check_encoding($scope, 'UTF-8') || strlen($scope) > 512) {
            return new JsonResponse(['error' => '"scope" must be a valid string.'], Response::HTTP_BAD_REQUEST);
        }

        $azp = $body['azp'] ?? null;
        if ($azp !== null && (!is_string($azp) || str_contains($azp, "\0") || !mb_check_encoding($azp, 'UTF-8') || strlen($azp) > 100)) {
            return new JsonResponse(['error' => '"azp" must be a valid string or null.'], Response::HTTP_BAD_REQUEST);
        }

        $now     = time();
        $payload = [
            'sub'                => $sub,
            'preferred_username' => $username,
            'email'              => $email,
            'name'               => $username,
            'scope'              => $scope,
            'iss'                => 'dev',
            'iat'                => $now,
            'exp'                => $now + 3600,
        ];
        if ($azp !== null) {
            $payload['azp'] = $azp;
        }

        $token = JWT::encode($payload, $this->appSecret, 'HS256');

        return new JsonResponse([
            'token'      => $token,
            'expires_in' => 3600,
            'payload'    => $payload,
        ]);
    }
}
