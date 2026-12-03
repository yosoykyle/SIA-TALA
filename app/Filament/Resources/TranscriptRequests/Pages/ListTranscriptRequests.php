<?php

namespace App\Filament\Resources\TranscriptRequests\Pages;

use App\Filament\Pages\CompletionAndTor;
use App\Filament\Resources\Enrollments\EnrollmentResource;
use App\Filament\Resources\TranscriptRequests\TranscriptRequestResource;
use App\Models\User;
use Filament\Resources\Pages\ListRecords;
use Filament\Support\Facades\FilamentView;

class ListTranscriptRequests extends ListRecords
{
    protected static string $resource = TranscriptRequestResource::class;

    public function mount(): void
    {
        parent::mount();
        if (auth()->user()?->hasRole(User::StaffRoleRegistrar)) {
            $url = CompletionAndTor::getUrl();
            $this->redirect($url, navigate: FilamentView::hasSpaMode($url));
        }
    }

    public function getTitle(): string
    {
        return auth()->user()?->hasRole(User::StaffRoleAccounting)
            ? 'TOR restrictions'
            : 'TOR requests';
    }

    public function getSubheading(): ?string
    {
        return auth()->user()?->hasRole(User::StaffRoleAccounting)
            ? 'Open a request to place or lift a payment hold. Requests without a hold need no action.'
            : 'Prepare and issue requested transcripts. Each request keeps its original date and 30-day due date while blockers are resolved.';
    }

    public function getBreadcrumbs(): array
    {
        if (auth()->user()?->hasRole(User::StaffRoleRegistrar)) {
            return [
                CompletionAndTor::getUrl() => 'Completion & TOR',
                'TOR requests',
            ];
        }

        if (auth()->user()?->hasRole(User::StaffRoleAccounting)) {
            return [
                EnrollmentResource::getUrl('index') => 'Overview',
                EnrollmentResource::getUrl('index', ['tab' => 'accounts']) => 'Student accounts',
                'TOR restrictions',
            ];
        }

        return parent::getBreadcrumbs();
    }
}
