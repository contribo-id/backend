<?php

namespace Tests\Feature;

use App\Services\Portfolio\QualityAnalyzer;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/** Golden dataset penanda kualitas (docs/03 §2.3). Label masih draf dan perlu dua reviewer manusia. */
class PrQualityEvalTest extends TestCase
{
    public static function goldenCases(): array
    {
        $cases = [];
        foreach (glob(__DIR__.'/../Fixtures/pr-quality/*.json') as $path) {
            foreach (json_decode(file_get_contents($path), true) as $case) {
                $cases[$case['id']] = [$case];
            }
        }

        return $cases;
    }

    #[DataProvider('goldenCases')]
    public function test_flag_sesuai_golden_dataset(array $case): void
    {
        $flags = (new QualityAnalyzer)->flags($case['files'], $case['linked_issue']);

        $this->assertEqualsCanonicalizing($case['expected_flags'], $flags);
    }
}
