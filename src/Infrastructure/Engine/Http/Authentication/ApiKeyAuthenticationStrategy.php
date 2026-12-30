<?php

/**
 * -------------------------------------------------------------------------
 * UXConnector plugin for GLPI
 * -------------------------------------------------------------------------
 *
 * @copyright HELPLINE
 * @license   GPL-3.0-or-later
 * -------------------------------------------------------------------------
 */

declare(strict_types=1);

namespace GlpiPlugin\Uxconnector\Infrastructure\Engine\Http\Authentication;

use GlpiPlugin\Uxconnector\Domain\Engine\Http\HttpRequest;

/**
 * API key authentication via a request header.
 *
 * The factory selects the header name. Generic API key connections use X-Api-Key.
 */
final class ApiKeyAuthenticationStrategy implements AuthenticationStrategy
{
    private const DEFAULT_HEADER_NAME = 'X-Api-Key';

    public function __construct(
        #[\SensitiveParameter] private readonly string $apiKey,
        private readonly string $headerName = self::DEFAULT_HEADER_NAME
    ) {
    }

    public function authenticate(HttpRequest $request): HttpRequest
    {
        return $request->withHeader($this->headerName, $this->apiKey);
    }
}
