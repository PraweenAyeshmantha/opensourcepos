# Gemini AI chat

The AI chat is available from the home page to employees with the Configuration module permission. It cannot perform actions, and it has no access to OSPOS business data unless an administrator switches on [business questions](#business-questions). Conversation history is kept in local browser storage for up to 24 hours, scoped by employee and shared by the page and floating chat. The browser removes expired exchanges while OSPOS is open or the next time it is opened; clearing browser storage also deletes them. Storage is limited to 50 exchanges. On shared devices, browser profiles are not a security boundary between OSPOS accounts. Recent messages are sent to Gemini with each request.

Configure a Gemini API key and an available model in the server environment (for example, the local, untracked .env file):

```ini
gemini.apiKey=YOUR_API_KEY
gemini.model=gemini-3.1-flash-lite
```

Confirm the selected model is available to your Google project and free tier. Do not commit the key. Google may use free-tier prompts and responses to improve its products; users should not enter confidential information. Requests are limited to 10 per employee per minute on each application server. The application server needs outbound HTTPS access to generativelanguage.googleapis.com.

## Application help

For questions about supported OSPOS features the employee is permitted to access, the server searches a fixed allowlist of application controllers, screen templates and English UI labels and sends a small selection of matching excerpts to Gemini. Language keys in the excerpts are replaced with the on-screen labels, and a note says whether each matched module is opened from the Home page or the Office menu for the current employee. The assistant is instructed to answer with plain, step-by-step instructions using on-screen names, without mentioning source files, code or permission identifiers. No user-selected file path is opened; environment files, logs, uploads and database contents are excluded. Navigation depends on permissions and settings, and an answer should be checked if the excerpts do not establish it. Source excerpts are subject to Gemini API data-use terms.

The initial lookup recognizes a fixed set of English feature terms and selected files; it does not cover every feature or guarantee an answer. The assistant must say when the excerpts do not establish a requested detail.

## Business questions

Off by default. When switched on, AI chat answers read-only questions such as "What were our sales this month?" from the existing reports.

### How to enable

1. Sign in as an administrator (an employee with every administrator module; other employees with access to Settings cannot switch it on).
2. Open Settings, then AI assistant, and choose the system default AI or "Your own API key". With the system default, the figures go to the AI account of whoever runs the server (on CloudPOS, the shared Gemini key).
3. Under "Business questions", choose "Answer from report data", read the notice and save.

Removing the key switches it off, and so does an employee who is not an administrator changing the provider or moving between the system default and an own key: the administrator agreed to one recipient. An own key that is not fully set up never sends figures to the system default. No database migration is needed; the choice is stored as `ai_chat_insights` in `app_config`.

### How it works

The model never writes SQL and has no database access. It can ask the server for the lookups below (`app/Libraries/BusinessInsights.php`), which run the existing report models:

| Lookup | Report | Permission |
| --- | --- | --- |
| `sales_summary` (optionally by day or month) | Transactions summary | `reports_sales` |
| `top_items` | Items summary | `reports_items` |
| `top_categories` | Categories summary | `reports_categories` |
| `sales_by_employee` | Employees summary | `reports_employees` |
| `sales_by_payment_type` | Payments summary | `reports_payments` |
| `low_stock_items` | Low inventory | `reports_inventory` |
| `customer_purchase_totals` | Customers summary | `reports_customers` |

Every lookup checks, on the server, that the employee has the Reports module and the permission above, and limits the figures to the stock locations granted to them under Sales (Items for low stock). An employee with no stock location gets no figures. This is stricter than the report screens, which offer "All" to everyone. The payments report cannot be split by location, so it is refused to employees who cannot see every location. When a lookup is refused, the assistant is told to say so.

Under each answer, OSPOS itself (not the model) shows the report, period, stock location and figures used, with a link to the same report. The wording of the answer comes from the model, so check the figures below it. The low inventory report always lists every location.

### Data sent to the provider

- The question and recent messages of the conversation, which may contain figures from earlier answers.
- The names, descriptions and parameters of the lookups, today's date and the store currency.
- The results of the lookups used: totals, tax, cost, profit, quantities and transaction counts; item, category, stock location and payment type names; stock and reorder levels.

Customers and employees are sent only as codes such as `CUST-12` and `EMP-3`; the browser replaces them with names. Their names, contact details, account numbers, sale comments, payment reference codes and gift card numbers are not sent, nor are passwords or keys. For this reason a person cannot be looked up by name. OSPOS cannot remove personal data that an employee types into a question, or that is part of an item, category, location or payment type name.

If the own key fails and the store chose to fall back to the system default AI, that AI receives only the latest question, without lookups or earlier answers. The answers, figures and names are kept in the browser's chat history for up to 24 hours, like the rest of the conversation; clear the conversation on shared devices.

### Limits

- At most 31 rows and 366 days per lookup, 31 days for a breakdown by day, and 6 lookups in at most 3 rounds per question.
- Every lookup counts as one request towards the per-minute limit and both daily limits, in addition to the question. A question with two lookups uses three requests. When a limit is reached during a question, the assistant answers with what it has.
- On the usage page, each lookup is a request with zero tokens; the tokens of all its provider requests are recorded with the question.
- Questions are recognized from English words, like the application help.

## Usage limits and feedback

Run the database migrations before enabling this version. Daily request limits default to 100 per employee and 1,000 per store and reset at midnight in the application server's timezone. Set `aiChat.dailyUserLimit` and `aiChat.dailyStoreLimit` in the server environment to positive integers to change them. Requests reserve a slot before contacting the service, including requests that later fail or are stopped in the browser. The existing per-minute limit still applies. Configure the same limits on every application server sharing the database.

Administrators can open `/ai_chat/usage` to see daily request totals, available token counts, and feedback totals. To display cost estimates, set `aiChat.inputPricePerMillion` and `aiChat.outputPricePerMillion` to the applicable non-negative prices per million tokens in the same currency. Estimates omit requests without usage metadata and may differ from the provider invoice. Reconfigure rates when pricing or model changes; the report applies the current rates to historical usage. This report stores request counts, token counts, employee identifiers, timestamps and feedback ratings, but not conversation text. Feedback is aggregate and cannot identify the content of an individual weak answer.
