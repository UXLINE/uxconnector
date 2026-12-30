<?php

declare(strict_types=1);

namespace GlpiPlugin\Uxconnector\Tests\Security;

use GlpiPlugin\Uxconnector\Domain\Engine\Entity\AuthConfig;
use GlpiPlugin\Uxconnector\Domain\Engine\Enum\AuthMethod;
use GlpiPlugin\Uxconnector\Domain\Engine\Http\HttpEngineInterface;
use GlpiPlugin\Uxconnector\Domain\Engine\Http\HttpMethod;
use GlpiPlugin\Uxconnector\Domain\Engine\Http\HttpRequest;
use GlpiPlugin\Uxconnector\Domain\Engine\Http\HttpResponse;
use GlpiPlugin\Uxconnector\Domain\Engine\ValueObject\AuthConfigName;
use GlpiPlugin\Uxconnector\Domain\Shared\ValueObject\Endpoint;
use GlpiPlugin\Uxconnector\Infrastructure\Ivanti\IvantiJournalReader;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class IvantiJournalTest extends TestCase
{
    private const PARENT = '00000000000000000000000000000001';
    private const CHILD = '00000000000000000000000000000002';

    public static function kinds(): array
    {
        return [['Incident', false, 'Journal__Notess', 'NotesBody'], ['ServiceReq', true, 'Journal__Emails', 'EmailBody']];
    }

    #[DataProvider('kinds')]
    public function testProjectionAndPaginationKeepTheSameParent(string $type, bool $email, string $collection, string $body): void
    {
        $engine = $this->createMock(HttpEngineInterface::class);
        $requests = [];
        $engine->expects(self::exactly(2))->method('execute')->willReturnCallback(
            function ($auth, HttpRequest $r) use (&$requests, $type, $body, $collection): HttpResponse {
                self::assertSame(HttpMethod::GET, $r->method);
                self::assertSame('/api/odata/businessobject/' . $collection, $r->path);
                self::assertSame("ParentLink_RecID eq '" . self::PARENT . "' and ParentLink_Category eq '$type'", $r->queryParameters['$filter']);
                self::assertStringNotContainsString('Attachment', $r->queryParameters['$select']);
                self::assertSame((string) count($requests), $r->queryParameters['$skip']);
                $requests[] = $r;
                $rows = count($requests) === 1 ? [[
                    'RecId' => self::CHILD, 'ParentLink_RecID' => self::PARENT, 'ParentLink_Category' => $type,
                    $body => 'test', 'PublishToWeb' => false,
                ]] : [];
                return new HttpResponse(200, [], json_encode(['value' => $rows], JSON_THROW_ON_ERROR));
            },
        );
        $rows = iterator_to_array((new IvantiJournalReader($engine))->read($this->auth(), self::PARENT, $type, $email));
        self::assertSame('test', $rows[0]['body']);
        self::assertFalse($rows[0]['PublishToWeb']);
    }

    public static function invalidRows(): array
    {
        return [[['AttachmentData' => 'payload']], [['ParentLink_Category' => 'ServiceReq']], [['ParentLink_RecID' => self::CHILD]]];
    }

    #[DataProvider('invalidRows')]
    public function testInvalidProjectionOrParentIsRejected(array $changes): void
    {
        $row = $changes + ['RecId' => self::CHILD, 'ParentLink_RecID' => self::PARENT,
            'ParentLink_Category' => 'Incident', 'NotesBody' => 'text'];
        $engine = $this->createMock(HttpEngineInterface::class);
        $engine->expects(self::once())->method('execute')->willReturn(new HttpResponse(200, [], json_encode(['value' => [$row]], JSON_THROW_ON_ERROR)));
        $this->expectException(\UnexpectedValueException::class);
        iterator_to_array((new IvantiJournalReader($engine))->read($this->auth(), self::PARENT, 'Incident', false));
    }

    private function auth(): AuthConfig
    {
        return AuthConfig::create(new AuthConfigName('Ivanti QA'), new Endpoint('https://qa.example'), AuthMethod::IVANTI_REST_API_KEY, connectorId: 'ivanti');
    }
}
