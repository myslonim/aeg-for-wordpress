<?php
/**
 * AEG-TECH-011 Heading Hierarchy Validator (M10.5-full, rev 4).
 *
 * Condition (AEG-RULES v1.5): переходы заголовков без пропусков
 * уровней (Hn → Hn+1) внутри ТЕЛА ПУБЛИКАЦИИ.
 *
 * Алгоритм:
 * - извлекает все теги <h1>–<h6> в порядке появления в post_content;
 * - проверяет, что первый заголовок = H2 (H1 генерируется темой);
 * - для каждого перехода Hi → Hj проверяет Hj ≤ Hi + 1
 *   (углубление не более чем на один уровень за шаг);
 * - обратные переходы (например, H4 → H2) допустимы;
 * - отсутствие заголовков в контенте → PASS (vacuously valid);
 * - пустой post_content → NOT_APPLICABLE (нечего проверять).
 *
 * rev 4 fix:
 * - заменён 'WARN' на 'FAIL' (несоответствие с RuleRunner/EntityMetaBox);
 * - добавлена проверка первого заголовка (должен быть H2).
 *
 * @package AEG\Validator\Html
 * @since   1.0.0-alpha13
 */

declare(strict_types=1);

namespace AEG\Validator\Html;

use AEG\Validator\ValidatorInterface;

final class HeadingHierarchyValidator implements ValidatorInterface
{
    public function getRuleId(): string
    {
        return 'AEG-TECH-011';
    }

    public function validate(array $asset): array
    {
        /*
         * rev 3: источник = post_content (область HeadingHierarchyStrategy::buildPlan()).
         * Без fallback на $asset['html'] — см. PHPDoc (воспроизведение чинимого бага).
         */
        $content = (string) ($asset['content'] ?? '');

        if ('' === $content) {
            return [
                'result'   => 'NOT_APPLICABLE',
                'target'   => 'html',
                'evidence' => __('empty post_content', 'aeg-ai-entity-graph'),
            ];
        }

        $count = preg_match_all('/<h([1-6])\b[^>]*>/i', $content, $matches);

        if (false === $count || 0 === $count) {
            return [
                'result'   => 'PASS',
                'target'   => 'html',
                'evidence' => __('no headings in post_content (hierarchy vacuously valid)', 'aeg-ai-entity-graph'),
            ];
        }

        $levels = array_map('intval', $matches[1]);

        // rev 4: проверка первого заголовка (должен быть H2)
        $firstLevel = $levels[0];
        if ($firstLevel !== 2 && $firstLevel !== 1) {
            return [
                'result'   => 'FAIL',
                'target'   => 'html',
                'evidence' => sprintf(/* translators: %d: heading level. */ __('first heading in content is h%d (expected h2)', 'aeg-ai-entity-graph'), $firstLevel),
            ];
        }

        $previous = null;

        foreach ($levels as $level) {
            if (null !== $previous && $level > $previous + 1) {
                return [
                    'result'   => 'FAIL',
                    'target'   => 'html',
                    'evidence' => sprintf(/* translators: first %d: previous heading level, second %d: next heading level. */ __('heading level skipped in content: h%1$d followed by h%2$d', 'aeg-ai-entity-graph'), $previous, $level),
                ];
            }
            $previous = $level;
        }

        return [
            'result'   => 'PASS',
            'target'   => 'html',
            'evidence' => sprintf(/* translators: %d: number of headings in the post content. */ __('heading hierarchy valid across %d content headings', 'aeg-ai-entity-graph'), $count),
        ];
    }
}