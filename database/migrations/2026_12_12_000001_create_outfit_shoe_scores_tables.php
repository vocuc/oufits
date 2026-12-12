<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Điểm outfit theo loại giày tính sẵn (a90-fe note/diem-outfit-theo-giay.txt, 2026-12-12). */
return new class extends Migration
{
    public function up(): void
    {
        // Loại giày A51 (GET /shoe-types): tag, nhóm, hashtag cùng nghĩa
        Schema::create('shoe_types', function (Blueprint $table) {
            $table->id();
            $table->string('tag', 60)->unique();
            $table->string('ten')->nullable();
            $table->string('nhom', 60);
            $table->json('cung_nghia')->nullable();
            $table->timestamps();
        });

        // context '' = điểm chung; dòng nhãn chỉ ghi khi khác điểm chung; điểm chung 0 không ghi
        Schema::create('outfit_shoe_scores', function (Blueprint $table) {
            $table->id();
            $table->foreignId('outfit_id')->constrained()->cascadeOnDelete();
            $table->string('shoe_key', 70);
            $table->string('context', 40)->default('');
            $table->integer('score');
            $table->string('hits', 1000)->nullable();
            $table->unique(['shoe_key', 'context', 'outfit_id']);
            $table->index('outfit_id');
        });

        // Điểm của 1 khoá giày (của 1 tài khoản) được tính với bộ luật nào: hash khác luật hiện tại = cũ, tính lại
        Schema::create('outfit_score_versions', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->string('shoe_key', 70);
            $table->string('rules_hash', 64);
            $table->timestamp('built_at')->nullable();
            $table->unique(['user_id', 'shoe_key']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('outfit_score_versions');
        Schema::dropIfExists('outfit_shoe_scores');
        Schema::dropIfExists('shoe_types');
    }
};
