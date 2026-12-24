# Customer loyalty points

Loyalty builds on the OSPOS customer rewards feature (Settings > Reward). It is off until a shop turns it on.
A customer needs a rewards package to earn points; 1 point pays for 1 unit of currency.

## How points move

| Event | Effect |
| --- | --- |
| Sale completed | Earns the package percentage of the amount paid, not counting the part paid with points |
| Paid with Reward Points | Takes the points; refused when the balance is too low |
| Sale suspended, quote, work order | Nothing. Points move once, when the sale is completed |
| Refund | Takes back points on the refunded amount, never below zero |
| Sale deleted | Returns the points spent and takes back the points earned, never below zero |

`customers.points` holds the balance and `loyalty_transactions` holds every change to it, with the balance after
the change, the sale and the employee. Change a balance only through `App\Models\LoyaltyTransaction::record()`.
The customer form shows the latest 50 changes on the Points History tab.

## Limits

- Sales completed before the upgrade have no history, so deleting one does not change points.
- A sale suspended with a payment before the upgrade already moved its points, and moves them again when completed.
- Editing a completed sale (its customer or payments) does not move points.

## Plan

**Phase 2: mobile number at the till**

- Each member is identified by a mobile number, stored in one normalised form (`077 123 4567` and `+94771234567`
  are the same member) and unique in the shop.
- The cashier types the number in the register, or the customer types it on a keypad on the customer display.
- An unknown number can be enrolled on the spot with the number alone; the name is optional.
- The customer display shows only a shortened name after a number is typed, because anyone can type a number.
- Earning and redeeming rules (points per amount, value of a point, minimum to redeem, maximum share of a bill),
  a default package for new members, and points on the receipt.

**Phase 3:** automatic tiers, expiry, promotions, manual adjustments and a report of outstanding points.

**Later: one-time code when redeeming.** Needs an SMS gateway. Redeeming should go through one check that can
later ask for the code. Until then a mobile number alone is enough to spend points, so a shop should be able to limit
redeeming to a cashier or require a manager approval.
