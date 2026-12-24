# Manager approvals

A store can require a manager's approval before a cashier completes a sale with a large discount or a return. Every approval is written to an audit log.

## Turning it on

Approvals are off after the upgrade, and the register works exactly as before until an administrator turns them on in **Settings → Selling → Manager approvals**:

- **Use manager approvals** is the store's switch. Turning it off stops all prompts and keeps the rules below for later.
- **Discounts**: ask when the discount a cashier added is over a percentage of the sale, over an amount, or either. With both limits at 0, every added discount needs approval.
- **Returns**: never ask, ask for returns without a receipt, or ask for every return. An optional amount limits the rule to larger refunds.

Give the **Approve** permission (under Sales) to employees who may approve, and the **Approvals** permission (under Reports) to those who may read the log. The migration gives both to administrators.

## What counts

- Only discounts the cashier added count. Each line's discount is compared with what the register gives it by itself: the customer's discount, or the store default when the customer has none, or a running promotion when that is larger. Only the part above that counts. A bill discount always counts.
- Return lines (negative quantities) never count as discounts.
- A return line loaded from a receipt (`POS n`) is covered by that receipt up to its original quantity. More of the same item, a manually added return line, or a suspended return that is resumed counts as without a receipt.
- The rules apply to sales, returns and invoices when they are completed. Quotes, work orders and suspending a sale are not checked.

## Points payments

Using loyalty points has its own switch, **Settings → Reward → Ask a Manager When Points Are Used**, and works even while **Use manager approvals** is off. It uses the same dialog, permission and log (action `redeem`). See `docs/loyalty.md`.

## At the register

When a completed sale needs approval, nothing is saved and both registers show the **Manager approval needed** dialog listing the reasons. A manager enters their username and password, and optionally a reason; the sale then completes as usual. **Back to sale** keeps the cart.

- The approver must be an active employee with the Approve permission, and cannot be the cashier.
- An employee who has the Approve permission is not asked for their own sales; these are logged as **Completed by an approver**.
- Five attempts per cashier are allowed in five minutes. Every failed attempt is logged.
- Approval belongs to one completion request, so a cart changed afterwards is checked again.

## The log

**Reports → Detailed reports → Manager approvals** lists each approval with the time, sale number, action, outcome, cashier, approver, amount, details and reason, and can be searched and exported.

Rows are stored in the `approval_log` table. The application only adds rows; there is no edit or delete in the interface. Include the table in the store's backup and retention policy. Rolling back the migration drops the table, the two permissions and the settings.
