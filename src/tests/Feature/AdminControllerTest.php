<?php

namespace Tests\Feature;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Tests\Feature\Support\FeatureTestCase;

class AdminControllerTest extends FeatureTestCase
{
    #[Test]
    public function 管理者が試験本文を取得できる(): void
    {
        $response = $this->actingAs($this->adminUser)->get('/api/admin/sentence/2099-haru-1');

        $response->assertStatus(200);
        $this->assertEquals('テスト用の問題文です', $response['sentence']);
        $this->assertEquals('テスト用の出題趣旨です', $response['purpose']);
        $this->assertEquals('テスト用の採点講評です', $response['reviewComment']);
    }

    #[Test]
    public function 一般ユーザーが試験本文を取得できない(): void
    {
        $response = $this->actingAs($this->normalUser)->get('/api/admin/sentence/2099-haru-1');

        $response->assertStatus(403);
    }

    #[Test]
    public function 管理者が試験本文を更新できる(): void
    {
        $data = [
            'year' => 2099,
            'season' => $this->testExamSeason,
            'section' => $this->testExamSection,
            'sentence' => 'Updated exam sentence.',
        ];

        $response = $this->actingAs($this->adminUser)->put('/api/admin/sentence', $data, ['Accept' => 'application/json']);

        $response->assertStatus(200);
        $this->assertDatabaseHas('exam_sentences', [
            'exam_code' => $this->testExamCode,
            'sentence' => 'Updated exam sentence.',
            'purpose' => 'テスト用の出題趣旨です',
            'review_comment' => 'テスト用の採点講評です',
        ]);
    }

    #[Test]
    public function 一般ユーザーが試験本文を更新できない(): void
    {
        $data = [
            'year' => 2099,
            'season' => $this->testExamSeason,
            'section' => $this->testExamSection,
            'sentence' => '一般ユーザーの修正案',
        ];

        $response = $this->actingAs($this->normalUser)->put('/api/admin/sentence', $data, ['Accept' => 'application/json']);

        $response->assertStatus(403);
        $this->assertDatabaseHas('exam_sentences', [
            'exam_code' => $this->testExamCode,
            'sentence' => 'テスト用の問題文です',
        ]);
    }

    #[Test]
    public function 管理者が出題趣旨を更新できる(): void
    {
        $data = [
            'year' => 2099,
            'season' => $this->testExamSeason,
            'section' => $this->testExamSection,
            'purpose' => '管理者が修正した新しい出題趣旨',
        ];

        $response = $this->actingAs($this->adminUser)->put('/api/admin/sentence', $data, ['Accept' => 'application/json']);

        $response->assertStatus(200);
        $this->assertDatabaseHas('exam_sentences', [
            'exam_code' => $this->testExamCode,
            'purpose' => '管理者が修正した新しい出題趣旨',
        ]);
    }

    #[Test]
    public function 一般ユーザーが出題趣旨を更新できない(): void
    {
        $data = [
            'year' => 2099,
            'season' => $this->testExamSeason,
            'section' => $this->testExamSection,
            'purpose' => '一般ユーザーが修正した新しい出題趣旨',
        ];

        $response = $this->actingAs($this->normalUser)->put('/api/admin/sentence', $data, ['Accept' => 'application/json']);

        $response->assertStatus(403);
        $this->assertDatabaseHas('exam_sentences', [
            'exam_code' => $this->testExamCode,
            'purpose' => 'テスト用の出題趣旨です',
        ]);
    }

    #[Test]
    public function 管理者が採点講評を更新できる(): void
    {
        $data = [
            'year' => 2099,
            'season' => $this->testExamSeason,
            'section' => $this->testExamSection,
            'reviewComment' => '管理者が修正した新しい採点講評',
        ];

        $response = $this->actingAs($this->adminUser)->put('/api/admin/sentence', $data, ['Accept' => 'application/json']);

        $response->assertStatus(200);
        $this->assertDatabaseHas('exam_sentences', [
            'exam_code' => $this->testExamCode,
            'review_comment' => '管理者が修正した新しい採点講評',
        ]);
    }

    #[Test]
    public function 一般ユーザーが採点講評を更新できない(): void
    {
        $data = [
            'year' => 2099,
            'season' => $this->testExamSeason,
            'section' => $this->testExamSection,
            'reviewComment' => '一般ユーザーが修正した新しい採点講評',
        ];

        $response = $this->actingAs($this->normalUser)->put('/api/admin/sentence', $data, ['Accept' => 'application/json']);

        $response->assertStatus(403);
        $this->assertDatabaseHas('exam_sentences', [
            'exam_code' => $this->testExamCode,
            'review_comment' => 'テスト用の採点講評です',
        ]);
    }

    #[Test]
    public function 管理者が問題を編集できる(): void
    {
        $data = [
            'examCode' => $this->testExamCode,
            'questionNumber' => 1,
            'subQuestionNumber' => 3,
            'smallQuestionNumber' => 0,
            'text' => '追加の問題',
            'textForAi' => 'This is a message for AI',
            'type' => 'input',
            'options' => null,
            'maxLength' => 30,
        ];

        $response = $this->actingAs($this->adminUser)->post('/api/admin/question', $data, ['Accept' => 'application/json']);
        $response->assertStatus(201);
        $this->assertDatabaseHas('questions', [
            'exam_code' => $this->testExamCode,
            'question_code' => '1_3_0',
            'text' => '追加の問題',
            'text_for_ai' => 'This is a message for AI',
            'type' => 'input',
            'options' => null,
            'max_length' => 30,
        ]);
    }

    #[Test]
    public function 未登録の試験本文は空の編集項目を返す(): void
    {
        $this->actingAs($this->adminUser)->getJson('/api/admin/sentence/2098-aki-1')
            ->assertOk()->assertExactJson(['sentence' => '', 'purpose' => '', 'reviewComment' => '']);
    }

    private function questionPayload(): array
    {
        return [
            'examCode' => $this->testExamCode,
            'questionNumber' => 1,
            'subQuestionNumber' => 2,
            'smallQuestionNumber' => 2,
            'text' => '更新した設問',
            'textForAi' => '採点用の補足',
            'type' => 'radio',
            'options' => [
                ['label' => '選択肢ア', 'value' => 'ア'],
                ['label' => '', 'value' => ''],
                ['label' => '選択肢イ', 'value' => 'イ'],
            ],
        ];
    }

    public static function choiceTypes(): array
    {
        return [['radio'], ['checkbox']];
    }

    #[Test]
    #[DataProvider('choiceTypes')]
    public function 既存設問の編集時は空の選択肢を除外し補足を保持する(string $type): void
    {
        $payload = ['type' => $type] + $this->questionPayload();
        $this->actingAs($this->adminUser)->postJson('/api/admin/question', $payload)->assertCreated();

        $response = $this->getJson("/api/admin/questions/{$this->testExamCode}")
            ->assertOk()->assertJsonCount(3);
        $question = array_column($response->json(), null, 'questionCode')['1_2_2'];
        $this->assertSame($type, $question['type']);
        $this->assertSame($payload['text'], $question['text']);
        $this->assertSame($payload['textForAi'], $question['textForAi']);
        $this->assertSame([$payload['options'][0], $payload['options'][2]], $question['options']);
    }

    #[Test]
    public function 不正な設問形式や値のない選択肢は保存できない(): void
    {
        $payload = ['type' => 'unknown', 'options' => [['label' => '値なし']]] + $this->questionPayload();
        $this->actingAs($this->adminUser)->postJson('/api/admin/question', $payload)
            ->assertUnprocessable()->assertJsonValidationErrors(['type', 'options.0']);
        $this->assertDatabaseHas('questions', [
            'exam_code' => $this->testExamCode, 'question_code' => '1_2_2', 'text' => 'テスト問題3',
        ]);
    }

    #[Test]
    public function 設問削除では対象の模範解答と学習データだけを削除する(): void
    {
        $this->actingAs($this->adminUser)
            ->deleteJson("/api/admin/question/{$this->testExamCode}/1_1_0")->assertOk();

        foreach (['questions', 'model_answers', 'user_answers', 'user_ai_dialogues'] as $table) {
            $this->assertDatabaseMissing($table, ['exam_code' => $this->testExamCode, 'question_code' => '1_1_0']);
        }
        foreach (['questions', 'model_answers', 'user_answers'] as $table) {
            $this->assertDatabaseHas($table, ['exam_code' => $this->testExamCode, 'question_code' => '1_2_1']);
        }
    }

    #[Test]
    public function 管理者が模範解答を取得できる(): void
    {
        $this->actingAs($this->adminUser)->getJson("/api/admin/model-answers/{$this->testExamCode}")
            ->assertOk()->assertJsonCount(3)
            ->assertJsonFragment(['questionCode' => '1_1_0', 'text' => '模範解答1']);
    }

    #[Test]
    public function 模範解答がない場合は404を返す(): void
    {
        $this->actingAs($this->adminUser)->getJson('/api/admin/model-answers/2098_aki_1')
            ->assertNotFound();
    }

    #[Test]
    public function 模範解答の追加と更新では複数選択をカンマで連結し対象外の解答を維持する(): void
    {
        $this->actingAs($this->adminUser)->postJson('/api/admin/question', [
            'questionNumber' => 2,
        ] + $this->questionPayload())->assertCreated();

        $url = "/api/admin/model-answers/{$this->testExamCode}";
        $this->postJson($url, ['modelAnswers' => ['answers' => [
            ['questionCode' => '2_2_2', 'content' => 'ア'],
            ['questionCode' => '1_2_2', 'content' => ['1', '3']],
        ]]])->assertOk();

        $this->getJson($url)->assertOk()->assertJsonCount(4)
            ->assertJsonFragment(['questionCode' => '2_2_2', 'text' => 'ア'])
            ->assertJsonFragment(['questionCode' => '1_2_2', 'text' => '1,3'])
            ->assertJsonFragment(['questionCode' => '1_1_0', 'text' => '模範解答1']);
    }

    #[Test]
    public function 一般ユーザーは編集用の設問を取得できず模範解答も更新できない(): void
    {
        $this->actingAs($this->normalUser)->getJson("/api/admin/questions/{$this->testExamCode}")
            ->assertForbidden();
        $this->postJson("/api/admin/model-answers/{$this->testExamCode}", [
            'modelAnswers' => ['answers' => [['questionCode' => '1_1_0', 'content' => '変更']]],
        ])->assertForbidden();
        $this->assertDatabaseHas('model_answers', [
            'exam_code' => $this->testExamCode, 'question_code' => '1_1_0', 'text' => '模範解答1',
        ]);
    }
}
