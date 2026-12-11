<?php

namespace App\Http\Controllers;

use App\Filament\Resources\AdmissionApplications\AdmissionApplicationResource;
use App\Filament\Resources\AdmissionCycles\AdmissionCycleResource;
use App\Filament\Resources\CalendarEvents\CalendarEventResource;
use App\Filament\Resources\FacultyQualifications\FacultyQualificationResource;
use App\Filament\Resources\FacultyTermLoadOverrides\FacultyTermLoadOverrideResource;
use App\Filament\Resources\FaqEntries\FaqEntryResource;
use App\Filament\Resources\Rooms\RoomResource;
use App\Filament\Resources\ScheduleGenerationRuns\ScheduleGenerationRunResource;
use App\Filament\Resources\SchedulingDemands\SchedulingDemandResource;
use App\Filament\Resources\Sections\SectionResource;
use App\Filament\Resources\TermOfferings\TermOfferingResource;
use App\Filament\Resources\Terms\TermResource;
use App\Models\AdmissionApplication;
use App\Models\AdmissionCycle;
use App\Models\FaqEntry;
use Filament\Resources\Resource;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;

class LegacyAdminRedirectController extends Controller
{
    /**
     * @var array<string, class-string<resource>>
     */
    public const TermPlanningResources = [
        'terms' => TermResource::class,
        'term-offerings' => TermOfferingResource::class,
        'sections' => SectionResource::class,
        'scheduling-demands' => SchedulingDemandResource::class,
        'rooms' => RoomResource::class,
        'faculty-qualifications' => FacultyQualificationResource::class,
        'faculty-term-load-overrides' => FacultyTermLoadOverrideResource::class,
        'calendar-events' => CalendarEventResource::class,
        'schedule-generation-runs' => ScheduleGenerationRunResource::class,
    ];

    public function termPlanning(Request $request, string $legacySlug, string $page, ?string $record = null): RedirectResponse
    {
        $resource = self::TermPlanningResources[$legacySlug] ?? null;
        abort_if($resource === null || ! array_key_exists($page, $resource::getPages()), 404);
        abort_unless($resource::canAccess(), 403);

        return redirect($resource::getUrl($page, [
            ...$request->query(),
            ...($record !== null && $record !== '' ? ['record' => $record] : []),
        ]));
    }

    public function faqIndex(): RedirectResponse
    {
        Gate::authorize('viewAny', FaqEntry::class);

        return redirect(FaqEntryResource::getUrl());
    }

    public function faqCreate(): RedirectResponse
    {
        Gate::authorize('create', FaqEntry::class);

        return redirect(FaqEntryResource::getUrl('create'));
    }

    public function faqEdit(string $record): RedirectResponse
    {
        Gate::authorize('viewAny', FaqEntry::class);
        $faq = FaqEntry::query()->findOrFail($record);
        Gate::authorize('update', $faq);

        return redirect(FaqEntryResource::getUrl('edit', ['record' => $faq]));
    }

    public function admissionApplicationsIndex(Request $request): RedirectResponse
    {
        Gate::authorize('viewAny', AdmissionApplication::class);

        return $this->redirectWithQuery($request, AdmissionApplicationResource::getUrl());
    }

    public function admissionApplicationsView(Request $request, string $record): RedirectResponse
    {
        $application = AdmissionApplication::query()->findOrFail($record);
        Gate::authorize('view', $application);

        return $this->redirectWithQuery($request, AdmissionApplicationResource::getUrl('view', ['record' => $application]));
    }

    public function admissionCyclesIndex(Request $request): RedirectResponse
    {
        Gate::authorize('viewAny', AdmissionCycle::class);

        return $this->redirectWithQuery($request, AdmissionCycleResource::getUrl());
    }

    public function admissionCyclesCreate(): RedirectResponse
    {
        Gate::authorize('create', AdmissionCycle::class);

        return redirect(AdmissionCycleResource::getUrl('create'));
    }

    public function admissionCyclesView(Request $request, string $record): RedirectResponse
    {
        $cycle = AdmissionCycle::query()->findOrFail($record);
        Gate::authorize('view', $cycle);

        return $this->redirectWithQuery($request, AdmissionCycleResource::getUrl('view', ['record' => $cycle]));
    }

    public function admissionCyclesEdit(Request $request, string $record): RedirectResponse
    {
        $cycle = AdmissionCycle::query()->findOrFail($record);
        Gate::authorize('update', $cycle);

        return $this->redirectWithQuery($request, AdmissionCycleResource::getUrl('edit', ['record' => $cycle]));
    }

    private function redirectWithQuery(Request $request, string $url): RedirectResponse
    {
        $query = $request->getQueryString();

        return redirect($url.($query !== null && $query !== '' ? '?'.$query : ''));
    }
}
