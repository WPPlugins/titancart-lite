=== TitanCart Lite ===
Contributors: titancart
Tags: ecommerce, shop, store, cart, products
Requires at least: 6.0
Tested up to: 7.1
Requires PHP: 8.0
Stable tag: 0.2.97
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

A self-hosted eCommerce engine for WordPress. Own tables, own REST API, own admin. No extra plugins. No page-builder bloat.

== Description ==

TitanCart is a complete storefront in one plugin: catalog, cart, checkout, orders, customers, shipping, tax and reporting. It runs on its own database tables and its own REST API rather than bending WordPress posts and meta into a shopping cart, which is why it stays fast as a catalog grows.

No license key is required. TitanCart Lite is free and GPL, and it never contacts a remote server.

= What you get =

* **Products** — simple and variable products, categories, product filters, attributes, image galleries, digital downloads.
* **Cart and checkout** — a real cart session, guest checkout, order notes.
* **Payments** — Stripe, plus cash on delivery, bank transfer and cheque.
* **Shipping** — flat rate, free shipping, and table-based rates with zones and conditions.
* **Tax** — full tax classes, zones and rate rules. Not a stripped-down version; tax is a legal requirement, not an upsell.
* **Orders** — order management, statuses, invoices, fulfilment and shipment tracking.
* **Customers** — accounts, address book, order history, customer groups.
* **Reviews** — product reviews with moderation.
* **Wishlists**, **sitemap**, **SEO** output (meta tags, canonical URLs, Open Graph, JSON-LD product schema), **GDPR** tools and **age verification**.
* **Import and export** — CSV import and export, including a WooCommerce migration tool.
* **Prism** — a free companion storefront theme built for TitanCart, available as a free download from the TitanCart marketplace at market.titancart.io.

= Built to be portable =

TitanCart's cart, checkout, order and pricing logic have no WordPress function calls inside them. WordPress is a thin hosting layer over a self-contained engine. That is an architectural choice, not marketing: it is what keeps the query count low and the upgrade path open.

= Privacy and external services =

TitanCart Lite makes **no outbound connections of any kind** on its own. It contains no license check, no update checker, no analytics, no telemetry, and no remote code installer. Updates arrive through WordPress.org like any other plugin.

A small number of features contact a third party only after **you** configure them, using credentials you supply. Each is documented in the External services section below. None is enabled by default.

= Source code =

The admin interface, `admin/build/titancart-admin.js`, is hand-written JavaScript and **is itself the source code**: there is no build step, no transpiler, no JSX, no bundler and no minification anywhere in this plugin. The directory name is historical. The same is true of every other JavaScript and CSS file shipped — what you read in the ZIP is exactly what the developer wrote and maintains.

== Installation ==

1. In your WordPress admin, go to Plugins → Add New and search for "TitanCart".
2. Click **Install Now**, then **Activate**.
3. Open **TitanCart → Settings** to set your store details, currency, payment, shipping and tax. There is no setup wizard; the store setup checklist at https://help.titancart.io/docs/store-setup-checklist/ walks through the order.
4. Optionally install the free **Prism** storefront theme, available from the TitanCart marketplace at market.titancart.io.

No account, key or sign-up is required.

== External services ==

TitanCart Lite connects to the following external services. Every connection is **off by default** and happens only after the site owner configures the feature with their own credentials or explicitly triggers it with a click.

**Stripe (payment processing)**

* What it is: card payment processing by Stripe, Inc.
* What it is used for: charging customers at checkout when the store owner has created a Stripe payment method with their own API keys.
* What data is sent, and when: when a Stripe method is enabled, the checkout page loads Stripe's `Stripe.js` from `js.stripe.com` (a Stripe requirement for PCI compliance) and card details entered by the customer go **directly from the customer's browser to Stripe** — they never touch the store's server. The server then exchanges payment intents/confirmations with Stripe's API (order amount, currency, and the payment reference).
* Terms and privacy: [Stripe Services Agreement](https://stripe.com/legal/ssa), [Stripe Privacy Policy](https://stripe.com/privacy).

**Google reCAPTCHA (spam and abuse protection)**

* What it is: Google's reCAPTCHA v2/v3 service.
* What it is used for: protecting the login, registration, checkout, review and contact surfaces from bots — only if the store owner enables the reCAPTCHA feature and supplies their own site key and secret.
* What data is sent, and when: on pages with a protected form, Google's `api.js` loads from `www.google.com` in the visitor's browser (Google's script collects the signals it uses for its bot score — see its privacy policy); on submit, the server sends the response token, the site secret and the visitor's IP address to Google's `siteverify` endpoint to obtain the verdict.
* Terms and privacy: [Google Terms of Service](https://policies.google.com/terms), [Google Privacy Policy](https://policies.google.com/privacy).

**Cloudflare Turnstile (spam and abuse protection — alternative to reCAPTCHA)**

* What it is: Cloudflare's Turnstile bot-detection service.
* What it is used for: protecting the same login, registration, checkout, review and contact surfaces from bots — only if the store owner selects Turnstile as the bot-protection provider and supplies their own Turnstile site key and secret key.
* What data is sent, and when: on pages with a protected form, Cloudflare's `api.js` loads from `challenges.cloudflare.com` in the visitor's browser (the script collects the signals Cloudflare uses for its verdict — see its privacy policy); on submit, the server sends the response token, the secret key and the visitor's IP address to Cloudflare's `siteverify` endpoint to obtain the verdict.
* Terms and privacy: [Cloudflare Website and Online Services Terms of Use](https://www.cloudflare.com/website-terms/), [Cloudflare Privacy Policy](https://www.cloudflare.com/privacypolicy/).

**Google Maps Places (address autocomplete)**

* What it is: the Google Maps JavaScript API with the Places library.
* What it is used for: suggesting street addresses as a customer types on the checkout and account address forms — only if the store owner turns on **Address autocomplete** in checkout settings and supplies their own Google Maps API key. Off by default; nothing loads without the key.
* What data is sent, and when: on the checkout and account pages only, the visitor's browser loads `maps.googleapis.com/maps/api/js` (keyed with the owner's API key) and sends the characters typed into the address field to Google to receive suggestions. The store's server never contacts Google for this feature.
* Terms and privacy: [Google Maps Platform Terms](https://cloud.google.com/maps-platform/terms), [Google Privacy Policy](https://policies.google.com/privacy).

**YouTube and Vimeo (product video embeds)**

* What it is: the public video players of YouTube (Google) and Vimeo.
* What it is used for: showing a product video on the product page when the store owner has pasted a YouTube or Vimeo link into that product's video field. No video is embedded unless the owner adds one.
* What data is sent, and when: the product page renders a thumbnail from `img.youtube.com` and, when the visitor clicks play, an embedded player from `www.youtube.com` or `player.vimeo.com` in the visitor's browser; those providers receive the visitor's request as with any embedded video. In the admin product editor, a thumbnail preview is fetched from `img.youtube.com` for the link the owner entered. Videos hosted on the store's own server are played directly and involve no third party.
* Terms and privacy: [YouTube Terms of Service](https://www.youtube.com/t/terms), [Google Privacy Policy](https://policies.google.com/privacy), [Vimeo Terms of Service](https://vimeo.com/terms), [Vimeo Privacy Policy](https://vimeo.com/privacy).

**Remote images during CSV import**

* What it is: standard HTTP downloads performed by WordPress itself.
* What it is used for: when the store owner runs a product CSV import whose rows contain image URLs, WordPress downloads those images into the media library.
* What data is sent, and when: an HTTP GET to each image URL **the owner provided in their own file**, at import time only.

**Demo content for the Prism theme (market.titancart.io)**

* What it is: ready-made demo packages (products, categories, attributes and banner images) published by TitanCart for its free Prism storefront theme, which is a separate download.
* What it is used for: letting a store owner who has installed Prism fill an empty store with matching sample content from **Theme Options → Demo content → Install demo**, and later reinstall, clear or remove it.
* What data is sent, and when: only when the owner clicks Install, Switch or Reinstall does the server fetch the list of available demos and then the chosen package (a JSON file plus its images) from `market.titancart.io` over HTTPS — ordinary GET requests carrying no store data. Opening the Theme Options page does not contact the service. Nothing is fetched on sites without Prism.
* Terms and privacy: [TitanCart Privacy Policy](https://titancart.io/privacy/).

The product page's optional share buttons are ordinary links to Facebook, X, Pinterest and LinkedIn share pages; nothing is loaded from those sites and no request is made unless the visitor clicks one.

No other external connections exist in TitanCart Lite. Payment gateways beyond Stripe (PayPal, Square, Authorize.net), live carrier shipping rates (USPS, FedEx), social sign-in (Google, Facebook, Apple) and the TitanCart extensions catalog are features of TitanCart Pro, are **not present in this plugin's code**, and are documented in the Pro edition's own materials.

== Frequently Asked Questions ==

= Do I need a license key? =

No. TitanCart Lite is free, GPL-licensed, and fully functional without a key. It never asks for one and never phones home.

= Will it work alongside WooCommerce? =

TitanCart does not use, extend or depend on WooCommerce, and it stores nothing in WooCommerce's tables. Running both at once is not recommended simply because two storefronts on one site confuses customers, not because they conflict technically. There is a built-in WooCommerce importer to migrate your catalog across.

= Does it slow my site down? =

TitanCart uses its own indexed tables instead of `wp_postmeta`, so catalog queries do not scale with your meta table. The admin is a single-page app that loads once and then talks to a REST API.

= What is the difference between Lite and Pro? =

Lite is a complete, working store: products, cart, checkout, Stripe, shipping, tax, orders, customers, reviews, import/export and SEO. Pro adds promotions, coupon codes and discount rules, loyalty rewards, gift cards, product bundles and options, email campaigns, returns (RMA), advanced reporting, additional payment gateways, live carrier shipping rates, the external REST API, and the first-party extension suite.

Everything in Lite stays in Lite. Pro is additional capability, never a paywall in front of something that used to be free.

= Where is my data stored? =

In your own database, in tables prefixed `wp_tc_`. Nothing is stored off-site. Uninstalling is a clean removal.

== Screenshots ==

1. The storefront, running the free Prism theme (available from the TitanCart marketplace).
2. Product catalog in the TitanCart admin.
3. The product editor.
4. Order management and fulfilment.
5. Checkout.
6. Store settings.

== Changelog ==

= 0.2.97 =
* Fixed: Product Filters — the storefront filter panel listed every value of an attribute, including values no product has (a size left behind by a replaced import, a color typed and never used), each with a count of 0. A value is now offered only when a listed product on that page has it, and a filter with no value left is not shown. The same applies to the Availability choices, Free Shipping and Rating. Counts follow the page: on a category or brand page only that page's products count.

= 0.2.96 =
* Fixed: Product Filters — a merged product (a variation group shown as a single product) disappeared from the shop when a filter matched one of its other sizes or colors. Filtering by Size XL found the XL item, the listing then kept only the group's first item, and the product had no card at all. The card is now the first item of the group that matches the filters, so its price, image and link are that item's.
* Fixed: the same rule for stock, price range, category and search — a merged product stays listed while any of its items is in stock ("Show out-of-stock products" off, or the In Stock filter), is in the price range or the category, or matches a search by its own Product Code.
* Fixed: Product Filters — counts beside a filter value counted a merged product once per size. They now count it once, the way the shop shows it.
* Fixed: Printful page — every checkbox setting showed its hint twice. The checkbox now reads Enabled or Disabled and the hint appears once.

= 0.2.95 =
* Added: Printful page — "New imports ship free" and "Included shipping covers" settings, a line showing how many countries checkout offers with a Refresh button, and the last shipping-rate problem when one was swallowed. They need the TitanCart Printful extension 1.2.7 and stay hidden on an older one.
* Fixed: Printful page — after a re-import or Re-render all, the Mockup styles card could show the ticks and options from a product type's earlier appearance, and a failed load had no retry. A type now starts from its remembered choice each time it appears, and the error has a Try again link.
* Changed: Printful page — the Connection hint names Printful's four token scopes as its Developer Portal lists them. The Re-render all prompt and the Mockup styles card now say that "Skip these" keeps the images a product type already has.
* Changed: checkout — a US, Canadian or Australian address with no state or province yet reads "Enter your state or province to see shipping options." instead of "No shipping methods available for this address."

= 0.2.94 =
* Changed: files that must stay private now live in one private folder — outside the web root where the host allows it, else a folder you name with the TITANCART_PRIVATE_DIR constant in wp-config.php, else a secret-named folder under uploads with both Apache deny syntaxes. Site Backup (Pro) moves its backups there on first run: until now they sat in wp-content/uploads/titancart/backups/ with date-stamped names behind an .htaccess that nginx ignores. The Site Backup page says where the files are and warns, after a real request for a probe file, when the server serves the folder by URL.

= 0.2.93 =
* Added: Printful page — "Generate Printful mockups" renders the extra angles for imported products through Printful's Mockup Generator, per colour, in the background. A "Mockup styles" step shows what each mockup group and view looks like (render a sample first) and lets you pick which to render per product type, remembered for later imports; a "Mockup review" panel lets you tick, drag and apply the results — the Printful preview is a tile like the others, so the whole gallery order is yours — and a render matching the preview stands in for it. Re-syncs keep your gallery order and never bring back a preview you removed. Needs the TitanCart Printful extension 1.2.3.

= 0.2.89 =
* Added: Printful page — a "Default import category" setting (it was saved by the extension but never shown), and a "New products need a category" panel that lists products an import or the daily auto-sync created with no category, so you can put them in one or more categories in one step instead of opening each product. Needs the TitanCart Printful extension 1.1.3.

= 0.2.88 =
* Fixed: a product with "Track inventory" set to No is unlimited, and now stays In Stock on the storefront whatever its quantity. Saving such a product in the editor (or Bulk Edit) with In stock at 0 used to mark it Sold Out on the product page while the Products list still said Unlimited and the cart still allowed it. Products already affected are restored on update. Print-on-demand imports (Printful) are the common case.

= 0.2.87 =
* Changed: the checkout Country list now offers only the countries your shipping zones cover. A zone with no destinations, an active Free Shipping method or a live carrier (USPS, UPS, FedEx) means every country, as before. When the store ships to exactly one country the field is fixed and reads "Ships to … only". A destination outside the covered countries is refused at checkout with "We don't ship to …". Carts that need no shipping keep the full list.
* Fixed: Settings → General Settings → Default Customer Location → "Default country" is now a country drop-down; the old text default ("United States") never matched the checkout's country codes, so the default location was not pre-selected.
* Changed: wish list sharing is now opt-in. "Share this list" creates the link and "Stop sharing" withdraws it, on My Account → Wishlist and on the [titancart_wishlist] page; viewing a list no longer makes it public. Lists shared before this update stay shared until their owner stops sharing.
* Fixed: the wish list share link opens on My Account (/my-account/wishlist/?tc_wishlist=…) on every store; the old link pointed at a /wishlist/ page that only existed when the merchant had created one. A link to a list that is private or gone now says so instead of showing the visitor their own list.
* Fixed: a shared wish list showed the owner's first list instead of the list the link was made for.

= 0.2.86 =
* Fixed: e-mail content an extension adds to an order mail (licence keys from Software Licensing, for example) was placed in a separate box below the mail's footer whenever the template had no {extension_blocks} placeholder. It now sits inside the mail directly under the download links (or the payment instructions), and the "Resend downloads email" action in Sales includes it too. The placeholder is listed in the template editor's variables and seeded into new installs' Order Confirmation and downloads templates.
* Fixed: checkout messages and the payment method list could show a payment method by its internal name ("check", "authorize_net") when the method had been saved without a display name. The gateway's own name ("Pay by Check", "Credit / Debit Card (Authorize.net)") is used instead, in the checkout, on orders and in the admin form.
* Fixed: wish list hearts on product cards lit up only for the 20 most recently saved products; every saved product now shows as saved.
* Fixed: a customer could end up with two wish lists, the second one invisible; duplicates are merged on update and can no longer be created.
* Fixed: Email Campaigns — the campaign editor kept showing "Draft" after a send, and re-opening a sent newsletter showed "Draft" too. The editor now shows Sent / Sending / Paused, read-only, and Save no longer writes an old status over a sent newsletter.
* Fixed: Email Campaigns — a subscriber set back from Bounced to Active was still skipped by every send. Setting Active clears the bounce record; setting Bounced records it, so the send log says why an address was skipped.
* Added: Wish List → "Remove purchased items" (off by default): once an order is paid, its products leave the customer's wish list.
* Added: a filter for extensions to cap the quantity of a cart line (titancart_cart_line_max_quantity); Subscriptions 1.0.11 uses it so a subscription line is always one unit.

= 0.2.85 =
* Fixed: a card payment confirmed on the page (Stripe) could leave the order at "Pending Payment" with its transaction still pending whenever Stripe's webhook did not reach the store (endpoint not created, signing secret changed, delivery blocked), although the money was taken. The shopper's own return to the store now completes the transaction and moves the order to Processing, and an order already in that state is completed the next time its finalize call runs; the webhook remains the backup for a tab closed mid-payment.
* Fixed: on the product page, the shop grid and quick view, the message explaining why a product could not be added to the cart (choose the options first, out of stock, a store rule) was written to the very bottom of the page, out of sight. It now appears directly under the button that was clicked.
* Changed: the checkout note and the refusal shown when an order saves a card without charging it today (a Subscriptions pre-order, and from Subscriptions 1.0.10 a free trial) no longer say "pre-order" in every case; the Subscriptions extension supplies the pre-order or free-trial wording. New filters titancart_payment_restriction and titancart_vault_only_refusal.
* Changed: the Subscriptions plan form explains Signup Fee and Trial Days, and the Allow Mixed Cart / Zero Initial Checkout settings say what they do, as built in Subscriptions 1.0.10.

= 0.2.84 =
* Fixed: Email Campaigns — the %UNSUBSCRIBE_LINK and %ACTIVATION_LINK tags printed a bare web address in the mail. They now render as "Unsubscribe" and "Confirm subscription" links; a tag placed inside your own link keeps working as before. Opening an unsubscribe link now shows a page with an Unsubscribe button instead of unsubscribing on the spot, so mail scanners and link previews that fetch links can no longer opt a reader out. The one-click unsubscribe mailbox providers use (the List-Unsubscribe header) is unchanged.
* Fixed: Email Campaigns — a reader who had unsubscribed could not sign up again: the form answered "You are already subscribed!" and changed nothing. Signing up again through the form, the checkout tick or the registration tick now re-activates the address ("Welcome back — you're subscribed again."), keeping its lists. Adding an address by hand under Growth → Email Campaigns does not.
* Fixed: Email Campaigns — the double opt-in confirmation mail only existed if you had built an autoresponder carrying %ACTIVATION_LINK and attached it to the list; without one, sign-ups stayed unconfirmed and never received a campaign. A built-in "Subscription confirmation" mail now goes out whenever no autoresponder with the tag does — editable under Settings → Notifications → Templates, with its own toggle under Email Campaigns. A sign-up that never got a link can re-submit the form to receive it.

= 0.2.83 =
* Fixed: Wish List → "Allow guest wish lists" (on by default) now does what it says. A shopper who is not signed in can save items with the heart on product cards and product pages, see the list at My Account → Wishlist (with a note that it lives in this browser for 30 days), remove items and add them to the cart. The list is kept on the same cookie as the cart, follows the shopper through a guest checkout, and is merged into their account when they sign in or register, respecting "Maximum items per wish list". Guest list changes are limited to 60 per hour per network address; lists untouched for 30 days are cleaned up daily. Sharing a list still needs an account. With the switch off, guests are asked to log in as before.

= 0.2.82 =
* Fixed: with reCAPTCHA v2 or Cloudflare Turnstile, a guest checkout paid by a card entered on the page (Stripe, Authorize.net, Square) or by Venmo that failed once — an address error, a declined card, a cancelled Venmo window — could not be re-submitted without reloading. The widget now resets on those paths too; 0.2.81 covered offline methods, PayPal and free orders.
* Fixed: a Subscriptions pre-order (nothing charged until the launch date) offered PayPal, Square and Authorize.net, which cannot save a card without a charge, and the order then failed with the gateway's own error. They are now hidden at checkout for a pre-order with a note saying why, and the server refuses them. Needs Subscriptions 1.0.9.
* Changed: Email Campaigns' subscriber, list and campaign queries run through TitanCart's database layer. Send-log and campaign "sent" times are now recorded in UTC like every other TitanCart timestamp; earlier rows keep their local-time stamps.

= 0.2.81 =
* Fixed: on a page built with the [titancart_account] shortcode every account link — the sidebar, the dashboard cards, order rows, "View all", "Back to My Orders", breadcrumbs, "Forgot Password?" — now stays on that page; they led to /my-account/. Signing in or registering on such a page also stays on it. The page no longer prints a second "My Account" hero above the host page's own title.
* Fixed: the shop, category, tag and brand pages window their page numbers (first, last, the current page ±2, "…" between) and wrap instead of printing every page number in one row — on the first load, after a filter or sort, and with "Pagination on top". The same window the My Account orders list uses.
* Fixed: with reCAPTCHA v2 or Cloudflare Turnstile, a review or a guest checkout that failed once (a missing rating, an address error, a declined card, a failed check) could not be re-submitted without reloading — the widget now resets after every failed attempt. reCAPTCHA v3 was not affected.
* Fixed: a page whose builder stores its layout outside the page content (so WordPress cannot see the shortcode in it) now loads the storefront styles and scripts for every TitanCart shortcode, and the account shortcode's sign-in form works on it.

= 0.2.80 =
* Fixed: a page built with the [titancart_account] shortcode now shows the same styled Sign In / Sign Up cards and account sections as /my-account/ — the sign-in form and the orders, addresses and profile pages on such a page rendered unstyled. The [titancart_my_orders] list wears the same styles.
* Fixed: after signing in from a "Log in" link (checkout, reviews, wishlist, orders) the customer returns to the page they came from; they landed on the account dashboard.
* Fixed: a Loyalty Rewards referral link now pre-fills the referral code on the My Account sign-up form — referrals made through that form were not credited.
* New: My Account → Orders pages through the whole order history; it stopped at the "Orders per page" count.
* Changed: My Account — the orders, order detail, returns, wishlist, addresses and reward points sections and the dashboard's Recent Orders sit in a white bordered panel, matching the extension sections.
* Fixed: extension settings cards refuse an out-of-range value on Save — Access Restriction attempts, window and block duration need at least 1, Reviews per page 1–50, Emails per batch 1–200, Return period at least 1. A stored out-of-range value is corrected once on update (the Access Restriction card could show a 0 that the lockout already treated as 1).
* Fixed: Returns — a return period saved as 0 removed "Request Return" from every order without a message; the period is never shorter than one day.
* New: Wishlist → "Maximum items per wish list" is enforced (0 = unlimited); the setting had no effect.
* Changed: "Product Code" replaces "SKU" in the remaining admin labels and hints.
* Removed: templates/account/login-register.php, orders.php, addresses.php and profile.php — the account shortcode renders account/dashboard.php like the /my-account/ page. A theme override of those four files is no longer loaded.
* Internal: unused address-book code removed; the newsletter subscribe route no longer queries the database directly.

= 0.2.79 =
* Fixed: an order with nothing to pay — a free product, a 100% coupon, or a basket fully covered by a gift card or reward points — now completes like a paid one: it moves to Processing, the customer gets the Order Confirmation and any download links, the admin gets the New Order notice, and extensions issue what they sell (licence keys and the like). Such orders used to stay Pending with no e-mail and were cancelled as unpaid a day later. On a store with payment methods the checkout now shows "No payment required for this order." instead of the payment options when the total is zero.
* Security: the public account-registration API route now runs the Bot Protection "Registration form" check (when Bot Protection is on) and is limited per visitor address — 5 registrations an hour; the newsletter and back-in-stock sign-up routes are limited to 10 an hour (the newsletter route re-sent the activation e-mail on every call). The waitlist and newsletter forms themselves are not bot-checked; the help centre says which forms are.
* Fixed: the Sign In form on a page that uses the [titancart_account] shortcode no longer sends a visitor to WordPress's own login screen after a wrong password or a failed verification — they return to the same page with the message. Those failures count toward the customer lockout, not the administrator one.
* Fixed: a customer who holds both a default billing and a default shipping address — checkout pre-fills the billing one and the customers export reads Company and Country from it (the pick was undefined). My Account → Addresses → "Set Default" no longer removes the default of the other type, and a guest who saves their address no longer overwrites a saved shipping address.
* Fixed: Settings → Site Backup → Download now serves the backup through an admin-only link that expires after 15 minutes. The old link pointed straight at the protected folder and did not download on most hosts.
* Fixed: demo-store export packages under wp-content/uploads are removed after seven days; they were never cleaned up.
* Fixed: Settings → Appearance — "Products per page" accepts 1–48 and "Number of columns in the product list" 1–6 on Save (values outside the range were accepted and silently corrected on the storefront; stored values are brought into range on update). A saved 0 in "Orders per page", the product-grid columns or the Access Restriction lockout values no longer empties the My Account orders list, collapses the grid to one column, blocks a visitor on their first failed login or blocks them permanently. The unused "Elements per page" setting is removed.

= 0.2.78 =
* New: Cloudflare Turnstile can replace Google reCAPTCHA. Extensions → Bot Protection (reCAPTCHA / Turnstile) → Provider; paste the Turnstile site key and secret key from your Cloudflare dashboard (the widget's Managed / Non-interactive / Invisible mode is chosen there). Existing reCAPTCHA keys and settings are untouched; the default stays reCAPTCHA v2. Visitors now see "Please complete the verification." and "Verification failed. Please try again." whichever provider is on.
* Fixed: CSV exports (Import / Export, the Categories exports, Revenue Reports) are no longer written as public files under wp-content/uploads — anyone holding the link could read customer and order data for 24 hours without logging in. The Download link is now an admin-only address that builds the file when opened and expires after 15 minutes; nothing is stored on disk. Files from earlier versions are still removed by the hourly clean-up.
* New: the Company a customer enters at registration is now on their record — shown in the customer editor and under My Account → Profile, included in the customers export and pre-filled at checkout. Before, it was stored where nothing read it.
* Fixed: Appearance → "Product list default sorting" applies to the first page of the shop, category, tag and brand pages and of [titancart_shop]. The first page was always newest-first while the sort box and the following pages used the setting, so page 2 skipped or repeated products.
* Fixed: Appearance → "Products per page" is limited to 48, the most the storefront loads per page; a larger value showed N products on page 1 and 48 on every later page, and 0 broke the category, tag and brand pages.
* Fixed: shop paging — the address bar now follows the page buttons, so page 2 can be bookmarked, shared and returned to with Back; Load more and infinite scroll continue from the page that was opened (they restarted at page 2); each page is its own canonical address, on a [titancart_shop] page too. The [titancart_shop] status attribute, which never reached the following pages, is removed — the shortcode lists active products.
* Fixed: a published page that still contains [titancart_gift_cards] on an edition without the Gift Cards feature printed the shortcode as text.
* Fixed: Storefront → Pages — assigning FAQ, Testimonials or Gift Cards to a page that does not contain the feature's shortcode now shows a warning under the selector (the page is still saved; pages built with Elementor are recognised).
* Fixed: product editor — a chosen category now shows its parent path ("Accessories · Electronics") so two categories with the same name can be told apart; the category picker loads up to 500 categories (was 200).
* Fixed: customer editor — the address card is titled Billing Address or Shipping Address after the address it shows; an imported customer's billing address was labelled "Shipping Address".
* Fixed: CSV import — a file with Product Code and URL Slug only no longer fails the pre-run check with "Product name is required"; a name is required only for a product that does not exist yet. A name made only of symbols now gets its slug from the Product Code. The categories Status hint lists H = Hidden.
* Fixed: CSV import — a row the pre-run check flagged was still written when you continued past the errors (a row without a name became a blank, published product). The same check now runs row by row during the import: a flagged row is skipped and logged as "Row N: reason", or fails the import when skipping errors is off. The upload step now shows the server's reason instead of a bare "Upload failed.".
* Fixed: CSV import (orders) — the pre-run check no longer flags the Status of a row that updates an existing order, where the status is never written.
* Changed: products export — the Quantity, Track Inventory and Images columns now use the importer's labels (were Stock Qty, Inventory Tracking, Image URLs), so a re-import maps them automatically.
* Fixed: an upload that was never started no longer sits in Recent Imports as "queued" and then "failed — timed out"; it is removed with its file after 24 hours. A job that times out now loses its uploaded file too.
* Fixed: cancelling an import in its final seconds could leave it marked "Import Complete" without the "Cancelled by…" line in its log.
* Database: Migration 86 — adds the Company column to customers and copies the values saved by earlier registrations.

= 0.2.77 =
* Fixed: CSV import — an empty Description, Short Description, Meta Title or Meta Description cell erased the saved text of a product that already existed (a price-list update with an empty Description column wiped every description). An empty cell now changes nothing anywhere in a products, categories or customers import.
* Fixed: CSV import — a product's URL slug was regenerated from its name on every re-import, replacing a hand-set address; it is now written only when the file supplies one or the product has none. A file with just Product Code and URL Slug now updates the slug, supplied and auto-created product and category slugs are made unique, and a deleted product's slug no longer forces "-2" on a live one.
* Fixed: CSV import — the first entry of the Categories column is now the product's one main category. A re-import with a different first entry used to leave the product with two main categories.
* Fixed: CSV import (customers) — empty Company, Address 2, City, State, Postcode or Country cells no longer blank the customer's saved billing address.
* New: CSV import — the check before a run now covers orders, order items, product reviews and waitlist files (e-mail, order status, rating, known order number and Product Code), and List Price / Cost Price must be numeric.
* Fixed: the Import / Export clean-up never ran. Exported CSV files are now deleted after 24 hours, as the page has always said, and an import with no progress for 24 hours is marked failed. After updating, export files older than a day are removed at the first hourly run.
* Fixed: import wizard — cancelling a job from Recent Imports now ends the wizard with "Import Cancelled" instead of leaving "Processing in background…"; Recent Imports refreshes when a job ends, says why a Cancel was refused, and each job has a Log you can open.
* Changed: products export — Categories now holds the main category as a full Parent///Child path, and a new Secondary Categories column holds the rest. This is the format the importer reads, so an export re-imports into the same tree. Note: re-importing a products export made before this version sets each product's main category to the first name in its Categories cell.
* Fixed: a WordPress page carrying [titancart_shop] — sorting, filters, the view toggle and the page buttons did nothing. They work now, the page buttons are real links, and per_page is limited to 48.
* Fixed: the product page printed "Free shipping & returns: On all orders over $200!" and "Estimated Delivery: 5–10 business days" on every store. Both lines are gone; an extension can still print a delivery estimate there.
* Fixed: an unknown product-tag address now answers 404 instead of an empty tag page, and a tag with a non-Latin name (Cyrillic, Greek, CJK…) now shows its products instead of an empty page.
* Fixed: product reviews import — a Status written with a capital ("Pending") was stored as approved.
* Fixed: [titancart_wishlist], [titancart_reviews] and [titancart_review_form] were printed as raw text when the feature was switched off.
* Fixed: adding a customer through the REST API without a password is refused instead of creating a record nobody can sign in to.
* Database: Migration 85 — clears duplicate main-category links left by earlier imports and schedules the Import / Export clean-up.

= 0.2.76 =
* Fixed: Customers → + Add Customer with a password saved the login but not the record — the Status, phone, date of birth, notes and address typed on the form were lost, no welcome e-mail went out, and the form stayed open ("A customer with this email already exists." on a second Save). The record is now saved in full and opens after Save.
* Fixed: on a store installed fresh, the Wholesale customer group was offered on the registration form (sign-up mode Open); new installs now start with Customer = Open, Wholesale = Apply, Guest = Closed, as updated stores already do.
* Fixed: a customer who deleted their own account under My Account kept their customer-group memberships, and those invisible rows could stop you deleting the group ("still used by N members" with an empty Members page). The self-delete now removes them and the check counts only live customers.
* Fixed: a guest who later registered with the same e-mail lost the phone number from their order when the registration form had no phone box.
* Database: Migration 84 — removes customer-group membership rows whose customer no longer exists or was deleted.

= 0.2.75 =
* New: Customers → Customer Groups — membership is administered at last. Each group has a Members list (add a customer by name or e-mail, set a row to Active / Pending / Declined, remove), the customer's own page has a Customer Groups card, and a Requests tab lists pending applications with Approve / Decline.
* New: customer groups you apply for. Each group now has a sign-up mode — Open (offered on the registration form), Apply (the customer applies under My Account → Customer Groups and you approve or decline, with an e-mail either way) or Closed (members are added by you). Every registered customer is in the Customer group automatically, including existing ones; the Wholesale group becomes apply-for on upgrade; the Marketplace's Vendors group stays managed by the Marketplace.
* Fixed: a shopper could pick Wholesale (or, on a marketplace store, Vendors) on the registration form and join at once.
* Fixed: a customer who signed up with Google, Facebook or Apple skipped "Administrator must activate new accounts" and got no welcome e-mail, admin notice, sign-up bonus or webhook; they are now registered the same way as a form sign-up.
* Fixed: an unknown product, category or brand address answered 200 to a HEAD request (crawlers and link checkers) while the page said "not found"; a product set to Hidden is reachable by direct link, like a hidden category.
* Fixed: Settings → Import / Export — a queued or running import can be cancelled, and an import left with no progress for 24 hours is marked failed instead of sitting forever.
* Fixed: Settings → API & Integrations — a burst of parallel calls on one key could pass the rate limit; the counter is atomic now.
* Fixed: Settings → Security → Minimum password length below 6 was accepted but never applied; it is floored at 6, the storefront forms show the configured length, and passwords set in the admin are checked too. The Currencies page note names the primary-currency rule instead of a setting that did not exist.
* Fixed: My Account "Total Spent" now excludes refunded orders (the same rule Revenue Reports uses); a WordPress sign-in error no longer shows "<strong>" literally.
* Database: Migration 83 — sign-up modes on the seeded groups, the Customer-group back-fill, an atomic API rate counter, a cancelled import status, and the three customer-group e-mail templates revived under Settings → Notifications.

= 0.2.74 =
* Changed: a customer whose account is Disabled (awaiting approval, or deactivated) or Banned can no longer sign in anywhere — wp-login.php, the My Account form, the shortcode form, Google / Facebook / Apple sign-in and Application Passwords — and their open sessions end when the status is changed. Previously only the My Account form checked, and only for Disabled. Administrators are exempt.
* Fixed: Customers → Customer Groups — deleting a group left its members, Bulk Buys price tiers, Loyalty Rewards rates and subscription-plan links pointing at a group that no longer existed (and they kept paying out). Delete is now refused while anything uses the group, with the counts shown; the built-in Guest, Customer, Wholesale and Vendors groups cannot be deleted; renaming a group no longer changes its internal handle; a duplicate name is reported instead of silently creating nothing; the page shows each group's member count and every server error.
* Changed: a Disabled customer group no longer grants its members tier pricing, catalog promotions or loyalty rates — the advertised behaviour.
* Fixed: Customers → Customers — the Search card's Name, Phone and E-mail boxes work as three filters (Phone never matched before); changing a customer's e-mail now changes their WordPress login e-mail too; notes keep their line breaks; a new default address replaces the previous default instead of sitting beside it; deleting a customer schedules the anonymisation of their orders that the card already promised and clears their group memberships; the Spent column uses the store currency; the Tax exempt and Language fields (never saved / one option) are gone until built; the Administrators Status radio (never sent) is gone — change the role instead; Last login is now recorded.
* Fixed: My Account dashboard "Total Orders / Total Spent" counted only the most recent page of orders. The GDPR export's wishlist section was always empty. The Delete-account button on the profile page read the wrong setting. Password minimum aligned to 6 everywhere.
* Fixed: Settings → Customer Fields — the Show / Required boxes on built-in rows (name, e-mail, address…) did nothing; they are no longer offered and the hint says what the page does. Field labels can be edited. Five field types that rendered as a plain text box are no longer offered for new fields. The seeded second address line is labelled "Address line 2".
* Fixed: Settings — "Minimum search query length" was saved in one place and read from another (inert); 15 Logging toggles that no code ever wrote to are gone, and "Shipping rate errors" / "Settings changes" now govern the rows they name; "Products per page" shows the value the storefront uses (24); the packing slip uses TitanCart's date format like the invoice; the Social Login and Site Backup cards describe what exists; the Currencies page says that extra currencies are stored for reference only.
* Fixed: storefront shortcodes — [titancart_account] showed the login panel to signed-in customers; [titancart_cart], [titancart_checkout] and [titancart_account] on a page rendered the theme header twice and without TitanCart's styles and scripts; [titancart_shop] pagination was stuck on page 1. The fallback header no longer advertises "Free shipping on orders over $50" or links FAQ / Contact / About / Careers to pages that may not exist. An unknown category address returns 404 instead of the shop index; an unknown My Account section says so; a notice asks for pretty permalinks when WordPress is on Plain.
* Fixed: Settings → API & Integrations — every keyed Store API call counted twice against the key's rate limit and was logged twice (WordPress runs a route's permission check again to build the Allow header). Once now.
* Changed: Settings → Import / Export history reads "N of M rows processed".
* Database: two additive columns for customer groups you apply for (coming): membership status and per-group sign-up mode. Existing data is unaffected.

= 0.2.73 =
* Fixed: none of the Import Settings (import strategy, test import, skip rows with errors, delete additional images, set quantity to zero) reached the import — they were posted as one field the server did not decode — so every import stopped at its first bad row and "Update existing" never applied. They are honoured now.
* Fixed: Settings → Import / Export processed every row after a failed row a second time (duplicate reviews, order items and addresses) and a file whose last rows kept failing re-ran every 5 seconds forever. Progress now counts rows read separately from rows imported, and a job always finishes.
* Fixed: "Perform test import — only the first 5 rows" imported up to 100 rows. It stops at 5.
* Fixed: an order imported with a status the store does not have was saved with no status and hidden from every list. Unknown statuses are now reported as row errors; the single letters the old hint suggested (P, C, O…) are translated to the matching status, and the sample orders file uses status names.
* Fixed: a blank cell in a yes/no column (Featured, Track Inventory, Free Shipping…) switched the setting off on update, and "no" switched it on. Blank cells are now left alone and no / false / off mean no.
* Fixed: a categories import set to "Create new only" created the same categories again on every run, and blank cells wiped existing descriptions. Customers are matched to an existing record (including a guest who ordered before) instead of adding a second one, and a re-import updates the customer's billing address instead of adding another. Imported customers no longer carry an unregistered role.
* Fixed: the import's Tax Class, Search Words, Out-of-stock Action and category Position columns were accepted but never saved; they are saved now. "Page Title" is no longer offered (there is no such field).
* Fixed: a required field left unmapped no longer starts an import that fails on every row, and a column headed "ID" is no longer auto-mapped to Width. Image download failures are written to the job log and System Logs.
* Fixed: Storefront → SEO — "Canonical URLs" and "Noindex filter pages" were saved but never read, and the robots.txt tab was never served. Both toggles work, the robots.txt text is served (with the sitemap line), the Default Meta Templates are applied to products without their own title or description, and the cart, checkout, account and search pages are marked noindex. The "Trailing slash" toggle is gone: WordPress Settings → Permalinks already decides it.
* Fixed: with Yoast SEO, Rank Math, SEOPress or All in One SEO active, TitanCart no longer adds a second canonical tag, document title or Product structured data.
* Fixed: a sub-category answered at two addresses with a self-referencing canonical on each; the nested address now redirects to the one the catalog links to. Image alt text left blank falls back to the product name. SEO queries follow the storefront language instead of always English.
* Fixed (Pro): Sales → Revenue Reports — the Tax tab was empty on every store; the per-rate tax lines are now recorded with each new order (orders placed earlier appear as one combined line). Export CSV exports the period shown, not just today; the Referrals tab's Export works; Net Revenue no longer subtracts coupon discounts twice; the Products tab shows one row per product with a quantity-weighted average price; New Customers counts customer records, not WordPress users; the Sales tab has a pager; export files are cleaned up hourly as advertised.
* Fixed (Pro): the Store API behind Settings → API & Integrations keys never answered with a key — its routes were taken by the public catalog routes. Keyed routes now live under /api/store/, call the real catalog, log every request to the key's Logs panel, return 403 for a revoked key, send a Retry-After header when rate-limited, and a webhook's generated signing secret is shown once on creation.
* Fixed: a shopper signing in with Google, Facebook or Apple for the first time on an existing WordPress account now gets a customer record straight away, not on the next My Account visit.

= 0.2.71 =
* Fixed: the "Save your details for next time" card shown after a guest checkout failed with "reCAPTCHA verification failed" on stores where reCAPTCHA protects registration, because the card did not show the reCAPTCHA check. The card now carries it, so the account is created in place.

= 0.2.70 =
* Fixed: a shopper who had checked out as a guest and later created an account with the same e-mail address (including from the "Save your details for next time" card after checkout) got an account TitanCart could not load: My Account greeted "Hello, there!" with no orders, and Customers kept a second, unlinked record. The guest record is now attached to the new account, so earlier guest orders, addresses and totals appear under it. The same applies when such a shopper signs in for the first time or an administrator creates the account from Customers → Add Customer.
* Fixed: the account page built from the [titancart_account] shortcode stopped with a PHP error when General Settings → Customers → "Allow customer to sign up for customer group" was on (the template called a database method that does not exist and read a column that does not exist). The Customer Group dropdown now lists the same groups as the My Account page: active groups except Guest and groups granted by a subscription plan.
* Fixed: on that shortcode page the Customer Group dropdown was hidden until the setting had been saved once; it now follows the setting's default (on).

= 0.2.69 =
* Fixed: orders paid by Check, Bank Transfer or Cash on Delivery could not be refunded from the order page ("No completed payment found for this order"). The payment is now recorded as received when the order enters Processing or Completed, and existing paid offline orders are updated on upgrade.
* Fixed: a refund of part of an offline-paid order no longer moves the order to Refunded; only a refund of the full total does, as with card payments.
* Fixed: Settings → Order Statuses let a status be deleted while orders still used it (the check read a column that does not exist). The seven built-in order statuses and the default fulfillment status can be renamed and recoloured but no longer deleted; a status in use by orders or shipments is refused with the count.
* Fixed: the Position typed when creating a status was ignored; the Gift Card Statuses tab, which nothing read, is gone; the retired "Reduce" inventory action is no longer accepted.
* Fixed: the order-received page after checkout showed built-in status names and colours of its own and the raw handle for a custom status; it now shows the name and colour set under Settings → Order Statuses.
* Fixed: Extensions → Updates showed a permanent "Up to date" and a fictitious update-history entry; the indicator now reflects the last check, the history card is gone, TitanCart itself is updated from WordPress → Plugins, and core no longer lists itself under Purchased Extensions.
* Fixed: on Sales → Fulfillment the shipment note was labelled as internal although it is e-mailed to the customer; it is now "Note to the customer". The Shipping Method shown on a shipment falls back to the order's method, the Create Shipment search covers every status the Needs Fulfillment queue uses, and digital items are no longer offered for shipping.
* Fixed: the Issue Refund window showed "$" and "USD" for every store; it now uses the order's currency, and Square refunds are requested in the order's currency.
* Fixed: the System Logs toggles "Refunds" and "Refund processed" never produced a row; every refund is now logged under both.
* Changed: the Cancelled e-mail no longer promises a refund within 5–10 business days (cancelling an order does not move money); stores that never edited that template receive the new wording on upgrade.

= 0.2.68 =
* Fixed: Sales → Active Carts → opening a cart showed "Cart Items (0)" and a $0 subtotal for every cart; the detail page now lists the cart's items with their product codes.
* Fixed: guest rows on Sales → Active Carts had no label; they now read "Session" followed by the session's short id.

= 0.2.67 =
* Fixed: every TitanCart page (shop, product, cart, checkout, account, search) told WordPress it was the blog index — the page carried the "blog" body class, and on a store whose homepage shows the latest posts, themes showed the blog header and SEO plugins printed the homepage title on every product page. TitanCart pages are now plain pages to WordPress.
* Fixed: the "View all results" link in the search suggestions dropdown pointed at the site root; it now uses the store's search page, so it works when WordPress is installed in a sub-folder.
* Fixed: product, attribute and order-item names read by the order confirmation page, the printable invoice, the CSV import / export and the API always used English; they now follow the store's language (WPML, Polylang or the WordPress site language, limited to the languages set up under Settings → Languages).

= 0.2.66 =
* Added: back-in-stock e-mails go out by themselves. When a product that shoppers signed up for comes back into stock — through the product editor, Bulk Edit, a CSV import, a returned order or an order edit — the people on its Waitlist tab receive the "Back in Stock Notification" e-mail, oldest sign-ups first. Two new settings under Settings → General Settings → Catalog: "Notify the waitlist automatically" (on) and "Back-in-stock e-mails per restock" (match the quantity restocked, at least 10). Notify All on the Waitlist tab still e-mails everyone waiting.
* Changed: the low-stock alert now fires from every way stock can change — typing a new quantity in the product editor, Bulk Edit, a CSV import and the WooCommerce import — not only from sales and order edits. When several products fall into the low-stock band in one update you receive one "Low Stock Digest" e-mail listing them instead of one e-mail per product (new template under Settings → Notifications → Templates).
* Fixed: since 0.2.65 the "Back in Stock Notification" e-mail greeted the shopper with the raw placeholder {customer_first_name}; the name is filled in again ("there" when the sign-up had no name).

= 0.2.65 =
* Added: a shipment e-mail. Tick "E-mail the customer about this shipment" when you create a shipment under Sales → Fulfillment and the customer receives the "Order Shipped" e-mail with the items in that shipment, the carrier, the tracking number and a Track button. Changing the tracking number of an existing shipment with the box ticked sends "Tracking information updated". Both are templates under Settings → Notifications → Templates.
* Changed: every remaining e-mail now renders its template under Settings → Notifications → Templates — the gift card, the return e-mails (requested, approved, declined, completed), the account e-mails, the back-in-stock, low-stock and new-review notices. No row is marked "Built-in layout" any more; editing the subject or body changes what is sent. Templates you edited keep your edits; untouched ones move to the branded layout with your logo, colour and company footer.
* Added: the Department E-mail Addresses under Settings → General Settings → Company now work. The user department is the From address of the account e-mails; the support department becomes the Reply-To of every customer e-mail and is available as the {support_email} placeholder; the newsletter Reply-To is set on every campaign.
* Added: "Account details were updated" (Settings → Notifications, Account group) — sent when a customer changes their own details under My Account. Off until you switch it on.
* Added: "Live shipping rates failed" (System group) — when USPS, UPS or FedEx rejects a live-rate request, the store administrator gets at most one e-mail per carrier per hour and every failure is listed under Settings → System Logs. Off until you switch it on.
* Changed: the e-mail to the administrator about an order status change has its own subject, so it is no longer threaded under the customer's e-mail in Gmail.
* Fixed: the "New return request" e-mail went to the order department; it now goes to the site administrator address like every other administrator notice.

= 0.2.64 =
* Changed: every order e-mail (confirmation, new-order notice to the administrator, order received while a card payment is authorised or under review, status changes to the customer and the administrator, download links) is now sent from its template under Settings → Notifications → Templates. Editing the subject or body there changes what is sent; before, the edits were saved but the mails used a fixed layout.
* Changed: the status e-mail templates are now named after your order statuses (Pending, Processing, On Hold, Completed, Cancelled, Refunded, Failed) with a generic "other statuses" template for statuses you add. Existing templates keep any edits you made.
* Added: template placeholders for the items table, totals, addresses, payment instructions, download links, invoice link, payment and shipping method, tracking number, and more; the Templates tab lists them.
* Fixed: the "View your order" button in order e-mails pointed at a page that does not exist. It now opens the order under My Account → Orders.
* Fixed: saving a template no longer drops the document type line at the top of the body.
* Changed: the Test Email tab and the template editor's "Send test" now send the same template the store sends, with sample order data.

= 0.2.63 =
* Fixed: a review posted by a shopper who was not signed in failed with a server error after it had been saved: the review reached the Pending list but the shopper saw an error instead of the confirmation, and the "New product review" e-mail to the store administrator was not sent. Affected 0.2.60 through 0.2.62.

= 0.2.62 =
* Fixed: after posting a review on a store that moderates reviews, coming back to the product page said "You have already submitted a review for this product." as if the review had been refused. The page now says the review is awaiting approval while it is pending and "You have already reviewed this product." once it is published, and the message shown right after submitting says the same.
* Changed: with "Only buyers can review" on, a signed-in customer who has no completed order for the product now sees "Only customers who bought this product can review it." in place of the form, instead of the form and a refusal on submit.

= 0.2.61 =
* Fixed: the four cards above the admin Products list now count the whole store (or the whole filtered set when a search, status or category filter is on) - before, "In Stock", "Low Stock" and "Inactive" counted only the page on screen beside a store-wide total, and the percentage chips on three of them were fixed text, not measurements. Each card now says what its number is made of instead.
* Fixed: the Dashboard's Low Stock Alerts list and the low-stock report no longer list products whose inventory is not tracked - those show as Unlimited everywhere else.

= 0.2.60 =
* Changed: Settings - Notifications now does what it shows. Every e-mail TitanCart sends - order placed, order status changes, download links, back in stock, low stock, new account, account activated or deactivated, new review, and (Pro) gift card delivery and returns - is switched on or off by its toggle, and setting a template to Disabled stops that mail. Events that nothing could ever send (group membership, review replies, gift card status changes, shipping errors, password recovery - which WordPress sends itself) have left the page.
* New: an administrator copy of the order status change e-mails, a new-account notice, account activated and deactivated notices, and a new-review notice, all rendered from the editable admin templates. The administrator copies are off until you switch them on, so an upgrade sends nothing new.
* Fixed: saving an e-mail template no longer strips its HTML wrapper, and "Send test" on a template now sends that template's edited subject and body with sample values instead of the built-in layout.
* Changed: the "Site administrator e-mail address" under General Settings - Company is now where admin notifications go (blank = the WordPress admin e-mail); the "(coming soon)" label is gone.

= 0.2.59 =
* Fixed (Pro): the return deadline shown on the My Account returns page was a day early in stores west of UTC. It now shows the right day, and the return window runs through the end of that day in the store's timezone instead of ending at the hour the order was placed, so a customer who reads the date can rely on it.

= 0.2.58 =
* Changed (Pro): the Authorize.net card form at checkout now behaves like the Stripe and Square forms - the card number groups into fours as you type and shows the card brand, expiry is one MM / YY field, and a wrong number, a past expiry or a short security code is flagged under its own field before you place the order instead of after. Card details still go straight from the browser to Authorize.net.

= 0.2.57 =
* Fixed: Age Verification's "Hide product entirely" now hides. For a visitor who has not verified an age that meets a product's requirement, restricted products are left out of the shop, category, brand and search listings and the filter counts; a direct link still shows the age gate. Before, this option behaved exactly like "Redirect to homepage".
* Fixed: a product that is age-restricted only through its category now shows the age gate on its product page. Before, the page showed no gate while adding the product to the cart was refused, so a visitor without the site-wide gate had no way to verify.

= 0.2.56 =
* Fixed: the product editor's two Shipping-tab controls now change what is charged. "Free shipping" leaves the product out of the shipping calculation (its price, weight and count no longer feed the rate tables or the carrier quote), and when every item in the cart that requires shipping ships free, every shipping method is offered at $0. "Per-item surcharge" is added per unit to every shipping method the shopper can pick. Before, both were saved and ignored.
* Fixed: a product with "Requires shipping" unticked (a service, a virtual good) no longer counts towards the price, weight and item-count bands of a rate table when it shares the cart with a physical product.
* Changed: the installation steps in this readme now point at the store setup checklist on help.titancart.io instead of a first-run step that did not exist.

= 0.2.55 =
* Changed: TitanCart Lite no longer shows controls for coupon codes it cannot create - the promo-code box on the cart page, the Promotions tile under the dashboard's Quick Actions, the Promotions card in General Settings and the Coupons step of the WooCommerce migration are gone from Lite. Coupon codes are part of Promotions, a Pro feature. Pro stores are unchanged.

= 0.2.54 =
* Changed: the product page's Reviews tab now shows the full review list - review titles, the Verified Purchase badge, helpful / not-helpful votes, a sort control (newest, oldest, highest, lowest, most helpful) and page links - instead of a cut-down list of the newest reviews. It is the [titancart_reviews] shortcode, so a theme can place the same list elsewhere.
* Fixed: the review list's sort control did nothing (the page reloaded with the same order); it now sorts, and opening a reviews page or sort link lands on the Reviews tab instead of the Description tab.
* Fixed: the review summary on the product page and the reviews API's stats are computed live from the approved reviews, so they always agree with the review count under the product name.
* Fixed: importing reviews (Tools - Import, type Reviews, and the WooCommerce importer) now recalculates each product's average rating and review count; before, product cards, the Top Rated sort and the Rating filter kept the pre-import values until a review on that product was moderated.

= 0.2.53 =
* Changed: "Allow guest reviews" (Customer Product Reviews settings) now reaches the product page - with it on, a visitor who is not signed in gets the review form with a required name and an optional e-mail (shown only to the merchant); with it off, or while "Only buyers can review" is on, the form asks them to log in. Before, the page always asked for a login whatever the setting said, so "Check for duplicate IP addresses" (guest reviews only) could never apply.
* Fixed: reviewer names on the product page's Reviews tab - every reviewer printed "Anonymous"; the tab now shows the customer's first name and last initial, or the name a guest gave.
* Changed: the reviews CSV import keeps the Name and Email columns for a review whose e-mail matches no customer, the WooCommerce importer keeps the comment author for reviews without a matching customer, and the reviews CSV export fills Reviewer Name / Reviewer Email for guest reviews.
* Fixed: a signed-in account that had no TitanCart customer record yet was treated as a guest when posting a review.
* Fixed: the reviews CSV import (Tools - Import, type Reviews) looked products up by a column that does not exist, so no row ever imported; it now matches the Product Code column against the product's own code.

= 0.2.52 =
* Changed: "Enable product reviews" (Customer Product Reviews settings) off now hides the Reviews tab, the review form and the star line on the product page; existing reviews, ratings and the moderation queue are kept. Turning the Customer Product Reviews extension off hides the tab the same way (it used to leave the tab in place with the raw shortcode text where the form should be).
* Changed: "Reviews per page" is now honoured - the product page shows that many of the newest approved reviews (10 by default; it always showed five), and the reviews API pages by the same number.
* Changed: the review settings' "Display" group (review form style, image uploads, customer location) is removed - nothing collected those yet; they return with the review photos build.

= 0.2.51 =
* Fixed: a quantity-based price now follows the quantity in the cart. Adding to a product already in the cart, changing the quantity on the cart page and signing in all re-check the price for the quantity (and customer group) the line ends up with, so a "10+" price is charged for ten units however they got there - and is no longer kept when the quantity drops below ten.
* Changed: the product editor's quantity-pricing "Customer group" list now shows the store's own Customer Groups by name. "Guests" is no longer offered (a signed-out shopper could never match it), and a group the list cannot name is kept as it is instead of being reset to "All customers" on save.
* Changed: the "File upload" option type is no longer offered when creating a product option, since the store does not collect the file yet; existing options of that type still load and save, and the product page no longer shows a file picker for them.
* Changed: the product editor's Availability "User groups" checkboxes are hidden until product visibility by customer group is built; they were never saved.

= 0.2.50 =
* Changed: the Products list now colours its "Low Stock" badge and its In Stock / Low Stock cards at the Catalog "Low stock notification threshold" (5 while that setting is 0, as before), and the Revenue Reports Products tab uses the same number - so the list, the dashboard and the reports agree on what "low" means.
* Fixed: products with Track Inventory switched off now show "Unlimited" in the Products list instead of "Out of Stock" when their quantity is 0.

= 0.2.49 =
* New: the "Product low stock alert" under Settings > Notifications is now really sent. When a sale or an order edit takes a tracked product down to the Catalog "Low stock notification threshold", the store administrator receives the "Product Low Stock Notification" e-mail (editable under Settings > Notifications > Templates) - once per product each time it drops into the band. Stores that set a threshold will start receiving it; switch the event off under Settings > Notifications if you only want the dashboard card and the log.
* Changed: the Waitlist tab's Notify button now sends the "Back in Stock Notification" template (HTML, greeting by name, a button to the product page, in the store's default language) instead of a fixed plain-text message, and respects the "Product is back in stock" switch and the template's Active/Disabled status. When nothing can be sent the tab says why.
* Under the hood: these two events are the first to read the Settings > Notifications toggles and templates; every other notification still uses its built-in layout for now.

= 0.2.48 =
* Changed (Pro): the RMA return period now counts from the latest ship date you recorded on the order's shipments in Fulfillment, and from the order date only when no ship date was recorded - so a customer gets the full period from the day the parcel actually left. The setting's hint, which used to speak of "delivery", now says exactly that.
* Fixed: the Catalog "Download link TTL (hours)" hint described a per-product control that does not exist. It now points to the real one (the product's own Download link TTL on its Downloads tab) and says that 0 means links never expire.

= 0.2.47 =
* Fixed: the "Payment instructions" box on a payment method's General tab is now shown where it always said it would be - in the Payment Instructions card on the thank-you page and on the order in the customer's account, above any bank details or cheque address the method itself prints. The default Cash on Delivery method ships with "Please have the exact amount ready." in that box, so stores that kept it will see that sentence appear; clear the box if you do not want it.
* New: the order confirmation e-mail carries the same Payment Instructions block, so Bank Transfer and Check customers receive the account details or mailing address in the e-mail they keep.
* Fixed: bank-transfer and cheque details keep their list layout on the thank-you page (the label / value pairs were being flattened to plain text).

= 0.2.46 =
* New (Pro): an Authorize.net webhook. The Signature Key field on the gateway's Configure tab now does what its hint always promised: with it saved and the Webhook URL shown in the editor registered in the Merchant Interface, a held-for-review payment you approve or decline, and a payment you capture or void there, update the order in seconds instead of on the hourly check - and a refund made in the Merchant Interface is now recorded on the order (full refunds move it to Refunded), which was never reported back before. Optional: without it the hourly check behaves exactly as in 0.2.45.

= 0.2.45 =
* Fixed: an order paid with a card that was only authorised - Square "Delayed capture", Authorize.net "Authorize Only", or a payment the gateway is holding for its own fraud review - no longer completes as if it were paid. The order now waits in On Hold with its stock reserved and its cart cleared; coupons, gift cards, points, integrations and the order confirmation all wait for the capture.
* New: a Payment panel on the order page lists the order's gateway transactions and, while a payment is authorised but not captured, offers Capture (charges the card, moves the order to Processing, sends the confirmation) and Void (releases the hold, cancels the order, returns the stock).
* New: the hourly payment check also follows authorised payments. A payment captured or approved in the gateway's own dashboard completes the order; one declined, voided or expired there cancels it, e-mails the customer and returns the stock. Settings > General Settings > Order Automation gains "Keep checking authorised payments for (days)".
* New: customers whose card was authorised or held for review receive an "Order Received" e-mail saying so; the "Order Confirmed" e-mail follows at capture.
* Changed: an order with an uncaptured authorisation cannot be moved to Processing or Completed by hand - capture or void it first. Cancelling such an order voids the authorisation.

= 0.2.44 =
* New: brand pages. Every choice of a Brand attribute now has its own page (/brands/brand-name/) with a logo, description, website link, page title and meta description, set in Attributes > (your Brand attribute) > Choices. A hidden choice takes its page offline.
* New: an all-brands page (/brands/) listing every brand that has products, with logos and product counts. Both pages are in the sitemap and the Appearance > Menus "TitanCart Pages" box.
* New: the brand name on product cards and the product page links to the brand's page.
* New: Settings > SEO lets you choose the brand URL pattern.
* Removed: the unused legacy brand tables and the products' brand_id column (never reachable from the admin; dropped only when empty).

= 0.2.43 =
* Fixed: a fresh install now creates the attribute choices table (tc_product_feature_variants), so attribute choices can be saved and product listings no longer log a database error on new stores.

= 0.2.42 =
* New: the search results page has the shop's grid / list / compact view toggle. It follows the same Settings > Appearance view options as the shop and remembers the visitor's choice.
* Fixed: the search box's suggestions now follow the same product scope as the shop and the search results page, so a theme or extension that limits which products a store shows limits the suggestions too.
* Fixed: the product page's grouped Attributes tab no longer overflows on narrow phones.
* Fixed: the shop script no longer errors on a page that draws its own toolbar.

= 0.2.41 =
* Changed: the product page's Attributes tab has a lighter look. Each attribute is its name, a dotted line and its value, without the grey name box, row lines or hover highlight.

= 0.2.40 =
* New: attribute groups. Products > Attributes > Attribute Groups lets you create a group such as Specifications or Dimensions, and each attribute has a Group field. On the product page the Attributes tab lists ungrouped attributes first, then each group under its own heading; product comparison shows the same headings. A group can set the categories for all of its attributes and can show them all on the product page with one tick. Deleting a group keeps its attributes. Stores without groups look exactly as before.

= 0.2.39 =
* Changed: Products > Attributes. "List Display" is now a single "Show on product cards" switch. You choose which attributes appear on product cards; your theme decides how they look. Existing attributes keep what they showed before.
* Changed: the "Size Pills" display type is now called "Text labels" in Attributes and in Product Filters. Nothing changes on the storefront.
* Changed: Products > Product Filters only offers the display types that suit the attribute: Checkbox and Multiple checkbox attributes filter as checkboxes; other attributes as checkboxes or colour swatches; Text labels attributes can also filter as labels. A filter you already saved keeps its display type.

= 0.2.38 =
* New: product search also finds products by an attribute value typed on the product, such as a UPC or a Manufacturer Part #. Works in the storefront search and in Products in the admin. Text attributes match on any part of the value; Number attributes match the exact number.
* New: storefront checkbox filters with more than 10 values show the first 10 with a "Show all" link and a search box, so long lists stay short. Ticked values always stay visible.

= 0.2.37 =
* Fixed: Products > Categories now shows a category's saved image when you reopen it. Before, the image box came back empty, and saving the category again removed the stored image. If you re-saved a category after giving it an image, set the image once more.

= 0.2.36 =
* New: Settings > General > Page Header. Choose the storefront page header style: Automatic (what your theme did before), Hero (a full-width banner with an image, on any theme) or Compact (a slim breadcrumb strip). Set a default banner image, a dark-mode image, height, focal point, overlay and title alignment.
* New: each storefront page (shop, product, cart, checkout, account, search, gift cards, order received) can use the default header, its own image and title, or no header at all.
* New: each top-level category can have its own banner image; subcategories inherit it.
* New: Thumbnails > "Convert new uploads to WebP" saves new JPEG and PNG uploads as WebP at your JPEG quality setting, dimensions unchanged.
* Fixed: the dark-mode banner image is now swapped in when the storefront is in dark mode; the stylesheet rule that did this was missing.
* Fixed: the page header on the cart and order-received pages now follows the same settings as every other page.

= 0.2.35 =
* Attributes: "Show in product comparison" now controls the compare table. Every attribute already in your store stays ticked by this update, so nothing disappears; untick an attribute to keep it out of the comparison.
* Product Filters: a filter whose attribute has been disabled no longer appears in the storefront sidebar.
* Product Filters: "Round To" now sets the step of the price slider and the min-max boxes, as its hint always said.
* Product Filters: Slider and Range are offered for the Price source only; Color swatches and Size pills for attribute sources only. A slider on an attribute drew a broken second price control.
* Attributes: "Show in storefront filters" is now "Available as a Product Filter" and links to Products > Product Filters, where the storefront filter is created. List Display offers Text chip, Color swatches and Hidden; "Number slider" and "Size pills" never changed a product card and are gone (existing attributes keep working).
* Attributes: the "All Groups" and "Group" dropdowns are removed; nothing could create a group.
* Fixed: a color value with no hex code now gets a distinct swatch on the product page instead of grey, and a variation with no image shows its initials and name in the image tile instead of the first two letters.
* Fixed: the unpaid-order cleanup task re-arms itself on stores that lost it, and deactivating the plugin now removes every scheduled task it created.
* Fixed: an expired admin session in a long-open Settings tab now says so instead of "Section not found".
* Fixed: the cleanup note reads "1 hour", not "1 hours".

= 0.2.34 =
* Fixed: Check and Bank Transfer orders are now placed On Hold; previously they stayed Pending Payment and were cancelled automatically as unpaid after a day. Orders still waiting are moved to On Hold by this update, and any that were already cancelled are listed in System Logs.
* Fixed: Cash on Delivery, Check and Bank Transfer no longer send a separate On Hold status e-mail alongside the order confirmation.
* Settings: new Order Automation card controls the unpaid-order cleanup and payment reconciliation, including how long to wait before an unpaid order is cancelled. These settings were previously reachable only in the database.
* Fixed: with two payment methods on the same card gateway, checkout could show no card form and Stripe webhooks could be checked against the wrong signing secret. Checkout now lists only fully configured methods, and webhooks are verified against every active method's secret.
* PayPal and Venmo: the "send shipping address" preference is honoured, and orders with nothing to ship no longer ask PayPal for a shipping address.
* Product Code replaces "SKU" on the customer invoice, the My Account order detail, the admin new-order e-mail and the low-stock notification template.
* Fixed: the product page price now includes the cost of the Options you choose, so the price shown matches the price charged.
* Fixed: a Select, Radio or Checkbox option can no longer be saved without a value; an option left empty no longer shows a bare label or stops the product from being added to the cart.
* Fixed: saving a product without its Product Code no longer replaces the code when Product Code auto-generation is on.
* Fixed: a variation group shown as a single product no longer disappears from the shop when one of its members is deleted or disabled.
* Fixed: activating the plugin from WP-CLI, a WordPress Playground blueprint or a host's one-click installer now creates tables, defaults and scheduled tasks exactly as activating from the Plugins screen does.
* A payment gateway that cannot change an order's status now writes a warning to System Logs.
* Subscriptions: a subscription that could not store a renewal token is flagged in the admin instead of failing silently at its first renewal.
* Demo stores: the demo import no longer copies a one-per-order quantity limit onto products.
* Developers: the product page's variation-group selector, attribute indicators, Options and quantity blocks are shared template partials; new filter titancart_cart_add_refusal, new action titancart_demo_installed, new helper titancart_effective_shelf_price().

= 0.2.33 =
* Fixed: a card payment confirmed after the checkout tab had gone (3-D Secure, a dropped connection) left the order at Processing with stock untaken, the cart still full, gift cards unissued and the coupon unused. The Stripe webhook now completes the order itself, and an hourly reconciliation completes any order the gateway confirms as paid, even on a store with no webhook configured.
* Fixed: a PayPal order took stock, used the coupon and issued gift cards the moment the buyer was sent to PayPal, before anything was paid. The order now completes only after the payment is captured.
* Fixed: Venmo orders never sent the order confirmation email, and PayPal orders sent it before the buyer had approved the payment.
* Fixed: searching Customers in the admin returned nothing for any term.
* Payment Gateways: an enabled gateway that is missing a required credential now shows a "Needs setup" badge in the list.
* Admin: the affiliate Conversions tab has its own Export CSV button, and the affiliate tier field is labelled "Min earned $" to match what it compares on.

= 0.2.32 =
* Fixed: on orders shipped to a different address, the shipping address carried the billing last name instead of the recipient's own.
* Fixed: a PayPal capture attempted before the buyer had approved the payment marked the order as failed, so the buyer's real approval a moment later could not complete it. The order now simply waits.
* Checkout: when the cart contains a subscription, payment methods that cannot be charged automatically on renewal (cash on delivery, check, Venmo) are explained rather than silently hidden.
* Gift cards: the Settings page and the storefront now agree on the default minimum and maximum amounts, and the limits are enforced on the server.

= 0.2.31 =
* Admin: image previews (product Images tab, product list, order items, group members, compact grids) now show the whole image at its own proportions instead of a cropped square; the Thumbnails shape only affects the storefront.
* Admin: the attribute → image picker shows a thumbnail strip of the product's photos instead of "Image 1 / Image 2".
* Checkout: tips and donations can be a percentage of the order total (needs the Tip / Donation extension 1.1.0).

= 0.2.27 =
* Theme Options: new "image set" control lets a theme take a separate photo and crop anchor for desktop, tablet and phone on one setting (used by TitanCart Prism 0.2.7 for the homepage hero). A photo already saved on a plain image setting keeps working as the desktop photo.

= 0.2.26 =
* Fixed: after upgrading to 0.2.25, every admin and storefront request could take a couple of seconds longer. The 0.2.25 upgrade step that creates the FAQ page ran before WordPress was ready, failed quietly, and left the upgrade unfinished, so its table check re-ran on every request. The step now waits for WordPress, finishes even if page creation is skipped, and runs once.
* Attributes: the Choices tab no longer shows a stray "0" column beside Hex Color on attributes without site-wide prices.

= 0.2.25 =
* New: FAQ page. Storefront → FAQ in the admin lets you add as many questions and answers as you need, group them by category and order them; put the [titancart_faq] shortcode on any page for an accordion (one answer open at a time, keyboard and screen-reader friendly) with FAQ structured data for search engines. Works with any theme. An "FAQ" page carrying the shortcode is created for you (or adopted if one exists).
* Fixed: TitanCart Lite no longer creates a "Gift Cards" page — gift cards are a Pro feature, so the page only showed the raw shortcode. The empty auto-created page is removed on upgrade (a page you have edited is kept).
* Attributes: a shared-variation attribute can now carry site-wide price changes. Turn on "Site-wide price changes" on the attribute, enter the amount per choice on its Choices tab (e.g. Large +5.00), and every product using it charges that — a product can still override any choice on its own Attributes tab, including 0 for "no change on this one".
* Product page: a shared-variation attribute shown as a dropdown no longer repeats the chosen value beside the attribute name (the dropdown already shows it).

= 0.2.24 =
* Fixed: a shared-variation attribute set to display type "Dropdown" now renders as a dropdown on the product page (it always showed pills). The dropdown shows any per-choice price change, updates the price as you pick, and the choice is carried into the cart like the pill and swatch styles.
* Product page: the Add to Cart button no longer gets squeezed when the browser window narrows. It keeps its full size; Wishlist and Compare shrink to icon buttons when the row runs short of room, and become full-width labelled buttons again on phones.
* Product page: switching a separate-product variation no longer leaves the previous size as a blank white pill while the next page loads (its text was fading out mid-frame).
* Attributes: choices can now be reordered with up/down arrows on the Choices tab (Manual order mode); the new order applies everywhere the choices appear — product pages, filters, the product editor.

= 0.2.23 =
* Variations (shared product — one product, choose Size/Colour on its page): each ticked choice on the product's Attributes tab can now carry a price change (e.g. Large +5.00, Small -2.00). The product page shows the amount on the choice and updates the price as the customer picks; the cart, checkout and order use the same figure and show it beside the choice ("Size: Large (+$5.00)").
* Variations (separate products): "Add Variations" can copy this product's description, short description and image gallery onto every new variation — two ticks in the dialog, on by default — so a family of sizes no longer needs the same photos and copy added by hand.
* Fixed: deleting an attribute (or a choice) that a variation group was built on no longer leaves the group pointing at nothing ("Attr #2 / Variant #6" on the Product Group tab). The group drops that axis, members whose choice is gone leave the group, and a group with no axis left is dissolved — the products themselves are untouched. Existing stores are cleaned up once on upgrade.
* Also carries every 0.2.22 fix below for stores whose 0.2.22 package was built before they landed (price-change fix, quantity limits on the product page, trimmed-quantity messages, quick-view quantity, cart spinner snap-back).

= 0.2.22 =
* Fixed: changing a product's price no longer leaves the storefront showing the old price. Products created before this release carried a hidden duplicate of their original price as a quantity-1 "bulk" tier; the editor re-saved it unchanged and the store kept charging it. The duplicate rows are removed on upgrade and are no longer created.
* Fixed: the product page's quantity control now stops at what the cart will accept (the units in stock when inventory is tracked without backorders, or the maximum per order) and shows "Only N available" when the stock is the limit. When the cart still has to trim a quantity, the message says so ("Only 1 available — 1 added to your cart") instead of a plain "Product added".
* Fixed: the quick-view popup's quantity box is now honoured by Add to Cart (it always added 1).
* Fixed: the cart page's quantity spinner snaps back to the accepted quantity when the store trims it.
* Variations: when creating variations you can now enter a price per attribute choice — either an amount added to the product's price (e.g. Large +5.00) or the variation's full price — and the preview shows the resulting price of every combination.
* Variations: the Product Group tab's price, quantity and product-code cells are now edited in place; they save when you leave the field.

= 0.2.21 =
* Storefront: changing a quantity on the cart page and saving order notes now work on hosts and sandboxes that strip the body of PUT/PATCH requests (including WordPress Playground). The cart script sends these as POST with a method-override header, exactly as the admin app has since 0.2.19. No change on normal hosts.

= 0.2.20 =
* Admin: if a store is set to the TitanCart Prism theme but Prism is not installed, a notice explains that Prism is a separate free download and links to it.
* Updates: Dashboard > Updates > "Check again" now re-asks the marketplace for extension updates instead of answering from a cached result.

= 0.2.19 =
* Admin: saving any settings page now works on hosts and sandboxes that strip the body of PUT requests (including WordPress Playground). The admin app sends its saves as POST with a method-override header, which WordPress's REST server maps back to the intended method before routing. No change on normal hosts.
* Demo content: installing a demo now records the storefront preset switch in System Logs like a manual switch does, and cleans up its "category scope" toggle when the demo is removed or switched.
* Theme Options: the active theme can now add controls to the "Active Theme" panel (the free Prism theme uses this for its update-channel license key); a `titancart_settings_saved` action fires after every settings save so the theme can react.

= 0.2.18 =
* Theme Options: the "Active preset" default now comes from the active theme instead of being hard-coded, so a fresh Prism install starts on a finished preset (Apparel) rather than the unfinished Indigo design. Requires Prism 0.2.1.

= 0.2.17 =
* Demo content for the Prism theme. With Prism installed, each preset panel in Theme Options now has a Demo content card: one click installs that preset's products, categories, attributes and banner images, then generates sample customers, orders and reviews (dated over the last 30 days) so the dashboard and reports have something to show. Sample data can be cleared on its own; the whole demo can be removed. Demos can be switched freely while the store is untouched; the first real product, category or order locks switching so your work is never overwritten. Images are fetched in small batches so the progress bar keeps moving on slow hosts. Requires the free Prism theme; packages are downloaded from market.titancart.io only when you click (see External services).
* New table `tc_demo_import_log` records everything a demo installed so reinstalls repair in place and removals are exact.
* Fixed: two admin notices used the wrong text domain.

= 0.2.16 =
* Admin: fixed an intermittent "Page Error" (insertBefore NotFoundError) in the Payment Gateways editor and other admin screens. Root cause: WordPress's emoji replacement script rewrites emoji characters inside the admin app's text into images behind React's back. The emoji script is no longer loaded on TitanCart admin screens (the same approach WordPress core uses for the block editor). Front-end and other admin pages are unaffected.
* Invoice and packing-slip print documents now load their styles as static stylesheets through the core styles API (wp_register_style / wp_add_inline_style / wp_print_styles) instead of embedded style blocks.
* Every intentionally public REST route now declares the literal __return_true permission callback with an inline justification comment at the registration site (anonymous storefront reads, guest cart/checkout session operations, token-as-credential links, moderated guest write-ins, signature-verified gateway webhooks/returns).
* Import: the CSV column help text for images no longer uses URL-shaped example strings.
* Fresh installs: activation now stamps the schema/migration state directly instead of replaying 63 historical migrations on first load. Fixes noisy database errors, a page-creation error before WordPress's rewrite system is ready, and a translations-loaded-too-early notice on brand-new installs (found testing on WordPress Playground). Existing sites are unaffected — migrations remain the upgrade path.
* Fresh installs: default fulfillment/gift-card statuses, reward-point earning rules, and return reasons are now seeded at activation; a stale email-template seeder that silently failed on every fresh install was removed (templates seed on first access, as designed).
* The reviewer/architecture notes document now ships in the package at docs/WPORG-REVIEWER-NOTES.md.
* WooCommerce import: variable products now import their variation values from each variation's own attribute data, so stores whose global attribute terms are missing or incomplete (some CSV-imported catalogs) no longer produce unlinked variations with an empty option selector. Attribute names fall back to a readable label ("Color") instead of the raw taxonomy slug, re-running the import repairs previously broken imports in place, and imported variable products now display as a single product card on the storefront by default (each variation keeps its own product code, price and stock). The single card is titled with the original product's name ("Hoodie") rather than a variation's name ("Hoodie — Blue / Yes"); re-running the import fills this in for groups created by an earlier version, without overwriting a name you have set yourself.
* Attribute choices and assigned attribute values now list correctly on SQLite-backed sites (WordPress Playground, WP-CLI/Plugin Check SQLite environments): the shared ordering clause used MySQL-only syntax (IF(), a MySQL collation name) that SQLite rejects, which emptied choice lists across the product editor, storefront filters and product-page selectors on those environments. The clause now uses standard SQL.

= 0.2.15 =
* Attributes: each attribute now has a "Sort Choices" setting — Manual order (default, unchanged for existing stores) or Alphabetical A–Z. The chosen order applies everywhere choices are listed: product editor, variation generator, storefront filters, product-page selectors and product-card swatches. Alphabetical sorting is collation-aware and case-insensitive, and never rewrites your manual order, so switching back restores it.
* Attributes: one-click "Sort A–Z now" on the Choices tab rewrites the manual order alphabetically.
* Attributes: duplicate choice names are flagged in the editor.
* Attributes: deleting a duplicate choice now moves its product assignments, variation combinations and group combinations to the copy you keep (and carries its swatch colour over if the survivor has none). Deleting a choice with no same-name sibling cleans up its orphaned assignments instead of leaving dangling references.
* Attributes: swatch hex colors are accepted with or without the leading "#" and stored in a canonical form.
* Admin: payment-gateway editor resilience improvement (self-healing render boundary).

= 0.2.14 =
* Review-feedback release (round 2). Every global function, hook, option, transient, constant, AJAX action, cron hook, nonce, script handle and localized JavaScript object now carries the `titancart_` / `TITANCART_` prefix (database table names keep their `wp_tc_` prefix — no data migration). Inline scripts and styles are emitted through `wp_add_inline_script()` / `wp_add_inline_style()` with no output buffering. All public REST routes use a named permission callback and the per-order downloads route verifies ownership in its permission callback. Tree-wide input sanitization and output escaping pass. Migration DDL and IN-list queries converted to prepared placeholder patterns. Site Backup (dump/restore) is no longer part of TitanCart Lite. CSV import resolves local images from the WordPress uploads directory. External services section expanded (Google Maps address autocomplete, YouTube/Vimeo video embeds).

= 0.2.13 =
* Review-feedback release: all inline scripts and styles converted to the WordPress enqueue API (payment SDKs are now conditional wp_enqueue_script calls from their provider origins); tree-wide input-sanitization pass (validated client-IP capture, sanitized user-agent/nonce/token reads); REST permission audit — the per-order downloads route now requires login in its permission_callback and the PayPal capture endpoint is bound to the order's secret key; a dedicated External services readme section; upload path now derives solely from wp_upload_dir(); REST URLs built with rest_url(); admin menu moved below Plugins.

= 0.2.12 =
* Internationalization: translator comments added to every translatable string with placeholders, numbered placeholders throughout, and full gettext-extractor compatibility.

= 0.2.11 =
* Security hardening: output escaping tightened across storefront templates and admin notices; JSON-LD structured data is now breakout-proof encoded.
* Code quality: database query annotations completed for coding-standards compliance.

= 0.2.10 =
* Security and standards hardening pass: safer file operations, safe redirects, timezone-correct date handling, locally bundled icon fonts (no CDN), and a gated logging seam.

= 0.2.9 =
* Initial WordPress.org release.

== Upgrade Notice ==

= 0.2.42 =
View toggle on search results, scoped search suggestions, two small fixes. No table changes.

= 0.2.41 =
Lighter styling for the product page's Attributes tab. No table changes.

= 0.2.40 =
Attribute groups: organise attributes under headings on the product page and in product comparison. Optional; nothing changes until you create a group. No table changes.

= 0.2.39 =
Attributes: "List Display" becomes a "Show on product cards" switch and "Size Pills" is renamed "Text labels". Existing attributes and filters keep working as saved. No table changes.

= 0.2.38 =
Product search now finds products by typed attribute values (UPC, part numbers), and long storefront checkbox filters get a search box and a "Show all" link. No table changes.

= 0.2.37 =
Fixes category images: the editor now shows the saved image, and re-saving a category no longer removes it.

= 0.2.36 =
Adds Settings > General > Page Header (hero or compact storefront headers, per-page and per-category banner images) and a "Convert new uploads to WebP" option. Nothing changes on your storefront until you choose a style. No table changes.

= 0.2.35 =
Recommended for every store: the compare table now follows "Show in product comparison" (attributes already in your store stay shown), a disabled attribute leaves the sidebar, and the price slider's Round To works. One data update, no table changes.

= 0.2.34 =
Recommended for every store accepting Check, Bank Transfer or Cash on Delivery: those orders now go On Hold instead of being auto-cancelled as unpaid. Orders still waiting are moved On Hold by this update, once. Adds the Order Automation settings card.

= 0.2.33 =
Recommended for every store taking card or PayPal payments: orders confirmed by the gateway now complete even if the shopper's browser is gone, and PayPal orders no longer take stock before the buyer pays. Adds an hourly reconciliation task; no data changes.

= 0.2.27 =
Adds the per-device image control that TitanCart Prism 0.2.7 needs for its hero. No data changes.

= 0.2.26 =
Recommended for every store on 0.2.25: fixes a slow-request regression caused by an unfinished upgrade step. No data changes.

= 0.2.25 =
Adds the FAQ page manager and site-wide attribute prices (two small schema additions, applied on upgrade), removes Lite's stray Gift Cards page, and fixes the dropdown-attribute label on the product page.

= 0.2.24 =
Safe upgrade, no data changes. Shared-variation attributes set to "Dropdown" now display as a dropdown on the product page.

= 0.2.23 =
Recommended. Per-size pricing for shared variations, copy-to-all when creating separate variations, and every 0.2.22 storefront fix.

= 0.2.22 =
Recommended for every store. Removes hidden quantity-1 price rows that could keep the storefront on a product's old price after a price change; adds attribute pricing and in-place editing for variations.

= 0.2.21 =
Safe upgrade, no data changes. Fixes cart quantity changes and order notes on hosts that strip PUT/PATCH request bodies.

= 0.2.20 =
Safe upgrade, no data changes. Pro sites: this release no longer carries a bundled copy of the Prism theme — your installed Prism in wp-content/themes keeps running and updates itself.

= 0.2.19 =
Settings saves now survive hosts that drop PUT bodies (WordPress Playground included). Pair with Prism 0.2.2 for one-click theme updates. Safe upgrade — no data changes.

= 0.2.18 =
Fresh Prism installs now start on the Apparel preset. Pair with Prism 0.2.1. Safe upgrade — no data changes.

= 0.2.17 =
Adds one-click demo content for the free Prism theme (Theme Options → Demo content). Safe upgrade — adds one table, changes no existing data.

= 0.2.16 =
Fixes the intermittent admin "Page Error" crash. Safe upgrade — no data changes.

= 0.2.15 =
Attribute choice sorting (Manual / A–Z), duplicate-choice warnings and "#"-optional hex colors. Safe upgrade — default behaviour unchanged.

= 0.2.14 =
Prefix and standards release from plugin review feedback. Site Backup is removed from Lite. Recommended for all users.

= 0.2.13 =
Standards and security hardening from plugin review feedback. Recommended for all users.

= 0.2.12 =
Internationalization polish release. Recommended for all users.

= 0.2.11 =
Security hardening release. Recommended for all users.
