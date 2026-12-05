<?php
/**
 * TECH-011 Heading hierarchy assisted repair (M10.4.3, rev 2).
 *
 * Conservative remap: heading skips (Hj > Hi + 1) are lowered to
 * Hi + 1; reverse transitions untouched; only wp_posts.post_content
 * is modified (theme/widget headings are out of scope).
 *
 * rev 2 fix (first-heading check): the first heading in post_content
 * MUST be H2 (H1 is rendered by the theme from the post title field).
 * If the first heading is H3/H4/H5/H6, it is remapped to H2. This
 * aligns the repair strategy with HeadingHierarchyValidator rev 4,
 * which flags "first heading in content is hN (expected h2)" as FAIL.
 * Without this fix the validator flagged the defect but the strategy
 * reported "No repair needed" — a scope mismatch between flag and fix.
 *
 * Rollback safety gate: the repair refuses to run unless WordPress
 * revisions are enabled (wp_revisions_enabled / WP_POST_REVISIONS),
 * so every apply is reversible from the Revisions UI.
 *
 * noop-marker (M10.4.3-UI): every guard branch that yields nothing to
 * change carries class="aeg-repair-noop" so the preview template hides
 * the Confirm button (a noop apply must not be confirmable).
 *
 * @package AEG\Repair\Strategies
 * @since   1.0.0-alpha15
 */

declare(strict_types=1);

namespace AEG\Repair\Strategies;

use AEG\Repair\RepairInstruction;
use AEG\Support\Logger;

final class HeadingHierarchyStrategy extends AssistedStrategy
{
	public function supports(string $ruleId): bool
	{
		return 'AEG-TECH-011' === $ruleId;
	}

	protected function buildPreview(array $diagnostic, array $context): string
	{
		$post = get_post((int) ($context['post_id'] ?? 0));
		if (null === $post) {
			return '<em class="aeg-repair-noop">' . esc_html__('Preview unavailable: post not found.', 'aeg-ai-entity-graph') . '</em>';
		}

		if (! $this->revisionsEnabled($post)) {
			return '<em class="aeg-repair-noop">' . esc_html__('Rollback safety missing: enable WP_POST_REVISIONS to allow this repair.', 'aeg-ai-entity-graph') . '</em>';
		}

		$plan = $this->buildPlan((string) $post->post_content);
		if ([] === $plan['changes']) {
			return '<em class="aeg-repair-noop">' . esc_html__('No repair needed: heading hierarchy already valid.', 'aeg-ai-entity-graph') . '</em>';
		}

		$html = '<p>' . esc_html__( 'Proposed changes (post_content only):', 'aeg-ai-entity-graph' ) . '</p><ul>';
		foreach ( $plan['changes'] as $change ) {
			$html .= '<li>' . esc_html(
				sprintf(
					/* translators: 1: heading index, 2: from level, 3: to level, 4: excerpt. */
					__( 'heading #%1$d: h%2$d → h%3$d — "%4$s"', 'aeg-ai-entity-graph' ),
					$change['index'],
					$change['from'],
					$change['to'],
					$change['excerpt']
				)
			) . '</li>';
		}
		$html .= '</ul><p>' . esc_html__( 'Rollback: WordPress Revisions UI.', 'aeg-ai-entity-graph' ) . '</p>';

		return $html;
	}

	protected function doApply(RepairInstruction $instruction): array
	{
		$postId = (int) $instruction->postId;
		$post   = get_post( $postId );
		if ( null === $post ) {
			throw new \RuntimeException( 'Post not found: ' . $postId ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- internal message, never echoed raw: shown only through esc_html() in the admin screens and the log.
		}

		if ( ! $this->revisionsEnabled( $post ) ) {
			throw new \RuntimeException( 'Revisions disabled: enable WP_POST_REVISIONS for rollback safety.' );
		}

		$plan = $this->buildPlan( (string) $post->post_content );
		if ( [] === $plan['changes'] ) {
			return [ 'changed' => 0, 'note' => 'hierarchy already valid' ];
		}

		$result = wp_update_post(
			[
				'ID'           => $postId,
				'post_content' => $plan['content'],
			],
			true
		);
		if ( is_wp_error( $result ) ) {
			throw new \RuntimeException( 'wp_update_post failed: ' . $result->get_error_message() ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- internal message, never echoed raw: shown only through esc_html() in the admin screens and the log.
		}

		Logger::info(
			'Heading hierarchy repair applied.',
			[
				'context' => 'repair_engine',
				'rule_id' => $instruction->ruleId,
				'post_id' => $postId,
				'changes' => count( $plan['changes'] ),
			]
		);

		return [
			'changed' => count( $plan['changes'] ),
			'map'     => array_map(
				static function ( array $change ): string {
					return $change['from'] . '->' . $change['to'];
				},
				$plan['changes']
			),
		];
	}

	/**
	 * Build the conservative remap plan for heading tags.
	 *
	 * Walks opening/closing heading tokens in document order; opening
	 * sequence is normalized so:
	 *  - the first heading MUST be H2 (H1 is rendered by the theme);
	 *  - each subsequent level deepens by at most one
	 *    (newLevel = min(level, adjustedPrev + 1));
	 *  - reverse transitions (e.g. H4 → H2) are allowed.
	 * Closing tags are rewritten via a stack so nesting stays consistent.
	 *
	 * @param string $content Raw post content.
	 *
	 * @return array{changes: array<int, array{index: int, from: int, to: int, excerpt: string}>, content: string}
	 */
	private function buildPlan( string $content ): array {
		$changes = [];
		if ( ! preg_match_all( '/<\/?h([1-6])\b[^>]*>/i', $content, $matches, PREG_OFFSET_CAPTURE ) ) {
			return [ 'changes' => [], 'content' => $content ];
		}

		$stack        = [];
		$adjustedPrev = null;
		$occurrence   = 0;
		$rebuilt      = '';
		$cursor       = 0;

		foreach ( $matches[0] as $position => $tokenMatch ) {
			$token   = $tokenMatch[0];
			$offset  = $tokenMatch[1];
			$level   = (int) $matches[1][ $position ][0];
			$isClose = ( isset( $token[1] ) && '/' === $token[1] );

			$rebuilt .= substr( $content, $cursor, $offset - $cursor );

			if ( ! $isClose ) {
				$occurrence++;

				/*
				 * rev 2: first heading in post_content MUST be H2
				 * (H1 is rendered by the theme from the post title field).
				 * H1 is also allowed as a rare edge case (manual override).
				 */
				if ( null === $adjustedPrev && $level !== 2 && $level !== 1 ) {
					$newLevel = 2;
				} else {
					$newLevel = ( null === $adjustedPrev || $level <= $adjustedPrev + 1 )
						? $level
						: $adjustedPrev + 1;
				}

				if ( $newLevel !== $level ) {
					$changes[] = [
						'index'   => $occurrence,
						'from'    => $level,
						'to'      => $newLevel,
						'excerpt' => $this->excerptAfter( $content, $offset + strlen( $token ) ),
					];
					$rebuilt  .= '<h' . $newLevel . substr( $token, 2 + strlen( (string) $level ) );
				} else {
					$rebuilt .= $token;
				}

				$adjustedPrev = $newLevel;
				$stack[]      = $newLevel;
			} else {
				$popped   = [] !== $stack ? array_pop( $stack ) : $level;
				$rebuilt .= ( $popped !== $level ) ? '</h' . $popped . '>' : $token;
			}

			$cursor = $offset + strlen( $token );
		}

		$rebuilt .= substr( $content, $cursor );

		return [ 'changes' => $changes, 'content' => $rebuilt ];
	}

	/**
	 * Short human-readable excerpt of heading inner text.
	 *
	 * @param string $content Raw post content.
	 * @param int    $start   Offset right after the opening tag.
	 *
	 * @return string
	 */
	private function excerptAfter( string $content, int $start ): string {
		$chunk = substr( $content, $start, 120 );
		$chunk = (string) preg_replace( '/<\/h[1-6]\s*>.*/is', '', $chunk );
		$chunk = trim( wp_strip_all_tags( $chunk ) );

		return mb_substr( $chunk, 0, 60, 'UTF-8' );
	}

	/**
	 * Whether WordPress revisions are enabled for the post.
	 *
	 * @param \WP_Post $post Post object.
	 *
	 * @return bool
	 */
	private function revisionsEnabled( \WP_Post $post ): bool {
		if ( function_exists( 'wp_revisions_enabled' ) ) {
			return (bool) wp_revisions_enabled( $post );
		}

		return (bool) ( defined( 'WP_POST_REVISIONS' ) && WP_POST_REVISIONS );
	}
}