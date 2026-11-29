<?php
/**
 * AEG Rule Definition (value object of the machine-readable Registry).
 *
 * Immutable metadata projection of a single AEG-RULES.md entry,
 * including the Dimension field (Scoring Engine metric, SPEC §5.1).
 * The registry is a RUNTIME PROJECTION of AEG-RULES.md (governance
 * source); divergence between the two is a defect (parity contract).
 *
 * @package AEG\Validator
 * @since   1.0.0-alpha11
 */

declare(strict_types=1);

namespace AEG\Validator;

final class RuleDefinition
{
    /**
     * @param string $ruleId        Rule ID (AEG-{DOMAIN}-{NNN}).
     * @param string $domain        Domain (TECH, SEO, GRAPH, SCHEMA, AGENT, …).
     * @param string $dimension     Scoring Engine dimension (SPEC §5.1).
     * @param string $title         Human-readable name (AEG-RULES Name).
     * @param string $severity      ERROR | WARNING | NOTICE (AEG-RULES Severity).
     * @param string $status        draft | active | deprecated (AEG-RULES Status).
     * @param string $implementedBy FQCN of the executor class, or 'pending'
     *                              when Implemented: No in AEG-RULES.
     */
    public function __construct(
    	public readonly string $ruleId,
    	public readonly string $domain,
    	public readonly string $dimension,
    	public readonly string $name,
    	public readonly string $severity,
    	public readonly string $status,
    	public readonly string $implementedBy,
    	public readonly string $repairClass = 'manual',
    	public readonly string $repairAction = ''
    ) {
    }
} 