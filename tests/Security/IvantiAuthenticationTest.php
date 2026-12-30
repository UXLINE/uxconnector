<?php

declare(strict_types=1);

namespace GlpiPlugin\Uxconnector\Tests\Security;

use GlpiPlugin\Uxconnector\Domain\Engine\Entity\AuthConfig;
use GlpiPlugin\Uxconnector\Domain\Engine\Enum\AuthMethod;
use GlpiPlugin\Uxconnector\Domain\Engine\Exception\HttpEngineException;
use GlpiPlugin\Uxconnector\Domain\Engine\Http\HttpMethod;
use GlpiPlugin\Uxconnector\Domain\Engine\Http\HttpRequest;
use GlpiPlugin\Uxconnector\Domain\Engine\Security\DestinationPolicyInterface;
use GlpiPlugin\Uxconnector\Domain\Engine\ValueObject\AuthConfigName;
use GlpiPlugin\Uxconnector\Domain\Shared\ValueObject\Endpoint;
use GlpiPlugin\Uxconnector\Infrastructure\Engine\Http\Authentication\AuthenticationStrategyFactory;
use GlpiPlugin\Uxconnector\Infrastructure\Engine\Http\Authentication\OAuth2TokenClient;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class IvantiAuthenticationTest extends TestCase
{
    /** @return iterable<string, array{AuthMethod, array<string, string>}> */
    public static function headerFormats(): iterable
    {
        yield 'Ivanti' => [AuthMethod::IVANTI_REST_API_KEY, ['Authorization' => 'rest_api_key=reference-id']];
        yield 'generic' => [AuthMethod::API_KEY, ['X-Api-Key' => 'reference-id']];
        yield 'bearer' => [AuthMethod::BEARER_TOKEN, ['Authorization' => 'Bearer reference-id']];
    }

    #[DataProvider('headerFormats')]
    public function testRequestUsesOnlyTheSelectedCredentialScheme(AuthMethod $method, array $expected): void
    {
        $request = new HttpRequest(HttpMethod::GET, '/api/odata/businessobject/incidents');
        $config = $this->config($method);
        $result = $this->factory()->create($config, 'reference-id')->authenticate($request);

        self::assertTrue($method->requiresVaultedCredentials());
        self::assertSame($expected, $result->headers);
        self::assertSame($request->path, $result->path);
        self::assertSame([], $result->queryParameters);
    }

    /** @return iterable<string, array{?string}> */
    public static function invalidReferenceIds(): iterable
    {
        yield 'absent' => [null];
        yield 'empty' => [''];
        yield 'whitespace' => ['example reference'];
    }

    #[DataProvider('invalidReferenceIds')]
    public function testInvalidReferenceIdIsRejected(?string $referenceId): void
    {
        $this->expectException(HttpEngineException::class);
        $this->factory()->create($this->config(AuthMethod::IVANTI_REST_API_KEY), $referenceId);
    }

    private function factory(): AuthenticationStrategyFactory
    {
        $policy = $this->createStub(DestinationPolicyInterface::class);

        return new AuthenticationStrategyFactory(new OAuth2TokenClient($policy), $policy);
    }

    private function config(AuthMethod $method): AuthConfig
    {
        return AuthConfig::create(new AuthConfigName('Ivanti QA'), new Endpoint('https://qa.example'), $method);
    }
}
