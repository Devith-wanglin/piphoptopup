# UI-TEXT.md — Khmer Text of the User Interface

Everything that customers and admins read is in simple Khmer. Only the three stages of an order also have a short English line (Section 4). This file says which words to use, so that the same thing always has the same name.

---

## 1. Where the Texts Are

| File | Content |
|---|---|
| `frontend/src/locales/km.js` | The checkout, the order history (`/my-orders`), the error messages, and the words that the checkout and the admin panel share |
| `frontend/src/locales/kmAdmin.js` | The other texts of the admin panel. Customers do not download this file. |
| `frontend/src/locales/en.js` | The English lines of the three stages, and nothing else |
| `frontend/src/locales/km.test.js` | Checks the two Khmer files (Section 7) |

No component contains Khmer words of its own.

---

## 2. How to Write

- Write short sentences with one idea each. The reader may know little about computers.
- Say what to do next, not only what went wrong. Start a request with `សូម`. The shop is `យើង`, the customer is `អ្នក`.
- When something about the payment is unclear, always say not to pay again: `សូមកុំបង់ប្រាក់ម្ដងទៀត។`
- Sentences end with `។` and a space. Buttons, labels and headings have no `។`. The colon is `៖`, without a space before it.
- Use the digits 0-9, not ០-៩, so that numbers look the same as in the game and in the bank app. The input fields accept both.
- Write `ម្ដង` and `ប្ដូរ` with `្ដ` (U+17D2 U+178A). With `្ត` (U+17D2 U+178F) they look the same on the screen, but a search does not find them.
- Do not add zero-width spaces. The browser finds the line breaks itself, because `index.html` says `lang="km"`.

---

## 3. Glossary

### Checkout

| Thing | Write | Do not write | Why |
|---|---|---|---|
| to pay, payment | `បង់ប្រាក់`, `ការបង់ប្រាក់` | `ទូទាត់` | Everyone says it this way |
| to order, order | `បញ្ជាទិញ`, `ការបញ្ជាទិញ` | `កុម្ម៉ង់` | |
| order number | `លេខបញ្ជាទិញ` | | |
| package | `កញ្ចប់` | | |
| 56 Diamonds | `ពេជ្រ 56 គ្រាប់` | | |
| player | `អ្នកលេង` | | |
| to top up | `បញ្ចូល` | | |
| to fill in a form | `បំពេញ` | `បញ្ចូល` | That word means "to top up" here |
| to deliver | `ផ្ញើ` | | |
| gift card | `កាត Roblox` | | With its value: `កាត Roblox 1000 Robux`, `កាត Roblox $10` |
| Robux that we send to the account | `100 Robux` | `កាត` | They go into the account. A gift card is a code. Sent Robux arrive in 5 to 60 seconds (Limblox Instant Transfer) |
| the product that sends Robux | `Robux Send` | | The name of this service at Roblox and in other shops |
| the product with the gift cards | `Roblox Gift Card` | | Only where the customer chooses between the two products. Everywhere else, a gift card is `កាត Roblox` |
| in stock, little stock left, out of stock for now | `មានស្តុក`, `ស្តុកនៅសល់តិច`, `អស់ស្តុកបណ្តោះអាសន្ន` | | The live stock of Robux: `km.liveStock`, by the `status` of the API. Shown only when the number is live |
| the account can, cannot buy | `ទិញបាន (18+)`, `ធ្វើមិនបាន` | | On the four pictures of Roblox accounts |
| age of the account | `អាយុគណនី` | `អាយុ` alone | That is the age of the player |
| code of a gift card | `លេខកូដ` | `PIN` | Customers know "PIN" as the secret number of their bank app, and we never ask for that one |
| how a game is delivered, on its card | `តាម ID` (into the account), `លេខកូដ` (a gift card), `Robux` | | Three cards stand next to each other on a phone, so these must be very short |
| how fast a gift card can be used | `1–3 នាទី • គ្មានជាប់ Pending` | | Badge on "Roblox Gift Card". Chosen by the owner word for word |
| how fast sent Robux can be used | `បញ្ជូនផ្ទាល់ 5–60 វិនាទី • ចូលគណនីភ្លាមៗ` | | Badge on "Robux Send". The owner chose the old badge word for word. The new badge follows Limblox Instant Transfer and waits for the owner's approval (O-11 in `Docs/integrations/limblox/10-unresolved-questions-and-risks.md`) |
| that sent Robux take minutes | `ទទួលបានក្នុងប៉ុន្មាននាទី` | | Instead of the badge above, while only `also_available` amounts are left. Never promise seconds then |
| the three ways to get Robux | `Instant Transfer`, `Group Payout`, `Gamepass`, under `ជ្រើសរើសវិធីទទួល Robux` | | The English names of limblox.com and Roblox. The texts of each way are in `km.robuxRoutes`. Never promise seconds for the last two |
| Robux that Roblox still holds back | `Pending` | | The word on the page of Roblox. Up to 10 days after Group Payout, 5 to 7 days after Gamepass. Always say it before the payment |
| the gamepass that we buy from the customer | `Gamepass` | | `km.gamepass`. `Creator Dashboard`, `Passes`, `Sales`, `On Sale` and `Managed Pricing` are the words of Roblox |
| what a Robux customer reads before paying | No `Gamepass` and no `Pending` any more. Four points: the username, Roblox's one-time age check, the receive limit with and without 2-Step Verification (5,000 a day / 10,000 a month with it, 500 / 1,000 without), and that we check with Roblox before the payment whether the account can receive this amount | | `km.robux` in `km.js`, shown by `RobuxNotice.jsx`. With Topix these texts were rules of Topix |
| how the order page talks about Robux in progress | `km.robux.pending`: the Robux enter the account in 5 to 60 seconds and can be used at once | | Shown while an order is `paid`, `processing` or `completed`. The key name is old; the text describes Limblox Instant Transfer |
| when a package is out of stock | `OUT_OF_STOCK`: `កញ្ចប់នេះអស់ពីស្តុកហើយ។ សូមជ្រើសរើសកញ្ចប់ផ្សេង ឬព្យាយាមម្ដងទៀតពេលក្រោយ។` | | `km.errors`. Never the name of the supplier |
| when the stock cannot be checked | `SUPPLIER_CHECK_UNAVAILABLE`: `ឥឡូវនេះយើងមិនអាចពិនិត្យស្តុករបស់កញ្ចប់នេះបានទេ។ សូមព្យាយាមម្ដងទៀតបន្តិចទៀត។` | | `km.errors`. Never the name of the supplier |
| after a wrong or refused account | `ACCOUNT_NOT_ELIGIBLE`: the account cannot receive Robux now (age check). `ACCOUNT_RECEIVE_LIMIT`: the account reached the amount of Robux it can receive now | | `km.errors`, by the error code of the API |
| when a gamepass or a group does not fit | `GAMEPASS_...`, `GROUP_NOT_ELIGIBLE` | | `km.errors`. Each one says what to change |
| KHQR | `KHQR` | `QR`, `កូដ QR` | The bank apps use this name |
| bank app | `App ធនាគារ` | | |
| the choice of the payment, ABA Pay, Bakong KHQR | `km.paymentMethod` | | Chosen by the owner word for word: the only customer texts with `ទូទាត់`, a Khmer digit, `កម្មវិធីធនាគារ` and an English half. `km.test.js` lets them pass |
| the app of ABA | `ABA Mobile` | | |
| the button that opens the app of ABA with the payment | `បើកក្នុង ABA Mobile` | | `km.abaPay.openApp`. Only for ABA Pay, and only when the order has a `deeplink_url`. The KHQR is always there too |
| the button that saves the KHQR as a picture | `រក្សាទុករូប KHQR` | | `km.payment.saveImage`. The picture also has the price, the package, the player and the order number |
| how to pay on the phone that shows the KHQR, on another phone | `បង់ប្រាក់តាមទូរស័ព្ទនេះ`, `បង់ប្រាក់តាមទូរស័ព្ទផ្សេង` | | Three steps for the same phone (`km.payment.samePhone`), one sentence for another phone (`otherPhone`). On a phone the same phone comes first, because most customers only have one. ABA Pay has its own texts in `km.abaPay`, and `samePhoneWithApp` when there is a button to its app. The name of a button stands between `«` and `»`, and must be the text of `saveImage` or `openApp` |
| a new KHQR after the old one expired | `យក KHQR ថ្មី`, or `ប្ដូរអ្នកលេង ឬកញ្ចប់` | | `km.newOrder`. The first one orders the same package for the same player again |
| to take a screenshot | `ថតអេក្រង់` | | |
| receipt | `បង្កាន់ដៃ` | | |
| instantly | `ភ្លាមៗ` | | |
| password | `ពាក្យសម្ងាត់` | | The password of the account in our shop, or to say that we never ask for the one of a game |
| to log in, to create an account, to log out | `ចូលគណនី`, `បង្កើតគណនី`, `ចាកចេញ` | | An account is optional, so always say that customers can also buy without one |
| order history | `ប្រវត្តិបញ្ជាទិញ` | | |
| expired | `ផុតកំណត់` | | |
| to choose, to check | `ជ្រើសរើស`, `ពិនិត្យ` | | |
| to copy, copied | `ចម្លង`, `បានចម្លង` | | |
| to try again | `ព្យាយាមម្ដងទៀត` | | |
| to contact support | `ទាក់ទងមកយើង` | | |

**The page for Robux Send** has some texts that the owner of the shop has chosen word for word. They keep the spelling and the words of everyday speech, for example `ឆែក` (to check), `លុយ` (money), `វាយ` (to type) and `ឲ្យ`. All other texts use the words of the table and `ឱ្យ`.

### Admin Panel

| Thing | Write |
|---|---|
| customer, supplier | `អតិថិជន`, `អ្នកផ្គត់ផ្គង់` |
| cost, price, profit, loss, revenue | `ថ្លៃដើម`, `តម្លៃលក់`, `ប្រាក់ចំណេញ`, `ខាត`, `ចំណូល` |
| code of a gift card | `PIN`, because this is its technical name |
| value of a gift card | `តម្លៃកាត` |
| stock | `ស្តុក` |
| groups of the menu | `ទូទៅ` (Overview), `ការលក់` (Commerce), `ស្តុក` (Inventory), `ហិរញ្ញវត្ថុ` (Finance) |
| alerts: status | `កំពុងបើក`, `បានទទួលស្គាល់`, `ដោះស្រាយរួច`, `បានបិទ` |
| alerts: severity | `ធ្ងន់ធ្ងរបំផុត`, `ខ្ពស់`, `មធ្យម`, `ទាប` |
| Action Center in the menu | `មជ្ឈមណ្ឌលសកម្មភាព` |
| manual supplier routing, preferred supplier, candidates | `ជ្រើសរើសអ្នកផ្គត់ផ្គង់ដោយដៃ`, `អ្នកផ្គត់ផ្គង់ដើម`, `អ្នកផ្គត់ផ្គង់ដែលអាចជ្រើសរើស` |
| routing outcome: reconciled, refused, accepted | `ត្រូវពិនិត្យជាមួយអ្នកផ្គត់ផ្គង់`, `អ្នកផ្គត់ផ្គង់បដិសេធ`, `អ្នកផ្គត់ផ្គង់បានទទួលការបញ្ជាទិញ` |
| consent note of the customer | `កំណត់ចំណាំការយល់ព្រមរបស់អតិថិជន` |
| issue of an order: manual review, payment mismatch, unresolved delivery | `ការបញ្ជាទិញត្រូវការពិនិត្យដោយដៃ`, `បញ្ហាការបង់ប្រាក់`, `ការផ្ញើមិនទាន់បញ្ចប់` |
| Telegram delivery of an alert: pending, delivered, failed | `កំពុងរង់ចាំផ្ញើ`, `បានផ្ញើរួច`, `ផ្ញើមិនបាន` |
| product of a supplier | `ទំនិញ` |
| mapping: unverified, verified, disabled | `មិនទាន់ផ្ទៀងផ្ទាត់`, `បានផ្ទៀងផ្ទាត់`, `បានបិទ` |
| stock that all customers of LimbLox share | `ស្តុករួម`. Never write it as a number of packages |
| stock status | `មានស្តុក`, `ជិតអស់ស្តុក`, `អស់ពីស្តុក`, `មិនដឹងស្តុក`, `ពិនិត្យមិនបាន` |
| stock could not be checked before sending a paid order | `មិនអាចពិនិត្យស្តុកបាន` |
| supplier API health | `ដំណើរការល្អ`, `មានបញ្ហាខ្លះ`, `ប្រើមិនបាន`, `មិនដឹង` |
| fresh, stale | `ទិន្នន័យថ្មី`, `ទិន្នន័យចាស់` |
| the number of LimbLox in the menu is not live | `ចាស់ ឬមិនដឹង` |
| to refresh, old data | `ផ្ទុកឡើងវិញ`, `ទិន្នន័យចាស់` |
| a package is on sale, off, paused | `កំពុងលក់`, `ឈប់លក់`, `បានផ្អាកលក់` |
| to pause the sale of a route of Robux, to start it | `ផ្អាកលក់`, `បើកលក់` |
| our money at a supplier, its limit for a message | `សមតុល្យ`, `កម្រិតជូនដំណឹង` |
| to mark as ... | `កំណត់ថា...` |
| payment problem, settled | `បញ្ហាការបង់ប្រាក់`, `ដោះស្រាយរួច` |
| optional field | `(បើមាន)` after the label |
| Cambodian time | `(ម៉ោងកម្ពុជា)` after the label |

---

## 4. Order Status

| `status` | Customers read | Admins read |
|---|---|---|
| `pending_payment` | `ស្កេន KHQR ដើម្បីបង់ប្រាក់` | `រង់ចាំបង់ប្រាក់` |
| `paid` | `បានទទួលប្រាក់ហើយ។ កំពុងផ្ញើជូនអ្នក...` | `បានបង់ប្រាក់` |
| `processing` | the same as for `paid` | `កំពុងផ្ញើ` |
| `completed` | `បញ្ចូលបានជោគជ័យ`, for a Roblox gift card `កាតរបស់អ្នករួចរាល់ហើយ` | `ជោគជ័យ` |
| `manual_review` | `យើងកំពុងពិនិត្យការបញ្ជាទិញរបស់អ្នក`, and the refund policy below | `ត្រូវពិនិត្យ` |
| `failed` | `ការបញ្ជាទិញនេះមិនជោគជ័យទេ`, that we have received the money (`km.order.failedText`), and the refund policy below | `មិនជោគជ័យ` |
| `failed`, never paid | `KHQR នេះផុតកំណត់ហើយ` | `មិនជោគជ័យ`, with the reason `មិនបានបង់ប្រាក់ទាន់ពេល` |

**Refund policy** (`km.support.refundPolicy`). The owner chose it word for word on 31 December 2026, and added the exception on 2 January 2027. It keeps its Khmer digits and `លេខសម្គាល់ការបញ្ជាទិញ (Order ID)`:

> ប្រសិនបើការបញ្ជាទិញរបស់អ្នកបរាជ័យ (Failed) បន្ទាប់ពីបានស្កេនបង់ប្រាក់រួចរាល់ សូមទាក់ទងមកកាន់ Telegram @devith_virgo ដោយភ្ជាប់មកជាមួយលេខសម្គាល់ការបញ្ជាទិញ (Order ID) និងរូបភាព KHQR (Bakong ឬ ABA) របស់អ្នក។ ក្រុមការងារនឹងផ្ទៀងផ្ទាត់ប្រតិបត្តិការ ហើយវេរប្រាក់សងវិញគ្រប់ចំនួនក្នុងរយៈពេល ១ ដល់ ២៤ ម៉ោង (លើកលែងតែករណីអតិថិជនបញ្ចូលឈ្មោះ ឬ ID គណនីខុស ហើយប្រព័ន្ធបានផ្ទេរជោគជ័យរួចរាល់)។

- In English: if your order fails after you paid, contact Telegram `@devith_virgo` with the order number and the picture of your KHQR (Bakong or ABA). We check the payment and send back the full amount within 1 to 24 hours, except when the customer entered a wrong name or ID and the delivery to that account succeeded. The Roblox page says the same before the payment, also for accounts that cannot get Robux (`km.robloxAccount.noRefund` and `rules`).
- Customers read it on `manual_review` and on `failed` after a payment, above the support button. `manual_review` needs it most: an admin pays the money back first and sets the order to `failed` after that.
- The app sends no money back by itself. Every order in the admin panel shows what to check before a refund (`kmAdmin.refundReminder`, also chosen by the owner). There is no status of its own for a refund: an order that was paid back is `failed`.
- On the screen of an order, the support button opens Telegram with a message that has the order number and the amount (`km.support.message`).

In the order history (`/my-orders`) customers read a short status, from `km.myOrders.status`: `រង់ចាំបង់ប្រាក់`, `បានទទួលប្រាក់`, `កំពុងផ្ញើ`, `ជោគជ័យ`, `កំពុងពិនិត្យ` (`manual_review`) and `មិនជោគជ័យ`.

**The three stages of an order.** The owner wants Khmer and English here, so a short English line stands under the Khmer title:

| Stage | English line |
|---|---|
| `pending_payment` | `Waiting for Bakong scan...`, for ABA Pay `Waiting for ABA scan...` |
| `paid`, `processing` | `Payment confirmed! Sending 56 Diamonds to your account (about 30 seconds to 2 minutes)...`, for a Roblox gift card `Payment confirmed! Preparing your gift card code (about 30 seconds to 2 minutes)...`, for Robux by Group Payout or Gamepass `Payment confirmed! Sending 100 Robux (Gamepass)...` without a time |
| `completed` | `Delivered!` |

While the order is `paid` or `processing`, a list shows how far it is:

| Step | Customers read |
|---|---|
| Done | `បានទទួលប្រាក់` |
| Now | `កំពុងផ្ញើទៅ Player6789`, for a Roblox gift card `កំពុងរៀបចំលេខកូដ` |
| Next | `អ្នកទទួលបាន ពេជ្រ 56 គ្រាប់` |

After 5 minutes the page stops asking by itself. The line with "about 30 seconds to 2 minutes" then disappears, because it is no longer true.

The other codes (payments, delivery attempts, PINs, reasons) are in `codes` of `kmAdmin.js`.

---

## 5. What Stays English

- Names: the games, their passes (Weekly Diamond Pass, Booyah Pass), Piphoptopup, Bakong, KHQR, ABA Pay, ABA Mobile, and for admins ABA PayWay.
- What the games themselves call User ID, Zone ID, UID and Username, so that customers find it there. For the same reason, these words stay as Roblox writes them: Robux, Pending (on the badge of the gift card), Profile, Display Name, Settings, More, Account Info, Security, 2-Step Verification and age check.
- The kinds of Roblox accounts: ROBLOX KIDS, ROBLOX SELECT, Unchecked and ROBLOX. "Unchecked" means that Roblox has not checked the age of the player.
- Group and Banned, which players use in Khmer too.
- Technical field names in the admin panel: SKU, Primary SKU, Backup SKU, PIN, ID, Gateway and Payload.
- What the server writes down for admins: error messages of suppliers, notes about payment problems, and how we know what a supplier can do. This last one has `lang="en"`.
- The line under the title of the three stages of an order (Section 4). Its element has `lang="en"`, so that screen readers pronounce it correctly.

---

## 6. How to Change a Text

1. **A text:** change it in `km.js` or `kmAdmin.js`. When a word of Section 3 or 4 changes, change it everywhere and also in this file.
2. **A new text:** add it to one of the two files and write its whole path in the component, for example `km.player.check`.
3. **An error:** the frontend chooses the text by `error.code` (`errors` in `km.js`) and never shows the English `message` of the server. A code without a text gets the one of `SERVER_ERROR`, so add new codes to `errors` and to `km.test.js`.
4. **A status, reason or delivery method:** add its code to `codes` in `kmAdmin.js`. Until then the admin panel shows the code in English.
5. **A package name or note:** the text that an admin types in the panel is shown as it is, so type it in Khmer. Only the English texts that the seeders and the API send are translated, by the patterns in `serverTexts` of `km.js`.

---

## 7. What the Tests Check

`npm run test -- --run` fails when a text in `km.js` or `kmAdmin.js`

- has no Khmer letter,
- contains a word or a spelling that this file rules out (`ទូទាត់`, `កុម្ម៉ង់`, `ម្តង`, `ប្តូរ`),
- contains an invisible character,
- is used in the code but missing in the files, or is in the files but no longer used.
