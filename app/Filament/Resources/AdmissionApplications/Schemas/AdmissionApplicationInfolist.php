<?php

namespace App\Filament\Resources\AdmissionApplications\Schemas;

use App\Filament\Resources\AdmissionApplications\Pages\ViewAdmissionApplication;
use App\Filament\Resources\AdmissionCycles\Schemas\AdmissionCycleForm;
use App\Models\AdmissionApplication;
use App\Models\AdmissionCycle;
use App\Models\AdmissionRequirement;
use App\Models\DocumentEvidence;
use App\Models\PreliminaryEvidenceReview;
use App\Models\Term;
use App\Support\AdmissionEvidenceViewer;
use Filament\Actions\Action;
use Filament\Infolists\Components\RepeatableEntry;
use Filament\Infolists\Components\RepeatableEntry\TableColumn;
use Filament\Infolists\Components\TextEntry;
use Filament\Schemas\Components\Actions;
use Filament\Schemas\Components\Grid;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Tabs;
use Filament\Schemas\Components\Tabs\Tab;
use Filament\Schemas\Components\View;
use Filament\Schemas\Schema;
use Illuminate\Database\Eloquent\Collection;

class AdmissionApplicationInfolist
{
    public static function configure(Schema $schema): Schema
    {
        $record = $schema->getRecord();

        if ($record instanceof AdmissionApplication) {
            $record->loadMissing([
                'submissionVersions.submitter',
                'submissionVersions.application',
                'decisions.decisionMaker',
                'decisions.successor',
                'decisions.supersededDecision',
                'decisions.application.submissionVersions',
                'enrollmentClearances.recorder',
                'enrollmentClearances.successor',
                'enrollmentClearances.application.submissionVersions',
                'correctionRequests.requester',
                'events.actor',
            ]);
        }

        return $schema
            ->columns(1)
            ->extraAttributes(['class' => 'tala-admission-record-schema'])
            ->components([
                View::make('filament.admin.admission-applications.record-header')
                    ->viewData(fn (AdmissionApplication $record, ViewAdmissionApplication $livewire): array => [
                        'application' => $record,
                        'steps' => $livewire->processEvaluation(),
                        'canNotify' => (bool) auth()->user()?->can('review', $record),
                    ])
                    ->columnSpanFull(),
                Tabs::make('ApplicantRecord')
                    ->contained(false)
                    ->extraAttributes(['class' => 'tala-applicant-record-tabs'])
                    ->tabs([
                        Tab::make('Application & documents')
                            ->icon('heroicon-o-document-text')
                            ->schema([
                                Section::make('Preliminary evidence')
                                    ->icon('heroicon-o-document-check')
                                    ->iconColor('primary')
                                    ->compact()
                                    ->schema([
                                        RepeatableEntry::make('evidenceVersions')
                                            ->hiddenLabel()
                                            ->state(fn (AdmissionApplication $record) => self::currentEvidence($record))
                                            ->table([
                                                TableColumn::make('Requirement'),
                                                TableColumn::make('Copy / Uploaded'),
                                                TableColumn::make('Current review result'),
                                                TableColumn::make('Actions')->hiddenHeaderLabel(),
                                            ])
                                            ->schema(self::evidenceSchema())
                                            ->extraAttributes(['class' => 'tala-evidence-table'])
                                            ->placeholder('No preliminary review copy submitted.')
                                            ->columnSpanFull(),
                                    ]),
                                Grid::make(['default' => 1, 'lg' => 2])
                                    ->extraAttributes(['class' => 'items-stretch'])
                                    ->schema([
                                        Section::make('Personal Information')
                                            ->icon('heroicon-o-user')
                                            ->iconColor('primary')
                                            ->compact()
                                            ->extraAttributes(['class' => 'h-full'])
                                            ->schema([
                                                TextEntry::make('legal_name')
                                                    ->label('Legal name')
                                                    ->state(fn (AdmissionApplication $record): string => collect([
                                                        $record->first_name,
                                                        $record->middle_name,
                                                        $record->last_name,
                                                        $record->extension_name,
                                                    ])->filter()->implode(' ')),
                                                TextEntry::make('email')->label('Verified account email')->copyable(),
                                                TextEntry::make('phone')->label('Mobile'),
                                                TextEntry::make('birth_date')->label('Birth date')->date()->placeholder('Not provided'),
                                                TextEntry::make('current_locality')
                                                    ->label('Current locality')
                                                    ->state(fn (AdmissionApplication $record): string => collect([
                                                        $record->current_city_municipality,
                                                        $record->current_province,
                                                    ])->filter()->implode(', '))
                                                    ->columnSpanFull(),
                                            ])
                                            ->columns(['default' => 1, 'sm' => 2]),
                                        Section::make('Educational Information')
                                            ->icon('heroicon-o-academic-cap')
                                            ->iconColor('primary')
                                            ->compact()
                                            ->extraAttributes(['class' => 'h-full'])
                                            ->schema([
                                                TextEntry::make('prior_school_name')->label('Previous school attended')->columnSpanFull(),
                                                TextEntry::make('credential_basis')->label('Admission qualification')
                                                    ->formatStateUsing(fn (string $state, AdmissionApplication $record): string => AdmissionApplication::admissionQualificationOptions((string) $record->application_path)[$state]
                                                        ?? str($state)->lower()->headline()->toString())
                                                    ->columnSpanFull(),
                                                TextEntry::make('prior_school_completion_year')->label('Graduation year')->placeholder('Not provided'),
                                                TextEntry::make('lrn')->label('LRN')->placeholder('Not provided'),
                                            ])
                                            ->columns(['default' => 1, 'sm' => 2]),
                                        Section::make('Application Choice')
                                            ->icon('heroicon-o-clipboard-document-list')
                                            ->iconColor('primary')
                                            ->compact()
                                            ->collapsible()
                                            ->collapsed()
                                            ->extraAttributes(['class' => 'h-full'])
                                            ->schema([
                                                TextEntry::make('admissionCycle.label')->label('Admission cycle')->columnSpanFull(),
                                                TextEntry::make('term.label')->label('Academic Year')
                                                    ->formatStateUsing(fn (?string $state, AdmissionApplication $record): ?string => $record->term instanceof Term ? AdmissionCycleForm::academicYearOptionLabel($record->term) : $state),
                                                TextEntry::make('application_path')->label('Student type')->formatStateUsing(fn (string $state): string => AdmissionCycle::studentTypeLabel($state)),
                                                TextEntry::make('program.name')->label('Program')->columnSpanFull(),
                                            ])
                                            ->columns(['default' => 1, 'sm' => 2]),
                                        Section::make('Emergency Contact')
                                            ->icon('heroicon-o-phone')
                                            ->iconColor('primary')
                                            ->compact()
                                            ->extraAttributes(['class' => 'h-full'])
                                            ->schema([
                                                TextEntry::make('guardian_full_name')->label('Parent, guardian or emergency contact')->placeholder('Not provided')->columnSpanFull(),
                                                TextEntry::make('guardian_relationship')->label('Relationship')->placeholder('Not provided'),
                                                TextEntry::make('guardian_mobile')->label('Contact mobile')->placeholder('Not provided'),
                                            ])
                                            ->columns(['default' => 1, 'sm' => 2]),
                                    ]),
                            ]),
                        Tab::make('Record history')
                            ->icon('heroicon-o-clock')
                            ->schema([
                                View::make('filament.admin.admission-applications.activity-evidence')
                                    ->viewData(fn (AdmissionApplication $record): array => [
                                        'application' => $record,
                                        'events' => $record->events->sortByDesc('occurred_at')->values(),
                                        'timezone' => config('app.display_timezone'),
                                    ]),
                            ]),
                    ])
                    ->columnSpanFull(),
            ]);
    }

    private static function currentEvidence(AdmissionApplication $application): Collection
    {
        $set = $application->currentSubmissionVersion?->requirementSet;
        if (! $set) {
            return $application->evidenceVersions->sortByDesc('id')->unique('admission_requirement_id')->values();
        }

        $preliminaryRequirements = $set->requirements
            ->filter(fn (AdmissionRequirement $requirement): bool => $requirement->requiresPreliminaryUpload())
            ->sortBy('display_order');

        $rows = collect();
        $coveredRequirementIds = collect();

        foreach ($preliminaryRequirements as $requirement) {
            $coveredRequirementIds->push($requirement->id);
            $evidence = $application->evidenceVersions
                ->where('admission_requirement_id', $requirement->id)
                ->sortByDesc('id')
                ->first();

            if ($evidence) {
                $rows->push($evidence);
            } else {
                $missing = new DocumentEvidence([
                    'admission_application_id' => $application->id,
                    'admission_requirement_id' => $requirement->id,
                ]);
                $missing->exists = false;
                $missing->id = null;
                $missing->setRelation('admissionApplication', $application);
                $missing->setRelation('admissionRequirement', $requirement);
                $missing->setRelation('preliminaryReviews', collect());
                $rows->push($missing);
            }
        }

        return new Collection($rows->all());
    }

    private static function evidenceSchema(): array
    {
        return [
            TextEntry::make('admissionRequirement.label')->label('Requirement')->weight('semibold'),
            TextEntry::make('version_status')->label('Copy / Uploaded')
                ->state(function (DocumentEvidence $record): string {
                    if (! $record->exists || $record->id === null) {
                        return 'Missing copy — not uploaded';
                    }

                    $application = $record->admissionApplication;
                    if ($application && $application->relationLoaded('evidenceVersions')) {
                        $isCurrent = $application->evidenceVersions
                            ->where('admission_requirement_id', $record->admission_requirement_id)
                            ->max('id') === $record->id;

                        return $isCurrent ? 'Current evidence' : 'Superseded — retained history';
                    }

                    return DocumentEvidence::query()
                        ->where('admission_application_id', $record->admission_application_id)
                        ->where('admission_requirement_id', $record->admission_requirement_id)
                        ->where('id', '>', $record->id)->exists() ? 'Superseded — retained history' : 'Current evidence';
                })
                ->badge(fn (DocumentEvidence $record): bool => ! $record->exists || $record->id === null)
                ->color(fn (DocumentEvidence $record): ?string => (! $record->exists || $record->id === null) ? 'danger' : null)
                ->helperText(fn (DocumentEvidence $record): ?string => $record->uploaded_at?->timezone(config('app.display_timezone'))->format('M j, Y · g:i A')),
            TextEntry::make('review_history')->label('Current review result')
                ->state(function (DocumentEvidence $record): string {
                    if (! $record->exists || $record->id === null) {
                        return 'Missing preliminary copy';
                    }

                    $currentReview = $record->admissionApplication->currentPreliminaryReview($record);

                    if ($currentReview === null) {
                        return 'Awaiting preliminary review';
                    }

                    return $currentReview->result === PreliminaryEvidenceReview::ResultAccepted
                        ? 'Review copy accepted'
                        : str($currentReview->result)->headline()->toString();
                })
                ->badge()
                ->color(function (DocumentEvidence $record): string {
                    if (! $record->exists || $record->id === null) {
                        return 'warning';
                    }

                    $currentReview = $record->admissionApplication->currentPreliminaryReview($record);

                    return match ($currentReview?->result) {
                        PreliminaryEvidenceReview::ResultAccepted => 'success',
                        PreliminaryEvidenceReview::ResultActionNeeded => 'warning',
                        PreliminaryEvidenceReview::ResultUnderReview => 'warning',
                        default => 'gray',
                    };
                })
                ->helperText(function (DocumentEvidence $record): ?string {
                    if (! $record->exists || $record->id === null) {
                        return 'Cannot record review without submitted copy. Request via scoped correction.';
                    }

                    $currentReview = $record->preliminaryReviews->first(fn (PreliminaryEvidenceReview $review): bool => $review->successor === null);
                    if ($currentReview === null) {
                        return null;
                    }
                    if ($record->admissionApplication->currentPreliminaryReview($record) === null) {
                        return 'Earlier review is retained. This corrected source awaits Registrar review.';
                    }

                    $reviewerName = $currentReview->reviewer?->getFilamentName() ?? 'Reviewer unavailable';
                    $reviewedTime = $currentReview->reviewed_at->timezone(config('app.display_timezone'))->format('M j, Y g:i A');

                    return collect([
                        $currentReview->reason,
                        "{$reviewerName} · {$reviewedTime}",
                    ])->filter()->implode("\n");
                }),
            Actions::make([
                Action::make('reviewEvidenceRow')
                    ->label('Review')
                    ->extraAttributes(fn (DocumentEvidence $record): array => ['aria-label' => e('Review '.($record->admissionRequirement?->label ?? 'evidence').' copy '.$record->id)])
                    ->button()
                    ->color('gray')
                    ->icon('heroicon-o-document-magnifying-glass')
                    ->visible(fn (DocumentEvidence $record): bool => (bool) $record->exists && $record->id !== null
                        && $record->admissionApplication?->application_state === AdmissionApplication::StateSubmitted
                        && $record->admissionApplication->reviewHasStarted()
                        && (bool) auth()->user()?->can('review', $record->admissionApplication)
                    )
                    ->action(fn (DocumentEvidence $record, ViewAdmissionApplication $livewire) => $livewire->replaceMountedAction('reviewApplication')
                    ),
                AdmissionEvidenceViewer::configure(Action::make('viewEvidence')->label('View')->iconButton()->tooltip('View copy')->color('gray')->icon('heroicon-o-eye')
                    ->extraAttributes(fn (DocumentEvidence $record): array => ['aria-label' => e('View '.($record->admissionRequirement?->label ?? 'evidence').' copy '.$record->id)])
                    ->visible(fn (DocumentEvidence $record): bool => $record->id !== null && AdmissionEvidenceViewer::canView($record)),
                    fn (DocumentEvidence $record): DocumentEvidence => $record, 'Private applicant evidence for authorized Registrar review. If your browser cannot display the file, download it below.'),
                Action::make('downloadEvidence')->label('Download')->iconButton()->tooltip('Download copy')->color('gray')->icon('heroicon-o-arrow-down-tray')
                    ->extraAttributes(fn (DocumentEvidence $record): array => ['aria-label' => e('Download '.($record->admissionRequirement?->label ?? 'evidence').' copy '.$record->id)])
                    ->visible(fn (DocumentEvidence $record): bool => (bool) $record->exists && $record->id !== null)
                    ->url(fn (DocumentEvidence $record): ?string => $record->id ? route('admissions.evidence.download', ['evidence' => $record]) : null),
            ])->extraAttributes(['class' => 'tala-evidence-actions']),
        ];
    }
}
