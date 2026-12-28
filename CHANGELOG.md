# Changelog

All notable changes to the AxiTrace OpenCart extension. Versions follow semantic versioning; the
OpenCart 3 and OpenCart 4 packages always carry the same version.

## 1.2.0 - 2026-12-28

- New: every purchase, from the server and from the success page, also carries the order total paid by
  the buyer (`grossTotal`), the net shipping (`shippingNet`) and whether the product prices and the
  value include tax (`linePriceBasis`, `taxesIncluded`). AxiTrace reads the real order value from them
  for profit reports, whichever conversion value the store reports.
- Fixed: in an order with a coupon or reward points the gross shipping was too low, because the tax the
  discount took off was counted as missing shipping tax. With the conversion value "Order total with
  tax, without shipping" the reported value of such an order was too high by the same amount.

## 1.1.0 - 2026-12-25

- New: searches in the shop are collected completely. The search results page prints a small JSON
  element (`axitrace-search-context`) with the phrase, the number of products OpenCart's own search
  query counted over all pages and the products of the page in display order. The AxiTrace SDK sends
  the search with its result count, and clicks on results with their position. Tag listings,
  categories and an empty search box are not searches and print nothing. A number the shop does not
  give is left out, never sent as 0. The element holds nothing about the visitor, so a page cache
  can serve it to everyone.
- New: the extension registers the events a new version adds on the first storefront request after
  the update. Reinstalling is not needed.
- Fixed: in a shop with a page cache, a shopper who added to the cart right after opening the first
  page could find it empty. The visitor has no session on a cached page, and the extension's status
  request brought a session cookie of its own, which could replace the session that held the cart.
  The status answer now sends no cookie.
- Fixed: the status request could undo a login or a checkout step that ran at the same moment, because
  OpenCart writes back the whole session at the end of every request. The extension now reads the
  session again and changes only its own two entries.

To upgrade (settings are kept), the same steps as 1.0.1 below.

## 1.0.2 - 2026-12-13

- Fixed: add to cart is recorded whichever route the theme uses. The extension compares the session
  cart between requests, so themes that add through their own controller (for example SmartAddons
  `so_theme`, `extension/so_theme/soconfig/cart.add`) report it too. A cart restored at login is not
  reported as an addition.
- Fixed: begin checkout is recorded on checkout pages that a one-page or quick checkout module
  renders instead of OpenCart's `checkout/checkout` controller.
- The storefront script asks for pending events after any same-origin request whose route names a
  cart or a checkout, not only `route=checkout/`.

To upgrade (settings are kept), the same steps as 1.0.1 below. Upgrading from 1.0.0 brings the
1.0.1 fix too.

## 1.0.1 - 2026-12-13

- Fixed: store domain verification works without the secret key. The secret key is optional (profit
  reports only), but the proof URL answered 404 without it, so AxiTrace rejected every browser event
  of such a store.

To upgrade (settings are kept):

- OpenCart 3: upload the new `axitrace.ocmod.zip` in Extensions > Installer over 1.0.0.
- OpenCart 4: the Installer does not accept a package that is already installed. Do not uninstall
  AxiTrace: that deletes its settings and data. Unzip the new package and copy its contents over
  the files in `extension/axitrace/` of your shop (FTP or the hosting file manager).

Then open the AxiTrace settings and click "Verify store domain".

## 1.0.0 - 2026-11-22

Initial release.


- Platform-neutral core: settings model, secret key vault (AES-256-GCM with a key file), endpoint
  resolver with tracking domain checks, schema of the five extension tables, GA4 purchase event id.
- Package build for OpenCart 3 and OpenCart 4 and the marketplace package lint.
- Server-side purchases with deduplication against the browser purchase, retry queue without a
  system cron, refunds, cancellations and Returns, cost price per product and option, consent
  modes and the OpenCart 4 cookie policy, customer group exclusion, multistore, health panel,
  delivery log and store domain verification.
- OpenCart 3 and OpenCart 4 adapters: settings page per store, storefront script, events.
