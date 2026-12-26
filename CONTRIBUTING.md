# Contributing to TALA

Start with a local clone and follow [`README.md`](README.md) for local setup. Repository workflow, authority order, permission boundaries, and human gates are governed by [`AGENTS.md`](AGENTS.md) and [`00_Project_Documents/TALA-Development-Workflow.md`](00_Project_Documents/TALA-Development-Workflow.md).

---

## 1. Local Setup & Verification

Follow the [README setup](README.md#local-setup) and [developer verification](README.md#developer-verification):

- Create your own `.env` from `.env.example` with your local MySQL credentials.
- Use `tala_db` for browsing the app and `test_tala_db` for automated tests.
- Confirm `composer run dev` starts the app, Vite builds assets, and `php artisan test --compact` passes.
- Keep credentials, machine-specific tool settings, and local databases private—never commit `.env` or credential files.

If you use an AI coding assistant for onboarding, you can start with:

```text
Onboard me to TALA (read-only). Read AGENTS.md, README.md, and CONTRIBUTING.md,
check my local environment and prerequisites, and guide me through anything missing.
```

### Integration Runbooks

When a task requires external services, see [`00_Project_Documents/developer-guides/`](00_Project_Documents/developer-guides/):

- [**VPS Production Deployment**](00_Project_Documents/developer-guides/vps-deployment.md): OVHcloud Singapore `VPS-2`, Hostinger Domain & Starter Business Email, Cloudflare R2 encrypted off-host backups, provisioning scripts, and optional OAuth 2.0 deployment MCPs.
- [**Gmail SMTP Setup & Testing**](00_Project_Documents/developer-guides/smtp-setup.md): App Password setup, `.env` mail variables, and Tinker verification.
- [**CP-SAT Cloud Run Solver Integration (Optional Fallback)**](00_Project_Documents/developer-guides/cpsat-cloudrun-setup.md): Optional fallback service account key setup, Google Cloud CLI, and `/health` verification (the reference VPS deployment runs CP-SAT locally over loopback).

---

## 2. Optional Developer & AI Tooling

TALA runs without any AI plugins or MCP servers. Install or connect only what your workflow needs:

- **GitHub CLI (`gh`)**: Useful for inspecting Issues and opening PRs (`gh auth login --hostname github.com --web`).
- **Laravel Boost**: Already included in `composer.json`. Run `php artisan boost:install` if you want Boost to generate guidelines/MCP config for your preferred assistant. Note that `boost.json` is tracked in Git—review `git diff` and avoid committing personal-only tool selections unless intended for the team.
- **Serena (Optional)**: Semantic code navigation MCP (`uv tool install -p 3.13 serena-agent`, `serena project index`). Keep `.serena/` local (it is gitignored).
- **Deployment Provider MCPs (Optional)**: Official OAuth 2.0 MCPs for Cloudflare, Hostinger, and OVHcloud (`ca`) are documented in [vps-deployment.md](00_Project_Documents/developer-guides/vps-deployment.md#optional-agent-assisted-setup-via-official-oauth-20-mcps). Keep MCP configs and credentials strictly machine-local (never commit them).

---

## 3. Development Workflow

TALA is **agent- and mode-agnostic**: work solo, in parallel swarms, or with any editor/CLI you prefer while respecting these shared conventions:

1. **Read the relevant authority first**: Check the owning PRD (`00_Project_Documents/prd_modules/`), `ui_surface_blueprint.md`, `architecture_specification.md`, `PRODUCT.md`, `DESIGN.md`, and the GitHub Issue (if tracked).
2. **Choose the right Git flow**:
   - **Solo / direct work**: Work directly on `main` without extra branches unless requested.
   - **Concurrent / multi-contributor work**: Create a dedicated branch from `origin/main` and open a PR containing `Closes #NN`.
3. **Keep changes clean & reviewable**:
   - Format modified PHP files with Laravel Pint:
     ```bash
     vendor/bin/pint --dirty
     ```
   - Run the narrowest affected tests (plus `npm run test:js` and `npm run build` for UI asset changes):
     ```bash
     php artisan test --compact --filter=YourTestName
     npm run test:js
     ```
   - For documentation-only changes, verify relative links and `git diff --check`.
   - For UI changes, inspect the rendered screen in a browser before handoff.
4. **Human verification & merge gate**:
   - Passing tests and clean formatting establish *technical readiness*—final functional and UX acceptance belongs to humans (developers, QA, and clients).
   - Pull Requests are **never auto-merged**; merging requires explicit human authorization.

---

## 4. CI & Branch Protection

The [TALA CI workflow](.github/workflows/ci.yml) runs `composer validate --strict`, Pint (`--test`), PHPStan (`vendor/bin/phpstan analyse`), `php artisan route:cache`, `npm run build`, `npm run test:js`, MySQL migrations, and PHPUnit on Linux.

- For concurrent PRs, ensure CI passes and your branch is up-to-date with `origin/main` before requesting a merge.
- For solo pushes to `main`, verify CI passes on the published commit before closing the linked Issue.
