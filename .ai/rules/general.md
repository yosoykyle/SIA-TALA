---
paths:
  - '**'
---

# General

- **Workflow & permissions:** Follow `AGENTS.md` and `00_Project_Documents/TALA-Development-Workflow.md` for authority order, permission boundaries, Git/GitHub rules, and human gates.
- **UI & Design:** `PRODUCT.md` and `DESIGN.md` (managed via the `impeccable` skill when available) hold product and visual system context; `00_Project_Documents/ui_surface_blueprint.md` owns role/UI mapping.
- **Verification:** Run the project formatter and affected tests to reach a clean, reviewable baseline. Final functional and UX acceptance belongs to humans (developers, QA, and clients).
- **SPA Links & Redirects:** Use `\Filament\Support\generate_href_html($url)` on internal Filament `<a>` links and pass `navigate: FilamentView::hasSpaMode($url)` on same-panel Livewire `$this->redirect(...)` calls (never forcing `navigate: true` across panel/public/auth/print/download boundaries).
- **In-Page Livewire Controls:** Use `wire:click.prevent` (with `:spa-mode="false"` when keeping `href`), `#[Url(..., history: true)]`, Livewire v4 `[data-loading]` origin feedback, and `aria-busy` target pending states for same-page KPI, filter, and tab controls.
- **Keep Boost blocks untouched:** Leave `<laravel-boost-guidelines>` blocks to Laravel Boost; keep TALA-specific rules in `00_Project_Documents/TALA-Development-Workflow.md` and `<TALA_WORKFLOW>` in `AGENTS.md`.
