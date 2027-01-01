<?php

/*
 * Copyright (c) 2026 Lufox Digital GmbH
 * SPDX-License-Identifier: GPL-2.0-or-later
 */

declare(strict_types=1);

namespace Lufox\LfBeEmailConfirm\Tests\Functional;

use DOMDocument;
use DOMElement;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * The German language file belongs to the English one: each label exists in both,
 * translates the current English text and keeps its placeholders.
 */
final class GermanTranslationTest extends TestCase
{
    private const LANGUAGE_DIRECTORY = __DIR__ . '/../../Resources/Private/Language/';

    #[Test]
    public function eachEnglishLabelHasAGermanOneAndViceVersa(): void
    {
        self::assertSame(
            array_keys($this->getLabels('locallang.xlf', 'source')),
            array_keys($this->getLabels('de.locallang.xlf', 'target')),
        );
    }

    #[Test]
    public function noGermanLabelIsEmpty(): void
    {
        self::assertSame([], array_keys($this->getLabels('de.locallang.xlf', 'target'), '', true));
    }

    #[Test]
    public function germanFileRepeatsTheCurrentEnglishTexts(): void
    {
        self::assertSame(
            $this->getLabels('locallang.xlf', 'source'),
            $this->getLabels('de.locallang.xlf', 'source'),
        );
    }

    #[Test]
    public function germanLabelsKeepThePlaceholders(): void
    {
        self::assertSame(
            array_map($this->getPlaceholders(...), $this->getLabels('locallang.xlf', 'source')),
            array_map($this->getPlaceholders(...), $this->getLabels('de.locallang.xlf', 'target')),
        );
    }

    /**
     * @return array<string, string>
     */
    private function getLabels(string $fileName, string $element): array
    {
        $document = new DOMDocument();
        self::assertTrue($document->load(self::LANGUAGE_DIRECTORY . $fileName));
        $labels = [];

        foreach ($document->getElementsByTagName('trans-unit') as $unit) {
            self::assertInstanceOf(DOMElement::class, $unit);
            $id = $unit->getAttribute('id');
            self::assertArrayNotHasKey($id, $labels, 'Duplicate label in ' . $fileName);
            $labels[$id] = trim($unit->getElementsByTagName($element)->item(0)->textContent ?? '');
        }

        self::assertNotSame([], $labels);

        return $labels;
    }

    /**
     * @return list<string>
     */
    private function getPlaceholders(string $label): array
    {
        preg_match_all('/%(?:\d+\$)?[a-z]/', $label, $matches);
        sort($matches[0]);

        return $matches[0];
    }
}
