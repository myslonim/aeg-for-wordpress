<?php
/**
 * List of AI bots checked by AEG-AI-400 (alpha29-dev; AEG-RULES v1.14,
 * «Критерии этапа 3»): a data list kept apart from the check, updated
 * without touching the parser. Filter `aeg_ai_bots` adds or changes bots
 * for a site.
 *
 * Purposes:
 * - search — crawlers and fetchers of AI search and answers (the site is
 *   quoted with a link); a search bot closed for the whole site is a
 *   finding (NOTICE);
 * - training — crawlers collecting data for model training; closing them is
 *   the owner's choice, shown as information;
 * - control — not crawlers but tokens allowing or forbidding the use of the
 *   site for training by a search engine's AI (Google-Extended,
 *   Applebot-Extended); shown as information.
 *
 * @package AEG\Audit
 * @since   1.0.0-alpha29
 */

declare(strict_types=1);

namespace AEG\Audit;

final class AiBots
{
	public const SEARCH   = 'search';
	public const TRAINING = 'training';
	public const CONTROL  = 'control';

	/** Version of the list (date of the last review). */
	public const LIST_VERSION = '2026-11-14';

	/** token => [purpose, owner]. */
	private const LIST = [
		// AI search and answers.
		'OAI-SearchBot'     => [ self::SEARCH, 'OpenAI — ChatGPT' ],
		'ChatGPT-User'      => [ self::SEARCH, 'OpenAI — ChatGPT' ],
		'Claude-SearchBot'  => [ self::SEARCH, 'Anthropic — Claude' ],
		'Claude-User'       => [ self::SEARCH, 'Anthropic — Claude' ],
		'PerplexityBot'     => [ self::SEARCH, 'Perplexity' ],
		'Perplexity-User'   => [ self::SEARCH, 'Perplexity' ],
		'DuckAssistBot'     => [ self::SEARCH, 'DuckDuckGo' ],
		'MistralAI-User'    => [ self::SEARCH, 'Mistral — Le Chat' ],
		// Training.
		'GPTBot'            => [ self::TRAINING, 'OpenAI' ],
		'ClaudeBot'         => [ self::TRAINING, 'Anthropic' ],
		'CCBot'             => [ self::TRAINING, 'Common Crawl' ],
		'meta-externalagent' => [ self::TRAINING, 'Meta' ],
		'Bytespider'        => [ self::TRAINING, 'ByteDance' ],
		'Amazonbot'         => [ self::TRAINING, 'Amazon' ],
		'cohere-ai'         => [ self::TRAINING, 'Cohere' ],
		// Control tokens.
		'Google-Extended'   => [ self::CONTROL, 'Google — Gemini' ],
		'Applebot-Extended' => [ self::CONTROL, 'Apple' ],
	];

	/**
	 * The bots: token => {purpose, owner}.
	 *
	 * @return array<string, array{purpose: string, owner: string}>
	 */
	public static function all(): array
	{
		$out = [];
		foreach (self::LIST as $token => [ $purpose, $owner ]) {
			$out[$token] = [ 'purpose' => $purpose, 'owner' => $owner ];
		}

		if (function_exists('apply_filters')) {
			/**
			 * Filters the AI bots checked in robots.txt (AEG-AI-400).
			 *
			 * @param array<string, array{purpose: string, owner: string}> $out Bots: token => purpose (search | training | control), owner.
			 */
			$filtered = apply_filters('aeg_ai_bots', $out);
			if (is_array($filtered)) {
				$clean = [];
				foreach ($filtered as $token => $bot) {
					$purpose = is_array($bot) ? (string) ($bot['purpose'] ?? '') : '';
					if (is_string($token) && '' !== trim($token) && in_array($purpose, [ self::SEARCH, self::TRAINING, self::CONTROL ], true)) {
						$clean[trim($token)] = [ 'purpose' => $purpose, 'owner' => (string) ($bot['owner'] ?? '') ];
					}
				}
				$out = $clean;
			}
		}

		return $out;
	}
}
