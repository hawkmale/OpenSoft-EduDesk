<?php

namespace App\Filament\Resources\Settings\CreditPackages;

use App\Filament\Clusters\Settings\SettingsCluster;
use App\Filament\Concerns\RequiresClusterAccess;
use App\Filament\Resources\Settings\CreditPackages\Pages\ManageCreditPackages;
use App\Models\CreditPackage;
use BackedEnum;
use Filament\Actions\EditAction;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Resources\Resource;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\IconColumn;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;

class CreditPackageResource extends Resource
{
    use RequiresClusterAccess;

    protected static ?string $model = CreditPackage::class;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedBanknotes;

    protected static ?string $cluster = SettingsCluster::class;

    public static function getNavigationGroup(): ?string
    {
        return __('Finance');
    }

    public static function getModelLabel(): string
    {
        return __('Credit Package');
    }

    public static function getPluralModelLabel(): string
    {
        return __('Credit Packages');
    }

    public static function form(Schema $schema): Schema
    {
        return $schema->components([
            TextInput::make('name')
                ->label(__('Package name'))
                ->required()
                ->minLength(1)
                ->maxLength(255),
            TextInput::make('credits')
                ->label(__('Credits included'))
                ->required()
                ->numeric()
                ->minValue(0.01)
                ->maxValue(99999999.99)
                ->step(0.01),
            TextInput::make('price_minor')
                ->label(__('List price'))
                ->helperText(__('Enter the price in the configured currency. Historical purchases keep a price snapshot.'))
                ->required()
                ->numeric()
                ->minValue(0.01)
                ->maxValue(999999999999)
                ->step(0.01)
                ->formatStateUsing(fn ($state): string => number_format(((int) $state) / 100, 2, '.', ''))
                ->dehydrateStateUsing(fn ($state): int => (int) round(((float) $state) * 100))
                ->prefix(config('academico.currency_position') === 'before' ? config('academico.currency_symbol') : null)
                ->suffix(config('academico.currency_position') === 'after' ? config('academico.currency_symbol') : null),
            TextInput::make('validity_days')
                ->label(__('Validity (days)'))
                ->helperText(__('Leave empty for no expiry. Expiry enforcement is not yet implemented.'))
                ->numeric()
                ->integer()
                ->minValue(1)
                ->maxValue(36500)
                ->nullable(),
            Toggle::make('is_active')
                ->label(__('Available for new purchases'))
                ->default(true),
        ]);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->defaultSort('id', 'desc')
            ->columns([
                TextColumn::make('name')->label(__('Package'))->searchable()->sortable(),
                TextColumn::make('credits')->label(__('Credits'))->numeric(decimalPlaces: 2)->sortable(),
                TextColumn::make('price_minor')
                    ->label(__('List price'))
                    ->state(fn (CreditPackage $record): string => number_format($record->price_minor / 100, 2))
                    ->suffix(' '.config('academico.currency_code', 'USD'))
                    ->sortable(),
                TextColumn::make('validity_days')
                    ->label(__('Validity'))
                    ->formatStateUsing(fn ($state): string => $state ? $state.' '.__('days') : __('No expiry')),
                IconColumn::make('is_active')->label(__('Active'))->boolean(),
            ])
            ->recordActions([
                EditAction::make(),
            ]);
    }

    public static function getPages(): array
    {
        return [
            'index' => ManageCreditPackages::route('/'),
        ];
    }
}
