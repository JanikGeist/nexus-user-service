<?php

namespace App\Security;

use App\Http\ProblemResponse;
use Lcobucci\JWT\Configuration;
use Lcobucci\JWT\Signer\Key\InMemory;
use Lcobucci\JWT\Signer\Hmac\Sha256;
use Lcobucci\JWT\Token\Plain;
use Lcobucci\JWT\Validation\Constraint\LooseValidAt;
use Lcobucci\JWT\Validation\Constraint\SignedWith;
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
 * Every identity it creates carries ROLE_SERVICE, which security.yaml requires on
 * /internal; no other authenticator grants it.
 */
final class DelegationJwtAuthenticator extends AbstractAuthenticator
{
    public const ROLE_SERVICE = 'ROLE_SERVICE';

    private Configuration $config;

    /** @var string[] */
    private array $allowedCallers;

    public function __construct(
        private string $signingKey,
        private string $issuer,
        private int $leewaySeconds = 30,
        private ?ClockInterface $clock = null,
        string $allowedCallers = '',
    ) {
        $this->config = Configuration::forSymmetricSigner(
            new Sha256(),
            InMemory::plainText($this->signingKey),
        );
        $this->allowedCallers = $allowedCallers !== ''
            ? array_map('trim', explode(',', $allowedCallers))
            : [];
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
            new LooseValidAt(
                $this->clock ?? new \App\Security\SystemClock(),
                new \DateInterval(sprintf('PT%dS', $this->leewaySeconds)),
            ),
        ];

        if (!$this->config->validator()->validate($token, ...$constraints)) {
            throw new AuthenticationException('Delegation token validation failed');
        }

        $caller = $token->claims()->get('caller', '');
        if ($this->allowedCallers !== [] && !in_array($caller, $this->allowedCallers, true)) {
            throw new AuthenticationException(sprintf('Caller "%s" is not allowed', $caller));
        }

        $userId = $token->claims()->get('sub', '');
        $email = $token->claims()->get('email', '');
        $roles = $token->claims()->get('roles', []);

        $roles = is_array($roles) ? $roles : [];
        $roles[] = self::ROLE_SERVICE;

        $identity = new ForwardedIdentity($userId, $userId, $email, array_values(array_unique($roles)));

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
