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

## 2. Permission Boundaries

Work operates under three explicit permission boundaries. A single user request may authorize multiple phases (e.g., implement, commit, and push), while a read-only request remains read-only.

| Boundary | Trigger Examples | Allowed | Prohibited |
| --- | --- | --- | --- |
| `READ_ONLY` | `Plan`, `review`, `audit`, `diagnose` | Read files, inspect Git/GitHub state, run read-only DB queries, propose plans or Issue drafts | Workspace edits, commits, branch creation, pushes, external Issue/PR mutations |
| `LOCAL_EXECUTION` | `Implement`, `fix`, `change`, `proceed` | Bounded edits to in-scope files, running tests, fixing in-scope failures, running the project formatter | `git commit`, `git push`, unrequested branches, PR creation, deployment, out-of-scope edits |
| `COMPLETION_AND_PUBLISH` | `Commit`, `Complete #NN`, `Publish #NN` | Create bounded local commit(s); push accepted work to `origin/main` (solo) or push branch + open PR with `Closes #NN` (concurrent) | Force-pushing, merging PRs without separate authorization, deploying, mutating unrelated Issues |

---

## 3. Human Gates

Stop and ask for confirmation before proceeding when an action involves:

1. A material product decision, authority conflict, or scope expansion.
2. External writes or isolation setup outside explicit authorization (creating/mutating Issues, creating branches/worktrees, pushing, opening PRs).
3. Destructive or hard-to-reverse operations.
4. Adding package dependencies, credentials, or cloud infrastructure costs.
5. Structural architecture pivots that contradict established domain boundaries.
6. Merging pull requests or deploying to production.

---

## 4. Git & GitHub Workflow

- **Solo / Clear Direct Work:** Work directly on `main` without creating extra branches, worktrees, or GitHub Issues unless requested.
- **Tracked Work (`#NN`):** Read the named GitHub Issue before editing. Keep scope bounded to that Issue.
  - **Concurrent work:** Use a dedicated branch and open a PR containing `Closes #NN` rather than pushing directly to `main`.
  - **GitHub Projects (`TALA Development`):** When GitHub lifecycle updates are authorized, use the standard statuses (`Todo` -> `In Progress` -> `Done`, or `Canceled` with rationale). Do not invent custom statuses or local shadow task queues.
- **Resumption after interruption:** Re-anchor from live Git state (`git status`, `git log`), the active Issue (if tracked), and recent context before making changes.

---

## 5. Verification & Human Acceptance

Automated checks and human acceptance serve different roles:

- **Developer / Agent Baseline (Required before handoff):**
  - **Code changes:** Run the project's configured formatter on changed files and run the narrowest set of affected tests to confirm the work is clean, regression-free, and ready for review.
  - **Documentation-only changes:** Verify relative links, anchors, and `git diff --check`; application servers and test suites are not required.
- **Human Final Verification (QA & Client):**
  - Green tests and formatters establish *technical readiness*, not final product acceptance.
  - Present what was changed, what checks ran, how to review/experience the change, and any known limitations so **humans (developers, QA, and clients)** can perform final verification and sign-off.
- **Multi-agent / Delegated Work:** If a developer or harness delegates work to subagents or parallel workers, keep local changes reviewed and verified before presenting consolidated results to the user.
