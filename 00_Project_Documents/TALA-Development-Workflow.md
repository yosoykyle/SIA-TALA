# TALA Development Workflow

This document defines TALA's repository-level authority, permission boundaries, Git/GitHub conventions, and verification expectations. It is intentionally **agent- and mode-agnostic**: developers and assistants may work solo, in parallel swarms, or across any IDE/CLI harness as long as these repo invariants are respected.

---

## 1. Sources of Truth & Authority Order

Use the document that owns the question; do not duplicate rules across files:

| Domain | Authoritative Source |
| --- | --- |
| Product vision & personas | [`PRODUCT.md`](../PRODUCT.md) |
| Visual system & tokens | [`DESIGN.md`](../DESIGN.md) |
| Product behavior, fields, business rules | [`prd_modules/00–06`](prd_modules/README.md) |
| Role surfaces, navigation, UI mapping | [`ui_surface_blueprint.md`](ui_surface_blueprint.md) |
| System, security, integration boundaries | [`architecture_specification.md`](architecture_specification.md) |
| Task scope & live status (tracked work) | GitHub Issues (`TALA Development` project is a view, not a separate database) |
| Implementation reality | Passing tests, live codebase, and active database schema |
| Repository workflow & gates | This document and [`AGENTS.md`](../AGENTS.md) |

**Conflict rule:** If canonical documentation conflicts with proven, passing code or another authority, stop and report the conflict before modifying working code.

**Historical & evidence directories** (`archive/`, `business-evidence/`, `design-evidence/`, `prd_modules/_legacy/`, `research paper/`) provide context only and never override canonical authority.

---

## 2. Start-of-Session Onboarding (Harness-Agnostic)

Developers switch between agent harnesses (Antigravity, Codex, Claude Code, Cursor, or CLI). Anchor every session identically using capabilities rather than tool-specific rituals:

1. **Read authority pointers:** Read [`AGENTS.md`](../AGENTS.md), this document, and `.ai/rules/index.md` (when present) before planning or editing.
2. **Check live repo & team state:** Run `git fetch origin`, `git status -sb`, `git log -5 --oneline`, `gh issue list --state open`, and `gh pr list --state open` to spot active teammate work, open PRs, and Issue ownership boundaries.
3. **Activate available harness tools:** Enable semantic code search, framework docs, and relevant domain skills available in the active harness (e.g., Serena, Laravel Boost, project skills); fall back cleanly to standard CLI tools when a harness does not expose them.
4. **Align ambiguity upfront:** When a task has material product, authority, or architecture forks, surface them cleanly (e.g., via interactive Q&A / `/grill-me`) before mutating files.

---

## 3. Permission Boundaries

Work operates under three explicit permission boundaries. A single user request may authorize multiple phases (e.g., implement, commit, and push), while a read-only request remains read-only.

| Boundary | Trigger Examples | Allowed | Prohibited |
| --- | --- | --- | --- |
| `READ_ONLY` | `Plan`, `review`, `audit`, `diagnose` | Read files, inspect Git/GitHub state, run read-only DB queries, propose plans or Issue drafts | Workspace edits, commits, branch creation, pushes, external Issue/PR mutations |
| `LOCAL_EXECUTION` | `Implement`, `fix`, `change`, `proceed` | Bounded edits to in-scope files, running tests, fixing in-scope failures, running the project formatter | `git commit`, `git push`, unrequested branches, PR creation, deployment, out-of-scope edits |
| `COMPLETION_AND_PUBLISH` | `Commit`, `Complete #NN`, `Publish #NN` | Create bounded local commit(s); push accepted work to `origin/main` (solo) or push branch + open PR with `Closes #NN` (concurrent) | Force-pushing, merging PRs without separate authorization, deploying, mutating unrelated Issues |

---

## 4. Human Gates

Stop and ask for confirmation before proceeding when an action involves:

1. A material product decision, authority conflict, or scope expansion.
2. External writes or isolation setup outside explicit authorization (creating/mutating Issues, creating branches/worktrees, pushing, opening PRs).
3. Destructive or hard-to-reverse operations.
4. Adding package dependencies, credentials, or cloud infrastructure costs.
5. Structural architecture pivots that contradict established domain boundaries.
6. Merging pull requests or deploying to production.

---

## 5. Git & GitHub Workflow

Decide between direct `main` work and a branch + PR using live repo state (`git fetch origin` + `gh pr list --state open`), not guesswork:

- **Solo Mode (Direct on `main`):** When no open teammate PR or active remote branch overlaps the target scope and the developer authorizes working on `main`, work directly on `main` without creating extra branches, worktrees, or shadow Issues.
- **Concurrent Mode (Branch + PR):** When another developer has an open PR or active branch overlapping scope (or when the developer requests PR review), use a dedicated branch and open a PR containing `Closes #NN` rather than pushing directly to `main`.
- **Tracked Work (`#NN`):** Read the named GitHub Issue before editing and keep scope bounded to that Issue.
  - **GitHub Projects (`TALA Development`):** When GitHub lifecycle updates are authorized, use the standard statuses (`Todo` -> `In Progress` -> `Done`, or `Canceled` with rationale). Do not invent custom statuses or local shadow task queues.
- **Resumption after interruption:** Re-anchor from live Git state (`git status`, `git log`), active Issues/PRs, and recent context before making changes.

---

## 6. Verification, Pre-Push Gate & Human Acceptance

Automated checks, pre-push review, and human acceptance serve distinct roles:

- **Developer / Agent Baseline (Required before commit/push):**
  - **Code changes (Fast Local + Single Full CI Gate):** Locally, run `vendor/bin/pint --dirty --format agent` (dirty-only — do not run slow full-repo `pint --test` locally), **targeted affected PHPUnit test files** (`php artisan test --compact <affected-files>`), CI runtime parity checks (check `.github/workflows/ci.yml` target PHP/Node versions, e.g., PHP 8.2 in CI even if local PHP is newer), `npm run build` and `npm run test:js` whenever CSS/JS/Blade assets change, and confirm LF line endings via `git diff --check`. Do **not** run the full local PHPUnit suite before pushing (avoiding duplicate 8–10 minute local runs); let GitHub Actions CI (`ci.yml`) execute the single authoritative full-suite pass, and monitor CI until green (fixing any CI-caught regressions locally, verifying only the failing file(s), and re-pushing).
  - **Documentation-only changes:** Verify relative links, anchors, and `git diff --check`; application servers and test suites are not required.
  - **Pre-push diff & live smoke check:** Perform a concise diff sanity/security review before committing, plus a Light/Dark browser smoke check for UI/UX changes when the active harness provides browser tooling (note explicitly if skipped).
- **Escalate-Only Pause vs. Autonomous Publish:**
  - When publishing was explicitly authorized, key decisions are already aligned, and all baseline checks pass cleanly, proceed to commit, push, Issue update, and CI monitoring without unnecessary friction.
  - Pause before committing/pushing **only** if an unexpected regression, unresolved trade-off, scope expansion, or visual/UX judgment call surfaced during execution.
- **Human Final Verification (QA & Client):**
  - Green tests, formatters, and CI establish *technical readiness*, not final product acceptance.
  - End handoffs with what changed, what checks/CI ran, a concise **how to spot-check** guide, and any known limitations so **humans (developers, QA, and clients)** can perform final verification and sign-off.
- **Multi-agent / Delegated Work:** When delegating to subagents or parallel swarms, assign disjoint file ownership, review consolidated diffs, and verify the integrated baseline before handoff or publish.
