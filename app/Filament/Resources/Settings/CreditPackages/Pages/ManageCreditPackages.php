<?php

namespace App\Filament\Resources\Settings\CreditPackages\Pages;

use App\Filament\Resources\Settings\CreditPackages\CreditPackageResource;
use Filament\Actions\CreateAction;
use Filament\Resources\Pages\ManageRecords;

class ManageCreditPackages extends ManageRecords
{
    protected static string $resource = CreditPackageResource::class;

    protected function getHeaderActions(): array
    {
        return [
            CreateAction::make(),
        ];
    }
}
