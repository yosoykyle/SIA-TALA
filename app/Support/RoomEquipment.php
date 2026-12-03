<?php

namespace App\Support;

use App\Models\CourseComponent;
use App\Models\Room;
use App\Models\RoomFeature;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Schemas\Schema;

class RoomEquipment
{
    /** @var array<string, string> */
    public const StandardKeys = [
        'PROJECTOR' => 'Projector',
        'COMPUTER_UNITS' => 'Computers',
        'LAB_SINK' => 'Laboratory sink',
        'AIR_CONDITIONED' => 'Air conditioning',
    ];

    public static function normalizeKey(?string $key): ?string
    {
        $trimmed = trim((string) $key);
        if ($trimmed === '') {
            return null;
        }

        $upper = mb_strtoupper($trimmed, 'UTF-8');

        foreach (self::StandardKeys as $canonicalKey => $label) {
            if ($upper === $canonicalKey || $upper === mb_strtoupper($label, 'UTF-8')) {
                return $canonicalKey;
            }
        }

        return $upper;
    }

    public static function label(?string $key): string
    {
        $normalized = self::normalizeKey($key);
        if ($normalized === null) {
            return '';
        }

        return self::StandardKeys[$normalized]
            ?? str(mb_strtolower($normalized, 'UTF-8'))->headline()->toString();
    }

    /** @return array<string, string> */
    public static function options(): array
    {
        return self::optionsFor();
    }

    /** @return array<string, string> */
    public static function optionsFor(?Room $record = null): array
    {
        $recordKeys = $record instanceof Room && $record->exists
            ? $record->features()->pluck('feature_key')
            : collect();

        return collect(array_keys(self::StandardKeys))
            ->merge(RoomFeature::query()->distinct()->pluck('feature_key'))
            ->merge(CourseComponent::query()->whereNotNull('required_room_feature_keys')->pluck('required_room_feature_keys')->flatten())
            ->merge($recordKeys)
            ->map(fn (mixed $key): ?string => self::normalizeKey(is_string($key) ? $key : (string) $key))
            ->filter()
            ->unique()
            ->mapWithKeys(fn (string $key): array => [$key => self::label($key)])
            ->sort()
            ->all();
    }

    /** @return list<string> */
    public static function parseCustomEquipment(?string $raw): array
    {
        if (blank($raw)) {
            return [];
        }

        return collect(preg_split('/[,\r\n]+/', (string) $raw) ?: [])
            ->map(fn (string $item): ?string => self::normalizeKey($item))
            ->filter()
            ->unique()
            ->values()
            ->all();
    }

    /** @return list<string> */
    public static function mergeFeatureKeys(mixed $selected, mixed $custom = null): array
    {
        $selectedKeys = collect(is_array($selected) ? $selected : [])
            ->map(function (mixed $item): ?string {
                if (is_array($item)) {
                    return self::normalizeKey(isset($item['feature_key']) ? (string) $item['feature_key'] : null);
                }

                return self::normalizeKey(is_string($item) || is_numeric($item) ? (string) $item : null);
            })
            ->filter();

        $customKeys = is_string($custom) ? self::parseCustomEquipment($custom) : [];

        return $selectedKeys
            ->merge($customKeys)
            ->unique()
            ->sort()
            ->values()
            ->all();
    }

    /**
     * @param  array<string, mixed>  $data
     * @return list<string>|null
     */
    public static function extractSubmittedKeys(array $data, ?Schema $schema = null): ?array
    {
        $rawState = $schema?->getRawState() ?? [];
        $hasFeatures = array_key_exists('features', $data) || array_key_exists('features', $rawState);
        $hasCustom = array_key_exists('custom_equipment', $data) || array_key_exists('custom_equipment', $rawState);

        if (! $hasFeatures && ! $hasCustom) {
            return null;
        }

        $rawFeatures = array_key_exists('features', $data) ? $data['features'] : ($rawState['features'] ?? []);
        $rawCustom = array_key_exists('custom_equipment', $data) ? $data['custom_equipment'] : ($rawState['custom_equipment'] ?? null);

        return self::mergeFeatureKeys($rawFeatures, $rawCustom);
    }

    /**
     * @param  list<string>  $featureKeys
     */
    public static function syncRoomFeatures(Room $room, array $featureKeys): void
    {
        $targetKeys = self::mergeFeatureKeys($featureKeys);
        $targetLookup = array_flip($targetKeys);

        $existingRows = $room->features()->get(['id', 'feature_key']);
        $keptKeys = [];

        foreach ($existingRows as $row) {
            $normalized = self::normalizeKey((string) $row->feature_key);
            if ($normalized === null || ! isset($targetLookup[$normalized]) || isset($keptKeys[$normalized])) {
                $row->delete();

                continue;
            }

            $keptKeys[$normalized] = true;

            if ($row->feature_key !== $normalized) {
                $row->update(['feature_key' => $normalized]);
            }
        }

        foreach ($targetKeys as $key) {
            if (isset($keptKeys[$key])) {
                continue;
            }

            $room->features()->create(['feature_key' => $key]);
            $keptKeys[$key] = true;
        }
    }

    public static function select(string $name): Select
    {
        return Select::make($name)->options(self::options(...))->searchable()
            ->getOptionLabelUsing(fn (?string $value): ?string => filled($value) ? self::label($value) : null)
            ->getOptionLabelsUsing(fn (array $values): array => collect($values)->mapWithKeys(fn (string $value): array => [$value => self::label($value)])->all())
            ->rules(fn (Select $component): array => $component->isMultiple() ? ['array'] : ['string', 'max:255'])
            ->nestedRecursiveRules(['string', 'max:255'], fn (Select $component): bool => $component->isMultiple())
            ->createOptionForm([TextInput::make('key')->label('Equipment name')->required()->maxLength(255)
                ->helperText('Enter the equipment name, such as Lecture microphone. Use the same name when recording a course requirement.')])
            ->createOptionUsing(fn (array $data): string => self::normalizeKey((string) ($data['key'] ?? '')) ?? '')
            ->createOptionAction(fn ($action) => $action->label('Other equipment')->tooltip('Other equipment')->modalHeading('Other equipment')->modalSubmitActionLabel('Use equipment'));
    }
}
