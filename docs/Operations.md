# Cart recovery operations

Open **Marketing → Communications → Cart Recovery Operations** and choose a storefront view. Grant **View Cart Recovery Operations** to read the dashboard. Grant **Export Cart Recovery Decisions** for CSV downloads and **Manage Cart Recovery Email Suppressions** for address lookup and blocking. Each action also requires dashboard access. Magento Open Source role permissions apply across store views.

## Queues and cron

The queue table shows current waiting and in-flight records for the selected store view. **Due Now** counts waiting records whose saved due time has arrived. The oldest due age starts at that saved time. Unverified guest requests wait for a shopper and are outside the guest worker queues. Account campaign enrollment and verified guest marketing series have separate queues. The channel queue includes verification and campaign dispatches. One account campaign may be represented in both its campaign queue and the channel queue as handoff accounting progresses.

The five jobs run each minute in Magento's default cron group. Cron history is installation-wide and uses up to 24 hours of retained records. The dashboard highlights an errored or missed latest scheduled attempt, a run still marked in progress after five minutes, or the absence of a recent successful finish. A Magento cron success shows that the job returned. Individual records can still be due or have failed.

Check the installation's Magento cron setup when the queue ages increase and the last successful finish is stale. For an uncertain handoff, reconcile acceptance with the relevant transport or provider. The dashboard provides no resend action. A provider can complete a handoff it already accepted.

## Campaign outcomes by assignment date

Choose up to 31 inclusive UTC calendar days. The selected dates filter initial account campaign assignments across all revisions in the store view. Each stage counts assignments once in their enrollment currency. Configured store currencies remain visible with zero counts. These are operational indicators of observed events. The randomized comparisons and contribution measures are in [Recovery campaign economics](Economics.md). Inspect [verified guest marketing series](Guest-Series.md) in the queue and decisions sections.

| Stage | Count |
| --- | --- |
| Assigned | Retained campaign assignments, including holdouts, in the chosen date range. |
| Submitted | Assigned recipients with a confirmed first transport submission in the assignment window. |
| Verified return | Submitted recipients whose authenticated return was recorded after submission, within the assignment window. |
| Ordered after return | Verified-return recipients with at least one non-canceled order after the return in the same store view, account and currency and within the assignment window. The order can be from a different quote. |

Each ratio uses the immediately preceding stage as its denominator and shows when that denominator is zero. The time window starts at the assignment timestamp and ends just before its saved expiry. It can extend beyond the selected assignment dates. The report observes qualifying events recorded by the time it loads, including those from open windows. Later events, order cancellations and recipient deletion can change the counts.

## Retained decisions and download

Choose a decision type and status. The date range uses the initial request time for account reminders, guest reminders and guest marketing series, enrollment time for account campaigns, claim time for handoffs and last update time for channel dispatches. The rows display the current stored status. Guest records have no separate last-update timestamp. Refresh the page to see new transitions.

The dashboard and CSV each show up to 500 matching rows, newest first. The CSV includes the applied store and decision type in its rows and identifies the store, decision type and date range in the filename. A filename ending in `-first-500.csv` indicates that more matches exist. Narrow the dates or status to inspect a smaller set. Retention remains specific to each worker. References identify rows within the report and cannot be used as recovery links. The report and download exclude recipient addresses, customer and cart identifiers, raw codes, payloads and cron messages.

## Email suppression

Enter an address in **Email Suppressions**, select **Look Up Suppression** and apply it. This checks saved address-level blocks without returning the address or exposing a customer record. A saved shopper guest-request block can exist separately from the service email block. The lookup describes saved blocks. Eligibility also depends on current permissions, store settings and any account-specific or provider controls.

Select the appropriate block and confirm the permanent action before submitting.

| Action | Effect across store views |
| --- | --- |
| Record Hard Bounce | Blocks native marketing email and one-time email for signed-in and guest requests for that address. |
| Permanently Stop Requested Email | Blocks one-time email, including guest request verification, for that address. Campaign marketing permissions follow their own controls. |
| Permanently Stop Cart Marketing | Blocks native campaign email and campaign enrollment for that address, including verified guest marketing. Permanently suppresses marketing channels and queued channel work for matching current Magento accounts. Requested email follows its separate controls. |

These controls record address fingerprints and apply to future Magento handoffs. Guest marketing return links also check current suppression. Existing service return grants follow the guest recovery rules. External platform owners must honor the corresponding stop in their own systems. The dashboard has no automatic unblock. Repeating the same block leaves the existing suppression in place.

## Disposable verification

Stop cron and consumers on a disposable Magento installation with the module enabled and the declarative schema applied. Run from the Magento root.

~~~sh
REMINDER_TEST_STORE=disposable php app/code/KramKit/AbandonedCartRecovery/Test/Integration/Operations.php
~~~

The fixture requires empty customer, order and recovery tables. It creates synthetic accounts, queues, cron rows, assignments, order records and a second store view. It deletes its fixtures after the check and does not contact any provider.
