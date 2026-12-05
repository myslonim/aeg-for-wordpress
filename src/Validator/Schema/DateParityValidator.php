<?php
/**
 * AEG-TECH-023 dates agree validator (alpha28, AEO/GEO item 5 step 1;
 * AEG-RULES v1.12 — owner decision 2026-11-13).
 *
 * The publication and modification dates of the AEG article node must be
 * the same moment in every other source of the page:
 * - meta article:published_time / article:modified_time / og:updated_time
 *   (SEO plugins);
 * - the date the theme shows: <time datetime> of the post itself — inside
 *   <article id="post-{ID}"> or, for themes that print the title above it
 *   (Kadence), between <main> and that article; dates of other posts
 *   (header ticker, sidebar, related posts) are never read. itemprop
 *   datePublished / dateModified decides the kind; otherwise the class
 *   published / updated; a tag with both classes and no itemprop (themes
 *   based on _s when the post was not modified) may match either date;
 * - datePublished / dateModified of article nodes (Article family) and of
 *   the page node (WebPage family, same URL) in the other JSON-LD blocks
 *   (SEO plugin, theme, hand-written).
 * A moment, not a notation: +03:00 and +00:00 of the same moment agree;
 * tolerance 60 seconds; a date without time is compared by calendar day
 * in the site time zone. The modification date must not be earlier than
 * the publication date (AEG node and every source).
 *
 * NOT_APPLICABLE: no HTML, no AEG article / page node or no date in it, or
 * no other date source on the page.
 *
 * Severity WARNING (registry); repair: manual.
 *
 * @package AEG\Validator\Schema
 * @since   1.0.0-alpha28
 */

declare(strict_types=1);

namespace AEG\Validator\Schema;

use AEG\Validator\ValidatorInterface;

final class DateParityValidator implements ValidatorInterface
{
	/** Allowed difference, seconds. */
	private const TOLERANCE = 60;

	/** Article family (schema.org Article and its subtypes). */
	private const ARTICLE_TYPES = [
		'Article', 'NewsArticle', 'BlogPosting', 'TechArticle', 'ScholarlyArticle', 'Report',
		'SatiricalArticle', 'LiveBlogPosting', 'SocialMediaPosting', 'DiscussionForumPosting',
		'AnalysisNewsArticle', 'AskPublicNewsArticle', 'BackgroundNewsArticle', 'OpinionNewsArticle',
		'ReportageNewsArticle', 'ReviewNewsArticle', 'AdvertiserContentArticle', 'MedicalScholarlyArticle',
	];

	/** WebPage family. */
	private const PAGE_TYPES = [
		'WebPage', 'AboutPage', 'ContactPage', 'CollectionPage', 'ItemPage', 'ProfilePage',
		'QAPage', 'FAQPage', 'MedicalWebPage', 'RealEstateListing', 'SearchResultsPage', 'CheckoutPage',
	];

	/**
	 * @return string
	 */
	public function getRuleId(): string
	{
		return 'AEG-TECH-023';
	}

	/**
	 * @param array<string, mixed> $asset Information asset (html, post_id, url).
	 *
	 * @return array{result: string, target: string, evidence: string}
	 */
	public function validate(array $asset): array
	{
		$html = (string) ($asset['html'] ?? '');
		if ($html === '') {
			return self::result('NOT_APPLICABLE', __('rendered HTML not available', 'aeg-ai-entity-graph'));
		}

		$postId = (int) ($asset['post_id'] ?? 0);
		$url    = (string) ($asset['url'] ?? '');
		$blocks = self::blocks($html);

		[ $baseIndex, $base ] = self::baseNode($blocks, $postId, $url);
		if (null === $base) {
			return self::result('NOT_APPLICABLE', __('AEG article / page node not found in JSON-LD', 'aeg-ai-entity-graph'));
		}

		$published = self::moment($base['datePublished'] ?? null);
		if (null === $published) {
			return self::result('NOT_APPLICABLE', __('AEG article node has no datePublished', 'aeg-ai-entity-graph'));
		}
		$modified = self::moment($base['dateModified'] ?? null);

		$problems = [];
		$checked  = [];

		if (null !== $modified && $modified['time'] + self::TOLERANCE < $published['time']) {
			$problems[] = __('in the AEG markup the modification date is earlier than the publication date', 'aeg-ai-entity-graph');
		}

		foreach (self::sources($html, $blocks, $baseIndex, $postId, $url) as $source) {
			$checked[$source['label']] = true;
			$problem = self::compare($source, $published, $modified);
			if (null !== $problem) {
				$problems[] = $problem;
			}
		}

		if ($checked === [] && $problems === []) {
			return self::result('NOT_APPLICABLE', __('apart from the AEG markup, the page has no dates', 'aeg-ai-entity-graph'));
		}

		if ($problems !== []) {
			return self::result(
				'FAIL',
				sprintf(
					/* translators: %s / %d: values filled in by the check, in this order. */ __('Dates differ from the AEG markup (publication %1$s%2$s, site time): %3$s', 'aeg-ai-entity-graph'),
					self::local($published['time']),
					null !== $modified ? __(', modification ', 'aeg-ai-entity-graph') . self::local($modified['time']) : '',
					implode('; ', array_unique($problems))
				)
			);
		}

		return self::result(
			'PASS',
			sprintf(/* translators: %s / %d: values filled in by the check, in this order. */ __('Dates match the AEG markup: %s', 'aeg-ai-entity-graph'), implode(', ', array_keys($checked)))
		);
	}

	/**
	 * Compare one source with the AEG dates.
	 *
	 * @param array{label: string, kind: string, value: string} $source    Source (kind: published | modified | either).
	 * @param array{time: int, day: bool}                       $published AEG publication moment.
	 * @param array{time: int, day: bool}|null                  $modified  AEG modification moment.
	 *
	 * @return string|null Problem, null when it agrees (or cannot be read).
	 */
	private static function compare(array $source, array $published, ?array $modified): ?string
	{
		$moment = self::moment($source['value']);
		if (null === $moment) {
			return null; // not a date: other rules (TECH-009) judge the format
		}

		$targets = match ($source['kind']) {
			'published' => [ __('publication', 'aeg-ai-entity-graph') => $published ],
			'modified'  => null !== $modified ? [ __('modification', 'aeg-ai-entity-graph') => $modified ] : [],
			default     => array_filter([ __('publication', 'aeg-ai-entity-graph') => $published, __('modification', 'aeg-ai-entity-graph') => $modified ]),
		};
		if ($targets === []) {
			return null;
		}

		$best = null;
		foreach ($targets as $what => $target) {
			$diff = self::difference($moment, $target);
			if (0 === $diff) {
				return null;
			}
			if (null === $best || abs($diff) < abs($best[1])) {
				$best = [ $what, $diff ];
			}
		}

		[ $what, $diff ] = $best;

		return sprintf(
			'%s — %s %s (%s)',
			$source['label'],
			$what,
			$source['value'],
			self::describe($diff, $moment['day'])
		);
	}

	/**
	 * Difference in seconds (0 within the tolerance / the same day).
	 *
	 * @param array{time: int, day: bool} $a Source moment.
	 * @param array{time: int, day: bool} $b AEG moment.
	 *
	 * @return int Positive: the source is later.
	 */
	private static function difference(array $a, array $b): int
	{
		if ($a['day']) {
			$dayA = strtotime(self::localDay($a['time'], true) . ' 00:00:00 UTC');
			$dayB = strtotime(self::localDay($b['time'], false) . ' 00:00:00 UTC');
			return (false === $dayA || false === $dayB) ? 0 : $dayA - $dayB;
		}

		$diff = $a['time'] - $b['time'];

		return abs($diff) <= self::TOLERANCE ? 0 : $diff;
	}

	/**
	 * Human difference: "на 3 ч 57 мин раньше".
	 *
	 * @param int  $diff Seconds (positive: later).
	 * @param bool $day  Date without time.
	 *
	 * @return string
	 */
	private static function describe(int $diff, bool $day): string
	{
		$abs  = abs($diff);
		$side = $diff < 0 ? __('earlier', 'aeg-ai-entity-graph') : __('later', 'aeg-ai-entity-graph');

		if ($day || $abs >= 2 * 86400) {
			$text = sprintf(/* translators: %s / %d: values filled in by the check, in this order. */ __('%d d.', 'aeg-ai-entity-graph'), (int) round($abs / 86400));
		} elseif ($abs >= 3600) {
			$text = sprintf(/* translators: %s / %d: values filled in by the check, in this order. */ __('%1$d h %2$d min', 'aeg-ai-entity-graph'), intdiv($abs, 3600), intdiv($abs % 3600, 60));
		} else {
			$text = sprintf(/* translators: %s / %d: values filled in by the check, in this order. */ __('%d min', 'aeg-ai-entity-graph'), max(1, intdiv($abs, 60)));
		}

		return sprintf(/* translators: %s / %d: values filled in by the check, in this order. */ __('%1$s %2$s', 'aeg-ai-entity-graph'), $text, $side);
	}

	/**
	 * Date sources of the page other than the AEG node.
	 *
	 * @param string                                          $html      Rendered HTML.
	 * @param array<int, array{class: string, data: array}>   $blocks    JSON-LD blocks.
	 * @param int                                             $baseIndex Index of the AEG block.
	 * @param int                                             $postId    Post ID.
	 * @param string                                          $url       Post URL.
	 *
	 * @return array<int, array{label: string, kind: string, value: string}>
	 */
	private static function sources(string $html, array $blocks, int $baseIndex, int $postId, string $url): array
	{
		$sources = [];

		foreach ([
			'article:published_time' => 'published',
			'article:modified_time'  => 'modified',
			'og:updated_time'        => 'modified',
		] as $property => $kind) {
			$value = self::meta($html, $property);
			if ('' !== $value) {
				$sources[] = [ 'label' => __('meta tag ', 'aeg-ai-entity-graph') . $property, 'kind' => $kind, 'value' => $value ];
			}
		}

		foreach (self::themeTimes($html, $postId) as $time) {
			$sources[] = [ 'label' => __('date in the theme (<time>)', 'aeg-ai-entity-graph'), 'kind' => $time['kind'], 'value' => $time['value'] ];
		}

		$pageUrl = self::normalizeUrl($url);
		foreach ($blocks as $index => $block) {
			if ($index === $baseIndex) {
				continue;
			}
			$owner = self::owner($block);
			foreach (JsonLdExtractor::flattenNodes([ $block['data'] ]) as $node) {
				$types   = JsonLdExtractor::typesOf($node);
				$article = array_intersect($types, self::ARTICLE_TYPES) !== [];
				$page    = array_intersect($types, self::PAGE_TYPES) !== [];
				if (! $article && ! $page) {
					continue;
				}
				if (! $article && ! self::isThisPage($node, $pageUrl)) {
					continue; // a WebPage node of another page
				}
				$label = sprintf('%s (%s)', $owner, implode('/', $types));
				foreach ([ 'datePublished' => 'published', 'dateModified' => 'modified' ] as $property => $kind) {
					if (isset($node[$property]) && is_string($node[$property]) && '' !== trim($node[$property])) {
						$sources[] = [ 'label' => $label, 'kind' => $kind, 'value' => trim($node[$property]) ];
					}
				}
			}
		}

		return $sources;
	}

	/**
	 * <time datetime> of the post itself: inside <article id="post-{ID}">
	 * and between <main> and that article (title above the content).
	 *
	 * @param string $html   Rendered HTML.
	 * @param int    $postId Post ID.
	 *
	 * @return array<int, array{kind: string, value: string}>
	 */
	private static function themeTimes(string $html, int $postId): array
	{
		if ($postId <= 0 || ! preg_match('/<article\b[^>]*\bid=["\']post-' . $postId . '["\'][^>]*>/i', $html, $match, PREG_OFFSET_CAPTURE)) {
			return [];
		}

		$start = (int) $match[0][1];
		$end   = self::articleEnd($html, $start);

		// Title above the article (Kadence): from <main> when it opens before the article.
		$from = $start;
		if (preg_match_all('/<main\b/i', substr($html, 0, $start), $mains, PREG_OFFSET_CAPTURE) && [] !== $mains[0]) {
			$mainAt = (int) end($mains[0])[1];
			if (false === stripos(substr($html, $mainAt, $start - $mainAt), '</main>')) {
				$from = $mainAt;
			}
		}

		$area = substr($html, $from, $end - $from);
		if (! preg_match_all('/<time\b[^>]*>/i', $area, $tags)) {
			return [];
		}

		$times = [];
		foreach ($tags[0] as $tag) {
			if (! preg_match('/\sdatetime\s*=\s*["\']([^"\']+)["\']/i', $tag, $dt)) {
				continue;
			}
			$kind = '';
			if (preg_match('/\sitemprop\s*=\s*["\'](datePublished|dateModified)["\']/i', $tag, $prop)) {
				$kind = 'datepublished' === strtolower($prop[1]) ? 'published' : 'modified';
			} elseif (preg_match('/\sclass\s*=\s*["\']([^"\']*)["\']/i', $tag, $class)) {
				$classes   = preg_split('/\s+/', strtolower($class[1])) ?: [];
				$published = in_array('published', $classes, true);
				$updated   = in_array('updated', $classes, true);
				$kind      = $published && $updated ? 'either' : ($published ? 'published' : ($updated ? 'modified' : ''));
			}
			if ('' !== $kind) {
				$times[] = [ 'kind' => $kind, 'value' => trim(html_entity_decode($dt[1], ENT_QUOTES | ENT_HTML5, 'UTF-8')) ];
			}
		}

		return $times;
	}

	/**
	 * Offset after the </article> that closes the article opened at $start
	 * (nested articles counted); end of the document when unclosed.
	 *
	 * @param string $html  HTML.
	 * @param int    $start Offset of the opening tag.
	 *
	 * @return int
	 */
	private static function articleEnd(string $html, int $start): int
	{
		if (! preg_match_all('#<(/?)article\b#i', $html, $tags, PREG_OFFSET_CAPTURE, $start)) {
			return strlen($html);
		}
		$depth = 0;
		foreach ($tags[1] as $i => $slash) {
			$depth += '' === $slash[0] ? 1 : -1;
			if (0 === $depth) {
				return (int) $tags[0][$i][1];
			}
		}
		return strlen($html);
	}

	/**
	 * Content of a meta tag (property or name), '' when absent.
	 *
	 * @param string $html     HTML.
	 * @param string $property Property.
	 *
	 * @return string
	 */
	private static function meta(string $html, string $property): string
	{
		if (! preg_match_all('/<meta\b[^>]*>/i', $html, $tags)) {
			return '';
		}
		foreach ($tags[0] as $tag) {
			if (preg_match('/\s(?:property|name)\s*=\s*["\']' . preg_quote($property, '/') . '["\']/i', $tag)
				&& preg_match('/\scontent\s*=\s*(["\'])(.*?)\1/is', $tag, $content)
			) {
				return trim(html_entity_decode($content[2], ENT_QUOTES | ENT_HTML5, 'UTF-8'));
			}
		}
		return '';
	}

	/**
	 * JSON-LD blocks with the class of their script tag.
	 *
	 * @param string $html Rendered HTML.
	 *
	 * @return array<int, array{class: string, data: array}>
	 */
	private static function blocks(string $html): array
	{
		$blocks = [];
		if (! preg_match_all('#<script([^>]*)type=["\']application/ld\+json["\']([^>]*)>(.*?)</script>#is', $html, $matches, PREG_SET_ORDER)) {
			return $blocks;
		}
		foreach ($matches as $match) {
			$data = json_decode(html_entity_decode($match[3], ENT_QUOTES | ENT_HTML5, 'UTF-8'), true);
			if (! is_array($data)) {
				continue;
			}
			$class = preg_match('/\sclass\s*=\s*["\']([^"\']*)["\']/i', $match[1] . ' ' . $match[2], $c) ? strtolower($c[1]) : '';
			$blocks[] = [ 'class' => $class, 'data' => $data ];
		}
		return $blocks;
	}

	/**
	 * AEG article node (@id …#article-{post_id}) or page node (@id = URL
	 * with a headline) and the index of its block.
	 *
	 * @param array<int, array{class: string, data: array}> $blocks Blocks.
	 * @param int                                           $postId Post ID.
	 * @param string                                        $url    Post URL.
	 *
	 * @return array{0: int, 1: array<string, mixed>|null}
	 */
	private static function baseNode(array $blocks, int $postId, string $url): array
	{
		$suffix = '#article-' . $postId;
		foreach ($blocks as $index => $block) {
			foreach (JsonLdExtractor::flattenNodes([ $block['data'] ]) as $node) {
				$id = isset($node['@id']) && is_string($node['@id']) ? $node['@id'] : '';
				if ('' === $id) {
					continue;
				}
				if (($postId > 0 && str_ends_with($id, $suffix))
					|| ('' !== $url && $id === $url && isset($node['headline']))
				) {
					return [ $index, $node ];
				}
			}
		}
		return [ -1, null ];
	}

	/**
	 * Who printed a block.
	 *
	 * @param array{class: string, data: array} $block Block.
	 *
	 * @return string
	 */
	private static function owner(array $block): string
	{
		$class = $block['class'];
		if (str_contains($class, 'yoast')) {
			return __('Yoast SEO markup', 'aeg-ai-entity-graph');
		}
		if (str_contains($class, 'rank-math')) {
			return __('Rank Math markup', 'aeg-ai-entity-graph');
		}
		if (str_contains($class, 'aioseo')) {
			return __('All in One SEO markup', 'aeg-ai-entity-graph');
		}
		$json = (string) wp_json_encode($block['data']);
		if (str_contains($json, '\/#\/schema\/') || str_contains($json, '/#/schema/')) {
			return __('Yoast SEO markup', 'aeg-ai-entity-graph');
		}
		if (str_contains($json, '#richSnippet')) {
			return __('Rank Math markup', 'aeg-ai-entity-graph');
		}
		return __('another markup block (manual, theme or plugin)', 'aeg-ai-entity-graph');
	}

	/**
	 * Whether a page node describes this page (@id or url without fragment).
	 *
	 * @param array<string, mixed> $node    Node.
	 * @param string               $pageUrl Normalized page URL.
	 *
	 * @return bool
	 */
	private static function isThisPage(array $node, string $pageUrl): bool
	{
		if ('' === $pageUrl) {
			return false;
		}
		foreach ([ 'url', '@id' ] as $key) {
			if (isset($node[$key]) && is_string($node[$key]) && self::normalizeUrl($node[$key]) === $pageUrl) {
				return true;
			}
		}
		return false;
	}

	/**
	 * URL without fragment, query and trailing slash, lower-case host.
	 *
	 * @param string $url URL.
	 *
	 * @return string
	 */
	private static function normalizeUrl(string $url): string
	{
		$url = (string) preg_replace('/[#?].*$/s', '', trim($url));
		$url = (string) preg_replace('#^https?://#i', '', $url);
		return strtolower(rtrim($url, '/'));
	}

	/**
	 * A date: moment and whether it has no time part.
	 *
	 * @param mixed $value Value.
	 *
	 * @return array{time: int, day: bool}|null
	 */
	private static function moment(mixed $value): ?array
	{
		if (! is_string($value) || '' === trim($value)) {
			return null;
		}
		$value = trim($value);
		if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $value)) {
			$time = strtotime($value . ' 12:00:00 UTC');
			return false === $time ? null : [ 'time' => $time, 'day' => true ];
		}
		if (! preg_match('/^\d{4}-\d{2}-\d{2}[T ]\d{2}:\d{2}/', $value)) {
			return null;
		}
		$time = strtotime($value);
		return false === $time ? null : [ 'time' => $time, 'day' => false ];
	}

	/**
	 * Calendar day (Y-m-d): of a date-only value as written, of a moment in
	 * the site time zone.
	 *
	 * @param int  $time    Moment.
	 * @param bool $written Date-only value (noon UTC of that day).
	 *
	 * @return string
	 */
	private static function localDay(int $time, bool $written): string
	{
		if ($written || ! function_exists('wp_date')) {
			return gmdate('Y-m-d', $time);
		}
		return (string) wp_date('Y-m-d', $time);
	}

	/**
	 * Moment in the site time zone for the report.
	 *
	 * @param int $time Moment.
	 *
	 * @return string
	 */
	private static function local(int $time): string
	{
		return function_exists('wp_date') ? (string) wp_date('d.m.Y H:i', $time) : gmdate('d.m.Y H:i', $time) . ' UTC';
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
			'target'   => 'json-ld',
			'evidence' => $evidence,
		];
	}
}
