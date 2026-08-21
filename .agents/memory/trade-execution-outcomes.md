---
name: Trade execution outcomes
description: Training trades use live quotes with a bounded, auditable fill adjustment.
---

The trade flow keeps the live market quote as the base rate, then applies an explicit
bounded outcome adjustment and records that adjustment with the trade and ledger legs.

**Why:** The platform is used as a classroom sandbox where account balances are fictional,
but executions should still behave consistently and be explainable after the fact.

**How to apply:** Keep market data and normal account presentation unchanged; add outcome
controls through the existing trade flow and never bypass atomic balance updates.