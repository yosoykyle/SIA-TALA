<?php

namespace App\Filament\Navigation;

use App\Actions\Authentication\WorkspaceContextResolver;
use App\Models\User;
use App\Support\NavigationBadgeCounts;
use Filament\Navigation\NavigationBuilder;

class AdminStaffNavigationBuilder
{
    public function __construct(
        private readonly WorkspaceContextResolver $contextResolver,
        private readonly AdminNavigationHelpers $helpers,
        private readonly RegistrarNavigationBuilder $registrar,
        private readonly AccountingNavigationBuilder $accounting,
        private readonly FacultyNavigationBuilder $faculty,
        private readonly AcademicHeadNavigationBuilder $academicHead,
        private readonly SystemAdminNavigationBuilder $systemAdmin,
    ) {}

    public function resolveActiveStaffRole(): ?string
    {
        $user = auth()->user();

        if (! $user instanceof User) {
            return null;
        }

        $selectedContext = $this->selectedContext($user);

        if (! is_string($selectedContext) || ! array_key_exists($selectedContext, User::staffRoleOptions())) {
            return null;
        }

        return $selectedContext;
    }

    public function build(NavigationBuilder $builder): NavigationBuilder
    {
        $user = auth()->user();

        if (! $user instanceof User) {
            return $builder;
        }

        $selectedContext = $this->selectedContext($user);
        $badgeCounts = app(NavigationBadgeCounts::class);

        return match ($selectedContext) {
            User::StaffRoleRegistrar => $this->registrar->build($builder, $badgeCounts, $this->helpers->focusedTermPlanningContext()),
            User::StaffRoleAccounting => $builder->items($this->accounting->build($badgeCounts)),
            User::StaffRoleFaculty => $builder->items($this->faculty->build($user, $badgeCounts)),
            User::StaffRoleAcademicHead => $builder->items($this->academicHead->build($this->helpers->focusedTermPlanningContext())),
            User::StaffRoleSystemSuperAdmin => $builder->items($this->systemAdmin->build($badgeCounts)),
            default => $builder->items([]),
        };
    }

    private function selectedContext(User $user): ?string
    {
        $selectedContext = $this->contextResolver->selected($user);

        if ($selectedContext === null) {
            $available = $this->contextResolver->availableContexts($user);
            $selectedContext = count($available) === 1 ? array_key_first($available) : null;
        }

        return $selectedContext;
    }
}
