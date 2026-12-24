# PRD 05 — Teaching, Final Grades, Academic Records, Lifecycle, and Completion

## Authority

This PRD owns official roster results, release and correction, academic averages, curriculum evaluation, external competency evidence, enrollment effect, lifecycle, completion, conferral, academic records and TOR.

## 1. Purpose and successful outcome

Clinic 5 defines one complete academic-record journey:

`Official roster → final-grade submission → Registrar release → academic record/term and cumulative averages → curriculum evaluation and enrollment effect → attributable lifecycle/completion outcomes`

Released academic history separately supports the unofficial Student record and Registrar-controlled TOR request/issuance. Completion/conferral is not a prerequisite for requesting or issuing a truthful transcript.

The successful outcome is one coherent, append-only academic history whose released results, curriculum evaluation, lifecycle effects, completion evidence, and official outputs remain consistent across Faculty, Registrar, Academic Head, and Student projections.

Registrar history is contextual: Class grades finds actual subject classes across terms and owns each class's submission, return and release history; Student records owns the student-level academic history. Lifecycle and TOR retain history with their owning records. A duplicate generic History queue is unnecessary. Preserve old class-history links and supported browsing context when consolidating navigation. Reuse PRD 04's established distinction between program, optional term-specific student section and actual subject-class membership, including irregular and shared-class enrollment. This does not change historical records, retention under PRD 06, timetable generation or the current-membership roster export.

TALA records final course results. It does not recreate Faculty gradebooks, period-grade formulas, attendance tracking, appeals, clearance-office workflows, document-request fulfillment, diploma production, or ceremony management.

## 2. Evidence and institutional boundary

This contract is grounded in:

- The sanitized [Servitech final-grade workbook evidence](../business-evidence/Servitech-final-grade-workbook-evidence.md), which preserves the attributable source hash and evidences the final-grade vocabulary without publishing personal academic records. Its `4.00` conversion entry does not independently establish an institutional passing classification. This PRD adopts `4.00` as passing as part of the fixed TALA grading contract in Section 4; that project decision remains distinct from what the extract proves.
- [Batas Pambansa Blg. 232](https://lawphil.net/statutes/bataspam/bp1982/bp_232_1982.html), which protects access to school records and requires official records such as grades and transcripts within thirty days of request.
- [CHED eCAV requirements](https://ecav.ched.gov.ph/requirements), which require an official TOR used for CAV to be certified true and signed by the current HEI Registrar but do not supply a universal visual template.
- [CHED's statement on institutional grading systems](https://legacy.ched.gov.ph/424-scholars-may-lose-scholarship-due-to-pass-all-policy-of-17-heis/), which uses GPA/GWA in a specific scholarship context while affirming that HEIs determine their grading systems; it does not establish Servitech's one-term display label.
- The [UP academic-policy reference](https://osu.up.edu.ph/wp-content/uploads/2022/04/1309.FINALE.pdf) as a mature Philippine example of excluding PE and NSTP from GWA; Servitech's exclusion remains institution-specific and client-confirmed.
- [PeopleSoft grade-roster self-service](https://docs.oracle.com/en/applications/peoplesoft/campus-solutions/9.2.038/campus-self-service/entering-grades-through-self-service.html) as a mature-system benchmark for roster submission and controlled release, not Philippine policy.
- The scoped [PUP 2026–2027 overlap schedule](https://www.pup.edu.ph/announcements/?go=Cjoh4ZVj%2FLE%3D&v=Schedule-of-AY-2026-2027-First-Semester-Online-Enrollment-and-Encoding-of-Grades-20260727134235133), which demonstrates prior-term grade encoding during next-term enrollment/adjustment but supplies no Servitech deadline or grade rule.
- The [PUP request to reopen a grading sheet](https://www.pup.edu.ph/downloads/forms/PUPSISRFROG.pdf), which demonstrates a scoped authority-and-reason pattern for late academic-record work. Its `P` usage and PUP-specific consequences are not adopted by TALA.
- [PUP Graduate School grading guidance](https://www.pup.edu.ph/gs/Grading), which requires completion of an `INC` within one year and then uses a retake-or-no-credit consequence. It is qualified comparison evidence for TALA's bounded default, not Servitech policy or authority for PUP-specific enrollment restrictions.
- [PeopleSoft enrollment requirement groups](https://docs.oracle.com/en/applications/peoplesoft/campus-solutions/9.2.038/student-records/defining-enrollment-requirement-groups.html), which shows that institutions may include or exclude in-progress coursework from requisite evaluation. TALA chooses the conservative completed-and-released rule rather than importing a configurable policy engine.
- [TESDA assessment and certification](https://tesda.gov.ph/About/TESDA/25) and its [official assessment FAQ](https://tesda.gov.ph/About/Tesda/127), which establish TESDA/accredited-assessor ownership of competency judgments and NC/COC certification; they do not authorize TALA to operate those processes.

| Institutional responsibility | Owner | TALA responsibility |
| --- | --- | --- |
| Calculate period grades, raw scores, and final result | Designated Faculty through the approved external process | Record one controlled final result per official learner registration |
| Release official grades | Registrar | Validate and release the complete submitted roster or return specified rows |
| Decide late submission, correction, progress consequence, lifecycle change, credit/equivalency, honor, or conferral | Authorized institution outside TALA | Record the approved result, authority, evidence, effective date, and system effect |
| Maintain the academic record and derive academic averages/evaluation | Registrar-owned TALA records | Deterministic projections from released and approved facts |
| Assess or certify an external TESDA-linked competency | TESDA/accredited assessor | Registrar records only a verified append-only result against an active authority-backed curriculum requirement |
| Request, physically sign, seal, deliver, or submit a TOR for CAV | External Registrar/Accounting process | Record request and any applicable OUTPUT-scoped restriction source, generate the TALA Standard TOR, and record immutable issuance/void/replacement history |
| Produce diplomas, manage ceremonies, or calculate honors | External institutional process | No workflow; optionally record an approved honor with the conferral |

This is a **Decision then record** product. TALA does not turn institutional academic judgment into a generic approval engine.

### 2.1 Benchmark result

- **Domain checked:** final-result recording, complete-roster submission and release, academic-record projections, lifecycle/completion, and controlled transcript issuance.
- **Sources consulted:** the Servitech final-grade workbook, Batas Pambansa Blg. 232, CHED eCAV requirements, the cited scoped PUP/UP comparisons, PeopleSoft grade-roster self-service, the legacy TALA PRDs, and bounded code/schema implementation evidence.
- **Confirmed:** a lean TALA journey can accept one final result per official registration, release a complete roster under Registrar control, preserve immutable academic events, derive term weighted average, cumulative GWA, and curriculum evaluation, and generate a controlled transcript snapshot without recreating a Faculty gradebook or document-request office.
- **Rejected or bounded:** another institution's rule is not Servitech evidence. TALA adopts only the explicitly bounded one-year nonautomatic INC completion default: after an unextended deadline the original `INC` remains no-credit and the course must be retaken. No external automatic grade conversion, academic sanction, or load rule is copied. Period-grade formulas, attendance, generic progress engines, editable transcript templates, clearance routing, delivery, and diploma production remain outside TALA.
- **Alignment:** the PRD adopts controlled roster and read-mostly academic-record patterns, a deterministic nonautomatic INC completion lifecycle, and one fixed versioned Servitech-branded TOR. No benchmark, code constant, or demo fixture silently creates another policy.

## 3. Final-grade and roster authority

### 3.1 Controlled final results

Faculty calculates grades outside TALA using the institution's workbook or approved process. The designated submitting Faculty enters exactly one final result:

- `1.00`, `1.25`, `1.50`, `1.75`, `2.00`, `2.25`, `2.50`, `2.75`, `3.00`, `4.00`, `5.00`; or
- `INC`.

`1.00–4.00` is passing and satisfies the course. `5.00` is failed and does not satisfy the course. `INC` is temporary and unresolved.

Preliminary, Midterm, Final-period percentages, quizzes, requirements, examinations, attendance, raw scores, and formulas remain outside TALA. `P` is not an official mark. A blank row is unfinished workflow state and cannot be released. Course Drop, full withdrawal, and approved credit results come from their owning Registrar actions and cannot be entered by Faculty as grades.

The final-grade vocabulary is a fixed TALA product contract informed by the supplied Servitech workbook; it is not a configurable grading-scale or policy engine. `INC` is a valid temporary result. Its completion deadline and nonautomatic overdue behavior are fixed by Section 4.2.

### 3.2 Official roster

One `GradeRoster` exists per official `ClassOffering`, including internships or externally arranged courses with no recurring timetable meeting.

- Only officially enrolled learners appear.
- One designated Faculty owns submission; other assigned Faculty may view.
- Replacing the submitter requires an authorized teaching-assignment change. Optional grade-encoding delegation for a temporary faculty substitution (`ManageFacultySubstitution` `delegate_grades` mode) transfers sole `RoleDesignated` ownership through `ManageTeachingAssignment::designate()` rather than sharing submission rights: all Clinic 5 single-submitter guards (`SaveGradeRosterDraft`, `GradeRosterSourceGuard`, `SubmitIncCompletion`, `GradeRosterSpreadsheetService`, `FacultyGradeRoster`, `FacultyOverview`, and `GradeChangeRequestService`) remain strictly single-owner, any un-released `Submitted` roster returns to `Draft` for review and resubmission with an upfront warning, temporary `CO_FACULTY` access is revoked cleanly when a substitution ends or is replaced, and ending a delegated substitution offers an explicit Registrar handback control back to the original Faculty without silently invalidating submitted work.
- No collaborative gradebook is created.
- Roster state is `Draft`, `Submitted`, `Returned`, or `Released`.
- A roster is released completely or not at all.
- Registrar may return specified rows with one consolidated explanation, but cannot casually edit Faculty-entered results.
- Clinic 4 additions, removals, adjustments, or Course Drops synchronize the roster before release (`SynchronizeOfficialGradeRoster`, incrementing `lock_version` when membership or signature changes and persisting non-null signatures while preserving post-release lifecycle drops). Late enrollment finalization and adjustment additions/replacements into sections whose `GradeRoster` is already `StateReleased` are blocked (`SynchronizeOfficialGradeRoster::assertSectionsAcceptAdditions`). A submitted roster affected by a material enrollment change becomes action-needed and must be resubmitted. On unreleased rosters in non-closed terms, Registrar also has an explicit **Refresh class list** action on `ViewGradeRoster` (alongside **Reload preview** in `ExportClassRosterAction`).
- Roster `lock_version` increments atomically on `SubmitGradeRoster`, `ReturnGradeRoster`, and `MarkLateGradeRosters` (which locks and revalidates eligibility inside a per-roster transaction before dispatching post-commit notifications).
- The same current official membership supports one contextual operational Class Roster print and one fixed CSV for assigned Faculty and authorized Registrar use; neither artifact is a gradebook, official-output issuance, or independent roster record.
- The Class Roster print uses A4 portrait framing with institution name and address, Academic Year + exact Term header, course title, exact class, assigned Faculty, current learner count, and one Asia/Manila as-of time. Its legal-identity rows (`th[scope="row"]`) show each learner's program to support mixed-program classes and conclude with a Faculty / Registrar verification signature block; repeated enrollment-state and context bands are unnecessary. Use the same current membership and legal-name order as the CSV, preserve authenticated access and operational status, and return Faculty to the selected accessible class.
- Academic Oversight may compare the selected Term's recorded roster states and show how many rosters are released against that exact roster population. Submission and unreleased states remain distinct from released results; unknown states remain explicit. This aggregate grants no access to draft grade values and makes no claim about an overall grade average, academic readiness or institutional approval.
- Every released result is an immutable `OfficialGradeEvent`.

### 3.3 Submission and release window

The Term Calendar Package supplies a definite Grade Entry window and due date. Faculty may save Draft entries during the window and submit only when every required row has a valid final result.

After the deadline, submission requires a Registrar-recorded `LateGradeAuthorization` for the exact class, responsible Faculty, final-result period, reason, and opening/closing times. The authenticated approving Registrar supplies attribution; a typed external reference does not establish authorization. The form asks only for the window and reason and derives class/Term/Faculty. The data model has no external authority-reference column; recorded Registrar attribution owns the grant. Only a current active grant approved by Registrar staff permits entry within its window. Late submission is separate from correction of an already released result. A Registrar late-entry approval also covers a Draft class whose window closed. A returned class keeps only its returned rows editable even after the late sweep marks it overdue. On locked non-closed-term rosters (`Submitted`, closed-window `Draft` / `Returned`, or `LateNotSubmitted`), the designated Faculty may submit one lightweight in-app `GradeChangeRequest` (`reopen`) with a reason; Registrar is notified, sees the pending request on **Class grades** / `ViewGradeRoster`, and resolves it via existing `ReturnGradeRoster` or `AuthorizeLateGradeEncoding` (or declines with a reply), notifying Faculty automatically.

When a Student withdraws, goes on leave, transfers out, or a course is released, the affected class lists re-sync; a submitted class whose students change returns to Draft, as it does for drops.

Registrar release rechecks roster membership, submitter authority, completeness, current enrollment effects, and stale versions. It publishes the official results atomically, recalculates academic/curriculum/prerequisite projections, opens one idempotent impact review only for active Clinic 4 Registration Cases whose prerequisite or corequisite eligibility is invalidated or left unsatisfied/unresolved (passing releases `1.00–4.00` or `TC` that do not invalidate any prerequisite do not force a blocking Registrar manual impact review), and queues the grade-release notice only after commit. This applies to the first official release as well as a later INC resolution or correction; no released result silently changes enrollment.

## 4. Academic averages, INC, and corrections

### 4.1 Term weighted average and cumulative GWA

TALA calculates:

`Weighted average = Σ(released included numeric grade × official course units) ÷ Σ(included official course units)`

Rules:

- `TermWeightedAverageProjection` covers exactly one term and displays in Student **Grades** as **Term GPA** (per-term unit-weighted average).
- Per-academic-year unit-weighted average displays as **Academic Year GWA**.
- `CumulativeGwaProjection` covers every included attempt through the selected grade-complete term and displays as **Cumulative GWA**.
- All three projections (**Term GPA**, **Academic Year GWA**, and **Cumulative GWA**) use the Philippine college unit-weighted formula ($\frac{\sum (\text{Grade} \times \text{Units})}{\sum \text{Units}}$) from all included attempt grade points and units; TALA never computes an arithmetic mean of displayed term GPAs.
- Every released **passing** numeric attempt (`1.00–4.00`) on included subjects counts toward Term GPA, Academic Year GWA, and Cumulative GWA. **Issue #125 Client-Confirmed Rule:** Failed numeric grades (`5.00`) continue to reflect in Student **Grades**, COG subject rows, TOR, Curriculum Evaluation (`Unsatisfied` / retake required), prerequisite locks, and Irregular/deficiency tracking, but are **excluded from GPA/GWA computation** (with an explicit exclusion note; a grade-complete term with only `5.00` or excluded subjects resolves to `NotApplicable`).
- There is no independent maximum retake counter; continuation depends on the confirmed academic-enrollment effect.
- `ORDINARY` and `TESDA_COMPETENCY` subjects are included in GWA. `PE`, `NSTP` (including CWTS, LTS, and ROTC equivalents), and `NON_CREDIT` / Bridging courses are excluded under the client-confirmed Servitech GWA inclusion/exclusion rule.
- Excluded courses remain curriculum and TOR requirements.
- `5.00` (failed), `INC`, Course Drop/full-withdrawal results, and nonnumeric approved credit are excluded from GPA/GWA.
- Registrar-recorded pre-TALA `PriorAcademicCredit` records for onboarded ongoing students follow the same rule: passing numeric SIA grades (`1.00–4.00`) on `ORDINARY` and `TESDA_COMPETENCY` subjects count in Term weighted average and Cumulative GWA, while failed (`5.00`), external transfer credits (`is_external_transfer = true`), nonnumeric marks (`CREDIT`, `TC`, `INC`, `DRP`), and `PE`/`NSTP`/`NON_CREDIT` subjects remain excluded from GWA while retaining their curriculum, prerequisite, progression, deficiency, and transcript effects.
- TALA calculates at full precision and rounds once for display to two decimals using decimal half-up; no intermediate value is rounded.
- A correction replaces the superseded value in effective calculations while preserving event history.
- Academic averages appear in Student Academics and Registrar academic-record views, not in the standard TOR.

`CourseAcademicClassification` classifies each effective course revision into one of the five Philippine CHED/TESDA-aligned categories: `ORDINARY` and `TESDA_COMPETENCY` (included in GWA), or `PE`, `NSTP` (CWTS/LTS/ROTC), and `NON_CREDIT` / Bridging (excluded from GWA). The formula, confirmed inclusions/exclusions, and display labels are fixed product rules. Registrar maintains effective course classifications; the projections use **Term weighted average** and **Cumulative GWA** directly. Existing terminology records remain historical evidence.

One shared `AcademicAverageReadiness` projection has exactly four states:

| State | Condition | Required presentation |
|---|---|---|
| `GradesNotComplete` | At least one official course registration in the selected term lacks a released terminal result or owning Registrar outcome | Show **Grades not complete**; publish neither a partial term value nor a new cumulative value |
| `IncompleteResultPending` | Every expected outcome is released, but an included `INC` remains `CompletionOpen` and its requirement has no separate released satisfying attempt or approved credit | Show **Current academic average pending — incomplete grade unresolved**; withhold the current term and cumulative final value |
| `Available` | Every official registration has a released resolved outcome and the term has at least one included numeric unit | Publish the term weighted average and cumulative GWA |
| `NotApplicable` | The term is grade-complete but has no included numeric units | Show **Not applicable — no included academic units**; never display zero |

Course Drop, full-withdrawal, approved-credit, and GWA-excluded (`PE`, `NSTP`, `NON_CREDIT` / Bridging) outcomes may satisfy grade completeness only when their owning authoritative outcome is released. They still contribute no grade points or units. While the selected term is `GradesNotComplete` or `IncompleteResultPending`, the last complete cumulative value remains visible as **Through [term]**; when none exists, cumulative GWA is unavailable. TALA never calculates from the released subset of a partially released term.

Resolution recalculates the original term and every later cumulative projection. An unextended `CompletionOverdue` attempt, or an `INC` whose requirement is satisfied by a separate released retake or approved credit, is settled as a nonnumeric no-credit attempt for average readiness. It contributes neither grade points nor units and remains `INC` in history and TOR. Show that exclusion beside the calculation. Deadline extension re-evaluates readiness from the current facts; every view includes its as-of time. This is TALA's projection rule: it prevents a historical no-credit attempt from indefinitely withholding averages while preserving the original mark.

### 4.2 Incomplete result

`INC` requires a short Faculty completion note. It does not satisfy a prerequisite and is excluded from both academic-average calculations while unresolved.

**Issue #94 Policy Amendment (21-day configurable grace period & automatic lapse to `5.00`):** Every released `INC` receives a configurable completion grace period (`SystemSetting` key `inc_completion_grace_days`, defaulting to **21 calendar days / 3 weeks** from the original Term's official end date, inclusive through 23:59:59 Asia/Manila).

The completion lifecycle is:

| State | Deterministic condition | Permitted action |
|---|---|---|
| `CompletionOpen` | The released `INC` remains unresolved and the current grace deadline has not elapsed | Faculty records the authorized completion result; Registrar may append an authorized deadline amendment. During active grace, the `INC` surfaces as a non-blocking **INC Grace Warning** (not automatic Irregular standing), while prerequisite blocking remains strictly enforced |
| `Lapsed` (`INC_LAPSED` → `5.00`) | The current deadline has elapsed with no successor completion result | Scheduled hourly command (`grades:lapse-overdue-inc`) and registration-start guard automatically append an immutable `GradeOutcomeEvent` (`INC_LAPSED`, grade `5.00`, Failed), recalculating GWA, curriculum evaluation, and transitioning standing to `Irregular` / `AdvisingRequired` (retake required) |
| `Resolved` | Registrar has released the authorized completion or replacement result | Read current result and history; if no other irregular triggers remain, `ReconcileStudentAcademicStanding` automatically restores `Regular` standing and supersedes stale `AdvisingRequired` decisions. Later changes use grade correction |

- The original INC event stores its completion note, original Term end, calculated deadline, release actor, release time, and source version.
- Registrar may amend the deadline before lapse by appending a deadline amendment (new deadline + 10–1,000-character reason; actor, time, and prior deadline are derived automatically). The latest valid amendment controls the deadline.
- On completion release (`ReleaseIncCompletion`) or approved grade correction (`RecordApprovedGradeCorrection`), `ReconcileStudentAcademicStanding` automatically reconciles standing back to `Regular` whenever no remaining failed/lapsed/unremediated triggers exist. Registrar also retains an explicit `Restore Regular standing` action on `ViewStudentProfile` for manually reviewed cases; Academic Head remains strictly read-only.
- Ordinary INC completion release requires Registrar verification of the submitted Faculty proposal and the current unresolved INC (no manual external approval reference). Registrar may return a submitted completion with a reason; Faculty may submit a replacement while `CompletionOpen`.
- An open INC with no separate satisfying attempt or approved credit keeps its term `IncompleteResultPending`. Once lapsed to `5.00` (`INC_LAPSED`), the failing grade enters mandatory-retake and deficiency evaluation (while remaining excluded from GPA/GWA under §4.1) unless superseded by a later passing retake or approved grade correction.
- Student Academics and Overview show the course, completion note, current deadline, grace warning or lapsed status, responsible Registrar office, and next safe action. Faculty sees the completion action while open; Registrar sees the complete history, amendment, and review controls; Academic Head remains read-only.

### 4.3 Grade correction

A correction to a released result is a record-specific Registrar action that requires the corrected final result and a reason. Designated Faculty on an open (non-closed) term may submit one lightweight in-app `GradeChangeRequest` (`correction`, naming the proposed result and reason) per released student row to notify the Registrar; Faculty can never mutate released grades directly. Pending requests surface in Registrar **INC & Corrections** (`Faculty correction requests` scope) and `ViewGradeRoster` released results, where Registrar either records the append-only correction via `RecordApprovedGradeCorrection` (closing the request and notifying Faculty) or declines with a reply (notifying Faculty). TALA records the authenticated Registrar, time, previous result, successor result and current-source evidence automatically. The interface does not ask for a generic approving-authority name or evidence-reference text when SIA has not established a corresponding source-document workflow. Role permission controls who may record a correction; a typed authority is not proof of approval. The correction service accepts only the changed result, reason and authenticated actor plus its hidden source/retry guards; it accepts no generic manual authority/evidence metadata. Existing grade-event history remains intact, and the shared authority/evidence columns serve distinct lifecycle producers. Selecting the same normalized official result records no successor, notification, enrollment review or output supersession. This changes the system's clerical requirements, not the institution's responsibility to authorize valid grade changes.

- TALA has no hard technical correction cutoff.
- A correction outside the normal institutional period is visibly late but remains recordable when authorized.
- The correction appends a superseding result; it never mutates the original event.
- Term weighted average, cumulative GWA, curriculum evaluation, `AcademicEnrollmentEffect`, and completion readiness recalculate.
- Earlier consequential decisions remain historical. If the recommendation changes, a new decision is required.
- Any affected active Clinic 4 Registration Case enters the same deterministic Registrar review used for an initial release or INC resolution. TALA never silently adds, removes, replaces, or assumes that an officially registered course should remain.
- An already issued transcript snapshot remains immutable and is marked superseded; future issuance uses a new snapshot.

## 5. Official-result and curriculum-evaluation contract

### 5.1 Cross-clinic result projection

Clinic 5 exposes `OfficialCourseResultProjection` as:

- `Satisfied`
- `Unsatisfied`
- `Incomplete`
- `WithdrawnOrDropped`
- `ApprovedCredit`
- `Pending`, only as an unreleased internal projection

Clinic 4 consumes the released facts and the confirmed `AcademicEnrollmentEffect`:

- `Allowed` — ordinary registration may continue.
- `AdvisingRequired` — Registrar must prepare an Individually Advised proposal.
- `Blocked` — placement and finalization cannot proceed.
- `PendingDecision` — Clinic 4 waits for Clinic 5's authoritative outcome.

Draft and submitted-but-unreleased grades never affect registration. An unreleased, failed, incomplete, withdrawn, or dropped prerequisite leaves its dependent course ineligible while unrelated eligible courses remain available. TALA creates no provisional prerequisite permission or substitute grade.

Every transition from `Pending` to a released or otherwise authoritative projection—including initial release, INC resolution, correction, or exact approved-credit mapping—recalculates the curriculum/requisite facts. When a released outcome fails, remains incomplete/unresolved, or invalidates a prerequisite or corequisite on an active Registration Case (with no other effective passing attempt or approved credit still satisfying the canonical course or OR-group alternative), Clinic 4 opens one idempotent Registrar impact review by exact version; passing releases (`1.00–4.00` or `TC`) that do not invalidate any prerequisite do not force a blocking manual review. `Satisfied`, or `ApprovedCredit` that exactly satisfies the named prerequisite, makes the dependent course eligible but never adds it automatically; Clinic 4 uses the ordinary guarded Adjustment path. `Unsatisfied`, `Incomplete`, or `WithdrawnOrDropped` keeps the dependent course excluded unless an earlier effective passing attempt or approved credit already satisfies that canonical course. If a later correction invalidates a prerequisite after Official Enrollment, that enrollment remains intact pending Registrar review and any separately authorized Clinic 4 Adjustment or Course Drop. A failed result alone does not automatically impose probation, dismissal, a reduced load, or an enrollment mutation.

### 5.2 Curriculum evaluation

The authoritative `CurriculumEvaluation` derives from:

- the effective-dated Program and Curriculum Version;
- every released course attempt;
- approved transfer-credit and equivalency mappings;
- externally verified competency results for requirements expressly present in the active Curriculum Version;
- current official enrollment; and
- approved shift, deficiency, bridging, and old-curriculum mappings.

It shows every required course (sorted canonically by Year Level → Term order `First → Second → Summer` → course code), every official attempt and grade, credited mapping, current enrollment, prerequisite relationship, attempted units, earned units, remaining units, unresolved deficiency, and any authority-backed external-competency requirement with its safe current result. Year-level standing is derived universally from cumulative earned plus credited units (with an optional Registrar `assessed_year_level` override on Transfer Crediting).

**Per-Term Certificate of Grades (COG):** Once all official course grades for a term are released, TALA provides a printable Per-Term Certificate of Grades (`student-academics.certificate-of-grades`) in two modes: (1) **Official Registrar print** (includes active `TranscriptSignatory` block and enforces active official-output/record-release restrictions), and (2) **Unofficial Student Grade Slip copy** (watermarked unofficial, always available to the Student regardless of financial holds under RA 11984). Both modes are access-audited in `OutputAccessLog`.

- Evaluate a requirement against every effective released attempt and exact approved-credit mapping per canonical course (`1.00–4.00`, `TC`, or approved transfer/shift credit). Any effective passing attempt or approved credit satisfies that course across `CurriculumEvaluation`, `RegistrationAcademicEligibilityQuery`, and `AcademicEnrollmentEffect`: an earlier effective passing attempt stays satisfied even when a later attempt fails (`5.00`), is `DRP`/`W`/`INC`, or remains pending, keeping `AcademicEnrollmentEffect = Allowed` when no unsatisfied or unresolved course remains and no recorded decision or lifecycle state overrides it. A correction supersedes only its own attempt, then the requirement is reevaluated across the remaining effective attempts. Retain each attempt for academic history, TOR and the fixed all-attempt GWA treatment; requirement satisfaction does not replace historical grades.
- **Unified deficiency, prerequisite-lock, and provisional year-level semantics:** `CurriculumEvaluation` computes `deficiency_count` strictly from actual deficiencies (`failed`, `incomplete`, `dropped`, `withdrawn`, or skipped prior-year gaps where `entryYear < highestProgressedYear`) and never counts future `not_taken` subjects as deficiencies. `withPrerequisiteLocks()` locks dependent courses whenever any required prerequisite group is unmet (including `not_taken` prerequisites), matching Clinic 4 `RegistrationClassChoices` semantics. When no active official `Enrollment` defines current-term subjects, provisional year-level display (`StudentStudyContext`) uses **dynamic N-year cumulative curriculum-year unit brackets** (`earnedUnits >= cumulativeUnitsThrough(year - 1) - tolerance` where `tolerance = min(maxSingleCourseUnitsThrough(year - 1), 0.34 * cumulativeUnitsThrough(year - 1))`, scaling across 2-year, 3-year Diploma, 4-year, 5-year, and 6+ year programs including uneven per-year unit loads, with graceful fallback to per-year subject counts when credit units are zero or proportional `1/N` brackets over `duration_years` when entries lack year placement) so one back subject never collapses a higher-year irregular student back to Year 1.
- A credit or equivalency satisfies only its approved mapped requirement.
- Credits cannot be double-counted unless the approved curriculum explicitly permits it.
- A `TrackedOnly` external-competency requirement displays its verified result or **Not recorded** and never blocks enrollment, grades, completion, or conferral.
- A `CompletionRequired` external-competency requirement affects completion only when the active Curriculum Version's exact approved authority expressly assigns that treatment. Supplied evaluation sheets alone never create the block.
- TALA has no learner what-if audit, speculative graduation date, generic substitution builder, or automatic equivalency decision.

### 5.3 Externally verified competency result

TESDA or its accredited assessor owns the competency judgment and certification. Registrar may record one append-only `ExternalCompetencyResult` only against an authorized external-competency requirement in the Student's active Curriculum Version.

The record contains the Student and requirement references, assessment date, `Competent` or `NotYetCompetent` result, optional verified `NC` or `COC` reference and validity information, safe remarks, external evidence/source reference, Registrar recorder and time, and predecessor/supersession evidence.

- Reassessment creates a successor result; earlier attempts remain visible history.
- Missing, conflicting, stale, or unverified evidence posts nothing and names the external source or Registrar recovery action.
- The result never creates a course grade, academic units, average contribution, prerequisite satisfaction, or financial effect. A separate approved course/equivalency mapping remains authoritative for those effects.
- TALA Standard TOR — Servitech v1 excludes the external competency result. A later successor template may include it only with exact approved curriculum and output authority.
- No email or new official output is created.
- TALA does not manage TESDA applications, eligibility, training, schedules, assessors, venues, fees, assessment delivery, certificate issuance, renewal, or registry operations.

## 6. Academic progress and enrollment effect

TALA derives factual academic progress from the active Curriculum Version and released results. It determines course satisfaction, prerequisite availability, remaining requirements, retake need, unresolved deficiencies, and whether the ordinary curriculum sequence remains usable. It does not convert failed-unit percentages into institutional sanctions.

`AcademicEnrollmentEffect` is exactly:

| Effect | Exact condition | Enrollment consequence |
|---|---|---|
| `Allowed` | Ordinary curriculum placement remains eligible and no recorded lifecycle or academic authority blocks it | Clinic 4 may prepare the standard proposal |
| `AdvisingRequired` | Failure, deficiency, shift, bridging, retake, unavailable course, or another nonstandard placement requires an Individually Advised proposal | Registrar prepares an attributable proposal; the learner is not assigned a permanent type |
| `Blocked` | A recorded authorized institutional decision or incompatible lifecycle state expressly prevents the consuming action | Clinic 4 blocks placement/finalization and shows the authority, effective term, owner, and next safe action |
| `PendingDecision` | A real institutional review has been opened or an authoritative source needed for the effect remains unresolved | Clinic 4 waits for the named owner; absence of a policy alone does not fabricate a review |

Failed-unit percentages never automatically create `Warning`, `Probation`, load reduction, dismissal, program ineligibility, or institutional ineligibility. A consequential external decision is append-only and Registrar-recorded with its reason and safe learner explanation, effective term, enrollment effect, actor, and time, with optional authority reference and authority date when officially issued. A successor decision preserves the earlier decision and refreshes affected Clinic 4 projections. TALA has no generic progress-policy DSL or policy-driving Regular/Irregular status. Deficiency attribution (`IrregularStudentReasons`) surfaces structured **Failure Origin** metadata (`Failed in Year <Y>, <Term> (<AY>)` from curriculum entry year level, term label, and academic year label) and explicitly distinguishes **Missing Prior History** (an onboarded multi-year student whose `entry_academic_year_id` precedes the active Term's Academic Year with zero prior credits or completed course enrollments) from **Confirmed Academic Deficiency**—recommending `StandingNotYetEvaluated` in `AcademicProgressionService` when missing prior history has zero failures, and gating self-service irregular enrollment under PRD 04 until prior records are encoded. When a student accumulates 3 or more unresolved course deficiencies (`Failed`, `DRP`, `W`, or `INC` not subsequently passed or credited), staff-facing Student Records surfaces (`StudentProfileResource` directory description, staff `<x-irregular-reasons>` header, and **Record enrollment decision** context) display an informational advisory indicator only (`N unresolved deficiencies · Review advisory`); it is suppressed on Student-facing `irregular-reasons` views, clears the review-count badge cache (`ReviewCountCacheKey`) on `PostAndReleaseGradeRoster`, and never auto-blocks enrollment or auto-assigns `Probationary` / `Must Repeat Year Level` standing. In **Record enrollment decision**, `term_id` defaults cleanly to the student's active or upcoming term rather than an already-closed prior term unless the Registrar explicitly selects **All terms**.

Academic decisions use these date and scope rules:

- Effective dates are inclusive school dates in Asia/Manila. A future-dated successor preserves the present decision's effect until the successor starts; recording time alone does not activate it.
- Within the same scope, use the most recently recorded decision whose start date has arrived. Its expiry does not reactivate an earlier decision in that scope. Historical and superseded versions remain available for this date-aware selection.
- A decision for one Term overrides a student-wide decision only while applicable to that Term. It preserves decisions for other Terms and the student-wide decision.
- When no applicable Term decision remains, consult the applicable student-wide decision, then the factual academic/lifecycle projection.

An academic-result impact review is a routed projection, not another academic sanction or approval workflow. It identifies the released source/version, affected Registration Case and dependent course, before/after requisite fact, whether the case is pre- or post-finalization, responsible Registrar office, available Clinic 4 action, and as-of time. Duplicate delivery returns the same review. The review closes when the proposal is validly revised, a newly eligible course is handled through ordinary Adjustment, or an authorized Clinic 4 outcome is recorded; absence of late-adjustment authority preserves the current Official Enrollment and names the next permissible path.

## 7. Lifecycle, graduation, and conferral

### 7.1 Lifecycle events

Append-only `StudentLifecycleEvent` records derive:

- `Active`
- `OnLeave`
- `Withdrawn`
- `TransferredOut`
- `Completed`

Clinic 5 records externally authorized leave, full withdrawal, return/reactivation, transfer out, program shift, and degree conferral. Course Drop remains Clinic 4.

Lifecycle entry records the selected Student, exact Term, approved change, effective date and concise reason. TALA derives the enrollment from Student and Term; the database permits one enrollment per Student/Term. No enrollment remains an explicit status-only case where permitted, and explicit enrollment identifiers must match both the Student and Term. The authenticated recorder and recording time provide attribution. The ordinary recording form does not ask for an external office reference or approval date; preserve any previously recorded authority, request and reference metadata as history. No fabricated approval date or mandatory generic authority name is introduced. These clerical simplifications do not waive institutional approval, configured calendar windows, a required late exception, or review of the operational impact before recording.

The recording choices distinguish leave of absence, withdrawal from the selected term, transfer out to another school, return to studies, program change, and Registrar-confirmed inactivity. Inactivity records an actual institutional determination, never an automatic sanction for absence, failure or debt. Return to studies is offered only for an eligible prior lifecycle state and still respects existing reactivation restrictions. Effects remain visible before acknowledgement; changing relevant inputs clears acknowledgement. Recording requires both a valid current effects preview and explicit review confirmation, enforced in the form and server validation.

For internal program-shift credit, Registrar maps the approved target requirement to the same Student's current released passing numeric result. TALA derives and retains its exact Grade Outcome Event, source course and grade; staff do not retype a grade or choose an unrelated catalogue source. Recheck that source before application: an unreleased, superseded, non-passing or other Student's result cannot create accepted credit. A reviewed evaluation may contain no credited subjects; do not force a fictional checklist row or infer satisfied target requirements from an empty evaluation. Existing explicit deficient/rejected evaluations and historical recorded credits remain inspectable; do not reconstruct missing historical provenance from today's grades. This is source binding for an externally approved internal evaluation, not a new credit-approval engine or external transfer-credit process.

- Lifecycle changes never delete enrollment or grade history.
- Released grades survive later withdrawal or transfer.
- Unreleased active courses receive only the externally authorized withdrawal effect.
- Seats, schedule bindings, rosters, COR, and Accounting-review projections update atomically where the event affects the current term.
- TALA infers no refund, penalty, or financial forfeiture.
- A shift is effective-dated and never rewrites earlier program history. An active exact-Term enrollment window (`TermCalendarWindow::TypeEnrollment`) counts as an open shift window in addition to any configured `program_shift` calendar window. Registrar application requires either the target term to have started and the recorded effective date to have arrived, or an active pre-term enrollment cutover for the target term; outside an active enrollment cutover, reaching the term start alone does not permit an early program change.
- Reactivation returns the Student to `Active` but creates no registration, class placement, or seat.
- A future-dated lifecycle approval is recorded as awaiting application. Registrar applies it on or after both its effective date and the selected Term start—or during an active pre-term enrollment cutover for a Program Shift—using the existing guarded Apply/Cancel interaction or the atomic Registrar Enrollment workbench **Shiftee (Program shift) & enroll** flow. Recording alone changes no current status, subjects, seats, COR, restriction or financial-review state. No scheduler or automatic consequential transition is introduced. Today/past-effective changes (and Program Shifts applied together with continuing-student enrollment start during an active enrollment window) may be recorded and applied together after the same source and Clinic 4 enrollment-start checks.
- Application rechecks the current Student, exact enrollment, eligibility, released grades and later applied lifecycle records. A stale/superseded approval cannot overwrite newer effects; staff cancels it and records the actual corrected authority rather than editing history. Recording-window authority is checked when approval is recorded; application of that already recorded approval does not require retyping a late exception solely because time has elapsed.
- Leave requires an expected return Term whose start is later than the leave effective date and selected Term start. Expected return is planning information, not automatic readmission, enrollment or clearance. Return/reactivation remains an authorized recorded action. Future leave creates no early or indefinite generic enrollment hold; the applied leave's lifecycle projection supplies the actual enrollment restriction.
- Lifecycle state never disables historical Student-portal access; account disablement remains Clinic 1.
- Appeals, grievances, disciplinary proceedings, and attendance investigations remain outside TALA.

### 7.2 Curriculum evaluation and graduation recording

Student Academics shows the full curriculum evaluation, outstanding requirements, Registrar ownership and next office step. Released outcomes, exact approved credits and authority-backed `CompletionRequired` external results determine academic readiness; `TrackedOnly` evidence remains informational. Enrollment-affecting academic restrictions, active enrollment-blocking holds (`Hold::BlockingEnrollment`, unless a financial hold is overridden by an active `FinancialAccommodation` for the applicable term or next-term enrollment), and leave/full-withdrawal/return rules must be settled before Clinic 4 allows enrollment start or placement. Restrictions name the office, reason, exact blocked action, source and history; they remain action-scoped rather than a blanket/global hold engine.

A current final-term enrollment can explain expected outstanding results and proves neither completion nor a conferred degree. Registrar uses one authorized **Record graduation** action after the full curriculum evaluation and the actual external institutional result are ready. The form may record an available reference/date, but those recording fields are optional; actor/time are captured automatically. The action records the actual degree outcome, immutable final evaluation snapshot and `Completed` lifecycle event. It invents no awarding result, new online graduation application, office-clearance approval chain or four-state graduation workflow. Existing application/conferral history remains evidence.

The existing INC and numeric-average policy remains unchanged: an overdue unextended INC, or a historical requirement satisfied through a released retake/exact credit, is excluded from numeric readiness as prescribed in Section 4.1. No unresolved INC becomes a fabricated passing grade or degree.

An externally approved honor may be recorded. TALA does not calculate honors or manage ceremonies, diplomas, seals or Special Order processing.

### 7.3 Initial refinement boundary

Leave, full withdrawal, authorized return/reactivation, and Registrar Enrollment workbench Shiftee (Program shift) resurfacing remain in scope with source checks and preserved history. Transfer-out UI refinement, additional TESDA-result UI, TOR replacement UI, conferral-correction UI and INC-amendment UI are deferred. Existing outcomes, source contracts, safeguards and history remain intact. The required labelled synthetic competency-guard demonstration remains in scope; it is not a real TESDA result.

## 8. Academic record and transcript authority

### 8.1 Student Grades (Academics)

Student **Grades** (with its **Study plan** child item) provides the following information, prioritizing current status and any action needed:

1. Current academic-record status, responsible owner, and next action.
2. Released grades grouped by term, using **Grades** and **Units** columns (without a `Remarks` column).
3. **Term GPA**, **Academic Year GWA**, and **Cumulative GWA**, or the explicit `Grades not complete`, incomplete-result, or not-applicable state.
4. Curriculum evaluation (in **Study plan**).
5. Confirmed academic progress and safe explanation.
6. Attempted, earned, and remaining units.
7. Completion readiness.
8. Correction and INC context (clutter blocks such as `Released results` progress bars, `Average sources`, and `School record changes` are omitted from Student **Grades**; lifecycle-change notifications route to Student **Profile**).

The **UNOFFICIAL STUDENT RECORD** (`OUT-004`, A4 portrait) is a Registrar-only output generated from **Students Record** as of one explicit time (the Student `Unofficial record` print button is removed from Student **Grades**). The screen and every page state **Unofficial — for student reference** and never resemble or claim to be an issued TOR.

The output contains approved institution identity; Student legal name, Student number, Program, and Curriculum Version (human-readable curriculum `name` and assigned batch years rather than raw internal `version_code`); generation reference/time and **Academic record as of** context; chronological Academic Year and exact Term groups; Course code, historical title snapshot, units, released grade or mark, remarks, attempt/supersession context, and approved-credit/equivalency treatment; each term's earned/attempted units and term weighted average or explicit `Grades not complete`, incomplete, or not-applicable state; cumulative earned/attempted/remaining units and cumulative GWA or readiness state; current curriculum/completion summary; and safe correction/INC context. It excludes draft/submitted results, private evidence, internal notes, Faculty, schedules, finance, official certification language, signatory, seal, and official-TOR controls. INC completion dates use the current recorded approved deadline amendment. Live enrollment eligibility guidance belongs in the ordinary Academics and Enrollment tasks; the unofficial record focuses on released facts and academic progress.

The print view is monochrome-safe, removes navigation and interactive controls, repeats Student identity and table headings on continuation pages, preserves meaningful rows across page breaks, and uses a restrained **Generated through TALA** footer. Incomplete source facts are labelled rather than replaced with zero. A stale or unavailable projection blocks generation and names Registrar as owner; failure produces no partial artifact and preserves access to the ordinary Academics page. Students cannot issue or self-download an official TOR.

### 8.2 Versioned TALA Standard TOR

TALA owns fixed, versioned Servitech-branded transcript definitions. **TALA Standard TOR - Servitech v2** is the current layout for new requests and unissued legacy requests entering document review. The school-confirmed signatory name/title are maintained once by the Registrar in existing institution-scoped settings, with actor/time and retained setting versions. The fixed template reserves an institutional seal area; operators do not type a seal-placement instruction for each request. Physical signing and sealing remain external. Issued v1 snapshots retain their original layout, certification and seal facts; replacements of that retained format remain v1. This is an immutable output definition, not a template builder. A signatory change invalidates an earlier unissued preview and never rewrites an issued snapshot.

The standard TOR contains:

- Servitech logo, institutional name, address/contact data (omitting social/Facebook URL fallbacks when phone contact is blank), and `TRANSCRIPT OF RECORDS`;
- transcript reference, template version, issue date/time, generation reference, and `Page x of y`;
- Student legal name, Student number, program, Curriculum Version, admission basis/date, and prior-school/prior-credit information when applicable;
- chronological Academic Year and Term groups;
- course code, historical title snapshot, units, released grade or mark, remarks, attempt history, and approved-credit/equivalency treatment;
- term units and cumulative earned units;
- completion and conferral information when applicable;
- grading/remarks legend, Registrar certification statement, current signatory name/title, and institutional seal area;
- repeated Student/transcript identity and table headings on continuation pages; and
- explicit `Issued`, `Voided`, `Replacement`, or `Superseded` notice, with `Generated through TALA` as restrained footer metadata.

The standard TOR excludes term weighted average, cumulative GWA, LRN, period grades, raw scores, Faculty, schedules, financial balances, receipt details, service restrictions, and audit history.

### 8.3 Issuance boundary

1. An authorized Student may request TOR without graduation. Request intake, physical signing, sealing, claiming, delivery, courier, CAV submission, diploma, and ceremony remain external.
2. Registrar records the student and actual date the school received the request; TALA generates its tracking reference and derives the 30-day statutory due date. Existing external references remain retained historical facts; a new request does not require an invented paper reference. A payment, source, signatory or rendering blocker keeps that request/date and visible due status, responsible owner and next action; it never resets the clock or erases the request. TALA issuance records its own event only. Generation alone does not establish timely external signing, delivery or institutional compliance.
3. Clinic 6 supplies the applicable Accounting OUTPUT-scoped restriction, including office, reason, blocked output action, source and history. TOR has no per-request payment-clearance approval workflow.
4. Official issuance is available for an authorized current or former Student when verified identity, releasable official academic history, the external request, absence of an applicable Accounting OUTPUT-scoped restriction, current signatory data, template rendering and Registrar issuance authority are ready. The request uses its own verified academic-history and issuance sources; completion/conferral appears only when recorded. The snapshot includes released course results and official non-Faculty outcomes as of issuance, including an unresolved released `INC` as that truthful mark. It exposes no draft/unreleased grade and invents no zero, passing mark or degree. Completion/conferral is included only when actually recorded. An unavailable or conflicting required source blocks the exact output with its owning recovery action.
5. TALA presents the exact printable HTML document in a dedicated document-review screen. Print or save PDF uses the browser print facility; this is not a PDF.js document or a generated PDF attachment. Back returns to the same request, while Continue opens the native issuance confirmation. TALA generates an exact preview of the immutable snapshot. **Issue official TOR** confirms the learner, request, snapshot, template version, applicable OUTPUT-scoped restriction source, signatory data, resulting reference, and external physical steps.
6. Successful confirmation creates one immutable Transcript Snapshot and issuance event. Students cannot self-issue or anonymously download the official TOR.
7. Generation or validation failure creates neither an issuance event nor an official-looking partial artifact.
8. An issuance mistake appends a Void event and creates a new replacement snapshot/reference. No version is overwritten.
9. A later legitimate grade correction preserves but marks the historical snapshot `Superseded`; future issuance uses a new snapshot.
10. A generated TOR does not claim to be physically signed, sealed, a Certified True Copy, or CAV-ready unless those external facts are separately completed and recorded. Their external completion does not block TALA from generating and recording its official issuance.

### 8.4 Consolidated State and Action Matrix

| State or projection | Trigger or action | Actor | Authorization | Guards | Resulting record or effect | Irreversible or superseding behavior | Cross-role projection |
|---|---|---|---|---|---|---|---|
| `GradeRoster: Draft` | Save or submit complete roster | Designated Faculty | Current submitting-Faculty assignment | Official class/membership; open window or late authority; every required row valid | Submitted immutable roster version | Submission freezes the review version | Registrar sees one current submitted version; Students see no result |
| `GradeRoster: Submitted` | Release or return specified rows | Registrar | Grade-release authority | Membership, enrollment effects, submitter, completeness, and version revalidated | Immutable grade events or one consolidated return explanation | Release cannot be edited; return changes no official result | Students see only released events; Faculty sees returned rows |
| `GradeRoster: Returned` | Correct specified rows and resubmit | Designated Faculty | Current submitting-Faculty assignment | Return explanation visible; membership/version current | Next reviewable roster version | Prior return/submission history retained | Registrar sees successor version |
| `GradeRoster: Released` | View or begin separately authorized correction | Authorized role / Registrar | Record access or correction authority | Direct edit and partial release unavailable | Read-only released record or correction case | Released events immutable; correction appends successor | Student/Clinic 4 consume only released projection |
| Average `GradesNotComplete` | View a term whose official classes are only partly released | Authorized Student or Staff | Own-record or academic-record access | At least one official registration lacks a released terminal result/outcome | Read-only **Grades not complete** plus last complete cumulative **Through [term]** when available | No partial average is stored or displayed; later release recomputes readiness | Student sees own state; Registrar/Academic Head see authorized completeness evidence; Faculty sees only whether an assigned roster remains a missing source, never other classes or learner averages |
| Average `IncompleteResultPending` | View a grade-complete term with an open unresolved `INC` | Authorized Student or Staff | Own-record or academic-record access | All expected outcomes released; an included INC is open and has no separate satisfying attempt or approved credit | Read-only pending projection and last complete cumulative value | Completion, deadline state, retake, credit or correction recalculates readiness under Section 4.1 | Student and authorized Staff see the same source/deadline/as-of status |
| Average `Available` / `NotApplicable` | Publish deterministic projection | System-derived | Fixed PRD 05 formula, effective Course classifications and fixed result labels, and released authoritative results | Complete term; denominator positive for `Available`, zero for `NotApplicable` | Exact full-precision projection and two-decimal display, or explicit no-included-units text | Corrections supersede source results and recompute later projections | Student/Registrar views agree; TOR remains unchanged |
| Unresolved `INC` | Record completion and release result | Faculty then Registrar | Faculty completion plus Registrar release authority | Original result/note; current version; valid completion result | Superseding result and recalculated projections | Original `INC` remains history | Student, curriculum evaluation, term/cumulative averages, and Clinic 4 refresh |
| `INC: CompletionOpen` | View, complete, or amend deadline | Student views; Faculty completes; Registrar releases/amends | Own-record, assigned-roster, or academic-record authority | Current unresolved INC; inclusive deadline not elapsed; action uses current version | Deadline/action projection, deadline amendment, or immutable successor result | Amendment and result release append history; no automatic grade | Student/Faculty/Registrar/AH see role-safe current state; Clinic 4 receives `AdvisingRequired` |
| `INC: CompletionOverdue` | Deadline passes with no successor result | System-derived; Registrar owns any authorized extension and the retake guidance | Own-record or academic-record authority; Faculty completion action is unavailable while overdue | Current unresolved INC; latest deadline elapsed | **Completion overdue** guidance and audit timeline; grade remains `INC` with no credit | Authorized future extension may reopen the window; otherwise a retake creates its own course attempt and result without overwriting the original `INC` | Unsatisfied dependent requirements remain pending until a separate released attempt or approved credit satisfies them; unrelated enrollment remains available |
| External competency result absent/current/superseded (further UI refinement deferred; synthetic guard required) | Record verified result or reassessment | Registrar | Academic-record access plus active requirement and external evidence | Exact requirement authority, Student curriculum version, assessment source, result, and current version revalidated | Append-only `ExternalCompetencyResult`; tracked-only absence displays **Not recorded** | Reassessment appends a successor and retains every attempt; failed/stale action posts nothing | Student Academics and Academic Oversight receive the safe current projection; no grade, average, prerequisite, finance, email, or TOR effect is inferred |
| Curriculum position / authorized academic decision | Derive factual effect or record external decision | TALA / Registrar | Released-result and curriculum sources; decision authority only when an actual decision exists | Current curriculum facts; for `Blocked` or authority-backed `PendingDecision`, exact authority/review, explanation, and effective term | `Allowed`, `AdvisingRequired`, `Blocked`, or `PendingDecision` projection | Factual advising is regenerated; consequential decisions are append-only successors | Clinic 4 receives the current source-labelled effect only |
| Lifecycle change | Record externally authorized result | Registrar | Lifecycle-result authority | Authority, effective date, current facts, current-term impact preview | Append-only lifecycle event | History never deleted | Student, Clinic 4, rosters, COR/account review receive bounded effects |
| Curriculum and external result ready | Record graduation | Registrar | Conferral-recording authority | Complete curriculum and required released outcomes, actual external institutional result; recording reference/date optional | Conferral/evaluation snapshots and `Completed` event | Immutable; later correction uses successor evidence | Student sees conferral; downstream lifecycle projection updates |
| TOR preview | Generate exact preview | Registrar | Transcript-preview authority | Authorized current or former Student; releasable official history; request/reference; current TALA Standard TOR and signatory data; no active Accounting OUTPUT-scoped restriction | Preview of the exact immutable issuance snapshot | Preview alone creates no issuance | Registrar sees content/readiness/history; Student receives no self-issue action |
| TOR issuance | Issue; further replacement UI refinement deferred with history preserved | Registrar | TOR issuance authority | Current releasable academic snapshot, verified identity, conditional recorded completion/conferral, current template/signatory data, Clinic 6 OUTPUT-scoped restriction source, successful rendering | Issued snapshot or append-only void/replacement | Issuance freezes snapshot; later supersession never overwrites | Authorized history shows Issued/Voided/Replacement/Superseded exactly |

### 8.5 Readiness matrix

| Check | Authoritative source | Owner | Valid condition | Effect if missing | Consuming action | Recovery |
|---|---|---|---|---|---|---|
| Roster submission | Clinic 3 class/assignment, Clinic 4 membership, Grade Entry window, current rows | Faculty submits; Clinics 3/4 own sources | Designated submitter and one valid result per required row within window/authority | Submission blocked with row-level action needed | Submit roster | Correct rows or owning assignment/window/membership source |
| Roster release | Current submitted version and official membership | Registrar | Version current, membership unchanged, all rows valid | Release blocked; specified rows may be returned | Release roster | Resolve stale enrollment evidence or return exact rows |
| Academic-average publication | Official term registrations, released outcomes, current INC deadlines and satisfying attempt/credit mappings, fixed formula and Course Academic Classifications | Registrar owns sources; system derives | Every registration has a released outcome; open INC readiness follows Section 4.1; included-unit denominator is known | `GradesNotComplete`, `IncompleteResultPending`, or `NotApplicable`; no partial/zero fallback | Publish term weighted average and cumulative GWA | Release the missing result, resolve an open INC or its requirement, or correct the exact stale source |
| External competency result | Active Curriculum Version requirement, external assessment/certification evidence, current Student curriculum | TESDA/accredited assessor owns result; Registrar records verified evidence | Requirement is active and attributable; evidence supports the selected result; `CompletionRequired` treatment has exact authority | Recording blocked or result shown **Not recorded**; completion remains pending only for expressly required items | Record verified external result; evaluate completion when authorized | Correct requirement/evidence, verify current external source, or record a successor reassessment result |
| INC completion | Original `INC`, note, Faculty result, release authority | Faculty and Registrar | Valid completion result and current unresolved source | Superseding result unavailable | Release INC completion | Supply result or correct stale authority; preserve original event |
| INC deadline and completion | Original `INC`, official Term end, current deadline/amendments, current time, completion result | Registrar owns deadline corrections/releases; Faculty supplies completion only while open | One-year deadline calculated; latest amendment current; unresolved source/version current | Stale action records nothing; overdue state permits only an authorized extension or retake path; grade never changes automatically | Display current state, amend deadline, release an open completion, or direct the overdue Student to retake | Correct the exact stale source, append an authorized deadline extension, complete while open, or preserve the original no-credit `INC` and create a separate retake attempt |
| Academic enrollment effect | Released results, active curriculum/lifecycle, and any actual external decision or opened review | TALA derives facts; Registrar records decision | Ordinary/nonstandard placement is attributable; `Blocked` has authority; `PendingDecision` has an opened review or unresolved named source | Consuming action receives `AdvisingRequired` or a named unavailable/pending state; no sanction is inferred | Prepare proposal or record authorized decision | Correct source or record/supersede the actual external decision and safe explanation |
| Lifecycle result | External authority and current-state/current-term impact | Registrar | Authority/effective date current and impact preview available | No lifecycle mutation | Record lifecycle result | Correct authority or refresh impact evidence |
| Conferral | Evaluation, required released outcomes and external conferral authority | Registrar records; institution owns its external checks | Curriculum satisfied and authority confirms completed institutional checks; historical INC treatment follows Section 4.2 | Outstanding required source | Record graduation | Release the required result, satisfy the requirement or obtain the attributable external outcome |
| TOR preview | Releasable academic snapshot, request reference/date, Clinic 6 OUTPUT-scoped restriction source, TALA Standard TOR, signatory data | Registrar/Accounting | Identity, releasable history, request, template, signatory and rendering sources current; no applicable active OUTPUT-scoped restriction; completion/conferral included only if recorded | Preview unavailable with the named failed source | Generate exact preview | Correct the named source; preview creates no issue event |
| TOR issuance | Current preview/snapshot, TALA Standard TOR version, Clinic 6 OUTPUT-scoped restriction source, issuance authority | Registrar and Accounting source | Every preview check passes and consequence confirmation succeeds | **Issue official TOR** unavailable; no partial artifact or event | Issue immutable TOR | Correct the named source; physical signing/sealing/CAV remain external after generation |

## 9. Exact UI authority

Capability coverage, hierarchy, states, responsive/accessibility outcomes and shared Student Home/Academic Oversight contracts live in the Clinic 5 and shared-shell [UI Surface Blueprint](../ui_surface_blueprint.md). This PRD owns product content, actions and authorization. DESIGN.md and the matching surface brief govern Impeccable-led composition and framework research.

### 9.1 Faculty — Class list & grades

Faculty UI uses sentence-case plain language (**Class list & grades**, **class list**, **Submit class grades**, **Print class list**, **Export grade sheet (.xlsx)**, **Export CSV**) over the internal canonical `GradeRoster` domain model (`FacultyGradeRoster`). **Class list & grades** uses TALA's shared native two-surface `childItems()` sidebar sub-options: **Needs action**, **All classes**, and **INC follow-up** (shown when open INCs exist). **All classes** auto-scopes to the active term (with a `Term` filter in `Filters`), **Needs action** lists work across all non-closed terms (earlier terms labelled), and **INC follow-up** preserves cross-term scope so Faculty can complete open INCs from earlier terms. The **Needs action** queue, the sidebar badge, and the Faculty **Overview** share one definition (`App\Support\FacultyGradeWork`): designated Faculty only; reasons are changes requested, overdue, and ready to enter (a Draft class with Grade Entry open); classes with no students are excluded unless returned; items whose window has closed are shown as waiting on the Registrar. Faculty who open `/admin/grade-rosters` are redirected to **Class list & grades**.

The index uses a native Filament `HasTable` (`Subject`, `Section`, `Students`, `Grade status`; `[8, 10, 25, 50]` pagination, default `8`) with `Search`, `Filters` (`Term`, `Grade status`, conditional `Teaching role`), displaying assigned classes with:

- subject title and code;
- section reference (plus term label when viewing across terms);
- official learner count and grading progress;
- submission deadline / date cue;
- semantic status badge (`warning` / `success` / `info` / `gray`), owner, and next action; and
- horizontal row actions: **Enter grades** (primary, when designated & editable & `> 0` students & window open) or **View class** (gray, including 0-student rows) plus a **More** dropdown (**Print class list**, **Export grade sheet (.xlsx)**, **Export CSV**).

Queue and search controls narrow only the assigned classes in the active scope.

Selected class detail uses Filament's native header (breadcrumbs back to `All classes`, inline Grade Entry open/closing deadline, consolidated **Import grades** button + **Class list** dropdown for **Print class list**, **Export grade sheet (.xlsx)**, and **Export CSV**) over a native Filament `HasTable` student table (`#`, shared `<x-tala-student-label>` student identity, inline `Final result`, `Remarks & follow-up`) with native `Search`, `Filters` (`Result status`: `Needs changes` when returned, `Ungraded`, `Recorded`, `INC`), `[10, 25, 50]` pagination, and a flush sunken save/submit footer showing:

- Student number;
- legal name and profile avatar/initials (`<x-tala-student-label>`);
- controlled final-result input with clear numeric-grade/INC meaning;
- derived academic result; and
- validation or lifecycle explanation.

The selected learner identity may reuse their existing private, self-managed profile photo, with initials when absent or unavailable; it is not verified school-ID evidence. Active Faculty assigned to the exact class, and authenticated Registrar or Academic Head users authorized to view that `GradeRoster`, may retrieve that photo through the same current official-membership check. The Student's self-only photo route and upload ownership remain unchanged; no admissions evidence or public storage URL is reused. Label submission state at class scope (for example, **Returned for changes**) and distinguish it from the named results needing correction. Promote the Grade Entry open/closing deadline inline directly under the header (removing the collapsed `Class details` dropdown and internal approval reference codes), and use a roster-level handoff rather than repeated per-student handoffs. For open INC students, **Submit INC completion** opens a modal action directly from the student row's `Remarks & follow-up` cell. Faculty's informational Examination Period stays in **My schedule**, avoiding a duplicate calendar card in grade entry.

Result changes save automatically as a private draft; **Submit class grades** remains the explicit whole-class action; its confirmation states that results cannot be changed after submission unless the Registrar returns the class, and the next steps. Show quiet Saving / Draft saved feedback and a truthful Not saved state with Retry when persistence fails; an error that cannot be retried offers **Reload class** instead of Retry. Preserve entered values and warn before leaving with unconfirmed changes; never claim an offline or failed write is saved. Drafts may contain unfinished results or INC notes, but submission requires every current result and a safe completion note for each INC. Saving draft progress preserves named returned-row editing and the Registrar's reason until resubmission. Recheck designated-Faculty authority, Grade Entry, exact current membership and optimistic version evidence on every save; stale drafts never silently overwrite newer work. Unchanged drafts create no new row revision or lock version. **Print class list**, **Export grade sheet (.xlsx)**, and **Export CSV** sit in the consolidated **Class list** dropdown for every assigned Faculty member who may view that selected class list and for an authorized Registrar; view-only co-Faculty still cannot edit or submit results. **Import grades** opens the full-page 3-step `ImportClassGrades` wizard at `/admin/faculty-grade-roster/import?roster=X` supporting both TALA's pre-filled `.xlsx` grade sheet template and arbitrary `.xlsx`/`.csv` files with worksheet/header-row detection, interactive column mapping, row preview filters, and Step 3 **Refresh class & re-check** lock-conflict recovery; imported values save strictly to Draft rather than auto-submitting. Returned-row correction, history, and evidence remain secondary actions. The class list supports controlled final-result entry and row-specific validation; DESIGN.md and the matching brief govern its composition. A custom period-gradebook and period-grade calculations remain excluded from MVP.

Both roster actions re-read the current Clinic 4 official membership and apply record- and row-scoped authorization at generation time. The A4 landscape browser print is titled **CURRENT CLASS ROSTER — Operational reference** and uses practical 12 mm margins, repeating institution/roster/table headings, deliberate row-safe page breaks, and automatic page numbers when multiple pages are produced. It shows institution identity, exact Term, Class Offering reference, Course code/title, program/cohort context, assigned Faculty, current official learner count, generation time in Asia/Manila, and rows ordered by legal name then Student number. The fixed CSV is named `tala-class-roster-{class-reference}-YYYYMMDD-HHmmss-PHT.csv` and has these ordered labels: `Term`, `Class Reference`, `Course Code`, `Course Title`, `Program or Cohort`, `Student Number`, `Legal Name`, `As of (Asia/Manila)`. Every accepted CSV row represents current official membership; the contextual preview and source checks establish that qualification. Withdrawn and historical learners remain excluded.

The print and CSV contain no grade, result, note, address, phone, email, Applicant, or finance field. They are current as-of operational extracts, not immutable official outputs or proof of enrollment. Output access records actor, the role in use, selected Class Offering, fixed role-derived purpose, source/as-of time, row count, and outcome. CSV cells are formula-safe. With no officially enrolled learners, the class list shows **No students enrolled yet**, explains that official membership appears after Registrar finalization, and omits grade-entry, save, submit, print and export controls. Recorded dates and source details remain secondary. A stale, inaccessible, changed, or failed source creates no partial file or printable artifact; the class list remains available with **Refresh class list** or the shared safe return/support path. Retrying re-reads the current source and sends no email.

### 9.2 Registrar — Grades & Completion

Registrar entry opens a school-wide overview of work across classes, students and terms. It describes the Faculty submission → Registrar review → released student record handoff. The six destinations are separate jobs, rather than six mandatory steps:

- Class grades: one complete course/class roster per review; return specified results or release the complete roster.
- INC & Corrections: one student’s course result per entry. A visible work selector distinguishes incomplete-grade follow-up from finding a released grade for an authorized correction. A student may have entries for several courses; search, term filtering and pagination retain the wider scope.
- Student records: one student’s released results and academic averages across classes and terms.
- Lifecycle: authorized changes to the student’s institutional status.
- Completion & TOR: completion applications and transcript requests.
- History: class submissions, returns, releases and later result changes.

The parent overview does not feature a sample learner or preselect a child destination. Child destinations remain directly reachable and preserve their context. Incomplete-grade completion remains a Faculty-to-Registrar handoff; an authorized correction changes a released result while preserving its earlier event.

Further external-competency result UI refinement is deferred; existing authorized external-competency requirements remain inside the existing Academic Progress or Completion context. A focused **Record verified external result** action shows the Student, active requirement, treatment, assessment date, result, optional NC/COC reference and validity, safe remarks, external evidence/source, and append-only impact preview; actor and timestamp are captured automatically from the verified source without redundant routine approval-reference/date fields. It creates no TESDA, Certifications, or Assessment destination.

Search supports Student number, legal name, course/class reference, and TOR reference. Native filters cover term, program, course, Faculty, roster state, deadline, result, INC/correction state, progress, lifecycle, completion readiness, and relevant date ranges.

Each record leads with state, owner, next action, and one state-appropriate primary action, then presents the authoritative academic facts and accessible supporting evidence/history. Academic-average detail shows the neutral calculation name, effective inclusion source, fixed term/cumulative labels, grade-completeness evidence, included units, and **Through [term]** cumulative context. INC deadline changes use the two-field form in Section 4.2, retaining source/extension safeguards, rejecting past replacement deadlines (`Asia/Manila`), and preserving history. INC detail shows the original Term end, current completion deadline, `CompletionOpen` or `CompletionOverdue`, amendments, owner, and next action. Further TOR replacement and conferral-correction UI refinement is deferred; retained TOR request/preview/issue detail shows template/source versions, external printed signatory inputs (never auto-replaced by encoding staff), `Asia/Manila` request dates, readiness, issue history, and external physical steps. Routine academic decisions and faculty reassignments capture actor/time automatically via the shared read-only attribution strip without redundant approval-date prompts (keeping optional reassignment references collapsed). Grade correction collects the corrected result and reason with automatic Registrar attribution under Section 4.3. INC extensions and late grade entry collect the actual changed deadline/window (blocking past closing times in `Asia/Manila`) and reason with Registrar attribution under Sections 4.2 and 3.3. Other distinct exceptional authorizations retain their own source and permission rules; their inputs require a separate necessity review. There is no policy Settings page, automatic lapse action, bulk release, bulk correction, bulk consequential decision, bulk conferral, or bulk TOR issuance.

#### Historical / Bulk Grade & Ongoing Student Onboarding

Registrar onboards pre-TALA continuing students and their historical academic records through two coordinated surfaces (without creating a generic bulk-release or grade-mutation backdoor):

- **Student Roster Onboarding & Irregular Exceptions (`"Completed Through + Exceptions"`):** Both **Import spreadsheet** (roster `.xlsx`/`.csv`) and **Add student manually** support **"Completed Through Year/Term + Exceptions"** (`prior_exceptions` / `completed_through_exceptions` for `Failed (5.00)`, `INC`, `DRP`, or `Not Taken` with originating `Year / Term / AY`) for `Irregular` continuing students as well as `Regular` cohorts—crediting non-exception subjects through the completed period with auto-derived per-year `Origin AY` (`Entry AY + (yearLevel - 1)`) when `entry_academic_year_id` is set, recording exact failures/INC/DRP with their originating period, and skipping `Not Taken` courses (preserving the blanket-credit guard when an irregular row supplies neither completed-through nor exceptions). In **Add student manually**, exception pickers exclude `Draft` specifications, sort chronologically (`Year / Term / sequence`), auto-populate `Origin Year Level`, controlled `Origin Term` (`First Semester | Second Semester | Summer`), and derived `Origin AY` on subject selection, clear stale exception rows on program/batch/curriculum switches, and tuck exception fields cleanly until needed. On `GradesAndCompletion` (`Student records`), a **Standing / Queue** filter (`All students | Irregular (all) | Irregular — missing failure origin | Missing prior history | Needs Irregular review`) matches both persisted `StandingIrregular` records and dynamic `IrregularStudentReasons` flags while displaying `Missing prior history` / `Missing failure origin` cues under **Standing**. On an individual `ViewStudentProfile`, **Manage prior subjects** uses an instant filter bar (code/title search, Year level, Status, and live summary counts), intelligibly collapsed untouched term sections (keeping all inputs dehydrated), 1-click **Mark term Passed** / **Clear term** / **Mark remaining Not Taken** actions, non-destructive **Quick-credit all terms through** (never overwriting existing `Failed / INC / DRP` rows and cleanly rolling back uncommitted quick-credits when lowered), a **3-state selector (`Passed / Credited | Failed / INC / DRP | Not Taken`)** with optional inline passing grade (`1.00–4.00` included in SIA Cumulative GWA vs blank `CREDIT` / `TC` excluded from GWA) and auto-derived `Year / Term / AY` origin fields, structured **Failure Origin** (`Failed in Year <Y>, <Term> (<AY>)`), and clickable **Manage prior subjects** / **Record irregular origin (Failed / INC / DRP)** CTAs when prior history or Irregular origin records are missing.
- **Unified Multi-Tab Historical Grade Workbook (`CohortGradeMatrixService`):** Clicking **Next: Download grade sheet for this batch** from the roster import summary (or opening Matrix mode) orders scope as **`Program → Batch (Entry Academic Year)`**, auto-resolving and locking the batch's `CurriculumVersion` from `curriculum_version_batches` with a quiet **"Change curriculum (shifters/unmapped)"** override toggle. An optional **Section** filter appears only when the batch already has TALA `Enrollment` rows with `TermCohort` sections (defaulting to all students in the batch). Exporting across a **`From Period → Through Period`** range generates **one unified multi-tab `.xlsx` workbook** (one sheet per prior `Year X · Term`, e.g., `Y1 1st Sem`, `Y1 2nd Sem`, `Y1 Summer`, plus an `Instructions` tab) with auto-derived, editable per-tab `academic_year_label` (`Entry AY + (yearLevel - 1)`), and uploading accepts the whole multi-tab `.xlsx` (or legacy single-sheet `.xlsx`/`.csv`) in one preview/commit pass (caching parsed preview state across Livewire renders). Student lookup is strictly scoped to the selected `Program` (flagging cross-program student numbers as explicit preview errors), prior-credit / Grade Matrix imports block any active open-term `CourseEnrollment` or closed-term unreleased `GradeRosterRow` collision (`RecordPriorAcademicCredits::activeEnrollmentCollisionsByProfileAndCourse`, directing staff to grade through the class grade sheet instead), and existing `PriorAcademicCredit` records are keyed by `(student_profile_id, course_specification_id, year_level, term_type)` with sheet-level period stamping so multi-attempt retakes across semesters (e.g., `5.00` in Year 1 1st Sem and `2.25` in Year 1 2nd Sem) are both preserved intact for all-attempt GWA and TOR rules (`§4.1` / `§13.1`), upgrading only `CREDIT` placeholders or matching-period entries.

### 9.3 Role projections and interaction rules

- Student sees only their released record, term weighted average/cumulative GWA or explicit readiness state, evaluation including safe external-competency results, confirmed progress, completion, unofficial output, the informational Examination Period, and the current INC deadline/state.
- Academic Head sees read-only academic oversight, including deadline/overdue evidence, external-competency requirement/result evidence, and recorded decision evidence.
- Accounting sees only Clinic 6 payment and applicable OUTPUT-scoped restriction responsibility.
- System Administrator sees queue, email, and System Health evidence without academic authority.
- Applicant and Public receive no Clinic 5 access.

Mobile layouts use labelled stacked rows, preserve reading order, keep the primary action reachable, and keep secondary actions discoverable. Loading, empty, stale-record, inaccessible, expired-session, validation, concurrency, and technical-failure states identify the responsible owner and safe recovery action. Meaning never depends on color alone.

The Unofficial Student Record uses the same released projection and order as Student Academics, not a separate transcript calculation. Its print action is unavailable while the projection is stale or inaccessible, and a generation retry cannot create a conflicting academic snapshot or an official-output event.

## 10. Communication contract

Queued, idempotent emails are limited to:

Retrying a submission-required notice rechecks that the class still needs a submission and the recipient remains its active designated Faculty member. Submitted or released classes and replaced assignments cannot resend that obsolete task reminder. The original delivery record remains in history; rejecting a retry changes no grade or submission state.

| Trigger | Recipient | Safe contents | Source / idempotency key | Failure behavior | Excluded notifications |
|---|---|---|---|---|---|
| Grade roster requires submission (at most once per class, Faculty and Term, and only when Grade Entry is open or the class is late) | Designated Faculty | Class reference, due date, action, authenticated link | Roster assignment/window plus Faculty identity | Workspace remains authoritative; authorized resend recorded | No draft-save or recurring reminder mail |
| Registrar returns specified rows | Designated Faculty | Class reference and instruction to review authenticated explanation | Returned roster version plus Faculty identity | Return remains valid; mail failure does not reopen/release | No row values or private explanation in email |
| Registrar releases roster | Affected Students | Official results available; secure link; when applicable, **Registrar review is required for your enrollment** and an authenticated Enrollment link | Released roster version plus Student identity | Results remain official in Student Academics; review remains visible even if mail fails | No grade value, attachment, or duplicate review email |
| `INC` released | Student and designated Faculty | Course, Term, completion deadline, responsible Registrar office, authenticated link | INC event plus recipient identity | Deadline/state remain authoritative | One action email only; no grade value, attachment, countdown, or recurring reminder |
| INC deadline amended | Student and designated Faculty | Course, replacement deadline, owner, authenticated link | Deadline-amendment event plus recipient identity | Latest deadline remains authoritative | One replacement-deadline email; no prior deadline erased or recurring reminder |
| `INC` resolved | Student | Outcome available in Student Academics; secure link; applicable enrollment-review status | Superseding result event plus Student identity | Result/recalculation/review remain committed | No grade value or attachment; deadline passage alone sends no email |
| Authorized correction released | Affected Student | Academic record updated; secure history link; applicable enrollment-review status | Correction release event plus Student identity | Correction and review remain committed | No old/new grade value, attachment, or separate review email |
| Progress or lifecycle decision recorded | Affected Student | Safe outcome, owner, next action, secure link | Confirmed decision/event plus Student identity | Decision remains effective | No sensitive reason or unrelated record detail |
| Completion requires action | Student | Missing source, owner, next action, secure link | Completion-readiness version plus Student identity | Readiness remains source-derived | No automated reminder loop |
| Conferral recorded | Student | Conferral available in authenticated record | Conferral reference plus Student identity | Conferral remains committed | No diploma, TOR, grade value, or attachment |

Faculty emails use their own subjects and button: **Class grades needed**, **Class returned for changes**, **INC follow-up needed**, and **INC deadline changed**, each with **Open Class list & grades**.

Designated Faculty also receive in-app (bell) notifications, each linking to **Class list & grades**: grade entry opened (once per teacher per Term, sent by the hourly `grades:notify-grade-entry-open` command), late grade entry approved, class overdue, class returned, and class reassignment (to both the incoming and outgoing teacher).

Routine saves, calculations, queue movement, academic-average recalculation, page activity, and recurring reminders send no email. Mail failure never rolls back an academic transaction; the authenticated workspace remains authoritative and retains authorized resend evidence.

## 11. Conceptual contracts

These names define responsibilities before physical schema design. No public HTTP API or physical table design is approved here:

| Name or family | Purpose | Authority owner | Classification | Required consumers | Distinction or consolidation decision |
|---|---|---|---|---|---|
| Grade vocabulary, average formula, exclusions, and INC deadline rule | Define fixed allowed results and calculations | PRD 05/TALA product authority | Documentation concept that does not require a separate implementation object | Roster validation, averages, INC UI | Fixed rules require no policy engine or editor |
| CourseAcademicClassification | Supply effective course inclusion | Registrar records operational data | Required institutional operational data with effective history | Academic averages | Owned with Course/effective metadata; fixed result labels need no separate record or settings action |
| GradeRoster and GradeRosterEntry | Preserve complete Faculty submission/review versions | Faculty submits; Registrar releases/returns | Persisted authoritative record with owned rows and immutable versions | Registrar, Student result generation | Entries belong to the roster; no raw-score gradebook |
| OfficialGradeEvent | Preserve each released INC, completion, grade, or correction | Registrar | Immutable version or event | Student record, PRD 04, averages, completion, TOR | Late authority, completion resolution, and correction authority are event metadata, not separate workflow aggregates |
| INC deadline amendment | Correct one unresolved INC deadline without rewriting history | Registrar | Immutable version or event | Student, Faculty, Registrar, Academic Head | Remains distinct because it changes the controlling deadline but never the grade |
| AcademicAverageReadiness, TermWeightedAverageProjection, CumulativeGwaProjection | Explain completeness and calculate term/cumulative results | PRD 05 | Derived projection/calculation | Student, Registrar, Academic Head | No stored partial average or GWA engine |
| OfficialCourseResultProjection | Publish the released course result to authorized consumers | PRD 05 | Derived projection/calculation | PRD 04 and curriculum evaluation | No copied academic record |
| PriorAcademicCredit | Preserve Registrar-recorded pre-TALA completed or graded subjects for onboarded ongoing students (`academic_year_label`, `term_label`, `year_level`, optional `term_id`, numeric grade or result status, non-destructive `ACTIVE`/`REVOKED` history) | Registrar | Persisted authoritative record with audit history | OfficialCourseResultProjection, prerequisites, GWA, curriculum evaluation, progression, graduation, TOR, Student Academics | Kept distinct from Admissions `RegistrationCreditEvaluation` so historical pre-TALA records do not pollute Term Planning or transfer evaluations |
| ExternalCompetencyResult | Record verified TESDA/accredited-assessor evidence | External assessor owns judgment; Registrar records it | External reference/result with immutable history | Curriculum evaluation and role projections | No TESDA operations module |
| CurriculumEvaluation and CurriculumRequirementResult | Map released attempts/credits to curriculum requirements | PRD 05 | Derived projection/calculation | Student, Registrar, PRD 04, completion | Requirement results are owned parts of the evaluation, not separate authoritative records |
| AuthorizedAcademicDecision | Record a real externally authorized consequential result | Registrar | Immutable version or event | AcademicEnrollmentEffect and PRD 04 | Used only when a real decision exists; no generic approval/override engine |
| AcademicResultImpactReview | Route a released result's effect to an exact active Registration Case | PRD 05 derives; PRD 04 Registrar resolves enrollment action | Derived projection/calculation | Registrar and affected Student | One idempotent cross-clinic projection, not a sanction, approval aggregate, or duplicate Registration Case |
| AcademicEnrollmentEffect and CompletionReadiness | Publish current advising/enrollment and completion facts | PRD 05 | Derived projection/calculation | PRD 04, Student, Registrar | Never stored as sanctions or a configurable state machine |
| StudentLifecycleEvent | Preserve authorized leave, withdrawal, transfer, reactivation, shift, completion, and correction | Registrar | Immutable version or event | Enrollment, rosters, finance review, Student projections | One event family with explicit event types; no lifecycle engine |
| DegreeConferral | Preserve the externally approved conferred result | Registrar | Immutable event with authority and final evaluation snapshot | Completion, lifecycle, TOR | No new online graduation application or office-clearance approval chain; actual institutional honor/award procedures remain external |
| TALA Standard TOR — Servitech template version | Reproduce the exact output layout and contract | PRD 05 product authority | Immutable version or event | Transcript preview/issuance | Fixed versioned definition; no template builder or generic document engine |
| TranscriptSnapshot and TranscriptIssuance | Freeze exact academic content and issue/void/replace/supersede history | Registrar | Immutable version or event and official output | Authorized Registrar history | Kept distinct because content reproducibility and issuance lifecycle protect different integrity concerns |
| Accounting OUTPUT-scoped restriction | Supply an applicable action-scoped restriction, if one exists | PRD 06 | Office/reason/blocked action/source/history consumed read-only | TOR preview/issuance | No per-request payment-clearance approval; PRD 05 never edits the source |

There is no public API, gradebook engine, grading DSL, GWA editor, degree-audit rules engine, lifecycle state machine, generic override record, transcript-template editor, or global hold engine.

### 11.1 Authoritative data ownership

| Conceptual record family | Minimum authoritative facts | Owner and mutability |
| --- | --- | --- |
| Fixed academic rules and operational metadata | Accepted result vocabulary, average formula/exclusions, one-year nonautomatic INC rule, effective Course classifications, and fixed term/cumulative labels | Product rules are fixed by PRD 05; Registrar records only bounded effective operational metadata |
| Roster and entry | Term, official Class Offering, official registrations, designated submitter, due date, row result/note, roster state and version | Faculty edits Draft/Returned rows; Registrar controls release; released versions are immutable |
| Official result, INC, and correction | Registration, result, release event/time/actor, original INC note, Term end, original/current deadline, amendments, overdue interval, superseding result, correction reason/authority/evidence | Registrar-owned append-only academic history; deadline passage never changes the grade automatically |
| Prior academic credit (ongoing student onboarding) | Student profile, course specification, optional curriculum entry and optional matched `Term`, pre-TALA `academic_year_label` (auto-derived per year level via `Entry AY + (yearLevel - 1)` when batch-anchored) / `term_label` / `year_level`, optional numeric grade (`1.00–4.00` for GWA-included `passed`, `5.00` for `failed`, or `CREDIT`/`TC`/`INC`/`DRP`), result status (`passed`, `credited`, `failed`, `inc`, `dropped`), optional source school, `ACTIVE`/`REVOKED` state, recorder/revoker and timestamps | Registrar-owned onboarding history (`"Completed Through + Exceptions"`, filtered/bulk-enabled 3-state `Manage prior subjects` with optional inline passing grades, and multi-tab `.xlsx` cohort grade workbook); never deletes prior records on checklist sync (`REVOKED` preserves audit trail), never silently overwrites existing deficiencies on quick-credit, and preserves multi-attempt retakes across distinct periods (`§4.1` / `§13.1`); `Irregular` continuing standing routes directly to `SelectionIndividuallyAdvised` |
| Academic averages and curriculum evaluation | Included attempts/units, exclusions, term weighted/cumulative value or readiness reason, requirement-to-attempt/credit mapping, attempted/earned/remaining units, authority-backed external-competency requirements and current safe results | Generated read-only projections from released records, approved mappings, and verified external evidence |
| External competency result | Student, active requirement, assessment date, `Competent`/`NotYetCompetent`, optional verified NC/COC reference and validity, safe remarks, external source, recorder/time, predecessor/supersession | TESDA/accredited assessor owns the judgment; Registrar records append-only verified evidence; reassessment never overwrites history |
| Curriculum position, enrollment effect, and active-case impact | Curriculum/result/lifecycle sources; ordinary or nonstandard placement basis; any actual decision authority/explanation/effective term; current Clinic 4 effect; affected active Registration Case/course and pre/post-finalization disposition | Factual projections are generated; consequential external decisions are Registrar-recorded and append-only; no result event mutates Clinic 4 directly |
| Lifecycle and completion | Event type, prior/derived state, authority, effective date, impact evidence, curriculum evaluation and actual external graduation result, optional recording reference/date, graduation facts and snapshot | Registrar-owned append-only events and generated readiness |
| Transcript | TALA Standard TOR version, source academic-record version, request reference/date, due date, Clinic 6 OUTPUT-scoped restriction source, signatory inputs, preview/issuance state, issue/void/replacement/supersession evidence | Registrar-controlled; issued snapshots are immutable; physical signing/sealing/CAV remain external |
## 12. Lifecycle, Mutation, and Technical Boundaries

Submitted and released roster results, grade corrections, external competency results, lifecycle events, Completion Readiness versions, Conferral, and transcript snapshots are append-only and never deleted. Draft rows remain editable only before complete-roster submission; every later change uses return, completion, correction, withdrawal, void, replacement, or a successor version under the authority defined in this PRD.

This PRD does not prescribe tables, services, migrations, formula code, or implementation order. A future journey-complete slice must reconcile current roster, grade-event, curriculum-evaluation, lifecycle, transcript, authorization, UI, email, and test surfaces against this authority without restoring period-grade calculation, automatic sanctions, or external-institution policy.
## 13. Acceptance coverage

The future vertical implementation must prove:

- valid and invalid final-grade entry, including `4.00`, `5.00`, and `INC`;
- absence of period-grade calculation and released `P`;
- designated Faculty, view-only co-Faculty, replacement submitter, and externally arranged courses;
- grade window, overdue roster, and late authority;
- official enrollment changes invalidating a submitted roster;
- complete release, returned rows, and no partial release;
- INC release with the calculated one-year deadline, leap-date handling, amendment, `CompletionOpen`, `CompletionOverdue`, authorized extension or separate retake path, stale/concurrent action, open-result average withholding, overdue/retake no-credit exclusion, prerequisite/advising effects, and no automatic grade conversion;
- correction without a hard cutoff, append-only history, active-registration review, and issued-TOR supersession;
- initial release, INC resolution, and correction producing the same idempotent active-case impact review, including pending-prerequisite exclusion, later eligibility, and post-enrollment adverse correction outcomes;
- PE/NSTP exclusion, neutral term weighted average, fixed term/cumulative display labels, all-attempt cumulative GWA, retake satisfaction, no attempt limit, and no arithmetic averaging of term values;
- partially released `GradesNotComplete`, unresolved-INC pending, available, and no-included-unit `NotApplicable` states with no partial or zero fallback;
- curriculum evaluation, credits/equivalencies, shifts, bridging, and no double counting;
- tracked-only external competency evidence, **Not recorded**, `NotYetCompetent` followed by superseding `Competent`, authority-gated completion effect, and no grade/average/unit/prerequisite/finance/email/TOR default;
- factual curriculum position; `Allowed`, `AdvisingRequired`, `Blocked`, and `PendingDecision` effects; nonstandard Individually Advised placement; and proof that failed-unit percentages never create sanctions;
- leave, withdrawal, transfer out, reactivation, and persistent portal history;
- full curriculum evaluation, failed/dropped final-term course, actual external institutional result and one authorized Record graduation action with optional recording reference/date;
- current, transferred/withdrawn and completed-Student TALA Standard TOR; truthful released `INC`, all attempts, no invented degree/unreleased grade, no GWA, external request date, 30-day due date, exact preview, issue, void, replacement, supersession, continuation pages and external physical-certification boundary;
- cross-role authorization, inaccessible-record behavior, email idempotency/failure, desktop/mobile, keyboard/screen-reader, stale-record, and concurrency behavior; and
- later DB-backed verification only against `test_tala_db`.

### 13.1 Realistic demonstration data

Use the coordinated 47-Student BM/IT/THM institution and its published classes, Registration Cases, and official roster membership for synthetic AY 2026–2027 records; never use real Student data:

- one official class with a designated Faculty submitter, one view-only co-Faculty member, and three officially enrolled Students;
- one passing result, one `5.00`, one `INC` resolved before its calculated deadline, one overdue `INC`, and one overdue deadline amended to a future date;
- one returned roster row and consolidated Registrar explanation;
- one later released INC completion and one separately authorized grade correction;
- one unreleased prerequisite whose dependent course is excluded, one later satisfying release handled through ordinary Adjustment, one adverse correction after Official Enrollment while Adjustment is open, and one post-closure case with and without late-adjustment authority;
- one nonstandard curriculum position producing `AdvisingRequired` and one separate authority-backed decision producing a recorded effect;
- one final-term Student whose curriculum evaluation or actual external institutional result is outstanding;
- one completed former Student with an issued, later superseded TOR snapshot and one non-graduated current or transferred Student requesting a TOR with releasable history;
- official Special Term roster membership sourced from Clinic 4 `REG-2026-ST-001` under Clinic 3 `TERM-2026-ST`;
- coordinated `TERM-2026-ST` results for `CLS-ITE3-ST-A` (`1.75`) and `CLS-IT201-ST-R` (`2.50`), with the first class released while the second remains unreleased;
- prior cumulative evidence of 90 included units and 180 weighted grade points, producing Special Term `2.13` and cumulative `2.01` after both classes release;
- the earlier `IT201` `5.00` attempt retained in cumulative history while the passing retake satisfies the curriculum requirement; and
- `EXT-COMP-CSS-NCII`, one tracked-only synthetic external-competency requirement; `EXT-RES-CSS-001` `NotYetCompetent` followed by `EXT-RES-CSS-002` `Competent`; one missing tracked-only result that does not block completion; and hypothetical authority-backed `EXT-COMP-WEB-NCIII-REQ`, whose missing result keeps completion pending without establishing Servitech policy.

### 13.2 Browser acceptance walkthrough

1. As designated Faculty, open the official roster, enter the three controlled final results, and submit the complete roster; confirm that the view-only co-Faculty member cannot edit or submit.
2. As Registrar, return one specified row with one explanation; confirm that no official grade is released.
3. As Faculty, correct the returned row and resubmit; as Registrar, release the whole roster atomically.
4. As each Student, confirm that every released `INC` shows its calculated one-year inclusive deadline, responsible Registrar office, `CompletionOpen`, and an explicitly pending academic average.
5. Confirm the applicable INC deadline and any genuine authorized extension through retained source safeguards/history; stale concurrent actions record nothing. Further amendment UI and replacement-deadline email demonstration is deferred and is not a required walkthrough step.
6. Record and release one INC completion before its deadline; confirm transactional revalidation, recalculated term/cumulative academic projections and curriculum evaluation, and history without overwriting the original `INC`.
7. Pass the inclusive deadline for another `INC`; confirm **Completion overdue**, unchanged historical mark, no overdue email, a visibly disabled Faculty completion action with its deadline and Registrar recovery path, and clear no-credit/retake guidance. Verify the explicit nonnumeric exclusion and recalculated average readiness. Release a satisfying retake and confirm that its curriculum requirement and dependent courses become satisfied without changing the original INC. Append an authorized future extension on a different unsatisfied INC and confirm reopened completion and pending average readiness without erasing the overdue interval.
8. Record an authorized correction; confirm append-only history, recalculated projections, and the same idempotent Registrar review used by initial release and INC resolution on any affected active Clinic 4 Registration Case.
9. Record one actual authority-backed academic/lifecycle decision and verify that Student, Registrar, Academic Head, and Clinic 4 receive only their authorized projections; a failed result without such authority produces advising rather than an automatic sanction.
10. Review the full curriculum evaluation and actual external institutional result, then use the single authorized Record graduation action with optional recording reference/date; confirm the immutable degree and `Completed` history. A historical INC with a satisfying released retake or exact approved credit does not block it.
11. Generate an exact TALA Standard TOR preview for an authorized non-graduated Student and the completed former Student; satisfy Clinic 6 OUTPUT-scoped restriction source and signatory inputs, then issue it through the authorized path; further replacement UI demonstration is deferred, preserving void/replacement/supersession history. Confirm continuation-page identity, monochrome output, immutable references, no Student self-issue, no partial artifact on failure, and no claim that unsigned output is CAV-ready.
12. Generate the A4 portrait Unofficial Student Record from Student Academics; confirm the immutable as-of context, chronological released results, explicit incomplete/not-applicable averages, curriculum/unit summary, repeated identity/headings, monochrome output, unofficial label on every page, and no partial artifact on failure. Repeat the core Faculty, Registrar, Student, unofficial-record, and TOR views at narrow width and by keyboard, including completion-open/overdue/amended, filtered-empty, inaccessible, stale, validation, concurrency, and mail-failure recovery states.
13. For `TERM-2026-ST`, release `CLS-ITE3-ST-A` while `CLS-IT201-ST-R` remains unreleased; verify **Grades not complete**, no partial term value, and the prior cumulative **Through [term]** value.
14. Release `CLS-IT201-ST-R`; verify the `2.13` term weighted average, `2.01` cumulative GWA from the full attempt/unit history, curriculum satisfaction by the retake, and retention of the earlier `5.00` attempt. Repeat the Student projection at 360/390 pixels and Staff detail at 1366 pixels using the fixed Term weighted average and Cumulative GWA wording.
15. As Registrar, attempt to record an external competency result without an active authorized requirement or current evidence and confirm that nothing posts. Record `EXT-RES-CSS-001`, then the superseding `EXT-RES-CSS-002`; verify the safe result and history in Student Academics and Academic Oversight, that a missing tracked-only result says **Not recorded**, and that no grade, average, unit, prerequisite, finance, email, or standard-TOR effect appears. Open the hypothetical authority-backed `EXT-COMP-WEB-NCIII-REQ` state and confirm that its missing result alone keeps completion pending while making no claim that Servitech has adopted that requirement.
16. For an active next-Term Registration Case, keep the dependent course excluded while its prerequisite is unreleased, then release a satisfying result. Prove that eligibility changes without an automatic add and that ordinary Adjustment rechecks confirmation, capacity, schedule, load, and Finance. Separately apply an adverse grade correction after Official Enrollment and prove that one review opens; open Adjustment uses the guarded change path, closed Adjustment requires exact late authority, and absence of authority preserves enrollment/COR and names the next path. Duplicate events, failed email, stale Finance, capacity conflict, and retry never create a second review or partial mutation.
17. From a selected official roster, verify retained print access for designated Faculty, view-only assigned co-Faculty and authorized Registrar, with unrelated Faculty denied; current membership, A4 landscape, repeated identity/headings, operational-reference/as-of labels, no grade/contact/finance data and no partial artifact for empty/stale/inaccessible/failure states. Verify the Class Roster CSV's selected-class preview, clear fixed column wording, current source and safe empty/stale/failure behavior; preserve formula safety and access/history. This membership-output work does not expand grade-entry or release composition ownership.

### 13.3 Authority-hardening control matrix

| Area or action | Actor and authorization | Validation/readiness | Confirmation, history, and limits | Failure/correction behavior |
|---|---|---|---|---|
| Current Class Roster print and contextual CSV | Assigned Faculty with roster-view access or authorized Registrar; authorization rechecked for the selected Class Offering and every row | Current Clinic 4 official membership; exact Term/Class Offering; nonempty source; fixed columns and ordering | One-class operational extract only; fixed role-derived purpose and output-access evidence; no grades, contact, finance, column chooser, alternate format, bulk selection, or official-output event | Empty roster offers no action. Stale, changed, inaccessible, or failed source creates no partial artifact; refresh/retry re-reads current membership and never sends email |
| Grade-row Draft and complete-class submission (`GradeRoster`) | Assigned designated Faculty; Registrar may return but not author the Faculty result | Every official class-list row has one allowed result; numeric grades use the accepted increments; `INC` requires a completion note; no unassigned or duplicate learner; current class list/window/source; late submission requires recorded authority | Draft may be edited; submitted/released results cannot be deleted. **Submit class grades** shows class, term, row count, unresolved warnings, and that Registrar review follows. No partial submission or arbitrary attempt cap | Invalid/stale/concurrent submission posts nothing and preserves safe row input. A returned class list reopens only named rows with one consolidated Registrar explanation |
| Roster release/return | Registrar with release authority | Complete submitted roster, current source, all row findings resolved, no stale successor | **Release roster** shows every row, effective result, Student/curriculum effects, email event, immutability, and audit. Return names rows and requires a 10–1,000-character reason. No partial release | Concurrent change blocks the whole action. Release is atomic; duplicate execution is idempotent. Later change uses grade correction |
| Released-result active-case impact | TALA derives from an initial release, INC resolution, or correction; Registrar owns any Clinic 4 action | Exact result/event, prerequisite/curriculum versions, active Registration Case/course, and pre/post-finalization state | Student/Registrar see source, affected course, owner, and next action; no grade value appears in mail and no new navigation/workflow aggregate is created | Duplicate/stale delivery creates no second review. Newly eligible courses require ordinary Adjustment; invalid pre-finalization facts become stale; Official Enrollment remains until an authorized guarded change |
| Released-grade correction | Registrar records an externally authorized decision | Current released result/version, changed final result and reason; authenticated Registrar/time, affected averages/curriculum/enrollment/output facts | **Record grade correction** creates one successor; no numeric lifetime cap, deletion, or edit-in-place | Conflict posts nothing. Affected active Registration Cases enter review; issued transcript snapshots remain immutable/superseded |
| `INC` completion | Faculty supplies authorized completion result; Registrar releases | Current unresolved `INC`, completion note/history, roster identity, current deadline/version, and applicable correction/release authority | **Release INC completion** shows result and recalculation effects; no arbitrary attempt cap | Transactional revalidation ensures only one successor. A stale deadline amendment or result action records nothing |
| INC deadline and amendment | System derives one year from Term end; Registrar may amend with authority | Original Term end, inclusive Asia/Manila calculation, current unresolved source/version; amendment records prior/new date, reason, authenticated Registrar and recording time; no external approval-reference/date columns | **Change INC deadline** shows the current/new deadline, resulting open/overdue state, email, and append-only consequence | Deadline passage derives `CompletionOverdue` but never a grade/email. Ordinary completion closes until a valid future extension reopens it; otherwise the original `INC` remains no-credit and the Student retakes the course |
| External competency result | Registrar records verified external evidence | Active Curriculum Version requirement; result/date/source; predecessor for reassessment; optional NC/COC fields valid when present | **Record verified external result** states tracked-only or authority-backed completion effect; successor preserves attempts; no delete or email | Missing/stale/conflicting evidence posts nothing. `TrackedOnly` absence is **Not recorded**, not failed |
| Lifecycle event | Registrar records externally authorized leave, withdrawal, transfer, reactivation, shift, completion, or correction | Current lifecycle, authority/effective date, non-overlap, source records, affected registration/access projections | Consequential transition uses a named confirmation with resulting lifecycle and downstream effects; events are append-only | Conflicting sources or an attempt to rewrite history are rejected. Registrar may record a past-effective external result/correction now with actual authority, effective date, recording time and predecessor/impact evidence; the successor preserves earlier events and snapshots. Current projections revalidate, while any enrollment, grade or money change uses its owning authorized action |
| Curriculum evaluation and Record graduation | Student views readiness and external office guidance; Registrar records externally approved conferral or an attributable correction | Current curriculum/results, required external outcomes and conferral authority; one current recorded graduation result for the completion scope; reference/date optional in the recording form | **Record graduation** shows degree, effective date, source authority, lifecycle, outputs and immutability | Missing sources explain the exact outstanding requirement or external authority. Duplicate/stale actions record nothing; corrections preserve earlier events and existing historical application evidence |
| TOR request, preview and issuance; further replacement UI deferred | Registrar; Clinic 6 supplies any applicable read-only OUTPUT-scoped restriction | Authorized current or former Student, verified identity, releasable exact academic snapshot, request reference, current OUTPUT-scoped restriction source, TALA Standard TOR version, signatory data, successful rendering; completion/conferral included only when recorded | Preview creates no issue. Issue/void/replace each require consequence-specific confirmation. Reissue has no arbitrary cap but every version needs reason/authority | Output failure creates no partial artifact or event. Missing operational input names the owner; physical signature/seal/delivery/CAV remain external |

Shared validation primitives, stale/conflict behavior, critical-action audit fields, responsive states, and deletion rules come from baseline Section 11.4. All released academic, lifecycle, completion, and transcript records are append-only. The 30-day official-document duty remains sourced from BP 232; request intake, physical signatures, seals, claiming, delivery, and CAV remain institution-owned.
## 14. External Boundaries

Registrar issues the applicable versioned TALA Standard TOR after the exact source, applicable OUTPUT-scoped restriction, signatory, and rendering checks pass. Institutional owners handle physical signing, sealing, claiming, delivery, courier, CAV, diploma, ceremony, and privacy/records disposal outside TALA. TALA retains the authorized academic outcomes, immutable issued snapshots, and attributable correction history.
## 15. Assumptions

- TALA targets a normally recognized and authorized Philippine college.
- The final-grade vocabulary comes from the supplied Servitech workbook.
- `PE`/`NSTP` (CWTS/LTS/ROTC) and `NON_CREDIT` / Bridging exclusion—alongside `ORDINARY` and `TESDA_COMPETENCY` inclusion—in both academic-average projections is client-confirmed Servitech policy.
- The supplied Servitech evidence does not establish an INC deadline or automatic lapse rule. TALA therefore adopts the bounded one-year deadline and the official PUP Graduate School's retake-or-no-credit consequence as a qualified project default, while rejecting PUP-specific automatic conversion or enrollment sanctions.
- No other institution's academic-progress thresholds, sanctions, terminology, or load rules govern Servitech. TALA records factual curriculum effects and only an actual authorized institutional decision may block enrollment.
- External institutional decisions are recorded rather than recreated as multi-step approval systems.


#### November 2 — accepted Completion & TOR workflow consolidation

The owner selected corrected concept 3. One native **Work** select switches between Transcript requests and Graduation review; there is no nested tab cluster. Registrar request/list/history deep links return to the contextual request desk, preserving request identity. Accounting retains its separately authorized restriction surface. Ten requests per server page, selected identity, unchanged received/due dates, restrictions, document review and visible chronological issuance history form one connected journey. Native action dialogs must render on both custom and native-table branches.

Graduation review evaluates the selected student, rather than every collection row, and makes missing-source recovery explicit without fabricating zero progress. Record graduation and Correct graduation record are contextual native actions. A correction requires the actual corrected degree and reason, preserves an unavailable external graduation date, records actor/time, creates a successor, and supersedes affected TOR snapshots. A paper approval reference is not mandatory. An honor still requires its specific school-confirmed authority under the existing honor rule. A competing correction to an already superseded result is rejected; identical replay is idempotent.

Research informing this bounded decision: BP 232 Section 9(5) supplies the request clock, not a mandate to retype a paper reference or seal-placement instruction; NPC proportionality supports collecting only task-relevant facts. The shared signatory setting and fixed seal area are product simplifications, not claims about an unverified school signatory. Framework behavior follows installed Filament 5.9 / Livewire 4 action rendering; PDF.js remains the existing uploaded-document viewer and is not misrepresented as TOR generation.


Void and replacement keep consequence-specific confirmation, a required reason, authenticated Registrar authority/time, reviewed replacement source and immutable predecessors. A typed paper authority reference is optional at the service boundary and omitted from the ordinary form: an external signature or document is handled by the school, not fabricated in TALA. Historical external references remain retained. This applies the same attributable-action rule as ordinary issuance and graduation correction; it does not grant another role issuance authority.


V2 paper source rule: a generic `prior_identifier` does not establish a prior school or approved credit, and an intake row creation timestamp does not establish the actual admission date. Neither is printed as those facts on new v2 documents. Approved credits remain attributed in the academic rows; additional prior-school/admission facts need their verified owning source. Previously issued versions keep their stored historical content.


Supersession recovery stays in the same request: an updated source may produce a new issued version once no current valid snapshot remains and the Registrar reviews the updated document. Voided predecessors use the explicit replacement path. A completed preview cannot enable a fresh issuance/replacement button; service idempotency remains available for a genuine replay. Original request/due dates and all earlier versions remain intact.
