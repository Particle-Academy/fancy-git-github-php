<?php

declare(strict_types=1);

namespace FancyGit\GitHub;

use FancyGit\Error\GitErrorCode;
use FancyGit\Error\GitException;
use FancyGit\Provider\GitProvider;
use FancyGit\Provider\IssueProvider;
use Github\Client;
use Github\HttpClient\Builder;
use Github\HttpClient\Message\ResponseMediator;

final class GitHubProvider implements GitProvider, IssueProvider
{
    private const DEFAULT_BASE_URL = 'https://api.github.com';

    /** GitHub's documented `per_page`: 30 by default, 100 at most. */
    private const DEFAULT_PAGE_LENGTH = 30;

    private const MIN_PAGE_LENGTH = 1;

    private const MAX_PAGE_LENGTH = 100;

    private readonly string $baseUrl;

    private readonly GitHubTransport $transport;

    /**
     * @param  Client  $client  your own knplabs client. Its base URL is set
     *                          inside knplabs, where this constructor cannot
     *                          read it; `$baseUrl` does not change it. A plain
     *                          http one is refused by the transport, at the
     *                          first request and before it is sent
     * @param  string  $baseUrl  the same base URL the client was given, https
     *                           only; `identify()` matches remotes against it
     * @param  GitHubTransport|null  $transport  the adapter's request rules
     *                                           (error codes, retries, the Link
     *                                           cap); installed innermost on the
     *                                           operation's SDK snapshot, without
     *                                           changing your client's plugins
     */
    public function __construct(
        private readonly Client $client,
        #[\SensitiveParameter] string $baseUrl = self::DEFAULT_BASE_URL,
        ?GitHubTransport $transport = null,
    ) {
        $this->baseUrl = self::normalizeBaseUrl($baseUrl);

        $this->transport = $transport ?? new GitHubTransport;
    }

    /**
     * @param  string  $baseUrl  `https://api.github.com`, or a GitHub Enterprise
     *                           host — bare (`https://ghe.example.com`) or as an
     *                           Octokit-style base URL (`…/api/v3`). knplabs adds
     *                           the `/api/v3` path itself and keeps only the host.
     *                           It must be https.
     */
    public static function withToken(#[\SensitiveParameter] string $token, #[\SensitiveParameter] string $baseUrl = self::DEFAULT_BASE_URL): self
    {
        // Visible ASCII only, checked here because the PSR-7 header check that
        // would otherwise catch a stray newline quotes the whole header value,
        // token included, in its exception message.
        // `\z`, not `$`: PCRE's `$` also matches before a trailing newline.
        if (preg_match('/^[\x21-\x7E]+\z/', $token) !== 1) {
            throw new GitException(GitErrorCode::InvalidArgument, 'The GitHub token is blank or contains whitespace or control characters, which no GitHub token does. Nothing was sent.');
        }
        $baseUrl = self::normalizeBaseUrl($baseUrl);

        // The Enterprise URL goes in through the constructor. knplabs'
        // setEnterpriseUrl() is private, and calling it from here fell into
        // Client::__call(), which threw for every Enterprise host.
        $client = new Client(null, null, $baseUrl === self::DEFAULT_BASE_URL ? null : $baseUrl);
        $client->authenticate($token, null, Client::AUTH_ACCESS_TOKEN);

        return new self($client, $baseUrl);
    }

    /**
     * Validate a base URL and return its canonical form: https, a lower-case
     * host, an optional port and path, and no trailing slash.
     *
     * @throws GitException invalid_argument. The URL is deliberately NOT echoed,
     *                      because a rejected URL may be one carrying a password
     */
    public static function normalizeBaseUrl(#[\SensitiveParameter] string $url): string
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
        $builder->removePlugin(GitHubTransport::class);
        $builder->addPlugin($this->transport);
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
        $expected = $this->baseUrl === self::DEFAULT_BASE_URL ? 'github.com' : parse_url($this->baseUrl, PHP_URL_HOST);
        if ($match[1] !== $expected) {
            return null;
        }

        return array_filter([
            'provider' => 'github',
            'owner' => $match[2],
            'name' => $match[3],
            'baseUrl' => $this->baseUrl === self::DEFAULT_BASE_URL ? null : $this->baseUrl,
        ]);
    }

    public function repository(array $ref): array
    {
        self::repo($ref);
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
        ] + (($ref['baseUrl'] ?? '') !== '' ? ['baseUrl' => $ref['baseUrl']] : []);
    }

    public function listReviews(array $ref, array $query = []): array
    {
        self::repo($ref);
        $state = match ($query['state'] ?? null) {
            'merged', 'closed' => 'closed',
            'open', 'draft' => 'open',
            default => 'all',
        };
        $page = (int) ($query['cursor'] ?? 1);
        $perPage = self::pageLength($query['limit'] ?? null);
        $items = $this->guardedClient()->api('pull_request')->all($ref['owner'], $ref['name'], ['state' => $state, 'page' => $page, 'per_page' => $perPage]);

        return ['items' => array_map($this->mapReview(...), $items)] + $this->nextCursor(count($items), $page, $perPage);
    }

    public function getReview(array $ref, int $number): array
    {
        self::repo($ref);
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
        self::repo($ref);
        // Sent directly: knplabs' PullRequest::create() refuses a pull request
        // with neither `body` nor `issue` before sending it, but GitHub accepts
        // one with only a title, and the TypeScript twin sends it. Only the
        // keys given are sent, as there.
        $params = ['title' => $input['title']];
        if (isset($input['body'])) {
            $params['body'] = $input['body'];
        }
        $params['head'] = $input['sourceBranch'];
        $params['base'] = $input['targetBranch'];
        if (isset($input['draft'])) {
            $params['draft'] = (bool) $input['draft'];
        }

        $response = $this->guardedClient()->getHttpClient()->post(
            '/repos/'.rawurlencode($ref['owner']).'/'.rawurlencode($ref['name']).'/pulls',
            ['Content-Type' => 'application/json'],
            json_encode($params, JSON_THROW_ON_ERROR),
        );

        return $this->mapReview(ResponseMediator::getContent($response));
    }

    public function compare(array $ref, string $base, string $head): array
    {
        self::repo($ref);
        self::revision($base, 'base');
        self::revision($head, 'head');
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
        // A commit carries both check runs and commit statuses; a summary that
        // dropped either would report a red commit as green.
        self::repo($ref);
        self::revision($revision, 'revision');
        $repo = $this->guardedClient()->api('repo');
        $runs = $repo->checkRuns()->allForReference($ref['owner'], $ref['name'], $revision);
        $statuses = $repo->statuses()->combined($ref['owner'], $ref['name'], $revision);

        return [
            ...array_map(static fn (array $run): array => array_filter([
                'id' => (string) $run['id'],
                'name' => $run['name'],
                'state' => self::checkState($run['status'] ?? null, $run['conclusion'] ?? null),
                'webUrl' => $run['html_url'] ?? null,
                'startedAt' => $run['started_at'] ?? null,
                'completedAt' => $run['completed_at'] ?? null,
            ], static fn ($v) => $v !== null), $runs['check_runs'] ?? []),
            ...array_map(static fn (array $status): array => array_filter([
                'id' => (string) $status['id'],
                'name' => $status['context'],
                'state' => self::checkState($status['state'] ?? null, $status['state'] ?? null),
                'webUrl' => $status['target_url'] ?? null,
            ], static fn ($v) => $v !== null), $statuses['statuses'] ?? []),
        ];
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
        self::repo($ref);
        $page = (int) ($query['cursor'] ?? 1);
        $perPage = self::pageLength($query['limit'] ?? null);
        $params = [
            'state' => $query['state'] ?? 'open',
            'page' => $page,
            'per_page' => $perPage,
        ];
        if (! empty($query['labels'])) {
            $params['labels'] = implode(',', $query['labels']);
        }
        if (! empty($query['assignee'])) {
            $params['assignee'] = $query['assignee'];
        }

        $items = $this->guardedClient()->api('issue')->all($ref['owner'], $ref['name'], $params);
        $issues = array_values(array_filter($items, fn ($item) => ! isset($item['pull_request'])));

        // Paginate on what GitHub returned, not on what survived the filter: a
        // page that was all pull requests still has a next page behind it.
        return ['items' => array_map($this->mapIssue(...), $issues)] + $this->nextCursor(count($items), $page, $perPage);
    }

    /**
     * The next cursor of a page-numbered list. GitHub's `Link` header is the
     * authority when present: no `rel="next"` means there is no next page, even
     * when this page came back full. Only without a Link header at all does the
     * page length decide.
     *
     * @return array{nextCursor?: string}
     */
    private function nextCursor(int $count, int $page, int $perPage): array
    {
        $response = $this->client->getLastResponse();
        if ($response !== null && $response->hasHeader('Link')) {
            $next = GitHubTransport::nextLink($response->getHeaderLine('Link'));
            if ($next === null) {
                return [];
            }
            parse_str((string) parse_url($next, PHP_URL_QUERY), $q);

            return ['nextCursor' => is_string($q['page'] ?? null) && $q['page'] !== '' ? $q['page'] : (string) ($page + 1)];
        }

        return $count === $perPage ? ['nextCursor' => (string) ($page + 1)] : [];
    }

    public function getIssue(array $ref, int $number): array
    {
        self::repo($ref);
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
        self::repo($ref);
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
        self::repo($ref);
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
        self::repo($ref);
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

    /**
     * The `per_page` for a list call, held to what GitHub serves.
     * A whole number written as a string counts as a number, because a limit often
     * comes from a query string; anything else that is not a number is the
     * default.
     */
    private static function pageLength(mixed $limit): int
    {
        if (is_string($limit) && preg_match('/^-?[0-9]+\z/', $limit) === 1) {
            $limit = (int) $limit;
        }
        if ((! is_int($limit) && ! is_float($limit)) || is_nan((float) $limit)) {
            return self::DEFAULT_PAGE_LENGTH;
        }

        return (int) max(self::MIN_PAGE_LENGTH, min(self::MAX_PAGE_LENGTH, $limit));
    }

    private static function invalid(string $message): GitException
    {
        return new GitException(GitErrorCode::InvalidArgument, $message);
    }

    /**
     * Refuse an owner or name that is not one plain path segment. knplabs
     * builds the path with rawurlencode(), and rawurlencode('..') is `..`, so
     * an owner of `..` would move the request to another endpoint carrying the
     * same token. The value is not echoed: it may hold control characters.
     */
    private static function repo(array $ref): void
    {
        foreach (['owner' => 'owner', 'name' => 'repository name'] as $key => $label) {
            $value = $ref[$key] ?? null;
            if (! is_string($value) || $value === '' || $value === '.' || $value === '..' || preg_match('#[/\\\\\x00-\x20\x7F]#', $value) === 1) {
                throw new GitException(GitErrorCode::InvalidArgument, "Refusing this GitHub {$label}: it must be one non-empty path segment, not \".\" or \"..\", with no slash, backslash, whitespace or control character. Nothing was sent.");
            }
        }
    }

    /**
     * Refuse a revision or ref that is empty, holds whitespace or a control
     * character, or has a `.` or `..` component. Git allows none of those in a
     * ref name, and the last would change the API path. A ref with a slash
     * (`feature/x`) is fine: it is sent as one encoded segment.
     */
    private static function revision(string $value, string $label): void
    {
        $dotted = in_array('.', explode('/', $value), true) || in_array('..', explode('/', $value), true);
        if ($value === '' || $dotted || preg_match('/[\x00-\x20\x7F]/', $value) === 1) {
            throw new GitException(GitErrorCode::InvalidArgument, "Refusing this {$label}: a ref must be non-empty, with no whitespace, control character or \".\" or \"..\" component. Nothing was sent.");
        }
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
