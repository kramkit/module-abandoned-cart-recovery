# Changelog

## 1.1.0-rc.4 · 2026-12-30

- Separate Web Push signing and encryption dependencies from Magento’s JWT packages. Use Spomky-Labs Web Push with its Lcobucci JWT provider.
- Preserve existing VAPID keys, browser subscriptions, the AES128GCM payload format, and the configured endpoint and delivery limits. Complete the browser delivery preflight before enabling the changed adapter.

## 1.1.0-rc.3 · 2026-12-30

- Public release candidate for evaluation in an isolated Magento store. Review platform dependency advisories with security checks enabled before installation.
- Added direct Twilio SMS, WhatsApp Cloud API, Firebase HTTP v1 and browser Web Push delivery, with encrypted credentials, per-store configuration and channel spending limits.
- Added redacted provider diagnostics and browser permission handling for dismissed prompts, existing grants and consent withdrawal.
- Preserved the relay provider for queued jobs during the upgrade from 1.0.0 and added the provider column to the Magento schema whitelist.
- Verified real Web Push and Firebase delivery with a controlled Chrome client. SMS and WhatsApp passed simulated dispatch checks. Live handset tests are deferred until provider access and controlled recipients are available. See the [channel preflight](README.md#channel-preflight) and [acceptance record](docs/Acceptance.md).

## 1.1.0-rc.2

- Added redacted dispatch reasons for Twilio sender and recipient restrictions, WhatsApp test recipient and template errors, provider access failures and message size limits. Operators can see suggested fixes in the channel review and operations views.
- Distinguished a dismissed notification prompt from a blocked site permission. A browser that has already granted permission skips the redundant prompt. Withdrawing consent during registration stops enrollment and removes a newly created subscription.
- Verified real Web Push and Firebase HTTP v1 deliveries in Chrome. See [acceptance results](docs/Acceptance.md) for regression coverage and the remaining SMS and WhatsApp checks.

## 1.1.0-rc.1

- Configure direct Twilio SMS, WhatsApp Cloud API and Firebase Cloud Messaging HTTP v1 delivery per store view. Web Push uses a built-in browser subscription form, notification worker and encrypted VAPID keys generated in Admin.
- Added local configuration checks, WhatsApp template URL prefixes, encrypted provider credentials and provider details for failed attempts. Existing relay configurations and the signed feedback contract remain available.
- Apply verified consent, sender identity, spending limits, quiet hours and uncertain handoff handling to direct sends. Retire expired push subscriptions and honor Twilio recipient opt-out rejections.
- Install the Web Push dependency and apply the additive channel job schema change. See [channel setup](docs/Channels.md) and [acceptance](docs/Acceptance.md). Real provider and device acceptance remains pending.

## 1.0.0

- Added separately verified guest marketing with up to four messages, per-step templates, cross-device cart review and a frequency limit shared with account campaigns.
- Added current product and stock checks, escaped item summaries with variant, quantity and price, optional merchant-curated cross-sells and a stricter all-items-available rule.
- Added optional A/B templates with seed checks for both versions and authenticated return counts by message, step and revision.
- Added a store-view operations dashboard with five queues, cron history, decision filters, permission-controlled CSV export, address suppression and campaign outcomes by currency.
- Added optional one-click marketing unsubscribe headers and an independently signed HTTPS POST action. Outbound DKIM configuration remains the merchant's responsibility.
- Aligned the first matching step, its delay and consent timing with audience preview. Rechecked inventory and content at handoff, and excluded active checkout, later purchases and earlier guest series on the same quote.
- See the [acceptance matrix](docs/Acceptance.md) for the qualified environment and merchant deployment checks.

## 1.0.0-rc.1

- Added verified guest reminders with explicit requests, bounded retention, suppression, email fragment handling, one-use return grants and a current catalog review.
- Added native keep, merge and replace actions, including option validation, partial recovery, inventory checks and concurrency protection.
- Added permissioned campaigns with presets, store-view rules, branching, versioned choices, seed testing, audience comparison, publishing, pausing, quiet hours and cross-store frequency limits.
- Added persistent holdout and incentive assignments, native single-use recovery coupons, budget and margin controls, verified returns and contribution estimates with confidence intervals.
- Added REST and GraphQL actions, passive checkout links, Hyvä support, optional KramKit integrations and a merchant-operated relay protocol for separately verified SMS, WhatsApp and push destinations.
- Added guest and campaign status reporting, signed feedback, bounded worker batches, stale handoff review, earlier exclusion of ineligible carts and indexed sampling by last update.
- Added mixed-catalog, offline order, mobile layout, queue volume and retry safety checks. See [acceptance results](docs/Acceptance.md) for the tested combinations and limits.

## 0.1.0-alpha.1

- Added a store-view inactivity comparison, exclusion reasons and aggregate request statuses in Admin and the read-only CLI.
- Added signed-in, one-time cart reminders with cancellation, a dry run, configurable delay and a Magento email template.
- Added bounded processing and cleanup, final eligibility checks, a unique quote claim, and a separate state for uncertain transport outcomes.
- Added unit and disposable Magento checks for policy, configuration, storefront, mail rendering, data removal and competing workers.

This initial build covered signed-in one-time reminders.
