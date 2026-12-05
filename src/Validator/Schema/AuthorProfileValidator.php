<?php
/**
 * AEG-TECH-024 author profile validator (alpha28, AEO/GEO item 5 step 2;
 * AEG-RULES v1.12 — owner decision 2026-11-13).
 *
 * The author node of the AEG markup is built from the WordPress profile of
 * the post author (GraphBuilder: display name, author page, biography →
 * Person description). The profile must therefore carry:
 * - a biography (field "Biographical Info"; Instruction Schema.org v2.3.9:
 *   "the author profile contains a factual biography") — without it the
 *   author has no description in the markup;
 * - a display name that is not the login (a login like "admin" or
 *   "ivanov82" as the author name of every article).
 * The login itself is never written to the report. The author page address
 * (/author/{login}/) is not checked: a task of a security plugin, not AEG
 * (owner decision 2026-11-13).
 *
 * NOT_APPLICABLE: no post or no author.
 *
 * Severity NOTICE (registry; Quality score unchanged); repair: manual.
 *
 * @package AEG\Validator\Schema
 * @since   1.0.0-alpha28
 */

declare(strict_types=1);

namespace AEG\Validator\Schema;

use AEG\Validator\ValidatorInterface;

final class AuthorProfileValidator implements ValidatorInterface
{
	/**
	 * @return string
	 */
	public function getRuleId(): string
	{
		return 'AEG-TECH-024';
	}

	/**
	 * @param array<string, mixed> $asset Information asset (post_id).
	 *
	 * @return array{result: string, target: string, evidence: string}
	 */
	public function validate(array $asset): array
	{
		$postId = (int) ($asset['post_id'] ?? 0);
		$post   = $postId > 0 && function_exists('get_post') ? get_post($postId) : null;

		if (! $post instanceof \WP_Post) {
			return self::result('NOT_APPLICABLE', __('post not available', 'aeg-ai-entity-graph'));
		}

		$authorId = (int) $post->post_author;
		$user     = $authorId > 0 && function_exists('get_userdata') ? get_userdata($authorId) : false;

		if (! $user instanceof \WP_User) {
			return self::result('NOT_APPLICABLE', __('the post has no author', 'aeg-ai-entity-graph'));
		}

		$name     = trim((string) $user->display_name);
		$login    = trim((string) $user->user_login);
		$bio      = trim(wp_strip_all_tags((string) get_the_author_meta('description', $authorId)));
		$problems = [];

		$nameIsLogin = '' === $name
			|| ('' !== $login && mb_strtolower($name, 'UTF-8') === mb_strtolower($login, 'UTF-8'));

		if ($nameIsLogin) {
			$problems[] = __('the display name is the login — set “First Last” (Users → Profile → “Display name publicly as”)', 'aeg-ai-entity-graph');
		}

		if ('' === $bio) {
			$problems[] = __('the biography is empty (Users → Profile → “Biographical Info”): without it the author has no description in the markup', 'aeg-ai-entity-graph');
		}

		// The login is never shown: an author whose name is the login is named by number.
		$label = $nameIsLogin ? sprintf('№ %d', $authorId) : sprintf('«%s»', $name);

		if ($problems !== []) {
			return self::result(
				'FAIL',
				sprintf(/* translators: %s / %d: values filled in by the check, in this order. */ __('Author profile %1$s: %2$s', 'aeg-ai-entity-graph'), $label, implode('; ', $problems))
			);
		}

		return self::result(
			'PASS',
			sprintf(/* translators: %s / %d: values filled in by the check, in this order. */ __('Author profile %1$s: name and biography (%2$d chars) are filled in', 'aeg-ai-entity-graph'), $label, mb_strlen($bio, 'UTF-8'))
		);
	}

	/**
	 * @param string $result   PASS | FAIL | NOT_APPLICABLE.
	 * @param string $evidence Evidence.
	 *
	 * @return array{result: string, target: string, evidence: string}
	 */
	private static function result(string $result, string $evidence): array
	{
		return [
			'result'   => $result,
			'target'   => 'author',
			'evidence' => $evidence,
		];
	}
}
