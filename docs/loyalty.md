# Customer loyalty points

Loyalty builds on the OSPOS customer rewards feature (Settings > Reward). It is off until a shop turns it on.
A customer needs a rewards package to earn points.

## Rules

Each shop sets these in Settings > Reward. `App\Libraries\LoyaltyRules` does all the arithmetic.

| Setting (`app_config` key) | New shops | Shops that already used rewards |
| --- | --- | --- |
| Earning Points (`loyalty_earn_mode`) | `amount`: by amount spent, the same for every package | `package`: the percentage of the customer's package |
| Amount Spent for One Point (`loyalty_spend_per_point`) | 100 | 100, not used in `package` mode |
| Value of a Point (`loyalty_point_value`) | 1 | 1 |
| Fewest Points Used at a Time (`loyalty_redeem_min_points`) | 100 | 0 |
| Most of a Bill Points Can Pay (`loyalty_redeem_max_percent`) | 50 | 100 |
| Ask a Manager When Points Are Used (`loyalty_redeem_approval`) | on | off |
| Send the Customer a Code When Points Are Used (`loyalty_redeem_code`) | off | off |

- Points keep two decimals: a bill of 155 earns 1.55 points.
- The register offers what the balance, the rules and the bill allow. The cashier can type a smaller amount. The rules
  are checked again when the sale is completed, because the cart may have changed.
- The manager approval uses the dialog and log in `docs/manager-approvals.md`, but not its Use manager approvals switch.
- A refund can be given in points without these limits.
- Changing the value of a point changes what existing balances are worth.

## How points move

| Event | Effect |
| --- | --- |
| Sale completed | Earns points on the amount paid, not counting the part paid with points |
| Paid with Reward Points | Takes the points; refused when the balance is too low |
| Sale suspended, quote, work order | Nothing. Points move once, when the sale is completed |
| Refund | Takes back points on the refunded amount, never below zero |
| Customer changed on a completed sale | Moves the points it earned to the new customer. A customer added to a sale without one earns on it by today's rules |
| Payment added to a completed sale | Earns points on it |
| Points corrected by hand | Adds or takes them, with a reason; refused when the balance is too low |
| Sale deleted | Returns the points spent and takes back the points earned, never below zero |

`customers.points` holds the balance and `loyalty_transactions` holds every change to it, with the balance after
the change, the sale and the employee. Change a balance only through `App\Models\LoyaltyTransaction::record()`.
The customer form shows the latest 50 changes on the Points History tab.

## On receipts and invoices

A completed sale prints the points earned and used, and the balance after it (`partial/loyalty_points`, in every receipt
and invoice template, printed and emailed). A refund prints points taken back or refunded. The figures come from the
history (`LoyaltyTransaction::getSaleSummary()`), so a reprint shows the balance as it was then, not today's. After
the sale is given to another customer it shows theirs. Nothing is printed when the sale moved no points.

## Members and mobile numbers

- `customers.mobile` is the number a member is found by, kept as `+94771234567` and unique in the shop.
  `App\Libraries\MobileNumber` reads the ways people type it. Local forms are read as Sri Lankan mobiles; other
  countries need `+` or `00`.
- It follows the customer's phone number each time the customer is saved. When two customers share a phone number, the
  first keeps it and the form says so for the second.
- In the modern register the cashier types the number in the customer box and presses Enter (`sales/selectMember`).
  An unknown number can be added on the spot; the name is optional. Any cashier who can sell can add a member.
- Settings > Reward > Package for New Members is given to added members, and to customers without a package when their
  number is entered. Until a shop chooses one, new members earn nothing and the register says so.
- With Settings > Customer display > Let customers enter their mobile number on, the customer types it on a touch
  screen during a sale, or joins without a name. The display sends the number to the register, which answers through the
  same `sales/selectMember`. The keypad is not offered between sales, on returns or once a customer is on the sale. The
  display then shortens names (Nimal P.), because anyone can type a number. It takes Sri Lankan numbers only.
- The traditional register finds members in its customer search but cannot add one by number alone.

## Code when points are used

Settings → Reward → Send the Customer a Code When Points Are Used (`loyalty_redeem_code`, off by default). When a sale
paid with points is completed, the customer gets a 6-digit code and the register asks for it. `App\Libraries\RedeemCode`
does the work.

- The code goes by SMS and by email, whichever the shop set up under Email & SMS and the customer has. Email needs the
  shop's own SMTP server; the CloudPOS mail service is not used for customers.
- SMS uses the shop's own account at Text.lk or Notify.lk (`App\Libraries\Sms_lib`). Only those two addresses can be
  called, because a free address would let a shop make the server call its own network.
- A code is valid for five minutes, for one sale, one customer and at most the points it was asked for. A new one can be
  sent after a minute. Tries and messages are limited per customer and per employee.
- A correct code replaces the manager approval. The cashier can choose Ask a Manager Instead, and a manager is asked
  anyway when no code can be sent. An employee with the Approve permission then counts as the manager.
- Both ways are written to the approvals log (outcome `code` for a customer's code).
- An employee who can edit customers can change where a code goes, so limit that permission.

## Automatic tiers

Settings → Reward → Move Members Between Packages Automatically (`loyalty_tiers`, off by default). A package with an amount
in Spending to reach (`customers_packages.tier_spend`) is a tier; one without is only given by hand, and its members are
never moved. `App\Models\LoyaltyTier::review()` runs after a sale is completed, edited or deleted:

- Spending is what the member paid in the last 12 months, counted as for earning: without the part paid with points and
  less refunds. Sales from before the shop turned tiers on count too.
- The member gets the highest tier reached, or the lowest when none is, so they can also move down. This happens at
  their next sale, not on the day old spending drops out.
- The sale that reaches a tier earns at the old rate; the next one earns at the new rate.
- With Earning Points by amount, Points (%) is a bonus: 20 earns 20% more. By package, it is the rate itself, as before.
- Each change is a `tier` row in the points history. It moves no points.
- Settings need at least two different amounts, and the package for new members must be a tier.
- Choosing a tier by hand on the customer form lasts until the next sale. A refund takes back points at today's rate.

## Expiry

Settings → Reward → Months Without a Purchase Before Points Expire (`loyalty_expiry_months`, 0 = never, the default).
`App\Models\LoyaltyExpiry` takes the whole balance of a member who bought nothing for that long.

- The time runs from the last completed sale or the last change of points, whichever is later, so a correction by hand
  also starts it again.
- It never starts before `loyalty_expiry_from`: the day the shop turned expiry on, shortened it, or turned rewards on
  again. Members always get the full time after such a change.
- Shops have no scheduled jobs. The first page of the day that shows or uses points (register, customers, loyalty report)
  runs the check once (`loyalty_expiry_checked`). Points therefore go on the first working day after the last valid one.
- The date is shown on the Points History tab, and on receipts and invoices of sales that moved points. An `expire`
  row in the history records what was taken. Give points back with a correction.

## Double points

Settings → Reward → Double Points From and Until (`loyalty_double_from`, `loyalty_double_to`, empty = off). Every member
earns twice the points on those days, first and last included, on top of any tier bonus.

- `LoyaltyRules::multiplierOn()` decides by the day the sale is completed. The sale keeps the rate in
  `sales_reward_points.multiplier`, so the dates can be changed later without touching earlier sales.
- A refund by receipt takes back points at the rate of that sale. A refund without a receipt, or one that was suspended
  first, uses the rate of the day of the refund.
- An exchange for something dearer earns on the difference at the rate of the day.
- A payment or customer added later uses the rate of the day of the sale.
- The register shows Double Points next to the member, and the receipt shows Points Earned (Double).

## Extra points on chosen items

Items → Promotions takes **Extra loyalty points for each unit** beside the discount, for items or categories, with the
same optional dates. The field shows while rewards are on. Leave the discount empty to give points only.

- A promotion for the item itself goes before one for its category; the highest one counts, as with discounts.
- Extra points are added to the usual ones. Double points and tier bonuses do not multiply them, and they are given
  even when the bill is paid with points.
- Each sale line keeps its rate in `sales_items.bonus_points`. A return by receipt takes back that rate; one without a
  receipt uses the rate of the day.
- The modern register shows `+20 points` on the line, and the receipt shows Including Extra Points.

## Correcting points

With rewards on, an employee with the **Adjust Points** permission (`sales_adjust_points`, under Sales) can add or take
points on the Points History tab of a customer. A reason is required and stays in the history with the employee's name.
The permission sits under Sales because `Employee::has_module_grant()` closes a module to employees who hold only the
module itself as soon as it gets a first sub-permission, which would lock cashiers out of Customers.

## Outstanding points

**Reports → Detailed reports → Loyalty points** (`reports_loyalty`) lists every customer who holds points, what they are
worth at today's value of a point and when they last changed. The total is what the shop still owes its members.
Deleted customers are left out. Both permissions are given to administrators when the shop is upgraded.

## Limits

- Sales completed before the upgrade have no history, so deleting one does not change points.
- A sale suspended with a payment before the upgrade already moved its points, and moves them again when completed.
- Editing a completed sale does not take or return points spent. A points payment therefore cannot be added, changed or
  removed there, and a sale paid with points keeps its customer.
- When the customer of a sale is changed and the first one has already spent the points, only what is left moves.
- While rewards are off, editing a sale moves nothing.
- Points taken for a sale are returned as they were taken, even if the value of a point changed since.

## Plan

Phase 3 is done: corrections by hand and the report of outstanding points (1.14.0), automatic tiers (1.16.0), expiry
(1.17.0), double points (1.18.0), codes when points are used and extra points on items (1.21.0).
