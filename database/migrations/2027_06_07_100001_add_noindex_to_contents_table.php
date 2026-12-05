<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Per-post "hide from search engines" flag. The post stays live and reachable; the companion plugin emits
 * `noindex, follow` and drops it from the sitemap. Columns (not meta) so a regenerate / repush can't lose it.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('contents', function (Blueprint $table) {
            $table->boolean('noindex')->default(false)->after('locally_edited');
            $table->timestamp('noindexed_at')->nullable()->after('noindex');
            $table->string('noindex_reason')->nullable()->after('noindexed_at');
            $table->index(['site_id', 'noindex']);
        });
    }

    public function down(): void
    {
        Schema::table('contents', function (Blueprint $table) {
            $table->dropIndex(['site_id', 'noindex']);
            $table->dropColumn(['noindex', 'noindexed_at', 'noindex_reason']);
        });
    }
};
