=== Noksha ===
Contributors: noksha
Requires at least: 6.6
Requires PHP: 8.1
Stable tag: 0.1.5
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Bangladesh-first landing pages with checkout, payments, and analytics.

== Description ==

Build a one-page offer, take cash on delivery, bKash, Nagad, or SSLCommerz on that page, and read the sales from a branded dashboard. The admin is English and Bengali. Colors and type are style tokens.

== External services ==

Noksha connects to the third-party services below only when the site owner turns a feature on and enters that service's credentials or IDs. Nothing is sent until then.

= Meta Pixel and Meta Conversions API (Facebook) =

Used to measure ad results. With a Pixel ID set, landing pages load the Pixel script from connect.facebook.net in the visitor's browser and send page view, checkout and purchase events. With a Conversions API token set, the server also sends the purchase event to graph.facebook.com when an order is placed: order value, currency, event ID, the buyer's phone, email, first and last name, district and division (all SHA-256 hashed), the buyer's IP address and browser user agent, and the _fbp/_fbc cookie values.
Terms: https://www.facebook.com/legal/terms
Privacy policy: https://www.facebook.com/privacy/policy/

= Google Analytics (gtag.js) =

With a Google Analytics measurement ID set, landing pages load gtag.js from www.googletagmanager.com in the visitor's browser, which sends page view and conversion events to Google.
Terms: https://policies.google.com/terms
Privacy policy: https://policies.google.com/privacy

= TikTok Pixel =

With a TikTok Pixel ID set, landing pages load the TikTok Pixel from analytics.tiktok.com in the visitor's browser, which sends page view and conversion events to TikTok.
Terms: https://www.tiktok.com/legal/page/row/terms-of-service/en
Privacy policy: https://www.tiktok.com/legal/page/row/privacy-policy/en

= YouTube and Vimeo video blocks =

A video block shows a thumbnail; for YouTube it is loaded from i.ytimg.com. The player (www.youtube-nocookie.com or player.vimeo.com) loads only after the visitor clicks play. The visitor's browser then connects to that service.
YouTube terms: https://www.youtube.com/t/terms
Google privacy policy: https://policies.google.com/privacy
Vimeo terms: https://vimeo.com/terms
Vimeo privacy policy: https://vimeo.com/privacy

= WhatsApp =

WhatsApp buttons are plain links to wa.me with the store's number and an optional pre-filled message. Nothing is sent unless the visitor clicks.
Terms: https://www.whatsapp.com/legal/terms-of-service
Privacy policy: https://www.whatsapp.com/legal/privacy-policy

= bKash =

With bKash merchant credentials set, the site gets an access token and searches the transaction ID a buyer entered (tokenized.pay.bka.sh, or tokenized.sandbox.bka.sh in sandbox mode) to confirm the payment. Sent: the transaction ID and the merchant credentials.
Terms: https://www.bkash.com/en/page/terms-and-conditions
Privacy policy: https://www.bkash.com/en/page/privacy-notice

= Nagad =

With a Nagad merchant ID and verify URL set, the site sends the transaction ID a buyer entered and the order amount to that merchant verify URL to confirm the payment.
Terms: https://nagad.com.bd/terms-of-use
Privacy policy: https://nagad.com.bd/pg/?n=privacy-policy

= SSLCommerz =

With SSLCommerz store credentials set and the buyer choosing online payment, the site opens a payment session at securepay.sslcommerz.com (or sandbox.sslcommerz.com) and validates the result. Sent: order number, amount, currency, product name, and the buyer's name, email, phone and address.
Terms: https://sslcommerz.com/terms-and-conditions/
Privacy policy: https://sslcommerz.com/privacy-policy/

= Steadfast Courier =

With Steadfast API keys set, booking a parcel from an order sends the order number, recipient name, phone, address, cash to collect and note to portal.packzy.com, Steadfast's API.
Terms: https://steadfast.com.bd/terms-and-condition
Privacy policy: https://steadfast.com.bd/privacy

= Pathao Courier =

With Pathao credentials set, booking a parcel sends the order number, recipient name, phone, address, cash to collect and item details to api-hermes.pathao.com (or courier-api-sandbox.pathao.com in sandbox mode).
Terms: https://pathao.com/terms/
Privacy policy: https://pathao.com/privacy/

= RedX =

With a RedX API token set, booking a parcel sends the order number, recipient name, phone, address, area, cash to collect and parcel details to openapi.redx.com.bd (or sandbox.redx.com.bd in sandbox mode).
Terms: https://redx.com.bd/terms-n-conditions/
Privacy policy: https://redx.com.bd/privacy-policy/

= BulkSMSBD =

With a BulkSMSBD API key and sender ID set, the site sends order SMS (placed, confirmed, shipped, delivered, cancelled) and test messages through bulksmsbd.net. Sent: the buyer's phone number and the message text, which can include their name, order number, amount and a courier tracking link.
Service website: https://bulksmsbd.net
Terms (shown on the sign-up page; no separate privacy policy is published): https://bulksmsbd.net/v2/register/rindex#/register

== Installation ==

1. Upload the `noksha` folder to `/wp-content/plugins/`.
2. Activate Noksha.
3. Open the Noksha menu and create a page.

== Changelog ==

= 0.1.5 =
* Wallet auto-verify (bKash merchant / Nagad), courier webhooks, confirm/return analytics, canvas editor polish.

= 0.1.4 =
* Risk OTP, order bump, A/B variants, COD reconcile.

= 0.1.3 =
* Couriers, SMS, leads, blacklist, packing slip, SEO, editor autosave.

= 0.1.2 =
* Pixels/CAPI, thank-you, Dhaka shipping zones, TrxID tools, CSV/bulk, onboarding.

= 0.1.1 =
* Initial public loop: landing, COD/wallets, orders, funnel analytics.
