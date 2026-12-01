# Colibrix Gateway for PrestaShop

Payment module that connects a PrestaShop checkout to the Colibrix hosted card
and alternative-payment-method flows.

## Compatibility

- PrestaShop 1.7.6.0 through 9.x
- PHP 7.1 or later, subject to the selected PrestaShop version's own PHP range
- PHP cURL, JSON, OpenSSL, and SimpleXML extensions

The customer-facing name is **Colibrix Gateway**. To provide an in-place
upgrade for existing stores, its PrestaShop technical name remains
**`presta_plugin`**. The installable archive therefore contains one top-level
`presta_plugin/` directory with `presta_plugin.php` inside it.

## Included flows

- Card and APM checkout options
- Redirect to the external Colibrix payment page
- Pending PrestaShop order creation before redirect
- Signed, single-use checkout requests and signed return URLs
- `X-Signature` webhook validation
- Payment-state updates from asynchronous notifications
- Sanitized local storage of tracking IDs, payment UIDs, and API metadata
- Card refunds from PrestaShop Back Office credit slips
- Full-refund order-state synchronization

## Install a release

1. Download `colibrix-gateway-prestashop-<version>.zip` from the matching
   [GitHub release](https://github.com/colibrix-tech/prestashop-colibrix-gateway/releases).
2. In Back Office, open **Modules → Module Manager → Upload a module**.
3. Upload the ZIP. Existing `presta_plugin` 1.1.1 installations are updated in
   place; new stores then install **Colibrix Gateway Payment**.
4. Configure the API Base URL, test mode and debug logging. In the **Card** and
   **APM** sections, configure the checkout labels and the Project ID, API Key
   and Signature Key of each payment method. A payment method is shown at
   checkout only when its three values are set.
5. Confirm the module is enabled for the shop currencies you accept.

The webhook controller is available at:

```text
/module/presta_plugin/notify
```

## Build from source

Composer owns the module's PSR-4 autoloader and must be run before packaging:

```bash
composer validate --strict
composer install --no-dev --optimize-autoloader
./bin/build-package.sh
./tests/test-package.sh
```

The resulting installable artifact is
`build/colibrix-gateway-prestashop.zip`. The builder uses an explicit runtime
allow-list and excludes `.github/`, `bin/`, `docker/`, `tests/`, and other
development-only paths.

GitHub Actions runs the module contract across PHP 7.1, 7.2, 8.1, and 8.5,
builds the same ZIP, validates its contents, and uploads it as a workflow
artifact on every push and pull request.

## Publish a release

1. Bump the version everywhere it is pinned: `VERSION` in `presta_plugin.php`,
   `config.xml`, the checks in `tests/run.php` and `tests/test-package.sh`, and
   add the matching `upgrade/install-<version>.php` script.
2. Merge to `main`, then push a tag named `v<version>`:

   ```bash
   git tag v1.3.0 && git push origin v1.3.0
   ```

The tag push runs the same validation and packaging, then the `release` job
creates the GitHub release with generated notes (or reuses one already created
for that tag in the GitHub UI) and attaches
`colibrix-gateway-prestashop-<version>.zip`. The job fails if the tag does not
match the version inside the packaged `config.xml`.

To attach a ZIP to an existing release, run the workflow manually from the
Actions tab with `release_tag` set to that tag (for example `v1.2.0`).

## Runtime structure

```text
presta_plugin.php                Legacy-compatible global PrestaShop facade
config.xml                       Module Manager metadata
logo.png                         Module Manager icon
composer.json                    Package metadata and PSR-4 mapping
controllers/front/              Legacy-compatible front controllers
upgrade/                         In-place PrestaShop upgrade hooks
src/Api/                        Signed Colibrix API transport
src/Payment/                    Payload and order/refund orchestration
src/Persistence/                Payment-record storage
src/Security/                   Checkout and return token handling
views/img/                       Checkout and brand assets
views/templates/                Front-office and hook templates
vendor/                         Generated production Composer autoloader
```

Module-owned services use the
`PrestaShop\Module\ColibrixGateway\` namespace. The main module class and legacy
front-controller classes remain global because that is how PrestaShop discovers
them.

## Upgrade compatibility

Version 1.2.0 retains the released `presta_plugin` technical identity:
configuration keys, callback routes, module class, controller prefixes, and
`colibrix_gateway_*` tables remain unchanged. This lets a store running v1.1.1
upgrade through the normal Back Office module flow without moving settings or
payment records.

The release uses Colibrix Gateway in customer-visible names, Composer package
metadata, CI artifact labels, and the ZIP filename. Those product names do not
change the technical identifiers PrestaShop uses to discover an update.

Version 1.3.0: APM has its own Project ID, API Key and Signature Key. They
are empty after the update, and APM is not shown at checkout until you enter
them. The Card method keeps the values that were saved before the update. A
callback for an APM order created before the update fails when the APM
credentials are empty.

## Operational notes

- `tracking_id` uses the stable `ps-cart-{cart_id}` format.
- Payment and token tables retain the descriptive
  `colibrix_gateway_*` names.
- API request and response logs exclude secrets and full customer payloads.
- Refund synchronization is currently supported only for card payments.
- A gateway refund failure is logged but cannot roll back a credit slip that
  PrestaShop has already created.
