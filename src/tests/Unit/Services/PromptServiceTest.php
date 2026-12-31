<?php

namespace Tests\Unit\Services;

use App\Services\PromptService;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

class PromptServiceTest extends TestCase
{
    #[Test]
    public function 添削結果には設問コードと三段階の評価とコメントを必須とする(): void
    {
        $schema = (new PromptService)->answerStructuredOutputSchema();
        $this->assertSame(['evaluations'], $schema['required']);
        $this->assertFalse($schema['additionalProperties']);
        $evaluations = $schema['properties']['evaluations'];
        $this->assertSame('array', $evaluations['type']);
        $item = $evaluations['items'];
        $this->assertEqualsCanonicalizing(['questionCode', 'rating', 'comment'], $item['required']);
        $this->assertFalse($item['additionalProperties']);
        $this->assertEqualsCanonicalizing(['◯', '△', '×'], $item['properties']['rating']['enum']);
    }
}
