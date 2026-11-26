<?php

declare(strict_types=1);

namespace Kraz\JsonRpcServerBundle\Security;

use Kraz\JsonRpcServer\Auth\AuthenticatorInterface;
use Kraz\JsonRpcServer\Auth\IdentityInterface;
use Kraz\JsonRpcServer\Context;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorageInterface;

/**
 * Authentication is the job of the firewall the endpoint sits behind — a
 * JWT, a static API key, a session, whatever the application configured.
 * This only reports its outcome to the JSON-RPC server.
 */
final readonly class SecurityAuthenticator implements AuthenticatorInterface
{
    public function __construct(private TokenStorageInterface|null $tokenStorage = null)
    {
    }

    public function authenticate(Context $context): IdentityInterface|null
    {
        $token = $this->tokenStorage?->getToken();
        $user  = $token?->getUser();

        return $token === null || $user === null ? null : new SecurityIdentity($user, $token);
    }
}
