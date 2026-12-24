# RUNBOOK.md — ពេលហាងមានបញ្ហា / When the Shop Has a Problem

> សម្រាប់អ្នកដែលថែទាំហាង TopUpKH សូម្បីតែពេលយប់។ ផ្នែកនីមួយៗសរសេរជាពីរភាសា ហើយជំហានដូចគ្នា៖ ភាសាខ្មែរមុន បន្ទាប់មកភាសាអង់គ្លេស។
>
> For the person who looks after the shop, also at night. Every section has the same steps in two languages: first Khmer, then English.

> [!CAUTION]
> **ហាមប្ដូរ ឬលុប `APP_KEY` ក្នុង `.env.production` ជាដាច់ខាត!**
> បើ `APP_KEY` ប្ដូរ គ្មានអ្នកណាអាចអាន PIN Roblox ដែលបានរក្សាទុកទៀតទេ។ អតិថិជនមើលលេខកូដដែលបានទិញមិនឃើញ ហើយ PIN ក្នុងស្តុកលក់លែងបាន។ បើវាបានប្ដូរហើយ សូមទៅ[ផ្នែកទី 9](#9-app_key) ភ្លាម។
>
> **Never change or delete `APP_KEY` in `.env.production`!**
> With another `APP_KEY`, nobody can read the stored Roblox PINs any more. Customers cannot see the codes that they bought, and the PINs in stock cannot be sold. If it has changed already, go to [section 9](#9-app_key) at once.

---

## 1. Start Here

### ខ្មែរ៖ ចាប់ផ្ដើមនៅទីនេះ

1. ចូល server រួចពិនិត្យហាង៖
   ```bash
   ssh deploy@<server IP>
   cd ~/piphoptopup/docker
   ../scripts/healthcheck.sh
   ```
   សូមវាយពាក្យបញ្ជាទាំងអស់ក្នុង folder នេះ។ បើឃើញ `dc: command not found` សូមវាយពាក្យបញ្ជានេះមុន៖
   ```bash
   alias dc='docker compose --env-file ../.env.production -f docker-compose.prod.yml'
   ```
2. រកមើលបញ្ហាក្នុងតារាងនេះ៖

   | អ្នកឃើញអ្វី | ទៅ |
   |---|---|
   | ចូល server មិនបាន | បើកគេហទំព័ររបស់ក្រុមហ៊ុន server។ Server បើកឬនៅ? បានបង់ថ្លៃឬនៅ? |
   | `FAIL  mysql`, `FAIL  redis`, `FAIL  site` ឬ `Docker does not answer` | [ផ្នែកទី 5](#5-site-mysql-redis-and-disk) |
   | `FAIL  queue` ឬ `FAIL  scheduler` | [ផ្នែកទី 4](#4-queue-and-scheduler) |
   | អតិថិជនបានបង់ប្រាក់ហើយ តែការបញ្ជាទិញនៅតែ `pending_payment` (រង់ចាំបង់ប្រាក់) | [ផ្នែកទី 2](#2-bakong) |
   | ការបញ្ជាទិញនៅតែ `paid` (បានបង់ប្រាក់) | [ផ្នែកទី 4](#4-queue-and-scheduler) |
   | Telegram៖ `Bakong rejects our requests ...` | [ផ្នែកទី 2](#2-bakong) |
   | Telegram៖ សារផ្សេងទៀត អំពីការបញ្ជាទិញ អ្នកផ្គត់ផ្គង់ ឬ PIN | [ផ្នែកទី 3](#3-supplier-and-pins) |
   | បញ្ហាចាប់ផ្ដើមក្រោយពេល deploy | [ផ្នែកទី 8](#8-rollback) |
   | ទិន្នន័យបាត់ ឬខុស | [ផ្នែកទី 7](#7-restore) |
   | ហាងដំណើរការវិញហើយ តែបានឈប់លើសពី 15 នាទី | [ផ្នែកទី 6](#6-payments-after-an-outage) |

3. បើរកមិនឃើញក្នុងតារាង សូមមើលកំហុសចុងក្រោយរបស់កម្មវិធី។ កំហុសថ្មីបំផុតនៅខាងក្រោមគេ៖
   ```bash
   dc exec php sh -c 'grep -hE "\.(ERROR|CRITICAL|ALERT|EMERGENCY):" storage/logs/laravel-$(date -u +%F).log | tail -n 5 | cut -c 1-300'
   ```

**កុំភ័យ៖** បើហាងឈប់តិចជាង 15 នាទី គ្មានអ្វីបាត់ទេ។ ពេលហាងដំណើរការវិញ ប្រព័ន្ធរកឃើញការបង់ប្រាក់ដោយខ្លួនឯង។

### English: Start here

1. Log in to the server and check the shop:
   ```bash
   ssh deploy@<server IP>
   cd ~/piphoptopup/docker
   ../scripts/healthcheck.sh
   ```
   Run all commands in this folder. When you read `dc: command not found`, run this command first:
   ```bash
   alias dc='docker compose --env-file ../.env.production -f docker-compose.prod.yml'
   ```
2. Find the problem in this table:

   | What you see | Go to |
   |---|---|
   | You cannot log in to the server | Open the website of the server company. Is the server on? Is it paid? |
   | `FAIL  mysql`, `FAIL  redis`, `FAIL  site` or `Docker does not answer` | [Section 5](#5-site-mysql-redis-and-disk) |
   | `FAIL  queue` or `FAIL  scheduler` | [Section 4](#4-queue-and-scheduler) |
   | Customers have paid, but their orders stay `pending_payment` (រង់ចាំបង់ប្រាក់) | [Section 2](#2-bakong) |
   | Orders stay `paid` (បានបង់ប្រាក់) | [Section 4](#4-queue-and-scheduler) |
   | Telegram: `Bakong rejects our requests ...` | [Section 2](#2-bakong) |
   | Telegram: any other message about an order, a supplier or PINs | [Section 3](#3-supplier-and-pins) |
   | The problem began after a deploy | [Section 8](#8-rollback) |
   | Data is lost or wrong | [Section 7](#7-restore) |
   | The shop works again, but it was down for more than 15 minutes | [Section 6](#6-payments-after-an-outage) |

3. If it is not in the table, look at the last errors of the app. The newest one is at the bottom:
   ```bash
   dc exec php sh -c 'grep -hE "\.(ERROR|CRITICAL|ALERT|EMERGENCY):" storage/logs/laravel-$(date -u +%F).log | tail -n 5 | cut -c 1-300'
   ```

**Stay calm:** when the shop was down for less than 15 minutes, nothing is lost. As soon as it works again, it finds the payments by itself.

---

## 2. Bakong

### ខ្មែរ៖ Bakong មិនដំណើរការ ឬ token ផុតកំណត់

**សម្គាល់**
- Telegram៖ `Bakong rejects our requests, so no payment is found. Check BAKONG_TOKEN and the server address`។ សារនេះមកយ៉ាងច្រើនម្ដងក្នុងមួយម៉ោង។
- ឬអតិថិជនបានបង់ប្រាក់ហើយ តែការបញ្ជាទិញនៅតែ `pending_payment` (រង់ចាំបង់ប្រាក់)។
- `healthcheck.sh` មើលបញ្ហានេះមិនឃើញទេ។

**ធ្វើ**
1. សួរ Bakong។ ពាក្យបញ្ជានេះមិនបង់ប្រាក់ ហើយមិនប្ដូរអ្វីទេ៖
   ```bash
   dc exec -T php php artisan payments:check-gateway 2> /dev/null
   ```

   | ចម្លើយ | មានន័យថា | ត្រូវធ្វើ |
   |---|---|---|
   | `OK: driver real ...` | Bakong ដំណើរការល្អ | ទៅ[ផ្នែកទី 4](#4-queue-and-scheduler) |
   | `Failed: Bakong rejected the token ...` ឬ `Failed: BAKONG_TOKEN is not set.` | token ខុស ឬផុតកំណត់ | ធ្វើជំហានទី 2 និងទី 3 |
   | `Failed:` ផ្សេងទៀត | Bakong ឬ Internet របស់ server មានបញ្ហា | រង់ចាំ 10 នាទី រួចសួរម្ដងទៀត។ ពេល Bakong ដំណើរការវិញ ហាងក៏ដំណើរការវិញដែរ |

2. បើមិនទាន់មាន token ថ្មីទេ សូមបិទការលក់ជាមុនសិន។ បើមិនបិទទេ អតិថិជននៅតែបង់ប្រាក់បាន តែមិនទទួលបានអ្វី។ លុប token ចាស់ ឱ្យនៅសល់តែ `BAKONG_TOKEN=` រួចរក្សាទុក៖
   ```bash
   nano ../.env.production
   dc up -d
   ```
   ពេលនេះ គ្មានអ្នកណាអាចបញ្ជាទិញថ្មីបានទេ ហើយគ្មានអ្នកណាបាត់ប្រាក់ទេ។
3. យក token ថ្មីនៅ https://api-bakong.nbc.gov.kh ឬតាម `POST /v1/renew_token`។ ដាក់វាក្រោយ `BAKONG_TOKEN=` រួចរក្សាទុក៖
   ```bash
   nano ../.env.production
   dc up -d
   ```

**ពិនិត្យ**
- សួរ Bakong ម្ដងទៀត ដូចជំហានទី 1។ ចម្លើយត្រូវតែជា `OK: driver real ...`។ បើ Bakong នៅតែបដិសេធ token ថ្មី សូមទាក់ទងធនាគារជាតិ (NBC) ព្រោះគេអាចមិនទទួលអាសយដ្ឋានរបស់ server។
- បើបញ្ហាយូរជាង 15 នាទី សូមធ្វើ[ផ្នែកទី 6](#6-payments-after-an-outage)។
- token មួយប្រើបានប្រហែល 90 ថ្ងៃ។ សូមកត់ថ្ងៃផុតកំណត់ក្នុងប្រតិទិន។

### English: Bakong is down, or the token has expired

**Recognize**
- Telegram: `Bakong rejects our requests, so no payment is found. Check BAKONG_TOKEN and the server address`. This message comes at most once per hour.
- Or customers have paid, but their orders stay `pending_payment` (រង់ចាំបង់ប្រាក់).
- `healthcheck.sh` cannot see this problem.

**Do**
1. Ask Bakong. This command pays nothing and changes nothing:
   ```bash
   dc exec -T php php artisan payments:check-gateway 2> /dev/null
   ```

   | Answer | Meaning | What to do |
   |---|---|---|
   | `OK: driver real ...` | Bakong works | Go to [section 4](#4-queue-and-scheduler) |
   | `Failed: Bakong rejected the token ...` or `Failed: BAKONG_TOKEN is not set.` | The token is wrong or has expired | Do steps 2 and 3 |
   | Any other `Failed:` | Bakong or the internet connection of the server has a problem | Wait 10 minutes and ask again. When Bakong works again, the shop does too |

2. If you have no new token yet, close the checkout first. Otherwise customers can still pay, but they receive nothing. Delete the old token, so that only `BAKONG_TOKEN=` is left, and save the file:
   ```bash
   nano ../.env.production
   dc up -d
   ```
   Now nobody can place a new order, and nobody loses money.
3. Get a new token at https://api-bakong.nbc.gov.kh or with `POST /v1/renew_token`. Put it behind `BAKONG_TOKEN=` and save the file:
   ```bash
   nano ../.env.production
   dc up -d
   ```

**Check**
- Ask Bakong again as in step 1. The answer must be `OK: driver real ...`. If Bakong also rejects the new token, contact the National Bank (NBC), because they may not accept the address of the server.
- If the problem took longer than 15 minutes, do [section 6](#6-payments-after-an-outage).
- A token works for about 90 days. Write the day when it expires into your calendar.

---

## 3. Supplier and PINs

### ខ្មែរ៖ អ្នកផ្គត់ផ្គង់មានបញ្ហា ឬអស់ PIN

**សម្គាល់** តាមសារ Telegram៖

| សារ | មានន័យថា | ធ្វើ |
|---|---|---|
| `Order may already be delivered. Look for it in our account at the supplier ...` | អតិថិជនបានបង់ប្រាក់ហើយ។ អ្នកផ្គត់ផ្គង់ប្រហែលជាបានផ្ញើរួចហើយ | ជំហានទី 1 |
| `Order needs manual review` | អតិថិជនបានបង់ប្រាក់ហើយ តែមិនទាន់ទទួលបានអ្វីទេ | ជំហានទី 1 |
| `Late payment received ...` ឬ `Paid amount does not match the order ...` | អតិថិជនបានបង់ប្រាក់យឺត ឬខុសចំនួន។ យើងមិនទាន់ផ្ញើអ្វីទេ | ជំហានទី 1 |
| `Order was paid more than once ...` | អតិថិជនបានបង់ប្រាក់ពីរដង។ ការផ្ញើដំណើរការធម្មតា | សងប្រាក់ដែលលើស។ បើកការបញ្ជាទិញ រួចចុច `កំណត់ថាដោះស្រាយរួច` (Mark payment problem as settled) |
| `A supplier key is missing or rejected, so nothing of this supplier can be sold` | key របស់អ្នកផ្គត់ផ្គង់បាត់ ឬខុស។ អតិថិជនឃើញកំហុស (503) មុនពេលបង់ប្រាក់ ដូច្នេះគ្មានអ្នកណាបាត់ប្រាក់ទេ។ សារនេះមកយ៉ាងច្រើនម្ដងក្នុងមួយម៉ោង សម្រាប់អ្នកផ្គត់ផ្គង់មួយ | ជំហានទី 2 |
| `Few Roblox PINs left, please add more` | PIN នៅសល់តិចជាង 5 សម្រាប់តម្លៃកាតមួយ | ជំហានទី 3 |

**ធ្វើ**
1. បើក `https://<domain>/admin/orders?status=manual_review`។ បើកការបញ្ជាទិញនីមួយៗ ហើយមើលមូលហេតុ (Reason)៖

   | មូលហេតុ | ត្រូវធ្វើ |
   |---|---|
   | **`delivery_unclear` (មិនច្បាស់ថាបានផ្ញើហើយឬនៅ)** | **កុំទាន់ផ្ញើ ហើយកុំទាន់សងប្រាក់!** សូមរកមើលការបញ្ជាទិញនេះក្នុងគណនីរបស់យើងនៅអ្នកផ្គត់ផ្គង់ជាមុនសិន។ ទំព័រនៃការបញ្ជាទិញបង្ហាញឈ្មោះអ្នកផ្គត់ផ្គង់ និងលេខយោង។ បើបានផ្ញើហើយ សូមចុច `កំណត់ថាជោគជ័យ` (Mark completed)។ បើមិនបានផ្ញើទេ សូមធ្វើដូចបន្ទាត់ខាងក្រោម។ បើមិនពិនិត្យទេ យើងអាចផ្ញើ ឬសងប្រាក់ពីរដង |
   | `supplier_failed` (អ្នកផ្គត់ផ្គង់ផ្ញើមិនបាន), `out_of_stock` (អស់ពីស្តុក), `unsupported_value` (SKU គ្មានតម្លៃកាត) | អតិថិជនមិនបានទទួលអ្វីទេ។ សូមផ្ញើដោយខ្លួនឯង រួចចុច `កំណត់ថាជោគជ័យ` (Mark completed)។ ឬសងប្រាក់វិញ រួចចុច `កំណត់ថាមិនជោគជ័យ` (Mark failed) |
   | `late_payment` (បង់ប្រាក់យឺត), `amount_mismatch` (ចំនួនប្រាក់ខុស) | សូមផ្ទៀងផ្ទាត់ការបង់ប្រាក់ជាមួយគណនី Bakong ជាមុនសិន រួចធ្វើដូចបន្ទាត់ខាងលើ |

   - ចុចហើយ មិនអាចកែវិញបានទេ។ ប្រព័ន្ធមិនសងប្រាក់ជំនួសអ្នកទេ។
   - Roblox៖ ពេលចុច `កំណត់ថាជោគជ័យ` អតិថិជនទទួលបាន PIN ពីស្តុករបស់យើង។ បើអស់ស្តុក សូមបន្ថែម PIN ជាមុនសិន (ជំហានទី 3)។ បើមូលហេតុជា `delivery_unclear` ហើយអ្នកផ្គត់ផ្គង់បានលក់លេខកូដឱ្យយើងហើយ សូមបន្ថែមលេខកូដនោះទៅក្នុងស្តុក រួចចុច។
   - `unsupported_value`៖ សូមកែ SKU របស់កញ្ចប់នេះផង ឧទាហរណ៍ `RBX-PIN-10` សម្រាប់កាត $10។
2. key ខុស៖ ដាក់ key ត្រឹមត្រូវ។ ឈ្មោះរបស់ key មានក្នុង `.env.production.example`៖
   ```bash
   nano ../.env.production
   dc up -d
   ```
3. អស់ PIN៖ បើក `https://<domain>/admin/roblox/pins` ជ្រើសរើសតម្លៃកាត រួចបន្ថែម PIN ដោយដាក់មួយបន្ទាត់មួយ។
4. បើអ្នកផ្គត់ផ្គង់មានបញ្ហាយូរ៖ បើក `https://<domain>/admin/packages` រួចឈប់លក់កញ្ចប់ដែលផ្ញើមិនបាន (`ឈប់លក់`, Inactive)។

**ពិនិត្យ**
- `https://<domain>/admin/orders?status=manual_review` លែងមានការបញ្ជាទិញ។
- សាកបញ្ជាទិញកញ្ចប់ដែលថោកជាងគេដោយខ្លួនឯង។ វាត្រូវតែទៅជា `completed` (ជោគជ័យ)។

### English: The supplier has a problem, or there are no PINs left

**Recognize** by the message in Telegram:

| Message | Meaning | Do |
|---|---|---|
| `Order may already be delivered. Look for it in our account at the supplier ...` | The customer has paid. The supplier may have delivered the order already | Step 1 |
| `Order needs manual review` | The customer has paid, but has not received anything yet | Step 1 |
| `Late payment received ...` or `Paid amount does not match the order ...` | The customer has paid too late, or the wrong amount. We have not delivered anything yet | Step 1 |
| `Order was paid more than once ...` | The customer has paid twice. The delivery goes on as usual | Pay the extra money back. Open the order and click "Mark payment problem as settled" (`កំណត់ថាដោះស្រាយរួច`) |
| `A supplier key is missing or rejected, so nothing of this supplier can be sold` | The key of a supplier is missing or wrong. Customers get an error (503) before they pay, so nobody loses money. The message comes at most once per hour for each supplier | Step 2 |
| `Few Roblox PINs left, please add more` | Fewer than 5 PINs are left for one card value | Step 3 |

**Do**
1. Open `https://<domain>/admin/orders?status=manual_review`. Open each order and look at the reason (មូលហេតុ):

   | Reason | What to do |
   |---|---|
   | **`delivery_unclear` (មិនច្បាស់ថាបានផ្ញើហើយឬនៅ)** | **Do not deliver yet, and do not pay the money back yet!** First look for this order in our account at the supplier. The page of the order shows the name of the supplier and the reference. If it was delivered, click "Mark completed" (`កំណត់ថាជោគជ័យ`). If it was not delivered, do the same as in the next row. Without this check, we may deliver or pay back twice |
   | `supplier_failed` (អ្នកផ្គត់ផ្គង់ផ្ញើមិនបាន), `out_of_stock` (អស់ពីស្តុក), `unsupported_value` (SKU គ្មានតម្លៃកាត) | The customer has received nothing. Deliver the order by hand, then click "Mark completed" (`កំណត់ថាជោគជ័យ`). Or pay the money back, then click "Mark failed" (`កំណត់ថាមិនជោគជ័យ`) |
   | `late_payment` (បង់ប្រាក់យឺត), `amount_mismatch` (ចំនួនប្រាក់ខុស) | First compare the payment with the Bakong account, then do the same as in the row above |

   - A click cannot be undone. The app does not pay any money back for you.
   - Roblox: when you click "Mark completed", the customer gets a PIN from our stock. If the stock is empty, add a PIN first (step 3). If the reason is `delivery_unclear` and the supplier has already sold us a code, add that code to the stock, and then click.
   - `unsupported_value`: also correct the SKU of this package, for example `RBX-PIN-10` for a $10 card.
2. Wrong key: put in the right one. The names of the keys are in `.env.production.example`:
   ```bash
   nano ../.env.production
   dc up -d
   ```
3. No PINs left: open `https://<domain>/admin/roblox/pins`, choose the card value, and add the PINs, one per line.
4. If the problem of the supplier takes long: open `https://<domain>/admin/packages`, and stop selling the packages that cannot be delivered ("Inactive", `ឈប់លក់`).

**Check**
- `https://<domain>/admin/orders?status=manual_review` has no orders any more.
- Order the cheapest package yourself. It must become `completed` (ជោគជ័យ).

---

## 4. Queue and Scheduler

### ខ្មែរ៖ Queue ឬ scheduler ឈប់ដំណើរការ

**សម្គាល់**
- `FAIL  queue`៖ ការបញ្ជាទិញនៅតែ `paid` (បានបង់ប្រាក់) ហើយសារ Telegram មិនមកទេ។
- `FAIL  scheduler`៖ ការបញ្ជាទិញនៅតែ `pending_payment` (រង់ចាំបង់ប្រាក់) ទោះបីអតិថិជនបានបង់ប្រាក់ហើយក៏ដោយ។
- បើអ្នកផ្គត់ផ្គង់ផ្ញើយឺត ការបញ្ជាទិញអាចនៅ `processing` (កំពុងផ្ញើ) រហូតដល់ 25 នាទី។ នេះជារឿងធម្មតា។

**ធ្វើ**
1. ចាប់ផ្ដើមអ្វីដែលឈប់។ `dc rm` លុបតែ container ដែលមិនដំណើរការ ហើយមិនលុបទិន្នន័យទេ៖
   ```bash
   dc rm --force queue scheduler
   dc up -d
   ../scripts/healthcheck.sh --wait 90
   ```
2. បើនៅតែ `FAIL` សូមចាប់ផ្ដើមទាំងពីរឡើងវិញ ហើយលុប lock ចាស់៖
   ```bash
   dc restart queue scheduler
   dc exec php php artisan schedule:clear-cache
   ../scripts/healthcheck.sh --wait 90
   ```
3. បើនៅតែ `FAIL` សូមរកមូលហេតុ៖
   ```bash
   dc ps --all
   dc logs --tail 50 queue scheduler
   ```
4. ពេលវាដំណើរការវិញ សូមឱ្យ job ដែលបរាជ័យដំណើរការម្ដងទៀត ឧទាហរណ៍ សារ Telegram។ វាមិនផ្ញើជូនអតិថិជនពីរដងទេ៖
   ```bash
   dc exec php php artisan queue:retry all
   ```
5. បើការបញ្ជាទិញណាមួយនៅតែ `paid` ឬ `processing` លើសពី 25 នាទី សូមរកមើលវាក្នុងគណនីរបស់យើងនៅអ្នកផ្គត់ផ្គង់ជាមុនសិន។ បើគ្មាននៅទីនោះទេ សូមប្ដូរលេខបញ្ជាទិញក្នុងពាក្យបញ្ជានេះ ដើម្បីផ្ញើម្ដងទៀត។ បើវាមិនបង្ហាញអ្វីទេ មានន័យថាបានហើយ៖
   ```bash
   dc exec -e HOME=/tmp php php artisan tinker --execute="App\Jobs\FulfillOrderJob::dispatch(App\Models\Order::where('order_number', 'TKH-20260131-0001')->sole());"
   ```

**ពិនិត្យ**
- `healthcheck.sh` បង្ហាញ `ok` ទាំង 5។
- `https://<domain>/admin/orders?status=paid` លែងមានការបញ្ជាទិញក្រោយពីរបីនាទី។
- បើ scheduler ឈប់លើសពី 15 នាទី សូមធ្វើ[ផ្នែកទី 6](#6-payments-after-an-outage)។

### English: The queue or the scheduler does not work

**Recognize**
- `FAIL  queue`: orders stay `paid` (បានបង់ប្រាក់), and no Telegram messages arrive.
- `FAIL  scheduler`: orders stay `pending_payment` (រង់ចាំបង់ប្រាក់), although the customers have paid.
- When a supplier is slow, an order can stay `processing` (កំពុងផ្ញើ) for up to 25 minutes. This is normal.

**Do**
1. Start what has stopped. `dc rm` only removes containers that do not run, and it deletes no data:
   ```bash
   dc rm --force queue scheduler
   dc up -d
   ../scripts/healthcheck.sh --wait 90
   ```
2. If you still read `FAIL`, restart both and delete the old lock:
   ```bash
   dc restart queue scheduler
   dc exec php php artisan schedule:clear-cache
   ../scripts/healthcheck.sh --wait 90
   ```
3. If you still read `FAIL`, look for the reason:
   ```bash
   dc ps --all
   dc logs --tail 50 queue scheduler
   ```
4. When it works again, run the failed jobs again, for example the Telegram messages. This does not deliver anything twice:
   ```bash
   dc exec php php artisan queue:retry all
   ```
5. If an order stays `paid` or `processing` for more than 25 minutes, first look for it in our account at the supplier. If it is not there, change the order number in this command to send it again. When it prints nothing, it has worked:
   ```bash
   dc exec -e HOME=/tmp php php artisan tinker --execute="App\Jobs\FulfillOrderJob::dispatch(App\Models\Order::where('order_number', 'TKH-20260131-0001')->sole());"
   ```

**Check**
- `healthcheck.sh` shows 5 times `ok`.
- After a few minutes, `https://<domain>/admin/orders?status=paid` has no orders any more.
- If the scheduler was down for more than 15 minutes, do [section 6](#6-payments-after-an-outage).

---

## 5. Site, MySQL, Redis and Disk

### ខ្មែរ៖ ហាងបើកមិនបាន

**សម្គាល់**
- `FAIL  mysql`, `FAIL  redis` ឬ `FAIL  site`។
- ឬអតិថិជនបើកហាងមិនបាន ឬ `https://<domain>/healthz` មិនឆ្លើយ `200`។

> [!CAUTION]
> ហាមវាយ `docker volume prune` ឬ `dc down --volumes`! ពាក្យបញ្ជាទាំងនេះអាចលុប database ទាំងមូល។

**ធ្វើ**
1. មើលថា disk ពេញឬនៅ (`Use%`)។ បើ 95% ឡើងទៅ សូមលុប image ចាស់ៗ។ វាមិនលុបទិន្នន័យទេ៖
   ```bash
   df -h /
   docker image prune --force
   docker builder prune --force
   ```
2. ចាប់ផ្ដើមអ្វីដែលឈប់។ `dc rm` លុបតែ container ដែលមិនដំណើរការ ហើយមិនលុបទិន្នន័យទេ៖
   ```bash
   dc rm --force
   dc up -d
   ../scripts/healthcheck.sh --wait 90
   ```
3. បើនៅតែ `FAIL` សូមចាប់ផ្ដើមទាំងអស់ឡើងវិញ៖
   ```bash
   dc restart mysql redis php nginx
   ../scripts/healthcheck.sh --wait 90
   ```
4. បើនៅតែ `FAIL` សូមរកមូលហេតុ៖
   ```bash
   dc ps --all
   dc logs --tail 50 mysql redis php nginx
   ```

   | អ្នកឃើញអ្វី | ត្រូវធ្វើ |
   |---|---|
   | `Docker does not answer` | ចូលជា root រួចវាយ `systemctl restart docker`។ បន្ទាប់មក ធ្វើជំហានទី 2 |
   | `certificate has expired` | ធ្វើជំហានទី 5 |
   | `Could not resolve host` | domain ផុតកំណត់ ឬ DNS ខុស។ ទាក់ទងក្រុមហ៊ុនលក់ domain |
   | `mysql` ចាប់ផ្ដើមមិនបាន ហើយ disk មិនពេញ | database អាចខូច។ កុំលុបអ្វីទាំងអស់។ សូមធ្វើ "server ថ្មី" ក្នុង[ផ្នែកទី 7](#7-restore) |
   | បញ្ហាចាប់ផ្ដើមក្រោយពេល deploy | [ផ្នែកទី 8](#8-rollback) |

5. ធ្វើ certificate ថ្មី៖
   ```bash
   dc run --rm certbot renew --webroot -w /var/www/certbot
   dc exec nginx nginx -s reload
   ```

**ពិនិត្យ**
- `healthcheck.sh` បង្ហាញ `ok` ទាំង 5 ហើយអ្នកបើកហាងក្នុងទូរសព្ទបាន។
- បើហាងឈប់លើសពី 15 នាទី សូមធ្វើ[ផ្នែកទី 6](#6-payments-after-an-outage)។

### English: The shop does not open

**Recognize**
- `FAIL  mysql`, `FAIL  redis` or `FAIL  site`.
- Or customers cannot open the shop, or `https://<domain>/healthz` does not answer with `200`.

> [!CAUTION]
> Never run `docker volume prune` or `dc down --volumes`! These commands can delete the whole database.

**Do**
1. Look whether the disk is full (`Use%`). At 95% or more, delete the old images. This deletes no data:
   ```bash
   df -h /
   docker image prune --force
   docker builder prune --force
   ```
2. Start what has stopped. `dc rm` only removes containers that do not run, and it deletes no data:
   ```bash
   dc rm --force
   dc up -d
   ../scripts/healthcheck.sh --wait 90
   ```
3. If you still read `FAIL`, restart everything:
   ```bash
   dc restart mysql redis php nginx
   ../scripts/healthcheck.sh --wait 90
   ```
4. If you still read `FAIL`, look for the reason:
   ```bash
   dc ps --all
   dc logs --tail 50 mysql redis php nginx
   ```

   | What you see | What to do |
   |---|---|
   | `Docker does not answer` | Log in as root and run `systemctl restart docker`. Then do step 2 |
   | `certificate has expired` | Do step 5 |
   | `Could not resolve host` | The domain has expired, or the DNS record is wrong. Contact the company that sold you the domain |
   | `mysql` does not start, and the disk is not full | The database may be damaged. Do not delete anything. Do "New server" in [section 7](#7-restore) |
   | The problem began after a deploy | [Section 8](#8-rollback) |

5. Get a new certificate:
   ```bash
   dc run --rm certbot renew --webroot -w /var/www/certbot
   dc exec nginx nginx -s reload
   ```

**Check**
- `healthcheck.sh` shows 5 times `ok`, and you can open the shop on your phone.
- If the shop was down for more than 15 minutes, do [section 6](#6-payments-after-an-outage).

---

## 6. Payments after an Outage

### ខ្មែរ៖ រកការបង់ប្រាក់ ក្រោយពេលឈប់យូរ

**សម្គាល់**
- Bakong, scheduler ឬហាងទាំងមូលបានឈប់លើសពី 15 នាទី។
- អតិថិជនថាបានបង់ប្រាក់ហើយ តែការបញ្ជាទិញជា `failed` (មិនជោគជ័យ) ដោយសារ `payment_expired` (មិនបានបង់ប្រាក់ទាន់ពេល)។

**ធ្វើ**
1. ជួសជុលបញ្ហាឱ្យរួចជាមុនសិន រួចឱ្យប្រព័ន្ធសួរ Bakong ម្ដងទៀត អំពីការបញ្ជាទិញដែលមិនទាន់បង់ប្រាក់ ក្នុង 24 ម៉ោងចុងក្រោយ។ ពាក្យបញ្ជានេះបង្ហាញចំនួនរបស់វា៖
   ```bash
   dc exec -e HOME=/tmp php php artisan tinker --execute="echo App\Models\Order::where('failure_reason', 'payment_expired')->where('created_at', '>', now()->subHours(24))->update(['expires_at' => now()]);"
   ```

**ពិនិត្យ**
- រង់ចាំ 15 នាទី។ បើប្រព័ន្ធរកឃើញការបង់ប្រាក់ Telegram ផ្ញើសារ `Late payment received, order needs manual review`។ សូមធ្វើជំហានទី 1 នៃ[ផ្នែកទី 3](#3-supplier-and-pins)។
- បើនៅតែរកការបង់ប្រាក់របស់អតិថិជនមិនឃើញ សូមរកវាក្នុងគណនី Bakong តាមម៉ោង និងចំនួនប្រាក់ រួចផ្ញើ ឬសងប្រាក់វិញដោយខ្លួនឯង។

### English: Find the payments after a long outage

**Recognize**
- Bakong, the scheduler or the whole shop was down for more than 15 minutes.
- Customers say that they have paid, but the order is `failed` (មិនជោគជ័យ) because of `payment_expired` (មិនបានបង់ប្រាក់ទាន់ពេល).

**Do**
1. Repair the problem first. Then let the app ask Bakong again about the unpaid orders of the last 24 hours. This command prints how many there are:
   ```bash
   dc exec -e HOME=/tmp php php artisan tinker --execute="echo App\Models\Order::where('failure_reason', 'payment_expired')->where('created_at', '>', now()->subHours(24))->update(['expires_at' => now()]);"
   ```

**Check**
- Wait 15 minutes. When the app finds a payment, Telegram sends the message `Late payment received, order needs manual review`. Do step 1 of [section 3](#3-supplier-and-pins).
- If the payment of a customer is still not found, look for it in the Bakong account by its time and amount. Then deliver the order or pay the money back by hand.

---

## 7. Restore

### ខ្មែរ៖ យក backup មកដាក់វិញ

**សម្គាល់**
- ការបញ្ជាទិញ កញ្ចប់ ឬ PIN ជាច្រើនបាត់ ឬខុស។ បើខុសតែមួយ សូមកែវាក្នុងផ្នែកគ្រប់គ្រង។ កុំ restore។

**មុនពេលធ្វើ៖** database ទាំងមូលនឹងត្រឡប់ទៅពេលនៃ backup។ ការបញ្ជាទិញក្រោយពេលនោះ នឹងលែងមានក្នុងហាង។ Script រក្សាទុកទិន្នន័យបច្ចុប្បន្នក្នុង file មួយជាមុនសិន។

**ធ្វើ**
1. មើលបញ្ជី backup រួចជ្រើសរើសមួយ។ Script សួរឈ្មោះ database (`topupkh`)។ ហាងបិទប្រហែល 2 នាទី៖
   ```bash
   ../scripts/restore-db.sh
   ../scripts/restore-db.sh ~/backups/topupkh-2026-01-31-020000.sql.gz
   ```
2. បើ script បង្ហាញ `Pending` នៅចុងក្រោយ សូមវាយពាក្យបញ្ជាទី 1 ដែលវាបង្ហាញ។ វាធ្វើឱ្យ database ចាស់ត្រូវនឹងហាងបច្ចុប្បន្ន។

**ពិនិត្យ**
- Script បង្ហាញ `ok` ចំនួន 5 នៅចុងក្រោយ។
- បើកទំព័រការបញ្ជាទិញ។ ការបញ្ជាទិញថ្មីបំផុត ត្រូវនៅមុនពេល backup បន្តិច។
- មើលការបង់ប្រាក់ក្នុងគណនី Bakong ចាប់ពីពេល backup។ បើអតិថិជនបានបង់ប្រាក់ តែមិនបានទទួលអ្វីទេ សូមផ្ញើ ឬសងប្រាក់វិញដោយខ្លួនឯង។
- បើ backup មិនទាន់ដល់ 45 នាទីទេ ការបញ្ជាទិញដែលបានផ្ញើក្រោយ backup អាចផ្ញើម្ដងទៀត។ សូមពិនិត្យក្នុងគណនីរបស់យើងនៅអ្នកផ្គត់ផ្គង់។
- PIN Roblox ដែលបានលក់ក្រោយ backup លក់លែងបានទៀតហើយ (`void`, លែងប្រើ)។ អ្នកអាចបន្ថែមបញ្ជី PIN ដដែលម្ដងទៀត។ ប្រព័ន្ធរំលង PIN ដែលមានរួចហើយ។
- បើជ្រើសរើស backup ខុស សូម restore file ដែល script បានរក្សាទុក។ ឈ្មោះរបស់វានៅក្រោយ `The data from before is in`។

**Server ថ្មី** (server ចាស់ខូច)៖
1. ធ្វើផ្នែកទី 1 ដល់ទី 5 នៃ [DEPLOYMENT.md](DEPLOYMENT.md)។ **ត្រូវប្រើ `APP_KEY` ចាស់** ពី password manager។
2. ចម្លង backup ចុងក្រោយទៅ `~/backups` រួចដាក់វាក្នុង database ថ្មី៖
   ```bash
   dc build
   dc up -d --wait mysql redis
   ../scripts/restore-db.sh ~/backups/topupkh-2026-01-31-020000.sql.gz
   ```
3. ពេលឃើញ `The database topupkh has the data of the backup now.` សូមបើកហាង តែកុំទាន់លក់ Roblox៖
   ```bash
   dc run --rm php php artisan migrate --force
   dc run --rm -e HOME=/tmp php php artisan tinker --execute="App\Models\Game::where('slug', 'roblox')->update(['is_active' => false]);"
   dc up -d
   ../scripts/healthcheck.sh --wait 90
   ```
4. PIN ដែលបានលក់ក្រោយ backup អាចលក់ម្ដងទៀត ព្រោះ backup មិនដឹងថាវាលក់ហើយ។ PIN ចាស់ជាងគេលក់មុនគេ។ សូមរាប់កាតដែលបានលក់ក្រោយ backup ក្នុងគណនី Bakong រួចបិទ PIN ចំនួនប៉ុណ្ណោះ។ ឧទាហរណ៍ កាត $10 ចំនួន 3៖
   ```bash
   dc exec -e HOME=/tmp php php artisan tinker --execute="echo App\Models\PinCode::where('status', 'available')->where('value_usd', 10)->orderBy('id')->limit(3)->update(['status' => 'void']);"
   ```
5. លក់ Roblox វិញ៖
   ```bash
   dc exec -e HOME=/tmp php php artisan tinker --execute="App\Models\Game::where('slug', 'roblox')->update(['is_active' => true]);"
   ```
6. រៀបចំ backup និងការតាមដានហាងឡើងវិញ៖ ធ្វើផ្នែកទី 9 និងទី 10 នៃ [DEPLOYMENT.md](DEPLOYMENT.md)។

### English: Restore a backup

**Recognize**
- Many orders, packages or PINs are lost or wrong. If only one of them is wrong, correct it in the admin panel. Do not restore.

**Before you do it:** the whole database goes back to the time of the backup. Orders from after that time will be gone from the shop. The script first saves the present data in a file.

**Do**
1. Look at the list of backups and choose one. The script asks for the name of the database (`topupkh`). The shop is closed for about 2 minutes:
   ```bash
   ../scripts/restore-db.sh
   ../scripts/restore-db.sh ~/backups/topupkh-2026-01-31-020000.sql.gz
   ```
2. If the script shows `Pending` at the end, run the first command that it prints. It makes the old database fit the present shop.

**Check**
- The script shows 5 times `ok` at the end.
- Open the page with the orders. The newest order must be from shortly before the backup.
- Look at the payments in the Bakong account since the time of the backup. If a customer has paid but received nothing, deliver the order or pay the money back by hand.
- If the backup is less than 45 minutes old, orders that were delivered after the backup can be delivered again. Check this in our account at the supplier.
- Roblox PINs that were sold after the backup cannot be sold again (`void`, លែងប្រើ). You can add the same list of PINs again. The app skips the ones that it already has.
- If you chose the wrong backup, restore the file that the script has saved. Its name is behind `The data from before is in`.

**New server** (the old one is broken):
1. Do sections 1 to 5 of [DEPLOYMENT.md](DEPLOYMENT.md). **You must use the old `APP_KEY`** from the password manager.
2. Copy the last backup to `~/backups`, then load it into the new database:
   ```bash
   dc build
   dc up -d --wait mysql redis
   ../scripts/restore-db.sh ~/backups/topupkh-2026-01-31-020000.sql.gz
   ```
3. When you read `The database topupkh has the data of the backup now.`, open the shop, but do not sell Roblox yet:
   ```bash
   dc run --rm php php artisan migrate --force
   dc run --rm -e HOME=/tmp php php artisan tinker --execute="App\Models\Game::where('slug', 'roblox')->update(['is_active' => false]);"
   dc up -d
   ../scripts/healthcheck.sh --wait 90
   ```
4. PINs that were sold after the backup could be sold again, because the backup does not know that they are sold. The oldest PINs are sold first. Count the cards that were sold after the backup in the Bakong account, and make that number of PINs void. For example, 3 cards of $10:
   ```bash
   dc exec -e HOME=/tmp php php artisan tinker --execute="echo App\Models\PinCode::where('status', 'available')->where('value_usd', 10)->orderBy('id')->limit(3)->update(['status' => 'void']);"
   ```
5. Sell Roblox again:
   ```bash
   dc exec -e HOME=/tmp php php artisan tinker --execute="App\Models\Game::where('slug', 'roblox')->update(['is_active' => true]);"
   ```
6. Set up the backups and the monitoring again: do sections 9 and 10 of [DEPLOYMENT.md](DEPLOYMENT.md).

---

## 8. Rollback

### ខ្មែរ៖ ត្រឡប់ទៅ version ចាស់

**សម្គាល់**
- `deploy.sh` ឈប់ដោយមានកំហុស ឬហាងមានបញ្ហាក្រោយពេល deploy។

**ធ្វើ**
1. បើ `deploy.sh` ឈប់ វាបង្ហាញពាក្យបញ្ជាដែលត្រូវវាយ។ សូមធ្វើតាមវា។ បើមិនដូច្នេះទេ សូមរកបន្ទាត់ `ok` ចុងក្រោយ មុន version ដែលមានបញ្ហា ហើយយកលេខរបស់វា ជំនួស `1a2b3c4`៖
   ```bash
   tail ../deploys.log
   ../scripts/deploy.sh 1a2b3c4
   ```
2. ធ្វើជំហាននេះតែពេល version ចាស់មានកំហុសជាមួយ database ថ្មី។ សូម restore backup ដែល `deploy.sh` បានធ្វើនៅពេល deploy។ ការបញ្ជាទិញក្រោយពេលនោះ នឹងលែងមានក្នុងហាង ([ផ្នែកទី 7](#7-restore))៖
   ```bash
   ../scripts/restore-db.sh
   ../scripts/restore-db.sh ~/backups/topupkh-2026-01-31-020000.sql.gz
   ```

**ពិនិត្យ**
- `deploy.sh` បង្ហាញ `Done. The shop runs ...` នៅចុងក្រោយ។
- បើកហាង ហើយបើកការបញ្ជាទិញមួយក្នុងផ្នែកគ្រប់គ្រង។
- ពេល version ថ្មីដែលបានកែរួចហើយ មាននៅលើ `main` សូមវាយ៖
   ```bash
   git checkout main
   ../scripts/deploy.sh
   ```

### English: Go back to an older version

**Recognize**
- `deploy.sh` has stopped with an error, or the shop has a problem since a deploy.

**Do**
1. When `deploy.sh` has stopped, it prints the commands that you need. Follow them. Otherwise look for the last line with `ok` before the version with the problem, and put its number in the place of `1a2b3c4`:
   ```bash
   tail ../deploys.log
   ../scripts/deploy.sh 1a2b3c4
   ```
2. Do this step only when the old version has errors with the new database. Restore the backup that `deploy.sh` made at the time of the deploy. Orders from after that time will be gone from the shop ([section 7](#7-restore)):
   ```bash
   ../scripts/restore-db.sh
   ../scripts/restore-db.sh ~/backups/topupkh-2026-01-31-020000.sql.gz
   ```

**Check**
- `deploy.sh` shows `Done. The shop runs ...` at the end.
- Open the shop, and open an order in the admin panel.
- When the corrected new version is on `main`, run:
   ```bash
   git checkout main
   ../scripts/deploy.sh
   ```

---

## 9. APP_KEY

> [!CAUTION]
> **`APP_KEY` គឺជាកូនសោសម្រាប់ PIN Roblox ទាំងអស់។ បើបាត់កូនសោនេះ PIN ទាំងអស់ក៏បាត់ជារៀងរហូតដែរ។ ត្រូវរក្សាទុកវាក្នុង password manager។**
>
> **`APP_KEY` is the key to all Roblox PINs. If it is lost, all PINs are lost forever. Keep it in the password manager.**

### ខ្មែរ៖ APP_KEY បានប្ដូរ

**សម្គាល់**
- ទំព័រ `https://<domain>/admin/roblox/pins` មានកំហុស ហើយអតិថិជនបើកលេខកូដរបស់ខ្លួនមិនបាន។
- កំហុសចុងក្រោយ ([ផ្នែកទី 1](#1-start-here) ជំហានទី 3) ជា `The MAC is invalid.`។
- `healthcheck.sh` មើលបញ្ហានេះមិនឃើញទេ ហើយហាងនៅតែទទួលប្រាក់។ ដូច្នេះ សូមធ្វើភ្លាម។

**ធ្វើ**
1. យក `APP_KEY` ចាស់ពី password manager មកដាក់វិញ៖
   ```bash
   nano ../.env.production
   dc up -d
   ```

**ពិនិត្យ**
- ទំព័រ `https://<domain>/admin/roblox/pins` បង្ហាញ 4 តួចុងក្រោយនៃ PIN នីមួយៗ។
- ដោះស្រាយការបញ្ជាទិញក្នុង `https://<domain>/admin/orders?status=manual_review` ([ផ្នែកទី 3](#3-supplier-and-pins))។

**បើមានគេលួច `APP_KEY`៖** មានតែករណីនេះទេ ដែលត្រូវប្ដូរវា។
1. ធ្វើ backup ហើយបង្កើត key ថ្មី៖
   ```bash
   ../scripts/backup-db.sh
   echo "base64:$(openssl rand -base64 32)"
   ```
2. ក្នុង `.env.production` សូមដាក់ key ចាស់ក្រោយ `APP_PREVIOUS_KEYS=` (បន្ថែមបន្ទាត់នេះ) និង key ថ្មីក្រោយ `APP_KEY=`៖
   ```bash
   nano ../.env.production
   dc up -d
   ```
3. រក្សាទុក key ទាំងពីរក្នុង password manager។ ហាមលុប `APP_PREVIOUS_KEYS` ព្រោះ PIN ចាស់ត្រូវការវា។
4. កុំបន្ថែមបញ្ជី PIN ចាស់ម្ដងទៀត។ ប្រព័ន្ធលែងស្គាល់ PIN ចាស់ហើយ ដូច្នេះវាអាចលក់ PIN ដដែលពីរដង។

### English: APP_KEY has changed

**Recognize**
- The page `https://<domain>/admin/roblox/pins` shows an error, and customers cannot open their codes.
- The last error ([section 1](#1-start-here), step 3) is `The MAC is invalid.`.
- `healthcheck.sh` cannot see this problem, and the shop still takes money. So do it at once.

**Do**
1. Put the old `APP_KEY` back. It is in the password manager:
   ```bash
   nano ../.env.production
   dc up -d
   ```

**Check**
- The page `https://<domain>/admin/roblox/pins` shows the last 4 characters of each PIN.
- Settle the orders in `https://<domain>/admin/orders?status=manual_review` ([section 3](#3-supplier-and-pins)).

**If somebody has stolen the `APP_KEY`:** only in this case it must be changed.
1. Make a backup, and create a new key:
   ```bash
   ../scripts/backup-db.sh
   echo "base64:$(openssl rand -base64 32)"
   ```
2. In `.env.production`, put the old key behind `APP_PREVIOUS_KEYS=` (add this line) and the new key behind `APP_KEY=`:
   ```bash
   nano ../.env.production
   dc up -d
   ```
3. Keep both keys in the password manager. Never delete `APP_PREVIOUS_KEYS`, because the old PINs need it.
4. Do not add an old list of PINs again. The app does not recognize the old PINs any more, so it could sell the same PIN twice.

---

## 10. Scripts

Script ទាំងអស់នៅក្នុង folder `scripts/`។ វាមិនបង្ហាញ password ទេ។

All scripts are in the folder `scripts/`. They never show a password.

| Script | ធ្វើអ្វី / What it does | Exit code |
|---|---|---|
| `healthcheck.sh [--quiet] [--wait <seconds>]` | ពិនិត្យគ្រប់ផ្នែកនៃហាង។ `--quiet` បង្ហាញតែបញ្ហា<br>Checks every part of the shop. `--quiet` only shows problems | `0` works, `1` site, `2` nothing was checked, `3` MySQL, `4` Redis, `5` queue or scheduler |
| `backup-db.sh [--keep-all]` | រក្សាទុក database រួចលុប backup ចាស់។ `--keep-all` មិនលុបអ្វីទេ<br>Saves the database, then deletes old backups. `--keep-all` deletes nothing | `0` saved, `1` failed, `2` did not start |
| `restore-db.sh [--confirm <database>] [<file>]` | យក backup មកដាក់វិញ។ បើគ្មាន file វាបង្ហាញបញ្ជី backup។ បើមាន `--confirm` វាមិនសួរទេ<br>Restores a backup. Without a file, it shows the backups. With `--confirm`, it does not ask | `0` restored, `1` failed, `2` nothing was changed |
| `deploy.sh [--dry-run] [<commit>]` | ដាក់ version ថ្មី ឬត្រឡប់ទៅ version ចាស់។ `--dry-run` បង្ហាញតែជំហាន<br>Starts the newest version, or an older one. `--dry-run` only shows the steps | `0` works, `1` a step failed, `2` did not start |

អ្នកអាចប្ដូរការកំណត់ ដោយដាក់វាមុខពាក្យបញ្ជា។

You can change a setting by putting it in front of the command:
```bash
BACKUP_KEEP_DAYS=30 ../scripts/backup-db.sh
```

| ការកំណត់ / Setting | Default | សម្រាប់អ្វី / For |
|---|---|---|
| `BACKUP_DIR` | `~/backups` | Folder សម្រាប់ backup<br>The folder with the backups |
| `BACKUP_KEEP_DAYS` | `7` | រក្សាទុក backup ប៉ុន្មានថ្ងៃ<br>For how many days a backup is kept |
| `HEALTHCHECK_URL` | `https://<DOMAIN>/healthz` | អាសយដ្ឋានដែល `healthcheck.sh` ពិនិត្យ<br>The address that `healthcheck.sh` asks |
| `OPS_ENV_FILE`, `OPS_COMPOSE_FILE` | `.env.production`, `docker/docker-compose.prod.yml` | File ផ្សេង សម្រាប់តេស្ត<br>Other files, for tests |

`deploys.log` ក្នុង folder របស់គម្រោង មានបន្ទាត់មួយសម្រាប់ការ deploy នីមួយៗ៖ ម៉ោងកម្ពុជា លទ្ធផល លេខ commit និងចំណងជើង។ បន្ទាត់ទីមួយជា version មុនពេល deploy លើកដំបូង។

`deploys.log` in the project folder has one line for every deploy: the time in Cambodia, the result, the commit and its title. The first line is the version from before the first deploy.

---

*Related docs: `DEPLOYMENT.md`, `ARCHITECTURE.md`*
