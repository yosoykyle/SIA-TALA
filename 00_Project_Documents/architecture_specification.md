# TALA System Architecture Specification

This document owns technical structure, runtime/data integrity, trust, integrations and operations. [PRDs](prd_modules/README.md) own policy, [Blueprint](ui_surface_blueprint.md) owns interface outcomes and [DESIGN.md](../DESIGN.md) owns appearance. Live delivery status belongs to GitHub.

## Technical reading path

- [Scope/evidence language](#1-purpose-scope-and-evidence-basis)
- [System boundary](#2-system-responsibility-and-institutional-boundary), [shape](#3-architectural-classification) and [domains](#4-logical-domain-structure)
- [Runtime](#5-runtime-component-architecture), [data/integrity](#6-data-architecture-and-integrity) and [security](#8-security-and-trust-boundaries)
- [UI](#7-user-interface-architecture) and [component responsibilities](#ui-implementation-responsibilities)
- [Integrations](#9-external-integrations), [dependencies](#11-dependency-architecture) and [operations/recovery](#12-planned-deployment-networking-and-operations)
- [Risks/decisions](#17-risks-and-decision-summary)
- [Supporting rationale, estimates and sources](#supporting-rationale-estimates-and-sources)

## 1. Purpose, Scope, and Evidence Basis

**T.A.L.A.** (Tertiary Academic Lifecycle Administration) is a college-focused student information and academic operations system designed for Servitech Institute Asia (SIA). It provides one governed digital record across applicant intake, admission decision, enrollment readiness, academic setup, scheduling, registration and official enrollment, assessment and payment evidence, official outputs, grades, learner self-service, contextual operational views/exports, and audit.

This specification owns TALA's technical boundaries and consumes the canonical `00`–`06` PRD contracts. Delivery scope, acceptance evidence and execution authorization belong to the active task and Orchestrator Protocol. It explains:

- what architectural style the system uses;
- how its components, data, users, and external services interact;
- why its framework, structure, database, dependencies, and deployment model were selected;
- how its automated academic scheduling differs from a conventional SIS and a mature university timetabling product;
- how the system behaves when a dependency is unavailable;
- what the operating-cost estimate includes and excludes; and
- how the architecture can create measurable institutional value without overstating unproven savings.

The authority basis is the product requirements in `prd_modules/` and the UI surface blueprint. The current application and solver source, package manifests, configuration, automated tests, qualified references, and historical measurements are implementation or supporting evidence only; they cannot prove that a target contract is implemented until the later bounded code-reconciliation stage. Laravel Boost version-specific documentation and the dated external sources in Section 18 support technical and policy claims within their stated scope.

### 1.1 Evidence Language

The following terms prevent design intent from being confused with operational proof:

- **System requirement** — behavior or infrastructure required for the completed system.
- **Current implementation evidence** — a mechanism represented in application source or tests; it is conformance evidence, not proof that the target requirement is accepted or operational.
- **Current configuration evidence** — a repository or provider setting observed at a stated time; it may drift and does not by itself prove a working end-to-end capability.
- **Operational evidence** — deployment records, provider invoices, monitoring, restore tests, or institution-signed acceptance evidence.
- **Planning selection** — a chosen direction or recalculable scenario that still requires implementation, procurement, or operational proof.
- **Project-authorized engineering target** — a bounded technical objective approved for TALA because it is proportionate to the product risk and operating context; it is not a law, regulator rule, Servitech policy, SLA, current configuration, or achieved result.
- **Capstone acceptance evidence** — bounded proof of the approved new-system journeys using authorized synthetic data; it is not a production-capacity, migration, backup, or service-level claim.
- **Prospective production claim** — a future production requirement or procurement gate. It must not be written as achieved until current operational evidence proves it.

Vendor feature and price statements are cited as vendor-published information. They do not prove equal scope, quality, availability, or institutional fit.

---

## 2. System Responsibility and Institutional Boundary

TALA is the system of record for approved in-scope academic lifecycle records and recorded office results. It does not replace the authority of the Registrar, Accounting Office, Academic Head, Faculty, or System Administrator.

| Responsibility | TALA performs | Human authority retained |
| --- | --- | --- |
| Applicant intake and admission | Captures the minimum application, versioned preliminary evidence, scoped corrections, decisions, one Registrar enrollment clearance, and derived enrollment readiness | Registrar evaluates identity evidence, completeness, admissibility and external school checking; TALA retains only the current clearance |
| Enrollment-ready admissions projection | Makes the same ready application visible to registration without copying it or creating a Student | Registrar and Clinic 4 perform registration, placement, finance clearance, and official-enrollment finalization |
| Academic setup | Stores terms, calendars, curricula, courses, offerings, rooms, and faculty eligibility | Academic and Registrar staff approve institutional rules and source records |
| Timetabling | Produces and validates candidate schedules from explicit constraints | Authorized academic staff review, correct, approve, publish, and revise |
| Current-term registration and enrollment | Derives or records bounded proposals, revalidates actual eligibility/confirmation/placement/payment sources, reserves capacity, and atomically publishes official registration/COR effects | Learner confirms the proposal; Registrar owns academic placement/finalization; Accounting owns clearance evidence |
| Accounts and payment evidence | Derives one continuous Term Account, current-due position, bounded Clinic 4/5 projections, verified postings, and non-tax account outputs from an ordinary published plan or an exact authorized individual result | Accounting publishes fixed Fee Plans, externally calculates and authorizes eligible individual assessments, checks external/manual evidence, resolves exceptions and corrections, and issues any required tax document outside TALA |
| Grades | Stores draft, submitted, reviewed, and released grade records | Faculty submit; authorized academic or Registrar staff return or release |
| Official outputs and contextual extracts | Generates current approved outputs from authoritative records and preserves historical acknowledgment artifacts and existing contextual extracts | The owning office controls official issuance/correction; the current roster extract creates no issuance event; physical signature, seal, delivery, CAV, and any external registered invoice remain external |
| Audit and operational views | Records material actions and produces role-scoped owning-workflow views; Clinics 4–5 provide one current per-Class-Offering roster CSV and Clinic 6 provides the two approved contextual finance CSVs | Institutional policy determines review, retention, and response |
| Regulatory submissions | Retains authoritative in-scope program, enrollment, academic-record, and completion sources that may later support an exact approved return | Servitech's authorized regulatory officers prepare, reconcile, certify, and submit HEMIS, Enrollment List, Promotional Report, List of Graduates, Special Order, CAV-supporting, and other regulator-prescribed returns outside TALA until an exact approved contract exists |

External providers supply computation, communication, or payment evidence. They never become the authoritative academic or financial record.

**School-First Institutional Branding:** Institutional authority belongs to the school. All workspaces, surfaces, official documents, and notifications must lead with the official institutional identity: **Servitech Institute Asia Inc.** (or **Servitech Institute Asia**). System identity is strictly secondary (e.g., *Powered by TALA* or *Generated through TALA from authenticated records*). Bare "TALA Staff Workspace", standalone "TALA" brandings, or system-first presentations where institutional authority is exercised are prohibited.

---

## 3. Architectural Classification

TALA is best described across four complementary architectural dimensions.

### 3.1 Application Architecture: Domain-Organized Layered Monolith

The Laravel core is one deployable application with one configuration surface and one relational database. Its source is organized by institutional domain and technical responsibility:

- Filament pages and resources provide role-scoped presentation;
- actions and services coordinate application use cases;
- models and policies represent data, relationships, state, and authorization;
- jobs and notifications handle durable asynchronous work; and
- integration clients isolate external provider contracts.

This is a **domain-organized layered monolith**, not a strict modular monolith. Logical domains are visible in namespaces and service boundaries, but the application does not enforce independently deployable modules, isolated schemas, or package-level module APIs.

### 3.2 System Topology: Hybrid Service-Integrated System

The completed system combines:

1. the Laravel/MySQL core;
2. a separately deployable Python CP-SAT scheduling service; and
3. an SMTP provider for transactional email.

The solver is separated because optimization has a different CPU, memory, runtime, and deployment profile from ordinary SIS requests. Email remains external because TALA should not implement mail delivery infrastructure. Payment collection stays manual-first (multi-account `Bank Transfer`, multi-account `E-Wallets` replacing standalone `GCash`, and `Cash (Campus Cashier)`) with institutional channel configuration, digital-channel-only student/applicant receipt submission (viewed via `<x-document-viewer>`), direct Accounting/Cashier onsite recording, and inline Official Receipt (OR) mapping inside TALA.

### 3.3 Integration Style: Request/Response with Asynchronous Supporting Workflows

Most user actions use ordinary browser-to-Laravel request/response processing and database transactions. Slow or externally triggered work uses queues:

- schedule-solver dispatch is queued;
- admissions submission, correction, decision, readiness, and withdrawal messages are queued;
- Clinic 1 security emails (including queued `ResetPasswordNotification` preserving the request-time reset URL/origin against canonical `APP_URL`), Clinic 3 **Faculty-only** schedule emails (`ScheduleReleasedMail`, `ScheduleRevisionMail`, `FacultySubstitutionMail`), Clinic 4 `OfficialEnrollmentMail`, and Clinic 6 `PaymentPostedMail` are queued;
- Student schedule notices, Faculty availability reminders, and routine operational alerts deliver immediately as workspace-scoped in-app notifications (`OperationalEvent`, `channel = in_app`) via the unified topbar bell and `/notifications/{notification}/open` redirector; and
- provider failures are recorded for controlled retry or review.

TALA is therefore not primarily event-driven. Queues, notifications, and framework events are supporting execution patterns inside a transaction-centered application.

Admissions submission, recorded pre-review successors, scoped correction/resubmission, explicit review start, decisions, Registrar clearance, withdrawal and readiness commit locally before relevant email is dispatched. Student type correction requests bind the current submitted source and the target requirement-set version under PRD 02 Section 8; atomic successors preserve history and drive review/readiness from the corrected current source. Combined admission/clearance revalidates all current facts and commits both effects atomically; private inspection alone never starts review. A mail failure cannot undo the authoritative admissions action.

### 3.4 Data Architecture: Centralized Relational System of Record

MySQL stores institutional source records, workflow state, append-only Term Account events, candidate and published schedule records, audit evidence, and queue/cache tables. Downstream views such as Student Finance, COR, SOA, and contextual staff exports read from approved records in this shared relational source.

### 3.5 Why This Shape Was Selected

| Decision | Selected design | Main benefit | Accepted tradeoff |
| --- | --- | --- | --- |
| Core deployment | One Laravel application | Simple deployment, shared authorization, and atomic cross-domain transactions | A core application failure affects all workspaces |
| Domain organization | Actions, services, policies, and domain-oriented folders | Keeps business rules discoverable without distributed-system overhead | Boundaries require convention and review rather than independent deployment enforcement |
| Data ownership | One MySQL system of record | Referential integrity and consistent official outputs | Database availability is a central dependency |
| Long-running work | Database-backed queues | Durable asynchronous processing without a separate queue service at initial scale | Queue traffic competes with application database capacity |
| Optimization | Separate CP-SAT container | Isolates compute-heavy scheduling from web and database workloads | Adds a network and cloud-service dependency |
| User interface | Server-driven Filament/Livewire panels | Reuses PHP validation, policies, sessions, and domain services | Less client-side independence than a separate SPA |

### 3.6 Why Microservices Were Not Selected

Admissions, academic setup, scheduling, enrollment, finance, grades, and official outputs share tightly related records and institutional transactions. Splitting each domain into a network service would introduce API versioning, distributed authorization, data duplication, service discovery, observability, and cross-service consistency work without evidence that SIA requires independent scaling or release cycles.

The selected design preserves a service boundary only where the runtime characteristics are materially different: the CP-SAT optimizer. This is a purposeful boundary, not a partial migration to microservices.

---

## 4. Logical Domain Structure

| Domain | Principal records and responsibilities | Important consumers |
| --- | --- | --- |
| Platform foundation | Credential accounts, code-owned roles/permissions, typed domain or environment configuration, audit and operational events | Every authenticated workspace |
| Identity and access | Registration, invitation/activation, verified-email login, password recovery, Staff MFA, workspace resolution, panel access, and policy enforcement | Applicants, students, staff |
| Admissions and enrollment readiness | Admission Cycles, versioned requirement sets, applicant profiles, applications and snapshots, scoped corrections, preliminary evidence, decisions, identity-match reviews, Registrar-clearance history, and derived readiness | Registrar, Applicant Workspace, Clinic 4 registration queue |
| Academic setup, class planning, and timetable publication | Programs, immutable Course Revisions and Curriculum Versions with explicit `Recurring` or `ExternallyArranged` scheduling treatment and bounded external-competency requirements, typed Term Calendar Packages with informational Examination Period, Term Cohorts, Class Offerings, Faculty/room readiness, whole-term solver snapshots, candidates, Laravel validation, immutable Published Timetable Versions (nullable `schedule_run_id` supporting zero-meeting `OpenExternallyArrangedClasses` publications), date-ranged `faculty_substitutions` (3-mode `access_mode`, `delegated_grade_encoding`, nullable `teaching_assignment_id`), and revisions | Registrar, Academic Head, Faculty, Clinic 4 enrollment and Student schedule/COR projections |
| Current-term registration and enrollment | Registration Cases, proposal versions, eligibility effects, confirmations, reservations, shortages, official term/course registrations, adjustments, Course Drops, transferee credit-evaluation workspace (`EvaluateTransferCredits`, `CorrectTransferCredits`, non-compounding 75% per-year standing brackets in `StudentYearLevelResolver`), conditional Student activation, minimal Student profile/correction history, and COR versions | Registrar, Accounting, Faculty roster, Student Hub, Clinic 3 demand |
| Accounts and payment evidence | Versioned fixed Program-and-Term Fee Plans, Assessment versions based on `PublishedFeePlan` or `AuthorizedIndividualAssessment`, continuous Term Accounts, `Payment channels` institutional configuration (`SystemSetting` key `'payment_channels'` v2 multi-account `Bank Transfer` + `E-Wallets` + `Cash (Campus Cashier)` with legacy lazy normalization), digital-only submitted receipts (`channel_snapshot`, `<x-document-viewer>` preview), direct Accounting/Cashier onsite recording for Students and pre-student Applicants (`student_profile_id === null`), verified postings preserving historical channel codes, inline Official Receipt mapping (`MapOfficialReceiptToPayment`), Promissory Note accommodations (`financial_accommodations` with optional private `'local'` disk evidence via `PromissoryNoteEvidenceController` and RA 8792 e-signature), read-only SOA balance forwarding (`Balance forwarded from previous term(s)` / `Combined total balance` keeping per-term ledgers separate), append-only adjustments/reversals, and bounded Clinic 4/5 projections | Accounting, Clinic 4 Enrollment Clearance, Clinic 5 output issuance, Student Finance, non-tax SOA |
| Teaching, academic record, lifecycle, and completion | Official Class Offering rosters, final-result events, Faculty `grade_change_requests` (`GradeChangeRequestService`), passing-attempt GWA excluding `5.00` (`AcademicAverageReadiness`), append-only externally verified competency results, GWA/evaluation projections, factual curriculum position and authorized academic decisions, lifecycle events, completion/conferral, and transcript snapshots/issuance | Faculty, Registrar, Academic Head, Student Academics, Clinic 4 registration, Clinic 6 output clearance |
| Student and applicant workspaces | Applicant progress, student schedule, COR, Student Finance/SOA, grades, and contextual notices | Applicants, students, and read-only alumni |
| Outputs, health, governance, and audit | Authorized contextual exports, output access, local integration/backup evidence, institutional changes, operational events, and retention readiness | Office owners and System Administrator |

Domain rules belong in actions, services, policies, and models. Filament resources and pages orchestrate user interaction but are not the sole location of business rules. This keeps the same institutional rule reusable across staff actions, student and applicant projections, jobs, commands, and tests.

### 4.1 Admissions-to-Enrollment Boundary

[PRD 02 Sections 8–11](prd_modules/02_application_admission_decision_enrollment_readiness.md) owns intake, selected private copies, decisions, current Registrar clearance and the ReadyApplicantProjection contract. [PRD 04](prd_modules/04_current_term_registration_official_enrollment.md) owns its registration consumer.

The technical handoff references the same account/application and current submitted, decision and clearance versions. Do not copy a paper dossier or create Student identity during admissions. A consumer revalidates source versions before its mutation. Source changes invalidate pre-finalization readiness; official enrollment is changed only by its separately authorized owning action. Private evidence stays authorization-protected and versioned.

### 4.2 Academic-Authority-to-Enrollment Boundary

[PRD 03](prd_modules/03_academic_setup_offerings_published_timetable.md) owns catalog, curriculum, calendar, resources, offerings, candidate rules and publication. Its PublishedClassAvailabilityProjection feeds PRD 04; PRD 04 returns bounded aggregate unmet demand. [PRD 05](prd_modules/05_teaching_grades_academic_records_completion.md) owns resulting academic evaluation.

Every source, projection, command, lock, event and idempotency key carries the exact Term and applicable source version. Concurrent Terms remain independent; no global-current-term assumption may leak dates, records or actions across them. Immutable solver snapshots/candidates stay separate from published timetable versions. Laravel independently validates complete returned assignments; only a guarded human publication makes them official. Revision impact is reconciled with current registration placements before publication. The complete hard rules, objectives and permitted correction behavior remain in PRD 03 rather than duplicated here.

### 4.3 Registration-to-Official-Enrollment Boundary

[PRD 04](prd_modules/04_current_term_registration_official_enrollment.md) owns eligibility, proposals, confirmation, placement, capacity, deadlines, changes and COR. [PRD 06](prd_modules/06_accounts_official_outputs_operations_assurance.md) owns assessment, verified payment/coverage effects and action-specific financial projections. Product restrictions follow baseline Section 3.7 and their owning source, not a model taxonomy.

The Registration Case consumes current admissions, published-class, academic-result/lifecycle and Accounting projections through source references. Eligible case opening derives an unambiguous standard proposal, temporary capacity reservation and source-backed assessment atomically; ambiguity or unavailable authority records no false prepared result and retains usable recovery. This is not automatic case creation for every learner when a window opens. Learner confirmation/payment and Registrar finalization remain separate guarded actions; a ready batch rechecks each case independently. Revalidate authorization, exact Term, source versions, confirmation and capacity inside the owning transaction. Row locks and stable idempotency keys prevent duplicate seats, official registrations, Student identities and COR versions. First official enrollment creates the minimal Student identity/access on the existing account; subsequent Terms reuse it. Queue consequential messages after commit.

Official changes append history and atomically reconcile affected placement, roster, schedule and COR records. Accounting review/correction stays attributable to its own source; issued financial and official-output snapshots are preserved. An upstream grade, clearance, timetable or payment event cannot silently reverse an official enrollment. The owning PRDs define exact permitted effects and recovery; architecture supplies transaction and event boundaries.

### 4.4 Official-Enrollment-to-Academic-Record Boundary

[PRD 05](prd_modules/05_teaching_grades_academic_records_completion.md) owns final-result vocabulary, roster release/correction, averages, curriculum evaluation, external competency evidence, lifecycle, completion and TOR. PRD 03 supplies class/Faculty/calendar facts; PRD 04 supplies official membership; PRD 06 supplies current output-scoped Accounting restrictions; no separate per-request approval is required.

Only guarded Registrar release produces official result events. Append-only successors trigger idempotent recalculation and source-labelled active-registration impact; they never rewrite issued snapshots or silently change registration. Projection derivation stays server-side and uses current authoritative sources, not display labels or editable policy objects.

Transcript snapshots bind verified identity, releasable official history, current output-restriction sources, template/signatory versions and successful rendering. Completion/conferral is included when actually recorded; it is not a universal request, preview or issuance prerequisite. Physical signing, sealing, delivery and CAV stay external. The fixed output content belongs to PRD 05 and print quality to the UI Blueprint.

---

## 5. Runtime Component Architecture

```mermaid
flowchart TB
    subgraph ClientZone["Untrusted client zone"]
        direction LR
        Browser["Browser<br/>Public, Applicant, Student, Staff"]
        Inbox["Recipient inboxes"]
    end

    subgraph TalaZone["TALA application trust zone"]
        direction LR
        Web["Laravel web application<br/>Filament + Livewire<br/>Fortify sessions + policies + RBAC"]
        Domain["Domain actions and services"]
        Data["MySQL system of record<br/>institutional data + durable queue/cache tables"]
        Files["Private application files"]
        Worker["Supervised Laravel queue worker"]

        Web --> Domain
        Domain <--> Data
        Domain --> Files
        Domain -->|enqueue after commit| Data
        Worker <-->|consume jobs and read/write authoritative records| Data
        Worker -->|independently validated domain actions| Domain
    end

    subgraph ProviderZone["External provider trust zones"]
        direction LR
        Solver["CP-SAT solver adapter<br/>typed candidate result"]
        SMTP["Transactional SMTP provider"]
    end

    Browser -->|authenticated or public HTTPS| Web
    Worker ---|audience-bound request and typed untrusted result| Solver
    Worker ---|queued transactional message| SMTP
    SMTP -.-|transactional message, never authoritative| Inbox
```

This is a **logical runtime view**: it shows application responsibilities and authoritative data flow, not host placement or network routes. Section 12.1 shows the planned deployment and its traffic boundaries; the CP-SAT and manual payment verification sections in Section 9 show ordering and failure behavior.

### 5.1 Primary Request Flow

1. The user enters through the public site or an authenticated Filament panel.
2. Laravel authenticates the session and authorizes both panel access and the requested record/action.
3. The relevant action or service validates the institutional rule.
4. Related writes are committed in a database transaction.
5. Slow external work is dispatched only after the authoritative local state is recorded.
6. Learner and staff projections read from approved records rather than directly from provider responses.

### 5.2 Queue Operations

The database queue is appropriate while workload remains within the capacity of the primary database. Current implementation/configuration evidence checked on **August 19, 2026** resolves the Python solver's single handler-entry request budget to 300 seconds with a 15-second response reserve, the Laravel HTTP client and Gunicorn worker timeouts to 330 seconds, `ScheduleSolverDispatchJob::$timeout` and the Cloud Run service request ceiling to 360 seconds, and the database queue default `retry_after` to 420 seconds. The ordering is therefore **Python request budget 300 seconds < Laravel/Gunicorn 330 seconds < queue job 360 seconds < `retry_after` 420 seconds**. The separate Cloud Run 360-second provider ceiling equals the job timeout but does not replace the internal response reserve or Laravel client limit. Queue attempts and bounded backoff own retries; the HTTP client makes one request per attempt.

Any future timeout change must preserve a response reserve before the provider ceiling and keep the HTTP client below the queue job timeout and the job timeout below `retry_after`. Such a change requires coordinated application, worker, container, provider, and acceptance verification; one timeout must never be increased in isolation.

A production process supervisor must keep the queue worker running and restart it after failure or deployment. Redis and Laravel Horizon are an upgrade path when measured queue throughput, latency, or operations visibility justifies a dedicated queue/cache service; they are not prerequisites for the selected baseline.

### 5.3 Academic Timetabling Is Not Laravel Task Scheduling

Laravel's task scheduler is a cron replacement for executing commands at particular times. TALA's academic scheduler is an optimization model that assigns academic demands to faculty, rooms, days, and time blocks subject to constraints. They solve different problems:

| Term | Meaning in TALA |
| --- | --- |
| Laravel task scheduling | Infrastructure for running all 7 recurring commands in `routes/console.php`, each guarded by `withoutOverlapping()`: hourly `enrollment:release-expired-reservations`, daily `08:00` `enrollment:dispatch-window-notifications`, every-15-minute `grades:mark-late-rosters`, hourly `grades:notify-grade-entry-open` (one in-app notification per teacher per Term when Grade Entry is open), hourly `grades:lapse-overdue-inc` (auto-lapses unresolved `INC` outcomes past `inc_completion_grace_days` to `5.00` `INC_LAPSED` and reconciles student academic standing), every-10-minute `scheduling:reconcile-stale-runs`, and daily `02:30` `notifications:prune-read` (`Asia/Manila`); not the timetable generator |
| Queue scheduling | Delayed or retried processing of jobs |
| Academic timetabling | CP-SAT constraint optimization producing candidate class meetings |
| Student scheduling/sectioning | Assignment of individual students to already timetabled sections; outside TALA's optimizer scope |

---

## 6. Data Architecture and Integrity

### 6.1 Why MySQL Fits the Domain

TALA records are strongly relational: a Student belongs to a program and curriculum; official course registrations connect Students to Class Offerings; published meetings depend on Class Offerings, Faculty, rooms, and timetable versions; released results depend on official registrations and rosters; and a pre-enrollment or Student Term Account depends on the same human-subject identity continuity, RegistrationCase, Term, an Assessment version sourced from a fixed Fee Plan or exact authorized individual result, and immutable payment/account events.

MySQL was selected because it provides:

- foreign keys and unique constraints for referential integrity;
- transactions for multi-record institutional actions;
- row locking for concurrent enrollment, finance, and publication operations;
- `DECIMAL` storage for Philippine peso values;
- indexed relational queries for rosters, academic attempts, Term Account activity, curricula, contextual exports, and official outputs; and
- direct, mature Laravel and Eloquent support.

MongoDB can support transactions, but its document model would not remove the need to model these relationships and institutional constraints. TALA's workload benefits more from relational integrity and joins than from schema-flexible aggregate documents. Selecting MySQL is therefore a domain-fit decision, not a claim that document databases lack transactional capability.

### 6.2 Transaction and Concurrency Rules

- verified Payment Posting, account activity, and affected projections commit atomically.
- Enrollment and capacity-sensitive actions use transactions and appropriate row locks.
- First application submission assigns one stable reference and freezes the submitted snapshot atomically.
- One account is constrained to one application per Admission Cycle; admission decisions recheck cycle, correction, identity-match, requirement-version, and prior-decision facts server-side.
- Admission-decision corrections append a superseding decision rather than overwriting the earlier decision.
- Enrollment readiness is derived from the current admitted decision, resolved identity warnings and matching current Registrar enrollment clearance after the per-paper physical requirement checks. Clinic 4 consumes the same application projection and creates no duplicate admissions record.
- Admission public close and correction boundary are revalidated independently; issuing a new correction after its boundary requires an authorized boundary extension, while an existing active correction remains resubmittable and overdue never auto-rejects the application.
- Proposal confirmation locks and validates the current proposal version and Class Offering capacity before creating deadline-bound reservations. Expiry releases seats without deleting the case or payment evidence.
- Reopening a terminal Registration Case locks the same learner/Term record, revalidates cutoff or exact late authority and current sources, appends one event, and restores no prior checkpoint facts.
- Every-term official-enrollment finalization locks and revalidates all five checkpoints, converts reservations, records official term/course registrations, activates schedule/roster projections, creates immutable COR version 1, and publishes account/academic effects in one idempotent transaction.
- Proposal and finalization revalidate released prerequisite facts. An unreleased or unsatisfied prerequisite excludes only its dependent course; a later satisfying release never adds the course automatically and instead enables the ordinary Adjustment transaction with the same capacity, schedule, load, learner-confirmation, Finance, and window guards.
- First-ever finalization conditionally creates the minimal Student profile, permanent `SIA-YYYY-NNNN`, and Student access; continuing finalization cannot create duplicates.
- A cost-increasing adjustment locks its exact change version, open-window or exact late-authority source, and successor Assessment, then waits for the newly required clearance before atomically synchronizing official placement, roster, schedule, account projection, and a new COR version. A no-additional-cost change locks Accounting's unused confirmation for the exact Registration Case, current course registration and replacement class. Late enrollment finalization (`FinalizeOfficialEnrollment`) and adjustment additions/replacements (`ApplyRegistrationAdjustment`) lock target sections and `GradeRoster` rows (`SynchronizeOfficialGradeRoster::assertSectionsAcceptAdditions`) and reject additions into any section whose `GradeRoster` is already `StateReleased` (and reject replacing a course whose `GradeRosterRow` already has `released_at !== null`). Closed-window requests without exact late authority expose no mutation path. An authorized removal or Course Drop may synchronize its academic effects and a new COR version while appending Accounting-review evidence; it never infers a refund, credit, penalty, forfeiture, or changed balance. Timetable impact is resolved before Clinic 3 finalizes an affected class cancellation.
- Schedule publication validates candidate ownership, revision state, and downstream impact before replacing official meetings.
- Candidate local adjustment and explicit minimal repair create immutable successors under full hard-rule validation; repair minimizes changed non-requested meetings before ordinary quality and commits only after whole-change acceptance.
- Grade-roster submission locks the current roster version and validates designated-Faculty authority, official membership, completeness, and final-result vocabulary. Roster `lock_version` increments atomically on `SubmitGradeRoster`, `ReturnGradeRoster`, `MarkLateGradeRosters` (within per-roster transactions), and `SynchronizeOfficialGradeRoster` membership/signature syncs (including Registrar manual **Refresh class list** on `ViewGradeRoster`), while Faculty `ImportClassGrades` (`/admin/faculty-grade-roster/import?roster=X`) verifies optimistic lock/membership state and offers Step 3 **Refresh class & re-check** recovery on concurrent changes. Registrar release is all-or-nothing, appends immutable official result events, recalculates academic projections, and creates idempotent exact-case impact reviews after commit.
- INC completion, authorized grade correction, and Registrar-reviewed Faculty `GradeChangeRequest` resolutions (`grade_change_requests` via `GradeChangeRequestService`) append superseding result events while failed grades (`5.00`) are excluded from GPA/GWA (`AcademicAverageReadiness`). A deadline amendment appends its prior/new date, reason, authenticated Registrar and recording time; external approval reference/date columns are unnecessary. Note: alongside `CompletionOverdue` derivation, the live scheduler runs hourly `grades:lapse-overdue-inc` (`LapseOverdueIncGradesCommand`) to lapse unresolved `INC` outcomes past `inc_completion_grace_days` to `5.00` (`INC_LAPSED`) and reconcile student academic standing (see §5.3). Ordinary completion is accepted only while `CompletionOpen`; an authorized future extension may reopen an overdue result, otherwise the original `INC` remains no-credit and a retake becomes a separate attempt. When a Student subject drop releases an existing released `INC` (`StudentLifecycleService::releaseCourse`), the resulting `GradeOutcomeEvent` links `predecessor_event_id` to the latest released event on that `grade_roster_row_id`; `AmendIncDeadline` locks and verifies the target `INC` remains the latest released `GradeOutcomeEvent` on its row before allowing amendment or idempotent retry. Transactions revalidate the current unresolved event/version. Every initial release or released successor recalculates affected averages, curriculum evaluation, `AcademicEnrollmentEffect`, completion, requisite eligibility, and active-case projections while retaining history. Duplicate event handling returns the same review; registrations are never silently changed. Prior-credit / Cohort Grade Matrix imports also lock and block active open-term `CourseEnrollment` or closed-term unreleased `GradeRosterRow` collisions (`RecordPriorAcademicCredits::activeEnrollmentCollisionsByProfileAndCourse`).
- Temporary faculty substitutions (`faculty_substitutions` via `ManageFacultySubstitution`) lock active schedule/roster state, support 3-mode `Class list & grade access` (`coverage_only`, temporary `co_faculty` auto-revoked on end/replace/revision, and `delegate_grades` transferring sole `RoleDesignated` ownership via `ManageTeachingAssignment::designate()`), and reconcile cleanly on published revisions (`reconcileAfterRevision()`). Pure externally-arranged terms may publish an immutable zero-meeting `PublishedTimetableVersion` with nullable `schedule_run_id = null` via `OpenExternallyArrangedClasses` without invoking CP-SAT.
- Recording an external competency result locks and revalidates the Student's active Curriculum Version requirement, treatment, external evidence, and predecessor. Reassessment appends a successor and preserves the earlier attempt. Missing/stale authority posts nothing; tracked-only absence cannot block completion, and no grade, unit, average, prerequisite, finance, email, or standard-TOR effect is generated.
- A current-term full withdrawal or other lifecycle result synchronizes its authorized enrollment, seat, schedule, roster, COR, and Accounting-review effects without deleting released grades or inferring a financial outcome.
- Degree conferral atomically records the immutable degree result, final curriculum-evaluation snapshot, and `Completed` lifecycle event after all authoritative readiness facts are revalidated.
- Transcript snapshots are immutable. Issuance mistakes produce void/replacement links, while later legitimate academic corrections supersede rather than mutate an issued snapshot. Per-Term Certificate of Grades (`CertificateOfGradesController` + `CertificateOfGradesProjection`) projects Official Registrar and Unofficial Student Grade Slips strictly from released term outcomes and is never blocked by financial holds. Prior-term balance enrollment holds (`PriorTermBalanceService`) and Promissory Note accommodations (`PromissoryNoteService`, stored on `financial_accommodations` with optional private `'local'` disk supporting documents under `promissory-note-evidence/` served/audited by `PromissoryNoteEvidenceController`, RA 8792 typed-name e-signature, and surfaced Accounting decline remarks) gate next-term enrollment cleanly without adding duplicate finance tables, while `CanonicalFinanceOutputPresenter` adds read-only `Balance forwarded from previous term(s)` and `Combined total balance` to SOA/Student Finance without merging per-term ledgers. `StudentYearLevelResolver` (non-compounding 75% per-year credit-unit brackets plus optional Registrar `registration_credit_evaluations.assessed_year_level` override) and `ReconcileStudentAcademicStanding` keep earned-unit year-level and Regular/Irregular standing synchronized.
- Manual receipt verification and direct Accounting/Cashier onsite recording lock the current Assessment/obligation snapshot, capture immutable `channel_snapshot` details when submitted/selected, record exact applied amounts by obligation, and use source/idempotency identifiers so duplicate submission or repeated recording cannot post the same payment twice; inline Official Receipt mapping (`MapOfficialReceiptToPayment`) attaches an OR number onto a verified posted payment lacking one without altering ledger amounts, and reversal corrects those exact effects.
- External calls do not silently convert an unverified provider response into an official academic or finance record.

### 6.3 Auditability

Material changes retain actor, timestamp, affected record, and relevant before/after or operational context. Audit records support review; they do not replace database backups, security monitoring, or institution-approved records-retention policy.

### 6.4 Authority-hardening implementation boundaries

- Server-side authorization, validation, current-state checks, effective-version checks, and producer-owned readiness are authoritative. Client state, hidden navigation, a disabled button, or a visual transition never proves permission.
- Transactions and appropriate row locks protect final-active-System-Administrator checks, unique admissions submission/decision, capacity/reservation, timetable publication, enrollment finalization, complete-roster release, payment/coverage/onsite posting and inline OR mapping, lifecycle/conferral, and official-output issuance. Filament Actions are not transactional by default; the domain mutation owns the transaction/locks and revalidates every affected source before committing. A multi-class confirmation or payment posting cannot leave partial institutional effects.
- Immutable source references provide idempotency for cross-clinic projections, Student activation, enrollment finalization, emails, postings, and output generation. Retrying a completed action returns or projects the same result rather than duplicating it.
- Material stale or concurrent submissions fail atomically and preserve safe uncommitted text where practical. Academic, financial, security, publication, and official-output records are never silently merged.
- Private uploads implement PRD 00's shared evidence primitive: allowlisted PDF/JPEG/PNG, 10-MiB limit, server-detected MIME and matching file-format header, generated names, checksum, private storage and access audit. Every operation checks exact record/version/path ownership; private disks and authenticated routes alone do not authorize a client-supplied existing path. Use native Filament 5 path-tampering safeguards where their record binding fits, otherwise retain a focused domain-service ownership check. A new form cannot assume an existing record binding. An original client filename is escaped display metadata. Checksums/file headers establish byte/format facts and assert neither authenticity nor absence of malware.
- Contextual exports re-run purpose- and row-scoped authorization. Filament export selection or table visibility alone is not proof that every row may be exported. Cells are formula-safe and output access is audited.
- Sensitive account actions require recent password reconfirmation as defined by PRD 01. Login, MFA, resend, and token expiry use its explicit bounded limits rather than a generic retry engine.
- Shared shell uses native Filament responsive actions and global-search presentation with a navigation-only provider. Search enumerates authorized active-panel destinations and never queries learner records or creates a search index. Shared Draft UI conventions reuse native persistence/status components while domain Actions retain their own transitions and guards.
- Hard deletion is limited to never-used, unreferenced drafts expressly allowed by the owning PRD. Authoritative records use named cancellation, withdrawal, disablement, unpublication, retirement, supersession, reversal, or voiding. No generic archive, deletion, confirmation, policy, workflow, or retry engine is introduced.
- **Data retention & storage transparency:** `Governance & Audit → Privacy & retention` surfaces live read-only footprint metrics (active learners, Read-Only Alumni `COMPLETED` records, archived records, closed admissions, 90-day prunable read notifications, and `storage/app/private` size/file count) alongside the 4-bucket Philippine Institutional Retention Schedule (CHED/TESDA + RA 9470 NAP permanent academic credentials, BIR 5–10 year financial ledgers, RA 10173 time-bound non-permanent admissions, and 14–90 day operational hygiene). Operational cleanup (`notifications:prune-read --days=90`) runs nightly at `02:30` Asia/Manila via Laravel scheduler, while automatic disposal of institutional records remains explicitly outside the MVP.

---

## 7. User Interface Architecture

TALA uses two deliberately different presentation surfaces:

1. an isolated Blade/Bootstrap public landing page whose configured `institution.public.map_embed_url` accepts a provider-generated HTTPS URL only on `google.com` or `www.google.com` at `/maps/embed`, rejects credentials and nonstandard ports, and retains the approved external-map fallback without API keys or provider infrastructure; and
2. server-driven Filament/Livewire workspaces for applicants, students, and staff.

DESIGN.md and the UI Surface Blueprint own branding, native-framework color adaptation and HTTP/session-recovery presentation. Laravel Boost and installed-version official framework documentation are primary implementation references; the official Filament demo provides optional examples of native behavior and composition. `design-evidence/layout/` supplies supporting visual evidence.

### 7.1 Why Filament and Livewire Were Selected

Institutional workspaces are dominated by authenticated tables, forms, filters, actions, status transitions, and record-level permissions. Filament and Livewire allow these surfaces to share:

- Laravel validation and authorization;
- Eloquent relationships and transactions;
- server-managed session cookies and CSRF protection;
- domain actions and policy checks;
- consistent tables, forms, notifications, and responsive layouts; and
- one PHP-centered implementation model for the capstone team.

### 7.2 Presentation Boundaries

The server-driven workspaces share Laravel's validation, authorization, session and domain-action boundaries. The [UI Surface Blueprint](ui_surface_blueprint.md) owns authorized navigation, workspace entry, capability coverage and task-specific composition. Architecture owns the isolated public/server-driven presentation boundary.

Resolve one authorized active role context after authentication. Context switching reauthorizes its destination and cannot retain another role's protected record route. PRD 01 and the UI Blueprint define the visible entry behavior.

Authenticated workspaces use the native Filament sidebar-only arrangement: expanded/compact desktop navigation, native mobile menu/drawer, ordinary scrolling, and one main region. Installed-framework responsive behavior and the UI Surface Blueprint govern the arrangement. Preserve accessible navigation and account/role/theme controls through supported configuration and verify the result within the owning delivery slice.

Use supported framework configuration, themes, CSS hooks, and focused extensions for native collapse/drawer, ordinary scrolling, and focus behavior. Adapt the shared semantic color anchors through each framework's palette and component lifecycles. Preserve installed authentication responsibilities, route ownership, and supported viewport/action boundaries.

Standalone HTTP/session-recovery presentation reuses the existing shared Blade error layout. Actual response codes, permitted destinations, session/account protections, and mutation-safe recovery remain application responsibilities. Core explanation and recovery work without Vite, Livewire, JavaScript, remote fonts, or animated backgrounds. DESIGN.md and the UI Blueprint own the finite recovery-background animation and its static, reduced-motion and forced-colors fallbacks. The shared fallback remains usable when the normal workspace cannot load.

Production branding and authentication media must be optimized, attributable, and reproducible from tracked build assets or approved object storage. Runtime-local untracked files never define the deployed experience, with one bounded exception: System Administrator Campus photos are stored on the private application disk under `campus-photos/`, served through an authorized route, and covered by tracked default photos. That directory must be included in backup and restore; losing it falls back to the defaults. School photography/video is optional. The public page may use a bounded approved hero-media set. Approved video has a poster; authored CSS ambient motion uses a static composition fallback without requiring a video or poster file. Continuing movement retains a visible pause/stop control and reduced-motion fallback, while school facts and primary native navigation and access actions remain usable without hero media or its scripting. This does not create an asset library, gallery, or CMS.

Every canonical UI entry is dispositioned as `NativeFilament`, `InstalledCompatibleDependency`, `FocusedTALACustom`, or `PurposefullyExcluded`. The disposition records the leanest approved presentation responsibility; it does not require one route, Page, or component per inventory row. Native Filament remains first, an already-installed compatible dependency is second, a small TALA-specific component is third, and a new dependency is considered only when those options cannot satisfy approved behavior.

The selection follows the task-fit composition defined by DESIGN.md and the matching brief. Supported Blade views and focused Livewire layouts may combine native Filament forms, actions, tables and infolists with the existing Tailwind theme. This preserves server-driven ownership and avoids a second frontend application. Auth Designer retains branded authentication presentation around native Filament/Fortify behavior; auth surfaces share in-page `<x-filament::modal>` Support and RA 10173 Privacy Notice dialogs (with SPA-excluded landing modal URLs as progressive fallback), capture-phase client-on-submit validation (`tala-auth-validation.js`), inline rate-limit countdown dials, and cross-panel (`applicant`, `student`, `admin`) guest-safe signed-URL email verification via `ApplicantEmailVerificationController` without requiring prior sign-in (`HEAD` prefetcher guard, `throttle:6,1`, 4-second `wire:poll.4s.visible` auto-advance on prompts, dismissible login verified banner + prefilled email, and latest-link-only, single-use, cross-user guards); a material bypass or replacement requires explicit approval and consumer-migration proof. Panels inherit native Light/Dark/System behavior and default to System; shared custom tokens/variants adapt to the chosen appearance. Preserve the Bootstrap gateway's existing system following and keep print output independent.

**Unified Topbar Notification Bell Boundary:** `LiveDatabaseNotifications` renders a single topbar notification bell beside the clock on the 5 action-bearing workspaces (`Applicant`, `Student`, `Registrar`, `Accounting`, `Faculty`) and omits it on `System Admin`, `Academic Oversight`, and mandatory MFA setup. Notification clicks route through `GET /notifications/{notification}/open` (`NotificationActionController`) to enforce workspace ownership, authorized context switching, mark-read state, and safe fallbacks for stale/deleted targets.

Panel SPA & Livewire Navigation Boundary: Without introducing a separate JavaScript SPA, authenticated Filament panels enable `spa()` mode for cross-page transitions (emitting top-progress-bar SPA links via `generate_href_html()` and `navigate: FilamentView::hasSpaMode($url)` on same-panel PHP redirects). `spaUrlExceptions` is reserved strictly for public, authentication, cross-panel, print, and download boundaries—`/admin/enrollments*` and `/*/account-profile*` remain SPA-enabled. Same-page KPI, triage, and tab controls stay in-place in Livewire using `wire:click.prevent` (suppressing `wire:navigate` via `:spa-mode="false"` when retaining `href`), `#[Url(..., history: true)]` URL state, Livewire v4 `[data-loading]` origin feedback, and `aria-busy` target pending states.

PRDs own required behavior, data and business dependencies; the UI Blueprint and DESIGN.md own interface outcomes, visual foundations and task-specific composition. Implement the chosen arrangement through supported framework configuration and focused extensions. Server-side projections and domain actions supply current source facts and enforce authorization independently of navigation or visual state. Source-owned readiness is presented in context, without another settings/gate product or frontend policy engine.

### 7.3 Authorization Rule

Navigation visibility is a usability control, not authorization. Panel access, resource operations, custom pages, actions, queries, downloads, and output access must be protected by policies or explicit authorization. Filament rechecks authorization during Livewire requests, while TALA's actions and services still enforce domain-specific rules.

### 7.4 Browser Failure Presentation Boundary

Laravel's exception pipeline remains the response authority. TALA supplies status-specific Blade views for `403`, `404`, `419`, `429`, `500`, and `503`, together with `4xx` and `5xx` fallbacks. The templates share one dependency-light layout and static stylesheet so a failure page does not depend on the Vite or Livewire runtime that may itself be unavailable. They state what happened and the safe next action without rendering exception details.

This is a presentation boundary, not a global exception transformation. Laravel content negotiation continues to produce JSON for API or JSON-expecting requests, Livewire retains its framework response lifecycle, and domain validation remains on the relevant Filament form or action. As one bounded exception for authenticated recovery, `bootstrap/app.php` registers a `NotFoundHttpException` renderer that runs a read-only `EncryptCookies` + `StartSession` hydration pipeline when an unrouted HTML `404` carries a session cookie so `errors/layout.blade.php` can render **Return to [Workspace]** across `403`, `404`, and `429` without altering status codes, authorization, transactions, logging, or retry policy.

---

### UI implementation responsibilities

Choose native components and supported configuration first, then existing compatible extensions. Consider a version-compatible plugin only for a demonstrated gap and with dependency approval; use focused custom UI when the justified workflow still requires it. Framework capability guides implementation effort, while canonical product requirements determine school capabilities. Use Boost and official Filament/Bootstrap documentation for APIs and native behavior, with the official demo when rendered examples help.

**Shared component principle:** Similar intent across areas and roles consumes the same installed component and shared styling. Prefer native framework reuse over a parallel component library. `x-tala-navigation` is a thin layout/attribute wrapper around `x-filament::tabs`; native `tabs.item` owns links, buttons, current state, icons and badges. Term timetable view selectors, Grades, Student Academics and Student Enrollment consume it. Term workspace pages use native cluster sub-navigation; native resource tabs in Admissions/Enrollments/Payments/Applicant Intakes consume the same underlying framework components. Keep labels, summaries, URLs, authorization and state in the owning surface. Keep ordinary view navigation distinct from wizard progression, disclosures and an ARIA tab widget with its own keyboard contract. Extract an additional abstraction only for demonstrated repeated intent, never to replace framework behavior or create speculative variants. Public Bootstrap uses its own native components with shared foundation tokens.

Conditional record views must retain the framework's native action-dialog host even when the table is absent. Verify opening, canceling and subsequent navigation in every view; a successful server response alone does not establish that the dialog is usable. Display deadline summaries and editing fields in the same explicitly named timezone, while preserving the canonical stored instant.


Every entry in the Canonical UI Surface Coverage Inventory has one implementation disposition:

| Disposition | Use |
|---|---|
| `NativeFilament` | Filament resources, Pages, Tables, Forms, Infolists, Tabs, Sections, Wizards, Actions, filters, notifications, or an ordinary composition of them satisfy the behavior |
| `InstalledCompatibleDependency` | An already-installed compatible dependency fills one bounded capability that native Filament cannot provide alone |
| `FocusedTALACustom` | A small TALA-owned Blade, Livewire, print, visualization, preview, or failure component is necessary and reuses native primitives where practical |
| `PurposefullyExcluded` | The interaction is unnecessary, unsafe, externally owned, or deliberately outside the MVP; no placeholder page or generic subsystem is created |

These dispositions describe responsibility, not route or class count. A custom Filament Page composed entirely from native Sections, Tables, Forms, Tabs, Infolists, and Actions remains `NativeFilament`. `FocusedTALACustom` is appropriate when native primitives alone do not make the actual task clear and usable, including the REG-T04 weekly timetable; retain an equivalent accessible table when a visual grid is used. New plugins remain a last resort after checking native, installed, and focused TALA-owned options.

Filament v5 implementation conventions:

1. Actions use `Filament\Actions`.
2. Layout components use `Filament\Schemas\Components`.
3. Read-only review presents the exact current source, version and decision facts through a task-appropriate composition.
4. Business operations live in application actions or services, not Resource classes.
5. Laravel policies protect resources and record actions. Hidden navigation is not an authorization boundary.
6. Status badges use consistent semantic colors: warning for pending/action needed, success for accepted/posted/released, danger for rejected/blocked/voided, and info for advisory states.
7. Bulk actions are used only when the same authorized decision can safely apply to every selected record.
8. Native confirmation modals and Filament notifications provide action feedback.
9. **Silent modal input recovery (Heuristic #3/#5):** `public/js/tala-unsaved-changes.js` provides system-wide silent modal input recovery backed by tab-scoped `sessionStorage` (no visible "Save draft" buttons). When an open Filament modal form is closed without submission and reopened against the same `initialSnapshot` (preventing cross-record leakage), unsubmitted values are silently restored with a compact one-line `"Restored your unsaved entries from this session. · Clear"` notice. Password, OTP/MFA/recovery, file, hidden, disabled, and read-only fields are strictly excluded, and submitting the form or clicking `Clear` immediately purges the session entry.

Impeccable leads the assessment of an operating surface's purpose, hierarchy, cognitive load, copy, composition, and responsive transformation. Use the relevant writing, layout, accessibility, color, typography, and UI skills where they resolve a specific problem. Laravel Boost, Serena, and installed-version official documentation support code tracing and implementation choices; tool use alone is not design evidence.

Start with the user's task and the information needed for the current decision. Impeccable determines the reading order, grouping, action hierarchy and responsive composition. Match that composition to supported native configuration and reusable installed components. Where those options leave a demonstrated usability gap, use a focused Blade/Livewire layout with the existing Filament primitives and Tailwind theme. The public gateway uses its existing Bootstrap surface. Choose the smallest implementation that satisfies the task and preserves framework lifecycles.

Research the relevant capabilities across the installed framework's documentation and official demo, including supported configuration, styling and extension points. Compare arrangements by what users can recognize, understand and complete. Current decision information stays visible; occasional history or technical evidence may be disclosed on demand. Group related facts before introducing another container. Select a control by the choice it represents, the number of options and the need to compare them. The demo supplies visual and interaction evidence; its business content remains separate from TALA's requirements.

Record the accepted task-specific direction in `.impeccable/surfaces/`, derived from the owning Issue and canonical UI contract. Inspect representative desktop/mobile states in one bounded pass, fix the demonstrated problems together, and confirm the result once. Evidence must show the user-visible improvement and retained behavior. Check tool capability before scheduling a verification method; use truthful task-applicable evidence for the outcome and never label a simulation as a direct browser observation.


## 8. Security and Trust Boundaries

| Boundary | Control |
| --- | --- |
| Browser to Laravel | HTTPS, global `SecurityHeaders` baseline (`X-Frame-Options: SAMEORIGIN`, `X-Content-Type-Options: nosniff`, `Referrer-Policy`, `Permissions-Policy`, `Content-Security-Policy`, and HTTPS-only production HSTS), env-scoped `TRUSTED_PROXIES` forwarding, session authentication, CSRF protection, validation, and explicit route rate limits (`throttle:60,1` on private downloads/prints/exports including `PromissoryNoteEvidenceController` and `/notifications/{notification}/open`, `throttle:30,1` on public recovery and `/session/expire`, `throttle:5,1` on staff activation/email-change, and `throttle:6,1` on cross-panel `applicant`/`student`/`admin` email verification) |
| User to panel | Panel-access rules and role/permission checks |
| User to record/action | Laravel policies and action-level authorization |
| Laravel to MySQL | Private credentials, least-privilege database account, transactions, and constrained schema |
| Laravel to scheduling solver | Reference deployment (December 2026): `local_http` to a Gunicorn service bound only to `127.0.0.1` on the same VPS, unreachable from outside the host and needing no credential. Optional fallback: HTTPS and an audience-bound Google identity token to a private Cloud Run service |
| Laravel to SMTP | Provider credentials stored outside source control; queued delivery and failure evidence |
| Documents and exports | Private-by-default storage, authorized retrieval, logged output access |
| Backup export to selected independent off-host repository | Transaction-consistent source, client-side encryption, TLS, repository-scoped credential, private storage, retained generations, and locally recorded integrity/outcome evidence |
| Optional off-host repository to recovery workstation and offline media | Named Infrastructure Custodian, separate institutional recovery-key custody, verified repository copy, encrypted independent media, safe unmount, disconnection, and separate physical custody when the optional layer is approved |

Admissions evidence is private and versioned. Each retained upload records its authorized owner, requirement, content metadata, checksum, replacement relationship, and review result. Preliminary acceptance never becomes admission, Registrar enrollment clearance or official enrollment through a file-state shortcut. Paper-document receipt/review/custody/follow-up remains outside TALA; the current clearance and necessary successor history are the retained admissions-to-enrollment effect. LRN is masked outside authorized detail, cannot authenticate an account, and cannot be disclosed through candidate-match feedback.

Payment evidence is likewise private and versioned. Student or applicant receipt submission (`Submit receipt`, enabled only when digital `Bank Transfer` or `E-Wallets` channels are active) is a claim, not a payment. Only authorized Accounting verification of the actual external transfer/receipt or direct Accounting/Cashier onsite recording may create an immutable verified posting. Uploaded receipt files, school bank/e-wallet account details, and internal review notes never appear in exports or broad audit views, and in-system previews across Accounting, Enrollment, and Student Finance use the shared `<x-document-viewer>` modal.

Secrets must be injected through protected runtime configuration and must never be committed, rendered in administrative diagnostics, or included in logs. Integration status pages may report whether a credential is configured but must not reveal its value.

TALA supports institutional compliance work through access control, audit, retention-aware records, and privacy-oriented boundaries. Compliance with the Philippine Data Privacy Act remains an organizational responsibility involving policy, lawful processing, security operations, staff practice, and data-subject procedures; a software feature list alone cannot establish compliance.

The table above states target controls, not achieved production assurance. As of **August 11, 2026**, the repository and audited provider configuration do not establish all of the following operational facts:

- the selected database and private-file encryption-at-rest mechanisms, key custody, and recovery procedure;
- the accountable custody and rotation procedure for any credential material (the December 2026 reference deployment runs the solver on the same VPS over loopback, which removes the earlier open question of how an external web host would hold Cloud Run invocation credentials; that question returns only if the Cloud Run fallback is adopted);
- the institution-approved security-log retention period, lawful deletion process, and review owner; or
- the configured alert channels, escalation path, and accountable operational owner for security or service events.

The private Cloud Run service and its dedicated invoker authorization remain historical configuration evidence for the optional fallback; they do not settle external-host credential custody if that fallback is adopted. Before production acceptance, the institution and its authorized infrastructure custodian must name the accountable owners and approve and evidence the mechanisms above. The independent-backup provider/tool and optional offline layer remain deployment selections; R2/restic and ORICO are evaluated candidates only. No named person, security-log retention duration, configured alert channel, implemented secret-custody mechanism, or achieved control is inferred here. PRD 01's bounded security evidence and PRD 06's plain not-recently-checked presentation with exact technical evidence on disclosure remain authoritative in the product UI.

---

### Authenticated application updates and retired public tracking

Application updates belong to the authenticated Applicant's own Home/Application context under PRDs 01/02. The Public Gateway provides one Sign in entry that resolves account ownership and authorized role context before any application facts appear. A stable application reference grants no access.

The former public reference/email request, emailed possession token and public status-read workflow are retired. Legacy GET/POST URLs provide neutral recovery to Sign in or school support, disclose no protected record and preserve an existing authorized session. No tracking mail or token is issued. Private evidence, acknowledgments, reasons, history and mutations retain ordinary authentication, exact source/path ownership and role checks; current private-copy previews create neither public URLs nor a review-start boundary.


## 9. External Integrations

### 9.1 CP-SAT Scheduling Service

The scheduling service is an isolated private Python/OR-Tools CP-SAT adapter. Source identity `cloud-cp-sat-tala-timetable-v2-lexicographic-v1-deadline-v2` uses one handler-entry 300-second request budget and a 15-second response reserve. The accepted Issue #22 activation evidence dated **August 19, 2026** records private Cloud Run revision `tala-scheduler-solver-i22-3f461a46` in `asia-southeast1`, promoted to 100% traffic from immutable image digest `sha256:0f5b6ce1547d67308803c84427f4d2ca68e0017cd82e0dd7eb6558951de7c789`. Its verified profile was 8 vCPU, 16 GiB, eight solver workers, concurrency one, a 300-second internal request budget, a 360-second Cloud Run request ceiling, minimum zero instances, maximum two instances, and seed `20260718`. IAM remained private with no `allUsers`; only the dedicated scheduler invoker retained `roles/run.invoker`. Exactly one Canonical TALA Scheduling Dataset qualification returned a complete hard-valid `feasible` result for all 54 Scheduling Demands and passed independent Laravel validation, ingestion, publication, and role projections. This evidence is attributable only to that dated activation and may drift; it does not establish general capacity, optimality, production readiness, external-host credential custody, or unchanged live provider state.

**Deployment decision (December 2026):** The reference deployment co-locates the solver on the same **OVHcloud Singapore `VPS-2`** (4 vCores, 8 GB RAM, 75 GB NVMe SSD, Ubuntu 24.04) as Laravel instead of a separate Cloud Run service. It runs as one supervised Gunicorn process bound to `127.0.0.1:8080` in a Python 3.12 virtual environment, with `SOLVER_WORKER_COUNT=2`, the unchanged 300-second budget and seed `20260718`, and Laravel's existing `local_http` driver. Docker is not required in production; the repository `Dockerfile` remains a build-and-test convenience. The basis is the December 6, 2026 client-scale system-level rerun in [TALA CP-SAT Technical Formulation §11.8](research%20paper/TALA_CP-SAT_Technical_Formulation.md). With the Servitech v3 curriculum entered through the application (72 classes, 9 sections, 160 weekly meetings, 20 Faculty, 18 rooms), all 17 runs on containers capped at 1–8 CPUs returned complete, hard-valid timetables. With the three part-time Faculty restricted to their declared windows on 2 vCPU and two workers, the median solve was 63 seconds, end-to-end generation 72 seconds and peak solver memory about 300 MiB, comfortably inside the 8 GB host and far inside the 300-second budget. Provisioning on `VPS-2`'s **4 vCores** leaves two vCores free for Nginx, PHP-FPM, and MySQL while the two-worker solver runs. The decision removes the Google billing account and the external-host credential-custody question from the reference deployment. Web responsiveness during a solve on the provisioned VPS remains the first post-provisioning acceptance check; the Cloud Run client and the evidence above remain an optional fallback if measured co-tenancy or a larger future workload requires separation.

**Evidence and Demonstration Boundary:** CP-SAT schedule generation is the principal capstone technical and algorithmic innovation. The accepted Issue #22 Cloud Run activation on August 19, 2026 (revision `tala-scheduler-solver-i22-3f461a46`) records an actual repository milestone, but its current live external state is unverified here. Issue #53 records a real local Python CP-SAT solve through independent Laravel validation, Registrar publication, and schedule projection on guarded `test_tala_db`; its focused tests and published-commit CI also passed. This local demonstration does not verify the current Cloud Run endpoint or external-host credentials.

The product boundary remains an immutable whole-term source snapshot, a typed solver outcome, independent Laravel validation, human review, and Registrar publication. The current journey uses one Canonical TALA Scheduling Dataset rather than active MIN/MIDDLE/MAX selectors. Historical 1/1, 2/4, 4/8, and earlier 8/8 or 8/16 benchmark results remain compact scaling and failure evidence only; their executable reproduction machinery is not part of the product runtime.

One solver demand represents one required recurring meeting block for one confirmed Class Offering. Courses without a genuine recurring master-timetable meeting create no demand. A candidate is untrusted integration output until Laravel revalidates whole-term completeness and every hard rule, and Registrar completes human review.

Official Cloud Run mechanics rechecked on **September 14, 2026** support the boundary without proving TALA conformance: [service-to-service authentication](https://cloud.google.com/run/docs/authenticating/service-to-service) requires a Google-signed OpenID Connect ID token whose audience identifies the receiving service or configured custom audience; a [Cloud Run request timeout](https://cloud.google.com/run/docs/configuring/request-timeout) closes the connection with `504` but may leave container work running. [OR-Tools CP-SAT](https://developers.google.com/optimization/cp/cp_solver), checked on **August 13, 2026**, defines `OPTIMAL`, `FEASIBLE`, `INFEASIBLE`, `MODEL_INVALID`, and `UNKNOWN`. TALA separately maps authentication, transport, timeout, and infrastructure failures to `TechnicalFailure`; that sixth product outcome is not an invented CP-SAT status.

#### Controlled Scheduling Flow

1. TALA assembles one immutable whole-term snapshot from the active Term Calendar Package, every confirmed and scheduling-ready Class Offering, required meeting blocks, linked cohorts, eligible Faculty, Faculty term capacity and declared hard unavailability, rooms, room hard unavailability, and authorized exact commitments. Because `schedule_runs` rows carry large `input_snapshot` JSON columns, Laravel persistence and UI reads query and order `schedule_runs` primary-key-first (`latest('id')` / `orderByDesc('id')`) or via ID projections before hydrating `input_snapshot` so large snapshot reads do not exhaust MySQL `sort_buffer_size` (`1038 Out of sort memory`).
2. A queued Laravel job sends the snapshot to the private solver service under the single `300`-second internal request budget (`15`-second response reserve inside the `330`-second Laravel/Gunicorn limit; the `360`-second Cloud Run request ceiling applies only to the optional Cloud Run fallback).
3. Before building `CpModel`, P1 pre-solve feasibility guards (`_presolve_feasibility_guards`) fail fast on mathematically impossible exclusive-faculty unit/hour/block limits, room-pool capacity limits, or cohort weekly grid minutes.
4. CP-SAT constructs a P0 factored per-meeting interval model (`_prepare_meetings`, `_build_factored_hard_model`) using unified week-timeline `AddNoOverlap` intervals (`DAY_STRIDE_MINUTES = 3000`, including buffered `duration + 30` modality-transition intervals), structural `same_faculty_required` sharing, `AddAllDifferent` day spread, deduplicated faculty load, and conditional slot booleans (`SLOT_BOOL_OPTION_LIMIT = 1000`)—eliminating Cartesian candidate-product and pairwise modality-buffer memory blowup.
5. CP-SAT first solves for complete hard feasibility, then applies P2 Stage-2 lexicographic optimization (`_solve_lexicographic`) over the fixed hierarchy (cohort mode switches, cohort idle time, Faculty load imbalance, Faculty idle time, room-seat waste, stable earlier placement). On large terms (`>= 20` scheduling demands), each level runs with a `15s` cap, `1%` relative gap limit, `2.5s` stagnation early-stop callback (`_Stage2EarlyStopCallback`), and `expression >= value` floor continuation on `FEASIBLE` bounds.
6. The adapter returns `Optimal`, `Feasible`, `Infeasible`, `Unknown`, `ModelInvalid`, or `TechnicalFailure` with typed evidence. It never publishes.
7. Laravel independently validates every returned assignment against the saved snapshot and institutional invariants.
8. Registrar reviews the complete candidate and may apply only bounded corrections that revalidate the whole candidate and waive no hard rule.
9. Registrar publishes an immutable `PublishedTimetableVersion` under PRD 03's publication and attribution rules; any institutional sign-off remains external.
10. Faculty and Clinic 4-owned Student schedule/COR projections read only from the applicable published version.

#### Authoritative CP-SAT Integration Sequence

The following sequence is the authoritative target integration contract. Current Laravel jobs, clients, validation services, solver source, configuration, and tests corroborate parts of this path, but they remain implementation evidence and do not prove that the current formula or complete PRD 03 behavior is conformant.

```mermaid
sequenceDiagram
    autonumber
    actor Registrar
    participant Laravel as Laravel authorization and domain services
    participant DB as MySQL system of record
    participant Worker as Supervised queue worker
    participant Solver as Loopback CP-SAT service on the same VPS

    Registrar->>Laravel: Generate whole-Term timetable candidate
    Laravel->>Laravel: Authenticate, authorize, and run readiness checks
    Laravel->>DB: Check that no run is active for the Term
    alt Readiness fails or another run is active
        Laravel-->>Registrar: Show source-owned blocker and safe next action
        Note over Laravel,DB: No run, snapshot, or dispatch is committed
    else Request is authorized and ready
        Laravel->>DB: Commit one active run and immutable whole-Term snapshot
        Laravel->>Worker: Dispatch durable solver job after commit
        Worker->>DB: Claim run and read the saved snapshot
        Worker->>Solver: HTTP request to 127.0.0.1 with immutable snapshot
        alt Authentication, transport, timeout, or provider failure
            Solver--xWorker: No usable solver result
            Worker->>DB: Record TechnicalFailure and attempt evidence
            Registrar->>Laravel: Open or refresh the generation run
            Laravel->>DB: Read current run and failure evidence
            Laravel-->>Registrar: Show technical failure and recovery owner
            Note over Registrar,Worker: Retry only after technical recovery, while published versions stay authoritative
        else Solver returns a typed response
            Solver-->>Worker: Status, assignments, diagnostics, and measures
            Note over Worker,Solver: Provider response is untrusted integration output
            Worker->>Laravel: Submit result for independent validation
            Laravel->>DB: Validate against saved snapshot and every hard rule
            alt ModelInvalid or independent validation fails
                Laravel->>DB: Record blocked or ModelInvalid evidence and create no candidate
                Laravel-->>Registrar: Show defect/source and safe corrective action
                Note over Registrar,Laravel: Retry only after the model or contract defect is corrected
            else Infeasible
                Laravel->>DB: Record proven Infeasible outcome and create no candidate
                Laravel-->>Registrar: Show affected sources, factual basis, owner, and correction
                Note over Registrar,Laravel: Retry only after a conflicting authoritative source changes
            else Unknown
                Laravel->>DB: Record inconclusive outcome and create no candidate
                Laravel-->>Registrar: Show Unknown and same-snapshot retry option
            else Optimal or Feasible and independently hard-valid
                Laravel->>DB: Persist immutable candidate and quality evidence
                Laravel-->>Registrar: Present complete non-official candidate for review
                Registrar->>Laravel: Review, bounded correction, accept, or reject
                Laravel->>DB: Revalidate whole candidate and current authoritative sources
                alt Candidate is stale, rejected, or invalid
                    Laravel-->>Registrar: Block publication and show safe recovery
                    Note over Registrar,Laravel: A recorded rejection or authoritative source correction may permit a later distinct run
                else Required authority satisfied and publication explicitly authorized
                    Registrar->>Laravel: Publish timetable
                    Laravel->>DB: Atomically create immutable PublishedTimetableVersion
                    DB-->>Laravel: Commit official published version and evidence
                    Laravel-->>Registrar: Show the authoritative published version
                end
            end
        end
    end
```

#### Constraint and Objective Ownership

[PRD 03 Sections 10–13](prd_modules/03_academic_setup_offerings_published_timetable.md) owns meeting/modality rules, hard constraints, objective priority, candidate correction and publication meaning.

The adapter compiles that fixed contract into a versioned immutable whole-Term snapshot. The solver and Laravel validator must agree on source versions, units and meanings; Laravel independently proves whole-Term completeness and every hard rule before review/publication. Preserve each quality measure and its declared units instead of presenting an opaque score or editable weights. A changed rule or protocol version requires bounded adapter/validator conformance evidence before it is called implemented.

#### Scheduling Limitations

- The solver does not repair incomplete curricula, classes, rooms, Faculty eligibility, calendar facts, or authority records.
- It does not perform exam timetabling, event management, practicum operations, or individual student placement.
- `Feasible` is complete and hard-valid but not proven best; publication requires review and a recorded reason.
- `Infeasible` is a proof of impossibility; `Unknown` makes no feasibility or infeasibility claim.
- `ModelInvalid` identifies a model/contract defect; `TechnicalFailure` identifies service or integration failure.
- Failure evidence is deterministic and source-linked; it does not promise a mathematically minimal conflict set.
- Only one run is active per term. Equivalent reruns follow the result-specific source-change or recovery rules in PRD 03.
- The solver never publishes directly and cannot override institutional authority.

#### Runtime evidence and implementation-conformance boundary

The **August 19, 2026** Issue #22 activation evidence above supersedes the older statement that the promoted service still ran `tal94-demand-v2` / `balanced_v1`. It shows one then-promoted `tala-timetable-v2` / `lexicographic_v1` revision and one successful canonical qualification, not an unchanged live revision today or a TALA production deployment. The 8-vCPU/16-GiB profile remains the accepted planning default unless a fresh provider check, compatibility result, workload change, or telemetry invalidates it. Further build, validation, and promotion require separate authorization.

Historical fixture, candidate-size, memory, status, validation, and scaling measurements remain bounded evidence in the archived [Representative Solver Evidence](archive/project-progress/TAL-96B2-Representative-Solver-Evidence.md) and [Cloud Run Capacity Benchmark](archive/project-progress/TAL-96B3-Cloud-Run-Capacity-Benchmark.md), while the P0/P1/P2 factored CP-SAT formulation and its November 2026 local scaling addendum are recorded in [TALA CP-SAT Technical Formulation](research%20paper/TALA_CP-SAT_Technical_Formulation.md). Slice 3 reconciles solver code, Laravel integration, internal contract, formulation, schema, tests, fixtures, and deployable packaging. It reruns expensive Cloud Run capacity qualification only when local model-size, memory, runtime, or compatibility evidence invalidates the accepted 8-vCPU/16-GiB profile; proportionate source-level acceptance still uses the coordinated Servitech workload.

### 9.2 Manual Payment Verification and Onsite Recording

**Provider-Neutral Accounting Boundary:** Core accounting, fee plans, assessments, obligations, payment channels, and payment verification are strictly institutional capabilities with no external payment-gateway or webhook dependency. Accounting configures and toggles active collection channels (`Bank Transfer` with 10 Philippine bank datalist presets accepting custom banks and validating 10–16 digit deposit account numbers allowing spaces and hyphens; `E-Wallets` with 8 Philippine e-wallet presets replacing standalone GCash and provider-aware validation; alongside `Cash (Campus Cashier)`) on the dedicated **Payment channels** page under **Accounting** navigation (`SystemSetting` key `'payment_channels'` v2 schema preserving legacy lazy normalization and zero generic `SystemSettingResource`). Both digital account lists start empty (`defaultItems(0)`) and toggling an empty channel on inserts one blank row without fabricated destination details.

Students and applicants view configured **How to pay** channel details on Student Finance, Enrollment payment panels, and the `Submit receipt` dialog. Receipt upload (`Submit receipt`) is strictly gated on enabled digital channels (`Bank Transfer` or `E-Wallets` via `SchoolPaymentChannels::hasEnabledDigitalChannels()`); when only `Cash (Campus Cashier)` is active, no receipt upload UI is shown and server-side submission enforces that electronic uploads are turned off. When digital channels are active, `Submit receipt` serves as the primary CTA for off-campus bank transfer or e-wallet submissions with destination `channel_snapshot` capture, duplicate-submission guards, and clear walk-in guidance that onsite payments are recorded directly by Cashier/Accounting without uploading receipt evidence. Submitted and verified files across Accounting, Enrollment, and Student Finance open inside the shared `<x-document-viewer>` modal component (wrapped by `<x-payment-proof-viewer>` for receipt defaults; `#80` Admissions attachment links remain outside this scope).

Student or applicant receipt submission is an unverified claim, not a posted payment. Authorized Accounting review verifies the submitted receipt against external transfer or receipt records before creating an immutable verified posting (`Recorded` / `Applied`) preserving historical channel codes (`bank_transfer`, `gcash_manual`, `e_wallet`, `cash`) and nullable `channel_snapshot`. For walk-in students and applicants, Accounting records `Cash (Campus Cashier)` payments directly inside Student Accounts (`ViewEnrollment`) for both enrolled Students and pre-student Applicants (`student_profile_id === null`), and can map Official Receipt (OR) numbers (`MapOfficialReceiptToPayment`) inline onto verified posted payments that were posted without an OR—cleanly advancing Finance readiness so the Registrar can `Finalize enrollment` without crossing Clinic 4/6 role boundaries.

Account correction and refund-related reversal follow PRD 06's exact-result boundary: validate the external evidence or verified posting before applying an append-only correcting adjustment or reversal within one atomic transaction.

### 9.3 Transactional Email

SMTP delivers only the producer-owned transactional events specified by [baseline Section 3.3](prd_modules/00_system_definition_baseline.md#33-contextual-communication) and the owning PRDs: Clinic 1 security emails (including queued `ResetPasswordNotification` preserving the request-time reset URL/origin against canonical `APP_URL`), Clinic 2 admissions emails (`AdmissionsTransactionalMail`, `ApplicantStatusChangedMail`), Clinic 3 **Faculty-only** schedule emails (`ScheduleReleasedMail`, `ScheduleRevisionMail`, `FacultySubstitutionMail`), Clinic 4 `OfficialEnrollmentMail`, Clinic 6 `PaymentPostedMail`, and System Admin self-only `TestConnectionMail`. Student schedule notices, Faculty availability reminders, and routine operational alerts deliver **In-App only** (`OperationalEvent`, `channel = in_app`). Persist the committed business event and its stable recipient/event idempotency key before queued delivery. Consumers share the owning event instead of creating duplicate messages. Failed delivery retains retry or authorized-resend evidence while the committed institutional result remains effective. Email communicates the recorded result; the authenticated source record owns its current state.

The production requirement is one dedicated automated mailbox on an institution-owned domain, such as `notifications@the-approved-domain`, using provider-neutral authenticated SMTP. The project reference deployment uses Hostinger Business Email Starter; Laravel uses authenticated `smtp.hostinger.com` transport with TLS/STARTTLS on port 587, or the provider-documented SSL port 465 alternative, with credentials injected only through the protected deployment environment. This fixes the reference architecture and costing but does not claim institutional procurement or production readiness. An institution-owned human address may be configured as `Reply-To`, but this requirement does not create or assume a Staff mailbox suite.

Production mail readiness requires the adopted provider's domain records, including applicable MX, SPF, DKIM, and DMARC records, to be configured and verified, plus a recorded authenticated delivery test. Hostinger Business Email Starter currently publishes a per-mailbox limit of 1,000 inbound and 1,000 outbound messages per rolling 24 hours; those limits must be rechecked in hPanel if the reference deployment is adopted for production. Gmail is limited to development or manual-delivery-test evidence and is not a production-provider candidate. Automated tests continue to use Laravel's array or log mail transport and must not depend on a live provider.

Hostinger Business Email Starter is the lean project reference provider because it pairs directly with the institution's Hostinger Domain and DNS in hPanel so MX, SPF, DKIM, and DMARC records configure cleanly, while separating compute onto OVHcloud Singapore and encrypted off-host backups onto Cloudflare R2 to reduce single-provider concentration risk. That reference choice is not a purchase or readiness claim and is not universally superior. Before real production, the institution must confirm ownership, procurement, delivery evidence, limits, DNS, privacy, and operational fit. Brevo remains an evaluated alternative candidate, not a priced commitment. Because Laravel keeps the SMTP contract provider-neutral and notifications queued, idempotent, and failure-safe, adopting or later changing the provider is a deployment-configuration decision rather than an application rewrite.

---

## 11. Dependency Architecture

This section owns dependency responsibilities. `composer.json`, `composer.lock`, `package.json` and the frontend lockfile own declared constraints and resolved versions. Inspect the installed dependency graph before relying on an API. A dependency is justified by its active responsibility and compatibility with the supported runtime.

### 11.1 Active PHP Runtime

| Dependency | Architectural responsibility and benefit |
| --- | --- |
| PHP | Application runtime satisfying Composer platform constraints, required extensions and the supported deployment release |
| Laravel Framework | HTTP lifecycle, routing, validation, ORM, transactions, queues, policies, notifications, storage and testing conventions |
| Filament | Role-oriented administrative workspaces built from server-defined resources and actions |
| Livewire | Stateful, reactive server-driven interactions without a separate SPA/API application |
| Laravel Fortify | Headless authentication actions including login, recovery, verification, and two-factor foundations |
| Caresome Filament Auth Designer | Shared presentation for Filament sign-in, verification, recovery, staff activation, workspace selection, and required MFA enrollment. Fortify handles auth-screen sign-out and Filament enforces the MFA gate. |
| Spatie Laravel Permission | Persisted roles and permissions integrated with Laravel authorization |
| Spatie Activitylog | Auditable model and workflow activity where explicitly configured |
| Google Auth | Service-account credentials and identity-token creation for the optional Cloud Run solver fallback; unused by the reference same-host `local_http` deployment |
| Guzzle | HTTP transport used by Laravel's outbound integration clients |
| Guzzle PSR-7 | PSR-7 request, response, stream, and URI implementation used by the HTTP transport |

Laravel, Filament, and Livewire are selected together because TALA is a form-, table-, policy-, and workflow-heavy institutional application. They keep UI behavior, validation, authorization, and transactions in one PHP system. A separate JavaScript SPA would add an API contract, duplicated validation and authorization concerns, client-state complexity, and another deployment surface without a demonstrated baseline requirement for disconnected clients or independent frontend teams.

Runtime selection follows supported PHP/framework releases, installed-package compatibility and the deployment requirements below. Dependency upgrades retain their authorization and verification boundary.

DESIGN.md and the UI Surface Blueprint govern task-led composition within the authenticated Filament/Livewire/Tailwind and isolated public Bootstrap surfaces.

### 11.2 Declared Packages Requiring Deliberate Disposition

| Declared package | Current architectural interpretation |
| --- | --- |
| Laravel MCP | Available to expose governed AI tools or resources, but it is not a production integration boundary while its application route is disabled. |
| Laravel Tinker | Developer diagnostic utility, not a production subsystem. |
| chillerlan/php-qrcode | Declared, but no active application reference establishes a current production responsibility. |
| Spatie Model States | Declared, but no active application reference establishes state-machine ownership. |

These packages must be either connected to an approved responsibility or considered for removal in a separate dependency review. Keeping unused runtime packages increases upgrade work and supply-chain exposure. Removal is intentionally not performed as part of this architecture document.

### 11.3 Frontend Runtime

| Dependency | Architectural responsibility |
| --- | --- |
| Tailwind CSS | Utility-based styling and responsive layout, including Filament-aligned styling |
| `@tailwindcss/vite` | Tailwind compilation through Vite |
| Vite | Asset bundling and development build pipeline |
| Laravel Vite Plugin | Laravel-aware asset entry points and development integration |
| Alpine.js | Declared client-side interaction dependency; Filament/Livewire also provide their expected runtime behavior |
| Axios | Present in the default bootstrap layer, but not an architectural API client while the application entry point does not load that layer |
| Bootstrap assets | Isolated public-facing landing presentation, not the administrative component system |

Driver.js 1.4.0 has one approved optional responsibility: role-aware Quick tours inside authenticated Applicant, Student, and Staff workspaces. TALA supplies only a small wrapper for invitation, replay, role/version scope, target filtering, accessibility, reduced motion, and privacy behavior; Driver.js does not own navigation, authorization, business state, analytics, onboarding records, or a configurable tour editor. Filament's PHP `Heroicon` abstractions using Heroicons Outline are the canonical interface icon surface. The separately declared npm Heroicons package 2.2.0 has no independent production responsibility.

### 11.4 Solver and Engineering Tooling

The scheduling container uses Python 3.12 slim, Google OR-Tools 9.15.6755, Flask 3.1.3, and Gunicorn 26. Flask provides a small HTTP contract, Gunicorn provides the production process boundary, and OR-Tools owns optimization. The separation prevents Python solver dependencies from expanding the PHP web runtime.

| Engineering dependency | Responsibility |
| --- | --- |
| Laravel Boost | Version-aware application inspection and framework-documentation retrieval for AI-assisted development |
| PHPUnit | Automated unit and feature behavior checks |
| Larastan | Laravel-aware static analysis |
| Laravel Pint | Consistent PHP formatting |
| Laravel Sail | Containerized local-development option |
| FakerPHP | Deterministic-shape test data generation through factories |
| Mockery | Test doubles where an isolated collaborator is appropriate |
| Collision | Readable command-line errors and test output |
| Concurrently | Coordinates the local web, queue, and asset-development processes |

These are engineering controls, not user-facing production modules. In CI (`.github/workflows/ci.yml`), the verification pipeline runs `composer validate --strict`, `npm run build`, `vendor/bin/pint --test` across PHP source/config/routes/tests, `npm run test:js` (`node --test`), database migrations, and `php artisan test --compact` against PHP 8.2, Node 22, and MySQL 8.0.

### 11.5 Compatibility and Minimum Requirements

The minimum requirements for TALA are not determined by Laravel alone. They are derived in the following order:

1. the product requirement identifies which users, workflows, devices, and institutional conditions must be served;
2. the strictest active client or server dependency establishes a theoretical technical floor;
3. application code and enabled framework features may raise that floor; and
4. TALA-specific browser, device, and load tests determine what the project may honestly claim as supported.

A dependency floor means that older software is outside the supported design. It does not prove that every TALA workflow works on every device above that floor. Conversely, a selected deployment size is an initial operating baseline, not a guaranteed minimum capacity. These distinctions prevent framework documentation, project policy, and measured system evidence from being presented as if they were interchangeable.

#### Browser compatibility basis

Tailwind CSS 4 is the controlling general browser dependency for TALA's authenticated workspaces. Its core requires Chrome 111, Safari 16.4, or Firefox 128. Vite 7's default production targets are lower than those limits, while the isolated Bootstrap landing page supports a broader range. The system-wide floor therefore follows Tailwind rather than allowing a user to reach the public page and then encounter an unsupported authenticated workspace.

| Browser family | Technical floor or TALA qualification baseline | Status and rationale |
| --- | ---: | --- |
| Google Chrome | 111 or later | Dependency-derived floor from Tailwind CSS 4 |
| Microsoft Edge | 111 or later | TALA qualification baseline aligned with Chromium 111; direct TALA testing is still required because Tailwind names Chrome rather than Edge |
| Mozilla Firefox | 128 or later | Dependency-derived floor from Tailwind CSS 4 |
| Apple Safari | 16.4 or later | Dependency-derived floor from Tailwind CSS 4 |
| Internet Explorer | Not supported | Does not satisfy the active frontend dependency floor |
| Other browsers, embedded webviews, and proxy or mini browsers | Not claimed | May work, but require explicit qualification before being described as supported |

For operational support, TALA should qualify the current stable and immediately preceding major releases of Chrome, Edge, Firefox, and Safari available on vendor-supported operating systems, never below the technical floors above. Browser security updates remain the responsibility of the institution and user; a browser meeting only the historical floor but no longer receiving vendor security support is not an acceptable managed-client baseline.

On phones and tablets, compatibility follows the browser engine rather than a separately invented device specification: Android access requires a qualifying Chrome release, while iPhone and iPad access requires a qualifying Safari release on a vendor-supported operating system. Embedded in-app browsers and unmanaged webviews remain outside the support claim until tested.

As of **Tuesday, July 14, 2026, Philippine Time**, targeted source inspection found no active `wire:transition`, Livewire scoped component styles, service worker, or web-app manifest that raises the current floor or establishes offline capability. Introducing any of those features, or upgrading Tailwind, Vite, Filament, Livewire, Alpine.js, or Bootstrap, requires this matrix to be reassessed.

#### End-user device and browser requirements

| Requirement | Minimum supported condition | Basis |
| --- | --- | --- |
| Browser execution | A qualified browser above with JavaScript enabled | Filament, Livewire, Alpine.js, and interactive validation/actions require client-side JavaScript |
| Session capability | First-party cookies enabled | Laravel session authentication and CSRF protection depend on the browser returning the session cookie |
| Network | Stable HTTPS connectivity while using TALA | TALA is centralized and not offline-first; no arbitrary Mbps claim is made without measured payload and latency tests |
| Files | Browser file selection, upload, and download support where the user's workflow requires documents | Applicant, records, and output workflows exchange files through authenticated server requests |
| Printing | Browser print and save-as-PDF capability | Current approved printed outputs use authenticated HTML/CSS views; new Application submission uses an on-screen receipt; the current Class Roster uses a separate authenticated A4 operational print that creates no official-output event |
| Device hardware | Any device capable of running a qualified browser and the required workflow | A fixed end-user CPU or RAM value is not justified by the framework and must not be invented without device testing |

Responsive support is role- and workflow-specific. The following dimensions are **qualification targets**, not yet proof that every screen has passed compatibility review:

| User surface | Required qualification viewport | Intended use |
| --- | ---: | --- |
| Public, applicant, and student-facing workflows | 360 × 800 CSS pixels or larger | Modern phone access, including Clinic 6 account status and non-tax outputs |
| Learner-facing and selected review workflows | 768 × 1024 CSS pixels or larger | Tablet access and intermediate responsive layout |
| Registrar, finance, administrator, output-review, and timetabling workspaces | 1366 × 768 CSS pixels or larger | Desktop operational baseline for dense forms, tables, comparisons, and scheduling controls |

Mobile-responsive styling does not by itself prove mobile usability. Before publication or production acceptance, representative users must complete the relevant workflows at the target sizes without hidden actions, inaccessible controls, unreadable tables, or dependence on hover-only behavior. A learner-facing mobile commitment does not automatically make every staff administration surface a phone-supported workflow.

#### Prospective production requirements and project reference deployment

| Layer | Required runtime or project reference | Evidence classification |
| --- | --- | --- |
| PHP application | PHP 8.2 or later with Ctype, cURL, DOM, Fileinfo, Filter, Hash, Mbstring, OpenSSL, PCRE, PDO, Session, Tokenizer, and XML extensions | Laravel 12 framework minimum; PHP 8.2 is security-fixes-only through December 31, 2026, so production runtime selection must be reconsidered before that date |
| Operating system and web server | Supported 64-bit Linux environment with Nginx and PHP-FPM, or a documented equivalent; only the Laravel `public/` directory is web-accessible | TALA deployment design and Laravel security requirement |
| Database | MySQL 8.4 baseline with InnoDB, transactional storage, and tested migrations | Project-selected and documented database baseline, not merely Laravel's lowest theoretical database version |
| Stateful infrastructure | Database-backed session, queue, and cache tables; private writable application storage; writable `storage/` and `bootstrap/cache` directories; independent client-side encrypted off-host recovery using **Cloudflare R2** (`tala-sis-backups`, APAC location hint, `rclone` crypt / `restic`, 14–30 day lifecycle retention); client-owned ORICO enclosure retained as an evaluated optional offline-media candidate | Database-backed state is current configuration evidence; Cloudflare R2 is the project-selected independent off-host backup provider, while procurement, key custody, automation, ownership, optional offline media, and isolated-restore proof remain prospective operational gates |
| Long-running work | A supervised queue worker for the `scheduling` and `default` queues, with deployment-safe restart and monitoring | The database queue/job mechanism is current implementation evidence; production supervision, monitoring, alert route, and owner remain prospective requirements |
| Reference web host | **OVHcloud Singapore `VPS-2`**: 4 vCores, 8 GB RAM, 75 GB NVMe SSD, 1 Gbps public bandwidth (1 TB monthly Singapore traffic quota), standard Anti-DDoS, included provider backup, Ubuntu 24.04, true month-to-month billing with no multi-year lock-in | Project-selected reference host for the web application, MySQL, queue workers, and co-located solver, checked December 2026 on OVHcloud Asia; institution procurement, account ownership, measured sizing evidence, and production acceptance remain unproven |
| Reference domain and DNS | Prefer a bounded subdomain of a suitable existing institution-owned domain; otherwise use a separately priced institution-owned `.asia` (or `.org` / `.com`) domain and Hostinger DNS with an `A` record pointing to the OVHcloud VPS IP | Project-selected identity and routing baseline for architecture and costing, not a procurement claim; `.edu.ph` remains an optional later alias/upgrade and an ordinary domain is not accreditation evidence |
| Reference transactional email | One Hostinger Business Email Starter mailbox dedicated to automated TALA mail, with provider-neutral authenticated SMTP (`smtp.hostinger.com`, port `587` TLS) and optional institution-owned human `Reply-To` | Project-selected reference sender; procurement, ownership, published-volume recheck, DNS authentication, delivery evidence, and account handover remain production-acceptance gates |
| Scheduling service | Reference (December 2026): same-VPS Python 3.12 virtual environment running one supervised Gunicorn process on `127.0.0.1:8080`, `SOLVER_WORKER_COUNT=2`, `TALA_SCHEDULING_SOLVER_DRIVER=local_http`, seed `20260718`. Optional fallback: private `tala-scheduler-solver` Cloud Run service in `asia-southeast1` (Python 3.12 container; 8 vCPU; 16 GiB; eight solver workers; concurrency one; 360-second request ceiling; minimum zero and maximum two instances). Source identity `cloud-cp-sat-tala-timetable-v2-lexicographic-v1-deadline-v2` uses a 300-second request budget and 15-second reserve. | Same-host sizing comes from the December 2026 client-scale rerun (formulation §11.8): 160/160 meetings, zero hard violations, about 63-second median solve and about 300 MiB peak on 2 vCPU with part-time Faculty windows; same-host web responsiveness during a solve is not yet measured. For the fallback, Issue #22 activation evidence dated August 19, 2026 records revision `tala-scheduler-solver-i22-3f461a46` at 100% traffic from immutable image digest `sha256:0f5b6ce1547d67308803c84427f4d2ca68e0017cd82e0dd7eb6558951de7c789`, with private IAM and the accepted profile. The evidence proves that attributable activation only; it may drift and does not establish general capacity, optimality, production readiness, credential custody, or unchanged live state. Laravel independently exposes configured identity, last observed result identity, and active deployment evidence without conflating them. |
| Network and trust | Valid TLS, DNS, firewall controls, private credentials, and outbound HTTPS/SMTP access for approved integrations | Security and integration requirement |

For the scheduling row, a **solver worker** is one CP-SAT search thread inside a request, while **concurrency one** means one HTTP solver request at a time per service instance. The settings are not interchangeable. Deployment, traffic, provider compatibility, and observed Cloud behavior require separate operational evidence even when the source implementation and local acceptance are complete.

The project reference **OVHcloud Singapore `VPS-2`** (4 vCores, 8 GB RAM, 75 GB NVMe SSD) co-locates Nginx, PHP-FPM, Laravel, MySQL, supervised queue workers, and the loopback CP-SAT solver on true month-to-month billing without multi-year lock-in. Its four vCores and 8 GB RAM supply proportionate headroom for concurrent web requests, database queries, and the two-worker solver (`SOLVER_WORKER_COUNT=2`), leaving two vCores free for Nginx, PHP-FPM, and MySQL during generation. This reference choice does not prove sufficient capacity or institutional procurement. Any adopted host still requires monitoring of concurrent users, database size, document-upload volume, queue depth, response time, and recovery activity; sustained memory pressure, swapping, disk pressure, slow database queries, queue delay, or missed response/recovery objectives must trigger resizing or separation of the database and workers. Node.js is used only for building frontend assets when deploying from source. Python 3.12 is required on the host for the co-located solver; Docker is not. Web response time during a solve remains an explicit post-provisioning acceptance measurement.

#### Development and build requirements

| Tool or service | Minimum or project baseline | Why it is required |
| --- | --- | --- |
| PHP | 8.2 or later | Matches Laravel 12 and the Composer platform contract; PHP 8.2 receives security fixes only through December 31, 2026 |
| Composer | Current supported Composer 2 release | Installs and validates PHP dependencies |
| Node.js | `^20.19.0` or `>=22.12.0` | Exact installed Vite 7 engine requirement; this excludes Node 21 and Node 22.0–22.11 rather than implying that every intermediate release is compatible |
| npm | A release supported by the selected Node.js version | Installs and builds the locked frontend dependency graph |
| MySQL | 8.4 project baseline | Matches the documented data-platform target for migrations and tests |
| Python | 3.12 with the pinned solver requirements | Required only when developing or testing the external scheduling service locally |
| Supported browsers | The qualification matrix above | Required for visual, interaction, print, upload, and responsive verification |
| Docker or Laravel Sail | Optional | Reproducible local environment option, not a mandatory production dependency |

The development operating system is not fixed by the architecture. Windows and supported Linux environments are acceptable when they can run the required versions and reproduce the same application, database, asset-build, test, and solver contracts.

#### Compatibility and capacity verification rule

The browser support statement must be backed by recorded manual or automated real-browser evidence for critical flows, including public navigation, authentication and session behavior, applicant document handling, student finance and printable outputs, Filament tables/forms/modals, staff authorization failures, and scheduling submission and result review. PHPUnit component and feature tests remain necessary but do not prove browser layout, JavaScript interaction, printing, or viewport usability. Any automated browser-test dependency requires its own approved dependency change; until then, a dated manual compatibility matrix is acceptable evidence.

Production sizing must similarly be qualified with realistic data and concurrency rather than inferred from a successful local run. The institution must record the tested dataset, concurrent-user model, request mix, queue workload, solver invocation pattern, response-time objective, error rate, and resource measurements. For CP-SAT, the record must also include demand, candidate, variable, and constraint counts; solver status; coverage; hard-constraint validation; objective bound and relative gap when a solution exists; and OOM or timeout evidence. Compatibility and sizing evidence must be refreshed before production acceptance and after a material dependency, topology, scheduling-rule, or workload change.

---

## 12. Planned Deployment, Networking, and Operations

**TALA is not deployed to institutional production.** The following views describe the selected project-reference design and prospective production controls. Source code, local defaults, a dated Cloud Run qualification, and the December 2026 local capped-container rerun are implementation or configuration evidence; they do not prove that the VPS, domain, mailbox, TLS endpoint, production queue supervision, or recovery path has been provisioned.

### 12.1 Network Architecture for Deployment

```mermaid
flowchart LR
    subgraph Clients["Browsers and project-reference naming"]
        Browser["Browsers<br/>public, Applicant, Student, Faculty, Staff"]
        DNS["Hostinger DNS<br/>institution subdomain or .asia / .org / .com domain"]
    end

    subgraph Host["Planned OVHcloud Singapore VPS-2 — one failure domain"]
        Nginx["Nginx<br/>HTTPS (Let's Encrypt) and TLS entry"]
        Laravel["PHP-FPM / Laravel<br/>Filament and Livewire"]
        Database[("Private same-host MySQL<br/>records, sessions, queue, cache")]
        Files["Private application files"]
        Worker["Supervised Laravel queue workers"]
        Solver["Supervised CP-SAT solver<br/>Gunicorn on 127.0.0.1, 2 workers"]
    end

    subgraph External["External services — separated provider boundaries"]
        Mail["Hostinger Business Email Starter<br/>reference SMTP sender"]
    end

    Browser -.->|DNS lookup| DNS
    DNS -.->|name resolves to host| Nginx
    Browser -->|user-facing HTTPS / TCP 443| Nginx
    Nginx -->|local FastCGI; web requests| Laravel
    Laravel <-->|same-host private access| Database
    Laravel <-->|authorized file access| Files
    Worker <-->|claim jobs; read and write records| Database
    Worker <-->|loopback HTTP solver request and response| Solver
    Worker -->|authenticated SMTP / STARTTLS TCP 587| Mail
```

**Diagram legend (planned view):**

| Mark | Meaning |
| --- | --- |
| Solid arrow | Planned communication; two arrowheads show an exchange in both directions. |
| Dashed arrow | DNS name-resolution relationship only, not a web-request path. |
| Framed group | Client/naming, reference-host, or external-service boundary; it does not assert provisioning. |

The queue worker is a separate supervised process on the same reference VPS, not an additional server. MySQL and private files are inside that VPS boundary; the diagram grants neither a public database route nor a public file store. The solver listens only on the host loopback interface, so it has no public route and needs no invocation credential; the host firewall still exposes only the web entry. Port 443 describes the selected HTTPS web entry; port 587 describes the documented Hostinger reference SMTP submission option, not the local mail configuration or a mandatory port for every future provider. Same-host database and FastCGI details remain deployment-configurable, so no network port is assigned to them here.

Repository evidence provides a MySQL connection, database-backed sessions, queues, and cache, private local storage, a `local_http` solver client for the selected same-host solver, and an optional Cloud Run client that obtains an audience-bound Google ID token from a configured service-account credential file. The example environment instead runs locally at `http://localhost` with loopback MySQL, log mail, and the local solver stub. Since December 2026 the repository contains reference production setup in `cloud/vps/` (one-time `provision.sh` for Nginx, PHP-FPM, MySQL, firewall, Supervisor, cron and Let's Encrypt TLS; `deploy.sh` for updates), explained in the [VPS deployment guide](developer-guides/vps-deployment.md); it has not yet been run against a provisioned production host. Its `bootstrap/app.php` scopes forwarded proxy-header trust strictly through `TRUSTED_PROXIES` (disabled/`null` by default when unset or blank, accepting explicit comma-separated reverse-proxy IPs/CIDRs or explicit `*` opt-in), attaches global `SecurityHeaders` middleware (`X-Frame-Options`, `X-Content-Type-Options`, `Referrer-Policy`, `Permissions-Policy`, baseline `Content-Security-Policy`, and HTTPS-only production `Strict-Transport-Security`), and runs all 7 recurring jobs via `routes/console.php` (`enrollment:release-expired-reservations`, `enrollment:dispatch-window-notifications`, `grades:mark-late-rosters`, `grades:notify-grade-entry-open`, `grades:lapse-overdue-inc`, `scheduling:reconcile-stale-runs`, and `notifications:prune-read`, each with `withoutOverlapping()`). Deployment must reconcile `TRUSTED_PROXIES` with actual Nginx forwarding and hostname/TLS configuration, set the production HTTPS `APP_URL` and `SESSION_SECURE_COOKIE=true`, run `php artisan schedule:run` from host cron alongside the queue worker, and prove the chosen entry path before exposure. The reference domain/DNS, Hostinger mailbox, solver process supervision, and (only if the Cloud Run fallback is adopted) external-host credential custody remain unprovisioned or unproved production decisions, as described in Sections 8 and 9.

The project reference uses one **OVHcloud Singapore `VPS-2`** (4 vCores, 8 GB RAM, 75 GB NVMe) as a lean, self-managed starting point with true month-to-month billing, not as a highly available or indefinitely scalable platform. Separating compute (**OVHcloud Singapore**), domain/DNS and transactional SMTP (**Hostinger**), and independent encrypted off-host backups (**Cloudflare R2**) across three provider boundaries avoids single-account provider lock-in while keeping DNS and mail authentication unified in hPanel. If adopted, the institution must control each owner account with MFA, delegated developer access, renewal and recovery ownership, and protected runtime credentials. Portable DNS records, provider-neutral SMTP, an independent encrypted off-host backup, and measured resource monitoring are required escape and operations paths, not proof of procurement or readiness. The intermittent solver runs on the same VPS (Section 9.1): its measured client-scale footprint, about one minute and roughly 300 MiB per generation, fits comfortably inside `VPS-2` and removes a separate solver billing account and credential. Because `SOLVER_WORKER_COUNT=2` leaves two vCores free for web and database requests on the four-vCore host, co-tenancy pressure is bounded; web response time during generation remains an explicit post-provisioning acceptance check, and Cloud Run remains the separation path if that measurement or a larger workload requires it.

### 12.2 OSI Networking Layer Mapping

```mermaid
flowchart TB
    L7["L7 Application<br/>Service messages<br/>TALA: HTTP requests, loopback solver request, SMTP"]
    L6["L6 Presentation<br/>Representation and encryption<br/>TALA: HTML/JSON and TLS or STARTTLS"]
    L5["L5 Session — conceptual<br/>Interaction continuity<br/>TALA: authenticated browser cookie and Laravel DB session lifecycle"]
    L4["L4 Transport<br/>End-to-end delivery<br/>TALA: TCP 443 web entry; TCP 587 reference SMTP"]
    L3["L3 Network<br/>IP addressing and routing<br/>TALA: client to VPS; VPS to external providers"]
    L2["L2 Data Link<br/>Framing on each local link<br/>TALA: Ethernet or Wi-Fi where used on an access segment"]
    L1["L1 Physical<br/>Signals over media<br/>TALA: wired, fiber, or radio links; actual paths unverified"]
    L7 --> L6 --> L5 --> L4 --> L3 --> L2 --> L1
```

This is a **presentation mapping of the Section 12.1 traffic**, not a claim that TALA implements seven separate protocols. Modern Internet applications use a TCP/IP stack whose application functions do not map exactly to OSI Layers 5–7. Laravel's authenticated session is an application mechanism used as a Layer 5 analogy, not a discrete OSI session protocol; TLS and data representation are likewise shown under the conceptual presentation function. Layers 1–2 describe only generic local links along the path and do not assert Servitech's actual campus LAN, equipment, or physical media. DNS is an application-level name-resolution service, not a transit hop for browser HTTP traffic.

### 12.3 Backup, Recovery, and Operational Architecture

```mermaid
flowchart LR
    subgraph Primary["Prospective primary VPS failure domain"]
        DB[("Authoritative MySQL")]
        FS["Required private files"]
        Export["External consistent export<br/>manifest and integrity checks"]
        Encrypt["Client-side encryption"]
        DB --> Export
        FS --> Export
        Export --> Encrypt
    end

    subgraph Independent["Independent provider and account boundary"]
        Repo["Private encrypted off-host repository<br/>Cloudflare R2 (tala-sis-backups, APAC)"]
    end

    subgraph Recovery["Institution-controlled recovery boundary"]
        Workstation["Authorized isolated restore<br/>Infrastructure Custodian"]
        Offline["Optional encrypted offline copy<br/>only if approved and verified"]
    end

    Encrypt -->|scoped transfer; verify generation| Repo
    Repo -->|select and verify generation| Workstation
    Workstation -.->|optional repository copy and rotation| Offline
```

This separate recovery view preserves the planned independent-backup and optional offline-copy controls without making them part of normal browser or payment traffic. It depicts a **required prospective production capability**, not an operating backup job or successful restore. The provider-neutral [deployment and recovery runbook](TALA-Deployment-Recovery-Runbook.md) owns the execution and evidence procedure; **Cloudflare R2** (`tala-sis-backups`, APAC, client-side encrypted via `rclone` crypt or `restic` through `/etc/default/tala-backup` `BACKUP_OFFHOST_CMD`) is the project-selected off-host repository, while the client-owned ORICO enclosure remains an evaluated optional offline-copy candidate.

Philippine privacy authority requires a proportionate continuity process covering personal-data backup, restoration, remedial time, and periodic review/testing. It does not prescribe a numeric recovery objective. The following is therefore a **provider-neutral prospective production contract**, not a law- or Servitech-mandated policy, SLA, capstone journey requirement, current control, or achieved recovery claim:

- The live MySQL database and private application storage are the sole authoritative operational source. Backups are time-bounded disaster-recovery copies and never remove, archive, or replace live `Completed`/alumni, academic, enrollment, account, or official-output records.
- OVHcloud's included provider VPS backup is the reference topology's supplemental infrastructure-recovery point. An independent copy must remain outside the primary OVHcloud provider, failure, and owner-account boundary before real production.
- One non-overlapping operating-system job creates a transaction-consistent export of authoritative application data, required private documents and reproducible official-output source files, plus a manifest containing backup time, application revision, migration state, and integrity evidence. Authoritative audit, payment, email-idempotency, and correction evidence are protected. Rebuildable caches and sessions, temporary exports, replaceable build files, Git-held source, and recovery secrets are excluded or rebuilt.
- The export is encrypted client-side before it leaves the host and is written to a private institution-owned off-host repository. The selected provider must support scoped credentials, integrity verification, recovery, institution-owned billing, and the institution's approved processor and international-transfer safeguards. Provider-side encryption is supplemental.
- Cadence, retention, retry, alerting, integrity checks, and isolated-restore frequency are fixed in the deployment runbook against the approved recovery objectives and measured data volume; they are not TALA UI behavior.
- **Cloudflare R2** (`tala-sis-backups`, APAC, Public Access OFF, 14–30 day lifecycle auto-delete, scoped API token `tala-vps-backup`) with client-side encryption (`rclone` crypt or `restic`) wired into `cloud/vps/backup.sh` via `BACKUP_OFFHOST_CMD` is the project-selected automated independent off-host backup layer outside both the OVHcloud VPS and Hostinger DNS/mail boundaries. The client-owned ORICO enclosure with independent encrypted drives remains an evaluated optional offline-copy candidate. Neither is considered operating until procurement, privacy/DPO approval, key custody, automated verification, and isolated-restore evidence are completed.
- Before production acceptance, an isolated end-to-end restore records the selected generation, measured data loss, measured restoration duration, integrity result, critical-journey result, owner, and remediation.
- TLS renewal, host patching, least-privilege credentials, firewall controls, queue/disk/database/HTTP/integration monitoring, log rotation, and escalation remain part of the production operating baseline.
- VPS/database separation or resizing remains evidence-triggered by workload, maintenance, or tested recovery results rather than the 47-person synthetic acceptance profile.

Selecting a provider is not proof of recovery. Production still requires an implemented consistent export, monitored scheduling, current verified generations, scoped credentials, retained keys, and successful restoration. The institution remains the Personal Information Controller and owns the selected host, backup-provider, domain/DNS, email, billing, and recovery accounts. Its privacy/DPO authority approves the processor, transfer, retention, optional removable-media, and lawful-disposal rules. A named **Infrastructure Custodian** operates monitoring, recovery, and escalation. Developers may configure and document the mechanism during deployment but must not retain sole owner credentials after handover.

The primary host receives only a repository-scoped credential. The client-side encryption/recovery key is not stored solely on that host, with its provider, or in the selected backup provider; controlled institutional recovery copies are required. No credential, personal-data payload, provider control, shell command, media command, or restore action appears in TALA. Exact custody and recovery operations remain outside TALA at the hosting infrastructure and institutional custodian boundary.

`SYS-003` (`App\Filament\Pages\SystemHealth`) presents a compact operational status summary banner (`Last checked` in `Asia/Manila`, inline breakdown, `Refresh status` action, and stale-capture warning when needed) above a 4-card live local health grid (`App & Database` with read-only DB and private local storage checks plus a `Technical details` slide-over; `Job Queue` with pending/failed counts, sanitized `Inspect failed jobs`, and `Retry failed jobs`; `Mail / SMTP` with sanitized transport diagnostics and rate-limited self-only `Send test email`; and `Scheduling Solver` with driver/mode, rate-limited `Check solver` `/health` probe, and `Solver runs & reports` slide-over), followed by the static boundary note: *"Automated database backups and disaster recovery are managed at the hosting infrastructure level."* Every card uses the canonical status vocabulary (`Available`, `Needs attention`, `Unavailable`, or `Not recently checked`) and never exposes provider controls, shell commands, or restore actions. Standalone CLI commands (`tala:operations:record-backup-evidence` and `tala:operations:record-restore-evidence` in `app/Console/Commands/`) remain available to append strictly allowlisted operational events into `operational_events` without performing backup, restore, provider, media, or shell operations. `SYS-004` projects allowlisted institutional changes, system events, and output-access evidence directly from their authoritative stores and provides the fixed privacy/retention boundary without a parallel audit store or generic report export.

Recovery first provisions or validates clean infrastructure and restores the newest valid independent generation into isolation. A primary-host provider backup may accelerate infrastructure restoration, but newer independent authoritative data must then be reconciled. If the primary independent source is unavailable, the deployment runbook selects the next verified source, including an approved offline copy when one exists. Before authorized cutover, the custodian verifies the manifest, database, private files, authentication, and critical journeys; invalidates restored sessions; clears rebuildable caches; reconciles queued/integration work idempotently; and reapplies any externally recorded lawful disposition made after the selected generation.

The prospective-production **recovery-point objective (RPO) is six hours**: the project targets losing no more than six hours of authoritative database and private-file changes after a serious failure. The **recovery-time objective (RTO) is eight elapsed hours**: after recovery is formally declared and the required accounts, keys, media, infrastructure, and personnel are available, the project targets restoring the core authenticated SIS with verified authoritative data within eight hours. External integrations may remain explicitly degraded. These are planning targets to test, not Servitech policy, law, SLA, current capability, or capstone acceptance criteria, and they do not become achieved until operational restore evidence proves them.

As of **December 2026**, the provider-neutral recovery contract is defined, Cloudflare R2 (client-side encrypted via `rclone` crypt / `restic`) is the project-selected off-host repository, and the ORICO offline layer remains an evaluated optional candidate. No tracked evidence yet proves final provider provisioning, production automation, alert delivery, named-person assignment, current retained generations, optional media rotation, or a successful end-to-end restore. Those remain production gates and must never be presented as operating controls before evidence exists.

The client-supplied **ORICO 9548U3** is retained only as evaluated optional offline-copy hardware. Its host connection is USB 3.0 Type-B with a maximum interface rate of 5 Gbps; internally it uses a SATA 3.0 bridging scheme for compatible SATA HDDs. ORICO specifies push-pull installation, Windows/macOS/Linux compatibility, a built-in 150 W power supply for the four-bay version, and a maximum supported capacity of 64 TB. The priced two-drive 4 TB scenario is conservative planning evidence, not a legal, capstone, or production requirement derived from 47 people. If selected, each independent drive must hold the approved encrypted repository with measured free-space headroom; the remaining bays do not authorize unmeasured purchases or an undocumented RAID conversion. Sources: [ORICO 9548U3 product specification](https://www.orico.cc/index/product/detail/2056.html?mtpl=1) and [ORICO 95U3 series manual](https://orico.cc/storage/attachments/20250415/f593f8ef0bbef6c65c90e7a9b049dc36.pdf).

Removable-media use, encryption, custody, and disposal must follow the institution's privacy and security policy and [NPC Circular No. 2023-06](https://privacy.gov.ph/wp-content/uploads/2024/03/NPC-Circular-Repeal-16-01-Signed.pdf).

### 12.4 Degraded and Failure Behavior

| Unavailable component | Required safe behavior |
| --- | --- |
| Scheduling solver process | A generation attempt fails visibly and may be retried; already published schedules remain authoritative and available. Authorized staff retain controlled manual scheduling as continuity. |
| Queue worker | Queued solver and email work waits durably while ordinary synchronous pages continue where safe. A production deployment must alert its assigned operator and support safe worker restart without duplicating idempotent effects; the current alert route and owner are not yet evidenced. |
| Configured SMTP provider | The underlying institutional transaction remains valid. Delivery is retried or recorded as failed for operational follow-up. If measured volume, delivery, limit, or operational evidence requires a provider change, switch through protected SMTP configuration without rewriting the notification domain behavior. |
| Domain or DNS provider | New name resolution or renewal failure can make web and mail entry unavailable. Keep institutional ownership, MFA, delegated access, renewal controls, current DNS records, and a documented transfer/recovery procedure; never treat email as the source of truth. |
| Primary web host or MySQL | Web workspaces are unavailable. Recovery validates clean infrastructure and restores the newest valid independent generation in isolation. A provider backup may accelerate infrastructure recovery but is supplemental and must be reconciled with newer independent data. An approved offline copy is a fallback only when the deployment runbook includes one. Cutover requires manifest, data, private-file, authentication, critical-journey, queue/integration, session/cache, and post-backup-disposition reconciliation against the approved recovery objectives. |
| Scheduled backup job | Prevent an overlapping run, follow the deployment runbook's retry and alert policy, and mark the local protection result overdue when the configured objective is missed. The application may continue where safe, but no healthy recovery claim is allowed without a current verified generation. |
| Independent backup provider or scoped credential | The application may continue temporarily, but the independent recovery point is impaired. Do not redirect the only independent copy into the primary host's failure boundary. Restore scoped access or an approved equivalent destination, create and verify a catch-up generation, then clear the overdue state. |
| Client-side recovery key or institutional recovery copy | Recovery stops without exposing or guessing the secret. Escalate to the institutional custodian, use the separately controlled recovery copy, and rotate credentials only through the recovery runbook. Loss of every copy is an unrecoverable-generation failure, not an application reset path. |
| Optional offline enclosure or drive | The live system and independent off-host copy remain authoritative. Quarantine the failed component and follow the approved media-replacement and verification procedure; an optional offline layer never becomes a TALA application dependency. |

TALA is a centralized web system, not an offline-first application. Loss of campus internet, the application host, or the primary database therefore requires institutional contingency procedures. The system must never portray cached, redirected, emailed, or solver-produced information as authoritative when the corresponding server-side transaction was not completed.

### 12.5 Capstone Acceptance versus Prospective Production

Capstone acceptance does **not** migrate a client production database. It proves only the approved new-system journeys and their cross-role handoffs using bounded synthetic seed and acceptance data derived from authorized evidence.

The coordinated acceptance envelope uses **47 synthetic current-Student shapes, six cohorts, nine Faculty, and ten rooms**. Those counts come from an **undated supplied snapshot** whose collector, approval reference, peak usage, applicant volume, document volume, and concurrent-user model are not established. They therefore define synthetic acceptance shapes only; they are not a production population, capacity result, annual forecast, or service-level basis. The source file remains unchanged until an attributable snapshot date and owner are supplied.

Larger datasets are permitted only as explicitly labelled synthetic structural or stress fixtures with their own disclosed purpose and limits. They must not be presented as Servitech forecasts. Procurement of production object storage, backup media expansion, production-data migration tooling, proof of the prospective production recovery controls, or a `.edu.ph` registration is **not a prerequisite for capstone journey acceptance**. Those remain later production procurement and operational-acceptance gates and may be discussed in the research paper only as requirements or plans, never as achieved capability. TALA can operate on an institution-approved custom domain or suitable existing subdomain; an ordinary domain is routing and identity infrastructure, not proof of accreditation.

---

## 17. Risks and Decision Summary

### 17.1 Principal Risks

| Risk | Architectural response |
| --- | --- |
| A single primary web host and co-located MySQL form one failure domain | Require an independently controlled encrypted off-host repository, supplemental provider backup/snapshot where available, measured restore evidence, and explicit scale/separation triggers. Provider procurement, named-person assignment, automation, current generations, alert delivery, optional media, and achieved restore evidence remain unproved |
| A selected off-host provider may process Philippine personal data outside a guaranteed Philippine location | Require institution-owned billing, privacy/DPO approval, processor and international-transfer safeguards, scoped credentials, client-side encryption, verified location/contract treatment, and a current provider review before production use; the R2 `apac` hint is candidate evidence, not a residency guarantee |
| Backup credentials, optional media, or retention can fail independently of application availability | Keep controlled recovery-key copies, integrity checks, non-overlapping jobs, overdue alerting, provider-independent recovery evidence, and isolated restore tests; add offline media only when the approved deployment plan assigns custody and proves recovery |
| The project-reference stack spans three separate provider accounts (OVHcloud VPS, Hostinger Domain/DNS/Email, and Cloudflare R2) | Institution ownership, MFA, delegated developer access, renewal calendar/contact, documented DNS/deployment records, provider-neutral SMTP, and an independent client-side encrypted off-host backup eliminate single-provider concentration while preserving portable escape paths; production adoption and handover remain operational gates |
| Database queue/cache can contend with transactional workload | Index and monitor queue tables, bound retries and payloads, keep jobs idempotent, and move queue/cache to dedicated services when measurements justify it |
| Solver service is externally hosted and may time out or be unreachable | Immutable request snapshot, authenticated calls, bounded timeout, visible failure, safe retry, Laravel revalidation, and no automatic publication |
| Payment events can be duplicated, delayed, forged, or reordered | Verify signatures, persist provider identifiers, process idempotently, lock authoritative records, and never trust browser redirects |
| Email can be delayed or rejected | Queue delivery, record failures, retry safely, and keep institutional state independent of delivery |
| Email volume or delivery needs can exceed the selected mailbox | Measure peak traffic and delivery evidence, monitor the provider's current rolling limits, and quote an authenticated SMTP upgrade or fallback only when the evidence triggers it |
| Incomplete curriculum, room, faculty, or calendar data can make schedules infeasible | Readiness validation, explicit diagnostics, correction workflow, and human review |
| Declared but unused dependencies increase maintenance and supply-chain surface | Periodically prove responsibility, update deliberately, and remove only through a separately reviewed dependency change |
| Provider prices, tax treatment, and exchange rates change | Date the estimate, retain formulas, monitor billing, and refresh quotations before procurement |
| Capstone claims may outrun the available evidence | Separate implemented, tested, demonstrated, accepted, deployed, and measured claims |

### 17.2 Final Architecture Decisions

- Use one Laravel 12 application and one centralized MySQL record for cross-domain integrity. Reconsider the runtime before PHP 8.2 security support ends on December 31, 2026 and before Laravel 12 security support ends on February 24, 2027; any Laravel 13 move remains a separate dependency-compatibility, PHP-platform, and deployment decision rather than an implied immediate upgrade.
- Organize the code by business responsibility while acknowledging that the current structure is a layered monolith, not a strictly isolated modular monolith.
- Use synchronous requests for immediate workflows and queues for slow or externally dependent supporting work.
- Keep domain state changes transactional; use events for notification and extension, not as the authoritative transaction.
- Use Filament and Livewire for role-based institutional workspaces instead of introducing a separate SPA without a demonstrated requirement.
- Use one shared responsive shell, deterministic role entry, consistent navigation, contextual breadcrumbs/back links, one-H1/one-primary-action hierarchy, and the approved TALA visual/component tokens from the UI Surface Blueprint. Its coverage inventory governs required behavior without prescribing a fixed route, page, component, or design-frame count.
- Isolate OR-Tools in a private Python service because its runtime and scaling needs differ from the web application.
- Treat solver output and payment redirects as untrusted inputs until Laravel validates authoritative evidence.
- Keep preliminary review acceptance, admission, externally supported Registrar enrollment clearance, derived readiness and official-Student creation as distinct facts. Clinic 2 publishes one shared Ready Applicant projection; Clinic 4 alone creates the Student identity during official-enrollment finalization.
- Keep academic authority, curriculum, calendar, Class Offerings, candidates, and published timetable versions as distinct exact-Term facts. Multiple First, Second, or Special Terms may operate concurrently; Clinic 3 prepares Draft Class Offerings from authoritative demand inputs and publishes one whole-term immutable timetable per exact Term; Registrar confirms offerings, CP-SAT never creates or merges them, and candidate repair never silently moves meetings or relies on hints as a minimal-change guarantee. Clinic 4 alone applies released academic facts to exact-Term eligibility, places students, reserves capacity, and produces the enrolled schedule/COR projection. Special Terms reuse this architecture with approved schedule/hour evidence and no Summer/tutorial subsystem or universal load default.
- Keep the approved term-level Examination Period as a source-labelled informational projection across Registrar, Academic Head, Faculty, and Student contexts. Exact class arrangements remain Faculty-owned; no class-level exam record, scheduler, resources, generic events, email, output, or financial hold is introduced without a later exact central-schedule authority.
- Keep curriculum evaluation distinct from exact-Term registration. Clinic 4 stores versioned proposed course registrations inside one Registration Case and uses five accountable checkpoints. Terminal reopening retains that same case and restores no checkpoint automatically. An unreleased or unsatisfied prerequisite excludes only its dependent course; a later satisfying result uses ordinary Adjustment rather than a provisional grade, permission record, standalone Study Plan, policy-driving Regular/Irregular status, generic override engine, or global financial hold.
- Keep every-term finalization generic and atomic; first Student-profile/number/access creation is a conditional idempotent effect of the person's first official enrollment, not an admissions handover.
- Keep final-grade calculation outside TALA and the official academic record inside it. Clinic 5 accepts one controlled final result per official roster row, releases complete rosters through Registrar, preserves immutable result/lifecycle/transcript history, and derives term weighted average, cumulative GWA, curriculum evaluation, factual academic enrollment effect, exact active-case impact review, and completion without a gradebook, policy DSL, what-if audit, or transcript-template editor. Every initial release, INC resolution, or correction recomputes affected cases but never mutates enrollment. Partial release produces **Grades not complete**, and fixed term/cumulative labels remove the per-term terminology workflow. Every `INC` has the fixed one-year completion deadline and `CompletionOverdue` state, with hourly `grades:lapse-overdue-inc` (`LapseOverdueIncGradesCommand`) configured in `routes/console.php` to lapse unresolved `INC` outcomes past `inc_completion_grace_days` to `5.00` (`INC_LAPSED`) and reconcile student academic standing (see §5.3).
- Retain externally verified TESDA-linked competency evidence only when an approved Curriculum Version names the requirement. TESDA/accredited entities own assessment and certification; Registrar records append-only results. The default is tracked-only, while any completion effect requires exact Servitech curriculum authority. Do not create TESDA operations or infer grade, unit, average, prerequisite, finance, email, or TOR behavior.
- Keep Accounting authority outside a general finance platform. Clinic 6 uses a versioned Program-and-Term Fee Plan (supporting `fixed` charges and approved `per_unit` rates materialized from actual enrolled units via `FeePlanCalculator` with `fixed`/`percentage`/`balance` obligations) for ordinary cases, an exact externally calculated `AuthorizedIndividualAssessment` for the four bounded exceptions, one continuous same-human-subject/RegistrationCase Term Account, append-only Approved Coverage, exact current-due payment evidence, obligation-keyed postings with deterministic bounded application and inline Official Receipt (`OR`) mapping (`MapOfficialReceiptToPayment`) on verified posted payments, append-only corrections, and bounded Clinic 4/5 projections without global Fee Rule precedence, a silent fallback, scholarship/accommodation management, generic allocation, prior-debt allocation, Billing Slip generation, global holds, or a report hub. `Person` is a documentation label for identity continuity, not a universal master record.
- Use the fixed versioned **TALA Standard TOR — Servitech v1**. Registrar may issue it after PRD 05 readiness; physical signing, sealing, delivery, courier, and CAV remain external. Do not add a transcript-template builder or generic document engine.
- Account Statement/SOA includes verified payment acknowledgment as one authenticated non-tax output. Existing authorized printable payment records read retained original posting/allocation facts and attributable reversal history, with current identity and viewing/copy time labelled truthfully. Preserve actually retained issued artifacts and authorized access. Accounting remains responsible for registered invoices or other BIR-required documents outside TALA.
- Keep HEMIS, Enrollment List, Promotional Report, List of Graduates, Special Order, CAV-supporting records, and other regulator-prescribed submission/certification work external until Servitech supplies an exact applicable authority and format. Retain trustworthy source records without adding speculative fields, a generic Reports surface, or a submission engine.
- Show only locally recorded evidence in System Health; use plain language for provider and physical-backup facts that were not recently checked, with source/as-of/boundary under technical details. Keep Governance & Audit read-only and say **Automatic record disposal is not available in TALA. Follow the institution's approved privacy and records procedure.** Preserve the exact no-automatic-disposal boundary in technical detail without claiming to assess external compliance.
- Use a separated three-provider **project-selected reference deployment and costing baseline**: **OVHcloud Singapore `VPS-2`** (4 vCores, 8 GB RAM, 75 GB NVMe, Ubuntu 24.04, true month-to-month billing with zero multi-year lock-in) for the self-managed Laravel/MySQL/queue/co-located-solver host; **Hostinger** for a bounded subdomain of an existing institution-owned domain or a separately priced institution-owned `.asia` (or `.org`/`.com`) domain with Hostinger DNS and **Business Email Starter** (one dedicated automated-sender mailbox); **Let's Encrypt (Certbot)** for TLS; and **Cloudflare R2** (`tala-sis-backups`, APAC, client-side encrypted) for independent off-host backups. `VPS-2` offers proportionate reference headroom for enrollment, grading, queues, integrations, backup activity, and two-worker CP-SAT solves while leaving two vCores free for web requests, though it does not prove measured capacity, institutional procurement, or production readiness. Keep application and recovery contracts portable so the institution may adopt equivalent providers if current evidence requires it.
- Keep `.edu.ph` as an optional future institutional-identity upgrade or alias after PHNET recognition evidence and current institutional authorization are available. It does not block capstone acceptance or initial deployment, and neither an ordinary domain nor a `.edu.ph` registration is by itself proof of accreditation.
- Keep Laravel SMTP provider-neutral while using Hostinger Business Email Starter as the project reference sender through authenticated `smtp.hostinger.com` with TLS/STARTTLS port 587 or documented SSL port 465. Require applicable MX, SPF, DKIM, DMARC, and delivery evidence before real production; keep Gmail development/manual-test only and automated tests on array/log transports; and retain Brevo only as an evaluated alternative candidate.
- Require every selected host, domain, mailbox, backup, and recovery account to be institution-owned, MFA-protected, and governed by renewal and recovery controls. Use delegated developer access rather than shared owner credentials, keep secrets only in the deployment environment, and retain an independently controlled encrypted backup outside the primary-host failure and owner-account boundary.
- Treat the six-hour RPO as a prospective target of no more than six hours of recent authoritative-data loss and the eight-hour RTO as a prospective target of restoring core service within eight elapsed hours after recovery is declared and prerequisites are available. They are project planning targets, not law, Servitech policy, SLA, capstone acceptance, current capability, or achieved results. The deployment runbook must define the adopted provider, cadence, retention, retry, alerting, key custody, and isolated-restore evidence needed to support them.
- Keep OVHcloud's included provider VPS backup supplemental in the project reference topology; never treat any same-provider backup as the independent six-hour off-host layer.
- Keep **Cloudflare R2** (client-side encrypted via `rclone` crypt / `restic`) as the project-selected independent off-host backup repository and the client-owned ORICO enclosure as an evaluated optional offline-copy candidate. Neither is a live system, archive database, RAID requirement, TALA application surface, or proven operational control until the provisioning and isolated-restore gates are satisfied.
- Keep the selected host, email, domain/DNS, backup-provider, billing, and recovery accounts institution-owned; assign named Infrastructure Custodian and privacy/DPO responsibilities; keep scoped provider credentials and controlled recovery-key copies; and do not claim operation until provider selection, procurement, automation, monitoring, and restore evidence exist.
- Use a fixed lexicographic scheduling-quality hierarchy after hard feasibility; do not retain equal weights, editable constraint profiles, preferred times, generic overrides, or an accuracy percentage as product behavior.
- Run the solver on the same VPS over loopback (December 2026 decision, Section 9.1), keeping the 8-vCPU/16-GiB Cloud Run profile and its historical scaling evidence as the optional separation fallback, while treating formula, broader internal-contract, queue-behavior, and accepted-result conformance as unproven; keep the verified current Laravel timeout ordering distinct from the Cloud Run service request ceiling, and change the profile only when reconciled compatibility, workload, formulation, or telemetry evidence justifies it.
- Use a lean single-node topology only with explicit recovery controls and measured upgrade triggers.
- Measure value against total ownership cost and client baseline evidence, not infrastructure price alone.

This target architecture is suitable to guide a bounded institutional deployment that prioritizes integrated records, local control, transparent business rules, and a lean project-reference fixed-cost baseline. It is not evidence that institutional procurement, production deployment, operational controls, complete TCO, or savings have been achieved, and it is not presented as a high-availability enterprise platform, a general-purpose timetabling suite, an offline-first application, or a substitute for operational governance.

The architecture is aligned to the standalone PRDs and is ready to constrain separately planned journey-complete vertical implementation slices. These conceptual boundaries do not prescribe tables, classes, APIs, migrations, or implementation order, and they do not claim that current code already conforms.

---

## Supporting rationale, estimates and sources

These preserved sections support architecture/capstone explanation. Dated prices, comparisons and estimates are not current quotations, procurement approval or achieved production evidence. Technical and capstone/production boundaries remain in Section 12.

## 10. Automatic Scheduling: Research and Product Justification

<details>
<summary>Read supporting Automatic Scheduling: Research and Product Justification</summary>

University course timetabling is a constrained optimization problem, commonly described in research as the university course timetabling problem (UCTP). “UTC” is not one standardized product against which TALA can be compared. For a defensible comparison, TALA distinguishes the UCTP research problem from products such as UniTime and from conventional SIS implementations that primarily record or display schedules.

Research and product basis: [OR-Tools constraint optimization](https://developers.google.com/optimization/cp/), [UniTime course timetabling](https://help.unitime.org/course-timetabling), and [Gu, Li, and Chen's 2025 UCTP review](https://doi.org/10.3390/computation13010010).

### 10.1 Comparison with Existing Approaches

| Dimension | TALA | UniTime | Conventional SIS / qualified Academico reference |
| --- | --- | --- | --- |
| Primary scope | Integrated institutional SIS with controlled course-timetable generation | Comprehensive academic scheduling platform | Institutional record management; scheduling commonly centers on encoded course times and events |
| Optimization scope | Section meeting assignment for rooms, faculty, delivery groups, availability, and fixed institutional constraints | Course and examination timetabling, student sectioning, event management, and related scheduling functions | Product-dependent; an optimizer must not be assumed merely because schedule records exist |
| Input ownership | Approved TALA records are snapshotted and versioned before generation | UniTime's own scheduling model and integrations | SIS records and administrator input |
| Output control | Solver returns candidates; Laravel revalidates; authorized staff review, approve, and publish | Scheduling workflows are managed within UniTime | Staff encode, import, or generate records according to product capability |
| Downstream effect | Published meetings directly drive faculty, student, COR, room, and operational views | UniTime can integrate with external student-information systems | Schedule data is displayed or exported within the system's available modules |
| Institutional fit | Narrow, locally governed baseline designed around TALA's own academic and administrative rules | Broader mature scheduling platform with greater implementation and integration scope | Broadly configurable commercial or institutional workflow |

TALA's defensible contribution is not a claim that it invented CP-SAT, solved UCTP in general, or is algorithmically superior to mature timetabling systems. Its contribution is the governed integration of optimization into one institutional record:

- the exact approved inputs are preserved as an immutable scheduling snapshot;
- hard constraints and objective policy are explicit and versioned;
- solver output is treated as a candidate, not automatically as institutional truth;
- Laravel independently validates returned assignments;
- a human approval gate controls publication;
- published meetings become the single source for student, faculty, room, and document projections; and
- attempts, diagnostics, overrides, approvals, publication, and output access leave operational evidence.

This narrower boundary is beneficial when the institution needs an integrated SIS and an explainable timetable workflow without adopting a separate enterprise scheduling platform. It is also an honest limitation: institutions needing examination scheduling, individual student sectioning, or large-scale multi-campus optimization may require a broader product or a later extension.

### 10.2 Why OR-Tools CP-SAT Was Selected

| Approach | Decision and justification |
| --- | --- |
| Google OR-Tools CP-SAT | Selected. It is open source, suited to integer and Boolean constraint models, supports hard constraints and weighted objectives, returns useful statuses, and can run in a separately scalable container. |
| IBM CPLEX or Gurobi | Technically capable commercial alternatives. They were not selected for the baseline because license terms and recurring cost would weaken the low-cost deployment objective, while TALA's present model does not establish a need for their commercial feature sets. |
| Genetic algorithms, simulated annealing, or other metaheuristics | Useful research alternatives, especially for very large or specialized formulations. They were not selected because constraint satisfaction, infeasibility behavior, and repeatable validation are more direct in the present CP-SAT model. |
| Fully manual scheduling | Retained only as controlled correction and contingency. It has low software complexity but high staff effort, inconsistency risk, and limited ability to check many interacting constraints at once. |
| Adopt UniTime as the scheduling core | A credible option for institutions needing UniTime's broader scheduling scope. It was not selected because TALA requires a bounded, native workflow tied directly to its own academic, finance, access, and publication rules. |

Recent UCTP literature shows that exact solvers, commercial mathematical programming tools, constraint programming, metaheuristics, and hybrids are all used. That evidence supports CP-SAT as a reasonable engineering choice; it does not prove that TALA's current formulation outperforms other algorithms. Such a claim would require a disclosed benchmark dataset, common constraints, repeated runs, hardware and time limits, solution-quality measures, and statistical analysis.

---

</details>

## 13. Estimated Deployment and Operating Costs in Philippine Peso

<details>
<summary>Read supporting Estimated Deployment and Operating Costs in Philippine Peso</summary>

### 13.1 Pricing Basis and Assumptions

This estimate preserves the original **July 14, 2026** planning basis and refreshes the project-reference infrastructure stack on **December 17, 2026, Philippine Time** using live Hostinger PH catalog pricing and current provider schedules: **OVHcloud Singapore `VPS-2`** (compute/database/queue/co-located solver), **Hostinger `.asia` Domain + Starter Business Email (1-year billing)** (DNS and transactional SMTP), **Let's Encrypt** (HTTPS/TLS), and **Cloudflare R2** (independent client-side encrypted off-host backups). USD prices are converted at **US$1 = ₱61.55**, the reference rate in the independently retrieved Bangko Sentral ng Pilipinas bulletin used for this specification, dated July 3, 2026. The exchange rate is an estimate input, not a guaranteed bank or card settlement rate.

Exchange-rate source: [Bangko Sentral ng Pilipinas, Financial Markets Reference Exchange Rate Bulletin, July 3, 2026](https://www.bsp.gov.ph/Lists/RERB/Attachments/2306/03Jul2026.pdf).

The project reference fixed-cost baseline assumes one prospective production institution; one self-managed **OVHcloud Singapore `VPS-2`** (4 vCores, 8 GB RAM, 75 GB NVMe SSD, 1 Gbps public bandwidth with 1 TB monthly Singapore traffic quota, Ubuntu 24.04) billed month-to-month with zero multi-year lock-in; OVHcloud's included provider backup as a supplemental copy; one separately priced institution-owned `.asia` domain (₱299 first-year promo, ₱769/year renewal; `.org` and `.com` remain supported alternatives) registered and DNS-managed through Hostinger only when no suitable existing institution-owned domain or subdomain is available; one **Hostinger Starter Business Email** automated-sender mailbox on annual billing (₱348 first-year promo, ₱828/year renewal, avoiding multi-year lock-in; `1,000` outbound / `1,000` inbound per rolling 24 hours); **Let's Encrypt (Certbot)** HTTPS certificates; database-backed queue/cache; and **Cloudflare R2** (`tala-sis-backups`, APAC, client-side encrypted via `rclone` crypt / `restic`) as the independent off-host backup layer (free for the first 10 GB-month, zero direct egress). This baseline fixes the architecture and comparison arithmetic but is not an institution-approved purchase, provider contract, or claim of production readiness. The client-owned ORICO 9548U3 with two 4 TB CMR NAS HDDs remains a separately priced optional offline-copy scenario. If the institution already owns an appropriate domain, a bounded subdomain is preferred and the existing domain's renewal/operations cost remains part of the institution's wider portfolio rather than a duplicate TALA purchase. `.edu.ph` is an optional later institutional-identity upgrade or alias only after PHNET eligibility evidence and current authorization exist; it is not in the reference baseline and does not prove accreditation. The scheduling solver runs on the same VPS (Section 9.1), so it adds no hosting line and no Google billing account; Cloud Run costs apply only if the optional fallback is adopted. R2 storage above the 10 GB-month free tier remains usage-dependent. Taxes, payment-processor fees, provider upgrades or alternate SMTP, overages, foreign-exchange spreads, shipping, retrieval, and future replacement or expansion media remain excluded until attributable evidence exists.

Cost statements use these labels consistently:

| Label | Meaning in this estimate |
| --- | --- |
| **Project reference fixed-cost floor** | Dated OVHcloud VPS + Hostinger domain/one-mailbox + Cloudflare R2 (≤ 10 GB free allowance) arithmetic for architecture and comparison; not an institution-approved purchase or complete production TCO |
| **Promotional / renewal** | A dated entry offer versus the project-reference steady-state renewal basis |
| **Usage-dependent** | Cloudflare R2 storage/operations beyond the 10 GB-month free allowance, Cloud Run (optional solver fallback only), email beyond the reference provider's published limits, retrieval, networking, logging, and overages |
| **Unquoted** | Operations/support and other items with no approved quotation; R2 beyond 10 GB uses its published usage formula in the illustration |
| **Comparator-only** | Commercial offer normalized to 500 learners; not TALA acceptance, population, or capacity evidence |
| **VAT / tax** | Included only when the source expressly says so; otherwise excluded or subject to the actual invoice/tax treatment |
| **FX** | USD conversion at the dated ₱61.55 reference only; card/bank spread and settlement rate excluded |
| **Shipping / egress** | Procurement delivery, storage retrieval, and network transfer remain variable and excluded unless quoted |
| **Procurement-time** | Stock, warranty, exact CMR drive model, provider, contract, tax invoice, and final price must be reconfirmed before purchase |

### 13.2 Project Reference Fixed-Cost Baseline

| Cost item | Published basis | Estimated monthly PHP | Estimated annual PHP | Why it is included |
| --- | ---: | ---: | ---: | --- |
| **OVHcloud Singapore `VPS-2`** (month-to-month, zero lock-in) | US$8.50/month ex. tax (approx. S$10.88 ex. GST; 4 vCores, 8 GB RAM, 75 GB NVMe, 1 TB SG monthly traffic; checked December 2026) | ₱523.18 | ₱6,278.10 | Project reference host for Nginx, PHP-FPM, Laravel, MySQL, supervised queue workers, and the co-located solver; predictable monthly billing with no multi-year lock-in |
| Co-located CP-SAT scheduling solver | Runs on the `VPS-2` host over loopback (`127.0.0.1:8080`, `SOLVER_WORKER_COUNT=2`); no separate service | ₱0.00 incremental | ₱0.00 incremental | Replaces the Cloud Run usage line in the reference deployment; measured client-scale footprint about 1 minute and 300 MiB per generation |
| Let's Encrypt HTTPS / TLS (Certbot) | Automated free TLS certificates via `cloud/vps/provision.sh` | ₱0.00 | ₱0.00 | Required production HTTPS encryption |
| OVHcloud included provider backup | Included in the published `VPS-2` plan | ₱0.00 incremental | ₱0.00 incremental | Supplemental infrastructure recovery only; does not satisfy the independent six-hour off-host RPO |
| **Cloudflare R2** encrypted off-host backup (`tala-sis-backups`, APAC) | First 10 GB-month free; overage US$0.015/GB-month through March 15, 2027 (US$0.0185/GB-month starting Jan/Mar 2027), free direct egress (14-day lifecycle retention) | ₱0.00 (≤ 10 GB free tier; **₱0.00–₱102.48** for 10–100 GB illustration at $0.0185/GB) | ₱0.00 (≤ 10 GB free tier; **₱0.00–₱1,229.77** for 10–100 GB illustration at $0.0185/GB) | Selected independent client-side encrypted off-host backup layer outside both OVHcloud and Hostinger; initial institutional footprint fits inside the 10 GB free tier, with usage-dependent scaling shown separately |
| Hostinger institution-owned `.asia` domain (1-year renewal basis) | ₱769/year renewal basis (first-year promo ₱299; `.org` ₱539/₱1,069 and `.com` ₱609/₱1,019 remain alternatives; excludes VAT; checked December 17, 2026) | ₱64.08 monthly equivalent | ₱769.00 | Reference custom-domain cost only when no appropriate institution-owned domain or subdomain already exists |
| Hostinger Starter Business Email (1-year renewal basis) | ₱828/year renewal basis on annual billing (first-year promo ₱348 = ₱29/mo; monthly ₱109/mo and 4-yr renewal ₱49/mo also available; `1,000`/rolling 24h; checked December 17, 2026) | ₱69.00 monthly equivalent | ₱828.00 | Project reference automated sender (`notifications@<domain>`); annual billing avoids 48-month lock-in and assumes no Staff mailbox suite |
| **Project reference fixed-cost floor (within R2 10 GB free tier)** |  | **₱656.26 (about US$10.66)** | **₱7,875.10 (about US$127.95)** | Dated OVHcloud + Hostinger + Cloudflare R2 steady-state renewal baseline including the co-located solver; not an institution-approved purchase or complete production TCO |

OVHcloud bills `VPS-2` on a true month-to-month cycle with no multi-year upfront commitment required, keeping steady-state and first-month pricing predictable. The Hostinger `.asia` domain (₱299 Year 1 / ₱769 renewal) and Starter Business Email 1-year plan (₱348 Year 1 / ₱828 renewal) prices come directly from Hostinger's Philippine catalog checked December 17, 2026 (excluding VAT). Cloudflare R2's first 10 GB-month of Standard storage and direct egress remain free; for storage beyond 10 GB at Cloudflare's post-March 2027 rate of US$0.0185/GB-month (BSP ₱61.55/USD), 25 retained GB is about ₱17.08/month, 50 GB about ₱45.55/month, and 100 GB about ₱102.48/month before tax/FX. Request usage must be measured. The subtotal therefore states the fixed reference architecture honestly while actual storage growth, checkout/invoice taxes, and FX settlement determine the final production bill.

Fixed-price sources: [OVHcloud Asia VPS plans](https://www.ovhcloud.com/asia/vps/), [Hostinger `.com` price example](https://www.hostinger.com/ph/tutorials/how-to-buy-a-domain-name), [Hostinger Business Email](https://www.hostinger.com/ph/business-email), and [Cloudflare R2 pricing](https://developers.cloudflare.com/r2/pricing/) (plus live Hostinger PH catalog check dated December 17, 2026).

#### Initial checkout, Year 1 promotional, and steady-state cash profile (December 17, 2026 listing)

Because `VPS-2` requires no multi-year prepayment and Hostinger `.asia` + Starter Business Email run on 1-year cycles, the institution avoids large upfront lock-in while maintaining a flat annual recurring cost that does not scale per enrolled student. Figures exclude VAT/tax, card or FX spread, and R2 storage above the 10 GB free allowance.

| Period / scenario | OVHcloud `VPS-2` (incl. solver) | Hostinger `.asia` Domain | Hostinger Starter Email (1-yr) | Cloudflare R2 (≤ 10 GB) | Cash in period | Average per month |
| --- | ---: | ---: | ---: | ---: | ---: | ---: |
| Day 1 / initial checkout | ₱523.18 (Month 1) | ₱299.00 (Year 1 promo) | ₱348.00 (Year 1 promo) | ₱0.00 | **₱1,170.18** | — |
| Year 1 total (promotional) | ₱6,278.10 (12 × ₱523.18) | ₱299.00 | ₱348.00 | ₱0.00 | **₱6,925.10** | **₱577.09 (about US$9.38)** |
| Year 2+ steady state (renewal) | ₱6,278.10/year (₱523.18/mo) | ₱769.00/year | ₱828.00/year | ₱0.00 | **₱7,875.10/year** | **₱656.26 (about US$10.66)** |
| Steady state (existing institution domain/subdomain) | ₱6,278.10/year (₱523.18/mo) | ₱0.00 incremental | ₱828.00/year | ₱0.00 | **₱7,106.10/year** | **₱592.18 (about US$9.62)** |

All scenarios stay near half of the project's US$20/month ceiling at the dated ₱61.55 reference rate, while doubling vCPU capacity (4 vCores vs. 2 vCores) and removing multi-year VPS lock-in compared to earlier 24-month prepaid VPS baselines. Recheck exact checkout prices and VAT treatment at procurement time.

### 13.3 Evaluated Optional Offline-Backup Hardware

The optional physical-backup estimate below is a Philippine procurement snapshot checked on **Tuesday, July 28, 2026, Philippine Time**. The four-bay ORICO 9548U3 is already owned by the client and therefore adds no new enclosure cash requirement, but its current Philippine reference price is retained as candidate replacement-value and total-system-cost evidence. The illustrated capacity is two independent 4 TB drives in Bays 1 and 2, not a combined 8 TB array. This is conservative planning headroom; neither Philippine authority nor the 47-person synthetic profile requires the hardware or capacity. Selection remains gated on measured need, approved custody/process, final cash approval, and proof that each drive can hold the approved encrypted repository with suitable free-space headroom.

| Cost item | Quantity | Published Philippine unit price | Replacement / acquisition value | New project cash requirement | Why it is included |
| --- | ---: | ---: | ---: | ---: | --- |
| Client-owned ORICO 9548U3 four-bay 3.5-inch SATA enclosure | 1 | ₱6,999 | ₱6,999 | **₱0** | Already supplied by the client; provides four push-pull SATA HDD bays, USB 3.0 Type-B output at up to 5 Gbps, and up to 64 TB manufacturer-specified total capacity |
| 4 TB 3.5-inch CMR NAS HDDs | 2 | ₱6,250–₱7,280 each | ₱12,500–₱14,560 | **₱12,500–₱14,560** | New procurement providing separately encrypted Drive A and Drive B copies so one verified backup remains offline while the other is refreshed |
| **Optional physical-backup candidate total** |  |  | **₱19,499–₱21,559** | **₱12,500–₱14,560** | Distinguishes the candidate hardware value from the remaining cash needed because the enclosure is already client-owned |

The ORICO enclosure reference is the exact 9548U3 Philippine listing from Asianic at ₱6,999. This is recorded as replacement value because the client already owns the unit. For the new drives, the lower reference is the listed Philippine price for a Seagate IronWolf 4 TB NAS HDD; the upper reference is the listed Philippine price for a WD Red Plus 4 TB CMR NAS HDD. Both cited drive listings showed limited or unavailable stock when checked, so the range is a budget basis rather than a supplier commitment. Procurement must confirm a brand-new 3.5-inch SATA **CMR** model, warranty, stock, shipping, and final tax-inclusive price. Sources: [Asianic — ORICO 9548U3 at ₱6,999](https://asianic.com.ph/product/orico-aluminum-4-bay-35-inch-sata-drive-enclosure-9548u3), [Bermor Techzone — Seagate IronWolf 4 TB](https://bermorzone.com.ph/shop/storage-devices/hard-drives/seagate-ironwolf-4tb-nas-hard-drive-5900-rpm-64mb-cache-sata-6-0gbs-3-5/), [DynaQuest PC — WD Red Plus 4 TB](https://dynaquestpc.com/products/western-digital-wd-red-plus-4tb-256mb-5400rpm-wd40efpx-hard-drive-for-nas), [Seagate IronWolf CMR specification](https://www.seagate.com/content/dam/seagate/en_as/content-fragments/products/datasheets/ironwolf-12tb/ironwolf-16tb-DS1904-22-2404US-en_AS.pdf), [ORICO 9548U3 product specification](https://www.orico.cc/index/product/detail/2056.html?mtpl=1), and [ORICO 95U3 series manual](https://orico.cc/storage/attachments/20250415/f593f8ef0bbef6c65c90e7a9b049dc36.pdf).

If the offline layer is selected, its capacity must be derived from the measured encrypted database-and-private-file backup, retained generations, growth, and restore-test workspace. The illustrated 4 TB drives are not an unmeasured lifetime ceiling or a procurement instruction.

### 13.4 Operating Scenarios

| Scenario | Estimated monthly equivalent | Estimated annual total | Change and rationale |
| --- | ---: | ---: | --- |
| Project reference baseline (OVHcloud `VPS-2` + Hostinger `.asia` domain & 1-yr Starter Email + Cloudflare R2) | ₱656.26 + R2 overage beyond 10 GB (illustrated at ₱0.00–₱102.48) | ₱7,875.10 + R2 overage beyond 10 GB (illustrated at ₱0.00–₱1,229.77) | Project-reference steady-state renewal arithmetic for OVHcloud Singapore `VPS-2` (month-to-month), a `.asia` domain, one Starter Business Email mailbox (annual renewal), and Cloudflare R2 encrypted off-host backups (10–100 retained GB illustration at post-March 2027 rate before tax/FX) |
| Year 1 promotional entry (`.asia` + Starter Email 1-yr promo + `VPS-2` + R2) | ₱577.09 + R2 overage beyond 10 GB | ₱6,925.10 + R2 overage beyond 10 GB | Reflects Hostinger PH Year 1 promotional pricing (₱299 `.asia` + ₱348 Starter Email 1-yr) with ₱1,170.18 Day-1 checkout cash; steady-state renewal controls long-term planning |
| Existing institution-owned domain/subdomain + `VPS-2` + Email + R2 | ₱592.18 + existing domain portfolio cost + R2 overage beyond 10 GB | ₱7,106.10 + existing domain portfolio cost + R2 overage beyond 10 GB | Avoids a duplicate domain purchase; arithmetic includes OVHcloud `VPS-2`, one Starter Business Email mailbox (annual renewal), and Cloudflare R2 while the institution retains its existing domain renewal and DNS obligations |
| Alternate SMTP provider | **Not in the reference baseline** | **Quotation required before adoption** | Brevo or another authenticated SMTP provider may be compared with Hostinger Email using measured volume, delivery, limits, ownership, and operational evidence; no alternate-provider price is in the reference baseline |
| Separated database/workers | **Not selected** | **Quotation required if selected** | Procure only when measured workload, recovery, or maintenance risk justifies topology expansion |

An encrypted independent backup outside the primary OVHcloud provider/account boundary is required before prospective production acceptance; Cloudflare R2 (`tala-sis-backups`) is the project-selected automated off-host repository, while OVHcloud's included provider backup remains supplemental because it shares the primary host boundary. The client-owned ORICO enclosure may serve as an additional offline copy when the deployment plan assigns custody and proves restoration; it does not automatically replace a reliable automated independent copy. A larger VPS, separated workers, managed/high-availability database, or optional offline layer is budgeted only when concurrent workload, maintenance, or tested recovery evidence justifies it.

Scenario sources: [OVHcloud Asia VPS plans](https://www.ovhcloud.com/asia/vps/), [Hostinger `.com` price example](https://www.hostinger.com/ph/tutorials/how-to-buy-a-domain-name), [Hostinger Business Email](https://www.hostinger.com/ph/business-email), and [Cloudflare R2 pricing](https://developers.cloudflare.com/r2/pricing/).

### 13.5 Variable and Conditional Charges

| Service | Published basis used | Treatment in estimate |
| --- | --- | --- |
| Google Cloud Run | Request, CPU, memory, and networking are usage-dependent, with published free-tier allowances aggregated by billing account and subject to eligibility and region | Not part of the reference deployment since the December 2026 same-host decision; applies only if the optional fallback is adopted. No fixed amount is claimed; actual metering, other project use, networking, logging, build/registry, tax, and overrun control determine cost |
| Hostinger Business Email Starter | One mailbox; published limit of 1,000 inbound and 1,000 outbound messages per rolling 24 hours, subject to provider change | Renewal-equivalent fixed price is in the project reference baseline; before production adoption, measure peak volume and delivery, recheck hPanel limits, and compare an upgrade or provider-neutral SMTP alternative when evidence requires it |
| Brevo or another SMTP candidate | No plan or price selected | Evaluated alternative only; obtain a current quotation and verify limits, deliverability, DNS, tax, ownership, and operational fit before any selection |
| Cloudflare R2 Standard | First 10 GB-month free; US$0.015/GB-month through March 15, 2027 (US$0.0185/GB-month starting Jan/Mar 2027); published monthly operation allowances; no direct-egress charge | Selected independent off-host backup repository; initial footprint fits within the 10 GB-month free allowance, and usage beyond 10 GB applies actual retained GB-month and operation charges, tax, and settlement FX under institution-owned billing and processor/transfer approval |
| OVHcloud Singapore bandwidth | 1 TB monthly public traffic quota on `VPS-2` in Singapore (throttled to 10 Mbps rather than billed as overage if exceeded) | Included in fixed monthly VPS rate; monitor monthly transfer during peak enrollment and grade-release periods |

Variable-price sources: [Google Cloud Run](https://cloud.google.com/run/pricing), [Cloudflare R2 pricing](https://developers.cloudflare.com/r2/pricing/), [OVHcloud Asia VPS plans](https://www.ovhcloud.com/asia/vps/), and [Hostinger Email limits](https://www.hostinger.com/support/4625828-parameters-and-limits-of-hostinger-email/). Actual backup-provider growth above 10 GB and alternate-SMTP costs remain procurement-time values rather than fixed promises.

If the optional Cloud Run fallback is adopted, the bounded compute estimate for request-based solver execution is

```text
Estimated solver request cost =
    billable instance seconds × ((configured vCPU × regional CPU rate)
    + (configured GiB × regional memory rate))
    + request count × regional request rate
```

Historical request measurements and corrected cost proxies are preserved in the archived [Cloud Run Capacity Benchmark](archive/project-progress/TAL-96B3-Cloud-Run-Capacity-Benchmark.md). They are not an invoice, monthly forecast, promoted runtime, or current capacity promise. Procurement and implementation planning must use then-current regional rates and a freshly qualified PRD 03 workload.

At the current 8-vCPU/16-GiB profile, one full 300-second solver request consumes 2,400 vCPU-seconds and 4,800 GiB-seconds before startup, probes, serialization, networking, logging, builds, registry use, tax, or other billing-account activity. Against the published free-tier quantities checked on **August 11, 2026**, the CPU and memory allowances are co-limiting at an idealized **75 such runs per month**. This is a usage illustration, not a free-cost promise or workload forecast; monthly provider metering controls.

The fixed-cost total deliberately excludes implementation labor, ongoing maintenance and support, data cleaning and migration, user training, institutional devices and connectivity, disaster-recovery labor, security review, monitoring products beyond the stated services, SMS, taxes, foreign-exchange spreads, storage/egress overages, payment disputes or refunds, and future capacity upgrades. These are real total-cost-of-ownership items and must be priced from the institution's staffing and procurement evidence before adoption.

---

</details>

## 14. Traditional and Commercial SIS Cost Comparison

<details>
<summary>Read supporting Traditional and Commercial SIS Cost Comparison</summary>

Public Philippine SIS prices are commonly quoted per learner, while TALA's lean infrastructure is primarily per institution. The table below normalizes published commercial offers to **500 active learners for commercial comparison only**. Five hundred learners is **not an acceptance, population, load, or capacity dataset** for TALA. The comparison is not a claim that the products have identical modules, service levels, implementation work, ownership terms, or availability guarantees.

Comparator sources: [ADAL Education Management System](https://www.adal-edu.com/), [Academe](https://academe.ph/), and the dated [ISMS D22 brochure](https://isms.ph/downloads/D22.pdf).

| System / public offer | Published pricing basis | Monthly equivalent / disclosed floor | Annual amount / disclosed floor | Important qualification |
| --- | ---: | ---: | ---: | --- |
| **TALA project reference floor (within R2 10 GB free tier)** | Per-institution OVHcloud `VPS-2` + Hostinger `.asia` domain/one-mailbox + Cloudflare R2 baseline; not normalized by learner count | **₱656.26 + unquoted and usage-dependent costs** | **₱7,875.10 + unquoted and usage-dependent costs** | Architecture and costing baseline only, not an institution-approved purchase or complete production TCO; R2 growth above 10 GB, operations/support, usage, transactions, tax, and risk remain additional |
| ADAL SIS annual plan | ₱650 per learner/year | ₱27,083.33 | ₱325,000.00 | Vendor-hosted offer; verify included modules, minimums, implementation, support, and current quotation |
| ADAL SIS monthly plan | ₱85 per learner/month | ₱42,500.00 | ₱510,000.00 annualized | Month-to-month basis; verify contractual terms and current quotation |
| Academe SIS annual billing | ₱76 per learner/month equivalent | ₱38,000.00 | ₱456,000.00 | Public price presentation; verify scope, minimums, setup, and support |
| Academe SIS monthly billing | ₱95 per learner/month | ₱47,500.00 | ₱570,000.00 annualized | Public price presentation; verify scope, minimums, setup, and support |
| ISMS D22 on-premises license | ₱550 per learner/year for five years | ₱22,916.67 | ₱275,000.00 per year | Dated public brochure; school supplies and operates its own server/network, and a current quotation is essential |

No gross annual price difference or savings amount is published because TALA's denominator is incomplete. Usage-dependent provider charges above the R2 free tier are unpriced, and production TCO also requires institutional operations/support, maintenance, training, migration if later authorized, security/recovery work, tax, and risk evidence. Subtracting the ₱7,875.10 project-reference floor from a commercial offer would produce arithmetic, not a defensible savings claim.

A defensible procurement comparison uses:

```text
Net annual cost advantage =
    comparator annual price
  − (TALA fixed infrastructure
     + variable provider charges
     + annual maintenance and support
     + migration and training amortization
     + risk contingency)
```

Commercial SIS products may justify a higher subscription through established support, implementation services, hosting operations, contractual service levels, mature integrations, and reduced local technical ownership. TALA is preferable only if the institution values local control and integration enough to operate and maintain it responsibly. If the client cannot fund that ownership, the lowest infrastructure bill is not the lowest-risk choice.

---

</details>

## 15. How the Client Saves Money: The Value Proposition

<details>
<summary>Read supporting How the Client Saves Money: The Value Proposition</summary>

TALA's prospective economic proposition is **lower recurring license exposure plus locally governed integration**, not “almost free software” or achieved savings. Its known host/domain/one-mailbox floor does not grow directly with every enrolled learner, its principal frameworks and solver are open source, and intermittent optimization can use metered compute instead of a permanently provisioned solver server. Whether this becomes cheaper in production remains unproven until complete TCO and measured client outcomes exist.

The architecture can reduce cost through:

- **avoided per-learner subscription charges:** one institutional deployment replaces overlapping license surfaces where TALA meets the required scope;
- **one shared record:** admissions, enrollment, schedules, assessment, payment evidence, and outputs do not require repeated re-encoding across disconnected tools;
- **constraint-assisted scheduling:** staff review candidate schedules rather than manually testing every room, faculty, and section conflict;
- **exception-focused work:** queues, validations, and workflow states direct staff toward unresolved cases;
- **lower reconciliation and rework:** controlled state transitions and published projections reduce contradictory lists, schedules, and balances;
- **digital self-service:** applicants, students, and faculty can retrieve authorized status and outputs without routine counter transactions;
- **local adaptation:** approved institutional rules can be changed in the owned application without waiting for a generic vendor roadmap; and
- **bounded compute cost:** the Python optimizer scales separately and is used only for generation work.

### 15.1 How Savings Must Be Measured

Research claims should compare a documented baseline period with a post-adoption period using the same transaction definitions.

```text
Annual processing-labor value =
    (baseline minutes − TALA minutes)
  × annual transactions
  × loaded staff hourly cost
  ÷ 60

Annual scheduling-labor value =
    (baseline scheduling hours − TALA scheduling hours)
  × scheduling cycles per year
  × loaded scheduler hourly cost

Annual rework value =
    (baseline corrected cases − TALA corrected cases)
  × average correction cost

Avoided subscription value =
    displaced annual subscription and support charges
  − replacement services still required

Net annual benefit =
    measured labor, rework, printing, travel, and avoided-subscription value
  − TALA total annual cost of ownership

Payback period =
    one-time implementation, migration, and training cost
  ÷ net monthly benefit
```

The client should establish, before deployment:

- staff minutes per application, enrollment, assessment, payment verification, schedule revision, and document request;
- number and cost of duplicate entries, corrections, conflicts, and reconciliation cases;
- annual paper, printing, storage, and counter-service costs;
- student trips or queue time for transactions that become self-service;
- existing license, hosting, support, and integration charges;
- scheduling cycles, staff-hours, infeasible attempts, and bounded candidate corrections;
- TALA maintenance, support, training, provider, and recovery costs; and
- a signed measurement period, sample definition, owner, and approval record.

Nonfinancial benefits include traceability, consistent authorization, faster visibility, institutional ownership of data and rules, and clearer continuity evidence. These are important but should be reported separately unless the study defines a valid monetary conversion.

The strongest defensible proposition is therefore: **TALA provides a lower-license, locally governed, integrated institutional system whose savings can be measured against the client's real processing, rework, and subscription baseline.** It does not guarantee savings merely because its software dependencies are open source.

---

</details>

## 16. SDLC and Architecture Governance

<details>
<summary>Read supporting SDLC and Architecture Governance</summary>

### 16.1 Refined SDLC Classification

TALA follows **Iterative and Incremental Development (IID), tailored to use Incremental Development–Single Delivery**. IID is the recognized lifecycle model; “tailored” describes how that model was applied to this capstone project rather than naming a separate or newly invented model.

The classification is supported by the project's repeated requirements, architecture, and implementation revisions and by its construction of separately identifiable vertical capabilities. Significant Functional and Technical Specification work occurred before the later construction waves, but that does not make the process Waterfall: the specifications, architecture, and system were revised after construction began, including a major rebaseline from optical character recognition to OR-Tools CP-SAT scheduling and a later decomposition into bounded Product Requirements Document modules. Up-front specification can coexist with IID when the work is subsequently refined rather than executed as a single-pass sequence.

The lifecycle is aligned as follows:

1. **Requirements and problem discovery:** identify the institutional problem, users, workflows, constraints, intended records, and research basis.
2. **Requirements and specification iteration:** refine the Functional and Technical Specifications, user flows, diagrams, data design, and evaluation method.
3. **Initial implementation baseline:** establish the database, access, administrative, service, and integration foundations.
4. **Requirements and architecture rebaseline:** replace or reduce ambiguous scope and reorganize the retained system around the modular PRD and CP-SAT scheduling direction.
5. **Vertical incremental construction:** implement one journey-complete user outcome at a time against the hardened PRDs, canonical UI coverage, architecture boundaries, relevant presentation evidence, and bounded code/schema/test reconciliation.
6. **System integration and developer verification:** combine the increments and verify authorization, rules, failure handling, outputs, and external-service behavior through developer-led checks.
7. **Stakeholder validation and single integrated delivery:** conduct the planned cross-role regression, demonstration rehearsal, and client/panel review before the integrated system is described as validated or delivered.

The record does not establish recurring client acceptance of each increment. Developer testing is therefore classified as **verification**, while the planned client and panel review remains **stakeholder validation pending**. Because the separately constructed increments accumulate into one integrated system for a later stakeholder-facing release, the delivery strategy is Incremental Development–Single Delivery rather than incremental delivery.

This is not classified as Rapid Application Development because the project record does not show sustained short prototype cycles with representative users repeatedly evaluating working increments. It is not presented as Scrum or a fully Agile process because the evidence does not establish Scrum accountabilities, prescribed events, or frequent stakeholder delivery. It is not Rational Unified Process because the project was not governed through its formal Inception, Elaboration, Construction, and Transition phases. It is not Waterfall because requirements, design, construction, and verification overlapped and were rebaselined after implementation had begun.

TOGAF's Architecture Development Method is retained strictly as guidance for architecture views, baseline-to-target analysis, tradeoffs, and governance. It is not TALA's software-delivery lifecycle. ISO/IEC/IEEE 12207:2026 is likewise used as lifecycle-process vocabulary rather than as a claim of certification or full conformance.

Method sources: [Larman and Basili's history of IID](https://www.cs.umd.edu/~basili/publications/journals/J90.pdf), [NASA Incremental Development–Single Delivery guidance](https://standards.nasa.gov/sites/default/files/standards/NASA/Baseline/0/nasa-gb-871913.pdf), [ISO/IEC/IEEE 12207:2026](https://www.iso.org/standard/90219.html), [IBM's definition of RAD](https://www.ibm.com/think/topics/rapid-application-development), [Agile Manifesto principles](https://agilemanifesto.org/principles.html), [IBM's RUP phase definition](https://www.ibm.com/docs/en/rational-clearquest/10.0.9?topic=settings-project-planning), and [The Open Group TOGAF overview](https://www.opengroup.org/togaf).

### 16.2 Evidence and Academic Integrity

Different claims require different evidence:

| Claim | Acceptable evidence |
| --- | --- |
| A dependency is installed | Lockfile or installed-package graph |
| A route, schema, policy, service, or constraint exists | Reviewed source, configuration, migration/schema, and focused automated test |
| An external integration works in the application | Contract test plus authenticated provider sandbox or controlled end-to-end evidence |
| The system is deployable | Reproducible build, environment configuration, migration, worker, health, and restore evidence |
| The workflow is accepted by users | Dated participant list, scenario, instrument, results, findings, decision, and sign-off |
| The system is usable | Defined usability method, representative participants, task results, and analysis |
| The system saves time or money | Approved before/after baseline, consistent measurement, total-cost calculation, and stated limitations |
| The system complies with law or institutional policy | Qualified legal/policy assessment plus implemented and operated organizational controls |

Repository evidence can establish implemented behavior. It cannot, by itself, establish stakeholder approval, production availability, legal compliance, usability, migration success, or economic benefit. Those claims remain conditional until the corresponding signed and dated evidence exists.

---

</details>

## 18. Sources and References

<details>
<summary>Read supporting Sources and References</summary>

Architecture-wide sources were checked on **July 14, 2026**; Clinic 5 academic-record sources were checked on **August 8, 2026**; and Clinic 6 policy, fee-authority, tax-document, and privacy sources were checked through **August 8, 2026**, unless a separate publication or bulletin date is stated. The Cloud Run configuration and the provider/cost sources explicitly identified below were refreshed through **August 11, 2026**; OR-Tools outcome semantics were checked on **August 13, 2026**; Cloud Run authentication and timeout mechanics and the Section 12 networking and OSI sources, including Hostinger's reference SMTP settings, were rechecked on **September 14, 2026**; and the OVHcloud Singapore `VPS-2` reference host and production stack costing were refreshed in **December 2026**. Access dates establish only what the source or provider state showed then; they do not prove procurement, billing, operational ownership, or achieved TALA controls.

### 18.1 Internal System Evidence

- [Product requirements by module](./prd_modules/) — authoritative system behavior and institutional boundaries.
- [UI surface blueprint](./ui_surface_blueprint.md) — role-workspace and navigation mapping.
- [TALA Experience and Official-Output Design Definition](./TALA-Experience-and-Official-Output-Design-Definition.md) — historically approved Human-Centered Operations rationale and production-stack translation; subordinate to canonical product, UI, and architecture authorities.
- [Comprehensive execution log](./archive/project-progress/TALA-Comprehensive-Execution-Log.md) — archived historical SDLC narrative used only to refine the methodology classification.
- [Composer manifest](../composer.json), [Composer lockfile](../composer.lock), [npm manifest](../package.json), and [npm lockfile](../package-lock.json) — declared and resolved dependencies.
- [Application source](../app/), [routes](../routes/), [configuration](../config/), and [database definitions](../database/) — architectural implementation evidence.
- [Example environment](../.env.example), [application bootstrap](../bootstrap/app.php), and [deployment and recovery runbook](TALA-Deployment-Recovery-Runbook.md) — local defaults, proxy configuration, and provider-neutral prospective recovery procedure; none proves production provisioning.
- [Scheduling service source and contract](../cloud/scheduler-solver/) — Python runtime, solver model, container, and API evidence.
- [Automated tests](../tests/) — behavior and integration-contract evidence.
- Qualified implementation reference: the [canonical Academico repository](https://github.com/academico-sis/academico), inspected through a read-only local checkout. It is used to compare implemented SIS surfaces, not to infer features that its source does not establish.

### 18.2 Framework, Data, and Architecture Sources

- Laravel 12 documentation: [release notes and support policy](https://laravel.com/docs/12.x/releases), [deployment and server requirements](https://laravel.com/docs/12.x/deployment), [authentication](https://laravel.com/docs/12.x/authentication), [authorization](https://laravel.com/docs/12.x/authorization), [queues](https://laravel.com/docs/12.x/queues), [events](https://laravel.com/docs/12.x/events), [task scheduling](https://laravel.com/docs/12.x/scheduling), and [Fortify](https://laravel.com/docs/12.x/fortify); PHP runtime lifecycle uses the official [supported-versions table](https://www.php.net/supported-versions.php).
- Networking interpretation: [RFC 1122 Internet protocol layering](https://www.rfc-editor.org/rfc/rfc1122.html) explains why TCP/IP does not map one-to-one to OSI Layers 5–7; the [IANA service registry](https://www.iana.org/assignments/service-names-port-numbers/service-names-port-numbers.xhtml) records HTTPS/TCP 443 and message-submission/TCP 587. These are protocol assignments, not evidence that a particular TALA host port is open.
- Host entry and process mechanics: the [Laravel 12 Nginx deployment example](https://laravel.com/framework/docs/12.x/deployment#nginx), [Nginx FastCGI module](https://nginx.org/en/docs/http/ngx_http_fastcgi_module.html), [Laravel queue process monitoring](https://laravel.com/framework/docs/12.x/queues#supervisor-configuration), and [Laravel trusted-proxy guidance](https://laravel.com/framework/docs/12.x/requests#configuring-trusted-proxies) support the proposed Nginx/PHP-FPM and supervised-worker design; they do not supply TALA's final server configuration.
- [Filament 5 security guidance](https://github.com/filamentphp/filament/blob/5.x/docs/09-advanced/06-security.md), [Livewire 4 documentation](https://livewire.laravel.com/docs/4.x/quickstart), and [Livewire browser-testing guidance](https://livewire.laravel.com/docs/4.x/testing#browser-testing).
- Frontend compatibility sources: [Tailwind CSS 4 compatibility](https://tailwindcss.com/docs/compatibility), [Vite 7 production browser targets](https://v7.vite.dev/guide/build#browser-compatibility), [Vite 7 Node.js requirements](https://v7.vite.dev/guide/migration#node-js-support), and [Bootstrap 5.3 browser and device support](https://getbootstrap.com/docs/5.3/getting-started/browsers-devices/).
- UI and accessibility sources: [WCAG 2.2](https://www.w3.org/TR/WCAG22/), [consistent navigation](https://www.w3.org/WAI/WCAG22/Understanding/consistent-navigation.html), [multiple ways](https://www.w3.org/WAI/WCAG22/Understanding/multiple-ways), [headings and labels](https://www.w3.org/WAI/WCAG22/Understanding/headings-and-labels), and the [WAI-ARIA breadcrumb pattern](https://www.w3.org/WAI/ARIA/apg/patterns/breadcrumb). [PeopleSoft Student Homepage](https://docs.oracle.com/en/applications/peoplesoft/campus-solutions/9.2.038/campus-solutions-application-fundamentals/using-student-homepage.html) is a bounded mature-SIS navigation comparison, not authority for TALA's broader enterprise features.
- MySQL 8.4 Reference Manual: [InnoDB transaction model](https://dev.mysql.com/doc/refman/8.4/en/innodb-transaction-model.html).
- MongoDB Manual: [transactions](https://www.mongodb.com/docs/manual/core/transactions/) — evidence for the correction that MongoDB does support transactions, subject to deployment and modeling considerations.
- The Open Group: [TOGAF Standard, 10th Edition](https://www.opengroup.org/togaf) — architecture-development and governance context, not the asserted SDLC.
- Google Cloud Run: [CPU configuration](https://cloud.google.com/run/docs/configuring/services/cpu), [request timeout](https://cloud.google.com/run/docs/configuring/request-timeout), and [private service authentication](https://cloud.google.com/run/docs/authenticating/service-to-service) — official configuration semantics checked August 11, 2026. The current revision/profile claim also relies on the dated read-only provider check; documentation alone does not prove the live state or external-host credential custody.
- restic: [S3-compatible repository preparation](https://restic.readthedocs.io/en/latest/030_preparing_a_new_repo.html), [snapshot retention and append-only considerations](https://restic.readthedocs.io/en/latest/060_forget.html), and [encryption](https://restic.readthedocs.io/en/latest/070_encryption.html) — official tooling behavior for the evaluated client-side encrypted repository candidate; documentation does not select the production tool or prove that automation or keys exist.

### 18.3 Academic Record and Policy Sources

- [Batas Pambansa Blg. 232](https://lawphil.net/statutes/bataspam/bp1982/bp_232_1982.html) — access to school records and the thirty-day official-record delivery requirement.
- [CHED statement on institutional grading systems](https://legacy.ched.gov.ph/424-scholars-may-lose-scholarship-due-to-pass-all-policy-of-17-heis/) — GPA/GWA terminology in a bounded scholarship context and explicit HEI responsibility for grading-system decisions; it does not establish Servitech's term-average display label.
- [UP academic-policy reference](https://osu.up.edu.ph/wp-content/uploads/2022/04/1309.FINALE.pdf) — mature Philippine example for PE/NSTP GWA exclusion; the active Servitech rule remains client-confirmed.
- [PeopleSoft grade-roster self-service](https://docs.oracle.com/en/applications/peoplesoft/campus-solutions/9.2.038/campus-self-service/entering-grades-through-self-service.html) — mature-system comparison for roster submission and controlled release.
- [PUP 2026–2027 registration and Summer grade-encoding schedule](https://www.pup.edu.ph/announcements/?go=Cjoh4ZVj%2FLE%3D&v=Schedule-of-AY-2026-2027-First-Semester-Online-Enrollment-and-Encoding-of-Grades-20260727134235133) — scoped evidence that term operations may overlap; no Servitech date or grade policy is inferred.
- [PUP request to reopen a grading sheet](https://www.pup.edu.ph/downloads/forms/PUPSISRFROG.pdf) — scoped authority/reason pattern for late grade work; its `P` vocabulary and PUP-specific consequences are not adopted.
- [PeopleSoft enrollment requirement groups](https://docs.oracle.com/en/applications/peoplesoft/campus-solutions/9.2.038/student-records/defining-enrollment-requirement-groups.html) — mature-system evidence that institutions may include or exclude in-progress coursework from prerequisite evaluation. TALA adopts the conservative completed-and-released rule without importing the configurable requirement engine.
- [PUP ACE procedure](https://www.pup.edu.ph/downloads/files/PUP_ACE_Procedures_Campus.pdf) — dated comparison evidence for adding missing subjects through a controlled adjustment path; its offices, dates, and forms are not Servitech policy.
- [PUP Graduate School grading guidance](https://www.pup.edu.ph/gs/Grading) — official comparison for a one-year `INC` deadline followed by a retake-or-no-credit consequence; TALA does not import PUP-specific enrollment restrictions or automatic grade conversion.
- [TESDA assessment and certification](https://tesda.gov.ph/About/TESDA/25) and the [official assessment FAQ](https://tesda.gov.ph/About/Tesda/127) — external competency-assessment, accredited-assessor, and NC/COC authority; they support recording a verified result without recreating TESDA operations.
- [Republic Act No. 11984](https://lawphil.net/statutes/repacts/ra2024/ra_11984_2024.html) — examination access for covered disadvantaged students and the bounded institutional-remedy context; supports rejecting a generic TALA examination hold.
- [Presidential Decree No. 451](https://lawphil.net/statutes/presdecs/pd1974/pd_451_1974.html) — institutionally approved tuition may be charged by term, school year, or unit; it does not establish a universal Servitech formula.
- [UniFAST Tertiary Education Subsidy](https://unifast.gov.ph/tes.html) — official evidence that authorized assistance may cover full or partial tertiary costs, not authority for Servitech eligibility or scholarship administration.
- [CHED Regional Office I HEMIS orientation](https://region1.ched.gov.ph/chedro-spearheads-2024-hemis-orientation/) — official evidence that HEIs validate and submit enrollment, graduate, program, and institutional information through HEMIS; it does not define a TALA report or integration.
- [CHED Citizen's Charter](https://ched.gov.ph/wp-content/uploads/CHED-Updated-CC-2025-1st-edition-033125.pdf) — CAV verification uses HEI-provided Enrollment Lists, Promotional Reports, Special Orders, or Lists of Graduates; the exact Servitech preparation, certification, and submission process remains external.
- [BIR Revenue Regulations No. 7-2024](https://bir-cdn.bir.gov.ph/BIR/pdf/RR%207-2024.pdf) — invoice as the principal tax document and statement/acknowledgment as supplementary, supporting Clinic 6's non-tax-output disclaimer.
- [NPC Circular No. 2023-06](https://privacy.gov.ph/wp-content/uploads/2024/05/2023-compendium-2.pdf), the [NPC continuity summary](https://privacy.gov.ph/npc-issues-circulars-to-strengthen-personal-data-protection-in-ph/), and the [Data Privacy Act IRR](https://privacy.gov.ph/implementing-rules-regulations-data-privacy-act-2012/) — require proportionate personal-data security, continuity planning covering backup/restoration/remedial time, periodic review/testing, processor safeguards, and policy-governed retention. They prescribe no six-hour RPO or eight-hour RTO.

### 18.4 Timetabling and Solver Sources

- [CHED Regional Office I collegiate-calendar guidance](https://region1.ched.gov.ph/wp-content/uploads/2024/05/CRMO-NO.-03-S.-2024-GUIDELINES-FOR-COLLEGIATE-AND-GRADUATE-SCHOOL-CALENDARS-AY-2024-2025.pdf) — particular schedule and minimum class-hour/day evidence for non-semestral terms; no separate Summer SIS workflow is prescribed.
- [PeopleSoft examination scheduling](https://docs.oracle.com/en/applications/peoplesoft/campus-solutions/9.2.038/student-records/scheduling-examinations.html) — bounded mature-system evidence that class/facility examination scheduling is a distinct optional subsystem rather than an inherent consequence of student-record support.
- Google OR-Tools: [constraint optimization and CP-SAT](https://developers.google.com/optimization/cp/) and [optimization overview](https://developers.google.com/optimization).
- UniTime: [official project overview](https://www.unitime.org/overview.php), [course timetabling](https://help.unitime.org/course-timetabling), and [student scheduling manual](https://help.unitime.org/manuals/student-scheduling).
- Gu, X., Li, J., and Chen, Z. (2025), [“A Comprehensive Review of University Course Timetabling Problem: Perspectives, Trends and Opportunities,” `Computation`, 13(1), 10](https://doi.org/10.3390/computation13010010).

### 18.5 Cost and Local-Market Sources

- Bangko Sentral ng Pilipinas, [Financial Markets Reference Exchange Rate Bulletin, July 3, 2026](https://www.bsp.gov.ph/Lists/RERB/Attachments/2306/03Jul2026.pdf) — BSP reference rate of ₱61.550 per US dollar; retrieved again August 11, 2026. It is a July 3 bulletin value, not a card settlement quote.
- OVHcloud: [Asia VPS plans](https://www.ovhcloud.com/asia/vps/) — `VPS-2` capacity (4 vCores, 8 GB RAM, 75 GB NVMe SSD, 1 Gbps public bandwidth with 1 TB monthly Singapore traffic quota, standard Anti-DDoS, included provider backup) and US$8.50/month ex. tax (approx. S$10.88 ex. GST) month-to-month pricing checked December 2026. Provider claims do not prove TALA recovery performance, tax treatment, unlimited scale, or final procurement price.
- Cloudflare: [R2 pricing](https://developers.cloudflare.com/r2/pricing/), [data location](https://developers.cloudflare.com/r2/reference/data-location/), and [data security](https://developers.cloudflare.com/r2/reference/data-security/) — Standard storage and operation pricing (first 10 GB-month free, free direct egress; overage past 10 GB at US$0.015/GB-month through March 15, 2027 and US$0.0185/GB-month starting January 1 / March 15, 2027 per live dashboard notice), best-effort `apac` location hint rather than residency guarantee, and provider-side encryption; checked August 11, 2026 and reconfirmed December 17, 2026. Selected as the project-reference independent off-host backup repository, still requiring institutional processor/transfer approval and client-side encryption (`rclone` crypt / `restic`).
- Hostinger: [`.com` registration and renewal example](https://www.hostinger.com/ph/tutorials/how-to-buy-a-domain-name) and live Hostinger PH catalog check dated December 17, 2026 — `.asia` at ₱299 first year / ₱769 renewal, `.org` at ₱539 first year / ₱1,069 renewal, and `.com` at ₱609 first year / ₱1,019 renewal for 12 months, excluding VAT; availability and checkout price still control.
- Hostinger: [Business Email](https://www.hostinger.com/ph/business-email) and live Hostinger PH catalog check dated December 17, 2026 — Starter Business Email at ₱348 first year / ₱828 renewal (annual billing, ₱29/mo promo / ₱69/mo renewal), ₱109/month monthly billing, or ₱912 first 4 years / ₱2,352 4-year renewal (₱19/mo promo / ₱49/mo renewal), one mailbox, excluding VAT.
- Hostinger: [Email limits](https://www.hostinger.com/support/4625828-parameters-and-limits-of-hostinger-email/) — Business Starter published 1,000 inbound and 1,000 outbound messages per mailbox per rolling 24 hours; limits may change and hPanel controls at acceptance time.
- Hostinger: [SMTP configuration](https://www.hostinger.com/support/1575756-how-to-get-email-account-configuration-details-for-hostinger-email/) and [domain mail setup](https://www.hostinger.com/support/8650765-set-up-a-domain-for-hostinger-email/) — `smtp.hostinger.com`, TLS/STARTTLS 587 or SSL 465; SMTP settings rechecked September 14, 2026, and domain-record readiness evidence checked August 11, 2026.
- Google Cloud: [Cloud Run pricing and free-tier treatment](https://cloud.google.com/run/pricing) — checked August 11, 2026. Allowances and rates are usage/billing-account inputs, not an invoice or zero-cost commitment.
- Brevo: [plan and email-limit documentation](https://help.brevo.com/hc/en-us/articles/208589409-About-Brevo-s-pricing-plans) — retained only as an alternative provider candidate reference; no Brevo plan or price is selected, and any future choice requires a fresh quotation and delivery/limit review.
- Philippine Network Foundation: [`.edu.ph` requirements](https://services.ph.net/dns/requirements.html) — optional future registration requires government-recognition evidence and a current authorization letter from the institution's president or principal; this is not an initial-deployment gate or an accreditation claim.
- ADAL Education Management System: [public module and plan pricing](https://www.adal-edu.com/) — checked August 11, 2026 for commercial-comparison normalization only.
- Academe: [public SIS feature and pricing page](https://academe.ph/) — checked August 11, 2026 for commercial-comparison normalization only.
- ISMS Philippines: [D22 School Management System brochure](https://isms.ph/downloads/D22.pdf) — accessed August 11, 2026, but the brochure is dated comparison evidence rather than a current quote; procurement requires a current vendor quotation.

### 18.6 SDLC Sources

- Hong Kong Digital Policy Office: [Rapid Application Development overview](https://www.digitalpolicy.gov.hk/en/our_work/digital_infrastructure/methodology/system_development/past_documents/rad/index.html) and [RAD Procedures Guide](https://www.digitalpolicy.gov.hk/en/our_work/digital_infrastructure/methodology/system_development/past_documents/rad/procedures_guide.html).
- [Manifesto for Agile Software Development](https://agilemanifesto.org/) and its [principles](https://agilemanifesto.org/principles).
- Schwaber, K. and Sutherland, J. (2020), [The Scrum Guide](https://scrumguides.org/scrum-guide.html).
- ISO, IEC, and IEEE (2026), [ISO/IEC/IEEE 12207:2026 — Systems and software engineering: Software life cycle processes](https://www.iso.org/standard/90219.html).

---

**Cost refresh rule:** Before procurement, deployment, or publication of a final financial claim, recheck every provider price, tax treatment, exchange rate, expected workload, storage/egress volume, backup-media model and capacity, Philippine stock and warranty quotation, payment-channel mix, email volume, enrollment assumption, support requirement, and recovery objective. Recalculate from the formulas above and retain the dated source evidence used.

</details>

<a id="table-of-contents"></a>
