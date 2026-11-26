<?php

declare(strict_types=1);

namespace Kraz\JsonRpcServerBundle\Security;

use SensitiveParameter;
use Symfony\Component\Security\Core\Exception\BadCredentialsException;
use Symfony\Component\Security\Core\User\InMemoryUser;
use Symfony\Component\Security\Http\AccessToken\AccessTokenHandlerInterface;
use Symfony\Component\Security\Http\Authenticator\Passport\Badge\UserBadge;

use function hash_equals;

/**
 * Token handler of the "access_token" authenticator for the static API keys
 * configured under kraz_json_rpc_server.api_keys:
 *
 *     firewalls:
 *         rpc:
 *             pattern: ^/rpc
 *             stateless: true
 *             access_token:
 *                 token_handler: kraz_json_rpc_server.api_key_handler
 *                 token_extractors: kraz_json_rpc_server.api_key_extractor
 *
 * The clients are not users of the application: each key authenticates as an
 * in-memory user carrying the roles the configuration gives it.
 */
final readonly class ApiKeyHandler implements AccessTokenHandlerInterface
{
    /** @param array<string, array{key: string, roles?: list<string>}> $keys indexed by user identifier */
    public function __construct(private array $keys)
    {
    }

    public function getUserBadgeFrom(#[SensitiveParameter]
    string $accessToken,): UserBadge
    {
        $found = null;
        // No early exit: every key is compared, in constant time.
        foreach ($this->keys as $identifier => $client) {
            if (! hash_equals($client['key'], $accessToken)) {
                continue;
            }

            $found = (string) $identifier;
        }

        if ($found === null) {
            throw new BadCredentialsException('Invalid API key.');
        }

        $roles = $this->keys[$found]['roles'] ?? [];

        return new UserBadge($found, static fn (string $identifier): InMemoryUser => new InMemoryUser($identifier, null, $roles));
    }
}
