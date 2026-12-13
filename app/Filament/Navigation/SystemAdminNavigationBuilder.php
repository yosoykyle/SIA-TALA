<?php

namespace App\Filament\Navigation;

use App\Filament\Clusters\PublicContent;
use App\Filament\Pages\GovernanceAudit;
use App\Filament\Pages\SystemHealth;
use App\Filament\Resources\CampusPhotos\CampusPhotoResource;
use App\Filament\Resources\FaqEntries\FaqEntryResource;
use App\Filament\Resources\PublicNotices\PublicNoticeResource;
use App\Filament\Resources\Users\UserResource;
use App\Support\NavigationBadgeCounts;
use Filament\Navigation\NavigationItem;
use Filament\Support\Icons\Heroicon;

class SystemAdminNavigationBuilder
{
    public function __construct(private readonly AdminNavigationHelpers $helpers) {}

    /** @return list<NavigationItem> */
    public function build(NavigationBadgeCounts $badgeCounts): array
    {
        $items = $this->helpers->labeledItems([
            'Users & Access' => UserResource::class,
            'Public Content' => PublicContent::class,
            'System Health' => SystemHealth::class,
            'Governance & Audit' => GovernanceAudit::class,
        ]);

        $items = $this->usersAndAccessWithChildren($items, $badgeCounts);
        $items = $this->publicContentWithChildren($items, $badgeCounts);
        $items = $this->systemHealthWithBadge($items, $badgeCounts);

        return $this->governanceAuditItem($items);
    }

    /**
     * Attach Users & Access queue sub-options and attention badge for System Administrator.
     *
     * @param  list<NavigationItem>  $items
     * @return list<NavigationItem>
     */
    private function usersAndAccessWithChildren(array $items, NavigationBadgeCounts $badgeCounts): array
    {
        if (! UserResource::canAccess()) {
            return $items;
        }

        $onUsers = fn (): bool => \Filament\Support\original_request()->routeIs('filament.admin.resources.users.*');
        $onUsersList = fn (): bool => \Filament\Support\original_request()->routeIs('filament.admin.resources.users.index');
        $activeQueue = fn (): string => match ((string) \Filament\Support\original_request()->query('queue', 'all')) {
            'attention' => 'attention',
            'staff' => 'staff',
            'multi-role' => 'multi-role',
            'learners' => 'learners',
            default => 'all',
        };

        $children = [
            NavigationItem::make('All accounts')
                ->icon(Heroicon::OutlinedUsers)
                ->url(UserResource::getUrl('index'))
                ->isActiveWhen(fn (): bool => $onUsersList() && $activeQueue() === 'all'),
            NavigationItem::make('Needs attention')
                ->icon(Heroicon::OutlinedExclamationCircle)
                ->url(UserResource::getUrl('index', ['queue' => 'attention']))
                ->isActiveWhen(fn (): bool => $onUsersList() && $activeQueue() === 'attention')
                ->badge(
                    fn (): ?string => ($count = $badgeCounts->systemAdminUsers()['attention']) > 0 ? (string) $count : null,
                    'warning',
                ),
            NavigationItem::make('Staff accounts')
                ->icon(Heroicon::OutlinedShieldCheck)
                ->url(UserResource::getUrl('index', ['queue' => 'staff']))
                ->isActiveWhen(fn (): bool => $onUsersList() && $activeQueue() === 'staff'),
            NavigationItem::make('Multi-role')
                ->icon(Heroicon::OutlinedArrowsRightLeft)
                ->url(UserResource::getUrl('index', ['queue' => 'multi-role']))
                ->isActiveWhen(fn (): bool => $onUsersList() && $activeQueue() === 'multi-role')
                ->badge(
                    fn (): ?string => ($count = $badgeCounts->systemAdminUsers()['multi_role']) > 0 ? (string) $count : null,
                    'gray',
                ),
            NavigationItem::make('Learners')
                ->icon(Heroicon::OutlinedAcademicCap)
                ->url(UserResource::getUrl('index', ['queue' => 'learners']))
                ->isActiveWhen(fn (): bool => $onUsersList() && $activeQueue() === 'learners'),
        ];

        return array_map(
            fn (NavigationItem $item): NavigationItem => $item->getLabel() === 'Users & Access'
                ? $this->helpers->expandableItem(
                    $item
                        ->icon(Heroicon::OutlinedUsers)
                        ->badge(
                            fn (): ?string => ($count = $badgeCounts->systemAdminUsers()['attention']) > 0 ? (string) $count : null,
                            'warning',
                        ),
                    $children,
                    $onUsers,
                )
                : $item,
            $items,
        );
    }

    /**
     * Attach Public Content child destinations (Announcements, FAQs, Campus photos) for System Administrator
     * using the shared expand-on-active sidebar pattern.
     *
     * @param  list<NavigationItem>  $items
     * @return list<NavigationItem>
     */
    private function publicContentWithChildren(array $items, NavigationBadgeCounts $badgeCounts): array
    {
        $request = \Filament\Support\original_request();
        $children = [];

        if (PublicNoticeResource::canAccess()) {
            $children[] = NavigationItem::make('Announcements')
                ->icon(Heroicon::OutlinedMegaphone)
                ->url(PublicNoticeResource::getUrl('index'))
                ->isActiveWhen(fn (): bool => $request->routeIs('filament.admin.public-content.resources.public-notices.*'))
                ->badge(
                    fn (): ?string => ($count = $badgeCounts->systemAdminPublicContent()['notices_draft']) > 0 ? (string) $count : null,
                    'info',
                )
                ->badgeTooltip('Draft announcements');
        }

        if (FaqEntryResource::canAccess()) {
            $children[] = NavigationItem::make('FAQs')
                ->icon(Heroicon::OutlinedQuestionMarkCircle)
                ->url(FaqEntryResource::getUrl('index'))
                ->isActiveWhen(fn (): bool => $request->routeIs('filament.admin.public-content.resources.faq-entries.*'))
                ->badge(
                    fn (): ?string => ($count = $badgeCounts->systemAdminPublicContent()['faqs_draft']) > 0 ? (string) $count : null,
                    'info',
                )
                ->badgeTooltip('Draft FAQs');
        }

        if (CampusPhotoResource::canAccess()) {
            $children[] = NavigationItem::make('Campus photos')
                ->icon(Heroicon::OutlinedPhoto)
                ->url(CampusPhotoResource::getUrl('index'))
                ->isActiveWhen(fn (): bool => $request->routeIs('filament.admin.public-content.resources.campus-photos.*'));
        }

        return array_map(
            fn (NavigationItem $item): NavigationItem => $item->getLabel() === 'Public Content'
                ? $this->helpers->expandableItem(
                    $item->icon(Heroicon::OutlinedMegaphone),
                    $children,
                    fn (): bool => $request->routeIs(
                        'filament.admin.public-content',
                        'filament.admin.public-content.resources.public-notices.*',
                        'filament.admin.public-content.resources.faq-entries.*',
                        'filament.admin.public-content.resources.campus-photos.*',
                    ),
                )
                : $item,
            $items,
        );
    }

    /**
     * Attach the live local-check attention badge to System Health.
     *
     * @param  list<NavigationItem>  $items
     * @return list<NavigationItem>
     */
    private function systemHealthWithBadge(array $items, NavigationBadgeCounts $badgeCounts): array
    {
        return array_map(
            fn (NavigationItem $item): NavigationItem => $item->getLabel() === 'System Health'
                ? $item
                    ->icon(Heroicon::OutlinedSignal)
                    ->badge(
                        fn (): ?string => ($count = $badgeCounts->systemAdminHealth()['attention']) > 0 ? (string) $count : null,
                        'warning',
                    )
                : $item,
            $items,
        );
    }

    /**
     * Keep Governance & Audit as a single focused sidebar item; its 4 in-page tabs own sub-navigation.
     *
     * @param  list<NavigationItem>  $items
     * @return list<NavigationItem>
     */
    private function governanceAuditItem(array $items): array
    {
        if (! GovernanceAudit::canAccess()) {
            return $items;
        }

        return array_map(
            fn (NavigationItem $item): NavigationItem => $item->getLabel() === 'Governance & Audit'
                ? $item
                    ->icon(Heroicon::OutlinedShieldCheck)
                    ->url(GovernanceAudit::getUrl())
                    ->isActiveWhen(fn (): bool => \Filament\Support\original_request()->routeIs(GovernanceAudit::getRouteName()))
                : $item,
            $items,
        );
    }
}
