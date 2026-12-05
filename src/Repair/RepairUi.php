<?php
/**
 * Repair UI helpers for the validator report template (M10.4-UI).
 *
 * M10.4.3 trust chain: assisted rules render a Preview button
 * (two-step confirm), auto rules render Apply (no confirmation by
 * design), manual rules render the instruction text plus contextual
 * deep links (Entity Browser / Edit post) — no Apply button.
 *
 * M10.4.3-hotfix: Entity Browser deep link targets the Entities list
 * slug (aeg-entities); the previous target (aeg-entity) is the hidden
 * Entity Editor page and reproduced "Missing entity identifier". Every
 * repair form carries redirect_to (validator report URL) so the
 * post-action PRG redirect returns to the report even when the HTTP
 * referer is absent or points at the transient admin-post.php preview
 * document. STATUS_SKIPPED renders an info-class toast.
 *
 * @package AEG\Repair
 * @since   1.0.0-alpha14
 */

declare(strict_types=1);

/*
 * Justified exception (SECURITY-AUDIT.md §8): the GET parameters read here only choose what the
 * admin screen shows (tab, filter, page, the notice after a redirect, the start of a run whose
 * AJAX steps check their own nonce). Every change of data is a POST checked with a nonce and
 * current_user_can().
 */
// phpcs:disable WordPress.Security.NonceVerification.Recommended

namespace AEG\Repair;

use AEG\Admin\RepairActionHandler;

final class RepairUi
{
	/**
	 * Render the repair column content for a single diagnostic row.
	 *
	 * @param array<string, mixed> $diagnostic Diagnostic record.
	 * @param int                  $postId     Post ID.
	 *
	 * @return string HTML fragment.
	 */
	public static function renderCell( array $diagnostic, int $postId ): string {
		$ruleId = (string) ( $diagnostic['rule_id'] ?? '' );
		if ( '' === $ruleId || 'meta' === $ruleId ) {
			return '—';
		}

		$definition = \AEG\Validator\RuleRegistry::get( $ruleId );
		if ( null === $definition ) {
			return '—';
		}

		$repairClass = (string) ( $definition->repairClass ?? 'manual' );
		$badge       = '<span class="aeg-repair-badge aeg-repair-' . esc_attr( $repairClass ) . '">'
			. esc_html( ucfirst( $repairClass ) ) . '</span>';

		/* Manual class: instruction + deep links, no Apply button. */
		if ( 'manual' === $repairClass ) {
			$instruction = '' !== (string) $definition->repairAction
				? '<div class="aeg-repair-action">' . esc_html( (string) $definition->repairAction ) . '</div>'
				: '';

			$links  = [];
			$domain = (string) $definition->domain;
			if ( in_array( $domain, [ 'SCHEMA', 'GRAPH' ], true ) ) {
				$links[] = '<a href="' . esc_url( admin_url( 'admin.php?page=aeg-entities' ) ) . '">'
					. esc_html__( 'Entity Browser', 'aeg-ai-entity-graph' ) . '</a>';
			}
			$editLink = get_edit_post_link( $postId );
			if ( $editLink ) {
				$links[] = '<a href="' . esc_url( (string) $editLink ) . '">'
					. esc_html__( 'Edit post', 'aeg-ai-entity-graph' ) . '</a>';
			}

			return $badge . $instruction
				. ( [] !== $links ? '<div>' . implode( ' | ', $links ) . '</div>' : '' );
		}

		/* Assisted: two-step (Preview → Confirm). Auto: direct Apply. */
		$isAssisted = ( 'assisted' === $repairClass );
		$action     = $isAssisted
			? RepairActionHandler::ACTION_PREVIEW
			: RepairActionHandler::ACTION;
		$label      = $isAssisted
			? __( 'Preview', 'aeg-ai-entity-graph' )
			: __( 'Apply', 'aeg-ai-entity-graph' );

		$nonce = wp_create_nonce( 'aeg_repair_' . $ruleId . '_' . $postId );
		$form  = sprintf(
			'<form method="post" action="%s" class="aeg-repair-form">'
			. '<input type="hidden" name="action" value="%s" />'
			. '<input type="hidden" name="rule_id" value="%s" />'
			. '<input type="hidden" name="post_id" value="%d" />'
			. '<input type="hidden" name="aeg_repair_nonce" value="%s" />'
			. '<input type="hidden" name="redirect_to" value="%s" />'
			. '<button type="submit" class="button button-small">%s</button>'
			. '</form>',
			esc_url( admin_url( 'admin-post.php' ) ),
			esc_attr( $action ),
			esc_attr( $ruleId ),
			$postId,
			esc_attr( $nonce ),
			esc_attr( \AEG\Admin\ValidatorReportPage::reportUrl( $postId ) ),
			esc_html( $label )
		);

		return $badge . ' ' . $form;
	}

	/**
	 * Render a toast / notice after repair redirect.
	 *
	 * @return string HTML fragment or empty string.
	 */
	public static function renderNotice(): string {
		if ( ! isset( $_GET['aeg_repair'] ) ) {
			return '';
		}
		$status  = sanitize_text_field( wp_unslash( (string) $_GET['aeg_repair'] ) );
		$message = isset( $_GET['aeg_repair_message'] )
			? sanitize_text_field( rawurldecode( wp_unslash( (string) $_GET['aeg_repair_message'] ) ) ) // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- sanitize_text_field() is the outer call; rawurldecode() only undoes the redirect encoding.
			: '';
		$ruleId  = isset( $_GET['aeg_repair_rule'] ) ? sanitize_text_field( wp_unslash( (string) $_GET['aeg_repair_rule'] ) ) : '';

		$class = match ( $status ) {
			RepairResult::STATUS_APPLIED         => 'notice-success',
			RepairResult::STATUS_MANUAL_REQUIRED => 'notice-info',
			RepairResult::STATUS_SKIPPED         => 'notice-info',
			RepairResult::STATUS_FAILED          => 'notice-error',
			default                              => 'notice-warning',
		};

		return sprintf(
			'<div class="notice %s is-dismissible"><p><strong>%s</strong>: %s <code>%s</code></p></div>',
			esc_attr( $class ),
			esc_html__( 'AEG Repair', 'aeg-ai-entity-graph' ),
			esc_html( $message ?: $status ),
			esc_html( $ruleId )
		);
	}
}