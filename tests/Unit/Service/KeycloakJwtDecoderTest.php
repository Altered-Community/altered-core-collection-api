<?php

namespace App\Tests\Unit\Service;

use App\Service\KeycloakJwtDecoder;
use Firebase\JWT\ExpiredException;
use Firebase\JWT\JWT;
use PHPUnit\Framework\TestCase;
use Symfony\Contracts\Cache\CacheInterface;
use Symfony\Contracts\Cache\ItemInterface;
use Symfony\Contracts\HttpClient\HttpClientInterface;
use Symfony\Contracts\HttpClient\ResponseInterface;

class KeycloakJwtDecoderTest extends TestCase
{
    private const APP_SECRET = 'test-hs256-secret-key-at-least-32-bytes!!';
    private const BASE_URL   = 'https://auth.example.test';
    private const REALM      = 'players';
    private const ISSUER     = 'https://auth.example.test/realms/players';

    private static string $privateKeyPem;
    private static array  $jwks;

    public static function setUpBeforeClass(): void
    {
        $res = openssl_pkey_new([
            'private_key_bits' => 2048,
            'private_key_type' => OPENSSL_KEYTYPE_RSA,
        ]);
        self::assertNotFalse($res, 'Failed to generate RSA keypair for JWT tests.');

        openssl_pkey_export($res, $pem);
        $details = openssl_pkey_get_details($res);

        self::$privateKeyPem = $pem;
        self::$jwks = [
            'keys' => [[
                'kty' => 'RSA',
                'kid' => 'test-kid-1',
                'use' => 'sig',
                'alg' => 'RS256',
                'n'   => rtrim(strtr(base64_encode($details['rsa']['n']), '+/', '-_'), '='),
                'e'   => rtrim(strtr(base64_encode($details['rsa']['e']), '+/', '-_'), '='),
            ]],
        ];
    }

    private function createDecoder(
        bool   $devAuthEnabled = false,
        string $appEnv = 'prod',
        string $keycloakIssuer = '',
    ): KeycloakJwtDecoder {
        $httpClient = $this->createMock(HttpClientInterface::class);
        $response   = $this->createMock(ResponseInterface::class);
        $response->method('toArray')->willReturn(self::$jwks);
        $httpClient->method('request')->willReturn($response);

        $cache = $this->createMock(CacheInterface::class);
        $cache->method('get')->willReturnCallback(function (string $key, callable $cb): mixed {
            $item = $this->createMock(ItemInterface::class);
            $item->method('expiresAfter')->willReturnSelf();
            return $cb($item);
        });

        return new KeycloakJwtDecoder(
            $httpClient,
            $cache,
            self::BASE_URL,
            self::REALM,
            self::APP_SECRET,
            $devAuthEnabled,
            $appEnv,
            $keycloakIssuer,
        );
    }

    private function signRs256(array $claims): string
    {
        return JWT::encode($claims, self::$privateKeyPem, 'RS256', 'test-kid-1');
    }

    private function signDevHs256(array $claims): string
    {
        return JWT::encode($claims, self::APP_SECRET, 'HS256');
    }

    public function testDecodesValidKeycloakTokenWithMatchingIssuer(): void
    {
        $decoder = $this->createDecoder();
        $token   = $this->signRs256([
            'sub'   => 'user-123',
            'iss'   => self::ISSUER,
            'scope' => 'openid read-collection',
            'exp'   => time() + 300,
        ]);

        $decoded = $decoder->decode($token);

        $this->assertSame('user-123', $decoded->sub);
        $this->assertSame(self::ISSUER, $decoded->iss);
    }

    public function testRejectsKeycloakTokenWithWrongIssuer(): void
    {
        $decoder = $this->createDecoder();
        $token   = $this->signRs256([
            'sub' => 'user-123',
            'iss' => 'https://auth.example.test/realms/other-realm',
            'exp' => time() + 300,
        ]);

        $this->expectException(\UnexpectedValueException::class);
        $this->expectExceptionMessage('Invalid token issuer.');

        $decoder->decode($token);
    }

    public function testRejectsKeycloakTokenWithMissingIssuer(): void
    {
        $decoder = $this->createDecoder();
        $token   = $this->signRs256([
            'sub' => 'user-123',
            'exp' => time() + 300,
        ]);

        $this->expectException(\UnexpectedValueException::class);
        $this->expectExceptionMessage('Invalid token issuer.');

        $decoder->decode($token);
    }

    public function testRejectsKeycloakTokenWithMissingExpClaim(): void
    {
        $decoder = $this->createDecoder();
        $token   = $this->signRs256([
            'sub' => 'user-123',
            'iss' => self::ISSUER,
        ]);

        $this->expectException(\UnexpectedValueException::class);
        $this->expectExceptionMessage('exp');

        $decoder->decode($token);
    }

    public function testRejectsExpiredKeycloakToken(): void
    {
        $decoder = $this->createDecoder();
        $token   = $this->signRs256([
            'sub' => 'user-123',
            'iss' => self::ISSUER,
            'exp' => time() - 60,
        ]);

        $this->expectException(ExpiredException::class);

        $decoder->decode($token);
    }

    public function testSupportsExplicitKeycloakIssuerOverride(): void
    {
        $customIssuer = 'https://public.auth.example/realms/players';
        $decoder      = $this->createDecoder(keycloakIssuer: $customIssuer);

        $valid = $this->signRs256([
            'sub' => 'user-123',
            'iss' => $customIssuer,
            'exp' => time() + 300,
        ]);
        $this->assertSame('user-123', $decoder->decode($valid)->sub);

        $wrong = $this->signRs256([
            'sub' => 'user-123',
            'iss' => self::ISSUER,
            'exp' => time() + 300,
        ]);
        $this->expectException(\UnexpectedValueException::class);
        $decoder->decode($wrong);
    }

    public function testAllowsDevHs256TokenInDevAndTestWhenEnabled(): void
    {
        foreach (['dev', 'test'] as $env) {
            $decoder = $this->createDecoder(devAuthEnabled: true, appEnv: $env);
            $token   = $this->signDevHs256([
                'sub'   => 'dev-user-1',
                'iss'   => 'dev',
                'scope' => 'openid read-collection write-collection',
                'exp'   => time() + 300,
            ]);

            $decoded = $decoder->decode($token);

            $this->assertSame('dev-user-1', $decoded->sub);
            $this->assertSame('dev', $decoded->iss);
        }
    }

    public function testHardBlocksDevHs256TokenInProdEvenWhenDevAuthEnabled(): void
    {
        $decoder = $this->createDecoder(devAuthEnabled: true, appEnv: 'prod');
        $token   = $this->signDevHs256([
            'sub'   => 'dev-user-1',
            'iss'   => 'dev',
            'scope' => 'openid read-collection write-collection',
            'exp'   => time() + 300,
        ]);

        $this->expectException(\UnexpectedValueException::class);

        $decoder->decode($token);
    }

    public function testHardBlocksDevHs256TokenInStagingEvenWhenDevAuthEnabled(): void
    {
        $decoder = $this->createDecoder(devAuthEnabled: true, appEnv: 'staging');
        $token   = $this->signDevHs256([
            'sub' => 'dev-user-1',
            'iss' => 'dev',
            'exp' => time() + 300,
        ]);

        $this->expectException(\UnexpectedValueException::class);

        $decoder->decode($token);
    }

    public function testRejectsDevHs256TokenWhenDevAuthDisabled(): void
    {
        $decoder = $this->createDecoder(devAuthEnabled: false, appEnv: 'dev');
        $token   = $this->signDevHs256([
            'sub' => 'dev-user-1',
            'iss' => 'dev',
            'exp' => time() + 300,
        ]);

        $this->expectException(\UnexpectedValueException::class);

        $decoder->decode($token);
    }

    public function testRejectsDevTokenWithoutExp(): void
    {
        $decoder = $this->createDecoder(devAuthEnabled: true, appEnv: 'dev');
        $token   = $this->signDevHs256([
            'sub' => 'dev-user-1',
            'iss' => 'dev',
        ]);

        $this->expectException(\UnexpectedValueException::class);
        $this->expectExceptionMessage('exp');

        $decoder->decode($token);
    }

    public function testRejectsMalformedAndNullByteTokens(): void
    {
        $decoder = $this->createDecoder();

        foreach (['', 'not.a.valid.jwt', 'only-one-part', "a.b.c\0", "a.b.c extra"] as $bad) {
            try {
                $decoder->decode($bad);
                $this->fail(sprintf('Expected malformed token "%s" to be rejected.', $bad));
            } catch (\UnexpectedValueException) {
                $this->addToAssertionCount(1);
            }
        }
    }
}
