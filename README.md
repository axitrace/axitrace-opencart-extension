# AxiTrace for OpenCart

Server-side conversion tracking extension for OpenCart 3.0.3.x-3.0.5.x and 4.0.2.x-4.1.x. It installs
the AxiTrace web SDK on your storefront and sends each purchase from your server to AxiTrace, which
forwards it to Meta, Google Ads, GA4, TikTok and the other platforms connected to your workspace, with
a deterministic event id that deduplicates against the browser purchase.

The extension is **free** under the GNU General Public License v3.0 or later. It needs a free AxiTrace
account; AxiTrace bills the service that processes the events on [axitrace.com](https://axitrace.com/pricing).
The extension has no licence check.

Install guide: <https://axitrace.com/docs/integrations/opencart>

---

## Requirements

| Component | Version |
|-----------|---------|
| OpenCart | 3.0.3.x, 3.0.4.x, 3.0.5.x, 4.0.2.x, 4.1.x |
| PHP | 7.4 or newer (OpenCart 3.0.5.x and 4.1.x need PHP 8.1 themselves) |
| PHP extensions | curl, openssl |
| Server | Outbound HTTPS (port 443) to your tracking domain and axitrace.com |

OpenCart 1.5, 2.x, 3.0.0-3.0.2 and 4.0.0-4.0.1 are not supported.

## Installation

There are two packages, one per OpenCart branch. Both are named `axitrace.ocmod.zip`: OpenCart 4
takes the extension code from the file name, so do not rename the file.

| OpenCart | Package |
|----------|---------|
| 3.0.3.x-3.0.5.x | <https://axitrace.com/downloads/opencart-3/axitrace.ocmod.zip> |
| 4.0.2.x-4.1.x | <https://axitrace.com/downloads/opencart-4/axitrace.ocmod.zip> |

OpenCart 3:

1. **Extensions > Installer**: upload `axitrace.ocmod.zip` from the `opencart-3` folder.
2. **Extensions > Extensions**, choose the **Analytics** type, find **AxiTrace**, click **Install**,
   then **Edit**.
3. Turn on **Status**, paste your workspace **Public key** and click **Save**.

OpenCart 4:

1. **Extensions > Installer**: upload `axitrace.ocmod.zip` from the `opencart-4` folder, then click
   the green **Install** button next to it.
2. **Extensions > Extensions**, choose the **Analytics** type, find **AxiTrace**, click **Install**,
   then **Edit**.
3. Turn on **Status**, paste your workspace **Public key** and click **Save**.

With several stores, every store has its own settings (its own key and tracking domain).

## Data the extension sends

Everything goes to your AxiTrace tracking domain (default `stat.axitrace.com`) over HTTPS, and the
store domain verification goes to `axitrace.com`. Nothing is sent to any other host.

- From the browser, through the AxiTrace SDK: page views, product views, add to cart, checkout steps
  and the purchase, with the AxiTrace visitor and session cookies.
- From the browser, on the search results page: the search phrase, the number of products found, and
  clicks on results (product, position, phrase). Searches and result clicks go to AxiTrace reports
  only, never to ad platforms.
- From your server, for each order: order id, totals, currency, products (id, model, name, quantity,
  price), the buyer's e-mail address and phone number (AxiTrace hashes them before they reach any ad
  platform), the attribution cookies and click ids captured when the order was placed, IP address and
  user agent.
- With a secret key only: the product cost price you enter in the extension, and refunds and
  cancellations, for profit reports in AxiTrace. Costs and refunds are never sent to ad platforms.

The extension creates five tables (`axitrace_order`, `axitrace_refund`, `axitrace_failed_event`,
`axitrace_product_cost`, `axitrace_state`) and a key file in `axitrace/` inside OpenCart's storage directory (`DIR_STORAGE`). Uninstalling
removes all of them.

## Development

```bash
composer install
vendor/bin/phpunit
vendor/bin/phpstan analyse             # level 8 on core/ and tests/
bash scripts/lint-package.sh           # marketplace package rules on the source tree
scripts/build-zip.sh /tmp/axi-oc       # writes opencart-3/ and opencart-4/axitrace.ocmod.zip + .sha256
bash scripts/lint-package.sh --zip /tmp/axi-oc/opencart-3/axitrace.ocmod.zip /tmp/axi-oc/opencart-4/axitrace.ocmod.zip
```

`core/` is plain PHP 7.4 without any OpenCart symbol, covered by unit tests on the orders captured
from real OpenCart 3 and 4 stores (`tests/fixtures/oc/`). `platform/` is the OpenCart glue both
branches share (settings, order queries, storefront and admin handlers, the English strings);
`oc3/` and `oc4/` hold only the controllers, templates and language files OpenCart requires. For local end-to-end tests only, a shop whose `config.php` defines
`AXITRACE_DEV_MODE` as `true` honours the environment variables `AXITRACE_DEV_API_BASE_URL`,
`AXITRACE_DEV_SDK_BASE_URL` and `AXITRACE_DEV_ADMIN_BASE_URL`; the settings page then shows a red
developer override banner. Production shops never read them.

## License

[GNU General Public License v3.0 or later](LICENSE)
