# Verified guest cart marketing

Enable **Abandoned Cart Recovery > Guest cart marketing > Allow verified guest follow-ups** for the desired store views. The guest marketing form appears on the HTTPS cart in Live mode when Magento owns marketing email and the cart has available items. A guest enters an address and checks a separate marketing permission for that cart. The first email asks the guest to confirm the request within 24 hours. Past guest activity, checkout addresses and one-time reminders never enroll a guest.

## Set a schedule

A guest can agree to one to four marketing follow-ups. The offer shows the configured number before the guest agrees. The default schedule is two messages when enabled. The third and fourth steps start at zero and add no contact. Set every unused trailing delay to zero. A skipped step followed by an enabled one makes the schedule invalid.

Configure the first delay from confirmation or the latest cart activity, whichever is later. Each subsequent delay applies after the preceding handoff and the most recent cart activity. Each active step accepts 15 to 10,080 minutes. Keep the sum below 14 days. A four-step schedule can use 120, 1440, 2880 and 4320 minutes. The separate seven-day frequency cap defaults to 3, accepts 1 to 4 and can defer a step beyond the remaining lifetime. Only increase it when the intended messaging policy permits it.

Quiet hours use the store timezone, including daylight-saving transitions. Campaign and guest marketing claims share the rolling seven-day contact calculation by address across stores. A published campaign with a lower cap takes precedence. Verification and one-time service emails have separate controls.

## Select an email for each step

Choose **Guest Cart Marketing** or **Guest Cart Marketing Follow-up** in the selector for each active step. For custom content, create an HTML template under **Marketing → Communications → Email Templates** by loading one of these two guest templates. Keep the review link using `{{var open_url|escape}}` and the unsubscribe link using `{{var unsubscribe_url|escape}}`. The rendered message must contain both links. Retain the visible `{{var code|escape}}` fallback and the escaped product list via `{{var cart_summary|raw}}`. The confirmation message stays separate and never uses a marketing template.

A missing or incompatible selected template prevents a new offer. Editing a selected custom template or changing the schedule invalidates the old series. New steps never extend an existing permission. Test each revision in a local mailbox before inviting shoppers.

## Return and withdrawal

The bundled marketing emails show eligible cart items and provide a code to review the cart while signed out. For a different browser, the guest can keep the current cart, merge available items or rebuild the earlier selection in a fresh cart. Only purchasable selections and quantities are transferred. Shipping, tax and discounts are calculated again. The restore action and inbox confirmation require an explicit form submission. Following a link alone keeps the cart and preferences as they were.

A guest can stop a pending series from its original cart or permanently unsubscribe from cart marketing using any series email. An active one-time guest reminder takes priority. Delivery also stops when the source cart changes, the address belongs to a registered account, a newer order exists for the address, the effective settings change, the email is suppressed, or the permission expires. Stopping via the active cart, unsubscribing and consuming a restore code end the series. A transport failure after a release claim ends the series and counts toward the rolling cap.

The encrypted address is retained while the series or its return link is available. A series expires within 14 days of confirmation. The periodic worker deletes expired rows and short-lived contact claims. A permanent unsubscribe keeps the existing shared address fingerprint for future suppression.
