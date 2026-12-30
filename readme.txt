=== Bepari ===
Contributors: bepari
Requires at least: 6.6
Requires PHP: 8.1
Tested up to: 7.1
Stable tag: 0.6.10
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Landing pages, COD orders, courier and SMS for Bangladeshi shops.

== Description ==

Bepari builds one-page offers for Bangladeshi shops: the product, the reasons to buy, reviews and the order form on one fast page, made for buyers who come from a Facebook or TikTok ad on a phone. The admin screens are in English and Bengali.

= Pages =

* A visual editor with ready sections: hero, benefits, reviews, FAQ, photos, video, steps, bundles, tables, columns, your own HTML, and other plugins' shortcodes.
* Ready templates, your own saved sections and templates, version history, export and import, and Bengali and English versions of one page.
* Sell a product you describe on the page, or one or several WooCommerce products, with their price, stock, variations and coupons kept in step.
* Fast on slow phones: a landing page loads only Bepari's own files, and the ad pixels load after the page.

= Orders =

* Cash on delivery, bKash and Nagad (with transaction ID checks), and SSLCommerz.
* An advance delivery charge before cash on delivery, a discount for paying in full, add-ons beside the form, and a one-tap offer after the order.
* Delivery charges by district or by WooCommerce shipping zone, Bangladeshi addresses down to the upazila.
* Fake order protection: phone checks, a one-time code for risky orders, your own blocklist, and rate limits.
* An Orders screen with calls, notes and statuses; booking with Steadfast, Pathao and RedX, and their status updates.
* SMS to the buyer at each step (BulkSMSBD), a link to confirm the order, an order tracking page, and a request for a review after delivery.
* Leads: a buyer who typed a phone number and left is kept, with an optional reminder SMS.

= Results =

* Analytics: visits, checkouts, orders, delivery and return rates by page, district and product.
* Ad results: what each ad source, campaign and ad brought, how many orders were delivered, returned or fake, the ad spend you enter, and the profit after product, courier and COD costs.
* Meta Pixel and Conversions API, TikTok Pixel and Google Analytics, with the choice to count a sale only once the order is confirmed or delivered.

Bepari connects to outside services only when you turn them on; see External services below.

== External services ==

Bepari connects to the third-party services below only when the site owner turns a feature on and enters that service's credentials or IDs. Nothing is sent until then.

= Meta Pixel and Meta Conversions API (Facebook) =

Used to measure ad results. With a Pixel ID set, landing pages load the Pixel script from connect.facebook.net in the visitor's browser and send page view, checkout and purchase events. With a Conversions API token set, the server also sends the purchase event to graph.facebook.com when an order is placed (or, if the store chooses so in Settings > Tracking, once the order is confirmed or delivered): order value, currency, event ID, the buyer's phone, email, first and last name, district and division (all SHA-256 hashed), the buyer's IP address and browser user agent, and the _fbp/_fbc cookie values. In Settings > Tracking, the connection check sends one event named BepariConnectionTest with no buyer data.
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

1. In WordPress, go to Plugins > Add New > Upload Plugin and choose the Bepari zip, or upload the `bepari` folder to `/wp-content/plugins/`.
2. Activate Bepari.
3. Open the Bepari menu. The Home screen lists the first steps: payments, a test order and the ad pixels.
4. Pages > New page: pick a template, fill in the product, and publish.

WooCommerce is optional; with it active, a page can sell your store's products.

== Frequently Asked Questions ==

= Do I need WooCommerce? =

No. A page can sell a product you describe on the page itself. With WooCommerce active, a page can also sell your store's products, and those orders appear in WooCommerce too.

= Does it work with my theme? =

Landing pages use their own design and leave out the theme's header, footer and styles (and, by default, its scripts), so they look the same with any theme.

= What happens to my orders if I delete the plugin? =

They stay, with your pages and settings, so installing Bepari again brings them back. To remove everything, turn on Settings > Advanced > "Delete all Bepari data when the plugin is deleted" before deleting the plugin.

= Which SMS and courier services are supported? =

BulkSMSBD for SMS; Steadfast, Pathao and RedX for parcels. Each needs your own account with that service.

= Something added by another plugin does not show on my landing page. =

Landing pages load only Bepari's own scripts. Add that plugin's shortcode with a Shortcode section, which keeps every script on that page, or turn off Settings > Advanced > "Fast landing pages".

== Changelog ==

= 0.6.10 =
* Your own couriers can be several (Sundarban, AJR and so on); choose one for each order.
* Fix: parcel updates from Steadfast, Pathao and RedX now get in. Each courier proves itself in its own way, with its own key. The address and key to paste are under Payments & couriers > Set up, with the time of the last update.
* Any shipped order can be marked delivered or returned by hand.

= 0.6.9 =
* New: your own courier. Add its name (and a tracking link) in Payments & couriers, then ship orders with it and mark them delivered or returned yourself. No API key needed.
* Once one courier is ready, Go live and Home no longer show an error for the others. RedX without a store ID is no longer offered for booking.
* An order already paid can be shipped from its own screen too.

= 0.6.8 =
* Email, number, password, date and search boxes look like every other box, with more room around labels and help text. Copy buttons sit beside their box.

= 0.6.7 =
* Fix: the top of the order panel was hidden under WordPress's bar.
* Every scrolling part of Bepari's screens has the same slim scrollbar in the brand's colour.
* Fix: "6 hours ago" on a new order: ages followed the browser's clock instead of the site's time zone.
* Once one payment method is ready, Go live and Home no longer show an error for the others you have not set up. With none ready, there is one clear error.
* Buyers are offered only the methods that are ready: a mistyped bKash or Nagad number is hidden from the order form and stays red until it is right.

= 0.6.6 =
* Fix: an order already paid by bKash, Nagad or SSLCommerz is no longer collected again by the courier; only what is still due is. The update also sets this right on paid orders that are not shipped yet, and leaves a note on each.
* Fix: only a courier's final "delivered" finishes an order. "Undelivered", "out for delivery", "delivery failed" and "returning" do not.
* Fix: a made-up SSLCommerz cancel or fail address can no longer cancel an order.
* Fix: reports, lead reminders and repeat-buyer checks were off by the site's time zone.

= 0.6.5 =
* Bepari's menu has a slim scrollbar and no longer runs below the window; the shop's name and the collapse button stay in place while the list scrolls.
* Fix: on long screens WordPress's own menu kept scrolling and left an empty gap under it.

= 0.6.4 =
* A new look for the dashboard. Home opens with what is waiting: calls, today's leads and COD to collect.
* Orders: buyer initials, call and WhatsApp buttons, coloured order states and wallets. The risk column is gone; an order that needs a check says so under its status, and the risk filter stays.
* The revenue chart shows amounts per day; the number of orders appears when a day is pointed at.
* Fix: the bars of "From visit to order" were drawn too short, headings were unreadable in dark mode, and pages were wider than a phone's screen.

= 0.6.3 =
* Settings > Tracking is new: numbered steps for the Pixel ID, the Conversions API token, a connection check and when a sale counts, each with short directions to where the value is found. A line at the top says whether tracking works.
* "Check with Meta" tells at once whether the Pixel ID and the token are accepted. It also runs after a new one is saved. It sends Meta one test event named BepariConnectionTest, not a sale.
* The whole pixel code or a link can be pasted; only the ID is kept. An ID that cannot be read is not saved over a working one.
* Only Meta's own test codes (TEST...) are used, so a user name filled in by the browser no longer turns on test mode.

= 0.6.2 =
* Fix: "Replace" on a saved key or token (Conversions API, SMS, couriers, payments) opens an empty box for the new one; before, the box stayed locked. Buttons that did nothing are gone.
* Browsers no longer fill the site's own login into the Meta test code and token boxes.

= 0.6.1 =
* Fix: the sale (Purchase) sent to Meta from the server now carries the buyer's Meta browser id (fbp) on a first visit too, so Meta can match it to the ad.
* Fix: the browser's Purchase is sent from the order confirmation, so it is no longer lost when the page changes before the pixel has loaded.
* Fix: the order confirmation no longer counts as another product view (ViewContent).
* Fix: InitiateCheckout carries the value of the picked products and their quantities. On a page with several products it waits until one is picked.
* A sale that Meta refuses, or that cannot be sent because the Pixel ID or token is missing, is now in the Failure log with the reason. With "confirmed" or "delivered", the order's next status sends it again.

= 0.6.0 =
* Noksha is now called Bepari. The plugin folder and main file are bepari/bepari.php, its settings, tables and REST routes start with bepari, the shortcodes are [bepari_order_confirmation] and [bepari_track_order], and new order numbers start with BP- instead of NK-. Nothing is carried over from a Noksha install: Bepari starts as a new plugin.
* Faster admin: the first screen no longer waits for the menu counts and the setup checklist, they come with the page; Home reuses them for 30 seconds instead of asking again; and the page editor opens with one request (new route GET bepari/v1/pages/{id}/editor) instead of five, its first preview included. On slow hosting each saved request is one less WordPress load.

= 0.5.1 =
* Reminder SMS: sent only when the same visit opened the page at least 5 seconds before the number came in, and at most 100 in 24 hours (filter bepari_reminder_daily_cap), so numbers posted by a script cannot use up your SMS balance. Only SMS actually sent count towards the 100, and a number that gets none (no visit, blocked, already reminded today) is no longer shown as reminded (database version 19).
* Fix: a very long name, email, address or note could make an order fail; they are now cut to length.
* Fix: if an order or one of its products cannot be saved, nothing is kept and the buyer sees an error, instead of an incomplete order.
* Fix: a bKash or Nagad answer without an amount no longer counts as paid; the order goes to the Failure log for you to check.

= 0.5.0 =
* Several products: each can now be always in the cart (the buyer cannot remove it, and it is marked "Included"), ticked when the page opens, or left for the buyer to add. Products you write yourself (name, price, earlier price, picture) can be several too, not only WooCommerce ones.
* After the order: each page chooses where the confirmation shows (Page settings > Order form & payment): below on the page as before, on a screen of its own, or on one of your WordPress pages, under its text or where you write [bepari_order_confirmation].
* Every section has an "ID & CSS class" box: give it an ID to link to (#offer) and classes to style.
* Fix: a copied Tabs section (or two with the same text) now switches its own panels; before, its buttons changed the first one.
* Fix: saving a Columns section with no box style chosen wrote a PHP warning to the error log.

= 0.4.1 =
* Order form: a phone number typed with Bangla digits (০১৭…) now works, in the form and on the server; the digits turn into English ones as you type. Under the order button the delivery charge for the chosen area shows, and a new "Line under the order button" setting adds a short promise there (Order form and payment > Layout and trust marks).

= 0.4.0 =
* New Tabs section (up to 6 tabs, tap or arrow keys to switch) for details, specs and delivery in one place.
* The order button stuck to the bottom of the screen can now be turned off or given its own text (Order form section). More Columns blocks: a badge, empty space, and an optional link on a picture.
* Columns section, richer: four ready-made looks to start from (Picture + text, 3 benefits, Text + button, Video + text); space between columns (small, normal, large); an optional box around each column (outline, tinted, shadow); new blocks for a heading, an icon with title and text, a YouTube or Vimeo video and a divider line; up to 8 blocks per column. Four columns now sit two by two on tablets.
* Section look, more control: Content alignment (left, center, right) and custom Padding and Margin in px for the top, right, bottom and left of any section (a negative margin pulls a section over its neighbour); they ride on Copy look and Paste look. In the editor preview the small bar over the selected section (Up, Down, Hide, Section) now sits above the section instead of on its content.
* Editor: the page link under the title is now a button that opens the "Page link" field (Page settings > More > Link & language) with the link selected, and a Copy button next to it copies the whole address. The help text says how links behave. Until a page is first published, a new title also changes its link (so "Smoke mustard 109" becomes the link of the title you actually write), unless a link was typed by hand; after that the link stays, and an old link redirects to the new one.
* Old data: page views (the numbers behind Analytics) and unfinished orders are now deleted once a day after 180 days, so the database stays light on a busy shop. Settings > Advanced > Old data sets the days (90, 180, 365 or for ever) for each, shows how much is due, and has a "Clean now" button. Reports look back 60 days at most, so nothing shown is lost; orders are never deleted. Events get an index on their date for this (database version 18).
* A buyer's data: WordPress's Export and Erase Personal Data tools now include Bepari's orders, unfinished orders and reviews (they ask by email, which most buyers do not give), and a new Settings > Privacy tab finds a buyer by phone number, email or order number, downloads a copy of their data or erases it. Erasing keeps each finished order for your accounts and reports (number, products, amounts, status, district) but removes the name, phone, email, address, IP address, browser, campaign details, delivery note, extra form fields, internal notes and payment replies, deletes their unfinished orders, makes their reviews anonymous (and deletes the photo), removes them from the failure log and clears the WooCommerce copy of the order. Orders still being handled and block-list entries are kept. The suggested privacy-policy text mentions the failure log.
* Fix: an error caught while Bepari started or was activated (such as a hiccup during an update) stayed on the admin screens until the plugin was activated again. It is now shown once, to people who can manage plugins; a fault that is still there shows again.
* Failure log: a new screen (Sell > Failure log) lists what did not go through in the last 30 days: SMS (with the provider's reason, such as no balance), courier bookings, automatic bKash/Nagad checks that gave up, and SSLCommerz payments that could not start or did not pass the check. Each entry opens its order or can be dismissed; a later success or moving the order on removes it. The SMS balance is checked every few hours and from the screen, with a warning on Home, in Go live and on the screen when it is low (Settings > SMS & OTP sets the amount) or used up. To learn whether an SMS went, Bepari now waits for the provider's answer in scheduled tasks and, on PHP-FPM and LiteSpeed servers, after the page has been sent to the visitor; other servers send without waiting as before. The test SMS button now reports a refusal instead of success.
* Scheduled tasks: a small task beats every ten minutes, so Bepari can tell when WordPress runs its tasks late (WP-Cron only runs on visits, so a quiet site may send reminder and review SMS hours late). When one of those tasks, or an automatic bKash/Nagad check, is on and tasks are late (silent for 30 minutes, or a wait of an hour in the last day), Home shows a line and Go live explains how to add a cron job at the host, with the command and the wp-config.php line to copy.

= 0.3.1 =
* Easier section editing: name any section (a name box at the top of its panel, or double-click it in the list; only you see the name); the Look panel is split into Appearance, Image and When to show, and the last one stays closed until used; Copy look and Paste look carry a section's background, spacing, width, text size and image style to other sections.

= 0.3.0 =
* Section space: the Look panel's Spacing has a new None choice: no margin or padding above or below, so sections and colour bands meet edge to edge.
* Section width: every section's Look panel has a Width choice: Narrow (760 px), Normal (the page column), Wide (up to 1440 px, 16 px each side) or Full width (edge to edge, no side space). Wide and Full go past the column on large screens and look the same on phones. Colour bands and these widths now follow the visible width, so a scrollbar no longer pushes them off centre.
* Go live: a new screen (Setup > Go live, also the Sandbox / Live button in the top bar) checks what still stands in the way of real orders: test mode, HTTPS, permalinks, the time zone, error messages shown on pages, the store name, the payments that are on (bKash and Nagad numbers, their API keys for automatic checks, SSLCommerz keys), SMS, each courier's login and the webhook secret, the ad pixels (a Meta test event code still set, counting sales later without the Conversions API token), and a published page. Red stops real orders or payments, yellow costs sales or tracking; each has a button to where it is fixed. Home shows a short line while something is red or test mode is on.
* WordPress Plugin Check reports no errors. Database queries now pass table and column names through %i placeholders and are each one fixed SQL string (the order list filters switch parts on and off with empty values instead of building the SQL in pieces); the editor preview, the buyer's confirm page and the packing slip load Bepari's files through WordPress (wp_print_styles, wp_print_scripts). "Tested up to" is in the readme.
* Fix: Ad results asked WooCommerce for a product's Cost of goods even when that feature is off, which wrote a notice to the debug log on every report.
* Easier on laptops: Bepari's menu and top bar stay in view while a screen scrolls; under 1440 px wide the menu shows icons only (a dot marks waiting orders and leads; opening it is remembered for that screen size); a new full screen button in the top bar hides the WordPress menu on Bepari's screens; rows of 4 or 6 figures split evenly; order numbers and amounts no longer break across lines. On a 1366 px laptop the working area grows from 974 to 1142 px, or 1302 px in full screen.

= 0.2.0 =
* Deleting the plugin now keeps your orders, leads, pages and settings, so a mistaken delete loses nothing. To remove everything, turn on Settings > Advanced > "Delete all Bepari data when the plugin is deleted" first.
* Fix: with "Delete all Bepari data" on, deleting the plugin left My sections and My templates (bepari_library) and the pages' saved versions behind; they go too now. The reminder and review tasks always stop.
* Fix: updating from an older version could stop the site with "Call to undefined method Bepari\Fraud\Blacklist::migrate_from_option()". During the update request the old code is still in memory next to the new files; the database upgrade now waits for the next request in that case.
* Ad results: a new screen (Grow > Ad results) shows what each ad really brought, by source (Facebook / Instagram, TikTok, Google, direct), campaign and ad, read from the UTM tags the buyer arrived with (or the click id when there are none). For each: orders, fake or cancelled, in progress, delivered, returned, the delivery rate (of the parcels that reached an end) and the money from delivered orders, over 7, 14, 30 or 90 days, plus the delivery charges lost on returns. The screen gives the URL parameters to paste into Meta and TikTok ads. Type what a campaign cost over the chosen days and the screen adds ad spend, cost per order, cost per delivered order and "back per 1 taka" (money from delivered orders for each taka of ads); a saved amount counts by share of its days in another range. Kept in the bepari_ad_spend option. With your costs (each product's cost price, or WooCommerce's Cost of goods; the courier charge per delivered and per returned parcel; the COD charge) the screen shows each campaign's profit: delivered orders less product, courier and COD charges, less the return charges, less the ad spend, and marks a campaign "Losing money" or "Making money" once 3 parcels have reached an end. Costs are kept in the bepari_profit_costs option.
* Faster landing pages on slow phones. Landing pages now load only Bepari's own files: the theme's and other plugins' scripts (jQuery, WooCommerce cart scripts and the like), the emoji script and theme font preloads stay off. A page with a Shortcode section (also inside Columns) still loads everything. Settings > Advanced > "Fast landing pages" turns it off; the bepari_lean_page and bepari_lean_keep_scripts filters fine-tune it. The ad pixels' libraries (Meta, GA4, TikTok) now load once the page is ready, so the order form works sooner; their events wait in the queue meanwhile. Measured on Chrome's Fast 3G with a 4x slower CPU: first paint about 1 second sooner, 35 to 40 percent less to download, the order form ready 0.5 to 1.2 seconds sooner. tests/e2e/speed.js measures any page this way.
* Ads count only real buyers, if you like: Settings > Tracking has "Count a sale for the ads (Purchase)": when the order is placed (as before), when it is confirmed (by call, the buyer's SMS link or payment), or when it is delivered. With the later two the browser fires no Purchase, and Bepari sends it to Meta through the Conversions API when the order gets there: once per order, timed at the order, never for fake or cancelled orders. This needs the Meta Pixel ID and the Conversions API token; TikTok and GA4 then get no Purchase. The order notes say when it was sent. Database version 17 (purchase_sent_at on orders; earlier orders count as sent).
* Reviews after delivery: an "Ask for a review" SMS (Settings > SMS & OTP, off by default) goes once, 2 hours, 1 day or 3 days after an order is delivered, with a personal link ({review} also works in your own texts). The link opens a page with 1 to 5 stars, a few words, a name and an optional photo; one review per order, only after delivery. A store product's review is a WooCommerce product review from a verified buyer; a written product's is kept with the landing page. All wait for approval on the new Reviews screen, which can also show a review on the page (in its Reviews section, marked verified, with the photo). Page reviews now keep a photo. Database version 16 (delivered_at and review_asked_at on orders).
* Columns section: one row of 1 to 4 columns (equal, wide left or wide right), each holding up to six blocks: formatted text, a picture, a button (to the order form, a part of the page or a web address), HTML or a shortcode. On phones they stack (the last first if asked); from 768px they sit side by side, lined up at the top or the middle. Add more Columns sections for more rows.
* Shortcode section, and shortcodes inside columns: another plugin's shortcode runs on the page as on any WordPress page. Only text starting with "[" is kept.
* Fixed: on the landing page the advance box always showed (also inside Dhaka with "outside Dhaka only", or when paying in full), and the offer after the order did not go away after "No, thanks". Hidden parts of the page now stay hidden.
* Discount for paying now (Order form tab): a set amount or a percentage (up to 50%) off the products for buyers who pay everything by bKash, Nagad or online. The page shows "Save ..." beside those choices and a "Discount for paying now" line in the summary; checkout works the amount out itself, keeps it in the order's discount, and adds a "Prepaid discount" line to the WooCommerce order.
* Offer after the order (Product & price > Offer after the order): the thank-you message shows one product with "Yes, add it to my order" and "No, thanks". A tap adds it to the same order and parcel with no form to fill again: the Bepari and WooCommerce orders (stock held), the total and the cash the courier collects all follow. A written product, or a simple store product when the page sells one, with an optional special price; open for 15 minutes to a day after the order and before it ships; once per order. The order's key must come with the tap. The editor shows how many buyers took it in the last 30 days. Database version 15 (upsell on orders).
* Reminder to visitors who left without ordering (Settings > SMS & OTP, off by default): one SMS 30 minutes, 1 hour or 3 hours after they typed a phone number and left, with a link back to the page (tagged utm_source=sms, utm_campaign=recovery). Never twice, never after a day, never to a blocked number or a phone that has ordered since. The Leads screen shows when each reminder went and the orders and money it brought back in the last 30 days. Runs every 10 minutes through WP-Cron. Database version 14 (reminded_at and order_id on leads).
* Order tracking page for buyers: at /?bprtrack=1 (no page needed) or the shortcode [bepari_track_order]. With their phone number and order number (both needed; tries are limited) buyers see the order's steps (placed, confirmed, with the courier, delivered, or a note when cancelled, returned or waiting for an advance), items, total, cash to pay, and the courier with its tracking code and link. A waiting order offers its confirm link. The address is under Settings > General, linked from the thank-you message, and {track_page} puts it in SMS texts.
* Buyer confirms by link (Settings > SMS & OTP): the "order placed" SMS carries a short link. It opens a page with the order and "Yes, confirm the order" / "Cancel this order"; pressing one confirms or cancels the order (opening the link alone changes nothing). Each link has a key, so order numbers cannot be guessed. {confirm} places the link in your own text. A waiting order shows its link on the order screen to copy and send by hand. Orders waiting for an advance get no link.
* Advance on cash on delivery (Order form tab): the buyer sends the delivery charge or a set amount by bKash or Nagad before the order is accepted, from everyone, only outside Dhaka, or only risky buyers (a phone ordering again within a week, asked when the order is placed). The form shows the wallet number and a TrxID box, and splits the total into pay now and pay on delivery. The order waits for the advance, the courier collects only the rest, and "Advance received" (or the bKash/Nagad API check on the advance amount) confirms it. The WooCommerce order gets a note with the advance. Database version 13 (advance on orders).
* CSS and JavaScript for HTML blocks: each HTML section has its own CSS and JavaScript boxes, and Page settings > More has page-wide custom code. CSS goes in the page head (and shows in the editor preview); scripts run at the end of the live page, one tag per block, not in the editor preview. As in WordPress, only users who may post unfiltered HTML can add or change scripts; others' saves keep them as they are. Backslashes in saved HTML and scripts are now kept.
* Page settings in four tabs (Product & price, Delivery, Order form, More); rarely used settings are folded away and open by themselves when in use. Plainer names.
* After publishing, the page address is shown to copy or open. The copy button also works on sites without https.
* Home checklist: make a page, choose how buyers pay, place a test order, share the page.
* Payments screen: how buyers pay and couriers shown apart with a line on each; test mode, courier updates and SMS under Advanced. A bKash or Nagad wallet with a number now shows as Ready.
* A Bangla site (or a Bangla user profile) starts with a Bangla admin.
* Create a page (easy setup): three plain questions (what you sell, the delivery charge, the colour) make a draft page. It uses only your own words and store data, never a template's sample text or reviews, and offers a short order form.
* A look-over before publishing (also under the publish menu): no order form, a product that cannot be bought, payment not set up, free delivery, no photo or sample text left on the page, each with a Fix button.
* Several products on one page (Offer tab, WooCommerce): list up to 20 products or options; the buyer ticks any of them and sets each quantity on cards (one column on phones). The summary, delivery charge, coupon and quantity discounts (counted over all pieces) follow. Checkout reads every price and stock from the store and makes one WooCommerce order with all the lines.
* The buyer picks the delivery area (Offer tab): the order form shows up to six areas with their charges, instead of working the charge out from the address.
* Shared blocks: make a section shared and add it to other pages. Edit it once and every page that shows it changes (their caches are cleared). A page can turn it back into its own copy. The order form cannot be shared.
* Table section (size chart, specs): up to 6 columns and 20 rows, a note below, live words in cells, scrolls sideways on phones.
* Formatted text section: bold, italic, lists, links and small headings, with a simple toolbar. Other tags, scripts and javascript: links are removed.
* Show when: a section can show only during a sale, only when not on sale, only in stock, only when sold out, or between two dates. The page checks again with the live price, stock and the visitor's clock, so cached pages stay right. The editor shows every section and outlines the conditional ones.
* Two-step order form (Checkout tab): the buyer's details first, then payment and the order button. Next checks the details and saves the phone as a lead; an error on a field takes the buyer back to its step.
* Version history (menu next to Update page): earlier states of a page, one per editing session (at most every 10 minutes), before going live and before a restore; the newest 20 are kept. Restore puts the page back and keeps the state it replaced. Versions are hidden posts, so page views do not load them, and they are deleted with the page.
* Export and import (Pages screen): a page as one .json file (shared blocks written out, images by URL, no site address). Import makes a new draft; the store product is kept on the same site, matched by SKU on another site, or left out with a note. Imported content is cleaned like any edit.
* Bilingual pages (Link & language tab): link a page to the same page in the other language, or make a linked Bangla/English draft copy. Once both are live they show an English | বাংলা switch and hreflang tags; each keeps its own sections, price and orders. Publishing, unpublishing or deleting one updates the other.
* My sections and My templates: keep a section (with its look) or a whole page (sections, order form, colors, offer settings, without the store product) and reuse it. A new page can start from My template.
* Fixed: Duplicate made a new page from the bare template instead of copying the page. It now copies everything as a draft.
* A section can show on all screens, phones only (under 768 px) or larger screens only. The order form always shows.
* Live words in any text: {price}, {old_price}, {save}, {save_percent}, {product}, {stock}, {sale_ends}. They update when the option or price changes, and work in the SEO title.
* Order form: rename fields, change their order (the area fields move together), and add up to five fields (short or long text, a choice, a date). Answers are kept on the Bepari and WooCommerce orders. Database version 11 (extra on orders).
* Bundle cards section: the quantity discounts as cards (1 pc, 2 pcs, 3 pcs with the saving and a "Most popular" mark); a card sets the quantity.
* Fixed: the order section and the order form had the same id, so the quantity, add-on and coupon boxes outside the form did not belong to it.
* Sell a WooCommerce product from a landing page. Pick it in the editor (Offer tab); name, price, image and stock are read live, so the page and the order always agree. Variable products show an option picker.
* A WooCommerce product order creates a real WooCommerce order (items, totals, address, stock) and links it to the Bepari order. Statuses stay in step both ways. Cancelling gives the stock back.
* Out-of-stock products and quantities above stock are refused at checkout.
* Pixel and catalog events use the WooCommerce product id for store products.
* A store product can also be the order bump (simple products). It is read live and added to the same WooCommerce order; a sold-out bump is hidden.
* Settings > General: choose whether WooCommerce sends its own emails for landing page orders.
* Hooks for stores: filter `bepari_wc_shipped_status` (WooCommerce status for a shipped order, default processing) and action `bepari_wc_before_push`.
* Checkout refuses a price the buyer did not see (a cached page with an old price) and returns the new one to confirm. Landing page caches are cleared when the WooCommerce product changes.
* The countdown follows the WooCommerce sale end date when no time is set. A product that is sold out or not published shows a clear message and no sticky buy button.
* Coupon field for WooCommerce products (Order form tab). WooCommerce checks the coupon; the discount shows live and is recorded on both orders.
* Fixed: the add-on checkbox did not change the total or reach the order. Fixed: the editor crashed on opening a page.
* Browser tests in tests/e2e (Playwright).
* Editor: suggestions from the store product (headline, subtitle, description, key points, benefits and its real reviews). Nothing changes until you press a button; "Fill all empty fields" never replaces your own text. Reviews are the product's own approved reviews of 4 stars and up, verified buyers first.
* Product gallery under the main image (switch in the Offer tab), the chosen option's own picture, and the product's average rating and review count on the page. Verified buyers are marked on reviews.
* Fixed: the product's picture did not show in the top banner when the banner had no picture of its own.
* Quantity discounts per page: "buy 2 or more, save 50", up to 4 steps, shown as buttons. The step is a "Quantity discount" line on the WooCommerce order, so coupons still apply to the full price.
* Up to three add-ons per page (store products or custom). Pages with one add-on keep working.
* A page from a cache corrects its price, stock and steps when it opens (new /live check). Optional "Only N left in stock" line from the real stock.
* Delivery charge from the store's WooCommerce shipping zones, per page: the page's own charges, WooCommerce zones, or Auto (WooCommerce, else the page's charges). Free shipping minimums and free-shipping coupons count, local pickup is left out, the cheapest rate is used. Checkout refuses a delivery charge the buyer did not see.
* Fixed: the WooCommerce order's state (district) was empty on a Bangla site, because WooCommerce translates state names. Districts now map to state codes by id.
* Product structured data (schema.org Product, JSON-LD) on landing pages: name, images, live price in BDT (a price range for products with options), stock, sale end and the real rating. Filter bepari_product_schema can leave it out. Price tags for link previews too.
* Ad events (ViewContent, InitiateCheckout, Purchase in the browser and the Conversions API) all use the same id: the chosen option, else the WooCommerce product, else the page. Each order line has its own id. Filter bepari_content_id maps ids to a catalog.
* Analytics: sales by product (orders, pieces, sales, pieces sold as an add-on, each option, page visits and conversion).
* Pages: make draft pages from up to 20 store products at once. Each takes the product's own text and reviews; sections it has nothing for are hidden, so no sample text is left in. The product search shows which products already have a page.
* Fixed: product prices in the editor's product search showed an HTML code instead of the taka sign.
* Fixed: saving a visitor who typed a phone and left (leads) always failed with an error; it called a method that did not exist.
* Database version 10: `discount` and `coupon` on orders.
* Database version 9: `wc_order_id` on orders, product and variation ids on order items.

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
