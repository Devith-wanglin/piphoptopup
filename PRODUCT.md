# Product

<!-- impeccable:product-schema 1 -->

## Platform

web

## Users
Young game players in Cambodia, almost always on a phone. They play Mobile Legends, Free Fire or Roblox, want diamonds or Robux now, and pay with their bank app.

The admin panel has a second user: the owner of the shop, who watches orders, stock, prices and balances, also from a phone.

## Product Purpose
A shop where players top up a game in three steps: enter the player ID or username, choose a package, scan a KHQR. The delivery is automatic. Success means that a paid order arrives without anybody's help, and that nobody pays twice or for the wrong account.

## Positioning
- Fast, and no account is needed.
- Everything is in simple Khmer, and the payment is a KHQR that Cambodian bank apps can scan.
- Trustworthy: the shop checks the player's name and the stock before the payment, and never asks for a password.

## Operating Context
- Customers often buy on the same phone that has their bank app. So they take a screenshot of the KHQR or open the bank app from the page.
- Customers without an account find an order again only on the same device.
- Orders with a problem go to `manual_review`, and the owner gets a message in Telegram.
- Support is Telegram `@devith_virgo`. When an order fails after the payment, the customer sends the order number and the picture of the KHQR there. The owner checks the payment and sends back the full amount by hand, within 1 to 24 hours.

## Capabilities and Constraints
- Games: Mobile Legends (player ID and zone), Free Fire (player ID), Roblox (Robux to an account, or a gift card with a code).
- An account is optional. It only adds the order history.
- Payment: Bakong KHQR. ABA Pay exists in the code and is switched off.
- Never show the name of a supplier to customers. Their names are only in the admin panel.
- Never promise a delivery time that the supplier does not promise. Sent Robux can take seconds, minutes or days, and the page says which before the payment.
- Say the rules of Roblox (age check, receive limits, Pending) before the payment, because sent Robux cannot be taken back.

## Brand Commitments
- The name is **Piphoptopup**, confirmed by the owner on 31 December 2026. It replaces "TopUpKH".
- The language is simple Khmer. The glossary and the writing rules are in `Docs/UI-TEXT.md`. Some texts there were chosen by the owner word for word, so ask before changing them.

## Evidence on Hand
- No testimonials, ratings, numbers of customers or press. Do not invent any.
- Prices, stock and delivery times come from the API. Do not write them into a page.

## Product Principles
1. A customer always knows what happens next and whether to pay again.
2. Check before the payment, not after it.
3. Be honest about time, stock and rules, also when it sells less.
4. The phone comes first. Every step works at 375 px with one hand.
5. Few words, everyday Khmer.

## Accessibility & Inclusion
Labels on every input, full use with a keyboard, texts for screen readers, and no information by color alone. Checked at 375 px and 768 px.
