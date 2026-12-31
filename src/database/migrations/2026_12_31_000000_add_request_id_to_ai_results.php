<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('user_answers', function (Blueprint $table) {
            // 同じ答案に含まれる全設問で一つの送信IDを共有する。
            $table->uuid('request_id')->nullable();
        });
        Schema::table('user_ai_dialogues', function (Blueprint $table) {
            $table->uuid('request_id')->nullable();
            $table->unique(['user_id', 'exam_code', 'question_code', 'request_id'], 'dialogue_request_unique');
        });
    }

    public function down(): void
    {
        Schema::table('user_ai_dialogues', function (Blueprint $table) {
            $table->dropUnique('dialogue_request_unique');
            $table->dropColumn('request_id');
        });
        Schema::table('user_answers', function (Blueprint $table) {
            $table->dropColumn('request_id');
        });
    }
};
