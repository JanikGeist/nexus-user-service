<?php

declare(strict_types=1);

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

/**
 * Authenticates calls from other services (TKT-125): a Keycloak access token in
 * `Authorization: Bearer`, on direct Docker-network requests (not via Traefik).
 *
 * The token must pass AccessTokenVerifier with this service as its one audience
 * (`aud` = nexus-user) and name a caller in ALLOWED_CALLERS as `azp`. It grants
 * ROLE_SERVICE and nothing else: roles in the token are ignored. ROLE_SERVICE is
 * what security.yaml requires on /internal; no other authenticator grants it.
 * Same rules as ServiceTokenGuard in @janikgeist/nexus-authz.
 */
final class ServiceTokenAuthenticator extends AbstractAuthenticator
{
    public const ROLE_SERVICE = 'ROLE_SERVICE';

    /** @var string[] */
    private array $allowedCallers;

    public function __construct(
        private readonly AccessTokenVerifier $verifier,
        string $allowedCallers = '',
        private readonly string $serviceName = 'nexus-user',
    ) {
        $this->allowedCallers = array_values(array_filter(array_map('trim', explode(',', $allowedCallers))));

        // Fail closed: an empty allow-list used to let every caller in.
        if ($this->allowedCallers === []) {
            throw new \InvalidArgumentException('ALLOWED_CALLERS is empty: no service could call /internal');
        }
    }

    public function supports(Request $request): ?bool
    {
        // A browser request carries the oauth2-proxy token; ForwardedIdentityAuthenticator handles it.
        return str_starts_with($request->headers->get('Authorization', ''), 'Bearer ')
            && !$request->headers->has(ForwardedIdentityAuthenticator::ACCESS_TOKEN_HEADER);
    }

    public function authenticate(Request $request): Passport
    {
        $claims = $this->verifier->verify(
            trim(substr($request->headers->get('Authorization', ''), 7)),
            $this->serviceName,
        );

        // One audience per token: a token for several services could be replayed
        // by any of them to the others.
        if (is_array($claims['aud']) && count($claims['aud']) !== 1) {
            throw new AuthenticationException('Service token has several audiences');
        }

        $caller = $claims['azp'] ?? '';
        if (!is_string($caller) || !in_array($caller, $this->allowedCallers, true)) {
            throw new AuthenticationException(sprintf('Caller "%s" is not allowed', is_string($caller) ? $caller : ''));
        }

        // The caller's own token (client credentials) names no user; a token it
        // exchanged for a user does. Roles and email are never taken from it.
        $userId = ($claims['client_id'] ?? null) === $caller ? 'service:' . $caller : (string) $claims['sub'];
        $identity = new ForwardedIdentity($userId, $userId, '', [self::ROLE_SERVICE]);

        return new SelfValidatingPassport(
            new UserBadge($userId, fn () => $identity),
        );
    }

    public function onAuthenticationSuccess(Request $request, TokenInterface $token, string $firewallName): ?Response
    {
        return null;
    }

    public function onAuthenticationFailure(Request $request, AuthenticationException $exception): ?Response
    {
        return new ProblemResponse(Response::HTTP_UNAUTHORIZED, $exception->getMessage(), $request);
    }
}
