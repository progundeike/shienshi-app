<?php

namespace Tests\Feature;

use App\Models\ExamSentence;
use PHPUnit\Framework\Attributes\Test;
use Tests\Feature\Support\FeatureTestCase;

class ExamControllerTest extends FeatureTestCase
{
    #[Test]
    public function ゲストは設問を取得できるがai用の補足や模範解答は公開されない(): void
    {
        $response = $this->getJson("/api/questions/{$this->testExamCode}")
            ->assertOk()->assertJsonCount(3);

        $questions = array_column($response->json(), null, 'questionCode');
        $this->assertSame('テスト問題2', $questions['1_2_1']['text']);
        $this->assertSame(20, $questions['1_2_1']['maxLength']);
        $this->assertSame(2, $questions['1_2_2']['smallQuestionNumber']);
        $this->assertSame(['1', '2', '3'], array_column($questions['1_2_2']['options'], 'value'));
        foreach ($questions as $question) {
            $this->assertEqualsCanonicalizing([
                'examCode', 'questionCode', 'questionNumber', 'subQuestionNumber',
                'smallQuestionNumber', 'type', 'text', 'options', 'maxLength',
            ], array_keys($question));
        }
    }

    #[Test]
    public function 未登録の試験の設問は404を返す(): void
    {
        $this->getJson('/api/questions/2098_aki_1')->assertNotFound();
    }

    #[Test]
    public function 提出履歴は本人の試験だけを新しい試験から制度に応じた表記で返す(): void
    {
        $this->adminUser->submittedExams()->create(['exam_code' => $this->testExamCode]);
        foreach (['2022_haru_3', '2022_haru_5', '2023_aki_4', '2022_haru_4'] as $code) {
            ExamSentence::factory()->create(['exam_code' => $code]);
            $this->normalUser->submittedExams()->create(['exam_code' => $code]);
        }

        $response = $this->actingAs($this->normalUser)->getJson('/api/user/submittedExams')
            ->assertOk()->assertJsonCount(4)
            ->assertJsonPath('0.year', 2023)
            ->assertJsonPath('0.season_japanese', '秋期')
            ->assertJsonPath('1.year', 2022)
            ->assertJsonPath('1.season_japanese', '春期');

        $this->assertSame(['問4', '午後Ⅱ 問2', '午後Ⅱ 問1', '午後I 問3'],
            array_column($response->json(), 'section_converted'));
    }

    #[Test]
    public function 提出履歴がない場合は空配列を返す(): void
    {
        $this->actingAs($this->normalUser)->getJson('/api/user/submittedExams')
            ->assertOk()->assertExactJson([]);
    }

    #[Test]
    public function 出題趣旨と採点講評を取得できる(): void
    {
        $this->actingAs($this->normalUser)->getJson("/api/exam/{$this->testExamCode}/review")
            ->assertOk()->assertExactJson([
                'purpose' => 'テスト用の出題趣旨です',
                'reviewComment' => 'テスト用の採点講評です',
            ]);
    }

    #[Test]
    public function 試験未登録の場合と講評が未入力の場合を区別する(): void
    {
        $this->actingAs($this->normalUser)->getJson('/api/exam/2098_aki_1/review')
            ->assertOk()->assertExactJson(['purpose' => null, 'reviewComment' => null]);

        ExamSentence::create(['exam_code' => '2098_aki_1']);
        $this->getJson('/api/exam/2098_aki_1/review')
            ->assertOk()->assertExactJson(['purpose' => '', 'reviewComment' => '']);
    }
}
