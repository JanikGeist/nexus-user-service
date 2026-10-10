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
 * Authenticates user requests by the Keycloak access token oauth2-proxy passes
 * along as X-Auth-Request-Access-Token (TKT-126), verified against the realm's
 * keys; the identity and roles come from its claims. The X-Auth-Request-* headers
 * alone are not trusted any more (a container on the network could send them):
 * a request with them but without a valid token is refused, and so is one whose
 * X-Auth-Request-User names someone else than the token.
 *
 * The Keycloak sub (UUID) is the canonical user ID.
 */
final class ForwardedIdentityAuthenticator extends AbstractAuthenticator implements AuthenticationEntryPointInterface
{
    public const ACCESS_TOKEN_HEADER = 'X-Auth-Request-Access-Token';

    public function __construct(private readonly AccessTokenVerifier $verifier) {}

    public function supports(Request $request): ?bool
    {
        // Identity headers without a token are claimed here too, so they get a 401.
        return $request->headers->has(self::ACCESS_TOKEN_HEADER)
            || $request->headers->has('X-Auth-Request-User');
    }

    public function authenticate(Request $request): Passport
    {
        $token = (string) $request->headers->get(self::ACCESS_TOKEN_HEADER, '');
        if ($token === '') {
            throw new AuthenticationException('Missing access token');
        }

        $claims = $this->verifier->verify($token);
        $userId = $claims['sub'];

        $claimedUser = $request->headers->get('X-Auth-Request-User');
        if ($claimedUser !== null && $claimedUser !== $userId) {
            throw new AuthenticationException("Identity headers don't match the token");
        }

        $realmRoles = $claims['realm_access']['roles'] ?? [];
        $identity = new ForwardedIdentity(
            $userId,
            is_string($claims['preferred_username'] ?? null) ? $claims['preferred_username'] : '',
            is_string($claims['email'] ?? null) ? $claims['email'] : '',
            $this->filterRoles(is_array($realmRoles) ? array_filter($realmRoles, 'is_string') : []),
        );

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
     * Keeps only application roles (ROLE_* prefix) of the token's realm roles,
     * discarding Keycloak system
     * roles such as offline_access, default-roles-nexus, uma_authorization.
     * ROLE_SERVICE is dropped too: it is reserved for delegation JWTs (/internal),
     * so not even a Keycloak role of that name can reach internal routes.
     */
    private function filterRoles(array $roles): array
    {
        return array_values(array_filter(
            $roles,
            fn (string $r) => str_starts_with($r, 'ROLE_') && $r !== DelegationJwtAuthenticator::ROLE_SERVICE,
        ));
    }

    public function start(Request $request, ?AuthenticationException $authException = null): Response
    {
        return new ProblemResponse(Response::HTTP_UNAUTHORIZED, 'Authentication required', $request);
    }
}
