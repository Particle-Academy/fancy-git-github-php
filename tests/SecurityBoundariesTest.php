<?php

declare(strict_types=1);

namespace FancyGit\GitHub\Tests;

use FancyGit\Error\GitException;
use FancyGit\GitHub\GitHubProvider;
use FancyGit\GitHub\GitHubRequestGuard;
use Github\Client;
use Github\Exception\ApiLimitExceedException;
use Github\Exception\ErrorException;
use Github\Exception\RuntimeException;
use Github\Exception\TwoFactorAuthenticationRequiredException;
use Github\Exception\ValidationFailedException;
use Github\HttpClient\Builder;
use GuzzleHttp\Client as GuzzleClient;
use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use GuzzleHttp\Psr7\Request;
use GuzzleHttp\Psr7\Response;
use Http\Client\Promise\HttpFulfilledPromise;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class SecurityBoundariesTest extends TestCase
{
    private const TOKEN = 'ExampleOpaqueToken-47';

    private const REF = ['provider' => 'github', 'owner' => 'team', 'name' => 'app'];

    private function caught(callable $call): \Throwable
    {
        try {
            $call();
        } catch (\Throwable $error) {
            return $error;
        }
        self::fail('Expected the boundary to refuse the operation');
    }

    private static function answer(): Response
    {
        return new Response(200, ['Content-Type' => 'application/json'], json_encode([
            'id' => 42, 'number' => 1, 'title' => 'Example', 'state' => 'open', 'html_url' => 'https://example.com/repository',
            'default_branch' => 'main', 'private' => true, 'head' => ['ref' => 'feature/example'], 'base' => ['ref' => 'main'],
            'ahead_by' => 0, 'behind_by' => 0, 'commits' => [], 'check_runs' => [],
        ], JSON_THROW_ON_ERROR));
    }

    private function provider(array &$history, array $queue = [], ?string $actualBase = null, string $declaredBase = 'https://api.github.com', string $token = self::TOKEN): GitHubProvider
    {
        $history = [];
        $stack = HandlerStack::create(new MockHandler($queue ?: [self::answer()]));
        $stack->push(Middleware::history($history));
        $sdk = new Client(new Builder(new GuzzleClient(['handler' => $stack, 'allow_redirects' => true])), null, $actualBase);
        $sdk->authenticate($token, null, Client::AUTH_ACCESS_TOKEN);

        return new GitHubProvider($sdk, $declaredBase);
    }

    public static function invalidBases(): array
    {
        return array_map(static fn (string $base): array => [$base], [
            'http://example.com', 'HTTP://example.com', '//example.com', '', 'example.com',
            'https://user:password@example.com', 'https://example.com?token=example', 'https://example.com#part',
            'https://example.com/../other', 'https://example.com/%2e%2e/other', 'https://example.com\\other',
            "https://example.com\n",
        ]);
    }

    #[DataProvider('invalidBases')]
    public function test_declared_base_is_checked_before_requesting(string $base): void
    {
        $history = [];
        $this->caught(fn () => $this->provider($history, declaredBase: $base)->repository(self::REF));
        self::assertSame([], $history);
    }

    public function test_an_injected_sdk_cannot_send_a_token_over_http(): void
    {
        $history = [];
        $provider = $this->provider($history, actualBase: 'http://example.com');
        $error = $this->caught(static fn () => $provider->repository(self::REF));
        self::assertSame([], $history);
        self::assertStringNotContainsString(self::TOKEN, $error->getMessage());
    }

    public static function invalidSegments(): array
    {
        return array_map(static fn (string $value): array => [$value], ['', '.', '..', 'a/b', 'a\\b', 'a b', "a\nb"]);
    }

    #[DataProvider('invalidSegments')]
    public function test_owner_and_name_cannot_change_the_endpoint(string $value): void
    {
        foreach (['owner', 'name'] as $field) {
            $history = [];
            $provider = $this->provider($history);
            $this->caught(static fn () => $provider->repository([...self::REF, $field => $value]));
            self::assertSame([], $history);
        }
    }

    public static function invalidRevisions(): array
    {
        return array_map(static fn (string $value): array => [$value], ['', '.', '..', 'feature/../main', 'a b', "a\nb"]);
    }

    #[DataProvider('invalidRevisions')]
    public function test_revisions_cannot_change_the_endpoint(string $value): void
    {
        $history = [];
        $provider = $this->provider($history);
        $this->caught(static fn () => $provider->checks(self::REF, $value));
        $this->caught(static fn () => $provider->compare(self::REF, $value, 'main'));
        $this->caught(static fn () => $provider->compare(self::REF, 'main', $value));
        self::assertSame([], $history);
    }

    public static function foreignRedirects(): array
    {
        $rows = [];
        foreach (['GET', 'POST'] as $method) {
            foreach ([307, 308] as $status) {
                foreach (['https://other.example.com/next', 'http://api.github.com/next', 'https://api.github.com:8443/next'] as $target) {
                    $rows[] = [$method, $status, $target];
                }
            }
        }

        return $rows;
    }

    private function operation(GitHubProvider $provider, string $method): array
    {
        return $method === 'GET' ? $provider->repository(self::REF) : $provider->createReview(self::REF, [
            'title' => 'Example', 'body' => 'Example private note', 'sourceBranch' => 'feature/example', 'targetBranch' => 'main',
        ]);
    }

    #[DataProvider('foreignRedirects')]
    public function test_the_real_sdk_cannot_forward_to_another_origin(string $method, int $status, string $target): void
    {
        $history = [];
        $provider = $this->provider($history, [new Response($status, ['Location' => $target]), self::answer()]);
        $error = $this->caught(fn () => $this->operation($provider, $method));
        self::assertInstanceOf(GitException::class, $error);
        self::assertCount(1, $history);
        self::assertStringContainsString('redirect', $error->getMessage());
        self::assertStringContainsString('base URL', $error->getMessage());
        foreach ([$target, self::TOKEN, 'Example private note'] as $private) {
            self::assertStringNotContainsString($private, $error->getMessage());
        }
        self::assertNull($error->getPrevious());
    }

    #[DataProvider('sameOriginRedirects')]
    public function test_same_origin_redirects_keep_the_sdk_method_and_body(int $status, string $method): void
    {
        $history = [];
        $provider = $this->provider($history, [new Response($status, ['Location' => '/renamed']), self::answer()]);
        self::assertSame(1, $this->operation($provider, 'POST')['number']);
        self::assertCount(2, $history);
        self::assertSame($method, $history[1]['request']->getMethod());
        self::assertSame('https://api.github.com/renamed', (string) $history[1]['request']->getUri());
        if ($method === 'POST') {
            self::assertSame((string) $history[0]['request']->getBody(), (string) $history[1]['request']->getBody());
        }
    }

    public static function sameOriginRedirects(): array
    {
        return [[301, 'GET'], [302, 'GET'], [303, 'GET'], [307, 'POST'], [308, 'POST']];
    }

    public function test_connection_errors_keep_a_scrubbed_reason_without_a_chain(): void
    {
        $history = [];
        $provider = $this->provider($history, [new ConnectException('DNS lookup failed '.self::TOKEN, new Request('GET', 'https://example.com'))]);
        $error = $this->caught(static fn () => $provider->repository(self::REF));
        self::assertStringContainsString('DNS lookup failed', $error->getMessage());
        self::assertStringNotContainsString(self::TOKEN, $error->getMessage());
        self::assertNull($error->getPrevious());
    }

    public function test_an_app_exception_passes_through_unchanged(): void
    {
        $history = [];
        $failure = new \DomainException('Example application client failed');
        $provider = $this->provider($history, [$failure]);
        self::assertSame($failure, $this->caught(static fn () => $provider->repository(self::REF)));
    }

    public function test_server_error_text_does_not_expose_the_token(): void
    {
        $history = [];
        $provider = $this->provider($history, [new Response(401, ['Content-Type' => 'application/json'], json_encode(['message' => 'Denied '.self::TOKEN]))]);
        $error = $this->caught(static fn () => $provider->repository(self::REF));
        self::assertSame(RuntimeException::class, $error::class);
        self::assertStringContainsString('Denied', $error->getMessage());
        self::assertStringContainsString('[REDACTED]', $error->getMessage());
        self::assertStringNotContainsString(self::TOKEN, $error->getMessage());
        self::assertNull($error->getPrevious());
    }

    public static function ordinaryApiErrors(): array
    {
        return [
            [429, ['X-RateLimit-Remaining' => '0', 'X-RateLimit-Limit' => '5000', 'X-RateLimit-Reset' => '1700000000'], ['message' => 'API rate limit exceeded'], ApiLimitExceedException::class, 0, 'You have reached GitHub hourly limit! Actual limit is: 5000'],
            [401, ['X-GitHub-OTP' => 'required; app'], ['message' => 'OTP required'], TwoFactorAuthenticationRequiredException::class, 0, 'Two factor authentication is enabled on this account'],
            [422, [], ['message' => 'Validation Failed', 'errors' => [['code' => 'missing_field', 'resource' => 'PullRequest', 'field' => 'title']]], ValidationFailedException::class, 422, 'Validation Failed: Field "title" is missing, for resource "PullRequest"'],
            [404, [], ['message' => 'Not Found'], RuntimeException::class, 404, 'Not Found'],
            [500, [], ['message' => 'Example server failed'], RuntimeException::class, 500, 'Example server failed'],
        ];
    }

    #[DataProvider('ordinaryApiErrors')]
    public function test_ordinary_api_errors_keep_the_sdk_class_code_and_message(int $status, array $headers, array $body, string $class, int $code, string $message): void
    {
        $response = new Response($status, ['Content-Type' => 'application/json', ...$headers], json_encode($body, JSON_THROW_ON_ERROR));
        $sdk = new Client(new Builder(new GuzzleClient(['handler' => HandlerStack::create(new MockHandler([$response]))])));
        $sdk->authenticate(self::TOKEN, null, Client::AUTH_ACCESS_TOKEN);
        $old = $this->caught(static fn () => $sdk->api('repo')->show('team', 'app'));
        $history = [];
        $provider = $this->provider($history, [$response]);
        $error = $this->caught(static fn () => $provider->repository(self::REF));
        foreach ([$old, $error] as $actual) {
            self::assertSame($class, $actual::class);
            self::assertSame($code, $actual->getCode());
            self::assertSame($message, $actual->getMessage());
        }
        if ($status === 429) {
            self::assertSame(1700000000, $error->getResetTime());
            self::assertSame(5000, $error->getLimit());
        }
    }

    public function test_an_error_header_is_cleaned_before_the_sdk_uses_it(): void
    {
        $history = [];
        $provider = $this->provider($history, [new Response(401, ['Content-Type' => 'application/json', 'X-GitHub-OTP' => 'required; '.self::TOKEN], '{"message":"OTP required"}')]);
        $error = $this->caught(static fn () => $provider->repository(self::REF));
        self::assertSame(TwoFactorAuthenticationRequiredException::class, $error::class);
        self::assertStringNotContainsString(self::TOKEN, $error->getMessage());
        self::assertSame(' [REDACTED]', $error->getType());
    }

    public function test_an_error_reason_is_cleaned_before_the_sdk_uses_it(): void
    {
        $history = [];
        $response = new Response(400, ['Content-Type' => 'application/json'], '{"message":"Bad input"}', '1.1', self::TOKEN);
        $provider = $this->provider($history, [$response]);
        $error = $this->caught(static fn () => $provider->repository(self::REF));
        self::assertSame(ErrorException::class, $error::class);
        self::assertSame('Bad input ([REDACTED])', $error->getMessage());
    }

    public function test_a_token_inside_a_validation_error_list_is_cleaned(): void
    {
        $history = [];
        $provider = $this->provider($history, [new Response(422, ['Content-Type' => 'application/json'], json_encode(['message' => 'Validation Failed', 'errors' => ['Denied '.self::TOKEN]], JSON_THROW_ON_ERROR))]);
        $error = $this->caught(static fn () => $provider->repository(self::REF));
        self::assertSame(ValidationFailedException::class, $error::class);
        self::assertSame('Validation Failed: Denied [REDACTED]', $error->getMessage());
    }

    public function test_json_escaping_cannot_hide_an_echoed_credential(): void
    {
        $history = [];
        $token = 'Example/OpaqueToken-47';
        $provider = $this->provider($history, [new Response(401, ['Content-Type' => 'application/json'], json_encode(['message' => 'Denied '.$token], JSON_THROW_ON_ERROR))], token: $token);
        $error = $this->caught(static fn () => $provider->repository(self::REF));
        self::assertSame(RuntimeException::class, $error::class);
        self::assertSame('Denied [REDACTED]', $error->getMessage());
    }

    public function test_an_ordinary_error_response_is_passed_on_untouched(): void
    {
        $response = new Response(422, ['Content-Type' => 'application/json', 'X-Example' => 'unchanged'], "{\n  \"message\": \"Validation Failed\", \"errors\": [], \"extra\": {}\n}");
        $request = new Request('GET', 'https://api.github.com/repos/team/app', ['Authorization' => 'token '.self::TOKEN]);
        $guard = new GitHubRequestGuard;
        $actual = $guard->handleRequest($request, static fn () => new HttpFulfilledPromise($response), static fn () => null)->wait();
        self::assertSame($response, $actual);
    }

    public function test_https_repository_output_is_unchanged(): void
    {
        $history = [];
        $provider = $this->provider($history);
        self::assertSame(['provider' => 'github', 'owner' => 'team', 'name' => 'app', 'id' => '42', 'webUrl' => 'https://example.com/repository', 'defaultBranch' => 'main', 'private' => true, 'description' => null], $provider->repository(self::REF));
        self::assertSame('token '.self::TOKEN, $history[0]['request']->getHeaderLine('Authorization'));
    }

    public function test_the_factory_refuses_a_malformed_token_without_echoing_it(): void
    {
        $token = self::TOKEN."\n";
        $error = $this->caught(static fn () => GitHubProvider::withToken($token));
        self::assertStringNotContainsString(self::TOKEN, $error->getMessage());
    }

    public function test_the_factory_keeps_a_valid_enterprise_host(): void
    {
        $provider = GitHubProvider::withToken(self::TOKEN, 'https://example.com/api/v3');
        self::assertSame('example.com', parse_url($provider->identify(['fetchUrl' => 'git@example.com:team/app.git'])['baseUrl'], PHP_URL_HOST));
    }

    public function test_redirects_stop_after_five_hops(): void
    {
        $history = [];
        $queue = [];
        for ($step = 1; $step <= 7; $step++) {
            $queue[] = new Response(302, ['Location' => '/step'.$step]);
        }
        $queue[] = self::answer();
        $provider = $this->provider($history, $queue);
        $error = $this->caught(static fn () => $provider->repository(self::REF));
        self::assertInstanceOf(GitException::class, $error);
        self::assertCount(6, $history);
        self::assertStringContainsString('redirect', $error->getMessage());
    }
}
