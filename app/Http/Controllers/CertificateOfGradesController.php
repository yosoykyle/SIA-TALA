<?php

namespace App\Http\Controllers;

use App\Actions\Academics\CertificateOfGradesProjection;
use App\Filament\Resources\StudentProfiles\StudentProfileResource;
use App\Filament\Student\Pages\Academics;
use App\Models\OutputAccessLog;
use App\Models\StudentProfile;
use App\Models\Term;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

class CertificateOfGradesController extends Controller
{
    public function __construct(
        private readonly CertificateOfGradesProjection $projection,
    ) {}

    public function __invoke(Request $request, StudentProfile $student, Term $term): Response
    {
        $user = auth()->user();
        abort_unless($user instanceof User && $user->canAuthenticate(), 403);

        $isOwningStudent = $user->hasRole('student') && (int) $user->studentProfile?->id === (int) $student->id;
        $isRegistrar = $user->hasRole(User::StaffRoleRegistrar);
        abort_unless($isOwningStudent || $isRegistrar, 403);

        $isOfficial = $isRegistrar && ! $isOwningStudent && $request->query('copy') !== 'unofficial';
        $cog = $this->projection->forStudentAndTerm($student, $term);

        abort_if(
            ! $cog['available'],
            409,
            $cog['unavailable_reason'] ?? 'Grades for this term are not yet complete and released.',
        );

        if ($isOfficial && $cog['official_restricted']) {
            abort(409, $cog['official_restriction_reason'] ?? 'Official grade certification is restricted due to an active hold.');
        }

        $asOf = now('Asia/Manila');
        $html = view('outputs.certificate-of-grades', [
            'student' => $student,
            'term' => $term,
            'cog' => $cog,
            'isOfficial' => $isOfficial,
            'asOf' => $asOf,
            'backUrl' => $isOfficial
                ? StudentProfileResource::getUrl('view', ['record' => $student, 'recordTab' => 'academic', 'academicTerm' => $term->id], panel: 'admin')
                : Academics::getUrl(panel: 'student'),
            'backLabel' => $isOfficial ? 'Back to student record' : 'Back to grades',
        ])->render();

        OutputAccessLog::query()->create([
            'output_type' => $isOfficial ? 'Certificate of Grades (Official)' : 'Certificate of Grades (Unofficial)',
            'source_record_type' => StudentProfile::class,
            'source_record_id' => $student->id,
            'student_profile_id' => $student->id,
            'actor_user_id' => $user->id,
            'actor_role' => $isOfficial ? User::StaffRoleRegistrar : ($user->getRoleNames()->first() ?? 'student'),
            'action' => 'print',
            'copy_context' => ($isOfficial ? 'official registrar copy' : 'unofficial student copy').' as of '.$asOf->toIso8601String(),
            'row_count' => count($cog['rows']),
            'purpose' => $isOfficial ? 'Authorized official per-term Certificate of Grades.' : 'Authorized unofficial student grade reference.',
            'sensitivity' => 'restricted_student_academic_record',
            'status' => 'generated',
            'occurred_at' => $asOf,
        ]);

        return response($html, 200, ['Content-Type' => 'text/html; charset=UTF-8']);
    }
}
