<?php

namespace App\Security;

use App\Http\ProblemResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Security\Core\Authentication\Token\TokenInterface;
use Symfony\Component\Security\Core\Exception\AuthenticationException;
use Symfony\Component\Security\Http\Authenticator\AbstractAuthenticator;
use Symfony\Component\Security\Http\Authenticator\Passport\Badge\UserBadge;
use Symfony\Component\Security\Http\Authenticator\Passport\Passport;
use Symfony\Component\Security\Http\Authenticator\Passport\SelfValidatingPassport;
use Symfony\Component\Security\Http\EntryPoint\AuthenticationEntryPointInterface;

/**
 * Authenticates requests using X-Auth-Request-* headers injected by Traefik's
 * forwardAuth middleware (backed by oauth2-proxy). These headers are guaranteed
 * to be present on protected routes (Traefik strips any externally-supplied
 * X-Auth-Request-* headers before injecting validated ones).
 *
 * X-Auth-Request-User carries the Keycloak sub (UUID) — the canonical user ID.
 */
final class ForwardedIdentityAuthenticator extends AbstractAuthenticator implements AuthenticationEntryPointInterface
{
    public function supports(Request $request): ?bool
    {
        return $request->headers->has('X-Auth-Request-User');
    }

    public function authenticate(Request $request): Passport
    {
        $userId = $request->headers->get('X-Auth-Request-User', '');
        $username = $request->headers->get('X-Auth-Request-Preferred-Username', '');
        $email = $request->headers->get('X-Auth-Request-Email', '');
        $rolesHeader = $request->headers->get('X-Auth-Request-Groups', '');

        if ($userId === '') {
            throw new AuthenticationException('Missing X-Auth-Request-User header');
        }

        $roles = $this->parseRoles($rolesHeader);

        $identity = new ForwardedIdentity($userId, $username, $email, $roles);

        return new SelfValidatingPassport(
            new UserBadge($userId, fn () => $identity),
        );
    }

    public function onAuthenticationSuccess(Request $request, TokenInterface $token, string $firewallName): ?Response
    {
        // Let the request continue to the controller.
        return null;
    }

    public function onAuthenticationFailure(Request $request, AuthenticationException $exception): ?Response
    {
        return new ProblemResponse(Response::HTTP_UNAUTHORIZED, $exception->getMessage(), $request);
    }

    /**
     * Parses the X-Auth-Request-Groups header which may arrive in different formats:
     * - oauth2-proxy keycloak-oidc realm roles: "role:ROLE_ADMIN,role:ROLE_USER"
     * - JSON array: '["ROLE_ADMIN","ROLE_USER"]'
     * - Comma-separated: "ROLE_ADMIN,ROLE_USER"
     */
    private function parseRoles(string $header): array
    {
        $header = trim($header);
        if ($header === '' || $header === '[]') {
            return [];
        }

        // Try JSON first
        $decoded = json_decode($header, true);
        if (is_array($decoded)) {
            return $this->filterRoles(array_map('trim', $decoded));
        }

        // Comma-separated
        return $this->filterRoles(array_map('trim', explode(',', $header)));
    }

    /**
     * Strips the "role:" prefix oauth2-proxy adds to Keycloak realm roles, then
     * keeps only application roles (ROLE_* prefix), discarding Keycloak system
     * roles such as offline_access, default-roles-nexus, uma_authorization.
     * ROLE_SERVICE is dropped too: it is reserved for delegation JWTs (/internal),
     * so not even a Keycloak role of that name can reach internal routes.
     */
    private function filterRoles(array $roles): array
    {
        $stripped = array_map(
            fn (string $r) => str_starts_with($r, 'role:') ? substr($r, 5) : $r,
            $roles,
        );

        return array_values(array_filter(
            $stripped,
            fn (string $r) => str_starts_with($r, 'ROLE_') && $r !== DelegationJwtAuthenticator::ROLE_SERVICE,
        ));
    }

    public function start(Request $request, ?AuthenticationException $authException = null): Response
    {
        return new ProblemResponse(Response::HTTP_UNAUTHORIZED, 'Authentication required', $request);
    }
}
