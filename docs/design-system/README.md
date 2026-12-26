# OSPOS modern POS

The modern register is the standard for every sales screen in OSPOS-Custom from now on. It is a full-screen workspace built for one job: get items into the cart and money into the till with as few touches or keystrokes as possible. It ships as two cart layouts, **Touch** and **Scanner**, and one shared **Checkout** screen. In **Configuration → General → POS UI**, an administrator picks Traditional, Modern - touch or Modern - scanner. Traditional stays available and untouched.

This folder is the reference for anyone extending the register or building a new screen in the same style. The tokens, components and rules here come from the live code on branch `feature/modern-pos-ui`:

- `public/css/pos_modern.css`: every value
- `app/Views/sales/modern/*.php` and `register_modern.php`: the markup
- `public/js/pos_modern.js`: the behaviour

When the code and these docs disagree, the code wins. Fix the docs.

Files here: [behaviour.md](behaviour.md) (focus, scanning, keyboard), [engineering.md](engineering.md) (backend contract, files, release), [components.md](components.md) (every building block), [tokens.json](tokens.json) (all values). A browsable copy with screenshots and live component previews is the Claude design-system artifact at https://claude.ai/artifact/DPvxGUAVt9WGSFKYxqbTs6; this folder is the copy every coding agent can read.

## The three screens

Design for 1366 × 768, the smallest size the register supports. Screenshots of all three screens are in the design-system artifact linked above; the repository ignores `*.png`, so none are kept here.

**Touch (layout A).** For counters with a touchscreen or a mouse.

| Region | Width | What it holds |
| --- | --- | --- |
| Module rail | `rail-width` 72px | navy, icons only (216px with names); part of the app shell on every page |
| Main column | flexible | search with F1 hint, mode / location / table menus, Suspended · N, + New Item, category chips, product tile grid |
| Sale panel | `sale-panel-width` 420px | title with ⋯ menu, customer box, cart lines with −/+ steppers, totals, Bill discount / Suspend / Cancel, one green **Charge** button |

**Scanner (layout B).** For keyboard-and-scanner tills.

| Region | What it holds |
| --- | --- |
| Module rail | the same rail as touch, from the app shell |
| Scan row | the 64px scan field with the "Scanner ready" indicator, then the mode, location and table menus and Daily Sales; the `3*` tip below it |
| Lines table | `#`, Item #, Item, Price, Qty, Disc, Total |
| Summary | `side-panel-width` 400px: customer card, totals card with Amount Due, green **Pay F12** button |
| Footer | function-key strip, F1 to F12 |

**Checkout (screen C).** Shared by both layouts. **Back to cart** sits top-left.

| Region | What it holds |
| --- | --- |
| Left column | **Amount Due** card (navy) and **Paid so far** card; payment-method tiles; amount tendered with quick amounts and change to give; **Add Payment**; numeric keypad |
| Right column | payments table, receipt options and comments, green **Complete** button |

## Principles

1. **The screen is the till.** The register fills the space the app shell leaves (`position: fixed` between the top bar, the module rail and the footer strip) and must never scroll as a page. Only the inner lists scroll: the product grid, cart lines and lines table. Design for 1366 × 768 first. Check 1920 × 1080 too, and the compact rules under 1280px wide and 820px tall.
2. **The search box owns the keyboard.** A barcode reader is a keyboard. On desktop, focus returns to the item search after every action. On touch devices it is not grabbed, so the on-screen keyboard stays closed, but any keystroke typed outside a text field lands in the search. See [behaviour.md](behaviour.md).
3. **One green button.** `pm-accent` means money moves forward: Charge, Pay, Complete. Each screen has exactly one. Everything else is navy, white or, for Cancel, outlined in `pm-danger`.
4. **Borders, not shadows.** Surfaces are white on a light grey page, separated by 1px borders (`pm-line`, `pm-line-card`, `pm-line-soft`). The only shadow is the search field's `focus-ring`.
5. **Numbers are the loudest thing on screen.** Totals and amounts use the Money type styles (24–48px, 700) and are right-aligned in their column. Labels stay at 13–14px.
6. **Big targets.** Nothing a cashier taps is smaller than `target-min` (44px), except the cart stepper (26 × 28px) inside a 36px row. Primary actions are 48–68px tall.
7. **Same backend, new face.** The modern screens post to the same `sales/*` endpoints with the same field names as the traditional register. A new feature adds UI, never a parallel backend path. See [engineering.md](engineering.md).

## Colour

The palette is a navy brand colour, one green for money, one red for danger, and cool greys.

- **Ink and surfaces.**
  - Text is `pm-ink` on `pm-surface` (white).
  - Secondary text is `pm-muted`. Muted numbers use `pm-muted-2`.
  - The page ground is `pm-page`; the scanner layout uses the slightly lighter `pm-page-scanner`.
  - Sunken boxes, like the customer box and the disabled amount field, use `pm-surface-sunken`.
  - Table heads and function keys use `pm-surface-head`.
- **Navy (`pm-navy`)** is the brand. It is the ground for:
  - the rail
  - dark buttons: + New Item, Add Payment, the function-key caps
  - selected states: chips, segments, menu items, the selected payment method's 2px border
  - the Amount Due card in checkout.

  On navy, text is `pm-on-navy` (white) or `pm-on-navy-muted`, and idle icons are `pm-rail-icon`. Hover on navy is `pm-navy-raised`.
- **Green (`pm-accent`)** is reserved for:
  - the one primary money action per screen
  - positive values: discounts, the bill discount, the ready dot.

  Green text on a tint uses `pm-accent-ink` on `pm-accent-tint` (change to give, points tag).
- **Red (`pm-danger`)** marks:
  - the Cancel button, outlined with `pm-danger-line`
  - low or negative stock on tiles
  - errors.

  Never use it to fill a large area.
- **Line states** in the cart and the lines table:
  - `pm-line-new`: the line just added
  - `pm-line-selected`: the line picked with ↑/↓ or a tap, plus a 3px inset `pm-navy` marker on its first cell. The cells carry 12px side padding so the marker never touches the text.
- **Tags:**
  - rewards package: `pm-gold-tint` with `pm-gold-ink`
  - points: `pm-accent-tint` with `pm-accent-ink`
  - customer discount: `pm-blue-tint` with `pm-navy`.
- **Product tiles** have no photos. Each shows the item's initials on one of six tint pairs (`tile-tint-N` with `tile-ink-N`), chosen by a hash of the name so an item always gets the same colour.

Contrast: every text pair above passes 4.5:1. Two border colours from the source do not reach the 3:1 a control border should have; they are flagged in their token notes, not changed. If a new state needs colour, reuse a token. Do not add a hue.

## Type

The register renders in **Inter** when the device has it installed, and otherwise in the system UI face (Segoe UI on Windows). No font file is shipped. Everything is one family, the `sans` stack.

- Body text is 14px/1.4 (`body`).
- Item names, line totals and labels step up to 600 weight.
- Money goes from `change` (24px) up to `amount-xl` (48px), all at 700. Amounts are never set below 14px.
- Titles are 18px/700, captions 12px, and card eyebrows are 12px uppercase at 0.04em.

The full scale is in `tokens.json` under `type`. Under 820px tall, the big amounts step down: `amount-xl` 48 → 36px.

## Space and shape

- **Spacing** is a 4px grid: `space-1` to `space-8`.
  - Cards pad 16px; checkout cards pad 20 × 24px.
  - The main column pads 20 × 24px; checkout pads 24 × 32px.
  - The product grid and toolbar gap is 12px.
- **Corners** grow with the size of the element:
  - 8px: small buttons and steppers (`radius-md`)
  - 10px: inputs and medium buttons (`radius-lg`)
  - 12px: the search field and large buttons (`radius-xl`)
  - 14px: tiles, cards, the scan field, Charge and Pay (`radius-2xl`)
  - 16px: checkout cards and Complete (`radius-3xl`)
  - pill: chips and avatars (`radius-pill`).

## Iconography

Icons are inline SVG line drawings on a 24 × 24 grid:

- `fill: none`, `stroke: currentColor`, `stroke-width: 2`, round caps and joins
- drawn at 20–22px in the rail and 18–26px inside fields and buttons
- the rail's module icons are the colour icons of the home page, `public/images/menubar/<module id>.svg`, drawn at 28px.

Unicode is used only where it reads as text: ▾ for menus, ⋯ for the overflow menu, − and + on steppers, × to remove a payment, ⌫ on the keypad. There is no logo file. The rail shows "OS" on a white rounded square.

## Components

[components.md](components.md) describes each building block: its classes, sizes, states and when to use it. The behaviour lives in `pos_modern.js`. Every class starts with `pm-`, and everything sits inside the `.pm` root, which defines the `--pm-*` variables.

## Words

- **Labels say what a control does:** Charge, Pay, Complete, Back to cart, Add Payment. Totals keep the money in the label: "Charge LKR 2,964.00".
- **Sub lines join facts with " · "**, for example "Sales Receipt · stock · John Doe" or "5.00% off · LKR 410.00 each".
- **Function keys are named the same way everywhere:** "F1 Find item" on the key strip, an "F1" kbd hint in the search box, "Pay F12" on the button.
- **Every visible string is a language key.** New register strings take a `pos_` prefix in `Sales`. See [engineering.md](engineering.md) for the localisation rules.
