<?php
/**
 * AEG Repair preview / confirmation page (presentation only; M10.4.3).
 *
 * Variables provided by RepairActionHandler::handlePreview():
 *   \AEG\Repair\RepairInstruction $instruction
 *   int                           $postId
 *   string                        $nonce
 *   string                        $cancelUrl   Return URL (report).
 *   string                        $redirectTo  Carried into apply form.
 *
 * noop-guard (M10.4.3-UI): when the strategy preview carries the
 * aeg-repair-noop marker (nothing to change), the Confirm button is
 * hidden — a noop apply must not be confirmable. The apply form also
 * carries redirect_to so the post-apply PRG redirect returns to the
 * validator report (toast visible) instead of the Dashboard fallback.
 *
 * IMPORTANT: executes in the GLOBAL namespace: every class reference
 * MUST be fully qualified.
 *
 * @package AEG
 * @since   1.0.0-alpha15
 */

defined( 'ABSPATH' ) || exit;

$noop = str_contains( $instruction->preview, 'aeg-repair-noop' );

echo '<div class="wrap">';
echo '<h1 class="wp-heading-inline">' . esc_html__( 'AEG Repair preview', 'aeg-ai-entity-graph' ) . '</h1>';
echo '<hr class="wp-header-end">';

echo '<p><code>' . esc_html( $instruction->ruleId ) . '</code> — '
	. esc_html( ucfirst( $instruction->repairClass ) ) . '</p>';

if ( '' !== $instruction->description ) {
	echo '<p>' . esc_html( $instruction->description ) . '</p>';
}

echo '<div class="card" style="max-width:680px;padding:12px 16px;">';
echo wp_kses_post( $instruction->preview );
echo '</div>';

if ( ! $noop ) {
	echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">';
	echo '<input type="hidden" name="action" value="' . esc_attr( \AEG\Admin\RepairActionHandler::ACTION ) . '" />';
	echo '<input type="hidden" name="rule_id" value="' . esc_attr( $instruction->ruleId ) . '" />';
	echo '<input type="hidden" name="post_id" value="' . esc_attr( (string) $postId ) . '" />';
	echo '<input type="hidden" name="redirect_to" value="' . esc_attr( $redirectTo ) . '" />';
	echo '<input type="hidden" name="aeg_repair_nonce" value="' . esc_attr( $nonce ) . '" />';
	submit_button( __( 'Confirm and apply', 'aeg-ai-entity-graph' ), 'primary', 'submit', false );
	echo '</form>';
}

echo '<p><a href="' . esc_url( $cancelUrl ) . '">' . esc_html__( 'Cancel', 'aeg-ai-entity-graph' ) . '</a></p>';
echo '</div>';