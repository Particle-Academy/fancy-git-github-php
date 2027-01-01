# Fancy Git — GitHub adapter for PHP

GitHub.com and GitHub Enterprise implementation of the
`particle-academy/fancy-git` provider contract.

Configure the SDK before constructing `GitHubProvider`. Base addresses and the
SDK's outgoing requests must use HTTPS. An app using HTTP must switch to HTTPS
and replace the token previously used over HTTP before upgrading.

Requests stay on the same origin across at most five redirects. Same-origin
redirects retain the SDK's existing method/body behavior. Repository operands
are checked before requesting. Connection errors scrub the credential without
retaining the request or exception chain. API answers keep the SDK's exception
types, with any echoed credential replaced first. App exceptions pass through unchanged.
Custom PSR-18 clients must send a single request without following redirects.
See [AGENTS.md](./AGENTS.md) for usage.
