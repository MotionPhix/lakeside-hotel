<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * The hero's first button said "Book Your Stay" while the header beside it said
 * "Book now" - two names for the same action, on the same screen.
 *
 * The seeder only writes this on an empty database, so a site that is already
 * running keeps the old label until this moves it. Only the exact string the
 * seeder wrote is changed; a slide the hotel has deliberately relabelled stays
 * as it is.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::table('hero_slides')
            ->where('cta_label', 'Book Your Stay')
            ->update(['cta_label' => 'Book now', 'updated_at' => now()]);
    }

    public function down(): void
    {
        DB::table('hero_slides')
            ->where('cta_label', 'Book now')
            ->update(['cta_label' => 'Book Your Stay', 'updated_at' => now()]);
    }
};
