# Recovery channels

Configure delivery under **Stores → Configuration → KramKit → Abandoned Cart Recovery**. Select a store view. **SMS Recovery**, **WhatsApp Recovery** and **Push Recovery** each have a **Delivery Provider** selector. All three start off. Magento email uses the store mail transport independently.

| Provider | Enter in Magento | Shopper destination |
| --- | --- | --- |
| Twilio SMS | Account SID, Auth Token and sender number | International phone number |
| WhatsApp Cloud API | Phone number ID, access token, API version, approved templates, language and button prefixes | International phone number |
| Firebase Cloud Messaging (app) | Project ID, service account email and private key | Registration token from the merchant's FCM client |
| Web Push (browser) | VAPID contact and key generation choice | A subscription created on the account page in a supported browser |
| Magento via HTTPS Relay | Optional merchant endpoint and two signing secrets | Phone number or merchant app registration code |
| External Platform | Configure the platform separately | Magento stops local marketing for this channel |

## Direct delivery

Magento sends directly to the selected service through its channel cron worker. No KramKit account, KramKit server or relay credentials are required. Leave the relay URL and signing secrets empty for a direct-only installation. One provider owns each channel in a store view. Firebase and browser Web Push are alternatives for the same Push step. A missing or invalid configuration closes that channel without switching providers.

1. Install the [dependencies](../composer.json) as described in the [installation guide](../README.md). Use a secure storefront and enable the Magento cron schedule. Allow outbound HTTPS on port 443 to the selected services and DNS resolution of public addresses. Redirects and outbound proxies are disabled.
2. In **Channel Settings and Optional HTTPS Relay**, set **Provider Calls per Minute** at Default Config. The rolling limit and cooldown are shared across stores using the same provider account, project, Web Push key or relay hostname. Set per-channel daily attempts, cost units and budget. Verification and retry attempts count against the UTC-day limits. Units measure attempts and do not guarantee a maximum invoice. A long SMS can cost multiple segments.
3. Choose a provider below and save. **Saved Channel Settings** shows each store view's local configuration status and the two storefront URL prefixes for WhatsApp. It makes no test call. Admin-saved provider tokens, the Firebase private key and the VAPID pair use Magento encrypted configuration. Back up the Magento encryption keys securely. Never paste these values into logs, tickets or storefront markup.
4. Sign in as a test customer and open **My Account → Manage cart notification channels**. Explicitly agree to the channel and request the code. The request queues a real verification message when connected to a real service. Test on controlled recipients. The code expires after 15 minutes and accepts five incorrect attempts. A shopper may request three codes per UTC day across channels. Each channel destination also has a three-request limit. A pending request has a two-minute cooldown.
5. Verify the code and separately grant cart marketing consent. Publish a [campaign](Campaigns.md) with a matching step in a test store. Verify the message, both links, withdrawal, expired credentials and provider rate limits. Review failed attempts in **Marketing → Cart Recovery Channel Dispatches**. Monitor provider delivery and suppression records before enabling a production campaign.

The worker rechecks campaign, cart, customer, permission, opt-out and route before each handoff. Changing the sender number, Twilio account, WhatsApp phone number ID, Firebase project, Web Push public key or relay URL requires matching verification for that route. Rotating an API token with the same sender preserves verification. One active destination is stored per customer, store view and channel. Starting verification for a new destination replaces the previous one. Guest contact details and quote phone numbers never enroll a shopper.

### Twilio SMS

Use an SMS-capable Twilio number and international numbers beginning with `+`. Obtain the Account SID and Auth Token for that sender. The module sends a branded verification message or a localized reminder containing the cart link and unsubscribe link. Both include STOP instructions. Check destination restrictions and complete any required sender registration with Twilio. Keep provider opt-out filtering enabled. A Twilio rejection with code 21610 blocks that destination locally. The module does not poll incoming messages or import the provider's existing opt-out list. See [Twilio Messaging](https://www.twilio.com/docs/messaging/api/message-resource).

The [Twilio SMS trial](https://www.twilio.com/docs/usage/trials/try-out-sms) accepts a fixed set of message bodies. A sample sent from that trial can confirm the handset is reachable. It cannot verify a custom Magento code or the two signed links. [Twilio test credentials](https://www.twilio.com/docs/iam/test-credentials) simulate submission without contacting a device. For end-to-end acceptance, use an authorized account that permits custom bodies and a controlled, eligible number. Check the sender, account restrictions and recipient verification if Twilio returns [21606](https://www.twilio.com/docs/api/errors/21606) or [21608](https://www.twilio.com/docs/api/errors/21608).

### WhatsApp Cloud API

Use a Meta business phone number ID, a system user token with messaging access, and a supported Graph API version in the form `vNN.0`. Set the exact language of both approved templates, for example `en_US`. Use the same WhatsApp business account that owns the templates.

- Create an [authentication template](https://developers.facebook.com/documentation/business-messaging/whatsapp/templates/authentication-templates/copy-code-button-authentication-templates) with a copy-code button at index 0. The verification code fills both the body and the button.
- Create a marketing template with one positional body variable for the localized cart reminder. Use two [dynamic URL buttons](https://developers.facebook.com/documentation/business-messaging/whatsapp/templates/components#url-buttons). Button 0 opens the cart and button 1 opens the unsubscribe confirmation. Copy the two prefixes from **Saved Channel Settings** into Magento exactly as displayed, including any store code and the final `token=`. In Meta alone, append `{{1}}` to each prefix. Submit the template for approval and enter the two approved template names in Magento.
- At dispatch, the module checks both generated storefront URLs against the saved prefixes and passes only each signed token to its button. A changed public URL requires the corresponding template and prefix updates. Keep the body parameter at most 900 characters on a single line. Review provider-side user blocks and opt-outs before each launch.

For the [Meta test number](https://developers.facebook.com/documentation/business-messaging/whatsapp/get-started), add an opted-in test phone under API Setup and verify it. A generic sample verifies the connection only. Exercise the approved authentication and marketing templates separately. Review the [Cloud API error codes](https://developers.facebook.com/documentation/business-messaging/whatsapp/support/error-codes) if the recipient is missing from the test list (131030), a localized template is unavailable (132001) or the variable count or format is invalid (132000 or 132012).

### Firebase Cloud Messaging

Enable the [FCM HTTP v1 API](https://firebase.google.com/docs/cloud-messaging/send/v1-api) and grant the service account permission to send to the target project. Enter the project ID, `client_email` and the value of `private_key` from the service account JSON. Keep the literal `\n` separators on one line and omit the surrounding quotes. The module signs a short-lived OAuth assertion and caches only the active access token in process memory.

The merchant app registers its installation with FCM and must provide the current registration token to the shopper. A project ID, Firebase API key or device ID cannot replace that registration token. The module sends a notification plus string data. Verification includes `purpose` and `code`. Campaigns include `purpose`, `return_url` and `unsubscribe_url`. Handle foreground messages and tap actions in the app and restrict navigation to the merchant storefront. Renew enrollment when the token changes. An FCM UNREGISTERED result retires the matching subscription. For a browser-only shop use Web Push.

### Web Push

Set a VAPID contact such as `mailto:notifications@example.com`. Choose **Generate keys on save** and save once. Keep the existing pair on later saves. Replacing it requires new shopper subscriptions. No Firebase project, external JavaScript SDK or custom app is needed for this option.

The account form requests [notification permission and a push subscription](https://developer.mozilla.org/en-US/docs/Web/API/PushManager/subscribe) after an explicit action. The store serves its notification worker from `cartrecovery/channel/notifications/site/<store_id>/` on the storefront origin. Allow that route without redirects, JavaScript rewriting or bot challenges. The worker's scope stays under its notification URL. It has no checkout or page fetch handler. Supported destinations are constrained to known browser push paths for FCM, Mozilla, Apple and Windows. Browser and OS policies may restrict notifications.

The worker displays the verification code, then opens a same-origin cart link when the shopper taps a campaign notification. The optional unsubscribe action opens the confirmation page on browsers that support notification actions. Shoppers can always withdraw in their account. Browser permission is controlled separately in the browser. An expired push endpoint retires only the corresponding permission revision.

### Operator diagnostics

**Cart Recovery Channel Dispatches** and **Cart Recovery Operations** show the remedy for known recipient, sender, template, credential and payload size failures. Only predefined local reasons are stored. The views never copy provider error text, request headers, trace IDs, credentials, phone numbers or tokens. A test number that is missing from the provider list retains its local permission. An explicit Twilio STOP rejection blocks it. Reviewing an attempt never resends it.

For Web Push, a dismissed browser prompt and a blocked site permission have different recovery instructions. When a prompt is dismissed the shopper can try again. A blocked permission must be changed in the browser. Browser permission alone cannot enroll a shopper without a separate choice on the account page.

### Delivery status

A successful direct submission records provider acceptance. It does not prove that the device displayed the message. Direct providers do not use the relay feedback endpoint. Review final delivery, billing, inbound replies and provider-side suppressions in the corresponding provider console. The worker retries explicit rate limits up to three total attempts subject to expiry and budget. Uncertain handoffs go to review without an automatic repeat. No response bodies, raw tokens or destinations are displayed in channel review.

## Optional HTTPS relay

Choose **Magento via HTTPS Relay** for a channel that uses an existing merchant-operated relay. Under **Channel Settings and Optional HTTPS Relay**, enter a public HTTPS hostname on port 443 with an optional path. Set distinct outbound and feedback signing secrets of 32 to 256 printable ASCII characters each. Keep secrets out of URLs. A relay-based push enrollment uses a registration code from the merchant app. The relay must map that code to its device. The direct-provider fields are unused for this route.

## Relay contract

Magento sends an HTTPS POST to the configured endpoint with `Content-Type: application/json`, `Idempotency-Key`, `X-KramKit-Timestamp` and `X-KramKit-Signature`. The timestamp is the Unix time in seconds. The signature uses the literal prefix `sha256=` followed by lowercase HMAC-SHA-256 hex. Sign these exact bytes with the outbound secret, using literal newlines between fields and preserving the raw body.

~~~text
kramkit-recovery-v1
dispatch
<timestamp>
<raw JSON body>
~~~

The relay must validate the timestamp, signature, allowed store and channel, and dispatch ID. The `Idempotency-Key` header equals the body's `dispatch_id`. The relay must use it to deduplicate before any provider handoff and return the original success response for a previously accepted ID. The signed body remains the same across a safe retry. The timestamp and signature are regenerated on each attempt.

Both payloads include an integer `version` of 1, the 64-character `dispatch_id`, integer `store_id`, the `channel` (`sms`, `whatsapp` or `push`), the `purpose`, and the `destination`. Phone destinations use international E.164 format. Push uses the merchant app's opaque registration code. Verification payloads have purpose `verification` and a `code`. Deliver that code to the destination as a verification message. Campaign payloads have purpose `campaign` and fields `text`, `return_url` and `unsubscribe_url`. Render the localized text and both URLs in the delivered message, subject to the provider's template and messaging requirements. Keep payload data and authentication headers out of relay logs.

- **2xx** acknowledges provider handoff. Signed feedback records the later outcome. Return 2xx only after the relay has durably accepted responsibility for deduplicated provider handoff.
- **429** guarantees that this attempt did not reach the provider. Return a valid `Retry-After` header in seconds or as an HTTP date. Magento observes a minimum 60-second pause, up to three attempts and the original job expiry. The same idempotency key is reused. Configure merchant quotas below hard provider ceilings.
- **Other definitive 4xx** fail the dispatch. HTTP 408, 409 and 425, any 3xx or 5xx, and unconfirmed transport results go to review. Magento never follows relay redirects or automatically repeats an uncertain attempt.

The outbound client resolves a public address and pins it for the request, validates the relay's TLS identity and uses short timeouts. The connected relay must implement its own provider-specific credentials, message templates, opt-outs, billing and receiver security. Channel cost caps reserve a fixed configured number of units per attempted request, including verification and retries. A cost cap limits Magento attempts. It does not reconcile provider invoices or model per-message segmentation.

## Signed feedback

POST HTTPS JSON to `cartrecovery/channel/feedback` using the same store view's storefront URL. The following example records a hard bounce.

~~~json
{"store_id":1,"dispatch_id":"a41db50eae429f7b33045a944fae34d04962056296373f098ef51a82f24e76bf","event_id":"relay-202","status":"hard_bounce"}
~~~

Sign the exact body with the separate feedback secret using the same algorithm and header names. Replace `dispatch` with `feedback` in the signed bytes. Sign each submission within five minutes of the receiving clock. Event IDs may contain up to 128 ASCII letters, digits, dots, underscores, colons or hyphens. A retry of an event uses the same event ID and exact body, a fresh timestamp and signature. The module handles the following outcomes.

| Status | Result |
| --- | --- |
| `delivered` | Confirms delivery of that dispatch. |
| `hard_bounce` | Records a hard bounce and suppresses that channel destination across store views. |
| `opt_out` | Permanently suppresses the shopper on that channel across stores and suppresses the destination. |
| `suppressed` | Suppresses the channel destination. |
| `failed` | Records a failed dispatch for review. |

An applied event and a consistent duplicate both return 204. Unauthorized, stale, cross-store, malformed, unknown and conflicting feedback is rejected. Authenticate feedback independently of browser sessions. Feedback can update a known attempt during its retained history. The relay remains responsible for honoring opt-outs received after that history expires and for stopping any request it already accepted.

For a native Magento email transport or ESP connected through a trusted local adapter, use `Model\Channel\Gateway::blockEmail($address, $reason)` to record `hard_bounce`, `opt_out` or `suppressed`. Hard bounces also suspend individually requested service email to that address. Use the private signing protocol only for outcomes referencing existing relay dispatches.

## Review and data retention

In **Marketing → Cart Recovery Channel Dispatches**, select the store view and inspect failed, uncertain and bounced attempts. Give review operators the **Review Cart Recovery Channel Dispatches** permission. For a relay dispatch, match the dispatch ID with the relay's history. For a direct dispatch, check the provider at the indicated time. Marking a row reviewed records the review time. It never sends another message. A process interrupted after claiming a request becomes uncertain for review.

Pending message and challenge payloads are encrypted, then erased when a request closes or permission is withdrawn. Verified destinations are encrypted in the account's channel permission. Expired challenges are removed, and terminal dispatch and feedback history is retained for 30 days. A customer's Magento account deletion removes its permissions and channel dispatch history through database relations. Keyed suppression fingerprints remain to honor opt-outs without storing the original email or destination there.

## Optional KramKit modules

- **Cookie Consent** can supply an additional Marketing consent gate. Select **Require KramKit Marketing Cookie Consent** to demand a valid receipt at channel opt-in, confirmation and dispatch. If the consent module or receipt is unavailable, that enrollment or dispatch is denied. Keep explicit channel permission and browser consent separate.
- **Webhooks** can publish redacted status telemetry. Select **Publish KramKit Webhooks Status** in the store view. In KramKit Webhooks, bind the Magento event `kramkit_recovery_channel_status` to a topic using `store_id` as the store path. Allow only `channel = channel : string` and `status = status : string`. Start in Observe Only, check the event payload and configure the approved destination before queuing delivery. Telemetry is optional and never drives delivery or suppression.
- **Email Templates** augments the native Magento email workflow. Configure a compatible transactional template in the recovery email settings and keep the recovery variables used by the standard template. KramKit Email Templates can coexist with the native transport. SMS, WhatsApp and push use separate provider or relay payloads.

## Disposable verification

From the disposable Magento root after installing the module schema, run the integration script with background consumers stopped.

~~~sh
export REMINDER_TEST_STORE=disposable
module=app/code/KramKit/AbandonedCartRecovery
php "$module/Test/Integration/DirectAdmin.php"
php "$module/Test/Integration/Channels.php"
php "$module/Test/Integration/PushStorefront.php"
node --test "$module/Test/Frontend/BrowserPush.test.cjs"
~~~

The checks use an in-memory HTTP transport, synthetic shoppers, no channel overrides and empty channel tables. No provider request leaves the test environment.
