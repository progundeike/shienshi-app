<?php

namespace Tests\Unit\Services;

use App\Services\AnswerBuildService;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

class AnswerBuildServiceTest extends TestCase
{
    private function question(string $code, int $sub, string $text): array
    {
        return [
            'questionCode' => $code, 'questionNumber' => 1,
            'subQuestionNumber' => $sub, 'smallQuestionNumber' => 0,
            'type' => 'textarea', 'text' => $text, 'textForAi' => null, 'options' => null,
        ];
    }

    #[Test]
    public function 模範解答の順序が異なっても設問コードで対応付ける(): void
    {
        $prompt = (new AnswerBuildService)->buildQuestionPrompt(
            ['sentence' => '問題本文', 'purpose' => '出題の意図', 'review_comment' => '講評内容'],
            [$this->question('1_1_0', 1, '原因は何か'), $this->question('1_2_0', 2, '対策は何か')],
            [
                ['questionCode' => '1_2_0', 'text' => '対策例'],
                ['questionCode' => '1_1_0', 'text' => '原因例'],
            ],
        );

        foreach (['問題本文', '出題の意図', '講評内容', '原因は何か[模範解答:原因例]', '対策は何か[模範解答:対策例]'] as $part) {
            $this->assertStringContainsString($part, $prompt);
        }
    }

    #[Test]
    public function 補足と解答欄のラベルを含め模範解答の欠落を明示する(): void
    {
        $question = [
            'textForAi' => '同義語も認める',
            'options' => [['label' => '空欄ア', 'value' => 'a']],
        ] + $this->question('1_1_0', 1, '用語を答えよ');
        $prompt = (new AnswerBuildService)->buildQuestionPrompt(
            ['sentence' => '本文', 'purpose' => null, 'review_comment' => null], [$question], [],
        );

        $this->assertStringContainsString('同義語も認める', $prompt);
        $this->assertStringContainsString('用語を答えよ空欄ア', $prompt);
        $this->assertStringContainsString('(模範解答なし)', $prompt);
    }

    #[Test]
    public function 選択肢は解答群に一度ずつ出力し記述式のラベルを残す(): void
    {
        $radio = [
            'type' => 'radio',
            'options' => [['value' => 'ア', 'label' => '許可'], ['value' => 'イ', 'label' => '拒否']],
        ] + $this->question('1_1_0', 1, '正しいものを選べ');
        $input = [
            'options' => [['label' => '空欄A']],
        ] + $this->question('1_2_0', 2, '理由を答えよ');

        $prompt = (new AnswerBuildService)->buildQuestionPrompt(
            ['sentence' => '本文', 'purpose' => null, 'review_comment' => null],
            [$radio, $input],
            [
                ['questionCode' => '1_2_0', 'text' => '理由の例'],
                ['questionCode' => '1_1_0', 'text' => 'ア'],
            ],
        );

        $this->assertSame(1, substr_count($prompt, '許可'));
        $this->assertSame(1, substr_count($prompt, '拒否'));
        $this->assertStringContainsString('正しいものを選べ[解答群:(ア) 許可, (イ) 拒否', $prompt);
        $this->assertStringContainsString('][模範解答:ア]', $prompt);
        $this->assertStringContainsString('理由を答えよ空欄A[模範解答:理由の例]', $prompt);
    }

    #[Test]
    public function ラジオボタンの各記号と選択肢を設問に追加する(): void
    {
        $text = (new AnswerBuildService)->convertQuestionToString([
            'type' => 'radio', 'text' => '正しいものを選べ',
            'options' => [['value' => 'ア', 'label' => '許可'], ['value' => 'イ', 'label' => '拒否']],
        ]);

        $this->assertStringStartsWith('正しいものを選べ', $text);
        $this->assertStringContainsString('(ア) 許可', $text);
        $this->assertStringContainsString('(イ) 拒否', $text);
    }
}
