<?php

namespace Tests\Feature\Services;

use App\Models\ModelAnswer;
use App\Models\Question;
use App\Services\ExamDataService;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use PHPUnit\Framework\Attributes\Test;
use Tests\Feature\Support\FeatureTestCase;

class ExamDataServiceTest extends FeatureTestCase
{
    #[Test]
    public function aiには同じ大問の設問と模範解答だけを渡す(): void
    {
        $key = ['exam_code' => $this->testExamCode, 'question_code' => '10_1_0'];
        Question::create($key + ['text' => '別の大問', 'type' => 'input']);
        ModelAnswer::create($key + ['text' => '別の大問の模範解答']);

        $service = new ExamDataService;
        $questions = $service->fetchExamQuestionsForAi($this->testExamCode, '1_2_1');
        $answers = $service->fetchModelAnswers($this->testExamCode, '1_2_1');

        $expected = ['1_1_0', '1_2_1', '1_2_2'];
        $this->assertEqualsCanonicalizing($expected, array_column($questions, 'questionCode'));
        $this->assertEqualsCanonicalizing($expected, array_column($answers, 'questionCode'));
        $this->assertSame('テスト問題2', array_column($questions, 'textForAi', 'questionCode')['1_2_1']);
    }

    #[Test]
    public function 公開用の設問コード指定では同じ大問の別の小問を含めない(): void
    {
        $questions = (new ExamDataService)->fetchExamQuestionsForPublic($this->testExamCode, '1_2_1');

        $this->assertNotNull($questions);
        $this->assertSame(['1_2_1'], array_column($questions, 'questionCode'));
    }

    #[Test]
    public function 未登録の大問は試験全体の設問で代用しない(): void
    {
        $this->expectException(ModelNotFoundException::class);
        (new ExamDataService)->fetchExamQuestionsForAi($this->testExamCode, '9_1_0');
    }
}
