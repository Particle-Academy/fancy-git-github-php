# Changelog

All notable changes to `particle-academy/fancy-git-github` are documented here.

The format is based on [Keep a Changelog](https://keepachangelog.com/en/1.1.0/),
and this project adheres to [Semantic Versioning](https://semver.org/spec/v2.0.0.html).

> **Pre-1.0: breaking changes land in MINOR releases.** Read the entry, not the
> version number.

## [Unreleased]

## [0.5.1] - 2027-01-01

### Fixed

- An app sharing its GitHub SDK client with the provider can download archives
  and releases again. The provider's request rules now apply only to its own
  operations. The app's redirects, SDK errors and retries stay unchanged, even
  after a failed or nested provider call. Current authentication, Enterprise
  configuration, plugins and cache are preserved. **Consumer action:** update;
  no configuration change is needed.

## [0.5.0] - 2026-12-26

### Security

- **A base URL must use https.** The constructor and `withToken()` accepted a
  plain `http` base URL and sent the access token over it unencrypted, readable by
  anything on the network path. It is now refused with `invalid_argument` before
  anything is sent, as the GitLab adapter already does. So is a base URL that is
  empty or relative, has credentials, a query, a fragment, whitespace, a control
  character or a backslash, or whose path is not made of plain segments. The
  message never repeats the URL, which may hold a password.
- **Your own `Github\Client` is covered too.** The base URL of a client you inject is
  set inside knplabs, where the constructor cannot read it. The adapter's transport
  now refuses its first plain `http` request before it is sent.

  **What you must do:** upgrade. If you pass an `http` base URL, change it to
  `https` and replace the token, because it has been sent in the clear. If your base
  URL carries a user name or password, take it out. `https://host` and
  `https://host/api/v3` both still work for GitHub Enterprise.

### Fixed

- **`limit` is held to GitHub's 1 to 100 in `listReviews` and `listIssues`.** It was
  sent as given. GitHub serves at most 100, so a larger `limit` also made a full
  page look like the last one when there was no `Link` header. A `limit` that is
  not a number is the default, 30.

  **What you must do:** nothing. To read more than 100, follow `nextCursor`.

## [0.4.4] - 2026-12-25

### Security

- **knplabs/github-api's minimum is now 3.17.0.** Earlier releases can send the
  token to a host other than the GitHub API
  ([GHSA-jc37-9g3x-w3p6](https://github.com/KnpLabs/php-github-api/security/advisories/GHSA-jc37-9g3x-w3p6))
  and can be moved to another endpoint by an unencoded path argument
  ([GHSA-mv4f-4h5g-62q7](https://github.com/KnpLabs/php-github-api/security/advisories/GHSA-mv4f-4h5g-62q7)).
  This adapter already refused redirects to another origin and `.` or `..` path
  segments. An app that also calls the library directly was exposed. Upgrade:
  `composer update particle-academy/fancy-git-github -W`. Nothing else changes.

## [0.4.3] - 2026-12-24

### Security

- **Guzzle's minimum is now 7.19.1.** Older Guzzle releases have published
  advisories; the most serious (high,
  [GHSA-jxpx-53gf-mvvw](https://github.com/guzzle/guzzle/security/advisories/GHSA-jxpx-53gf-mvvw))
  lets a request's `Proxy` header set the outgoing HTTP proxy on CLI application
  servers. This package only named 7.15.1 as its minimum, so an app could stay on an
  affected version. Upgrade: `composer update particle-academy/fancy-git-github -W`. Nothing else changes.

## [0.4.2] - 2026-12-23

### Fixed

- **The LICENSE file carries the full MIT text.** It was shortened before. The licence itself is unchanged, so there is nothing to do.

## [0.4.1] - 2026-12-22

### Security

- **The token no longer appears in exception messages.** An error built from
  GitHub's response body, or from a network failure, carried whatever the
  server or proxy said, so a server that echoed the request's credential put it
  in the `GitException` message, and from there into logs. The credential the
  request carries is now scrubbed (`[REDACTED]`) from every such message,
  whatever its shape. `withToken()` also refuses a token that is blank or holds
  whitespace or a control character, with `invalid_argument` and before
  anything is sent: a token with a stray newline used to reach the PSR-7
  header check, whose exception message quoted the whole header, token
  included.

  **What you must do:** upgrade. If your logs may hold such messages, rotate
  the token. A token read from an environment variable with a trailing
  newline is now an error rather than a leak: trim it.
- **The token is no longer sent to another origin on a redirect.** knplabs'
  redirect handling re-sends a redirected request with the `Authorization`
  header, wherever the `Location` points, so a redirect from the API host (or
  anything able to answer for it) to another host, another port, or plain
  `http` received the token. The adapter now lets a redirect be followed only
  for a GET to the same origin (scheme, host and port), which is what GitHub's
  own redirects for a renamed repository are. Any other redirect, and any
  redirect of a write, is a `GitException` with code `unknown`, and nothing is
  sent to the new location.

  **What you must do:** upgrade. If a token may have been exposed this way
  (an Enterprise host or proxy you do not control answered with a redirect),
  rotate it. If you deliberately point the adapter at a host that redirects to
  another, use the final host as the base URL.
- **A malformed `Link` or `Retry-After` header from the server can no longer
  crash a call or stall it.** A `Link` header whose `rel=` had no value made
  `GitHubTransport::nextLink()` throw an uncaught `ValueError` instead of a
  `GitException`. A negative `Retry-After` reached `usleep()`, which also throws
  a `ValueError`; a very large one overflowed, or held a 5xx retry for as long
  as the server asked. Both parsers are now total, and every server-supplied
  wait is held to between 0 and `MAX_RETRY_AFTER` (60) seconds.

  **What you must do:** upgrade. Nothing in your code changes.
- **An owner, repository name or ref can no longer change which API endpoint a
  request reaches.** `rawurlencode('..')` is still `..`, so an owner, name or
  revision of `.` or `..` moved the request to another path, with the token
  attached. Every operation now refuses, with `invalid_argument` and before
  anything is sent, an owner or name that is empty, `.`, `..`, or holds a
  slash, backslash, whitespace or control character, and a ref (`base`, `head`,
  `revision`) that is empty, holds whitespace or a control character, or has a
  `.` or `..` component. As a second line, the transport refuses any request
  whose decoded path has a dot segment, as the GitLab adapter does.

  **What you must do:** upgrade. A real GitHub owner, repository or ref never
  takes any of these shapes, so valid calls are unaffected; if you pass input
  from users, catch `invalid_argument` as you would a 404.

## [0.4.0] — 2026-11-19

### Changed

- **The tag workflow is now `.github/workflows/publish.yml`, named `Publish`**
  (it was `release-gate.yml`, "Release gate"). Every Particle-Academy package
  publishes from that file under that name. What it does is unchanged: on a
  `v*` tag it checks that `CHANGELOG.md` has an entry for the version and that
  the entry is the newest one. Packagist syncs from the tag and never reads the
  workflow file, so nothing about how a release reaches Composer changes.

  **What you must do:** nothing. Only a script that looks runs up by the old
  file (`gh run list --workflow=release-gate.yml`) needs `publish.yml` instead.
- Rebranded the display name to Fancy Dev Kit (README and package description). Package names, the npm scope, URLs and the `fancy-ui` MCP id are unchanged.
- **Docs:** `AGENTS.md` added: the guide to using this package (install, its entries on the Fancy MCP catalog server, API essentials, traps). `CONTRIBUTING.md` added for the contributor notes, with `CLAUDE.md` as a symlink to it. The README points to the MCP server and to `AGENTS.md`. No code changed; nothing to do.
- CI: re-pin org third-party allowlist to 2614224
- Tests moved to Pest (`^5.0`); `phpunit/phpunit` removed from require-dev (Pest brings it transitively). No runtime change.

### Fixed

- **`listReviews()` and `listIssues()` paginate.** They returned one page with
  no `nextCursor` and ignored `cursor`, so a walk stopped after the first page.
  They now send `page`, and take the next cursor from GitHub's `Link` header
  (`rel="next"`), falling back to the page length only when there is no Link
  header, exactly as the TypeScript twin does. `listReviews()` also maps
  `state` as the twin does (`merged`/`closed` to closed, `open`/`draft` to
  open, otherwise all), and `listIssues()` passes `state` through.
- **A pagination `Link` header over 8 KB throws** a `GitException` (`unknown`)
  rather than being parsed or ignored, so a hostile server cannot stall the
  parse or end a walk with a list that reads as complete.
- **GitHub's failures are `GitException`s with the fancy-git code.** They were
  knplabs exceptions with no code: 401/403 now `auth`, 404 `not_found`,
  400/422 `invalid_argument`, 405 `unsupported`, 409 `conflict`, any rate
  limit `rate_limited`, otherwise `unknown`, with the HTTP status as the
  exception code. **If you caught `Github\Exception\RuntimeException` (or its
  subclasses) from this adapter, catch `FancyGit\Error\GitException` instead.**
- **A GET (any idempotent method) that answers 5xx, or fails on the network,
  is retried** up to 3 times with backoff; a short rate limit (Retry-After up
  to 60 s) is waited out once. A POST is never replayed. Same policy as the
  TypeScript twin. All of this is the new `GitHubTransport` plugin, which the
  provider installs on the knplabs client it is given.
- **`checks()` works.** It called `api('check')`, which knplabs does not have
  ("Undefined api instance called: check"), so it threw on every call. It now
  reads the check runs and the combined commit statuses and returns both.
- **`repository()` keeps the ref's `baseUrl`**, as the TypeScript twin does.
- **`createReview()` without a body is sent.** knplabs refused a pull request
  with neither `body` nor `issue` before sending it; GitHub accepts one, and the
  TypeScript twin sends it. Only the keys given are sent now (`body` and
  `draft` are omitted when absent).

Found by the fancy-labs git-adapter test.

## [0.3.1] — 2026-09-13

### Fixed

- **`GitHubProvider::withToken($token, $baseUrl)` threw for every GitHub
  Enterprise URL.** It called knplabs' `Client::setEnterpriseUrl()`, which is
  private; from outside the class that fell into `Client::__call()` and threw
  `BadMethodCallException: Undefined method called: "setEnterpriseUrl"` before a
  provider existed. The github.com default never reached that line, which is why
  nothing else noticed. The URL is now passed through the client's constructor.

  A bare host (`https://ghe.example.com`), the Octokit-style base URL the
  TypeScript twin takes (`https://ghe.example.com/api/v3`) and a trailing slash
  all reach `https://ghe.example.com/api/v3/...`.

  **What you must do:** nothing, unless you worked around it by building a
  `Github\Client` yourself and passing it to `new GitHubProvider(...)` — that
  still works, and `withToken()` is now the shorter way to the same client.

### Removed

- **`http-interop/http-factory-guzzle` is no longer required.** It was a PSR-17
  factory bridge, and its upstream has had no release or commit since
  2025-12-15, which fails the suite's rule that third-party code must be
  actively maintained.

  It was also never used. knplabs/github-api finds its request, stream and URI
  factories through php-http/discovery, and discovery prefers
  `GuzzleHttp\Psr7\HttpFactory` — shipped by guzzlehttp/psr7 2.x, which
  guzzlehttp/guzzle already installs — over the bridge's classes. Requests were
  built by that class before this release and are built by the same class after
  it, on the same PSR-7 implementation. `tests/HttpStackTest.php` pins it: an
  authenticated read, a JSON write, and a control asserting the bridge is
  absent, so a green run says which configuration it proved.

  **What you must do:** nothing. The one exception: if your own code uses the
  `Http\Factory\Guzzle\*` classes directly, it was receiving them through this
  package by accident. Either require `http-interop/http-factory-guzzle`
  yourself, or switch to `GuzzleHttp\Psr7\HttpFactory`, which implements all six
  PSR-17 interfaces.

## [0.3.0] — 2026-08-07

### Changed

- **BREAKING — PHP 8.3 is no longer supported.** `require.php` moves from `^8.3` to `^8.4`.

  **What you must do:** on PHP 8.4 or newer, nothing. On 8.3, either upgrade PHP first or stay on the previous release — it keeps working and is unaffected by this.

- CI now tests PHP 8.4 only, instead of a matrix spanning versions this package no longer claims to support. A matrix that tests what the manifest forbids is worse than none — it reports green for a combination nobody can install.

### Why

These are the kit 0.5 platform floors. The suite was split across PHP 8.2 and 8.3 with the framework spanning 11–13, so no package could rely on anything newer than its weakest sibling. Every PHP package in the kit takes the same floors at once, so a consumer never has to resolve a mix.

Pre-1.0, so this lands in a MINOR. **No API changed, nothing was removed, nothing was renamed** — only what the package requires.


## [0.2.0] - 2026-07-31

### Added

- **Implements `FancyGit\Provider\IssueProvider`** — `listIssues`, `getIssue`,
  `createIssue`, `updateIssue`, `commentOnIssue`, against GitHub.com and GitHub
  Enterprise.

  **Nothing breaks.** The interface is optional and additive; existing callers
  are unaffected. Requires `particle-academy/fancy-git` >= 0.2, where the
  interface lives.

  Two behaviours worth knowing, both tested:

  - **Pull requests are excluded from `listIssues`.** A pull request IS an issue
    in GitHub's data model and comes back from the issues endpoint carrying a
    `pull_request` key. Unfiltered, "list the open issues" answers with the open
    PRs mixed in — wrong in a way that reads as right until somebody counts.
    Pagination still follows what GitHub returned, not what survived the filter,
    so a page that happened to be all PRs does not stop the walk early.
  - **`getIssue` refuses a number that is a pull request** rather than returning
    it as an issue. Same numbering space, different thing, and handing one back
    as the other is how a workflow closes the wrong item.

  `updateIssue` sends only the keys you pass. `labels: []` clears them; an absent
  key leaves them alone.

### Changed

- `particle-academy/fancy-git` requirement widened to `>=0.2 <2.0`. **No action
  needed** — widening only adds candidates.

[0.2.0]: https://github.com/Particle-Academy/fancy-git-github-php/releases/tag/v0.2.0
