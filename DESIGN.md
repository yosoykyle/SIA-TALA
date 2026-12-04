---
name: Servitech Institute Asia — TALA
description: School-first academic operations with pure neutral Zinc surfaces, Servitech green-led actions and links, warm gold accents, and institutional crimson destructive states (zero blue shades)
colors:
  primary: '#2f7d3b'
  primary-deep: '#256331'
  primary-dark-anchor: '#6bc47c'
  on-primary: '#ffffff'
  link: '#1f5f2c'
  dark-link: '#6bc47c'
  focus: '#a16207'
  canvas: '#f4f4f5'
  chrome: '#ececee'
  surface: '#ffffff'
  sunken: '#f4f4f5'
  overlay: '#ffffff'
  ink: '#18181b'
  muted: '#52525c'
  boundary: '#71717b'
  dark-canvas: '#111215'
  dark-chrome: '#16171b'
  dark-surface: '#1b1c20'
  dark-surface-raised: '#222328'
  dark-sunken: '#15161a'
  dark-overlay: '#24252b'
  dark-ink: '#e4e4e7'
  dark-muted: '#a1a1aa'
  dark-boundary: '#6b6e78'
  dark-focus: '#eab308'
typography:
  body:
    fontFamily: "'Inter Variable', Inter, system-ui, sans-serif"
    fontSize: '1rem'
  label:
    fontFamily: "'Inter Variable', Inter, system-ui, sans-serif"
    fontSize: '0.875rem'
  caption:
    fontFamily: "'Inter Variable', Inter, system-ui, sans-serif"
    fontSize: '0.75rem'
  title:
    fontFamily: "'Inter Variable', Inter, system-ui, sans-serif"
    fontSize: 'clamp(1.5rem, 1.2rem + 1vw, 1.875rem)'
    fontWeight: 700
    lineHeight: 1.25
  section:
    fontFamily: "'Inter Variable', Inter, system-ui, sans-serif"
    fontSize: '1.125rem'
    fontWeight: 600
    lineHeight: 1.3
rounded:
  compact: '6px'
  control: '8px'
  surface: '12px'
components:
  button-primary:
    backgroundColor: '{colors.primary-deep}'
    textColor: '{colors.on-primary}'
    rounded: '{rounded.control}'
  input:
    rounded: '{rounded.control}'
  card:
    backgroundColor: '{colors.surface}'
    rounded: '{rounded.surface}'
---

# Design System: Servitech Institute Asia — TALA

<!-- impeccable:design-map -->
Name: Servitech Institute Asia — TALA
Colors: primary: primary #2f7d3b; neutral: canvas #f4f4f5; warning-accent: focus #a16207; danger: danger #b91c1c
Fonts: Inter Variable (body, label, caption, title, section)
Radius: compact 6px, control 8px, surface 12px
North Star: "Clear Institutional Operations"
Rules:
- The Control Meaning Rule. Primary commands and affirmative submissions use native green; Cancel or Close that exits without applying work uses neutral gray.
- Alternating neutral surface tiers and card surface rule. Outer cards—including filter/scope cards such as `x-record-scope-bar` and `x-record-collection-controls`—keep a continuous raised `--tala-surface` body with hairline dividers (`border-block-start: 1px solid var(--tala-edge)`).
- Canonical Profile Card (`<x-record-identity>`). The shared `<x-record-identity>` profile card style (initials/photo, name, institutional identity pill, subtle Servitech green surface accent, and crisp paper-plane geometry) is the canonical Paper-Plane Sheet / Identity Card motif across the system (reused across Student Hub Overview, Class Schedule, Users & Access modals/profiles, Profile ID cards, and the Applicant status page).
- Shared status, progress, document and date parts (#94). Before adding page-specific markup, reuse: `<x-servitech-task-state>` for the one state card that leads a page (`servitech-task-state--lead` for the larger opening size; tones `attention`, `blocked` and `success`; optional `badge`/`badge-color`, `note`/`note-label`, `details` slot, and `$footer` sunken action band via `.tala-card__footer`); `<x-progress-steps>` for any multi-stage record (vertical on phones, a horizontal track from 48rem; Done/current/Not yet/Stopped with an icon per step); `<x-document-tile>` for a document with its result word, optional note and an action slot such as the shared document viewer (`in-person` marks the on-site variant while keeping the same solid border as uploaded tiles per #119; `.tala-doc-tiles` uses `container-type: inline-size` to stack `.tala-doc-tile__action` cleanly below `32rem`); `<x-public-date-leaf>` with `calendar-leaf--compact` and `month-format="M"` for dates inside panels (including Accounting `ViewFeePlan` due dates); `<x-record-history>` with `<x-record-history-item>` (`heading-tag` optional) for activity timelines. Private documents open in the shared document viewer sheet (`App\Support\AdmissionEvidenceViewer` for admissions copies; `Download copy` sits on the same right-aligned modal footer line as `Close` so the preview gets maximum vertical space, using neutral `color="gray" outlined`), never a new tab. Application references inside panels use `<x-application-reference filament>` with the native slim `size="sm"` outlined `Copy` button (`2.75rem` touch floor scoped to mobile / coarse pointers), paired horizontally beside the reference on wide Receipt strips. All authenticated workspaces (Applicant, Student, Accounting `Payment channels`) expand to universal `Width::Full` and share the system `--tala-section-gap` / `--tala-card-gap` / `--tala-card-pad` tokens, using responsive 2-column grids (`align-items: start`) and `65ch`–`70ch` prose limits instead of outer `.fi-main`/`.fi-page` width caps; multi-step wizards render uncontained raised `.tala-form-card` / `.tala-evidence-card` cards directly on the canvas with borderless hairline-divided review rows (full-width Email/Address), a sunken action bar, and zero nested outer sheet. Applicant-facing pages omit version numbers (`Latest submission`, `Original submission`, `Earlier submission`, formatted dates, `Latest`/`Earlier` badges, `Copies received`). On mobile (`<= 40rem`) across `.fi-panel-applicant` and `.fi-panel-student`, action buttons in page headers (`View receipt`, etc.), card footers, task-state cards, empty states, document tiles, and modals span full width (`min-block-size: 2.75rem`).
- Unified Raised-Card Status & Advisory Callout. Status and advisory callouts (`.tala-warning-banner`, `<x-servitech-task-state>`, `<x-setup-findings>`, `.tala-advisory-card`, `.tala-access-alert--warning`, `.tala-access-alert--info`, etc.) use a clean raised Neutral Zinc `--tala-surface` card with a `1px solid var(--tala-edge)` hairline border, subtle top accent rim, and a compact tinted semantic icon badge/status pill—avoiding muddy full-card amber/green washes, nested cards, or thick colored side-borders (`> 1px`), while reserving solid/strong `<x-tala-access-alert>` treatments for auth, security, and blocking (`danger`) validation. Reusable `<x-setup-findings>` (`resources/views/components/setup-findings.blade.php`, `.tala-setup-findings`) renders structured readiness checklists with problem, owner pill, `To fix` next step, and primary fix CTA. Cross-role readiness alerts (e.g., Registrar `1. Calendar` pending Fee Plans, Accounting `Overview`/`Fee plans` missing-plan alerts) and pinned above-list live validation banners (e.g., irregular subject selection) reuse this clean callout pattern rather than inventing competing card styles.
- Full-Width Segmented View Switchers & Native Buttons. Multi-view workspaces use full-width segmented view switchers (`<x-tala-navigation stretch>`) for 1-tap switching on mobile and desktop alongside consistent native Filament buttons (`<x-filament::button>`).
- Canonical Atmospheric & Illustration Direction (Retire Scenery Previews). Prohibit large illustrative scenery backdrops (`<x-servitech-journey-scenery />` / full-bleed scenic art) across staff workspaces, term gates, and approval screens. Step/record gates (`.tala-term-gate--compact`) stay clean, compact Neutral Zinc raised cards without scenic or ambient wash backdrops. Use the 3 approved motifs only where they belong: (1) **Aura Glow + Floating Trinket Backdrop** (`<x-tala-ambient-backdrop variant="auth|stage" />`) — subtle Servitech Green + Warm Gold radial aura glow with geometric and paper-plane trinkets on authentication screens, landing hero, and operation status stages, plus branded HTTP error pages (`403`–`5xx`, `resources/views/errors/layout.blade.php`, `public/css/tala-error.css`, `public/js/tala-error.js`) which share a 56px hairline grid and 28px dot matrix across the Landing Page, shared auth content background and branded HTTP errors. The pattern uses the shared tokens (`--tala-grid-line`, `--tala-dot-color` in `public/css/tala-foundation.css`), and the HTTP error surfaces also use 3 organic roaming aurora ribbons tinted by error class, 6 peripheral corner trinkets, adaptive phone/widescreen framing, and synchronous `localStorage.getItem('theme')` Light/Dark/System parity; (2) **Paper-Plane Sheet / Identity Card** (`<x-record-identity>`, Profile ID card, Applicant Home greeting card) — clean neutral Zinc elevated sheet with crisp paper-plane geometry and subtle green accent; and (3) **Empty-State Illustration** (`<x-servitech-empty-state :illustrated="true" />` / `servitech-empty-state.webp`) — placed purposefully on true full-pane empty states (unfiltered empty queues, empty tables, zero-record history), omitted when search/filter produces zero matches (compact icon instead), and never crammed into inline table rows.
- Academic Oversight charts use lighter green, gold, and neutral fills in light mode, with the established dark palette retained. Date labels, state counts, and curriculum totals accompany the graphics. Give the teaching period visual priority within the calendar. Use the shared Term Planning header control with the native calendar-icon selector and a date and status group that wraps below on narrow screens. Use the shared numbered Term Planning cards in the calendar footer and let them reflow with the available content width. Keep other related source links in the same card and use short labels. On Step 4 Timetable (`tala-timetable-workspace`), use the compact stepper header (`tala-planning-heading--compact`), toolbar source selector + status pill, pivot-first `Week` / `List` and `Whole` / `Section` / `Teacher` / `Room` controls with collapsible `Program, year & quick filters`, the Slide-Over / Rail Class Inspector (`tala-rail-inspector` with skip-to-inspector focus management and up to 3 conflict-free slot suggestions), and the draft dock (`Undo`, `Reset`, `Regenerate`).
- Zero-Redundancy Metric Rule. Never repeat the same counts in a top KPI strip AND again in workflow/directory cards on the same screen. Every metric appears once, right where the user acts on it (e.g., Accounting Overview uses one unified top operational status card—combining the `Needs review` summary bar with any consolidated multi-term/multi-program Fee Plan readiness alerts via an internal hairline divider—above 4 daily queue cards + search + quiet Setup & directories).
- Accounting Queues & Student Account Workspace (`Student accounts` & `Fee plans`). `Fee plans` and `Student accounts` queues open directly into full-width native Filament tables with an auto-loaded active term in a single unified `<x-record-scope-bar>` above the table (no split-screen left rail and no dead-end "Choose a term" gate). `Assessment reviews` includes only enrollments ready for Accounting to assess; `"Waiting for Registrar"` cases remain searchable under `All student accounts`. All five `Student accounts` queues share a single consolidated table-toolbar CSV control (`Export filtered CSV` when no rows are checked; `Export selected CSV` `BulkAction` when rows are checked). Opening a student account opens a full-width single-flow Student Account Workspace (`ViewEnrollment`, zero empty right-hand rail): `<x-record-identity>` with inline compact `.accounting-context-strip` (`Status`, `Term`, `Ref`, `Updated`), 4-column `.accounting-balance-bar` with two-tone action footer, full-width active review/OR banner when applicable, balanced 2-column (`1fr 1fr`) `Approved charges` + `Payment schedule` row, unified `Payments, coverage & receipts` ledger with footer CSV/correction actions (zero payment duplication, human-readable `verificationBasisLabel()`), single-header `Audit & review history`, balanced bottom `Subjects` / `TOR restrictions` row, and `Back to queue` / `Next in queue` in the header. Inline `<x-data-table>` wrappers (`.tala-data-table-scroll`) use `overflow-x: auto; overflow-y: clip; overscroll-behavior-y: auto` so wheel scrolling never traps over tables, and native modal containers (`public/css/tala-filament.css`) preserve dropdown popover overflow.
- Shared Workspace Topbar Identity Pill & Reusable Disclosures. All seven role workspaces (`Student`, `Applicant`, `Registrar`, `Accounting`, `Faculty`, `Academic Head`, `System Admin`) render a shared raised pill in the workspace topbar (`Name` + green-tinted `Student Number` or `Role` badge, no redundant profile icon). Multi-role accounts upgrade that pill into an interactive workspace switcher menu (`topbar-identity-pill.blade.php`, matching `.tala-clock`'s calm surface/hover transition with zero press-scale bounce) with keyboard navigation and a DRY see-through frosted Aura-Glow brief-roll kinetic typography transition (`tala-workspace-switch.css` / `tala-workspace-switch.js` — reusing `.tala-idle`'s `blur(2.5px)` radial veil & 18 trinkets and `.tala-solver-stage`'s dynamic WAAPI `playbackRate` energy shift: a brief ~0.76s clipped mini-roll across real roles lands on the target workspace in a slow-pulsing emerald glow while loading, settles steady with an outward radial trinket ripple once `window.load` + painted frames complete, and smoothly blurs out), while single-role accounts keep the static pill. Secondary collapsible disclosures (`Fee breakdown`, `How to pay`, `Confirmed schedule`, `Submitted receipts`, Pay Online guide) standardize on the branded `<x-supporting-details>` component (`resources/views/components/supporting-details.blade.php`, `.tala-supporting-details` in `public/css/tala-filament.css`) with a raised surface frame, circular chevron indicator, and hairline content divider.
- Student Hub Mobile-First & Adaptive Workspace (`360px`/`390px`, `< 64rem`, & widescreen). Flat 5-item sidebar (`Overview`, `Class schedule`, `Enrollment`, `Grades`, `Fees and payments`) paired with `<x-tala-navigation stretch>` segmented switchers inside multi-view workspaces and unified `Student profile | Account & security` Profile tabs (`44px` coarse-pointer touch targets). Below `64rem`, the sticky Student Hub topbar pairs the raised `Name | Student Number` pill with an eagerly-mounted Notifications bell (`lazyLoadedDatabaseNotifications(false)`) and real user-avatar Account menu mirroring the exact 4 sidebar controls (`Theme switcher`, `Profile`, `Quick tour`, `Sign out`). `Overview` surfaces standing/status/year/section hero pills (`Under Registrar review` when an irregular request is submitted) and expands into an adaptive 2-column Bento grid on widescreen; `Enrollment` uses Filament v5's native `.fi-sc-wizard-header` with clickable completed/current step jumps (enforcing a single lead state card, labelling irregular Step 2 `Registrar review`, and pinning the irregular picker's live unit meter + instant toggle validation banner above the subject list with passed courses collapsed), a Program & Term context banner, raised `.student-enrollment-receipt` sub-cards, chronologically sorted classes with a full-width `Weekly | List` switcher, and a compact Pay Online modal with card-style Payment Method picker; `Class schedule` defaults to a 1-tap day-chip (`All days`, `Mon`–`Sun`) Agenda below `64rem`; `Study Plan` uses a 2×2 mobile / 4-column desktop summary strip; `Fees and payments` consolidates onto a single `.student-finance-hero` card + `<x-supporting-details>` `"How to pay"` disclosure with stacked payment-history cards at `<= 38rem`; `Student details` groups `Your studies`, `School record`, and 3-column `Contact details` tiles.
- WCAG Validation Readability, Error Summary & Shared Auto-Attribution Strip (#94). `TalaPanelTheme` registers WCAG 2.1 AA+ `danger` tokens (`--danger-700` light `>= 9:1`, `--danger-300` dark `>= 5.05:1` on raised surfaces and tinted danger banners). Inline errors (`.fi-fo-field-wrp-error-message`) standardize on `0.875rem` (`14px`), weight `500`, `1.4` line-height, and a leading warning indicator so meaning never depends on color alone; helper text and password checklists lift to `0.8125rem` (`13px`) minimum with `>= 4.5:1` placeholder contrast, `[data-field-wrapper]` applies `scroll-margin-top` to clear sticky topbars/modal headers, and `.fi-no` notifications offset safely around open modals. Validation failures trigger an in-form/in-modal `role="alert"` `.tala-validation-summary` card (error count, clickable jump-to-field links that expand collapsed sections/tabs/steps, and prominent surfacing of orphan/action keys) backed by `BasePage::$reportValidationErrorUsing` and persistent `SafeUserNotification::sendValidationError()`; client-side `novalidate` validation is scoped strictly to simple auth forms (`tala-auth-validation.js`) while complex Filament schemas validate cleanly in one server pass. Approval and exception modals reuse `filament.components.auto-attribution-strip` (`Recorded automatically by: [Logged-in Account] · [Current Philippine Time]`) alongside plain-language `lang/en/validation.php` templates.
- Canonical SPA & Livewire Reactivity Contract. Cross-page panel navigation uses Filament's `spa()` mode with its top progress bar, `\Filament\Support\generate_href_html($url)` for raw internal `<a>` links, and `$this->redirect($url, navigate: FilamentView::hasSpaMode($url))` for PHP redirects. Same-page KPI, triage, and tab switches stay in-place with `wire:click.prevent` (passing `:spa-mode="false"` when keeping `href`), `#[Url(..., history: true)]` URL sync, Livewire v4 `[data-loading]` origin feedback, and `aria-busy` target pending states. `spaUrlExceptions` is reserved strictly for public, auth, cross-panel, print, and download boundaries—`/admin/enrollments*` and `/*/account-profile*` are SPA-enabled.
Don't:
- Treat historical prototype layouts or today's production screens as automatically approved compositions.
- Force scheduling into a table-only view, or use a visual grid without an accessible equivalent.
- Add decorative density, full-bleed illustrative scenery previews (`<x-servitech-journey-scenery />`), redundant KPI/metric cards, or arbitrary new theme elements that slow ordinary tasks.
Do:
- Lead visible school services and official documents with Servitech Institute Asia Inc.
- Apply the shared school-first visual direction while refining terminology, workflow, hierarchy and components where evidence warrants it.
- Preserve native Light/Dark/System behavior, readable contrast, visible focus, and meaning that does not depend on color alone.
- Choose a component for the user's task; use focused custom UI within Laravel/Filament when native presentation is inadequate.
Map: public/images/brand/servitech-crest-outlined-192.webp
Map: PRODUCT.md
Map: 00_Project_Documents/ui_surface_blueprint.md
Map: public/css/tala-filament.css
Map: public/css/tala-catalog.css
Map: public/css/tala-foundation.css
Map: .impeccable/design.json
Map: resources/css/filament/tala/theme.css
Full: .impeccable/design-full.md (read a section when you need its detail)
