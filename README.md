# Colibrix Gateway PrestaShop Module

PrestaShop payment module based on the WooCommerce Colibrix Gateway reference in this repository.
The module is structured around small services instead of a single large module class.

## Included flows

- Card payment option
- APM payment option
- Redirect to external Colibrix payment page
- Webhook signature validation with `X-Signature`
- Pending order creation before redirect
- Payment start via signed single-use `POST` request from checkout
- Order state update on webhook:
  - `success` / `settlement in progress` -> `PS_OS_PAYMENT`
  - `failed` -> `PS_OS_ERROR`
  - `pending` / `new` -> custom "Awaiting Colibrix payment" state
- Return controller with signed token
- Module configuration page in Back Office
- Internal storage of `tracking_id`, gateway `uid`, and sanitized request/response metadata
- Back Office refund for card payments via `actionProductCancel`
- Automatic switch to `PS_OS_REFUND` for full refunds via `actionOrderSlipAdd`

## Folder structure

- `presta_plugin.php` - thin module facade, configuration page, and dependency wiring
- `classes/ColibrixGatewayApiClient.php` - outbound API requests and signature generation
- `classes/ColibrixGatewayOrderManager.php` - order state transitions, webhook processing, and refund orchestration
- `classes/ColibrixGatewayPayloadFactory.php` - request/response normalization and storage sanitization
- `classes/ColibrixGatewayRepository.php` - storage layer for payment records
- `classes/ColibrixGatewayTokenManager.php` - signed checkout and return token lifecycle
- `controllers/front/validation.php` - starts payment and creates pending PrestaShop order
- `controllers/front/return.php` - validates signed return and redirects to order confirmation
- `controllers/front/notify.php` - processes gateway webhook

## Configuration

Set the following fields in module settings:

- Card title / description
- APM title / description
- API Base URL
- Project ID
- API Key
- Signature Key
- Test mode
- Debug logging

## Run with Docker

The repository root contains `docker-compose.yml` for a local PrestaShop instance.
It uses a pinned PrestaShop 9 image with PHP 8.4 to avoid breakage from floating Docker tags and unsupported PHP versions on older PrestaShop releases.

If you run Docker on Apple Silicon or another ARM machine, the compose file forces `linux/amd64` because the selected PrestaShop/MySQL images may not publish ARM manifests.

1. Start containers from the repository root:
   - `docker compose up -d`
2. Wait until PrestaShop finishes auto-installation.
3. Open storefront:
   - `http://localhost:8080`
4. Open Back Office:
   - `http://localhost:8080/admin-dev`
5. Sign in with:
   - email: `demo@prestashop.local`
   - password: `Admin12345`

The module folder is bind-mounted automatically:

- local path: `./presta_plugin`
- container path: `/var/www/html/modules/presta_plugin`

This means you do not need to upload a ZIP archive for local development.

## Install the module

1. Open `Modules -> Module Manager` in PrestaShop Back Office.
2. Search for `Colibrix Gateway Payment` or `presta_plugin`.
3. Click `Install`.
4. Open module settings and fill:
   - `API Base URL`
   - `Project ID`
   - `API Key`
   - `Signature Key`
   - optional checkout titles/descriptions
   - `Test mode` if needed
5. Save settings.
6. Ensure the module is enabled for the currencies you want to use.

## Upgrade notes

- Version `1.1.1` includes an upgrade script in `upgrade/install-1.1.1.php`.
- Existing installations can be updated from Back Office without relying on `Reset`.
- The upgrade step re-registers the required hooks and creates the storage required for single-use checkout tokens.

## Webhook and return URLs

After installation, PrestaShop serves the module controllers under the shop domain.

- Webhook URL: `http://localhost:8080/module/presta_plugin/notify`
- Return URL is generated automatically by the module during payment creation.

For external gateway testing from outside your machine, expose the local PrestaShop URL with a tunnel and set `PS_DOMAIN` in `docker-compose.yml` to that public host before recreating the stack.

## Notes

- The module uses `ps-cart-{cart_id}` as `tracking_id` because the PrestaShop order is created after payment initialization.
- Webhook requests are authenticated with `X-Signature` before any state transition is applied.
- Signed storefront error messages are short-lived and cannot be spoofed with arbitrary query parameters.
- Refund support is implemented only for card payments and uses the `/card/refund` API endpoint.
- PrestaShop triggers `actionProductCancel` after its own Back Office refund action, so a gateway refund failure is logged but does not roll back the local PrestaShop refund automatically.
- Full-refund order state changes are finalized from `actionOrderSlipAdd`, after PrestaShop creates the credit slip.
- Refund amount is calculated proportionally from the refunded product line total; shipping-only refunds and arbitrary manual amount adjustments are not synchronized separately.
