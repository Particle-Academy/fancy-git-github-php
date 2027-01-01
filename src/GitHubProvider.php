<?php

declare(strict_types=1);

namespace FancyGit\GitHub;

use FancyGit\Error\GitErrorCode;
use FancyGit\Error\GitException;
use FancyGit\Provider\GitProvider;
use FancyGit\Provider\IssueProvider;
use Github\Client;
use Github\HttpClient\Builder;

final class GitHubProvider implements GitProvider, IssueProvider
{
    private const DEFAULT_BASE_URL = 'https://api.github.com';

    private readonly string $baseUrl;

    public function __construct(
        private readonly Client $client,
        #[\SensitiveParameter] string $baseUrl = self::DEFAULT_BASE_URL,
    ) {
        $this->baseUrl = self::normalizeBaseUrl($baseUrl);
    }

    public static function withToken(#[\SensitiveParameter] string $token, #[\SensitiveParameter] string $baseUrl = self::DEFAULT_BASE_URL): self
    {
        if (preg_match('/^[\x21-\x7E]+\z/', $token) !== 1) {
            throw new GitException(GitErrorCode::InvalidArgument, 'The GitHub token must contain visible ASCII without whitespace. Nothing was sent.');
        }
        $baseUrl = self::normalizeBaseUrl($baseUrl);
        $client = new Client(null, null, $baseUrl === self::DEFAULT_BASE_URL ? null : $baseUrl);
        $client->authenticate($token, null, Client::AUTH_ACCESS_TOKEN);

        return new self($client, $baseUrl);
    }

    private static function normalizeBaseUrl(#[\SensitiveParameter] string $url): string
    {
        // Control characters, whitespace and backslashes first: parsers disagree
        // about all three, and a URL two parsers read differently is how a
        // request reaches a host other than the one that was checked.
        if ($url === '' || preg_match('/[\x00-\x20\x7F\\\\]/', $url) === 1) {
            throw self::invalid('The GitHub base URL is empty or contains whitespace, control characters or a backslash.');
        }

        $separator = strpos($url, '://');
        if ($separator === false || $separator === 0) {
            throw self::invalid('The GitHub base URL must be an absolute https URL, such as https://github.example.com.');
        }
        if (strtolower(substr($url, 0, $separator)) !== 'https') {
            throw self::invalid('The GitHub base URL must use https. Over plain http the access token is readable by anything on the network path.');
        }
        if (strpbrk($url, '?#') !== false) {
            throw self::invalid('The GitHub base URL must not contain a query string or fragment.');
        }

        [$authority, $path] = explode('/', substr($url, $separator + 3), 2) + [1 => ''];
        if (str_contains($authority, '@')) {
            throw self::invalid('The GitHub base URL must not contain credentials. Pass the token as the token argument.');
        }

        $authority = strtolower($authority);
        if (preg_match('/^(\[[^\]]*\]|[^:]*)(?::([0-9]{1,5}))?\z/', $authority, $match) !== 1
            || (isset($match[2]) && ((int) $match[2] < 1 || (int) $match[2] > 65535))) {
            throw self::invalid('The GitHub base URL does not have a valid host name and port.');
        }
        $isHostname = preg_match('/^[a-z0-9_](?:[a-z0-9_-]*[a-z0-9_])?(?:\.[a-z0-9_](?:[a-z0-9_-]*[a-z0-9_])?)*\z/', $match[1]) === 1;
        $isIpv6 = str_starts_with($match[1], '[') && filter_var(substr($match[1], 1, -1), FILTER_VALIDATE_IP, FILTER_FLAG_IPV6) !== false;
        if (! $isHostname && ! $isIpv6) {
            throw self::invalid('The GitHub base URL does not have a valid host name and port.');
        }

        // Plain segments only: no percent-encoding, no empty or dot segments.
        $path = rtrim($path, '/');
        foreach ($path === '' ? [] : explode('/', $path) as $segment) {
            if (preg_match('/^[A-Za-z0-9._~-]+\z/', $segment) !== 1 || trim($segment, '.') === '') {
                throw self::invalid('The GitHub base URL path may only be made of plain segments, such as /api/v3.');
            }
        }

        return 'https://'.$authority.($path === '' ? '' : '/'.$path);
    }

    /**
     * Use the app's current SDK configuration without installing our request
     * rules on its client. A fresh builder snapshot preserves its plugins,
     * cache, Enterprise address and later authentication changes. Adding our
     * plugin rebuilds only the snapshot's HTTP chain. Nested app calls keep
     * using the original chain, even while a provider operation is running.
     */
    private function guardedClient(): Client
    {
        $builder = \Closure::bind(static fn (Client $client): mixed => $client->httpClientBuilder, null, Client::class)($this->client);
        if (! $builder instanceof Builder) {
            // A test double without an HTTP builder does not send requests.
            return $this->client;
        }
        $client = clone $this->client;
        $builder = clone $builder;
        $builder->removePlugin(GitHubRequestGuard::class);
        $builder->addPlugin(new GitHubRequestGuard);
        \Closure::bind(static function (Client $client, Builder $builder): void {
            $client->httpClientBuilder = $builder;
        }, null, Client::class)($client, $builder);

        return $client;
    }

    public function kind(): string
    {
        return 'github';
    }

    public function identify(array $remote): ?array
    {
        if (! preg_match('#^(?:https?://|ssh://git@|git@)([^/:]+)[:/]([^/]+)/([^/]+?)(?:\.git)?$#', $remote['fetchUrl'], $match)) {
            return null;
        }
        $expected = $this->baseUrl === 'https://api.github.com' ? 'github.com' : parse_url($this->baseUrl, PHP_URL_HOST);
        if ($match[1] !== $expected) {
            return null;
        }

        return array_filter([
            'provider' => 'github',
            'owner' => $match[2],
            'name' => $match[3],
            'baseUrl' => $this->baseUrl === 'https://api.github.com' ? null : $this->baseUrl,
        ]);
    }

    public function repository(array $ref): array
    {
        $this->guardRef($ref);
        $data = $this->guardedClient()->api('repo')->show($ref['owner'], $ref['name']);

        return [
            'provider' => 'github',
            'owner' => $ref['owner'],
            'name' => $ref['name'],
            'id' => (string) $data['id'],
            'webUrl' => $data['html_url'],
            'defaultBranch' => $data['default_branch'],
            'private' => $data['private'],
            'description' => $data['description'] ?? null,
        ];
    }

    public function listReviews(array $ref, array $query = []): array
    {
        $this->guardRef($ref);
        $state = in_array($query['state'] ?? null, ['open', 'closed'], true) ? $query['state'] : 'all';
        $items = $this->guardedClient()->api('pull_request')->all($ref['owner'], $ref['name'], ['state' => $state, 'per_page' => $query['limit'] ?? 30]);

        return ['items' => array_map($this->mapReview(...), $items)];
    }

    public function getReview(array $ref, int $number): array
    {
        $this->guardRef($ref);
        $data = $this->guardedClient()->api('pull_request')->show($ref['owner'], $ref['name'], $number);

        return $this->mapReview($data) + [
            'body' => $data['body'] ?? null,
            'mergeable' => $data['mergeable'] ?? null,
            'createdAt' => $data['created_at'],
            'updatedAt' => $data['updated_at'],
        ];
    }

    public function createReview(array $ref, array $input): array
    {
        $this->guardRef($ref);
        $data = $this->guardedClient()->api('pull_request')->create($ref['owner'], $ref['name'], [
            'title' => $input['title'],
            'body' => $input['body'] ?? null,
            'head' => $input['sourceBranch'],
            'base' => $input['targetBranch'],
            'draft' => $input['draft'] ?? false,
        ]);

        return $this->mapReview($data);
    }

    public function compare(array $ref, string $base, string $head): array
    {
        $this->guardRef($ref);
        self::revision($base);
        self::revision($head);
        $data = $this->guardedClient()->api('repo')->commits()->compare($ref['owner'], $ref['name'], $base, $head);

        return [
            'aheadBy' => $data['ahead_by'],
            'behindBy' => $data['behind_by'],
            'commits' => array_map(static fn (array $commit): array => [
                'id' => $commit['sha'],
                'shortId' => substr($commit['sha'], 0, 7),
                'parents' => array_column($commit['parents'], 'sha'),
                'authorName' => $commit['commit']['author']['name'] ?? 'unknown',
                'authorEmail' => $commit['commit']['author']['email'] ?? '',
                'authoredAt' => $commit['commit']['author']['date'] ?? '',
                'subject' => strtok($commit['commit']['message'], "\n"),
            ], $data['commits']),
            'patchUrl' => $data['html_url'].'.diff',
        ];
    }

    public function checks(array $ref, string $revision): array
    {
        $this->guardRef($ref);
        self::revision($revision);
        $runs = $this->guardedClient()->api('check')->runs()->allForReference($ref['owner'], $ref['name'], $revision);

        return array_map(static fn (array $run): array => [
            'id' => (string) $run['id'],
            'name' => $run['name'],
            'state' => self::checkState($run['status'] ?? null, $run['conclusion'] ?? null),
            'webUrl' => $run['html_url'] ?? null,
            'startedAt' => $run['started_at'] ?? null,
            'completedAt' => $run['completed_at'] ?? null,
        ], $runs['check_runs'] ?? []);
    }

    /**
     * List issues.
     *
     * GitHub's issues endpoint returns PULL REQUESTS TOO — a pull request is an
     * issue in its data model, and every one arrives carrying a `pull_request`
     * key. Unfiltered, "list the open issues" answers with the open PRs mixed
     * in: wrong in a way that reads as right until somebody counts.
     */
    public function listIssues(array $ref, array $query = []): array
    {
        $this->guardRef($ref);
        $params = [
            'state' => in_array($query['state'] ?? null, ['open', 'closed'], true) ? $query['state'] : 'open',
            'per_page' => $query['limit'] ?? 30,
        ];
        if (! empty($query['labels'])) {
            $params['labels'] = implode(',', $query['labels']);
        }
        if (! empty($query['assignee'])) {
            $params['assignee'] = $query['assignee'];
        }

        $items = $this->guardedClient()->api('issue')->all($ref['owner'], $ref['name'], $params);
        $issues = array_values(array_filter($items, fn ($item) => ! isset($item['pull_request'])));

        return ['items' => array_map($this->mapIssue(...), $issues)];
    }

    public function getIssue(array $ref, int $number): array
    {
        $this->guardRef($ref);
        $data = $this->guardedClient()->api('issue')->show($ref['owner'], $ref['name'], $number);

        if (isset($data['pull_request'])) {
            throw new \RuntimeException(
                "#{$number} in {$ref['owner']}/{$ref['name']} is a pull request, not an issue. Use getReview for pull requests."
            );
        }

        return $this->mapIssue($data) + [
            'body' => $data['body'] ?? null,
            'closedAt' => $data['closed_at'] ?? null,
            'commentCount' => $data['comments'] ?? null,
        ];
    }

    public function createIssue(array $ref, array $input): array
    {
        $this->guardRef($ref);
        $params = ['title' => $input['title']];
        foreach (['body' => 'body', 'labels' => 'labels', 'assignees' => 'assignees'] as $from => $to) {
            if (! empty($input[$from])) {
                $params[$to] = $input[$from];
            }
        }

        return $this->mapIssue($this->guardedClient()->api('issue')->create($ref['owner'], $ref['name'], $params));
    }

    /**
     * Update an issue — only the keys present are sent.
     *
     * Echoing the whole issue back would clobber whatever someone else changed
     * between the read and the write, and on a tracker that someone is usually
     * a person mid-conversation.
     */
    public function updateIssue(array $ref, int $number, array $input): array
    {
        $this->guardRef($ref);
        $params = [];
        foreach (['title', 'body', 'state', 'labels', 'assignees'] as $key) {
            if (array_key_exists($key, $input)) {
                $params[$key] = $input[$key];
            }
        }

        return $this->mapIssue($this->guardedClient()->api('issue')->update($ref['owner'], $ref['name'], $number, $params));
    }

    public function commentOnIssue(array $ref, int $number, string $body): array
    {
        $this->guardRef($ref);
        $data = $this->guardedClient()->api('issue')->comments()->create($ref['owner'], $ref['name'], $number, ['body' => $body]);

        return ['id' => (string) $data['id'], 'webUrl' => $data['html_url']];
    }

    /** @return array<string,mixed> */
    private function mapIssue(array $item): array
    {
        return [
            'id' => (string) $item['id'],
            'number' => $item['number'],
            'title' => $item['title'],
            'state' => ($item['state'] ?? 'open') === 'closed' ? 'closed' : 'open',
            'webUrl' => $item['html_url'],
            'author' => $item['user']['login'] ?? 'unknown',
            'labels' => array_values(array_map(
                fn ($label) => is_string($label) ? $label : ($label['name'] ?? ''),
                $item['labels'] ?? [],
            )),
            'assignees' => array_values(array_map(
                fn ($user) => $user['login'] ?? '',
                $item['assignees'] ?? [],
            )),
            'createdAt' => $item['created_at'] ?? '',
            'updatedAt' => $item['updated_at'] ?? '',
        ];
    }

    private function mapReview(array $item): array
    {
        $state = ($item['merged'] ?? false) ? 'merged' : (($item['draft'] ?? false) ? 'draft' : ($item['state'] === 'open' ? 'open' : 'closed'));

        return [
            'id' => (string) $item['id'],
            'number' => $item['number'],
            'title' => $item['title'],
            'state' => $state,
            'webUrl' => $item['html_url'],
            'sourceBranch' => $item['head']['ref'],
            'targetBranch' => $item['base']['ref'],
            'author' => $item['user']['login'] ?? 'unknown',
        ];
    }

    private function guardRef(array $ref): void
    {
        foreach (['owner', 'name'] as $field) {
            $value = $ref[$field] ?? null;
            if (! is_string($value) || $value === '' || $value === '.' || $value === '..' || preg_match('~[/\\\\\x00-\x20\x7F]~', $value) === 1) {
                throw self::invalid('The GitHub owner and name must each be one non-empty path segment. Nothing was sent.');
            }
        }
    }

    private static function revision(string $value): void
    {
        $parts = explode('/', $value);
        if ($value === '' || in_array('.', $parts, true) || in_array('..', $parts, true) || preg_match('/[\x00-\x20\x7F]/', $value) === 1) {
            throw self::invalid('The GitHub revision must not be empty or contain whitespace, controls or dot components. Nothing was sent.');
        }
    }

    private static function invalid(string $message): GitException
    {
        return new GitException(GitErrorCode::InvalidArgument, $message);
    }

    private static function checkState(?string $status, ?string $conclusion): string
    {
        return match (true) {
            in_array($status, ['queued', 'pending'], true) => 'queued',
            $status === 'in_progress' => 'running',
            in_array($conclusion, ['success', 'neutral'], true) => 'passed',
            $conclusion === 'cancelled' => 'cancelled',
            $conclusion === 'skipped' => 'skipped',
            $conclusion !== null => 'failed',
            default => 'unknown',
        };
    }
}
