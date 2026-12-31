<?php

namespace Tests\Unit\Services;

use App\Services\ExamDataService;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

class ExamDataServiceTest extends TestCase
{
    public static function blankAnswers(): array
    {
        return [[''], [null], [" \t\n "], ['　']];
    }

    #[Test]
    #[DataProvider('blankAnswers')]
    public function 空の答案は設問番号と未回答の表記を残す(?string $answer): void
    {
        $text = (new ExamDataService)->convertUserAnswerToText([
            ['questionCode' => '2_0_0', 'userText' => $answer],
        ], []);

        $this->assertSame('[questionCode:2_0_0]設問2 未回答', trim($text));
    }

    #[Test]
    public function 文字列のゼロを有効な答案として設問ラベルとともに出力する(): void
    {
        $text = (new ExamDataService)->convertUserAnswerToText([
            ['questionCode' => '1_2_1', 'userText' => '0'],
        ], [
            ['questionCode' => '1_2_1', 'options' => [['label' => '空欄A']]],
        ]);

        $this->assertSame('[questionCode:1_2_1]設問1 (2) 空欄A0', trim($text));
    }

    #[Test]
    public function 単一ラベルは対応する解答欄だけに付け複数選択の答案を保持する(): void
    {
        $text = (new ExamDataService)->convertUserAnswerToText([
            ['questionCode' => '1_2_1', 'userText' => '対策案'],
            ['questionCode' => '1_2_2', 'userText' => 'ア,ウ'],
        ], [
            ['questionCode' => '1_2_2', 'options' => [['label' => '選択肢ア'], ['label' => '選択肢ウ']]],
            ['questionCode' => '1_2_1', 'options' => [['label' => '空欄A']]],
        ]);

        $this->assertSame([
            '[questionCode:1_2_1]設問1 (2) 空欄A対策案',
            '[questionCode:1_2_2]設問1 (2) ア,ウ',
        ], explode(PHP_EOL, trim($text)));
    }
}
