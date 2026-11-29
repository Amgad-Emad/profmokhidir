<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * How visitors get the publication's file: read on this site only, or downloaded
 * (App\Constants\DocumentDelivery). Existing records keep downloading until
 * documents:reconcile-disks --make-pdfs-view-only switches their PDFs.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('publications', function (Blueprint $table) {
            $table->string('delivery', 20)->default('download')->index()->after('url');
        });
    }

    public function down(): void
    {
        Schema::table('publications', function (Blueprint $table) {
            $table->dropIndex(['delivery']);
            $table->dropColumn('delivery');
        });
    }
};
