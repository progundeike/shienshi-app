<?php

namespace Tests\Feature;

use App\Services\AiClientService;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Tests\Feature\Support\FeatureTestCase;

class ApiAuthorizationTest extends FeatureTestCase
{
    public static function protectedRoutes(): array
    {
        return [
            'ユーザー情報' => ['GET', '/api/user'],
            '退会' => ['DELETE', '/api/user'],
            '提出履歴' => ['GET', '/api/user/submittedExams'],
            '答案提出' => ['POST', '/api/answer'],
            '解き直し' => ['DELETE', '/api/answer/2099-haru-1'],
            '添削結果' => ['GET', '/api/corrections/2099_haru_1'],
            '添削処理状態' => ['GET', '/api/answer-processing-status/2099_haru_1'],
            '質問' => ['POST', '/api/chat'],
            '質問処理状態' => ['GET', '/api/chat-processing-status/2099_haru_1/1_1_0'],
            '対話取得' => ['GET', '/api/dialogues/2099_haru_1/1_1_0'],
            '対話削除' => ['DELETE', '/api/dialogues/2099_haru_1/1_1_0'],
            '出題趣旨と採点講評' => ['GET', '/api/exam/2099_haru_1/review'],
            '管理用の設問取得' => ['GET', '/api/admin/questions/2099_haru_1'],
        ];
    }

    #[Test]
    #[DataProvider('protectedRoutes')]
    public function 未認証のユーザーは保護されたapiを利用できない(string $method, string $url): void
    {
        $this->mock(AiClientService::class)->shouldNotReceive('generateStructuredOutput', 'generateText');

        $this->json($method, $url)->assertUnauthorized()->assertJsonPath('message', 'Unauthenticated');
    }

    #[Test]
    public function 二要素認証が未確認の管理者は管理情報を閲覧できず設問も削除できない(): void
    {
        $this->adminUser->two_factor_confirmed_at = null;
        $this->adminUser->save();
        $this->actingAs($this->adminUser);

        $this->getJson('/api/user')->assertOk()->assertJsonPath('hasTwoFactorEnabled', false);
        $this->getJson("/api/admin/questions/{$this->testExamCode}")
            ->assertForbidden()->assertJsonPath('code', 'ADMIN_TWO_FACTOR_REQUIRED');
        $this->deleteJson("/api/admin/question/{$this->testExamCode}/1_1_0")
            ->assertForbidden()->assertJsonPath('code', 'ADMIN_TWO_FACTOR_REQUIRED');

        $this->assertDatabaseHas('questions', [
            'exam_code' => $this->testExamCode,
            'question_code' => '1_1_0',
        ]);
    }

    #[Test]
    public function 二要素認証を確認済みでも一般ユーザーは設問を削除できない(): void
    {
        $this->normalUser->two_factor_confirmed_at = now();
        $this->normalUser->save();

        $this->actingAs($this->normalUser)
            ->deleteJson("/api/admin/question/{$this->testExamCode}/1_1_0")
            ->assertForbidden();

        $this->assertDatabaseHas('questions', [
            'exam_code' => $this->testExamCode,
            'question_code' => '1_1_0',
        ]);
    }
}
