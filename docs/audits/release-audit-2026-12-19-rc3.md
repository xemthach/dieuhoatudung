# Release audit v1.33.26-rc.3

Base candidate `v1.33.26-rc.2` is `04c8dd32fe9bea72b294e11c2efdb98df421aeb6`.

This candidate adds the reviewed Dealer/AI/UI working-tree changes. The scope includes structured Dealer AI fact-check blocking, field validation, media capability checks and cleanup, directory filters, responsive Dealer cards, map shell and tests.

The candidate inherits FAQ, Dealer baseline, HVAC Bundle Builder, Quick Quote, migrations and release documentation from RC2. No Production data was modified.

Verification completed on this worktree. Full PHPUnit reports 998 cases with 996 passed and 2 conditional skips, with 5,354 assertions. The Dealer focused suite reports 44 passed and 197 assertions. Vite build passed. The RC2 Quick Quote, FAQ and HVAC gates remain in the parent candidate, and the Dealer browser suite is a required staging gate after this working-tree update.

Known operational limits remain. Provider-backed AI, PHP-FPM runtime, R2/CDN, queue worker heartbeat and remote schema parity require staging or Live checks.

The full test suite passed with the two existing conditional skips for operator-only fixtures. Candidate status is `READY_FOR_RELEASE_REVIEW` pending browser rerun on the final commit and staging checks.
