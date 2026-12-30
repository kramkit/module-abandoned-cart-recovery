# KramKit Abandoned Cart Recovery

**Release candidate 1.1.0-rc.4.** Evaluate on an isolated Magento store and verify the platform dependency lock with security checks enabled.

**1.1.0-rc.4** includes [direct delivery through Twilio SMS, WhatsApp Cloud API, Firebase and Web Push](docs/Channels.md) to Magento Open Source 2.4.9. Manage delivery in **Stores → Configuration → KramKit → Abandoned Cart Recovery**. Direct delivery requires no merchant relay or KramKit account. The previous candidate verified Web Push and Firebase HTTP v1 delivery with a controlled Chrome client. The Web Push dependency has changed in this candidate. Complete the browser delivery preflight before enabling it. Real SMS and WhatsApp delivery remain unverified and require merchant provider access and controlled recipients. See [acceptance results](docs/Acceptance.md) for the tested scope.

Shoppers can request a single email, verify a guest address, or choose a separate marketing series. Merchants can review exclusions, compare campaign audiences and measure contribution against a randomized group that receives no campaign messages.

New installations start with one-time reminders off, guest requests and guest follow-ups disabled, no campaigns, no recovery coupon budget and all optional messaging channels off. Publishing a campaign and enabling one-time reminders are independent decisions. **To stop all contact, pause every campaign, disable guest follow-ups, turn off one-time reminders and turn off SMS, WhatsApp and Push delivery.** A message already handed to a provider cannot be recalled.

## Install on an isolated store

The module targets Magento Open Source with MSI and a single writable database shared by checkout, sales and customer data. Web Push uses Spomky-Labs Web Push and Lcobucci JWT, which coexist with the official Adobe JWT provider for Magento Open Source 2.4.8-p5. See the acceptance record for the verified platform and provider scope. See [dependencies](composer.json) and [acceptance results](docs/Acceptance.md). Use HTTPS for each sending store, a configured sender, a local mail sink for evaluation, and the standard Magento cron group. Multi-database and replica-routed reads have not been qualified.

Extract the archive contents into `app/code/KramKit/AbandonedCartRecovery`. Keep the manifest at the root of that directory. For this manual installation, install the Web Push library from the Magento root with Composer before enabling the module. Composer package installations already declare the dependency. Keep Composer's lock file with the store deployment.

~~~sh
composer require 'spomky-labs/web-push-lib:^3.3.1' 'lcobucci/jwt:^5.6.3'
php bin/magento module:enable KramKit_AbandonedCartRecovery
php bin/magento setup:upgrade
php bin/magento setup:di:compile
php bin/magento setup:static-content:deploy -f en_US
php bin/magento cache:clean
php bin/magento setup:db:status
php bin/magento kramkit:cart-recovery:inspect --store=1
~~~

Deploy additional merchant locales and active themes using the site's standard process. All bundled phrases are in English. Use Magento translations, store-specific sender identities and email templates for other languages.

## First evaluation

1. Open **Marketing → Communications → Abandoned Cart Recovery**. Choose a store view and compare inactivity thresholds. The report samples up to 500 recently updated active quotes and displays one decision per cart for signed-in service reminders. Thresholds overlap. Guest and account request tables count retained rows across the full store view. A submission does not confirm inbox delivery. The inspection command returns the same aggregate data without contacting shoppers.
2. Under **Stores → Configuration → KramKit → Abandoned Cart Recovery**, select **Preview** in the required store view and set the delay from 15 to 10,080 whole minutes. The default is 60. A signed-in shopper can schedule and cancel a dry run. Each request records its original mode. Switching to Live cannot promote a preview. Guest preview collects no address.
3. Select **Live** on the isolated store with a mail sink. A signed-in shopper can request one message at the current account address. A normal Magento login is required on return. Magento opens the customer's current cart. A request never authorizes marketing or enters an experiment.
4. Enable **Allow verified guest requests** to try [guest recovery](docs/Guest-Recovery.md). Verify the email, wait for inactivity, open the new link in a signed-out browser and review live prices and availability. Confirm that keep, merge and replace behave as expected.
5. Create a [campaign](docs/Campaigns.md) under **Marketing → Communications → Cart Campaigns**. Compare the audience, verify the seed inbox, review the settings and publish the saved revision. Each step requires active permission and current eligibility. Pause the campaign from this page.
6. Configure [holdouts, coupon limits and economics](docs/Economics.md) before enrollment. Review [channel ownership, verification and feedback](docs/Channels.md) before connecting an external platform. Use the [REST and GraphQL guide](docs/Headless.md) for separate storefronts.

7. To offer a separate [verified guest series](docs/Guest-Series.md), enable guest cart marketing in the live store view with a test mail sink. The default series has two steps. Choose up to four individually timed emails with a template for each. Request and confirm the offer with a new guest cart. This setting is independent of the single guest request.
8. Review the [inventory rule and email contents](docs/Catalog.md). Try a missing item, an unavailable variant and a renamed product. Enable curated cross-sells only if they are appropriate for the products you sell.
9. Review [Cart Recovery Operations](docs/Operations.md) to check cron, overdue jobs, decision history, suppression and the account campaign funnel. Authorize exports and address suppression separately.

The configuration, report, campaign management, operations, economics and channel review permissions are separate. Grant only the required resources. Each report is selected by store view. Standard Magento Open Source ACL resources govern feature access across store views.

## Operate and monitor

- Five jobs run in Magento's default cron group every minute. Account reminders, one-time guest requests, guest follow-ups and the due phase of the campaign job, each read up to 100 due records per run by default. Set **Maximum due records per worker** at Default Config from 1 to 2,000 to match measured mail capacity. Each loop checks a 30-second budget before starting the next due item. An in-flight operation can take longer. Campaign scans rotate between up to eight campaigns and examine up to 100 permissioned, unenrolled carts per campaign. The channel worker has separate provider and daily cost limits.
- Account reminders run after both the request and the last persisted cart update have aged by the chosen delay. A quote write may postpone the message. A changed mode or delay closes a due request when observed. Turning Off and back on between checks can leave earlier live requests eligible. Requests expire after 14 days. Account request history is pruned after 30 days. An exclusive handoff marker remains for the quote's lifetime.
- The worker checks ownership, consent, checkout state, account changes and hard bounces before handing off. A failure before a claim and an unknown result after a claim have different statuses. Stalled service handoffs are marked uncertain after 30 minutes. Investigate provider records before any manual contact. The module does not retry ambiguous email sends.
- Magento remains responsible for totals, catalog permissions, stock, login and order processing. Reserve the format `KKR-` followed by exactly 32 hexadecimal digits for recovery coupons. Twilio and Meta require provider accounts. Firebase requires a configured client app. Browser notifications use the built-in Web Push subscription form and store-generated VAPID keys. Native Magento email runs without these services or other KramKit modules.

## Channel preflight

Before enabling a channel, select the intended store view, save its provider settings and review **Saved Channel Settings**. This checks local configuration without contacting the provider. Configure sending limits and budgets, ensure cron and outbound HTTPS work, and confirm the storefront uses HTTPS. Use a controlled, opted-in test customer and verify enrollment, the campaign message, both links and withdrawal before enabling production campaigns.

- For Twilio, confirm the sender can send custom SMS to the test number, check destination restrictions and verify STOP handling.
- For WhatsApp, confirm the business account and phone number ID, access token, approved authentication and marketing templates, exact template language and saved URL prefixes. Verify the code and both buttons on the test device.
- For Firebase, verify the service account and project and use a current client registration token. For Web Push, retain the generated VAPID keys and confirm browser permission and subscription on the storefront origin. Test native Firebase apps separately from the verified web client.

Provider acceptance alone does not confirm receipt. Review provider delivery and suppression records, and investigate uncertain handoffs before contacting a shopper again. See the [channel guide](docs/Channels.md) for configuration and diagnostics.

## Upgrade, rollback and removal

For upgrades from 1.0.0, follow the [installation steps](#install-on-an-isolated-store) including the new Composer dependency. The channel job table gains a provider column. Existing jobs keep the relay route and existing verified relay subscriptions are preserved. Direct delivery is opt-in. Review queued sends before changing a channel provider.

Stop scheduled work and disable direct delivery and external relays before replacing a module build. Pause marketing campaigns and turn off one-time reminders. Back up the database, code, configuration and Magento encryption keys together. Replace the module directory with the clean release, run the installation commands and review permissions, retained queues, published revisions, suppressions and budgets before resuming. The upgrade from 1.0.0-rc.1 adds two guest series tables, delivery variant and return fields, and two reporting indexes. Existing marketing templates continue to work. Review the new inventory rule, the bundled product summary and the three operations permissions before reactivating workers. Existing email steps use their original templates without a split until a new revision is published. Upgrading from the alpha keeps registered reminder state and adds guest recovery, campaign and channel tables. No historic address import runs on upgrade.

For a temporary stop, keep the module installed and use its controls. **Keep coupon guards in place while recovery codes exist.** Invalidate live recovery coupons or disable their dedicated sales rules before disabling or removing the module. Running declarative schema upgrades with a disabled module can remove data. Preserve suppression records and reconcile provider acceptances made since a snapshot before restarting a restored queue. Roll back using a matching code, schema, configuration and key snapshot, then recheck the status report with workers stopped.

The [changelog](CHANGELOG.md) and [acceptance record](docs/Acceptance.md) describe verified behavior and the remaining deployment checks. The source is distributed under the [MIT license](LICENSE).
