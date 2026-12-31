<?php

namespace Tests\Feature;

use App\Exceptions\AiResponseException;
use App\Models\ExamSentence;
use App\Models\ModelAnswer;
use App\Services\AiClientService;
use App\Services\AiExecutionLockService;
use Illuminate\Contracts\Cache\LockProvider;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;
use Mockery\Expectation;
use Mockery\MockInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Tests\Feature\Support\FeatureTestCase;

class AnswerControllerTest extends FeatureTestCase
{
    protected function tearDown(): void
    {
        $this->clearAiAnswerRateLimits();
        parent::tearDown();
    }

    private function clearAiAnswerRateLimits(): void
    {
        RateLimiter::clear(
            md5('ai-answer'."ai-answer:10-minutes:{$this->normalUser->id}")
        );
        RateLimiter::clear(
            md5('ai-answer'."ai-answer:daily:{$this->normalUser->id}")
        );
    }

    #[Test]
    public function ユーザーの回答とaiの添削を取得できる(): void
    {
        $response = $this->actingAs($this->normalUser)->getJson("/api/corrections/{$this->testExamCode}", ['Accept' => 'application/json']);

        $response->assertStatus(200)
            ->assertJsonFragment([
                'questionNumber' => 1,
                'subQuestionNumber' => 1,
                'smallQuestionNumber' => 0,
                'userText' => 'ユーザー解答1',
                'modelAnswer' => '模範解答1',
                'aiRating' => '◯',
                'aiText' => 'これはAIの添削結果のサンプル1です',
            ]);
        $this->assertCount(3, $response->json());
    }

    #[Test]
    public function 多重実行時は429を返す(): void
    {
        Log::spy();
        $this->mock(AiClientService::class)->shouldNotReceive('generateStructuredOutput');
        $this->actingAs($this->normalUser);

        $processingKey = app(AiExecutionLockService::class)->keyForAnswer($this->normalUser->id, $this->testExamCode);

        $store = Cache::store('redis')->getStore();
        if (! $store instanceof LockProvider) {
            throw new \RuntimeException("The cache store 'redis' does not support locking.");
        }
        $lock = $store->lock($processingKey, 60);
        $this->assertTrue($lock->get());

        $payload = $this->answerPayload();

        try {
            $this->getJson("/api/answer-processing-status/{$this->testExamCode}")
                ->assertOk()->assertJsonPath('status', 'processing');
            $response = $this->postJson('/api/answer', $payload, ['Accept' => 'application/json']);
            $response->assertStatus(429);
        } finally {
            $lock->release();
        }
    }

    #[Test]
    public function openaiのapiエラー時は502を返す(): void
    {
        Log::spy();

        $this->actingAs($this->normalUser);

        $payload = $this->answerPayload();

        $this->mock(AiClientService::class, function (MockInterface $mock) {
            /** @var Expectation $exception */
            $exception = $mock->shouldReceive('generateStructuredOutput');

            $exception
                ->once()
                ->andThrow(new AiResponseException('AI failed'));
        });

        $response = $this->postJson('/api/answer', $payload, ['Accept' => 'application/json']);
        $response->assertStatus(502);
        $response->assertJson(['message' => 'AIとの接続に不具合が生じております。しばらく経ってから再度お試しください。']);
    }

    #[Test]
    public function ユーザーが答案を提出してaiの添削を保存できる(): void
    {
        $this->normalUser->userAnswers()->delete();
        $this->actingAs($this->normalUser);

        $this->mockEvaluations([
            ['questionCode' => '1_1_0', 'rating' => '◯', 'comment' => 'ダミーの添削です。'],
        ]);
        $payload = $this->answerPayload([['questionCode' => '1_1_0', 'content' => 'test']]);

        $response = $this->postJson('/api/answer', $payload);
        $response->assertCreated();

        $this->assertDatabaseHas('user_answers', [
            'user_id' => $this->normalUser->id,
            'exam_code' => $this->testExamCode,
            'question_code' => '1_1_0',
            'user_text' => 'test',
            'ai_rating' => '◯',
            'ai_text' => 'ダミーの添削です。',
        ]);

        $this->assertDatabaseHas('submitted_exams', [
            'user_id' => $this->normalUser->id,
            'exam_code' => $this->testExamCode,
        ]);
    }

    #[Test]
    public function レート制限が機能する(): void
    {
        $this->clearAiAnswerRateLimits();

        $this->mock(
            AiClientService::class,
            function (MockInterface $mock): void {
                /** @var Expectation $expectation */
                $expectation = $mock->shouldReceive('generateStructuredOutput');
                $expectation
                    ->times(3) // 4回目はコントローラーに到達していないことをテスト
                    ->andReturn(
                        json_encode([
                            'evaluations' => [
                                [
                                    'questionCode' => '1_1_0',
                                    'rating' => '◯',
                                    'comment' => 'ダミーの添削です。',
                                ],
                            ],
                        ], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE),
                    );
            }
        );

        $payload = $this->answerPayload();

        // 3回までは成功
        for ($i = 0; $i < 3; $i++) {
            $this->actingAs($this->normalUser)
                ->postJson('/api/answer', $payload)
                ->assertCreated();
        }

        // 4回目はレート制限
        $this->actingAs($this->normalUser)
            ->postJson('/api/answer', $payload)
            ->assertStatus(429);
    }

    #[Test]
    public function ゼロの答案をaiに渡し添削結果とともに保存する(): void
    {
        $submittedText = '';
        $this->mock(AiClientService::class)->expects('generateStructuredOutput')
            ->andReturnUsing(function (array $prompt) use (&$submittedText): string {
                $submittedText = $prompt[1]['content'];

                return json_encode(['evaluations' => [
                    ['questionCode' => '1_1_0', 'rating' => '◯', 'comment' => '正解です'],
                ]], JSON_THROW_ON_ERROR);
            });

        $payload = $this->answerPayload([['questionCode' => '1_1_0', 'content' => '0']]);
        $this->actingAs($this->normalUser)->postJson('/api/answer', $payload)->assertCreated();
        $this->assertStringContainsString('[questionCode:1_1_0]設問1 (1) 0'.PHP_EOL, $submittedText);
        $this->assertDatabaseHas('user_answers', [
            'user_id' => $this->normalUser->id,
            'exam_code' => $this->testExamCode,
            'question_code' => '1_1_0',
            'user_text' => '0',
            'ai_rating' => '◯',
            'ai_text' => '正解です',
        ]);
    }

    #[Test]
    public function 無回答ではaiコメントを保存しない(): void
    {
        $this->actingAs($this->normalUser);

        $this->mockEvaluations([
            ['questionCode' => '1_1_0', 'rating' => '◯', 'comment' => '無回答には保存しないコメント'],
        ]);
        $payload = $this->answerPayload([['questionCode' => '1_1_0', 'content' => '']]);

        $response = $this->postJson('/api/answer', $payload);
        $response->assertCreated();

        $this->assertDatabaseHas('user_answers', [
            'user_id' => $this->normalUser->id,
            'exam_code' => $this->testExamCode,
            'question_code' => '1_1_0',
            'user_text' => null,
            'ai_rating' => '×',
            'ai_text' => null,
        ]);
    }

    private function answerPayload(array $answers = [['questionCode' => '1_1_0', 'content' => '新しい答案']]): array
    {
        return [
            'year' => $this->testExamYear,
            'season' => $this->testExamSeason,
            'section' => $this->testExamSection,
            'answers' => $answers,
        ];
    }

    private function mockEvaluations(array $evaluations): void
    {
        $this->mock(AiClientService::class)->expects('generateStructuredOutput')
            ->andReturn(json_encode(['evaluations' => $evaluations], JSON_THROW_ON_ERROR));
    }

    public static function invalidAnswers(): array
    {
        return [
            '年度が範囲外' => [['year' => 2009], 'year'],
            '季節が不正' => [['season' => 'natsu'], 'season'],
            '問題番号が範囲外' => [['section' => 6], 'section'],
            '答案が空' => [['answers' => []], 'answers'],
            '解答が301文字' => [['answers' => [
                ['questionCode' => '1_1_0', 'content' => str_repeat('あ', 301)],
            ]], 'answers.0.user_text'],
        ];
    }

    #[Test]
    #[DataProvider('invalidAnswers')]
    public function 不正な答案は添削前に拒否する(array $invalid, string $field): void
    {
        $this->mock(AiClientService::class)->shouldNotReceive('generateStructuredOutput');

        $this->actingAs($this->normalUser)
            ->postJson('/api/answer', $invalid + $this->answerPayload())
            ->assertUnprocessable()
            ->assertJsonValidationErrors($field);

        $this->assertDatabaseCount('submitted_exams', 0);
    }

    #[Test]
    public function 再提出では設問コードごとに添削を更新し提出履歴を重複させない(): void
    {
        $this->normalUser->submittedExams()->create(['exam_code' => $this->testExamCode]);
        $this->mockEvaluations([
            ['questionCode' => '1_2_2', 'rating' => '△', 'comment' => '選択肢を確認'],
            ['questionCode' => '1_1_0', 'rating' => '◯', 'comment' => '記述は正解'],
        ]);
        $text = str_repeat('あ', 300);
        $payload = $this->answerPayload([
            ['questionCode' => '1_1_0', 'content' => $text],
            ['questionCode' => '1_2_2', 'content' => ['1', '3']],
        ]);

        $this->actingAs($this->normalUser)->postJson('/api/answer', $payload)->assertCreated();

        $target = ['user_id' => $this->normalUser->id, 'exam_code' => $this->testExamCode];
        $this->assertDatabaseCount('submitted_exams', 1);
        $this->assertDatabaseHas('submitted_exams', $target);
        $this->assertDatabaseCount('user_answers', 3);
        $this->assertDatabaseHas('user_answers', $target + [
            'question_code' => '1_1_0', 'user_text' => $text, 'ai_rating' => '◯', 'ai_text' => '記述は正解',
        ]);
        $this->assertDatabaseHas('user_answers', $target + [
            'question_code' => '1_2_2', 'user_text' => '1,3', 'ai_rating' => '△', 'ai_text' => '選択肢を確認',
        ]);
    }

    #[Test]
    public function 試験本文が存在しない場合は添削せず404を返す(): void
    {
        $this->mock(AiClientService::class)->shouldNotReceive('generateStructuredOutput');

        $this->actingAs($this->normalUser)
            ->postJson('/api/answer', ['year' => 2098] + $this->answerPayload())
            ->assertNotFound();

        $this->assertDatabaseCount('submitted_exams', 0);
    }

    #[Test]
    public function 設問と模範解答の件数が異なる場合は添削しない(): void
    {
        ModelAnswer::where('exam_code', $this->testExamCode)
            ->where('question_code', '1_2_2')->delete();
        $this->mock(AiClientService::class)->shouldNotReceive('generateStructuredOutput');

        $this->actingAs($this->normalUser)->postJson('/api/answer', $this->answerPayload())
            ->assertStatus(500)
            ->assertJsonPath('message', '試験データの取得に失敗しました。しばらく経ってから再度お試しください。');

        $this->assertDatabaseCount('submitted_exams', 0);
    }

    public static function invalidAiResponses(): array
    {
        return [
            '不正なJSON' => ['{"evaluations":'],
            '評価一覧なし' => ['{}'],
            '評価一覧が配列ではない' => ['{"evaluations":"invalid"}'],
        ];
    }

    #[Test]
    #[DataProvider('invalidAiResponses')]
    public function 添削結果の形式が不正な場合は502を返し保存済みの答案を維持する(string $response): void
    {
        $this->mock(AiClientService::class)->expects('generateStructuredOutput')->andReturn($response);
        $before = $this->normalUser->userAnswers()->orderBy('question_code')->get()->toArray();

        $this->actingAs($this->normalUser)->postJson('/api/answer', $this->answerPayload())
            ->assertStatus(502);

        $this->assertSame($before, $this->normalUser->userAnswers()->orderBy('question_code')->get()->toArray());
        $this->assertDatabaseCount('submitted_exams', 0);
        $this->getJson("/api/answer-processing-status/{$this->testExamCode}")
            ->assertOk()->assertJsonPath('status', 'idle');
    }

    #[Test]
    public function 不正な評価記号や空コメントを補正し設問コードのない評価を無視する(): void
    {
        $this->mockEvaluations([
            ['questionCode' => '1_1_0', 'rating' => 'A', 'comment' => '評価記号が不正'],
            ['questionCode' => '1_2_1', 'rating' => '◯', 'comment' => '  '],
            ['rating' => '◯', 'comment' => '設問コードなし'],
        ]);
        $payload = $this->answerPayload([
            ['questionCode' => '1_1_0', 'content' => '答案1'],
            ['questionCode' => '1_2_1', 'content' => '答案2'],
            ['questionCode' => '1_2_2', 'content' => ['3']],
        ]);

        $this->actingAs($this->normalUser)->postJson('/api/answer', $payload)->assertCreated();

        foreach (['1_1_0' => '評価記号が不正', '1_2_1' => null, '1_2_2' => null] as $code => $comment) {
            $this->assertDatabaseHas('user_answers', [
                'user_id' => $this->normalUser->id,
                'exam_code' => $this->testExamCode,
                'question_code' => $code,
                'ai_rating' => '-',
                'ai_text' => $comment,
            ]);
        }
    }

    #[Test]
    public function 一日20回の添削上限に達した場合はaiを呼び出さない(): void
    {
        RateLimiter::increment(md5('ai-answer'."ai-answer:daily:{$this->normalUser->id}"), 86400, 20);
        $this->mock(AiClientService::class)->shouldNotReceive('generateStructuredOutput');

        $this->actingAs($this->normalUser)->postJson('/api/answer', $this->answerPayload())
            ->assertTooManyRequests();
        $this->assertDatabaseCount('submitted_exams', 0);
    }

    #[Test]
    public function 他人の答案しかない場合は添削結果を空配列で返す(): void
    {
        $this->actingAs($this->adminUser)->getJson("/api/corrections/{$this->testExamCode}")
            ->assertOk()->assertExactJson([]);
    }

    #[Test]
    public function 解き直しでは本人の指定した試験の答案と対話だけを削除する(): void
    {
        $question = ['exam_code' => $this->testExamCode, 'question_code' => '1_1_0'];
        $otherExam = ['exam_code' => '2099_aki_1', 'question_code' => '1_1_0'];
        $exam = ExamSentence::factory()->create(['exam_code' => $otherExam['exam_code']]);
        $exam->questions()->create(['question_code' => '1_1_0', 'type' => 'textarea', 'text' => '別試験']);

        foreach ([[$this->adminUser, $question], [$this->normalUser, $otherExam]] as [$user, $target]) {
            $user->userAnswers()->create($target + ['user_text' => '残す答案']);
            $user->userAiDialogues()->create($target + ['user_question' => '残す質問', 'ai_answer' => '回答']);
        }

        $this->actingAs($this->normalUser)->deleteJson('/api/answer/2099-haru-1')->assertOk();

        $deleted = ['user_id' => $this->normalUser->id, 'exam_code' => $this->testExamCode];
        foreach (['user_answers', 'user_ai_dialogues'] as $table) {
            $this->assertDatabaseMissing($table, $deleted);
            $this->assertDatabaseHas($table, $question + ['user_id' => $this->adminUser->id]);
            $this->assertDatabaseHas($table, $otherExam + ['user_id' => $this->normalUser->id]);
        }
    }

    #[Test]
    public function 本人の答案がない場合は404を返し他人の答案と対話を残す(): void
    {
        $this->actingAs($this->adminUser)->deleteJson('/api/answer/2099-haru-1')->assertNotFound();

        $this->assertDatabaseCount('user_answers', 3);
        $this->assertDatabaseCount('user_ai_dialogues', 2);
    }

    #[Test]
    public function 応答が途切れて同じ答案を再送しても再添削せず本人だけが保存を確認できる(): void
    {
        $id = (string) Str::uuid();
        $payload = ['requestId' => $id] + $this->answerPayload();
        $url = "/api/answer-processing-status/{$this->testExamCode}?requestId={$id}";
        $this->mockEvaluations([
            ['questionCode' => '1_1_0', 'rating' => '◯', 'comment' => '正解'],
        ]);

        $this->actingAs($this->normalUser)->getJson($url)->assertOk()->assertJsonPath('saved', false);
        $this->postJson('/api/answer', $payload)->assertCreated();
        $this->postJson('/api/answer', $payload)->assertCreated();
        $this->getJson($url)->assertOk()->assertExactJson(['status' => 'idle', 'saved' => true]);
        $this->getJson("/api/corrections/{$this->testExamCode}")->assertJsonFragment(['aiText' => '正解']);
        $this->actingAs($this->adminUser)->getJson($url)->assertOk()->assertJsonPath('saved', false);
    }

    #[Test]
    public function 再試行を含む待ち時間を超えても処理ロックが維持される(): void
    {
        $locks = new AiExecutionLockService('array');
        $timeout = (int) config('openai.request_timeout');
        $this->assertGreaterThan(0, $timeout);
        $this->assertLessThanOrEqual(40, $timeout);

        $locks->run('answer-timeout', function () use ($locks, $timeout): void {
            $this->travel($timeout * 2 + 1)->seconds();
            $this->assertTrue($locks->isProcessing('answer-timeout'));
            $this->travelBack();
        });
        $this->assertFalse($locks->isProcessing('answer-timeout'));
    }

    #[Test]
    public function 処理ロックの期限後に返った添削で保存済みの答案を上書きしない(): void
    {
        $this->app->instance(AiExecutionLockService::class, new AiExecutionLockService('array'));
        $this->mock(AiClientService::class)->expects('generateStructuredOutput')
            ->andReturnUsing(function (): string {
                $this->travel(121)->seconds();

                return '{"evaluations":[{"questionCode":"1_1_0","rating":"◯","comment":"遅延"}]}';
            });
        try {
            $this->actingAs($this->normalUser)->postJson('/api/answer', $this->answerPayload())
                ->assertStatus(429);
            $this->assertDatabaseMissing('user_answers', ['ai_text' => '遅延']);
        } finally {
            $this->travelBack();
        }
    }
}
