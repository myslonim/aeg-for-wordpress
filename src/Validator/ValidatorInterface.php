<?php
/**
 * AEG Validator contract.
 *
 * @package AEG
 * @since   1.0.0-alpha3
 */

declare(strict_types=1);

namespace AEG\Validator;

/**
 * Contract for all rule validators.
 *
 * Validators implement only the rule Condition.
 * Diagnostic text, severity and repairs are assembled
 * by the engine from the Rule Registry (AEG-RULES.md).
 */
interface ValidatorInterface
{
    /**
     * Returns the Rule ID from the Rule Registry.
     *
     * @return string
     */
    public function getRuleId(): string;

    /**
     * Validates an Information Asset against the rule condition.
     *
     * @param array<string, mixed> $asset Normalized asset (snake_case keys):
     *                                    post_id, url, html.
     *
     * @return array{result: string, target: string, evidence: string}
     *         result: PASS | FAIL | WARN | NOT_APPLICABLE.
     */
    public function validate(array $asset): array;
}
