# 10 Unresolved questions and risks

Status: draft, analysis only. Nothing in this document is implemented.

Date: 27 December 2026. Repository: `main` at `c402004`. Limblox documentation read on 27 December 2026.

This document collects what is still open. The facts behind each point are in [01](01-current-roblox-topix-analysis.md) to [09](09-topix-to-limblox-migration-plan.md). The same numbers B-, O-, L- and R- are used in all documents.

## Summary

- Six points block the start. Three of them are decisions or questions that only people can answer: the rules of Roblox, the permission of Limblox for a shop in Cambodia, and the way Limblox gets its Robux.
- The owner has eleven decisions to make. Each one has a recommendation.
- There are 24 numbered questions for Limblox, one more about volume, and four questions about Roblox and the law. The questions for Limblox are ready to copy.
- The design rests on seven assumptions. Each one says what would prove it wrong.
- The biggest technical risks are a small Instant stock, an unclear result that needs a person, and a paid order whose delivery nobody can prove. The first two have a protection. The third is old and exists with Topix too.
- Nothing of this was tested with a real key. No order was placed and no money was moved.

## 1. Blockers

Nothing goes live before each blocker has an answer and a decision of the owner.

| Number | Blocker | What would clear it | Related |
|---|---|---|---|
| B-1 | The Community Standards of Roblox name "Using third-party services to buy, sell, trade, or give away Robux." as a reason for moderation (Roblox page, https://about.roblox.com/community-standards). The text does not name Limblox, and the same question exists for Robux Send through Topix today | An answer from Roblox, or from a lawyer who has read the Terms of Use of Roblox. Without a clear answer, a written decision of the owner about the remaining risk | R-1, R-2, O-10 |
| B-2 | There is no written permission of Limblox for a shop in Cambodia. The terms do not mention resale, the API or any country. No legal name, address or registration number is published | A written answer from Limblox | L-3, L-17, L-18 |
| B-3 | The Instant stock was 2,450 Robux on the reading day, and our largest package has 5,000 | An answer about the stock, and a decision about the package sizes | L-2, O-3 |
| B-4 | There is no Limblox account, key and balance. The balance can only be filled with crypto or a Limblox gift card | A decision about the top-up, and an answer about the law in Cambodia | O-5, R-3, L-10 |
| B-5 | Instant Transfer costs the same as Topix today: 7.50 USD for 1,000 Robux. The move brings no better price | A decision whether the move is still wanted | O-4 |
| B-6 | Instant Transfer works because sellers give Limblox their Roblox session cookie and 2-step key. The owner's specification puts Roblox cookies out of scope for our own integration | An answer from Limblox, and a decision of the owner | L-24, O-10 |

Labels: the quote from Roblox is a Roblox page. The question that follows from it is `Unresolved / requires provider confirmation`. The stock and the price are `Verified from official Limblox documentation` (https://limblox.com/resellers, read 27 December 2026). Our package sizes are `Owner-provided context`, read from the owner's development database on 27 December 2026. B-4 and B-5 are open, so they have the label `Unresolved / requires provider confirmation`.

B-5 is not a blocker for the technique. It is a blocker for the sense of the change: if the price is the same, the move must have another reason, for example a faster delivery or a second supplier next to Topix.

## 2. Decisions of the owner

| Number | Decision | Recommendation | Reason |
|---|---|---|---|
| O-1 | Do the gift cards in Robux stay on Topix? | Yes | Limblox sells only its own gift cards. They are redeemed on limblox.com for balance at Limblox, and not at roblox.com. A Roblox gift card cannot be bought there |
| O-2 | Only Instant Transfer in the first release? | Yes | It is the only method without a group wait and without pending Robux. A failed Instant order is refunded to our balance automatically. Group payout needs 3 to 14 days of membership, and gamepass Robux stay pending for days |
| O-3 | Which package sizes stay on sale while the Instant stock is small? | 400 Robux and less at the start | Limblox itself says: "Instant Transfer is best for orders up to 400 Robux; use Group Payout or Gamepass for 1,000+ Robux bulk orders." (https://limblox.com/resellers). Nine of our 17 packages have 400 Robux or less |
| O-4 | Is the move still wanted although the price is the same? | Decide with a reason | Without a better price, the gain must be the delivery time or independence from Topix. The owner knows whether that is worth the work and the risk |
| O-5 | Can the shop top up its balance with crypto, and who does it? | One person, with a small amount | "Limblox doesn't charge a card or PayPal itself." (https://limblox.com/help). Somebody must buy crypto and send it. Whether a business in Cambodia may do this is R-3 |
| O-6 | A delivery that Limblox reports as `failed`: manual review, or the final status `failed` like Topix? | Manual review | The owner's specification asks for safe retry or manual review. An admin cannot change an order in `failed` any more (`backend/app/Services/Admin/AdminOrderService.php:135-138`) |
| O-7 | Is the webhook part of the first release? | Directly after it, before the sale opens for everybody | Without the webhook, the customer waits about a minute more. Nothing is lost. With it, a late result arrives by itself |
| O-8 | Which cost does the profit report use? | The planned cost, as today, for the start | It touches no shared code. The admin page already shows the real price of each try. The real price is the better number, but the change touches all games (`backend/app/Services/Orders/OrderProfitService.php:18-26`) |
| O-9 | Who places the first real order, and when? | The owner, after the blockers, with the smallest package and a spending cap of 5 USD | A real order costs real money and proves what no test can prove |
| O-10 | Does the owner accept the risks that remain with the rules of Roblox (B-1) and with the cookies of the sellers (B-6)? | Only in writing, after B-1, B-2 and B-6 have an answer | The risk belongs to the owner and not to the developer |
| O-11 | Who approves the new texts about the delivery time and the pending Robux? | The owner, word for word | The owner chose the present badge word for word. The page must not promise what Limblox does not keep |

The quote about the 400 Robux has the label `Verified from official Limblox documentation`. The number of our packages is `Owner-provided context`, read from the owner's development database on 27 December 2026. The facts about the code have the label `Verified from repository`.

## 3. Questions for Limblox

The questions are ready to copy into a message. They name no project, no person and no other supplier. Group them as Limblox prefers, and add the questions of your own account.

**Purchases and idempotency**

1. (L-1) For how long do you keep an `Idempotency-Key` for `POST /orders/smart`? What happens when the same key and the same body arrive after that time?
2. (L-15) `POST /orders/smart` can answer `500 DatabaseTransactionFailure` with `retryable: false`. Should we send the same request with the same key again, or read the state first? How do we read the state without an order ID?
3. (L-16) Is an `Idempotency-Key` used up after `402 InsufficientBalance`, `409 NoEligibleRoute`, `409 PriceAboveMaxRate` or `422 OrderRefused`? The guide asks for a new key, and the starter kit uses the same key again.
4. (L-14) Can we find an order by `externalId`? Must it be unique? Does `GET /orders` always return it?
5. (L-23) Why can the calls that place an order answer `404 OrderNotFound`? And when is the API not available for an account (`404 ResourceNotFound`)?

**Prices and stock**

6. (L-2) How large is the stock for Instant Transfer usually, and how often is it empty? Can a shop reserve stock, or use several sellers for one customer?
7. (L-22) How long can we rely on the price of `GET /instant/quote`?
8. (L-12) In which direction do you round the price to cents, for example for 10 Robux?

**Recipients**

9. (L-4) What must a recipient have for an Instant Transfer: the age check, the approval of a parent, limits per day or month, 2-Step Verification? What do `GET /instant/quote` and `POST /orders/smart` answer in each case?
10. (L-7) How long can an Instant Transfer stay in `awaiting_payment`?

**Unclear orders and refunds**

11. (L-6) How long can an order stay `payout_uncertain` at most? How do we learn the result? Is there a webhook event for it?
12. (L-8) How fast is a failed Instant order refunded? When does `refundState` stay `none`? Does `order.refunded` always follow?
13. (L-21) Can your staff cancel an order that was placed by mistake?

**Webhooks**

14. (L-5) How often and at what times do you repeat a failed delivery? Does every repeat get a new `webhook-timestamp` and a new signature? Do you switch an endpoint off after many failures? Is the time for our answer 20 or 30 seconds? From which addresses do you send? Can you publish a schema for the order events?

**Orders and references**

15. (L-9) Who can open the order page whose address contains the order ID? Is the ID a secret, or may we show it to a customer?

**Balance and access**

16. (L-10) What is the smallest top-up? Which ways other than crypto and a Limblox gift card exist? What fees are there? Can unused balance and refunded balance be paid out? What happens to the balance when an account is closed?
17. (L-11) Do you accept requests from a server in Cambodia or in a data centre? Can a key be limited to certain addresses?
18. (L-20) Do you send data of orders that were placed by API to a review platform?

**Contract and changes**

19. (L-3) Do you permit in writing that a shop in Cambodia resells Robux through your API? Are there reseller terms, or countries and payment methods that you exclude?
20. (L-17) What is the legal name, the address and the registration number of the operator? Can you issue invoices to a business?
21. (L-18) Does your rule of 18 years count for the customers of a shop, or for the Roblox accounts that receive Robux?
22. (L-19) How do you deal with the rule of Roblox about third-party services? Who carries the loss when Roblox removes delivered Robux or restricts the account of a recipient?
23. (L-24) Is the delivery with session cookies and 2-step keys of sellers agreed with Roblox?
24. (L-13) How do you announce changes of the API, and how long do old versions work?
25. Does Limblox offer better prices or a higher limit for shops with a regular volume?

Label for all questions: `Unresolved / requires provider confirmation`.

## 4. Questions about Roblox and the law

These questions are for Roblox, for a lawyer, or for the owner. They cannot be answered by reading more documentation.

| Number | Question | Who can answer |
|---|---|---|
| R-1 | Do the Terms of Use and the Community Standards of Roblox allow buying and reselling Robux through such a marketplace? The Community Standards name third-party services as a reason for moderation, and make an exception for Roblox gift cards only | Roblox, or a lawyer who has read the Terms of Use. The Terms of Use could not be read for this analysis, because the site refuses automated reading |
| R-2 | What can happen to the account of a customer who receives such Robux? | Roblox |
| R-3 | Do the laws of Cambodia about crypto, payments or consumer protection affect the top-up of the supplier balance or the sale? | A local expert |
| R-4 | Is there an authorised programme that small shops in Cambodia can join, for example through the partner that Roblox named in December 2026? | Roblox, or the partner |

Label for all four: `Unresolved / requires provider confirmation`.

One fact helps with R-4: a sponsored article of 15 December 2026 says that Robux can be bought through Codashop in Cambodia and seven other countries (https://www.pocketgamer.biz/coda-partners-with-roblox-to-expand-localised-robux-purchases-across-southeast-asia/). Whether a small shop can take part is not known.

## 5. Assumptions of the design

Each assumption is something that the design takes as true without a proof. The last column says what would prove it wrong, and what happens then.

| # | Assumption | If it is wrong |
|---|---|---|
| A-1 | Limblox remembers an `Idempotency-Key` for at least the few minutes of our tries (up to about 20 minutes) | A repeat after a timeout could create a second order. Our tries end after minutes and not after days, so the risk is small. L-1 asks for the exact time |
| A-2 | An Instant Transfer is usually finished in seconds, as the documentation says | The customer waits longer than the page says. The job asks for 20 minutes, and then a person takes over |
| A-3 | The stock and the price of a quote hold for the few minutes until the customer pays | The order is refused after the payment, for example with `409 NoEligibleRoute` or `409 PriceAboveMaxRate`. The order goes to manual review, and the admin delivers in another way or pays back |
| A-4 | `GET /orders/{id}` is enough to learn every result, also `payout_uncertain` | A result arrives in no way. The order goes to manual review after 20 minutes, and a person looks at the order page at Limblox |
| A-5 | The numeric user ID does not change between the order and the delivery | It cannot change: the ID belongs to the account forever. Only the username can change, and that is why the ID is saved |
| A-6 | Our highest price, taken from the amount that the customer pays, is always accepted by Limblox when the quote was buyable | The price rises between the quote and the order. Then the order is refused and nothing is charged |
| A-7 | The public Roblox API keeps answering our username lookups as it does today | The order cannot be created before the payment, and the customer sees that the check is unavailable. This is the same today with Topix |

Label for all seven assumptions: `Assumption`. Two of them rest on a sentence of the documentation.

- A-2 rests on the delivery time in the guide (section "Delivery times"): "Instant Transfer, in 5 to 60 seconds."
- A-3 rests on the description of `GET /instant/quote`: "Quotes are free and not held."

Both sentences have the label `Verified from official Limblox documentation`. A-5 rests on the lookup of Roblox, which returns the ID with the profile (`backend/app/Services/Games/RobloxProfileService.php:101`). Label: `Verified from repository`.

## 6. Risks

Probability and effect are our estimates. Label: `Assumption`. "Watched by" names who sees the risk first.

| # | Risk | Probability | Effect | Protection | Watched by |
|---|---|---|---|---|---|
| 1 | Roblox takes action against a customer account, or against the business, because of third-party Robux | Unknown | Large. A customer loses an account, or the shop loses its name | None in the code. The owner decides about the risk (B-1, O-10), and the page can warn customers | Owner |
| 2 | The Instant stock is too small for a package, or empty for a day | High. It was 2,450 Robux on the reading day, and the price page shows days without any Instant order | Medium. Customers cannot buy, or a paid order is refused | The quote before the payment, small packages only (O-3), and a clear message on the page | Owner, daily |
| 3 | A paid order ends as `delivery_unclear`, and a person must find it at Limblox | Medium | Medium. Time of a person, and a customer who waits | The fixed key for each order, the message `DELIVERY UNCLEAR` with our reference, and the rule to ask Limblox first | Admin, per order |
| 4 | The balance at Limblox is lost, because the operator closes the account. The Terms say: "We may terminate or suspend your account immediately, without notice or liability, for any reason" (https://limblox.com/terms, section "Termination"). Label: `Verified from official Limblox documentation` | Low | Medium to large, as large as the balance | Keep the balance small, enough for two or three days | Owner |
| 5 | Limblox changes its API, and our driver stops working | Low to medium. The tooling is young, and no change policy is published | Medium. Orders wait or fail, and nothing is lost because of the claim and the key | The tests with faked answers, L-13, and the way back to Topix in minutes | Developer |
| 6 | A wrong order number goes to Limblox, because the user ID is wrong | Low. The server takes the ID from Roblox and not from the browser | Large for one customer. The Robux go to a stranger | The ID is saved at the order and never looked up again. The mock lookup is refused with a live key | Developer, in the tests |
| 7 | The rate limit of Limblox is reached: 10 writes a minute | Medium, on a good day | Small. Orders wait a minute | The job repeats after `retryAfterMs`. Ask for a higher limit before a promotion | Owner |
| 8 | A sandbox key is used by mistake, and customers pay for nothing | Low | Large for every order until somebody sees it | The guard that refuses a sandbox key in production and with real payments | Developer, in the tests |
| 9 | A key leaks | Low | Up to the spending cap in 24 hours | Two scopes only, a cap of 5 USD for the first test then 100 USD, the key only on the server, and the steps in [07](07-security-and-compliance-review.md), section 6.6 | Owner |
| 10 | The profit report is wrong, because the planned cost is not the real price | Certain, as today | Small. The loss per order is limited to the highest price | The report shows the planned cost. The admin page shows the real price of each try (O-8) | Owner |
| 11 | The switch touches another game by error | Low with the tests, large without them | Large | The regression test of [08](08-testing-and-regression-plan.md), section 3, and the list of games that Limblox may deliver | Developer |
| 12 | A paid order loses its job, for example after a crash of the queue, and nobody finds it | Low | Medium. A customer has paid and gets nothing | **No protection today.** Nothing looks for an order that is stuck in `paid`. This gap exists with Topix too | Admin, in the daily list |
| 13 | The texts on the page promise the wrong thing: 1 to 2 minutes, pending for 5 to 7 days, the 2-Step rule | Certain until PR 3 | Small to medium. Customers complain | New texts in PR 3, approved by the owner (O-11) | Owner |
| 14 | The first real order fails, and the owner loses trust in the whole change | Medium | Small | The order is small (10 to 100 Robux), with a cap of 5 USD, and a failed Instant order is refunded to the balance | Owner |

Risk 12 is the only one without a protection. It is old and it is not created by Limblox. A small scheduled check for orders in `paid` for more than ten minutes would close it, but that is a change outside the Roblox integration, so it is not part of the proposal.

## 7. What was not checked in this phase

- **No request to the Limblox API.** Everything about Limblox comes from its public pages, read on 27 December 2026. No account was created, no key was used and no order was placed. So "supported" means that the documentation says so, not that it was seen working.
- **No test was run.** The test counts in [08](08-testing-and-regression-plan.md) come from reading the files. Whether they are green today was not checked.
- **The Terms of Use of Roblox were not read.** The site refuses automated reading. A person must open them: https://en.help.roblox.com/hc/en-us/articles/115004647846-Roblox-Terms-of-Use
- **No production server was looked at.** The analysis knows only the repository and the development environment of the owner.
- **The pages of Limblox behind a login were not read.** So the minimum top-up, the key page and the wallet are unknown (L-10).
- **No law was checked.** R-3 needs a local expert.
- **The row locks were not tried on MySQL.** The tests use SQLite ([08](08-testing-and-regression-plan.md), section 9).
- **The prices and the stock of Limblox change.** The numbers in these documents are from one day. Read the pages again before the switch.
- **The running worker was not inspected.** Whether it has the current settings is unknown.

## 8. What to do next

1. The owner reads the summary of [07](07-security-and-compliance-review.md) and decides about B-1, B-2 and B-6.
2. The owner sends the questions of section 3 to Limblox.
3. A person opens the Terms of Use of Roblox in a browser and reads them.
4. The owner answers O-1 to O-5.
5. Only then: the approval of the implementation, and the three pull requests of [09](09-topix-to-limblox-migration-plan.md).

Until then, nothing is implemented and Topix delivers everything as before.
