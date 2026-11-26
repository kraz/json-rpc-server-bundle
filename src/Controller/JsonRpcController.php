<?php

declare(strict_types=1);

namespace Kraz\JsonRpcServerBundle\Controller;

use Kraz\JsonRpcServer\Context;
use Kraz\JsonRpcServer\Exception\AuthenticationException;
use Kraz\JsonRpcServer\Exception\InvalidRequestException;
use Kraz\JsonRpcServer\Exception\JsonRpcException;
use Kraz\JsonRpcServer\Message\Response as JsonRpcResponse;
use Kraz\JsonRpcServer\Smd\SmdGenerator;
use Kraz\JsonRpcServerBundle\KrazJsonRpcServerBundle;
use Kraz\JsonRpcServerBundle\ServerRegistry;
use LogicException;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

use function array_filter;
use function array_map;
use function implode;
use function is_string;
use function json_encode;
use function mb_strlen;
use function mb_strtolower;
use function sprintf;
use function str_contains;

use const JSON_PRESERVE_ZERO_FRACTION;
use const JSON_THROW_ON_ERROR;
use const JSON_UNESCAPED_SLASHES;
use const JSON_UNESCAPED_UNICODE;

/**
 * The HTTP endpoint of a JSON-RPC server; the route says which one, in its
 * "_json_rpc_server" default.
 *
 *  - POST <path>     answers the JSON-RPC payload of the body
 *  - GET  <path>?smd answers the service mapping description of the server
 *
 * The status is 200 for every JSON-RPC answer, errors included, and 204 when
 * there is nothing to answer. 401 and 429 are used when nothing was called at
 * all: the credentials were not valid, or the rate limiter refused the payload.
 */
final readonly class JsonRpcController
{
    private const int JSON_FLAGS = JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PRESERVE_ZERO_FRACTION;

    public function __construct(
        private ServerRegistry $servers,
        private SmdGenerator $smdGenerator = new SmdGenerator(),
    ) {
    }

    public function __invoke(Request $request): Response
    {
        $name = $request->attributes->get(KrazJsonRpcServerBundle::ROUTE_SERVER_ATTRIBUTE, 'default');
        if (! is_string($name) || ! $this->servers->has($name)) {
            throw new LogicException(sprintf('The route "%s" must name one of the JSON-RPC servers ("%s") in its "%s" default.', $request->attributes->getString('_route'), implode('", "', $this->servers->getNames()), KrazJsonRpcServerBundle::ROUTE_SERVER_ATTRIBUTE));
        }

        $server   = $this->servers->get($name);
        $endpoint = $this->servers->getEndpoint($name);
        $context  = new Context(
            array_map(static fn (array $values): string => implode(', ', array_filter($values, is_string(...))), $request->headers->all()),
            $request->getClientIp(),
            [Context::ATTRIBUTE_HTTP_REQUEST => $request, Context::ATTRIBUTE_HTTP_QUERY => $request->query->all()],
            transport: 'http',
        );

        if ($request->isMethod('GET') || $request->isMethod('HEAD')) {
            if (! $endpoint['smd'] || ! $request->query->has('smd')) {
                return $this->error(Response::HTTP_METHOD_NOT_ALLOWED, new InvalidRequestException('Invalid Request: a JSON-RPC call must be sent with the POST method.'), ['Allow' => 'POST']);
            }

            try {
                $smd = $this->smdGenerator->generate($server, $context, $request->getSchemeAndHttpHost() . $request->getBaseUrl() . $request->getPathInfo());
            } catch (AuthenticationException $e) {
                return $this->error(Response::HTTP_UNAUTHORIZED, $e);
            }

            return $this->json(json_encode($smd, self::JSON_FLAGS));
        }

        if (! $request->isMethod('POST')) {
            return $this->error(Response::HTTP_METHOD_NOT_ALLOWED, new InvalidRequestException('Invalid Request: a JSON-RPC call must be sent with the POST method.'), ['Allow' => $endpoint['smd'] ? 'GET, POST' : 'POST']);
        }

        $contentType = mb_strtolower($request->headers->get('Content-Type') ?? '');
        if ($contentType !== '' && ! str_contains($contentType, 'json')) {
            return $this->error(Response::HTTP_UNSUPPORTED_MEDIA_TYPE, new InvalidRequestException('Invalid Request: the content type must be "application/json".'));
        }

        $limit = $endpoint['max_body_size'];
        if ($limit > 0 && ((int) $request->headers->get('Content-Length', '0') > $limit || mb_strlen($request->getContent(), '8bit') > $limit)) {
            return $this->error(Response::HTTP_REQUEST_ENTITY_TOO_LARGE, new InvalidRequestException('Invalid Request: the payload is too large.', ['maxBodySize' => $limit]));
        }

        $result = $server->handle($request->getContent(), $context);

        $response = match (true) {
            $result->isRateLimited() => $this->json((string) $result->body, Response::HTTP_TOO_MANY_REQUESTS),
            $result->authenticationFailed => $this->json((string) $result->body, Response::HTTP_UNAUTHORIZED),
            $result->body === null => new Response(null, Response::HTTP_NO_CONTENT),
            default => $this->json($result->body),
        };

        $rateLimit = $result->rateLimit;
        if ($rateLimit !== null) {
            $response->headers->set('X-RateLimit-Limit', (string) $rateLimit->limit);
            $response->headers->set('X-RateLimit-Remaining', (string) $rateLimit->remaining);
            if (! $rateLimit->accepted) {
                $response->headers->set('Retry-After', (string) $rateLimit->retryAfter);
            }
        }

        return $response;
    }

    /** @param array<string, string> $headers */
    private function error(int $status, JsonRpcException $exception, array $headers = []): JsonResponse
    {
        return $this->json(json_encode(JsonRpcResponse::failure(null, $exception->toError()), self::JSON_FLAGS), $status, $headers);
    }

    /** @param array<string, string> $headers */
    private function json(string $json, int $status = Response::HTTP_OK, array $headers = []): JsonResponse
    {
        $response = JsonResponse::fromJsonString($json, $status, $headers);
        $response->headers->set('Cache-Control', 'no-store');

        return $response;
    }
}
