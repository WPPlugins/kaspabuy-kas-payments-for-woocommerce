=== KaspaBuy – KAS Payments for WooCommerce ===
Contributors: kaspabuy
Tags: kaspa, woocommerce, payments, payment gateway, cryptocurrency
Requires at least: 6.0
Tested up to: 7.2
Requires PHP: 7.4
Stable tag: 2.3.7
License: GPL-3.0-or-later
License URI: https://www.gnu.org/licenses/gpl-3.0.html

Accept Kaspa (KAS) in WooCommerce with a separate receiving address for each order and automatic payment checks on the order page.

== Description ==

KaspaBuy adds KaspaPay to the classic WooCommerce checkout and the Checkout block. When a customer places an order, your store quotes a KAS amount and derives a receiving address from your wallet's account-level extended public key (kpub).

The payment window shows the address, the amount due and the amount received. The browser can also draw a QR code using the script included with WooCommerce. While the window is open, the store checks the public blockchain for accepted transfers. If the total reaches the amount due, the gateway reports payment to WooCommerce. Funds go to the wallet that controls the receiving address.

* Reuse the same address and quote when a customer retries an unpaid order.
* Accept multiple transfers toward one order.
* Set the polling interval from 10 to 300 seconds. The default is 15 seconds.
* Use WooCommerce High-Performance Order Storage (HPOS).
* Optionally log API errors in WooCommerce under Status > Logs.

KaspaBuy develops this independent integration. Kaspa and WooCommerce are separate projects.

= Requirements =

* WooCommerce 7.4 or later, PHP 7.4 or later with BCMath, and a compatible Kaspa mainnet wallet.
* Your own Kaspa mainnet REST server with HTTPS. Review External services before enabling payments.
* The account-level kpub for the receiving wallet. Never enter a private key, recovery phrase or kprv.
* A USD conversion rate if the store currency is not USD.

== External services ==

KaspaPay needs a Kaspa mainnet REST server to quote KAS and verify payments. No server is configured on a fresh install. Installing the plugin or saving its settings does not send payment data. The plugin has no built-in public endpoint or backup provider. The plugin does not automatically connect to api.kaspa.org, including on upgrades and retries.

= When and what the store sends =

* For a new quote at checkout, the store requests the KAS/USD price at `/info/price`. The store caches a successful response for one minute per server. The request contains no address or order details.
* While the customer has the payment window open, the store checks the order's public receiving address at `/addresses/{address}/full-transactions-page`. It includes a time filter based on the order, a result limit, requested fields and an acceptance filter. If history is unavailable, it requests unspent outputs at `/addresses/{address}/utxos`. A failed request may be retried once on the same server.
* The server sees the store's IP address and request headers, including the gateway version. The receiving address reveals public blockchain activity. The store does not send its kpub, order number, order key, customer name, email or billing details. The customer's browser asks the store for updates.
* Disabling new checkouts does not stop verification of existing unpaid orders while a server remains configured. Clear both the URL and any site overrides to pause those checks. Changing servers directs subsequent checks for existing orders to the newly configured server.

= Which server receives these requests? =

The requests above go only to the Kaspa REST instance you configure and operate. The plugin does not require a third-party account or an API key. Enter its HTTPS base URL using a public hostname, without credentials or query parameters. The server must support the routes above. See the [server setup instructions](https://github.com/kaspa-ng/kaspa-rest-server#build-and-run). Your own policies and hosting arrangements apply. Review how your server obtains prices and handles logs. If you delegate operation to someone else, verify their terms and privacy policy and disclose that arrangement to your customers before use. Site code can still configure this URL with `kaspa_gateway_api_base` or `kaspabuy_gateway_api_base`. Check any existing overrides before enabling the gateway.

= QR codes =

The customer's browser generates the QR code locally from the address and amount. There is no request to a QR service. If the local encoder or canvas is unavailable, the customer can still copy the address and read the amount.

== Local data ==

The store saves the kpub in gateway settings and records the kpub, address, derivation index, order ID and time in a site-specific address table. WooCommerce stores payment details and transaction identifiers with the order. The address history is retained after deactivation to prevent address reuse. Treat it as sensitive store data and include it in backups.

== Installation ==

1. Install and activate WooCommerce. Confirm PHP BCMath is available.
2. Install and activate KaspaBuy – KAS Payments for WooCommerce.
3. Open WooCommerce > Settings > Payments and select KaspaPay.
4. Enter the HTTPS base URL of your Kaspa REST server. Use a public DNS name on port 443, with an optional path prefix. Verify that the server is synced with Kaspa mainnet and supports price, transaction history and unspent output queries.
5. Enter the account-level mainnet kpub for the account at m/44'/111111'/account'. The plugin uses receiving branch 0.
6. Choose an unused starting index. Never lower the index after assigning addresses. Avoid sharing a receiving sequence across stores.
7. For a non-USD store, enter the USD value of one unit of the store currency. Review this rate regularly.
8. Enable the gateway and save. On a staging store, confirm that the first address shown at checkout matches the corresponding address in your wallet before accepting live orders.

== Frequently Asked Questions ==

= Why is KaspaPay missing at checkout? =

Check that the Kaspa REST server URL is set, WooCommerce and the gateway are active, BCMath is enabled, the kpub is valid and a positive conversion rate is set for a non-USD store.

= What happens when the customer closes the payment window? =

Automatic checks pause. Reopen the payment details on the order page to resume. After 120 checks, refresh the order page to start another session.

= What happens if a price cannot be retrieved? =

The gateway can use a merchant-configured fallback KAS/USD price. Leave that field blank to stop checkout when a price is unavailable.

= Can the plugin issue a refund from my wallet? =

No. It has only public key material. Refund transfers must be handled separately in your wallet.

== Changelog ==

= 2.3.7 =
* Check for reused payments using the WooCommerce transaction ID in both order storage modes.
* Update class filenames and document address allocation and database locking.

= 2.3.6 =
* Use the native Kaspa REST API on a server configured by the merchant. Remove the automatic connection to the public server.
* Generate QR codes locally and retire the external QR image URL filters.
* Keep stored receiving addresses and amounts when verification is paused.

= 2.3.5 =
* Center the payment window in the viewport and show the required and received amounts.
* Register payment checks for WooCommerce and WordPress AJAX requests.
* Use the WordPress HTTP API for the initial request and retry in this directory build.

= 2.3.4 =
* Adjust the payment window position and live amount display.

= 2.3.0 =
* Expand the kpub field and track the address index for each order.

== Upgrade Notice ==

= 2.3.7 =
Configure a server before taking payments. Without one, KaspaPay is hidden at checkout and unpaid orders cannot be verified. Review outstanding orders before upgrading. Existing addresses and quotes are preserved.
