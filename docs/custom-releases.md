# Custom build history

Each test release gets the next number (patch: fixes, minor: features or new migrations, major: breaking changes or an upstream OSPOS upgrade). Production shows the number of the test image it was promoted from.

## 1.25.2 (patch) - prepared 2026-12-30 (CloudPOS hosted register, branch fix/upstream-report-and-access-fixes)

Base fd4da93f1 (custom build 1.25.1). No migration and no new settings. Ported from upstream OSPOS (4950, 4951, 4953, 4958).

- The sales tax report counts completed sales only. Before, it added the tax of cancelled sales, quotes and work orders, so totals of past periods can go down.
- A new stock location is given only to employees who have the items, sales, receivings or purchase orders module. Before, everyone got it, which also opened items, sales and receivings to them. Renaming a location keeps the access it had. Access given earlier is not changed.
- Names of stock locations, dinner tables and customer packages, and invoice and document numbers, are escaped on the older screens.
- An SMTP password that cannot be decrypted is logged and treated as empty instead of stopping the page.

**Rolling back to 1.25.1:** switch the image, nothing else.

## 1.25.1 (patch) - prepared 2026-12-26 (CloudPOS hosted register, branch fix/random-sign-outs)

Base 7fea7bf3b (custom build 1.25.0). No migration and no new settings.

- Employees stay signed in when the internet address of the shop changes, for example when the line switches between IPv6 and IPv4 (`Config\Session::$matchIP` is off). Before, they were signed out and lost the open bill.
- Two requests close together no longer sign an employee out while the session ID is being renewed (`Config\Session::$regenerateDestroy` is off). The old ID stops working when the expired sessions are cleaned up.

**Rolling back to 1.25.0:** switch the image, nothing else.

## 1.25.0 (minor) - prepared 2026-12-26 (CloudPOS hosted register, branch feature/colour-sidebar)

Base 73ab87961 (custom build 1.24.0). No migration and no new settings.

- The sidebar on every page shows the colour module icons of the home page instead of grey line icons. Expanding and collapsing works as before.
- A yellow bar marks the current module in the sidebar.

**Rolling back to 1.24.0:** switch the image, nothing else.

## 1.24.0 (minor) - prepared 2026-12-26 (CloudPOS hosted register, branch feature/new-year-greeting)

Base c9c1f0c39 (custom build 1.23.0). No migration and no new settings.

- New Year greeting on the home page while the New Year theme is active: fireworks over Colombo, with **Do not show again**. The picture names no year, so it can be used every year.
- **Do not show again** lasts for one season for both greetings. The Christmas one was fixed to 2026 and would have stayed away in later years.

**Rolling back to 1.23.0:** switch the image, nothing else.

## 1.23.0 (minor) - prepared 2026-12-26 (CloudPOS hosted register, branch feature/offline-register)

Base bc0d3f190 (custom build 1.22.0). No migration and no new settings. See `docs/offline-register-design.md`.

- Offline register: every kind of item can be sold. Serialized items ask for the serial number, amount-entry items for the amount, kits sell as one line, and items with a price below zero (such as a bottle deposit) take money off the total. Employees who may add items can sell a one-off item.
- Offline register: new screen that looks like the touch register, with item tiles, categories and pinned items, a separate cash step with a number pad, and the change shown large.
- Offline register: the receipt is the same as the normal one, with the shop's receipt template and options, logo, theme, font and a barcode. It shows the offline number (such as `T1-0001`) where the normal one shows the `POS` number; the barcode works for returns.
- **Sales > Offline sales** says when a sale has a typed price or a one-off item. Neither counts as something to check.

**Deploying:** nothing to migrate. Computers fetch the new screen by themselves the next time a register page is open online, at the latest after 5 minutes.

**Rolling back to 1.22.0:** first open the register on each computer that sells offline until nothing is waiting. 1.22.0 cannot read one-off items or prices below zero; it would keep those sales on hold until 1.23.0 is back. It would save serialized items without their number, and flag typed prices.

## 1.22.0 (minor) - prepared 2026-12-25 (CloudPOS hosted register, branch feature/offline-register)

Base d6d534447 (custom build 1.21.0). Migration `20261226020000_AddOfflineRegister` (settings `offline_enabled` and `offline_used`, both off; permission `sales_offline`, given to administrators). See `docs/offline-register-design.md`.

- Offline register: computers set up under **Settings > Offline register** can keep selling ordinary items for cash for up to 24 hours when the connection drops. The sales are sent when it is back, and **Sales > Offline sales** shows what to check. Off by default. Needs Chrome or Edge.
- Barcodes from a scale: with several barcode formats, every format works now. Before, only the last one in the settings counted, and the other labels sold as one piece at the normal price.
- Barcodes from a scale: packets with a price on the label stay on separate lines, each with its own price. Before, later packets and ordinary pieces of the same item took the price of the first packet.

**Deploying:** migrate every shop straight after switching the image; in between, sign-in asks for a migration. Turn the offline register on in CloudPOS Test only until it has been tried with a real outage, receipt printer and scale label.

**Rolling back to 1.21.0:** 1.21.0 cannot send sales that still wait on a computer. If a shop uses the offline register, first open the register on each of its computers until nothing is waiting, turn the setting off, and open the register on each computer once more so that it stops selling offline. Then, with the older image running, do this in every shop's database, or nobody can sign in. Sales that already arrived stay.

```sql
CREATE TABLE ospos_migrations_1220 AS SELECT * FROM ospos_migrations WHERE version >= '20261226020000';
DELETE FROM ospos_migrations WHERE version >= '20261226020000';
```

Before upgrading again, put the rows back: `INSERT INTO ospos_migrations SELECT * FROM ospos_migrations_1220; DROP TABLE ospos_migrations_1220;`

## 1.21.0 (minor) - prepared 2026-12-25 (CloudPOS hosted register, branch feature/customer-loyalty)

Base 5049200ab (custom build 1.20.0). Migration `20261226010000_AddLoyaltyCodesAndItemPoints` (columns `promotions.bonus_points` and `sales_items.bonus_points`, settings `loyalty_redeem_code` off and `msg_gateway` empty). See `docs/loyalty.md`.

- Loyalty: a customer can be sent a 6-digit code by SMS or the shop's own email when points are used. Off by default. A manager is asked when no code can be sent.
- SMS: Settings > Email & SMS has an SMS Company (Text.lk or Notify.lk), used with the shop's own account. Before this version no SMS was ever sent, although the software reported success.
- Promotions: a promotion can give extra loyalty points for each unit, with or without a discount.

**Rolling back to 1.20.0:** with the older image running, do this in every shop's database, or nobody can sign in. Points already given stay. Points-only promotions show as 0% and do nothing.

```sql
CREATE TABLE ospos_migrations_1210 AS SELECT * FROM ospos_migrations WHERE version >= '20261226010000';
DELETE FROM ospos_migrations WHERE version >= '20261226010000';
```

Before upgrading again, put the rows back, or the migration fails on columns that exist: `INSERT INTO ospos_migrations SELECT * FROM ospos_migrations_1210; DROP TABLE ospos_migrations_1210;`

## 1.20.0 (minor) - live 2026-12-25 (CloudPOS hosted register, branch feature/offline-register)

Base f0a7af938 (custom build 1.19.0). Migration `20261225120000_CreateOfflineSales` (column `sales.sale_uuid`, unique; tables `offline_devices` and `offline_sales`, empty). No new settings or permissions. See `docs/offline-register-design.md`.

- Register: a sale can no longer be saved twice when the connection drops while it is being completed. Completing it again shows the receipt of the saved sale, and the register says "The last sale was saved as POS 517. Do not ring it up again." the next time it opens. If the sale never arrived, the cart is still there. In both registers.
- Groundwork for selling offline: the server can receive sales a computer made while offline. No computer can be registered yet, so shops cannot sell offline in this version.
- Asset versions: `pos_modern.js` v=7, new `sale_check.js` v=1.

**Deploying:** migrate every shop straight after switching the image; in between, sign-in asks for a migration.

**Rolling back to 1.19.0:** with the older image running, do this in every shop's database, or nobody can sign in. The column and tables stay and do no harm; no sales are lost. A sale made in 1.19.0 has no ID, so the protection stops until the next upgrade.

```sql
CREATE TABLE ospos_migrations_1200 AS SELECT * FROM ospos_migrations WHERE version >= '20261225120000';
DELETE FROM ospos_migrations WHERE version >= '20261225120000';
```

Before upgrading again, put the rows back, or the migration fails on a column that exists: `INSERT INTO ospos_migrations SELECT * FROM ospos_migrations_1200; DROP TABLE ospos_migrations_1200;`.

## 1.19.0 (minor) - prepared 2026-12-25 (CloudPOS hosted register, branch feature/supplier-payables)

Base 151bb85b9 (custom build 1.18.0). Migration `20261225040000_CreateSupplierAccounts` (tables `supplier_cheques` and `supplier_account_entries`; settings `supplier_accounts_after_receiving`, `cheque_reminder_days` = 3 and `cheque_reminder_email` = 1; permission `supplier_payables`, given to administrators). See `docs/supplier-accounts.md`.

- Suppliers: supplier accounts show what the store owes each supplier, which receivings are unpaid, and the payments made. Other employees need the new payables permission under Suppliers. Receivings from before the update never count; enter an opening balance for those suppliers.
- Suppliers: post-dated cheques. A cheque reduces the debt when it is recorded, and the debt returns if it bounces or is cancelled. The Suppliers tile counts cheques that are overdue or due within the reminder days.
- Receivings: completing a receiving with **Due** now needs a supplier.
- CloudPOS can email the account owner before a cheque is due and on its date. On by default, with a switch on the Cheques page. The emails need the cloudpos-saas branch `feature/cheque-reminder-emails`; without it nothing is sent.
- Supplier payments are not taken off the cash drawer in Cashups. Asset version raised: `people_lists.css` v=5.

**Deploying:** migrate every shop straight after switching the image; in between, sign-in asks for a migration. Deploy the CloudPOS worker files after that.

**Rolling back to 1.18.0:** with the older image running, do this in every shop's database, or nobody can sign in. The new tables stay, so no accounts or cheques are lost.

```sql
CREATE TABLE ospos_migrations_1190 AS SELECT * FROM ospos_migrations WHERE version >= '20261225040000';
DELETE FROM ospos_migrations WHERE version >= '20261225040000';
```

If the worker already sends cheque emails, put its previous files back too: owners would keep getting reminders for cheques they cannot mark as cleared in 1.18.0.

Before upgrading again, put the rows back, or the migration fails on tables that exist: `INSERT INTO ospos_migrations SELECT * FROM ospos_migrations_1190; DROP TABLE ospos_migrations_1190;`. Receivings completed with **Due** in 1.18.0 in between are missing from the supplier accounts; open each one and save it again to record it.

## 1.18.0 (minor) - prepared 2026-12-25 (CloudPOS hosted register, branch feature/customer-loyalty)

Base c397e4a3c (custom build 1.17.0). Migration `20261225030000_AddLoyaltyDoublePoints` (column `sales_reward_points.multiplier`, settings `loyalty_double_from`, `loyalty_double_to`, empty). See `docs/loyalty.md`.

- Loyalty: a shop can give double points between two dates. The register and the receipt say so. A refund by receipt takes back what the sale earned, even after the last day.

**Rolling back to 1.17.0:** with the older image running, do this in every shop's database, or nobody can sign in. Points already given stay; refunds then take back single points.

```sql
CREATE TABLE ospos_migrations_1180 AS SELECT * FROM ospos_migrations WHERE version >= '20261225030000';
DELETE FROM ospos_migrations WHERE version >= '20261225030000';
```

Before upgrading again: `INSERT INTO ospos_migrations SELECT * FROM ospos_migrations_1180; DROP TABLE ospos_migrations_1180;`

## 1.17.0 (minor) - live 2026-12-25 (CloudPOS hosted register, branch feature/customer-loyalty)

Base 0ec5972f9 (custom build 1.16.0). Migration `20261225020000_AddLoyaltyExpiry` (settings `loyalty_expiry_months`, `loyalty_expiry_from`, `loyalty_expiry_checked`). See `docs/loyalty.md`.

- Loyalty: points can expire after a number of months without a purchase. Off by default. The time never starts before the day a shop turns it on. The date is shown on the Points History tab and on receipts.

**Rolling back to 1.16.0:** with the older image running, do this in every shop's database, or nobody can sign in. Points that already expired stay expired.

```sql
CREATE TABLE ospos_migrations_1170 AS SELECT * FROM ospos_migrations WHERE version >= '20261225020000';
DELETE FROM ospos_migrations WHERE version >= '20261225020000';
```

Before upgrading again: `INSERT INTO ospos_migrations SELECT * FROM ospos_migrations_1170; DROP TABLE ospos_migrations_1170;`

## 1.16.0 (minor) - live 2026-12-25 (CloudPOS hosted register, branch feature/customer-loyalty)

Base 6b97f1d54 (custom build 1.15.0). Migration `20261225010000_AddLoyaltyTiers` (column `customers_packages.tier_spend`, setting `loyalty_tiers`, off). See `docs/loyalty.md`.

- Loyalty: members can move between reward packages by what they spent in the last 12 months. Each shop enters its own amounts.
- Settings: reward packages have column headings. Adding a package no longer takes the number of the row below, which overwrote it, and a new package is no longer lost when one was deleted before.

**Rolling back to 1.15.0:** with the older image running, do this in every shop's database, or nobody can sign in. No sales or points are lost; members keep the package they have.

```sql
CREATE TABLE ospos_migrations_1160 AS SELECT * FROM ospos_migrations WHERE version >= '20261225010000';
DELETE FROM ospos_migrations WHERE version >= '20261225010000';
```

Before upgrading again: `INSERT INTO ospos_migrations SELECT * FROM ospos_migrations_1160; DROP TABLE ospos_migrations_1160;`

## 1.15.0 (minor) - live 2026-12-24 (CloudPOS hosted register, branch release/ai-business-insights)

Base d3572083d (custom build 1.14.0), merged with feature/ai-business-insights (0ee8676e6). No migrations; the new setting `ai_chat_insights` is written on the first save and reads as off until then.

- AI chat can answer read-only business questions from report data: sales totals, top items and categories, sales by employee and payment type, low stock and customer purchase totals. Off by default; only a shop's administrator can switch it on, for the shared CloudPOS key or the shop's own key. Changing between them switches it off unless an administrator makes the change.
- Each lookup checks the employee's report permissions and stock locations. Employee and customer names are sent to the provider as codes (EMP-3, CUST-12) and filled in by the browser. Answers show the figures used and link to the report. See `docs/gemini-chat.md`.
- Lookups count towards the daily AI limits. Asset versions raised: `ai_chat.css` v=7, `ai_chat_history.js` v=3, `ai_chat.js` v=5.

**Rolling back to 1.14.0:** switch the image back; nothing else is needed.

## 1.14.0 (minor) - live 2026-12-24 (CloudPOS hosted register, branch feature/customer-loyalty)

Base bd431876c (custom build 1.13.1). Migration `20261225000000_AddLoyaltyAdjustments` (column `loyalty_transactions.note`, permissions `sales_adjust_points` and `reports_loyalty`, given to administrators). See `docs/loyalty.md`.

- Loyalty: add or take a customer's points by hand on the Points History tab, with a required reason. Needs the new Adjust Points permission under Sales.
- Reports: Loyalty points lists the points members hold and what they are worth today.

**Rolling back to 1.13.1:** as for 1.13.0, sign-in stays locked while the migration history is ahead of the code. With the older image running, do this in every shop's database. No sales or points are lost.

```sql
CREATE TABLE ospos_migrations_1140 AS SELECT * FROM ospos_migrations WHERE version >= '20261225000000';
DELETE FROM ospos_migrations WHERE version >= '20261225000000';
```

Before upgrading again: `INSERT INTO ospos_migrations SELECT * FROM ospos_migrations_1140; DROP TABLE ospos_migrations_1140;`

## 1.13.1 (patch) - live 2026-12-24 (CloudPOS hosted register, branch feature/customer-loyalty)

Base 946d72194 (custom build 1.13.0). No migrations, so going back to 1.13.0 only needs the older image.

- Settings: reward packages, stock locations and dinner tables line up again on wide screens. Each row set its own display, which overrode the page's row layout, so rows ran into each other. The tax lists had the same leftover setting and lose it too; they looked right.
- Settings: "Unsaved changes" and Discard work again in every section. The picture upload added in 1.10.0 stopped the page from noticing changes.

## 1.13.0 (minor) - live 2026-12-24 (CloudPOS hosted register, branch feature/customer-loyalty)

Base 6cfb01f36 (custom build 1.12.1). Migrations `20261224000000_CreateLoyaltyTransactions` (new table `loyalty_transactions`, `customers.points` becomes DECIMAL(15,2), empty balances become 0), `20261224010000_AddCustomerMobile` (unique `customers.mobile`, filled from existing phone numbers) and `20261224020000_AddLoyaltyRules` (six settings). See `docs/loyalty.md`.

- Customer loyalty, built on Settings > Rewards, which stays off where it was off. The cashier finds or adds a member by mobile number in the modern register; the customer can also type it on the customer display (**Let customers enter their mobile number**, off by default).
- Rules per shop: amount spent for a point, value of a point, fewest points used at a time, share of a bill points can pay, and a manager's approval when points are used. Shops already using rewards keep their package percentages without limits or approval.
- Points history on the customer form; points earned, used and the balance on receipts and invoices. Points now follow refunds, deleted sales and edited sales.
- Fixes: customers added without a balance never collected points; suspended sales could move points twice; adding a payment without a reference code to a completed sale always failed; Reward Points payments could be changed on a completed sale without moving points.
- The manager approval dialog no longer accepts a login filled in by the browser. Asset versions raised: `pos_modern.js` v=6, `customer_display.js` v=4, `customer_display.css` v=3, `customer_display_link.js` v=4.

**Deploying:** migrate every shop straight after switching the image. In between, sign-in asks for a migration.

**Rolling back to 1.12.1:** the older code works on the upgraded tables, but nobody can sign in while the migration history is ahead of it. With the older image running, do this in every shop's database. No sales or points are lost.

```sql
CREATE TABLE ospos_migrations_1130 AS SELECT * FROM ospos_migrations WHERE version >= '20261224000000';
DELETE FROM ospos_migrations WHERE version >= '20261224000000';
```

Before upgrading again, put the rows back, or the migrations fail on tables that exist: `INSERT INTO ospos_migrations SELECT * FROM ospos_migrations_1130; DROP TABLE ospos_migrations_1130;`. Points moved by 1.12.1 in between count in the balance but are missing from the points history.

## 1.12.1 (patch) - 2026-12-24 (CloudPOS hosted register, branch fix/csv-import-zero-flags)

Base 5c94d306a (custom build 1.12.0). No migrations.

- CSV item import: for new items, `0` in **Item has Serial Number** or **Allow Alt Description** now means no, like a blank cell. It was read as yes, which marked ordinary items as serialized and locked their quantity in the register. Items already imported keep their setting; correct them with Bulk Edit > Change all to Unserialized.

## 1.12.0 (minor) - 2026-12-24 (CloudPOS hosted register, branch feature/customer-display)

Base 98112595a (custom build 1.11.0). No migrations; the new setting `customer_display_auto_open` is written on the first save and reads as off until then.

- Customer display option **Open it with the register** (off by default): a sales page opens the display window when no display answers over the channel. Where the browser blocks pop-ups opened without a click, the cashier's first click or tap in the register opens it; allowing pop-ups for the site opens it straight away.
- With **Open in full screen** on, the window is requested with the `fullscreen` window feature on the other monitor. The display now redraws only on "changed" messages. Asset versions raised to v=3.

## 1.11.0 (minor) - 2026-12-24 (CloudPOS hosted register, branch feature/customer-display)

Base e70bc460e (custom build 1.10.0). No migrations; the new setting `customer_display_fullscreen` is written on the first save and reads as off until then.

- Customer display option **Open in full screen** (off by default). Browsers allow full screen only after a click or tap in the display window, so the display tries once on load and otherwise covers the screen with "Click or tap anywhere to fill the screen"; leaving full screen (Esc) brings the prompt back.
- With the option off, the display now opens maximized (sized to the work area of the screen it opens on, the other monitor when window management is allowed) instead of 1024 x 768. Asset versions raised to v=2.

## 1.10.0 (minor) - 2026-12-23 (CloudPOS hosted register, branch feature/customer-display)

Base d0ec019dc (custom build 1.9.1). No migrations; the three settings `customer_display_enabled`, `customer_display_message` and `customer_display_images` are written on the first save and read as off until then.

- Optional customer display (Settings > Selling > Customer display, off by default): a **Customer display** link in the register top bar opens a window for a second screen facing the customer. It shows a welcome screen with the shop logo, a welcome line and up to 5 rotating pictures between sales; the items, discounts, total and amount due during the sale, with the customer name and points; and a 10-second thank-you screen with the total, paid amount and change. It never shows costs, approvals or account balances. Works on the traditional and modern registers without changing the traditional register view.
- The register only signals that the sale changed (BroadcastChannel); the display reads `sales/customerDisplayState` in the same session. Pictures are stored in `public/uploads/customer_display/` under random names after a content check.

## 1.9.1 (patch) - 2026-12-23 (CloudPOS hosted register, branch saas/plans)

Base 6b2b97df7 (custom build 1.9.0). No migrations.

- Hotfix: since 1.8.0 the session and CSRF cookies were marked Secure whenever `FORCE_HTTPS` was set. CloudPOS shops are reached over plain HTTP behind their HTTPS proxy, so CodeIgniter refused to send those cookies and failed the response with a 500 (lists in Sales, Items, Employees stopped loading whenever the session cookie was refreshed). Cookies are now Secure only when PHP itself sees HTTPS, as before 1.8.0. The 2-step remembered-browser cookie follows the same rule instead of the base URL.

## 1.9.0 (minor) - 2026-12-23 (CloudPOS hosted register, branch saas/plans)

Base 910cfbfdd (custom build 1.8.1). Migration `20261223000000_CreateManagerApprovals` (new table `approval_log`, permissions `sales_approve` and `reports_approvals` granted to administrators, six settings all off).

- Optional manager approvals (Settings > Selling > Manager approvals, off by default): the register asks for a manager's username and password before completing a sale with a cashier-added discount over the shop's limits, or a return the shop's rule covers (without a receipt or every return, optionally above an amount). Quotes and work orders are not checked. Employees with Sales > Approve are not asked for their own sales; those are logged as self-approved.
- Every approval, self-approval and failed manager login goes into the append-only `approval_log`, shown in the new detailed report Manager approvals. See docs/manager-approvals.md.

## 1.8.1 (patch) - 2026-12-22 (CloudPOS hosted register, branch saas/plans)

Base f04418ee0 (custom build 1.8.0). No migrations.

- An email code is used up in the database when it signs someone in (sent_at must still match, then it is reset), so it never works twice, in any tab or sign-in, and a new code can be requested straight away instead of after the 60-second wait.
- The resend wait says "check your inbox" only when the code sent for this sign-in still works; otherwise it says to wait and send a new code (`sendRetry`), because a code from an earlier sign-in can't be used.
- The CloudPOS mail service's gap per address drops from 30 to 10 seconds (portal 1.1.10).

## 1.8.0 (minor) - 2026-12-22 (CloudPOS hosted register, branch saas/plans)

Base 4496a13d3 (custom build 1.7.0). No migrations.

- The store policy "Disable new enrollment" is now **Off**: nobody is asked for a code, including employees who set up a method; methods are kept and work again when the policy is turned back on.
- One rule for "off" (store policy Off or the CloudPOS switch): no codes anywhere, no new setup, and Account security plus the store Security tab work with the password alone, so a lost method can be removed. The CloudPOS switch no longer hides these pages; the store tab and Account security say why 2-step is off. A sign-in that was waiting for a code when 2-step was turned off goes straight in.
- Reset employee verification asks whether to require setup at the next sign-in (unticked: 2-step is simply off for that employee).
- Account security gets "Forget remembered browsers": every browser remembered for the employee so far is asked again (the cookie now carries its issue time, compared with the latest `browsers_forgotten` security event; no migration).
- Hosted email codes send the shop id to the CloudPOS mail service, which caps codes per shop (portal 1.1.9).
- Session and CSRF cookies are `Secure` when the site runs on HTTPS (`FORCE_HTTPS` or an HTTPS request), as CloudPOS shops do.
- Test fixes: `ConfigTest` expected `app_rail.css?v=2` after the stylesheet moved to `?v=3`; the forged-cookie check in `AccountSecurityTest` could leave the cookie unchanged 1 time in 16.

## 1.7.0 (minor) - 2026-12-22 (CloudPOS hosted register, branch saas/plans)

Base 222426cf5 (custom build 1.6.0). No migrations.

- 2-step verification is asked once a day per browser: a verified browser gets an HttpOnly cookie, signed with the shop's encryption key and bound to the employee, the store's date, the password and the 2-step methods, that skips the check until midnight in the store's timezone. A new browser, another employee, the next day or a changed password or method is always asked. Each skipped check is logged as `trusted_browser`.
- CloudPOS can switch 2-step off for a shop (plan file `two_step: false`, admin console). Then sign-in never asks for it, whatever the store policy says, and the Security page, store Security tab and their endpoints are unavailable. Methods are kept.

## 1.6.0 (minor) - 2026-12-22 (CloudPOS hosted register, branch saas/plans)

Base e2959bdef (custom build 1.5.3). No migrations.

- 2-step email codes on hosted shops go through the store's own SMTP when it is set up (protocol SMTP, a server and a valid store email); otherwise, or when that send fails, they come from CloudPOS (no-reply@cloudpos.web.lk).
- Clearer send errors: a resend within one minute says so, and hosted shops no longer point employees at store email settings when CloudPOS mail fails (new keys `sendFailed` and `sendWait`).

## 1.5.3 (patch) - 2026-12-22 (CloudPOS hosted register, branch saas/plans)

Base 26d32a195 (custom build 1.5.2). No migrations.

- Browsers kept showing the old favicon: favicon links now carry ?v=2, an SVG favicon is added, /favicon.ico exists at the site root (was 404), and the 2-step setup, locked-shop, barcode sheet and purchase order pages link the favicon too.

## 1.5.2 (patch) - 2026-12-22 (CloudPOS hosted register, branch saas/plans)

Base eda9bedb7 (custom build 1.5.1). No migrations.

- New CloudPOS logo: browser tab icon (favicon.ico), home-screen icon for tablets and phones (apple-touch-icon.png), and the sign-in page logo for shops that have not uploaded their own. The "Open Source Point of Sale" footer is unchanged.
- The product is called CloudPOS instead of OSPOS in every language: page titles, the navbar and menu-rail brand (now the logo), the welcome message, settings and module descriptions, 2-step verification emails and the authenticator label, and the AI assistant. Footers (and the Open Source Point of Sale credit) are unchanged.

## 1.5.1 (patch) - 2026-12-22 (CloudPOS hosted register, branch saas/plans)

Base 30622c250 (custom build 1.5.0). No migrations.

- Empty purchase order and low-stock tables show a message instead of the raw language key (57edb0cb8).

## 1.5.0 (minor) - 2026-12-22 (CloudPOS hosted register, branch saas/plans)

Base b14caced7 (custom build 1.4.2). Two new migrations: CreatePurchaseOrders, CreateEmployeeSecurity.

- Low-stock alerts and purchase orders (0f3c371f9); administrators get the module, others by grant.
- Employee 2-step verification: authenticator app, emailed codes (sent through the CloudPOS portal) and recovery codes, with optional first-login setup (76054cf3f, 66b8d111d, 0771aca25, 23c9a2d46).
- Store 2-step policies in a dedicated admin Security settings page (99a55f347, 291c719a5).
- A policy can no longer lock out the administrator changing it, and Account security stays reachable (54c66578f).
- Menu icon for purchase orders.

## 1.4.2 (patch) - 2026-12-21 (CloudPOS hosted register, branch saas/plans)

Base 8b0f4675f (custom build 1.4.1).

- The user limit message says the owner is counted and where to see bigger plans (346c5d4d9).

## 1.4.1 (patch) - 2026-12-19 (CloudPOS hosted register, branch saas/plans)

Base 18182dc82 (custom build 1.4.0).

- Say "1 user" instead of "up to 1 users" in the trial banner and the user limit message (be73e05b9).

## 1.4.0 (minor) - 2026-12-19 (CloudPOS hosted register, branch saas/plans)

Base a7ce3f434 (custom build 1.3.0).

- Bill discounts on manual returns, a confirmation before a line change clears a bill discount, and one-click reapply (e98f14ad0).
- Keep the bill discount and payments when a line is saved unchanged or only its name, description or serial number changes (d4d587ecb).

## 1.3.0 (minor) - 2026-12-18 (CloudPOS hosted register, branch saas/plans)

Base 1d43cfbe6 (custom build 1.2.4).

- Honour CloudPOS admin console overrides: free forever, admin lock and account suspension ("paused" page), temporary unlock, deletion holds (no deletion date shown), and log refused new users for the admin console (2fd585c5e).

## 1.2.4 (patch) - 2026-12-18 (CloudPOS hosted register, branch saas/plans)

Base df738ecf6 (custom build 1.2.3).

- Settings: warn about unsaved changes only for real edits (browser autofill of secret fields no longer triggers "Leave site?"), and show Register/Appearance and Payments/Regional as separate field sets that open at the top (31a1bca35).

## 1.2.3 (patch) - 2026-12-18 (CloudPOS hosted register, branch saas/plans)

Base c820b7f19 (custom build 1.2.1). 1.2.2 was the CloudPOS plans image (`cloudpos-register:1.2.2-plans`), which kept the 1.2.1 footer.

- Upgrade CodeIgniter to 4.7.7 and define the routes it now protects (803505d1f).
- Enforce CloudPOS shop plans in the register: banner, lock, user limit (44f42d735).
- Open the configuration page when upload files are missing (f0b919fa7).

## 1.2.1 (patch) - 2026-12-15

Base 6660b9086 (custom build 1.2.0).

- Fix Christmas greeting control placement and follow the Christmas theme schedule (ee4139693).
## 1.2.0 (minor) - 2026-12-15

Base 8336b228a (custom build 1.1.0).

- fix(toolkit): ship binary images in build-migration candidates (08a4b9de6)
- Add Christmas greeting to home page (14b1aaf82)

## 1.1.0 (minor) - 2026-12-14

Base 309d78d1b (custom build 1.0.1).

- feat(ai-chat): bring your own AI provider key (99e0df910)

## 1.0.1 (patch) - 2026-12-14

Base 756859767 (custom build 1.0.0).

- fix: correct ported upstream fixes after test run (24cbd2c36)
- test: add DatabaseBootstrapTrait from upstream (946ca9760)
- fix(security): harden password change, method validation and filter exclusions (86b60ad87)
- fix(receivings): gate per-record endpoints behind reports_receivings grant (309c87934)
- fix(sales): prevent completing a suspended sale twice (add31c22c)
- fix(items): enforce stock-location authorization on Items read endpoints (b43f2120e)
- fix(items): enforce stock location authorization in postSaveInventory (835d1d91a)
- fix(i18n): add error_out_of_scope to every Employees language file (8fb34644a)
- fix(sales): require the items grant to change item number or description (b1bd12326)
- Employee: fix password reset email bypass in employee delete (#4850) (683ebae97)
- fix(config): reject spaces in valid_path_strict to prevent command injection (#4797) (3b571a99e)
- fix(sales): embed invoice_email.css in the work order PDF (#4835) (90bca138f)
- fix(reports): escape customer fields in Specific Customer report dropdown (#4816) (94365691e)
- fix(env): skip throttle provisioning when THROTTLE_KEY is set (#4810) (2845164dc)
- Fix home navigation for office-only employees (#4681) (#4744) (4d043d1af)
- fix: escape categories in item form dropdown (791b29f0e)
- fix: validate stock_destination in Receivings postChangeMode (#4803) (dae5a68ca)
