<?php

declare(strict_types=1);

namespace FancyGit\GitHub\Tests;

use FancyGit\Error\GitException;
use FancyGit\GitHub\GitHubProvider;
use Github\Client;
use Github\Exception\RuntimeException;
use Github\HttpClient\Builder;
use GuzzleHttp\Client as GuzzleClient;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use GuzzleHttp\Psr7\Response;
use Http\Client\Common\Plugin;
use Http\Promise\Promise;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Cache\CacheItemInterface;
use Psr\Cache\CacheItemPoolInterface;
use Psr\Http\Message\RequestInterface;

final class SharedClientTest extends TestCase
{
    private const REF = ['provider' => 'github', 'owner' => 'team', 'name' => 'app'];

    private static function answer(): Response
    {
        return new Response(200, ['Content-Type' => 'application/json', 'Cache-Control' => 'max-age=3600'], json_encode([
            'id' => 42, 'html_url' => 'https://example.com/team/app', 'default_branch' => 'main', 'private' => false,
        ], JSON_THROW_ON_ERROR));
    }

    private function client(array &$history, array $queue, ?string $enterprise = null): Client
    {
        $history = [];
        $stack = HandlerStack::create(new MockHandler($queue));
        $stack->push(Middleware::history($history));

        return new Client(new Builder(new GuzzleClient(['handler' => $stack, 'allow_redirects' => false])), null, $enterprise);
    }

    public static function stages(): array
    {
        return [['constructed'], ['success'], ['failure']];
    }

    private function prepare(Client $client, string $stage): GitHubProvider
    {
        $provider = new GitHubProvider($client);
        if ($stage === 'success') {
            self::assertSame('42', $provider->repository(self::REF)['id']);
        } elseif ($stage === 'failure') {
            try {
                $provider->repository(self::REF);
                self::fail('The provider must refuse its own cross-origin redirect');
            } catch (GitException) {
                // The app must still be able to use the same SDK after refusal.
            }
        }

        return $provider;
    }

    private static function prefix(string $stage): array
    {
        return match ($stage) {
            'success' => [self::answer()],
            'failure' => [new Response(302, ['Location' => 'https://download.example.com/provider'])],
            default => [],
        };
    }

    #[DataProvider('stages')]
    public function test_the_apps_archive_redirect_is_unchanged(string $stage): void
    {
        $history = [];
        $client = $this->client($history, [...self::prefix($stage),
            new Response(302, ['Location' => 'https://download.example.com/archive.zip']),
            new Response(200, [], 'archive bytes'),
        ]);
        $this->prepare($client, $stage);

        self::assertSame('archive bytes', $client->api('repo')->contents()->archive('team', 'app', 'zipball'));
        self::assertSame('download.example.com', end($history)['request']->getUri()->getHost());
        self::assertCount($stage === 'constructed' ? 2 : 3, $history);
    }

    #[DataProvider('stages')]
    public function test_the_apps_404_keeps_the_sdk_exception(string $stage): void
    {
        $history = [];
        $client = $this->client($history, [...self::prefix($stage), new Response(404, ['Content-Type' => 'application/json'], '{"message":"Not Found"}')]);
        $this->prepare($client, $stage);
        try {
            $client->api('repo')->show('team', 'missing');
            self::fail('Expected the SDK 404');
        } catch (RuntimeException $error) {
            self::assertSame(RuntimeException::class, $error::class);
            self::assertSame(404, $error->getCode());
            self::assertSame('Not Found', $error->getMessage());
        }
    }

    public function test_a_nested_app_call_is_not_guarded_and_the_provider_still_is(): void
    {
        $history = [];
        $client = $this->client($history, [
            new Response(302, ['Location' => 'https://download.example.com/archive.zip']),
            new Response(200, [], 'nested archive'),
            new Response(302, ['Location' => 'https://download.example.com/provider']),
        ]);
        $plugin = new class($client) implements Plugin
        {
            private bool $entered = false;

            public ?string $archive = null;

            public function __construct(private readonly Client $client) {}

            public function handleRequest(RequestInterface $request, callable $next, callable $first): Promise
            {
                if (! $this->entered) {
                    $this->entered = true;
                    $this->archive = $this->client->api('repo')->contents()->archive('team', 'app', 'zipball');
                }

                return $next($request);
            }
        };
        $builder = \Closure::bind(static fn (Client $c): Builder => $c->httpClientBuilder, null, Client::class)($client);
        $builder->addPlugin($plugin);
        $provider = new GitHubProvider($client);

        try {
            $provider->repository(self::REF);
            self::fail('The provider must still refuse its own redirect');
        } catch (GitException) {
            self::assertSame('nested archive', $plugin->archive);
            self::assertCount(3, $history);
        }
    }

    public function test_a_nested_provider_call_cannot_leave_the_app_guarded(): void
    {
        $history = [];
        $client = $this->client($history, [self::answer(), self::answer(),
            new Response(302, ['Location' => 'https://download.example.com/archive.zip']),
            new Response(200, [], 'archive bytes'),
        ]);
        $plugin = new class implements Plugin
        {
            public ?GitHubProvider $provider = null;

            private bool $entered = false;

            public function handleRequest(RequestInterface $request, callable $next, callable $first): Promise
            {
                if (! $this->entered) {
                    $this->entered = true;
                    self::nested($this->provider);
                }

                return $next($request);
            }

            private static function nested(?GitHubProvider $provider): void
            {
                TestCase::assertSame('42', $provider->repository(['provider' => 'github', 'owner' => 'team', 'name' => 'nested'])['id']);
            }
        };
        $builder = \Closure::bind(static fn (Client $c): Builder => $c->httpClientBuilder, null, Client::class)($client);
        $builder->addPlugin($plugin);
        $plugin->provider = new GitHubProvider($client);
        self::assertSame('42', $plugin->provider->repository(self::REF)['id']);
        self::assertSame('archive bytes', $client->api('repo')->contents()->archive('team', 'app', 'zipball'));
        self::assertCount(4, $history);
    }

    public function test_an_app_exception_mid_call_leaves_its_sdk_unchanged(): void
    {
        $history = [];
        $client = $this->client($history, [new Response(302, ['Location' => 'https://download.example.com/archive.zip']), new Response(200, [], 'archive bytes')]);
        $failure = new \LogicException('An app plugin failed');
        $plugin = new class($failure) implements Plugin
        {
            private bool $entered = false;

            public function __construct(private readonly \LogicException $failure) {}

            public function handleRequest(RequestInterface $request, callable $next, callable $first): Promise
            {
                if (! $this->entered) {
                    $this->entered = true;
                    throw $this->failure;
                }

                return $next($request);
            }
        };
        $builder = \Closure::bind(static fn (Client $c): Builder => $c->httpClientBuilder, null, Client::class)($client);
        $builder->addPlugin($plugin);
        try {
            (new GitHubProvider($client))->repository(self::REF);
            self::fail('Expected the app plugin failure');
        } catch (\LogicException $error) {
            self::assertSame($failure, $error);
        }
        self::assertSame([], $history);
        self::assertSame('archive bytes', $client->api('repo')->contents()->archive('team', 'app', 'zipball'));
        self::assertCount(2, $history);
    }

    public function test_each_operation_uses_current_auth_enterprise_plugins_and_cache(): void
    {
        $history = [];
        $client = $this->client($history, [self::answer(), self::answer()], 'https://git.example.com');
        $builder = \Closure::bind(static fn (Client $c): Builder => $c->httpClientBuilder, null, Client::class)($client);
        $builder->addHeaders(['X-App-Plugin' => 'kept']);
        $items = [];
        $pool = $this->createStub(CacheItemPoolInterface::class);
        $pool->method('getItem')->willReturnCallback(function (string $key) use (&$items): CacheItemInterface {
            if (! isset($items[$key])) {
                $value = null;
                $item = $this->createStub(CacheItemInterface::class);
                $item->method('get')->willReturnCallback(static function () use (&$value): mixed {
                    return $value;
                });
                $item->method('isHit')->willReturnCallback(static function () use (&$value): bool {
                    return $value !== null;
                });
                $item->method('set')->willReturnCallback(static function (mixed $next) use (&$value, $item): CacheItemInterface {
                    $value = $next;

                    return $item;
                });
                $item->method('expiresAt')->willReturnSelf();
                $item->method('expiresAfter')->willReturnSelf();
                $items[$key] = $item;
            }

            return $items[$key];
        });
        $pool->method('save')->willReturn(true);
        $client->addCache($pool);
        $client->getHttpClient(); // Snapshotting must rebuild an already cached SDK chain.
        $provider = new GitHubProvider($client, 'https://git.example.com');
        $client->authenticate('ExampleFreshToken', null, Client::AUTH_ACCESS_TOKEN);
        self::assertSame('42', $provider->repository(self::REF)['id']);
        self::assertSame('42', $provider->repository(self::REF)['id']);
        self::assertCount(1, $history, 'The app-configured cache must still work across provider calls');
        $request = $history[0]['request'];
        self::assertSame('git.example.com', $request->getUri()->getHost());
        self::assertSame('/api/v3/repos/team/app', $request->getUri()->getPath());
        self::assertSame('kept', $request->getHeaderLine('X-App-Plugin'));
        self::assertSame('token ExampleFreshToken', $request->getHeaderLine('Authorization'));
        $client->authenticate('ExampleNextToken', null, Client::AUTH_ACCESS_TOKEN);
        self::assertSame('42', $provider->repository(self::REF)['id']);
        self::assertCount(2, $history);
        self::assertSame('token ExampleNextToken', $history[1]['request']->getHeaderLine('Authorization'));
    }
}
