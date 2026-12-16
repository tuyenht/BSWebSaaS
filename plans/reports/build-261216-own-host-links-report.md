# Own-host links rendered relative (storefront)

Files
- app/Modules/Shared/Support/OwnHostLinks.php: pure helper `relative($url, $hosts)` and `rewrite($html, $hosts)` (a/href, img/src, img/srcset only).
- app/Modules/Tenancy/Context/OwnHosts.php: request-scoped holder (registered scoped in TenancyServiceProvider); lazy host list, only read when a value holds an absolute http(s) address, so pages without one cost no query.
- app/Modules/Tenancy/Context/SiteResolver.php: `verifiedHostsFor($siteId)`, cached 60s in the shared cache, dropped by forgetSite().
- Hooks: RichHtml::render end (stored rich text and every `html` block prop, in the same pass as pictures/video/tables; no extra parse), ButtonLink::fromValue `url` kind and ButtonLink::legacy (button links), MenuResolver::sanitizeUrl (free-URL menu items). OwnHosts is taken from the container per call (RichHtml and MenuResolver are long-lived).
- Tests: tests/Unit/Storefront/OwnHostLinksTest.php, tests/Feature/Storefront/OwnHostLinksTest.php.

Design note: a first version rewrote the whole response in a middleware; it also changed system-built absolute links (pagination, language switch, 15 existing storefront tests) and added a query to every cold budget test, so it was dropped for content-only hooks.

Not covered: plain `url` block props that are not button links, and StorefrontChrome/FloatingContact link items (still absolute if they hold an own-host address).

Results
- pest (scratch stack): tests/Unit/Storefront, tests/Feature/Storefront, tests/Feature/Theme, MenuResolverTest, QueryBudgetTest, tests/Arch: exit 0, no failures (log plans/reports/pest-scratch-feat-storefront-own-host-links-261216-181825.log).
- phpstan: only 2 pre-existing errors (PasswordBroker::getUser in Admin ForgotPassword/ResetPassword), none in changed files.
- pint --test: PASS (2520 files) before the last hook edit; pint on app/Modules and the new tests: PASS after.
