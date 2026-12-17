<?php

namespace App\Http\Controllers;

use App\Actions\Finance\CreateContextualFinanceExport;
use App\Models\FinanceExport;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\HttpFoundation\StreamedResponse;

class FinanceExportDownloadController extends Controller
{
    public function __invoke(Request $request, FinanceExport $export, CreateContextualFinanceExport $exports): StreamedResponse
    {
        $actor = $request->user();
        $requestContext = ['route' => $request->route()?->getName()];

        if (! $actor instanceof User
            || ! $actor->hasRole(User::StaffRoleAccounting)
            || (int) $export->initiated_by !== (int) $actor->id
            || $export->outcome !== FinanceExport::OutcomeGenerated) {
            $exports->logOutputAccess($export, $actor instanceof User ? $actor : null, 'download', 'denied', $requestContext);
            abort(403);
        }

        if (blank($export->disk) || blank($export->path) || ! Storage::disk($export->disk)->exists($export->path)) {
            $exports->logOutputAccess($export, $actor, 'download', 'failed', $requestContext);
            abort(404);
        }

        $exports->logOutputAccess($export, $actor, 'download', 'generated', $requestContext);

        $contentType = $export->isXlsx()
            ? 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet'
            : 'text/csv; charset=UTF-8';

        return Storage::disk($export->disk)->download($export->path, $export->downloadFilename(), ['Content-Type' => $contentType]);
    }
}
