<?php

namespace Tests\Feature\Commands;

use App\Models\User;
use PHPUnit\Framework\Attributes\Test;
use Tests\Feature\Support\FeatureTestCase;

class ResetPublicUserDataTest extends FeatureTestCase
{
    #[Test]
    public function デモユーザーの学習データだけを消去し再実行しても一般ユーザーに影響しない(): void
    {
        $public = User::where('username', 'public_user')->firstOrFail();
        $this->createTestUserAnswers($public);
        $public->userAiDialogues()->create([
            'exam_code' => $this->testExamCode,
            'question_code' => '1_1_0',
            'user_question' => 'デモの質問',
            'ai_answer' => 'デモの回答',
        ]);
        foreach ([$public, $this->normalUser] as $user) {
            $user->submittedExams()->create(['exam_code' => $this->testExamCode]);
        }

        $this->artisan('demo:reset-public-user')->assertSuccessful();
        $this->assertDatabaseHas('users', ['id' => $public->id, 'username' => 'public_user']);
        foreach (['user_answers', 'submitted_exams', 'user_ai_dialogues'] as $table) {
            $this->assertDatabaseMissing($table, ['user_id' => $public->id]);
        }

        $this->artisan('demo:reset-public-user')->assertSuccessful();
        $this->assertSame(3, $this->normalUser->userAnswers()->count());
        $this->assertSame(2, $this->normalUser->userAiDialogues()->count());
        $this->assertSame(1, $this->normalUser->submittedExams()->count());
    }

    #[Test]
    public function デモユーザーがいない場合も他人の答案を消さず正常終了する(): void
    {
        User::where('username', 'public_user')->delete();
        $this->artisan('demo:reset-public-user')->assertSuccessful();
        $this->assertSame(3, $this->normalUser->userAnswers()->count());
    }
}
