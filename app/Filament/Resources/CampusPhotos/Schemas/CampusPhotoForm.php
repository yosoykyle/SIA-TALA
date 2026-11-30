<?php

namespace App\Filament\Resources\CampusPhotos\Schemas;

use App\Actions\PublicContent\ManageCampusPhotos;
use App\Models\CampusPhoto;
use Filament\Forms\Components\FileUpload;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Schemas\Schema;

class CampusPhotoForm
{
    public static function configure(Schema $schema): Schema
    {
        return $schema->columns(1)->components([
            FileUpload::make('image')
                ->label(fn (?CampusPhoto $record): string => $record instanceof CampusPhoto ? 'Replace photo (optional)' : 'Photo')
                ->image()
                ->imageEditor()
                ->imageEditorAspectRatioOptions(['3:2', '16:9', null])
                ->automaticallyResizeImagesMode('contain')
                ->automaticallyResizeImagesToWidth('1920')
                ->automaticallyResizeImagesToHeight('1920')
                ->automaticallyUpscaleImagesWhenResizing(false)
                ->storeFiles(false)
                ->acceptedFileTypes(['image/jpeg', 'image/png', 'image/webp'])
                ->maxSize(ManageCampusPhotos::MaximumKilobytes)
                ->required(fn (?CampusPhoto $record): bool => ! $record instanceof CampusPhoto)
                ->helperText('JPG, PNG or WebP, at least 800 × 500 pixels. This photo becomes public: get permission from anyone who can be recognized in it.'),
            TextInput::make('description')
                ->label('Description')
                ->required()
                ->maxLength(160)
                ->helperText('Say what the photo shows, for example “Students in the computer laboratory”. It is the caption and what screen readers announce.'),
            Toggle::make('is_visible')
                ->label('Show on the landing page and sign-in')
                ->default(true),
        ]);
    }
}
