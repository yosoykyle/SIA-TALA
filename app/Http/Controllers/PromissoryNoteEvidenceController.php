<?php

namespace App\Http\Controllers;

use App\Models\FinancialAccommodation;
use App\Models\User;
use App\Support\PrivateDocumentResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\HttpFoundation\Response;

class PromissoryNoteEvidenceController extends Controller
{
    public function __invoke(Request $request, FinancialAccommodation $financialAccommodation): Response
    {
        $actor = $request->user();
        abort_unless($actor instanceof User && $actor->canAuthenticate(), 401);

        $financialAccommodation->loadMissing('studentProfile');
        $isAccounting = $actor->hasRole(User::StaffRoleAccounting);
        $isOwner = (int) $financialAccommodation->studentProfile?->user_id === (int) $actor->id;
        abort_unless($isAccounting || $isOwner, 403);

        $path = str_replace('\\', '/', (string) $financialAccommodation->private_evidence_reference);
        abort_unless(
            $path !== ''
            && str_starts_with($path, 'promissory-note-evidence/')
            && ! str_contains($path, '../')
            && Storage::disk('local')->exists($path),
            404,
        );

        $contents = Storage::disk('local')->get($path);
        abort_if($contents === null, 404);

        $mimeType = Storage::disk('local')->mimeType($path) ?: 'application/octet-stream';
        $inline = $request->routeIs('finance.promissory-note-evidence.view');

        return PrivateDocumentResponse::make(
            contents: $contents,
            filenameStem: 'promissory-note-evidence-'.$financialAccommodation->id,
            storedMimeType: $mimeType,
            inline: $inline,
            beforeRespond: static function () use ($actor, $financialAccommodation): void {
                DB::table('activity_log')->insert([
                    'log_name' => 'registration_finance',
                    'description' => 'Private promissory note supporting document accessed.',
                    'subject_type' => FinancialAccommodation::class,
                    'subject_id' => $financialAccommodation->id,
                    'event' => 'promissory_note_evidence_accessed',
                    'causer_type' => User::class,
                    'causer_id' => $actor->id,
                    'properties' => json_encode([
                        'student_profile_id' => $financialAccommodation->student_profile_id,
                        'term_id' => $financialAccommodation->term_id,
                    ], JSON_THROW_ON_ERROR),
                    'created_at' => now(),
                    'updated_at' => now(),
                ]);
            },
        );
    }
}
