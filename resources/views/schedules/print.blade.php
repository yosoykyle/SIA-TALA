@php
    $facultyOutput = $schedule['is_faculty_output'] ?? false;
    $timetableOutput = $schedule['is_timetable_output'] ?? false;
    $isDraftOutput = $timetableOutput && (bool) ($schedule['is_draft_output'] ?? false);
    $studentOutput = ! $facultyOutput && ! $timetableOutput;
    $timetableFormat = $timetableOutput && ($schedule['timetable_format'] ?? 'list') === 'week' ? 'week' : 'list';
    $isWeeklyTimetablePrint = $timetableOutput && $timetableFormat === 'week';
    $weeklyPresentation = $isWeeklyTimetablePrint ? ($schedule['weekly_presentation'] ?? null) : null;
    $weeklyMaxLanes = (int) ($schedule['weekly_max_lanes'] ?? 1);
    $weeklySectionPackets = $isWeeklyTimetablePrint && is_array($schedule['weekly_section_packets'] ?? null)
        ? $schedule['weekly_section_packets']
        : [];
    $hasWeeklySectionPackets = $weeklySectionPackets !== [] && ! empty($weeklyPresentation['slots']) && ! empty($weeklyPresentation['days']);
    $singleSectionScope = (bool) ($schedule['single_section_scope'] ?? false);
    $useDenseWeeklyColumns = $isWeeklyTimetablePrint && ! $hasWeeklySectionPackets && ($weeklyMaxLanes > 4 || empty($weeklyPresentation['slots']) || empty($weeklyPresentation['days']));
    $externallyArranged = $schedule['externally_arranged'] ?? [];
    $studentTerms = collect($schedule['rows'])
        ->pluck('term')
        ->merge(collect($externallyArranged)->pluck('term'))
        ->filter()
        ->unique()
        ->implode('; ');
    $timetableAcademicYear = filled($schedule['academic_year'] ?? null)
        ? trim((string) $schedule['academic_year'])
        : null;
    $headerSubtitle = match (true) {
        $timetableOutput => collect([
            $schedule['term_label'] ?? null,
            $timetableAcademicYear !== null
                ? (str_starts_with(strtoupper($timetableAcademicYear), 'AY ') ? $timetableAcademicYear : 'AY '.$timetableAcademicYear)
                : null,
            ! $isDraftOutput && ($schedule['version_state'] ?? null) === \App\Models\PublishedTimetableVersion::StateSuperseded ? 'Superseded' : null,
        ])->filter()->implode(' · '),
        $studentOutput => $studentTerms !== '' ? $studentTerms : ($schedule['version_label'] ?? ''),
        default => $schedule['version_label'].' · '.$schedule['version_state'],
    };
    $resolvedPageOrientation = match (true) {
        $isWeeklyTimetablePrint => 'landscape',
        $timetableOutput => 'portrait',
        $studentOutput => 'portrait',
        default => 'landscape',
    };
    $resolvedPageMargin = match (true) {
        $timetableOutput => '0.5in',
        $studentOutput => '9mm',
        default => $schedule['page_margin'] ?? '12mm',
    };
    $studentBreaks = $studentOutput ? ($schedule['breaks'] ?? []) : [];
@endphp
<x-official-output-layout
    :title="$schedule['title']"
    :subtitle="$headerSubtitle"
    :generated-at="$studentOutput ? null : $schedule['generated_at']"
    :page-orientation="$resolvedPageOrientation"
    :page-margin="$resolvedPageMargin"
    :context="$studentOutput ? null : ($schedule['role_filter_context'] ?? $schedule['owner'])"
    :schedule-presentation="true"
    :back-url="$studentOutput ? ($schedule['back_url'] ?? \App\Filament\Student\Pages\ScheduleView::getUrl(panel: 'student')) : ($schedule['back_url'] ?? null)"
    :back-label="$studentOutput ? 'Back to class schedule' : ($schedule['back_label'] ?? 'Back')"
>
    @if ($studentOutput)
        <x-slot:documentStyles>
            <style>
                .official-output-header {
                    border-bottom: 2px solid var(--tala-brand-foreground, #1f5f2c);
                    margin-bottom: 10px;
                    padding-bottom: 8px;
                }
                .official-output-logo {
                    width: 44px;
                    height: 44px;
                }
                .official-output-header h1 {
                    font-size: 18px;
                    margin-top: 2px;
                }
                .student-print-owner {
                    display: flex;
                    flex-wrap: wrap;
                    align-items: baseline;
                    justify-content: space-between;
                    gap: 4px 12px;
                    margin: 0 0 10px 0;
                    padding: 7px 10px;
                    border: 1px solid color-mix(in srgb, #2f7d3b 28%, #d4d4d8);
                    border-radius: 4px;
                    background: #f4f9f5;
                    font-size: 12px;
                    line-height: 1.35;
                    font-variant-numeric: tabular-nums;
                }
                .student-print-owner__identity,
                .student-print-owner__metrics {
                    margin: 0;
                }
                .student-print-owner__number {
                    color: #1f5f2c;
                }
                .student-print-owner__metrics {
                    color: #3f3f46;
                    font-size: 11px;
                }
                .student-print-table {
                    table-layout: fixed;
                    font-size: 11.5px;
                    line-height: 1.3;
                }
                .student-print-table thead th {
                    padding: 6px 7px;
                    font-size: 9.5px;
                    font-weight: 700;
                    text-transform: uppercase;
                    letter-spacing: 0.04em;
                    border-bottom: 1.5px solid #1f5f2c;
                }
                .student-print-table tbody th,
                .student-print-table tbody td {
                    padding: 6px 7px;
                    line-height: 1.3;
                }
                .student-print-table .student-print-course-code {
                    color: #52525b;
                    font-size: 10px;
                    font-weight: 500;
                }
                .student-print-break {
                    display: flex;
                    flex-wrap: wrap;
                    align-items: center;
                    gap: 4px 10px;
                    margin-top: 8px;
                    padding: 5px 9px;
                    border: 1px solid color-mix(in srgb, #a16207 28%, #d4d4d8);
                    border-radius: 4px;
                    background: #fdfbf6;
                    color: #27272a;
                    font-size: 10.5px;
                    line-height: 1.35;
                    font-variant-numeric: tabular-nums;
                }
                .student-print-break strong {
                    color: #18181b;
                }
                .student-print-footer {
                    margin-top: 10px;
                    padding-top: 6px;
                    border-top: 1px solid #d4d4d8;
                    font-size: 9.5px;
                    color: #52525b;
                }
                @media print {
                    .official-output-header {
                        margin-bottom: 6px;
                        padding-bottom: 5px;
                    }
                    .official-output-logo {
                        width: 36px;
                        height: 36px;
                    }
                    .official-output-header h1 {
                        font-size: 15px;
                    }
                    .student-print-owner {
                        margin: 0 0 6px 0;
                        padding: 5px 8px;
                        font-size: 10px;
                        background: #f4f4f5 !important;
                    }
                    .student-print-owner__metrics {
                        font-size: 9.5px;
                    }
                    .official-output .student-print-table {
                        font-size: 9.25px;
                        line-height: 1.25;
                    }
                    .official-output .student-print-table thead th {
                        padding: 4.5px 5px;
                        font-size: 8.5px;
                    }
                    .official-output .student-print-table tbody th,
                    .official-output .student-print-table tbody td {
                        padding: 4px 5px;
                    }
                    .student-print-table .student-print-course-code {
                        font-size: 8.5px;
                    }
                    .student-print-break {
                        margin-top: 5px;
                        padding: 4px 7px;
                        font-size: 9px;
                        background: #f4f4f5 !important;
                    }
                    .student-print-footer {
                        margin-top: 7px;
                        padding-top: 5px;
                        font-size: 8.5px;
                    }
                }
            </style>
        </x-slot:documentStyles>
        <x-slot:documentFooter>
            <footer class="official-output-footer student-print-footer">
                Student copy · {{ config('institution.name') }} — Office of the Registrar
            </footer>
        </x-slot:documentFooter>
    @endif
    @if ($timetableOutput)
        <style>
            .official-output-header {
                border-bottom: 2px solid var(--tala-brand-foreground, #1f5f2c);
                margin-bottom: 12px;
                padding-bottom: 10px;
            }
            .tt-print-wrap {
                position: relative;
                color: var(--tala-text, #18181b);
                font-variant-numeric: tabular-nums;
            }
            .tt-draft-banner {
                display: flex;
                flex-wrap: wrap;
                align-items: center;
                justify-content: space-between;
                gap: 6px 14px;
                margin: 0 0 10px 0;
                padding: 7px 12px;
                border-radius: 4px;
                border: 1px solid #b91c1c;
                background: #fef2f2;
                color: #7f1d1d;
                font-size: 10.5px;
                line-height: 1.4;
            }
            .tt-draft-banner.is-verified {
                border-color: #d97706;
                background: #fffbeb;
                color: #78350f;
            }
            .tt-draft-watermark {
                position: fixed;
                inset: 0;
                display: flex;
                align-items: center;
                justify-content: center;
                pointer-events: none;
                z-index: 50;
                overflow: hidden;
            }
            .tt-draft-watermark span {
                font-size: 68px;
                font-weight: 800;
                letter-spacing: 0.14em;
                text-transform: uppercase;
                color: rgba(153, 27, 27, 0.09);
                transform: rotate(-28deg);
                white-space: nowrap;
                user-select: none;
            }
            @if ($isDraftOutput)
            .official-output-context {
                border: 1.5px solid #991b1b !important;
                background: #fef2f2 !important;
                color: #991b1b !important;
                letter-spacing: 0.04em;
            }
            @endif
            .tt-week-packet {
                position: relative;
                z-index: 1;
                break-inside: avoid;
                page-break-inside: avoid;
            }
            .tt-week-packet + .tt-week-packet {
                margin-top: 20px;
                break-before: page;
                page-break-before: always;
            }
            .tt-week-packet__program {
                font-size: 9.5px;
                font-weight: 600;
                color: var(--tala-muted, #52525c);
                margin-left: 6px;
            }
            .tt-doc-ref {
                font-size: 9.5px;
                line-height: 1.45;
                color: var(--tala-muted, #52525c);
                margin: 12px 0 0 0;
                padding-top: 8px;
                border-top: 1px solid var(--tala-border, #e4e4e7);
                font-variant-numeric: tabular-nums;
            }
            .tt-signatories {
                display: grid;
                grid-template-columns: repeat(2, minmax(0, 1fr));
                gap: 32px;
                margin-top: 24px;
                break-inside: avoid;
                page-break-inside: avoid;
            }
            .tt-sign-line {
                border-top: 1px solid var(--tala-text, #18181b);
                padding-top: 6px;
                margin-top: 26px;
                font-size: 11px;
            }
            .tt-sign-line strong {
                display: block;
                color: var(--tala-text, #18181b);
            }
            .tt-sign-line span {
                display: block;
                color: var(--tala-muted, #52525c);
                font-size: 10px;
                margin-top: 2px;
            }
            .tt-meta-band {
                display: grid;
                grid-template-columns: repeat(auto-fit, minmax(115px, 1fr));
                gap: 8px 14px;
                background: var(--tala-surface-sunken, #f4f4f5);
                border: 1px solid var(--tala-border, #d4d4d8);
                border-radius: 4px;
                padding: 8px 12px;
                margin-bottom: 12px;
            }
            .tt-meta-item {
                min-width: 0;
            }
            .tt-meta-label {
                display: block;
                font-size: 9px;
                font-weight: 700;
                text-transform: uppercase;
                letter-spacing: 0.06em;
                color: var(--tala-muted, #52525c);
                margin-bottom: 2px;
            }
            .tt-meta-value {
                display: block;
                font-size: 11px;
                font-weight: 600;
                color: var(--tala-text, #18181b);
                font-variant-numeric: tabular-nums;
                overflow-wrap: break-word;
            }
            .tt-scope-banner {
                display: flex;
                flex-wrap: wrap;
                align-items: center;
                justify-content: space-between;
                gap: 6px 12px;
                margin: 0 0 12px 0;
                padding: 6px 10px;
                border-radius: 4px;
                border: 1px solid var(--tala-status-success-border, #bbf7d0);
                background: var(--tala-brand-tint, #f0fdf4);
                color: var(--tala-on-brand-tint, #14532d);
                font-size: 11px;
                line-height: 1.4;
            }

            /* === List View Table === */
            .tt-table {
                width: 100%;
                border-collapse: collapse;
                table-layout: fixed;
                font-size: 10.5px;
                line-height: 1.35;
            }
            .tt-table caption {
                caption-side: top;
                text-align: start;
                font-weight: 700;
                font-size: 11px;
                color: var(--tala-text, #18181b);
                padding: 4px 0 7px 0;
                border-bottom: 1.5px solid var(--tala-brand-foreground, #1f5f2c);
            }
            .tt-table thead th {
                text-align: start;
                font-size: 9px;
                font-weight: 700;
                text-transform: uppercase;
                letter-spacing: 0.05em;
                color: var(--tala-text, #27272a);
                background: var(--tala-surface-sunken, #f4f4f5);
                padding: 7px 9px;
                border: 0;
                border-bottom: 1.5px solid var(--tala-brand-foreground, #1f5f2c);
                white-space: nowrap;
            }
            .tt-table tbody th,
            .tt-table tbody td {
                padding: 7px 9px;
                border: 0;
                border-bottom: 1px solid var(--tala-border, #e4e4e7);
                vertical-align: top;
                text-align: start;
                background: transparent;
                color: var(--tala-text, #18181b);
                overflow-wrap: break-word;
                word-break: normal;
            }
            .tt-table tbody tr:nth-child(even) {
                background: #fafafa;
            }
            .tt-table tbody tr:last-child th,
            .tt-table tbody tr:last-child td {
                border-bottom: 1px solid var(--tala-border, #d4d4d8);
            }
            .tt-cell-primary {
                display: block;
                font-weight: 600;
                color: var(--tala-text, #18181b);
            }
            .tt-cell-sub {
                display: block;
                font-size: 9.5px;
                color: var(--tala-muted, #52525c);
                margin-top: 1px;
                line-height: 1.3;
            }
            .tt-nowrap {
                white-space: nowrap;
            }
            .tt-type-pill {
                display: inline-block;
                padding: 1px 6px;
                border-radius: 3px;
                font-size: 9px;
                font-weight: 700;
                letter-spacing: 0.04em;
                text-transform: uppercase;
                white-space: nowrap;
                border: 1px solid var(--tala-border, #d4d4d8);
                background: var(--tala-surface-sunken, #f4f4f5);
                color: var(--tala-text, #27272a);
            }
            .tt-type-pill.is-lab {
                border-color: var(--tala-status-warning-icon, #d97706);
                background: var(--tala-status-warning-bg, #fffbeb);
                color: var(--tala-status-warning-fg, #92400e);
            }
            .tt-type-pill.is-lec {
                border-color: var(--tala-status-success-fg, #15803d);
                background: var(--tala-brand-tint, #f0fdf4);
                color: var(--tala-on-brand-tint, #166534);
            }
            .tt-tabular {
                font-variant-numeric: tabular-nums;
            }

            /* === Weekly Grid (Time-axis landscape) === */
            .tt-week-caption {
                display: flex;
                align-items: baseline;
                justify-content: space-between;
                gap: 8px;
                font-size: 11px;
                font-weight: 700;
                color: var(--tala-text, #18181b);
                padding: 0 0 6px 0;
                margin: 0 0 8px 0;
                border-bottom: 1.5px solid var(--tala-brand-foreground, #1f5f2c);
            }
            .tt-week-caption span {
                font-size: 9.5px;
                font-weight: 500;
                color: var(--tala-muted, #52525c);
            }
            .tt-week-grid {
                display: grid;
                grid-template-columns: 52px repeat(var(--tt-days, 6), minmax(0, 1fr));
                border: 1px solid var(--tala-border, #d4d4d8);
                border-radius: 4px;
                background: var(--tala-surface, #ffffff);
                overflow: visible;
            }
            .tt-week-axis {
                border-inline-end: 1px solid var(--tala-border, #d4d4d8);
                background: var(--tala-surface-sunken, #fafafa);
            }
            .tt-week-day {
                min-width: 0;
                border-inline-start: 1px solid var(--tala-border, #e4e4e7);
            }
            .tt-week-day-head {
                font-size: 10px;
                font-weight: 700;
                text-align: center;
                padding: 6px 4px;
                background: var(--tala-surface-sunken, #f4f4f5);
                color: var(--tala-text, #18181b);
                border-bottom: 1px solid var(--tala-border, #d4d4d8);
            }
            .tt-week-axis-body,
            .tt-week-day-body {
                position: relative;
                min-height: 580px;
                height: 580px;
            }
            .tt-week-axis-label {
                position: absolute;
                inset-inline-end: 5px;
                transform: translateY(-50%);
                font-size: 8.5px;
                color: var(--tala-muted, #52525c);
                white-space: nowrap;
            }
            .tt-week-axis-label.is-hour {
                font-weight: 700;
                color: var(--tala-text, #18181b);
            }
            .tt-week-axis-label.is-first {
                transform: translateY(0);
            }
            .tt-week-axis-label.is-last {
                transform: translateY(-100%);
            }
            .tt-week-rule {
                position: absolute;
                inset-inline-start: 0;
                inset-inline-end: 0;
                border-top: 1px dashed var(--tala-border, #e4e4e7);
            }
            .tt-week-rule.is-hour {
                border-top: 1px solid var(--tala-border, #d4d4d8);
            }
            .tt-week-break {
                position: absolute;
                inset-inline-start: 0;
                inset-inline-end: 0;
                display: flex;
                align-items: center;
                justify-content: center;
                background: var(--tala-surface-sunken, #f4f4f5);
                border-top: 1px dashed var(--tala-control-border, #a1a1aa);
                border-bottom: 1px dashed var(--tala-control-border, #a1a1aa);
                color: var(--tala-muted, #52525c);
                font-size: 8.5px;
                font-weight: 600;
                text-align: center;
                padding: 0 4px;
            }
            .tt-week-card {
                position: absolute;
                box-sizing: border-box;
                min-height: fit-content;
                padding: 3px 4px;
                overflow: visible;
                border: 1px solid color-mix(in srgb, var(--tala-status-success-fg, #15803d) 32%, var(--tala-border, #d4d4d8));
                border-radius: 3px;
                background: var(--tala-brand-tint, #f0fdf4);
                color: var(--tala-text, #18181b);
                display: flex;
                flex-direction: column;
                gap: 1px;
                font-size: 8.5px;
                line-height: 1.2;
            }
            .tt-week-card.is-lab {
                border-color: color-mix(in srgb, var(--tala-status-warning-fg, #b45309) 34%, var(--tala-border, #d4d4d8));
                background: var(--tala-status-warning-bg, #fffbeb);
            }
            .tt-week-card[data-course-color="2"]:not(.is-lab) {
                border-color: color-mix(in srgb, var(--tala-status-warning-fg, #b45309) 34%, var(--tala-border, #d4d4d8));
                background: #fff7ed;
            }
            .tt-week-card[data-course-color="3"]:not(.is-lab) {
                border-color: color-mix(in srgb, var(--tala-status-danger-fg, #9f1239) 34%, var(--tala-border, #d4d4d8));
                background: #fff1f2;
            }
            .tt-week-card[data-course-color="4"]:not(.is-lab) {
                border-color: color-mix(in srgb, var(--tala-muted, #3f3f46) 34%, var(--tala-border, #d4d4d8));
                background: var(--tala-surface-sunken, #f4f4f5);
            }
            .tt-week-card-head {
                display: flex;
                align-items: center;
                justify-content: space-between;
                gap: 3px;
                font-weight: 700;
                font-size: 8.5px;
            }
            .tt-week-card-code {
                overflow: hidden;
                text-overflow: ellipsis;
                white-space: nowrap;
            }
            .tt-week-card-badge {
                flex: none;
                font-size: 7.5px;
                font-weight: 700;
                padding: 0 3px;
                border-radius: 2px;
                border: 1px solid rgba(24, 24, 27, 0.2);
                background: rgba(255, 255, 255, 0.75);
            }
            .tt-week-card-title {
                font-weight: 600;
            }
            .tt-week-card-meta {
                color: var(--tala-muted, #3f3f46);
                font-size: 8px;
                overflow-wrap: anywhere;
            }

            /* === Dense Whole-Term Weekly Grid (6-Column Chronological Cards, zero squished lanes) === */
            .tt-week-columns {
                display: grid;
                grid-template-columns: repeat(var(--tt-days, 6), minmax(0, 1fr));
                gap: 6px;
                align-items: start;
            }
            .tt-week-col {
                border: 1px solid var(--tala-border, #d4d4d8);
                border-radius: 4px;
                background: var(--tala-surface, #ffffff);
                min-width: 0;
            }
            .tt-week-col-head {
                display: flex;
                align-items: center;
                justify-content: space-between;
                gap: 4px;
                padding: 5px 7px;
                background: var(--tala-surface-sunken, #f4f4f5);
                border-bottom: 1.5px solid var(--tala-brand-foreground, #1f5f2c);
                font-size: 10px;
                font-weight: 700;
                color: var(--tala-text, #18181b);
            }
            .tt-week-col-head span {
                font-size: 8.5px;
                font-weight: 600;
                color: var(--tala-muted, #52525c);
            }
            .tt-week-col-list {
                display: flex;
                flex-direction: column;
                gap: 4px;
                padding: 5px;
            }
            .tt-week-col-item {
                break-inside: avoid;
                page-break-inside: avoid;
                border: 1px solid color-mix(in srgb, var(--tala-status-success-fg, #15803d) 28%, var(--tala-border, #e4e4e7));
                border-radius: 3px;
                padding: 4px 5px;
                background: color-mix(in srgb, var(--tala-brand-tint, #f0fdf4) 55%, #ffffff);
                font-size: 8.5px;
                line-height: 1.25;
            }
            .tt-week-col-item.is-lab {
                border-color: color-mix(in srgb, var(--tala-status-warning-fg, #b45309) 32%, var(--tala-border, #e4e4e7));
                background: var(--tala-status-warning-bg, #fffbeb);
            }
            .tt-week-col-time {
                display: flex;
                align-items: center;
                justify-content: space-between;
                gap: 4px;
                font-weight: 700;
                color: var(--tala-text, #18181b);
                font-size: 8px;
                margin-bottom: 1px;
            }
            .tt-week-col-course {
                font-weight: 700;
                color: var(--tala-text, #18181b);
            }
            .tt-week-col-meta {
                color: var(--tala-muted, #3f3f46);
                font-size: 8px;
            }
            .tt-week-col-empty {
                padding: 8px;
                text-align: center;
                color: var(--tala-muted, #71717a);
                font-size: 9px;
            }

            @media print {
                .official-output {
                    padding: 0 !important;
                }
                .tt-print-wrap {
                    -webkit-print-color-adjust: exact;
                    print-color-adjust: exact;
                }
                .official-output .tt-table {
                    font-size: 9.5px;
                }
                .official-output .tt-table thead {
                    display: table-header-group;
                }
                .official-output .tt-table thead th {
                    padding: 6px 7px !important;
                    border: 0 !important;
                    border-top: 1.5px solid var(--tala-brand-foreground, #1f5f2c) !important;
                    border-bottom: 1.5px solid var(--tala-brand-foreground, #1f5f2c) !important;
                    background: var(--tala-surface-sunken, #f4f4f5) !important;
                    color: var(--tala-text, #18181b) !important;
                }
                .official-output .tt-table tbody th,
                .official-output .tt-table tbody td {
                    padding: 5.5px 7px !important;
                    border: 0 !important;
                    border-bottom: 1px solid var(--tala-border, #d4d4d8) !important;
                    overflow-wrap: break-word !important;
                    word-break: normal !important;
                    color: var(--tala-text, #18181b) !important;
                }
                .official-output .tt-table tbody td.tt-nowrap,
                .official-output .tt-table tbody td .tt-nowrap {
                    overflow-wrap: normal !important;
                    white-space: nowrap !important;
                }
                .official-output .tt-table tbody tr:nth-child(even) th,
                .official-output .tt-table tbody tr:nth-child(even) td {
                    background: #fafafa !important;
                }
                .official-output .tt-table tr {
                    break-inside: avoid;
                    page-break-inside: avoid;
                }
                .tt-week-grid {
                    break-inside: avoid;
                    page-break-inside: avoid;
                }
                .tt-week-axis-body,
                .tt-week-day-body {
                    min-height: 405px;
                    height: 405px;
                }
                .tt-week-packet:first-of-type .tt-week-axis-body,
                .tt-week-packet:first-of-type .tt-week-day-body {
                    min-height: 385px;
                    height: 385px;
                }
                .tt-week-packet + .tt-week-packet .tt-week-axis-body,
                .tt-week-packet + .tt-week-packet .tt-week-day-body {
                    min-height: 525px;
                    height: 525px;
                }
                .tt-week-packet + .tt-week-packet {
                    margin-top: 0;
                }
                .tt-draft-watermark span {
                    color: rgba(153, 27, 27, 0.09) !important;
                }
            }
        </style>
        @if ($isDraftOutput)
            <div class="tt-draft-watermark" aria-hidden="true"><span>DRAFT — NOT OFFICIAL</span></div>
        @endif
        <div class="tt-print-wrap">
            @if ($isDraftOutput)
                <div class="tt-draft-banner {{ ($schedule['draft_is_verified'] ?? false) ? 'is-verified' : '' }}" role="note" aria-label="Draft timetable notice">
                    <span><strong>Unpublished working copy for internal review only.</strong> Not valid for student or faculty distribution.</span>
                    <span><strong>{{ $schedule['reference'] ?? 'Draft' }}</strong> · {{ $schedule['draft_status_label'] ?? 'Unverified draft' }}</span>
                </div>
            @endif
            @php
                $totalRowCount = count($schedule['rows'] ?? []);
                $scopeMetaValue = filled($schedule['filter_description'] ?? null)
                    ? $schedule['filter_description'].' ('.$totalRowCount.' '.\Illuminate\Support\Str::plural('meeting', $totalRowCount).')'
                    : 'All classes ('.$totalRowCount.' '.\Illuminate\Support\Str::plural('meeting', $totalRowCount).')';
            @endphp
            <div class="tt-meta-band">
                @if (filled($schedule['term_dates'] ?? null))
                    <div class="tt-meta-item">
                        <span class="tt-meta-label">Inclusive dates</span>
                        <span class="tt-meta-value">{{ $schedule['term_dates'] }}</span>
                    </div>
                @endif
                <div class="tt-meta-item">
                    <span class="tt-meta-label">Scope</span>
                    <span class="tt-meta-value">{{ $scopeMetaValue }}</span>
                </div>
                <div class="tt-meta-item">
                    <span class="tt-meta-label">Layout</span>
                    <span class="tt-meta-value">{{ $hasWeeklySectionPackets ? (($weeklySectionPackets[0]['kind'] ?? 'Section').' weekly packet (Landscape)') : ($isWeeklyTimetablePrint ? 'Weekly grid (Landscape)' : 'Master schedule (Portrait)') }}</span>
                </div>
                @if (! $isDraftOutput && filled($schedule['published_at'] ?? null))
                    <div class="tt-meta-item">
                        <span class="tt-meta-label">Issued</span>
                        <span class="tt-meta-value">{{ $schedule['published_at'] }}</span>
                    </div>
                @endif
                <div class="tt-meta-item">
                    <span class="tt-meta-label">Prepared for</span>
                    <span class="tt-meta-value">{{ $schedule['owner'] }}</span>
                </div>
                @if (filled($schedule['authority_reference'] ?? null))
                    <div class="tt-meta-item">
                        <span class="tt-meta-label">Approval reference</span>
                        <span class="tt-meta-value">{{ $schedule['authority_reference'] }}</span>
                    </div>
                @endif
            </div>
        </div>
    @endif

    @if ($facultyOutput)
        <p class="schedule-owner">
            Official teaching schedule for <strong>{{ $schedule['owner'] }}</strong> ({{ $schedule['version_label'] }}).
            @if (filled($schedule['total_units'] ?? null))
                <br><strong>Total units:</strong> {{ $schedule['total_units'] }} · <strong>Weekly contact hours:</strong> {{ $schedule['weekly_contact_hours'] ?? '0' }} hrs/wk
            @endif
            @if ($schedule['version_state'] === \App\Models\PublishedTimetableVersion::StateSuperseded)
                <br><strong>Superseded version — not your current official schedule.</strong>
            @else
                <br>Check My schedule in TALA for any later updates.
            @endif
        </p>
    @elseif ($timetableOutput && $schedule['version_state'] === \App\Models\PublishedTimetableVersion::StateSuperseded)
        <p class="schedule-owner">
            <strong>Superseded historical schedule — not the current official timetable.</strong>
        </p>
    @elseif (! $studentOutput && ! $timetableOutput)
        <p class="schedule-owner">
            This A4 landscape output is bound to <strong>{{ $schedule['version_label'] }}</strong>
            for <strong>{{ $schedule['owner'] }}</strong>.
            Use the Student Hub or Faculty Workspace to confirm later revisions.
        </p>
    @endif
    @if (! $timetableOutput && ($schedule['filter_description'] ?? null))
        <p><strong>Filtered schedule — this is a subset of your official assignments.</strong><br>{{ $schedule['filter_description'] }}</p>
    @endif

    @if ($schedule['rows'] === [] && $externallyArranged === [])
        <div class="schedule-empty">No schedule is available for this exact timetable version.</div>
    @elseif ($studentOutput)
        <div class="schedule-owner student-print-owner">
            <p class="student-print-owner__identity">
                @if (filled($schedule['student_number'] ?? null))
                    <strong class="student-print-owner__number">{{ $schedule['student_number'] }}</strong>
                    <span aria-hidden="true">·</span>
                @endif
                <strong>{{ $schedule['owner'] }}</strong>
                @if (filled($schedule['program_name'] ?? null))
                    <span aria-hidden="true">·</span>
                    <span>{{ $schedule['program_name'] }}</span>
                @endif
            </p>
            @if (filled($schedule['total_units'] ?? null))
                <p class="student-print-owner__metrics">
                    <strong>Total units:</strong> {{ $schedule['total_units'] }} · <strong>Weekly contact hours:</strong> {{ $schedule['weekly_contact_hours'] ?? '0' }} hrs/wk
                </p>
            @endif
        </div>
        @if ($schedule['rows'] !== [])
            <div class="official-output-table finance-responsive-table">
                <table class="schedule-table student-print-table">
                    <caption class="tala-sr-only">Enrolled subjects and class schedule for {{ $schedule['owner'] }}</caption>
                    <colgroup>
                        <col style="width: 30%;">
                        <col style="width: 12%;">
                        <col style="width: 26%;">
                        <col style="width: 13%;">
                        <col style="width: 19%;">
                    </colgroup>
                    <thead>
                        <tr>
                            <th scope="col">Subject</th>
                            <th scope="col">Modality</th>
                            <th scope="col">Day and time</th>
                            <th scope="col">Room</th>
                            <th scope="col">Faculty</th>
                        </tr>
                    </thead>
                    <tbody>
                        @foreach ($schedule['rows'] as $row)
                            <tr>
                                <th scope="row" data-label="Subject">
                                    <div>
                                        <strong>{{ $row['description'] }}</strong>
                                        <br>
                                        <span class="student-print-course-code">{{ $row['course'] }}</span>
                                    </div>
                                </th>
                                <td data-label="Modality"><div>{{ $row['modality'] }}</div></td>
                                <td data-label="Day and time"><div>{{ $row['schedule'] ?? trim($row['day'].' '.$row['time']) }}</div></td>
                                <td data-label="Room"><div>{{ $row['room'] }}</div></td>
                                <td data-label="Faculty"><div>{{ $row['faculty'] ?: 'Not assigned' }}</div></td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
        @endif
        @if ($studentBreaks !== [])
            <div class="student-print-break" role="note" aria-label="Scheduled break">
                <strong>Break</strong>
                <span>{{ collect($studentBreaks)->pluck('summary')->implode(' · ') }}</span>
            </div>
        @endif
        @if ($externallyArranged !== [])
            <div class="official-output-table finance-responsive-table" style="margin-top: 0.75rem;">
                <table class="schedule-table student-print-table">
                    <caption style="caption-side: top; text-align: start; font-weight: 600; padding: 6px 0; border-bottom: 1px solid #d4d4d8;">Externally arranged classes</caption>
                    <thead><tr><th scope="col">Subject</th><th scope="col">Class</th><th scope="col">Units</th><th scope="col">Faculty / Adviser</th><th scope="col">Arrangement</th></tr></thead>
                    <tbody>
                        @foreach ($externallyArranged as $item)
                            <tr>
                                <th scope="row" data-label="Subject"><div><strong>{{ $item['description'] }}</strong><br><span class="student-print-course-code">{{ $item['course'] }}</span></div></th>
                                <td data-label="Class"><div>{{ $item['section'] }}</div></td>
                                <td data-label="Units"><div>{{ $item['units'] }}</div></td>
                                <td data-label="Faculty / Adviser"><div>{{ $item['faculty'] ?: 'Not assigned' }}</div></td>
                                <td data-label="Arrangement"><div>{{ $item['note'] }}</div></td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
        @endif
    @else
        @if ($schedule['rows'] !== [])
            @php
                $showRevisionColumn = collect($schedule['rows'])->contains(
                    fn (array $row): bool => filled($row['revision_marker'] ?? null) && ! in_array($row['revision_marker'], ['Current', 'Initial publication'], true),
                );
            @endphp
            @if ($isWeeklyTimetablePrint && is_array($weeklyPresentation))
                @php
                    $weekDays = $weeklyPresentation['days'] ?? [];
                    $weekMeetings = $weeklyPresentation['meetings'] ?? [];
                    $weekTicks = $weeklyPresentation['ticks'] ?? [];
                    $weekBreaks = $weeklyPresentation['blockedPeriods'] ?? [];
                @endphp
                <div class="tt-print-wrap">
                    @if ($hasWeeklySectionPackets)
                        @foreach ($weeklySectionPackets as $packetIndex => $packet)
                            @php $packetKind = (string) ($packet['kind'] ?? 'Section'); @endphp
                            <section class="tt-week-packet" aria-label="{{ $packetKind }} {{ $packet['label'] }} weekly timetable">
                                <div class="tt-week-caption">
                                    <div>
                                        <strong>{{ $packetKind }}: {{ $packet['label'] }}</strong>
                                        @if (filled($packet['program'] ?? null))
                                            <span class="tt-week-packet__program">{{ $packet['program'] }}</span>
                                        @endif
                                    </div>
                                    <span>{{ $packet['meeting_count'] }} {{ \Illuminate\Support\Str::plural('meeting', $packet['meeting_count']) }} · {{ $packetKind }} {{ $packetIndex + 1 }} of {{ count($weeklySectionPackets) }}</span>
                                </div>
                                <div class="tt-week-grid" style="--tt-days: {{ max(1, count($weekDays)) }};">
                                    <div class="tt-week-axis" aria-hidden="true">
                                        <div class="tt-week-day-head">Time</div>
                                        <div class="tt-week-axis-body">
                                            @foreach ($weekTicks as $tick)
                                                @if (str_contains($tick['label'], ':00 ') || $loop->first || $loop->last)
                                                    <span @class([
                                                        'tt-week-axis-label',
                                                        'is-hour' => str_contains($tick['label'], ':00 '),
                                                        'is-first' => $loop->first,
                                                        'is-last' => $loop->last,
                                                    ]) style="top: {{ $tick['offset'] }}%;">{{ $tick['label'] }}</span>
                                                @endif
                                            @endforeach
                                        </div>
                                    </div>
                                    @foreach ($weekDays as $day)
                                        <section class="tt-week-day" aria-label="{{ $day['label'] }}">
                                            <div class="tt-week-day-head">{{ $day['label'] }}</div>
                                            <div class="tt-week-day-body">
                                                @foreach ($weekTicks as $tick)
                                                    <span @class(['tt-week-rule', 'is-hour' => str_contains($tick['label'], ':00 ')]) style="top: {{ $tick['offset'] }}%;"></span>
                                                @endforeach
                                                @foreach ($weekBreaks as $period)
                                                    @if (($period['day'] ?? null) === $day['number'])
                                                        <div class="tt-week-break" style="top: {{ $period['top'] }}%; height: {{ $period['height'] }}%;">
                                                            {{ ($period['label'] ?? '') === 'Approved break' ? 'Lunch break' : ($period['label'] ?? 'Break') }}
                                                        </div>
                                                    @endif
                                                @endforeach
                                                @foreach ($packet['meetings'] as $meeting)
                                                    @if (($meeting['plottable'] ?? false) && ($meeting['day'] ?? null) === $day['number'])
                                                        @php
                                                            $badge = $meeting['componentBadge'] ?? (($meeting['component'] ?? '') === 'Laboratory' ? 'LAB' : 'LEC');
                                                            $isLab = $badge === 'LAB';
                                                            $lanes = max(1, (int) ($meeting['lanes'] ?? 1));
                                                            $lane = (int) ($meeting['lane'] ?? 0);
                                                            $colorSlot = $weeklyPresentation['courseColors'][$meeting['courseCode'] ?? ''] ?? ((crc32((string) ($meeting['courseCode'] ?? '')) % 4) + 1);
                                                        @endphp
                                                        <div
                                                            class="tt-week-card {{ $isLab ? 'is-lab' : '' }}"
                                                            data-course-color="{{ $colorSlot }}"
                                                            style="top: {{ $meeting['top'] }}%; height: {{ $meeting['height'] }}%; left: {{ $lane / $lanes * 100 }}%; width: {{ 100 / $lanes }}%;"
                                                        >
                                                            <div class="tt-week-card-head">
                                                                <span class="tt-week-card-code">{{ $meeting['courseCode'] }}</span>
                                                                <span class="tt-week-card-badge">{{ $badge }}</span>
                                                            </div>
                                                            @if (filled($meeting['courseTitle'] ?? null))
                                                                <div class="tt-week-card-title">{{ $meeting['courseTitle'] }}</div>
                                                            @endif
                                                            <div class="tt-week-card-meta">{{ $meeting['time'] }} · {{ $meeting['room'] }}</div>
                                                            <div class="tt-week-card-meta">{{ $meeting['faculty'] ?: 'Not assigned' }}</div>
                                                        </div>
                                                    @endif
                                                @endforeach
                                            </div>
                                        </section>
                                    @endforeach
                                </div>
                            </section>
                        @endforeach
                    @else
                    <div class="tt-week-caption">
                        <strong>{{ $schedule['identity_line'] ?? $schedule['version_label'] }}</strong>
                        <span>{{ count($weekMeetings) }} {{ \Illuminate\Support\Str::plural('meeting', count($weekMeetings)) }}</span>
                    </div>

                    @if ($useDenseWeeklyColumns)
                        <div class="tt-week-columns" style="--tt-days: {{ max(1, count($weekDays)) }};">
                            @foreach ($weekDays as $day)
                                @php
                                    $dayMeetings = collect($weekMeetings)
                                        ->where('day', $day['number'])
                                        ->sortBy([['start', 'asc'], ['courseCode', 'asc']])
                                        ->values();
                                @endphp
                                <section class="tt-week-col">
                                    <header class="tt-week-col-head">
                                        <strong>{{ $day['label'] }}</strong>
                                        <span>{{ $dayMeetings->count() }}</span>
                                    </header>
                                    <div class="tt-week-col-list">
                                        @forelse ($dayMeetings as $meeting)
                                            @php
                                                $badge = $meeting['componentBadge'] ?? (($meeting['component'] ?? '') === 'Laboratory' ? 'LAB' : 'LEC');
                                                $isLab = $badge === 'LAB';
                                                $secLabel = trim((string) ($meeting['sectionDisplay'] ?? $meeting['class'] ?? ''));
                                            @endphp
                                            <article class="tt-week-col-item {{ $isLab ? 'is-lab' : '' }}">
                                                <div class="tt-week-col-time">
                                                    <span>{{ $meeting['time'] }}</span>
                                                    <span class="tt-week-card-badge">{{ $badge }}</span>
                                                </div>
                                                <div class="tt-week-col-course">{{ $meeting['courseCode'] }}@if (filled($meeting['courseTitle'] ?? null)) · {{ $meeting['courseTitle'] }}@endif</div>
                                                @if (! $singleSectionScope && $secLabel !== '')
                                                    <div class="tt-week-col-meta">Sec: {{ $secLabel }}</div>
                                                @endif
                                                <div class="tt-week-col-meta">{{ $meeting['room'] }} · {{ $meeting['faculty'] ?: 'Not assigned' }}</div>
                                            </article>
                                        @empty
                                            <div class="tt-week-col-empty">No meetings</div>
                                        @endforelse
                                    </div>
                                </section>
                            @endforeach
                        </div>
                    @else
                        <div class="tt-week-grid" style="--tt-days: {{ max(1, count($weekDays)) }};">
                            <div class="tt-week-axis" aria-hidden="true">
                                <div class="tt-week-day-head">Time</div>
                                <div class="tt-week-axis-body">
                                    @foreach ($weekTicks as $tick)
                                        @if (str_contains($tick['label'], ':00 ') || $loop->first || $loop->last)
                                            <span @class([
                                                'tt-week-axis-label',
                                                'is-hour' => str_contains($tick['label'], ':00 '),
                                                'is-first' => $loop->first,
                                                'is-last' => $loop->last,
                                            ]) style="top: {{ $tick['offset'] }}%;">{{ $tick['label'] }}</span>
                                        @endif
                                    @endforeach
                                </div>
                            </div>
                            @foreach ($weekDays as $day)
                                <section class="tt-week-day" aria-label="{{ $day['label'] }}">
                                    <div class="tt-week-day-head">{{ $day['label'] }}</div>
                                    <div class="tt-week-day-body">
                                        @foreach ($weekTicks as $tick)
                                            <span @class(['tt-week-rule', 'is-hour' => str_contains($tick['label'], ':00 ')]) style="top: {{ $tick['offset'] }}%;"></span>
                                        @endforeach
                                        @foreach ($weekBreaks as $period)
                                            @if (($period['day'] ?? null) === $day['number'])
                                                <div class="tt-week-break" style="top: {{ $period['top'] }}%; height: {{ $period['height'] }}%;">
                                                    {{ ($period['label'] ?? '') === 'Approved break' ? 'Lunch break' : ($period['label'] ?? 'Break') }}
                                                </div>
                                            @endif
                                        @endforeach
                                        @foreach ($weekMeetings as $meeting)
                                            @if (($meeting['plottable'] ?? false) && ($meeting['day'] ?? null) === $day['number'])
                                                @php
                                                    $badge = $meeting['componentBadge'] ?? (($meeting['component'] ?? '') === 'Laboratory' ? 'LAB' : 'LEC');
                                                    $isLab = $badge === 'LAB';
                                                    $lanes = max(1, (int) ($meeting['lanes'] ?? 1));
                                                    $lane = (int) ($meeting['lane'] ?? 0);
                                                    $secLabel = trim((string) ($meeting['sectionDisplay'] ?? $meeting['class'] ?? ''));
                                                    $colorSlot = $weeklyPresentation['courseColors'][$meeting['courseCode'] ?? ''] ?? ((crc32((string) ($meeting['courseCode'] ?? '')) % 4) + 1);
                                                @endphp
                                                <div
                                                    class="tt-week-card {{ $isLab ? 'is-lab' : '' }}"
                                                    data-course-color="{{ $colorSlot }}"
                                                    style="top: {{ $meeting['top'] }}%; height: {{ $meeting['height'] }}%; left: {{ $lane / $lanes * 100 }}%; width: {{ 100 / $lanes }}%;"
                                                >
                                                    <div class="tt-week-card-head">
                                                        <span class="tt-week-card-code">{{ $meeting['courseCode'] }}</span>
                                                        <span class="tt-week-card-badge">{{ $badge }}</span>
                                                    </div>
                                                    @if (filled($meeting['courseTitle'] ?? null))
                                                        <div class="tt-week-card-title">{{ $meeting['courseTitle'] }}</div>
                                                    @endif
                                                    @if (! $singleSectionScope && $secLabel !== '')
                                                        <div class="tt-week-card-meta">{{ $secLabel }}</div>
                                                    @endif
                                                    <div class="tt-week-card-meta">{{ $meeting['time'] }} · {{ $meeting['room'] }}</div>
                                                    <div class="tt-week-card-meta">{{ $meeting['faculty'] ?: 'Not assigned' }}</div>
                                                </div>
                                            @endif
                                        @endforeach
                                    </div>
                                </section>
                            @endforeach
                        </div>
                    @endif
                    @endif
                </div>
            @elseif ($timetableOutput)
                <div class="official-output-table tt-print-wrap">
                    <table class="tt-table">
                        <caption class="tala-sr-only">{{ $schedule['identity_line'] ?? $schedule['version_label'] }}</caption>
                        <colgroup>
                            @if ($showRevisionColumn)
                                <col style="width: 22%;">
                                <col style="width: 16%;">
                                <col style="width: 8%;">
                                <col style="width: 17%;">
                                <col style="width: 13%;">
                                <col style="width: 15%;">
                                <col style="width: 9%;">
                            @else
                                <col style="width: 25%;">
                                <col style="width: 17%;">
                                <col style="width: 9%;">
                                <col style="width: 18%;">
                                <col style="width: 14%;">
                                <col style="width: 17%;">
                            @endif
                        </colgroup>
                        <thead>
                            <tr>
                                <th scope="col">Course</th>
                                <th scope="col">Section</th>
                                <th scope="col">Type</th>
                                <th scope="col">Schedule</th>
                                <th scope="col">Room &amp; Mode</th>
                                <th scope="col">Faculty</th>
                                @if ($showRevisionColumn)<th scope="col">Notes</th>@endif
                            </tr>
                        </thead>
                        <tbody>
                            @foreach ($schedule['rows'] as $row)
                                @php
                                    $isLabRow = str_contains(strtolower((string) ($row['component'] ?? '')), 'lab');
                                    $typeBadgeLabel = $isLabRow ? 'LAB' : 'LEC';
                                    $roomText = trim((string) ($row['room'] ?? ''));
                                    $modalityText = trim((string) ($row['modality'] ?? ''));
                                    $showModalitySubline = $modalityText !== '' && strcasecmp($roomText, $modalityText) !== 0;
                                @endphp
                                <tr>
                                    <th scope="row" data-label="Course">
                                        <span class="tt-cell-primary">{{ $row['course'] }}</span>
                                        <span class="tt-cell-sub">{{ $row['description'] }}</span>
                                    </th>
                                    <td data-label="Section"><span class="tt-cell-primary">{{ $row['section'] }}</span></td>
                                    <td data-label="Type" class="tt-nowrap">
                                        <span class="tt-type-pill {{ $isLabRow ? 'is-lab' : 'is-lec' }}">{{ $typeBadgeLabel }}</span>
                                    </td>
                                    <td data-label="Schedule">
                                        <span class="tt-cell-primary tt-nowrap">{{ $row['day'] }}</span>
                                        <span class="tt-cell-sub tt-tabular tt-nowrap">{{ $row['time'] }}</span>
                                    </td>
                                    <td data-label="Room &amp; Mode">
                                        <span class="tt-cell-primary">{{ $roomText }}</span>
                                        @if ($showModalitySubline)
                                            <span class="tt-cell-sub">{{ $modalityText }}</span>
                                        @endif
                                    </td>
                                    <td data-label="Faculty">{{ $row['faculty'] ?: 'Not assigned' }}</td>
                                    @if ($showRevisionColumn)<td data-label="Notes">{{ filled($row['revision_marker'] ?? null) ? $row['revision_marker'] : '—' }}</td>@endif
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>
            @else
                <div class="official-output-table finance-responsive-table">
                    <table class="schedule-table">
                        <caption style="caption-side: top; text-align: start; font-weight: 600; padding: 8px 0; border-bottom: 1px solid #d4d4d8;">{{ $schedule['identity_line'] ?? $schedule['version_label'] }}</caption>
                        <thead>
                            <tr>
                                @unless ($facultyOutput)<th scope="col">Term</th>@endunless
                                <th scope="col">Subject</th>
                                @unless ($facultyOutput)<th scope="col">Code</th>@endunless
                                <th scope="col">Class</th>
                                <th scope="col">Component</th>
                                <th scope="col">Day</th>
                                <th scope="col">Time</th>
                                <th scope="col">Room</th>
                                <th scope="col">Modality</th>
                                @unless ($facultyOutput)<th scope="col">Faculty</th>@endunless
                                @if ($showRevisionColumn)<th scope="col">Notes</th>@endif
                            </tr>
                        </thead>
                        <tbody>
                            @foreach ($schedule['rows'] as $row)
                                <tr>
                                    @unless ($facultyOutput)<td data-label="Term">{{ $row['term'] }}</td>@endunless
                                    <th scope="row" data-label="Subject"><span class="schedule-course-title">{{ $row['description'] }}</span>@if ($facultyOutput)<br><span class="schedule-source-code">{{ $row['course'] }}</span>@endif</th>
                                    @unless ($facultyOutput)<td data-label="Code" class="schedule-source-code">{{ $row['course'] }}</td>@endunless
                                    <td data-label="Class">{{ $row['section'] }}</td>
                                    <td data-label="Component">{{ $row['component'] }}</td>
                                    <td data-label="Day">{{ $row['day'] }}</td>
                                    <td data-label="Time" class="schedule-meeting-time">{{ $row['time'] }}</td>
                                    <td data-label="Room">{{ $row['room'] }}</td>
                                    <td data-label="Modality">{{ $row['modality'] }}</td>
                                    @unless ($facultyOutput)<td data-label="Faculty">{{ $row['faculty'] ?: 'Not assigned' }}</td>@endunless
                                    @if ($showRevisionColumn)<td data-label="Notes">{{ filled($row['revision_marker'] ?? null) ? $row['revision_marker'] : '—' }}</td>@endif
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>
            @endif
        @endif
        @if ($facultyOutput && $externallyArranged !== [])
            <div class="official-output-table finance-responsive-table" style="margin-top: 1rem;">
                <table class="schedule-table">
                    <caption style="caption-side: top; text-align: start; font-weight: 600; padding: 8px 0; border-bottom: 1px solid #d4d4d8;">Externally arranged classes</caption>
                    <thead>
                        <tr>
                            <th scope="col">Subject</th>
                            <th scope="col">Class</th>
                            <th scope="col">Role</th>
                            <th scope="col">Units</th>
                            <th scope="col">Arrangement</th>
                        </tr>
                    </thead>
                    <tbody>
                        @foreach ($externallyArranged as $item)
                            <tr>
                                <th scope="row" data-label="Subject"><span class="schedule-course-title">{{ $item['description'] }}</span><br><span class="schedule-source-code">{{ $item['course'] }}</span></th>
                                <td data-label="Class">{{ $item['section'] }}</td>
                                <td data-label="Role">{{ $item['role'] }}</td>
                                <td data-label="Units">{{ $item['units'] }}</td>
                                <td data-label="Arrangement">{{ $item['note'] }}</td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
        @endif
        @if ($timetableOutput)
            @if (! $isDraftOutput)
                <section class="tt-signatories" aria-label="Timetable authorization">
                    <div class="tt-sign-line">
                        <strong>Prepared by (Registrar)</strong>
                        <span>Office of the Registrar</span>
                    </div>
                    <div class="tt-sign-line">
                        <strong>Reviewed &amp; Approved by (Academic Head)</strong>
                        <span>Office of the Academic Head</span>
                    </div>
                </section>
            @endif
            <x-slot:documentFooter>
                <footer class="official-output-footer tt-doc-ref">
                    @if ($isDraftOutput)
                        {{ $schedule['reference'] }} · {{ config('institution.name') }} — Office of the Registrar (Internal review copy)
                    @else
                        {{ $schedule['reference'] }} · {{ config('institution.name') }} — Office of the Registrar
                    @endif
                </footer>
            </x-slot:documentFooter>
        @endif
    @endif
</x-official-output-layout>
