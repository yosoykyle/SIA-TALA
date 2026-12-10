<?php

namespace App\Filament\Resources\AdmissionApplications\Pages;

use App\Filament\Pages\AssistedAdmissionApplication;
use App\Filament\Resources\AdmissionApplications\AdmissionApplicationResource;
use App\Models\AdmissionApplication;
use App\Models\User;
use App\Queries\Admissions\AdmissionQueueCounts;
use App\Queries\Admissions\AssistedDraftApplicantQuery;
use Filament\Actions\Action;
use Filament\Forms\Components\Select;
use Filament\Resources\Pages\ListRecords;
use Filament\Schemas\Components\Component;
use Filament\Schemas\Components\Tabs\Tab;
use Filament\Schemas\Components\View as SchemaView;
use Filament\Support\Facades\FilamentView;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Validation\ValidationException;

class ListAdmissionApplications extends ListRecords
{
    protected static string $resource = AdmissionApplicationResource::class;

    protected array $extraBodyAttributes = ['class' => 'tala-admissions-queue'];

    public static function canAccess(array $parameters = []): bool
    {
        return static::getResource()::canViewAny();
    }

    protected function authorizeAccess(): void
    {
        abort_unless(static::canAccess(), 403);
    }

    public function getBreadcrumb(): string
    {
        return 'Application queue';
    }

    /**
     * Hardcoded rather than inherited: the clustered resource's plural model label is also
     * "Admissions" (for queue-count labelling elsewhere), which collides with the cluster's own
     * breadcrumb label and makes Filament skip linking back to the Admissions dashboard (#80).
     *
     * @return array<string>
     */
    public function getBreadcrumbs(): array
    {
        return ['Admissions'];
    }

    protected function getHeaderActions(): array
    {
        $applicantLabel = fn (User $applicant): string => $applicant->getFilamentName().' · '.$applicant->email;
        $applicationLabel = fn (AdmissionApplication $application): string => $application->user->getFilamentName().' · '.$application->application_reference.' · '.$application->application_state;
        $referencedApplication = function (mixed $value): ?AdmissionApplication {
            if (! is_string($value) || ! preg_match('/^application:(\d+)$/D', $value, $matches)) {
                return null;
            }

            return AdmissionApplicationResource::getEloquentQuery()->with('user')
                ->whereNotNull('application_reference')->find($matches[1]);
        };

        return [
            Action::make('prepareAssistedDraft')
                ->label('Prepare assisted draft')
                ->icon('heroicon-o-user-plus')
                ->color('gray')
                ->outlined()
                ->modalSubmitActionLabel('Continue')
                ->modalDescription('Find an Applicant by name, email or application reference. Available drafts open for assistance; submitted applications open for Registrar review. Applicants submit their own drafts.')
                ->schema([
                    Select::make('applicant_id')
                        ->label('Applicant or application')
                        ->placeholder('Find an Applicant or application')
                        ->getSearchResultsUsing(function (string $search) use ($applicantLabel, $applicationLabel): array {
                            $search = trim($search);

                            if (str_starts_with(strtoupper($search), 'APP-')) {
                                return AdmissionApplicationResource::getEloquentQuery()->with('user')
                                    ->where('application_reference', 'like', $search.'%')
                                    ->latest('id')->limit(50)->get()
                                    ->mapWithKeys(fn (AdmissionApplication $application): array => ['application:'.$application->id => $applicationLabel($application)])
                                    ->all();
                            }

                            return app(AssistedDraftApplicantQuery::class)->eligible()
                                ->where(fn (Builder $query): Builder => $query->where('email', 'like', "%{$search}%")->orWhere('name', 'like', "%{$search}%"))
                                ->orderBy('email')->limit(50)->get()
                                ->mapWithKeys(fn (User $applicant): array => [$applicant->id => $applicantLabel($applicant)])
                                ->all();
                        })
                        ->getOptionLabelUsing(function (mixed $value) use ($applicantLabel, $applicationLabel, $referencedApplication): ?string {
                            if ($application = $referencedApplication($value)) {
                                return $applicationLabel($application);
                            }

                            $applicant = app(AssistedDraftApplicantQuery::class)->eligible()->find($value);

                            return $applicant instanceof User ? $applicantLabel($applicant) : null;
                        })
                        ->searchable()
                        ->helperText('Use the APP-… reference from the application receipt to find a submitted case. Name and email searches show Applicants available for draft assistance.')
                        ->noSearchResultsMessage('No match found. Check the application reference, or use the name or email of an eligible Applicant.')
                        ->required(),
                ])
                ->visible(fn (): bool => AssistedAdmissionApplication::canAccess())
                ->action(function (array $data) use ($referencedApplication): void {
                    $application = $referencedApplication($data['applicant_id']);

                    if ($application instanceof AdmissionApplication) {
                        if (! AdmissionApplicationResource::canView($application)) {
                            throw ValidationException::withMessages(['applicant_id' => 'This application is unavailable for Registrar review. Search again.']);
                        }

                        if ($application->application_state !== AdmissionApplication::StateDraft) {
                            $url = AdmissionApplicationResource::getUrl('view', ['record' => $application]);
                            $this->redirect($url, navigate: FilamentView::hasSpaMode($url));

                            return;
                        }

                        if (! app(AssistedDraftApplicantQuery::class)->eligible($application->id)->whereKey($application->user_id)->exists()) {
                            throw ValidationException::withMessages(['applicant_id' => 'This draft is no longer available for assistance. Search again for an eligible account.']);
                        }

                        $url = AssistedAdmissionApplication::getUrl(['applicant' => $application->user_id, 'application' => $application->id]);
                        $this->redirect($url, navigate: FilamentView::hasSpaMode($url));

                        return;
                    }

                    if (! app(AssistedDraftApplicantQuery::class)->eligible()->whereKey($data['applicant_id'])->exists()) {
                        throw ValidationException::withMessages(['applicant_id' => 'This Applicant is no longer available for assisted draft preparation. Search again for an eligible account.']);
                    }

                    $url = AssistedAdmissionApplication::getUrl(['applicant' => (int) $data['applicant_id']]);
                    $this->redirect($url, navigate: FilamentView::hasSpaMode($url));
                }),
        ];
    }

    /** @return array<string, Tab> */
    public function getTabs(): array
    {
        $queues = app(AdmissionQueueCounts::class);

        $tabs = collect(AdmissionQueueCounts::labels())->mapWithKeys(fn (string $label, string $queue): array => [
            $queue => Tab::make($label)
                ->badge(fn (): ?int => $queues->count($queue) ?: null)
                ->badgeColor(match ($queue) {
                    AdmissionQueueCounts::NeedsReview => AdmissionApplication::stateColor(AdmissionApplication::StateSubmitted),
                    AdmissionQueueCounts::WaitingForApplicant => AdmissionApplication::stateColor(AdmissionApplication::StateActionNeeded),
                    AdmissionQueueCounts::RegistrarClearance => 'warning',
                    AdmissionQueueCounts::ReadyForEnrollment => AdmissionApplication::stateColor(AdmissionApplication::StateAdmitted),
                    AdmissionQueueCounts::Expired => AdmissionApplication::stateColor('Expired'),
                    default => 'gray',
                })
                ->modifyQueryUsing(fn (Builder $query): Builder => $queues->scope($query, $queue)),
        ])->all();

        $tabs[AdmissionQueueCounts::ClosedArchive] = Tab::make('Closed & expired')
            ->badge(fn (): ?int => $queues->count(AdmissionQueueCounts::ClosedArchive) ?: null)
            ->badgeColor('gray')
            ->modifyQueryUsing(fn (Builder $query): Builder => $queues->scope($query, AdmissionQueueCounts::ClosedArchive));

        return $tabs;
    }

    public function getTabsContentComponent(): Component
    {
        return SchemaView::make('filament.admin.admission-applications.queue-stage-bar');
    }

    public function getHeading(): string
    {
        $tab = $this->activeTab ?? AdmissionQueueCounts::NeedsReview;

        if ($tab === AdmissionQueueCounts::ClosedArchive) {
            return 'Closed & expired';
        }

        return AdmissionQueueCounts::labels()[$tab] ?? 'Admissions';
    }

    public function getSubheading(): ?string
    {
        if (in_array($this->activeTab, [AdmissionQueueCounts::Closed, AdmissionQueueCounts::ClosedArchive], true)) {
            return 'Final and expired applications: withdrawn, rejected, expired, or closed when the admission period ended.';
        }

        if ($this->activeTab === AdmissionQueueCounts::Expired) {
            return 'Applicants who missed their paper or payment deadline while the admission period is open. Re-admit with a new deadline, or leave them until the period ends.';
        }

        $studentType = $this->tableFilters['application_path']['value'] ?? null;
        $count = app(AdmissionQueueCounts::class)->count($this->activeTab ?? AdmissionQueueCounts::NeedsReview, filled($studentType) ? $studentType : null);

        return $count === 1 ? '1 application' : $count.' applications';
    }
}
