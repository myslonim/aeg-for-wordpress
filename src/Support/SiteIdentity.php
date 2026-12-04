<?php
/**
 * Site identity: the Organization (publisher) and WebSite data of the
 * site — name, other name, address, logo, profile links (sameAs).
 *
 * Resolution order per field (first non-empty value wins):
 *   1. AEG settings («AEG → Организация сайта», option aeg_site_identity);
 *   2. Yoast SEO site representation when Yoast is active (company name,
 *      logo, social profiles; website name) — the values Yoast prints for
 *      the same @id (#organization, #website), so both blocks agree;
 *   3. WordPress: site title; Customizer logo, or the site icon when the
 *      logo is smaller than 112×112 (Google's minimum for a logo).
 *
 * Consumers: GraphBuilder (publisher / site system nodes — the Schema
 * layer never reads WordPress options, SCHEMA-ENGINE-DESIGN §2.1) and the
 * settings screen (values used when a field is left empty).
 *
 * Cache coherence: the graph and schema projection cache keys include
 * revision(); it is bumped when the AEG settings, the site title, the site
 * icon, the Customizer (logo), the Yoast settings change or a plugin is
 * activated or deactivated, so every
 * cached projection is rebuilt with the new identity on its next view.
 *
 * @package AEG\Support
 * @since   1.0.0-alpha23
 */

declare(strict_types=1);

namespace AEG\Support;

final class SiteIdentity
{
	/** Option holding the AEG settings. */
	public const OPTION = 'aeg_site_identity';

	/** Option holding the identity revision (part of the cache keys). */
	public const REVISION_OPTION = 'aeg_site_identity_rev';

	/** Google: an Organization logo is at least 112×112 pixels. */
	public const MIN_LOGO_SIZE = 112;

	/** Source labels (see sources in organization() / website()). */
	public const SOURCE_AEG       = 'aeg';
	public const SOURCE_YOAST     = 'yoast';
	public const SOURCE_WORDPRESS = 'wordpress';

	/**
	 * Clear the cached projections whenever an identity source changes.
	 *
	 * @return void
	 */
	public static function register(): void
	{
		foreach ([ self::OPTION, 'blogname', 'site_icon', 'wpseo_titles', 'wpseo_social' ] as $option) {
			add_action('add_option_' . $option, [ self::class, 'bumpRevision' ]);
			add_action('update_option_' . $option, [ self::class, 'bumpRevision' ]);
		}
		// Customizer: site logo (custom_logo theme mod), site title.
		add_action('customize_save_after', [ self::class, 'bumpRevision' ]);

		/*
		 * alpha28 (AEO/GEO item 7): article types by category — the table and
		 * the category tree (a parent changed or a category removed changes
		 * the inherited type) rebuild the markup of all pages.
		 */
		foreach ([ 'add_option_aeg_article_types', 'update_option_aeg_article_types' ] as $hook) {
			add_action($hook, [ self::class, 'bumpRevision' ]);
		}
		foreach ([ 'edited_category', 'delete_category' ] as $hook) {
			add_action($hook, static function (): void {
				$types = get_option('aeg_article_types', []);
				if (is_array($types) && $types !== []) {
					self::bumpRevision();
				}
			});
		}

		/*
		 * 1.0.0-rc1 (rc gate, RC-8 check): a plugin activated or deactivated
		 * can change the sources of the markup — the SEO plugin that gives
		 * the description (Yoast, Rank Math, SEOPress, The SEO Framework,
		 * Simple SEO Meta Tags), Yoast's site representation, the primary
		 * category. Cached projections kept the old values for up to a day
		 * (TTL): topseo.by, Rank Math deactivated — the description of
		 * Rank Math stayed in the markup. Projections are rebuilt lazily,
		 * on the next view of each page, as after an AEG settings change.
		 */
		add_action('activated_plugin', [ self::class, 'bumpRevision' ]);
		add_action('deactivated_plugin', [ self::class, 'bumpRevision' ]);
	}

	/**
	 * Current identity revision.
	 *
	 * @return int
	 */
	public static function revision(): int
	{
		return (int) get_option(self::REVISION_OPTION, 0);
	}

	/**
	 * Increase the identity revision: every cache key changes.
	 *
	 * @param mixed ...$unused Hook arguments.
	 *
	 * @return void
	 */
	public static function bumpRevision(...$unused): void
	{
		update_option(self::REVISION_OPTION, self::revision() + 1, true);
	}

	/**
	 * The AEG settings, normalized.
	 *
	 * @return array{org_name: string, org_alternate_name: string, logo_url: string, same_as: string[], website_name: string, website_alternate_name: string}
	 */
	public static function settings(): array
	{
		$stored = get_option(self::OPTION, []);
		$stored = is_array($stored) ? $stored : [];

		$sameAs = [];
		foreach ((array) ($stored['same_as'] ?? []) as $url) {
			$url = trim((string) $url);
			if ($url !== '') {
				$sameAs[] = $url;
			}
		}

		return [
			'org_name'               => trim((string) ($stored['org_name'] ?? '')),
			'org_alternate_name'     => trim((string) ($stored['org_alternate_name'] ?? '')),
			'logo_url'               => trim((string) ($stored['logo_url'] ?? '')),
			'same_as'                => $sameAs,
			'website_name'           => trim((string) ($stored['website_name'] ?? '')),
			'website_alternate_name' => trim((string) ($stored['website_alternate_name'] ?? '')),
		];
	}

	/**
	 * Resolved Organization (publisher) of the site.
	 *
	 * @param array|null $settings AEG settings; null = stored ones, [] = none
	 *                             (the values used when the fields are empty).
	 *
	 * @return array{name: string, alternate_name: string, url: string, logo: array{url: string, width: int, height: int}|null, same_as: string[], sources: array<string, string>}
	 */
	public static function organization(?array $settings = null): array
	{
		$aeg   = self::normalize($settings ?? self::settings());
		$yoast = self::yoast();

		[$name, $nameSource] = self::first([
			self::SOURCE_AEG       => $aeg['org_name'],
			self::SOURCE_YOAST     => $yoast['company_name'],
			self::SOURCE_WORDPRESS => self::siteTitle(),
		]);
		[$alternate, $alternateSource] = self::first([
			self::SOURCE_AEG   => $aeg['org_alternate_name'],
			self::SOURCE_YOAST => $yoast['company_alternate_name'],
		]);

		[$logo, $logoSource] = self::logo($aeg['logo_url'], $yoast);

		$sameAs       = $aeg['same_as'];
		$sameAsSource = self::SOURCE_AEG;
		if ($sameAs === []) {
			$sameAs       = $yoast['same_as'];
			$sameAsSource = $sameAs !== [] ? self::SOURCE_YOAST : '';
		}

		return [
			'name'           => $name,
			'alternate_name' => $alternate,
			'url'            => trailingslashit(home_url()),
			'logo'           => $logo,
			'same_as'        => array_values(array_unique($sameAs)),
			'sources'        => [
				'name'           => $nameSource,
				'alternate_name' => $alternateSource,
				'logo'           => $logoSource,
				'same_as'        => $sameAsSource,
			],
		];
	}

	/**
	 * Resolved WebSite of the site.
	 *
	 * @param array|null $settings AEG settings; null = stored ones, [] = none.
	 *
	 * @return array{name: string, alternate_name: string, url: string, sources: array<string, string>}
	 */
	public static function website(?array $settings = null): array
	{
		$aeg   = self::normalize($settings ?? self::settings());
		$yoast = self::yoast();

		[$name, $nameSource] = self::first([
			self::SOURCE_AEG       => $aeg['website_name'],
			self::SOURCE_YOAST     => $yoast['website_name'],
			self::SOURCE_WORDPRESS => self::siteTitle(),
		]);
		[$alternate, $alternateSource] = self::first([
			self::SOURCE_AEG   => $aeg['website_alternate_name'],
			self::SOURCE_YOAST => $yoast['website_alternate_name'],
		]);

		return [
			'name'           => $name,
			'alternate_name' => $alternate,
			'url'            => trailingslashit(home_url()),
			'sources'        => [
				'name'           => $nameSource,
				'alternate_name' => $alternateSource,
			],
		];
	}

	/**
	 * Fill missing keys of a settings array (e.g. [] for "no settings").
	 *
	 * @param array<string, mixed> $settings Settings.
	 *
	 * @return array{org_name: string, org_alternate_name: string, logo_url: string, same_as: string[], website_name: string, website_alternate_name: string}
	 */
	private static function normalize(array $settings): array
	{
		return [
			'org_name'               => trim((string) ($settings['org_name'] ?? '')),
			'org_alternate_name'     => trim((string) ($settings['org_alternate_name'] ?? '')),
			'logo_url'               => trim((string) ($settings['logo_url'] ?? '')),
			'same_as'                => array_values(array_filter(array_map('strval', (array) ($settings['same_as'] ?? [])), static fn (string $url): bool => trim($url) !== '')),
			'website_name'           => trim((string) ($settings['website_name'] ?? '')),
			'website_alternate_name' => trim((string) ($settings['website_alternate_name'] ?? '')),
		];
	}

	/**
	 * First non-empty value of an ordered source => value map.
	 *
	 * @param array<string, string> $candidates Source => value.
	 *
	 * @return array{0: string, 1: string} [value, source] ('' / '' when none).
	 */
	private static function first(array $candidates): array
	{
		foreach ($candidates as $source => $value) {
			$value = trim((string) $value);
			if ($value !== '') {
				return [ $value, (string) $source ];
			}
		}
		return [ '', '' ];
	}

	/**
	 * Logo: AEG setting → Yoast company logo → Customizer logo (≥ 112×112)
	 * → site icon (≥ 112×112) → whichever of the two exists.
	 *
	 * @param string               $aegUrl Logo URL from the AEG settings.
	 * @param array<string, mixed> $yoast  Yoast values (yoast()).
	 *
	 * @return array{0: array{url: string, width: int, height: int}|null, 1: string}
	 */
	private static function logo(string $aegUrl, array $yoast): array
	{
		if ($aegUrl !== '') {
			return [ self::imageFromUrl($aegUrl), self::SOURCE_AEG ];
		}

		$yoastLogo = self::attachmentImage((int) $yoast['logo_id']);
		if (null === $yoastLogo && $yoast['logo_url'] !== '') {
			$yoastLogo = self::imageFromUrl((string) $yoast['logo_url']);
		}
		if (null !== $yoastLogo) {
			return [ $yoastLogo, self::SOURCE_YOAST ];
		}

		$custom = self::attachmentImage((int) get_theme_mod('custom_logo'));
		$icon   = self::attachmentImage((int) get_option('site_icon'));

		if (null !== $custom && self::bigEnough($custom)) {
			return [ $custom, self::SOURCE_WORDPRESS ];
		}
		if (null !== $icon && self::bigEnough($icon)) {
			return [ $icon, self::SOURCE_WORDPRESS ];
		}
		$fallback = $custom ?? $icon;

		return [ $fallback, null !== $fallback ? self::SOURCE_WORDPRESS : '' ];
	}

	/**
	 * Whether an image meets the 112×112 logo minimum.
	 *
	 * @param array{url: string, width: int, height: int} $image Image.
	 *
	 * @return bool
	 */
	private static function bigEnough(array $image): bool
	{
		return $image['width'] >= self::MIN_LOGO_SIZE && $image['height'] >= self::MIN_LOGO_SIZE;
	}

	/**
	 * Image by URL; size from the Media Library when the URL is an
	 * uploaded file, otherwise unknown (0).
	 *
	 * @param string $url Image URL.
	 *
	 * @return array{url: string, width: int, height: int}
	 */
	private static function imageFromUrl(string $url): array
	{
		$id = function_exists('attachment_url_to_postid') ? (int) attachment_url_to_postid($url) : 0;
		if ($id > 0) {
			$meta = wp_get_attachment_metadata($id);
			if (is_array($meta)) {
				return [
					'url'    => $url,
					'width'  => (int) ($meta['width'] ?? 0),
					'height' => (int) ($meta['height'] ?? 0),
				];
			}
		}

		return [ 'url' => $url, 'width' => 0, 'height' => 0 ];
	}

	/**
	 * Full-size Media Library image (0 / missing = null).
	 *
	 * @param int $attachmentId Attachment ID.
	 *
	 * @return array{url: string, width: int, height: int}|null
	 */
	private static function attachmentImage(int $attachmentId): ?array
	{
		if ($attachmentId <= 0) {
			return null;
		}
		$src = wp_get_attachment_image_src($attachmentId, 'full');
		if (! is_array($src) || empty($src[0])) {
			return null;
		}

		return [ 'url' => (string) $src[0], 'width' => (int) $src[1], 'height' => (int) $src[2] ];
	}

	/**
	 * Site title as plain text (the option is stored HTML-escaped).
	 *
	 * @return string
	 */
	private static function siteTitle(): string
	{
		$title = trim(html_entity_decode((string) get_bloginfo('name'), ENT_QUOTES | ENT_HTML5, 'UTF-8'));
		if ($title === '') {
			$title = (string) wp_parse_url(home_url(), PHP_URL_HOST);
		}
		return $title;
	}

	/**
	 * Yoast SEO site representation (empty values when Yoast is inactive).
	 *
	 * Company values only when Yoast represents the site as an organization
	 * (company_or_person ≠ person).
	 *
	 * @return array{company_name: string, company_alternate_name: string, logo_id: int, logo_url: string, same_as: string[], website_name: string, website_alternate_name: string}
	 */
	private static function yoast(): array
	{
		$out = [
			'company_name'           => '',
			'company_alternate_name' => '',
			'logo_id'                => 0,
			'logo_url'               => '',
			'same_as'                => [],
			'website_name'           => '',
			'website_alternate_name' => '',
		];

		if (! class_exists('WPSEO_Options') || ! method_exists('WPSEO_Options', 'get')) {
			return $out;
		}

		try {
			$get = static fn (string $key) => \WPSEO_Options::get($key, '');

			if ('person' !== (string) $get('company_or_person')) {
				$out['company_name']           = trim((string) $get('company_name'));
				$out['company_alternate_name'] = trim((string) $get('company_alternate_name'));
				$out['logo_id']                = (int) $get('company_logo_id');
				$out['logo_url']               = trim((string) $get('company_logo'));
			}

			$out['website_name']           = trim((string) $get('website_name'));
			$out['website_alternate_name'] = trim((string) $get('alternate_website_name'));

			$social   = [];
			$facebook = trim((string) $get('facebook_site'));
			if ($facebook !== '') {
				$social[] = $facebook;
			}
			$twitter = trim((string) $get('twitter_site'));
			if ($twitter !== '') {
				$social[] = str_contains($twitter, '://') ? $twitter : 'https://x.com/' . ltrim($twitter, '@');
			}
			$other = $get('other_social_urls');
			foreach (is_array($other) ? $other : [] as $url) {
				$url = trim((string) $url);
				if ($url !== '') {
					$social[] = $url;
				}
			}
			$out['same_as'] = array_values(array_unique($social));
		} catch (\Throwable $e) {
			// A Yoast API change must not break the markup: WordPress values apply.
		}

		return $out;
	}
}
