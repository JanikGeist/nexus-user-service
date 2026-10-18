<?php

namespace App\Security;

use App\Http\ProblemResponse;
use Lcobucci\JWT\Configuration;
use Lcobucci\JWT\Signer\Key\InMemory;
use Lcobucci\JWT\Signer\Hmac\Sha256;
use Lcobucci\JWT\Token\Plain;
use Lcobucci\JWT\Token\RegisteredClaims;
use Lcobucci\JWT\Validation\Constraint\IssuedBy;
use Lcobucci\JWT\Validation\Constraint\PermittedFor;
use Lcobucci\JWT\Validation\Constraint\SignedWith;
use Lcobucci\JWT\Validation\Constraint\LooseValidAt;
use Psr\Clock\ClockInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Security\Core\Authentication\Token\TokenInterface;
use Symfony\Component\Security\Core\Exception\AuthenticationException;
use Symfony\Component\Security\Http\Authenticator\AbstractAuthenticator;
use Symfony\Component\Security\Http\Authenticator\Passport\Badge\UserBadge;
use Symfony\Component\Security\Http\Authenticator\Passport\Passport;
use Symfony\Component\Security\Http\Authenticator\Passport\SelfValidatingPassport;

/**
 * Authenticates service-to-service calls using HMAC-signed delegation JWTs.
 * These arrive as Bearer tokens on direct Docker-network requests (not via Traefik).
 *
 * A token must be signed with INTERNAL_JWT_SECRET, issued by INTERNAL_JWT_ISSUER,
 * addressed to this service (`aud`), carry `iat` and `exp` at most 60 s apart, and
 * come from a caller in ALLOWED_CALLERS. It grants ROLE_SERVICE and nothing else:
 * a `roles` claim is ignored. ROLE_SERVICE is what security.yaml requires on
 * /internal; no other authenticator grants it.
 */
final class DelegationJwtAuthenticator extends AbstractAuthenticator
{
    public const ROLE_SERVICE = 'ROLE_SERVICE';

    /** Longest lifetime (`exp` - `iat`) a delegation token may have. */
    public const MAX_TTL_SECONDS = 60;

    private Configuration $config;

    /** @var string[] */
    private array $allowedCallers;

    public function __construct(
        private string $signingKey,
        private string $issuer,
        private int $leewaySeconds = 30,
        private ?ClockInterface $clock = null,
        string $allowedCallers = '',
        private string $audience = 'nexus-user',
    ) {
        $this->config = Configuration::forSymmetricSigner(
            new Sha256(),
            InMemory::plainText($this->signingKey),
        );
        $this->allowedCallers = array_values(array_filter(array_map('trim', explode(',', $allowedCallers))));

        // Fail closed: an empty allow-list used to let every caller in.
        if ($this->allowedCallers === []) {
            throw new \InvalidArgumentException('ALLOWED_CALLERS is empty: no service could call /internal');
        }
        if (trim($this->issuer) === '') {
            throw new \InvalidArgumentException('INTERNAL_JWT_ISSUER is not set');
        }
    }

    public function supports(Request $request): ?bool
    {
        $auth = $request->headers->get('Authorization', '');

        return str_starts_with($auth, 'Bearer ') && !$request->headers->has('X-Auth-Request-User');
    }

    public function authenticate(Request $request): Passport
    {
        $tokenString = trim(substr($request->headers->get('Authorization', ''), 7));

        try {
            /** @var Plain $token */
            $token = $this->config->parser()->parse($tokenString);
        } catch (\Throwable $e) {
            throw new AuthenticationException('Invalid delegation token: ' . $e->getMessage());
        }

        $constraints = [
            new SignedWith($this->config->signer(), $this->config->verificationKey()),
            new IssuedBy($this->issuer),
            new PermittedFor($this->audience),
            new LooseValidAt(
                $this->clock ?? new \App\Security\SystemClock(),
                new \DateInterval(sprintf('PT%dS', $this->leewaySeconds)),
            ),
        ];

        if (!$this->config->validator()->validate($token, ...$constraints)) {
            throw new AuthenticationException('Delegation token validation failed');
        }

        // The time constraints pass a token that has no `exp` or `iat`, and such a
        // token would never expire.
        $issuedAt = $token->claims()->get(RegisteredClaims::ISSUED_AT);
        $expiresAt = $token->claims()->get(RegisteredClaims::EXPIRATION_TIME);
        if (
            !$issuedAt instanceof \DateTimeImmutable
            || !$expiresAt instanceof \DateTimeImmutable
            || $expiresAt->getTimestamp() - $issuedAt->getTimestamp() > self::MAX_TTL_SECONDS
        ) {
            throw new AuthenticationException('Delegation token validation failed');
        }

        $caller = $token->claims()->get('caller', '');
        if (!in_array($caller, $this->allowedCallers, true)) {
            throw new AuthenticationException(sprintf('Caller "%s" is not allowed', $caller));
        }

        // The user the call is made on behalf of, or the calling service when there
        // is none (Symfony refuses an empty identifier). Roles and email are never
        // taken from the token.
        $subject = $token->claims()->get(RegisteredClaims::SUBJECT, '');
        $userId = is_string($subject) && $subject !== '' ? $subject : 'service:' . $caller;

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
