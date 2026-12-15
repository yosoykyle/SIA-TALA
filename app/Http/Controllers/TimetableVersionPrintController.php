<?php

namespace App\Http\Controllers;

use App\Actions\Scheduling\BuildTimetablePrintPayload;
use App\Actions\Scheduling\BuildTimetableVersionOutput;
use App\Filament\Pages\TermTimetable;
use App\Models\PublishedTimetableMeeting;
use App\Models\PublishedTimetableVersion;
use App\Models\User;
use App\Support\TimetablePresentation;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Illuminate\Http\Request;
use Illuminate\View\View;

class TimetableVersionPrintController extends Controller
{
    /**
     * Handle the incoming request.
     */
    public function __invoke(
        Request $request,
        PublishedTimetableVersion $version,
        BuildTimetableVersionOutput $output,
        BuildTimetablePrintPayload $payload,
    ): View {
        $actor = $request->user();
        abort_unless($actor instanceof User, 401);

        $parsed = $payload->parseRequest($request);
        $schedule = $output->execute($version, $actor, $request);

        $allMeetings = null;
        $filteredMeetings = null;

        if ($parsed['applyFilters']) {
            $allMeetings = $this->loadVersionMeetings($version);
            $presentation = TimetablePresentation::forPublished($version, $allMeetings);
            [$schedule, $filteredMeetings] = $payload->applyFilters(
                $schedule,
                $allMeetings,
                $presentation,
                (int) $version->term_id,
                $parsed['returnCriteria'],
            );
        }

        $weeklyPresentation = null;
        $weeklyMaxLanes = 1;
        $weeklySectionPackets = [];

        if ($parsed['timetableFormat'] === 'week') {
            $meetings = $filteredMeetings ?? $allMeetings ?? $this->loadVersionMeetings($version);
            $rawWeekly = TimetablePresentation::forPublished($version, $meetings);
            $prepared = $payload->prepareWeeklyPresentation(
                $rawWeekly,
                (int) $version->term_id,
                $parsed['rawView'],
                $parsed['returnCriteria'],
                $parsed['applyFilters'],
            );
            $weeklyPresentation = $prepared['weekly_presentation'];
            $weeklyMaxLanes = $prepared['weekly_max_lanes'];
            $weeklySectionPackets = $prepared['weekly_section_packets'];
        }

        return view('schedules.print', [
            'schedule' => [
                ...$schedule,
                'timetable_format' => $parsed['timetableFormat'],
                'weekly_presentation' => $weeklyPresentation,
                'weekly_max_lanes' => $weeklyMaxLanes,
                'weekly_section_packets' => $weeklySectionPackets,
                'single_section_scope' => $parsed['singleSectionScope'],
                'back_url' => TermTimetable::getUrl([
                    'termId' => $version->term_id,
                    'selectedVersionId' => $version->id,
                    ...$parsed['returnCriteria'],
                ]),
                'back_label' => 'Return to official timetable',
            ],
        ]);
    }

    /**
     * @return EloquentCollection<int, PublishedTimetableMeeting>
     */
    private function loadVersionMeetings(PublishedTimetableVersion $version): EloquentCollection
    {
        $version->loadMissing('scheduleRun');

        return $version->meetings()
            ->with([
                'faculty',
                'room',
                'classOffering.courseRevision.course',
                'classOffering.cohorts.program',
                'classOffering.cohorts.curriculumVersion.entries.courseSpecification',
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
    }
}
