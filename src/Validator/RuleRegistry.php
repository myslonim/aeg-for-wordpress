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
        self::boot();
        return self::$rules;
    }

    public static function get(string $ruleId): ?RuleDefinition
    {
        self::boot();
        return self::$rules[$ruleId] ?? null;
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
        self::boot();
        $out = [];
        foreach (self::$rules as $id => $def) {
            if ($domain === $def->domain) {
                $out[$id] = $def;
            }
        }
        return $out;
    }

    private static function boot(): void
    {
        if (null !== self::$rules) {
            return;
        }
        $self = [];
        foreach (self::seed() as $def) {
            $self[$def->ruleId] = $def;
        }
        self::$rules = $self;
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
            new RuleDefinition('AEG-TECH-001', 'TECH', 'html', 'Single H1', 'ERROR', 'active', $singleH1, 'assisted', 'Оставить один H1; остальные заменить на H2'),
            new RuleDefinition('AEG-TECH-002', 'TECH', 'html', 'Single Title', 'ERROR', 'active', self::PENDING, 'assisted', 'Обеспечить единственный непустой title'),
            new RuleDefinition('AEG-TECH-003', 'TECH', 'seo', 'Meta Description presence', 'WARNING', 'active', $metaDescription, 'assisted', 'Заполнить мета-описание (через Yoast SEO или вручную)'),
            new RuleDefinition('AEG-TECH-004', 'TECH', 'seo', 'Canonical URL', 'ERROR', 'active', $canonical, 'assisted', 'Установить единственный абсолютный canonical'),
            new RuleDefinition('AEG-TECH-005', 'TECH', 'language', 'Lang attribute', 'WARNING', 'active', self::PENDING, 'auto', 'Установить lang из локали сайта (ru_RU → ru)'),
            new RuleDefinition('AEG-TECH-006', 'TECH', 'schema', 'Article Schema', 'ERROR', 'active', $articleSchema, 'assisted', 'Сгенерировать Article-схему из Knowledge Graph'),
            new RuleDefinition('AEG-TECH-007', 'TECH', 'schema', 'FAQ Schema', 'WARNING', 'active', $faqSchema, 'assisted', 'Сгенерировать FAQPage-схему из FAQ-блоков'),
            new RuleDefinition('AEG-TECH-008', 'TECH', 'trust', 'Author', 'WARNING', 'active', $authorSchema, 'assisted', 'Добавить автора публикации и Person-сущность в схему'),
            new RuleDefinition('AEG-TECH-009', 'TECH', 'schema', 'dateModified', 'WARNING', 'active', $dateModified, 'auto', 'Заполнить dateModified из даты последней модификации'),
            new RuleDefinition('AEG-TECH-010', 'TECH', 'seo', 'Breadcrumb', 'WARNING', 'active', $breadcrumb, 'assisted', 'Сгенерировать BreadcrumbList из иерархии разделов'),
            new RuleDefinition('AEG-TECH-011', 'TECH', 'html', 'Heading hierarchy', 'WARNING', 'active', $headingHierarchy, 'assisted', 'Нормализовать уровни заголовков'),
            new RuleDefinition('AEG-TECH-012', 'TECH', 'seo', 'Max Image Preview', 'WARNING', 'active', $maxImagePreview, 'assisted', 'Разрешить крупные превью изображений в Google (через настройки SEO-плагина или тему)'),
            // TECH-013, TECH-014 — Reserved (RICH-ARTICLE-DESIGN v1.0 → v1.1 renumbering; per Governance: «Удалённые Rule ID не переиспользуются»).
            new RuleDefinition('AEG-TECH-015', 'TECH', 'seo', 'Social Preview Cards', 'WARNING', 'active', $socialPreview, 'manual', 'Добавить метатеги для превью при расшаривании через SEO-плагин (Yoast/Rank Math) или вручную в Header and Footer Scripts: twitter:card/title/description/image или og:title/description/image'),
            new RuleDefinition('AEG-TECH-016', 'TECH', 'accessibility', 'Image Alt-Text Presence', 'WARNING', 'active', $imageAltText, 'manual', 'Добавить alt-текст ко всем значимым изображениям (featured image и изображения в контенте) для доступности (WCAG 2.1) и SEO'),
            // M10.7.2 Rich Article parity (alpha25: executable; AEG-RULES v1.10)
            new RuleDefinition('AEG-TECH-017', 'TECH', 'seo', 'description parity', 'NOTICE', 'active', $descriptionParity, 'manual', 'Мета-описание страницы и описание статьи в разметке различаются. Обычно мета-описание собрано шаблоном SEO-плагина (заголовок, рубрика, название сайта), потому что у записи нет своего описания: напишите его в SEO-плагине (Yoast SEO — поле «Мета-описание» в редакторе записи), и AEG возьмёт тот же текст. Если описание задано, проверьте, не изменено ли оно темой или другим плагином'),
            new RuleDefinition('AEG-TECH-018', 'TECH', 'html', 'ai-block vocabulary', 'WARNING', 'active', $aiBlock, 'manual', 'Заменить значения data-ai-block вне словаря (lead/facts/analysis/faq/sources/empty) на допустимые; список значений — RICH-ARTICLE-DESIGN §4.1.2'),
            new RuleDefinition('AEG-TECH-019', 'TECH', 'html', 'ai-block lead placement', 'NOTICE', 'active', $leadPlacement, 'manual', 'Переместить секцию lead в начало публикации; удалить повторные lead-секции'),
            new RuleDefinition('AEG-TECH-020', 'TECH', 'seo', 'speakable selectors resolve', 'WARNING', 'active', $speakableSelector, 'manual', 'Убрать из speakable-списка селекторы без совпадения в HTML (фильтр aeg_speakable_selectors или другой источник разметки) либо вернуть на страницу соответствующие элементы; добавление секций — редакционное действие'),
            new RuleDefinition('AEG-TECH-021', 'TECH', 'schema', 'extension-блоки без дублей базы (кроме Article)', 'WARNING', 'active', $extensionBaseDup, 'manual', 'Уберите из дополнительной разметки (Event, FAQPage, HowTo и т. п., обычно вставленной вручную или из генератора) свойства, которые повторяют статью AEG: headline, datePublished, author, publisher, description — их уже даёт статья. Узлы страницы и сайта (WebPage, WebSite, Organization, Person — например, блок Yoast SEO) не проверяются; Article-дубли — по repair-тексту SCHEMA-012 (ARCHITECTURE §1.13)'),
            // alpha28: transition helper for manual JSON-LD (AEG-RULES v1.11)
            new RuleDefinition('AEG-TECH-022', 'TECH', 'schema', 'ручная разметка: что уже даёт AEG', 'NOTICE', 'active', $manualMarkup, 'manual', 'Ручная разметка (JSON-LD, вставленный вручную, темой или другим плагином; не AEG и не SEO-плагин) постепенно убирается — разметку даёт AEG. «Можно удалить» — статья, страница, FAQ и сущности, которые уже есть в разметке AEG: удалите эти узлы из ручного блока (сначала сравните — если в ручном узле есть данные, которых нет у AEG, например адрес или телефон, перенесите их в Словарь или «Организацию сайта»). «AEG не нашёл на этой записи» — добавьте сущность в Словарь AEG (или вариант написания в существующую запись), затем удалите её из ручного блока. «FAQ, которого AEG не нашёл» — оформите вопросы блоком с заголовком «Часто задаваемые вопросы» и вопросами в h3; если вопросов на странице нет, удалите эту разметку (только видимый контент). «AEG этого не делает» (услуги, цены, LocalBusiness, HowTo, события…) — оставьте как тонкую настройку'),
            // alpha28: AEO/GEO item 5 step 1 (AEG-RULES v1.12)
            new RuleDefinition('AEG-TECH-023', 'TECH', 'schema', 'даты согласованы', 'WARNING', 'active', $dateParity, 'manual', 'Даты публикации и изменения на странице должны совпадать с разметкой статьи AEG. Если дата другая в ручном блоке разметки — удалите из него узел статьи (статью даёт AEG). Если в метатегах SEO-плагина или в дате, которую показывает тема, — проверьте настройки дат этого плагина или темы. Часовой пояс записи не важен: +03:00 и +00:00 одного и того же момента — не ошибка'),
            new RuleDefinition('AEG-TECH-024', 'TECH', 'trust', 'профиль автора', 'NOTICE', 'active', $authorProfile, 'manual', 'Разметка автора строится из профиля WordPress. Заполните «Биографию» фактами (специализация, опыт) — она попадает в разметку как описание автора; в поле «Отображать как» выберите «Имя Фамилия», а не логин. Пользователи → Профиль (или профиль автора записи)'),
            new RuleDefinition('AEG-TECH-025', 'TECH', 'schema', 'главное изображение согласовано', 'WARNING', 'active', $imageConsistency, 'manual', 'Картинка статьи в разметке AEG, og:image и главная картинка на странице должны быть одним файлом полного размера с верными размерами. Задайте записи миниатюру полного размера (AEG берёт её); проверьте, какую картинку SEO-плагин ставит в og:image (Yoast SEO — вкладка «Соцсети» в редакторе записи); если файл не открывается — загрузите его заново в Медиафайлы'),
            new RuleDefinition('AEG-TECH-026', 'TECH', 'seo', 'ширина главного изображения от 1200 px', 'NOTICE', 'active', $imageWidth, 'manual', 'Рекомендация для крупного превью (Google Discover), не требование к каждой записи: для материалов, рассчитанных на крупный показ, загрузите оригинал картинки шириной от 1200 px и сделайте его миниатюрой записи. AEG картинку не увеличивает'),
            new RuleDefinition('AEG-TECH-027', 'TECH', 'html', 'без data-entity в HTML', 'WARNING', 'active', $dataEntity, 'manual', 'Удалите атрибуты data-entity, data-entity-id, data-entity-type из текста записи (режим кода в редакторе): сущности передаются только через разметку JSON-LD, которую строит AEG. Нужную сущность добавьте в Словарь AEG'),
            new RuleDefinition('AEG-TECH-028', 'TECH', 'html', 'словарь data-fact', 'WARNING', 'active', $dataFact, 'manual', 'Замените значение data-fact на confirmed (подтверждено), estimated (оценка) или disputed (оспаривается)'),
            new RuleDefinition('AEG-TECH-029', 'TECH', 'html', 'заголовки не глубже H4', 'NOTICE', 'active', $headingDepth, 'manual', 'Поднимите заголовки H5 / H6 до H4 или оформите их обычным абзацем с выделением: иерархия статьи — H2–H4'),
            new RuleDefinition('AEG-TECH-030', 'TECH', 'schema', 'тип статьи неоднозначен', 'NOTICE', 'active', $articleTypeCheck, 'manual', 'Рубрики записи дают разные типы статьи, а основная рубрика не задана: AEG ставит Article. Выберите тип в блоке AEG записи («Тип статьи») или задайте основную рубрику в SEO-плагине (Yoast SEO, Rank Math). Типы рубрик — AEG → Организация сайта → Типы статей'),

            // ─────────────────────────────────────────────────────────────
            // SEO (100–199)
            // ─────────────────────────────────────────────────────────────
            new RuleDefinition('AEG-SEO-100', 'SEO', 'seo', 'Title length', 'WARNING', 'active', self::PENDING, 'assisted', 'Сократить или дополнить title до диапазона 30–60 символов'),
            new RuleDefinition('AEG-SEO-101', 'SEO', 'seo', 'Meta Description length', 'WARNING', 'active', self::PENDING, 'assisted', 'Привести длину description к диапазону 70–160 символов'),
            new RuleDefinition('AEG-SEO-102', 'SEO', 'seo', 'Clean slug', 'NOTICE', 'draft', self::PENDING, 'manual', 'Транслитерировать slug; убрать параметры из URL'),

            // ─────────────────────────────────────────────────────────────
            // GRAPH (001–099, within-domain numbering)
            // ─────────────────────────────────────────────────────────────
            new RuleDefinition('AEG-GRAPH-001', 'GRAPH', 'graph', 'Broken edge', 'ERROR', 'active', $graph, 'manual', 'Восстановить недостающий узел-эндпоинт либо исключить ребро'),
            new RuleDefinition('AEG-GRAPH-002', 'GRAPH', 'graph', 'Orphan node', 'WARNING', 'active', $graph, 'manual', 'Связать узел с графом либо исключить из проекции'),
            new RuleDefinition('AEG-GRAPH-003', 'GRAPH', 'graph', 'Unresolved lifecycle status', 'ERROR', 'active', $graph, 'manual', 'Завершить merge/deprecation через Entity Manager'),
            new RuleDefinition('AEG-GRAPH-004', 'GRAPH', 'graph', 'Empty provenance source', 'ERROR', 'active', $graph, 'manual', 'Исправить формирование provenance в GraphBuilder'),
            new RuleDefinition('AEG-GRAPH-005', 'GRAPH', 'graph', 'Weak provenance (generic detected)', 'NOTICE', 'active', $graph, 'assisted', 'Уточнить источник: имя детектора либо manual-происхождение'),
            new RuleDefinition('AEG-GRAPH-006', 'GRAPH', 'graph', 'Dictionary violation', 'ERROR', 'active', $graph, 'manual', 'Зарегистрировать тип в словаре либо исправить builder'),
            new RuleDefinition('AEG-GRAPH-007', 'GRAPH', 'graph', 'Duplicate node_id', 'ERROR', 'active', $graph, 'manual', 'Устранить дубликацию в сборке GraphBuilder'),
            new RuleDefinition('AEG-GRAPH-008', 'GRAPH', 'graph', 'Duplicate edge', 'WARNING', 'active', $graph, 'manual', 'Дедуплицировать рёбра в сборке GraphBuilder'),
            new RuleDefinition('AEG-GRAPH-009', 'GRAPH', 'graph', 'Missing Article system node', 'ERROR', 'active', $graph, 'manual', 'Исправить сборку system-узлов GraphBuilder'),

            // ─────────────────────────────────────────────────────────────
            // SCHEMA (001–099, within-domain numbering)
            // ─────────────────────────────────────────────────────────────
            new RuleDefinition('AEG-SCHEMA-001', 'SCHEMA', 'schema', 'SchemaDocument non-empty and @context constant', 'ERROR', 'active', $schema, 'manual', 'Исправить контракт Mapper/Renderer'),
            new RuleDefinition('AEG-SCHEMA-002', 'SCHEMA', 'schema', 'At least one typed node', 'ERROR', 'active', $schema, 'manual', 'Проверить Mapper: документ без узлов не должен достигать Renderer'),
            new RuleDefinition('AEG-SCHEMA-003', 'SCHEMA', 'schema', 'Unique @id', 'ERROR', 'active', $schema, 'manual', 'Устранить коллизию @id'),
            new RuleDefinition('AEG-SCHEMA-004', 'SCHEMA', 'schema', 'No dangling references', 'ERROR', 'active', $schema, 'manual', 'Восстановить целевой узел либо убрать ссылку'),
            new RuleDefinition('AEG-SCHEMA-005', 'SCHEMA', 'schema', 'sameAs URL policy', 'ERROR', 'active', $schema, 'manual', 'Исправить sameAs в Entity Storage'),
            new RuleDefinition('AEG-SCHEMA-006', 'SCHEMA', 'schema', 'Lifecycle boundary (MapperContractGuard)', 'WARNING', 'active', $guard, 'manual', 'Устранить нарушение контракта M7'),
            new RuleDefinition('AEG-SCHEMA-007', 'SCHEMA', 'schema', 'mainEntity exists', 'ERROR', 'active', $schema, 'manual', 'Исправить ребро MAIN_ENTITY либо убрать ссылку'),
            new RuleDefinition('AEG-SCHEMA-008', 'SCHEMA', 'schema', 'Article blocking fields', 'ERROR', 'active', $schema, 'manual', 'Восстановить блокирующие поля в графе/маппере'),
            new RuleDefinition('AEG-SCHEMA-009', 'SCHEMA', 'schema', 'Article recommended fields', 'WARNING', 'active', $schema, 'assisted', 'Дополнить graph-свойства'),
            new RuleDefinition('AEG-SCHEMA-010', 'SCHEMA', 'schema', 'about/mentions @id uniqueness', 'WARNING', 'active', $schema, 'manual', 'Дедуплицировать ссылки в RelationMapper'),
            new RuleDefinition('AEG-SCHEMA-011', 'SCHEMA', 'schema', 'Empty about with entity nodes', 'NOTICE', 'active', $schema, 'manual', 'Редакционное решение: проверьте, должна ли сущность быть about (Entity Browser / связи графа); AEG не автоматизирует семантический выбор'),
            new RuleDefinition('AEG-SCHEMA-012', 'SCHEMA', 'schema', 'MAIN_ENTITY conflict', 'WARNING', 'active', $mainEntityConflict, 'manual', 'Дубль разметки Article: страницу должен описывать ровно один узел Article/NewsArticle. Выберите, какой источник разметки оставить, и отключите второй: (1) ручная разметка (JSON-LD в Header/Footer Scripts) — удалите ручной узел Article; (2) Yoast SEO — редактор записи → вкладка «Схема» → «Тип статьи» = Пусто (настройка для конкретной записи переопределяет общую) либо для всех записей: Типы содержимого → Записи → Схема; (3) Rank Math — отключите вывод Article в настройках схемы. AEG продолжает добавлять сущности (Person, Place, Organization) из графа знаний и не мешает SEO-плагину.'),
            new RuleDefinition('AEG-SCHEMA-013', 'SCHEMA', 'schema', 'Non-publishable node in document', 'ERROR', 'active', $schema, 'manual', 'Устранить обход guard'),
            new RuleDefinition('AEG-SCHEMA-014', 'SCHEMA', 'schema', 'Product mandatory fields', 'ERROR', 'active', $productSchema, 'assisted', 'Добавить обязательные поля Product: name, offers (price, priceCurrency), sku/gtin'),
            new RuleDefinition('AEG-SCHEMA-015', 'SCHEMA', 'schema', 'Article mandatory fields', 'ERROR', 'active', $articleMandatory, 'assisted', 'Добавить обязательные поля Article: headline, datePublished, author, publisher'),

            // ─────────────────────────────────────────────────────────────
            // AGENT (500–599)
            // ─────────────────────────────────────────────────────────────
            new RuleDefinition('AEG-AGENT-500', 'AGENT', 'agent_readiness', 'Accessibility Tree validity', 'WARNING', 'active', self::PENDING, 'assisted', 'Исправить семантику: роли, aria-атрибуты'),
            new RuleDefinition('AEG-AGENT-501', 'AGENT', 'agent_readiness', 'Layout Stability (CLS)', 'WARNING', 'active', self::PENDING, 'manual', 'Устранить сдвиги макета'),
            new RuleDefinition('AEG-AGENT-502', 'AGENT', 'agent_readiness', 'llms.txt validity', 'NOTICE', 'active', self::PENDING, 'assisted', 'Привести llms.txt к рекомендациям'),
            new RuleDefinition('AEG-AGENT-503', 'AGENT', 'agent_readiness', 'WebMCP tools registered', 'NOTICE', 'draft', self::PENDING, 'manual', 'Зарегистрировать инструменты WebMCP'),
            new RuleDefinition('AEG-AGENT-504', 'AGENT', 'agent_readiness', 'WebMCP forms coverage', 'NOTICE', 'draft', self::PENDING, 'manual', 'Декларировать формы как инструменты WebMCP'),
            new RuleDefinition('AEG-AGENT-505', 'AGENT', 'agent_readiness', 'WebMCP schemas valid', 'NOTICE', 'draft', self::PENDING, 'manual', 'Исправить схемы инструментов WebMCP'),
            new RuleDefinition('AEG-AGENT-506', 'AGENT', 'agent_readiness', 'SSR Content availability', 'ERROR', 'active', self::PENDING, 'manual', 'Перенести рендеринг на сервер (SSR/SSG)'),
        ];
    }
}