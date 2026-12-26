# Components

The building blocks of the modern register. Every class starts with `pm-` and lives inside the `.pm` root, which defines the `--pm-*` variables; the styles are in `public/css/pos_modern.css`, the markup in `app/Views/sales/modern/`, the behaviour in `public/js/pos_modern.js`. Token names refer to [tokens.json](tokens.json).

## Actions

### Button

The register's secondary buttons, in four sizes on white with a 1px `pm-line` border; money actions use **MoneyAction** instead.

| Class | Height | Radius | Use |
| --- | --- | --- | --- |
| `pm-btn` | 48px | `radius-xl` | Toolbar: mode / location / table menus (with ▾), Suspended · N |
| `pm-btn pm-btn-dark` | 48px | `radius-xl` | The one dark toolbar action, + New Item (`pm-navy`, 600) |
| `pm-btn-md` | 44px | `radius-lg` | Sale-panel row: Bill discount, Suspend, Cancel |
| `pm-btn-md pm-btn-danger` | 44px | `radius-lg` | Cancel sale only: `pm-danger` text, `pm-danger-line` border |
| `pm-btn-md pm-reapply` | 44px | `radius-lg` | Full width, under the totals: "Reapply 10% bill discount" after a line change cleared the discount |
| `pm-btn-sm` | 36px | `radius-md` | Inline actions in a box: Change customer |
| `pm-btn-xs` | 32px | `radius-md` | Card-head actions: Remove, + New Customer |
| `pm-icon-btn` | 44 × 44px | `radius-lg` | Icon-only, with an `aria-label`: the ⋯ sale menu |
| `pm-kbd` | — | `radius-sm` | A shortcut hint inside a field, e.g. F1 |

Disabled buttons drop to 50% opacity with a not-allowed cursor; disable rather than hide an action that does not apply yet (Suspend and Cancel with an empty cart). A button that opens a menu is a Bootstrap `dropdown` toggle; its list takes `dropdown-menu pm-menu` (rounded 10px, active item in `pm-navy`). A button that opens an OSPOS dialog adds `modal-dlg` and a `data-href`.

### FunctionKeys

The scanner layout's footer strip: one 44px button per function key, a navy cap (`pm-key-cap`) then the action name.

The strip is the visible legend for the keyboard (see [behaviour.md](behaviour.md#keyboard)) and every button also works by click. Order: F1 Find item, F2 Customer, F3 New Customer, F4 Bill discount, F6 Suspend, F7 Suspended (N), F8 Cancel, F9 Comments, F12 Pay, then Shortcuts. Keys that do not apply are disabled, not removed, so the strip never shifts. The AI chat launcher sits on the rail, so the strip pads 24px on both sides.

### MoneyAction

The single green button on each screen that moves money forward: **Charge** (touch cart), **Pay** (scanner cart) and **Complete** (checkout).

- `pm-charge`: 60px, `radius-2xl`, 18px/700, label "Charge" + the total.
- `pm-pay`: 64px, `radius-2xl`, label left, an F12 cap right (`pm-pay-key`, white at 18%).
- `pm-complete`: 68px, `radius-3xl`, 19px/700, label "Complete · " + the total (or the mode's label for quotes, invoices and work orders).

All three are `pm-accent` with `pm-on-navy` text. One per screen, at the bottom of the right-hand column, full width of that column. Disabled until the action is possible: an empty cart, or (Complete) a sale the backend would refuse. Never use `pm-accent` for any other button.

## Inputs

### CategoryChips

Pill filters above the product grid: **All**, each item category, then **Item kits** when kits exist.

40px pills (`radius-pill`), white with a `pm-line` border; the selected chip is `pm-navy` with white 600 text and `aria-selected="true"`. They wrap onto a second row rather than scroll sideways. A chip combines with the search text, resets paging, and returns focus to the search on desktop. Built by `renderCatalog()` from `sales/catalog`; the consumer supplies nothing.

### ItemSearch

The item search, `#item` inside `#pm-add-form`: where every scan, search and `3*` multiplier goes. It owns the keyboard (see [behaviour.md](behaviour.md#rule-1--focus-returns-to-the-item-search)).

- **Touch** `pm-search`: 48px, `radius-xl`, search icon, 15px text, an F1 `pm-kbd` hint. Typing filters the product grid below after 250ms; Enter adds.
- **Scanner** `pm-scan`: 64px, `radius-2xl`, a 2px `pm-navy` border, barcode icon, 20px text and the **Scanner ready** indicator, whose dot is `pm-accent` while the field has focus and `pm-rail-icon` when it does not. A tip line under it explains `3*`. Typing opens the suggestion list (`pm-suggestions`).

Focus: a `pm-navy` border and the `focus-ring` shadow. Keep the id `item`, the form `pm-add-form` posting `item` to `sales/add`, and a visually hidden label. When a term matches several items it stays here, selected, while the matches show below.

## Catalog and cart

### CartLines

The touch layout's cart: one row per line with name, a sub line, a −/+ stepper and the line total.

- Columns: Item, Qty, Total (12px/500 `pm-muted` heads). Cells have 12px outer padding; rows divide on `pm-line-faint`.
- Name: a 14px/600 button that opens the line editor. Sub line 12px: "N% off · price each" in `pm-accent` when discounted, else `pm-muted`; serial numbers show here too.
- Stepper (`pm-stepper`): 26 × 28px − and + around the quantity, disabled for serialized items.
- States: `is-new` (`pm-line-new`) for the line just added; `is-selected` (`pm-line-selected` plus a 3px inset `pm-navy` marker on the first cell) for the line chosen with ↑/↓ or a tap.

Each row carries `data-line` and a `data-item` JSON (line, itemId, price, quantity, discount, discountType, serial, temp, amountEntry…) that the line editor reads. An empty cart shows "There are no Items in the cart." in `pm-empty`.

### CustomerCard

Who the sale is for. Picking a customer posts `sales/selectCustomer`; the backend applies their discount and rewards, and the card redraws.

- **Touch** (`pm-customer`, `pm-surface-sunken`, `radius-xl`): a 40px navy avatar with initials, the name (a link that opens the customer dialog), one meta line (package · points · discount) and a **Change** button that opens the search. A walk-in sale shows a grey person avatar, "Walk-in customer" and the search field (`#customer`) already open.
- **Scanner** (`pm-card pm-customer-card`): an uppercase eyebrow and **Remove** (or **+ New Customer** when none), the name at 16px/700, tags (`pm-tag-gold` package, `pm-tag-green` points, `pm-tag-blue` discount) and a note line with the customer's total and email.

Keep `#customer` inside `#pm-customer-form`; it autocompletes from `customers/suggest`.

### LinesTable

The scanner layout's cart: a full-width table built for reading at a glance and editing from the keyboard.

- Card `pm-lines-card` (white, `radius-2xl`); the table scrolls inside `pm-lines-scroll` (tabindex -1, so ↑/↓ work there); a hint row at the bottom names the keys.
- Columns: #, Item # (13px, the mono stack), Item (600, sub line for serial or description), Price, Qty, Disc, Total (600). Numbers right-aligned. Discounts in `pm-accent`, none as a `pm-muted` dash.
- Head: `pm-surface-head`, 12px/600 `pm-muted`.
- Same `is-new` and `is-selected` states and the same `data-item` payload as **CartLines**; double-click, Enter or Q opens the line editor.

### ProductTile

One sellable item in the touch layout's grid: tap to add exactly that item.

- Grid: `pm-grid`, `repeat(auto-fill, minmax(168px, 1fr))`, 12px gap; it scrolls, the page does not. Load more is a last tile (`pm-tile-more`).
- Tile: white, `pm-line-soft` border, `radius-2xl`, 12px padding. Hover and keyboard focus turn the border `pm-navy`.
- Art: 84px (64px under 820px tall), `radius-lg`, the item's initials at 22px/700 on one of the six `tile-tint-N` / `tile-ink-N` pairs, picked by a hash of the name so an item keeps its colour. No product photos.
- Name: 14px/600, two lines at most. Foot: price 15px/700 left; stock 12px `pm-muted-2` right, in `pm-danger` at or below the reorder level ("-2 left").

- Pin: a 44px toggle (`pm-tile-pin`, `aria-pressed`) in the tile's top-right corner, drawn as a 30px round mark. Unpinned it shows on hover or keyboard focus, and always at 75% on touch screens; pinned it stays visible, filled `pm-navy`. It pins without adding the item. Each tile and its pin sit in a `pm-tile-wrap`, because a button cannot hold another button.
- Pinned group: while the search is empty, pinned items come first under a **Pinned** eyebrow (`pm-grid-head`), then **Other items**. This applies within the chosen chip, so kits pin under **Item kits**. A search ignores pins: matches are ordered by how well they match (see [behaviour.md](behaviour.md#rule-2--scans-and-typed-searches)), and a pinned match keeps only its filled pin.

Data comes from `sales/catalog` (value, name, price, stock, low, pinned). A kit tile's value is `KIT n`. Pins are shared by every till of the store: `sales/pinCatalogItem` (item, pinned 1 or 0) stores them in the app config key `pos_pinned_items`, at most 48.

### Totals

The sale's numbers, right above the money action.

- **Touch** `pm-totals` at the foot of the sale panel: Subtotal · N items, then Bill discount (`pm-positive`, with a − sign, or + on a return, where the allocation reduces the refund) and one row per tax when present, then **Total** at `amount-md` (30px/700). Bill discount / Suspend / Cancel and Charge follow underneath, then either the reapply button or a `pm-card-note` saying why a bill discount is not available (a receipt-based return or a cart mixing sales and returns).
- **Scanner** `pm-card pm-sum-card`: the same rows, a `pm-rule`, then **Amount Due** at `amount-lg` (36px/700); it reflects payments already taken. The reapply button or the unavailable note sits at the end of the card.

Labels left in `pm-muted`, amounts right. All figures come formatted from the backend (`to_currency`); the UI never computes a total.

## Navigation

### AppShell

The frame of every signed-in page, including both register layouts, checkout and settings: the **ModuleRail** on the left, the app's top bar (clock, store name, employee and Logout) fixed at the top, and the OSPOS footer, which is never hidden. The app's module navigation row is hidden; the rail replaces it.

- `app/Views/partial/app_shell.php`, styled by `public/css/app_shell.css`. It is rendered from `partial/header_js.php`, because `header.php` carries gulp inject blocks that a toolkit release cannot change. It holds the rail in a `<template>` and moves it into `<body>` as soon as the body exists.
- Ordinary pages scroll as before. The body is padded by the rail width (`--app-rail-w`, 72px or 216px), and the top bar is `position: sticky` at z-index 1020, under the rail (1021) and above page content. Page content starts `space-5` (20px) below the top bar, the gap the hidden navigation row used to leave, and `space-6` (24px) clear of the rail and the right edge. The Home and Office module icons keep a `space-6` gap between rows.
- Full-screen work areas (the register and settings) add `html.app-fill`. They are `position: fixed` between `--app-top` (top bar height), `--app-rail-w` and `--app-bottom` (footer height); the shell measures these and updates them when the top bar or footer resizes. The footer becomes a 1px-bordered white strip at the bottom, so the page itself still never scrolls.
- Print hides the rail and removes the padding.
- On sales pages, while **Settings → Customer display** is on, the shell loads `public/js/customer_display_link.js`, which puts a **Customer display** link first in the top bar's right side (before the employee name, with the same ` | ` separator). It works the same on Traditional, Touch and Scanner, because it lives in the shell, not in the register views.

### ModuleBadge

The count on a Home or Office tile, such as low-stock lines on Purchase orders (`purchase_orders/module_tile.php`, `.module-badge` in `app_shell.css`). A 26px pill at the icon's top right corner, white on `#B42318` with a 2px white ring, linking to the list it counts, with the full wording in `title` and `aria-label`. It is hidden at zero and shows "999+" above 999.

### ModuleRail

The navy column on the left of every page (see **AppShell**). One partial, `app/Views/partial/app_rail.php`, styled by `public/css/app_rail.css`; the shell passes `activeModule`, the first URL segment.

- Collapsed (default) it is 72px of icons; expanded it is 216px with each module's name beside its icon. The chevron button under the "OS" mark toggles it (`aria-expanded`, label **Expand menu** / **Collapse menu**), and the choice is kept per browser in `localStorage` (`ospos.rail.expanded`). Sales pages always open collapsed so the register keeps its width; toggling there lasts for that page only and leaves the saved choice alone. The width animates only after first paint, so register refreshes don't replay it.
- Top: the "OS" mark on a white 44px square (`radius-xl`), linking home.
- Middle: one 48px link per module the employee may open (from `allowed_modules`), with the 28px colour icon from `images/menubar`; hover and the current module (`is-active`, `aria-current="page"`) use `pm-navy-raised` and white text, and a 3px yellow bar marks the current module. It scrolls when modules overflow.
- Foot: the employee's initials in a 36px ring (opens Change password) and Logout, with their names when expanded. On the register the foot keeps 72px clear at the bottom for the AI chat launcher.

Every link has a `title` from the module's language key, and its name in the link text.

### ScannerToolbar

The scanner layout navigates like touch: the **AppShell** rail and top bar replace its old navy header. The scan field shares one row (`pm-scan-row`) with the register menus.

- Order: the scan field (`pm-scan`, flexible, at least 360px), then the mode menu (Sales Receipt, Quote, Invoice, Return, Work order, as configured), the location menu when there are several, the table menu when dinner tables are on, and **Daily Sales** (`#sales_takings_button`, with the takings permission).
- The menus are `pm-btn` dropdowns as on touch, raised to 64px and `radius-2xl` so they line up with the scan field; their lists open right-aligned. The row wraps under narrow widths.
- The employee and Logout are on the rail foot and the top bar.

Changing the mode posts `sales/changeMode` through the hidden `#pm-mode-form`.

## Checkout

### AmountCards

The two figures at the top of checkout: what is still due and what has been paid.

- **Amount Due** (`pm-co-card pm-co-due`): `pm-navy` ground, label in `pm-on-navy-muted`, the amount at `amount-xl` (48px/700) white, then "of {total} total". When payments exceed the total it reads **Change Due**.
- **Paid so far** (`pm-co-card`): white, `pm-line-card` border, the payments total and "N payments" (ICU plural).

Both `radius-3xl`, 20 × 24px padding, side by side and wrapping under 440px. The amounts shrink to 40px under 1280px wide and 36px under 820px tall.

### PaymentMethods

The payment types the store has enabled, as large radio tiles: tap one, then confirm the amount.

- Grid `pm-methods`: `repeat(auto-fill, minmax(140px, 1fr))`. Tile `pm-method`: 84px (68px under 820px tall), `radius-2xl`, name 16px/700, a 12px hint under it.
- Selected: `aria-checked="true"`, a 2px `pm-navy` border on `pm-blue-tint`.
- Hints say what the method needs: the amount, "Payment Reference Code" (shows the reference field), "Customer (Required)", "Gift Card Number" (turns the amount field into a gift-card search), "Points Available N".

The list and labels come from the backend's `payment_options`; the chosen key goes in the hidden `payment_type`. Tiles disable once payments cover the total.

### TenderPad

Entering what the customer hands over: the amount field, quick amounts, change, Add Payment, and a keypad beside them.

- Amount `pm-amount` (`#amount_tendered`): 64px, `radius-xl`, `amount-input` (28px/700), prefilled with the due for the chosen method and selected on focus.
- Quick amounts `pm-quick`: **Exact** plus up to three round amounts above the due (steps of 1, 2, 5 × 10ⁿ), 48px.
- Change `pm-change`: `pm-accent-tint` box with the change at 24px/700 in `pm-accent-ink`; only for cash above the due.
- **Add Payment** `pm-add-payment`: 52px `pm-navy`; posts `sales/addPayment` and stays on checkout.
- Keypad `pm-keypad`: 3 columns, 22px/600 digits, 00 and ⌫, pressed state `pm-blue-tint`. Cents mode: 1 2 3 4 types 12.34.

Gift cards and reference codes swap the field's behaviour as described under PaymentMethods.

## Customer display

A second screen facing the customer (`app/Views/sales/customer_display.php`, `public/css/customer_display.css`, `public/js/customer_display.js`). A page of its own without the app shell, opened by the top bar's **Customer display** link in a window named `cloudpos-customer-display`; in Chrome and Edge, once window management is allowed, it opens sized to the other monitor. Sizes follow the viewport (`--cd-unit`, `min(1vw, 1.6vh)`), so the same page fits a 7" counter screen and a 24" monitor; portrait screens stack the lines above the totals.

- **Welcome** (`data-phase="idle"`): `pm-navy` ground, the shop logo on a white rounded tile (or the shop name at 700), and the welcome line in `pm-on-navy-muted`. With pictures, they fill the screen in turn (8 s, cross-fade) and the logo and line shrink to a strip below them.
- **Sale** (`data-phase="sale"`): white lines column (name 600 and line total 700 on one row, `quantity × price` and the discount below in `pm-muted`; the newest line is `pm-blue-tint` with the 3px inset `pm-navy` marker and is scrolled into view), the customer's name and points as a `pm-accent-tint` pill in its head, and a `pm-navy` summary column: Subtotal, Discount, Tax and Paid rows only when they apply, the total at the largest size on screen, and the amount still due once something is paid. A return labels the total **Refund**.
- **Thank you** (`data-phase="done"`): "Thank you!" in `pm-navy`, the total and paid amounts, and the change in a large `pm-accent-tint` box when there is any. After 10 s (`CustomerDisplay::THANKS_SECONDS`) it returns to the welcome screen.
- **Window size**: with **Open in full screen** off (the default), the window opens maximized: the register opens it at the size of the screen's work area, and the display resizes itself to it on load. The **Full screen** button is a white 44px card in the corner, shown after loading and while the mouse moves, then faded out after 6 s.
- **Open in full screen** (`customer_display_fullscreen`): browsers enter full screen only after a click or tap in the window itself, so the display tries once on load and otherwise covers the screen with a near-solid `pm-navy` prompt ("Click or tap anywhere to fill the screen", `.wants-fullscreen`). Any click, tap or key enters full screen; leaving it (Esc) brings the prompt back. The register also asks for `fullscreen` in the window features when it opens the window on the other monitor, which browsers that support full-screen pop-ups honour.
- **Member's mobile number** (`customer_display_member`, with rewards on): during a sale without a customer, a `pm-accent` **Collect points** button under the lines opens a keypad card over a navy scrim. An unknown number offers **Join** and **Change number**. While the cashier has a dialog open, or if no register answers within 10 s, it asks the customer to tell the cashier. It closes after 30 s without a tap. A tap takes the keyboard from the register, so the display gives focus back when there are two monitors and forwards anything scanned into it.
- **Open it with the register** (`customer_display_auto_open`): each sales page asks over the channel (`hello`) whether a display answers (`here`, within 700 ms) and opens the window if none does. A blocked pop-up waits for the cashier's first click or tap in the register (pointer only, so a barcode scan never types into the new window); allowing pop-ups for the shop's site opens it on load.

It never shows cost prices, approvals, account balances or other sales. Only "changed", the `hello`/`here` check, a typed mobile number with its answer (`member`, `member-answer`) and forwarded scans (`scan`) cross between the windows (`BroadcastChannel` `cloudpos-customer-display`): the register sends one on every page load and after every posted `sales/*` request, and the display then reads `sales/customerDisplayState` in the same session. `CustomerDisplay::state()` builds that JSON from the cart, with every amount already formatted by `to_currency()`.

### ApprovalDialog

Shown instead of the receipt when **Complete** needs a manager's approval (`app/Views/sales/approval_dialog.php`, shared by both registers; on the modern register it carries `pm-modal`).

- A Bootstrap modal with a static backdrop: the title, one sentence, a list of the reasons with their amounts, then manager username, password and an optional reason. The password field is `new-password`, so the browser does not fill in a login saved on the till. An error from the last attempt sits above the fields as `alert-danger`.
- Footer: **Back to sale** (white, closes it and keeps the cart) and **Approve and complete** (primary), which posts the form to `sales/complete` and disables itself.
- It opens after the register has mounted, so the modern register's dialog handling and focus rules apply; the username field gets focus.

## Lists and dialogs

The back-office list pages and their edit dialogs, in the register's tokens. Used on Employees, Attributes and Expense categories (`app/Views/employees/manage.php`, `attributes/manage.php`, `expenses_categories/manage.php` and their `form.php`), and on Customers and Suppliers (the shared `people/manage.php`, `customers/form.php`, `suppliers/form.php`), Items and Item kits (`items/manage.php`, `item_kits/manage.php` and their `form.php`), and Purchase orders (`purchase_orders/manage.php`, `low_stock.php`, `view.php`). Styles are in `public/css/people_lists.css`, which `partial/app_shell.php` loads on those modules only; every class starts with `pl-`, under a `.pl-page` or `.pl-dialog` root that defines the `--pl-*` variables (the same values as `--pm-*`). These screens move no money, so they carry no `pm-accent`: the primary action is navy.

### ListPage

A list of records: the page head, then one white card holding the toolbar, the table and the pager.

- Head (`#title_bar.pl-head`): the module name at 22px/700 with a count pill (`pl-count`, `pm-blue-tint` on `pm-navy`, the table's total after each load), a 13px `pm-muted` sub line, and on the right the primary action (`pl-btn pl-btn-primary`: 48px, `radius-xl`, `pm-navy`, `+` icon and the module's **New …** label). The button keeps `modal-dlg` and its `data-href` / `data-btn-submit`.
- Card: the bootstrap-table wrapper, white, `pm-line-card` border, `radius-2xl`. Its toolbar row holds, left to right, the selection pill (`pl-selected`, "N selected", hidden at zero), the bulk actions (`pl-btn`, 44px; Delete is `pl-btn-danger`), then the search field (44px, `radius-xl`, search icon, `focus-ring`), Columns and Export as 44px icon buttons. Bulk actions stay disabled until a row is selected.
- Table: head `pm-surface-head` 12px/600 `pm-muted`; rows divide on `pm-line-faint`; hover `pm-surface-head`; a selected row is `pm-line-selected` with the 3px inset `pm-navy` marker, as in the cart. IDs use the mono stack (`pl-id`). Row actions (edit, SMS) are 36px bordered icon buttons.
- Cells: people get a 32px initials avatar (`pl-avatar`, one of the six `tile-tint-N` pairs by a hash of the name, drawn from `data-initials` so exports read only the name); companies (supplier) get the same avatar with `radius-md` corners (`pl-avatar-square`); types and groups are 24px tags (`pl-tag`, `radius-sm`; the goods-supplier category uses `pl-tag-group`); an empty value is a `pm-muted` dash. First and last name share one **Name** column (Customers, Employees) or **Contact** column (Suppliers).
- Items and kits: a 40px art square (`pl-thumb`, `radius-lg`) before the name: the item's picture when it has one, otherwise its initials on a `tile-tint-N` pair, as on the register's product tiles; kits show a layers icon on the tint. Money and quantity columns are right-aligned, the retail price at 600; a quantity at or below zero is `pm-danger` 600 (`pl-qty-low`).
- Filter strip (Items): a `pm-surface-head` row inside the card, under the toolbar (`pl-filters`): the date range and stock location as 36px controls, a divider, a **Show only** eyebrow, then one 36px toggle chip (`pl-chip`, `aria-pressed`) per filter. Each chip drives an option of the original `#filters` multiselect, which stays in the page hidden, so the search query, the URL persistence and the restore from the URL do not change. The strip stays out of `#toolbar`, whose buttons `table_support` disables while nothing is selected.
- Pager: "Showing … rows" and the page size left, page buttons right (36px, `radius-md`, the current page `pm-navy`).

Lists keep `table_support` and the module's `search` endpoint. Formatters receive the escaped cell value but the raw row: they only wrap the value, and a formatter that builds from row fields (names, initials) escapes them itself.

### PurchaseOrder

One purchase order (`purchase_orders/view.php`), a full page in the list style instead of a dialog.

- Head: "PO N" with its status tag, the supplier as the sub line, and the actions on the right: white for navigation, print and PDF, `pl-btn-danger` for Cancel, navy for Receive.
- Status tags: Draft outlined, Sent `pl-tag-group`, Partially received `pl-tint-4`, Received `pl-tint-2`, Cancelled struck through (`pl-tag-off`). `PurchaseOrderStatus::tagClass()` is the one place that maps them.
- Cards (`pl-card`): the facts (`pl-facts`), the lines (`pl-lines`, numbers right-aligned) with the total and the form's buttons in the last row, and the linked receivings. A draft's lines are inputs with a `pl-row-remove` each; from Sent on, the same table is read-only and shows Ordered, Received and Outstanding.
- The total is that of the saved lines. Editing greys it out until the next save.
- Messages sit above the head and stay until the next page load.
- The low-stock list is a ListPage whose filter strip holds supplier, category and location selects.

### EditDialog

The OSPOS dialog around a record's form, put into this style by `partial/modern_dialog.php` (adds `pl-dialog`, or `pl-dialog-narrow` for one-field forms, and a **Cancel** button that closes it).

- No flash of the old layout: the dialog opens empty and its form's ready handler adds `pl-dialog`, so `people_lists.css` keeps the dialog box invisible while it is still loading or while it holds a modern form without `pl-dialog`. A new modern form must add its form id to that rule. Build tiles and chips before rendering `modern_dialog`, because the dialog shows as soon as the class is added. After 2s the dialog is shown anyway, so a failing script never hides it.

- 720px wide (580px narrow), `radius-3xl`, header with the 18px/700 title and a 44px close button, footer on `pm-surface-head` with Cancel (white) and the dialog's own Submit (`pm-navy`), both 44px.
- Fields stack: a 13px/600 label above a 44px control (`radius-lg`); required labels stay `pm-danger`, as the "Fields in red are required" note says. Two-way radios (gender) become a segmented control. Tabs become a segmented control on `pm-surface-sunken`, the active tab `pm-navy`.
- Choices that were selects become tiles or chips, with the original control kept hidden in the form so the posted fields do not change: attribute **Type** and supplier **Category** as 56px radio tiles with a one-line hint (`pl-type`; `pl-types-2` for two), attribute visibility as toggle chips (`pl-chip`, `aria-pressed`), dropdown values as removable chips.
- Radio groups whose options need a line of explanation become the same tiles in pure CSS (`pl-tiles` on the radios' column; each label holds `<b>` name and `<small>` hint): item **Type** and kit **Price Option**. Other radio groups (stock type, discount type, print option) stay segmented; every radio's label text sits in a `<span>`, which the segmented style needs.
- Longer forms lay out in two columns (customer information, supplier, item, item kit); `pl-full` spans a field across both, and a `pl-eyebrow pl-section` header with a `pm-line-soft` rule starts a section (Account, Contact, Pricing, Stock, Details). Two inputs that belong together (a tax name and its percent) sit side by side (`pl-pair`).
- A lone yes/no checkbox becomes a 40 × 24px switch beside its label (`pl-switch-row` on the group, `pl-switch` on the checkbox): customer consent and taxable, Mailchimp VIP. A set of item options becomes 40px toggle chips (`pl-options`): the label is the chip, the checkbox stays inside it, visually hidden; **Deleted** is `pm-danger` (`pl-option-danger`).
- Read-only figures become cards (customer Stats): a 2-column grid of `radius-2xl` cards, the value at 24px/700, the first (Total) spanning both columns on `pm-navy` at 36px.
- Rows the user builds inside a dialog (the items of a kit) sit in a bordered `radius-2xl` table with a `pm-surface-head` head; each row's remove control is a 36px bordered `pm-danger` icon button (`pl-row-remove`).

### PermissionList

The Permissions tab of the employee dialog: one row per module (`li.pl-perm`).

- A 40 × 24px switch (the module's checkbox, `module-toggle`), the module name (its label) and description, and a **Show in** segmented control (Home / Office / Both) that drives the hidden `menu_group_*` select.
- Sub-permissions (stock locations, reports) sit under the module as chips (`pl-chip-input` + `pl-chip`), shown only while the module is on. Each `grant_*` checkbox stays a direct child of its `li`, which the form's validation relies on.
- A counter above the list reads "N of M on". Off rows sit on `pm-surface-head` with their controls disabled.

### Account security

The security page uses the back-office card, button and typography styles from `people_lists.css`. Additional layout rules live in `account_security.css` under `.security-page`. First-login enrollment and challenges use a standalone panel without navigation. Signed-in settings use AppShell. Personal settings show only the methods of the signed-in employee. The email field and QR layout stack below 640px.

Use navy for verification and save actions, white for secondary actions and outlined danger buttons for removing a method or resetting an employee. Keep controls at least 44px tall. Keep setup codes in the mono family and allow manual keys to wrap. The verification form remains usable without JavaScript.

The employee name and rail avatar open the password form as a narrow edit dialog. A direct visit to the password URL uses the same fields in AppShell with its own Submit and Back controls. Only AJAX requests receive the dialog fragment.

### Store security

The admin-only Security tile in Settings → System opens `config#section-security`. Use the settings sidebar, search and shared Save and Discard bar. Show the policy, enrollment methods and first-login prompt before asking for credentials. Confirm changes in a separate dialog so passwords and verification codes stay out of saved form values. Employee verification resets have their own confirmation and do not save pending policy edits.

Center the security confirmation dialog in the viewport with fixed positioning and automatic margins. Show the selected policy and methods above the credentials. Use a bordered header, a light footer and a specific action label. Settings tiles use the bold label alone in search and the unsaved changes bar.
