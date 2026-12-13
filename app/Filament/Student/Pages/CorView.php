<?php

namespace App\Filament\Student\Pages;

use App\Actions\Cor\BuildCorOutput;
use App\Models\CorVersion;
use App\Models\User;
use Filament\Actions\Action;
use Filament\Pages\Page;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Locked;
use Livewire\Attributes\Url;

/**
 * @property-read array<string, mixed> $cor
 */
class CorView extends Page
{
    protected static string|\BackedEnum|null $navigationIcon = 'heroicon-o-document-check';

    protected static ?string $navigationLabel = 'COR';

    protected static ?string $title = 'Certificate of Registration';

    /** @return array<string|int, string> */
    public function getBreadcrumbs(): array
    {
        return [Dashboard::getUrl(panel: 'student') => 'Overview', Enrollment::getUrl(panel: 'student') => 'Enrollment', 'Certificate of registration'];
    }

    protected string $view = 'filament.student.pages.cor-view';

    #[Url(as: 'version')]
    public ?int $version = null;

    #[Locked]
    public bool $isPreviousTermFallback = false;

    /** @var array<string, mixed>|null */
    private ?array $cachedCor = null;

    /** @var Collection<int, CorVersion>|null */
    private ?Collection $cachedOwnedVersions = null;

    /** @var array<string, mixed>|null */
    private ?array $cachedCurrentStudentCor = null;

    /** @var list<array{id:int,current:bool,term_label:string,status_label:string,issued_label:?string,label:string,url:string}>|null */
    private ?array $cachedVersionChoices = null;

    public function mount(Request $request): void
    {
        $actor = auth()->user();

        abort_unless($actor instanceof User, 403);

        $cor = $this->cor;

        if (($cor['available'] ?? false) === true) {
            app(BuildCorOutput::class)->recordAccess($cor, $actor, BuildCorOutput::ActionView, $request);
        }
    }

    public function updatedVersion(): void
    {
        $this->cachedCor = null;
        unset($this->cor);
    }

    /** @return array<string, mixed> */
    #[Computed]
    public function cor(): array
    {
        if ($this->cachedCor !== null) {
            return $this->cachedCor;
        }

        $actor = auth()->user();

        abort_unless($actor instanceof User, 403);

        $builder = app(BuildCorOutput::class);
        $this->isPreviousTermFallback = false;
        $selected = $this->version !== null ? $this->ownedVersions($actor)->firstWhere('id', $this->version) : null;
        if ($selected instanceof CorVersion) {
            return $this->cachedCor = $builder->forEnrollment($selected->enrollment, $actor, BuildCorOutput::CopyStudent, false, $selected);
        }

        $currentCor = $this->currentStudentCor($actor);
        if (($currentCor['available'] ?? false) === true || ($currentCor['enrollment'] ?? null) instanceof \App\Models\Enrollment) {
            return $this->cachedCor = $currentCor;
        }

        $latestOwned = $this->ownedVersions($actor)->first();
        if ($latestOwned instanceof CorVersion) {
            $cor = $builder->forEnrollment($latestOwned->enrollment, $actor, BuildCorOutput::CopyStudent, false, $latestOwned);
            $this->isPreviousTermFallback = ($cor['available'] ?? false) === true;

            return $this->cachedCor = $cor;
        }

        return $this->cachedCor = $currentCor;
    }

    /** @return array<string, mixed> */
    protected function getViewData(): array
    {
        $versions = $this->versionChoices();

        return [
            'output' => $this->cor,
            'versions' => $versions,
            'illustrateEmpty' => $versions === [] && ($this->cor['enrollment'] ?? null) === null && auth()->user()?->studentProfile !== null,
            'selectedVersionId' => $this->selectedVersionId(),
            'isPreviousTermFallback' => $this->isPreviousTermFallback,
        ];
    }

    protected function getHeaderActions(): array
    {
        return [
            Action::make('print')
                ->label('Print or save PDF')
                ->icon('heroicon-o-printer')
                ->tooltip('Print or save the current COR as PDF')
                ->url(fn (): string => route('cor.print', array_filter([
                    'enrollment' => $this->cor['summary']['enrollment_id'] ?? 0,
                    'version' => $this->cor['summary']['cor_version'] ?? null,
                ])))
                ->openUrlInNewTab()
                ->visible(fn (): bool => ($this->cor['available'] ?? false) === true),
        ];
    }

    /** @return Collection<int, CorVersion> */
    private function ownedVersions(User $actor): Collection
    {
        return $this->cachedOwnedVersions ??= CorVersion::query()
            ->whereHas('enrollment', fn ($query) => $query->where('credential_user_id', $actor->id))
            ->with('enrollment.term')
            ->orderByDesc('issued_at')->orderByDesc('id')
            ->get();
    }

    /** @return array<string, mixed> */
    private function currentStudentCor(User $actor): array
    {
        return $this->cachedCurrentStudentCor ??= app(BuildCorOutput::class)->forStudent($actor);
    }

    private function selectedVersionId(): ?int
    {
        $enrollmentId = $this->cor['summary']['enrollment_id'] ?? null;
        $number = $this->cor['summary']['cor_version'] ?? null;
        if ($enrollmentId === null) {
            return null;
        }

        $actor = auth()->user();
        if ($actor instanceof User) {
            $matched = $this->ownedVersions($actor)
                ->first(fn (CorVersion $version): bool => (int) $version->enrollment_id === (int) $enrollmentId && (int) $version->version === (int) $number);
            if ($matched instanceof CorVersion) {
                return $matched->id;
            }
        }

        return CorVersion::query()->where('enrollment_id', $enrollmentId)->where('version', $number)->value('id');
    }

    /** @return list<array{id:int,current:bool,term_label:string,status_label:string,issued_label:?string,label:string,url:string}> */
    private function versionChoices(): array
    {
        if ($this->cachedVersionChoices !== null) {
            return $this->cachedVersionChoices;
        }

        $actor = auth()->user();
        if (! $actor instanceof User) {
            return $this->cachedVersionChoices = [];
        }

        $currentEnrollment = $this->currentStudentCor($actor)['enrollment'] ?? null;

        return $this->cachedVersionChoices = $this->ownedVersions($actor)->map(function (CorVersion $version) use ($currentEnrollment): array {
            $isLatestForCase = (int) $version->enrollment->current_cor_version_id === (int) $version->id;
            $isCurrentTerm = $currentEnrollment instanceof \App\Models\Enrollment && $currentEnrollment->is($version->enrollment);
            $statusLabel = match (true) {
                $isCurrentTerm && $isLatestForCase => 'Current',
                $isLatestForCase => 'Previous term',
                default => 'Earlier copy',
            };
            $termLabel = $version->enrollment->term?->label ?? 'Term unavailable';
            $issuedLabel = $version->issued_at?->timezone(config('app.display_timezone'))->format('M j, Y');

            return [
                'id' => $version->id,
                'current' => $isCurrentTerm && $isLatestForCase,
                'term_label' => $termLabel,
                'status_label' => $statusLabel,
                'issued_label' => $issuedLabel,
                'label' => collect([$termLabel, $statusLabel, $issuedLabel ? 'issued '.$issuedLabel : null])->filter()->implode(' · '),
                'url' => static::getUrl(['version' => $version->id], panel: 'student'),
            ];
        })->all();
    }
}
