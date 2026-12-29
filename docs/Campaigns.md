# Permissioned cart campaigns

Campaigns are managed in **Marketing → Communications → Cart Campaigns**. Assign the **Manage Cart Campaigns** permission to the admin roles that can create, test, publish, or pause campaigns. Select the store view before opening a campaign. Its store view stays fixed after creation. Stores begin with no published campaigns. The **Off**, **Preview**, and **Live** modes under Stores Configuration control one-time reminders. A published marketing campaign runs on its own settings and can be stopped from its campaign page.

## Create and publish

1. Create a single-email or two-email campaign. The presets begin with at least two hours of inactivity. Configure the sender identity, quiet hours, frequency limit, holdout percentage, and attribution window for the selected store view.
2. Add optional conditions for website, customer group, products, categories, item quantity, currency, and cart subtotal. Each list matches any of its IDs. All populated conditions must match. Product conditions include parent and child quote items. Category conditions include the categories directly assigned to those products. Subtotal limits are inclusive and use the quote currency.
3. Set the active steps, their conditions, minimum delays, and destinations. A matching step sends through its selected channel and follows the successful-contact branch. An unmatched step follows its other branch. Both branches can end or move to a later active step. A channel suppression or failed or ambiguous handoff ends the series. If the cart changes or quiet hours begin while a message is being prepared, the worker can defer the same unsent step. An eligible delayed coupon can be attached to a follow-up email if the store's incentive controls allow it.
4. Save the campaign. Compare the draft with the last published rule set and inspect each reason on the most recent 500 carts in the store view. The comparison includes current permission, account status, cart eligibility, quiet hours, and frequency. It shows current qualification. A live enrollment also requires cart activity or permission after publication, sufficient inactivity, and no prior marketing series for that quote.
5. Send the seed test to an inbox you control. Each configured email step is tested. Verify rendering, link placement, sender, and language. Seed links use synthetic values. When a series only uses phone or push channels, the seed uses the default email template. Confirm that you reviewed the comparison and received the seed messages, then publish. The comparison expires after one hour and the seed handoff after 24 hours.
6. Pause the campaign to stop future handoffs. Changing saved settings also retires the active revision. Review and test the current revision to publish again. Previously enrolled quotes keep their series markers.

Each store view uses Magento's email sender, template directives, timezone, and translations. The two bundled templates can serve as a base for storefront translations or distinct Magento Admin templates. Custom templates must link to both `cart_url` and `unsubscribe_url`. If a coupon is issued, the template must show it. Configure secure storefront URLs for every sending store view. Relay channels require separate endpoint verification and an independently configured channel owner.

## Compare email templates

Choose **Template B** on an email step to run a 50/50 test. Use a different template from the primary one. Magento sends each version to the seed inbox for review. A stable assignment based on the recipient, campaign revision and step selects one version for each eligible contact. Retrying an unsent preparation preserves this choice. Holdouts receive neither version. Counts can differ even when the probability is equal.

In **Contact history by step**, compare authenticated returns with submitted messages for each arm of the same revision and step. The first authenticated use of a submitted link inside the assignment window counts once for that message. Different links can record separate returns. The campaign outcome funnel counts the assignment once. Keep templates unchanged for the comparison and wait for comparable attribution windows. A small difference in return rates alone does not establish a winner or an increase in sales.

## Delivery timing and contents

The delay for the first matching step starts at the later of cart activity and consent. A skipped branch adds no waiting period. For subsequent steps, the last successful contact and latest persisted cart activity both limit delivery. An offer coupon requires a prior submission, even if a branch jumps directly to a later step. [Inventory and content checks](Catalog.md) also apply to custom email templates.

## Shopper permissions

The signed-in cart offers an explicit marketing opt-in once the store view has a campaign. The opt-in applies to cart marketing by email and any separately permitted phone or push channel. The shopper can withdraw permission in the cart. The module records the source, disclosure version, recipient fingerprint, store view, and successive choices. An account or address change requires matching current permission. A one-time reminder has its own request and never adds marketing permission.

The unsubscribe link opens a confirmation page. Confirming stops cart marketing for the recipient across store views and removes associated channel subscriptions. The link does not sign in the shopper. Permanent recipient suppression survives ordinary campaign changes. Preserve the first Magento encryption key across compatible rotations so stored recipient fingerprints and issued links remain valid.

A return link opens the cart through standard customer authentication. The module records a verified return only for a submitted campaign message, the matching account and store view, and the original consent revision. It opens the account's current native cart. The shopper reviews its current contents, prices, and product availability.

## One-click marketing unsubscribe

The **Enable one-click unsubscribe headers** option is off on installation. Before enabling it, verify that your public HTTPS storefront accepts a direct POST to the generated store URL without a redirect or a session. Configure your outbound provider to preserve and DKIM-sign both `List-Unsubscribe` and `List-Unsubscribe-Post` as specified by [RFC 8058](https://www.rfc-editor.org/rfc/rfc8058.html). Exclude these URLs from tracking rewrites and redact tokens in access logs. Test the message received in a mailbox, including the final DKIM signature.

Account marketing and verified guest follow-ups can carry the headers. Verification, seed and one-time request messages omit them. An accepted signed POST with `List-Unsubscribe=One-Click` returns HTTP 204, including on replay. The separately signed link in the body opens the normal confirmation page. Previously issued mailbox links continue to honor withdrawal if header emission is disabled.

## Delivery safeguards

Every step rechecks consent, the active campaign revision, cart age and rules, recipient identity, purchases on other quotes, channel ownership, and suppressions. A pending one-time request for the same account or a service reminder claim for the same quote takes priority. This also covers a quote that was used for a guest reminder before it became a signed-in cart. The current timezone controls quiet hours. A repeated or skipped hour is evaluated from the actual UTC instant. The strictest published seven-day limit is shared across channels and store views for a recipient. Overlapping measurement windows for the same recipient are excluded from new campaigns.

Open a saved campaign to see retained contact counts by revision, step, channel and outcome. History is pruned after 60 days. Campaign cron claims each delivery once before contact. Magento email transport acceptance and direct provider or relay acceptance are recorded separately from subscription or provider outcomes. A submitted email does not prove inbox delivery. An ambiguous handoff is preserved for review without automatic resending. Active sends already handed to a transport can complete after a shopper withdraws or a merchant pauses the campaign.

Use a fresh disposable store with background workers stopped to run the campaign integration checks from the Magento root.

```sh
REMINDER_TEST_STORE=disposable php app/code/KramKit/AbandonedCartRecovery/Test/Integration/Campaigns.php
```

The suite uses a local transport sink and exercises real Magento template rendering and database transitions.
