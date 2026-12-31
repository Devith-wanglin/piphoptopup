# GameCore: gift cards and the fallback for Robux

Status: built and tested with faked answers. **Never tried with a real account.** The documentation was read on 31 December 2026: https://gamecore-api.tech/en/docs

## 1. What it does

| Product | First supplier | Then |
|---|---|---|
| MLBB, Free Fire | Topix | - |
| Robux by Instant Transfer (`robux_viaid:<amount>`) | Limblox, by user ID | **GameCore, by username**, for amounts that an admin has started |
| Robux by Group Payout, Gamepass | Limblox | - |
| Roblox gift cards (`RBX-PIN-*`) | Our own stock (only USD) | **GameCore** when an admin has started the card. Otherwise Topix for cards in Robux |

Customers never read the name of a supplier.

## 2. The API

Base address `https://api.gamecore-api.tech` (the website is another host). Every request has the header `X-Api-Key`.

| Our use | Request | Class |
|---|---|---|
| Catalog, and the stock check of every minute | `GET /b2b/catalog/games/roblox/products?locale=en`. Only products that can be ordered now are listed, so a missing one is sold out | `GameCoreCatalog`, `StockSyncService` |
| Price and fields right before the payment and before the order | `GET /b2b/catalog/products/{id}` | `GameCoreSupplierDriver` |
| Order | `POST /b2b/orders` with `X-Idempotency-Key`: `items[{productId, quantity, deliveryData}]`, `externalOrderId`, `callbackUrl` | `GameCoreSupplierDriver` |
| Result | `GET /b2b/orders/{code}`: the status of the item counts, and `cdKeys[0].code` is the code of a card | `GameCoreService` |
| Webhook | `order.completed`, `order.failed`. `X-Webhook-Signature: sha256=` and the hex HMAC-SHA256 over `{X-Webhook-Timestamp}.{raw body}` | `GameCoreWebhookSignature` |

What is easy to get wrong:
- **`wholesalePrice` already contains the 5 % of GameCore.** Do not add them again.
- **No endpoint for the balance is documented.** Only error 402 names it: `insufficient_balance: Insufficient balance (available: 12.5)`. So the owner enters the balance on `/admin/suppliers`, every accepted order is subtracted, and a 402 corrects the number. The limit and the alerts work like those of the other suppliers.
- `deliveryData` must be an object. `{}` for a card, never `[]`.
- 409 is about an earlier request with the same key, so an order may exist. It never counts as a refusal.
- 503 with `order_create_timeout:` or `platform_wallet_unavailable:`, and 402 `Concurrent balance modification`, created nothing. The same request works later.
- GameCore creates the webhook secret with the first event. Until it is in `GAMECORE_WEBHOOK_SECRET`, we answer 503, because it repeats an event after a 5xx and never after a 401. `FulfillOrderJob` finds the results without webhooks.
- A test key (`gc_test_`) of an account that was registered with Telegram gives invented codes. An account that the team of GameCore has made has no test mode: its test key spends real money.

## 3. Rules

- **A product must have exactly the amount of the package.** The amount comes from its name, such as `400 Robux` or `30 AUD`. A product with a name that we cannot read, or that needs more than a username, cannot be linked.
- **New products are paused.** The link is `packages.backup_sku` = `gamecore:<product id>`. The start verifies the mapping. A changed link needs a new start.
- **The fallback** starts when the saved pool of Limblox is too small for the package, or its check is older than 5 minutes or has failed. It also starts when Limblox clearly refuses the first request with `NoEligibleRoute`, `InsufficientBalance`, `PriceAboveMaxRate` or a rejected key.
- **An order never moves** when Limblox has it or may have it: after a timeout, a 5xx, a second try, or a failed payout. It also stays when the reason is the account of the customer. Such orders go to `manual_review` as before.
- **Never a loss:** GameCore is only used while its price is not above the sell price.
- Orders send `X-Idempotency-Key` = order number and a hash. The product and the field are saved in `orders.fulfillment_request_ref` (`gamecore:<order>:<product>:<field>`) before the first request, so every try sends the same items.

## 4. Open questions for GameCore

1. How long does "Robux by username" take, and does Roblox hold the Robux back for some days? The page only says `A few minutes`.
2. What does the product need besides the username? `gamecore:sync-catalog` shows `fields` when it is more. Then the fallback cannot use it.
3. In which countries do the cards work? `regions` is only a hint, also when it says `global`.
4. Is there an endpoint for the balance? The reference at `https://api.gamecore-api.tech/reference?key=...` needs a live key.

## 5. Try it without money

With `SERVICE_MODE=mock`, `MockGameCore` answers. No request leaves the computer.
```bash
docker compose exec php php artisan gamecore:mock-fallback       # LimbLox has 0 Robux, and the catalog is loaded
docker compose exec php php artisan gamecore:mock-fallback off
```
Link and start `400 Robux` on `/admin/packages?game=roblox`, then buy it in the shop. The result of the stock check counts for 5 minutes, so run the command again after that.
