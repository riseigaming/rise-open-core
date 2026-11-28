<?php

namespace Database\Seeders;

use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;

final class InternalGamesCatalogSeeder extends Seeder
{
    public function run(): void
    {
        DB::transaction(function () {
            $this->callSilent([
                InternalDiceDemoSeeder::class,
                InternalRouletteSeeder::class,
                InternalBlackjackSeeder::class,
                InternalCrashFamilySeeder::class,
                InternalSlotFamilySeeder::class,
            ]);
        });
    }
}
