# Engineering

How the modern register is put together, and the rules a change must follow so that it keeps working with the existing backend and the traditional register.

## Files

| File | Role |
| --- | --- |
| `app/Config/Constants.php` | `POS_UI_TRADITIONAL`, `POS_UI_MODERN` (touch), `POS_UI_SCANNER`, `POS_UI_OPTIONS` |
| `app/Controllers/Config.php`, `app/Views/configs/general_config.php` | The **POS UI** setting (`pos_ui`, default `traditional`) |
| `app/Controllers/Sales.php` | `reload()` picks `sales/register` or `sales/register_modern`. `getCatalog()` serves the touch product grid, ordered by pins or by search relevance; `postPinCatalogItem()` pins and unpins. |
| `app/Views/partial/app_shell.php`, `app_rail.php`, `public/css/app_shell.css`, `app_rail.css` | The app shell (rail, fixed top bar, footer) on every page, register included |
| `app/Views/sales/register.php` | The traditional register. Do not change it for modern work. |
| `app/Views/sales/register_modern.php` | Prepares view data, the `pm-config` JSON and the hidden forms; includes the parts below |
| `app/Views/sales/modern/touch.php`, `scanner.php`, `checkout.php`, `dialogs.php`, `rail_icons.php` | The markup |
| `public/css/pos_modern.css` | All styling, scoped to `.pm` and `html.pm-page` |
| `public/js/pos_modern.js` | All behaviour |
| `app/Libraries/CustomerDisplay.php`, `app/Views/sales/customer_display.php`, `public/css/customer_display.css`, `public/js/customer_display.js`, `public/js/customer_display_link.js` | The customer display: `Sales::getCustomerDisplay()` and `getCustomerDisplayState()`, settings in `configs/customer_display_config.php` (`Config::postSaveCustomerDisplay()`), pictures in `public/uploads/customer_display/` |

## Rules for a change

1. **Same endpoints, same fields.** The modern UI posts to the existing actions with the existing field names:
   - `sales/add`, `editItem/{line}`, `deleteItem/{line}`
   - `selectCustomer`, `selectMember` (by mobile number), `removeCustomer`, `changeMode`
   - `applyBillDiscount`, `addPayment`, `deletePayment/{id}`
   - `complete`, `suspend`, `cancel`
   - `setComment` and the other receipt-option setters.

   A new feature extends these or adds a backend action that both registers can use. It never adds a modern-only copy of sale logic.
2. **Traditional stays untouched.** `register.php` and its behaviour must not change. A setting switches between the registers; both must keep passing their tests.
3. **The fragment protocol.** An AJAX request (`X-Requested-With`) carrying `register_fragment=1` gets JSON `{register, error}` back from `reload()`. `pos_modern.js` swaps `#sales-register` with it and remounts. A full page load renders the same markup with the header, footer and assets. New server responses go through `reload()`, so both paths stay identical.
4. **CSRF.** The app's `$.ajax` wrapper adds the token only for `type: 'post'`. Use `type`, never `method`, in every request.
5. **Requests are serialised.** Go through `send()`, which chains requests so they run in order. Anything a callback needs, such as the scan multiplier, must be captured when the request is made, because jQuery 3 runs Deferred callbacks asynchronously.
6. **Stacking.** The `.pm` root is `position: fixed` at z-index 1000. Modals with class `pm-modal` are moved to `body` when the register mounts. Autocomplete menus need z-index 1010. Anchors with `modal-dlg` must carry a real `href` (`dialog_support` reads `href` before `data-href`), never `href="#"`.
7. **Ids the rest of OSPOS relies on stay:**
   - `#item`, `#customer`, `#amount_tendered`
   - `#finish_sale_button`, `#add_payment_button`
   - `#suspend_sale_button`, `#cancel_sale_button`
   - `#show_suspended_sales_button`, `#show_keyboard_help`, `#sales_takings_button`
   - `#comment`.
8. **Focus and scanning rules** (see [behaviour.md](behaviour.md)) apply to any new control on the cart screen:
   - Call `focusSearch()` when an action completes.
   - Use `focusSearch(true)` only for keystroke-driven focus.
   - Never steal focus from a field the cashier is typing in.
9. **Asset versions.** Browsers cache `pos_modern.css`, `pos_modern.js`, `app_shell.css` and `app_rail.css`. Raise the `?v=` number on a file's link (in `register_modern.php` or `partial/app_shell.php`) whenever you change that file, or tills keep the old copy after a release.

## Localisation

- Every visible string is a language key. New register strings take a `pos_` prefix in `Sales`.
- Add each key to all 46 `app/Language/*/` files, in alphabetical order.
- Only `en` and `en-GB` get English text. Other languages get `''` until translated; MY_Language falls back to English.
- Counts use ICU plurals, for example `pos_item_count`, `pos_payment_count`.

## Adding a screen in this style

1. Put it inside the `.pm` root and give it a `pm-screen-*` class. The root's `data-screen` attribute switches screens without a page load; see how `checkout` is done.
2. Build it from the components on this page and from the tokens. A new value needs a reason and a new token here.
3. Lay it out for 1366 × 768 without page scroll. Scroll inner lists only (`min-height: 0` on flex children).
4. Give it one primary action in `pm-accent`, or none if no money moves.
5. Check it at 1920 × 1080, under 1280px wide and under 820px tall, and with a touch pointer.
6. Cover it in `tests/Controllers/SalesControllerTest.php`: markup and ids for each layout, and the fragment render with no asset tags.

## Releasing

Changes go through the OSPOS automation toolkit, one step at a time:

1. `prepare`
2. `build-migration`
3. `backup`
4. `smoke`
5. `validate -DockerTests -Profile full`
6. `plan`
7. `release`
8. `health`, `compare`, `verify`

Test is the target for every iteration. Production instances are released only on an explicit request.
