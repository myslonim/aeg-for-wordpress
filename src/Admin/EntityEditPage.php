<?php
/**
 * AEG Entity Edit Page.
 *
 * M6.2 Entity Editor card.
 *
 * Renders a single entity with read-only identity and provenance,
 * editable description / same_as, and lifecycle transitions limited
 * by the Lifecycle State Machine (ENTITY-MANAGER-DESIGN §11).
 *
 * @package AEG
 * @since   1.0.0-alpha6
 */

declare(strict_types=1);

namespace AEG\Admin;

use AEG\Entity\Entity;
use AEG\Entity\EntityService;
use AEG\Repository\EntityRepository;
use AEG\Support\Logger;
use AEG\Support\SchemaIdentifier;

/**
 * Entity Editor page controller.
 */
final class EntityEditPage
{
	/**
	 * Admin page slug.
	 *
	 * @var string
	 */
	public const PAGE_SLUG = 'aeg-entity';

	/**
	 * Nonce action for the edit form.
	 *
	 * @var string
	 */
	private const NONCE_ACTION = 'aeg_entity_edit';

	/**
	 * Nonce field name.
	 *
	 * @var string
	 */
	private const NONCE_FIELD = '_aeg_entity_edit_nonce';

	/**
	 * alpha26: whether handlePostback() processed this request at admin_init.
	 *
	 * @var bool
	 */
	private static bool $postbackHandled = false;

	/**
	 * alpha26: form state returned by handlePost() at admin_init (only on a
	 * same_as validation failure; a successful save redirects and exits).
	 *
	 * @var array{same_as_invalid: array<int, string>, values: array<string, string>}|null
	 */
	private static ?array $postbackState = null;

	/**
	 * Process the edit form before any admin output (admin_init).
	 *
	 * alpha26: handlePost() ran inside render(), after WordPress had printed
	 * the admin header, so its POST-redirect-GET failed ("headers already
	 * sent") and exit left a blank page under the title on sites whose admin
	 * output is not buffered (topseo.by) — the change itself was saved. Same fix
	 * as ValidatorReportPage::handlePostback() (M9.4). render() falls back
	 * to the old path when this hook did not run.
	 *
	 * @return void
	 */
	public static function handlePostback(): void
	{
		if (! isset($_SERVER['REQUEST_METHOD']) || 'POST' !== $_SERVER['REQUEST_METHOD'] || ! isset($_POST[self::NONCE_FIELD])) {
			return;
		}

		$page = isset($_GET['page']) ? sanitize_key(wp_unslash($_GET['page'])) : '';
		if (self::PAGE_SLUG !== $page || ! current_user_can(AdminMenu::CAPABILITY)) {
			return;
		}

		$entityId = isset($_GET['id']) ? (int) $_GET['id'] : 0;
		if ($entityId < 1) {
			return;
		}

		$service = new EntityService(new EntityRepository());
		$entity  = $service->findById($entityId);
		if (null === $entity) {
			return;
		}

		self::$postbackHandled = true;
		self::$postbackState   = self::handlePost($service, $entity);
	}

	/**
	 * Render the Entity Editor page.
	 *
	 * @return void
	 */
	public static function render(): void
	{
		if (! current_user_can(AdminMenu::CAPABILITY)) {
			wp_die(
				esc_html__(
					'You do not have permission to access this page.',
					'aeg-for-wordpress'
				)
			);
		}

		$entityId = isset($_GET['id']) ? (int) $_GET['id'] : 0;

		$service = new EntityService(new EntityRepository());

		echo '<div class="wrap">';
		echo '<h1>' . esc_html__('AEG Entity Editor', 'aeg-for-wordpress') . '</h1>';

		if ($entityId < 1) {
			self::renderNotice('error', __('Missing entity identifier.', 'aeg-for-wordpress'));
			echo '</div>';
			return;
		}

		$entity = $service->findById($entityId);

		if (null === $entity) {
			self::renderNotice('error', __('Entity not found.', 'aeg-for-wordpress'));
			echo '</div>';
			return;
		}

		/*
		 * POST handling runs before any page output so that successful
		 * saves can redirect (POST-redirect-GET): at admin_init
		 * (handlePostback(), alpha26); here only if that hook did not run.
		 * Returns form state only on same_as validation failure.
		 */
		$formState = self::$postbackHandled
			? self::$postbackState
			: self::handlePost($service, $entity);

		self::renderGetNotices();

		if (is_array($formState) && $formState['same_as_invalid'] !== []) {
			self::renderNotice(
				'error',
				sprintf(
					/* translators: %s: list of invalid URLs */
					__('Invalid same_as URLs (not saved): %s', 'aeg-for-wordpress'),
					implode(', ', $formState['same_as_invalid'])
				)
			);
		}

		$isMerged = 'merged' === $entity->getStatus();

		if ($isMerged) {
			self::renderMergedBanner($service, $entity);
		}

		self::renderIdentity($entity);

		if (! $isMerged) {
			self::renderForm($service, $entity, $formState);
		}

		self::renderMetadata($entity);
		self::renderLinkedPosts($service, $entityId);
		self::renderRelatedEntities($service, $entityId);

		echo '</div>';
	}

	/**
	 * Handle the edit form submission.
	 *
	 * Enforces capability, nonce, merged read-only rule,
	 * same_as URL validation and the Lifecycle State Machine
	 * (via EntityService::setStatus).
	 *
	 * Captures both update() and setStatus() return values and
	 * maps the outcome to a redirect notice so the user sees an
	 * accurate result:
	 *   saved                       — everything persisted;
	 *   no_changes                  — form submitted with no diff;
	 *   update_failed               — update() returned false;
	 *   status_rejected             — transition rejected (UI or service);
	 *   update_and_status_failed    — both operations failed.
	 *
	 * @param EntityService $service Entity service.
	 * @param Entity        $entity  Loaded entity.
	 *
	 * @return array{same_as_invalid: array<int, string>, values: array<string, string>}|null
	 */
	private static function handlePost(EntityService $service, Entity $entity): ?array
	{
		if (! isset($_POST[self::NONCE_FIELD])) {
			return null;
		}

		check_admin_referer(self::NONCE_ACTION, self::NONCE_FIELD);

		if (! current_user_can(AdminMenu::CAPABILITY)) {
			wp_die(
				esc_html__(
					'You do not have permission to access this page.',
					'aeg-for-wordpress'
				)
			);
		}

		$entityId     = (int) $entity->getId();
		$redirectBase = admin_url(
			'admin.php?page=' . self::PAGE_SLUG . '&id=' . $entityId
		);

		/*
		 * Merged entities are fully read-only (ENTITY-MANAGER-DESIGN §11.3).
		 */
		if ('merged' === $entity->getStatus()) {
			Logger::warning(
				'Entity edit rejected: merged entity',
				[
					'context'   => 'entity_manager',
					'entity_id' => $entityId,
					'user_id'   => get_current_user_id(),
				]
			);

			wp_safe_redirect(
				add_query_arg('aeg_notice', 'merged_readonly', $redirectBase)
			);
			exit;
		}

		$postedDescription = isset($_POST['aeg_entity_description'])
			? sanitize_textarea_field(wp_unslash($_POST['aeg_entity_description']))
			: ($entity->getDescription() ?? '');

		$rawSameAs = isset($_POST['aeg_entity_same_as'])
			? wp_unslash($_POST['aeg_entity_same_as'])
			: implode("\n", $entity->getSameAs());

		/*
		 * same_as: one URL per line, http/https only.
		 * Invalid lines are reported, not dropped silently
		 * (ENTITY-MANAGER-DESIGN §11.4).
		 */
		$lines   = preg_split('/\r\n|\r|\n/', $rawSameAs) ?: [];
		$sameAs  = [];
		$invalid = [];

		foreach ($lines as $line) {
			$line = trim((string) $line);

			if ('' === $line) {
				continue;
			}

			if (self::isValidSameAsUrl($line)) {
				$sameAs[] = $line;
			} else {
				$invalid[] = $line;
			}
		}

		if ($invalid !== []) {
			return [
				'same_as_invalid' => $invalid,
				'values'          => [
					'description' => $postedDescription,
					'same_as'     => $rawSameAs,
				],
			];
		}

		$changed =
			$postedDescription !== ($entity->getDescription() ?? '')
			|| $sameAs !== $entity->getSameAs();

		/*
		 * Persist attributes only when something changed,
		 * and track the result.
		 */
		$updateOk = true;

		if ($changed) {
			$updated = new Entity(
				$entity->getType(),
				$entity->getName(),
				$postedDescription,
				$sameAs,
				$entity->getStatus(),
				1.0,
				'manual',
				$entity->getProperties()
			);
			$updated->setId($entityId);

			$updateOk = $service->update($updated);
		}

		/*
		 * Lifecycle transition: double-check against the State Machine
		 * at the controller layer for an accurate user message, then
		 * delegate to the service which re-validates internally.
		 */
		$requestStatus = isset($_POST['aeg_entity_status'])
			? sanitize_text_field(wp_unslash($_POST['aeg_entity_status']))
			: '';

		$statusOk     = true;
		$statusChange = '' !== $requestStatus
			&& $requestStatus !== $entity->getStatus();

		if ($statusChange) {
			$allowed = $service->getAllowedTransitions($entity->getStatus());

			if (! in_array($requestStatus, $allowed, true)) {
				$statusOk = false;

				Logger::warning(
					'Lifecycle transition rejected at UI layer',
					[
						'context'         => 'entity_manager',
						'entity_id'       => $entityId,
						'previous_status' => $entity->getStatus(),
						'new_status'      => $requestStatus,
						'user_id'         => get_current_user_id(),
						'layer'           => 'controller',
					]
				);
			} else {
				$statusOk = $service->setStatus($entityId, $requestStatus);
			}
		}

		/*
		 * alpha27: identifier in the markup (schema id). Written after
		 * update(), which stores the metadata loaded with the entity.
		 */
		$schemaChange = false;
		$schemaNotice = '';

		if (isset($_POST['aeg_entity_schema_id'])
			&& method_exists(EntityRepository::class, 'setSchemaId')
			&& class_exists(SchemaIdentifier::class)
		) {
			$postedSchemaId  = SchemaIdentifier::clean(sanitize_text_field(wp_unslash($_POST['aeg_entity_schema_id'])));
			$currentSchemaId = (string) ($entity->getProperties()[EntityRepository::SCHEMA_ID_KEY] ?? '');

			if ('' !== $postedSchemaId && $postedSchemaId !== $currentSchemaId) {
				$error = (new EntityRepository())->setSchemaId($entityId, $postedSchemaId);
				if ('' === $error) {
					$schemaChange = true;
				} else {
					$schemaNotice = in_array($error, [ 'invalid', 'taken' ], true)
						? 'schema_id_' . $error
						: 'schema_id_failed';
				}
			}
		}

		/*
		 * Map the combined outcome to a single redirect notice.
		 */
		$anythingDone = $changed || $statusChange || $schemaChange;

		if ($updateOk && $statusOk) {
			$notice = $anythingDone ? 'saved' : 'no_changes';
		} elseif (! $updateOk && ! $statusOk) {
			$notice = 'update_and_status_failed';
		} elseif (! $updateOk) {
			$notice = 'update_failed';
		} else {
			$notice = 'status_rejected';
		}

		$args = [];
		if ('' === $schemaNotice || 'no_changes' !== $notice) {
			$args['aeg_notice'] = $notice;
		}
		if ('' !== $schemaNotice) {
			$args['aeg_schema_notice'] = $schemaNotice;
		}

		wp_safe_redirect(add_query_arg($args, $redirectBase));
		exit;
	}

	/**
	 * Validate a same_as URL: absolute, http/https only.
	 *
	 * @param string $url URL candidate.
	 *
	 * @return bool
	 */
	private static function isValidSameAsUrl(string $url): bool
	{
		if (false === filter_var($url, FILTER_VALIDATE_URL)) {
			return false;
		}

		$scheme = parse_url($url, PHP_URL_SCHEME);

		return 'http' === $scheme || 'https' === $scheme;
	}

	/**
	 * Render notices passed via redirect (aeg_notice).
	 *
	 * Supported values (see handlePost()):
	 *   saved, no_changes, merged_readonly,
	 *   update_failed, status_rejected, update_and_status_failed.
	 *
	 * @return void
	 */
	private static function renderGetNotices(): void
	{
		$notice = isset($_GET['aeg_notice'])
			? sanitize_key(wp_unslash($_GET['aeg_notice']))
			: '';

		switch ($notice) {
			case 'saved':
				self::renderNotice(
					'success',
					__('Entity updated.', 'aeg-for-wordpress')
				);
				break;

			case 'no_changes':
				self::renderNotice(
					'info',
					__('No changes to save.', 'aeg-for-wordpress')
				);
				break;

			case 'merged_readonly':
				self::renderNotice(
					'warning',
					__('Merged entities are read-only.', 'aeg-for-wordpress')
				);
				break;

			case 'update_failed':
				self::renderNotice(
					'error',
					__('Failed to save entity attributes. Please try again.', 'aeg-for-wordpress')
				);
				break;

			case 'status_rejected':
				self::renderNotice(
					'warning',
					__('Lifecycle status change was rejected. The status was not modified.', 'aeg-for-wordpress')
				);
				break;

			case 'update_and_status_failed':
				self::renderNotice(
					'error',
					__('Both attribute save and status change failed. Please try again.', 'aeg-for-wordpress')
				);
				break;
		}

		/* alpha27: identifier in the markup (schema id). */
		$schemaNotice = isset($_GET['aeg_schema_notice'])
			? sanitize_key(wp_unslash($_GET['aeg_schema_notice']))
			: '';

		switch ($schemaNotice) {
			case 'schema_id_invalid':
				self::renderNotice(
					'error',
					__('The identifier in the markup was not changed: use lower-case Latin letters, digits and hyphens, starting with the category (person, organization, place, country, event, thing or definedterm), for example country-belarus.', 'aeg-for-wordpress')
				);
				break;

			case 'schema_id_taken':
				self::renderNotice(
					'error',
					__('The identifier in the markup was not changed: another entity already uses it.', 'aeg-for-wordpress')
				);
				break;

			case 'schema_id_failed':
				self::renderNotice(
					'error',
					__('The identifier in the markup was not changed. Please try again.', 'aeg-for-wordpress')
				);
				break;
		}
	}

	/**
	 * Render the merged-entity banner with canonical link.
	 *
	 * @param EntityService $service Entity service.
	 * @param Entity        $entity  Merged entity.
	 *
	 * @return void
	 */
	private static function renderMergedBanner(EntityService $service, Entity $entity): void
	{
		$canonical = $service->resolveCanonical((int) $entity->getId());

		echo '<div class="notice notice-warning"><p>';
		esc_html_e(
			'This entity was merged into a canonical entity. Editing is disabled.',
			'aeg-for-wordpress'
		);

		if (null !== $canonical) {
			$url = admin_url(
				'admin.php?page=' . self::PAGE_SLUG . '&id=' . (int) $canonical->getId()
			);

			echo ' <a href="' . esc_url($url) . '">' . sprintf(
				esc_html__('Open canonical entity #%d (%s)', 'aeg-for-wordpress'),
				(int) $canonical->getId(),
				esc_html($canonical->getName())
			) . '</a>';
		}

		echo '</p></div>';
	}

	/**
	 * Render the read-only identity block.
	 *
	 * @param Entity $entity Entity.
	 *
	 * @return void
	 */
	private static function renderIdentity(Entity $entity): void
	{
		echo '<h2>' . esc_html__('Identity (read-only)', 'aeg-for-wordpress') . '</h2>';
		echo '<table class="widefat striped" style="max-width:720px;">';

		$rows = [
			__('ID', 'aeg-for-wordpress')              => (string) (int) $entity->getId(),
			__('Type', 'aeg-for-wordpress')            => $entity->getType(),
			__('Name', 'aeg-for-wordpress')            => $entity->getName(),
			__('Normalized name', 'aeg-for-wordpress') => $entity->getNormalizedName(),
			__('Slug', 'aeg-for-wordpress')            => $entity->getSlug(),
			__('Status', 'aeg-for-wordpress')          => EntityService::statusLabel((string) $entity->getStatus()),
		];

		foreach ($rows as $label => $value) {
			echo '<tr><th scope="row" style="width:220px;">' . esc_html($label) . '</th><td>' . esc_html($value) . '</td></tr>';
		}

		echo '</table>';
		echo '<p><em>' . esc_html__(
			'The name is managed by the detection system. Changing identity is performed through the merge workflow.',
			'aeg-for-wordpress'
		) . '</em></p>';
	}

	/**
	 * Render the editable attributes form.
	 *
	 * @param EntityService                                                $service   Entity service.
	 * @param Entity                                                       $entity    Entity.
	 * @param array{same_as_invalid: array<int,string>, values: array<string,string>}|null $formState Posted state on validation failure.
	 *
	 * @return void
	 */
	private static function renderForm(EntityService $service, Entity $entity, ?array $formState): void
	{
		$description = is_array($formState)
			? $formState['values']['description']
			: ($entity->getDescription() ?? '');

		$sameAsRaw = is_array($formState)
			? $formState['values']['same_as']
			: implode("\n", $entity->getSameAs());

		/*
		 * Source of description / same_as (EntityRepository, alpha23):
		 * 'manual' after an edit here, otherwise the dictionary.
		 */
		$properties = $entity->getProperties();
		$sourceHint = static function (string $key) use ($properties): string {
			return 'manual' === ($properties[$key] ?? '')
				? __('Edited by hand: the dictionary does not change it. Empty the field to give it back to the dictionary.', 'aeg-for-wordpress')
				: __('From the dictionary: it follows the Site Dictionary when a post that mentions this entity is updated. A value changed here becomes manual, and the dictionary no longer changes it.', 'aeg-for-wordpress');
		};

		echo '<h2>' . esc_html__('Attributes', 'aeg-for-wordpress') . '</h2>';
		echo '<form method="post" action="">';
		wp_nonce_field(self::NONCE_ACTION, self::NONCE_FIELD);

		echo '<table class="form-table" role="presentation">';

		echo '<tr><th scope="row"><label for="aeg_entity_description">'
			. esc_html__('Description', 'aeg-for-wordpress') . '</label></th><td>'
			. '<textarea name="aeg_entity_description" id="aeg_entity_description" rows="4" class="large-text">'
			. esc_textarea($description) . '</textarea>'
			. '<p class="description">' . esc_html($sourceHint('description_source')) . '</p></td></tr>';

		echo '<tr><th scope="row"><label for="aeg_entity_same_as">'
			. esc_html__('same_as (one URL per line)', 'aeg-for-wordpress') . '</label></th><td>'
			. '<textarea name="aeg_entity_same_as" id="aeg_entity_same_as" rows="4" class="large-text code">'
			. esc_textarea($sameAsRaw) . '</textarea>'
			. '<p class="description">' . esc_html__(
				'Only absolute http:// and https:// URLs are accepted.',
				'aeg-for-wordpress'
			) . ' ' . esc_html($sourceHint('same_as_source')) . '</p></td></tr>';

		/*
		 * alpha27: identifier in the markup — @id {home}/#entity-{schema id},
		 * set once (EntityRepository), editable to match a hand-written graph.
		 */
		if (class_exists(SchemaIdentifier::class) && method_exists(EntityRepository::class, 'setSchemaId')) {
			$schemaId = (string) ($properties[EntityRepository::SCHEMA_ID_KEY] ?? '');
			$prefix   = untrailingslashit(home_url()) . '/#entity-';

			echo '<tr><th scope="row"><label for="aeg_entity_schema_id">'
				. esc_html__('Identifier in the markup', 'aeg-for-wordpress') . '</label></th><td>'
				. '<code>' . esc_html($prefix) . '</code>'
				. '<input type="text" name="aeg_entity_schema_id" id="aeg_entity_schema_id" class="regular-text code" maxlength="120" value="'
				. esc_attr($schemaId) . '" />'
				. '<p class="description">'
				. esc_html__('The @id of this entity in the markup of every page. It is set once and stays the same when the entity is renamed.', 'aeg-for-wordpress')
				. '</p><p class="description"><strong>'
				. esc_html__('Change it only to match a hand-written markup graph (for example country-belarus): the address changes on every page that shows the entity.', 'aeg-for-wordpress')
				. '</strong> '
				. esc_html__('Lower-case Latin letters, digits and hyphens; first the category: person, organization, place, country, event, thing or definedterm.', 'aeg-for-wordpress')
				. '</p></td></tr>';
		}

		/*
		 * Lifecycle dropdown: only allowed transitions
		 * (ENTITY-MANAGER-DESIGN §11.1).
		 */
		$transitions = $service->getAllowedTransitions($entity->getStatus());

		echo '<tr><th scope="row"><label for="aeg_entity_status">'
			. esc_html__('Lifecycle status', 'aeg-for-wordpress') . '</label></th><td>';

		if ($transitions === []) {
			echo '<p>' . esc_html__(
				'Current status is terminal: no transitions allowed.',
				'aeg-for-wordpress'
			) . '</p>';
		} else {
			echo '<select name="aeg_entity_status" id="aeg_entity_status">';
			echo '<option value="">' . esc_html__('— no status change —', 'aeg-for-wordpress') . '</option>';

			foreach ($transitions as $target) {
				echo '<option value="' . esc_attr($target) . '">' . esc_html(EntityService::statusLabel((string) $target)) . '</option>';
			}

			echo '</select>';
		}

		echo '</td></tr>';
		echo '</table>';

		submit_button(__('Save changes', 'aeg-for-wordpress'));

		echo '</form>';
	}

	/**
	 * Render detection metadata (read-only provenance).
	 *
	 * @param Entity $entity Entity.
	 *
	 * @return void
	 */
	private static function renderMetadata(Entity $entity): void
	{
		echo '<h2>' . esc_html__('Detection metadata (read-only)', 'aeg-for-wordpress') . '</h2>';

		$properties = $entity->getProperties();

		if ($properties === []) {
			echo '<p>' . esc_html__('No metadata recorded.', 'aeg-for-wordpress') . '</p>';
			return;
		}

		echo '<table class="widefat striped" style="max-width:720px;">';

		foreach ($properties as $key => $value) {
			if (is_array($value)) {
				$rendered = (string) wp_json_encode($value, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
			} elseif (is_bool($value)) {
				$rendered = $value ? 'true' : 'false';
			} else {
				$rendered = (string) $value;
			}

			echo '<tr><th scope="row" style="width:220px;">' . esc_html((string) $key)
				. '</th><td><code>' . esc_html($rendered) . '</code></td></tr>';
		}

		echo '</table>';
	}

	/**
	 * Render linked publications (read-only).
	 *
	 * @param EntityService $service  Entity service.
	 * @param int           $entityId Entity ID.
	 *
	 * @return void
	 */
	private static function renderLinkedPosts(EntityService $service, int $entityId): void
	{
		echo '<h2>' . esc_html__('Linked posts', 'aeg-for-wordpress') . '</h2>';

		$posts = $service->getLinkedPosts($entityId);

		if ($posts === []) {
			echo '<p>' . esc_html__('No linked publications.', 'aeg-for-wordpress') . '</p>';
			return;
		}

		echo '<table class="widefat striped" style="max-width:960px;">';
		echo '<thead><tr>'
			. '<th>' . esc_html__('Post ID', 'aeg-for-wordpress') . '</th>'
			. '<th>' . esc_html__('Title', 'aeg-for-wordpress') . '</th>'
			. '<th>' . esc_html__('Post status', 'aeg-for-wordpress') . '</th>'
			. '<th>' . esc_html__('Context', 'aeg-for-wordpress') . '</th>'
			. '<th>' . esc_html__('Confidence', 'aeg-for-wordpress') . '</th>'
			. '<th>' . esc_html__('Linked at', 'aeg-for-wordpress') . '</th>'
			. '</tr></thead><tbody>';

		foreach ($posts as $post) {
			$title = isset($post['post_title']) && '' !== (string) $post['post_title']
				? (string) $post['post_title']
				: __('(deleted post)', 'aeg-for-wordpress');

			echo '<tr>'
				. '<td>' . esc_html((string) (int) $post['post_id']) . '</td>'
				. '<td>' . esc_html($title) . '</td>'
				. '<td>' . esc_html(self::postStatusLabel((string) ($post['post_status'] ?? ''))) . '</td>'
				. '<td>' . esc_html((string) ($post['context'] ?? '—')) . '</td>'
				. '<td>' . esc_html((string) ($post['confidence'] ?? '—')) . '</td>'
				. '<td>' . esc_html((string) ($post['created_at'] ?? '—')) . '</td>'
				. '</tr>';
		}

		echo '</tbody></table>';
	}

	/**
	 * Render related entities (read-only).
	 *
	 * @param EntityService $service  Entity service.
	 * @param int           $entityId Entity ID.
	 *
	 * @return void
	 */
	private static function renderRelatedEntities(EntityService $service, int $entityId): void
	{
		echo '<h2>' . esc_html__('Related entities', 'aeg-for-wordpress') . '</h2>';

		$related = $service->getRelatedEntities($entityId);

		if ($related === []) {
			echo '<p>' . esc_html__('No related entities.', 'aeg-for-wordpress') . '</p>';
			return;
		}

		echo '<table class="widefat striped" style="max-width:960px;">';
		echo '<thead><tr>'
			. '<th>' . esc_html__('Entity', 'aeg-for-wordpress') . '</th>'
			. '<th>' . esc_html__('Type', 'aeg-for-wordpress') . '</th>'
			. '<th>' . esc_html__('Relation', 'aeg-for-wordpress') . '</th>'
			. '<th>' . esc_html__('Direction', 'aeg-for-wordpress') . '</th>'
			. '<th>' . esc_html__('Confidence', 'aeg-for-wordpress') . '</th>'
			. '</tr></thead><tbody>';

		foreach ($related as $row) {
			$url = admin_url(
				'admin.php?page=' . self::PAGE_SLUG . '&id=' . (int) $row['related_id']
			);

			echo '<tr>'
				. '<td><a href="' . esc_url($url) . '">' . esc_html((string) $row['related_name']) . '</a></td>'
				. '<td>' . esc_html((string) $row['related_type']) . '</td>'
				. '<td>' . esc_html((string) $row['relation_type']) . '</td>'
				. '<td>' . esc_html((string) $row['direction']) . '</td>'
				. '<td>' . esc_html((string) $row['confidence']) . '</td>'
				. '</tr>';
		}

		echo '</tbody></table>';
	}

	/**
	 * Render an admin notice.
	 *
	 * @param string $type success | info | warning | error.
	 * @param string $text Notice text.
	 *
	 * @return void
	 */
	private static function renderNotice(string $type, string $text): void
	{
		switch ($type) {
			case 'success':
				$class = 'notice notice-success';
				break;
			case 'info':
				$class = 'notice notice-info';
				break;
			case 'warning':
				$class = 'notice notice-warning';
				break;
			default:
				$class = 'notice notice-error';
				break;
		}

		echo '<div class="' . esc_attr($class) . '"><p>' . esc_html($text) . '</p></div>';
	}

	/**
	 * Display label of a WordPress post status ("publish" → the site's
	 * translated label); the stored value is not changed.
	 *
	 * @param string $status Post status code.
	 *
	 * @return string
	 */
	private static function postStatusLabel(string $status): string
	{
		if ('' === $status) {
			return '—';
		}
		$object = get_post_status_object($status);

		return (null !== $object && isset($object->label) && '' !== (string) $object->label)
			? (string) $object->label
			: $status;
	}
}
