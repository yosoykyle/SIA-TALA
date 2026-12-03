<?php

namespace App\Filament\Resources\TranscriptRequests\Pages;

use App\Filament\Pages\CompletionAndTor;
use App\Filament\Resources\Enrollments\EnrollmentResource;
use App\Filament\Resources\TranscriptRequests\Concerns\InteractsWithTranscriptActions;
use App\Filament\Resources\TranscriptRequests\TranscriptRequestResource;
use App\Models\TranscriptRequest;
use App\Models\User;
use Filament\Resources\Pages\ViewRecord;
use Filament\Support\Facades\FilamentView;

class ViewTranscriptRequest extends ViewRecord
{
    use InteractsWithTranscriptActions;

    protected static string $resource = TranscriptRequestResource::class;

    public function mount(int|string $record): void
    {
        parent::mount($record);
        if (auth()->user()?->hasRole(User::StaffRoleRegistrar)) {
            $url = CompletionAndTor::getUrl(['request' => $this->request()->id, 'find' => $this->request()->external_request_reference]);
            $this->redirect($url, navigate: FilamentView::hasSpaMode($url));
        }
    }

    public function getTitle(): string
    {
        return 'TOR request · '.$this->request()->external_request_reference;
    }

    public function getBreadcrumbs(): array
    {
        if (auth()->user()?->hasRole(User::StaffRoleRegistrar)) {
            return [
                CompletionAndTor::getUrl() => 'Completion & TOR',
                TranscriptRequestResource::getUrl('index') => 'TOR requests',
                'Request details',
            ];
        }

        if (auth()->user()?->hasRole(User::StaffRoleAccounting)) {
            return [
                EnrollmentResource::getUrl('index') => 'Overview',
                EnrollmentResource::getUrl('index', ['tab' => 'accounts']) => 'Student accounts',
                TranscriptRequestResource::getUrl('index') => 'TOR restrictions',
                'Request details',
            ];
        }

        return parent::getBreadcrumbs();
    }

    protected function getHeaderActions(): array
    {
        return $this->transcriptActions();
    }

    private function request(): TranscriptRequest
    {
        $record = $this->getRecord();
        abort_unless($record instanceof TranscriptRequest, 404);

        return $record->loadMissing([
            'studentProfile',
            'clearances',
            'events.recorder',
            'snapshots.events',
            'officialOutputRestrictions.recorder',
            'officialOutputRestrictions.resolver',
        ]);
    }
}
