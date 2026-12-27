<?php

namespace App\Tests\Unit\Controller;

use App\Controller\DevAuthController;
use Firebase\JWT\JWT;
use Firebase\JWT\Key;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

class DevAuthControllerTest extends TestCase
{
    private const SECRET = 'test-hs256-secret-key-at-least-32-bytes!!';

    private function postJson(string $rawBody = ''): Request
    {
        return Request::create('/api/dev/auth', 'POST', [], [], [], [], $rawBody);
    }

    public function testHardBlocksInProdEvenWhenDevAuthEnabled(): void
    {
        $controller = new DevAuthController(self::SECRET, true, 'prod');
        $response   = $controller->__invoke($this->postJson('{"sub":"alice"}'));

        $this->assertSame(Response::HTTP_NOT_FOUND, $response->getStatusCode());
    }

    public function testHardBlocksInStagingEvenWhenDevAuthEnabled(): void
    {
        $controller = new DevAuthController(self::SECRET, true, 'staging');
        $response   = $controller->__invoke($this->postJson('{"sub":"alice"}'));

        $this->assertSame(Response::HTTP_NOT_FOUND, $response->getStatusCode());
    }

    public function testBlocksInDevWhenDevAuthDisabled(): void
    {
        $controller = new DevAuthController(self::SECRET, false, 'dev');
        $response   = $controller->__invoke($this->postJson('{"sub":"alice"}'));

        $this->assertSame(Response::HTTP_NOT_FOUND, $response->getStatusCode());
    }

    public function testMintsValidTokenWithDefaultScopesInDevAndTest(): void
    {
        foreach (['dev', 'test'] as $env) {
            $controller = new DevAuthController(self::SECRET, true, $env);
            $response   = $controller->__invoke($this->postJson(json_encode([
                'sub'      => 'user-42',
                'email'    => 'alice@example.test',
                'username' => 'alice',
            ])));

            $this->assertSame(Response::HTTP_OK, $response->getStatusCode());

            $data    = json_decode($response->getContent(), true);
            $decoded = JWT::decode($data['token'], new Key(self::SECRET, 'HS256'));

            $this->assertSame('user-42', $decoded->sub);
            $this->assertSame('dev', $decoded->iss);
            $this->assertSame('openid read-collection write-collection', $decoded->scope);
            $this->assertGreaterThan(time(), $decoded->exp);
        }
    }

    public function testAllowsEmptyBodyAndCustomScopeAndAzp(): void
    {
        $controller = new DevAuthController(self::SECRET, true, 'dev');

        $emptyResp = $controller->__invoke($this->postJson(''));
        $this->assertSame(Response::HTTP_OK, $emptyResp->getStatusCode());

        $customResp = $controller->__invoke($this->postJson(json_encode([
            'sub'   => 'user-42',
            'scope' => 'openid read-collection',
            'azp'   => 'main-site',
        ])));
        $this->assertSame(Response::HTTP_OK, $customResp->getStatusCode());
        $data = json_decode($customResp->getContent(), true);
        $this->assertSame('openid read-collection', $data['payload']['scope']);
        $this->assertSame('main-site', $data['payload']['azp']);
    }

    public function testRejectsMalformedJsonAndInvalidFieldTypesWith400(): void
    {
        $controller = new DevAuthController(self::SECRET, true, 'dev');

        $badPayloads = [
            '{bad-json',
            '["list"]',
            json_encode(['sub' => ['array']]),
            json_encode(['sub' => '']),
            json_encode(['sub' => "bad\0sub"]),
            json_encode(['email' => ['array']]),
            json_encode(['username' => ['array']]),
            json_encode(['scope' => ['array']]),
            json_encode(['azp' => 123]),
        ];

        foreach ($badPayloads as $payload) {
            $response = $controller->__invoke($this->postJson($payload));
            $this->assertSame(Response::HTTP_BAD_REQUEST, $response->getStatusCode(), "Expected 400 for payload: {$payload}");
        }
    }
}
