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
