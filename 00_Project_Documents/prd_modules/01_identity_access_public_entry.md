# PRD 01 — Identity, Access, and Public Entry
## Authority

This PRD owns identity, access and public-entry behavior. Use one public Sign in entry and one credential account, with server-enforced role authorization, post-authentication multi-role resolution and Staff MFA/session protections. The [#48 register](https://github.com/yosoykyle/SIA-TALA/issues/48#issuecomment-5918342932) retains decision provenance and feedback.

This PRD is the complete product authority for identity, access, public entry, account security, and bounded public content. It is sufficient to understand the module without a legacy PRD or implementation file. Product-wide terminology and mutation rules come from the [TALA System Definition Baseline](./00_system_definition_baseline.md); exact shared presentation comes from the [UI Surface Blueprint](../ui_surface_blueprint.md).
## 1. Purpose and Successful Outcome

Clinic 1 gives each person one secure TALA credential account and only the workspace contexts that person is authorized to use. It provides:

- A school-first one-page public gateway with factual Programs, institution/location context, and one public sign-in action
- Minimal Applicant account creation and email verification
- Secure Staff invitation and activation
- Verified-email sign-in and recovery
- Authenticator-app MFA for Staff-capable accounts
- Direct single-role routing and explicit multi-role switching
- A focused **Profile** account-security surface (`/<panel>/account-profile`)
- A System Administrator Users & Access workbench
- Bounded notices and FAQ
- Clear inaccessible, disabled, expired, throttled, and service-failure recovery

The successful result is not “a user table exists.” A complete journey lets a real Applicant or Staff member enter from the public page, establish or recover access, reach the correct authorized workspace, understand the next action, and remain protected against cross-role access.

Verified email is the only sign-in identifier and the single live TALA communication address. Only Applicants self-register; Staff access begins through System Administrator invitation or an authorized role change on an existing verified account.

## 2. Product Boundary and Ownership

### 2.1 TALA owns

| Responsibility | TALA treatment | Feature category |
|---|---|---|
| Credential account and verified sign-in email | Authoritative security/access record | Source record |
| Password, verification, recovery, session, and MFA | Enforced authentication controls | Source record and security control |
| Fixed workspace-role assignments | Current authorization source with audited history | Source record |
| Workspace resolution and switching | Derived authorized projection | Generated read-only view plus action |
| Account disable/reactivate | Audited access action that preserves domain records | Focused state-changing action |
| Staff access identity | Minimal name and optional institution staff identifier | Source record |
| Public notices and FAQ | Bounded published content | Source record and generated public view |
| Public Program availability | Read-only projection of Clinic 2 Program and Admission Cycle authority | Generated public view |
| Institution map and approved hero media | Bounded configured presentation inputs with factual fallback | Generated public view; not a content-management subsystem |
| Security emails and high-value audit events | Transactional output and assurance evidence | Integration output / audit record |

### 2.2 TALA records or consumes but does not decide

- System Administrator records an externally authorized Staff-role assignment or revocation. The authorizing office supplies the person, fixed role, authority reference, and effective date as operational inputs; TALA does not select Staff or model employment approval.
- Lost-factor recovery begins only after the institution verifies the Staff member's identity outside TALA. TALA records the authorized reset and its evidence.
- Clinic 2 owns admissions-cycle dates, Applicant identity, applications, requirements, matching, and admission decisions. Clinic 1 consumes only whether public account creation is currently available.
- Clinic 4 owns official enrollment, student-number creation, and the idempotent grant of Student access.

### 2.3 Explicit exclusions

Clinic 1 does not build:

- A universal Person master record
- HR, employment, appointment, or Staff lifecycle management
- Username, student-number, staff-ID, application-reference, or LRN authentication
- Social login, public API authentication, SSO, biometrics, security questions, or email-as-MFA
- A role builder, permission editor, generic policy DSL, configurable account state machine, or arbitrary Settings page
- A full CMS, page builder, general gallery, arbitrary media library (the bounded Campus photos set in Section 6.8 is the only managed media), duplicated programs-marketing catalog, map editor, or reviewer workflow
- Applicant intake, admission review, student-master creation, enrollment, finance, grades, or academic decisions
- An automatic retention/disposal module, legal-hold workflow, or ordinary deletion of security/domain history
- Email for routine saves, navigation, successful sign-in, failed sign-in, or internal queue movement

## 3. Roles and Access Boundary

The fixed roles are:

1. Applicant
2. Student
3. Registrar
4. Accounting
5. Faculty
6. Academic Head
7. System Administrator

Public is not a role. Roles and permissions are code-owned and enforced by panel gates, policies, and action authorization.

| Role | Identity/access responsibility | Identity/access boundary |
|---|---|---|
| Applicant | Creates and secures own account; uses own Applicant context | Cannot grant roles, see another account, or enter Student/Staff workspaces |
| Student | Secures own account and uses persistent historical Student context | Cannot grant roles or edit official Student identity |
| Registrar | Uses an assigned Registrar context | Cannot provision Staff, alter access vocabulary, or gain System Administrator authority through Registrar work |
| Accounting | Uses an assigned Accounting context | Cannot provision Staff or gain academic authority |
| Faculty | Uses an assigned Faculty context | Teaching assignment constrains academic work but does not create or expire the base Faculty role |
| Academic Head | Uses an assigned Academic Head context | Is not a universal co-approver or account administrator |
| System Administrator | Invites Staff, changes Staff access, disables/reactivates accounts, resets Staff MFA after external verification, manages bounded public content, and sees appropriate security evidence | Has no automatic admissions, enrollment, payment, grade, timetable-publication, or academic-record authority |

One account may hold multiple legitimate roles. TALA authorizes one active workspace context at a time; it never merges all role permissions into one combined menu.

## 4. Authoritative Conceptual Records

These are domain contracts, not approved physical table names.

| Name | Purpose | Authority owner | Classification | Required consumers | Distinction or consolidation decision |
|---|---|---|---|---|---|
| User Account | Credential, verification, security, session, invitation, and current disablement facts | Account holder for self-service facts; System Administrator for Staff/access actions | Persisted authoritative record | Every authenticated workspace | Remains distinct from Applicant, Student, and Staff domain facts |
| Staff Access Profile and role assignment history | Safe Staff identity plus fixed authorized contexts | System Administrator records the external authorization result | Persisted authoritative record plus immutable events | Workspace resolution and role-owned pages | Contains no employment or HR lifecycle |
| Verification, recovery, invitation, MFA, and session-security facts | Enforce bounded authentication journeys | PRD 01 | Persisted security facts or immutable events on the Account | Authentication and **Profile** (`/<panel>/account-profile`) | They do not require separate product modules or public resources |
| Workspace Context | Resolve one authorized role and fixed destination | PRD 01 | Derived projection/calculation | Authenticated shell | Never duplicated or stored as another role record |
| Account Access State | Present InvitationPending, VerificationRequired, Active, or Disabled | PRD 01 | Derived projection/calculation | Authentication, workspace chooser, Users & Access | Derived from current Account/security facts; no state-machine engine |
| Access Change Evidence | Preserve actor, authority, reason, effect, and time | PRD 01 through the existing audit facility | Immutable version or event | Users & Access and Governance & Audit | Reuses product audit history; no parallel audit store |
| PublicNotice and PublicFaq | Publish bounded public information | System Administrator | Persisted authoritative record with publication history | Public Gateway | Separate types because their validation and ordering differ; neither becomes a CMS |
| CampusPhoto | Maintain the bounded landing and sign-in photo set | System Administrator | Persisted image with description, order and Shown/Hidden state; file on the private disk | Public Gateway; sign-in heroes | Up to 10 photos; never a general media library (Section 6.8) |

### 4.1 User Account

Contains only:

- Verified sign-in email and pending email-change facts
- Password credential
- Email-verification facts
- Invitation/activation facts when applicable
- Disablement actor, reason, authority, optional evidence reference, and time
- Last successful sign-in
- MFA secret and recovery-code facts for Staff-capable accounts
- Session-security facts needed to enforce the accepted policy

It does not own legal name, Applicant workflow state, Student academic status, employment data, or institution decisions.

### 4.2 Staff Access Profile

Contains:

- Account reference
- Required given and family names, optional middle name, and optional separately stored suffix under the shared name primitive
- Derived display name
- Optional institution-issued Staff identifier

It contains no employment contract, rank, salary, appointment, workload, or HR lifecycle.

### 4.3 Workspace Context

Contains or derives:

- Fixed role
- User-facing label
- Destination
- Current authorization result
- Whether the context is the normal destination

The context does not duplicate the role assignment or domain profile.

### 4.4 Account Access State

Exactly one state is derived:

| State | Derivation | Available action |
|---|---|---|
| **InvitationPending** | Staff invitation exists but activation is incomplete | Activate or resend invitation |
| **VerificationRequired** | Account exists but live sign-in email is unverified | Verify or resend verification |
| **Active** | Required activation/verification is complete and account is not disabled | Sign in to authorized contexts |
| **Disabled** | An authorized disablement is currently effective | No workspace access; contact official support |

No stored workflow engine controls these states.

### 4.5 Access Change Evidence

For access assignment, revocation, disable/reactivate, and MFA reset, record:

- Actor
- Affected account
- Affected role when applicable
- Action
- Required reason
- Optional reference / authority (supported on role, identifier, disablement, and reactivation changes)
- Occurred time

The existing audit facility may carry this evidence. No parallel audit engine is created.

### 4.6 Consolidated State and Action Matrix

| State or projection | Trigger or action | Actor | Authorization | Guards | Resulting record or effect | Irreversible or superseding behavior | Cross-role projection |
|---|---|---|---|---|---|---|---|
| Public entry available/unavailable | Publish or close the current admissions-entry source | Registrar through Clinic 2 | Clinic 2 cycle authority | Current cycle and publication readiness | Public gateway derives whether **Apply** is available | Later cycle publication supersedes the projection; existing sign-in is never removed | Public sees availability; existing Applicants retain sign-in |
| `VerificationRequired` | Create Applicant account | Public applicant | Self-registration while entry is open | Unique normalized email, privacy acknowledgement and valid password | One credential account and pending verification evidence | Verification links are single-purpose; a later resend supersedes the prior pending link | Account holder sees verification guidance; System Administrator sees safe state only |
| Pending sign-in email change | Request a replacement address, then verify it | Applicant/Student-only account holder; System Administrator may initiate for Staff, Student, or Applicant accounts | Current-password confirmation; recorded reason for administrator-initiated changes | New address valid/unique; current account/source; one current pending change | Existing account remains active on its verified address; verification makes the replacement address effective | Expiry, cancellation or failed dispatch preserves the existing address. A successor request invalidates its predecessor; verification rechecks uniqueness | New address receives verification; existing address receives a security alert; account holder sees pending status and recovery |
| `InvitationPending` | Invite new Staff, resend, correct pending email, or cancel unactivated invitation | System Administrator | Fixed-role assignment (reason-free Staff invitation) | No duplicate account; final-administrator and self-escalation protections; cancel/correct restricted to never-activated pending accounts | One account, Staff access profile, role assignment evidence, and expiring activation link | Resend or email correction invalidates the previous link; cancellation removes the unactivated pending account and audits the cancellation | Invited person sees activation; administrator sees pending/expired state and recovery controls |
| `Active` | Verify email, complete activation, or reactivate | Account holder or System Administrator | Valid signed link, or recorded reactivation reason (with optional reference) | Account not disabled; Staff-capable account must complete MFA before Staff access | Authorized workspace contexts become usable | Activation/verification evidence is retained; reactivation does not erase prior disablement | Chooser shows only authorized contexts; single-role users route directly |
| MFA enrollment/challenge required | Enter a Staff-capable context | Staff account holder | Existing Staff role | Password-authenticated session; valid TOTP or unused recovery code | Staff workspace access or continued enrollment requirement | Recovery codes are single-use; reset supersedes the prior factor only after external identity verification | Staff sees security action; administrator sees bounded reset evidence, never secrets |
| Access assignment changed | Add or revoke a fixed Staff role | System Administrator | Recorded reason and optional reference | Cannot remove the final active System Administrator or self-escalate without authority | Role assignment history and refreshed workspace projection | Later authorized change supersedes current access, but history is immutable | Affected account sees added/removed context; other roles gain no authority |
| `Disabled` | Disable account | System Administrator | Recorded reason and optional reference | No self-disable; final active System Administrator protected | Sessions end and all workspace entry is blocked while domain records remain | Reactivation supersedes current disablement; disablement evidence remains | Account holder sees only disabled/support guidance; internal reason remains restricted |
| Student context granted | Finalize first official enrollment | Registrar through Clinic 4 | Clinic 4 finalization authority | Existing verified credential account; idempotency by official enrollment/student identity | Existing account gains Student access and Student becomes normal context | Retry creates neither a second account nor a second Student number | Learner sees Student context; Applicant context leaves the everyday chooser |
| Public notice scheduled/published/unpublished; FAQ published/unpublished | Save publication action | System Administrator | Public-content permission | Complete safe content and unique display order; notices validate their Asia/Manila window and optional link | Public notice/FAQ projection changes | Later edit or unpublish supersedes public projection; audit remains | Public sees only currently effective content |

### 4.7 Public Content

**About Servitech** and **Program details** present only approved school/program facts: concise introduction, description, skills, duration, credential and source-derived Apply availability where those facts exist. Program details reuse academic/admissions sources rather than duplicate marketing records. Missing facts remain unavailable or are omitted without invention. The read-only **Academic calendar** projects each non-closed Term's Active Term Calendar Package ([PRD 03 Section 6](03_academic_setup_offerings_published_timetable.md#6-term-calendar-package)): class start/end, Enrollment, Late Enrollment, Enrollment Adjustment, Course Drop and Examination Period dates, and school events/no-class days. Concurrent Terms stay separately labelled. Status is date-based (Ongoing, Today or ended) and never asserts that an action is available. Grade Entry, teaching hours, authority evidence, recorder, version and draft facts stay private; application dates remain with Admissions. No active calendar, finished dates and source failure use the shared empty state. No general CMS, gallery or news feed is introduced; news presentation remains deferred.

**Announcements** communicate time-sensitive school notices, dates, and changes on the Public Gateway. The product record is **PublicNotice**. **FAQs** answer recurring questions about eligibility, application steps, documents, sign-in, and where to get help. System Administrator maintains both from approved information; Program availability and application dates come from their owning sources.

**PublicNotice** (**Announcements**) contains a required title of 1–120 characters, required plain-text short message of 1–500 characters, publication state, optional visible-from and visible-until in Asia/Manila, an auto-assigned positive display order managed via inline drag-and-drop and keyboard reordering (unique within its effective published group), and an optional HTTPS link whose URL is at most 2,048 characters with a conditional label of at most 60 characters shown and required when a URL is entered. When both dates exist, visible-from cannot follow visible-until. Public, Applicant and preview surfaces show a **Posted** date: the publication time, or visible-from when it is later. It is derived, not entered, and never represents an event date; event dates belong to the Academic calendar.

**PublicFaq** (**FAQs**) contains a required question of 1–120 characters, required plain-text answer of 1–2,000 characters, required category label, publication state, and an auto-assigned positive display order managed via inline drag-and-drop and keyboard reordering (unique among published FAQs). The public page presents FAQs in display order. Create/edit forms support **Publish** directly, **Save as draft**, **Preview**, and **Cancel**; **Unpublish** removes items from public view while retaining publication history.

## 5. Readiness and Setup Contract

TALA does not provide a first-run setup wizard. Deployment and System Administration must establish these prerequisites:

| Check | Authoritative source | Owner | Valid condition | Effect if missing | Consuming action | Recovery |
|---|---|---|---|---|---|---|
| Fixed roles and permissions | Code-owned canonical vocabulary | Deployment/System Administrator | Roles and permissions are installed and consistent | Authenticated workspace use blocked | Authorize and route a signed-in account | Restore the approved vocabulary; do not create an editable role builder |
| Initial System Administrator | Controlled deployment record and access assignment | Authorized deployment operator | At least one verified, active account holds System Administrator | Staff access administration blocked | Invite Staff; change or recover access | Record an authorized initial assignment through the controlled operator procedure |
| HTTPS and secure sessions | Deployment configuration evidence | Deployment operator | Production traffic and cookies are securely configured | Production readiness blocked | Sign in and maintain authenticated sessions | Correct deployment configuration before enabling production entry |
| Queue, mail transport, and official sender | Operational integration configuration and dispatch evidence | Deployment operator/System Administrator | Verification, invitation, and recovery dispatch is configured; each attempt records its immediate outcome | Failed dispatch leaves the account in its recoverable pending state; production activation remains an operational gate | Create/verify account; invite/activate Staff | Restore transport/sender and use authorized idempotent resend; never roll back the account |
| Official support | Project-approved public contact paths: Servitech Facebook and `0947 737 9208` | System Administrator maintains configured values | At least one usable contact path is displayed where recovery needs assistance | Assistance guidance is degraded, but Applicant registration is not blocked | Render public/auth/failure recovery | Correct the configured public contact; do not claim monitoring or a service level TALA cannot prove |
| Privacy notice | TALA-authored notice derived from the data this journey actually collects and applicable Philippine privacy authority | Product authority; System Administrator publishes the approved build | The one-page Public Gateway exposes the notice and registration links to the same source | Missing notice is an implementation defect, not an institution-data readiness toggle | Register Applicant account | Restore the approved notice/source before accepting the build |
| Accessibility information | TALA-authored description of implemented and tested keyboard, focus, label/error, zoom/reflow, contrast, reduced-motion, and assistance behavior | Product authority; implementation evidence proves each claim | The one-page Public Gateway exposes only behavior supported by the accepted UI and tests | Missing or unsupported copy is an implementation defect; it is not a client-information blocker | Explain access behavior and assistance | Correct the implementation or the claim; never assert unverified conformance |
| Application-entry availability | Current Clinic 2 Admission Cycle projection | Registrar/Clinic 2 | A published current cycle says entry is open | New account creation through Apply unavailable; existing sign-in remains | Show **Apply** and accept Applicant registration | Clinic 2 publishes/opens an authorized cycle; Clinic 1 never edits the date |

Readiness is derived and failed-first. Successful checks use a concise summary with accessible source detail. Applicant registration availability is derived from the current Clinic 2 entry projection; it is not controlled by a manually asserted mail-ready flag or by externally hosted support/privacy/accessibility pages. A runtime mail failure after an account transaction does not erase the account or reverse another institutional transaction; it records failure, presents a safe retry/support path, and allows an authorized resend. Real sender delivery and production configuration remain deployment evidence, while implementation acceptance uses the configured test environment and mail fakes without contacting a real provider.

The first System Administrator is created through a controlled deployment/operator procedure with documented authority. The product does not introduce a publicly reachable bootstrap wizard.

## 6. End-to-End Journeys

### 6.1 Public to verified Applicant

1. Public visitor recognizes Servitech first, reads a factual school introduction, and explores active Programs with source-backed names, duration and per-program admission availability with existing-account Sign in available. Current effective school Announcements, concise FAQ, configured location and official contact support inform discovery. Compact source-derived admission availability/deadline and the Asia/Manila clock support the available Apply action; internal cycle codes, versions, checked timestamps and system mechanics stay outside visitor copy.
2. When entry is open, **Apply** opens Applicant account registration. When closed, the page explains that applications are closed while preserving Applicant sign-in for existing accounts.
3. Registration uses a compact above-the-fold layout collecting only email, password (with an instant client-side 2-item checklist: `15–64 characters` and `Passwords match`), confirmation, and acknowledgement of the linked **Republic Act No. 10173 (Data Privacy Act of 2012)** Data Privacy Notice. The acknowledgement records that the notice was presented; it is not blanket consent for later application, education, credential, or financial processing. The single notice identifies **Servitech Institute Asia Inc.** as Personal Information Controller and states actual purposes, personal data collected, Section 12 lawful basis, Section 20 organizational/physical/technical safeguards, Section 16 Data Subject Rights (including the right to lodge a complaint with the National Privacy Commission), CHED/TESDA retention and lawful disposal, and official Data Protection Officer/support channels. Ordinary personal-data bases under Data Privacy Act Section 12 and sensitive-information exceptions under Section 13 are distinguished. The institution/privacy owner must establish the applicable basis before production collection; TALA records notice/version facts and any specific consent required by the owning journey without introducing a consent-management subsystem.
4. The primary action is **Create account**. Account creation does not create an application.
5. TALA rejects duplicate email safely and does not reveal unrelated account details.
6. TALA creates the credential account in **VerificationRequired**, queues a verification email branded strictly as **Servitech Institute Asia Inc.** (no Laravel header or salutation), and shows the verification screen with a clock-skew-immune monotonic countdown timer, resend control, **Back to sign in**, and a consistent **Contact support** modal trigger.
7. Direct signed-URL verification via `ApplicantEmailVerificationController` (no `Authenticate` middleware, with `HEAD` prefetcher guard returning empty `200`, `throttle:6,1`, latest-link-only, single-use, and cross-user guards) works across all three panels (`applicant`, `student`, `admin`). Waiting verification prompt pages poll every 4 seconds (`wire:poll.4s.visible="checkVerificationStatus"`) to auto-advance once verified in another tab or device.
8. Already signed-in owners proceed directly to their resolved authorized workspace (`/applicant` or via `WorkspaceContextResolver`); unauthenticated owners redirect to `filament.{panelId}.auth.login` with a compact dismissible verified status banner and prefilled verified email (`tala.verified_email`) so sign-in enters directly with zero resend loop. Clinic 2 owns the later **Start application** journey.

Expired, already-used, malformed, throttled, and mail-failure paths must state what happened and the one valid recovery action.

### 6.2 Sign in and workspace resolution

1. Public entry offers one **Sign in** function through the shared credential route; the same action may repeat where useful. The visitor does not select Applicant, Student, or Staff before authentication.
2. The account's authorized roles and security state determine eligible destinations after authentication. Public entry never grants or discloses a role.
3. The user signs in with verified email and password.
4. Unknown email or wrong password receives the same generic failure.
5. A retained role-specific link or requested destination cannot grant access. Correct credentials authenticate once, then resolve an authorized destination with a short explanation when necessary. Every anonymous sign-in and password-recovery address, including retained role-specific links, shows the same neutral `Servitech Institute Asia` browser `<title>` (never naming `Staff Workspace` or `Student Hub` before authentication), consistent **Sign in** / **Forgot password?** headings, OWASP-safe `password reset link` + `contact support` copy (no account enumeration), and Servitech-branded password reset emails matching email verification (#94).
6. A single authorized context routes directly.
7. Multiple authorized contexts open the workspace chooser. Selecting an authorized card opens that context directly.
8. The user may switch contexts without another sign-in. Each direct route is independently authorized.
9. Confirmed sign-out from the chooser or required MFA setup ends the session and returns to unified Sign in.

A disabled account with a correct password sees only that access is disabled and the official support path. The internal reason is never displayed on the public/auth surface.

### 6.3 System Administrator to activated Staff

1. System Administrator selects **Invite staff** to provision a brand-new external Staff member, or uses **Assign role** / **Manage roles** on an existing active, email-verified Student or Staff account.
2. **Invite staff** collects institutional email, first and last name, and one or more fixed Staff roles; the system auto-generates a canonical `Staff ID` (`STF-YYYY-NNNN`) without manual ID entry.
3. TALA prevents self-escalation that bypasses authorization and prevents removal or suspension of the final active System Administrator.
4. For a new email, TALA creates one **InvitationPending** account and sends a single-use 60-minute activation link.
5. For an existing verified active account (email verified, non-disabled, and holding no actively in-progress non-closed admission application), System Administrator can either reuse the account via invitation or grant Staff role(s) directly via **Assign role** / **Manage roles**. Direct assignment keeps existing roles (such as `'student'`) intact, auto-allocates a canonical `Staff ID` (`STF-YYYY-NNNN`) when absent, records governance audit evidence, and lets `EnsureStaffMfaIsEnabled` enforce MFA enrollment on next Staff sign-in. Unverified self-registered accounts, disabled accounts, and accounts with actively in-progress non-closed admission applications are rejected cleanly (#94).
6. The administrator never enters or sees the Staff password. Dual-role accounts (e.g., learner + Staff) retain universal Object-Level Separation of Duties across Clinics (`actor !== subject` on institutional reviews, decisions, clearances, assessments, payments, coverage, adjustments, accommodations, exceptions, and grading), and System Administrator may revoke a dual-role account's final Staff role while preserving learner access and protecting the final active System Administrator (#94).
7. New-account activation proves email ownership, sets a compliant password, records activation, and continues to authenticator-app MFA enrollment.
8. TALA shows recovery codes once and requires confirmation that the Staff member stored them.
9. Expired or typo'd unactivated invitations remain **InvitationPending** until resent, corrected (**Correct email & resend**), or removed (**Cancel invitation** with audit evidence); **Resend invitation** invalidates the prior link and issues a new one.

### 6.4 Staff MFA and lost-factor recovery

1. Staff-capable accounts complete password authentication and then TOTP verification.
2. A recovery code may replace one TOTP challenge once; consumed codes cannot be reused.
3. Email cannot bypass MFA.
4. If all factors are lost, the institution verifies identity outside TALA.
5. System Administrator records the authorized reset reason, authority, and optional evidence, then resets MFA.
6. The Staff member signs in with the remaining valid credential and enrolls a new authenticator before workspace access.

Any account holding at least one Staff role is Staff-capable. It cannot bypass MFA, the shorter session, or remember-me restrictions by entering through Applicant or Student. Inside **Profile**, Staff-capable accounts cannot disable MFA and are directed to contact a System Administrator to reset a lost authenticator, whereas Applicant/Student accounts with optional MFA may turn it off using current-password confirmation or a recovery code.

Pending MFA enrollment is a Staff-workspace security gate, not a fifth account state.

### 6.5 Official enrollment to persistent Student access

Clinic 4 owns the transaction:

1. Registrar finalizes official enrollment.
2. The transaction creates the official Student number/profile when required and idempotently assigns Student access to the existing credential account.
3. It never creates a second credential account or a second Student number for a retry.
4. Student becomes the normal context after first official enrollment.
5. The completed application remains retained evidence but is removed from the everyday chooser unless a later active Applicant journey genuinely requires it.
6. Clinic 4 queues one **Official enrollment and COR ready** message. On first enrollment that same message explains that Student access is active; no separate activation email is sent. Mail failure cannot roll back enrollment.
7. Student access persists between terms and after completion; current-term eligibility controls available actions.

### 6.6 Recovery and email change

- Any eligible account may request password recovery—via a generic non-disclosing request from public **Sign in**, or via verified-email confirmation while signed in from **Profile** (`/<panel>/account-profile`) or MFA `Current password` prompts (dispatching only to the account's currently verified sign-in email without bypassing security checks).
- An emailed password-recovery link may be completed even if opened inside the same signed-in browser session: completing recovery updates the password, invalidates all sessions, clears the active browser session, and requires fresh sign-in (plus MFA where applicable).
- Completed password recovery invalidates all applicable sessions, and a self-service **Profile** password change invalidates all other applicable sessions while keeping the acting session authenticated.
- Applicant/Student-only users may request a self-service sign-in email change from **Profile**. The old address remains live until the new address is verified; the old address receives an alert.
- System Administrator may also initiate a verified sign-in email replacement for any active Staff, Student, or Applicant account with administrator current-password confirmation and a recorded reason. The same safe pending-verification transition and old-address security alert apply.
- Sensitive email, password, MFA setup/disablement/recovery-code regeneration, Staff access, disablement, and Staff MFA-reset actions require per-submission `Current password` confirmation where the acting user has a password-authenticated session. On **Profile**, `Change password` groups `Current password` visibly above `New password` and `Confirm new password` with zero hidden-field layout shift below account identity/email, `Cancel` discards unsaved edits and validation state in place without leaving **Profile**, and empty/no-op, partial, or same-as-current password submissions fail inline validation rather than reporting a false save.
- Regenerating MFA recovery codes on **Profile** confirms with per-submission `Current password` (and offers **Forgot your password?**) without requiring an authenticator code, while presenting role-specific lost-authenticator guidance (Staff contact a System Administrator for MFA reset; Applicant/Student accounts may turn off optional MFA with `Current password` or a recovery code).
- Email-based password recovery never bypasses `Current password` inline, never reveals or regenerates MFA recovery codes, and never bypasses or resets MFA.

### 6.7 Disable, reactivate, per-role suspension, and Staff access change

- Disable requires reason and authority, records actor and time, ends active sessions, and blocks every workspace.
- Disable preserves roles, profiles, applications, Student records, and audit history.
- Reactivate restores the same authorized contexts and notifies the account.
- **Per-role suspension (`user_role_suspensions`) vs. whole-account disable:** System Administrator may suspend a single assigned role (with a recorded reason) without disabling the whole account or stripping the role assignment. Suspending one role (e.g., `faculty`) blocks workspace entry for that role while leaving other active roles (such as `student` or `registrar`) fully accessible; **Restore role** lifts the suspension and restores workspace access.
- Self-disable is prohibited for System Administrator actions, and an administrator cannot suspend their own `system-super-admin` role.
- The final active System Administrator cannot be disabled or have that role removed or suspended.
- Staff roles remain until deliberately revoked. Term teaching assignments constrain Faculty work without expiring the base Faculty role.
- Assignment and revocation use fixed roles and require reason and authority plus optional evidence reference.

### 6.8 Bounded public content

Visitors can read bounded About Servitech information, browse Programs through the native anchor, and open **Read more** for approved Program details before returning to the list or Apply context. Use supplied descriptions/images and task-useful filters over existing Program facts. Omit unavailable facts without invention; no duplicate marketing catalog or CMS is introduced. Detail views retain the gateway's intake availability source.

System Administrator may create, edit, publish/unpublish, and order concise notices and FAQ entries. Notices may use publication windows in Asia/Manila. Invalid or unsafe optional notice links are rejected. Public rendering includes published FAQs and currently effective published notices. Announcements cover factual school guidance beyond admissions and remain independent of the admission cycle. Their masthead announcement cards and native Announcements anchor appear when effective notices exist or the notice source is unavailable; an available source with no effective notices creates no empty announcement card or anchor.

Programs are not Public Content records. The Public Gateway projects active Program facts and intake availability from Clinic 2 authority. Location shows a configured nonblank institutional address and a provider-generated HTTPS Google Maps embed supplied through `institution.public.map_embed_url`, with an approved external-map fallback. The embed accepts only `google.com` or `www.google.com` at `/maps/embed`, without user credentials or a nonstandard port; guessed identifiers, API keys and new provider infrastructure remain outside this boundary. School photography or video is an optional approved enhancement; its absence does not block the Public Gateway when the factual school identity, content and primary actions are complete. System Administrator manages one bounded **Campus photos** set (up to 10) in Public Content under the announcement permission. The landing page and every sign-in hero show the same visible photos in the same order. Each photo has a required description, order and Shown/Hidden state. Uploads accept JPG, PNG or WebP of at least 800 × 500 pixels, up to 8 MB and 16 megapixels, and are re-encoded to WebP without embedded metadata; hidden photos are not publicly served. Tracked default photos appear when no managed photo can be shown. It is never an arbitrary gallery. Approved video media is muted and includes a poster. Authored CSS ambient motion uses a static composition as its fallback and requires no video asset or poster file. Continuing movement retains a visible pause/stop control, preserves all meaning in text, and becomes static under reduced motion. School facts and primary native navigation, access and Apply actions remain usable without hero media or its scripting.

### 6.9 Signed-in application-status access

Applicants view current application status and respond to correction requests through signed-in Applicant Home. The Public Gateway provides existing-account **Sign in** and source-backed **Apply**, without a public status-request form or emailed application-status link.

The dedicated public status-request, token, cache, read-rate-limit and access-request email contracts are retired. Old request or link URLs recover neutrally with **Sign in**, expose no Application existence or private data, grant no access and never automatically sign out a current user. Existing authentication, verification, recovery, session and MFA controls retain their own contracts. Preserve historical audit evidence and academic records.

## 7. Authentication and Session Policy

### 7.1 Passwords

- All password creation, activation, reset, and change flows—including Applicant self-registration, Staff activation, password reset, and Profile password changes—accept 15–64 characters and do not require uppercase, lowercase, number, or symbol composition (superseding the earlier Applicant composition exception; Applicant registration shows live 15–64 character length guidance while typing).
- Allow spaces, paste, autofill, and password managers.
- Do not require periodic changes, and do not reject or force-reset existing credentials at normal sign-in when they were created before the current length policy.
- Reject known-compromised values through Laravel's privacy-preserving check when the service is reachable.
- When the compromised-password service is unreachable, apply every local length and format rule, record the degraded check for operations, and avoid exposing provider details. It does not weaken unrelated authorization.

### 7.2 MFA

- Staff-capable accounts require native authenticator-app TOTP and recovery codes.
- Email is not an MFA factor.
- Applicant/Student-only accounts do not require MFA in V1.

### 7.3 Sessions

| Account capability | Idle timeout | Remember device |
|---|---:|---|
| Applicant/Student only | 120 minutes | Allowed |
| Any Staff role | 30 minutes | Not offered |

The stricter Staff policy applies across all panels for a multi-role account.

## 8. Transactional Email Contract

| Trigger | Recipient | Safe contents | Source / idempotency key | Failure behavior | Excluded notifications |
|---|---|---|---|---|---|
| Verify or resend email | Account email | Purpose, expiry/recovery guidance, secure link | Account plus verification generation | Account remains recoverable; no duplicate account | No routine save or page-activity mail |
| Password-recovery request | Requested email when eligible | Neutral secure link and expiry | Recovery request generation; public response remains generic | Request can be safely repeated without account disclosure | No successful/failed sign-in mail |
| Staff invitation or resend | Invited email | Role-neutral activation explanation, 60-minute link, support | Invitation generation | Failure preserves `InvitationPending`; resend invalidates the prior link | No separate role-preview message |
| Email-change request | New and old addresses | Verification to new; security alert to old | Pending email-change generation | Old address remains live until new verification | No mail for an unchanged address |
| Disable or reactivate | Account email | State, effective time, support; no sensitive internal reason | Access-change evidence reference | Access action remains effective and authorized resend is available | No internal reason or authority evidence in mail |
| Staff-role change | Account email | Added/removed workspace context and support | Access-change evidence reference | Role action remains effective and authorized resend is available | No mail for teaching assignment or routine queue movement |
| Official enrollment and COR ready | Account email | Clinic 4's secure enrollment/COR notice; on first enrollment, Student access is active | Clinic 4 official-enrollment event and COR version | Enrollment never rolls back; Clinic 4 owns authorized resend | No duplicate Student-activation email |


Templates are code-defined. Delivery is queued, retried, and recorded without creating a notification-center product.

## 9. Audit and Security Evidence

Clinic 1 issues no official institutional document. Its authoritative outputs are the transactional emails in Section 8 and the bounded security/audit evidence below; neither is a transcript, registration form, financial document, or substitute for an owning clinic's official output.

Audit high-value events only:

- Staff invitation and activation
- Email verification
- Password change (`password_changed`, including **Profile** password changes) and completed password recovery
- Email change
- Role assignment, revocation, and per-role suspension/restoration
- Disable/reactivate
- MFA enrollment, challenge outcome, recovery-code use and regeneration, and authorized reset
- Last successful sign-in

Bounded security logs may retain throttling and failed-authentication evidence without passwords, tokens, MFA secrets, recovery codes, full request bodies, or a navigation clickstream. Institutional retention schedules, privacy requests, legal holds, and secure disposal remain external responsibilities. TALA provides no automatic disposal function and PRD 01 invents no retention duration.

## 10. UI Authority

Clinic 1 capability coverage, hierarchy, states and responsive/accessibility outcomes live in the UI Surface Blueprint. This PRD owns necessary information, actions and roles. Impeccable leads composition using components suited to each task.

| Page/surface | Owner/user | Primary purpose | Primary action |
|---|---|---|---|
| Public gateway | Public | Understand Servitech/TALA, current admission availability, factual Programs, location/support, and choose Apply or Sign in | Apply or Sign in |
| Applicant registration | Public Applicant | Create a credential account | Create account |
| Email verification | Applicant/Staff | Prove email ownership | Verify / Resend |
| Unified sign-in | All account holders | Authenticate once and resolve an authorized context | Sign in |
| Password recovery/reset | All eligible accounts | Restore password access | Send recovery link / Reset password |
| Workspace chooser | Multi-role account | Choose one authorized context | Open workspace |
| **Profile** (`/<panel>/account-profile`, legacy `/<panel>/account-security` redirects) | Signed-in account | Manage profile photo, email/password, session guidance, and applicable MFA | Contextual account-menu action |
| Users & Access list | System Administrator | Find accounts and identify the next access action | Invite Staff |
| Account detail | System Administrator | Review one account and take a safe access action | State-dependent action |
| Invite Staff | System Administrator | Provision fixed Staff contexts without a password | Send invitation |
| Change Staff access | System Administrator | Assign/revoke fixed roles with evidence | Save access change |
| Public Content | System Administrator | Maintain bounded announcements and FAQs | Add announcement / Add FAQ |
| Branded failure pages | Public/signed-in | Explain inaccessible, expired, throttled, or failed requests | One safe recovery action |

### 10.1 Users & Access table

Required account-list information:

- Displayed name
- Verified email
- Authorized workspaces
- Derived account state
- Invitation/verification state
- Last successful sign-in
- Created date

Search:

- Displayed name
- Email
- Linked application, Student, or Staff identifier

Native filters:

- Role/workspace
- Account state
- Invitation/verification state
- Created date range
- Last-sign-in date range

Sidebar queues:

- All accounts
- Needs attention
- Staff accounts
- Multi-role
- Learners

Toolbar actions:

- **Assign role** (visible on `All accounts` and `Multi-role` queues; grants Staff roles directly to active, email-verified Student or Staff accounts)
- **Invite staff** (provisions brand-new external Staff accounts with auto-generated canonical `STF-YYYY-NNNN` Staff ID)

Row actions:

- View account
- Resend invitation or verification
- Correct email & resend (unactivated pending invitations)
- Cancel invitation (unactivated pending invitations)
- Change sign-in email (active Staff, Student, or Applicant accounts with administrator current-password confirmation)
- Send recovery link
- Manage roles (Staff and active email-verified Student accounts; updates Staff workspaces, grants Staff roles directly to Students, or requests verified email change)
- Suspend role / Restore role (per-role access suspension and restoration without blocking other active roles on the account)
- Disable (hidden on signed-in administrator's own row)
- Reactivate
- Reset Staff MFA

There is no delete, archive, password input, role creation, or permission editing.

### 10.2 Account detail

Account review requires the following information, with current state and permitted action readily identifiable:

1. Account state and next action
2. Staff access profile and system-managed `Staff ID` (`STF-YYYY-NNNN`) alongside `Student No.` when applicable
3. Assigned role contexts (with visible `Suspended` badge on any suspended role)
4. Linked Applicant/Student domain profiles
5. Security facts
6. High-value audit history

Technical IDs and evidence references remain secondary detail.

### 10.3 Presentation rules

- Queue, account-detail and input presentations follow the task-specific composition in DESIGN.md and the matching surface brief. Keep current work and decision facts visible; group secondary history and controls without obscuring recovery.
- A wizard is not used for registration because the form is only email/password. Staff invitation is a focused form, not a workflow builder.
- The public page and authentication family use one school-branded **Sign in** entry without a pre-authentication role menu or **Choose another workspace** link. Authorized multi-role choice and switching remain available after authentication; verification/recovery retain necessary support and safe account exit.
- Public and authenticated decisions follow the UI Blueprint's ethical presentation standard: defaults disclose their source and remain reversible; persisted progress and saved state are factual; consequential actions are never preselected; and warnings name the real consequence, owner, date/source, and recovery path without pressure.
- A chooser shows authorized contexts only; it has no unavailable roles, counts, previews, or analytics.
- System Administrator tables use native Filament filter panels and active indicators, not custom column-header dropdowns.
- Status and recovery never rely on color alone.

## 11. Responsive, Accessible, and Failure Behavior

- Public and learner-facing pages qualify at 360 × 800 CSS pixels and larger.
- Public and authentication pages provide semantic landmarks, a visible-on-focus skip link, and consistently placed official support.
- Access cards stack on mobile.
- The shared Sign in action may repeat where useful and is a semantic link usable by focus, click, tap, and keyboard. Role authorization and Staff session/MFA policy are enforced after credentials are verified, independently of the entry link.
- Authentication and security forms remain single-column at narrow widths.
- Authentication fields support correct autocomplete, paste, and password managers.
- Users & Access hides or stacks secondary columns while preserving identity, state, and next action.
- Current row actions have clear labels, priority and consequences.
- Focus is visible and not obscured; labels and instructions are programmatically associated; errors identify fields, announce a summary, and focus the first error; state changes include screen-reader status text.
- Interactive targets meet the WCAG 2.2 minimum and use comfortable touch sizing where practical.
- Content remains usable at 200% zoom, in high-contrast mode, and with reduced motion.
- The Public Gateway remains one Bootstrap page. Home, conditional Announcements, Calendar, About, Programs, FAQ and Visit use native in-page anchors, in that order in the menu and footer, with an accurate current-section cue (#61 F89/F100). The school-first introduction and **Apply** lead the masthead, using current open/closed intake facts; existing-account **Sign in** remains available. Compact admission availability and effective school Announcements share one clearly labelled card stack with manual Previous/Next controls and position; their authoritative sources stay independent. Announcements navigation reveals the notice card and identifies the current destination. The About section's factual introduction and approved facts follow the masthead, then Programs with supplied descriptions/images, task-useful fact-based filters and **Read more** details under Section 6.8. Status and corrections lead to signed-in Applicant Home under Section 6.9. The map iframe has a meaningful title, lazy loading, a minimum 200-pixel height and an external-link fallback. Support copy serves actual admissions, location, access, privacy and accessibility needs. The privacy notice covers current account/application purposes and applicable bases. Support, Privacy Notice, and Accessibility retain the approved bounded Bootstrap modal treatment: full-screen below the small breakpoint; wide, centered and scrollable above it; labelled title, close control, Escape dismissal, contained focus and focus restoration.
- Approved hero media never carries task meaning by itself. Approved video is muted and has a poster; authored CSS ambient motion has a static composition fallback. Continuing movement is pausable and becomes static under reduced motion, including when scripting is unavailable. Missing media or an unavailable map embed leaves the textual content and external map fallback intact.
- All public authentication screens (Sign in, Create applicant account, Forgot password, Reset password) combine native HTML5 constraints (`type="email"`, `required`) with a shared capture-phase client-on-submit validator (`tala-auth-validation.js`) and calm pre-submit styling (no premature red borders while typing or tabbing; instant client feedback on submit; authoritative server validation).
- Rate-limit protection enforces a 5-attempt / 60-second rolling cooldown on Sign in and MFA (and a 2-attempt / 60-second rolling cooldown on Password Reset and Applicant Registration), displays non-enumerating remaining-attempt warnings when `2` and `1` attempts remain, clears triggering inputs immediately on throttle, and replaces the form with a shared inline countdown dial inheriting TALA's session-idle dial visuals with subtle ambient kinetic feedback (plus a **Use another account** escape on Sign in and MFA).
- Auth screens open **Contact School Support** (referencing `Servitech account` and official school channels) and the **RA 10173 Data Privacy Notice** directly in place via TALA's shared `<x-filament::modal>` so entered form data remains intact (with SPA-excluded landing `/?modal=privacy` and `/?modal=support` URLs as progressive fallback), alongside a **Back to school site** return link.
- Before expiry, the idle warning offers **Stay signed in** when the security policy permits. After idle expiry, every role returns to shared **Sign in** and sees the inactivity toast. A fresh sign-in follows the usual authorized workspace routing.
- 403, 404, 419, 429, unexpected error, and temporary-unavailable pages preserve Servitech/TALA identity with a clean primary/secondary action hierarchy, a consistent inline **Contact support** link, no stray `"HTTP 403"` footer caption, and one safe recovery route.
- Validation appears beside the relevant field and preserves entered non-secret values when safe.
- Loading and empty states explain whether the user should wait, change a filter, create the first record, or contact the responsible owner.
- A direct unauthorized record route returns inaccessible behavior without leaking record existence.
## 12. Lifecycle, Validation, Confirmation, and Recovery

The following matrix is the controlling module-specific mutation contract. Product-wide primitives, stale/conflict behavior, and critical-action evidence are summarized here where they affect identity behavior.

### 12.1 Authority-hardening control matrix

| Action or record | Who and when | Validation/readiness | Confirmation and audit | Limits, deletion, and recovery |
|---|---|---|---|---|
| Applicant registration and verification | Public user while registration is available (plus cross-panel verification for Student and Staff) | Email primitive; password 15–64 characters without mandatory uppercase, lowercase, number, or symbol composition, with instant client-side 2-item checklist (`15–64 characters` + `Passwords match`); shared capture-phase client-on-submit validation; RA 10173 Privacy Notice acknowledgement; no protected duplicate disclosure | Routine submission records the credential reference and queues Servitech-branded verification mail (no Laravel header/salutation) | One credential account per normalized email. Registration enforces 2 attempts per 60-second rolling cooldown with inline countdown dial and immediate input clearing; resend allows 1 attempt per 60s for Applicants and 2 attempts per 60s for Student/Admin; token expires after 60 minutes with a clock-skew-immune monotonic countdown. Direct signed-URL verification works without prior sign-in across `applicant`, `student`, and `admin` panels (`HEAD` prefetcher guard, `throttle:6,1`, latest-link-only, single-use, and cross-user guards), prompt tabs auto-advance via `wire:poll.4s.visible`, signed-in owners enter their resolved workspace, and unauthenticated owners redirect to panel login with a dismissible verified banner and prefilled email |
| Sign-in, MFA, and recovery | Account owner; Staff context requires enrolled TOTP | Five failed login/MFA attempts per normalized account/IP per 60-second rolling cooldown (two attempts per 60s for password reset) with non-enumerating `2` and `1` remaining-attempt warnings, immediate input clearing, and inline countdown dial (with **Use another account** on Sign in/MFA); shared client-on-submit validation; stricter Staff session policy; valid recovery token/code; Profile rejects empty/no-op, partial, and same-as-current password saves inline | Sensitive account changes (Profile password/email edits and MFA setup/disable/recovery-code regeneration, with recovery-code regeneration confirming via `Current password` without an authenticator code) require per-submission `Current password` confirmation; `Cancel` discards unsaved Profile edits in place; authenticated password-recovery requests dispatch only to the verified email; Profile password changes end other sessions and log `password_changed`, while completed recovery ends all sessions | Throttle waits for 60-second window reset, never permanent auto-lock. Email recovery never bypasses MFA or regenerates codes. Recovery codes are shown once and complete-set replacement invalidates the prior set |
| Email change | Applicant/Student-only account holder; System Administrator initiates for Staff-capable accounts after current-password confirmation | New email valid/unique; current account/version; one current pending change; verify the replacement before it becomes effective | **Change sign-in email** shows session and notification consequences; Staff change records authority/reason; audit old/new address safely | Prior verified email remains active until successor verification completes. Expiry/cancellation preserves it; stale/conflicting verification applies no change |
| Staff invitation/resend/activation | System Administrator with Staff-access authority | Existing eligible verified account is reused; fixed role; unique active invitation; mail readiness | **Invite Staff** or **Resend invitation** shows role, recipient, expiry, and that the prior link becomes invalid | One active invitation per account/scope; expiry creates no account. Resend invalidates prior link; activation is idempotent |
| Role assignment/revocation | System Administrator | Fixed role set; authority/reason; current account; transactional final-active-System-Administrator protection | Named confirmation shows gained/lost workspaces and sessions; records before/after roles and reason | No role builder or account deletion. Rejected final-admin action changes nothing and is safe to retry after another administrator exists |
| Disable/reactivate | System Administrator for another account; self-disable is unavailable | Current account/state, reason/authority, affected contexts, and transactional final-active-System-Administrator protection | **Disable account** states that all sessions and contexts end while history remains; **Reactivate account** states restored access | Accounts are never archived or deleted. Disablement preserves every domain link; reactivation does not recreate roles or records |
| MFA reset | System Administrator under bounded recovery authority | Verified subject/recovery basis, current-password confirmation, current Staff account | **Reset Staff MFA** shows session termination and re-enrollment requirement | Old factor and recovery codes become unusable; no secret is displayed or recoverable |
| Public Notice/FAQ Draft | System Administrator | Bounded text and safe content; notice window/link and type-specific display order | Save Draft retains the entered content | Hard-delete only before first publication and without references. Previously published content is unpublished or superseded, never deleted |
| Publish/unpublish public content | System Administrator | Current record/version, complete safe content and unique published order; notices also validate window/link | **Publish [type]** or **Unpublish [type]** shows public visibility and the notice's effective window when supplied | Atomic and idempotent; stale version changes nothing. Public projections follow the current publication state and applicable notice window |

All identity mutations revalidate authorization and version server-side. Conflicting changes are never merged. Inaccessible and duplicate-account responses disclose neither whether another person exists nor their roles, state, or identifiers. Email delivery failure never reverses the access transaction and retains the same immutable email idempotency key.
## 13. Technical and Operational Boundaries

This PRD names conceptual product records, actions, and acceptance behavior; it does not prescribe physical tables, routes, classes, migrations, or an implementation sequence. A later journey-complete slice must reconcile Fortify, Filament panels, role assignments, policies, current account fields, tests, and every consumer against this authority before retaining or changing them.

## 14. Acceptance and Defense Scenarios

The implemented module must prove:

- Application entry open/closed, including existing Applicant sign-in while closed
- Minimal registration and no accidental application creation
- Duplicate-email guidance without account disclosure
- Verification required, resend throttle, expired/used links, and dispatch failure recovery
- Password creation, change, and reset against the unified Section 7.1 policy (15–64 characters without mandatory composition, allowing spaces/paste/autofill, with compromised-value checks and no forced reset of existing accounts on normal sign-in)
- Session invalidation after completed recovery
- One public sign-in with verified email and authorized Applicant/Student/Staff resolution
- Wrong-entry recovery without pre-authentication role disclosure
- Single-role direct routing and multi-role choosing/switching
- Staff invitation, 60-minute expiry, resend invalidation, activation, and forced MFA enrollment
- Valid/invalid TOTP and single-use recovery codes
- Externally authorized and audited MFA reset; no email bypass
- Staff-capable account unable to bypass MFA/session policy through Applicant or Student entry
- Fixed role matrix and direct unauthorized-page/record behavior
- System Administrator unable to perform academic, enrollment, payment, or grade actions without a separately legitimate role
- Disable/reactivate preserving roles and linked records
- Disabled-message privacy, self-disable rejection, and final-admin protection
- Learner versus Staff email-change ownership
- Official-enrollment hook granting Student access idempotently without a second account or Student number
- Notice publication windows and safe links; FAQ publish/unpublish; one display order per content type
- Factual Program projection from current Program/Admission Cycle authority without duplicate marketing records
- Approved hero-media and map fallback behavior, including a visible pause control for continuing movement, video poster or static CSS fallback, reduced motion, and no dependency on media or scripting for meaning
- Ethical defaults, persisted progress/saved state, active choice for consequential actions, factual warnings, and visible alternatives
- Native search and role/state/verification/date filters with active indicators
- Empty, loading, validation, error, keyboard, screen-reader, desktop, and mobile behavior
- Policy traceability for every automatic security rule

### 14.1 Synthetic Demonstration Data

This module supplies credential and role contexts for the coordinated baseline of 47 Students, nine Faculty, Registrar, Accounting, Academic Head, and System Administrator personas. All identities use `example.test`; references are stable synthetic values and contain no real person data. PRD 01 owns only access facts and consumes no invented academic or finance detail.

| Reference | Persona and starting state | Roles/contexts | Demonstrated evidence |
|---|---|---|---|
| `C1-APP-ACTIVE` | Ana Applicant, `ana.applicant@example.test`, active and verified | Applicant | Open-entry sign-in, direct routing, Profile |
| `C1-APP-VERIFY` | Vera Applicant, `vera.verify@example.test`, `VerificationRequired` | Applicant pending | Expired verification, resend, verification completion |
| `C1-STAFF-INVITE` | Felipe Invitee, `felipe.invitee@example.test`, `InvitationPending` | Faculty pending | Invitation expiry, resend invalidation, activation, MFA enrollment |
| `C1-STAFF-ACTIVE` | Regina Registrar, `regina.registrar@example.test`, active | Registrar | Unified sign-in, TOTP, Staff session policy |
| `C1-MULTIROLE` | Mara Multi-role, `mara.multirole@example.test`, active | Student and Faculty | Workspace chooser, switching, Staff policy across contexts |
| `C1-DISABLED` | Diego Disabled, `diego.disabled@example.test`, disabled | Applicant | Generic disabled guidance, inaccessible direct route, reactivation |
| `C1-FINAL-ADMIN` | Sienna Administrator, `sienna.admin@example.test`, active | Sole System Administrator | Rejected self-disable and final-administrator role-removal attempts |
| `C1-CONTENT` | Three notices and four FAQ entries | Public projection | Notice scheduling/expiry and unsafe-link rejection; FAQ publish/unpublish; type-specific display ordering |

### 14.2 Browser Acceptance Walkthrough

| Persona / preconditions | Entry | Action | Visible evidence | Cross-role result | Output | Failure branch | Pass condition |
|---|---|---|---|---|---|---|---|
| Public visitor; entry closed then open | Public gateway | Inspect closed state, Programs, FAQ, map context, and single public sign-in; then select **Apply** after Clinic 2 opens entry | Availability, active Program source, support, privacy/accessibility links, institution/location, and single public sign-in remain clear | Existing Applicant sign-in remains available | Applicant registration entry only when open | Unsafe public link, unavailable map/media, or unavailable source shows a textual safe fallback | No duplicate marketing/CMS detour, no artificial urgency, and no application is created by registration |
| `C1-APP-VERIFY` | Applicant registration | Create account, open expired link, resend, verify | Generic duplicate protection, pending state, resend guidance, verified completion | System Administrator sees bounded state, not secrets | Verified Applicant access | Mail failure preserves account and offers retry/support | One account reaches Applicant workspace |
| `C1-APP-ACTIVE` | Applicant sign-in | Use unified sign-in or a retained role-specific link; update password on **Profile** (`Current password` visibly above `New password` / `Confirm new password` inside `Change password`, with in-place `Cancel` discard) or request password recovery (public or signed-in via **Profile** / MFA prompts), then reset password even inside an active browser session | School identity, generic auth error, authorized destination, `Current password` enforcement, recovery result | Other roles remain undisclosed | Applicant workspace, `password_changed` audit event, invalidated other/all sessions, and clean sign-out requiring fresh login on reset | Wrong `Current password`, empty/no-op, partial, or same-as-current password submissions fail inline without false save; used/expired recovery link has one safe action | Authentication occurs once, route authorization holds, and email recovery never bypasses MFA |
| `C1-MULTIROLE` | Staff sign-in | Complete MFA, choose Student, switch to Faculty | Only authorized contexts, current context identity, stricter Staff session policy | Student and Faculty projections remain separate | Correct destination for each chosen context | Direct unauthorized role route is inaccessible without record leakage | No combined-role dashboard or privilege merging |
| System Administrator and `C1-STAFF-INVITE` | Users & Access | Invite Staff, expire/resend link, activate, enroll MFA | Pending/expired state, invalidated old link, fixed roles, access evidence | Invitee receives Staff context after MFA | Activated Staff account | Duplicate-email path reuses an eligible verified account | Administrator never enters a password; one account is used |
| System Administrator and `C1-DISABLED` | Account detail | Disable, attempt sign-in/direct route, then reactivate | Required authority evidence, ended sessions, generic support guidance | All contexts blocked then restored | Immutable access-change evidence | Mail failure does not reverse access state | Linked records and roles remain intact |
| `C1-FINAL-ADMIN` | Account detail | Attempt self-disable and final-admin removal | Specific authorized-user error with no state change | Administration remains available | Rejected consequential-action evidence | Stale record requires refresh before retry | Final active administrator protection holds server-side |

Implementation verification must target **test_tala_db** for DB-backed tests, use focused PHPUnit, format modified PHP with Pint, run narrowed Larastan for changed typed paths, run **git diff --check**, and complete browser acceptance. Those checks are implementation gates, not evidence that the current application already conforms.

## 15. Evidence and Decision Basis

| Claim area | Evidence class | Treatment |
|---|---|---|
| Proportional identity collection, controlled access, and security safeguards | [Data Privacy Act](https://privacy.gov.ph/data-privacy-act/) and [NPC security guidance](https://privacy.gov.ph/npc-issues-circulars-to-strengthen-personal-data-protection-in-ph/) | Governing privacy/security principle |
| Password/passphrase and authenticator guidance | [NIST SP 800-63B](https://pages.nist.gov/800-63-4/sp800-63b.html) | Security benchmark, not Philippine college policy |
| LRN meaning | [DepEd Order No. 22, s. 2012](https://www.deped.gov.ph/2012/03/20/do-22-s-2012-adoption-of-the-unique-learner-reference-number/) | Confirms LRN is a basic-education identifier, not a college sign-in credential |
| Authentication, verification, password broker, sessions, email change, MFA, and Filament surfaces | [Laravel authentication](https://laravel.com/docs/12.x/authentication), [Laravel Fortify](https://laravel.com/docs/12.x/fortify), and version-compatible Filament capabilities | Technical implementation boundary |
| Existing Fortify, panels, Spatie roles, public/auth shell, and current account fields | Current repository inspection | Implementation evidence only |
| Academico identity model | Bounded qualified-reference inspection | Rejected as product authority; only generic session/policy patterns may be adapted |

No Philippine higher-education source requires username login, a role builder, an HR profile, a general CMS, or the legacy account state machine. Those features therefore require their own proven institutional need; none was established for Clinic 1.

## 16. Assumptions and External Responsibilities

- The institution's authorizing office supplies Staff-role approval and completes off-system identity proof for lost-factor recovery. These are external operational inputs; System Administrator records only the authorized assignment or reset result and its evidence.
- Account disablement preserves every domain link. Ordinary UI never deletes Account or security history; lawful retention/privacy/disposal operations remain external under the product-wide boundary.
