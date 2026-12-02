<?php
declare(strict_types=1);

namespace AEG\Context;

/**
 * Builds structured context data from WordPress posts.
 *
 * M10.7.1 (RICH-ARTICLE-DESIGN v1.1 §3.1, §3.2, §4.1):
 *   - description: priority chain (SEO plugin meta description → excerpt → lead section → first paragraph
 *     → 160-char fallback; lead section: v1.2; any active SEO plugin, not only Yoast: v1.3 §3.1.1;
 *     Simple SEO Meta Tags 1.3.0+: its meta description incl. the automatic one: v1.6)
 *   - word_count: regex word count for Cyrillic/Latin
 *   - ai_blocks: scan data-ai-block attribute values (lead/facts/analysis/faq/sources/empty)
 */
class PostContextBuilder
{
    /**
     * Allowed data-ai-block values (RICH-ARTICLE-DESIGN §4.1.2).
     *
     * @var string[]
     */
    private const AI_BLOCK_DICTIONARY = [
        'lead',
        'facts',
        'analysis',
        'faq',
        'sources',
        'empty',
    ];

    /**
     * Default description source chain (RICH-ARTICLE-DESIGN §3.1.1;
     * v1.2: the data-ai-block="lead" section goes before the first
     * paragraph; v1.3: 'seo_meta' — the meta description of the active
     * SEO plugin — replaces 'yoast', which stays accepted as an alias).
     * Overridable via 'aeg_article_description_sources'.
     *
     * @var string[]
     */
    private const DESCRIPTION_SOURCES = [
        'seo_meta',
        'excerpt',
        'lead',
        'first_paragraph',
        'fallback',
    ];

    /**
     * Post meta keys of the editor's meta description in known SEO
     * plugins: Yoast SEO, Rank Math, SEOPress, The SEO Framework,
     * Simple SEO Meta Tags. Used to clear the schema cache when one of
     * them changes (SchemaProjectionCache); the description itself is
     * read only for the plugins active on the site
     * (activeSeoDescriptionSources()).
     *
     * @var string[]
     */
    public const SEO_DESCRIPTION_META_KEYS = [
        '_yoast_wpseo_metadesc',
        'rank_math_description',
        '_seopress_titles_desc',
        '_genesis_description',
        '_simple_seo_description',
    ];

    /**
     * Build post context.
     *
     * The 'content' key holds the plain-text post body
     * (tags stripped) for entity detectors.
     * It must NOT be written to logs.
     *
     * M10.7.1 keys added: description, description_source, word_count, ai_blocks.
     *
     * @param \WP_Post $post WordPress post object.
     *
     * @return array<string, mixed>
     */
    public static function build(\WP_Post $post): array
    {
        $content = wp_strip_all_tags($post->post_content);

        return [
            // Core context (unchanged)
            'post_id'        => $post->ID,
            'post_type'      => $post->post_type,
            'post_status'    => $post->post_status,
            'author_id'      => (int) $post->post_author,
            'title'          => $post->post_title,
            'content'        => $content,
            'content_length' => mb_strlen($content),
            'permalink'      => \AEG\Support\PostPermalink::get($post),
            'date_published' => $post->post_date,
            'date_modified'  => $post->post_modified,
            // alpha27 (variant Г step 4): UTC dates for the markup.
            'date_published_gmt' => $post->post_date_gmt,
            'date_modified_gmt'  => $post->post_modified_gmt,
            'language'       => get_bloginfo('language'),

            // M10.7.1 Rich Article parity
            'description'        => self::computeDescription($post),
            'description_source' => self::computeDescriptionSource($post),
            'word_count'         => self::computeWordCount($content),
            'ai_blocks'          => self::computeAiBlocks($post->post_content),
        ];
    }

    /**
     * Computes description from priority chain (RICH-ARTICLE-DESIGN §3.1.1).
     *
     * Priority:
     * 1. Meta description of the active SEO plugin (Yoast SEO, Rank Math,
     *    SEOPress, The SEO Framework, Simple SEO Meta Tags); optional
     * 2. Manual excerpt (post_excerpt)
     * 3. Lead section (data-ai-block="lead"), M10.7.2
     * 4. First paragraph of content
     * 5. Fallback: first 160 chars of cleaned text
     *
     * Order overridable via filter 'aeg_article_description_sources'.
     *
     * @param \WP_Post $post
     *
     * @return string
     */
    private static function computeDescription(\WP_Post $post): string
    {
        $sources = apply_filters(
            'aeg_article_description_sources',
            self::DESCRIPTION_SOURCES,
            $post
        );

        foreach ($sources as $source) {
            $value = self::fetchDescriptionFromSource($source, $post);
            if ($value !== '') {
                return $value;
            }
        }

        return '';
    }

    /**
     * Records which source produced the description (for provenance).
     *
     * @param \WP_Post $post
     *
     * @return string One of: 'seo_meta' (or the legacy alias 'yoast' when filtered in),
     *                'excerpt', 'lead', 'first_paragraph', 'fallback', 'none'
     */
    private static function computeDescriptionSource(\WP_Post $post): string
    {
        $sources = apply_filters(
            'aeg_article_description_sources',
            self::DESCRIPTION_SOURCES,
            $post
        );

        foreach ($sources as $source) {
            $value = self::fetchDescriptionFromSource($source, $post);
            if ($value !== '') {
                return $source;
            }
        }

        return 'none';
    }

    /**
     * Fetches description from a single source in the priority chain.
     *
     * @param string   $source Source key ('seo_meta' | 'yoast' (alias) | 'excerpt' | 'lead' | 'first_paragraph' | 'fallback')
     * @param \WP_Post $post
     *
     * @return string Cleaned description (fallback step: max 160 chars) or empty string
     */
    private static function fetchDescriptionFromSource(string $source, \WP_Post $post): string
    {
        switch ($source) {
            case 'seo_meta':
            case 'yoast': // legacy key (≤ alpha22), same step
                // Optional step: the editor's per-post meta description
                // in the active SEO plugin, NOT a plugin's post-type
                // template (e.g. Yoast metadesc-{post_type}), which is
                // shared by all posts (§3.1.1).
                return self::seoPluginDescription($post);

            case 'excerpt':
                if (!empty($post->post_excerpt)) {
                    return self::cleanDescription($post->post_excerpt);
                }
                return '';

            case 'lead':
                // M10.7.2: the editor's lead section (data-ai-block="lead").
                return self::leadText($post->post_content);

            case 'first_paragraph':
                // First paragraph with text (an image-only <p> is skipped).
                foreach (self::paragraphs($post->post_content) as $paragraph) {
                    $text = self::cleanDescription($paragraph);
                    if ($text !== '') {
                        return $text;
                    }
                }
                return '';

            case 'fallback':
                // §3.1.4: the only step that truncates (160 chars).
                return self::truncateDescription(self::cleanDescription($post->post_content));

            default:
                return '';
        }
    }

    /**
     * Cleans description text (RICH-ARTICLE-DESIGN §3.1.4).
     *
     * Plugin does NOT modify editorial text beyond cleaning: tags are
     * stripped, HTML entities (&nbsp;, &amp;, …) decoded, whitespace
     * collapsed. The /u flag keeps multibyte (Cyrillic) characters
     * intact. Truncation is applied by the fallback step only.
     *
     * alpha26: shortcodes are removed first, as WordPress does for the
     * automatic excerpt (strip_shortcodes(): registered shortcodes with
     * their enclosed text). A page whose text is only a shortcode
     * ("[wp_sitemap_page]", "[foogallery id=…]", "[newsletter]") gets no
     * description from its text — the next source or none — and a first
     * paragraph that is only an image caption ("[caption …]…[/caption]")
     * is skipped for the next one (MnSVU.org: 4 pages, 3 posts). A stray
     * closing tag ("[/caption]") is dropped too; an unregistered shortcode
     * stays, as WordPress prints it on the page as text.
     *
     * @param string $text
     *
     * @return string
     */
    private static function cleanDescription(string $text): string
    {
        if (function_exists('strip_shortcodes')) {
            $text = strip_shortcodes($text);
            $text = (string) preg_replace('/\[\/[a-z][a-z0-9_-]*\]/i', ' ', $text);
        }
        $text = wp_strip_all_tags($text);
        $text = html_entity_decode($text, ENT_QUOTES | ENT_HTML5, 'UTF-8');
        $text = (string) preg_replace('/\s+/u', ' ', $text);

        return trim($text);
    }

    /**
     * Inner HTML of the content's <p> paragraphs, in order.
     *
     * Classic-editor content stores paragraphs as blank-line separated
     * text without <p> tags (WordPress adds them on output); such
     * content is passed through wpautop() first, exactly as
     * the_content renders it.
     *
     * @param string $content Raw post_content.
     *
     * @return string[]
     */
    private static function paragraphs(string $content): array
    {
        if (! preg_match('/<p[\s>]/i', $content) && function_exists('wpautop')) {
            $content = wpautop($content);
        }

        preg_match_all('/<p[^>]*>(.*?)<\/p>/is', $content, $matches);

        return $matches[1] ?? [];
    }

    /**
     * Text of the first data-ai-block="lead" section (RICH-ARTICLE-DESIGN
     * v1.2 §3.1.1), cleaned like any other source; not truncated.
     *
     * Headings inside the section are dropped (a heading is not
     * description text). Regex scan, no DOM parser (§4.1.3). When the
     * lead section contains a nested element of the same tag (e.g. a
     * <section> inside the lead <section>), the text is read up to the
     * first closing tag of that name.
     *
     * @param string $content Raw post_content.
     *
     * @return string Cleaned lead text or empty string.
     */
    private static function leadText(string $content): string
    {
        if (! preg_match(
            '/<([a-z][a-z0-9]*)\b[^>]*\bdata-ai-block\s*=\s*(["\'])lead\2[^>]*>(.*?)<\/\1\s*>/is',
            $content,
            $matches
        )) {
            return '';
        }

        $inner = (string) preg_replace('/<h([1-6])\b[^>]*>.*?<\/h\1\s*>/is', ' ', $matches[3]);

        return self::cleanDescription($inner);
    }

    /**
     * Truncates a cleaned description to 160 chars (fallback step only, §3.1.4).
     *
     * @param string $text Cleaned text.
     *
     * @return string
     */
    private static function truncateDescription(string $text): string
    {
        if (mb_strlen($text) > 160) {
            $text = rtrim(mb_substr($text, 0, 157)) . '...';
        }

        return $text;
    }

    /**
     * The editor's meta description from the active SEO plugin(s), in
     * priority order; '' when none is set.
     *
     * Only plugins active on the site are read: a value left in post
     * meta by a deactivated plugin is not output as <meta name=
     * "description">, so it must not become the Schema description
     * either (AEG-TECH-017 parity).
     *
     * @param \WP_Post $post Post.
     *
     * @return string Cleaned description or ''.
     */
    private static function seoPluginDescription(\WP_Post $post): string
    {
        foreach (self::activeSeoDescriptionSources() as $metaKey => $plugin) {
            /*
             * Simple SEO Meta Tags 1.3.0+ gives the exact text of its
             * <meta name="description">, the automatic one included
             * (excerpt → lead section → first paragraphs, 160 chars): the
             * Schema description then matches the meta tag byte for byte
             * (AEG-TECH-017) even when the Description field is empty.
             */
            if ('simple_seo_meta' === $plugin && is_callable(['Simple_SEO_Meta', 'get_description'])) {
                $text = self::cleanDescription((string) \Simple_SEO_Meta::get_description($post));
                if ($text !== '') {
                    return $text;
                }
                continue;
            }

            $raw = get_post_meta($post->ID, (string) $metaKey, true);
            if (! is_string($raw) || trim($raw) === '') {
                continue;
            }

            $text = self::cleanDescription(self::resolveSeoVariables($raw, (string) $plugin, $post));
            if ($text !== '') {
                return $text;
            }
        }

        return '';
    }

    /**
     * Meta description fields of the SEO plugins active on the site.
     *
     * Simple SEO Meta Tags counts only while it is not paused by another
     * SEO plugin (it then outputs nothing). Extendable via the
     * 'aeg_seo_description_meta_keys' filter (meta key => plugin slug).
     *
     * @return array<string, string> meta key => plugin slug, in priority order.
     */
    public static function activeSeoDescriptionSources(): array
    {
        $sources = [];

        if (class_exists('WPSEO_Options') || defined('WPSEO_VERSION')) {
            $sources['_yoast_wpseo_metadesc'] = 'yoast';
        }
        if (defined('RANK_MATH_VERSION') || class_exists('RankMath')) {
            $sources['rank_math_description'] = 'rank_math';
        }
        if (defined('SEOPRESS_VERSION')) {
            $sources['_seopress_titles_desc'] = 'seopress';
        }
        if (defined('THE_SEO_FRAMEWORK_VERSION')) {
            $sources['_genesis_description'] = 'the_seo_framework';
        }
        if (class_exists('Simple_SEO_Meta')
            && (! method_exists('Simple_SEO_Meta', 'conflicting_seo_plugin')
                || '' === (string) \Simple_SEO_Meta::conflicting_seo_plugin())
        ) {
            $sources['_simple_seo_description'] = 'simple_seo_meta';
        }

        $filtered = apply_filters('aeg_seo_description_meta_keys', $sources);

        return is_array($filtered) ? $filtered : $sources;
    }

    /**
     * Resolves the template variables a plugin allows in its meta
     * description; a value that still holds unresolved variables is
     * dropped ('') so the chain moves on instead of publishing raw
     * "%%title%%" / "%title%" text.
     *
     * @param string   $text   Raw meta description.
     * @param string   $plugin Plugin slug from activeSeoDescriptionSources().
     * @param \WP_Post $post   Post.
     *
     * @return string
     */
    private static function resolveSeoVariables(string $text, string $plugin, \WP_Post $post): string
    {
        if ('yoast' === $plugin) {
            return self::resolveYoastVariables($text, $post);
        }

        if ('rank_math' === $plugin) {
            // Rank Math variables: %title%, %sep%, %excerpt%…
            if (preg_match('/%[a-z0-9_-]+%/i', $text)
                && class_exists('\RankMath\Helper')
                && method_exists('\RankMath\Helper', 'replace_vars')
            ) {
                try {
                    $text = (string) \RankMath\Helper::replace_vars($text, $post);
                } catch (\Throwable $e) {
                    return ''; // a third-party API change must not break post saving
                }
            }
            return preg_match('/%[a-z0-9_-]+%/i', $text) ? '' : $text;
        }

        // SEOPress (%%var%%) and others: keep plain text only.
        return false === strpos($text, '%%') ? $text : '';
    }

    /**
     * Resolves Yoast %%variables%% in a manual meta description.
     *
     * Uses Yoast's own wpseo_replace_vars() when available. A value
     * that still holds unresolved variables is dropped (empty string),
     * so the chain moves on to the next source instead of publishing
     * raw "%%title%%" text.
     *
     * @param string   $text Raw meta description.
     * @param \WP_Post $post Post.
     *
     * @return string
     */
    private static function resolveYoastVariables(string $text, \WP_Post $post): string
    {
        if (false === strpos($text, '%%')) {
            return $text;
        }

        if (function_exists('wpseo_replace_vars')) {
            $text = (string) wpseo_replace_vars($text, $post);
        }

        return false === strpos($text, '%%') ? $text : '';
    }

    /**
     * Computes word count using regex for Cyrillic and Latin (RICH-ARTICLE-DESIGN §3.2.1).
     *
     * Pattern /[а-яёa-z0-9]+/iu correctly handles Cyrillic, Latin, digits, and hyphens.
     *
     * @param string $content Plain-text post content (tags stripped)
     *
     * @return int Word count (0 if empty)
     */
    private static function computeWordCount(string $content): int
    {
        if ($content === '') {
            return 0;
        }

        $count = preg_match_all('/[а-яёa-z0-9]+/iu', $content);

        return $count !== false ? $count : 0;
    }

    /**
     * Scans content for data-ai-block attribute values (RICH-ARTICLE-DESIGN §4.1).
     *
     * Returns:
     * - values: ordered list of attribute values (lowercased)
     * - lead_first: true if first value is 'lead'
     * - lead_duplicates: count of 'lead' occurrences
     *
     * Scan without DOM parser: regex for determinism and cheapness (executed on save_post).
     *
     * @param string $rawContent Raw post_content (with HTML tags)
     *
     * @return array{values: string[], lead_first: bool, lead_duplicates: int}
     */
    private static function computeAiBlocks(string $rawContent): array
    {
        // Regex scan for data-ai-block attribute values (§4.1.3)
        preg_match_all('/data-ai-block=["\']([^"\']+)["\']/i', $rawContent, $matches);

        $rawValues = $matches[1] ?? [];
        $values = array_map('strtolower', $rawValues);

        // Filter to dictionary values only (out-of-dictionary values flagged by TECH-018)
        $dictionaryValues = array_values(
            array_filter($values, fn(string $v): bool => in_array($v, self::AI_BLOCK_DICTIONARY, true))
        );

        $leadFirst = !empty($dictionaryValues) && $dictionaryValues[0] === 'lead';
        $leadDuplicates = count(array_filter($dictionaryValues, fn(string $v): bool => $v === 'lead'));

        return [
            'values'          => $dictionaryValues,
            'lead_first'      => $leadFirst,
            'lead_duplicates' => $leadDuplicates,
        ];
    }
}