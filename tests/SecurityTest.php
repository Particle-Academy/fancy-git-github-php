<?php

declare(strict_types=1);

use FancyGit\Error\GitErrorCode;
use FancyGit\Error\GitException;
use FancyGit\GitHub\GitHubTransport;
use FancyGit\GitHub\Tests\Support\FakeGitHub;

/*
| What a hostile server, remote or caller gets out of the adapter. The cases
| are the ones the Python twin (fancy-git-github-py, tests/test_hostile.py)
| already holds; each was found missing here while porting.
*/

const SEC_REF = ['provider' => 'github', 'owner' => 'acme', 'name' => 'app'];

function secRepo(): array
{
    return ['id' => 42, 'html_url' => 'https://github.com/acme/app', 'default_branch' => 'main', 'private' => false, 'description' => null];
}

function secCaught(callable $call): GitException
{
    try {
        $call();
    } catch (GitException $e) {
        return $e;
    }
    throw new RuntimeException('Expected a GitException, and none was thrown.');
}

// ---- the Link header and Retry-After parsers are total

test('a Link header that ends at rel= is parsed without an error', function (string $header) {
    expect(GitHubTransport::nextLink($header))->toBeNull();
})->with([
    'rel= and nothing' => ['<https://api.github.com/x?page=2>; rel='],
    'rel= then spaces' => ['<https://api.github.com/x?page=2>; rel=   '],
    'a lone quote' => ['<https://api.github.com/x?page=2>; rel="'],
    'many opens' => [str_repeat('<', 8000)],
    'many commas' => [str_repeat(',', 8192)],
]);

test('a list page whose Link header ends at rel= is returned, not a crash', function () {
    $github = new FakeGitHub([FakeGitHub::json([], 200, ['Link' => '<https://api.github.com/x?page=2>; rel='])]);

    expect($github->provider()->listReviews(SEC_REF))->toBe(['items' => []]);
});

test('a negative Retry-After on a rate limit waits nothing', function () {
    $github = new FakeGitHub([FakeGitHub::json(['message' => 'slow'], 429, ['Retry-After' => '-5']), FakeGitHub::json(secRepo())]);

    $github->provider()->repository(SEC_REF);

    expect($github->slept)->toBe([0]);
});

test('a Retry-After on a 5xx is clamped to between zero and the longest wait', function (string $after, int $ms) {
    $github = new FakeGitHub([FakeGitHub::json(['message' => 'down'], 503, ['Retry-After' => $after]), FakeGitHub::json(secRepo())]);

    $github->provider()->repository(SEC_REF);

    expect($github->slept)->toBe([$ms]);
})->with([
    'negative' => ['-1', 0],
    'an hour' => ['3600', GitHubTransport::MAX_RETRY_AFTER * 1000],
    'past PHP_INT_MAX' => ['99999999999999999999', GitHubTransport::MAX_RETRY_AFTER * 1000],
    'in range' => ['2', 2000],
]);
