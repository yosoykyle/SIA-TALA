<?php

namespace App\Http\Controllers;

use App\Actions\Authentication\WorkspaceContextResolver;
use App\Actions\Grades\CurrentClassRosterOutput;
use App\Actions\Grades\GradeRosterSpreadsheetService;
use App\Models\ClassOfferingTeachingAssignment;
use App\Models\GradeRoster;
use App\Models\OutputAccessLog;
use App\Models\User;
use Illuminate\Http\Response;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Component\HttpFoundation\StreamedResponse;

class GradeRosterOutputController extends Controller
{
    public function print(GradeRoster $roster): Response
    {
        $snapshot = app(CurrentClassRosterOutput::class)->forRoster($roster, $this->actor());
        $roster = $snapshot['roster'];
        $generatedAt = $snapshot['generatedAt'];
        $html = view('outputs.class-roster', compact('roster', 'generatedAt'))->render();
        $this->recordAccess($roster, 'print');

        return response($html);
    }

    public function csv(GradeRoster $roster): StreamedResponse
    {
        $snapshot = app(CurrentClassRosterOutput::class)->forRoster($roster, $this->actor());
        $roster = $snapshot['roster'];
        $generatedAt = $snapshot['generatedAt'];
        $stream = fopen('php://temp', 'w+');
        abort_unless(is_resource($stream), 500, 'The class roster CSV could not be prepared.');
        fwrite($stream, "\xEF\xBB\xBF");
        fputcsv($stream, $snapshot['headers'], ',', '"', '', "\r\n");

        foreach ($snapshot['rows'] as $row) {
            fputcsv($stream, array_map($this->safeCsvCell(...), $row), ',', '"', '', "\r\n");
        }

        rewind($stream);
        $csv = stream_get_contents($stream);
        fclose($stream);
        abort_unless(is_string($csv), 500, 'The class roster CSV could not be prepared.');

        $this->recordAccess($roster, 'download');
        $classReference = Str::slug((string) ($roster->section->code ?? $roster->id));
        $filename = "tala-class-roster-{$classReference}-{$generatedAt->format('Ymd-His')}-PHT.csv";

        return response()->streamDownload(function () use ($csv): void {
            echo $csv;
        }, $filename, ['Content-Type' => 'text/csv; charset=UTF-8']);
    }

    public function gradeSheet(GradeRoster $roster): BinaryFileResponse
    {
        $result = app(GradeRosterSpreadsheetService::class)->exportGradeSheet($roster, $this->actor());
        $this->recordAccess($roster, 'download', 'Class Grade Sheet');

        return response()->download(
            $result['path'],
            $result['filename'],
            ['Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet'],
        )->deleteFileAfterSend(true);
    }

    private function actor(): User
    {
        $user = auth()->user();

        abort_unless($user instanceof User, 403);

        return $user;
    }

    private function recordAccess(GradeRoster $roster, string $action, string $outputType = 'Class Roster'): void
    {
        $user = auth()->user();
        OutputAccessLog::query()->create([
            'output_type' => $outputType,
            'source_record_type' => GradeRoster::class,
            'source_record_id' => $roster->id,
            'actor_user_id' => $user?->id,
            'actor_role' => $user instanceof User ? $this->roleInUse($user, $roster) : null,
            'action' => $action,
            'copy_context' => 'current official membership',
            'row_count' => $roster->rows()->where('is_current_membership', true)->count(),
            'purpose' => 'Authorized teaching and Registrar roster operations.',
            'sensitivity' => 'restricted_academic_roster',
            'status' => 'generated',
            'occurred_at' => now(),
        ]);
    }

    /**
     * The role the person is acting in: their selected workspace when set, else
     * Faculty when they teach this class, else their Registrar or Academic Head role.
     */
    private function roleInUse(User $user, GradeRoster $roster): ?string
    {
        $selected = app(WorkspaceContextResolver::class)->selected($user);

        if ($selected !== null && $user->hasRole($selected)) {
            return $selected;
        }

        $teachesClass = $user->hasRole(User::StaffRoleFaculty)
            && ClassOfferingTeachingAssignment::query()
                ->where('section_id', $roster->section_id)
                ->where('faculty_user_id', $user->id)
                ->where('state', ClassOfferingTeachingAssignment::StateActive)
                ->exists();

        return match (true) {
            $teachesClass => User::StaffRoleFaculty,
            $user->hasRole(User::StaffRoleRegistrar) => User::StaffRoleRegistrar,
            $user->hasRole(User::StaffRoleAcademicHead) => User::StaffRoleAcademicHead,
            default => $user->getRoleNames()->first(),
        };
    }

    private function safeCsvCell(mixed $value): string
    {
        $value = (string) ($value ?? '');

        return preg_match('/^[=+\-@\t\r]/', $value) === 1 ? "'{$value}" : $value;
    }
}
