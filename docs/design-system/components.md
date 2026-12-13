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

- **Touch** `pm-totals` at the foot of the sale panel: Subtotal · N items, then Bill discount (`pm-positive`, with a − sign) and one row per tax when present, then **Total** at `amount-md` (30px/700). Bill discount / Suspend / Cancel and Charge follow underneath.
- **Scanner** `pm-card pm-sum-card`: the same rows, a `pm-rule`, then **Amount Due** at `amount-lg` (36px/700); it reflects payments already taken.

Labels left in `pm-muted`, amounts right. All figures come formatted from the backend (`to_currency`); the UI never computes a total.

## Navigation

### AppShell

The frame of every signed-in page, including both register layouts, checkout and settings: the **ModuleRail** on the left, the app's top bar (clock, store name, employee and Logout) fixed at the top, and the OSPOS footer, which is never hidden. The app's module navigation row is hidden; the rail replaces it.

- `app/Views/partial/app_shell.php`, styled by `public/css/app_shell.css`. It is rendered from `partial/header_js.php`, because `header.php` carries gulp inject blocks that a toolkit release cannot change. It holds the rail in a `<template>` and moves it into `<body>` as soon as the body exists.
- Ordinary pages scroll as before. The body is padded by the rail width (`--app-rail-w`, 72px or 216px), and the top bar is `position: sticky` at z-index 1020, under the rail (1021) and above page content. Page content starts `space-5` (20px) below the top bar, the gap the hidden navigation row used to leave, and `space-6` (24px) clear of the rail and the right edge. The Home and Office module icons keep a `space-6` gap between rows.
- Full-screen work areas (the register and settings) add `html.app-fill`. They are `position: fixed` between `--app-top` (top bar height), `--app-rail-w` and `--app-bottom` (footer height); the shell measures these and updates them when the top bar or footer resizes. The footer becomes a 1px-bordered white strip at the bottom, so the page itself still never scrolls.
- Print hides the rail and removes the padding.

### ModuleRail

The navy column on the left of every page (see **AppShell**). One partial, `app/Views/partial/app_rail.php`, styled by `public/css/app_rail.css`; the shell passes `activeModule`, the first URL segment.

- Collapsed (default) it is 72px of icons; expanded it is 216px with each module's name beside its icon. The chevron button under the "OS" mark toggles it (`aria-expanded`, label **Expand menu** / **Collapse menu**), and the choice is kept per browser in `localStorage` (`ospos.rail.expanded`). Sales pages always open collapsed so the register keeps its width; toggling there lasts for that page only and leaves the saved choice alone. The width animates only after first paint, so register refreshes don't replay it.
- Top: the "OS" mark on a white 44px square (`radius-xl`), linking home.
- Middle: one 48px link per module the employee may open (from `allowed_modules`), icons from `rail_icons.php` in `pm-rail-icon`; hover and the current module (`is-active`, `aria-current="page"`) use `pm-navy-raised` and white. It scrolls when modules overflow.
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

## Lists and dialogs

The back-office list pages and their edit dialogs, in the register's tokens. First used on Employees, Attributes and Expense categories (`app/Views/employees/manage.php`, `attributes/manage.php`, `expenses_categories/manage.php` and their `form.php`). Styles are in `public/css/people_lists.css`, which `partial/app_shell.php` loads on those modules only; every class starts with `pl-`, under a `.pl-page` or `.pl-dialog` root that defines the `--pl-*` variables (the same values as `--pm-*`). These screens move no money, so they carry no `pm-accent`: the primary action is navy.

### ListPage

A list of records: the page head, then one white card holding the toolbar, the table and the pager.

- Head (`#title_bar.pl-head`): the module name at 22px/700 with a count pill (`pl-count`, `pm-blue-tint` on `pm-navy`, the table's total after each load), a 13px `pm-muted` sub line, and on the right the primary action (`pl-btn pl-btn-primary`: 48px, `radius-xl`, `pm-navy`, `+` icon and the module's **New …** label). The button keeps `modal-dlg` and its `data-href` / `data-btn-submit`.
- Card: the bootstrap-table wrapper, white, `pm-line-card` border, `radius-2xl`. Its toolbar row holds, left to right, the selection pill (`pl-selected`, "N selected", hidden at zero), the bulk actions (`pl-btn`, 44px; Delete is `pl-btn-danger`), then the search field (44px, `radius-xl`, search icon, `focus-ring`), Columns and Export as 44px icon buttons. Bulk actions stay disabled until a row is selected.
- Table: head `pm-surface-head` 12px/600 `pm-muted`; rows divide on `pm-line-faint`; hover `pm-surface-head`; a selected row is `pm-line-selected` with the 3px inset `pm-navy` marker, as in the cart. IDs use the mono stack (`pl-id`). Row actions (edit, SMS) are 36px bordered icon buttons.
- Cells: people get a 32px initials avatar (`pl-avatar`, one of the six `tile-tint-N` pairs by a hash of the name, drawn from `data-initials` so exports read only the name); types and groups are 24px tags (`pl-tag`, `radius-sm`); an empty value is a `pm-muted` dash.
- Pager: "Showing … rows" and the page size left, page buttons right (36px, `radius-md`, the current page `pm-navy`).

Lists keep `table_support` and the module's `search` endpoint; formatters only wrap values the server has already escaped, and the Employees name formatter escapes the raw names itself.

### EditDialog

The OSPOS dialog around a record's form, put into this style by `partial/modern_dialog.php` (adds `pl-dialog`, or `pl-dialog-narrow` for one-field forms, and a **Cancel** button that closes it).

- 720px wide (580px narrow), `radius-3xl`, header with the 18px/700 title and a 44px close button, footer on `pm-surface-head` with Cancel (white) and the dialog's own Submit (`pm-navy`), both 44px.
- Fields stack: a 13px/600 label above a 44px control (`radius-lg`); required labels stay `pm-danger`, as the "Fields in red are required" note says. Two-way radios (gender) become a segmented control. Tabs become a segmented control on `pm-surface-sunken`, the active tab `pm-navy`.
- Choices that were selects become tiles or chips, with the original control kept hidden in the form so the posted fields do not change: attribute **Type** as 56px radio tiles with a one-line hint (`pl-type`), attribute visibility as toggle chips (`pl-chip`, `aria-pressed`), dropdown values as removable chips.

### PermissionList

The Permissions tab of the employee dialog: one row per module (`li.pl-perm`).

- A 40 × 24px switch (the module's checkbox, `module-toggle`), the module name (its label) and description, and a **Show in** segmented control (Home / Office / Both) that drives the hidden `menu_group_*` select.
- Sub-permissions (stock locations, reports) sit under the module as chips (`pl-chip-input` + `pl-chip`), shown only while the module is on. Each `grant_*` checkbox stays a direct child of its `li`, which the form's validation relies on.
- A counter above the list reads "N of M on". Off rows sit on `pm-surface-head` with their controls disabled.
