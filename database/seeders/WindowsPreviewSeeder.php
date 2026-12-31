<?php

namespace Database\Seeders;

use App\Models\User;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\Hash;

class WindowsPreviewSeeder extends Seeder
{
    public function run(): void
    {
        $this->call(InstitutionSeeder::class);

        $admin = User::query()->firstOrCreate(
            ['email' => 'admin@academico.test'],
            [
                'firstname' => 'EduDesk',
                'lastname' => 'Administrator',
                'password' => Hash::make('secret'),
                'locale' => 'en',
            ],
        );

        if (! $admin->hasRole('admin')) {
            $admin->assignRole('admin');
        }
    }
}
