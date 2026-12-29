# Verified guest recovery

The cart offers **Remind me later** only for an eligible guest cart when both one-time reminders and the guest option are enabled. Checkout offers a link back to the cart. The module does not collect checkout keystrokes. Preview displays a notice without a guest email field. Live requires the shopper to provide an email address and check an explicit request box. If Magento already has an address on the cart, it must match.

## What the shopper receives

- An inbox verification link valid for 24 hours. Confirming it schedules one reminder after the configured delay. A new persisted quote update moves the deadline. The reminder expires 14 days after verification. A change to the original selections, owner, address, store or checkout state can close the request.
- A new review link valid for seven days after the worker claims the reminder. The shopper must open it while signed out. Magento checks the source quote and selections, rebuilds each line against the current store catalog, and checks requested quantities with MSI. Prices are current indicative merchandise prices. Final discounts, item combinations, taxes, shipping and totals are calculated by Magento.
- Both emails include a link and manual code to erase retained guest requests for that address and permanently block new guest requests. The action requires a matching retained record in the originating view. The original cart owner can cancel a pending request from the cart. Cancellation removes that request only.

Guest codes are sent in the URL fragment and entered into the page locally. A GET cannot confirm, erase or restore. All choices use POST. Opening a guest link does not sign in a customer. Keep the page free of third-party recording and analytics scripts that can read fragments or form fields. Exclude recovery pages and API request bodies from caching, link rewriting and diagnostic capture. Users without scripts can paste the code from the email.

## Restore choices

| Choice | Result |
| --- | --- |
| Keep | Consume the return grant without changing the existing cart. This is the only choice if the original cart is already open or all lines are unavailable. |
| Add to my current cart | Add available items to the current guest cart. Magento merges matching lines and checks the combined quantities. Existing guest cart data stays with that cart. |
| Replace or restore | Create a fresh guest cart and switch to it after saving. The original and previous carts are not overwritten. No customer, address, payment or coupon data is copied from the source. |

The shopper sees unavailable items, changed prices and options requiring re-selection before committing. The proof covers the reviewed lines, prices, currency, choices, source grant and destination selections. If those inputs change, the action fails and the shopper can review again. Successful choices consume the grant once.

Supported lines include simple, virtual, configurable, bundle and downloadable products plus catalog choice options. Only numeric catalog selections are reconstructed. Free text, uploads and unsupported custom requests need manual re-entry. The source scan accepts at most 250 item rows including children. The original Magento quote must still exist and remain active. Quote cleanup can shorten a link's lifetime.

## Data and limits

A request stores the quote and store IDs, a keyed recipient fingerprint, a selection fingerprint, consent and verification timing, delay, status and digests of action codes. Magento encrypts the address while it is required for delivery. A claimed handoff clears it. Expired requests and request counters are removed in bounded cron batches. A permanent guest block stores a keyed email fingerprint. Keep the original Magento encryption key when appending new keys.

Verification limits are ten requests per source IP per fixed UTC hour and three per quote and per address per fixed UTC day. Repeated attempts count against limits. The IP and email are represented by keyed counters. Use trusted proxy configuration and additional edge limits appropriate to the deployment. Throttled and suppressed requests receive the same public acknowledgment as accepted requests.
