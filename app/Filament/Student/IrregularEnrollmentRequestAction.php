<?php

namespace App\Filament\Student;

use App\Actions\Academics\IrregularStudentReasons;
use App\Actions\Academics\OfficialCourseResultProjection;
use App\Actions\Enrollment\RegistrationClassChoices;
use App\Actions\Enrollment\SubmitIrregularEnrollmentRequest;
use App\Filament\Student\Pages\Academics;
use App\Models\CurriculumEntry;
use App\Models\Enrollment;
use App\Models\IrregularEnrollmentRequest;
use App\Models\Section;
use App\Models\User;
use Closure;
use Filament\Actions\Action;
use Filament\Forms\Components\Checkbox;
use Filament\Forms\Components\CheckboxList;
use Filament\Forms\Components\FileUpload;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\ToggleButtons;
use Filament\Notifications\Notification;
use Filament\Schemas\Components\Component;
use Filament\Schemas\Components\Section as SchemaSection;
use Filament\Schemas\Components\Text;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Components\View as SchemaView;
use Filament\Schemas\Components\Wizard\Step;
use Filament\Support\Enums\GridDirection;
use Filament\Support\Enums\Width;
use Filament\Support\Exceptions\Halt;
use Illuminate\Support\Collection;
use Illuminate\Validation\ValidationException;

/**
 * Student "Enroll as irregular" request wizard (#99 Scope 11).
 *
 * Uses a 2-step flow (Choose subjects → Review & submit) when no supporting document
 * upload is needed, and a 3-step flow (Confirm reason → Choose subjects → Review & submit)
 * for Returnees or Shiftees requiring documentation.
 */
class IrregularEnrollmentRequestAction
{
    /** @param Closure(): ?Enrollment $case */
    public static function make(Closure $case): Action
    {
        return Action::make('applyAsIrregular')
            ->label(fn (): string => self::request($case()) !== null ? 'Edit irregular application' : 'Apply as irregular')
            ->icon('heroicon-o-pencil-square')
            ->color('primary')
            ->visible(fn (): bool => self::canApply($case()))
            ->modalHeading(fn (): string => 'Apply for irregular enrollment – '.collect([$case()?->term?->label, $case()?->term?->academicYear?->label])->filter()->implode(', '))
            ->modalDescription(fn (): ?string => ($request = self::request($case())) !== null ? 'Returned for correction: '.$request->return_reason : 'Your status: '.self::review($case())['status_label'])
            ->modalWidth(Width::FourExtraLarge)
            ->stickyModalHeader()
            ->stickyModalFooter()
            ->modalSubmitActionLabel('Submit irregular application')
            ->fillForm(function () use ($case): array {
                $resolvedCase = $case();
                $availableSectionIds = $resolvedCase instanceof Enrollment
                    ? self::choices()->studentSelectableSections($resolvedCase)
                        ->pluck('id')
                        ->map(fn (mixed $id): int => (int) $id)
                        ->all()
                    : [];
                $prefilledSectionIds = self::request($resolvedCase)?->sectionIds() ?? self::mandatorySectionDefaults($resolvedCase);

                return [
                    'section_ids' => array_values(array_intersect(array_map('intval', $prefilledSectionIds), $availableSectionIds)),
                    'student_remarks' => self::request($resolvedCase)?->student_remarks,
                    'subject_year_filter' => 'all',
                ];
            })
            ->steps(function () use ($case): array {
                $resolvedCase = $case();
                $needsDocs = self::needsSupportingDocuments($resolvedCase);

                if ($needsDocs) {
                    return [
                        Step::make('Confirm reason')
                            ->description('Why you are irregular')
                            ->schema([
                                SchemaView::make('filament.student.pages.irregular-request-reason')
                                    ->viewData(fn (): array => ['case' => $case(), 'review' => self::review($case())]),
                                Textarea::make('student_remarks')->label('Additional remarks (optional)')->rows(2)->maxLength(1000),
                                FileUpload::make('supporting_documents')
                                    ->label('Supporting documents')
                                    ->helperText(fn (): string => self::supportingDocumentsHelperText($case()))
                                    ->disk('local')
                                    ->directory('irregular-requests')
                                    ->visibility('private')
                                    ->acceptedFileTypes(['application/pdf', 'image/jpeg', 'image/png'])
                                    ->maxSize(10240)
                                    ->maxFiles(3)
                                    ->multiple(),
                                Checkbox::make('confirm_reason')
                                    ->label('I confirm that the information above is correct and I understand that I will be enrolled as irregular for this term.')
                                    ->accepted()
                                    ->required(),
                            ]),
                        Step::make('Choose subjects')
                            ->description('Retakes and eligible subjects')
                            ->schema(self::subjectSelectionSchema($case, showReasonBanner: false)),
                        Step::make('Review & submit')
                            ->description('Final check')
                            ->schema(self::reviewStepSchema($case, showRemarksField: false)),
                    ];
                }

                return [
                    Step::make('Choose subjects')
                        ->description('Retakes and eligible subjects')
                        ->schema(self::subjectSelectionSchema($case, showReasonBanner: true)),
                    Step::make('Review & submit')
                        ->description('Final check')
                        ->schema(self::reviewStepSchema($case, showRemarksField: true)),
                ];
            })
            ->action(function (array $data) use ($case): void {
                $actor = auth()->user();
                abort_unless($actor instanceof User, 403);
                try {
                    app(SubmitIrregularEnrollmentRequest::class)->execute(
                        $case(),
                        $actor,
                        array_map('intval', $data['section_ids'] ?? []),
                        $data['student_remarks'] ?? null,
                        array_values(array_filter((array) ($data['supporting_documents'] ?? []))),
                    );
                } catch (ValidationException $exception) {
                    Notification::make()->title('Your application was not submitted')->body(collect($exception->errors())->flatten()->first())->danger()->send();

                    throw new Halt;
                }

                Notification::make()
                    ->title('Your irregular application has been submitted')
                    ->body('Please wait for Registrar approval.')
                    ->success()
                    ->send();
            });
    }

    /**
     * @param  Closure(): ?Enrollment  $case
     * @return list<Component>
     */
    private static function subjectSelectionSchema(Closure $case, bool $showReasonBanner): array
    {
        return array_values(array_filter([
            $showReasonBanner
                ? SchemaView::make('filament.student.pages.irregular-reason-banner')
                    ->viewData(fn (): array => ['case' => $case(), 'review' => self::review($case())])
                : null,
            Text::make('Mandatory retakes are pre-selected at the top of the list—keep one open class selected for each retake (you can switch sections if needed). Locked subjects show the prerequisite, corequisite, or full-class status.'),
            SchemaSection::make('Mandatory retakes not offered or full this term')
                ->compact()
                ->description('These mandatory retakes have no open class seats this term. You may still submit your remaining subjects and the Registrar will assist you.')
                ->schema(fn (): array => array_map(
                    fn (string $line): Text => Text::make($line)->color('gray'),
                    self::unavailableMandatoryRetakes($case()),
                ))
                ->visible(fn (): bool => self::unavailableMandatoryRetakes($case()) !== []),
            SchemaView::make('filament.student.pages.irregular-selection-status')
                ->viewData(fn (Get $get): array => self::selectionStatusData($case(), $get('section_ids') ?? [])),
            ToggleButtons::make('subject_year_filter')
                ->label('Filter by year level')
                ->options(fn (): array => self::yearFilterOptions($case()))
                ->default('all')
                ->inline()
                ->live()
                ->dehydrated(false)
                ->visible(fn (): bool => count(self::yearFilterOptions($case())) > 1),
            CheckboxList::make('section_ids')
                ->label('Subjects and classes')
                ->options(fn (Get $get): array => self::studentOptions($case(), $get('section_ids') ?? [], $get('subject_year_filter') ?? 'all'))
                ->descriptions(fn (): array => self::optionDescriptions($case()))
                ->disableOptionWhen(fn (string $value, Get $get): bool => self::isLocked($case(), (int) $value, $get('section_ids') ?? []))
                ->searchable()
                ->searchPrompt('Search by subject code, title, or section...')
                ->columns(['default' => 1, 'md' => 2])
                ->gridDirection(GridDirection::Row)
                ->extraAttributes(fn (Get $get): array => [
                    'class' => 'tala-card-picker',
                    'wire:key' => 'irregular-subject-picker-'.md5((string) ($get('subject_year_filter') ?? 'all')),
                ])
                ->live()
                ->afterStateUpdated(function (CheckboxList $component): void {
                    $component->getLivewire()->resetErrorBag($component->getStatePath());
                })
                ->required()
                ->rule(fn (): Closure => function (string $attribute, mixed $value, Closure $fail) use ($case): void {
                    $resolvedCase = $case();
                    $selectedIds = array_values(array_filter(array_map('intval', (array) $value)));
                    $evaluation = self::choices()->evaluateSelection($resolvedCase, $selectedIds);

                    if ($evaluation['duplicate_courses'] !== []) {
                        $fail($evaluation['duplicate_courses'][0]['detail'].'.');

                        return;
                    }

                    $missing = self::missingRetakes($resolvedCase, $selectedIds);
                    if ($missing !== []) {
                        $fail('You must retake '.implode(', ', $missing).'. Choose an open class for each.');

                        return;
                    }

                    $options = self::choices()->sectionOptions($resolvedCase, $selectedIds);
                    foreach ($selectedIds as $sectionId) {
                        $label = (string) ($options[$sectionId] ?? '');
                        if (str_contains($label, 'unmet') || str_contains($label, 'Already passed')) {
                            $fail(str($label)->afterLast(' · ').'.');

                            return;
                        }
                    }

                    if ($evaluation['clashes'] !== []) {
                        $fail('Schedule clash detected: '.collect($evaluation['clashes'])->pluck('detail')->implode('; ').'.');

                        return;
                    }

                    if ($evaluation['over_unit_limit']) {
                        $fail('Selected subjects ('.self::formatUnits((float) $evaluation['selected_units']).' units) exceed your maximum allowed load of '.self::formatUnits((float) $evaluation['max_units']).' units for this term.');
                    }
                }),
            SchemaView::make('filament.student.pages.irregular-passed-courses')
                ->viewData(fn (): array => [
                    'passedCourses' => self::passedOfferedCourses($case()),
                    'studyPlanUrl' => Academics::getUrl(array_filter(['view' => 'plan', 'enrollmentTerm' => $case()?->term_id]), panel: 'student'),
                ])
                ->visible(fn (): bool => self::passedOfferedCourses($case()) !== []),
            Text::make('Tuition is assessed per unit by Accounting after the Registrar approves your subjects.'),
        ]));
    }

    /**
     * @param  Closure(): ?Enrollment  $case
     * @return list<Component>
     */
    private static function reviewStepSchema(Closure $case, bool $showRemarksField): array
    {
        return array_values(array_filter([
            SchemaView::make('filament.student.pages.irregular-request-review')
                ->viewData(fn (Get $get): array => [
                    'case' => $case(),
                    'review' => self::review($case()),
                    'sections' => self::sections($case(), $get('section_ids') ?? []),
                    'summary' => self::summary($case(), $get('section_ids') ?? []),
                ]),
            $showRemarksField
                ? Textarea::make('student_remarks')->label('Additional remarks (optional)')->rows(2)->maxLength(1000)
                : null,
            Checkbox::make('understand_charges')
                ->label(fn (): string => 'I understand that I am applying as an irregular student for '.collect([$case()?->term?->label, $case()?->term?->academicYear?->label])->filter()->implode(' ').' and I will be charged per unit.')
                ->accepted()
                ->required(),
            Checkbox::make('confirm_subjects')
                ->label('I confirm that my selected subjects are correct.')
                ->accepted()
                ->required(),
            Text::make('After you submit, you cannot edit your subjects unless the Registrar returns your application for correction.'),
        ]));
    }

    private static function choices(): RegistrationClassChoices
    {
        return app(RegistrationClassChoices::class);
    }

    public static function canApply(?Enrollment $case): bool
    {
        if ($case === null
            || $case->canonical_outcome !== Enrollment::OutcomeInProgress
            || $case->selection_basis !== Enrollment::SelectionIndividuallyAdvised
            || $case->current_proposal_version_id !== null
            || $case->studentProfile === null
            || $case->admissionApplication !== null) {
            return false;
        }

        if (app(IrregularStudentReasons::class)->hasMissingPriorHistory($case->studentProfile, $case->term)) {
            return false;
        }

        $request = IrregularEnrollmentRequest::query()->where('enrollment_id', $case->id)->first();

        return $request === null || $request->state === IrregularEnrollmentRequest::StateReturned;
    }

    /** @return array<string, mixed> */
    private static function review(?Enrollment $case): array
    {
        if ($case?->studentProfile === null) {
            return [
                'is_irregular' => false,
                'status_label' => 'Regular',
                'reasons' => [],
                'primary' => null,
                'failure_origins' => [],
                'has_missing_prior_history' => false,
                'missing_prior_history_reason' => null,
            ];
        }

        return app(IrregularStudentReasons::class)->forStudent($case->studentProfile, $case->term);
    }

    private static function request(?Enrollment $case): ?IrregularEnrollmentRequest
    {
        return $case !== null
            ? IrregularEnrollmentRequest::query()->where('enrollment_id', $case->id)->where('state', IrregularEnrollmentRequest::StateReturned)->first()
            : null;
    }

    private static function hasAlreadyAppliedShift(?Enrollment $case): bool
    {
        $student = $case?->studentProfile;

        return $student !== null
            && app(IrregularStudentReasons::class)->activeUnenrolledShift($student) !== null;
    }

    private static function needsSupportingDocuments(?Enrollment $case): bool
    {
        $reasons = collect(self::review($case)['reasons']);

        if ($reasons->contains('code', IrregularStudentReasons::ReasonReturnee)) {
            return true;
        }

        return $reasons->contains('code', IrregularStudentReasons::ReasonShiftee)
            && ! self::hasAlreadyAppliedShift($case);
    }

    private static function supportingDocumentsHelperText(?Enrollment $case): string
    {
        $base = self::hasAlreadyAppliedShift($case)
            ? 'Returnees: LOA letter or medical certificate. Not needed for Registrar-applied program shifts, failed, dropped or INC subjects. PDF, JPEG or PNG; up to 10 MiB each.'
            : 'Returnees: LOA letter or medical certificate. Shiftees: shifting approval letter. Not needed for failed, dropped or INC subjects. PDF, JPEG or PNG; up to 10 MiB each.';

        $existing = array_values(array_filter((array) (self::request($case)?->supporting_documents ?? [])));
        if ($existing === []) {
            return $base;
        }

        $count = count($existing);
        $filesLabel = $count.' previously uploaded '.str('document')->plural($count);

        return "Previously uploaded ({$filesLabel}) will be kept unless you upload replacement files. {$base}";
    }

    /** @return list<array{course_id: int, code: string, title: string}> */
    private static function passedOfferedCourses(?Enrollment $case): array
    {
        if (! $case instanceof Enrollment) {
            return [];
        }

        return self::choices()->passedOfferedCourses($case);
    }

    /** @return array<string, string> */
    private static function yearFilterOptions(?Enrollment $case): array
    {
        if (! $case instanceof Enrollment) {
            return ['all' => 'All years'];
        }

        $years = self::choices()->studentSelectableSections($case)
            ->map(fn (Section $section): ?string => filled($section->termOffering?->curriculumEntry?->year_level)
                ? (string) $section->termOffering->curriculumEntry->year_level
                : null)
            ->filter()
            ->unique()
            ->sortBy(function (string $value): array {
                $parsed = CurriculumEntry::parseYearLevelNumber($value);

                return [$parsed > 0 ? $parsed : PHP_INT_MAX, $value];
            })
            ->mapWithKeys(fn (string $value): array => [$value => is_numeric($value) ? 'Year '.$value : $value])
            ->all();

        return ['all' => 'All years', ...$years];
    }

    /**
     * Groups and orders student-selectable options cleanly:
     * (1) Mandatory retakes -> (2) Eligible subjects (year-filtered) -> (3) Locked (Prereq / Coreq / Full).
     * Excludes Already passed / credited rows from the CheckboxList.
     *
     * @param  list<int|string>  $selected
     * @return array<int, string>
     */
    private static function studentOptions(?Enrollment $case, array $selected, ?string $yearFilter = 'all'): array
    {
        if (! $case instanceof Enrollment) {
            return [];
        }

        $choices = self::choices();
        $rawChoices = $choices->forCase($case);
        $satisfiedCourseIds = $rawChoices['satisfiedCourseIds'];
        $baseOptions = $choices->sectionOptions($case, $selected, $rawChoices);
        $mandatory = self::mandatoryCourseIds($case);
        $selectedIds = array_map('intval', $selected);
        $normalizedYear = filled($yearFilter) && $yearFilter !== 'all' ? (string) $yearFilter : null;

        $mandatoryGroup = collect();
        $eligibleGroup = collect();
        $lockedGroup = collect();

        foreach ($rawChoices['sections'] as $section) {
            $courseId = (int) ($section->termOffering?->courseSpecification()?->course_id ?? 0);
            $baseLabel = (string) ($baseOptions[$section->id] ?? $section->code);

            if (($courseId > 0 && $satisfiedCourseIds->contains($courseId)) || str_contains($baseLabel, 'Already passed')) {
                continue;
            }

            $isSelected = in_array((int) $section->id, $selectedIds, true);
            $isFull = $choices->seats($case, $section)['remaining'] <= 0;
            $isLocked = $choices->isSectionLocked($case, $section, $selected, $rawChoices, $baseOptions);
            $isMandatory = $mandatory->contains($courseId);

            if ($isMandatory && ! $isLocked) {
                $label = str_contains($baseLabel, 'Mandatory retake')
                    ? $baseLabel
                    : $baseLabel.' · Mandatory retake';
                $mandatoryGroup->push(['section' => $section, 'label' => $label]);

                continue;
            }

            $sectionYear = filled($section->termOffering?->curriculumEntry?->year_level)
                ? (string) $section->termOffering->curriculumEntry->year_level
                : null;
            if ($normalizedYear !== null && ! $isSelected && $sectionYear !== $normalizedYear) {
                continue;
            }

            if ($isLocked) {
                $label = $isFull && ! str_contains($baseLabel, 'Full')
                    ? $baseLabel.' · Full'
                    : $baseLabel;
                $lockedGroup->push(['section' => $section, 'label' => $label]);
            } else {
                $eligibleGroup->push(['section' => $section, 'label' => $baseLabel]);
            }
        }

        $sortGroup = fn (Collection $group): Collection => $group->sortBy(function (array $item) use ($choices): array {
            /** @var Section $section */
            $section = $item['section'];
            [$yearRank, $termRank] = $choices->curriculumPositionRank($section);
            $courseCode = (string) ($section->termOffering?->course()?->code ?? '');

            return [$yearRank, $termRank, $courseCode, (string) $section->code];
        });

        return $sortGroup($mandatoryGroup)
            ->concat($sortGroup($eligibleGroup))
            ->concat($sortGroup($lockedGroup))
            ->mapWithKeys(fn (array $item): array => [$item['section']->id => $item['label']])
            ->all();
    }

    /** @return array<int, string> */
    private static function optionDescriptions(?Enrollment $case): array
    {
        if (! $case instanceof Enrollment) {
            return [];
        }

        $choices = self::choices();
        $mandatory = self::mandatoryCourseIds($case);
        $descriptions = $choices->sectionDescriptions($case);
        $review = self::review($case);
        $originsByCourseId = collect($review['failure_origins'] ?? [])
            ->filter(fn (array $origin): bool => ($origin['course_id'] ?? null) !== null)
            ->keyBy(fn (array $origin): int => (int) $origin['course_id']);
        $originsByCode = collect($review['failure_origins'] ?? [])
            ->keyBy(fn (array $origin): string => (string) ($origin['course_code'] ?? ''));

        return $choices->studentSelectableSections($case)
            ->mapWithKeys(function (Section $section) use ($case, $choices, $mandatory, $descriptions, $originsByCourseId, $originsByCode): array {
                $seats = $choices->seats($case, $section);
                $courseId = (int) ($section->termOffering?->courseSpecification()?->course_id ?? 0);
                $courseCode = (string) ($section->termOffering?->course()?->code ?? '');
                $isMandatory = $mandatory->contains($courseId);
                $origin = $originsByCourseId->get($courseId) ?? $originsByCode->get($courseCode);
                $originLabel = is_array($origin) && filled($origin['label'] ?? null) ? (string) $origin['label'] : null;

                $meta = collect([
                    $isMandatory ? ($originLabel ? 'Mandatory retake ('.$originLabel.')' : 'Mandatory retake') : null,
                    $seats['remaining'].'/'.$seats['capacity'].' seats open',
                    $descriptions[$section->id] ?? null,
                ])->filter()->implode(' · ');

                return [$section->id => $meta];
            })
            ->all();
    }

    /** @param list<int|string> $selected */
    private static function isLocked(?Enrollment $case, int $sectionId, array $selected = []): bool
    {
        if (! $case instanceof Enrollment) {
            return true;
        }

        $choices = self::choices();
        $section = $choices->forCase($case)['sections']->firstWhere('id', $sectionId);
        if (! $section instanceof Section) {
            return true;
        }

        return $choices->isSectionLocked($case, $section, $selected);
    }

    /**
     * Mandatory retakes that cannot be self-selected because they have zero open sections this term
     * (either not offered or all offered sections are full).
     *
     * @return list<string>
     */
    private static function unavailableMandatoryRetakes(?Enrollment $case): array
    {
        $student = $case?->studentProfile;
        if ($student === null) {
            return [];
        }

        $mandatory = self::mandatoryCourseIds($case);
        if ($mandatory->isEmpty()) {
            return [];
        }

        $choices = self::choices();
        $sectionsByCourse = $choices->forCase($case)['sections']
            ->groupBy(fn (Section $section): int => (int) ($section->termOffering?->courseSpecification()?->course_id ?? 0));

        $unavailable = $mandatory
            ->map(function (int $courseId) use ($case, $choices, $sectionsByCourse): ?array {
                /** @var Collection<int, Section> $courseSections */
                $courseSections = $sectionsByCourse->get($courseId, collect());
                if ($courseSections->isEmpty()) {
                    return ['course_id' => $courseId, 'status' => 'Not offered this term'];
                }

                $hasOpenSeat = $courseSections->contains(
                    fn (Section $section): bool => $choices->seats($case, $section)['remaining'] > 0,
                );

                return $hasOpenSeat
                    ? null
                    : ['course_id' => $courseId, 'status' => 'All sections full (Registrar will assist)'];
            })
            ->filter()
            ->values();

        if ($unavailable->isEmpty()) {
            return [];
        }

        $latestByCourse = app(OfficialCourseResultProjection::class)
            ->forStudent($student)
            ->filter(fn (array $result): bool => $result['course_specification']?->course_id !== null)
            ->groupBy(fn (array $result): int => (int) $result['course_specification']->course_id)
            ->map(fn (Collection $attempts): array => $attempts->last());

        return $unavailable
            ->map(function (array $entry) use ($latestByCourse): string {
                $courseId = $entry['course_id'];
                $attempt = $latestByCourse->get($courseId);
                $specification = $attempt['course_specification'] ?? null;
                $code = (string) ($specification?->course?->code ?? 'Course #'.$courseId);
                $title = (string) ($specification?->title ?? 'Untitled subject');

                return "{$code} — {$title} · Mandatory retake · {$entry['status']}";
            })
            ->values()
            ->all();
    }

    /** @return Collection<int, int> */
    private static function mandatoryCourseIds(?Enrollment $case): Collection
    {
        return $case?->studentProfile !== null
            ? app(IrregularStudentReasons::class)->mandatoryRetakeCourseIds($case->studentProfile)
            : collect();
    }

    /** @return list<int> */
    private static function mandatorySectionDefaults(?Enrollment $case): array
    {
        if (! $case instanceof Enrollment) {
            return [];
        }

        $mandatory = self::mandatoryCourseIds($case);
        $choices = self::choices();

        return $choices->studentSelectableSections($case)
            ->filter(fn (Section $section): bool => $mandatory->contains((int) ($section->termOffering?->courseSpecification()?->course_id ?? 0))
                && $choices->seats($case, $section)['remaining'] > 0)
            ->unique(fn (Section $section): int => (int) $section->termOffering?->courseSpecification()?->course_id)
            ->pluck('id')
            ->map(fn (mixed $id): int => (int) $id)
            ->values()
            ->all();
    }

    /**
     * Only mandatory retakes that have at least one open seat are required in the student's selection.
     *
     * @param  list<int|string>  $selected
     * @return list<string>
     */
    private static function missingRetakes(?Enrollment $case, array $selected): array
    {
        if (! $case instanceof Enrollment) {
            return [];
        }

        $choices = self::choices();
        $sections = $choices->forCase($case)['sections'];
        $mandatory = self::mandatoryCourseIds($case);
        $chosenCourseIds = $sections->whereIn('id', array_map('intval', $selected))
            ->map(fn (Section $section): int => (int) ($section->termOffering?->courseSpecification()?->course_id ?? 0));

        return $sections
            ->filter(function (Section $section) use ($case, $choices, $mandatory, $chosenCourseIds): bool {
                $courseId = (int) ($section->termOffering?->courseSpecification()?->course_id ?? 0);

                return $mandatory->contains($courseId)
                    && $choices->seats($case, $section)['remaining'] > 0
                    && ! $chosenCourseIds->contains($courseId);
            })
            ->map(fn (Section $section): string => (string) $section->termOffering?->course()?->code)
            ->unique()
            ->values()
            ->all();
    }

    /**
     * @param  list<int|string>  $selected
     * @return Collection<int, Section>
     */
    private static function sections(?Enrollment $case, array $selected): Collection
    {
        if (! $case instanceof Enrollment) {
            return collect();
        }

        return self::choices()->forCase($case)['sections']->whereIn('id', array_map('intval', $selected))->values();
    }

    /**
     * @param  list<int|string>  $selected
     * @return array<string, mixed>
     */
    private static function selectionStatusData(?Enrollment $case, array $selected): array
    {
        if (! $case instanceof Enrollment) {
            return [
                'selectedUnits' => 0.0,
                'maxUnits' => null,
                'selectedUnitsLabel' => '0',
                'maxUnitsLabel' => null,
                'overUnitLimit' => false,
                'subjectCount' => 0,
                'meterLabel' => 'Selected: 0 units',
                'alerts' => [],
            ];
        }

        $choices = self::choices();
        $evaluation = $choices->evaluateSelection($case, $selected);
        $selectedUnits = (float) $evaluation['selected_units'];
        $maxUnits = $evaluation['max_units'] !== null ? (float) $evaluation['max_units'] : null;
        $selectedUnitsLabel = self::formatUnits($selectedUnits);
        $maxUnitsLabel = $maxUnits !== null ? self::formatUnits($maxUnits) : null;
        $meterLabel = $maxUnitsLabel !== null
            ? 'Selected: '.$selectedUnitsLabel.' / '.$maxUnitsLabel.' max units'
            : 'Selected: '.$selectedUnitsLabel.' units';

        $alerts = [];

        foreach ($evaluation['duplicate_courses'] as $duplicate) {
            $alerts[] = 'Duplicate subject: '.$duplicate['detail'].'.';
        }

        if ($evaluation['clashes'] !== []) {
            $alerts[] = 'Warning: schedule clash ('.collect($evaluation['clashes'])->pluck('detail')->implode('; ').').';
        }

        if ($evaluation['over_unit_limit'] && $maxUnitsLabel !== null) {
            $alerts[] = 'Warning: exceeds maximum allowed load of '.$maxUnitsLabel.' units.';
        }

        $missingRetakes = self::missingRetakes($case, $selected);
        if ($missingRetakes !== []) {
            $alerts[] = 'Mandatory retake missing: You must retake '.implode(', ', $missingRetakes).'.';
        }

        $selectedIds = array_values(array_filter(array_map('intval', $selected)));
        if ($selectedIds !== []) {
            $options = $choices->sectionOptions($case, $selectedIds);
            foreach ($selectedIds as $sectionId) {
                $label = (string) ($options[$sectionId] ?? '');
                if (str_contains($label, 'Coreq unmet')) {
                    $courseCode = (string) ($evaluation['sections']->firstWhere('id', $sectionId)?->termOffering?->course()?->code ?? 'Selected subject');
                    $alerts[] = 'Corequisite needed: '.$courseCode.' — '.str($label)->afterLast(' · ').'.';
                }
            }
        }

        return [
            'selectedUnits' => $selectedUnits,
            'maxUnits' => $maxUnits,
            'selectedUnitsLabel' => $selectedUnitsLabel,
            'maxUnitsLabel' => $maxUnitsLabel,
            'overUnitLimit' => (bool) $evaluation['over_unit_limit'],
            'subjectCount' => $evaluation['sections']->count(),
            'meterLabel' => $meterLabel,
            'alerts' => array_values(array_unique($alerts)),
        ];
    }

    /** @param list<int|string> $selected */
    private static function summary(?Enrollment $case, array $selected): string
    {
        $status = self::selectionStatusData($case, $selected);
        $parts = [
            $status['meterLabel'],
            $status['subjectCount'].' '.str('subject')->plural($status['subjectCount']),
        ];

        foreach ($status['alerts'] as $alert) {
            $parts[] = $alert;
        }

        return implode(' · ', $parts);
    }

    private static function formatUnits(float $units): string
    {
        return rtrim(rtrim(number_format($units, 2, '.', ''), '0'), '.');
    }
}
