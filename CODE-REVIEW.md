# Suglow code review and frontend update — 2026-10-19

Reviewed the application code, routes, configuration, Vue components and state,
existing tests, dependency locks and deployment workflow. Legacy ZIPs,
`temp_folder/` snapshots and third-party source are excluded from manual edits.
Dependency packages were checked through npm and Composer audits.

## Fixed

- Invalid checkout JSON scalars/objects now fail validation instead of causing
  a PHP TypeError. Product payloads must contain a nonempty list of objects.
- Token refresh preserves abilities and explicit expiry and serializes rotation.
- POS form submissions enforce the same payment rules as JSON, including cash
  received, card/reference fields and allowed payment methods.
- Account deletion reaches its implemented action and revokes tokens. Country,
  state and city detail routes now have callable, permission-protected actions.
- Cancellation refunds lock order/customer rows, credit a payment once, record
  the previous balance and show the correct credit sign in the wallet ledger.
- Mollie payment creation and confirmation use the installed SDK's endpoint
  property, fixing fatal calls to a nonexistent method.
- Cart quantities no longer concatenate strings, accept negative additions or
  treat an unlimited purchase limit as zero. Tax, shipping, coupon and wallet
  totals reset consistently when the cart changes; stale coupon quotes cannot
  replace a newer coupon.
- Search/filter parameters encode reserved characters and Bengali correctly.
  Store API calls accept omitted filters. Requests read current Vuex credentials
  and the email-reset OTP getter returns the email state.
- Coupon closing, wallet applied state, unrated product stars, product section
  links, search races and newsletter failures are corrected.

## Frontend

The storefront retains its rose branding and now has a two-row desktop header,
flexible search, visible home introduction, category tiles, consistent product
cards, benefit cards, a usable mobile footer and navigation safe-area spacing.
Keyboard users have a skip link, visible focus indicators and category controls.
Existing branded WebP illustrations present in the working tree are preserved
and included in the release.

## Dependencies and deployment

Compatible dependency updates patch Vue/server-renderer, source-map tooling,
Google JWT dependencies and CommonMark. Swiper is updated beyond the vulnerable
prototype-pollution range. The unused `ext-http` requirement was removed: no
application code uses its API, and it prevented a normal Composer install on
the supported PHP environment.
The generated Google services are excluded from the optimized class map and
retain their package-provided PSR-4 loader. This avoids indexing tens of
thousands of generated classes during each deployment.

Production npm audit findings fell from 21 to 5: zero critical/high, three
moderate and two low. Remaining production findings concern Quill 1 through
the admin editor and Unhead's `useHeadSafe` path (the application uses `useHead`).
These need separate editor/head-library migrations. Seven additional findings
remain in development tooling, including five high findings inherited through
Tailwind 3's file-watching/glob dependencies; compatible patches are unavailable.
Firebase's unused Node service dependencies have same-major overrides for
`undici` and `@grpc/grpc-js`; these exceed Firebase's pinned ranges. The browser
app imports only Firebase app/messaging. SweetAlert is pinned to the compatible
8.19.0 release and declared directly because the app imports its stylesheet.
Composer's updated lockfile has no known security advisories. Its audit still
returns a nonzero status for the abandoned transitive package
`php-http/message-factory`; migrating its upstream integration is separate work.

The update archive includes locked manifests, source and all built dependencies
referenced by Vite. It preserves live uploads, `.env`, generated Firebase worker,
runtime caches and server rewrite rules. SHA-256 checksums cover every packaged
file. See `DEPLOY-REVIEW.md` for commands and rollback instructions.

Deployment compatibility correction: Composer resolution now targets the live
server's PHP 8.3.35. Six Symfony 8.1 dependencies requiring PHP 8.4.1 were replaced
with compatible Symfony 7.4 versions. The Vonage JWT dependency still requires
the native Sodium extension, which must be enabled for CLI and website PHP.
Deployment now checks actual platform requirements before installing packages
and again after installation. Use the PHP83-FIX archive and its deployment guide.
The compatibility correction passes 560 PHP tests / 4,479 assertions on local
PHP 8.4.24, all 41 JavaScript tests, the frontend build and a production Composer
install dry run. Composer reports no locked dependency blocking PHP 8.3.35;
execution on a PHP 8.3 runtime still requires server verification.

## Validation and limits

- Baseline PHP suite: 526 tests / 3,230 assertions passed.
- Final complete PHP suite: 559 tests / 4,475 assertions passed on PHP 8.4.24.
- JavaScript regression suite: 41 tests passed, including actual Vue component
  quantity controls, after a clean `npm ci` installation.
- All 371 Vue single-file components parse and compile.
- Production frontend build passed.
- PHP syntax scan: 1,091 application/configuration/route/migration/test files passed.
- Static analysis completed and exposed 1,594 pre-existing diagnostics, primarily
  dynamic Eloquent properties/types. It is not a passing static-analysis gate.
  Runtime `env()` calls remain, so deployment deliberately avoids config caching.
- Browser checks pass at 1440 px and 390 px: homepage, category-menu toggle,
  encoded search, cart add/increment, restored unlimited quantities and login
  navigation, with no JavaScript errors or horizontal overflow. Checks use an
  isolated copy of the local sample database and block external services.
- Route cache and Blade view compilation pass using isolated cache paths.
  Composer platform checks and the production install dry run pass. Google SDK
  modern/legacy aliases and JWT classes load with the optimized autoloader.
- `scripts/test-release.ps1` checks archive paths, checksums, exclusions and every
  Vite asset/import before handoff.

SQLite tests verify refund retry idempotency; actual concurrent MySQL locking,
real SMS/FCM delivery and payment settlement require staging with configured
services. Passing tests do not establish that the application has no other bugs.
