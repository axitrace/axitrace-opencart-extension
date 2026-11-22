# Changelog

All notable changes to the AxiTrace OpenCart extension. Versions follow semantic versioning; the
OpenCart 3 and OpenCart 4 packages always carry the same version.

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
