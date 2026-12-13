# Changelog

All notable changes to the AxiTrace OpenCart extension. Versions follow semantic versioning; the
OpenCart 3 and OpenCart 4 packages always carry the same version.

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
