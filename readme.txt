=== DTECore – Boleta y Factura Electrónica para el SII ===
Contributors: pcreballing
Tags: electronic invoice, sii, chile, boleta electronica, factura electronica
Requires at least: 6.4
Tested up to: 7.2
Requires PHP: 8.1
Stable tag: 0.4.1
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Chilean electronic boleta or factura for each paid order, and credit notes on refunds, through DTECore. Not affiliated with the SII.

== Description ==

Connect your WooCommerce store to DTECore and stop issuing tax documents by hand. The plugin is built for businesses in Chile that must issue electronic tax documents (DTE) to the Servicio de Impuestos Internos (SII). DTECore is a service of PC Reballing SpA, the author of this plugin; the SII is the Chilean tax authority and is not affiliated with this plugin.

* **Receipt or invoice, as the buyer chooses.** The checkout (classic and block-based) adds an "I need an invoice" checkbox. When checked, it asks for the company tax ID (RUT), legal name and line of business, and validates the RUT before payment. Otherwise a receipt (boleta) is issued.
* **One order, one document.** Every order carries a unique identifier, so even if WooCommerce or the payment gateway retries, a sale is never issued twice.
* **No forgotten orders.** If DTECore or the connection fails, the plugin retries on its own (after 1, 5, 15, 60 and 240 minutes). Anything that cannot be issued is marked "Action required" with the reason in plain words, and a dashboard notice reminds you.
* **Automatic credit note** on full or partial refunds, referencing the original receipt or invoice.
* **The PDF on the order**, for you and for your customer (in My Account and on the thank-you page, guest checkouts included). DTECore also emails it to the buyer.
* **Tax-exempt products:** whatever the store charged without VAT (product, shipping or fee) is issued as an exempt line; if the whole order is exempt, an exempt receipt or invoice is issued. The document matches exactly what the store charged.
* Compatible with HPOS (high-performance order storage) and the block checkout.

You need a DTECore account with the WooCommerce connector enabled in your plan.

== External services ==

This plugin connects to an external service: the DTECore API, operated by PC Reballing SpA (Chile). Without that service the plugin cannot issue electronic tax documents to the Chilean SII, which is its only purpose. The default address is https://api.siisolutions.cl and it can be changed in WooCommerce → Settings → DTECore (HTTPS only).

When it connects (only if you configured an API Key; without it nothing is sent):

* When an order reaches a status that issues a document (by default, when it is paid), or when you click "Issue now" or "Retry" on the order: to issue the receipt or invoice.
* When you refund an order: to issue the credit note.
* When you or your customer download the document PDF.
* When you click "Test connection" in the settings, and to check whether a document was already issued after a lost response.

What data is sent:

* Your DTECore account API Key (in the X-Api-Key header).
* Buyer data required for the document: name or legal name, RUT, line of business, address, district, city, email and phone.
* Order details: products (SKU and name), quantities, prices, discounts, fees and shipping, order number, payment method and site identifier.

DTECore uses that data to generate, sign and send the document to the SII and to email it to the buyer.

* Terms of service: https://dtecore.cl/terminos
* Privacy policy: https://dtecore.cl/privacidad
* Security and data handling: https://dtecore.cl/seguridad
* Service website: https://dtecore.cl

== Installation ==

1. Upload and install the plugin (or search for it in Plugins → Add New).
2. In your DTECore portal copy the API Key (General Options → Integration API Key).
3. In WooCommerce → Settings → DTECore paste the API Key and click "Test connection".
4. Place a test order with your company in the SII certification environment and review the document.
5. Enable "Issue documents".

== Frequently Asked Questions ==

= What happens if the payment is confirmed twice? =

Nothing: DTECore rejects the second attempt because the order already has its document, and the plugin keeps the existing folio.

= What if my store does not sell in Chilean pesos? =

Orders in another currency are not issued and are marked "Action required".

= Can I issue an old order? =

Yes: open the order and click "Issue now" in the DTECore panel.

= Is the plugin interface in Spanish? =

Yes. The admin screens, checkout fields and order notes are in Spanish, since the plugin is meant for Chilean businesses.

== Changelog ==

= 0.4.1 =
* Plugin Check clean-up: prefixed global function and variable, sanitization order, shorter short description.

= 0.4.0 =
* New name and slug for the WordPress.org directory: "DTECore – Boleta y Factura Electrónica para el SII" (folder and slug dtecore-boleta-factura-para-sii). If you installed 0.3.0 from dtecore.cl, update from Dashboard → Updates as usual; settings and the API Key are kept.
* "Test connection" tests the values typed on screen without saving or changing the stored URL and API Key.
* The API URL must be HTTPS (the API Key travels in every request).
* Scripts are loaded only on the plugin settings tab and on the checkout page, through the WordPress enqueue API; admin notices appear only on WooCommerce screens (missing-requirement notices only on Dashboard and Plugins).
* Fixes an incorrect-usage notice from WooCommerce (unsupported placeholder attribute on the RUT checkout field).

= 0.3.0 =
* New name for the WordPress.org directory: "DTECore – Boleta y Factura Electrónica SII" (folder and slug dtecore-boleta-y-factura-electronica-sii). Reinstall from the new zip: deactivate and delete the previous version (0.2.0 or lower, in the old folder) and upload the new one. Deleting the old version removes its settings: paste the API Key again in WooCommerce → Settings → DTECore. Folios already issued stay on each order.

= 0.2.0 =
* Updates from WordPress: the version downloaded from dtecore.cl announces new versions, which can be installed (or auto-updated) from Dashboard → Updates.
* readme with the external services section (what data is sent to DTECore, when and where).

= 0.1.0 =
* First version: receipt/invoice, exempt items, credit note on refunds, retries, PDF on the order and in My Account.

== Upgrade Notice ==

= 0.4.0 =
New name and folder (dtecore-boleta-factura-para-sii). Update from Dashboard → Updates; settings are kept. HTTPS is now required for the API URL.

= 0.3.0 =
New name and folder (dtecore-boleta-y-factura-electronica-sii). If you had 0.2.0 or lower, delete it, install the new zip and paste the API Key again.

= 0.2.0 =
Future versions can be installed from Dashboard → Updates.
