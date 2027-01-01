<?php

declare(strict_types=1);

use FancyGit\Error\GitErrorCode;
use FancyGit\Error\GitException;
use FancyGit\GitHub\GitHubProvider;
use FancyGit\GitHub\GitHubTransport;
use FancyGit\GitHub\Tests\Support\FakeGitHub;
use Github\Client;
use Github\HttpClient\Builder;
use GuzzleHttp\Psr7\Request;
use GuzzleHttp\Psr7\Response;
use Http\Client\Exception\NetworkException;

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

// ---- the token never appears in a message

/** A token of no recognisable shape, so fancy-git's generic redaction cannot stand in for the adapter's own scrub. */
const SEC_TOKEN = 'Zq7Lm2Vx9Pw4-opaque';

function secEveryText(Throwable $e): string
{
    $text = '';
    for ($t = $e; $t !== null; $t = $t->getPrevious()) {
        $text .= $t->getMessage()."\n".$t->getTraceAsString()."\n";
    }

    return $text;
}

test('an error body that echoes the token is scrubbed', function (int $status, array $headers, string $message) {
    $github = new FakeGitHub([FakeGitHub::json(['message' => $message], $status, $headers)]);

    $e = secCaught(fn () => $github->provider(token: SEC_TOKEN)->createIssue(SEC_REF, ['title' => 'T']));

    expect($e->getMessage())->not->toContain(SEC_TOKEN)
        ->and($e->getMessage())->toContain('[REDACTED]');
})->with([
    '401' => [401, [], 'bad credentials '.SEC_TOKEN],
    '422' => [422, [], 'Validation failed for '.SEC_TOKEN.SEC_TOKEN],
    'rate limit' => [429, ['Retry-After' => '600'], 'slow down '.SEC_TOKEN],
]);

test('a network failure that names the token is scrubbed', function () {
    $failure = new NetworkException('proxy refused '.SEC_TOKEN, new Request('POST', 'https://api.github.com/x'));
    $github = new FakeGitHub([$failure]);

    $e = secCaught(fn () => $github->provider(token: SEC_TOKEN)->createIssue(SEC_REF, ['title' => 'T']));

    expect($e->getPrevious())->toBeNull()
        ->and(secEveryText($e))->not->toContain(SEC_TOKEN);
});

test('a malformed token is refused by withToken without echoing it', function (string $token) {
    $e = secCaught(fn () => GitHubProvider::withToken($token)->repository(SEC_REF));

    expect($e->errorCode)->toBe(GitErrorCode::InvalidArgument)
        ->and(secEveryText($e))->not->toContain(trim($token));
})->with([
    'trailing newline' => [SEC_TOKEN."\n"],
    'header injection' => [SEC_TOKEN."\r\nX-Evil: 1"],
    'inner space' => ['Zq7Lm2Vx9 Pw4-opaque'],
    'a NUL' => ["Zq7Lm2Vx9\0Pw4-opaque"],
]);

// ---- the token never follows a redirect to another origin

test('a redirect to another origin is never followed', function (int $status, string $location) {
    $github = new FakeGitHub([new Response($status, ['Location' => $location]), FakeGitHub::json(secRepo())]);

    $e = secCaught(fn () => $github->provider()->repository(SEC_REF));

    expect($e->errorCode)->toBe(GitErrorCode::Unknown)
        ->and($github->count())->toBe(1);
})->with([301, 302, 303, 307, 308])->with([
    'another host' => ['https://evil.example/steal'],
    'a downgrade to http' => ['http://api.github.com/repos/acme/app'],
    'another port' => ['https://api.github.com:444/x'],
    'a lookalike host' => ['https://api.github.com.evil.example/x'],
    'scheme-relative' => ['//evil.example/x'],
]);

test('a renamed repository redirect on the same origin is followed, with the token', function () {
    $github = new FakeGitHub([new Response(301, ['Location' => '/repositories/42']), FakeGitHub::json(secRepo())]);

    expect($github->provider()->repository(SEC_REF)['id'])->toBe('42')
        ->and($github->count())->toBe(2)
        ->and((string) $github->requests[1]->getUri())->toBe('https://api.github.com/repositories/42')
        ->and($github->requests[1]->getHeaderLine('Authorization'))->toBe('token tkn');
});

test('a write is never redirected, even on the same origin', function (int $status) {
    $github = new FakeGitHub([new Response($status, ['Location' => '/x']), FakeGitHub::json(['id' => 1])]);

    secCaught(fn () => $github->provider()->createIssue(SEC_REF, ['title' => 'T']));

    expect($github->count())->toBe(1);
})->with([307, 308]);

// ---- owner, name and refs cannot move the request

test('an owner or name that is not one plain segment is refused before anything is sent', function (string $field, string $value) {
    $github = new FakeGitHub([FakeGitHub::json(secRepo())]);

    $e = secCaught(fn () => $github->provider()->repository([...SEC_REF, $field => $value]));

    expect($e->errorCode)->toBe(GitErrorCode::InvalidArgument)
        ->and($github->count())->toBe(0);
})->with([
    'owner .' => ['owner', '.'],
    'owner ..' => ['owner', '..'],
    'name .' => ['name', '.'],
    'name ..' => ['name', '..'],
    'empty owner' => ['owner', ''],
    'owner with a slash' => ['owner', 'acme/../x'],
    'name with a newline' => ['name', "app\n"],
]);

test('a dot-segment owner is refused by every operation', function () {
    $github = new FakeGitHub(array_fill(0, 20, FakeGitHub::json([])));
    $provider = $github->provider();
    $ref = [...SEC_REF, 'owner' => '..'];

    foreach ([
        fn () => $provider->listReviews($ref),
        fn () => $provider->getReview($ref, 1),
        fn () => $provider->createReview($ref, ['title' => 'T', 'sourceBranch' => 'f', 'targetBranch' => 'main']),
        fn () => $provider->compare($ref, 'main', 'f'),
        fn () => $provider->checks($ref, 'main'),
        fn () => $provider->listIssues($ref),
        fn () => $provider->getIssue($ref, 1),
        fn () => $provider->createIssue($ref, ['title' => 'T']),
        fn () => $provider->updateIssue($ref, 1, ['title' => 'T']),
        fn () => $provider->commentOnIssue($ref, 1, 'x'),
    ] as $call) {
        expect(secCaught($call)->errorCode)->toBe(GitErrorCode::InvalidArgument);
    }
    expect($github->count())->toBe(0);
});

test('a dot-segment revision or ref is refused', function (string $value) {
    $github = new FakeGitHub(array_fill(0, 6, FakeGitHub::json([])));
    $provider = $github->provider();

    foreach ([
        fn () => $provider->checks(SEC_REF, $value),
        fn () => $provider->compare(SEC_REF, $value, 'main'),
        fn () => $provider->compare(SEC_REF, 'main', $value),
    ] as $call) {
        expect(secCaught($call)->errorCode)->toBe(GitErrorCode::InvalidArgument);
    }
    expect($github->count())->toBe(0);
})->with(['.', '..', '', '../../user', "main\r\n"]);

test('a ref with a slash is still sent, as one encoded segment', function () {
    $github = new FakeGitHub([FakeGitHub::json(['check_runs' => []]), FakeGitHub::json(['statuses' => []])]);

    $github->provider()->checks(SEC_REF, 'feature/x');

    expect((string) $github->requests[0]->getUri())->toBe('https://api.github.com/repos/acme/app/commits/feature%2Fx/check-runs');
});

test('the transport refuses a request whose decoded path has a dot segment', function (string $path) {
    $github = new FakeGitHub([FakeGitHub::json(secRepo())]);
    $builder = new Builder($github);
    $client = new Client($builder);
    // This is a transport unit test. Provider construction no longer installs
    // its rules on an app's shared SDK client.
    $builder->addPlugin(new GitHubTransport);

    $e = secCaught(fn () => $client->getHttpClient()->get($path));

    expect($e->errorCode)->toBe(GitErrorCode::InvalidArgument)
        ->and($github->count())->toBe(0);
})->with(['/repos/acme/../user', '/repos/acme/%2e%2e/user', '/repos/acme/%2E/app', '/repos/acme/app%2F..%2F..%2Fuser']);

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
