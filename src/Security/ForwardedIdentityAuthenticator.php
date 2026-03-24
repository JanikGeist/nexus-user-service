<?php

namespace App\Security;

use App\Repository\UserRepository;
use Symfony\Component\HttpFoundation\JsonResponse;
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
 * Authenticates requests using X-User-* headers injected by the Traefik JWT plugin.
 * These headers are guaranteed to be present on protected routes (Traefik strips
 * any externally-supplied X-User-* headers before injecting validated ones).
 *
 * Roles are loaded from the local DB when the user exists there, so that admin
 * role changes take effect immediately without requiring a re-login.
 * Falls back to JWT-injected roles for users not yet in the local DB.
 */
final class ForwardedIdentityAuthenticator extends AbstractAuthenticator implements AuthenticationEntryPointInterface
{
    public function __construct(private UserRepository $userRepository) {}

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

        $jwtRoles = $this->parseRoles($rolesHeader);

        // Use DB roles if the user exists locally — they are authoritative.
        // Falls back to JWT roles for users not yet provisioned via the admin API.
        $localUser = $this->userRepository->findByIdpId($idpId);
        $roles = $localUser !== null ? $localUser->getRoles() : $jwtRoles;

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

    /**
     * Parses the X-User-Roles header which may arrive in different formats:
     * - Go fmt.Sprint of a slice: "[ROLE_ADMIN ROLE_USER]"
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

        // Go fmt.Sprint format: "[ROLE_ADMIN ROLE_USER]"
        if (str_starts_with($header, '[') && str_ends_with($header, ']')) {
            $inner = substr($header, 1, -1);
            return $this->filterRoles(array_map('trim', preg_split('/[\s,]+/', $inner)));
        }

        // Comma-separated
        return $this->filterRoles(array_map('trim', explode(',', $header)));
    }

    /**
     * Keeps only application roles (ROLE_* prefix), discarding Keycloak system roles
     * such as offline_access, default-roles-nexus, uma_authorization.
     */
    private function filterRoles(array $roles): array
    {
        return array_values(array_filter($roles, fn (string $r) => str_starts_with($r, 'ROLE_')));
    }

    public function start(Request $request, ?AuthenticationException $authException = null): Response
    {
        return new JsonResponse(
            ['error' => 'unauthorized', 'message' => 'Authentication required'],
            Response::HTTP_UNAUTHORIZED,
        );
    }
}
