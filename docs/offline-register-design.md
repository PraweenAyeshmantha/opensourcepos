# Offline register: design

Status: approved 2026-12-25. Stage 1 is live as custom build 1.20.0. Stage 2 is prepared as custom build 1.22.0, off by default. Stages 3 and 4 are not started. Based on register 1.19.0 (`f0a7af938`).

## What it does

When the internet or the server goes down, the cashier keeps selling on a simple offline screen in the same browser. Each sale is kept on that computer and sent to CloudPOS when the connection returns. Stock, reports and receipts then catch up.

The first version sells ordinary items for cash. Everything else waits for the connection.

## The four rules it is built on

1. **A sale the customer paid for is never lost or refused.** If something looks wrong when it arrives, it is saved as it happened and flagged for someone to check.
2. **A sale is never counted twice**, however often it is sent.
3. **What the customer paid is the truth.** A price changed during the outage does not change a finished sale.
4. **Being offline never gives a cashier more power** than being online: no price changes, except for items made for it, no discounts of their own, no refunds.

## What the cashier sees

1. The register notices it cannot reach the server and offers **Continue offline**. If the page itself will not load, the offline screen opens instead.
2. An orange bar says: "Offline. Prices from 10:42. 3 sales waiting to be sent." Items already in the cart are carried over.
3. Scan or search, change quantity, take cash, see the change due, print the receipt.
4. When the connection is back, the cashier finishes the current sale and goes back to the normal register. The button for this is always there: it checks the connection first, and asks before it drops an open sale. Waiting sales are sent in the background: "12 sales sent, 1 to check".
5. If the sign-in has ended meanwhile, the bar says "Sign in to send 12 sales". They stay on the computer until then.

### Available offline in the first version

| Works | Waits for the connection |
| --- | --- |
| All items: with and without stock tracking, serialized, amount entry, kits, one-off items, prices below zero | Selling gift cards |
| Barcode scan, search by name or number, barcodes with a weight or price inside | |
| Quantity changes, removing a line | Changing a price, cashier discounts, bill discount |
| The shop's default discount and running promotions | Customer discounts, loyalty points, customer lookup |
| Item taxes, cash rounding | Destination-based tax (offline is unavailable in those shops) |
| Cash | Card, cheque, gift card, points, due |
| Printed receipt | Emailed receipt, customer display |
| New sales | Returns, invoices, quotes, work orders, suspended sales, tables |

A customer can be added to the sale afterwards from **Sales**, which also gives their loyalty points.

## The parts that need care

### Receipt numbers

Sale numbers (`POS 517`) come from the database, so a computer that is offline cannot know the next one.

- Each computer gets a short code, and its offline receipts are numbered `T1-0001`, `T1-0002` and so on. Two computers can never print the same number.
- When the sale arrives it gets its normal `POS` number as well. **The offline number is kept for good**, because it is on the customer's receipt. Searching sales, or returning goods, accepts either number.
- `POS` numbers follow the order of arrival, so an offline sale from 10:50 may have a higher number than an online one from 11:30. The sale time is always the real one.
- Invoices need an unbroken sequence, so they are not made offline.

### Stock

- The server already changes stock by adding or subtracting, not by overwriting. Sales that arrive late from several computers therefore add up correctly.
- The offline screen shows the stock from its last update and does not stop a sale. The goods are in the customer's hand, and the online register also only warns.
- Two computers can both sell the last one. Stock then goes below zero and the sale is flagged.

### Never saving a sale twice

- Each sale gets a unique ID in the browser. The server stores that ID in the same database transaction as the sale, with a unique index. Sending it again returns the first answer.
- The browser deletes its copy only after the server confirms that exact ID.
- **The awkward case:** the cashier presses Complete online and the connection drops before the answer. Nobody knows whether it was saved. The online Complete button will therefore send an ID too. The offline screen then says "This sale may already be saved. Do not ring it up again", and asks the server when it is back. If it was not saved, the cashier can complete it from the copy.

### Money

The browser must reach the same total as the server, to the cent. Today that calculation exists only in PHP (`Sale_lib`, `Tax_lib`).

- The offline screen calculates in whole numbers, never floating point.
- PHP generates a large file of example carts with their totals; the browser code must match every one, in the automatic tests. A change on either side that breaks the match fails the build.
- The server recalculates each sale on arrival. If the totals differ, the sale is saved with what the customer paid, and flagged.
- Item prices use the online tax and rounding settings from the last update.

### Prices and tampering

A browser can be tampered with, so the server does not simply trust the price it receives. Each item in the price list carries a server signature covering the item, price, discount, tax and date. A sale returns those signatures, which proves the price is one CloudPOS really issued. A missing or wrong signature does not lose the sale; it flags it.

### Who is selling

- Sales belong to the employee who was signed in when the connection dropped. There is no sign-in or change of cashier offline in the first version.
- While online, the server gives the computer a signed offline pass for that employee. It lasts 24 hours and never beyond the date the shop's plan would lock.
- Sending needs a normal sign-in, but any employee with Sales may do it. The sale stays under the original cashier. This matters because a sign-in ends after 2 hours, and also when the shop's internet address changes, which often happens after an outage.
- Signing out while sales are waiting shows a warning and keeps them.

### Date and time

- The sale keeps the time it was made. **Reports for a past day can therefore change** after that day's sales arrive, and so can its cash-up. The cash-up page warns when this computer still has sales waiting.
- A wrong computer clock would put sales on the wrong day. The browser remembers the difference from the server's clock while online and corrects for it. Times in the future, or before the pass was issued, are replaced with the nearest possible time and flagged.

## What can still go wrong

| Risk | What reduces it |
| --- | --- |
| Someone clears the browser data, or the computer breaks, before sales are sent | The browser is asked to protect the data; a constant "waiting" count; **Save a copy** writes the waiting sales to a file that an administrator can load; the printed receipt lists the items. **This cannot be removed entirely.** |
| The offline screen was never prepared on that computer | It prepares itself while online. Settings lists each computer and when it was last ready |
| Prices are old | The bar shows their age. The price list refreshes every few minutes while online |
| The computer is stolen | It holds item names, prices and waiting sales. No cost prices, customers or passwords |
| Private or incognito windows | They forget everything when closed, so offline selling is refused there |

It works with Chrome and Edge on a computer or Android tablet first. Safari can delete stored data after a week without use, so iPads come later, after separate testing.

It also covers short server problems and our own updates, not only the shop's internet.

## Settings

- **Settings > Selling > Offline register**, off by default. An administrator turns it on, then approves each computer and gives it a name. A lost computer can be removed.
- **Sales > Offline sales** lists what arrived, with both numbers, the computer, the cashier and anything to check: price or tax differs, stock below zero, clock corrected. Needs a new permission, given to administrators.
- Turning the feature off stops new offline sales but still accepts the ones waiting.

## How it is built

- **Service worker** (new; the register has none today) serves one small offline page when a register page cannot load, or the server answers 502-504 or 520-524. It does not store normal register pages, so nobody sees old screens. A plan lock (403) or ended sign-in (401) is not treated as offline.
- **IndexedDB** in the browser holds the price list, the pass and the waiting sales. A lock stops two tabs from selling offline at once.
- **`Offline_sales` controller:** price list, pass, status of an ID, and receiving sales in small batches. Each sale is its own transaction, so one bad sale does not hold back the rest.
- **Saving** goes through the existing `Sale::save_value`, with two additions: the sale time (today always "now", also in the stock history) and the unique ID. Stock, taxes and reports keep one code path.
- **Tables:** `offline_devices` (name, code, token hash, last ready, removed) and `offline_sales` (unique ID, computer, offline number, sale, cashier, times, the sale as received, flags, who checked it). The unique ID of online sales is stored too.
- **Formats have a version number.** The server keeps accepting older ones, because a computer may send sales made before an update.
- **Both registers** get the "page will not load" fallback. Noticing the outage inside an open sale and carrying the cart over is for the modern register only.
- **Rollback:** the usual migration-row steps. Sales waiting on a computer stay there until the newer version is back, so check the waiting counts first.

## Building it in stages

Each stage is tested and approved before the next.

1. **Foundation, invisible to shops.** Sale IDs that prevent doubles, sale time, tables, receiving sales. Also fixes the "was it saved?" problem for online sales.
2. **Offline screen** for the first version above, tried in CloudPOS Test only.
3. **One real shop**, one computer, with the normal register as backup.
4. **Extras by need:** kits, card payments on a separate machine, change of cashier with a PIN, iPads.

### It is not released until these pass

- Pulling the network at every step of a sale, before and after Complete, gives exactly one sale.
- Sending the same batch twice, and from two tabs at once, gives one sale each.
- Every example cart matches to the cent, including tax included and added, promotions and cash rounding.
- 200 waiting sales are sent correctly after the browser was closed and the computer restarted.
- Two computers sell the same last item; stock and flags are right.
- The sign-in ended, the internet address changed, the shop was locked, or the register was updated during the outage: no sale is lost.
- Sales made before midnight and sent after it land on the right day.

## What stage 1 contains

- Migration `20261225120000_CreateOfflineSales`: column `sales.sale_uuid` (unique), tables `offline_devices` and `offline_sales`.
- **Online sales:** both registers send the open sale's ID with Complete. Completing it again shows the receipt of the saved sale. If the answer was lost, the register says "The last sale was saved as POS 517. Do not ring it up again." the next time it opens (`js/sale_check.js`).
- **Receiving:** `POST offline_sales/receive` with the header `X-Offline-Device` takes up to 50 sales. The format is described in `OfflineSaleReader`, and the signatures are made by `OfflineSigner`. Each computer has its own signing key.
- Each sale is answered with `saved`, `held` or `refused`. **Held** means it arrived but cannot be a sale yet, for example because an item does not exist; everything sent is kept, and sending it again tries again. Only `refused` (unknown format, no valid ID, too large) tells the computer to keep its copy.
- Offline receipt numbers work for returns.

## What stage 2 contains

- Migration `20261226020000_AddOfflineRegister`: settings `offline_enabled` and `offline_used`, permission `sales_offline` for administrators. Off by default.
- **Setting up a computer:** an administrator opens **Settings > Offline register** on that computer, names it and presses **Set up this computer**. That is also the approval. The computer keeps a secret that the server stores only as a hash.
- **Browser files** are all in `public/js/offline/`. Shops link the folders of `public` when they are created, so a new file directly in `public` would be missing in existing shops. For the same reason the service worker is served by `offline_sales/worker`, a route without a controller, so that the browser's own update checks never change the session.
  - `worker.js` opens the offline screen when `sales`, `home` or `login` cannot load, answers 502-504, 520-524 or 530, or takes longer than 12 seconds. Forms are never given up on, because one may be saving a sale.
  - `link.js` runs on normal pages: refreshes prices every 5 minutes, remembers the open sale, sends waiting sales, and warns when signing out.
  - `screen.*` is the offline screen, `money.js` the calculation, `store.js` the storage in the browser.
- After changing any of these files, set `OfflinePriceList::FILES_VERSION`; a test names the new value. Computers would keep the old files otherwise.
- **`OfflinePriceList`** makes the signed price list (up to 20,000 items). It is signed again at least every hour.
- **Totals:** `tests/JavaScript/offlineCarts.json` holds 420 carts calculated by PHP. `OfflineCartsTest` fails when PHP changes, `offlineMoney.test.cjs` when the browser differs.
- **Sales > Offline sales** lists what arrived, with **Mark as checked**, **Try again** for held sales, and **Load a saved copy**.

### All items and the new screen (1.23.0)

- **Serialized items** ask for the serial number. It may be left empty, like in the normal register.
- **Amount-entry items** ask for the amount. With a listed price the amount decides the quantity, as online. When that does not come out even, or there is no price, one piece is sold for the amount: `typed` in the sale. The server accepts that only for amount-entry items.
- **Kits** are listed with their parts, each with its own signed price and discount. `OfflinePriceListTest` compares them with what `Sale_lib` adds. The server saves the parts, as it does online. A kit with a deleted part cannot be sold offline.
- **One-off items** need the permission to add items, as online. The server creates the temporary item when the sale arrives, with the shop's default taxes.
- **Prices below zero** get no discount. A sale with a total below zero cannot be completed offline, because that is a refund.
- Typed prices and one-off items are shown under **Sales > Offline sales**, but are not something to check.

### Good to know

- A price inside a barcode comes from the shop's scale, so it is not signed. The sale sends the barcode as well, and the server reads it again.
- Packets with a price inside stay on separate lines, each with its own price, here and in the normal register.
- With several barcode formats, the one found closest to the start of the barcode counts, then the first in the settings. `Token_lib::parse_barcode()` and `money.js` do the same.
- The open sale is carried over in both registers. Lines with a changed price, their own discount or a bill discount are not; the screen names them.
- A sale keeps its ID when it is carried over. When it arrives, the normal register empties that cart instead of offering it a second time.
- Signing out removes the prices and the pass from the computer. After that, nobody can sell offline until somebody signs in.
- Promotions are those of the day the prices were fetched. A promotion that starts or ends at midnight is not noticed offline.
- The offline receipt is written by `js/offline/receipt.js` with the same HTML as `Views/sales/receipt_default.php` and `receipt_short.php`. `link.js` keeps the page's style sheets, the logo and the theme's fonts for it. **Change `receipt.js` together with those views:** `OfflineReceiptsTest` fails until `tests/JavaScript/offlineReceipts.json` is written again, and `offlineReceipt.test.cjs` then compares the two.
- Two things print differently on purpose: the number is the offline one, and an item that is in the sale loose and in a kit at another price stays on two lines.

## Decisions

1 to 4 were approved as recommended on 2026-12-25. Weighed-item barcodes were added to stage 2 the same day. The rest of 5 is open and is needed before stage 3.

1. **Payments: cash only at first?** Recommended. A card machine with its own connection could be recorded offline too, but if the payment later fails nobody notices, so it is better added after cash has proved itself.
2. **How long may a computer sell offline: 24 hours?** Recommended. Longer means older prices and more to lose if the computer breaks.
3. **Sell when the last known stock is zero?** Recommended: yes, and flag it.
4. **One cashier for each outage at first?** Recommended. If cashiers change shift during outages, the PIN should move into stage 2.
5. **Which shop is first, and on what?** It needs the number of registers, computer or tablet, and the browser.
