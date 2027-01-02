# `gamecore`: gift cards and the fallback for Robux, from the Nexus Shop API

Status: built and tested with faked answers. **Never tried with a real account.** The documentation was read on 2 January 2027 (version 1.12.3): https://nexus.amadeustech.dev/docs/api

**Three names that are easy to mix up:**

| Name | Who it is | In our code |
|---|---|---|
| **Nexus** | The Nexus Shop API of Amadeus Tech, `nexus.amadeustech.dev` | `gamecore`, `GameCore*`, `GAMECORE_*`, since 2 January 2027. The admin panel says "Nexus" |
| GameCore | The company of gamecore-api.tech. This code was first written for it | Nothing any more. A key of this company does not work here |
| The Nexus | `thenexus.store`, for MLBB | `nexus`, `TheNexus*`, `NEXUS_*` |

So the shop token of Nexus belongs in **`GAMECORE_API_KEY`**. In `NEXUS_API_KEY`, it would go to another company.

## 1. What it does

| Product | First supplier | Then |
|---|---|---|
| MLBB, Free Fire | Topix | - |
| Robux by Instant Transfer (`robux_viaid:<amount>`) | Limblox, by user ID | **Nexus, by username** (`roblox:robux-username:<amount>`), for amounts that an admin has started |
| Robux by Group Payout, Gamepass | Limblox | - |
| Roblox gift cards in Robux (`RBX-PIN-<amount> Robux`) | **Nexus** (`roblox:robux-code:<amount>`) when an admin has started the card | Otherwise Topix |
| Roblox gift cards in USD (`RBX-PIN-10`) | Our own stock | - |

Customers never read the name of a supplier.

## 2. The API

Base address `https://nexus.amadeustech.dev`. The sandbox is `https://nexus-sandbox.amadeustech.dev`. Every request has the header `Authorization: Shop <shop id>:<token>`.

| Our use | Request | Class |
|---|---|---|
| Catalog, and the stock check of every minute | `GET /api/v3/products?categoryId=roblox:robux-username&include=metadata`, and the same for `roblox:robux-code`. Only products that can be ordered now are listed, so a missing one is sold out | `GameCoreCatalog`, `StockSyncService` |
| Price and fields right before the payment and before the order | `GET /api/v3/products/{id}` | `GameCoreSupplierDriver` |
| Our money | `GET /api/v2/shops/my/balance` | `GameCoreService` |
| Order | `POST /api/v3/orders`: `product`, `deliveryData`, `externalId`, `amount` (always 1), `maxTotalPrice` | `GameCoreSupplierDriver` |
| Result | `GET /api/v3/orders/{id}`: `status`, and `cdKeys[0].code` is the code of a card | `GameCoreService` |
| Is there an order from a try before? | `GET /api/v3/orders/external/{externalId}` | `GameCoreService` |
| Webhook | `statusChange`. The header `Sign` is the hex HMAC-SHA256 over the raw body. The key is the **whole shop token**, with the number and the colon | `GameCoreWebhookSignature` |

What is easy to get wrong:
- **A failed order frees its `externalId`.** The same request then buys a second time. And `DELIVERY_UNCONFIRMED` is a failed order that the customer may have got. So before every repeat, we ask for the order of the try before.
- `externalId` is `Order::idempotencyKey()` and not the order number. Another server with the same token can have the same order number, and would get the gift card of this one.
- `deliveryData` must be an object: `{}` for a card, never `[]`.
- There is no webhook secret. A new token in the Control Panel changes the key of the signature at once.
- The address of the webhook is **not** in our requests. Enter it in the Control Panel.
- Nexus never repeats an event after an answer, also not after a 500. `FulfillOrderJob` finds the results without webhooks.
- The signature has no time, so a copy of an old event is valid. It changes nothing, because we always read the order again.
- `price` is what we pay, with every fee in it. Do not add anything.

## 3. Rules

- **The product ID names the kind and the amount,** never the display name. `roblox:robux-code:800` can only be linked to the package `RBX-PIN-800 Robux`.
- **New products are paused,** and customers do not see a new card before its start, unless Topix lists the same one. The link is `packages.backup_sku` = `gamecore:<product id>`, such as `gamecore:roblox:robux-username:400`. The start verifies the mapping. A changed link needs a new start.
- A product that needs more than a username, or that cannot be bought one at a time, cannot be linked.
- A product with the status `degraded` is not offered to customers, because its orders fail more often. An order that is already paid is still sent.
- **The fallback** starts when the saved pool of Limblox is too small for the package, or its check is older than 5 minutes or has failed. It also starts when Limblox clearly refuses the first request with `NoEligibleRoute`, `InsufficientBalance`, `PriceAboveMaxRate` or a rejected key.
- **An order never moves** when Limblox has it or may have it: after a timeout, a 5xx, a second try, or a failed payout. It also stays when the reason is the account of the customer. Such orders go to `manual_review` as before.
- **Never a loss:** Nexus is only used while its price is not above the sell price. `maxTotalPrice` is what the customer has paid, so Nexus refuses a higher price itself.
- **The sandbox and real money never meet.** With the sandbox, no customer who pays real money can buy. With the real address, no test payment can buy.
- The product and the field are saved in `orders.fulfillment_request_ref` (`gamecore:<order>:<product id>:<field>`) before the first request, so every try sends the same.

What an answer to `POST /api/v3/orders` means:

| Answer | Meaning | What we do |
|---|---|---|
| 400, 401, 403, 404 with JSON, and 409 `PRICE_CHANGED` | Nothing was created | `manual_review` with `supplier_failed` or `out_of_stock` |
| 429, and 503 with `PROVIDER_ERROR`, `PROVIDER_CANCELLED` or `ROBLOX_SUPERPASS_UNAVAILABLE` | Nothing was delivered, and it can work later | Send it again |
| 500 `DELIVERY_UNCONFIRMED` | The customer may have got it | Nothing is sent again. `manual_review` with `delivery_unclear` at once |
| Everything else: a timeout, every other 500, 409 `DUPLICATE_EXTERNAL_ID`, an answer without JSON | **Nobody knows** | Ask for the order with our `externalId` first. Send again only when Nexus has none |

## 4. Not confirmed

The public documentation does not name our two product families. The owner has seen them in the account (shop 170) on 2 January 2027. Look at these points before the first real order:

1. `php artisan gamecore:sync-catalog` must list `roblox:robux-username:*` and `roblox:robux-code:*`. The form of `categoryId` differs between the examples of the documentation.
2. The name of the username field. We take the only required text field when its ID or its label says username or nickname. Otherwise the product shows the problem `fields`.
3. The `type` of the products. We expect `topup`, and `gift_card` or `cdkey`.
4. In which countries the cards work. `regions` comes from `metadata.region` and can be empty.
5. How long "Robux by username" takes, and whether Roblox holds the Robux back for some days.
6. The answer of `GET /api/v3/orders/external/{externalId}`. It is named once and has no example. When we cannot read it, nothing is sent again, and the order goes to `manual_review` with `delivery_unclear`.

**Codes that do not work:** a code product without an instruction of its own gets a default one from Nexus. It asks for a continuous screen recording of the purchase and the activation. Customers do not make one, so a claim for a bad code can be refused.

## 5. Try it without money

With `SERVICE_MODE=mock`, `MockGameCore` answers. No request leaves the computer.
```bash
docker compose exec php php artisan gamecore:mock-fallback       # LimbLox has 0 Robux, and the catalog is loaded
docker compose exec php php artisan gamecore:mock-fallback off
```
Link and start `400 Robux` on `/admin/packages?game=roblox`, then buy it in the shop. The result of the stock check counts for 5 minutes, so run the command again after that.
