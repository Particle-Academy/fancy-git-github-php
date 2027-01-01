<?php

declare(strict_types=1);

namespace FancyGit\GitHub;

use FancyGit\Error\GitErrorCode;
use FancyGit\Error\GitException;
use GuzzleHttp\Psr7\Uri;
use GuzzleHttp\Psr7\UriComparator;
use GuzzleHttp\Psr7\UriResolver;
use Http\Client\Common\Plugin;
use Http\Client\Promise\HttpFulfilledPromise;
use Http\Promise\Promise;
use Psr\Http\Client\ClientExceptionInterface;
use Psr\Http\Message\RequestInterface;

/** @internal Request boundaries around the existing SDK, without replacing it. */
final class GitHubRequestGuard implements Plugin
{
    // A fresh guard is installed for each provider operation. The SDK restarts
    // its plugin chain on a redirect, with a new callback on each restart.
    private int $redirects = 0;

    public function handleRequest(RequestInterface $request, callable $next, callable $first): Promise
    {
        if (strtolower($request->getUri()->getScheme()) !== 'https') {
            throw new GitException(GitErrorCode::InvalidArgument, 'The GitHub client must use HTTPS. Nothing was sent.');
        }
        foreach (explode('/', rawurldecode($request->getUri()->getPath())) as $segment) {
            if ($segment === '.' || $segment === '..') {
                throw new GitException(GitErrorCode::InvalidArgument, 'The GitHub API path cannot contain dot segments. Nothing was sent.');
            }
        }
        $authorization = trim($request->getHeaderLine('Authorization'));
        $space = strpos($authorization, ' ');
        $secret = $space === false ? $authorization : trim(substr($authorization, $space + 1));
        $scrub = static fn (string $text): string => $secret === '' ? $text : str_replace($secret, '[REDACTED]', $text);
        try {
            $response = $next($request)->wait();
        } catch (ClientExceptionInterface $error) {
            $reason = $scrub($error->getMessage());
            unset($error);
            throw new GitException(GitErrorCode::Unknown, 'GitHub request '.$request->getMethod().' '.$request->getUri()->getPath().' could not be completed: '.$reason);
        }
        $status = $response->getStatusCode();
        if ($status >= 300 && $status < 400 && $status !== 304) {
            $location = $response->getHeaderLine('Location');
            $safe = false;
            if ($location !== '' && preg_match('/[\x00-\x20\x7F\\\\]/', $location) !== 1) {
                try {
                    $safe = ! UriComparator::isCrossOrigin($request->getUri(), UriResolver::resolve($request->getUri(), new Uri($location)));
                } catch (\InvalidArgumentException) {
                    $safe = false;
                }
            }
            if (! $safe) {
                throw new GitException(GitErrorCode::Unknown, 'The GitHub API answered with a redirect to another address. It was not followed. Check the base URL.', $status);
            }
            if ($this->redirects >= 5) {
                throw new GitException(GitErrorCode::Unknown, 'The GitHub API answered with too many redirects. They were not followed beyond five hops. Check the base URL.', $status);
            }
            $this->redirects++;
        } else {
            $this->redirects = 0;
        }
        if ($status >= 400) {
            $content = json_decode((string) $response->getBody(), true);
            $message = is_array($content) && is_string($content['message'] ?? null) ? $content['message'] : ($response->getReasonPhrase() ?: 'Request failed');
            $message = substr((string) preg_replace('/[\x00-\x1F\x7F]+/', ' ', $scrub($message)), 0, 500);
            $code = match ($status) {
                401, 403 => GitErrorCode::Auth,
                404 => GitErrorCode::NotFound,
                400, 422 => GitErrorCode::InvalidArgument,
                405 => GitErrorCode::Unsupported,
                409 => GitErrorCode::Conflict,
                429 => GitErrorCode::RateLimited,
                default => GitErrorCode::Unknown,
            };
            throw new GitException($code, 'GitHub answered '.$request->getMethod().' '.$request->getUri()->getPath().' with '.$status.': '.$message, $status);
        }

        return new HttpFulfilledPromise($response);
    }
}
