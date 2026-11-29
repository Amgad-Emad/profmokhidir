<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Edits made to a published profile in Admin › Pages › About are kept here as a
 * draft (the profile's columns as they would be saved) until the page is
 * published, the same way a page block keeps its draft_value: visitors keep
 * the published profile meanwhile.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('profiles', function (Blueprint $table) {
            $table->json('draft')->nullable()->after('contact_note');
        });
    }

    public function down(): void
    {
        Schema::table('profiles', function (Blueprint $table) {
            $table->dropColumn('draft');
        });
    }
};
