# Release acceptance · 1.1.0

## Direct channels

The stable package targets Magento Open Source 2.4.9 with MySQL 8.4, OpenSearch and en_US. The build resolved Minishlink Web Push 10.1.0 alongside Magento's JWT Framework 4.3.1. A schema upgrade, Magento dependency injection compilation, Luma and Admin static deployment and all 28 Magento XML validations passed. All optional messaging channels start off. Enable each provider only after completing the [merchant preflight](../README.md#channel-preflight) for that store. The original 1.0.0 results below are historical.

| Area | Result |
| --- | --- |
| Upgrade from 1.0.0 | Installed the stable 1.0.0 archive on a fresh Magento instance, verified a synthetic SMS relay destination and left a campaign job queued. After the upgrade the permission remained valid, the old job had the relay provider, and two worker runs produced one simulated handoff. The payload was erased and signed delivery feedback applied. All 22 table definitions in the schema whitelist matched Magento's generated metadata. |
| PHP 8.4.18 and 8.5.3 | Each passed 75 PHPUnit tests with 481 assertions, 24 Admin checks, 14 direct provider configuration checks, 52 direct channel checks, 40 relay and migration checks, six browser subscription storefront checks, 26 operations checks and 40 campaign checks. |
| Credentials and controls | Saved and reloaded real Magento encrypted configuration, retained masked values, generated and replaced VAPID keys, verified public storefront button prefixes in the Admin area and checked separation of relay feedback. |
| Direct dispatch | The Magento queue sent verification and campaign messages to an in-memory HTTP transport for all four providers. Checks included Twilio STOP, WhatsApp template parameters, OAuth signing, browser encryption, identity changes, retries, uncertain handoffs, endpoint expiry, accounting and revocation. The relay transport received zero direct submissions. Recognized Twilio and WhatsApp account, recipient and template failures had predefined reasons. Untrusted response text was absent from the review rows. |
| Browser | Seven Node tests exercised consent, withdrawal during subscription or key rotation, dismissed prompts, existing grants, browser support, notification rendering and click restrictions with simulated browser APIs. |
| PHP 8.4 regression checks | Passed reminder, concurrent claim, guest, product selection, catalog, guest series, economics, cart and checkout tests on the disposable installation. All mail remained in local transports. |
| Queue under load | On PHP 8.4 the 100,000-cart fixture produced 10,000 distinct local handoffs and zero duplicates across 100 batches and a final empty pass. The loop took 99.47 seconds with a batch p95 of 2.38 seconds on a heavily loaded shared host. This run checks completeness and deduplication. It excludes provider latency and cron intervals, and the host load prevents a speed comparison with 1.0.0. |

## Live delivery acceptance

Two of four channels passed real delivery on a controlled Chrome client during the 1.1.0 release cycle. The Web Push and Firebase adapters are unchanged from the tested 1.1.0-rc.2 build. Each push test used an isolated HTTPS page with a separate subscription. Magento read saved provider settings, queued the verification, sent it through the channel worker and confirmed the code read from the client. The test then checked the verified permission and used the module's direct sender to send a synthetic cart reminder with a unique marker and two store links. No relay was involved.

| Channel | Observed result | Device verification |
| --- | --- | --- |
| Web Push | The Magento subscription script registered a Chrome endpoint. Both encrypted VAPID requests returned HTTP 201. The module's notification worker displayed the code and reminder. The client matched the reminder marker and found the validated cart and unsubscribe links. | Passed in Chrome. |
| Firebase Cloud Messaging | A web client registered with a temporary Spark project. OAuth and both HTTP v1 sends returned HTTP 200. The Firebase client received the verification and matched the reminder marker with both links present. | Passed with the Firebase Web SDK. Native apps need their own checks. |
| Twilio SMS | Simulated handoff, sender and recipient rejection, and STOP suppression passed. No authorized sender or verified test handset was available. | Deferred. Use an authorized sender supporting a custom SMS body and a controlled verified phone. Confirm the Magento verification code, both campaign links and STOP suppression on the handset. |
| WhatsApp Cloud API | Simulated template requests, parameter checks and recipient rejection passed. No approved test recipient or custom template access was available. | Deferred. Use a test business account and its verified recipient, an approved authentication template and an approved marketing template in the configured language. Confirm the code and both buttons on the device. |

The first Web Push attempt stopped at a dismissed permission prompt. After a site-specific grant the local test page rejected its own form with HTTP 403. The page's referrer policy was corrected to preserve the same-origin check. Neither attempt queued a message. Both successful verification jobs completed in one attempt and erased their payloads. The browser reported zero remaining service worker registrations after each cleanup and Magento retained no channel permissions. The live tests covered transport and receipt. Campaign scheduling, eligibility, link actions and checkout were exercised separately with local fixtures.

Real SMS and WhatsApp delivery are outside the verified scope of 1.1.0. Keep campaigns on those channels off until a controlled handset test passes. The [channel guide](Channels.md) describes credentials and test restrictions. Use only destinations controlled by testers who opted in. Keep device tokens, credentials, customer details and verification codes out of test reports.

## Historical release · 1.0.0

### Verified scope

This local package targets Magento Open Source 2.4.9, en_US, MySQL 8.4.8, Magento Inventory Management, OpenSearch 2.12 and a single writable database. The suite ran on PHP 8.4.18 and 8.5.3. The test installations used synthetic addresses, in-memory mail, a simulated relay and Magento's offline Check / Money Order method. The compatibility result does not cover public distribution, any particular production store, live payment capture, provider delivery or incremental revenue.

| Area | Result |
| --- | --- |
| Install and lifecycle | An isolated store upgraded from 1.0.0-rc.1. The current schema has 22 tables. A separate installation used Hyvä, with the schema updated again after the template experiment fields were added. Both reported their database current. |
| Build | Magento dependency injection compilation and en_US static deployment were exercised on the local test system. All 28 XML files validated against Magento schemas. Both PHP versions passed 53 unit tests and 201 assertions. |
| Service reminders | 33 checks cover modes, signatures, ownership, email changes, delay changes, order reservation and multishipping, rendering, cancellation, retention and uncertain handoff recovery. Two independent processes raced for one due request and exactly one claimed it. |
| Admin | 24 checks cover ACL resources, menus, configuration, all four guest template selectors, optional delay validation, cron and rendering of report, campaign, economics and channel views. The inspection command returned scoped aggregates and rejected Admin and nonexistent stores. |
| Guests and headless | 38 checks cover mailbox verification, masking, suppression, erasure, throttling, expiry, replay, changed stock, partial restoration, destination binding, no contact or payment copying, loss of the client response, and a checkout reservation or hard bounce during mail rendering. HTTPS REST and GraphQL requests both returned the two expected current lines without consuming the review grant. |
| Products | 13 additional native checks exercised configurable children, a bundle and quantity, downloadable links, choice options, current surcharges, changed selections and rejection of private text. These are representative fixtures. Test custom product types and plugins independently. |
| Product availability | 24 checks include quantity aggregation, stock reservations, partial carts, store and guest isolation, changing variants, currency, escaped content, cross-sell order, exclusion of unavailable and existing products, and secure links. |
| Campaigns | 40 checks cover publication, seed rendering, late activity and stock changes, consent, inventory, current titles, order scope, immediate branching, A/B selection and replay-safe return reporting. |
| Verified guest marketing | 38 checks cover separate consent, confirmation, store scope, replay, cross-device recovery, suppression, policy changes, four distinct handoffs, selection of a saved template, invalidation after edits and deferral of a fifth contact by the rolling cap. |
| Operations | 26 checks cover five queues, decision sources, cron history, date and store filters, redacted CSV, permissions, confirmation and suppression. |
| Mailbox unsubscribe | A captured message included the two native headers when enabled. On an isolated TLS proxy, GET, invalid form data and an invalid signature returned 400. Valid form and repeated multipart POSTs returned 204 without a redirect. The recipient was marked opted out. DKIM and inbox UI remain provider checks. |
| Relay | 35 checks exercise a local transport stub and campaign guard, including quotas, retries, signatures, status transitions, opt-outs and review. No third-party provider delivered messages. |
| Economics | Randomized fixtures repeat until all required groups exist, so the assertion count varies. Both PHP runs passed. Tests include persistent groups, budget exhaustion, expiry, intended customer, stacking, margin, reuse, refunds and low sample size. A virtual product priced at USD 100 with USD 40 cost completed native quote submission at USD 90 with a single claimed USD 10 recovery coupon. |
| Storefront | Nine cart/account checks and four checkout-link checks passed on Luma. Warm rendering of the isolated link over 100 samples measured 0.75 ms median and 1.10 ms p95 on PHP 8.4. The guest marketing form and the signed-out review POST rendered with form keys, an unchecked choice and keep, merge and replace controls on Luma, Hyvä default and Hyvä default CSP. |
| Controlled cart set | With a 60-minute delay, two of nine synthetic carts reached the transport. Recent activity, checkout reservation, a later order, inactive cart, disabled product, zero stock and missing permission excluded the rest. A second pass produced no extra message. Repeating with 82 minutes of inactivity to simulate a 22-minute worker delay produced the same two eligible handoffs and no repeats. |

Earlier 1.0.0-rc.1 checks covered an alpha upgrade, a disable and re-enable cycle, a 20-table snapshot exercise, keyboard navigation, narrow browser frames and coexistence with Cookie Consent 1.1.0, Email Templates 2.2.0 and Webhooks 2.4.0. Repeat these checks for the target environment before relying on those combinations. The current guest series adds two tables and new controls.

### Queue and report measurements

A local PHP 8.5 run seeded 100,000 active quote headers including 10,000 distinct requested reminders. The fixture invokes 100 batches of 100 back to back with a transport substitute that performs the real claim. It checks unique recipients, counts terminal submissions, runs a further empty pass and removes its fixtures. The benchmark excludes message rendering, network time, cron scheduling gaps and catalog item loading.

| Metric | Local measurement |
| --- | --- |
| Distinct accepted handoffs | 10,000 |
| Duplicate handoffs | 0 |
| Queue loop wall time | 12.46 seconds |
| Batch p95 | 151.39 ms |
| PHP peak allocated memory | 32.0 MiB |
| Twenty report reads | Median 4.38 ms, p95 5.00 ms |
| Due selection | MySQL range scan on `KRAMKIT_CART_REMINDER_STATUS_DUE_AT` with covering index |
| Report sample | Backward scan on `QUOTE_STORE_ID_UPDATED_AT`, indexed quote-order existence lookup and primary-key joins |

The report selects the 500 most recently updated active quotes in the store view. Idle counts use overlapping thresholds. These results do not establish a mail throughput guarantee. At the default cron limit of 100 per minute, 10,000 simultaneously due records need at least 100 scheduled account-worker runs.

## Reproduce the automated checks on the current package

Use an empty disposable database with a secure storefront URL, the default store code `default`, the general sender, 60 minutes of inactivity delay, the default batch limit and no customer, order, cart, rule, contact, suppression or campaign history. Stop background workers and consumers. Use an isolated test network, disable external mail and keep all payment integrations disconnected. Some scripts create and then delete data, including test orders, catalog attributes, products and sales rules. Never run these scripts against a merchant database.

~~~sh
set -e
module=app/code/KramKit/AbandonedCartRecovery
php bin/magento setup:db:status
php vendor/bin/phpunit --no-configuration --do-not-cache-result --bootstrap app/bootstrap.php "$module/Test/Unit"
export REMINDER_TEST_STORE=disposable
php bin/magento config:set --scope=stores --scope-code=default sales_email/order/enabled 0
php bin/magento config:set --scope=stores --scope-code=default kramkit_cart_recovery/economics/budget 10
php bin/magento cache:clean config
node --test "$module/Test/Frontend/BrowserPush.test.cjs"
for name in Reminders Concurrent Admin DirectAdmin Guests Selections Catalog Campaigns GuestSeries Channels PushStorefront Operations
do
    php "$module/Test/Integration/$name.php"
done
REMINDER_ORDER_TEST=offline php "$module/Test/Integration/Economics.php"
php bin/magento config:set --scope=stores --scope-code=default kramkit_cart_recovery/general/mode 1
php bin/magento config:set --scope=stores --scope-code=default kramkit_cart_recovery/guest/enabled 1
php bin/magento cache:clean config layout block_html
php "$module/Test/Integration/Storefront.php"
php "$module/Test/Integration/Checkout.php"
php bin/magento config:set --scope=stores --scope-code=default kramkit_cart_recovery/general/mode 0
php bin/magento cache:clean config
php bin/magento kramkit:cart-recovery:inspect --store=1
REMINDER_VOLUME=100000 php "$module/Test/Integration/Volume.php"
unset REMINDER_TEST_STORE
~~~

Destroy the disposable installation and its isolated database after testing. The scripts do not reset sequence numbers, indexer state, search indexes or administrator configuration.

## Deployment checks still required

- Validate the target theme, installed plugins, transactional email rendering, actual inbox links, suppression synchronization, cron cadence and the selected delivery providers or merchant relay with approved test destinations. Test connection failure and a delayed provider response with the configured vendor.
- The tested architecture reads and writes the same primary database. Late-arriving updates were injected after rendering. Replica lag and split checkout databases were not exercised. Do not use a stale read connection for eligibility, claims or suppression.
- Rehearse store-wide backup and restore with checkout paused, coupon rules disabled and provider history reconciled. Test live payment and refund integrations in a merchant sandbox before production use.
- Run a predeclared experiment on eligible marketing recipients to measure incremental contribution. The synthetic data verifies report behavior. It does not establish revenue improvement or comparative superiority.
