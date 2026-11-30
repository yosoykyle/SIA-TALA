<?php

namespace App\Filament\Pages\Auth;

use Caresome\FilamentAuthDesigner\Concerns\HasAuthDesignerLayout;
use Filament\Auth\MultiFactor\Pages\SetUpRequiredMultiFactorAuthentication;

class RequiredMultiFactorSetup extends SetUpRequiredMultiFactorAuthentication
{
    use HasAuthDesignerLayout;

    protected static string $layout = 'filament-auth-designer::components.layouts.auth';

    public function hasLogo(): bool
    {
        return false;
    }

    protected function getAuthDesignerPageKey(): string
    {
        return 'required-multi-factor-setup';
    }
}
