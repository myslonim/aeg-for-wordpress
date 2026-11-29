<?php
/**
 * Facts about the article image of a rendered page (alpha28, AEO/GEO item 5
 * step 3) shared by AEG-TECH-025 (image consistency) and AEG-TECH-026
 * (width from 1200 px):
 * - the image of the AEG article / page node (url, declared width / height);
 * - og:image with og:image:width / og:image:height;
 * - the featured image the theme shows for the post itself (<img> with the
 *   wp-post-image class inside <article id="post-{ID}"> or between <main>
 *   and it — never images of other posts);
 * - the real file: an image of this site is read on the server disk
 *   (uploads folder; no HTTP request), an image of another site is only
 *   checked for availability (HEAD, 5 s);
 * - the "same file" key: the file name without the size suffix
 *   (-800x445), -scaled, extension and case — a resized copy or a webp
 *   variant of the same upload is the same image.
 *
 * @package AEG\Validator\Schema
 * @since   1.0.0-alpha28
 */

declare(strict_types=1);

namespace AEG\Validator\Schema;

final class ArticleImageFacts
{
	/** @var array<string, array{exists: bool|null, width: int, height: int}> Files read in this request. */
	private static array $files = [];

	/**
	 * Image of the AEG article / page node.
	 *
	 * @param string $html   Rendered HTML.
	 * @param int    $postId Post ID.
	 * @param string $url    Post URL.
	 *
	 * @return array{url: string, width: int, height: int}|null Null: no AEG node or no image.
	 */
	public static function aegImage(string $html, int $postId, string $url): ?array
	{
		$suffix = '#article-' . $postId;
		foreach (JsonLdExtractor::flattenNodes(JsonLdExtractor::decodeBlocks($html)) as $node) {
			$id = isset($node['@id']) && is_string($node['@id']) ? $node['@id'] : '';
			if ('' === $id
				|| ! (($postId > 0 && str_ends_with($id, $suffix)) || ('' !== $url && $id === $url && isset($node['headline'])))
			) {
				continue;
			}
			$image = $node['image'] ?? null;
			if (is_array($image) && array_is_list($image)) {
				$image = $image[0] ?? null;
			}
			if (is_string($image) && '' !== trim($image)) {
				return [ 'url' => trim($image), 'width' => 0, 'height' => 0 ];
			}
			if (is_array($image)) {
				$src = $image['url'] ?? ($image['contentUrl'] ?? '');
				if (is_string($src) && '' !== trim($src)) {
					return [
						'url'    => trim($src),
						'width'  => (int) ($image['width'] ?? 0),
						'height' => (int) ($image['height'] ?? 0),
					];
				}
			}
			return null;
		}
		return null;
	}

	/**
	 * og:image with its declared size.
	 *
	 * @param string $html Rendered HTML.
	 *
	 * @return array{url: string, width: int, height: int}|null
	 */
	public static function ogImage(string $html): ?array
	{
		$src = self::meta($html, 'og:image');
		if ('' === $src) {
			return null;
		}
		return [
			'url'    => $src,
			'width'  => (int) self::meta($html, 'og:image:width'),
			'height' => (int) self::meta($html, 'og:image:height'),
		];
	}

	/**
	 * Featured image the theme shows for this post (src), or ''.
	 *
	 * @param string $html   Rendered HTML.
	 * @param int    $postId Post ID.
	 *
	 * @return string
	 */
	public static function featuredSrc(string $html, int $postId): string
	{
		if ($postId <= 0 || ! preg_match('/<article\b[^>]*\bid=["\']post-' . $postId . '["\'][^>]*>/i', $html, $match, PREG_OFFSET_CAPTURE)) {
			return '';
		}
		$start = (int) $match[0][1];
		$end   = strlen($html);
		if (preg_match_all('#<(/?)article\b#i', $html, $tags, PREG_OFFSET_CAPTURE, $start)) {
			$depth = 0;
			foreach ($tags[1] as $i => $slash) {
				$depth += '' === $slash[0] ? 1 : -1;
				if (0 === $depth) {
					$end = (int) $tags[0][$i][1];
					break;
				}
			}
		}
		$from = $start;
		if (preg_match_all('/<main\b/i', substr($html, 0, $start), $mains, PREG_OFFSET_CAPTURE) && [] !== $mains[0]) {
			$mainAt = (int) end($mains[0])[1];
			if (false === stripos(substr($html, $mainAt, $start - $mainAt), '</main>')) {
				$from = $mainAt;
			}
		}
		$area = substr($html, $from, $end - $from);
		if (! preg_match('/<img\b[^>]*\bwp-post-image\b[^>]*>/i', $area, $img)) {
			return '';
		}
		foreach ([ 'src', 'data-src', 'data-lazy-src' ] as $attribute) {
			if (preg_match('/\s' . $attribute . '\s*=\s*["\']([^"\']+)["\']/i', $img[0], $src)
				&& ! str_starts_with($src[1], 'data:')
			) {
				return trim(html_entity_decode($src[1], ENT_QUOTES | ENT_HTML5, 'UTF-8'));
			}
		}
		return '';
	}

	/**
	 * The real file: exists (null = not known) and its size (0 = not known).
	 *
	 * @param string $url Image URL.
	 *
	 * @return array{exists: bool|null, width: int, height: int, local: bool}
	 */
	public static function file(string $url): array
	{
		$path = self::localPath($url);
		$key  = $path ?? $url;
		if (! isset(self::$files[$key])) {
			self::$files[$key] = null !== $path ? self::readLocal($path) : self::readRemote($url);
		}
		return self::$files[$key] + [ 'local' => null !== $path ];
	}

	/**
	 * Original of a resized copy of this site that is larger than the copy:
	 * its URL, or '' (not a copy, or no larger original).
	 *
	 * @param string $url Image URL.
	 *
	 * @return string
	 */
	public static function largerOriginal(string $url): string
	{
		if (! preg_match('/^(.*)-(\d+)x(\d+)(\.[a-z0-9]+)(\?.*)?$/i', $url, $m)) {
			return '';
		}
		$original = $m[1] . $m[4];
		$copy     = self::file($url);
		$full     = self::file($original);
		if (true !== $full['exists'] || ! $full['local']) {
			return '';
		}
		$copyWidth = $copy['width'] > 0 ? $copy['width'] : (int) $m[2];
		return $full['width'] > $copyWidth ? $original : '';
	}

	/**
	 * "Same file" key.
	 *
	 * @param string $url Image URL.
	 *
	 * @return string
	 */
	public static function sameFileKey(string $url): string
	{
		$name = (string) preg_replace('/[?#].*$/s', '', $url);
		$name = basename($name);
		$name = (string) preg_replace('/\.(webp|avif)$/i', '', $name);
		$name = (string) preg_replace('/\.[a-z0-9]+$/i', '', $name);
		$name = (string) preg_replace('/-\d+x\d+$/', '', $name);
		$name = (string) preg_replace('/-scaled$/', '', $name);
		return strtolower(rawurldecode($name));
	}

	/**
	 * File name for the report.
	 *
	 * @param string $url Image URL.
	 *
	 * @return string
	 */
	public static function name(string $url): string
	{
		return rawurldecode(basename((string) preg_replace('/[?#].*$/s', '', $url)));
	}

	/**
	 * Path in the uploads folder of this site, or null.
	 *
	 * @param string $url Image URL.
	 *
	 * @return string|null
	 */
	private static function localPath(string $url): ?string
	{
		if (! function_exists('wp_get_upload_dir')) {
			return null;
		}
		$uploads = wp_get_upload_dir();
		$baseUrl = (string) ($uploads['baseurl'] ?? '');
		$baseDir = (string) ($uploads['basedir'] ?? '');
		if ('' === $baseUrl || '' === $baseDir) {
			return null;
		}
		// Compared without scheme and www: http / https copies of the same address.
		$strip  = static fn (string $u): string => (string) preg_replace('#^(?:https?:)?//(?:www\.)?#i', '', $u);
		$image  = $strip((string) preg_replace('/[?#].*$/s', '', $url));
		$prefix = rtrim($strip($baseUrl), '/') . '/';
		if (strlen($image) <= strlen($prefix) || 0 !== strncasecmp($image, $prefix, strlen($prefix))) {
			return null;
		}
		$tail = substr($image, strlen($prefix));
		if ('' === $tail || str_contains($tail, '..')) {
			return null;
		}
		return rtrim($baseDir, '/\\') . '/' . rawurldecode($tail);
	}

	/**
	 * @param string $path File path.
	 *
	 * @return array{exists: bool|null, width: int, height: int}
	 */
	private static function readLocal(string $path): array
	{
		if (! is_file($path)) {
			return [ 'exists' => false, 'width' => 0, 'height' => 0 ];
		}
		$size = function_exists('wp_getimagesize') ? wp_getimagesize($path) : @getimagesize($path);
		return [
			'exists' => true,
			'width'  => is_array($size) ? (int) $size[0] : 0,
			'height' => is_array($size) ? (int) $size[1] : 0,
		];
	}

	/**
	 * @param string $url Image URL of another site.
	 *
	 * @return array{exists: bool|null, width: int, height: int}
	 */
	private static function readRemote(string $url): array
	{
		if (! function_exists('wp_safe_remote_head') || ! preg_match('#^https?://#i', $url)) {
			return [ 'exists' => null, 'width' => 0, 'height' => 0 ];
		}
		$response = wp_safe_remote_head($url, [ 'timeout' => 5, 'redirection' => 3 ]);
		if (is_wp_error($response)) {
			return [ 'exists' => null, 'width' => 0, 'height' => 0 ]; // network trouble is not the editor's
		}
		$code = (int) wp_remote_retrieve_response_code($response);
		return [ 'exists' => $code >= 200 && $code < 400 ? true : ($code >= 400 ? false : null), 'width' => 0, 'height' => 0 ];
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
}
