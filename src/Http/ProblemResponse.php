<?php

declare(strict_types=1);

namespace App\Http;

use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * An RFC 9457 Problem Details response (`application/problem+json`), the error
 * shape every NexusOfConstructs service answers with (same fields as
 * @janikgeist/nexus-http on the NestJS side). Build error responses only
 * through this class; controllers throw HTTP exceptions instead.
 */
final class ProblemResponse extends JsonResponse
{
    public const CONTENT_TYPE = 'application/problem+json';

    /**
     * @param array<string, mixed> $extensions extension members, e.g. ['errors' => [...]]
     */
    public function __construct(
        int $status,
        string $detail,
        ?Request $request = null,
        string $type = 'about:blank',
        ?string $title = null,
        array $extensions = [],
    ) {
        $problem = array_merge($extensions, [
            'type' => $type,
            'title' => $title ?? self::statusTitle($status),
            'status' => $status,
            'detail' => $detail !== '' ? $detail : self::statusTitle($status),
        ]);
        if ($request !== null) {
            $problem['instance'] = self::instance($request);
        }

        parent::__construct($problem, $status, ['Content-Type' => self::CONTENT_TYPE]);
        // `instance` is a path; keep it readable ("/api/user/me", not "\/api\/user\/me").
        $this->setEncodingOptions($this->encodingOptions | JSON_UNESCAPED_SLASHES);
    }

    public static function statusTitle(int $status): string
    {
        return Response::$statusTexts[$status] ?? 'Error';
    }

    /**
     * The path the client called: Traefik's strip-prefix middleware records the
     * removed `/api/user` in X-Forwarded-Prefix.
     */
    private static function instance(Request $request): string
    {
        return ($request->headers->get('X-Forwarded-Prefix') ?? '') . $request->getPathInfo();
    }
}
