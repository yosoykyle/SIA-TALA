<?php

namespace App\Filament\Pages\Auth;

use App\Actions\Authentication\WorkspaceContextResolver;
use App\Models\User;
use Caresome\FilamentAuthDesigner\Concerns\HasAuthDesignerLayout;
use Filament\Pages\SimplePage;
use Filament\Schemas\Components\View;
use Filament\Schemas\Schema;

class WorkspaceChooser extends SimplePage
{
    use HasAuthDesignerLayout;

    protected static string $layout = 'filament-auth-designer::components.layouts.auth';

    public function mount(WorkspaceContextResolver $resolver): void
    {
        $user = auth()->user();
        abort_unless($user instanceof User, 403);

        $contexts = $resolver->availableContexts($user);
        if (count($contexts) === 1) {
            $this->redirect($resolver->select($user, array_key_first($contexts)));
        }
    }

    public function getHeading(): string
    {
        return 'Choose a workspace';
    }

    public function getTitle(): string
    {
        return $this->getHeading();
    }

    public function hasLogo(): bool
    {
        return false;
    }

    public function content(Schema $schema): Schema
    {
        return $schema->components([
            View::make('auth.workspace-chooser')->viewData(function (): array {
                $user = auth()->user();
                abort_unless($user instanceof User, 403);

                return ['contexts' => app(WorkspaceContextResolver::class)->availableContexts($user)];
            }),
        ]);
    }

    protected function getAuthDesignerPageKey(): string
    {
        return 'workspace-chooser';
    }
}
