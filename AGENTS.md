# Using the PHP GitHub adapter

Install `particle-academy/fancy-git-github`. Use
`GitHubProvider::withToken($token, $baseUrl)` or configure a `Github\Client`
before passing it to `new GitHubProvider($client, $baseUrl)`.

Both the declared base address and the SDK's actual requests must use HTTPS.
Addresses with credentials, query, fragment or ambiguous path segments are
refused. Apps using HTTP must switch to HTTPS and replace the old token.
GitHub Enterprise uses its SDK constructor's enterprise address; the provider
does not call the SDK's private configuration method.

The existing SDK remains responsible for endpoint responses and same-origin
redirect method/body behavior. The adapter refuses a different scheme, host or
effective port, and follows at most five redirects. A custom PSR-18 HTTP client
must not follow redirects internally; it must return each response to the SDK.

Repository names and refs cannot change the API endpoint. Connection errors
keep a scrubbed diagnostic reason without a credential-bearing exception chain.
API responses keep the SDK's rate-limit, OTP, validation and other exception
types; any credential echoed in an error response is replaced first.
Redirect refusals identify the cause without naming an address or request body.
Non-client exceptions from app code keep their type and instance.

Update `particle-academy/fancy-git` to 0.2.2 on its maintenance line, or 0.5.0 and
later, alongside this adapter. The compatible core range and PHP minimum stay
unchanged. Tests run with `composer test`.

Provider request rules apply only to provider operations. A shared SDK client
keeps the app's own redirect, retry and error behavior. Each operation uses the
client's current authentication, Enterprise configuration, plugins and cache.
