<?php

declare(strict_types=1);

namespace Kraz\JsonRpcServerBundle\Security;

use Kraz\JsonRpcServer\Auth\AuthorizationCheckerInterface;
use Kraz\JsonRpcServer\Auth\IdentityAuthorizationChecker;
use Kraz\JsonRpcServer\Auth\IdentityInterface;
use Kraz\JsonRpcServer\Context;
use Kraz\JsonRpcServer\Method\MethodDescriptor;
use Symfony\Component\Security\Core\Authorization\AuthorizationCheckerInterface as SecurityAuthorizationCheckerInterface;

/**
 * A permission of #[RequiresPermission] is a security attribute: a role, or
 * anything else a voter of the application decides on. The voters receive the
 * descriptor of the method as the subject.
 */
final readonly class SecurityAuthorizationChecker implements AuthorizationCheckerInterface
{
    public function __construct(private SecurityAuthorizationCheckerInterface|null $authorizationChecker = null)
    {
    }

    public function isGranted(string $permission, IdentityInterface $identity, MethodDescriptor $method, Context $context): bool
    {
        if ($this->authorizationChecker === null || ! $identity instanceof SecurityIdentity) {
            // No security component, or an identity which did not come from it: all there is to go by is the identity itself.
            return new IdentityAuthorizationChecker()->isGranted($permission, $identity, $method, $context);
        }

        return $this->authorizationChecker->isGranted($permission, $method);
    }
}
