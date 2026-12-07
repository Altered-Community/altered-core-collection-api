<?php

namespace App\Tests\Unit\Util;

use App\Util\TextSearch;
use PHPUnit\Framework\TestCase;

class TextSearchTest extends TestCase
{
    public function testNormalizesCaseAccentsLigaturesAndApostrophes(): void
    {
        $this->assertSame('elementaire de kelon', TextSearch::normalize('Élémentaire de Kélon'));
        $this->assertSame("vaike, l'energeticienne", TextSearch::normalize("Vaike, l’Énergéticienne"));
        $this->assertSame('coeur de foret', TextSearch::normalize('Cœur de Forêt'));
    }

    public function testMatchesIsCaseAccentAndMultiWordInsensitive(): void
    {
        $this->assertTrue(TextSearch::matches('Martengale', 'mar'));
        $this->assertTrue(TextSearch::matches('Amarok', 'MAR'));
        $this->assertTrue(TextSearch::matches('Élémentaire de Kélon', 'elementaire'));
        $this->assertTrue(TextSearch::matches('Élémentaire de Kélon', 'kelon elem'));
        $this->assertTrue(TextSearch::matches('Dédale', 'dedale'));
        $this->assertFalse(TextSearch::matches('Amarok', 'martengale'));
    }
}
