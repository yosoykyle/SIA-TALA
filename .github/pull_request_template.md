<!-- 
TALA PULL REQUEST TEMPLATE
Governed by AGENTS.md, CONTRIBUTING.md, and 00_Project_Documents/TALA-Development-Workflow.md.
-->

## Issue Linkage
<!-- 
MANDATORY: Link the owning GitHub Issue. 
Using "Closes #NN" ensures GitHub automatically links this PR to the issue, 
keeps it in "In Progress" during review, and moves it to "Done" in GitHub Projects upon merge.
-->
Closes #

## Change Classification
<!-- Select the classification that applies to this pull request: -->
- [ ] **Coordination-Derived Implementation Slice** (Native sub-issue from active coordination map)
- [ ] **Standalone Work** (Internal DX, tooling, documentation, or infrastructure)
- [ ] **Bug Fix / Defect Remediation** (Resolving a defect with regression test coverage)
- [ ] **Maintenance / Non-Functional** (Refactoring, dependency upgrades, cleanups)

## Summary of Changes
<!-- Provide a concise summary of what was accomplished in this PR. -->
- 

## Governing Specifications & Target Surfaces
<!-- Cite applicable governing specifications, requirements, and target surfaces or role views: -->
- **Governing Specification / Requirement**: [Link or cite relevant PRD, policy, or spec]
- **Target Surfaces / Role Views**: [Relevant screens, views, components, or IDs if applicable]
- **Architecture Boundaries**: [Relevant architecture specifications or integration boundaries]

## Pre-Merge Verification Checklist
<!-- All items must be completed before requesting review or human merge authorization: -->
- [ ] **Automated Tests**: Affected unit and feature tests pass (`php artisan test --compact`).
- [ ] **Code Formatting**: Code passes Laravel Pint (`vendor/bin/pint --dirty`).
- [ ] **UI / Browser Review**: Rendered interactions checked in browser if UI-bearing (ready for human QA).
- [ ] **Clean Diff**: Working tree is clean and diff contains only in-scope target files.
- [ ] **Branch Currency**: Branch is up-to-date with `origin/main`.

---

> [!IMPORTANT]
> ### 🛡️ Human Merge Gate
> Under [`00_Project_Documents/TALA-Development-Workflow.md`](00_Project_Documents/TALA-Development-Workflow.md), Pull Requests are **never auto-merged**.
> Even when CI checks pass, merging requires explicit human authorization and manual merge action.
> The linked issue and GitHub Project item remain **`In Progress`** until the PR is merged into `main`.
