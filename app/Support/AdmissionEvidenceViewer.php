<?php

namespace App\Support;

use App\Models\DocumentEvidence;
use Closure;
use Filament\Actions\Action;
use Filament\Support\Enums\Alignment;
use Filament\Support\Enums\Width;
use Illuminate\Support\Facades\Blade;
use Illuminate\Support\HtmlString;

/**
 * Opens a private admissions copy in the shared document viewer sheet instead of a new browser tab.
 *
 * Reuses the authorized inline `admissions.evidence.view` route, so ownership and Registrar checks stay in
 * AdmissionEvidenceService; the viewer only renders PDF, JPEG and PNG, matching that route.
 */
class AdmissionEvidenceViewer
{
    public const ViewableMimeTypes = ['application/pdf', 'image/jpeg', 'image/png'];

    /**
     * @param  Closure(mixed ...): ?DocumentEvidence  $resolveEvidence  receives the action's injected utilities (e.g. $record)
     */
    public static function configure(Action $action, Closure $resolveEvidence, string $privacyNote = 'Private to you and authorized Registrar staff. If your browser cannot display the file, download it below.'): Action
    {
        return $action
            ->modalHeading(fn (Action $action): string => self::title($action->evaluate($resolveEvidence)))
            ->modalWidth(Width::FiveExtraLarge)
            ->modalSubmitAction(false)
            ->modalCancelActionLabel('Close')
            ->modalFooterActionsAlignment(Alignment::End)
            ->extraModalFooterActions(function (Action $action) use ($resolveEvidence): array {
                $evidence = $action->evaluate($resolveEvidence);
                if (! $evidence instanceof DocumentEvidence || ! $evidence->exists || $evidence->getKey() === null) {
                    return [];
                }

                return [
                    Action::make('downloadCopy')
                        ->label('Download copy')
                        ->icon('heroicon-o-arrow-down-tray')
                        ->color('gray')
                        ->outlined()
                        ->url(route('admissions.evidence.download', ['evidence' => $evidence])),
                ];
            })
            ->stickyModalHeader()
            ->stickyModalFooter()
            ->modalContent(function (Action $action) use ($resolveEvidence, $privacyNote): HtmlString {
                $evidence = $action->evaluate($resolveEvidence);
                abort_unless($evidence instanceof DocumentEvidence && $evidence->exists && $evidence->getKey() !== null, 404);

                return new HtmlString(Blade::render(
                    '<x-document-viewer :id="$id" :view-url="$viewUrl" :download-url="$downloadUrl" :title="$title" :download-label="$downloadLabel" :loading-message="$loadingMessage" :privacy-note="$privacyNote" :inline="true" :show-inline-download="false" />',
                    [
                        'id' => 'admission-evidence-viewer-'.$evidence->id,
                        'viewUrl' => route('admissions.evidence.view', ['evidence' => $evidence]),
                        'downloadUrl' => route('admissions.evidence.download', ['evidence' => $evidence]),
                        'title' => self::title($evidence),
                        'downloadLabel' => 'Download copy',
                        'loadingMessage' => 'Loading document…',
                        'privacyNote' => $privacyNote,
                    ],
                ));
            });
    }

    /** Names an Applicant's View button after its own copy for screen readers ("View Birth certificate private copy"). */
    public static function privateCopyName(Action $action, Closure $resolveEvidence): Action
    {
        return $action->extraAttributes(fn (Action $action): array => [
            'aria-label' => e('View '.self::title($action->evaluate($resolveEvidence)).' private copy'),
        ]);
    }

    public static function canView(?DocumentEvidence $evidence): bool
    {
        return $evidence instanceof DocumentEvidence
            && $evidence->exists
            && in_array($evidence->mime_type, self::ViewableMimeTypes, true);
    }

    private static function title(?DocumentEvidence $evidence): string
    {
        return $evidence?->admissionRequirement?->label ?? 'Document copy';
    }
}
