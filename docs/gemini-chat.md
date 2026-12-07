# Gemini AI chat

The AI chat is available from the home page to employees with the Configuration module permission. It has no access to OSPOS business data and cannot perform actions. Conversation history is kept in local browser storage for up to 24 hours, scoped by employee and shared by the page and floating chat. The browser removes expired exchanges while OSPOS is open or the next time it is opened; clearing browser storage also deletes them. Storage is limited to 50 exchanges. On shared devices, browser profiles are not a security boundary between OSPOS accounts. Recent messages are sent to Gemini with each request.

Configure a Gemini API key and an available model in the server environment (for example, the local, untracked .env file):

```ini
gemini.apiKey=YOUR_API_KEY
gemini.model=gemini-3.1-flash-lite
```

Confirm the selected model is available to your Google project and free tier. Do not commit the key. Google may use free-tier prompts and responses to improve its products; users should not enter confidential information. Requests are limited to 10 per employee per minute on each application server. The application server needs outbound HTTPS access to generativelanguage.googleapis.com.

## Application help

For questions about supported OSPOS features the employee is permitted to access, the server searches a fixed allowlist of application controllers, screen templates and English UI labels and sends a small selection of matching excerpts to Gemini. Language keys in the excerpts are replaced with the on-screen labels, and a note says whether each matched module is opened from the Home page or the Office menu for the current employee. The assistant is instructed to answer with plain, step-by-step instructions using on-screen names, without mentioning source files, code or permission identifiers. No user-selected file path is opened; environment files, logs, uploads and database contents are excluded. Navigation depends on permissions and settings, and an answer should be checked if the excerpts do not establish it. Source excerpts are subject to Gemini API data-use terms.

The initial lookup recognizes a fixed set of English feature terms and selected files; it does not cover every feature or guarantee an answer. The assistant must say when the excerpts do not establish a requested detail.

## Usage limits and feedback

Run the database migrations before enabling this version. Daily request limits default to 100 per employee and 1,000 per store and reset at midnight in the application server's timezone. Set `aiChat.dailyUserLimit` and `aiChat.dailyStoreLimit` in the server environment to positive integers to change them. Requests reserve a slot before contacting the service, including requests that later fail or are stopped in the browser. The existing per-minute limit still applies. Configure the same limits on every application server sharing the database.

Administrators can open `/ai_chat/usage` to see daily request totals, available token counts, and feedback totals. To display cost estimates, set `aiChat.inputPricePerMillion` and `aiChat.outputPricePerMillion` to the applicable non-negative prices per million tokens in the same currency. Estimates omit requests without usage metadata and may differ from the provider invoice. Reconfigure rates when pricing or model changes; the report applies the current rates to historical usage. This report stores request counts, token counts, employee identifiers, timestamps and feedback ratings, but not conversation text. Feedback is aggregate and cannot identify the content of an individual weak answer.
