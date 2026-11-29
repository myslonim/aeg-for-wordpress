<?php
/**
 * Schema.org FAQPage typed DTO (v1.2 §5.3 / R4 milestone).
 *
 * Companion class for FaqMapper: the sole consumer that instantiates this
 * node via `new SchemaFAQPage($faqPageId)` inside mapAllFaqs(). Carries no
 * business logic beyond structural typing; all aggregation/validation lives
 * in FaqMapper upstream. Serialized by SchemaRenderer.typedPayload() via
 * generic properties passthrough — NO special instanceof branch required
 * (unlike SchemaImageObject/GeoCoordinates/PostalAddress/ListItem which
 * expose discrete public fields needing explicit serialization). The
 * mainEntity array populated by FaqMapper flows through serializeValue()
 * recursion natively as nested associative arrays with their own @type keys.
 *
 * Extends base SchemaNode following conventions observed among SchemaPerson,
 * SchemaOrganization, SchemaPlace siblings (constructor signature pattern,
 * property bag initialization, type assignment). Constructor accepts nullable
 * id because SchemaUriBuilder.entityIdFromNodeId() may return '' when
 * permalink/graph context unavailable; empty-string normalization to null is
 * handled BOTH by caller (FaqMapper) AND defensively here (M4 optimization)
 * — belt-and-suspenders approach preventing malformed JSON-LD (@id:"") at any
 * integration boundary while respecting omission-over-emptiness principle (§2.5).
 *
 * NAMING DECISION (review item M2): class named SchemaFAQPage (ALL-CAPS FAQ)
 * rather than SchemaFaqPage (camelCase), despite codebase-wide 'Faq' convention
 * elsewhere (FaqMapper, FaqSchemaValidator, planned FaqDetector, data-ai-block="faq").
 * Rationale: mirrors Schema.org canonical type name exactly, consistent with
 * sibling DTOs SchemaPerson/SchemaOrganization/SchemaPlace which also match
 * external vocabulary casing. Deviation from internal camelCase is deliberate
 * and documented here so future CS-linter exceptions or renames have context.
 * If project adopts automated naming-convention enforcement, add exemption rule
 * for this file referencing ARCHITECTURE §1.2 (Schema.org output fidelity >
 * internal style consistency for externally-defined types).
 *
 * VERIFY BEFORE ACTIVATION — see FaqMapper.php header for FULL prerequisite
 * checklist (items 1–10). This file depends specifically on items covering
 * SchemaNode contract and Renderer behavior:
 *
 *   [B1] Base SchemaNode::__construct(string $type, ?string $id = null,
 *        ?string $name = null, array $properties = []) signature CONFIRMED
 *        empirically via sed -n '44,60p' src/Schema/SchemaNode.php on
 *        SVU.by staging (alpha17 deployment state, 2026-10-25). Four parameters
 *        total; fourth has default []. Current three-argument parent call remains
 *        valid due to PHP default-parameter semantics, but explicit four-arg
 *        form recommended for atomic-initialization clarity during activation PR.
 *
 *   [B2] SchemaNode declared `abstract class`, NOT `final` — confirmed via
 *        grep '^class \|^abstract class \|^final class ' src/Schema/SchemaNode.php
 *        returning line 17: `abstract class SchemaNode`. Therefore
 *        `extends SchemaNode` is legal; load-time fatal excluded.
 *
 *   [B3] SchemaNode::$properties declared PUBLIC — confirmed via sed output
 *        showing `public array $properties = [];` alongside other public
 *        property declarations ($type/$id/$name). Direct write access from
 *        FaqMapper (`$faqPage->properties['mainEntity'] = ...`) therefore
 *        safe without accessor-method indirection.
 *
 *   [B4] SchemaRenderer::typedPayload() routes unknown/non-whitelisted classes
 *        (including SchemaFAQPage) through GENERIC PROPERTIES PASSTHROUGH
 *        (line 118: unconditional foreach after instanceof chain for ImageObject/
 *        GeoCoordinates/PostalAddress/ListItem). Silent drop impossible under
 *        current implementation; inline acceptedAnswer strategy compatible
 *        natively via serializeValue() recursion handling nested assoc arrays.
 *
 *   [B5] Downstream validator defect-detection mechanism referenced in comments
 *        ("caught immediately") should be verified to exist under whatever name
 *        implements it today; if renamed/refactored across releases, update
 *        comment references accordingly (do not assume specific method names
 *        persist — e.g., avoid hardcoding "defectOf()" in prose since refactors happen).
 *
 *   [NEW-GUARD] MapperContractGuard.guard() filters ONLY nodes where
 *        $node->isEntity() returns true (confirmed via reading guard source:
 *        conditional wraps status-check inside isEntity() predicate). Since
 *        NodeType::QUESTION will reside under NodeCategory::CONTENT (per R4 spec
 *        section 3 decision), auto-detected questions bypass lifecycle-status
 *        gating automatically — no artificial status='detected' definitions needed.
 *        Verify GraphNode.isEntity() implementation matches assumption before wiring.
 *
 * DO NOT ADD TO legacy-autoload.php UNTIL PREREQUISITES ARE COMPLETE
 * (see FaqMapper.php header for authoritative numbered list). Unlike PSR-4
 * autoloading (lazy, on-first-reference), legacy-autoload.php uses eager
 * require_once at boot: adding this file mechanically loads the class definition
 * immediately, requiring SchemaNode to ALREADY BE LOADED earlier in the same
 * require block. Incorrect ordering causes ClassNotFound fatal at startup,
 * taking down the entire plugin. Therefore:
 *   - Dormant existence on disk = SAFE (never touched until wired).
 *   - Addition to legacy-autoload.php = UNSAFE until BOTH files are ready AND
 *     require-order guarantees SchemaNode precedes SchemaFAQPage.
 * Prefer keeping both out of autoload entirely until full activation chain
 * (NodeType extension + Detector wiring + Composer injection) is validated
 * end-to-end on staging first.
 *
 * RECOMMENDED FUTURE OPTIMIZATION (not blocking current commit): leverage
 * SchemaNode's fourth constructor parameter for atomic initialization:
 *   new SchemaFAQPage($id, ['mainEntity' => $questions])
 * instead of two-step creation+mutation:
 *   $page = new SchemaFAQPage($id); $page->properties['mainEntity'] = $questions;
 * Benefits: immutable-style construction eliminates window between object
 * creation and data population; simplifies tracing origin of mainEntity values;
 * aligns with EntityMapper patterns where applicable. Requires corresponding
 * diff in FaqMapper.mapAllFaqs() during activation phase. Deferred intentionally
 * per YAGNI (§7): current two-step works correctly; optimization belongs in
 * activation PR alongside NodeType/Detector changes, not dormant-code commit.
 *
 * CRITICAL CAVEAT FOR ATOMIC-INIT PATH (expert review m1): Before switching
 * from two-step mutation to single-call atomic init, MUST verify that
 * SchemaNode::__construct BODY actually executes `$this->properties = $properties;`
 * (not merely accepting the parameter silently). If parent ignores 4th arg,
 * atomic init would produce FAQPage WITHOUT mainEntity → SCHEMA-007 ERROR
 * downstream. Current sed evidence shows signature only; body inspection
 * pending activation prep. Until confirmed, retain two-step path exclusively.
 *
 * @package AEG\Schema
 * @since   1.0.0-alpha18 (file created; activation deferred to v1.2 §5.3)
 */
declare(strict_types=1);

namespace AEG\Schema;

final class SchemaFAQPage extends SchemaNode
{
    /**
     * Construct a FAQPage schema node.
     *
     * @param string|null          $id         Global identifier (@id) or null when omitted.
     *                                         Null-safe per prereq verification above: Renderer
     *                                         drops null/'' ids silently (omission over emptiness,
     *                                         §2.5). Defensive whitespace-normalization applied
     *                                         here regardless of caller discipline (belt-and-suspenders).
     * @param array<string,mixed>  $properties Initial property bag (e.g. ['mainEntity'=>[...]]).
     *                                         Optional; defaults to [] enabling post-construction
     *                                         mutation path used by current FaqMapper implementation.
     *                                         Atomic-initialization variant preferred during activation
     *                                         (see RECOMMENDED FUTURE OPTIMIZATION note above).
     */
    public function __construct(?string $id = null, array $properties = [])
    {
        // Belt-and-suspenders defense-in-depth against malformed @id leaking
        // into JSON-LD output even if upstream normalizer misses edge cases
        // (empty string OR whitespace-only). Cost: one trim()+comparison;
        // Benefit: eliminates entire class of silent SEO-quality regressions
        // attributable to invalid identifiers. Note: FaqMapper currently
        // generates 'faq:<post_id>' which never contains leading/trailing
        // whitespace, so this guard protects against hypothetical future
        // consumers rather than fixing known defects.
        $normalizedId = (null === $id || '' === trim($id)) ? null : $id;

        // Type literal 'FAQPage' mirrors NodeType-controlled-dictionary style:
        // uppercase PascalCase matching Schema.org canonical type name exactly.
        // No constant indirection needed here because unlike graph node types,
        // schema output types are NOT governed by GRAPH-BUILDER-DESIGN.md —
        // they follow Schema.org specification directly (ARCHITECTURE §1.2,
        // task "генерацию Schema.org JSON-LD"). Changing this string would be
        // a spec violation caught by downstream validator logic (verify current
        // implementation name during activation prep; avoid hardcoding method
        // names like defectOf() in comments since refactors happen).
        parent::__construct('FAQPage', $normalizedId, null, $properties);
    }
}