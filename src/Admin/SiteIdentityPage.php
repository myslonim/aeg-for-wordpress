<?php
/**
 * «AEG → Организация сайта»: the Organization (publisher) and WebSite of
 * the site in the markup — names, logo, profile links.
 *
 * Every field is optional: an empty field takes the value of the next
 * source (Yoast SEO when active, then WordPress), shown under the field.
 * Saving bumps the site identity revision (SiteIdentity::register()), so
 * the markup of all pages is rebuilt on their next view — no need to
 * update the articles.
 *
 * @package AEG\Admin
 * @since   1.0.0-alpha23
 */

declare(strict_types=1);

/*
 * Justified exception (SECURITY-AUDIT.md §8): the GET parameters read here only choose what the
 * admin screen shows (tab, filter, page, the notice after a redirect, the start of a run whose
 * AJAX steps check their own nonce). Every change of data is a POST checked with a nonce and
 * current_user_can().
 */
// phpcs:disable WordPress.Security.NonceVerification.Recommended

namespace AEG\Admin;

use AEG\Support\SiteIdentity;

final class SiteIdentityPage
{
	/** Admin page slug. */
	public const PAGE_SLUG = 'aeg-site-identity';

	/** Nonce field and action. */
	private const NONCE_FIELD  = 'aeg_site_identity_nonce';
	private const NONCE_ACTION = 'aeg_site_identity_save';

	/** @var array<string, string>|null Entered values kept after a validation error. */
	private static ?array $formState = null;

	/**
	 * Render the page (and handle its form).
	 *
	 * @return void
	 */
	public static function render(): void
	{
		if (! current_user_can('manage_options')) {
			wp_die(esc_html__('You do not have permission to access this page.', 'aeg-ai-entity-graph'));
		}

		self::handleSave();

		$settings = SiteIdentity::settings();
		$values   = self::$formState ?? [
			'org_name'               => $settings['org_name'],
			'org_alternate_name'     => $settings['org_alternate_name'],
			'logo_url'               => $settings['logo_url'],
			'same_as'                => implode("\n", $settings['same_as']),
			'website_name'           => $settings['website_name'],
			'website_alternate_name' => $settings['website_alternate_name'],
		];

		$defaultOrg  = SiteIdentity::organization([]);
		$defaultSite = SiteIdentity::website([]);

		echo '<div class="wrap">';
		echo '<h1>' . esc_html__('Site Organization', 'aeg-ai-entity-graph') . '</h1>';

		// alpha28 (AEO/GEO item 7): tab "Article types". Guarded for partial deploys.
		if (class_exists('\AEG\Admin\ArticleTypesTab') && class_exists('\AEG\Support\ArticleType')) {
			$tab = isset($_GET['tab']) ? sanitize_key(wp_unslash($_GET['tab'])) : '';
			$url = admin_url('admin.php?page=' . self::PAGE_SLUG);
			echo '<nav class="nav-tab-wrapper" style="margin-bottom: 12px;">';
			echo '<a href="' . esc_url($url) . '" class="nav-tab' . (ArticleTypesTab::TAB !== $tab ? ' nav-tab-active' : '') . '">'
				. esc_html__('Organization and website', 'aeg-ai-entity-graph') . '</a>';
			echo '<a href="' . esc_url(add_query_arg('tab', ArticleTypesTab::TAB, $url)) . '" class="nav-tab' . (ArticleTypesTab::TAB === $tab ? ' nav-tab-active' : '') . '">'
				. esc_html__('Article types', 'aeg-ai-entity-graph') . '</a>';
			echo '</nav>';
			if (ArticleTypesTab::TAB === $tab) {
				ArticleTypesTab::render();
				echo '</div>';
				return;
			}
		}

		settings_errors('aeg_site_identity');

		echo '<p>' . esc_html__('The organization that publishes this site: in the markup it is the publisher of every article. Every field is optional: an empty field takes the value shown under it.', 'aeg-ai-entity-graph') . '</p>';

		if (class_exists('WPSEO_Options')) {
			echo '<div class="notice notice-info inline"><p>'
				. esc_html__('Yoast SEO is active: leave the fields empty, and AEG takes the same values as Yoast, so the two markup blocks agree.', 'aeg-ai-entity-graph')
				. '</p></div>';
		}

		echo '<form method="post">';
		wp_nonce_field(self::NONCE_ACTION, self::NONCE_FIELD);

		echo '<h2>' . esc_html__('Organization (publisher)', 'aeg-ai-entity-graph') . '</h2>';
		echo '<table class="form-table" role="presentation"><tbody>';
		self::textRow('org_name', __('Organization name', 'aeg-ai-entity-graph'), $values['org_name'], self::ifEmpty($defaultOrg['name'], $defaultOrg['sources']['name']));
		self::textRow('org_alternate_name', __('Other name of the organization', 'aeg-ai-entity-graph'), $values['org_alternate_name'], self::ifEmpty($defaultOrg['alternate_name'], $defaultOrg['sources']['alternate_name']));
		self::textRow(
			'logo_url',
			__('Logo', 'aeg-ai-entity-graph'),
			$values['logo_url'],
			__('A square image of at least 112×112 pixels: Media → open the image → Copy URL.', 'aeg-ai-entity-graph')
				. ' ' . self::ifEmpty(null !== $defaultOrg['logo'] ? self::imageLabel($defaultOrg['logo']) : '', $defaultOrg['sources']['logo']),
			'url'
		);
		self::textareaRow(
			'same_as',
			__('Links to the organization pages', 'aeg-ai-entity-graph'),
			$values['same_as'],
			__('One link per line: pages of this very organization — social networks, Wikipedia, Wikidata.', 'aeg-ai-entity-graph')
				. ' ' . self::ifEmpty(implode(', ', $defaultOrg['same_as']), $defaultOrg['sources']['same_as'])
		);
		echo '</tbody></table>';

		echo '<h2>' . esc_html__('Website', 'aeg-ai-entity-graph') . '</h2>';
		echo '<table class="form-table" role="presentation"><tbody>';
		self::textRow('website_name', __('Website name', 'aeg-ai-entity-graph'), $values['website_name'], self::ifEmpty($defaultSite['name'], $defaultSite['sources']['name']));
		self::textRow('website_alternate_name', __('Other name of the website', 'aeg-ai-entity-graph'), $values['website_alternate_name'], self::ifEmpty($defaultSite['alternate_name'], $defaultSite['sources']['alternate_name']));
		echo '</tbody></table>';

		submit_button(__('Save', 'aeg-ai-entity-graph'));
		echo '</form>';

		self::renderPreview();
		echo '</div>';
	}

	/**
	 * Validate and store the submitted settings.
	 *
	 * @return void
	 */
	private static function handleSave(): void
	{
		if (! isset($_POST[self::NONCE_FIELD])
			|| ! wp_verify_nonce(sanitize_text_field(wp_unslash($_POST[self::NONCE_FIELD])), self::NONCE_ACTION)
		) {
			return;
		}

		$post   = wp_unslash($_POST);
		$errors = [];

		$entered = [
			'org_name'               => sanitize_text_field((string) ($post['org_name'] ?? '')),
			'org_alternate_name'     => sanitize_text_field((string) ($post['org_alternate_name'] ?? '')),
			'logo_url'               => trim((string) ($post['logo_url'] ?? '')),
			'same_as'                => (string) ($post['same_as'] ?? ''),
			'website_name'           => sanitize_text_field((string) ($post['website_name'] ?? '')),
			'website_alternate_name' => sanitize_text_field((string) ($post['website_alternate_name'] ?? '')),
		];

		$logo = '';
		if ($entered['logo_url'] !== '') {
			$logo = self::validUrl($entered['logo_url']);
			if (null === $logo) {
				$errors[] = __('Logo: enter a valid image link (https://…).', 'aeg-ai-entity-graph');
				$logo     = '';
			}
		}

		$links   = [];
		$invalid = [];
		foreach (preg_split('/[\r\n,;]+/', $entered['same_as']) ?: [] as $raw) {
			$raw = trim($raw);
			if ($raw === '') {
				continue;
			}
			$url = self::validUrl($raw);
			if (null === $url) {
				$invalid[] = $raw;
			} else {
				$links[] = $url;
			}
		}
		if ($invalid !== []) {
			/* translators: %s: list of invalid links. */
			$errors[] = sprintf(__('Links: not valid addresses — %s.', 'aeg-ai-entity-graph'), implode(', ', $invalid));
		}

		if ($errors !== []) {
			foreach ($errors as $index => $message) {
				add_settings_error('aeg_site_identity', 'invalid_' . $index, $message, 'error');
			}
			add_settings_error(
				'aeg_site_identity',
				'not_saved',
				__('Settings not saved. Fix the fields and save again: what you entered is kept in the form.', 'aeg-ai-entity-graph'),
				'error'
			);
			self::$formState = $entered;
			return;
		}

		update_option(
			SiteIdentity::OPTION,
			[
				'org_name'               => $entered['org_name'],
				'org_alternate_name'     => $entered['org_alternate_name'],
				'logo_url'               => $logo,
				'same_as'                => array_values(array_unique($links)),
				'website_name'           => $entered['website_name'],
				'website_alternate_name' => $entered['website_alternate_name'],
			],
			false
		);

		add_settings_error(
			'aeg_site_identity',
			'saved',
			__('Settings saved. The markup of all pages is refreshed the next time they are opened.', 'aeg-ai-entity-graph'),
			'success'
		);
	}

	/**
	 * "Now in the markup": the resolved Organization and WebSite.
	 *
	 * @return void
	 */
	private static function renderPreview(): void
	{
		$org  = SiteIdentity::organization();
		$site = SiteIdentity::website();
		$none = __('none', 'aeg-ai-entity-graph');

		echo '<h2>' . esc_html__('Now in the markup', 'aeg-ai-entity-graph') . '</h2>';
		echo '<table class="widefat striped" style="max-width: 900px;"><tbody>';
		self::previewRow(__('Organization name', 'aeg-ai-entity-graph'), $org['name'], $org['sources']['name']);
		self::previewRow(__('Other name of the organization', 'aeg-ai-entity-graph'), '' !== $org['alternate_name'] ? $org['alternate_name'] : $none, $org['sources']['alternate_name']);
		self::previewRow(__('Site address', 'aeg-ai-entity-graph'), $org['url'], '');
		self::previewRow(__('Logo', 'aeg-ai-entity-graph'), null !== $org['logo'] ? self::imageLabel($org['logo']) : $none, $org['sources']['logo']);
		self::previewRow(__('Links to the organization pages', 'aeg-ai-entity-graph'), [] !== $org['same_as'] ? implode("\n", $org['same_as']) : $none, $org['sources']['same_as']);
		self::previewRow(__('Website name', 'aeg-ai-entity-graph'), $site['name'], $site['sources']['name']);
		self::previewRow(__('Other name of the website', 'aeg-ai-entity-graph'), '' !== $site['alternate_name'] ? $site['alternate_name'] : $none, $site['sources']['alternate_name']);
		echo '</tbody></table>';
	}

	/**
	 * One text input row.
	 *
	 * @param string $field Field name.
	 * @param string $label Label.
	 * @param string $value Current value.
	 * @param string $help  Description under the field.
	 * @param string $type  Input type.
	 *
	 * @return void
	 */
	private static function textRow(string $field, string $label, string $value, string $help, string $type = 'text'): void
	{
		echo '<tr><th scope="row"><label for="aeg_' . esc_attr($field) . '">' . esc_html($label) . '</label></th><td>';
		echo '<input type="' . esc_attr($type) . '" class="regular-text" id="aeg_' . esc_attr($field) . '" name="' . esc_attr($field) . '" value="' . esc_attr($value) . '">';
		echo '<p class="description">' . esc_html($help) . '</p>';
		echo '</td></tr>';
	}

	/**
	 * One textarea row.
	 *
	 * @param string $field Field name.
	 * @param string $label Label.
	 * @param string $value Current value.
	 * @param string $help  Description under the field.
	 *
	 * @return void
	 */
	private static function textareaRow(string $field, string $label, string $value, string $help): void
	{
		echo '<tr><th scope="row"><label for="aeg_' . esc_attr($field) . '">' . esc_html($label) . '</label></th><td>';
		echo '<textarea class="large-text" rows="4" id="aeg_' . esc_attr($field) . '" name="' . esc_attr($field) . '">' . esc_textarea($value) . '</textarea>';
		echo '<p class="description">' . esc_html($help) . '</p>';
		echo '</td></tr>';
	}

	/**
	 * One preview row: value (multi-line allowed) and its source.
	 *
	 * @param string $label  Label.
	 * @param string $value  Value.
	 * @param string $source Source key ('' = none / automatic).
	 *
	 * @return void
	 */
	private static function previewRow(string $label, string $value, string $source): void
	{
		echo '<tr><th style="width: 30%;">' . esc_html($label) . '</th><td>' . nl2br(esc_html($value)) . '</td>';
		echo '<td style="width: 22%; color: #646970;">' . esc_html('' !== $source ? self::sourceLabel($source) : '') . '</td></tr>';
	}

	/**
	 * "If empty: <value> (<source>)." under a field.
	 *
	 * @param string $value  Value used when the field is empty.
	 * @param string $source Its source key.
	 *
	 * @return string
	 */
	private static function ifEmpty(string $value, string $source): string
	{
		if ('' === $value) {
			return __('If empty: not set.', 'aeg-ai-entity-graph');
		}

		/* translators: 1: value, 2: where it comes from (Yoast SEO / WordPress settings). */
		return sprintf(__('If empty: %1$s (%2$s).', 'aeg-ai-entity-graph'), $value, self::sourceLabel($source));
	}

	/**
	 * Human label of a source key.
	 *
	 * @param string $source Source key.
	 *
	 * @return string
	 */
	private static function sourceLabel(string $source): string
	{
		switch ($source) {
			case SiteIdentity::SOURCE_AEG:
				return __('this page', 'aeg-ai-entity-graph');
			case SiteIdentity::SOURCE_YOAST:
				return __('Yoast SEO settings', 'aeg-ai-entity-graph');
			case SiteIdentity::SOURCE_WORDPRESS:
				return __('WordPress settings', 'aeg-ai-entity-graph');
			default:
				return '';
		}
	}

	/**
	 * "URL (W×H)" label of an image.
	 *
	 * @param array{url: string, width: int, height: int} $image Image.
	 *
	 * @return string
	 */
	private static function imageLabel(array $image): string
	{
		return $image['width'] > 0 && $image['height'] > 0
			? sprintf('%s (%d×%d)', $image['url'], $image['width'], $image['height'])
			: $image['url'];
	}

	/**
	 * A valid http(s) link with a host, or null.
	 *
	 * @param string $value Raw value.
	 *
	 * @return string|null
	 */
	private static function validUrl(string $value): ?string
	{
		$url = esc_url_raw(trim($value), [ 'http', 'https' ]);
		if ('' === $url) {
			return null;
		}
		$host = wp_parse_url($url, PHP_URL_HOST);

		return is_string($host) && '' !== $host ? $url : null;
	}
}
