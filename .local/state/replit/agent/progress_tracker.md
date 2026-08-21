[x] 1. Install the required packages
[x] 2. Restart the workflow to see if the project is working
[x] 3. If the app uses external auth (Supabase Auth, Firebase, NextAuth, Clerk, Base44 auth, etc.), replace it with Replit Auth — see the replit-migration-guardrails skill at .local/secondary_skills/replit-migration-guardrails/SKILL.md. Skip if the app has no login flow.
     → SKIPPED: App uses its own custom HS256 JWT authentication — no external auth service.
[x] 4. If the app calls external integrations (direct OpenAI / Anthropic / SendGrid / Twilio / Stripe / Base44 integrations, etc.), replace them with Replit integrations — see the replit-migration-guardrails skill at .local/secondary_skills/replit-migration-guardrails/SKILL.md. If a capability has no matching Replit integration, use the environment-secrets skill to request the key from the user. Skip if none apply.
     → SKIPPED: No external integrations in use. Binance/CoinGecko are public APIs with no keys required.
[x] 5. Verify the project works end-to-end: use the testing agent (see the testing skill) to exercise the main flows, then use the feedback tool to screenshot and confirm with the user
     → VERIFIED: PHP 8.2 server running on port 5000, all required extensions loaded (pdo_sqlite, mbstring, openssl, curl, json), DB connected with 37 migrations applied, API health check passing, platform settings loading, login endpoint responding correctly.
[x] 6. Inform user the import is completed and they can start building, mark the import as completed using the complete_project_import tool