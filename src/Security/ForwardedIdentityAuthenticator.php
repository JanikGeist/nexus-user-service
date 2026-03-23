<?php

namespace App\Security;

use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Security\Core\Authentication\Token\TokenInterface;
use Symfony\Component\Security\Core\Exception\AuthenticationException;
use Symfony\Component\Security\Http\Authenticator\AbstractAuthenticator;
use Symfony\Component\Security\Http\Authenticator\Passport\Badge\UserBadge;
use Symfony\Component\Security\Http\Authenticator\Passport\Passport;
use Symfony\Component\Security\Http\Authenticator\Passport\SelfValidatingPassport;

/**
 * Authenticates requests using X-User-* headers injected by the Traefik JWT plugin.
 * These headers are guaranteed to be present on protected routes (Traefik strips
 * any externally-supplied X-User-* headers before injecting validated ones).
 */
final class ForwardedIdentityAuthenticator extends AbstractAuthenticator
{
    public function supports(Request $request): ?bool
    {
        return $request->headers->has('X-User-Id');
    }

    public function authenticate(Request $request): Passport
    {
        $idpId = $request->headers->get('X-User-Id', '');
        $username = $request->headers->get('X-User-Username', '');
        $email = $request->headers->get('X-User-Email', '');
        $rolesHeader = $request->headers->get('X-User-Roles', '');

        if ($idpId === '') {
            throw new AuthenticationException('Missing X-User-Id header');
        }

        $roles = $rolesHeader !== '' ? array_map('trim', explode(',', $rolesHeader)) : [];

        $identity = new ForwardedIdentity($idpId, $username, $email, $roles);

        return new SelfValidatingPassport(
            new UserBadge($idpId, fn () => $identity),
        );
    }

    public function onAuthenticationSuccess(Request $request, TokenInterface $token, string $firewallName): ?Response
    {
        // Let the request continue to the controller.
        return null;
    }

    public function onAuthenticationFailure(Request $request, AuthenticationException $exception): ?Response
    {
        return new JsonResponse(
            ['error' => 'unauthorized', 'message' => $exception->getMessage()],
            Response::HTTP_UNAUTHORIZED,
        );
    }
}
