<?php

namespace Tests\Feature;

use App\Exceptions\AiResponseException;
use App\Models\UserAiDialogue;
use App\Services\AiClientService;
use App\Services\AiExecutionLockService;
use Illuminate\Support\Facades\RateLimiter;
use Mockery\Expectation;
use Mockery\MockInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Tests\Feature\Support\FeatureTestCase;

class AiQuestionControllerTest extends FeatureTestCase
{
    protected function tearDown(): void
    {
        $this->clearAiChatRateLimits();
        parent::tearDown();
    }

    private function clearAiChatRateLimits(): void
    {
        RateLimiter::clear(
            md5('ai-chat'."ai-chat:10-minutes:{$this->normalUser->id}")
        );
        RateLimiter::clear(
            md5('ai-chat'."ai-chat:daily:{$this->normalUser->id}")
        );
    }

    #[Test]
    public function ユーザーがaiチャットの対話履歴を取得できる(): void
    {
        $response = $this->actingAs($this->normalUser)->get("/api/dialogues/{$this->testExamCode}/1_1_0");

        $response->assertStatus(200);
        $data = $response->json();
        $this->assertEquals('user', $data[0]['role']);
        $this->assertEquals('これはユーザーが投稿したAIへの質問のサンプル1です。', $data[0]['content']);
        $this->assertEquals('assistant', $data[1]['role']);
        $this->assertEquals('これはAIからのダミーの回答1です。', $data[1]['content']);
    }

    #[Test]
    public function ユーザーがaiチャットの対話履歴を削除できる(): void
    {
        // ターゲットを取得
        $target = UserAiDialogue::where('user_id', $this->normalUser->id)
            ->where('exam_code', $this->testExamCode)
            ->where('question_code', '1_1_0')
            ->first();

        $response = $this->actingAs($this->normalUser)->delete("/api/dialogues/{$this->testExamCode}/1_1_0");
        $response->assertStatus(204);
        $this->assertDatabaseMissing('user_ai_dialogues', ['id' => $target->id]);
    }

    #[Test]
    public function ユーザーがaiに質問できる(): void
    {
        $userMessage = 'これはユーザーからのダミーの質問です。';
        $aiMessage = 'これはAIからのダミーの解答です。';

        $this->mock(
            AiClientService::class,
            function (MockInterface $mock) use ($aiMessage, $userMessage): void {
                $mock->expects('generateText')
                    ->withArgs(function (array $prompt) use ($userMessage): bool {
                        $lastMessage = $prompt[array_key_last($prompt)];

                        return $lastMessage === [
                            'role' => 'user',
                            'content' => $userMessage,
                        ];
                    })
                    ->andReturn($aiMessage);
            }
        );

        $response = $this->actingAs($this->normalUser)->postJson('/api/chat', [
            'examCode' => $this->testExamCode,
            'questionCode' => '1_1_0',
            'message' => $userMessage,
        ]);

        $response->assertOk();
        $this->assertSame($aiMessage, $response->json());

        $this->assertDatabaseHas('user_ai_dialogues', [
            'user_id' => $this->normalUser->id,
            'exam_code' => $this->testExamCode,
            'question_code' => '1_1_0',
            'user_question' => $userMessage,
            'ai_answer' => $aiMessage,
        ]);
    }

    #[Test]
    public function aiチャットのレート制限が機能する(): void
    {
        $this->clearAiChatRateLimits();

        $this->mock(
            AiClientService::class,
            function (MockInterface $mock): void {
                /** @var Expectation $expectation */
                $expectation = $mock->shouldReceive('generateText');
                $expectation
                    ->times(5)
                    ->andReturn('AIのダミー回答です。');
            }
        );

        $requestData = [
            'examCode' => $this->testExamCode,
            'questionCode' => '1_1_0',
            'message' => 'ユーザーからの質問です。',
        ];

        // 5回までは成功
        for ($i = 0; $i < 5; $i++) {
            $this->actingAs($this->normalUser)
                ->postJson('/api/chat', $requestData)
                ->assertOk();
        }

        // 6回目はレート制限
        $this->actingAs($this->normalUser)
            ->postJson('/api/chat', $requestData)
            ->assertStatus(429);
    }

    private function chatPayload(): array
    {
        return [
            'examCode' => $this->testExamCode,
            'questionCode' => '1_1_0',
            'message' => '添削結果を説明してください。',
        ];
    }

    public static function invalidQuestions(): array
    {
        return [
            '試験コードの形式が不正' => ['examCode', '2099-haru-1'],
            '設問コードの形式が不正' => ['questionCode', '1_1'],
            '質問が空白' => ['message', '  '],
            '質問が1001文字' => ['message', str_repeat('あ', 1001)],
        ];
    }

    #[Test]
    #[DataProvider('invalidQuestions')]
    public function 不正な質問はaiに送信しない(string $field, string $value): void
    {
        $this->mock(AiClientService::class)->shouldNotReceive('generateText');
        $this->actingAs($this->normalUser)
            ->postJson('/api/chat', [$field => $value] + $this->chatPayload())
            ->assertUnprocessable()->assertJsonValidationErrors($field);

        $this->assertDatabaseCount('user_ai_dialogues', 2);
    }

    #[Test]
    public function 存在しない試験に対する質問は404を返す(): void
    {
        $this->mock(AiClientService::class)->shouldNotReceive('generateText');
        $this->actingAs($this->normalUser)
            ->postJson('/api/chat', ['examCode' => '2098_aki_1'] + $this->chatPayload())
            ->assertNotFound();
        $this->assertDatabaseCount('user_ai_dialogues', 2);
    }

    #[Test]
    public function 本人の答案がない設問では他人の答案を使って質問できない(): void
    {
        $this->mock(AiClientService::class)->shouldNotReceive('generateText');
        $this->actingAs($this->adminUser)->postJson('/api/chat', $this->chatPayload())
            ->assertNotFound();

        $this->assertDatabaseCount('user_ai_dialogues', 2);
    }

    public static function failedReplies(): array
    {
        return [
            '通信エラー' => [null],
            '空文字' => [''],
            '空白のみ' => [" \n "],
        ];
    }

    #[Test]
    #[DataProvider('failedReplies')]
    public function aiの回答を取得できない場合は履歴を維持してロックを解放する(?string $reply): void
    {
        $expectation = $this->mock(AiClientService::class)->expects('generateText');
        if ($reply === null) {
            $expectation->andThrow(new AiResponseException('AI failed'));
        } else {
            $expectation->andReturn($reply);
        }

        $before = $this->normalUser->userAiDialogues()->orderBy('id')->get()->toArray();

        $this->actingAs($this->normalUser)->postJson('/api/chat', $this->chatPayload())
            ->assertStatus(502)->assertJsonPath('message', 'AI service is unavailable');

        $this->assertSame($before, $this->normalUser->userAiDialogues()->orderBy('id')->get()->toArray());
        $this->getJson("/api/chat-processing-status/{$this->testExamCode}/1_1_0")
            ->assertOk()->assertJsonPath('status', 'idle');
    }

    #[Test]
    public function 同じ設問への多重送信を防ぎ別の設問やユーザーの処理状態と区別する(): void
    {
        $this->mock(AiClientService::class)->shouldNotReceive('generateText');
        $locks = app(AiExecutionLockService::class);
        $key = $locks->keyForAiQuestion($this->normalUser->id, $this->testExamCode, '1_1_0');
        $status = "/api/chat-processing-status/{$this->testExamCode}";

        $locks->run($key, function () use ($status): void {
            $this->actingAs($this->normalUser)->getJson("{$status}/1_1_0")
                ->assertOk()->assertJsonPath('status', 'processing');
            $this->postJson('/api/chat', $this->chatPayload())->assertTooManyRequests();
            $this->getJson("{$status}/1_2_1")->assertOk()->assertJsonPath('status', 'idle');
            $this->actingAs($this->adminUser)->getJson("{$status}/1_1_0")
                ->assertOk()->assertJsonPath('status', 'idle');
        });

        $this->actingAs($this->normalUser)->getJson("{$status}/1_1_0")
            ->assertOk()->assertJsonPath('status', 'idle');
        $this->assertDatabaseCount('user_ai_dialogues', 2);
    }

    #[Test]
    public function 一日30回の質問上限に達した場合はaiを呼び出さない(): void
    {
        RateLimiter::increment(md5('ai-chat'."ai-chat:daily:{$this->normalUser->id}"), 86400, 30);
        $this->mock(AiClientService::class)->shouldNotReceive('generateText');

        $this->actingAs($this->normalUser)->postJson('/api/chat', $this->chatPayload())
            ->assertTooManyRequests();
        $this->assertDatabaseCount('user_ai_dialogues', 2);
    }
}
