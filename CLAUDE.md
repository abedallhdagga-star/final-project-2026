# CLAUDE.md — Jawwal Pay

## Project overview
- Repository: `abedallhdagga-star/jawwal-pay`
- Framework: Laravel `^13.17`
- Runtime: PHP `^8.3`
- Frontend build: Vite `^8`, Tailwind CSS `^4`
- JavaScript modules: ES modules (`"type": "module"`)
- Main folders: `app/`, `bootstrap/`, `config/`, `database/`, `public/`, `resources/`, `routes/`, `storage/`, `tests/`.
- Treat this as a payment-related application. Do not assume a payment provider, API contract, or business flow unless it is confirmed by the existing code or documentation.

## First steps
1. Read `AGENTS.md`, `README.md`, `.env.example`, `composer.json`, and `package.json`.
2. Inspect the relevant routes, controllers, models, migrations, services, views, and tests before editing.
3. Check the installed PHP and Composer versions:
   ```powershell
   php -v
   composer -V
   ```
4. Follow the repository's existing setup instructions. Typical commands:
   ```powershell
   composer install
   Copy-Item .env.example .env
   php artisan key:generate
   npm install
   php artisan migrate
   npm run build
   ```
   Do not overwrite an existing `.env` file.

## Development rules
- Preserve Laravel conventions and the current project architecture; do not introduce another framework.
- Make the smallest coherent change that solves the request.
- Reuse existing services, validation rules, policies, components, and naming conventions.
- Keep controllers thin; put reusable business logic in appropriate service/action classes when the project already follows that pattern.
- Add or update migrations, validation, authorization, and automated tests whenever behavior or data changes.
- Do not change dependencies or framework versions unless explicitly required.
- Keep UI changes consistent with the existing design and responsive behavior.
- Support Arabic and English where the existing UI supports localization. Preserve translation conventions and RTL/LTR behavior.

## Payment and security requirements
- Treat payment, wallet, transaction, and customer data as sensitive.
- Never expose, commit, or log secrets, API keys, access tokens, card data, or personal data.
- Never store raw card numbers or CVV. Use the payment provider's approved tokenization/hosted-payment flow if one exists.
- Verify payment status on the server using authenticated provider callbacks/API responses; never trust a browser redirect or client-submitted status as proof of payment.
- Make payment/financial operations idempotent and protect against duplicate callbacks or repeated submissions.
- Validate callback signatures, authorization, amounts, currency, transaction references, and state transitions according to the provider's documented contract.
- Use database transactions for related financial updates. Keep an auditable transaction history; do not silently rewrite completed financial records.
- Do not invent provider endpoints, credentials, webhook formats, or production behavior. If documentation or sandbox credentials are missing, ask before implementing the integration.
- Never run destructive database commands or alter production data without explicit approval.

## Verification before finishing
Run the most relevant checks available:
```powershell
php artisan test
npm run build
```
Also run focused tests for the changed feature. If a command cannot run because dependencies, credentials, or services are unavailable, report that clearly instead of claiming success.

## Working style
- Explain the plan briefly before substantial changes.
- Inspect before editing; avoid speculative rewrites.
- Keep changes focused and provide a concise summary of files changed, checks run, and any remaining risks.
- Ask one clear question when a required business rule or provider detail is unknown.
