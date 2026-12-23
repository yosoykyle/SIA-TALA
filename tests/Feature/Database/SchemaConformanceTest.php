<?php

namespace Tests\Feature\Database;

use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

final class SchemaConformanceTest extends TestCase
{
    private const PLATFORM_TABLES = [
        'activity_log', 'cache', 'cache_locks', 'failed_jobs', 'job_batches', 'jobs',
        'migrations', 'model_has_permissions', 'model_has_roles', 'notifications',
        'password_reset_tokens', 'permissions', 'role_has_permissions', 'roles',
        'sessions', 'users',
    ];

    private const APPLICATION_TABLES = [
        'academic_decisions', 'academic_years', 'accounting_adjustments', 'admission_application_events', 'admission_cycle_events',
        'admission_cycle_program', 'admission_cycles', 'admission_decisions', 'admission_requirement_policies', 'application_reference_sequences',
        'admission_requirement_sets', 'admission_requirements', 'applicant_intakes', 'application_correction_items',
        'application_correction_requests', 'application_submission_versions', 'approved_coverages',
        'assessment_effect_revalidations', 'assessment_lines', 'assessment_obligations', 'assessments',
        'calendar_events', 'campus_photos', 'psgc_locations', 'candidate_schedule_rows', 'class_offering_teaching_assignments',
        'checklist_items', 'completion_readiness_versions', 'cor_versions', 'course_components', 'course_drop_records', 'course_enrollments', 'course_requirements',
        'course_specifications', 'courses', 'curriculum_entries', 'curriculum_version_batches', 'curriculum_versions',
        'degree_conferrals', 'document_evidence', 'duplicate_profile_resolutions', 'enrollment_adjustments', 'enrollment_exceptions',
        'enrollment_seat_reservations', 'enrollments',
        'external_competency_requirements', 'external_competency_results',
        'faculty_qualifications', 'faculty_substitutions', 'faculty_term_load_overrides', 'faq_entries', 'fee_rules',
        'faculty_availability_change_requests', 'faculty_availability_deadlines', 'faculty_availability_declarations', 'fee_plan_charges', 'fee_plan_obligations', 'fee_plans',
        'finance_exports', 'financial_accommodations', 'grade_change_requests', 'grade_outcome_events', 'grade_roster_returned_rows', 'grade_roster_rows',
        'grade_roster_version_rows', 'grade_roster_versions', 'grade_rosters', 'graduation_applications', 'graduation_review_batches', 'graduation_review_members',
        'graduation_snapshots', 'holds', 'identity_match_reviews', 'inc_completion_submissions', 'irregular_enrollment_requests',
        'inc_deadline_amendments', 'late_grade_authorizations',
        'ledger_entries', 'operational_events', 'output_access_logs', 'payment_allocations',
        'payment_evidence_versions', 'payment_schedule_rows', 'payments', 'prior_academic_credits', 'program_shift_credit_entries',
        'pending_email_changes',
        'programs', 'preliminary_evidence_reviews', 'official_credential_results', 'official_output_payment_clearances', 'official_output_restrictions',
        'public_notices', 'published_timetable_meetings', 'published_timetable_versions',
        'registrar_enrollment_clearances', 'registration_adjustment_finance_confirmations', 'registration_case_events', 'registration_credit_evaluations', 'registration_credit_lines', 'registration_identity_confirmation_versions', 'registration_late_authorities',
        'registration_proposal_confirmations', 'registration_proposal_items', 'registration_proposal_versions',
        'room_features', 'rooms', 'schedule_revision_events', 'schedule_runs',
        'scheduling_commitments', 'scheduling_demands', 'section_delivery_groups', 'section_meetings',
        'section_term_cohort', 'sections',
        'staff_access_profiles', 'staff_invitations',
        'student_import_batches', 'student_lifecycle_changes', 'student_number_sequences', 'student_profile_events', 'student_profiles',
        'system_settings', 'term_accounts', 'term_calendar_packages', 'term_calendar_windows', 'term_cohorts',
        'term_dated_exceptions', 'term_offerings', 'term_teaching_grid_rows', 'terms', 'transcript_issuance_events', 'transcript_requests', 'transcript_snapshots',
        'timetable_revisions',
        'user_role_suspensions',
    ];

    protected function setUp(): void
    {
        parent::setUp();

        $this->assertSame('testing', app()->environment());
        $this->assertSame('mysql', DB::connection()->getDriverName());
        $this->assertNotSame('tala_db', DB::connection()->getDatabaseName());
        $this->assertSame(DB::connection()->getDatabaseName(), DB::selectOne('SELECT DATABASE() AS name')->name);
    }

    public function test_exact_clean_mvp_table_inventory_is_present(): void
    {
        $actual = collect(DB::select("SELECT table_name FROM information_schema.tables WHERE table_schema = DATABASE() AND table_type = 'BASE TABLE' ORDER BY table_name"))
            ->pluck('TABLE_NAME')
            ->all();
        $expected = [...self::APPLICATION_TABLES, ...self::PLATFORM_TABLES];
        sort($expected);

        $this->assertCount(136, self::APPLICATION_TABLES);
        $this->assertCount(16, self::PLATFORM_TABLES);
        $this->assertCount(152, $actual);
        $this->assertSame($expected, $actual);
    }

    public function test_critical_source_ownership_columns_are_conformant(): void
    {
        $this->assertColumns('scheduling_demands', ['term_offering_id', 'course_component_id', 'section_delivery_group_id', 'demand_key']);
        $this->assertColumns('candidate_schedule_rows', ['schedule_run_id', 'scheduling_demand_id', 'meeting_sequence']);
        $this->assertColumns('section_meetings', ['schedule_run_id', 'scheduling_demand_id', 'meeting_sequence', 'room_id']);
        $this->assertColumns('enrollment_exceptions', ['enrollment_id', 'student_profile_id', 'term_id', 'exception_type', 'target_term_offering_id']);
        $this->assertColumns('payment_evidence_versions', ['term_account_id', 'channel', 'channel_snapshot']);
        $this->assertColumns('payments', ['payment_evidence_version_id', 'reverses_payment_id', 'state', 'verification_basis', 'external_check_reference', 'channel_snapshot']);
        $this->assertColumns('payment_allocations', ['payment_id', 'sequence', 'assessment_obligation_id']);
        $this->assertColumns('fee_plan_obligations', ['sequence', 'purpose', 'due_at']);
        $this->assertColumns('assessment_obligations', ['sequence', 'purpose', 'due_at']);
        $this->assertColumns('approved_coverages', ['state', 'category', 'effective_date', 'supersedes_coverage_id']);
        $this->assertColumns('official_output_restrictions', ['student_profile_id', 'output_type', 'reason', 'source_reference', 'recorded_by', 'recorded_at', 'resolved_by', 'resolved_at', 'resolution_reason']);
        $this->assertColumns('official_output_payment_clearances', ['output_request_reference', 'version', 'supersedes_clearance_id', 'state']);
        $this->assertColumns('ledger_entries', ['source_type', 'source_id', 'reverses_entry_id', 'adjusts_entry_id']);
        $this->assertColumns('accounting_adjustments', ['source_ledger_entry_id', 'ledger_entry_id', 'adjustment_type', 'posted_by']);
        $this->assertColumns('grade_outcome_events', ['grade_roster_row_id', 'previous_value', 'new_value', 'previous_category', 'new_category']);
        $this->assertColumns('holds', ['hold_type', 'reason', 'staff_only_reason', 'student_message', 'resolution_requirement']);
        $this->assertColumns('public_notices', ['title', 'message', 'state', 'display_order', 'root_id', 'previous_version_id', 'version', 'revision', 'ever_published', 'published_at', 'published_by', 'visible_from', 'visible_until']);
        $this->assertColumns('registration_identity_confirmation_versions', ['enrollment_id', 'supersedes_version_id', 'version', 'source_hash', 'identity_snapshot', 'confirmed_by', 'confirmed_at']);
        $this->assertColumns('student_profile_events', ['student_profile_id', 'event_type', 'authority_reference', 'reason', 'effective_at', 'before_snapshot', 'after_snapshot', 'actor_id']);
        $this->assertColumns('faq_entries', ['question', 'answer', 'category', 'sort_order', 'root_id', 'previous_version_id', 'version', 'revision', 'ever_published', 'published_at', 'published_by']);

        $this->assertFalse(Schema::hasColumn('student_profiles', 'current_balance'));
        $this->assertFalse(Schema::hasColumn('ledger_entries', 'running_balance'));
        $this->assertFalse(Schema::hasColumn('sections', 'enrolled_count'));
        $this->assertFalse(Schema::hasColumn('enrollment_seat_reservations', 'payment_id'));
        $this->assertFalse(Schema::hasColumn('payments', 'section_id'));
        $this->assertFalse(Schema::hasColumn('holds', 'type'));
        $this->assertFalse(Schema::hasColumn('holds', 'staff_reason'));
        $this->assertFalse(Schema::hasColumn('holds', 'student_reason'));
        $this->assertFalse(Schema::hasColumn('enrollment_exceptions', 'enrollment_gate_result_id'));
        $this->assertFalse(Schema::hasColumn('term_calendar_packages', 'faculty_availability_due_at'));
    }

    public function test_critical_foreign_keys_and_history_preserving_delete_rules_exist(): void
    {
        $this->assertForeignKey('candidate_schedule_rows', 'scheduling_demand_id', 'scheduling_demands', 'RESTRICT');
        $this->assertForeignKey('section_meetings', 'scheduling_demand_id', 'scheduling_demands', 'RESTRICT');
        $this->assertForeignKey('enrollment_seat_reservations', 'section_id', 'sections', 'RESTRICT');
        $this->assertForeignKey('payment_allocations', 'payment_id', 'payments', 'RESTRICT');
        $this->assertForeignKey('approved_coverages', 'supersedes_coverage_id', 'approved_coverages', 'RESTRICT');
        $this->assertForeignKey('official_output_restrictions', 'student_profile_id', 'student_profiles', 'RESTRICT');
        $this->assertForeignKey('official_output_restrictions', 'recorded_by', 'users', 'RESTRICT');
        $this->assertForeignKey('official_output_restrictions', 'resolved_by', 'users', 'RESTRICT');
        $this->assertForeignKey('official_output_payment_clearances', 'supersedes_clearance_id', 'official_output_payment_clearances', 'RESTRICT');
        $this->assertForeignKey('ledger_entries', 'payment_allocation_id', 'payment_allocations', 'RESTRICT');
        $this->assertForeignKey('accounting_adjustments', 'ledger_entry_id', 'ledger_entries', 'RESTRICT');
        $this->assertForeignKey('accounting_adjustments', 'source_ledger_entry_id', 'ledger_entries', 'RESTRICT');
        $this->assertForeignKey('grade_roster_rows', 'course_enrollment_id', 'course_enrollments', 'RESTRICT');
        $this->assertForeignKey('grade_outcome_events', 'grade_roster_row_id', 'grade_roster_rows', 'RESTRICT');
        $this->assertForeignKey('grade_change_requests', 'grade_roster_id', 'grade_rosters', 'RESTRICT');
        $this->assertForeignKey('grade_change_requests', 'faculty_user_id', 'users', 'RESTRICT');
        $this->assertForeignKey('holds', 'student_profile_id', 'student_profiles', 'RESTRICT');
        $this->assertForeignKey('output_access_logs', 'student_profile_id', 'student_profiles', 'RESTRICT');
        $this->assertForeignKey('public_notices', 'previous_version_id', 'public_notices', 'RESTRICT');
        $this->assertForeignKey('faq_entries', 'previous_version_id', 'faq_entries', 'RESTRICT');
        $this->assertForeignKey('faculty_substitutions', 'created_by', 'users', 'RESTRICT');

        $cascadingOfficialForeignKeys = DB::select("SELECT kcu.table_name, kcu.column_name FROM information_schema.key_column_usage kcu JOIN information_schema.referential_constraints rc ON rc.constraint_schema = kcu.constraint_schema AND rc.constraint_name = kcu.constraint_name WHERE kcu.constraint_schema = DATABASE() AND rc.delete_rule = 'CASCADE' AND kcu.table_name NOT IN ('model_has_permissions', 'model_has_roles', 'role_has_permissions', 'room_features')");
        $this->assertSame([], $cascadingOfficialForeignKeys);
    }

    public function test_uniqueness_indexes_checks_and_money_precision_match_contract(): void
    {
        $this->assertUniqueIndex('enrollments', ['student_profile_id', 'term_id']);
        $this->assertIndex('course_enrollments', ['enrollment_id', 'term_offering_id', 'is_current', 'status']);
        $this->assertUniqueIndex('scheduling_demands', ['term_offering_id', 'course_component_id', 'section_delivery_group_id']);
        $this->assertUniqueIndex('grade_roster_rows', ['course_enrollment_id']);
        $this->assertUniqueIndex('payments', ['or_number']);
        $this->assertUniqueIndex('payments', ['provider_reference']);
        $this->assertUniqueIndex('payments', ['payment_evidence_version_id']);
        $this->assertIndex('payments', ['reverses_payment_id']);
        $this->assertUniqueIndex('payments', ['term_account_id', 'external_refund_reference']);
        $this->assertUniqueIndex('public_notices', ['previous_version_id']);
        $this->assertUniqueIndex('faq_entries', ['previous_version_id']);

        foreach ([
            ['fee_rules', 'rate', 12, 2],
            ['assessments', 'total', 12, 2],
            ['assessment_lines', 'amount', 12, 2],
            ['payments', 'amount', 12, 2],
            ['payment_allocations', 'amount', 12, 2],
            ['ledger_entries', 'amount', 12, 2],
            ['accounting_adjustments', 'amount', 12, 2],
            ['course_specifications', 'credit_units', 5, 2],
            ['course_components', 'weekly_contact_hours', 5, 2],
        ] as [$table, $column, $precision, $scale]) {
            $definition = DB::selectOne('SELECT numeric_precision, numeric_scale FROM information_schema.columns WHERE table_schema = DATABASE() AND table_name = ? AND column_name = ?', [$table, $column]);
            $this->assertNotNull($definition, "$table.$column is missing");
            $this->assertSame($precision, (int) $definition->NUMERIC_PRECISION);
            $this->assertSame($scale, (int) $definition->NUMERIC_SCALE);
        }

        $checks = collect(DB::select("SELECT constraint_name FROM information_schema.table_constraints WHERE constraint_schema = DATABASE() AND constraint_type = 'CHECK'"))->pluck('CONSTRAINT_NAME');
        foreach (['checklist_items_owner_check', 'payment_schedule_owner_check', 'payment_allocations_target_check'] as $check) {
            $this->assertTrue($checks->contains($check), "Missing check constraint $check");
        }
        $this->assertFalse($checks->contains('grade_rows_range_check'));
        $this->assertFalse($checks->contains('enrollment_exceptions_target_check'));
    }

    public function test_nullable_routine_authority_migration_rolls_back_and_reapplies_cleanly(): void
    {
        $migrationPath = 'database/migrations/2026_11_18_053000_make_routine_external_competency_and_requirement_set_authority_nullable.php';

        $isNullable = fn (string $table, string $column): string => (string) DB::selectOne(
            'SELECT is_nullable FROM information_schema.columns WHERE table_schema = DATABASE() AND table_name = ? AND column_name = ?',
            [$table, $column],
        )->IS_NULLABLE;

        $this->assertSame('YES', $isNullable('external_competency_results', 'authority_reference'));
        $this->assertSame('YES', $isNullable('external_competency_results', 'authority_date'));
        $this->assertSame('YES', $isNullable('admission_requirement_sets', 'authority_reference'));

        // Roll back this migration's own batch: later migrations may sit in newer batches on a long-lived test database.
        $batch = (int) DB::table('migrations')->where('migration', basename($migrationPath, '.php'))->value('batch');
        $this->assertSame(0, Artisan::call('migrate:rollback', ['--path' => $migrationPath, '--batch' => $batch, '--force' => true]));
        $this->assertSame('NO', $isNullable('external_competency_results', 'authority_reference'));
        $this->assertSame('NO', $isNullable('external_competency_results', 'authority_date'));
        $this->assertSame('NO', $isNullable('admission_requirement_sets', 'authority_reference'));

        $this->assertSame(0, Artisan::call('migrate', ['--path' => $migrationPath, '--force' => true]));
        $this->assertSame('YES', $isNullable('external_competency_results', 'authority_reference'));
        $this->assertSame('YES', $isNullable('external_competency_results', 'authority_date'));
        $this->assertSame('YES', $isNullable('admission_requirement_sets', 'authority_reference'));
    }

    /** @param list<string> $columns */
    private function assertColumns(string $table, array $columns): void
    {
        foreach ($columns as $column) {
            $this->assertTrue(Schema::hasColumn($table, $column), "$table.$column is missing");
        }
    }

    private function assertForeignKey(string $table, string $column, string $referencedTable, string $deleteRule): void
    {
        $foreignKey = DB::selectOne('SELECT kcu.referenced_table_name, rc.delete_rule FROM information_schema.key_column_usage kcu JOIN information_schema.referential_constraints rc ON rc.constraint_schema = kcu.constraint_schema AND rc.constraint_name = kcu.constraint_name WHERE kcu.constraint_schema = DATABASE() AND kcu.table_name = ? AND kcu.column_name = ?', [$table, $column]);
        $this->assertNotNull($foreignKey, "Missing foreign key $table.$column");
        $this->assertSame($referencedTable, $foreignKey->REFERENCED_TABLE_NAME);
        $this->assertSame($deleteRule, $foreignKey->DELETE_RULE);
    }

    /** @param list<string> $columns */
    private function assertUniqueIndex(string $table, array $columns): void
    {
        $indexes = collect(DB::select('SELECT index_name, GROUP_CONCAT(column_name ORDER BY seq_in_index) AS columns_list FROM information_schema.statistics WHERE table_schema = DATABASE() AND table_name = ? AND non_unique = 0 GROUP BY index_name', [$table]))
            ->pluck('columns_list')
            ->all();
        $this->assertContains(implode(',', $columns), $indexes, 'Missing unique index on '.$table.' ('.implode(', ', $columns).')');
    }

    /** @param list<string> $columns */
    private function assertIndex(string $table, array $columns): void
    {
        $indexes = collect(DB::select('SELECT index_name, GROUP_CONCAT(column_name ORDER BY seq_in_index) AS columns_list FROM information_schema.statistics WHERE table_schema = DATABASE() AND table_name = ? GROUP BY index_name', [$table]))
            ->pluck('columns_list')
            ->all();

        $this->assertContains(implode(',', $columns), $indexes, 'Missing index on '.$table.' ('.implode(', ', $columns).')');
    }
}
