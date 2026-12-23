<?php

namespace App\Actions\Grades;

use App\Models\GradeChangeRequest;
use App\Models\GradeRoster;
use App\Models\LateGradeAuthorization;
use App\Models\Section;
use App\Models\Term;
use App\Models\User;
use App\Support\DisplayDate;
use App\Support\WorkspaceNotificationMeta;
use Carbon\CarbonImmutable;
use DateTimeInterface;
use Filament\Actions\Action;
use Filament\Notifications\Notification;
use Illuminate\Support\Facades\DB;

/**
 * In-app (bell) notifications to faculty about their classes' grades.
 * Each one links to the matching Class list & grades page.
 */
class FacultyGradeNotifications
{
    public const RouteName = 'filament.admin.pages.faculty-grade-roster';

    public function classReturned(GradeRoster $roster, User $faculty): void
    {
        $label = $this->classLabel($roster);

        $this->send(
            $faculty,
            Notification::make()
                ->title('Class returned for changes')
                ->body($label !== ''
                    ? "The Registrar returned {$label}. Review the notes, update the results, and submit the class again."
                    : 'The Registrar returned a class. Review the notes, update the results, and submit the class again.')
                ->warning(),
            ['roster' => $roster->id],
        );
    }

    public function lateEntryApproved(LateGradeAuthorization $authorization): void
    {
        $authorization->loadMissing(['roster.section.courseRevision.course', 'faculty']);
        $roster = $authorization->roster;
        $faculty = $authorization->faculty;

        if (! $roster instanceof GradeRoster || ! $faculty instanceof User) {
            return;
        }

        $label = $this->classLabel($roster);
        $closes = $this->displayDateTime($authorization->closes_at);

        $this->send(
            $faculty,
            Notification::make()
                ->title('Late grade entry approved')
                ->body(trim(($label !== '' ? "You can now enter grades for {$label}" : 'You can now enter grades for your class').($closes !== '' ? " until {$closes}." : '.')))
                ->success(),
            ['roster' => $roster->id],
        );
    }

    public function classMarkedLate(GradeRoster $roster, User $faculty): void
    {
        $label = $this->classLabel($roster);

        $this->send(
            $faculty,
            Notification::make()
                ->title('Class grades are overdue')
                ->body(($label !== '' ? "Grade entry closed before {$label} was submitted." : 'Grade entry closed before your class was submitted.')
                    .' Ask the Registrar to reopen grade entry for this class.')
                ->danger(),
            ['roster' => $roster->id],
        );
    }

    /**
     * Tell a faculty member that grade entry is open for a term, at most once per faculty per term.
     */
    public function gradeEntryOpened(User $faculty, Term $term, ?DateTimeInterface $closesAt): bool
    {
        $key = "grade-entry-open:term:{$term->id}";

        if ($faculty->notifications()->where('data->viewData->tala_key', $key)->exists()) {
            return false;
        }

        $term->loadMissing('academicYear');
        $termLabel = collect([$term->academicYear?->label, $term->label])->filter()->implode(' · ');
        $closes = $this->displayDateTime($closesAt);

        $this->send(
            $faculty,
            Notification::make()
                ->title('Grade entry is open')
                ->body(trim(($termLabel !== '' ? "You can now enter final grades for {$termLabel}" : 'You can now enter final grades for your classes').($closes !== '' ? ". Submit each class by {$closes}." : '.')))
                ->info()
                ->viewData(['tala_key' => $key]),
            ['queue' => 'needs-action'],
            sendAfterCommit: false,
        );

        return true;
    }

    public function classReassigned(Section $section, User $incoming, ?User $outgoing): void
    {
        $section->loadMissing('courseRevision.course');
        $label = trim(implode(' · ', array_filter([
            trim((string) ($section->courseRevision?->course?->code ?? '')),
            trim((string) ($section->code ?? '')),
        ])));
        $roster = GradeRoster::query()->where('section_id', $section->id)->latest('id')->first();

        $this->send(
            $incoming,
            Notification::make()
                ->title('You’re now teaching a class')
                ->body(($label !== '' ? "The Registrar assigned {$label} to you." : 'The Registrar assigned a class to you.')
                    .' You now enter and submit its grades.')
                ->info(),
            $roster instanceof GradeRoster ? ['roster' => $roster->id] : ['classes' => 1],
        );

        if ($outgoing instanceof User && (int) $outgoing->id !== (int) $incoming->id) {
            $this->send(
                $outgoing,
                Notification::make()
                    ->title('Class moved to another teacher')
                    ->body(($label !== '' ? "The Registrar moved {$label} to another teacher." : 'The Registrar moved one of your classes to another teacher.')
                        .' You no longer enter its grades.')
                    ->warning(),
                ['classes' => 1],
            );
        }
    }

    public function gradeCorrectionRequestResolved(GradeChangeRequest $request, User $registrar, string $recordedCode): void
    {
        $request->loadMissing(['roster.section.courseRevision.course', 'row.courseEnrollment.enrollment.studentProfile', 'faculty']);
        $roster = $request->roster;
        $faculty = $request->faculty;

        if (! $roster instanceof GradeRoster || ! $faculty instanceof User) {
            return;
        }

        $label = $this->classLabel($roster);
        $student = $request->row?->courseEnrollment?->enrollment?->studentProfile;
        $studentName = collect([$student?->last_name, $student?->first_name])->filter()->implode(', ');
        $subjectContext = collect([$studentName !== '' ? $studentName : null, $label !== '' ? $label : null])->filter()->implode(' · ');

        $this->send(
            $faculty,
            Notification::make()
                ->title('Grade correction recorded')
                ->body(trim(($subjectContext !== '' ? "{$registrar->getFilamentName()} recorded the official grade correction ({$recordedCode}) for {$subjectContext}." : "{$registrar->getFilamentName()} recorded the official grade correction ({$recordedCode}).")))
                ->success(),
            ['roster' => $roster->id],
        );
    }

    public function gradeChangeRequestDeclined(GradeChangeRequest $request, User $registrar): void
    {
        $request->loadMissing(['roster.section.courseRevision.course', 'row.courseEnrollment.enrollment.studentProfile', 'faculty']);
        $roster = $request->roster;
        $faculty = $request->faculty;

        if (! $roster instanceof GradeRoster || ! $faculty instanceof User) {
            return;
        }

        $label = $this->classLabel($roster);
        $student = $request->row?->courseEnrollment?->enrollment?->studentProfile;
        $studentName = collect([$student?->last_name, $student?->first_name])->filter()->implode(', ');
        $isCorrection = $request->request_type === GradeChangeRequest::TypeCorrection;
        $title = $isCorrection ? 'Grade correction request declined' : 'Grade reopening request declined';
        $context = collect([
            $isCorrection && $studentName !== '' ? $studentName : null,
            $label !== '' ? $label : null,
        ])->filter()->implode(' · ');
        $reply = trim((string) ($request->reply ?? ''));

        $this->send(
            $faculty,
            Notification::make()
                ->title($title)
                ->body(trim(($context !== '' ? "{$context} — " : '')."{$registrar->getFilamentName()}: {$reply}"))
                ->info(),
            ['roster' => $roster->id],
        );
    }

    private function classLabel(GradeRoster $roster): string
    {
        $roster->loadMissing('section.courseRevision.course');

        return trim(implode(' · ', array_filter([
            trim((string) ($roster->section?->courseRevision?->course?->code ?? '')),
            trim((string) ($roster->section?->code ?? '')),
        ])));
    }

    private function displayDateTime(?DateTimeInterface $value): string
    {
        return $value === null
            ? ''
            : CarbonImmutable::instance($value)->setTimezone(DisplayDate::timezone())->format('M j, Y g:i A');
    }

    /**
     * @param  array<string, int|string>  $parameters
     */
    private function send(User $faculty, Notification $notification, array $parameters, bool $sendAfterCommit = true): void
    {
        $url = WorkspaceNotificationMeta::relativeUrl(self::RouteName, $parameters);

        if ($url !== null) {
            $notification->actions([
                Action::make('openClassGrades')
                    ->label('Open Class list & grades')
                    ->url($url),
            ]);
        }

        WorkspaceNotificationMeta::tag($notification, User::StaffRoleFaculty);

        if ($sendAfterCommit) {
            DB::afterCommit(fn () => $notification->sendToDatabase($faculty));

            return;
        }

        $notification->sendToDatabase($faculty);
    }
}
