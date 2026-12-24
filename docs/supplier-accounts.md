# Supplier accounts and cheques

Tracks what the store owes each supplier, the payments made and the cheques they hold. Open it from Suppliers > Supplier accounts, or from the "You owe" amount in the supplier list.

## Access

Employees need **Suppliers** plus **payables** under it on their Permissions tab. The migration gives it to administrators only. The permission is called `supplier_payables`, not `suppliers_...`, because `Employee::has_module_grant` matches by prefix: an employee holding only the Suppliers grant would otherwise lose that module.

## How the balance changes

| Event | Effect on what you owe |
| --- | --- |
| Receiving completed with payment type **Due** | Goes up by the receiving total. A supplier must be selected |
| Return completed with **Due** | Goes down |
| Receiving moved to another supplier | Moves with it |
| Receiving deleted | Goes down again; the history stays |
| Payment recorded, or cancelled | Goes down, or back up |
| Cheque recorded | Goes down at once |
| Cheque cleared | No change |
| Cheque bounced or cancelled | Goes back up |
| Opening balance or correction | Up for a positive amount, down for a negative one; needs a note |

Entries are never changed or removed; every correction is a new entry with the employee and time. Payments, cheques and returns settle the oldest receiving first, which gives the "Unpaid receivings" list.

Receivings from before the feature was installed never count, even if edited later, because nobody recorded whether they were paid (`supplier_accounts_after_receiving` in `app_config` holds the last of them). Enter an opening balance for those suppliers.

## Cheques

To pay for goods with a post-dated cheque, complete the receiving with **Due**, then record the cheque on the supplier's account. A receiving completed with "Check" counts as paid and its cheque is not tracked.

A cheque is "Not cleared" until an employee marks it. "Cleared" can be undone. A bounced or cancelled cheque stays closed; record the replacement, which may reuse the number.

The Suppliers tile on the home page shows how many uncleared cheques are due within the reminder days (3 unless changed on the Cheques page) or past their date.

On CloudPOS the account owner is also emailed, at 08:00 shop time: once when a cheque enters the reminder days and once on its date. A cheque entered that day waits until the next morning. "Also email the CloudPOS account owner" on the Cheques page turns it off (`cheque_reminder_email` in `app_config`). The CloudPOS worker sends them (cloudpos-saas `local/chequeReminders.php`); it reads `supplier_cheques`, `suppliers` and those settings directly, so change both together.

## Limits

- Supplier payments are not taken off the cash drawer in Cashups.
- Reminder emails need CloudPOS. A self-hosted store sees reminders in the register only.
