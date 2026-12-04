# PRD 02 — Application, Admission Decision, and Enrollment Readiness
## Authority

This PRD owns bounded application intake and one Registrar enrollment clearance. TALA stores selected preliminary uploads. The Registrar handles receipt, custody, authenticity review and follow-up of paper credentials externally. Each delivery slice verifies implementation against the current contract. The [#48 register](https://github.com/yosoykyle/SIA-TALA/issues/48#issuecomment-5918342932) retains decision provenance and feedback.

This PRD is the complete authority for Admission Cycles, Applicant applications, selected preliminary evidence, correction, decisions, Registrar enrollment clearance, and the derived enrollment-readiness handoff. It is understandable without legacy admissions documents or current implementation. Shared terms and controls come from the [baseline](./00_system_definition_baseline.md); shared screen behavior comes from the [UI Surface Blueprint](../ui_surface_blueprint.md).
## 1. Purpose and Boundary

Clinic 2 owns the journey from a verified Applicant account to an enrollment-ready admissions record. It does not create a Student profile, student number, Student role, enrollment, payment obligation, study plan, or class placement.

The institutional boundary is deliberate:

| Responsibility | Owner | TALA responsibility |
| --- | --- | --- |
| Submit an application and preliminary review copies | Applicant | Source record and private evidence versions |
| Review preliminary evidence and decide admission | Registrar | Authorized decision record and applicant-safe projection |
| Present, receive, review, verify and follow up paper credentials | Applicant, prior school, and Registrar outside TALA | Show source-backed instructions, the Registrar's per-paper check results (Section 9.2) and one attributable Registrar clearance; no custody, courier or appointment record |
| Decide authenticity or an exceptional institutional case | Authorized institutional officer outside TALA | Registrar confirms the resulting enrollment clearance without recreating the office process or arbitrary waiver |
| Determine enrollment readiness | TALA from approved admissions facts | Derived read-only result |
| Register, place, assess, officially enroll, and create the Student identity | Clinic 4 | Consume the same ready-applicant projection without copying it |

The normal path is public Applicant self-service. Registrar-assisted entry is a bounded exception that uses the same application, requirement version, validation, decision, and history; it does not create a second workflow.

For ordinary assistance, require an eligible Applicant owner and a short reason before Registrar draft entry becomes available. Record the assisting Registrar, Applicant owner and time with the existing attributable draft-save evidence. A separate approval reference and an office-evidence reference are optional supporting details when an existing authorization or office-held record is relevant; routine help requires neither a separate approval nor a new approval process. Preserve any references already recorded in history. Office references identify existing records and must not contain private evidence content.

Registrar assistance can prepare, save or discard an unsubmitted Draft only. It cannot edit a submitted application or complete the Applicant's scoped correction. The Applicant reviews their declarations and performs first submission. Assistance context precedes the shared five-step form without creating another Applicant step or locking unrelated sections. Missing assistance context prevents assisted writes and shows a field-specific validation message; it must not claim that a file failed or an application was partly saved when neither happened.

## 2. Evidence and Policy Basis

This contract is grounded in:

- [CHED CMO No. 40, s. 2008 — MORPHE](https://ched.gov.ph/wp-content/uploads/2017/10/CMO-No.40-s2008.pdf), especially the admission credentials and official-enrollment conditions for first-year and transferee students.
- [DepEd Order No. 22, s. 2012](https://www.deped.gov.ph/2012/03/20/do-22-s-2012-adoption-of-the-unique-learner-reference-number/), which establishes LRN as a confidential, permanent basic-education identifier rather than a college login credential.
- [Data Privacy Act and NPC guidance](https://privacy.gov.ph/data-privacy-act/) for transparency, legitimate purpose, proportional collection, security, and limited retention.
- [PUP iApply](https://www.pup.edu.ph/iapply/procedure/caepup) and [PeopleSoft admissions](https://docs.oracle.com/en/applications/peoplesoft/campus-solutions/9.2.038/recruiting-and-admissions/adding-new-applications-manually.html) as benchmarks for separating application, checklist visibility, admissions review, and later Student creation. These patterns do not supply Servitech policy.

No approved institutional admissions handbook has been supplied. Institution-specific requirements, exceptions, dates, decision standards, and retention periods remain effective only when their authorized source is recorded.

## 3. Supported and Excluded Applicants

Clinic 2 supports:

- First-year applicants.
- Transferee applicants.
- SHS, ALS A&E, and PEPT or equivalent as qualifying credential bases, not separate applicant types.

The following are excluded until an approved institutional policy proves the need:

- Returning or readmission applicants. They retain their Student identity and use the lifecycle process.
- Foreign-student processing requiring Bureau of Immigration authority.
- Cross-enrollees, second-degree applicants, non-degree or special students, and refresher-course students.
- Entrance-exam, interview, appeal, scholarship, medical, accommodation, credit-evaluation, courier, appointment, and physical-document custody workflows.
- Applicant schedule, delivery-modality, preferred-time, or faculty-arrangement collection.

An applicant with foreign citizenship or foreign-issued credentials receives a clear Registrar contact path. TALA does not place that applicant into an unsupported automated flow.

## 4. End-to-End Narrative

1. Clinic 1 provides a verified Applicant account.
2. While an eligible published Admission Cycle is open, the applicant chooses an accepting Program and Student type. TALA resolves the Cycle from the authorized entry context; the applicant does not choose an internal Cycle.
3. The applicant completes a five-step form and may save a partial draft.
4. First submission assigns a stable application reference and freezes the submitted snapshot. New references use a short yearly sequence, `APP-{four-digit year}-{NNNN}` (for example `APP-2026-0042`), allocated from a locked per-year counter like the student number (`SIA-{year}-{NNNN}`); a database unique constraint remains authoritative (#94, owner decision December 1, 2026). Earlier long references such as `APP-2026-ABCD-EFGH-JK23` remain unchanged and searchable, including submitted snapshots, acknowledgments and retained history. The reference identifies the record and grants no access by itself.
5. Before review starts, Applicant may commit recorded edits as successor submitted versions. Registrar explicitly starts the authorized review flow and reviews its current facts, identity warnings and preliminary copies together; ordinary read-only inspection does not start review or lock edits.
6. A problem produces one scoped correction request naming only the affected fields or evidence, instructions, responsible party, and deadline.
7. In that review context, Registrar records each submitted copy's result and the outcome in one **Review application** modal (#99 Scope 10, November 24, 2026): a copy marked Action needed holds the decision until the copy is replaced through Request corrections; `Admitted` requires acceptable preliminary evidence and resolved identity warnings; `NotAdmitted` records its private review basis and safe explanation and is final (Section 5.4). Common reasons plus **Other** reduce repeated typing without merging private notes and Applicant instructions.
8. An admitted applicant receives the school's instructions for presenting physical credentials or arranging official school-to-school records. The approval email lists each physical paper and the paper deadline when the Cycle sets one.
9. The school receives and keeps the paper credentials outside TALA. **Admit — papers confirmed** may atomically record admission and matching clearance after all physical requirement checks are confirmed. **Admit — papers pending** leaves one follow-up, **Check enrollment papers**, where the Registrar records each paper's check result before clearance (Section 9.2); it never fabricates clearance.
10. A current `Cleared` result and current admitted decision, with identity warnings resolved, produce `ReadyForEnrollment`.
11. The same application appears automatically in Clinic 4's registration queue. There is no handover button and no copied applicant record. For a walk-in applicant, the Registrar may instead start the enrollment from the admission record (**Start enrollment**, or **Record clearance and start enrollment** in the clearance step) through PRD 04's Registrar-assisted start, so the Applicant does not need to sign in. Payment stays inside the enrollment case (owner decision, November 22, 2026, #96).
12. Clinic 4 later owns versioned proposed registrations within the current `RegistrationCase`, placement, finance clearance, registration, official enrollment, Student-profile creation, student-number generation, and Student access. It does not create a standalone Study Plan.

Preliminary review acceptance, admission, Registrar enrollment clearance, and enrollment readiness are different facts. Clearance records the school's permission to proceed after its external checks; it does not claim TALA authenticated every paper credential. An enrollment-ready applicant is not yet an official Student.

## 5. Application State, Corrections, and Decisions

### 5.1 Stored and derived vocabulary

Stored application states are:

- `Draft`
- `Submitted`
- `ActionNeeded`
- `Admitted`
- `NotAdmitted`
- `Withdrawn`

Derived projections are:

- `AwaitingRegistrarClearance`
- `ReadyForEnrollment`
- `RegistrationStarted`, derived from Clinic 4's linked record
- `Expired` and `Closed`, derived from the Admission Cycle deadlines (Section 7.4)

`Submitted` identifies a submitted application without a final decision; its recorded review-start boundary controls editability. Use the existing stored states and derived projections to present the journey rather than adding an UnderReview application status.

### 5.2 Editing and corrections

- Draft fields remain editable.
- While `Submitted` and before explicit authorized review starts, ordinary Applicant edits remain available. Each committed edit creates a validated successor submitted version; the stable reference and prior snapshots/evidence remain immutable. First-submission timing governs first submission, not an invented new deadline for editing an already submitted record.
- A pre-review Student type change follows Section 8 within the application's bound Cycle and Term. A committed Submitted edit validates and records its facts, permitted evidence changes and successor snapshot atomically; a failed commit creates no partial successor.
- Starting review records reviewer/time and the exact current source atomically. History viewing or read-only inspection does not lock editing. Once review starts, only fields/evidence named by an active correction request reopen; a final decision locks ordinary edits. Existing authorized correction, supersession and reopening paths retain their guards. No mandatory `UnderReview` application state or status rename is introduced.
- Before the first admission decision, Registrar may explicitly request a Student type correction under Section 8. The request names the supported target type and the complete dependent correction scope within the same bound Cycle and Term. Applicant completes the correction; it neither unlocks ordinary edits nor authorizes Registrar to submit on Applicant's behalf.
- The ordinary-edit boundary remains effective through correction/resubmission and withdrawal/reopening. Each review action rechecks the current source. Retained genuine review facts remain attributable evidence; read access, an unreviewed copy or a default projection never fabricates historical review start.
- Correction and decision reasons offer common task-specific choices and **Other**. Private review basis and Applicant-safe instructions remain distinct. A correction request contains affected items, one consolidated applicant instruction, responsible party, a required due date/time on or before the Admission Cycle's correction boundary, actor, and time.
- Registrar may issue a new scoped correction after public application closing and through the inclusive correction boundary. After that boundary, a new request requires an authorized correction-boundary extension.
- An already active correction remains actionable after public closing, its due time, or the correction boundary. Overdue remains `ActionNeeded`; TALA never auto-rejects or withdraws the application.
- Corrected items return the application to `Submitted` for review.
- The prior submitted snapshot, evidence version, review result, correction request, and resubmission remain in history.
- Correction and resubmission retain every unaffected current upload and its source metadata. Only an authorized replacement creates a new evidence version; reopening the form or saving other facts never detaches a retained file or requires it to be uploaded again. Duplicate/conflicting input identifies the affected requirement and the permitted reuse or replacement remedy while preserving other input. Recheck application, requirement, evidence ownership and current-version scope; this introduces no cross-person or global checksum rejection policy.
- Server-side guards prevent stale, unauthorized, or out-of-order edits even when a page remains open.

### 5.3 Discard, withdrawal, and reopening

- **Discard draft** is available only before first submission and removes the draft's temporary uploads.
- An applicant may self-withdraw a `Submitted`, `ActionNeeded`, or `Admitted` application until Clinic 4 starts an active registration (`InProgress` or `OfficiallyEnrolled`; `Cancelled*` and `NotEnrolled` cases do not block withdrawal). Confirmation is required; the reason is optional.
- Registrar-recorded offline withdrawal requires a reason and authority.
- Registrar may reopen a withdrawn submitted application before registration begins when the Admission Cycle permits. The same reference, snapshots, evidence, and history are preserved.
- A withdrawn application is historical, not deleted or silently replaced by another same-cycle record.

### 5.4 Decisions and reconsideration

- Registrar owns routine `Admitted` and `NotAdmitted` decisions. For an ordinary first decision, the recorded Registrar, time, internal reason and safe applicant explanation supply attributable authority; a separately entered approval reference is optional.
- A replacement decision requires a separate approval reference. Recording it does not waive identity, preliminary-evidence, authorization or current-version guards, and creates no additional approval workflow.
- Appeals occur outside TALA.
- `NotAdmitted` is final: **Review application** is no longer offered after it, and the Applicant sees the Registrar's safe reason on Home (owner decision, November 22, 2026, #96). Common rejection reasons include **Submitted documents do not match the current curriculum**.
- An erroneous `Admitted` decision is corrected through an append-only superseding decision containing the previous decision reference, reason, authority, safe applicant explanation, actor, and time.
- A superseding decision never edits or erases the earlier decision.
- Academic Head participates only when a verified institutional policy assigns a genuine academic exception; Academic Head is not a universal co-approver.

### 5.5 Consolidated State and Action Matrix

| State or projection | Trigger or action | Actor | Authorization | Guards | Resulting record or effect | Irreversible or superseding behavior | Cross-role projection |
|---|---|---|---|---|---|---|---|
| Admission Cycle `Draft` | Create or revise cycle | Registrar | Admissions-cycle management | Valid target term and bounded vocabulary | Draft cycle and readiness findings | No public effect until publication | Registrar sees failed-first readiness; Public sees nothing |
| Admission Cycle `Published` / derived open or closed | Publish, extend, close, or reopen | Registrar | Recorded publication/date-change authority | Every publication blocker passes, including valid public and correction boundaries; stale action rejected | Immutable publication/change evidence and current public-entry/correction projection | Later authorized date change supersedes current dates without erasing history | Clinic 1/Public derives entry availability; existing review continues when closed |
| Admission Cycle `Cancelled` | Cancel cycle | Registrar | Recorded cancellation authority and safe explanation | Authorized action; affected records identified | New starts and first submissions stop; existing correction, review, decision and clearance work resolves under its recorded authority | Cancellation is retained; any later replacement is a distinct authorized cycle/version; no automatic adverse decision or clearance reversal | Applicants see safe explanation/support and applicable existing actions; Registrar retains history |
| Application `Draft` | Start, save, inspect, or discard | Applicant or bounded Registrar-assisted entry | Own account or authorized assistance; assisted selection rechecked before navigation and saving | Cycle open for assisted preparation/start/save; picker includes only an available unsubmitted Draft or unused open intake. Prior submitted/terminal history permits a separate unused intake; submitted cases and corrections are excluded from assisted edits. Inspect/discard remains available after close/cancellation; one application per account/cycle | Partial application and temporary evidence, or removal on discard | First submission preserves a snapshot; ordinary recorded editing ends at explicit review start; discard exists only before submission | Applicant sees own progress; Registrar sees no review queue until submission |
| Application `Submitted` | First submission or corrected-item resubmission | Applicant | Own application | First submission requires the public application window; corrected resubmission requires an active scoped request; required fields/declarations valid; stale snapshot rejected | Stable reference and immutable submitted snapshot | Later resubmission adds a version; it never rewrites the prior snapshot | Registrar queue shows action needed; Applicant sees acknowledgment/history |
| Submitted pre-review edit / review start | Commit a successor version or explicitly start review | Applicant / Registrar | Own editable application / authorized review | Current source and state rechecked atomically; a concurrent edit or review start rejects stale work | Immutable successor or attributable review-start boundary | Prior versions retained; no new application state | Same current facts for Applicant and Registrar |
| Application `ActionNeeded` | Issue scoped correction | Registrar | Application-review authority | Named fields/evidence, consolidated instruction, owner, and due date on or before the current correction boundary | Correction request and bounded reopened items | Resubmission supersedes the active request while preserving it in history; overdue remains actionable | Applicant sees only actionable scope; Registrar sees waiting/overdue state |
| `Withdrawn` | Self-withdraw, record offline withdrawal, or reopen | Applicant or Registrar | Self-service before registration; recorded authority for offline withdrawal/reopen | Submitted/ActionNeeded/Admitted; Clinic 4 registration not started; cycle permits reopen | Withdrawal or reopened submitted application using the same reference | History is immutable; reopening supersedes current state without deletion | Applicant and Registrar see history; Clinic 4 ready projection disappears |
| `Admitted` / `NotAdmitted` | Record decision through **Review application** | Registrar | Recorded Registrar authority for an ordinary first decision; separate approval reference for a replacement decision | Current application and review; `Admitted` requires resolved identity warnings and acceptable required preliminary evidence; `NotAdmitted` requires a recorded review basis and safe explanation | Append-only decision and safe applicant projection | `NotAdmitted` is final; an `Admitted` decision may be replaced by a superseding decision; earlier decision remains | Applicant sees safe result; no Student identity or enrollment is created |
| Registrar enrollment clearance | **Check enrollment papers**: tick each paper received (**Passed**), leave the rest **To be followed**, then record `Cleared`; **Update papers** passes a followed paper later (#103) | Registrar | Enrollment-clearance authority | Current admitted application and submitted version; identity warnings resolved; paper deadline not expired | Per-paper results and one attributable current result with predecessor history | A changed result appends a successor; stale action changes nothing | Applicant sees safe clearance/instruction; Clinic 4 consumes only current readiness |
| `Expired` / `Closed` | Derived when a Cycle deadline passes (Section 7.4); re-admit an expired application | TALA; Registrar re-admits | Derived; **Re-admit with a new deadline** requires review authority | Expired: `Admitted` and a paper or payment deadline passed; Closed: admission period ended and the application is unfinished | Expired applications or Closed applications queue; Applicant Home notice; recorded deadline extension when re-admitted | Expired is recoverable by re-admission; Closed is final | Applicant sees the notice and support path; review actions lock when Closed |
| `ReadyForEnrollment` | Recalculate from authoritative admissions facts | TALA | Derived only; no user override | Current admitted decision, resolved identity warnings and current matching `Cleared` result | Read-only readiness projection | Changed decision/clearance or stale source removes readiness and flags affected consumers; no copied application | Clinic 4 sees the same ready application; no Student identity is created |

## 6. Identity and Duplicate Prevention

- One account may have only one application per Admission Cycle.
- Every first submission requires the Applicant's 12-digit LRN (owner decision, October 14, 2026), except that a **Transferee** who was never issued an LRN may record `NotIssued` on first submission (owner decision, November 22, 2026, #96). `NotAvailable` is still rejected, and a Freshman still needs the LRN. Applications already submitted with a recorded NotIssued or NotAvailable fact keep it, and their corrections are not blocked unless the Registrar requests the LRN.
- Applicant-entered LRN is unverified until Registrar confirms it against the credential.
- A verified LRN may not govern two different active person accounts. A collision blocks `Admitted` until Registrar resolves it.
- Without a verified LRN, exact normalized legal name plus birth date produces a private candidate warning.
- A candidate warning does not block submission, but it blocks `Admitted` until Registrar records `SamePerson`, `DifferentPerson`, or a corrected identifier with supporting evidence.
- TALA does not calculate a fuzzy match score, automatically merge people, disclose another person's record to an applicant, or create a Student-profile duplicate-resolution workflow in Clinic 2.
- LRN is masked outside authorized detail views and never used for authentication.

## 7. Admission Cycle and Readiness

Admission dates belong to `AdmissionCycle`, not to a generic calendar-event or Settings system. A shared calendar may project cycle dates read-only but cannot own or edit them.

An Admission Cycle contains:

- Stable code and applicant-facing label.
- Target academic term.
- Opening, public closing, and correction-boundary date/time.
- Optional admission deadlines: **Physical papers due**, **Enrollment payment due** and **Admission period ends** (Section 7.4).
- Accepting programs.
- Enabled paths: first-year and/or transferee.
- Published requirement-set version for every enabled path.
- Applicant instructions and official support contact.
- Privacy-notice reference.
- Publication, revision, cancellation, and responsible-authority evidence.

Stored lifecycle is `Draft`, `Published`, or `Cancelled`. `Scheduled`, `Open`, and `Closed` are derived from publication and date/time.

A cycle Draft is prepared through a guided multi-step setup flow with inline step validation (#105, November 26, 2026): the logged-in Registrar is recorded automatically as the accountable owner, institutional applicant guidance (`applicant_instructions`, `support_contact`, `privacy_notice_reference`) is auto-populated from official school configuration, target-term selection (`Target term`, decoupled from requiring the term or academic year to already be `Active` while the cycle is in `Draft` or `Published`, accepting any non-closed operational `Term`) auto-detects active programs with an assigned published curriculum for the target school year's batch, and setup blockers render in `<x-setup-findings>` on the cycle overview. **Save & continue** advances from cycle details/dates and program selection directly to requirement setup before publication. Confirmed discard is available only for a never-used Draft with no Application reference, requirement set or retained event. Other domain Drafts retain their own minimum persisted identity and final transition.

Dates and times are explicit future school schedules in Asia/Manila, persisted as UTC instants. Location does not determine a deadline. Date pickers preserve existing seconds and precise values. The recorded instant is the selected date/time; no device-location, whole-day or end-of-day inference changes it or its boundary comparison. Current/proposed values and the distinct public-closing, new-correction and active-correction consequences remain visible.

### 7.1 Publication hard blockers

A cycle cannot be published unless it has:

- A valid target term, non-conflicting opening and public closing date/time, and a correction boundary at or after public closing.
- At least one active accepting program.
- A published requirement set for every enabled path.
- Applicant instructions, official support contact, and privacy notice.
- Available private file storage.
- An authorized Registrar owner.

Queued-mail failure is a degraded readiness condition owned by System Administration. It does not reverse or corrupt an application, decision, clearance result, withdrawal, or readiness result.

### 7.2 Closing, extending, and cancelling

- Closing stops new applications and first submissions.
- Draft entry and first submission become unavailable until an authorized extension or reopening. The Applicant can still inspect or discard an unsubmitted draft.
- Registrar may issue new scoped corrections after public closing only through the inclusive correction boundary, and every new request must be due on or before that boundary.
- Existing active correction and corrected resubmission remain available after public closing and after their due time; overdue stays `ActionNeeded`. The correction boundary does not stop an active correction, ongoing review, decisions, or clearance work. Only the separate **Admission period ends** date (Section 7.4) ends that work by closing the unfinished application.
- After the correction boundary, issuing a new correction request requires an authorized extension of that boundary. Ordinary review, decisions, and clearance work continue.
- An authorized public-window or correction-boundary extension or reopening records reason, authority, previous and new dates, actor, and time.
- Cancellation stops new starts and first submissions and provides affected applicants a safe explanation and official support path. Unsubmitted Drafts remain inspectable/discardable. Existing active correction, review, decision and clearance work continues under its recorded authority and boundaries. Any adverse decision, withdrawal or clearance change requires its own attributable action; cancellation creates none automatically. A replacement is a distinct authorized cycle/version.

The readiness checklist is failed-first: successful checks use a concise summary, while blockers show the source record, owner, reason, and next action.

### 7.4 Admission deadlines, Expired and Closed

The revised QA admission workflow adds three optional Cycle dates (owner decision, November 22, 2026, #96). Registrar sets them in the Draft cycle form or, on a published cycle, with **Set admission deadlines**; each change is audited and every date must fall on or before **Admission period ends**. A Cycle without these dates behaves as before.

- **Physical papers due**: the date by which an admitted Applicant's papers must be cleared.
- **Enrollment payment due**: the date by which a cleared Applicant needs a verified payment.
- **Admission period ends**: the date after which unfinished applications close. It is distinct from public closing and the correction boundary.

Expired and Closed are derived each time the record is read; no state is stored and no scheduled job runs.

- **Expired** (recoverable) applies only to `Admitted` applications that are not officially enrolled: either clearance is not `Cleared` when the paper deadline passes, or a cleared Applicant's enrollment payment requirement is still not satisfied (`TermAccount::StateCleared`, `NoPaymentRequired`, full `ApprovedCoverage`, or posted verified `Payment`) when the payment deadline passes. The deadline is the Applicant's own extended date when one is recorded, otherwise the Cycle date. The application moves to **Expired applications**, the paper-deadline case hides **Check enrollment papers**, and Applicant Home shows **Application expired** with the reason and support contact. **Re-admit with a new deadline** records a per-Applicant paper or payment deadline that is in the future and on or before the period end, records the extension with its reason, and emails the Applicant the new date.
- **Closed** (final) applies once **Admission period ends** passes to a `Draft`, `Submitted`, `ActionNeeded` or `Admitted` application that is not officially enrolled. It moves to **Closed applications**, review, reopen, and re-admission actions lock, Withdraw is hidden, and Applicant Home shows **Application closed** with the period end date and same-account re-application guidance (*sign in with this account when the next admission period opens to start a new application*, or a direct **Start new application** action whenever a newer open cycle exists while preserving prior cycle applications read-only in **Receipts & activity**) (#94).
- Closed takes priority over Expired. Officially enrolled applications are never Expired or Closed. Applications still in review or correction never expire; only the period end closes them.
- `Closed` and `Expired` block starting or reopening a Clinic 4 registration case (`readyApplicants`, self-start, Registrar-assisted start, and late start); an already-started `InProgress` case remains accessible after `payment_due_at` expiry to view assessment or submit late payment proof.
- A payment-deadline expiry is shown in Admissions but does not stop Accounting from verifying a late payment; the application then stops being expired. Blocking late verification belongs to #93.

### 7.3 Readiness Matrix

| Check | Authoritative source | Owner | Valid condition | Effect if missing | Consuming action | Recovery |
|---|---|---|---|---|---|---|
| Target term and dates | Admission Cycle and approved academic-term source | Registrar | Target exists; opening precedes public closing; correction boundary is at or after public closing; dates do not conflict | Cycle publication blocked | Publish cycle; accept first submission; issue new correction request | Correct the draft dates/source and rerun readiness |
| Accepting programs | Active program | Registrar | At least one active program is selected | Publication blocked; applicant cannot choose a valid program | Publish cycle; start application | Activate or select an active program, then recheck |
| Path requirement versions | Published immutable requirement sets | Registrar | Every enabled first-year/transferee path has one applicable version | Publication blocked | Publish cycle; validate submission | Publish/correct replacement requirement version |
| Applicant guidance | Cycle instructions, support contact, privacy-notice reference | Registrar and institution | Each approved reference is present and reachable | Publication blocked | Public entry and Applicant submission | Supply approved text/reference and recheck |
| Private evidence storage | Operational storage readiness | System Administrator | Private upload, validation, retrieval, and authorized download are available | Publication blocked | Evidence upload/review | Restore service; do not weaken privacy or accept public storage |
| Registrar ownership | Authorized Registrar assignment | Institution/Clinic 1 access authority | An accountable authorized Registrar is assigned | Publication and decisions blocked | Publish, review, decide, record clearance | Record valid assignment/authority |
| Identity resolution | Application identity facts and match results | Registrar | Verified-LRN collision or exact-match warning is resolved | `Admitted` blocked | Review application | Record `SamePerson`, `DifferentPerson`, or corrected identifier with evidence |
| Preliminary requirements | Submitted snapshot, requirement version, and review results | Registrar | Required preliminary copies have acceptable current review results | `Admitted` blocked; correction remains available. Registrar may record `NotAdmitted` with its review basis and safe explanation | Admit | Issue a scoped correction and review the replacement evidence |
| Registrar enrollment clearance | Current clearance linked to the admitted application/decision and submitted version | Registrar | Every required paper is verified or permitted on hold and current result is `Cleared`; identity warnings resolved | `ReadyForEnrollment` false | Clinic 4 registration entry | Complete the paper check or notify the Applicant of deficiencies, then record a successor result |
| Mail delivery | Queue/mail operational evidence | System Administrator | Dispatch can be queued and delivery outcome recorded | Degraded only; authoritative transaction remains valid | Send/resend transactional message | Restore transport and use authorized idempotent resend |

## 8. Versioned Requirement Sets

Registrar owns bounded, versioned admission requirement sets. System Administrator does not edit admissions policy.

- A published set is immutable.
- A correction creates a replacement version with explicit effective timing.
- Each submitted version retains the requirement-set version under which it was submitted. Ordinary edits and corrections that retain Student type use the current submitted version's governing set; a newly published replacement does not silently change it.
- Before explicit authorized review starts, Applicant may change Student type to a supported path within the same bound Cycle and Term. The committed successor uses the applicable effective published set for the new type and validates all required facts, declarations and permitted current evidence together. Show newly required and retained copies before commitment; retain every earlier snapshot, requirement-set reference and file. A failed change leaves the prior committed version intact. Section 5.2 governs timing and editability.
- After review starts and before the first admission decision, Registrar may request a supported target Student type through the existing scoped correction flow. At issuance, the request binds the current submitted source and the applicable effective published target requirement-set version. TALA derives the necessary dependent facts and preliminary copies and previews one complete named scope for Registrar confirmation. Missing target eligibility or an applicable set blocks this request with a concrete Registrar setup/contact remedy; do not change the application's Cycle or Term. A later published replacement never silently changes the active request's governing target set.
- Applicant resubmission validates the full successor against that pinned target set, including retained facts, required declarations and authorized current evidence, and commits it atomically. Preserve the stable reference, all earlier snapshots/set references/files and unaffected current evidence where valid for the target requirements. Failure preserves the prior committed submission and active request. Review results and identity findings must support the corrected current source before admission/readiness; prior acceptance never silently carries over. The ordinary-edit lock and Section 5.2 correction-boundary/deadline continuity remain effective. This path does not reopen a recorded decision, bypass scope or create clearance automatically.
- A replacement does not silently rewrite earlier submissions or results.

Each requirement defines:

- Applicant-facing label (with an automatically generated unique internal code).
- Purpose (and an optional source reference when needed; owner decision, November 26, 2026, #105).
- Applicable path (Freshman, Transferee, or duplicated across both).
- Submission mode covering preliminary online upload, face-to-face (`InPerson`), both online upload and face-to-face, or school-to-school official submission.
- Due stage (`PreliminaryReview`, `EnrollmentReadiness`, or `PostEnrollmentFollowUp`).
- Requirement type (owner decision, November 27, 2026, #110): each list carries exactly one **main admission credential** for its Student type (Form 138 for Freshman, Transfer Credential for Transferee), pre-filled as the first row, due at Enrollment Readiness and never held. Every other paper is either **Required, can't be held** (stored as core other official credential) or **Can be held with approval** (non-core, with the approving authority). Publication refuses a second main credential or one that does not match the Student type.
- Plain applicant and Registrar instructions and any source-backed digital deadline.
- Display order maintained automatically by drag-and-drop ordering.

The bounded baseline names **PSA birth certificate** and **2x2 ID photo** as selected preliminary uploads, supported by the client workflow. Both selected copies are required for the supported first-year/transferee baseline. Their published path version records that requiredness and file treatment. The same version also lists the physical papers passed on-site (`InPerson`) or sent school-to-school (`SchoolToSchool`), with their classification and whether a hold is permitted, so the Applicant sees them as **To be passed on-site** and the Registrar can check each one (Section 9.2, owner decision, November 22, 2026, #96). One path/cycle instruction explains externally submitted school documents and the contact route. Physical custody, courier, appointments, authenticity judgment and post-enrollment follow-up remain in the school's external records.

Regulatory minimums used by this authority are:

- First-year: Form 138 or equivalent before official enrollment; after enrollment, the institution requests Form 137.
- Transferee: the prescribed Transfer Credential or Certificate of Transfer before official enrollment; later official records follow the institution-to-institution process.
- PSA birth certificate, good moral certification, photographs, and other supplemental items are institution-specific unless another applicable authority proves them mandatory.

The physical requirement checks remain necessary. TALA does not waive a core credential: Registrar records `Cleared` only after every required paper is verified. A non-core paper whose requirement permits an exception may be cleared **on hold** with a due date and the supporting authority reference (Section 9.2); the school still decides whether to allow it, and the paper stays tracked as owed.

## 9. Preliminary Evidence and Registrar Enrollment Clearance

### 9.1 Preliminary digital evidence

Preliminary digital upload requirements are identified uniformly across readiness, decision, queue, and record views by `requires_preliminary_evidence === true`. Allowed results are:

- `NotSubmitted`
- `UnderReview`
- `AcceptedAsPreliminaryEvidence`
- `ActionNeeded`

### 9.2 One Registrar enrollment clearance

Registrar records one append-only clearance result for the admitted application: `Cleared` or `ActionNeeded`. While no current result exists, show **Awaiting Registrar clearance**. The result carries the application/submitted-version and admission-decision references, Registrar actor/time, a predecessor reference when superseded, and a safe instruction when action is needed. A correction or reversal requires a reason. Routine clearance records the confirmed outcome; retain an external authority/reference when a consequential exception or correction needs it.

- The review flow keeps document previews, identity warnings, decision and clearance together. **Admit — papers confirmed** records matching admission and clearance atomically only after all guards and physical requirement checks pass; stale/duplicate/partial failures create neither a partial decision nor fabricated readiness. **Admit — papers pending** records admission and the safe pending instruction, followed by one **Check enrollment papers** action.
- **Check enrollment papers** (owner decision, November 22, 2026, #96; revised November 26, 2026, #103 Scope 7) shows the requirement set's physical papers grouped as **Physical papers passed on-site** and **Records sent school-to-school**, one checkbox per paper. A ticked paper is stored as an attributable Verified result and tagged **Passed**; an unticked paper keeps its result and is tagged **To be followed**.
  - **Record clearance** records `Cleared` even when papers are still to be followed. Nothing is marked Action needed and no deficiency notice is sent from this dialog; the earlier **Allow on hold** and **Notify Applicant of deficiencies** options are retired.
  - **Update papers** (after clearance) ticks a followed paper as **Passed** without recording a new clearance.
  - Process evaluation lists **To be followed: …**, and the Applicant's Requirements page shows **To be followed** for each paper not yet passed after clearance.
  - **Record clearance and start enrollment** records `Cleared` and starts the enrollment through PRD 04's Registrar-assisted start. If the enrollment window is closed, the clearance is kept and the Registrar is told why.
  - The action is hidden while the paper deadline is expired (Section 7.4).
- Clearance never authenticates documents on the school's behalf.
- `Cleared` requires the paper checks above and resolved identity warnings for an admitted application. Incomplete checks produce `ActionNeeded` with a safe instruction. Revalidate the current application, submitted version and decision atomically before recording either result; a repeated action returns the same effect.
- Clearance is tied to the current decision/submitted facts. Changed material identity, decision or clearance invalidates readiness until Registrar records the matching current result.
- Before registration, loss of clearance removes the ready projection. After registration starts, Clinic 4 receives an action-needed source change and rechecks its current case before finalization. After official enrollment, retain the enrollment and route the discrepancy to Registrar with the changed source/version, affected Student/Term and next action. Registrar resolves identity/admissions facts and invokes an existing authorized Clinic 4/5 correction or lifecycle action only when required. No automatic seat, grade, COR, financial or access reversal follows.
- Physical custody, appointments, paper storage, authenticity judgment and later school-to-school follow-up remain outside TALA. Holding a core paper is not supported, and no generic clearance/exception engine is introduced.

The label **Accepted** is never shown alone because an acceptable preliminary copy must not be mistaken for admission or clearance. **Cleared for enrollment** is permission to begin the enrollment journey, not proof of official enrollment.

Digital evidence follows the shared private-evidence primitive in PRD 00 Section 11.4: one PDF, JPEG, or PNG up to 10 MiB per requirement/evidence version, with server-detected MIME and matching file-format header. A multipage document is one PDF; the 2x2 photo requires an image. Each operation authorizes the application, requirement and evidence version and verifies the generated path belongs to that exact scope, including client-supplied existing-file references and temporary-file cleanup. Private storage alone grants no record access. Format checks and checksums prove neither document authenticity nor absence of malware; the school owns authenticity checks outside TALA.

Existing historical per-document results remain attributable, read-only legacy evidence. This contract does not require deleting them or fabricating aggregate clearance from them. The executor must reconcile their permitted display/migration within its bounded task; old file acceptance or a historical result cannot silently assert new clearance.

## 10. Applicant Data Contract

### 10.1 Application scope

Admission Cycle/target Term, accepting Program and first-year/transferee path are required source facts. Applicant chooses Program and Student type; TALA resolves a uniquely eligible published Cycle from authorized entry context and preserves that binding on existing applications. If multiple eligible Cycles remain ambiguous, Registrar resolves configuration/context; do not guess the latest global Cycle or expose an internal Cycle picker. Do not ask for modality, preferred time or classes at admission.

Reader-facing Applicant and Registrar surfaces label the path **Student type**, with the values **Freshman** (the first-year path) and **Transferee**, matching the Registrar's terminology (owner decision D1, October 10, 2026, #48 F68). The stored path values, submitted snapshots and the regulatory first-year/transferee wording in this PRD remain unchanged.

Explain these choices beside the shared Applicant/Registrar form: **Freshman** means applying to college for the first time; **Transferee** means previously attending another college and applying to transfer here. These two admission paths determine Program acceptance, Cycle resolution, the governing Requirement Set and the external school-credential instructions. They do not imply different PSA/photo uploads: Section 8 requires the same selected preliminary copies for both. The additional cases excluded in Section 3 do not become selectable admission types. This clarification preserves the October 10 terminology decision while addressing the owner's October 14 form review under #64.

### 10.2 Personal and contact information

Required: first/last name, birth date, citizenship, verified read-only Email address, Mobile number, City/municipality and Province. Middle name and Suffix are optional. Name values remain the person's official-record facts although labels omit internal "legal" wording.

Optional: Sex, Civil status, Barangay, House/unit and street, and Postal code. Sex/civil status retain the latest client's requested intake facts for Registrar comparison with supplied identity/credential records; they create no eligibility rule or speculative export. Explain that purpose beside the group and obtain separate specific consent for these optional sensitive facts when supplied. Declining leaves both fields empty and preserves the ordinary application path. Label the control **I agree to the use of my optional sex and civil-status details for identity-record comparison**; default it unchecked. Place this choice before the optional editable fields and obtain consent before either value is transmitted or saved, including Livewire updates and Draft saves. Retain notice version, purpose and consent time with any saved optional values and in the submitted snapshot. An unchecked group transmits neither value; clearing the choice before submission clears both values from the current Draft through the existing save action, while earlier submitted snapshots remain historical. Empty optional values remain unknown; no defaults are invented.

One Parent/guardian contact (name, relationship and telephone) is required below 18. For an adult, one parent/guardian/emergency contact is optional. Supplying any component requires the complete contact. The baseline needs no parents' civil status, occupation, income, duplicate addresses, two-parent assumption, parent account or family subsystem.

### 10.3 Educational Background

Previous school attended and Admission qualification are required. Graduation year is required for First-year Applicants and optional for Transferees; a transferee may apply without having graduated from the previous college. When supplied, the year retains the same four-digit, non-future validation. This owner-approved clarification (October 14, 2026, #64) changes requiredness only; it does not redefine the field as last year attended or change supported qualifications. **Admission qualification** describes the existing credential basis supporting the selected admission path, rather than the person's highest educational attainment. First-year Applicants choose among the supported published qualification values. For Transferees, show **Transfer credentials (from another college)** as a fixed explanation, rather than a dropdown with one option; retain the canonical credential-basis value and server validation. Applicant and Registrar assistance reuse the same labels and form behavior (owner form review, October 14, 2026, #64). This wording change adds no qualification, admission type or automatic eligibility decision. School location/address and a transferee's prior-college identifier are optional when known. A trusted local school list may assist; Other remains usable without a live directory integration. Text validation cannot certify that a school is genuine.

LRN is required: the Applicant enters the accurate 12-digit LRN, including leading zeroes, and the stored availability is Provided. An Applicant without an LRN cannot submit and is directed to Registrar support (owner decision, October 14, 2026, superseding the earlier no-universal-prerequisite rule). Exception: a **Transferee** sees an **I was never issued an LRN** checkbox that records `NotIssued` and hides the LRN field; switching back to Freshman clears it, and server validation accepts `NotIssued` only on a Transferee first submission (owner decision, November 22, 2026, #96). The exact-name and birth-date identity check still runs. Historical NotIssued/NotAvailable facts remain unchanged and keep Registrar's identity-resolution path; no fictional value is introduced. Registrar resolves identifier checks before recording **Admitted**. Source-country facts are retained only when known and necessary; the ordinary Philippine-credential form collects its necessary local address facts once. Foreign-issued credentials retain the existing Registrar contact route, without an assumed Philippines value.

### 10.4 Notice, evidence, review and submission

Show plain data-use guidance and obtain the current privacy-notice acknowledgement before first private evidence upload. Retain its version and acknowledgement fact. PRD 01 owns the single notice and lawful-processing distinction; notice acknowledgement, optional sensitive-field consent and final accuracy declaration are separate facts. Validate specific consent before accepting either optional value at every save, update or submit seam. If a crafted or stale request supplies values without consent, reject that group with a clear error and a clear-values recovery; all other independent steps remain usable. Upload only the selected preliminary copies in the published path's requirement set, with distinct PSA birth certificate and 2x2 ID photo labels. The published version preserves the baseline requiredness; physical school documents are explained by the path/cycle instruction and handled outside TALA.

Keep the final review and affirmative accuracy declaration before Submit application. Save and continue must actually persist a draft, and so must the save choice offered before leaving with unsaved changes; Continue alone must not imply persistence. A changed notice requires acknowledgement before a later upload/submission. Historical missing declaration facts remain visibly unavailable, never fabricated.

### 10.5 Exact validation and exceptions

| Field/group | Contract |
|---|---|
| Application choice | Current published Cycle, accepting Program/path and one application per credential account/Cycle |
| Names | Required first/last, optional middle/suffix using the shared name primitives; editable in Draft or a validated pre-review Submitted successor, then only through named correction under Section 5.2 |
| Birth date | Required valid typeable non-future date; age derived at submission. No invented numeric minimum age; qualifying prior education governs the supported path |
| Citizenship | Required controlled country value; display label 1–100 characters |
| Email and mobile | Verified email read-only; required mobile uses shared telephone validation |
| Address | Required city/municipality and province each 1–120 characters; optional barangay 1–120, house/unit/street 1–160 and postal code exactly four digits stored as text. No fictitious number or unknown-address default |
| Sex and civil status | Optional selection when supplied: Sex is Male or Female; Civil status is Single, Married, Widowed, Separated or Annulled (owner decision, October 14, 2026). Values recorded earlier as free text remain selectable and unchanged, with the separate specific consent in Section 10; unchecked by default, no assumed values or eligibility effects, and declining preserves application eligibility |
| Contact | Name uses shared name rules; relationship 1–60 characters and valid telephone. Complete group required for minors; adult group optional but complete when supplied |
| Previous school | Required name 1–160 characters; optional location/address 1–160. Other allows truthful entry; Registrar checks supporting facts. No live lookup dependency |
| Admission qualification/year | Published supported credential basis; graduation year required for First-year Applicants and optional for Transferees. Any supplied year must be exactly four digits and no later than the current Asia/Manila year. Malformed/future input receives a field-specific correction message |
| LRN | Required for every first submission: exactly 12 digits as text with availability Provided, except that a Transferee first submission may record `NotIssued` (#96); `NotAvailable` is rejected; historical NotIssued/NotAvailable facts are retained. Verified collisions and unresolved identity warnings block **Admitted**, without disclosing another person's record |
| Prior-college identifier | Transferee-only when available; trimmed 1–64 characters preserving the issuing school's reference format. Render safely and retain punctuation and leading zeroes. A First Year Draft clears this hidden value, including after a path change; submitted snapshots and named correction scope remain protected |
| Evidence | Applicable immutable requirement version; one validated private PDF/JPEG/PNG up to 10 MiB per version. A photo uses an image; a multipage document uses one PDF. Only designated preliminary copies are uploaded |
| Declarations | Notice acknowledgement before evidence upload; affirmative accuracy declaration at final submission; snapshots retain the applicable facts/version |

Visible labels show optional/required treatment before entry. Validation identifies the owning field/step, preserves safe input and creates no partial submitted snapshot. Registrar clearance never substitutes for identity/correction guards. Birthplace, religion, ethnicity, disability, household income, parental occupation, duplicate family addresses and speculative reporting demographics remain excluded. Official enrollment reuses necessary verified facts.

### 10.6 Evidence and scope rationale

The supplied client workflow Section 2.1 names PSA birth certificates and 2x2 photographs for the college paths. The COR sample proves output continuity, not a blank intake form. The 2019 handbook identifies TESDA training; its age/refund examples do not establish college policy. [UP's admission notice](https://upcat2026form2a.up.edu.ph/privacy) supports a scoped tertiary comparison for minors and LRN when available; its extensive socioeconomic data serves UP-specific selection purposes. [NPC guidance](https://privacy.gov.ph/data-privacy-act/) supports field purpose and proportional collection. These sources inform delegated TALA decisions rather than prescribing Servitech policy.

Sex/Civil status are optional intake facts; one conditional contact supports assistance. LRN is required for first submission, except a Transferee never issued one (`NotIssued`); historical NotIssued/NotAvailable facts are preserved. Supported qualifying education determines the admission path. School assistance includes Other for truthful entry. Keep independent form sections usable, privacy acknowledgement before upload and final review before submission. Decision history and feedback mapping belong to the [#48 register](https://github.com/yosoykyle/SIA-TALA/issues/48#issuecomment-5918342932).

Show actual published deadlines and source-backed in-person instructions, without an invented review SLA. PRDs 04/06 own registration, assessment/payment order and externally executed refunds; admission introduces no payment engine, extra charge or refund entitlement.

## 11. Conceptual Domain Contracts

No public HTTP API is introduced. These are logical responsibilities, not approved physical table names:

| Name | Purpose | Authority owner | Classification | Required consumers | Distinction or consolidation decision |
|---|---|---|---|---|---|
| AdmissionCycle | Own dates (including the optional paper, payment and period-end deadlines), paths, publication, requirements, and current availability | Registrar | Persisted authoritative record with immutable publication/date-change events | Public Gateway, Applicant, Registrar, PRD 04 | Remains the one entry and deadline authority for its cycle |
| AdmissionRequirementSet and AdmissionRequirement | Version the exact requirements for a cycle/path | Registrar | Immutable version plus owned entries | Application, credential review, readiness | Entries belong to the version and need not be separate top-level resources |
| AdmissionApplication | Own one account-and-cycle application, identity/contact/prior-school facts, declarations, and snapshots | Applicant submits; Registrar reviews | Persisted authoritative record plus immutable submitted versions | Applicant, Registrar, PRD 04 readiness | `ApplicantProfile` is a documentation grouping inside Account continuity and Application facts, not a required master record |
| PreliminaryEvidenceVersion | Preserve each private submission/replacement | Applicant submits; Registrar reviews | Immutable version or event | Requirement review and access audit | Remains distinct from the Registrar enrollment clearance |
| ApplicationCorrectionRequest | Reopen named fields/evidence with one instruction and deadline | Registrar | Immutable version or event | Applicant and Registrar | Exactly one active request; later resubmission closes it without deletion |
| AdmissionDecision | Record admitted/not-admitted result and any authorized successor | Registrar | Immutable version or event | Applicant and `ReadyApplicantProjection` | Never edited in place |
| RegistrarEnrollmentClearance | Record one permission-to-proceed outcome after the per-paper checks | Registrar | Attributable result with successor history, plus one attributable result per physical paper (Verified, Action needed, Not received or On hold) | Applicant, Registrar, Clinic 4 readiness | Per-paper results support the checklist and the Applicant's owed-paper display; no custody record or generic clearance engine |
| AdmissionDeadlineStatus | Derive Expired and Closed from Cycle deadlines and per-Applicant extensions | PRD 02 | Derived calculation; extensions are attributable application events | Registrar queues, Applicant Home | No stored Expired/Closed state and no scheduled job |
| IdentityMatchReview | Resolve a possible identity conflict without disclosure | Registrar | Persisted authoritative record with restricted visibility | Account/Application uniqueness checks | Separate because it protects identity integrity and privacy |
| ReadyApplicantProjection | Publish the single Clinic 2→4 readiness handoff | PRD 02 | Derived projection/calculation | PRD 04 | One source-linked derived readiness fact for the current application/version |

`ReadyApplicantProjection` carries the same application/submitted-version reference, identity, admitted program/path, current decision, confirmed identifiers, current clearance reference/result and readiness/as-of time. It creates no copied admissions/person record and no detailed paper-document dossier.

Registrar owns the paper-document check and follow-up. Clinic 4 consumes the current clearance/readiness source without copying the paper checklist, reclassifying requirements or recording separate document results. A source change revalidates only the affected registration/finalization action.

## 12. Applicant UI Authority

### 12.1 Home

Application references remain complete, selectable and copyable through a shared labelled control with success/failure feedback. Native tables may use their native copy affordance. Resubmission, withdrawal, reopening and replacement decisions preserve the first issued reference; readable grouping creates no second identifier.

Application status, relevant dates, correction instructions and the next permitted action belong to the authenticated Applicant's own Home/Application context. The Public Gateway has no application-status request or emailed tracking-link journey. Sign in resolves ownership and role authorization before any application facts appear; inaccessible or retired routes reveal no protected record.

Information order:

1. A greeting, "Hi, [first name]!" with "Here's what's happening with your application." ("Hi there!" without a first name).
2. Only when the application has a final outcome, one leading notice: **Application closed** (the period end date and same-account next-cycle re-application guidance, or a **Start new application** action when a newer open cycle is available), **Application expired** (the reason, the missed deadline and the support contact) or **Application rejected** (the Registrar's safe reason) (owner decision, November 22, 2026, #96, Section 7.4; updated #94).
3. The five-stage journey, headed **Your application journey** with "Step X of 5" directly under it, one short instruction and, when the applicant can act, one primary action beside it; otherwise the waiting reason or condition.
4. **Requirements checklist** and **Application deadline** cards side by side (the deadline is the active correction due date, then the papers or payment due date for an admitted or cleared Applicant, otherwise the Cycle's public closing; a closed or expired application shows that outcome first; while a submitted application is still editable, it says updates remain possible until review starts).
5. Compact **Application status** card: the status badge beside a one-sentence explanation naming the office that acts next, then one divided facts row (application number, program, student type), and an outlined **Withdraw application** when withdrawal is allowed (hidden once Closed).
6. **Need help**, when the Cycle publishes a support contact.

Important dates and effective school announcements are Home cards, not a dialog: the **Important dates** card leads with the nearest deadline and lists the other real dates (Cycle opening or public closing, an active correction due date, physical papers, enrollment payment and admission period end), and an **Announcements** card appears only when an effective announcement exists. Nothing opens automatically on sign-in (#94, owner decision December 1, 2026, superseding the #80 dialog).

Home is a status-first task page. The five-stage journey (Application, Requirements, Registrar review, Admission decision, Enrollment clearance) explains progress from existing facts without introducing stored workflow states, and marks each stage Completed, In progress or Pending, or **Closed** at the stage where a closed, expired or rejected application stopped. Preliminary review, admission decision and Registrar clearance remain distinct stages; an accepted copy never reads as admission or clearance. The Requirements checklist lists the current Requirement Set's preliminary items, with Uploaded/Not uploaded while the application is a Draft and Accepted/Submitted/Not submitted after submission (Needs action when the preliminary review asks for a new copy), links to Requirements and says when no uploads are required. The **In person** papers from the same Requirement Set follow the online copies, each marked **To be passed on-site** (#96). Need help shows the published support contact as a link and is hidden when none is published; its **Contact support** opens an in-panel Support dialog with the school's public contact channels instead of leaving for the public site. Home offers no destructive action; Discard draft is on the Application page. **Open enrollment** is the task card's primary action once the applicant is ready or a registration case exists, and edit actions are hidden once the application is closed or expired; **Withdraw application** (with confirmation) stays a quiet footer action when permitted, and **Resend failed update** stays inline on the failed-notification alert. The Applicant sidebar names every place: **Application status** (this page) and **My application**, whose sub-options are **Application form**, **Documents** and **Receipts & activity**; nothing application-related lives in the account menu. (Owner decisions D5–D9, October 11; F76–F80, October 14; F97, October 17; #94, December 1, 2026.)

Conditional coverage includes no application, open/closed intake, saved Draft inspection and discard, save/validation failure, scoped and overdue corrections, consent-gated optional details, LRN availability, transferee education, minor-contact requirements, evidence availability/replacement, admission outcomes, pending or ActionNeeded clearance, withdrawal, history and version-bound acknowledgment. Each applicable state requires evidence; the presence of a hidden control does not establish its usability or correct authorization. Registration/payment surfaces already reachable after readiness retain PRDs 04/06 ownership. Admissions creates no fee, payment obligation or official Student; the UI explains the next office and handoff.

### 12.2 Application

Use one native five-step Filament Wizard:

1. Application choice.
2. Identity and contact.
3. Prior education.
4. Preliminary evidence.
5. Review and submit.

The Wizard provides visible **Save and continue** progression as the Applicant's single save action (leaving with unsaved changes still offers to save first; Registrar-assisted preparation keeps its own **Save and exit**), step-level validation, accessible error summaries with field-level links and a single-column mobile layout. Recheck the applicable public window for Draft saving and first submission; do not apply that boundary as a new deadline for an already submitted version. Before explicit authorized review starts, Applicant edits append validated successor submitted versions. After review starts, only active correction scope reopens; final decisions lock ordinary edits. Prior submitted snapshots remain read-only.

Use plain applicant-facing labels, including First name, Last name, Suffix, Email address and Educational Background, while retaining the underlying identity and validation semantics. Group related fields responsively and retain labels/requiredness when a placeholder disappears. Do not lock unrelated sections merely to reduce scrolling. A save/continue label must describe an actual save; failed saves retain input and show the owning field or source error.

### 12.3 Requirements

Show two groups:

1. Preliminary digital review.
2. Registrar enrollment clearance and source-backed external instructions.

Digital rows show the selected requirement, purpose, current review result/version, last update, instruction, actual deadline and permitted action. One separate clearance summary shows its safe result, instruction and recorder/time. A read-only on-site section lists the physical papers to pass on-site or have sent school-to-school, each with its current check result; a held paper reads **On hold — still owed · bring it by …** (#96). The Applicant cannot change these results.

### 12.4 History and submission receipt

- The Applicant reaches history through **My application → Receipts & activity** in the sidebar, which shows the application details, per-submission receipts (`Latest submission`, `Original submission`, `Earlier submission`, formatted date/time) and printable acknowledgments, a plain-language activity timeline and all their applications when more than one exists (#61 F97, relocated by #94; zero applicant-facing version numbers).
- Earlier submitted versions, withdrawals and decisions remain read-only history. Recorded pre-review edits create immutable successor snapshots underneath rather than rewriting prior sources.
- Successful submission shows a single-flow full-width receipt (`Application received` / `Earlier submission` with `Latest` / `Earlier` badge), received date/time, the stable reference in an emphasized panel, a 4-column facts list, integrated `Copies received`, and plain-language guidance without exposing `"Version N"` jargon (`#94`, `#96`). It is a receipt, not admission, enrollment, COR or a Student record.
- A failed or stale submission retains safe input, records no false receipt and offers contextual recovery. A receipt returns to the exact Application and its permitted next action.
- Historically issued printable Application Acknowledgments remain authenticated, version-labelled and source-bound to their immutable Application and Requirement Set. Their A4 portrait content retains institution identity, Applicant name/reference, Cycle/Program/path, received time, submitted summary, versioned requirements/copy instructions, physical-submission guidance, source/output reference and generation time. Preserve grayscale readability, repeated multipage identity/headings and safe failure with no partial artifact; new submission requires no separate printed acknowledgment.

## 13. Registrar Admissions UI Authority

### 13.1 Admissions workbench

Use one native Filament table filtered by six operational queues. The Admissions sidebar entry shows the count of applications waiting on the Registrar (Needs review plus Registrar clearance). While the Registrar is inside Admissions, each queue is a sidebar sub-item with its count, opened by click or route rather than hover. The queues still filter the list by URL, the list heading names the current queue and its count, and no tab bar is shown. Sidebar and page share one source of queue counts (owner decision F101, October 18, 2026, #61):

- Needs review.
- Waiting for applicant.
- Registrar clearance.
- Ready for enrollment: cleared applications still moving through enrollment. Once the application's Registration Case is officially enrolled, the case leaves this queue and every Admissions count, including active cases and the Student type split; it is not moved to Closed applications (#99 Scope 8, November 24, 2026).
- Expired applications: admitted applications that missed the paper or payment deadline (Section 7.4), with its own sidebar count and overview card (#96).
- Closed applications, retaining the existing terminal-history membership and records, plus unfinished applications closed by the admission period end.

Closed and expired applications are left out of the other queues. A new submission shows **Start review** (with confirmation) in the queue instead of **Open**; reviewed cases keep **Open**, and a stale version is refused (#96).

Columns:

- Applicant and application reference.
- Program and cycle.
- Plain-language state.
- Responsible party and next action.
- Preliminary-evidence readiness.
- Registrar-clearance result.
- Nearest deadline.
- Last activity.

Search supports application reference, legal name, verified email, and exact authorized LRN search without displaying LRN in the list.

Native filters are cycle, program, path, application state, submitted date/time range, last-activity date/time range, and deadline or overdue state. Filament's filter panel and active indicators replace custom column-header dropdowns. Small queue counts satisfy the admissions-analytics need; no chart dashboard, applicant score, forecast, or ranking is created.

### 13.2 Applicant Record

Keep current state and decision-critical facts visible. The record is a 50/50 split (#96, QA sketch p. 31): work tabs on the left and an always-visible **Applicant details** panel on the right.

- **Applicant details** starts with an emphasized identity summary (application reference, verified account email, birth date), followed by Personal Information, application scope and the private identity or LRN match warning.
- **Current work** tab: state, owner, next action and one primary action; one review context with current preliminary previews, identity warnings and task-specific reasons; the current decision and clearance.
- **Process evaluation** tab: one ordered four-step checklist of the admission steps: Application screening → Enrollment clearance → Payment verification → Officially enrolled (the separate **Ready for enrollment** step was retired by #103 on Nov 27, 2026). Each step shows Done, In progress, Up next, Expired, Rejected or Closed with who and when. The current step carries **Remarks for the Applicant**, its action button and **Notify Applicant**, which emails the remark and records it in Record events and under the step. Once cleared, Step 2 (**Enrollment clearance**) keeps **Start enrollment** (when the enrollment period is open; **Open enrollment** once an enrollment case exists) beside **Update papers** (while any paper is To be followed), so enrollment can start while papers are still owed, and Step 3 (**Payment verification**) stays **Up next** until the enrollment is confirmed / for payment before entering **In progress**.
- **Record history** tab: only the activity evidence (submission facts and the Record events timeline). The Requirement Set version and internal application ID are not shown; earlier submissions, decisions and clearance results stay retained.

The primary action follows the state: **Start review**, **Review application**, **Check enrollment papers**, then **Re-admit with a new deadline** while expired, **Start enrollment** once ready for enrollment (Registrar-assisted start, no Applicant sign-in), and **Open enrollment** once an enrollment case exists. **Review application** lists every submitted copy with its result and asks for **Remarks** only for Under review (optional) or Action needed (required); an Accepted copy saves none. The admission decision sits below the copies and may be left empty to save copy results only; Admitted needs every copy Accepted and no open identity warning (#99 Scope 10). On the current **Application screening** step the remark box gives way to two choices: **Admit** (previews of the submitted copies, a tick for each copy that passed with **Select all**; every copy must pass) and **For correction** (Request corrections). The record header shows its remaining actions, such as **Record withdrawal** and **Open acknowledgment**, as side-by-side buttons instead of a dropdown. Review actions lock when the application is Closed.

Only one state-appropriate primary action appears. Secondary actions remain discoverable through task-appropriate controls. There are no bulk Admit, bulk enrollment-clearance, or bulk withdrawal actions.

### 13.3 Cycle and requirement setup

Contextual Registrar pages provide:

- Admission Cycle list and derived readiness.
- Guided multi-step Draft cycle setup wizard with typeable Asia/Manila date/time inputs, auto-assigned Registrar owner and institutional guidance defaults, auto-detected eligible programs (active + open curriculum batch), and upfront step validation (#105).
- The wizard (#110) labels the term picker **Target term** (displaying `AY YYYY-YYYY · Semester`), requires the three post-admission deadlines, shows its steps as stage cards, saves with **Save & continue** beside **Cancel**, and embeds requirement setup in the **Programs & student types** step; a Draft cycle reserves its internal code only once published.
- Requirement setup (`RequirementSetsRelationManager`) with auto-managed version/replacement linking, auto-generated requirement codes, drag-and-drop display order, optional source reference, explicit Online/F2F/Both submission modes, and Freshman/Transferee duplication (#105).
- Publish, extend, close, cancel, and publish-replacement actions for the Admission Cycle with reason, authority, and audit evidence.
- **Set admission deadlines** on a published cycle for the physical papers, enrollment payment and final admission cutoff (`Admission period ends`) dates (Section 7.4), audited and required to fit the period. The Draft cycle form groups these under **Post-admission deadlines (Optional)** separately from the Application window.

These pages are reached from Admissions. They are not a generic Settings area.

### 13.4 Responsive and accessible interaction

On mobile, tables collapse secondary columns into labelled row detail, the Wizard remains single-column, filters use the native panel, and secondary actions remain discoverable. Empty, loading, error, inaccessible, and stale-action states must name what happened and the safe next action. Keyboard order, visible focus, labels, status text, and error association must remain usable without color or pointer input alone.

## 14. Cross-Role Visibility and Communication

### 14.1 Role projections

- Applicant sees only their own application, safe feedback, readiness, and next actions.
- Registrar owns detailed review, decisions, cycle setup, and clearance results.
- Academic Head receives aggregate admissions counts only when authorized and has no personal-application access by default.
- Accounting, Faculty, and System Administrator receive no admissions-decision authority.
- After official enrollment, Applicant disappears from the normal workspace chooser. The completed application remains Registrar evidence and may appear as a safe Student-profile summary.

### 14.2 Email matrix

| Trigger | Recipient | Safe contents | Source / idempotency key | Failure behavior | Excluded notifications |
|---|---|---|---|---|---|
| First submission or accepted resubmission | Applicant | Application reference, received time, next-step link | Submitted snapshot/version | Submission remains authoritative; authorized resend available | No draft-save or routine upload mail |
| Consolidated Action Needed request | Applicant | Affected item labels, safe instruction, required correction due date/time, secure link | Correction-request reference | Request remains active and can become overdue in workspace; delivery outcome recorded | No message for each field/status update |
| `Admitted` | Applicant | Safe result and official-credential instructions, listing each physical paper to pass and the paper deadline when set | Admission-decision reference | Decision remains effective; authorized resend available | No private reviewer notes or evidence |
| `NotAdmitted` | Applicant | Safe result, official support path, secure history link | Admission-decision reference | Decision remains effective; authorized resend available | No sensitive rationale beyond approved applicant explanation |
| `ReadyForEnrollment` first becomes true | Applicant | Readiness result, secure **Start enrollment** link, no promise of official enrollment | Application plus readiness derivation generation | Projection remains authoritative; Clinic 4 visibility is unaffected | No separate copied-handover message |
| Withdrawal recorded | Applicant | Confirmation, application reference, safe consequence/support | Withdrawal record | Withdrawal remains effective; authorized resend available | No recurring reminder |
| Registrar sends a Process evaluation remark (**Notify Applicant**) | Applicant | Step name, the Registrar's remark, secure link | Process-remark event | Remark stays recorded under the step; delivery outcome recorded | No automatic per-step mail |
| Clearance deficiencies notified | Applicant | Papers still needed, the Registrar's remarks, secure link | Clearance result reference | Clearance stays `ActionNeeded`; delivery outcome recorded | No mail for each ticked paper |
| Deadline extended (**Re-admit with a new deadline**) | Applicant | Which deadline changed and the new date, secure link | Deadline-extension event | New deadline remains effective; delivery outcome recorded | No mail when a deadline simply passes |

No email is sent for draft saves, routine file receipt or verification, page activity, every status-field update, or recurring reminders.

Mail failure never rolls back submission, decision, clearance, withdrawal, or readiness. TALA records delivery outcome, keeps the workspace authoritative, and provides an authorized resend path. Email contains the safe result and a link to TALA; private evidence and sensitive review detail remain in the authorized workspace.
## 15. Lifecycle, Mutation, and Technical Boundaries

Draft applications and unreferenced Draft Admission Cycles may be discarded only under the rules in Sections 5 and 7. Submitted applications, evidence versions, decisions, clearance results, withdrawals, and readiness history are never deleted; correction, reopening, cancellation, extension, or supersession preserves the same reference chain.

This PRD defines product records and behavior, not physical tables, routes, classes, migrations, or task order. A later journey-complete slice must reconcile current Applicant pages, private storage, queues, policies, email, matching, schema, and tests against this authority without restoring a generic admissions policy engine, copied handoff, or early Student creation.
## 16. Acceptance Contract

The later implementation must prove:

- Cycle publication failure and successful opening.
- Closing-time race during first submission.
- Draft discard, read-only closure behavior, authorized reopening or extension (`closes_at <= period_ends_at`, `correction_closes_at > max(now, prior)`), and smart `Asia/Manila` lifecycle date validation (rejecting past dates on new/draft cycles while preserving already-started opening timestamps on edit, and blocking past deadline shifts that would immediately expire or close unfinished admitted applications) (#94).
- Minimum adult and under-18 applications.
- First-year SHS, ALS A&E or PEPT, and transferee credentials.
- One application per account and Admission Cycle.
- Verified-LRN collision, corrected LRN, and no-LRN exact-name and birth-date warning.
- Private upload, invalid type or size, replacement, and unauthorized download.
- Scoped field and evidence correction.
- `Admitted` and `NotAdmitted` decisions, `NotAdmitted` staying final, and an audited superseding decision over `Admitted`.
- Preliminary acceptance never appearing as admission, clearance or official enrollment.
- Per-paper checks: missing, cleared, cleared with a held paper, action-needed with deficiencies notified, superseded and stale Registrar-clearance results; physical custody staying outside TALA.
- Source-backed in-person/school-to-school instructions without a document-fulfillment workflow.
- No core-credential hold or fabricated clearance; a hold is offered only for permitted non-core papers.
- Admission deadlines: Expired by paper or payment deadline, re-admission with a new deadline, Closed at the period end, Closed taking priority, and no expiry for officially enrolled applications.
- Process evaluation steps with remarks and **Notify Applicant**; Registrar-started enrollment from the admission record.
- Transferee first submission with `NotIssued` LRN; Freshman still requires the LRN.
- Derived `ReadyForEnrollment` and automatic Clinic 4 visibility without Student creation.
- Applicant withdrawal, Registrar-recorded withdrawal, and authorized reopening.
- Mail success, failure, idempotency, and resend.
- On-screen submission receipt with stable reference/time/next step; existing printable acknowledgment history retains immutable Application/Requirement Set binding, authorized access and print safeguards.
- Cross-role authorization and inaccessible-record behavior.
- Native date/time filters, active indicators, empty, loading, and error states.
- Keyboard, screen-reader, desktop, mobile, and print journeys.
- Deterministic contextual Cycle resolution, ambiguous-configuration recovery, recorded pre-review edits and explicit review start, combined decision/clearance success and partial-failure prevention.
- Server-side prevention of stale or out-of-order actions.

Realistic demonstration data must cover at least one adult first-year application, one under-18 first-year application, one ALS A&E or PEPT credential basis, one transferee, one scoped correction, one identity warning, one admitted applicant awaiting Registrar clearance, one ready applicant, one not-admitted application, and one withdrawal. Demonstration data is not policy authority.

### 16.1 Synthetic Demonstration Data

Applicant data is a bounded journey set linked to the coordinated BM, IT, and THM Programs; it is not an annual-volume forecast. Ready applicants hand off to the same six-cohort/47-Student institutional scenario without fabricating a Student before Clinic 4 finalization.

All identities use `example.test`; dates, references, credentials, and authorities are synthetic and stable.

| Reference | Applicant/case | Starting condition | Demonstrated path |
|---|---|---|---|
| `APP-2026-0001` | Alma Adult, `alma.adult@example.test` | Adult first-year SHS applicant in an open cycle | Five-step draft, first submission, acknowledgment, admission, Registrar clearance, `ReadyForEnrollment` |
| `APP-2026-0002` | Ulysses Minor, `ulysses.minor@example.test` | Under-18 first-year applicant | Minimum guardian contact, scoped evidence correction, resubmission |
| `APP-2026-0003` | Alyssa Equivalency, `alyssa.als@example.test` | ALS A&E credential basis | Versioned preliminary requirements and one Registrar clearance |
| `APP-2026-0004` | Tomas Transfer, `tomas.transfer@example.test` | Transferee with school-to-school record follow-up | Preliminary copy, physical requirement checks pending, then per-paper checks and Registrar clearance |
| `APP-2026-0005` | Inez Identity, `inez.identity@example.test` | Exact-name/birth-date candidate warning | Private `DifferentPerson` resolution before admission |
| `APP-2026-0006` | Adrian Awaiting, `adrian.awaiting@example.test` | Admitted with physical requirement checks incomplete | `AwaitingRegistrarClearance`; not visible as ready in Clinic 4 |
| `APP-2026-0007` | Nadia Not Admitted, `nadia.result@example.test` | Complete review | `NotAdmitted` with review basis and safe explanation; final, so Review application is no longer offered and Home shows **Application rejected** (#96) |
| `APP-2026-0008` | Wendy Withdrawn, `wendy.withdrawn@example.test` | Submitted application | Self-withdrawal and authorized reopen using the same reference |
| `CYCLE-2026-A` | First-year/transferee cycle | Initially missing transferee requirement version, then publishable | Failed-first readiness, publication, close, authorized extension, cancellation evidence |

### 16.2 Browser Acceptance Walkthrough

| Persona / preconditions | Entry | Action | Visible evidence | Cross-role result | Output | Failure branch | Pass condition |
|---|---|---|---|---|---|---|---|
| Public/Applicant; `CYCLE-2026-A` closed then open | Public gateway | Inspect closed entry, then sign in and start after publication | Open/close dates, supported paths, guidance, privacy and support | Clinic 1 derives entry availability | One application for the cycle | Close-time race blocks first submission without losing safe draft facts | Closed entry never blocks existing Applicant sign-in |
| `APP-2026-0001` | Applicant Home | Complete the five Wizard steps, save draft, submit | Step status, field errors, evidence versions, declarations, stable reference | Registrar queue receives `Submitted` | On-screen receipt bound to the current submitted Application and Requirement Set versions | Invalid upload or stale submission preserves safe recovery; output failure creates no artifact | No Student, enrollment, or Study Plan record is created, and the receipt claims neither admission nor enrollment |
| Registrar and `APP-2026-0002` | Admissions queue/Applicant Record | Review and issue one scoped correction; Applicant resubmits | Action-needed scope, owner, deadline, version/history | Queue moves from waiting back to needs review | Consolidated correction email | Delivery failure leaves workspace authoritative | Only named fields/evidence reopen |
| Registrar and `APP-2026-0002`; public window closed | Applicant Record / Applicant Home | Issue a correction before the correction boundary; let its due time pass; Applicant resubmits | Separate public close, correction boundary, overdue state, and preserved active scope | Public first submission remains closed while the existing correction journey continues | Consolidated correction evidence | A new request after the correction boundary is blocked until an authorized boundary extension | Public closing or an overdue due time never auto-rejects, withdraws, or disables the active correction |
| Registrar and `APP-2026-0005` | Applicant Record | Resolve identity warning and record decision | Masked identity evidence, resolution, authorized decision | Applicant sees safe decision only | Append-only decision evidence | Unresolved warning blocks `Admitted` | No merge or other-person disclosure occurs |
| Registrar and `APP-2026-0007` | Applicant Record | Record `NotAdmitted` through Review application | Decision, reason, safe explanation; Process evaluation shows Rejected | Applicant Home shows **Application rejected** with the safe reason; no Student identity exists | Decision message keyed to the decision | Stale action is rejected | Review application is no longer offered; the decision remains immutable |
| Registrar and an admitted applicant; Cycle deadlines set | Admission Cycle / Applicant Record / Applicant Home | Set admission deadlines, let the paper deadline pass, re-admit with a new deadline, then let the period end pass | Expired applications queue, expiry reason, extension event, Closed applications queue | Applicant Home shows **Application expired**, then **Application closed** | Deadline-extended email | A re-admit date after the period end or in the past is rejected | Expired is recoverable; Closed locks review and re-admission |
| Registrar and a walk-in admitted applicant | Applicant Record | **Check enrollment papers**, then **Record clearance and start enrollment** | Per-paper badges, held paper with due date, clearance result | Enrollment case opens without the Applicant signing in | Clearance and Registrar-assisted start evidence | Closed enrollment window keeps the clearance and explains why | Payment is handled inside the enrollment case |
| Applicant/Registrar and `APP-2026-0004` | Requirements | Review selected preliminary copies; record one clearance after external checks | Separate digital-review and Registrar-clearance facts | Readiness uses current decision/clearance | Clearance successor history | Stale/service/mail failure cannot fabricate clearance | Uploaded-copy acceptance alone never makes the applicant ready |
| `APP-2026-0001` and Registrar | Applicant Home / Clinic 4 queue | Record matching current Registrar clearance | `ReadyForEnrollment`, secure next action, no enrollment promise | Same application appears automatically in Clinic 4 | Action-required readiness email and retained source history | Superseded/invalid clearance removes readiness and flags the affected registration case | No handover button or copied admissions record exists |
| `CYCLE-2026-A` owner | Admission Cycle setup | Fail readiness, correct sources, publish, extend, close/cancel | Failed-first source/owner/recovery details and immutable authority history | Public entry changes; existing review continues | Cycle publication evidence | Storage unavailable blocks publication | Only complete, authorized cycles publish |

### 16.3 Authority-hardening control matrix

| Action or record | Authorization and validation | Confirmation/audit | Limits, deadlines, deletion, and correction |
|---|---|---|---|
| Admission Cycle Draft/publish/extend/close/cancel | Registrar; unique scoped code, valid Term/programs/paths/requirement versions, opening before public closing, correction boundary at or after public closing, support/privacy/storage readiness; optional papers, payment and period-end deadlines must fall on or before the period end | **Publish**, **Extend**, **Close**, **Set admission deadlines** or **Cancel admission cycle** shows both boundaries, affected paths/applicants, public-entry/correction result, reversibility, and reason/authority | Draft hard-delete only before publication and before any Application reference. Published cycles are never deleted; changes append authority. Public closing stops new/first submissions; the correction boundary governs new correction requests, not active correction, review, decision, or clearance work |
| Start/save/discard Application | Applicant or authorized assisted entry; exactly one Application per credential account and Cycle; identity/contact/education/program/path fields use baseline primitives and cross-field date/program checks | Draft save needs no confirmation; **Discard draft** states that the unsubmitted record and temporary evidence are removed | Only unsubmitted Draft may be discarded. Submitted Application, snapshots, and reviewed evidence are never deleted |
| Submit/withdraw/reopen | Applicant submits/withdraws own record; Registrar records offline withdrawal/reopening under authority | **Submit application** shows declarations, immutable snapshot, requirements, and Registrar review; **Withdraw/Reopen application** shows readiness effect and preserved history | Stale/invalid submit posts nothing and preserves safe input. Withdrawal before Clinic 4 registration; reopening uses same reference. No arbitrary submission/reopen count while the governing state/window permits |
| Correction request/resubmission | Registrar names exact fields/evidence, responsible party, consolidated instruction, and due date on or before the current correction boundary; Applicant edits only that scope | **Request correction** shows reopened items, due date, Applicant message/email, and no decision effect | Exactly one active correction request. New issuance after the boundary requires authorized extension. Missing its deadline marks overdue/action-needed, never rejected/withdrawn; an active request remains resubmittable and each version is preserved |
| Evidence version | Applicant/Registrar within the relevant requirement and state | File uses the common private-evidence primitive; multipage evidence is one PDF; requirement/source/version must match | Replacement creates a new version. Unsubmitted temporary evidence may be removed with Draft discard; submitted/reviewed evidence never deletes |
| Identity warning resolution | Registrar with bounded identity-review authority | LRN Provided requires exactly 12 digits as text; NotIssued (allowed on a Transferee first submission) and historical NotAvailable remain explicit. A verified duplicate against another credential blocks `Admitted`; exact normalized name+birth date is a private warning only | **Resolve identity warning** never exposes the other record to Applicant. No merge is automatic; stale evidence changes nothing |
| Admissions decision/supersession | Registrar; current submitted review and valid program/path; `Admitted` requires resolved identity warnings and acceptable preliminary evidence; `NotAdmitted` records its review basis and safe explanation | **Review application** shows Applicant result, **Physical requirement checks** (papers pending or confirmed), readiness effects and email. An ordinary first decision records the Registrar's authority without requiring a separate reference. Replacing an `Admitted` decision requires a separate approval reference | One current decision; `NotAdmitted` is final; correcting `Admitted` appends an authorized successor. Earlier decisions and messages remain immutable |
| Registrar enrollment clearance | Registrar; admitted application/current decision and submitted version; paper deadline not expired; `Cleared` requires every required paper verified or a permitted non-core paper on hold, plus identity resolution; `ActionNeeded` names the deficient papers | **Check enrollment papers** shows each paper's result, **Record clearance**, **Notify Applicant of deficiencies** (remarks required) and **Record clearance and start enrollment**; a hold needs a due date and authority reference; a changed result requires reason | Atomic stale/version guards; append-only successor; invalidation refreshes the same `ReadyApplicantProjection` and flags an active registration case |
| Re-admit with a new deadline | Registrar with review authority; application `Admitted`, Expired and not Closed; new date in the future and on or before the period end | **Re-admit with a new deadline** names the missed deadline, new date, reason and Applicant email | Per-Applicant override; the extension event is append-only |

The Application data contract requires requiredness, format, range, uniqueness, immutability, and cross-record validation for legal identity, birth date, contact, prior school, program/path, LRN when present, declarations, and evidence. Duplicate, stale, concurrent, inaccessible, and partial failures create no admissions mutation. `ReadyForEnrollment` remains derived and idempotent; it cannot create a Student, placement, assessment, or copied handoff record.
## 17. Technical, Operational, and External Assumptions

- Applicant demand is represented by bounded acceptance cases because supplied evidence establishes no annual forecast.
- Institution-specific requirements, Cycle dates, decision authority, physical paper checking and exceptional cases are Registrar-owned operational inputs; TALA records the per-paper results, held papers and clearance; no additional hidden workflow is inferred.
- The owning slice reconciles existing implementation and evidence with the intake and clearance contracts before acceptance. Automatic retention disposal remains outside the MVP under the product-wide boundary.
- TALA is designed for a normally recognized and authorized Philippine college.
- Registrar is the accountable admissions-decision owner.
- First-year and transferee paths are sufficient for the capstone baseline.
- The supplied TESDA handbook is contextual evidence only and does not establish Servitech college-admissions policy; exact admission requirements and dates remain Registrar-recorded operational inputs.
- The written browser walkthrough is complete authority. Live browser execution and screenshots remain later implementation-acceptance evidence and were not performed during documentation closure.
