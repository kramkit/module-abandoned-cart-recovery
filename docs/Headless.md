# Headless storefronts

Use HTTPS and the original store view throughout the flow. The REST operation is `POST /rest/default/V1/kramkit/recovery` for the default store. GraphQL uses `POST /graphql` with the Magento Store header. Pass a customer bearer token only for account operations. Guest actions require anonymous access. Use a masked guest cart ID, never a numeric quote ID. Keep all codes and proofs out of analytics, URLs, application logs and persistent browser storage.

Use the string operation names below. REST accepts `cartId` and GraphQL uses `cart_id`. Results use `cart_id` in both APIs. Optional inputs are `email`, `consent` (boolean), `minutes` (integer), `code` and `proof`. Omit unused inputs. The server resolves identity, campaign eligibility and store scope.

| Operation | Input and expected result |
| --- | --- |
| guest_options | Send the mask of a nonempty guest cart. Read status and delay. Offer email collection only for request. Preview collects no address. |
| request | Send the mask, email, current delay as minutes and explicit consent set to true. Received acknowledges the request without disclosing whether mail was accepted. |
| cancel | Supply the current guest cart mask to remove a pending verification or reminder. |
| confirm | Send the verification code after an explicit shopper action. |
| review | Send the return code and optional mask of the current destination. Display all returned lines, states, currency, current count and choices. Preserve the proof only for that review. |
| keep, merge, replace | Submit a returned choice, the same return code, proof and identical destination mask if used. Update the storefront cart from the returned mask after restoration. Keep leaves the existing cart unchanged. |
| stop | Send the erasure code after explicit confirmation. Future guest requests for this email are blocked. |
| service_options | Use the authenticated customer's active cart. Display the delay and the returned request, preview, cancel or unavailable state. |
| service_change | Send the current service proof. Require explicit consent for request and preview. The signed offer determines the action. |
| marketing_options | Display the current allow or withdraw action and consent version. Do not offer re-enrollment when permanent is true. |
| allow, withdraw | Send the current marketing proof for the authenticated account. Allow requires explicit consent to cart follow-ups and offers by email and separately enabled channels. |

A guest options request in REST uses this shape.

~~~json
{"operation":"guest_options","cartId":"MASK_FROM_MAGENTO"}
~~~

Use variables for GraphQL inputs. A review can be requested as follows.

~~~graphql
mutation ReviewCart($input: KramKitRecoveryInput!) {
  kramkitCartRecovery(input: $input) {
    status proof current_count currency same_cart choices
    lines { name variant qty price state }
  }
}
~~~

~~~json
{"input":{"operation":"review","code":"CODE_FROM_EMAIL","cart_id":"CURRENT_GUEST_MASK"}}
~~~

For a resilient fresh-cart restore, create an empty guest cart through Magento first and retain its mask. Review against this empty mask and choose `merge` after the shopper confirms. This adds the reviewed items to the known empty destination. If the response is lost, reload that masked cart. A plain `replace` creates a new mask that is only returned in the successful response. A consumed grant can never be exchanged again for access to that cart.

Use the returned line states `available`, `repriced`, `reselect` and `unavailable`. Show the quantity and current unit price for available or repriced lines and explain that other lines will be skipped. Escape names and variant labels. A changed cart or stale proof requires another review. Never retry a successful choice automatically. A marketing opt-in never replaces a one-time reminder or channel verification.

The standard templates link to Magento's storefront. To implement a separate UI, route the guest page on the same store domain, read and immediately remove the confirmation, review or stop fragment, and require explicit submission. Keep signed-in returns and campaign unsubscribe links on the Magento routes unless your storefront delegates to those controllers.
