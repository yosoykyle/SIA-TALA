<?php

namespace App\Http\Controllers;

use App\Actions\Scheduling\BuildDraftTimetableOutput;
use App\Actions\Scheduling\BuildTimetablePrintPayload;
use App\Filament\Pages\TermTimetable;
use App\Models\ScheduleGenerationRun;
use App\Models\User;
use App\Support\TimetablePresentation;
use Illuminate\Http\Request;
use Illuminate\View\View;

class TimetableDraftPrintController extends Controller
{
    public function __invoke(
        Request $request,
        ScheduleGenerationRun $run,
        BuildDraftTimetableOutput $output,
        BuildTimetablePrintPayload $payload,
    ): View {
        $actor = $request->user();
        abort_unless($actor instanceof User, 401);

        $parsed = $payload->parseRequest($request);
        [$schedule, $rows] = $output->execute($run, $actor, $request);

        $filteredRows = null;
        if ($parsed['applyFilters']) {
            $presentation = TimetablePresentation::forCandidate($run, $rows);
            [$schedule, $filteredRows] = $payload->applyFilters(
                $schedule,
                $rows,
                $presentation,
                (int) $run->term_id,
                $parsed['returnCriteria'],
            );
            $schedule['role_filter_context'] = filled($schedule['filter_description'] ?? null)
                ? 'DRAFT · '.$schedule['filter_description']
                : 'DRAFT · NOT OFFICIAL';
        }

        $weeklyPresentation = null;
        $weeklyMaxLanes = 1;
        $weeklySectionPackets = [];

        if ($parsed['timetableFormat'] === 'week') {
            $targetRows = $filteredRows ?? $rows;
            $rawWeekly = TimetablePresentation::forCandidate($run, $targetRows);
            $prepared = $payload->prepareWeeklyPresentation(
                $rawWeekly,
                (int) $run->term_id,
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
                    'termId' => $run->term_id,
                    'selectedRunId' => $run->id,
                    'timetableState' => 'draft',
                    ...$parsed['returnCriteria'],
                ]),
                'back_label' => 'Return to draft timetable',
            ],
        ]);
    }
}
