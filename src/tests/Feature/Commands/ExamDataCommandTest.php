<?php

namespace Tests\Feature\Commands;

use App\Models\ExamSentence;
use App\Models\ModelAnswer;
use App\Models\Question;
use Illuminate\Support\Facades\File;
use JsonException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use RuntimeException;
use Tests\Feature\Support\FeatureTestCase;
use Tests\Feature\Support\UsesTemporaryStorage;

class ExamDataCommandTest extends FeatureTestCase
{
    use UsesTemporaryStorage;

    private string $directory;

    protected function setUp(): void
    {
        parent::setUp();
        $this->useTemporaryStorage();
        $this->directory = storage_path('app/exam-data');
        File::ensureDirectoryExists($this->directory);
    }

    #[Test]
    public function 試験本文と設問と模範解答を設問コード順に書き出し選択肢は配列のまま保持する(): void
    {
        $this->artisan('exam-data:export')->assertSuccessful();

        $exams = File::json($this->directory.'/exam_sentences.json');
        $this->assertSame([$this->testExamCode], array_column($exams, 'exam_code'));
        $this->assertSame('テスト用の問題文です', $exams[0]['sentence']);

        $questions = File::json($this->directory.'/questions.json');
        $answers = File::json($this->directory.'/model_answers.json');
        $this->assertSame(['1_1_0', '1_2_1', '1_2_2'], array_column($questions, 'question_code'));
        $this->assertSame(['1', '2', '3'], array_column($questions[2]['options'], 'value'));
        $this->assertSame(['1_1_0', '1_2_1', '1_2_2'], array_column($answers, 'question_code'));
        $this->assertSame('模範解答1', $answers[0]['text']);
    }

    #[Test]
    public function 書き出した試験に同期すると変更や削除が復元され余分な試験と設問だけを取り除く(): void
    {
        $this->artisan('exam-data:export')->assertSuccessful();

        ExamSentence::where('exam_code', $this->testExamCode)->update(['sentence' => '変更後']);
        Question::where('question_code', '1_2_2')->delete();
        ModelAnswer::where('question_code', '1_1_0')->update(['text' => '変更後']);
        ExamSentence::factory()->create(['exam_code' => '2099_aki_1']);
        foreach ([[$this->testExamCode, '2_1_0'], ['2099_aki_1', '1_1_0']] as [$exam, $code]) {
            $key = ['exam_code' => $exam, 'question_code' => $code];
            Question::create($key + ['text' => '追加の設問', 'type' => 'input']);
            ModelAnswer::create($key + ['text' => '追加の解答']);
        }

        $this->artisan('exam-data:sync')->assertSuccessful();
        $this->assertDatabaseHas('exam_sentences', ['exam_code' => $this->testExamCode, 'sentence' => 'テスト用の問題文です']);
        $this->assertDatabaseMissing('exam_sentences', ['exam_code' => '2099_aki_1']);
        $this->assertDatabaseCount('questions', 3);
        $this->assertDatabaseCount('model_answers', 3);
        $this->assertDatabaseMissing('questions', ['question_code' => '2_1_0']);
        $this->assertDatabaseMissing('model_answers', ['question_code' => '2_1_0']);
        $this->assertDatabaseHas('model_answers', ['question_code' => '1_1_0', 'text' => '模範解答1']);
        $this->assertDatabaseHas('model_answers', ['question_code' => '1_2_2', 'text' => '模範解答チェックボックス,1,2,3']);
        $restored = Question::where('question_code', '1_2_2')->firstOrFail();
        $this->assertSame(['1', '2', '3'], array_column($restored->options, 'value'));
        $this->assertDatabaseHas('user_answers', ['question_code' => '1_1_0', 'user_text' => 'ユーザー解答1']);
        $this->assertDatabaseCount('user_ai_dialogues', 2);
    }

    public static function invalidSources(): array
    {
        return [
            '解答JSONの破損' => ['model_answers', '{', JsonException::class],
            '模範解答が空' => ['model_answers', '[]', RuntimeException::class],
            '設問が空' => ['questions', '[]', RuntimeException::class],
            '試験本文が空' => ['exam_sentences', '[]', RuntimeException::class],
        ];
    }

    #[Test]
    #[DataProvider('invalidSources')]
    public function 同期失敗時は途中の更新と削除を取り消す(string $source, string $json, string $exception): void
    {
        $this->artisan('exam-data:export')->assertSuccessful();
        File::put("{$this->directory}/{$source}.json", $json);
        ExamSentence::where('exam_code', $this->testExamCode)->update(['sentence' => '同期直前の本文']);
        $extra = ['exam_code' => $this->testExamCode, 'question_code' => '2_1_0'];
        Question::create($extra + ['text' => '同期直前の設問', 'type' => 'input']);
        ModelAnswer::create($extra + ['text' => '同期直前の解答']);

        try {
            $this->artisan('exam-data:sync')->run();
            $this->fail('不完全な試験データの同期が成功しました。');
        } catch (JsonException|RuntimeException $e) {
            $this->assertSame($exception, $e::class);
        }

        $this->assertDatabaseHas('exam_sentences', ['exam_code' => $this->testExamCode, 'sentence' => '同期直前の本文']);
        $this->assertDatabaseHas('questions', $extra);
        $this->assertDatabaseHas('model_answers', $extra);
        $this->assertDatabaseCount('user_answers', 3);
        $this->assertDatabaseCount('user_ai_dialogues', 2);
    }
}
