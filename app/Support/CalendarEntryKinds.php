<?php

namespace App\Support;

/**
 * The academic calendar event types, shared by the public calendar and the workspace calendar panel.
 */
final class CalendarEntryKinds
{
    /** @return array<string, array{label: string, icon: string}> */
    public static function all(): array
    {
        return [
            'classes' => ['label' => 'Classes', 'icon' => 'heroicon-o-academic-cap'],
            'enrollment' => ['label' => 'Enrollment', 'icon' => 'heroicon-o-clipboard-document-check'],
            'exam' => ['label' => 'Examinations', 'icon' => 'heroicon-o-pencil-square'],
            'event' => ['label' => 'School events', 'icon' => 'heroicon-o-flag'],
            'no-class' => ['label' => 'No classes', 'icon' => 'heroicon-o-sun'],
            'make-up' => ['label' => 'Make-up classes', 'icon' => 'heroicon-o-arrow-path'],
        ];
    }
}
