# Behaviour

How the register responds to the cashier. These rules are part of the design, as binding as the colours. Every new screen or control must keep them.

## Rule 1 — focus returns to the item search

**On desktop** (a mouse or trackpad, `pointer: fine`), focus goes back to the item search (`#item`) whenever the cashier finishes an action on the cart screen:

- an item is added, changed or removed
- a dialog closes: line editor, bill discount, new customer, suspended sales, shortcuts
- a menu closes: mode, location, table, ⋯
- a category chip or Load more is tapped
- **Back to cart** is pressed
- the register redraws after any server response.

Text already in the search box is selected when it gets focus, so the next scan replaces it instead of being appended to it.

**On touch devices** (`pointer: coarse`), the search is **not** focused automatically, so the on-screen keyboard stays closed. Scanning still works because of the next rule.

**Keystrokes outside a text field go to the search.** On the cart screen, a printable key pressed while no input, textarea, select or editable element has focus moves focus to the search, and the key lands there. A barcode reader therefore works with nothing focused, on any device. Typing into another field (customer search, amount, comment, a dialog) is never taken over.

**A scan in progress survives a redraw.** If the cart redraws while the search holds text, the text is kept, and focus is kept if the search had it.

**On the checkout screen,** focus goes to the amount field instead, on desktop only. The search is not on screen there.

## Rule 2 — scans and typed searches

A scan is the barcode's characters followed by Enter. Typing a term and pressing Enter behaves the same way.

| Result | What happens |
| --- | --- |
| **Exactly one item matches** | It is added to the cart at once. The search clears. |
| **Several items match** (for example two items share a barcode, or a word matches several names) | Nothing is added and no dialog opens. The term stays in the search. Touch: the product grid below shows only the matches. Scanner: the suggestion list opens under the field. The cashier picks one, by tile tap, by ↑/↓ and Enter, or by mouse, and it is added. The search and the filter then clear. |
| **Nothing matches** | The term goes to the backend unchanged, so kit numbers (`KIT 12`), receipt numbers in return mode, price- or weight-embedded barcodes and item ids still work. If the backend can't add it, the usual error message shows. |

- **Multiplier:** `3*` before a scan or a term adds 3. If the term then matches several items, the multiplier is kept for the item the cashier picks.
- **Search order:** matches come back best first: an exact name or item number, then names starting with the term, names with a word starting with it, item numbers starting with it, then any other match. Pinned items get no priority while a term is typed; they lead the grid only when the search is empty.
- **Typing in the touch layout:** typing in the search filters the grid 250ms after the last key. A scan finishes long before that, and pressing Enter cancels the pending filter.
- **Explicit picks are final:** a tile tap or a chosen suggestion adds exactly that item (`selected_item_id`). It is never asked about again.
- **Queued scans:** scans that arrive while a request is running wait in a queue and are added in order. None are dropped.

The touch layout has no item-selection dialog. If the sale-item editor setting is on, the item editor dialog opens after the item is identified, as before.

## Keyboard

| Key | Action |
| --- | --- |
| F1 | Focus and select the item search |
| F2 | Customer search |
| F3 | New customer |
| F4 | Bill discount |
| F6 | Suspend sale |
| F7 | Suspended sales |
| F8 | Cancel sale (asks first) |
| F9 | Comment (opens checkout at the comment field) |
| F12 | Pay: open checkout; on checkout, complete the sale |
| ↑ / ↓ | Select a cart line (from the empty search or the lines table) |
| Enter or Q | Edit the selected line's quantity |
| D | Edit the selected line's discount |
| Del | Remove the selected line |
| Esc | On checkout: back to cart. Otherwise the configured cancel shortcut. |

The Alt shortcuts configured in OSPOS keep working on top of these. The scanner layout shows the F-keys in its footer strip. The touch layout shows the F1 hint in the search box and lists everything under ⋯ → Shortcuts.

## Members by mobile number

- Typing a whole mobile number in the customer search and pressing Enter puts that member on the sale. Spaces and `+94` do not matter. A suggestion picked with ↑/↓ or the mouse still wins.
- With rewards on, an unknown number opens the **Add member** dialog: the number is fixed, the name is optional, and Enter adds the member and puts them on the sale. With rewards off it shows a message.
- Changing the customer removes a Reward Points payment, because the points belong to the previous customer.
- The **Reward Points** tile shows, and fills in, the most that points can pay on this bill. When that is nothing it shows the customer's points, and adding the payment says why.

## Cart lines

- **Touch:** tapping a line opens the line editor. The −/+ stepper changes quantity directly; it is disabled for serialized items.
- **Scanner:** click or ↑/↓ selects a line. Double-click, Enter or Q opens the editor.
- The line just added gets `pm-line-new`. With `3*`, the label "just scanned" is added to its sub line once.
- In the line editor, the bill discount and the sale-item editor, a field's whole value is selected when it is entered by click, tap or Tab, so typing replaces it. A second click inside a field that already has focus places the caret as usual.
- The line editor covers name, price (read-only without the change-price permission), quantity, discount and type, total for amount-entry items, description, serial number, and item number for temporary items. It also has a Remove item button.
- **Bill discount guard:** when an entered bill discount is on the sale, changing a line's price, quantity, discount or amount, stepping its quantity, or removing it first asks "This change clears the bill discount and payments. Continue?". Cancel sends nothing and keeps the cart, the discount and the payments. Name and description edits do not ask. After a confirmed change, a **Reapply** button under the totals applies the same setting again in one click. Lines restored from a receipt keep their own allocation and never ask; the backend only accepts a smaller return quantity for them.
- **Bill discount availability:** F4 and the Bill discount button are disabled for a receipt-based return and for a cart that mixes sale and return lines; a note under the totals says why. A manual return can take a bill discount.

## Checkout

- **Opening it:** Charge or F12 opens checkout. The cart and its totals stay on the server; checkout is a second view of the same register, not a new page.
- **Method tiles:** each shows its hint, such as the amount, "Payment Reference Code", "Customer (Required)" or "Points Available N". Picking a method fills the amount with what is due for that method.
  - Reference-code methods show a reference field.
  - Gift card turns the amount field into a gift-card search.
- **Keypad:** in cents mode, typing 1 2 3 4 gives 12.34. ⌫ deletes the last digit. 00 adds two zeros.
- **Quick amounts:** **Exact**, plus up to three round amounts above the due, from steps of 1, 2 and 5 × 10ⁿ. When cash exceeds the due, a green **Change to give** box shows the difference.
- **Paying:** **Add Payment** posts the payment and keeps checkout open. **Complete** adds the pending payment if there is one, then completes the sale. Complete is enabled only when the backend would accept it.
- **Payments list:** shows each payment with a remove button, plus a greyed "(pending)" row for the amount in the field.

## Busy and errors

While a request is running, the register gets `is-busy`: the cursor shows progress and the screens ignore pointer input. Scans queue as described above. If a response can't be applied, the register reloads itself from the server, so the screen always matches the backend. Messages from the backend appear as notifications at the top of the screen.
