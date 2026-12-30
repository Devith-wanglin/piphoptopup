# ABA PayWay Onboarding Checklist

What to send to ABA Bank to get the production `PAYWAY_MERCHANT_ID` and `PAYWAY_API_KEY`. Until they arrive, customers can only choose the Bakong KHQR.

Contacts named in the PayWay documentation: `paywaysales@ababank.com` (production credentials), `digitalsupport@ababank.com` (technical support). Ask them which business documents they need.

## 1. Before you apply

ABA may open these addresses, and PayWay must be able to reach the webhook.

- [ ] `https://preabdevith.site` shows the shop. On 30 December 2026 it answered 404.
- [ ] `https://preabdevith.site/orders` opens the shop too, not a 404. The app has no page of its own there: it goes to `/` and shows the open order. On Vercel, `frontend/vercel.json` sends unknown addresses to the app.
- [ ] `https://api.preabdevith.site/healthz` answers 200. On 30 December 2026 the DNS record still named another server.
- [ ] `curl -4 https://ifconfig.me` on the server prints `139.180.153.238`.

## 2. Details to submit

| Detail | Value |
|---|---|
| Storefront domain | `https://preabdevith.site` |
| API / webhook domain | `https://api.preabdevith.site` |
| Webhook callback URL (`return_url`) | `https://api.preabdevith.site/api/webhooks/payway` |
| Redirect / success URL (`continue_success_url`) | `https://preabdevith.site/orders` |
| Outbound IPv4 of the server | `139.180.153.238` |
| Currency | USD |
| API calls we make | `purchase` and `check-transaction-2` |

## 3. Ask ABA to do this

- [ ] Put both domains and the IPv4 address into the whitelist of the **production** merchant profile. Otherwise every payment fails with code 6 or 81.
- [ ] Enable the payment option `abapay_khqr_deeplink` (KHQR and the link to the ABA app). Otherwise every payment fails with code 23.
- [ ] Say whether the callback has a signature. The documentation we have names none, so the app trusts nothing in it and asks PayWay about the payment.

## 4. What you get back

- [ ] Production merchant ID and production API key. The keys of the sandbox do not work there.
- [ ] Confirmation that the base URL is `https://checkout.payway.com.kh`.

The API key is a secret, although PayWay calls it the public key. Never put it into chat, email, a screenshot or git.

## 5. When the keys arrive

The version on the server must contain the PayWay driver.

1. Set these in `.env.production` on the server, and nowhere else. `ABA_DRIVER` stays empty for now, so customers do not see ABA Pay yet:
   ```
   ABA_DRIVER=
   PAYWAY_BASE_URL=https://checkout.payway.com.kh
   PAYWAY_MERCHANT_ID=
   PAYWAY_API_KEY=
   PAYWAY_CALLBACK_URL=https://api.preabdevith.site/api/webhooks/payway
   PAYWAY_SUCCESS_URL=https://preabdevith.site/orders
   ```
2. Test the keys. This must end with `OK: driver payway`:
   ```bash
   dc run --rm -e ABA_DRIVER=payway php php artisan payments:check-gateway --aba
   ```
3. Set `ABA_DRIVER=payway` and run `dc up -d`. Customers can choose ABA Pay from this moment.
4. Pay one cheap order with ABA Pay yourself at once. It must become `paid` and be delivered, and the money must arrive in your ABA merchant account.
5. If something fails, set `ABA_DRIVER=` again and run `dc up -d`. The Bakong KHQR is not affected.
