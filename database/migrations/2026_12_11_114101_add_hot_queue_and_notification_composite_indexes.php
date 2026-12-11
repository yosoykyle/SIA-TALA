<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('notifications', function (Blueprint $table): void {
            $table->index(
                ['notifiable_type', 'notifiable_id', 'read_at', 'created_at'],
                'notifications_notifiable_read_created_idx',
            );
        });

        Schema::connection(config('activitylog.database_connection'))
            ->table(config('activitylog.table_name', 'activity_log'), function (Blueprint $table): void {
                $table->index(['log_name', 'created_at'], 'activity_log_name_created_idx');
                $table->index(['created_at'], 'activity_log_created_at_idx');
            });

        Schema::table('irregular_enrollment_requests', function (Blueprint $table): void {
            $table->index(['state', 'submitted_at'], 'irregular_requests_state_submitted_idx');
        });

        Schema::table('payment_evidence_versions', function (Blueprint $table): void {
            $table->index(
                ['state', 'term_account_id', 'submitted_at'],
                'payment_evidence_state_account_submitted_idx',
            );
        });

        Schema::table('grade_rosters', function (Blueprint $table): void {
            $table->index(['state', 'updated_at'], 'grade_rosters_state_updated_idx');
        });

        Schema::table('financial_accommodations', function (Blueprint $table): void {
            $table->index(['status', 'created_at'], 'financial_accommodations_status_created_idx');
        });

        Schema::table('official_output_restrictions', function (Blueprint $table): void {
            $table->index(['output_type', 'resolved_at'], 'output_restrictions_type_resolved_idx');
        });

        Schema::table('enrollments', function (Blueprint $table): void {
            $table->index(['canonical_outcome', 'term_id'], 'enrollments_outcome_term_idx');
        });

        Schema::table('applicant_intakes', function (Blueprint $table): void {
            $table->index(['application_state', 'updated_at'], 'applicant_intakes_state_updated_idx');
        });

        Schema::table('inc_completion_submissions', function (Blueprint $table): void {
            $table->index(['state', 'submitted_at'], 'inc_submissions_state_submitted_idx');
        });
    }

    public function down(): void
    {
        Schema::table('inc_completion_submissions', function (Blueprint $table): void {
            $table->dropIndex('inc_submissions_state_submitted_idx');
        });

        Schema::table('applicant_intakes', function (Blueprint $table): void {
            $table->dropIndex('applicant_intakes_state_updated_idx');
        });

        Schema::table('enrollments', function (Blueprint $table): void {
            $table->dropIndex('enrollments_outcome_term_idx');
        });

        Schema::table('official_output_restrictions', function (Blueprint $table): void {
            $table->dropIndex('output_restrictions_type_resolved_idx');
        });

        Schema::table('financial_accommodations', function (Blueprint $table): void {
            $table->dropIndex('financial_accommodations_status_created_idx');
        });

        Schema::table('grade_rosters', function (Blueprint $table): void {
            $table->dropIndex('grade_rosters_state_updated_idx');
        });

        Schema::table('payment_evidence_versions', function (Blueprint $table): void {
            $table->dropIndex('payment_evidence_state_account_submitted_idx');
        });

        Schema::table('irregular_enrollment_requests', function (Blueprint $table): void {
            $table->dropIndex('irregular_requests_state_submitted_idx');
        });

        Schema::connection(config('activitylog.database_connection'))
            ->table(config('activitylog.table_name', 'activity_log'), function (Blueprint $table): void {
                $table->dropIndex('activity_log_created_at_idx');
                $table->dropIndex('activity_log_name_created_idx');
            });

        Schema::table('notifications', function (Blueprint $table): void {
            $table->dropIndex('notifications_notifiable_read_created_idx');
        });
    }
};
