<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Luật phối theo NHÃN (người dùng chốt 2026-12-11): "<loại giày> + <nhãn dịp / gu> + <món> = hợp / rất hợp / tránh", vd
 * cao gót + đi học: chân váy xếp ly rất hợp, đầm sequin tránh. context = hashtag nhãn (henho, dihoc, tieuthu...); null =
 * luật mọi dịp như trước. context_key = context ?? '' để khoá unique dùng được khi context null.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('styling_rules', function (Blueprint $table) {
            $table->string('context', 40)->nullable()->after('shoe_key');
            $table->string('context_key', 40)->default('')->after('context');
        });
        Schema::table('styling_rules', function (Blueprint $table) {
            $table->dropUnique(['user_id', 'shoe_key', 'dimension', 'value', 'source']);
            $table->unique(['user_id', 'shoe_key', 'context_key', 'dimension', 'value', 'source'], 'styling_rules_unique_ctx');
        });
    }

    public function down(): void
    {
        Schema::table('styling_rules', function (Blueprint $table) {
            $table->dropUnique('styling_rules_unique_ctx');
        });
        \Illuminate\Support\Facades\DB::table('styling_rules')->where('context_key', '!=', '')->delete();
        Schema::table('styling_rules', function (Blueprint $table) {
            $table->unique(['user_id', 'shoe_key', 'dimension', 'value', 'source']);
            $table->dropColumn(['context', 'context_key']);
        });
    }
};
