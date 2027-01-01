# Changelog

All notable changes to `particle-academy/fancy-git-github` are documented here.

The format is based on [Keep a Changelog](https://keepachangelog.com/en/1.1.0/),
and this project adheres to [Semantic Versioning](https://semver.org/spec/v2.0.0.html).

> **Pre-1.0: breaking changes land in MINOR releases.** Read the entry, not the
> version number.

## [Unreleased]

## [0.2.2] - 2027-01-01

### Fixed

- An app sharing its GitHub SDK client with the provider can download archives
  and releases again. The provider's request rules now apply only to its own
  operations. The app's redirects, SDK errors and retries stay unchanged, even
  after a failed or nested provider call. Current authentication, Enterprise
  configuration, plugins and cache are preserved. **Consumer action:** update;
  no configuration change is needed.

## [0.2.1] - 2027-01-01

### Security

- **HTTP-configured apps must switch to HTTPS and replace their old token.**
  Base addresses and requests from an injected SDK now require HTTPS. Repository
  operands are checked before requesting. Redirects remain on the configured
  origin with a five-hop bound; same-origin redirects retain the SDK's existing
  method/body behavior. Connection failures keep a scrubbed reason without a
  client exception chain. Ordinary API answers keep the SDK's exception types,
  status codes and diagnostics; a credential echoed in an error response is
  replaced before the SDK reads it. App exceptions pass through unchanged. Custom PSR-18 clients
  must not follow redirects internally.
- The SDK minimum is `knplabs/github-api ^3.17`; Guzzle's minimum is `^7.17.4`
  for its response-header parsing fix (GHSA-q8xj-qg45-4pvq). The lock also takes
  the fixed HTTP client-common/message releases. **Consumer action:** update
  this adapter and its dependencies, including `particle-academy/fancy-git`
  0.2.2 on its maintenance line or 0.5.0 and later. No new dependency or PHP floor.
  The first main-line release with these security fixes is 0.5.0.

### Fixed

- The token factory passes a valid Enterprise address through the SDK's public
  constructor. No configuration change is needed for an HTTPS address.
- This package no longer installs `http-interop/http-factory-guzzle`. The
  existing Guzzle PSR-7 dependency supplies the SDK's PSR-17 factories.
  **Consumer action:** an app that uses the removed library directly must
  require it itself.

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
