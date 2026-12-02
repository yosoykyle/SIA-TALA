<?php

namespace Tests\Feature;

use App\Actions\Admissions\AdmissionPaperChecklist;
use App\Actions\Admissions\AdmissionReviewGuard;
use App\Actions\Admissions\RecordAdmissionDecision;
use App\Actions\Admissions\RecordAdmissionOutcome;
use App\Filament\Applicant\Pages\Requirements;
use App\Filament\Resources\AdmissionApplications\Pages\ListAdmissionApplications;
use App\Filament\Resources\AdmissionApplications\Pages\ViewAdmissionApplication;
use App\Models\AdmissionApplication;
use App\Models\AdmissionCycle;
use App\Models\AdmissionDecision;
use App\Models\AdmissionRequirement;
use App\Models\AdmissionRequirementSet;
use App\Models\ApplicationSubmissionVersion;
use App\Models\DocumentEvidence;
use App\Models\Enrollment;
use App\Models\OfficialCredentialResult;
use App\Models\PreliminaryEvidenceReview;
use App\Models\RegistrarEnrollmentClearance;
use App\Models\StudentProfile;
use App\Models\Term;
use App\Models\User;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Mail;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class WaveB2AdmissionsWorkflowFixesTest extends TestCase
{
    use DatabaseTransactions;

    protected function setUp(): void
    {
        parent::setUp();
        Role::findOrCreate('applicant', 'web');
        Role::findOrCreate(User::StaffRoleRegistrar, 'web')
            ->givePermissionTo(Permission::findOrCreate('approve-documents', 'web'));
        Mail::fake();
    }

    public function test_not_admitted_decision_is_final_and_cannot_be_superseded_even_with_reference(): void
    {
        [$application, $registrar] = $this->applicationFixture();

        $notAdmitted = app(RecordAdmissionDecision::class)->execute(
            $application,
            $registrar,
            AdmissionDecision::DecisionNotAdmitted,
            'Submitted documents do not match the current curriculum',
            null,
            'Your submitted documents do not match the current curriculum.',
        );

        $eventCount = $application->events()->count();

        try {
            app(RecordAdmissionDecision::class)->execute(
                $application->fresh(),
                $registrar,
                AdmissionDecision::DecisionAdmitted,
                'Attempted reversal',
                'BOARD-OVERRIDE-2026-01',
                'Attempted reversal explanation.',
                expectedCurrentDecisionId: $notAdmitted->id,
                expectedSubmissionVersionId: $application->current_submission_version_id,
            );
            $this->fail('NotAdmitted must be final and cannot be superseded.');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey('application_state', $exception->errors());
        }

        try {
            app(RecordAdmissionOutcome::class)->execute(
                $application->fresh(),
                $registrar,
                AdmissionDecision::DecisionAdmitted,
                'Attempted outcome reversal',
                'BOARD-OVERRIDE-2026-02',
                'Attempted outcome reversal explanation.',
                expectedCurrentDecisionId: $notAdmitted->id,
                expectedSubmissionVersionId: $application->current_submission_version_id,
                papersConfirmed: false,
            );
            $this->fail('RecordAdmissionOutcome must also refuse superseding NotAdmitted.');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey('application_state', $exception->errors());
        }

        $this->assertSame(AdmissionApplication::StateNotAdmitted, $application->fresh()->application_state);
        $this->assertSame(1, $application->decisions()->count());
        $this->assertSame($eventCount, $application->events()->count());
    }

    public function test_ui_exposes_replace_decision_on_admitted_until_superseded_or_officially_enrolled(): void
    {
        [$application, $registrar] = $this->applicationFixture();
        $initial = app(RecordAdmissionDecision::class)->execute(
            $application,
            $registrar,
            AdmissionDecision::DecisionAdmitted,
            'Recorded in error',
            null,
            'Initial admitted notice.',
        );

        Filament::setCurrentPanel(Filament::getPanel('admin'));

        $admittedPage = Livewire::actingAs($registrar)->test(ViewAdmissionApplication::class, ['record' => $application->id]);
        $admittedPage->assertActionVisible('reviewApplication')
            ->assertSee('Replace decision');

        $screeningStep = $admittedPage->instance()->processEvaluation()[0];
        $this->assertSame('reviewApplication', $screeningStep['action']);
        $this->assertSame('Replace decision', $screeningStep['action_label']);
        $this->assertTrue($screeningStep['persistent_action']);

        // Missing separate approval reference is rejected on the form.
        $admittedPage->callAction('reviewApplication', data: [
            'decision' => AdmissionDecision::DecisionNotAdmitted,
            'reason' => 'Erroneous admission corrected upon audit',
            'applicant_explanation' => 'Your application result has been corrected to Not admitted. Contact Admissions for details.',
        ])->assertHasActionErrors(['authority_reference' => 'required']);

        // Valid replacement supersedes the erroneous Admitted decision with NotAdmitted.
        $admittedPage->setActionData([
            'decision' => AdmissionDecision::DecisionNotAdmitted,
            'reason' => 'Erroneous admission corrected upon audit',
            'applicant_explanation' => 'Your application result has been corrected to Not admitted. Contact Admissions for details.',
            'authority_reference' => 'REG-ERR-2026-09',
        ])->callMountedAction()->assertHasNoActionErrors();

        $application->refresh();
        $this->assertSame(AdmissionApplication::StateNotAdmitted, $application->application_state);
        $this->assertSame(2, $application->decisions()->count());
        $current = $application->decisions()->whereDoesntHave('successor')->firstOrFail();
        $this->assertSame($initial->id, $current->supersedes_admission_decision_id);
        $this->assertSame('REG-ERR-2026-09', $current->authority_reference);

        // Once NotAdmitted, Replace decision is no longer offered.
        Livewire::actingAs($registrar)->test(ViewAdmissionApplication::class, ['record' => $application->id])
            ->assertActionHidden('reviewApplication')
            ->assertDontSee('Replace decision');
    }

    public function test_replace_decision_is_hidden_once_officially_enrolled_or_closed(): void
    {
        [$enrolledApp, $registrar] = $this->applicationFixture();
        app(RecordAdmissionDecision::class)->execute(
            $enrolledApp,
            $registrar,
            AdmissionDecision::DecisionAdmitted,
            'Admitted',
            null,
            'Admitted.',
        );
        $student = StudentProfile::factory()->create(['user_id' => $enrolledApp->user_id]);
        Enrollment::factory()->create([
            'admission_application_id' => $enrolledApp->id,
            'student_profile_id' => $student->id,
            'credential_user_id' => $enrolledApp->user_id,
            'canonical_outcome' => Enrollment::OutcomeOfficiallyEnrolled,
            'officially_enrolled_at' => now(),
        ]);

        Filament::setCurrentPanel(Filament::getPanel('admin'));

        $enrolledPage = Livewire::actingAs($registrar)->test(ViewAdmissionApplication::class, ['record' => $enrolledApp->id]);
        $enrolledPage->assertActionHidden('reviewApplication');
        $this->assertNull($enrolledPage->instance()->processEvaluation()[0]['action']);

        [$closedApp, $registrar2] = $this->applicationFixture();
        app(RecordAdmissionDecision::class)->execute(
            $closedApp,
            $registrar2,
            AdmissionDecision::DecisionAdmitted,
            'Admitted before close',
            null,
            'Admitted.',
        );
        $closedApp->admissionCycle->update(['period_ends_at' => now()->subMinute()]);

        $closedPage = Livewire::actingAs($registrar2)->test(ViewAdmissionApplication::class, ['record' => $closedApp->id]);
        $closedPage->assertActionHidden('reviewApplication');
        $this->assertNull($closedPage->instance()->processEvaluation()[0]['action']);
    }

    public function test_withdraw_action_is_hidden_on_not_admitted_and_visible_on_withdrawable_states(): void
    {
        Filament::setCurrentPanel(Filament::getPanel('admin'));

        [$submitted, $registrar] = $this->applicationFixture();
        Livewire::actingAs($registrar)->test(ViewAdmissionApplication::class, ['record' => $submitted->id])
            ->assertActionVisible('withdraw');

        $submitted->forceFill(['application_state' => AdmissionApplication::StateActionNeeded])->save();
        Livewire::actingAs($registrar)->test(ViewAdmissionApplication::class, ['record' => $submitted->id])
            ->assertActionVisible('withdraw');

        $submitted->forceFill(['application_state' => AdmissionApplication::StateSubmitted])->save();
        app(RecordAdmissionDecision::class)->execute(
            $submitted->fresh(),
            $registrar,
            AdmissionDecision::DecisionAdmitted,
            'Admitted',
            null,
            'Admitted.',
        );
        Livewire::actingAs($registrar)->test(ViewAdmissionApplication::class, ['record' => $submitted->id])
            ->assertActionVisible('withdraw');

        [$notAdmitted, $registrar2] = $this->applicationFixture();
        app(RecordAdmissionDecision::class)->execute(
            $notAdmitted,
            $registrar2,
            AdmissionDecision::DecisionNotAdmitted,
            'Not eligible',
            null,
            'Not admitted.',
        );
        Livewire::actingAs($registrar2)->test(ViewAdmissionApplication::class, ['record' => $notAdmitted->id])
            ->assertActionHidden('withdraw');
    }

    public function test_expired_queue_context_is_preserved_in_breadcrumbs_and_acknowledgment_link(): void
    {
        [$application, $registrar] = $this->applicationFixture();
        app(RecordAdmissionDecision::class)->execute(
            $application,
            $registrar,
            AdmissionDecision::DecisionAdmitted,
            'Admitted',
            null,
            'Admitted.',
        );
        $application->admissionCycle->update([
            'requirements_due_at' => now()->subHour(),
            'period_ends_at' => now()->addWeek(),
        ]);

        Filament::setCurrentPanel(Filament::getPanel('admin'));

        $page = Livewire::actingAs($registrar)->test(ViewAdmissionApplication::class, [
            'record' => $application->id,
            'queue' => 'expired',
        ]);

        $this->assertSame('expired', $page->get('queue'));
        $this->assertSame('expired', $page->instance()->queueContext());

        $expectedQueueUrl = ListAdmissionApplications::getUrl(['tab' => 'expired']);
        $breadcrumbs = $page->instance()->getBreadcrumbs();
        $this->assertArrayHasKey($expectedQueueUrl, $breadcrumbs);
        $this->assertSame('Application queue', $breadcrumbs[$expectedQueueUrl]);

        $page->assertActionHasUrl('acknowledgment', route('admissions.application.acknowledgment', [
            'application' => $application,
            'version' => $application->currentSubmissionVersion,
            'queue' => 'expired',
        ]));

        parse_str((string) parse_url($expectedQueueUrl, PHP_URL_QUERY), $returnQuery);
        Livewire::withQueryParams($returnQuery)->actingAs($registrar)->test(ListAdmissionApplications::class)
            ->assertSet('activeTab', 'expired')
            ->assertCanSeeTableRecords([$application]);
    }

    public function test_admit_papers_confirmed_marks_required_on_site_papers_passed_without_contradicting_clearance(): void
    {
        [$application, $registrar, $onSiteRequired, $schoolToSchoolFollowUp] = $this->applicationFixture(withFollowUpPaper: true);

        Filament::setCurrentPanel(Filament::getPanel('admin'));

        Livewire::actingAs($registrar)->test(ViewAdmissionApplication::class, ['record' => $application->id])
            ->callAction('reviewApplication', data: [
                'decision' => AdmissionDecision::DecisionAdmitted,
                'papers_confirmed' => 1,
                'external_checks_confirmed' => true,
            ])
            ->assertHasNoActionErrors();

        $fresh = $application->fresh();
        $this->assertSame(AdmissionApplication::StateAdmitted, $fresh->application_state);
        $this->assertSame(
            RegistrarEnrollmentClearance::ResultCleared,
            $fresh->enrollmentClearances()->whereDoesntHave('successor')->value('result'),
        );
        $this->assertSame(
            OfficialCredentialResult::ResultVerified,
            $fresh->credentialResults()
                ->where('admission_requirement_id', $onSiteRequired->id)
                ->whereDoesntHave('successor')
                ->value('result'),
        );
        $this->assertFalse(
            $fresh->credentialResults()
                ->where('admission_requirement_id', $schoolToSchoolFollowUp->id)
                ->exists(),
            'Post-enrollment follow-up papers stay To be followed until received.',
        );

        // Applicant Requirements immediately reflects Passed on-site rather than To be followed.
        $onSiteItems = collect(app(Requirements::class)->onSiteItems($fresh))->keyBy('requirement_id');
        $this->assertSame('Passed on-site', $onSiteItems[$onSiteRequired->id]['state']);
        $this->assertSame('success', $onSiteItems[$onSiteRequired->id]['color']);

        // Registrar checklist marks the required on-site paper as Passed and leaves only post-enrollment follow-up.
        $checklist = app(AdmissionPaperChecklist::class);
        $this->assertSame([$schoolToSchoolFollowUp->label], $checklist->followed($fresh));
    }

    public function test_admit_papers_confirmed_without_follow_up_papers_leaves_nothing_to_be_followed(): void
    {
        [$application, $registrar, $onSiteRequired] = $this->applicationFixture(withFollowUpPaper: false);

        Filament::setCurrentPanel(Filament::getPanel('admin'));

        Livewire::actingAs($registrar)->test(ViewAdmissionApplication::class, ['record' => $application->id])
            ->callAction('reviewApplication', data: [
                'decision' => AdmissionDecision::DecisionAdmitted,
                'papers_confirmed' => 1,
                'external_checks_confirmed' => true,
            ])
            ->assertHasNoActionErrors();

        $fresh = $application->fresh();
        $page = Livewire::actingAs($registrar)->test(ViewAdmissionApplication::class, ['record' => $fresh->id])
            ->assertActionHidden('updateFollowedPapers');

        $clearanceSummary = $page->instance()->processEvaluation()[1]['summary'];
        $this->assertStringNotContainsString('To be followed', $clearanceSummary);
        $this->assertSame([], app(AdmissionPaperChecklist::class)->followed($fresh));
        $this->assertSame('Passed on-site', app(Requirements::class)->onSiteItems($fresh)[0]['state']);
        $this->assertSame(
            OfficialCredentialResult::ResultVerified,
            $fresh->credentialResults()->where('admission_requirement_id', $onSiteRequired->id)->whereDoesntHave('successor')->value('result'),
        );
    }

    /** @return array{AdmissionApplication, User, AdmissionRequirement, AdmissionRequirement|null} */
    private function applicationFixture(bool $withFollowUpPaper = false): array
    {
        $registrar = User::factory()->create(['status' => User::StatusActive]);
        $registrar->assignRole(User::StaffRoleRegistrar);
        $term = Term::query()->first() ?? Term::factory()->create();
        $cycle = AdmissionCycle::factory()->published()->create([
            'term_id' => $term->id,
            'opens_at' => now()->subDay(),
            'closes_at' => now()->addDay(),
            'correction_closes_at' => now()->addDays(2),
            'period_ends_at' => now()->addMonth(),
        ]);
        $application = AdmissionApplication::factory()->submitted()->create([
            'admission_cycle_id' => $cycle->id,
            'term_id' => $term->id,
        ]);
        $application->user->assignRole('applicant');
        $set = AdmissionRequirementSet::factory()->create([
            'admission_cycle_id' => $cycle->id,
            'application_path' => $application->application_path,
        ]);
        $onSiteRequired = AdmissionRequirement::factory()->create([
            'admission_requirement_set_id' => $set->id,
            'label' => 'Form 138 or equivalent',
            'requires_preliminary_evidence' => true,
            'official_submission_method' => AdmissionRequirement::SubmissionInPerson,
            'due_stage' => AdmissionRequirement::DueEnrollmentReadiness,
            'display_order' => 10,
        ]);
        $followUp = null;
        if ($withFollowUpPaper) {
            $followUp = AdmissionRequirement::factory()->create([
                'admission_requirement_set_id' => $set->id,
                'label' => 'Form 137 official school record',
                'requires_preliminary_evidence' => false,
                'official_submission_method' => AdmissionRequirement::SubmissionSchoolToSchool,
                'due_stage' => AdmissionRequirement::DuePostEnrollmentFollowUp,
                'display_order' => 20,
            ]);
        }
        $set->update([
            'state' => AdmissionRequirementSet::StatePublished,
            'effective_at' => now(),
            'published_at' => now(),
            'published_by' => $registrar->id,
        ]);
        $version = ApplicationSubmissionVersion::factory()->create([
            'admission_application_id' => $application->id,
            'admission_requirement_set_id' => $set->id,
            'submitted_by' => $application->user_id,
        ]);
        $application->update(['current_submission_version_id' => $version->id]);
        $evidence = DocumentEvidence::factory()->canonical($application, $onSiteRequired, $version)->create();
        PreliminaryEvidenceReview::factory()->create([
            'document_evidence_id' => $evidence->id,
            'result' => PreliminaryEvidenceReview::ResultAccepted,
            'reviewed_by' => $registrar->id,
        ]);

        app(AdmissionReviewGuard::class)->start($application->fresh(), $registrar, $application->current_submission_version_id);

        return [$application->fresh(), $registrar, $onSiteRequired, $followUp];
    }
}
