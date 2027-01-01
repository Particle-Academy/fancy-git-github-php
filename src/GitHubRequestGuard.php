<?php

declare(strict_types=1);

namespace FancyGit\GitHub;

use FancyGit\Error\GitErrorCode;
use FancyGit\Error\GitException;
use GuzzleHttp\Psr7\Uri;
use GuzzleHttp\Psr7\UriComparator;
use GuzzleHttp\Psr7\UriResolver;
use GuzzleHttp\Psr7\Utils;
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
            // Let the SDK preserve its rate-limit, OTP and validation types.
            // Only a response that actually contains the credential changes.
            $reason = $response->getReasonPhrase();
            if ($scrub($reason) !== $reason) {
                $response = $response->withStatus($status, $scrub($reason));
            }
            foreach ($response->getHeaders() as $name => $values) {
                $clean = array_map($scrub, $values);
                if ($clean !== $values) {
                    $response = $response->withHeader($name, $clean);
                }
            }
            $body = (string) $response->getBody();
            $content = json_decode($body);
            if (json_last_error() === JSON_ERROR_NONE) {
                $changed = false;
                $content = self::scrubJson($content, $scrub, $changed);
                $clean = $changed ? json_encode($content, JSON_THROW_ON_ERROR) : $body;
            } else {
                $clean = $scrub($body);
            }
            if ($clean !== $body) {
                $response = $response->withBody(Utils::streamFor($clean));
            }
        }

        return new HttpFulfilledPromise($response);
    }

    private static function scrubJson(mixed $value, \Closure $scrub, bool &$changed): mixed
    {
        if (is_string($value)) {
            $clean = $scrub($value);
            $changed = $changed || $clean !== $value;

            return $clean;
        }
        if (is_array($value)) {
            foreach ($value as $key => $item) {
                $value[$key] = self::scrubJson($item, $scrub, $changed);
            }

            return $value;
        }
        if ($value instanceof \stdClass) {
            $clean = new \stdClass;
            foreach ($value as $key => $item) {
                $name = $scrub((string) $key);
                $changed = $changed || $name !== $key;
                $clean->{$name} = self::scrubJson($item, $scrub, $changed);
            }

            return $clean;
        }

        return $value;
    }
}
