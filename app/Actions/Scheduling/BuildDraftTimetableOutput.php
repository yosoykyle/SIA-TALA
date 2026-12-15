<?php

namespace App\Actions\Scheduling;

use App\Filament\Pages\TermTimetable;
use App\Models\CandidateScheduleRow;
use App\Models\CourseComponent;
use App\Models\Room;
use App\Models\ScheduleGenerationRun;
use App\Models\SectionMeeting;
use App\Models\Term;
use App\Models\TermOffering;
use App\Models\User;
use App\Support\DisplayDateTime;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

final class BuildDraftTimetableOutput
{
    /**
     * Build a printable institutional review payload for a non-empty Draft timetable run.
     *
     * @return array{0: array<string, mixed>, 1: EloquentCollection<int, CandidateScheduleRow>}
     */
    public function execute(ScheduleGenerationRun $run, User $actor, Request $request): array
    {
        abort_unless($actor->hasAnyRole([User::StaffRoleRegistrar, User::StaffRoleAcademicHead]), 403);
        $run->loadMissing(['term.academicYear']);

        /** @var EloquentCollection<int, CandidateScheduleRow> $rows */
        $rows = $run->candidateRows()
            ->with([
                'faculty',
                'room',
                'schedulingDemand.courseComponent.courseSpecification.course',
                'schedulingDemand.sectionDeliveryGroup.section.cohorts.program',
                'schedulingDemand.sectionDeliveryGroup.section.cohorts.curriculumVersion.entries.courseSpecification',
                'schedulingDemand.termOffering.curriculumEntry.curriculumVersion.program',
                'schedulingDemand.termOffering.curriculumEntry.courseSpecification.course',
            ])
            ->orderBy('day_of_week')
            ->orderBy('starts_at')
            ->orderBy('id')
            ->get();

        abort_if($rows->isEmpty(), 409, 'This draft timetable has no scheduled meetings to print.');

        $evidence = $run->reviewEvidence();
        $summary = $run->publicationSummary();
        $conflictCount = $summary['conflicts'];
        $isStale = $run->candidate_state === 'Stale';
        $isPast = in_array($run->candidate_state, ['Rejected', 'Superseded'], true)
            || in_array($run->status, [ScheduleGenerationRun::StatusFailed, ScheduleGenerationRun::StatusBlocked, ScheduleGenerationRun::StatusSuperseded], true);
        $isVerified = $evidence['validated'] === true && ! $isStale && ! $isPast;

        $draftStatusLabel = match (true) {
            $isVerified => 'Verified · 0 conflicts',
            $isStale => 'Sources changed · Regeneration needed',
            $isPast => 'Past attempt · Read-only',
            $conflictCount > 0 => 'Needs review · '.$conflictCount.' '.Str::plural('conflict', $conflictCount),
            default => 'Needs review · Unverified draft',
        };

        DB::table('output_access_logs')->insert([
            'output_type' => 'TIMETABLE_DRAFT',
            'source_record_type' => ScheduleGenerationRun::class,
            'source_record_id' => $run->id,
            'student_profile_id' => null,
            'actor_user_id' => $actor->id,
            'actor_role' => $actor->getRoleNames()->first(),
            'action' => 'PRINT',
            'copy_context' => 'DRAFT_REVIEW',
            'schedule_version' => null,
            'filter_summary' => json_encode(['term_id' => $run->term_id, 'schedule_run_id' => $run->id, 'draft_status' => $draftStatusLabel], JSON_THROW_ON_ERROR),
            'row_count' => $rows->count(),
            'purpose' => 'Authorized user opened an unpublished Draft timetable for internal review or proofing.',
            'sensitivity' => 'academic_schedule',
            'stored_file_reference' => null,
            'request_context' => json_encode(['ip' => $request->ip(), 'user_agent' => $request->userAgent(), 'route' => $request->route()?->getName()], JSON_THROW_ON_ERROR),
            'status' => 'logged',
            'occurred_at' => now(),
        ]);

        $term = $run->getRelation('term');
        $termModel = $term instanceof Term ? $term : null;
        $academicYearLabel = $termModel instanceof Term ? (string) ($termModel->academicYear->label ?? '') : '';
        $termLabel = $termModel instanceof Term
            ? (string) ($termModel->typeLabel() ?: $termModel->label)
            : '';
        $termDates = ($termModel instanceof Term && filled($termModel->starts_on) && filled($termModel->ends_on))
            ? $termModel->starts_on->format('M j, Y').' – '.$termModel->ends_on->format('M j, Y')
            : null;

        $schedule = [
            'title' => 'DRAFT TIMETABLE',
            'is_timetable_output' => true,
            'is_draft_output' => true,
            'draft_is_verified' => $isVerified,
            'draft_status_label' => $draftStatusLabel,
            'draft_run_id' => $run->id,
            'page_margin' => '12mm',
            'issuer' => (string) config('institution.name'),
            'owner' => $actor->hasRole(User::StaffRoleRegistrar) ? 'Registrar draft review copy' : 'Academic Head draft review copy',
            'role_filter_context' => 'DRAFT · NOT OFFICIAL',
            'generated_at' => DisplayDateTime::format(now(), 'F j, Y g:i A'),
            'published_at' => null,
            'academic_year' => $academicYearLabel,
            'term_label' => $termLabel,
            'term_dates' => $termDates,
            'reference' => 'Draft Attempt #'.$run->id,
            'authority_reference' => null,
            'version_label' => 'Draft Attempt #'.$run->id,
            'version_state' => 'Draft',
            'identity_line' => implode(' · ', array_filter([
                (string) config('institution.name'),
                $academicYearLabel,
                $termLabel,
                'Draft Attempt #'.$run->id.' (Not Official)',
            ])),
            'rows' => $rows->map(function (CandidateScheduleRow $row) use ($termLabel): array {
                $demand = $row->schedulingDemand;
                $componentSpec = $demand?->courseComponent?->courseSpecification;
                $offeringSpec = $demand?->termOffering?->curriculumEntry?->courseSpecification;
                $courseCode = (string) ($componentSpec?->course->code ?? $offeringSpec?->course->code ?? '');
                $courseTitle = (string) ($componentSpec->title ?? $offeringSpec->title ?? '');
                $componentType = (string) ($demand?->courseComponent->component_type ?? '');
                $modalityRaw = (string) ($demand->modality ?? TermOffering::ModalityFaceToFace);
                $faculty = $row->getRelation('faculty');

                return [
                    'term' => $termLabel,
                    'course' => $courseCode,
                    'description' => $courseTitle,
                    'section' => $this->sectionLabel($row),
                    'component' => CourseComponent::typeOptions()[$componentType]
                        ?? str($componentType)->lower()->headline()->toString(),
                    'day' => SectionMeeting::dayOptions()[(int) $row->day_of_week] ?? 'Unscheduled',
                    'time' => $this->timeRange($row),
                    'room' => $this->roomLabel($row),
                    'modality' => SectionMeeting::modalityOptions()[$modalityRaw]
                        ?? str($modalityRaw)->headline()->toString(),
                    'faculty' => $faculty instanceof User ? $faculty->name : '',
                    'revision_marker' => null,
                ];
            })->all(),
        ];

        return [$schedule, $rows];
    }

    private function sectionLabel(CandidateScheduleRow $row): string
    {
        $raw = (string) (
            $row->schedulingDemand?->sectionDeliveryGroup?->section->code
            ?? data_get($row->schedulingDemand?->source_snapshot, 'section_code')
            ?? ''
        );

        return $raw !== '' ? TermTimetable::formatSectionDisplayLabel($raw) : 'Unassigned';
    }

    private function timeRange(CandidateScheduleRow $row): string
    {
        return collect([$row->starts_at, $row->ends_at])
            ->map(function (mixed $time): string {
                $raw = (string) $time;
                if ($raw === '') {
                    return '';
                }
                $format = strlen($raw) === 5 ? 'H:i' : 'H:i:s';
                $parsed = CarbonImmutable::createFromFormat($format, $raw);

                return $parsed ? $parsed->format('g:i A') : $raw;
            })
            ->filter()
            ->implode(' - ');
    }

    private function roomLabel(CandidateScheduleRow $row): string
    {
        $room = $row->getRelation('room');
        if ($room instanceof Room) {
            return (string) $room->code;
        }

        if ($row->schedulingDemand?->modality === TermOffering::ModalityOnline) {
            return 'Online';
        }

        return 'TBA';
    }
}
