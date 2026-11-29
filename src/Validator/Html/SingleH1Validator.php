<?php
/**
 * AEG Single H1 validator.
 *
 * Executes rule AEG-TECH-001.
 *
 * @package AEG
 * @since   1.0.0-alpha3
 */

declare(strict_types=1);

namespace AEG\Validator\Html;

use AEG\Validator\ValidatorInterface;

/**
 * Validates that the rendered page contains exactly one H1.
 */
final class SingleH1Validator implements ValidatorInterface
{
    /**
     * Returns the Rule ID from the Rule Registry.
     *
     * @return string
     */
    public function getRuleId(): string
    {
        return 'AEG-TECH-001';
    }

    /**
     * Validates the Single H1 condition.
     *
     * @param array<string, mixed> $asset Normalized asset (snake_case keys).
     *
     * @return array{result: string, target: string, evidence: string}
     */
    public function validate(array $asset): array
    {
        $html  = (string) ($asset['html'] ?? '');
        $count = (int) preg_match_all('/<h1[\s>]/i', $html);

        return [
            'result'   => $count === 1 ? 'PASS' : 'FAIL',
            'target'   => 'html',
            'evidence' => sprintf('h1_count=%d', $count),
        ];
    }
}
