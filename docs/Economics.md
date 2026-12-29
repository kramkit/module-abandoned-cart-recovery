# Recovery campaign economics

Open **Marketing → Communications → Recovery Campaign Economics** and select a store view, campaign, and revision. Configure campaign economics under **Stores → Configuration → KramKit → Abandoned Cart Recovery**.

Before enrollment, choose a holdout percentage and a 1–30-day outcome window in the campaign. In Campaign Economics, enter the smallest worthwhile increase in net merchandise contribution per eligible account. The report snapshots this amount for each enrollment currency when that campaign revision first assigns a recipient. Enter decimal amounts using up to two fractional digits. A new revision starts a new comparison once any existing recipient outcome window in that store view has closed.

## How the comparison works

Only accounts eligible for the independently permissioned marketing campaign can be assigned. An account keeps its assignment for that campaign revision. A second quote from that account cannot create a second assignment in a campaign revision. An open comparison window also precludes enrollment in another campaign or revision in that store view. Requested service reminders follow their own delivery rules.

The holdout receives no campaign messages. If the published revision includes a delayed coupon step, its marketing treatment is also randomized between the no-offer and offer groups. The offer group can receive a coupon after an earlier campaign submission and a due follow-up step when all coupon checks pass. Both treatment groups remain in their assigned group even if the shopper never receives a message or a coupon.

The report counts the account’s orders in the selected store view and enrollment currency throughout its outcome window, including orders from a different quote. Each order is counted once in each applicable comparison. Orders in other currencies have a separate excluded count. A comparison uses every assigned account with a complete outcome window, including accounts with no orders. Contact count is based on confirmed transport or provider submission. Verified return requires the authenticated recipient to open the campaign return route. Orders after contact and after verified return are observed sequences.

| Measure | Calculation |
| --- | --- |
| Net merchandise revenue | Order item subtotal excluding tax, less merchandise discounts, with tax compensation where applicable. Reduce partial cancellations in proportion to the canceled quantity. Subtract refunded merchandise using posted credit memo item amounts and exclude canceled orders. |
| Cost coverage | Share of retained merchandise lines with known positive historical unit cost. Convert base product cost into order currency using the rate recorded on the order. Treat zero or absent product costs as unknown. |
| Net contribution | Net merchandise revenue less cost of retained merchandise and configured costs of submitted campaign contacts. Contact costs use the enrollment currency. |
| Estimated effects | Difference in mean contribution per eligible account between randomized groups. The estimated marketing effect compares all treatment with holdout. The estimated incentive effect compares offer assignment with no-offer assignment. |

The report excludes shipping, sales tax, unallocated credit memo adjustments, payment charges and fulfillment costs. It reflects booked merchandise and updated refunds, so amounts can change after the observation window closes. Group totals include in-progress observations. Estimates use completed windows and approximate two-sided 95% Welch confidence intervals. An estimate requires complete cost coverage, at least 30 mature recipients per arm, observed variation and enough precision to detect the planned increase with approximately 80% power. A zero improvement target leaves the estimate disabled. Recipient erasure drops that account's assignment from the cohort.

## Native customer-specific coupons

Set a positive store view budget in the store’s base currency, a minimum margin percentage, and a lifetime of 1–168 hours. Keep codes matching `KKR-` and 32 hexadecimal digits reserved for this module. Use a Magento cart price rule with an active, auto-generated **Specific Coupon**, a positive **Fixed amount discount for whole cart**, **Discard subsequent rules** enabled, and no shipping discount, free shipping, quantity cap or discount step. Assign the rule to the correct website and customer groups. Enter its rule ID on a delayed email follow-up in the campaign. The first step can be used to send the initial message without an incentive.

Recovery codes are limited to the intended signed-in account, the issuing store view and its base currency while the campaign revision and original permission remain valid. A native quote with supported individually priced simple, virtual or downloadable items and recorded positive costs may use the code. The margin check uses merchandise subtotal after the full coupon face value. Complex product cost allocations and multishipping are ineligible for these coupons. A native automatic cart price rule cannot combine with a recovery coupon.

Each code has Magento usage limits of one globally and one per account. The module reserves its full face value before sending. Reserved and claimed value together must fit the store view budget across campaign revisions. Unused reservations are available again after expiration. Budget reporting shows the first checkout attempt that claimed a code, including an uncertain order result. A successful or ambiguous payment attempt consumes the code, and cancellation or refund leaves that claim charged against the budget. The offer expires at its configured lifetime or the outcome window end, whichever occurs first. Rule edits, campaign revision changes and withdrawn permission invalidate outstanding codes when checked.

A live checkout must pass the same recipient and margin checks against the converted order before Magento invokes payment. Inspect a failed or ambiguous checkout in Magento before issuing any replacement manually.

## Disposable acceptance

From a fresh Magento installation with this module enabled, its schema installed, and cron and consumers stopped, run `REMINDER_TEST_STORE=disposable php vendor/kramkit/module-abandoned-cart-recovery/Test/Integration/Economics.php`. Use the equivalent installed path when the module is under `app/code`. Fixtures are synthetic and the test does not call a payment provider.
