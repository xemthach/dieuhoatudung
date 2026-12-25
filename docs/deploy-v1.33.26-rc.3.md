# Runbook v1.33.26-rc.3

Candidate is based on RC2 and contains Dealer/AI/UI changes. Use the same backup, restore, staging and guarded deploy sequence as `docs/deploy-v1.33.26-rc.2.md`.

Before release review, verify the candidate SHA, migration status, lockfiles, Vite manifest and full test/browser matrix. Test Dealer onboarding, Dealer AI draft blocking, media generation failure codes, directory filters, responsive cards, map rendering, Product #739, Product Edit #650, Quote, JSON-LD, Merchant feed, Business Edit and Product Transfer V2.

Production update remains gated by database/storage backup, restore rehearsal, worker drain, maintenance mode, `deploy.sh --check`, `deploy.sh --apply`, read-only smoke checks and a fresh worker heartbeat.
