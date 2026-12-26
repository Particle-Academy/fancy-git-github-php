<?php

declare(strict_types=1);

namespace FancyGit\GitHub;

use FancyGit\Error\GitErrorCode;
use FancyGit\Error\GitException;
use GuzzleHttp\Psr7\Uri;
use GuzzleHttp\Psr7\UriResolver;
use Http\Client\Common\Plugin;
use Http\Client\Promise\HttpFulfilledPromise;
use Http\Promise\Promise;
use Psr\Http\Client\ClientExceptionInterface;
use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\UriInterface;

/**
 * The adapter's own rules for every request knplabs sends, as one HTTP plugin
 * sitting innermost in knplabs' stack (so it sees GitHub's raw responses before
 * knplabs' own exception thrower does). The same rules, in the same words, as
 * `GitHubClient.request` in the TypeScript twin:
 *
 * - **Only https is sent.** A request to any other scheme is refused before it
 *   leaves, because it carries the token. This is the only check that reaches a
 *   base URL set inside a `Github\Client` the app built itself.
 * - **Errors carry the fancy-git code.** Every HTTP failure becomes a
 *   `GitException`: 401/403 `auth`, 404 `not_found`, 400/422
 *   `invalid_argument`, 405 `unsupported`, 409 `conflict`, any rate limit
 *   `rate_limited`, otherwise `unknown`; the HTTP status is its code.
 * - **A rate limit** (429, or 403 with no quota left, a Retry-After or a
 *   secondary-limit message) is waited out ONCE when the wait is at most
 *   {@see self::MAX_RETRY_AFTER} seconds, otherwise thrown.
 * - **A 5xx or a network failure is retried** up to {@see self::RETRIES} times
 *   with backoff, for idempotent methods only. A POST is never replayed: a
 *   gateway error can arrive after GitHub already created the thing.
 * - **A redirect is followed only for a GET to the same origin.** Any other
 *   is a `GitException`, because knplabs re-adds the token to a redirected
 *   request whatever host it names.
 * - **A `Link` header over {@see self::MAX_LINK_HEADER_LENGTH} is refused**,
 *   not ignored: ignoring it would end a walk early with a list that reads as
 *   complete.
 */
final class GitHubTransport implements Plugin
{
    public const RETRIES = 3;

    /** Longest rate-limit wait, in seconds, that is waited out rather than thrown. */
    public const MAX_RETRY_AFTER = 60;

    /** Longest pagination `Link` header parsed. GitHub's are a few hundred bytes. */
    public const MAX_LINK_HEADER_LENGTH = 8 * 1024;

    private const IDEMPOTENT = ['GET', 'HEAD', 'PUT', 'PATCH', 'DELETE'];

    private const RETRYABLE_STATUS = [500, 502, 503, 504];

    private const REDIRECT_STATUS = [301, 302, 303, 307, 308];

    /** @var \Closure(int): void */
    private readonly \Closure $sleep;

    /** @param  (callable(int): void)|null  $sleep  milliseconds; injectable for tests */
    public function __construct(?callable $sleep = null)
    {
        $this->sleep = $sleep !== null ? $sleep(...) : static function (int $ms): void {
            usleep($ms * 1000);
        };
    }

    public function handleRequest(RequestInterface $request, callable $next, callable $first): Promise
    {
        $method = strtoupper($request->getMethod());
        $url = (string) $request->getUri();
        self::refusePlainHttp($request);
        self::refuseDotSegments($request);
        $secret = self::credential($request);
        $idempotent = in_array($method, self::IDEMPOTENT, true);
        $serverRetries = 0;
        $rateLimitRetried = false;

        while (true) {
            if ($request->getBody()->isSeekable()) {
                $request->getBody()->rewind();
            }
            try {
                $response = $next($request)->wait();
            } catch (ClientExceptionInterface $e) {
                if ($idempotent && $serverRetries < self::RETRIES) {
                    ($this->sleep)(self::backoff($serverRetries++));

                    continue;
                }

                $reason = self::scrub($e->getMessage(), $secret);
                unset($e);

                throw new GitException(GitErrorCode::Unknown, "GitHub API 0 {$method} {$url}: network error: {$reason}");
            }

            $status = $response->getStatusCode();
            if ($status >= 300 && $status < 400 && $status !== 304) {
                self::refuseRedirect($method, $url, $request, $response);
            }
            if ($status < 400) {
                self::refuseOversizedLink($response);

                return new HttpFulfilledPromise($response);
            }

            $payload = json_decode((string) $response->getBody(), true);
            $message = is_array($payload) && is_string($payload['message'] ?? null) ? $payload['message'] : null;

            $wait = self::rateLimitWait($response, $message);
            if ($wait !== false) {
                if (! $rateLimitRetried && $wait !== null && $wait <= self::MAX_RETRY_AFTER) {
                    $rateLimitRetried = true;
                    ($this->sleep)(self::clampSeconds($wait) * 1000);

                    continue;
                }

                throw self::error($method, $url, $response, $message, true, $wait, $secret);
            }

            if ($idempotent && in_array($status, self::RETRYABLE_STATUS, true) && $serverRetries < self::RETRIES) {
                $hinted = self::intHeader($response, 'Retry-After');
                ($this->sleep)($hinted !== null ? self::clampSeconds($hinted) * 1000 : self::backoff($serverRetries));
                $serverRetries++;

                continue;
            }

            throw self::error($method, $url, $response, $message, false, null, $secret);
        }
    }

    /** The fancy-git contract code for a GitHub HTTP status, the same table every adapter uses. */
    public static function errorCode(int $status, bool $rateLimited = false): GitErrorCode
    {
        return match (true) {
            $rateLimited || $status === 429 => GitErrorCode::RateLimited,
            $status === 401, $status === 403 => GitErrorCode::Auth,
            $status === 404 => GitErrorCode::NotFound,
            $status === 405 => GitErrorCode::Unsupported,
            $status === 409 => GitErrorCode::Conflict,
            $status === 400, $status === 422 => GitErrorCode::InvalidArgument,
            default => GitErrorCode::Unknown,
        };
    }

    /**
     * The `rel="next"` target of a `Link` header, or null. Linear: strpos /
     * substr only. The header comes from whatever server the base URL points at.
     */
    public static function nextLink(string $header): ?string
    {
        if ($header === '') {
            return null;
        }
        if (strlen($header) > self::MAX_LINK_HEADER_LENGTH) {
            throw self::oversizedLink();
        }

        foreach (explode(',', $header) as $part) {
            $open = strpos($part, '<');
            if ($open === false) {
                continue;
            }
            $close = strpos($part, '>', $open + 1);
            if ($close === false || $close <= $open + 1) {
                continue;
            }
            $target = substr($part, $open + 1, $close - $open - 1);
            foreach (explode(';', substr($part, $close + 1)) as $param) {
                $eq = strpos($param, '=');
                if ($eq === false || strtolower(trim(substr($param, 0, $eq))) !== 'rel') {
                    continue;
                }
                $value = trim(substr($param, $eq + 1));
                // `rel=` with nothing after it leaves an empty value, and strpos()
                // throws a ValueError on an offset past the end of the string.
                $end = strlen($value) > 1 ? strpos($value, '"', 1) : false;
                if (! str_starts_with($value, '"') || $end === false || $end <= 1) {
                    break;
                }
                if (in_array('next', preg_split('/\s+/', substr($value, 1, $end - 1)) ?: [], true)) {
                    return $target;
                }
                break;
            }
        }

        return null;
    }

    /**
     * Let knplabs' RedirectPlugin follow a redirect only when it is a GET to
     * the SAME origin (scheme, host and port). knplabs re-runs a redirected
     * request through its whole plugin stack, so its Authentication plugin
     * puts the token back on whatever the Location names: stripping the
     * header is not possible from here, so anything else is refused. A write
     * is never redirected, because the body would be replayed.
     */
    private static function refuseRedirect(string $method, string $url, RequestInterface $request, ResponseInterface $response): void
    {
        $status = $response->getStatusCode();
        $location = $response->getHeaderLine('Location');
        $sameOrigin = false;
        if ($location !== '' && preg_match('/[\x00-\x20\x7F\\\\]/', $location) !== 1) {
            try {
                $target = UriResolver::resolve($request->getUri(), new Uri($location));
                $sameOrigin = self::origin($target) === self::origin($request->getUri());
            } catch (\InvalidArgumentException) {
                $sameOrigin = false;
            }
        }

        if ($method !== 'GET' || ! in_array($status, self::REDIRECT_STATUS, true) || ! $sameOrigin) {
            throw new GitException(GitErrorCode::Unknown, "GitHub API {$status} {$method} {$url}: a redirect this adapter does not follow. Only a GET to the same origin is followed, so the token stays with the base URL.", $status);
        }
    }

    private static function origin(UriInterface $uri): string
    {
        $scheme = strtolower($uri->getScheme());
        $port = $uri->getPort() ?? match ($scheme) {
            'https' => 443,
            'http' => 80,
            default => 0,
        };

        return $scheme.'://'.strtolower($uri->getHost()).':'.$port;
    }

    /** Refuse any scheme but https. The URL is not echoed: it may carry a password. */
    private static function refusePlainHttp(RequestInterface $request): void
    {
        if (strtolower($request->getUri()->getScheme()) !== 'https') {
            throw new GitException(GitErrorCode::InvalidArgument, 'The GitHub client must use an https base URL. Over plain http the access token is readable by anything on the network path. Nothing was sent.');
        }
    }

    /**
     * Refuse a path with a `.` or `..` segment, checked on the DECODED path so
     * `%2e%2e` and `..%2F..` are caught too. Such a segment moves the request
     * to another endpoint with the same credential, and `rawurlencode('..')`
     * is still `..`. The same rule as the GitLab adapter's `isApiPath`.
     */
    private static function refuseDotSegments(RequestInterface $request): void
    {
        foreach (explode('/', rawurldecode($request->getUri()->getPath())) as $segment) {
            if ($segment === '.' || $segment === '..') {
                throw new GitException(GitErrorCode::InvalidArgument, 'Refusing a GitHub API path with a "." or ".." segment: it would change which endpoint the request reaches. Nothing was sent.');
            }
        }
    }

    private static function refuseOversizedLink(ResponseInterface $response): void
    {
        if (strlen($response->getHeaderLine('Link')) > self::MAX_LINK_HEADER_LENGTH) {
            throw self::oversizedLink();
        }
    }

    private static function oversizedLink(): GitException
    {
        return new GitException(GitErrorCode::Unknown, 'GitHub sent a pagination Link header longer than '.self::MAX_LINK_HEADER_LENGTH.' characters. It was not parsed, and the page was not returned, because the list may be incomplete.');
    }

    /**
     * The credential the request carries, from its `Authorization` header (the
     * part after the scheme), so it can be scrubbed from anything the server
     * echoes back. Null when there is none, or it is too short to scrub
     * without mangling unrelated text.
     */
    private static function credential(RequestInterface $request): ?string
    {
        $header = trim($request->getHeaderLine('Authorization'));
        $space = strpos($header, ' ');
        $secret = $space === false ? $header : trim(substr($header, $space + 1));

        return strlen($secret) >= 8 ? $secret : null;
    }

    /** Remove this exact credential from text, whatever its shape. A server can echo it back. */
    private static function scrub(string $text, ?string $secret): string
    {
        return $secret === null ? $text : str_replace($secret, '[REDACTED]', $text);
    }

    private static function error(string $method, string $url, ResponseInterface $response, ?string $message, bool $rateLimited, ?int $retryAfter, #[\SensitiveParameter] ?string $secret = null): GitException
    {
        $status = $response->getStatusCode();
        $what = $message ?? "HTTP {$status}";
        $requestId = $response->getHeaderLine('X-GitHub-Request-Id');
        $text = "GitHub API {$status} {$method} {$url}: {$what}".($requestId !== '' ? " (request {$requestId})" : '');
        if ($rateLimited && $retryAfter !== null) {
            $text .= ". Retry after {$retryAfter} seconds.";
        }

        return new GitException(self::errorCode($status, $rateLimited), self::scrub($text, $secret), $status);
    }

    /**
     * False when the response is not a rate limit; otherwise the seconds to
     * wait, or null when GitHub gave nothing to compute one from.
     */
    private static function rateLimitWait(ResponseInterface $response, ?string $message): int|false|null
    {
        $status = $response->getStatusCode();
        $retryAfter = self::intHeader($response, 'Retry-After');
        $exhausted = self::intHeader($response, 'X-RateLimit-Remaining') === 0;
        $secondary = preg_match('/secondary rate limit/i', $message ?? '') === 1;
        if (! ($status === 429 || ($status === 403 && ($exhausted || $retryAfter !== null || $secondary)))) {
            return false;
        }
        if ($retryAfter !== null) {
            return $retryAfter;
        }
        $reset = self::intHeader($response, 'X-RateLimit-Reset');
        if ($exhausted && $reset !== null) {
            return max(0, $reset - time());
        }

        return null;
    }

    private static function intHeader(ResponseInterface $response, string $name): ?int
    {
        $value = trim($response->getHeaderLine($name));

        return $value !== '' && is_numeric($value) ? (int) $value : null;
    }

    /**
     * A server-supplied wait, held to 0..MAX_RETRY_AFTER seconds. A negative
     * one made usleep() throw a ValueError, and a huge one overflowed to a
     * float that the int-typed sleep refused, or stalled a 5xx retry for hours.
     */
    private static function clampSeconds(int $seconds): int
    {
        return max(0, min($seconds, self::MAX_RETRY_AFTER));
    }

    private static function backoff(int $attempt): int
    {
        return 500 * 2 ** $attempt;
    }
}
