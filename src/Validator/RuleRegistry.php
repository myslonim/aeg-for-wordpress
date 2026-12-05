<?php
declare(strict_types=1);

namespace AEG\Validator;

use AEG\Support\Logger;

final class RuleRegistry
{
    public const PENDING = 'pending';

    private static ?array $rules = null;

    public static function all(): array
    {
        return self::rules();
    }

    public static function get(string $ruleId): ?RuleDefinition
    {
        return self::rules()[$ruleId] ?? null;
    }

    public static function has(string $ruleId): bool
    {
        return null !== self::get($ruleId);
    }

    public static function severityOf(string $ruleId): ?string
    {
        $def = self::get($ruleId);
        return null !== $def ? $def->severity : null;
    }

    public static function severityOrFail(string $ruleId): string
    {
        $severity = self::severityOf($ruleId);
        if (null === $severity) {
            Logger::warning('Rule Registry desync: severity unknown; fail-closed as ERROR.', ['context' => 'rule_engine', 'rule_id' => $ruleId]);
            return 'ERROR';
        }
        return $severity;
    }

    public static function dimensionOf(string $ruleId): ?string
    {
        $def = self::get($ruleId);
        return null !== $def ? $def->dimension : null;
    }

    public static function canExecute(string $ruleId): bool
    {
        $def = self::get($ruleId);
        if (null === $def) {
            return false;
        }
        return 'active' === $def->status && self::PENDING !== $def->implementedBy;
    }

    public static function byDomain(string $domain): array
    {
        $out = [];
        foreach (self::rules() as $id => $def) {
            if ($domain === $def->domain) {
                $out[$id] = $def;
            }
        }
        return $out;
    }

    private static function rules(): array
    {
        if (null !== self::$rules) {
            return self::$rules;
        }
        $rules = [];
        foreach (self::seed() as $def) {
            $rules[$def->ruleId] = $def;
        }
        // Repair actions are translated with __(); before `init` the textdomain is not loaded yet,
        // so a registry built that early is used once and not kept.
        if (function_exists('did_action') && did_action('init')) {
            self::$rules = $rules;
        }
        return $rules;
    }

    private static function seed(): array
    {
        // TECH validators (Html / Schema / Seo)
        $singleH1             = 'AEG\Validator\Html\SingleH1Validator';
        $metaDescription      = 'AEG\Validator\Html\MetaDescriptionValidator';
        $canonical            = 'AEG\Validator\Html\CanonicalUrlValidator';
        $headingHierarchy     = 'AEG\Validator\Html\HeadingHierarchyValidator';
        $maxImagePreview      = 'AEG\Validator\Html\MaxImagePreviewValidator';
        $socialPreview        = 'AEG\Validator\Html\SocialPreviewValidator';
        $imageAltText         = 'AEG\Validator\Html\ImageAltTextValidator';
        $articleSchema        = 'AEG\Validator\Schema\ArticleSchemaValidator';
        $faqSchema            = 'AEG\Validator\Schema\FaqSchemaValidator';
        $authorSchema         = 'AEG\Validator\Schema\AuthorSchemaValidator';
        $dateModified         = 'AEG\Validator\Schema\DateModifiedValidator';
        $breadcrumb           = 'AEG\Validator\Schema\BreadcrumbValidator';
        $productSchema        = 'AEG\Validator\Schema\ProductSchemaValidator';
        $articleMandatory     = 'AEG\Validator\Schema\ArticleMandatoryFieldsValidator';
        $mainEntityConflict   = 'AEG\Validator\Schema\MainEntityConflictValidator';

        // M10.7.2 Rich Article parity (alpha25: implemented)
        $descriptionParity    = 'AEG\Validator\Schema\DescriptionParityValidator';
        $aiBlock              = 'AEG\Validator\Html\AiBlockValidator';
        $leadPlacement        = 'AEG\Validator\Html\LeadPlacementValidator';
        $speakableSelector    = 'AEG\Validator\Html\SpeakableSelectorValidator';
        $extensionBaseDup     = 'AEG\Validator\Schema\ExtensionBaseDupValidator';

        // alpha28: manual markup — transition helper (owner decision 2026-11-12)
        $manualMarkup         = 'AEG\Validator\Schema\ManualMarkupValidator';

        // alpha28: AEO/GEO item 5 — small checks (AEG-RULES v1.12)
        $dateParity           = 'AEG\Validator\Schema\DateParityValidator';
        $authorProfile        = 'AEG\Validator\Schema\AuthorProfileValidator';
        $imageConsistency     = 'AEG\Validator\Schema\ImageConsistencyValidator';
        $imageWidth           = 'AEG\Validator\Schema\ImageWidthValidator';
        $dataEntity           = 'AEG\Validator\Html\DataEntityValidator';
        $dataFact             = 'AEG\Validator\Html\DataFactValidator';
        $headingDepth         = 'AEG\Validator\Html\HeadingDepthValidator';
        $articleTypeCheck     = 'AEG\Validator\Schema\ArticleTypeValidator';

        // Schema engine internal executors
        $schema               = 'AEG\Schema\SchemaValidator';
        $guard                = 'AEG\Schema\MapperContractGuard';

        // Graph executor
        $graph                = 'AEG\Graph\GraphValidator';

        return [
            // ─────────────────────────────────────────────────────────────
            // TECH (001–099)
            // ─────────────────────────────────────────────────────────────
            new RuleDefinition('AEG-TECH-001', 'TECH', 'html', 'Single H1', 'ERROR', 'active', $singleH1, 'assisted', __('Keep one H1; change the others to H2', 'aeg-ai-entity-graph')),
            new RuleDefinition('AEG-TECH-002', 'TECH', 'html', 'Single Title', 'ERROR', 'active', self::PENDING, 'assisted', __('Make sure there is a single non-empty title', 'aeg-ai-entity-graph')),
            new RuleDefinition('AEG-TECH-003', 'TECH', 'seo', 'Meta Description presence', 'WARNING', 'active', $metaDescription, 'assisted', __('Fill in the meta description (in Yoast SEO or by hand)', 'aeg-ai-entity-graph')),
            new RuleDefinition('AEG-TECH-004', 'TECH', 'seo', 'Canonical URL', 'ERROR', 'active', $canonical, 'assisted', __('Set a single absolute canonical URL', 'aeg-ai-entity-graph')),
            new RuleDefinition('AEG-TECH-005', 'TECH', 'language', 'Lang attribute', 'WARNING', 'active', self::PENDING, 'auto', __('Set lang from the site locale (ru_RU → ru)', 'aeg-ai-entity-graph')),
            new RuleDefinition('AEG-TECH-006', 'TECH', 'schema', 'Article Schema', 'ERROR', 'active', $articleSchema, 'assisted', __('Generate the Article schema from the Knowledge Graph', 'aeg-ai-entity-graph')),
            new RuleDefinition('AEG-TECH-007', 'TECH', 'schema', 'FAQ Schema', 'WARNING', 'active', $faqSchema, 'assisted', __('Generate the FAQPage schema from FAQ blocks', 'aeg-ai-entity-graph')),
            new RuleDefinition('AEG-TECH-008', 'TECH', 'trust', 'Author', 'WARNING', 'active', $authorSchema, 'assisted', __('Add the post author and a Person entity to the schema', 'aeg-ai-entity-graph')),
            new RuleDefinition('AEG-TECH-009', 'TECH', 'schema', 'dateModified', 'WARNING', 'active', $dateModified, 'auto', __('Fill in dateModified from the date of the last modification', 'aeg-ai-entity-graph')),
            new RuleDefinition('AEG-TECH-010', 'TECH', 'seo', 'Breadcrumb', 'WARNING', 'active', $breadcrumb, 'assisted', __('Generate BreadcrumbList from the section hierarchy', 'aeg-ai-entity-graph')),
            new RuleDefinition('AEG-TECH-011', 'TECH', 'html', 'Heading hierarchy', 'WARNING', 'active', $headingHierarchy, 'assisted', __('Normalise the heading levels', 'aeg-ai-entity-graph')),
            new RuleDefinition('AEG-TECH-012', 'TECH', 'seo', 'Max Image Preview', 'WARNING', 'active', $maxImagePreview, 'assisted', __('Allow large image previews in Google (in the SEO plugin settings or the theme)', 'aeg-ai-entity-graph')),
            // TECH-013, TECH-014 — Reserved (RICH-ARTICLE-DESIGN v1.0 → v1.1 renumbering; per Governance: «Удалённые Rule ID не переиспользуются»).
            new RuleDefinition('AEG-TECH-015', 'TECH', 'seo', 'Social Preview Cards', 'WARNING', 'active', $socialPreview, 'manual', __('Add meta tags for share previews in the SEO plugin (Yoast/Rank Math) or by hand in Header and Footer Scripts: twitter:card/title/description/image or og:title/description/image', 'aeg-ai-entity-graph')),
            new RuleDefinition('AEG-TECH-016', 'TECH', 'accessibility', 'Image Alt-Text Presence', 'WARNING', 'active', $imageAltText, 'manual', __('Add alt text to all significant images (featured image and images in the content) for accessibility (WCAG 2.1) and SEO', 'aeg-ai-entity-graph')),
            // M10.7.2 Rich Article parity (alpha25: executable; AEG-RULES v1.10)
            new RuleDefinition('AEG-TECH-017', 'TECH', 'seo', 'description parity', 'NOTICE', 'active', $descriptionParity, 'manual', __('The meta description of the page and the article description in the markup differ. Usually the meta description is built by an SEO plugin template (title, category, site name) because the post has no description of its own: write it in the SEO plugin (Yoast SEO — the “Meta description” field in the post editor), and AEG will take the same text. If the description is set, check whether the theme or another plugin changes it', 'aeg-ai-entity-graph')),
            new RuleDefinition('AEG-TECH-018', 'TECH', 'html', 'ai-block vocabulary', 'WARNING', 'active', $aiBlock, 'manual', __('Replace data-ai-block values outside the vocabulary (lead/facts/analysis/faq/sources/empty) with allowed ones; the list of values — RICH-ARTICLE-DESIGN §4.1.2', 'aeg-ai-entity-graph')),
            new RuleDefinition('AEG-TECH-019', 'TECH', 'html', 'ai-block lead placement', 'NOTICE', 'active', $leadPlacement, 'manual', __('Move the lead section to the beginning of the post; remove repeated lead sections', 'aeg-ai-entity-graph')),
            new RuleDefinition('AEG-TECH-020', 'TECH', 'seo', 'speakable selectors resolve', 'WARNING', 'active', $speakableSelector, 'manual', __('Remove from the speakable list the selectors without a match in the HTML (filter aeg_speakable_selectors or another markup source) or bring the matching elements back to the page; adding sections is an editorial action', 'aeg-ai-entity-graph')),
            new RuleDefinition('AEG-TECH-021', 'TECH', 'schema', 'extension blocks without base duplicates (except Article)', 'WARNING', 'active', $extensionBaseDup, 'manual', __('Remove from the additional markup (Event, FAQPage, HowTo and the like, usually inserted by hand or from a generator) the properties that repeat the AEG article: headline, datePublished, author, publisher, description — the article already gives them. Page and site nodes (WebPage, WebSite, Organization, Person — for example, the Yoast SEO block) are not checked; Article duplicates — see the repair text of SCHEMA-012 (ARCHITECTURE §1.13)', 'aeg-ai-entity-graph')),
            // alpha28: transition helper for manual JSON-LD (AEG-RULES v1.11)
            new RuleDefinition('AEG-TECH-022', 'TECH', 'schema', 'manual markup: what AEG already gives', 'NOTICE', 'active', $manualMarkup, 'manual', __('Manual markup (JSON-LD inserted by hand, by the theme or by another plugin; not AEG and not the SEO plugin) is phased out — AEG gives the markup. “Can be removed” — the article, page, FAQ and entities that are already in the AEG markup: remove these nodes from the manual block (compare first — if the manual node has data that AEG lacks, for example an address or a phone number, move it to the Site Dictionary or to “Site organization”). “AEG did not find on this post” — add the entity to the AEG Site Dictionary (or a spelling variant to an existing entry), then remove it from the manual block. “FAQ that AEG did not find” — format the questions as a block headed “Frequently asked questions” with the questions in h3; if the page has no questions, remove this markup (visible content only). “AEG does not do this” (services, prices, LocalBusiness, HowTo, events…) — keep it as fine-tuning', 'aeg-ai-entity-graph')),
            // alpha28: AEO/GEO item 5 step 1 (AEG-RULES v1.12)
            new RuleDefinition('AEG-TECH-023', 'TECH', 'schema', 'dates consistent', 'WARNING', 'active', $dateParity, 'manual', __('The publication and modification dates on the page must match the AEG article markup. If a date differs in a manual markup block, remove the article node from it (AEG gives the article). If it differs in the SEO plugin meta tags or in the date the theme shows, check the date settings of that plugin or theme. The time zone of the post does not matter: +03:00 and +00:00 of the same moment are not an error', 'aeg-ai-entity-graph')),
            new RuleDefinition('AEG-TECH-024', 'TECH', 'trust', 'author profile', 'NOTICE', 'active', $authorProfile, 'manual', __('The author markup is built from the WordPress profile. Fill in “Biographical Info” with facts (specialisation, experience) — it goes into the markup as the author description; in “Display name publicly as” choose “First Last”, not the login. Users → Profile (or the profile of the post author)', 'aeg-ai-entity-graph')),
            new RuleDefinition('AEG-TECH-025', 'TECH', 'schema', 'main image consistent', 'WARNING', 'active', $imageConsistency, 'manual', __('The article image in the AEG markup, og:image and the main image on the page must be one full-size file with correct dimensions. Give the post a full-size featured image (AEG takes it); check which image the SEO plugin puts into og:image (Yoast SEO — the “Social” tab in the post editor); if the file does not open, upload it again to the Media Library', 'aeg-ai-entity-graph')),
            new RuleDefinition('AEG-TECH-026', 'TECH', 'seo', 'main image width from 1200 px', 'NOTICE', 'active', $imageWidth, 'manual', __('A recommendation for a large preview (Google Discover), not a requirement for every post: for posts meant for large display, upload an original image at least 1200 px wide and make it the featured image of the post. AEG does not enlarge images', 'aeg-ai-entity-graph')),
            new RuleDefinition('AEG-TECH-027', 'TECH', 'html', 'no data-entity in HTML', 'WARNING', 'active', $dataEntity, 'manual', __('Remove the data-entity, data-entity-id, data-entity-type attributes from the post text (code view in the editor): entities are passed only through the JSON-LD markup that AEG builds. Add the entity you need to the AEG Site Dictionary', 'aeg-ai-entity-graph')),
            new RuleDefinition('AEG-TECH-028', 'TECH', 'html', 'data-fact vocabulary', 'WARNING', 'active', $dataFact, 'manual', __('Replace the data-fact value with confirmed, estimated or disputed', 'aeg-ai-entity-graph')),
            new RuleDefinition('AEG-TECH-029', 'TECH', 'html', 'headings not deeper than H4', 'NOTICE', 'active', $headingDepth, 'manual', __('Raise H5 / H6 headings to H4 or make them a plain paragraph with emphasis: the article hierarchy is H2–H4', 'aeg-ai-entity-graph')),
            new RuleDefinition('AEG-TECH-030', 'TECH', 'schema', 'ambiguous article type', 'NOTICE', 'active', $articleTypeCheck, 'manual', __('The post categories give different article types and no primary category is set: AEG uses Article. Choose the type in the AEG box of the post (“Article type”) or set the primary category in the SEO plugin (Yoast SEO, Rank Math). Category types — AEG → Site organization → Article types', 'aeg-ai-entity-graph')),

            // ─────────────────────────────────────────────────────────────
            // SEO (100–199)
            // ─────────────────────────────────────────────────────────────
            new RuleDefinition('AEG-SEO-100', 'SEO', 'seo', 'Title length', 'WARNING', 'active', self::PENDING, 'assisted', __('Shorten or extend the title to 30–60 characters', 'aeg-ai-entity-graph')),
            new RuleDefinition('AEG-SEO-101', 'SEO', 'seo', 'Meta Description length', 'WARNING', 'active', self::PENDING, 'assisted', __('Bring the description length to 70–160 characters', 'aeg-ai-entity-graph')),
            new RuleDefinition('AEG-SEO-102', 'SEO', 'seo', 'Clean slug', 'NOTICE', 'draft', self::PENDING, 'manual', __('Transliterate the slug; remove parameters from the URL', 'aeg-ai-entity-graph')),

            // ─────────────────────────────────────────────────────────────
            // GRAPH (001–099, within-domain numbering)
            // ─────────────────────────────────────────────────────────────
            new RuleDefinition('AEG-GRAPH-001', 'GRAPH', 'graph', 'Broken edge', 'ERROR', 'active', $graph, 'manual', __('Restore the missing endpoint node or drop the edge', 'aeg-ai-entity-graph')),
            new RuleDefinition('AEG-GRAPH-002', 'GRAPH', 'graph', 'Orphan node', 'WARNING', 'active', $graph, 'manual', __('Link the node to the graph or exclude it from the projection', 'aeg-ai-entity-graph')),
            new RuleDefinition('AEG-GRAPH-003', 'GRAPH', 'graph', 'Unresolved lifecycle status', 'ERROR', 'active', $graph, 'manual', __('Finish the merge/deprecation in the Entity Manager', 'aeg-ai-entity-graph')),
            new RuleDefinition('AEG-GRAPH-004', 'GRAPH', 'graph', 'Empty provenance source', 'ERROR', 'active', $graph, 'manual', __('Fix how GraphBuilder forms the provenance', 'aeg-ai-entity-graph')),
            new RuleDefinition('AEG-GRAPH-005', 'GRAPH', 'graph', 'Weak provenance (generic detected)', 'NOTICE', 'active', $graph, 'assisted', __('Specify the source: the detector name or a manual origin', 'aeg-ai-entity-graph')),
            new RuleDefinition('AEG-GRAPH-006', 'GRAPH', 'graph', 'Dictionary violation', 'ERROR', 'active', $graph, 'manual', __('Register the type in the vocabulary or fix the builder', 'aeg-ai-entity-graph')),
            new RuleDefinition('AEG-GRAPH-007', 'GRAPH', 'graph', 'Duplicate node_id', 'ERROR', 'active', $graph, 'manual', __('Remove the duplication in the GraphBuilder assembly', 'aeg-ai-entity-graph')),
            new RuleDefinition('AEG-GRAPH-008', 'GRAPH', 'graph', 'Duplicate edge', 'WARNING', 'active', $graph, 'manual', __('Deduplicate the edges in the GraphBuilder assembly', 'aeg-ai-entity-graph')),
            new RuleDefinition('AEG-GRAPH-009', 'GRAPH', 'graph', 'Missing Article system node', 'ERROR', 'active', $graph, 'manual', __('Fix the assembly of system nodes in GraphBuilder', 'aeg-ai-entity-graph')),

            // ─────────────────────────────────────────────────────────────
            // SCHEMA (001–099, within-domain numbering)
            // ─────────────────────────────────────────────────────────────
            new RuleDefinition('AEG-SCHEMA-001', 'SCHEMA', 'schema', 'SchemaDocument non-empty and @context constant', 'ERROR', 'active', $schema, 'manual', __('Fix the Mapper/Renderer contract', 'aeg-ai-entity-graph')),
            new RuleDefinition('AEG-SCHEMA-002', 'SCHEMA', 'schema', 'At least one typed node', 'ERROR', 'active', $schema, 'manual', __('Check the Mapper: a document without nodes must not reach the Renderer', 'aeg-ai-entity-graph')),
            new RuleDefinition('AEG-SCHEMA-003', 'SCHEMA', 'schema', 'Unique @id', 'ERROR', 'active', $schema, 'manual', __('Resolve the @id collision', 'aeg-ai-entity-graph')),
            new RuleDefinition('AEG-SCHEMA-004', 'SCHEMA', 'schema', 'No dangling references', 'ERROR', 'active', $schema, 'manual', __('Restore the target node or remove the reference', 'aeg-ai-entity-graph')),
            new RuleDefinition('AEG-SCHEMA-005', 'SCHEMA', 'schema', 'sameAs URL policy', 'ERROR', 'active', $schema, 'manual', __('Fix sameAs in the Entity Storage', 'aeg-ai-entity-graph')),
            new RuleDefinition('AEG-SCHEMA-006', 'SCHEMA', 'schema', 'Lifecycle boundary (MapperContractGuard)', 'WARNING', 'active', $guard, 'manual', __('Resolve the M7 contract violation', 'aeg-ai-entity-graph')),
            new RuleDefinition('AEG-SCHEMA-007', 'SCHEMA', 'schema', 'mainEntity exists', 'ERROR', 'active', $schema, 'manual', __('Fix the MAIN_ENTITY edge or remove the reference', 'aeg-ai-entity-graph')),
            new RuleDefinition('AEG-SCHEMA-008', 'SCHEMA', 'schema', 'Article blocking fields', 'ERROR', 'active', $schema, 'manual', __('Restore the blocking fields in the graph/mapper', 'aeg-ai-entity-graph')),
            new RuleDefinition('AEG-SCHEMA-009', 'SCHEMA', 'schema', 'Article recommended fields', 'WARNING', 'active', $schema, 'assisted', __('Complete the graph properties', 'aeg-ai-entity-graph')),
            new RuleDefinition('AEG-SCHEMA-010', 'SCHEMA', 'schema', 'about/mentions @id uniqueness', 'WARNING', 'active', $schema, 'manual', __('Deduplicate the references in RelationMapper', 'aeg-ai-entity-graph')),
            new RuleDefinition('AEG-SCHEMA-011', 'SCHEMA', 'schema', 'Empty about with entity nodes', 'NOTICE', 'active', $schema, 'manual', __('An editorial decision: check whether the entity should be about (Entity Browser / graph links); AEG does not automate the semantic choice', 'aeg-ai-entity-graph')),
            new RuleDefinition('AEG-SCHEMA-012', 'SCHEMA', 'schema', 'MAIN_ENTITY conflict', 'WARNING', 'active', $mainEntityConflict, 'manual', __('Duplicate Article markup: exactly one Article/NewsArticle node must describe the page. Choose which markup source to keep and turn off the other: (1) manual markup (JSON-LD in Header/Footer Scripts) — remove the manual Article node; (2) Yoast SEO — post editor → “Schema” tab → “Article type” = None (the per-post setting overrides the global one) or for all posts: Content types → Posts → Schema; (3) Rank Math — turn off the Article output in the schema settings. AEG keeps adding entities (Person, Place, Organization) from the knowledge graph and does not interfere with the SEO plugin.', 'aeg-ai-entity-graph')),
            new RuleDefinition('AEG-SCHEMA-013', 'SCHEMA', 'schema', 'Non-publishable node in document', 'ERROR', 'active', $schema, 'manual', __('Remove the guard bypass', 'aeg-ai-entity-graph')),
            new RuleDefinition('AEG-SCHEMA-014', 'SCHEMA', 'schema', 'Product mandatory fields', 'ERROR', 'active', $productSchema, 'assisted', __('Add the mandatory Product fields: name, offers (price, priceCurrency), sku/gtin', 'aeg-ai-entity-graph')),
            new RuleDefinition('AEG-SCHEMA-015', 'SCHEMA', 'schema', 'Article mandatory fields', 'ERROR', 'active', $articleMandatory, 'assisted', __('Add the mandatory Article fields: headline, datePublished, author, publisher', 'aeg-ai-entity-graph')),

            // ─────────────────────────────────────────────────────────────
            // AGENT (500–599)
            // ─────────────────────────────────────────────────────────────
            new RuleDefinition('AEG-AGENT-500', 'AGENT', 'agent_readiness', 'Accessibility Tree validity', 'WARNING', 'active', self::PENDING, 'assisted', __('Fix the semantics: roles, aria attributes', 'aeg-ai-entity-graph')),
            new RuleDefinition('AEG-AGENT-501', 'AGENT', 'agent_readiness', 'Layout Stability (CLS)', 'WARNING', 'active', self::PENDING, 'manual', __('Remove layout shifts', 'aeg-ai-entity-graph')),
            new RuleDefinition('AEG-AGENT-502', 'AGENT', 'agent_readiness', 'llms.txt validity', 'NOTICE', 'active', self::PENDING, 'assisted', __('Bring llms.txt in line with the recommendations', 'aeg-ai-entity-graph')),
            new RuleDefinition('AEG-AGENT-503', 'AGENT', 'agent_readiness', 'WebMCP tools registered', 'NOTICE', 'draft', self::PENDING, 'manual', __('Register the WebMCP tools', 'aeg-ai-entity-graph')),
            new RuleDefinition('AEG-AGENT-504', 'AGENT', 'agent_readiness', 'WebMCP forms coverage', 'NOTICE', 'draft', self::PENDING, 'manual', __('Declare the forms as WebMCP tools', 'aeg-ai-entity-graph')),
            new RuleDefinition('AEG-AGENT-505', 'AGENT', 'agent_readiness', 'WebMCP schemas valid', 'NOTICE', 'draft', self::PENDING, 'manual', __('Fix the WebMCP tool schemas', 'aeg-ai-entity-graph')),
            new RuleDefinition('AEG-AGENT-506', 'AGENT', 'agent_readiness', 'SSR Content availability', 'ERROR', 'active', self::PENDING, 'manual', __('Move rendering to the server (SSR/SSG)', 'aeg-ai-entity-graph')),
        ];
    }
}