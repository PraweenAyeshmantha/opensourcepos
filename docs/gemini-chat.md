# Gemini AI chat

The AI chat is available from the home page to employees with the Configuration module permission. It has no access to OSPOS business data and cannot perform actions. Conversation history is kept in local browser storage for up to 24 hours, scoped by employee and shared by the page and floating chat. The browser removes expired exchanges while OSPOS is open or the next time it is opened; clearing browser storage also deletes them. Storage is limited to 50 exchanges. On shared devices, browser profiles are not a security boundary between OSPOS accounts. Recent messages are sent to Gemini with each request.

Configure a Gemini API key and an available model in the server environment (for example, the local, untracked .env file):

```ini
gemini.apiKey=YOUR_API_KEY
gemini.model=gemini-3.1-flash-lite
```

Confirm the selected model is available to your Google project and free tier. Do not commit the key. Google may use free-tier prompts and responses to improve its products; users should not enter confidential information. Requests are limited to 10 per employee per minute on each application server. The application server needs outbound HTTPS access to generativelanguage.googleapis.com.
