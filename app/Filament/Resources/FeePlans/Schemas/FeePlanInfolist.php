<?php

namespace App\Filament\Resources\FeePlans\Schemas;

use App\Actions\Finance\FeePlanCalculator;
use App\Actions\Finance\PublishFeePlan;
use App\Models\FeePlan;
use Filament\Schemas\Components\View;
use Filament\Schemas\Schema;

class FeePlanInfolist
{
    public static function configure(Schema $schema): Schema
    {
        return $schema->components([
            View::make('filament.admin.fee-plans.detail')->viewData(function (FeePlan $record, $livewire): array {
                $plan = $record->loadMissing(['program', 'term.academicYear', 'charges', 'obligations', 'supersedes']);

                return [
                    'plan' => $plan,
                    'readiness' => $plan->state === FeePlan::StateDraft
                        ? (method_exists($livewire, 'draftReadiness') ? $livewire->draftReadiness() : app(PublishFeePlan::class)->readiness($plan))
                        : null,
                    'breakdowns' => app(FeePlanCalculator::class)->yearLevelBreakdowns(
                        $plan->program_id,
                        $plan->term_id,
                        $plan->charges,
                        $plan->obligations,
                    ),
                    'versions' => FeePlan::query()
                        ->where('program_id', $plan->program_id)
                        ->where('term_id', $plan->term_id)
                        ->with(['charges'])
                        ->withSum('charges', 'amount')
                        ->orderByDesc('version')
                        ->get(),
                ];
            })->columnSpanFull(),
        ]);
    }
}
