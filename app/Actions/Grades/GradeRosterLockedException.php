<?php

namespace App\Actions\Grades;

use RuntimeException;

/**
 * A grade save or submission that can never succeed from the page as it is
 * loaded: the class changed, grade entry closed, or the teacher lost access.
 * Retrying cannot help; the faculty member must reload the class.
 */
class GradeRosterLockedException extends RuntimeException
{
    public const ReasonStale = 'stale';

    public const ReasonWindowClosed = 'window_closed';

    public const ReasonTermClosed = 'term_closed';

    public const ReasonAlreadySubmitted = 'already_submitted';

    public const ReasonNotEditable = 'not_editable';

    public const ReasonNotDesignated = 'not_designated';

    public function __construct(string $message, public readonly string $reason)
    {
        parent::__construct($message);
    }

    /**
     * Plain, faculty-voiced explanation of why the change was not saved.
     */
    public function facultyMessage(): string
    {
        return match ($this->reason) {
            self::ReasonStale => 'This class changed while you had it open, so your latest change wasn’t saved. Reload to see the current class list and results.',
            self::ReasonWindowClosed => 'Grade entry has closed, so your latest change wasn’t saved. Reload to see the class as it is now.',
            self::ReasonTermClosed => 'This term is closed, so grades can no longer be changed.',
            self::ReasonAlreadySubmitted => 'You already submitted this class. The Registrar is reviewing it, so results can’t be changed here.',
            self::ReasonNotDesignated => 'You’re no longer the teacher entering grades for this class. Reload to see your current access.',
            default => 'This class can’t be changed right now. Reload to see its current status.',
        };
    }
}
