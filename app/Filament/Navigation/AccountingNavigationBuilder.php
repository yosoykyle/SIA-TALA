<?php

namespace App\Filament\Navigation;

use App\Filament\Pages\PaymentChannels;
use App\Filament\Resources\Enrollments\EnrollmentResource;
use App\Filament\Resources\Enrollments\Pages\ListEnrollments;
use App\Filament\Resources\FeePlans\FeePlanResource;
use App\Filament\Resources\TranscriptRequests\TranscriptRequestResource;
use App\Support\NavigationBadgeCounts;
use Filament\Navigation\NavigationItem;
use Filament\Support\Icons\Heroicon;

class AccountingNavigationBuilder
{
    public function __construct(private readonly AdminNavigationHelpers $helpers) {}

    /** @return list<NavigationItem> */
    public function build(NavigationBadgeCounts $badgeCounts): array
    {
        $items = [];

        if (EnrollmentResource::canAccess()) {
            $request = \Filament\Support\original_request();
            $inside = $request->routeIs('filament.admin.resources.enrollments.*', 'filament.admin.resources.student-lifecycle-changes.*', 'filament.admin.resources.transcript-requests.*');
            $rawTab = $request->routeIs('filament.admin.resources.enrollments.index')
                ? (string) $request->query('tab', 'overview')
                : null;
            $normalizedTab = $rawTab === 'assessment_reviews' ? 'assessment_required' : $rawTab;
            if ($normalizedTab !== null && ! in_array($normalizedTab, ListEnrollments::ACCOUNTING_TAB_KEYS, true)) {
                $normalizedTab = 'overview';
            }
            $overview = $request->routeIs('filament.admin.resources.enrollments.index') && $normalizedTab === 'overview';
            $selected = match (true) {
                $request->routeIs('filament.admin.resources.enrollments.index') => $normalizedTab,
                $request->routeIs('filament.admin.resources.transcript-requests.*') => 'tor_restrictions',
                $request->routeIs('filament.admin.resources.student-lifecycle-changes.*') => (string) ($request->query('from_tab') ?: $request->query('queue', 'student_changes')),
                default => (string) ($request->query('from_tab') ?: $request->query('queue', 'accounts')),
            };
            if ($selected === 'assessment_reviews') {
                $selected = 'assessment_required';
            }
            $badgeKey = [
                'assessment_required' => 'assessment',
                'payment_proof' => 'proof',
                'awaiting_payment' => 'payment',
                'student_changes' => 'student_changes',
            ];
            $children = collect([
                'assessment_required' => ['Assessment reviews', Heroicon::OutlinedDocumentCurrencyDollar],
                'payment_proof' => ['Review receipts', Heroicon::OutlinedDocumentMagnifyingGlass],
                'awaiting_payment' => ['Waiting for payment', Heroicon::OutlinedBanknotes],
                'student_changes' => ['Student status changes', Heroicon::OutlinedClipboardDocumentCheck],
                'accounts' => ['All student accounts', Heroicon::OutlinedFolderOpen],
            ])->map(function (array $area, string $key) use ($inside, $selected, $badgeCounts, $badgeKey): NavigationItem {
                $child = NavigationItem::make($area[0])
                    ->icon($area[1])
                    ->url(EnrollmentResource::getUrl('index', ['tab' => $key]))
                    ->isActiveWhen(fn (): bool => $inside && $selected === $key);

                if (isset($badgeKey[$key])) {
                    $metric = $badgeKey[$key];
                    $child->badge(
                        fn (): ?string => ($count = $badgeCounts->accounting()[$metric]) > 0 ? (string) $count : null,
                        'warning',
                    );
                }

                return $child;
            })->values()->all();

            if (TranscriptRequestResource::canAccess()) {
                $children[] = NavigationItem::make('TOR restrictions')
                    ->icon(Heroicon::OutlinedShieldExclamation)
                    ->url(TranscriptRequestResource::getUrl('index'))
                    ->isActiveWhen(fn (): bool => $inside && $selected === 'tor_restrictions');
            }

            $items[] = NavigationItem::make('Overview')->icon(Heroicon::OutlinedHome)
                ->url(EnrollmentResource::getUrl('index'))
                ->isActiveWhen(fn (): bool => $overview);
            $items = [
                ...$items,
                ...$this->helpers->labeledItems([
                    'Fee plans' => FeePlanResource::class,
                ]),
            ];
            $items[] = $this->helpers->expandableItem(
                NavigationItem::make('Student accounts')->icon(Heroicon::OutlinedBanknotes)
                    ->url(EnrollmentResource::getUrl('index', ['tab' => 'accounts']))
                    ->badge(
                        fn (): ?string => ($count = $badgeCounts->accounting()['unique_total']) > 0 ? (string) $count : null,
                        'warning',
                    )
                    ->badgeTooltip(fn (): ?string => $badgeCounts->accountingTooltip()),
                $children,
                fn (): bool => $inside && ! $overview,
            );

            return [
                ...$items,
                ...$this->helpers->labeledItems([
                    'Payment channels' => PaymentChannels::class,
                ]),
            ];
        }

        return [
            ...$items,
            ...$this->helpers->labeledItems([
                'Fee plans' => FeePlanResource::class,
                'Payment channels' => PaymentChannels::class,
            ]),
        ];
    }
}
