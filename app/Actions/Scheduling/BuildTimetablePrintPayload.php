<?php

namespace App\Actions\Scheduling;

use App\Filament\Pages\TermTimetable;
use App\Models\CandidateScheduleRow;
use App\Models\PublishedTimetableMeeting;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Illuminate\Http\Request;

final class BuildTimetablePrintPayload
{
    /**
     * Validate and extract shared print criteria from the request.
     *
     * @return array{
     *     validated: array<string, mixed>,
     *     returnCriteria: array<string, mixed>,
     *     timetableFormat: string,
     *     rawView: string,
     *     applyFilters: bool,
     *     singleSectionScope: bool,
     * }
     */
    public function parseRequest(Request $request): array
    {
        $validated = $request->validate([
            'timetableView' => ['sometimes', 'in:whole,section,faculty,room,list'],
            'timetableFormat' => ['sometimes', 'in:week,list'],
            'viewFilter' => ['nullable', 'string', 'max:255'],
            'programFilter' => ['nullable', 'string', 'max:255'],
            'yearFilter' => ['nullable', 'string', 'max:255'],
            'subjectFilter' => ['nullable', 'string', 'max:120'],
            'tableSearch' => ['nullable', 'string', 'max:255'],
            'applyFilters' => ['sometimes', 'boolean'],
        ]);

        $returnCriteria = array_intersect_key($validated, array_flip([
            'timetableView',
            'timetableFormat',
            'viewFilter',
            'programFilter',
            'yearFilter',
            'subjectFilter',
            'tableSearch',
        ]));

        $timetableFormat = (string) ($validated['timetableFormat'] ?? 'list');
        if ($timetableFormat !== 'week') {
            $timetableFormat = 'list';
        }

        $rawView = (string) ($returnCriteria['timetableView'] ?? 'whole');
        $applyFilters = $request->boolean('applyFilters');
        $singleSectionScope = $applyFilters
            && $rawView === 'section'
            && filled($returnCriteria['viewFilter'] ?? null);

        return [
            'validated' => $validated,
            'returnCriteria' => $returnCriteria,
            'timetableFormat' => $timetableFormat,
            'rawView' => $rawView,
            'applyFilters' => $applyFilters,
            'singleSectionScope' => $singleSectionScope,
        ];
    }

    /**
     * Filter the printed timetable rows and matching models when requested from Step 4 print options.
     *
     * @template TModel of PublishedTimetableMeeting|CandidateScheduleRow
     *
     * @param  array<string, mixed>  $schedule
     * @param  EloquentCollection<int, TModel>  $meetings
     * @param  array<string, mixed>  $presentation
     * @param  array<string, mixed>  $criteria
     * @return array{0: array<string, mixed>, 1: EloquentCollection<int, TModel>|null}
     */
    public function applyFilters(
        array $schedule,
        EloquentCollection $meetings,
        array $presentation,
        int $termId,
        array $criteria,
    ): array {
        $rawView = (string) ($criteria['timetableView'] ?? 'whole');
        $timetableView = $rawView === 'list' ? 'whole' : $rawView;
        $viewFilter = isset($criteria['viewFilter']) && trim((string) $criteria['viewFilter']) !== ''
            ? trim((string) $criteria['viewFilter'])
            : null;
        $programFilter = isset($criteria['programFilter']) && trim((string) $criteria['programFilter']) !== ''
            ? trim((string) $criteria['programFilter'])
            : null;
        $yearFilter = isset($criteria['yearFilter']) && trim((string) $criteria['yearFilter']) !== ''
            ? trim((string) $criteria['yearFilter'])
            : null;
        $subjectFilter = isset($criteria['subjectFilter']) && trim((string) $criteria['subjectFilter']) !== ''
            ? trim((string) $criteria['subjectFilter'])
            : null;
        $tableSearch = isset($criteria['tableSearch']) && trim((string) $criteria['tableSearch']) !== ''
            ? trim((string) $criteria['tableSearch'])
            : null;

        $hasActiveFilter = ($timetableView !== 'whole' && $viewFilter !== null)
            || $programFilter !== null
            || $yearFilter !== null
            || $subjectFilter !== null
            || $tableSearch !== null;

        if (! $hasActiveFilter) {
            return [$schedule, null];
        }

        $enrichedMeetings = TermTimetable::enrichMeetingsWithScopeMetadata(
            $presentation['meetings'] ?? [],
            $termId,
        );

        $matchingIds = [];
        $sectionLabelLookup = [];
        foreach ($enrichedMeetings as $meeting) {
            foreach ($meeting['sections'] ?? [] as $section) {
                $sectionLabelLookup[(string) ($section['id'] ?? '')] = (string) ($section['label'] ?? '');
            }
            if (TermTimetable::meetingMatchesCriteria(
                $meeting,
                $timetableView,
                $viewFilter,
                $programFilter,
                $yearFilter,
                $tableSearch,
                $subjectFilter,
            )) {
                $matchingIds[(string) ($meeting['id'] ?? '')] = true;
            }
        }

        $rows = is_array($schedule['rows'] ?? null) ? array_values($schedule['rows']) : [];
        $filteredRows = [];
        /** @var EloquentCollection<int, TModel> $filteredMeetings */
        $filteredMeetings = new EloquentCollection;
        foreach ($meetings->values() as $index => $meetingModel) {
            if (isset($matchingIds[(string) $meetingModel->getKey()])) {
                if (isset($rows[$index])) {
                    $filteredRows[] = $rows[$index];
                }
                $filteredMeetings->push($meetingModel);
            }
        }

        $filterParts = [];
        if ($timetableView === 'section' && $viewFilter !== null) {
            $resolvedSectionLabel = $sectionLabelLookup[$viewFilter] ?? TermTimetable::formatSectionDisplayLabel($viewFilter);
            $filterParts[] = 'Section: '.$resolvedSectionLabel;
        } elseif ($timetableView === 'faculty' && $viewFilter !== null) {
            $filterParts[] = 'Teacher: '.$viewFilter;
        } elseif ($timetableView === 'room' && $viewFilter !== null) {
            $filterParts[] = 'Room: '.$viewFilter;
        }

        if ($programFilter !== null) {
            $filterParts[] = 'Program: '.$programFilter;
        }

        if ($yearFilter !== null) {
            $filterParts[] = 'Year level: '.$yearFilter;
        }

        if ($subjectFilter !== null) {
            $filterParts[] = 'Subject: '.$subjectFilter;
        }

        if ($tableSearch !== null) {
            $filterParts[] = 'Search: '.$tableSearch;
        }

        $filterSummary = implode(' · ', $filterParts);
        $schedule['rows'] = $filteredRows;
        $schedule['filter_description'] = $filterSummary;
        $schedule['role_filter_context'] = $filterSummary;

        return [$schedule, $filteredMeetings];
    }

    /**
     * Enrich weekly presentation and optionally split multi-section weekly prints into
     * one clean landscape weekly grid per student section (Section-by-Section Packet).
     *
     * @param  array<string, mixed>  $weeklyPresentation
     * @param  array<string, mixed>  $returnCriteria
     * @return array{
     *     weekly_presentation: array<string, mixed>,
     *     weekly_max_lanes: int,
     *     weekly_section_packets: list<array<string, mixed>>,
     * }
     */
    public function prepareWeeklyPresentation(
        array $weeklyPresentation,
        int $termId,
        string $rawView,
        array $returnCriteria,
        bool $applyFilters,
    ): array {
        $enrichedMeetings = TermTimetable::enrichMeetingsWithScopeMetadata(
            $weeklyPresentation['meetings'] ?? [],
            $termId,
        );
        $weeklyPresentation['meetings'] = $enrichedMeetings;
        $weeklyMaxLanes = max(
            1,
            (int) collect($enrichedMeetings)->max('lanes'),
        );

        $viewFilter = isset($returnCriteria['viewFilter']) && trim((string) $returnCriteria['viewFilter']) !== ''
            ? trim((string) $returnCriteria['viewFilter'])
            : null;
        $normalizedView = $rawView === 'list' ? 'whole' : $rawView;

        $isWholeScope = ! $applyFilters || $normalizedView === 'whole';
        $isAllSectionsScope = $normalizedView === 'section' && $viewFilter === null;
        $isAllFacultyScope = $normalizedView === 'faculty' && $viewFilter === null;
        $isAllRoomsScope = $normalizedView === 'room' && $viewFilter === null;

        $packets = [];
        if ($enrichedMeetings !== []) {
            if ($isAllFacultyScope) {
                $packets = $this->buildEntityPackets($enrichedMeetings, 'faculty', 'Teacher');
            } elseif ($isAllRoomsScope) {
                $packets = $this->buildEntityPackets($enrichedMeetings, 'room', 'Room');
            } elseif ($isWholeScope || $isAllSectionsScope || ($weeklyMaxLanes > 4 && $normalizedView !== 'faculty' && $normalizedView !== 'room')) {
                $packets = $this->buildSectionPackets($enrichedMeetings);
            }
        }

        return [
            'weekly_presentation' => $weeklyPresentation,
            'weekly_max_lanes' => $weeklyMaxLanes,
            'weekly_section_packets' => $packets,
        ];
    }

    /**
     * Group meetings by student section and recompute clean overlap lanes per section.
     *
     * @param  list<array<string, mixed>>  $enrichedMeetings
     * @return list<array<string, mixed>>
     */
    private function buildSectionPackets(array $enrichedMeetings): array
    {
        /** @var array<string, array{key: string, label: string, program: string, meetings: array<string, array<string, mixed>>}> $buckets */
        $buckets = [];

        foreach ($enrichedMeetings as $meeting) {
            $meetingId = (string) ($meeting['id'] ?? spl_object_id((object) $meeting));
            $sections = is_array($meeting['sections'] ?? null) ? $meeting['sections'] : [];

            if ($sections === []) {
                $fallbackLabel = trim((string) ($meeting['sectionDisplay'] ?? ''));
                if ($fallbackLabel === '') {
                    $fallbackLabel = 'Shared / Unassigned';
                }
                $key = 'fallback:'.mb_strtolower($fallbackLabel);
                $buckets[$key] ??= [
                    'key' => $key,
                    'label' => $fallbackLabel,
                    'program' => '',
                    'meetings' => [],
                ];
                $buckets[$key]['meetings'][$meetingId] = $meeting;

                continue;
            }

            foreach ($sections as $section) {
                $secId = trim((string) ($section['id'] ?? ''));
                $baseLabel = trim((string) ($section['label'] ?? ''));
                $batchLabel = trim((string) ($section['batchLabel'] ?? ''));
                $displayLabel = $batchLabel !== '' && $baseLabel !== ''
                    ? "{$baseLabel} · {$batchLabel}"
                    : ($baseLabel !== '' ? $baseLabel : ($secId !== '' ? $secId : 'Shared / Unassigned'));
                $program = trim((string) ($section['program'] ?? ''));
                $key = $secId !== '' ? 'sec:'.$secId : 'lbl:'.mb_strtolower($displayLabel);

                $buckets[$key] ??= [
                    'key' => $key,
                    'label' => $displayLabel,
                    'program' => $program !== 'Program not associated' ? $program : '',
                    'meetings' => [],
                ];
                $buckets[$key]['meetings'][$meetingId] = $meeting;
            }
        }

        if ($buckets === []) {
            return [];
        }

        uasort($buckets, static function (array $a, array $b): int {
            $cmp = strcasecmp($a['program'].' '.$a['label'], $b['program'].' '.$b['label']);

            return $cmp !== 0 ? $cmp : strcasecmp($a['label'], $b['label']);
        });

        $packets = [];
        foreach ($buckets as $bucket) {
            $laidOut = $this->recomputeOverlapLanes(array_values($bucket['meetings']));
            $maxLanes = max(1, (int) collect($laidOut)->max('lanes'));

            $packets[] = [
                'kind' => 'Section',
                'label' => $bucket['label'],
                'program' => $bucket['program'],
                'meeting_count' => count($laidOut),
                'max_lanes' => $maxLanes,
                'meetings' => $laidOut,
            ];
        }

        return $packets;
    }

    /**
     * Group meetings by teacher or room and recompute clean overlap lanes per entity (batch packets).
     *
     * @param  list<array<string, mixed>>  $enrichedMeetings
     * @return list<array<string, mixed>>
     */
    private function buildEntityPackets(array $enrichedMeetings, string $field, string $kind): array
    {
        /** @var array<string, array{label: string, meetings: array<string, array<string, mixed>>}> $buckets */
        $buckets = [];

        foreach ($enrichedMeetings as $meeting) {
            $meetingId = (string) ($meeting['id'] ?? spl_object_id((object) $meeting));
            $label = trim((string) ($meeting[$field] ?? ''));
            if ($label === '') {
                $label = $kind === 'Teacher' ? 'Unassigned teacher' : 'Online / No physical room';
            }
            $key = mb_strtolower($label);

            $buckets[$key] ??= [
                'label' => $label,
                'meetings' => [],
            ];
            $buckets[$key]['meetings'][$meetingId] = $meeting;
        }

        if ($buckets === []) {
            return [];
        }

        uasort($buckets, static fn (array $a, array $b): int => strcasecmp($a['label'], $b['label']));

        $packets = [];
        foreach ($buckets as $bucket) {
            $laidOut = $this->recomputeOverlapLanes(array_values($bucket['meetings']));
            $maxLanes = max(1, (int) collect($laidOut)->max('lanes'));

            $packets[] = [
                'kind' => $kind,
                'label' => $bucket['label'],
                'program' => '',
                'meeting_count' => count($laidOut),
                'max_lanes' => $maxLanes,
                'meetings' => $laidOut,
            ];
        }

        return $packets;
    }

    /**
     * Recompute overlap lane & total lanes for a self-contained subset of meetings.
     *
     * @param  list<array<string, mixed>>  $meetings
     * @return list<array<string, mixed>>
     */
    private function recomputeOverlapLanes(array $meetings): array
    {
        usort($meetings, static function (array $a, array $b): int {
            return ((int) ($a['day'] ?? 0) <=> (int) ($b['day'] ?? 0))
                ?: ((int) ($a['start'] ?? 1441) <=> (int) ($b['start'] ?? 1441))
                ?: ((int) ($a['end'] ?? 1441) <=> (int) ($b['end'] ?? 1441))
                ?: strcmp((string) ($a['id'] ?? ''), (string) ($b['id'] ?? ''));
        });

        /** @var list<int> $groupIndices */
        $groupIndices = [];
        /** @var list<int> $laneEnds */
        $laneEnds = [];
        $currentDay = null;
        $groupEnd = null;

        $flush = static function (array &$items, array $indices, array $ends): void {
            $totalLanes = max(1, count($ends));
            foreach ($indices as $idx) {
                $items[$idx]['lanes'] = $totalLanes;
            }
        };

        foreach ($meetings as $index => $meeting) {
            if (! ($meeting['plottable'] ?? false)) {
                $meetings[$index]['lane'] = 0;
                $meetings[$index]['lanes'] = 1;

                continue;
            }

            $day = (int) ($meeting['day'] ?? 0);
            $start = (int) ($meeting['start'] ?? 0);
            $end = (int) ($meeting['end'] ?? 0);

            if ($day !== $currentDay || $groupEnd === null || $start >= $groupEnd) {
                $flush($meetings, $groupIndices, $laneEnds);
                $groupIndices = [];
                $laneEnds = [];
                $currentDay = $day;
                $groupEnd = $end;
            }

            $lane = 0;
            while ($lane < count($laneEnds) && $laneEnds[$lane] > $start) {
                $lane++;
            }

            $laneEnds[$lane] = $end;
            $meetings[$index]['lane'] = $lane;
            $meetings[$index]['lanes'] = 1;
            $groupIndices[] = $index;
            $groupEnd = max($groupEnd, $end);
        }

        $flush($meetings, $groupIndices, $laneEnds);

        return $meetings;
    }
}
