<?php

declare(strict_types=1);

use FancyGit\Error\GitErrorCode;
use FancyGit\Error\GitException;
use FancyGit\GitHub\GitHubProvider;
use FancyGit\GitHub\Tests\Support\FakeGitHub;
use Github\Client;
use Github\HttpClient\Builder;

/*
| The rules every fancy-git adapter shares, in PHP, Node and Python: the token
| only ever goes out over https, and a page size is always one the host takes.
*/

const RULE_REF = ['provider' => 'github', 'owner' => 'acme', 'name' => 'app'];
const RULE_REPO = ['id' => 42, 'html_url' => 'https://github.com/acme/app', 'default_branch' => 'main', 'private' => false, 'description' => null];

function ruleCaught(callable $call): GitException
{
    try {
        $call();
    } catch (GitException $e) {
        return $e;
    }
    throw new RuntimeException('Expected a GitException, and none was thrown.');
}

dataset('refused base urls', [
    'plain http' => ['http://ghe.example.com', 'must use https'],
    'plain http to github.com' => ['http://api.github.com', 'must use https'],
    'upper-case HTTP' => ['HTTP://ghe.example.com', 'must use https'],
    'another scheme' => ['ftp://ghe.example.com', 'must use https'],
    'http with credentials' => ['http://hunter:hunter2@ghe.example.com', 'must use https'],
    'credentials' => ['https://hunter:hunter2@ghe.example.com', 'must not contain credentials'],
    'a user' => ['https://hunter2@ghe.example.com/api/v3', 'must not contain credentials'],
    'empty' => ['', 'is empty'],
    'relative' => ['ghe.example.com/api/v3', 'absolute https URL'],
    'scheme-relative' => ['//ghe.example.com', 'absolute https URL'],
    'no host' => ['https:///api/v3', 'valid host name'],
    'a space' => ['https://ghe.example.com /api/v3', 'whitespace'],
    'a leading space' => [' https://ghe.example.com', 'whitespace'],
    'a trailing newline' => ["https://ghe.example.com\n", 'whitespace'],
    'a control character' => ["https://ghe.example.com/\x00", 'control characters'],
    'a backslash' => ['https://ghe.example.com\\@evil.example', 'backslash'],
    'a query' => ['https://ghe.example.com?x=1', 'query string'],
    'a fragment' => ['https://ghe.example.com#x', 'fragment'],
    'a dot segment' => ['https://ghe.example.com/../x', 'plain segments'],
    'a bad port' => ['https://ghe.example.com:99999', 'port'],
]);

test('the constructor and withToken refuse a base url the token must not go to', function (string $url, string $why) {
    foreach ([
        fn () => new GitHubProvider(new Client, $url),
        fn () => GitHubProvider::withToken('fake-token-0001', $url),
    ] as $construct) {
        $e = ruleCaught($construct);

        expect($e->errorCode)->toBe(GitErrorCode::InvalidArgument)
            ->and($e->getMessage())->toContain($why)
            ->and($e->getMessage())->not->toContain('hunter')
            ->and($e->getMessage())->not->toContain('example.com ')
            ->and($e->getPrevious())->toBeNull();
    }
})->with('refused base urls');

test('an injected client that would send plain http is refused before anything is sent', function () {
    $github = new FakeGitHub([FakeGitHub::json(RULE_REPO)]);
    // The app gave the provider an https URL and its own client a plain http one.
    $client = new Client(new Builder($github), null, 'http://ghe.example.com');
    $client->authenticate('fake-token-0001', null, Client::AUTH_ACCESS_TOKEN);

    $e = ruleCaught(fn () => (new GitHubProvider($client, 'https://ghe.example.com'))->repository(RULE_REF));

    expect($e->errorCode)->toBe(GitErrorCode::InvalidArgument)
        ->and($e->getMessage())->toContain('https')
        ->and($github->count())->toBe(0);
});

test('the enterprise forms still reach the enterprise api', function (string $url, string $sent) {
    $github = new FakeGitHub([FakeGitHub::json(RULE_REPO)]);

    $github->provider($url)->repository(RULE_REF);

    expect((string) $github->requests[0]->getUri())->toBe($sent);
})->with([
    'bare host' => ['https://ghe.example.com', 'https://ghe.example.com/api/v3/repos/acme/app'],
    'trailing slash' => ['https://ghe.example.com/', 'https://ghe.example.com/api/v3/repos/acme/app'],
    'api path' => ['https://ghe.example.com/api/v3', 'https://ghe.example.com/api/v3/repos/acme/app'],
    'api path, trailing slashes' => ['https://ghe.example.com/api/v3//', 'https://ghe.example.com/api/v3/repos/acme/app'],
    'a port' => ['https://ghe.example.com:8443/api/v3', 'https://ghe.example.com:8443/api/v3/repos/acme/app'],
]);

test('a base url is reduced to one canonical form', function () {
    expect(GitHubProvider::normalizeBaseUrl('HTTPS://API.GitHub.com///'))->toBe('https://api.github.com')
        ->and(GitHubProvider::normalizeBaseUrl('https://GHE.example.com/api/v3/'))->toBe('https://ghe.example.com/api/v3')
        ->and(GitHubProvider::normalizeBaseUrl('https://[::1]:8443'))->toBe('https://[::1]:8443');

    // So a remote still matches however the host was typed.
    $ref = (new GitHubProvider(new Client, 'https://GHE.example.com/'))->identify(['fetchUrl' => 'git@ghe.example.com:acme/app.git']);
    expect($ref)->toBe(['provider' => 'github', 'owner' => 'acme', 'name' => 'app', 'baseUrl' => 'https://ghe.example.com']);
});

test('a limit is held to what GitHub accepts', function (mixed $limit, string $perPage) {
    foreach (['listReviews', 'listIssues'] as $list) {
        $github = new FakeGitHub([FakeGitHub::json([])]);

        $github->provider()->{$list}(RULE_REF, ['limit' => $limit]);

        parse_str($github->requests[0]->getUri()->getQuery(), $query);
        expect($query['per_page'])->toBe($perPage);
    }
})->with([
    'above the most' => [500, '100'],
    'zero' => [0, '1'],
    'negative' => [-5, '1'],
    'infinite' => [INF, '100'],
    'not a number' => [NAN, '30'],
    'text' => ['abc', '30'],
    'text after a number' => ['7&state=closed', '30'],
    'a boolean' => [true, '30'],
    'an array' => [[5], '30'],
]);

test('a limit within the range is sent as it is', function (mixed $limit, string $perPage) {
    $github = new FakeGitHub([FakeGitHub::json([])]);

    $github->provider()->listReviews(RULE_REF, ['limit' => $limit]);

    parse_str($github->requests[0]->getUri()->getQuery(), $query);
    expect($query['per_page'])->toBe($perPage);
})->with([[null, '30'], [1, '1'], [100, '100'], ['20', '20'], [7.9, '7']]);
