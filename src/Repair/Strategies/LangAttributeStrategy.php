<?php
declare(strict_types=1);
namespace AEG\Repair\Strategies;
use AEG\Repair\RepairInstruction;
final class LangAttributeStrategy extends AutoStrategy
{
    public function supports(string $ruleId): bool { return 'AEG-TECH-005' === $ruleId; }
    protected function doApply(RepairInstruction $instruction): array
    {
        $postId = (int) $instruction->postId;
        $locale = function_exists('get_locale') ? get_locale() : 'en_US';
        $parts = explode('_', $locale);
        $lang = strtolower($parts[0] ?? 'en');
        if (! preg_match('/^[a-z]{2,3}$/', $lang)) { $lang = 'en'; }
        $before = (string) get_post_meta($postId, '_aeg_html_lang', true);
        update_post_meta($postId, '_aeg_html_lang', $lang);
        do_action('aeg_repair_lang_attribute', $postId, $lang);
        return ['before' => $before, 'after' => $lang, 'locale' => $locale];
    }
} 