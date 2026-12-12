<?php

namespace Tests\Feature;

use App\Actions\Enrollment\PlaceRegistrationProposal;
use App\Actions\Enrollment\PrepareRegistrationProposal;
use App\Actions\Finance\AccountingDisplay;
use App\Actions\StudentLifecycle\LifecycleAccountingReview;
use App\Actions\StudentLifecycle\LifecycleFinanceAction;
use App\Actions\StudentLifecycle\RecordLifecycleAccountingReview;
use App\Filament\Pages\PaymentChannels;
use App\Filament\Resources\Enrollments\EnrollmentResource;
use App\Filament\Resources\Enrollments\Pages\ListEnrollments;
use App\Filament\Resources\Enrollments\Pages\ViewEnrollment;
use App\Filament\Resources\Enrollments\Tables\StudentAccountsTable;
use App\Filament\Resources\FeePlans\FeePlanResource;
use App\Filament\Resources\FeePlans\Pages\ListFeePlans;
use App\Filament\Resources\FeePlans\Pages\ViewFeePlan;
use App\Filament\Resources\StudentLifecycleChanges\Pages\ListStudentLifecycleChanges;
use App\Models\Assessment;
use App\Models\AssessmentObligation;
use App\Models\CurriculumEntry;
use App\Models\Enrollment;
use App\Models\FeePlan;
use App\Models\Payment;
use App\Models\PaymentEvidenceVersion;
use App\Models\Program;
use App\Models\PublishedTimetableMeeting;
use App\Models\PublishedTimetableVersion;
use App\Models\RegistrationCaseEvent;
use App\Models\RegistrationProposalVersion;
use App\Models\Section;
use App\Models\StudentLifecycleChange;
use App\Models\StudentProfile;
use App\Models\Term;
use App\Models\TermAccount;
use App\Models\TermCalendarPackage;
use App\Models\TermCalendarWindow;
use App\Models\TermOffering;
use App\Models\User;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Livewire\Livewire;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class AccountingWorkspaceTest extends TestCase
{
    use DatabaseTransactions;

    protected function setUp(): void
    {
        parent::setUp();
        $this->assertSame('testing', app()->environment());
        $this->assertSame((string) env('TALA_TEST_DATABASE', 'test_tala_db'), DB::connection()->getDatabaseName());
        Filament::setCurrentPanel(Filament::getPanel('admin'));
    }

    public function test_table_search_and_legacy_account_link_redirect_to_dedicated_workspace(): void
    {
        $actor = $this->accounting();
        $first = Enrollment::factory()->create(['case_reference' => 'SYN-WORKSPACE-FIRST']);
        $second = Enrollment::factory()->create(['case_reference' => 'SYN-WORKSPACE-SECOND']);

        Livewire::actingAs($actor)->withQueryParams(['tab' => 'accounts', 'account' => $first->id, 'search' => 'SYN-WORKSPACE-'])
            ->test(ListEnrollments::class)
            ->assertRedirect(EnrollmentResource::getUrl('view', [
                'record' => $first->id,
                'from_tab' => 'accounts',
                'from_search' => 'SYN-WORKSPACE-',
            ]));

        $page = Livewire::actingAs($actor)->withQueryParams(['tab' => 'accounts', 'search' => 'SYN-WORKSPACE-'])
            ->test(ListEnrollments::class)
            ->assertDontSee('tala-record-workspace')
            ->assertDontSee('Student account section')
            ->assertCanSeeTableRecords([$first, $second]);

        $page->searchTable('SYN-WORKSPACE-FIRST')
            ->assertCanSeeTableRecords([$first])
            ->assertCanNotSeeTableRecords([$second]);
        $page->searchTable('SYN-WORKSPACE-NO-MATCH')->assertSee('No matching accounts');
        $page->call('clearAccountingFilters')
            ->assertSet('tableSearch', '')
            ->assertCanSeeTableRecords([$first, $second]);

        Livewire::actingAs($actor)->withQueryParams(['from_tab' => 'accounts', 'from_search' => 'SYN-WORKSPACE-'])
            ->test(ViewEnrollment::class, ['record' => $first->id])
            ->assertActionVisible('backToAccountingQueue')
            ->assertSee('Back to Student accounts')
            ->assertActionVisible('nextInAccountingQueue')
            ->assertSee('Next in queue');
    }

    public function test_dedicated_account_workspace_renders_single_page_sections_and_opens_audit_disclosure_from_history_url(): void
    {
        $actor = $this->accounting();
        $case = Enrollment::factory()->create();
        TermAccount::factory()->create(['enrollment_id' => $case->id]);

        Livewire::actingAs($actor)->withQueryParams(['tab' => 'accounts', 'account' => $case->id])
            ->test(ListEnrollments::class)
            ->assertRedirect(EnrollmentResource::getUrl('view', [
                'record' => $case->id,
                'from_tab' => 'accounts',
            ]));

        Livewire::actingAs($actor)
            ->test(ViewEnrollment::class, ['record' => $case->id])
            ->assertDontSee('Current work')
            ->assertSee('Charges and payment schedule')
            ->assertSee('Payments, coverage & receipts')
            ->assertSee('Audit & review history')
            ->assertSeeHtml('<section id="account-audit-disclosure" class="tala-task-surface accounting-section-card"')
            ->assertDontSeeHtml('<details id="account-audit-disclosure"');

        Livewire::actingAs($actor)->withQueryParams(['view' => 'history'])
            ->test(ViewEnrollment::class, ['record' => $case->id])
            ->assertSeeHtml('<section id="account-audit-disclosure" class="tala-task-surface accounting-section-card"');
    }

    public function test_view_enrollment_renders_verified_payment_once_with_human_verification_basis(): void
    {
        $actor = $this->accounting();
        $case = Enrollment::factory()->create();
        $account = TermAccount::factory()->create(['enrollment_id' => $case->id]);
        $assessment = Assessment::factory()->create([
            'enrollment_id' => $case->id,
            'term_account_id' => $account->id,
            'activated_by' => $actor->id,
        ]);
        AssessmentObligation::factory()->create([
            'assessment_id' => $assessment->id,
            'amount' => '2000.00',
            'required_for_enrollment' => true,
        ]);
        Payment::factory()->create([
            'term_account_id' => $account->id,
            'student_profile_id' => $case->student_profile_id,
            'term_id' => $case->term_id,
            'state' => Payment::StatePosted,
            'amount' => '2000.00',
            'channel' => 'cash',
            'provider_reference' => 'SYN-PAY-VIEW-UNIQUE-001',
            'or_number' => 'SYN-OR-VIEW-UNIQUE-001',
            'verified_by' => $actor->id,
            'verified_at' => now(),
            'verification_basis' => 'ManualConfirmation',
        ]);

        $this->assertSame('Manual confirmation', AccountingDisplay::verificationBasisLabel('ManualConfirmation'));
        $this->assertSame('Campus Cashier', AccountingDisplay::verificationBasisLabel('OnsiteCashier'));

        $page = Livewire::actingAs($actor)->test(ViewEnrollment::class, ['record' => $case->id])
            ->assertSee('Payments, coverage & receipts')
            ->assertSee('SYN-OR-VIEW-UNIQUE-001')
            ->assertSee('SYN-PAY-VIEW-UNIQUE-001')
            ->assertSee('Manual confirmation')
            ->assertSee('Open acknowledgment')
            ->assertSee('Export verified payments (Excel CSV)')
            ->assertDontSee('ManualConfirmation')
            ->assertDontSee('Payments and reversals');

        $this->assertSame(1, substr_count($page->html(), 'SYN-OR-VIEW-UNIQUE-001'));
    }

    public function test_paginated_accounts_table_and_next_in_queue_navigate_across_pages(): void
    {
        $actor = $this->accounting();
        $oldest = Enrollment::factory()->create(['case_reference' => 'SYN-PAGED-WORKSPACE-OLDEST', 'updated_at' => now()->subDay()]);
        $programId = $oldest->studentProfile->program_id;
        $curriculumVersionId = $oldest->studentProfile->curriculum_version_id;
        foreach (range(1, 30) as $index) {
            $studentProfile = StudentProfile::factory()->create([
                'program_id' => $programId,
                'curriculum_version_id' => $curriculumVersionId,
            ]);
            Enrollment::factory()->create([
                'student_profile_id' => $studentProfile->id,
                'term_id' => $oldest->term_id,
                'case_reference' => 'SYN-PAGED-WORKSPACE-'.$index,
            ]);
        }

        $page = Livewire::actingAs($actor)->withQueryParams(['tab' => 'accounts', 'search' => 'SYN-PAGED-WORKSPACE-'])
            ->test(ListEnrollments::class)
            ->assertCanNotSeeTableRecords([$oldest]);

        $page->call('gotoPage', 3, $page->instance()->getTablePaginationPageName())
            ->assertCanSeeTableRecords([$oldest]);

        Livewire::actingAs($actor)->withQueryParams(['from_tab' => 'accounts', 'from_search' => 'SYN-PAGED-WORKSPACE-'])
            ->test(ViewEnrollment::class, ['record' => $oldest->id])
            ->assertActionVisible('backToAccountingQueue')
            ->assertActionVisible('nextInAccountingQueue');
    }

    public function test_nested_review_reuses_the_guarded_dialog_and_cancels_without_recording_a_result(): void
    {
        $actor = $this->accounting();
        $case = Enrollment::factory()->create();
        $account = TermAccount::factory()->create(['enrollment_id' => $case->id]);
        $change = StudentLifecycleChange::factory()->create([
            'enrollment_id' => $case->id, 'student_profile_id' => $case->student_profile_id,
            'term_id' => $case->term_id, 'state' => StudentLifecycleChange::StateApplied,
        ]);
        app(LifecycleFinanceAction::class)->execute($change, $actor);
        $review = app(LifecycleAccountingReview::class)->forEnrollment($case)->firstOrFail();

        Livewire::actingAs($actor)->test(ViewEnrollment::class, ['record' => $case->id])
            ->assertSee('Review student status changes')->assertSee('Charges and payment schedule')
            ->mountAction('recordLifecycleReview', ['review' => $review->id])
            ->assertSchemaStateSet(['outcome' => null], 'mountedActionSchema0')
            ->unmountAction()->assertHasNoActionErrors();
        $this->assertSame(0, $review->lifecycleReviewResults()->count());
        $this->assertSame(TermAccount::StateOpen, $account->fresh()->state);
    }

    public function test_source_breadcrumbs_are_available_before_the_table_boots_and_return_to_the_account_workspace(): void
    {
        $actor = $this->accounting();
        $case = Enrollment::factory()->create();
        $change = StudentLifecycleChange::factory()->create([
            'enrollment_id' => $case->id, 'student_profile_id' => $case->student_profile_id,
            'term_id' => $case->term_id, 'state' => StudentLifecycleChange::StateApplied,
        ]);
        $this->actingAs($actor);
        $source = new ListStudentLifecycleChanges;
        $source->accountingEnrollmentId = $case->id;
        $source->selectedChangeId = $change->id;

        $this->assertSame(EnrollmentResource::getUrl('index', ['tab' => 'student_changes', 'account' => $case->id, 'view' => 'changes']), $source->accountingReturnUrl());
        $this->assertContains($case->credentialUser->getFilamentName(), $source->getBreadcrumbs());
        $this->assertContains('Original student change', $source->getBreadcrumbs());
        $source->selectedChangeId = StudentLifecycleChange::factory()->create()->id;
        $this->assertNull($source->accountingReturnUrl());
    }

    public function test_history_keeps_the_selected_proof_and_ignores_a_foreign_url_source(): void
    {
        $actor = $this->accounting();
        $case = Enrollment::factory()->create();
        $account = TermAccount::factory()->create(['enrollment_id' => $case->id]);
        $proof = PaymentEvidenceVersion::factory()->create(['term_account_id' => $account->id]);
        $foreign = PaymentEvidenceVersion::factory()->create(['original_name' => 'FOREIGN-PRIVATE-RECEIPT.png']);

        $page = Livewire::actingAs($actor)->withQueryParams([
            'from_tab' => 'payment_proof',
            'view' => 'history',
            'proof' => $proof->id,
        ])->test(ViewEnrollment::class, ['record' => $case->id])
            ->assertSee('Account history')->assertSee('Receipts submitted')->assertSee('No verified payments recorded.')
            ->assertDontSee('Export verified payments')->assertDontSee('FOREIGN-PRIVATE-RECEIPT.png');
        $this->assertSame($proof->id, $page->instance()->paymentProofId);
        $this->assertSame(EnrollmentResource::getUrl('view', [
            'record' => $case->id, 'from_tab' => 'payment_proof', 'proof' => $proof->id, 'view' => 'work',
        ]), $page->instance()->enrollmentUrl(['view' => 'work']));

        Livewire::actingAs($actor)->withQueryParams([
            'from_tab' => 'payment_proof',
            'view' => 'history',
            'proof' => $foreign->id,
        ])->test(ViewEnrollment::class, ['record' => $case->id])
            ->assertDontSee('FOREIGN-PRIVATE-RECEIPT.png');
    }

    public function test_an_empty_account_history_omits_absent_categories_and_export_controls(): void
    {
        $actor = $this->accounting();
        $case = Enrollment::factory()->create();
        TermAccount::factory()->create(['enrollment_id' => $case->id]);

        $page = Livewire::actingAs($actor)->withQueryParams(['view' => 'history'])
            ->test(ViewEnrollment::class, ['record' => $case->id])
            ->assertSee('No account history yet')->assertDontSee('Receipts submitted')
            ->assertDontSee('Assessed charges')->assertDontSee('Export verified payments')->assertDontSee('Corrections');

        $this->assertSame([], $page->instance()->accountingHistoryGroups());
    }

    public function test_accounts_tab_auto_selects_active_term_without_gate_and_preserves_explicit_scopes(): void
    {
        $actor = $this->accounting();
        $olderTerm = Term::factory()->create(['state' => Term::StateClosed, 'label' => 'SYN Gate Older Term', 'starts_on' => now()->subYear()]);
        $activeTerm = Term::factory()->create(['state' => Term::StateActive, 'label' => 'SYN Gate Active Term', 'starts_on' => now()]);
        $olderCase = Enrollment::factory()->create(['term_id' => $olderTerm->id, 'case_reference' => 'SYN-GATE-OLDER']);
        $activeCase = Enrollment::factory()->create(['term_id' => $activeTerm->id, 'case_reference' => 'SYN-GATE-ACTIVE']);
        $proofAccount = TermAccount::factory()->create(['enrollment_id' => $olderCase->id, 'credential_user_id' => $olderCase->credential_user_id, 'term_id' => $olderTerm->id]);
        PaymentEvidenceVersion::factory()->create(['term_account_id' => $proofAccount->id, 'state' => PaymentEvidenceVersion::StateSubmitted]);
        $change = StudentLifecycleChange::factory()->create([
            'enrollment_id' => $olderCase->id,
            'student_profile_id' => $olderCase->student_profile_id,
            'term_id' => $olderTerm->id,
            'state' => StudentLifecycleChange::StateApplied,
        ]);
        app(LifecycleFinanceAction::class)->execute($change, $actor);

        $accountsPage = Livewire::actingAs($actor)->withQueryParams(['tab' => 'accounts'])
            ->test(ListEnrollments::class)
            ->assertSet('activeTab', 'accounts')
            ->assertDontSee('Choose a term or student')
            ->assertDontSee('tala-gate-attention', false)
            ->assertSeeHtml('aria-label="Student account scope"')
            ->assertSee('Filters')
            ->assertSee('fi-ta-filters-dropdown', false)
            ->assertSee('SYN Gate Active Term')
            ->assertSee('1 pending outside this view.')
            ->assertSee('Show all terms')
            ->assertActionVisible('accountingAllTerms')
            ->assertActionVisible('accountingChangeTerm')
            ->assertActionDoesNotExist('accountingClearFilters')
            ->assertTableActionVisible('exportAccountStatus')
            ->assertCanSeeTableRecords([$activeCase])
            ->assertCanNotSeeTableRecords([$olderCase]);
        $this->assertFalse($accountsPage->instance()->accountingTermGateActive());

        $accountsPage->callAction('accountingAllTerms')
            ->assertSet('accountingScope', 'all')
            ->assertDontSeeHtml('aria-label="Student account scope"')
            ->assertActionHidden('accountingAllTerms')
            ->assertDontSee('Choose a term or student')
            ->assertCanSeeTableRecords([$olderCase, $activeCase]);

        $accountsPage->callAction('accountingChangeTerm', ['term_id' => $olderTerm->id])
            ->assertHasNoActionErrors()
            ->assertSee('SYN Gate Older Term')
            ->assertCanSeeTableRecords([$olderCase])
            ->assertCanNotSeeTableRecords([$activeCase]);
        $this->assertFalse($accountsPage->instance()->accountingTermGateActive());

        $accountsPage->callAction('accountingChangeTerm', ['term_id' => null])
            ->assertHasNoActionErrors()
            ->assertSet('accountingScope', 'all')
            ->assertCanSeeTableRecords([$olderCase, $activeCase]);

        Livewire::actingAs($actor)->withQueryParams(['tab' => 'accounts', 'account' => $olderCase->id])
            ->test(ListEnrollments::class)
            ->assertRedirect(EnrollmentResource::getUrl('view', ['record' => $olderCase->id, 'from_tab' => 'accounts']));

        Livewire::actingAs($actor)->withQueryParams(['tab' => 'accounts', 'search' => 'SYN-GATE-OLDER'])
            ->test(ListEnrollments::class)
            ->assertDontSee('Choose a term or student')
            ->assertCanSeeTableRecords([$olderCase])
            ->assertCanNotSeeTableRecords([$activeCase]);

        Livewire::actingAs($actor)->withQueryParams(['tab' => 'student_changes', 'account' => $olderCase->id])
            ->test(ListEnrollments::class)
            ->assertRedirect(EnrollmentResource::getUrl('view', ['record' => $olderCase->id, 'from_tab' => 'student_changes']));

        Livewire::actingAs($actor)->withQueryParams(['tab' => 'accounts', 'filters' => ['term' => ['value' => (string) $olderTerm->id]]])
            ->test(ListEnrollments::class)
            ->assertDontSee('Choose a term or student')
            ->assertCanSeeTableRecords([$olderCase])
            ->assertCanNotSeeTableRecords([$activeCase]);
    }

    public function test_null_account_reviewed_student_change_keeps_history_reachable_and_withholds_correction(): void
    {
        $actor = $this->accounting();
        $case = Enrollment::factory()->create();
        $account = TermAccount::factory()->create(['enrollment_id' => $case->id, 'credential_user_id' => $case->credential_user_id, 'term_id' => $case->term_id]);
        $change = StudentLifecycleChange::factory()->create([
            'enrollment_id' => $case->id,
            'student_profile_id' => $case->student_profile_id,
            'term_id' => $case->term_id,
            'state' => StudentLifecycleChange::StateApplied,
        ]);
        $root = app(LifecycleFinanceAction::class)->execute($change, $actor);
        app(RecordLifecycleAccountingReview::class)->execute(
            $case,
            $actor,
            app(LifecycleAccountingReview::class)->snapshot($case, $root->id),
            ['outcome' => LifecycleAccountingReview::NoAccountChange, 'reason' => 'Reviewed prior to missing-account recovery.'],
        );

        Livewire::actingAs($actor)->withQueryParams(['view' => 'history'])
            ->test(ViewEnrollment::class, ['record' => $case->id])
            ->assertSee('Reviewed prior to missing-account recovery.')
            ->assertSee('Correct review result');

        $account->delete();

        Livewire::actingAs($actor)->withQueryParams(['tab' => 'accounts', 'account' => $case->id])
            ->test(ListEnrollments::class)
            ->assertRedirect(EnrollmentResource::getUrl('view', ['record' => $case->id, 'from_tab' => 'accounts']));

        Livewire::actingAs($actor)
            ->test(ViewEnrollment::class, ['record' => $case->id])
            ->assertSee('Audit & review history')
            ->assertSee('No charges or payments recorded yet; reviewed student changes appear below.')
            ->assertSee('Reviewed prior to missing-account recovery.')
            ->assertDontSee('Correct review result');

        $detail = Livewire::actingAs($actor)->withQueryParams(['view' => 'history'])
            ->test(ViewEnrollment::class, ['record' => $case->id])
            ->assertSee('Account history')
            ->assertSee('No charges or payments recorded yet; reviewed student changes appear below.')
            ->assertSee('Reviewed prior to missing-account recovery.')
            ->assertDontSee('Correct review result');
        $this->assertSame('accounting-history', $detail->instance()->focusedAccountingView());
    }

    public function test_student_changes_row_action_uses_review_changes_label(): void
    {
        $case = Enrollment::factory()->create();

        $this->assertSame('Review changes', StudentAccountsTable::rowData($case, 'student_changes')['action']);
        $this->assertSame('Open account', StudentAccountsTable::rowData($case, 'accounts')['action']);
    }

    public function test_accounting_overview_separates_all_terms_published_fee_plans_from_active_term_scope(): void
    {
        $actor = $this->accounting();
        $closedTerm = Term::factory()->create(['state' => Term::StateClosed, 'label' => 'SYN Overview Closed Term', 'starts_on' => now()->subYear()]);
        $activeTerm = Term::factory()->create(['state' => Term::StateActive, 'label' => 'SYN Overview Active Term', 'starts_on' => now()]);
        FeePlan::factory()->create(['term_id' => $activeTerm->id, 'state' => FeePlan::StatePublished, 'created_by' => $actor->id]);
        FeePlan::factory()->create(['term_id' => $closedTerm->id, 'state' => FeePlan::StatePublished, 'created_by' => $actor->id]);
        FeePlan::factory()->create(['term_id' => $closedTerm->id, 'state' => FeePlan::StateDraft, 'created_by' => $actor->id]);

        $case = Enrollment::factory()->create(['term_id' => $closedTerm->id]);
        $account = TermAccount::factory()->create([
            'enrollment_id' => $case->id,
            'credential_user_id' => $case->credential_user_id,
            'term_id' => $closedTerm->id,
        ]);
        $assessment = Assessment::factory()->create([
            'enrollment_id' => $case->id,
            'term_account_id' => $account->id,
            'activated_by' => $actor->id,
        ]);
        PaymentEvidenceVersion::factory()->create([
            'term_account_id' => $account->id,
            'assessment_id' => $assessment->id,
            'submitted_by' => $case->credential_user_id,
        ]);

        $page = Livewire::actingAs($actor)->test(ListEnrollments::class)
            ->assertSet('activeTab', 'overview')
            ->assertSee('1 account needs review')
            ->assertSee('Across all active and prior terms')
            ->assertDontSee('Active term:')
            ->assertSee('Active terms: SYN Overview Active Term')
            ->assertDontSee('accounting-readiness', false)
            ->assertDontSee('tala-warning-banner', false)
            ->assertDontSee('Open any step directly')
            ->assertSeeInOrder(['Fee plans', '2', 'published'])
            ->assertSee('All terms · 1 draft')
            ->assertSee('SYN Overview Active Term: 1 published')
            ->assertSee('Review receipts')
            ->assertSeeInOrder(['Submitted receipts', '1', 'account']);

        $summary = $page->instance()->accountingOverviewSummary();
        $this->assertSame(2, $summary['feePlanAllPublishedCount']);
        $this->assertSame(1, $summary['feePlanPublishedCount']);
        $this->assertSame(1, $summary['feePlanDraftCount']);
    }

    public function test_accounting_overview_deduplicates_overlapping_queues_in_unique_review_count(): void
    {
        $actor = $this->accounting();
        $term = Term::factory()->create(['state' => Term::StateActive]);
        $enrollment = Enrollment::factory()->create([
            'term_id' => $term->id,
            'canonical_outcome' => Enrollment::OutcomeInProgress,
        ]);
        $account = TermAccount::factory()->create([
            'enrollment_id' => $enrollment->id,
            'credential_user_id' => $enrollment->credential_user_id,
            'term_id' => $term->id,
        ]);
        $assessment = Assessment::factory()->create([
            'enrollment_id' => $enrollment->id,
            'term_account_id' => $account->id,
            'activated_by' => $actor->id,
        ]);
        PaymentEvidenceVersion::factory()->create([
            'term_account_id' => $account->id,
            'assessment_id' => $assessment->id,
            'submitted_by' => $enrollment->credential_user_id,
        ]);
        $change = StudentLifecycleChange::factory()->create([
            'student_profile_id' => $enrollment->student_profile_id,
            'term_id' => $term->id,
            'enrollment_id' => $enrollment->id,
            'state' => StudentLifecycleChange::StateApplied,
        ]);
        app(LifecycleFinanceAction::class)->execute($change, $actor);

        $page = Livewire::actingAs($actor)->test(ListEnrollments::class)
            ->assertSet('activeTab', 'overview')
            ->assertSee('1 account needs review');

        $counts = $page->instance()->accountingWorkCounts();
        $this->assertSame(1, $counts['proof']);
        $this->assertSame(1, $counts['student_changes']);
        $this->assertSame(1, $page->instance()->accountingUniqueReviewCount());
        $this->assertSame(1, $page->instance()->accountingOverviewSummary()['uniqueReviewCount']);
    }

    public function test_assessed_enrollment_waiting_for_payment_stays_in_an_accounting_queue_until_paid(): void
    {
        $actor = $this->accounting();
        $term = Term::factory()->create(['state' => Term::StateActive]);
        $awaitingCase = $this->assessedInProgressEnrollment($term, $actor);
        $receiptCase = $this->assessedInProgressEnrollment($term, $actor);
        PaymentEvidenceVersion::factory()->create([
            'term_account_id' => $receiptCase->termAccount->id,
            'assessment_id' => $receiptCase->termAccount->assessments->first()->id,
            'submitted_by' => $receiptCase->credential_user_id,
        ]);
        $officialCase = $this->assessedInProgressEnrollment($term, $actor);
        $officialCase->forceFill(['canonical_outcome' => Enrollment::OutcomeOfficiallyEnrolled])->save();

        $page = Livewire::actingAs($actor)->test(ListEnrollments::class)
            ->assertSee('Waiting for payment')
            ->assertSee('Record payments');

        $counts = $page->instance()->accountingWorkCounts();
        $this->assertSame(1, $counts['payment']);
        $this->assertSame(1, $counts['proof']);
        $this->assertSame(0, $counts['assessment']);

        Livewire::actingAs($actor)->withQueryParams(['tab' => 'awaiting_payment', 'scope' => 'all'])
            ->test(ListEnrollments::class)
            ->assertSet('activeTab', 'awaiting_payment')
            ->assertCanSeeTableRecords([$awaitingCase])
            ->assertCanNotSeeTableRecords([$receiptCase, $officialCase]);
    }

    private function assessedInProgressEnrollment(Term $term, User $actor): Enrollment
    {
        $enrollment = Enrollment::factory()->create([
            'term_id' => $term->id,
            'canonical_outcome' => Enrollment::OutcomeInProgress,
        ]);
        $proposal = RegistrationProposalVersion::factory()->for($enrollment)->create();
        $enrollment->forceFill(['current_proposal_version_id' => $proposal->id])->save();
        $account = TermAccount::factory()->create([
            'enrollment_id' => $enrollment->id,
            'credential_user_id' => $enrollment->credential_user_id,
            'term_id' => $term->id,
        ]);
        $assessment = Assessment::factory()->create([
            'enrollment_id' => $enrollment->id,
            'term_account_id' => $account->id,
            'source_proposal_version_id' => $proposal->id,
            'activated_by' => $actor->id,
        ]);
        AssessmentObligation::factory()->create([
            'assessment_id' => $assessment->id,
            'amount' => '1000.00',
            'required_for_enrollment' => true,
        ]);

        return $enrollment->fresh(['termAccount.assessments']);
    }

    public function test_assessment_reviews_excludes_waiting_for_registrar_while_accounts_keeps_it_searchable(): void
    {
        $actor = $this->accounting();
        $activeTerm = Term::factory()->create(['state' => Term::StateActive, 'starts_on' => now()]);
        $waitingRegistrarCase = Enrollment::factory()->create([
            'term_id' => $activeTerm->id,
            'case_reference' => 'SYN-WAITING-REGISTRAR',
            'canonical_outcome' => Enrollment::OutcomeInProgress,
        ]);
        $readyUnassessedCase = $this->readyUnassessedEnrollment($activeTerm);

        Livewire::actingAs($actor)->withQueryParams(['tab' => 'assessment_reviews'])
            ->test(ListEnrollments::class)
            ->assertSet('activeTab', 'assessment_required')
            ->assertCanSeeTableRecords([$readyUnassessedCase])
            ->assertCanNotSeeTableRecords([$waitingRegistrarCase]);

        Livewire::actingAs($actor)->withQueryParams(['tab' => 'accounts', 'search' => 'SYN-WAITING-REGISTRAR'])
            ->test(ListEnrollments::class)
            ->assertCanSeeTableRecords([$waitingRegistrarCase])
            ->assertSee('Waiting for Registrar');
    }

    public function test_accounting_tab_normalization_and_bounded_query_count_protect_overview_and_accounts(): void
    {
        $actor = $this->accounting();
        $closedTerm = Term::factory()->create(['state' => Term::StateClosed, 'starts_on' => now()->subYear()]);
        $activeTerm = Term::factory()->create(['state' => Term::StateActive, 'starts_on' => now()]);
        $waitingRegistrarCase = Enrollment::factory()->create([
            'term_id' => $activeTerm->id,
            'case_reference' => 'SYN-QUERY-WAITING',
            'canonical_outcome' => Enrollment::OutcomeInProgress,
        ]);
        $assessedCase = Enrollment::factory()->create([
            'term_id' => $closedTerm->id,
            'canonical_outcome' => Enrollment::OutcomeOfficiallyEnrolled,
        ]);
        $account = TermAccount::factory()->create([
            'enrollment_id' => $assessedCase->id,
            'credential_user_id' => $assessedCase->credential_user_id,
            'term_id' => $closedTerm->id,
        ]);
        Assessment::factory()->create([
            'enrollment_id' => $assessedCase->id,
            'term_account_id' => $account->id,
            'activated_by' => $actor->id,
        ]);

        Livewire::actingAs($actor)->withQueryParams(['tab' => 'assessment_reviews'])
            ->test(ListEnrollments::class)
            ->assertSet('activeTab', 'assessment_required')
            ->assertCanNotSeeTableRecords([$waitingRegistrarCase, $assessedCase]);

        Livewire::actingAs($actor)->withQueryParams(['tab' => 'unsupported_tab_value'])
            ->test(ListEnrollments::class)
            ->assertSet('activeTab', 'overview')
            ->assertSee('Across all active and prior terms')
            ->assertCanNotSeeTableRecords([$waitingRegistrarCase, $assessedCase]);

        DB::flushQueryLog();
        DB::enableQueryLog();
        Livewire::actingAs($actor)->test(ListEnrollments::class)->assertSet('activeTab', 'overview');
        $overviewQueries = count(DB::getQueryLog());

        DB::flushQueryLog();
        Livewire::actingAs($actor)->withQueryParams(['tab' => 'accounts'])
            ->test(ListEnrollments::class)
            ->assertSet('activeTab', 'accounts')
            ->assertDontSee('Choose a term or student')
            ->assertDontSeeHtml('aria-label="Student account scope"');
        $accountsQueries = count(DB::getQueryLog());
        DB::disableQueryLog();

        // Includes pending promissory notes count added in #94 Wave A.
        $this->assertLessThanOrEqual(35, $overviewQueries);
        $this->assertLessThanOrEqual(45, $accountsQueries);
    }

    private function readyUnassessedEnrollment(Term $term): Enrollment
    {
        Role::findOrCreate(User::StaffRoleRegistrar, 'web');
        Role::findOrCreate('student', 'web');
        $registrar = User::factory()->create(['status' => User::StatusActive]);
        $registrar->assignRole(User::StaffRoleRegistrar);
        $profile = StudentProfile::factory()->create();
        $profile->user->update(['status' => User::StatusActive]);
        $profile->user->assignRole('student');
        $package = TermCalendarPackage::factory()->for($term)->create([
            'state' => TermCalendarPackage::StateActive,
            'activated_at' => now(),
        ]);
        TermCalendarWindow::factory()->for($package, 'package')->create([
            'window_type' => TermCalendarWindow::TypeEnrollment,
            'opens_on' => now()->subDay()->toDateString(),
            'closes_on' => now()->addWeek()->toDateString(),
            'cutoff_at' => '23:59:59',
        ]);
        $entry = CurriculumEntry::factory()->for($profile->curriculumVersion)->create();
        $offering = TermOffering::factory()->for($term)->for($entry)->create(['state' => TermOffering::StateScheduled]);
        $section = Section::factory()->for($offering, 'termOffering')->create(['state' => Section::StateOpen]);
        $timetable = PublishedTimetableVersion::factory()->for($term)->create();
        PublishedTimetableMeeting::factory()->for($timetable, 'timetableVersion')->create(['section_id' => $section->id]);

        $case = Enrollment::query()->create([
            'credential_user_id' => $profile->user_id,
            'admission_application_id' => null,
            'student_profile_id' => $profile->id,
            'term_id' => $term->id,
            'case_reference' => 'REG-'.Str::upper((string) Str::ulid()),
            'selection_basis' => Enrollment::SelectionIndividuallyAdvised,
            'canonical_outcome' => Enrollment::OutcomeInProgress,
            'status' => 'pending_review',
            'student_type' => null,
            'started_by' => $profile->user_id,
            'start_method' => Enrollment::StartSelfService,
            'started_at' => now(),
            'status_reason' => 'Registration Case started from authoritative source facts.',
        ]);
        RegistrationCaseEvent::query()->create([
            'enrollment_id' => $case->id,
            'sequence' => 1,
            'event_type' => 'Started',
            'from_outcome' => null,
            'to_outcome' => Enrollment::OutcomeInProgress,
            'reason' => Enrollment::StartSelfService,
            'actor_id' => $profile->user_id,
            'recorded_at' => now(),
        ]);
        $proposal = app(PrepareRegistrationProposal::class)->execute($case->fresh(), $registrar, [$section->id], $case->fresh()->lock_version);
        app(PlaceRegistrationProposal::class)->execute($proposal, $registrar);

        return $case->fresh();
    }

    public function test_accounting_refactors_keep_static_scope_quiet_clarify_tor_and_align_surfaces(): void
    {
        $actor = $this->accounting();
        $term = Term::factory()->create(['state' => Term::StateActive, 'label' => 'SYN Refactor Term', 'starts_on' => now()]);
        $case = Enrollment::factory()->create([
            'term_id' => $term->id,
            'case_reference' => 'SYN-REFACTOR-CASE',
            'canonical_outcome' => Enrollment::OutcomeCancelledByRegistrar,
        ]);
        $account = TermAccount::factory()->create([
            'enrollment_id' => $case->id,
            'credential_user_id' => $case->credential_user_id,
            'term_id' => $term->id,
        ]);
        Assessment::factory()->create([
            'enrollment_id' => $case->id,
            'term_account_id' => $account->id,
            'assessment_basis' => 'PublishedFeePlan',
            'state' => Assessment::StateActive,
            'activated_by' => $actor->id,
        ]);

        $awaitingCase = Enrollment::factory()->create([
            'term_id' => $term->id,
            'case_reference' => 'SYN-AWAITING-CASE',
            'canonical_outcome' => Enrollment::OutcomeCancelledByRegistrar,
        ]);

        Livewire::actingAs($actor)->test(ListEnrollments::class)
            ->assertSee('Transcript of Records (TOR)');

        Livewire::actingAs($actor)->withQueryParams([
            'tab' => 'accounts',
            'filters' => ['term' => ['value' => (string) $term->id]],
        ])->test(ListEnrollments::class)
            ->assertDontSeeHtml('aria-label="Student account scope"')
            ->assertDontSeeHtml('<div class="tala-record-scope-bar__summary" role="status">');

        Livewire::actingAs($actor)->test(ViewEnrollment::class, ['record' => $case->id])
            ->assertSee('Standard fee plan');

        Livewire::actingAs($actor)->test(ViewEnrollment::class, ['record' => $awaitingCase->id])
            ->assertSeeHtml('<section class="accounting-awaiting-summary tala-task-surface" aria-labelledby="accounting-awaiting-heading">');

        $draftTotalsHtml = view('filament.admin.enrollments.accounting-draft-totals', [
            'chargeTotal' => 150000,
            'paymentTotal' => 150000,
        ])->render();
        $this->assertStringContainsString('class="tala-live-totals accounting-fee-plan-form-totals"', $draftTotalsHtml);
        $this->assertStringContainsString('role="status" aria-live="polite"', $draftTotalsHtml);
        $this->assertStringContainsString('Amounts match', $draftTotalsHtml);
    }

    public function test_accounting_breadcrumbs_trace_to_overview_and_split_inspector_surfaces_recovery_links(): void
    {
        $actor = $this->accounting();
        $program = Program::factory()->create(['name' => 'Bachelor of Science in Accountancy']);
        $term = Term::factory()->create(['state' => Term::StateActive]);
        $plan = FeePlan::factory()->create([
            'program_id' => $program->id,
            'term_id' => $term->id,
            'version' => 2,
            'state' => FeePlan::StatePublished,
            'created_by' => $actor->id,
        ]);

        $this->actingAs($actor);

        $this->assertSame([
            EnrollmentResource::getUrl('index') => 'Overview',
            'Fee plans',
        ], Livewire::test(ListFeePlans::class)->instance()->getBreadcrumbs());

        $this->assertSame([
            EnrollmentResource::getUrl('index') => 'Overview',
            FeePlanResource::getUrl('index') => 'Fee plans',
            'Bachelor of Science in Accountancy',
        ], Livewire::test(ViewFeePlan::class, ['record' => $plan->getRouteKey()])->instance()->getBreadcrumbs());

        $this->assertSame([
            EnrollmentResource::getUrl('index') => 'Overview',
            'Payment channels',
        ], Livewire::test(PaymentChannels::class)->instance()->getBreadcrumbs());

        $otherTerm = Term::factory()->create(['state' => Term::StateActive]);
        $case = Enrollment::factory()->create(['term_id' => $otherTerm->id]);
        $account = TermAccount::factory()->create(['enrollment_id' => $case->id, 'term_id' => $otherTerm->id]);
        Assessment::factory()->create([
            'enrollment_id' => $case->id,
            'term_account_id' => $account->id,
            'state' => Assessment::StateSuperseded,
            'activated_by' => $actor->id,
        ]);
        $change = StudentLifecycleChange::factory()->create([
            'enrollment_id' => $case->id,
            'student_profile_id' => $case->student_profile_id,
            'term_id' => $otherTerm->id,
            'state' => StudentLifecycleChange::StateApplied,
        ]);
        app(LifecycleFinanceAction::class)->execute($change, $actor);

        Livewire::test(ViewEnrollment::class, ['record' => $case->id])
            ->assertSee('Open Fee Plans')
            ->assertSee('View change');

        $emptyTerm = Term::factory()->create(['state' => Term::StateActive]);
        Livewire::withQueryParams([
            'tab' => 'accounts',
            'filters' => ['term' => ['value' => (string) $emptyTerm->id]],
        ])->test(ListEnrollments::class)
            ->assertTableActionDisabled('exportAccountStatus');
        Livewire::withQueryParams([]);
    }

    private function accounting(): User
    {
        Role::findOrCreate(User::StaffRoleAccounting, 'web');
        $actor = User::factory()->create(['status' => User::StatusActive]);
        $actor->assignRole(User::StaffRoleAccounting);

        return $actor;
    }
}
