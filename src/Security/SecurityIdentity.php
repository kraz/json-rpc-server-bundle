<?php

declare(strict_types=1);

namespace Kraz\JsonRpcServerBundle\Security;

use Kraz\JsonRpcServer\Auth\PermissionsAwareIdentityInterface;
use Symfony\Component\Security\Core\Authentication\Token\TokenInterface;
use Symfony\Component\Security\Core\User\UserInterface;

use function array_values;

/**
 * The user the firewall has authenticated, as the caller of a JSON-RPC method.
 *
 * A method gets hold of it — and through it of the user — by declaring a
 * parameter of this type or of the IdentityInterface type.
 */
final readonly class SecurityIdentity implements PermissionsAwareIdentityInterface
{
    public function __construct(
        private UserInterface $user,
        private TokenInterface $token,
    ) {
    }

    public function getIdentifier(): string
    {
        return $this->user->getUserIdentifier();
    }

    /** @inheritDoc */
    public function getPermissions(): array
    {
        return array_values($this->token->getRoleNames());
    }

    public function getUser(): UserInterface
    {
        return $this->user;
    }

    public function getToken(): TokenInterface
    {
        return $this->token;
    }
}
