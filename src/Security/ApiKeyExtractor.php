<?php

declare(strict_types=1);

namespace Kraz\JsonRpcServerBundle\Security;

use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Security\Http\AccessToken\AccessTokenExtractorInterface;

use function is_string;

/**
 * Reads an API key from a dedicated header ("X-API-Key: <key>"). Combine it
 * with the "header" extractor to accept "Authorization: Bearer <key>" too.
 *
 * With kraz_json_rpc_server.api_keys.query_parameter set, a client which sent
 * no such header may pass the key in the URI instead ("/rpc?key=<key>"). The
 * key then shows up wherever URIs are recorded (access logs, proxies, the
 * "request" log channel of Symfony): meant for trusted networks only.
 */
final readonly class ApiKeyExtractor implements AccessTokenExtractorInterface
{
    public function __construct(
        private string $header = 'X-API-Key',
        private string|null $queryParameter = null,
    ) {
    }

    public function extractAccessToken(Request $request): string|null
    {
        $key = $request->headers->get($this->header);
        if ($key !== null && $key !== '') {
            return $key;
        }

        if ($this->queryParameter === null) {
            return null;
        }

        // Not InputBag::get(): "?key[]=x" must be ignored, not answered with a 400.
        $key = $request->query->all()[$this->queryParameter] ?? null;

        return is_string($key) && $key !== '' ? $key : null;
    }
}
