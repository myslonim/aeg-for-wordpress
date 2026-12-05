<?php
/**
 * AEG Validator Report page (M9.3; M9.4 bulk; M9.4-UI quality control).
 *
 * Admin UI controller: capability gate, nonce-protected GET form for
 * the per-post report, nonce-protected POST form + PRG redirect for
 * the bulk run, delegation of aggregation/scoring to ReportAggregator
 * / ScoreCalculator and of presentation to templates/validator-report.php.
 * Contains no business logic (ARCHITECTURE §4.5).
 *
 * @package AEG\Admin
 * @since   1.0.0-alpha11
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

use AEG\Validator\BulkValidator;
use AEG\Validator\ReportAggregator;
use AEG\Validator\ScoreCalculator;
use AEG\Validator\ValidatorReport;
use AEG\Repository\EntityLinkRepository;
use AEG\Repository\EntityRepository;

final class ValidatorReportPage
{
    /** Page slug. */
    public const PAGE_SLUG = 'aeg-validator';

    /** Nonce action of the per-post report form. */
    private const NONCE_ACTION = 'aeg_validator_report';

    /** Nonce action of the bulk run form. */
    private const NONCE_BULK = 'aeg_validator_bulk';

    /** Nonce action of a bulk run step (admin-ajax aeg_bulk_step). */
    private const NONCE_BULK_STEP = 'aeg_validator_bulk_step';

    /**
     * Render the Validator report page.
     *
     * @return void
     */
    public static function render(): void
    {
        if (! current_user_can(AdminMenu::CAPABILITY)) {
            wp_die(esc_html__('You do not have permission to access this page.', 'aeg-ai-entity-graph'));
        }

        $report       = null;
        $score        = null;
        $reportFailed = ''; // alpha28: why the per-post report was not built (template)
        $postId  = 0;
        $request = isset($_GET['report_post']) ? absint(wp_unslash($_GET['report_post'])) : 0;
        if ($request > 0
            && isset($_GET['_wpnonce'])
            && wp_verify_nonce(sanitize_text_field(wp_unslash($_GET['_wpnonce'])), self::NONCE_ACTION)
        ) {
            $postId = $request;
            try {
                // alpha28: no such post — no report and no score (it showed "Quality 100/100").
                if (! get_post($postId) instanceof \WP_Post) {
                    throw new \RuntimeException(sprintf(
                        /* translators: %d: post ID. */
                        __('there is no post or page with ID %d on this site.', 'aeg-ai-entity-graph'),
                        $postId
                    ));
                }
                $report = ReportAggregator::forPost($postId);
                $score  = ScoreCalculator::forReport($report);
            } catch (\Throwable $e) {
                $reportFailed = $e->getMessage();
                $report              = new ValidatorReport();
                $report->postId      = $postId;
                $report->generatedAt = gmdate('Y-m-d\TH:i:s\Z');
                $report->add([
                    'rule_id'   => ReportAggregator::META_RULE_ID,
                    'severity'  => 'NOTICE',
                    'dimension' => 'n/a',
                    'message'   => 'report failed: ' . $e->getMessage(),
                    'source'    => 'report_aggregator',
                    'ref'       => null,
                ]);
                $score = null; // alpha28: a failed report has no score
            }
        }

                $bulk  = BulkValidator::lastReport();
        $tiers = ReportAggregator::attentionTiers(is_array($bulk) ? $bulk : []);

        // -----------------------------------------------------------------
        // Detected Entities (M10.7): Prepare data for the template
        // -----------------------------------------------------------------
        $detectedEntities = [];
        if ($postId > 0 && $report) {
            $linkRepo   = new EntityLinkRepository();
            $entityRepo = new EntityRepository();
            $links      = $linkRepo->findByPost($postId);
            
            foreach ($links as $link) {
                $entity = $entityRepo->findById((int) $link['entity_id']);
                if ($entity) {
                    $detectedEntities[] = [
                        'id'         => $entity->getId(),
                        'name'       => $entity->getName(),
                        'type'       => $entity->getType(),
                        'context'    => $link['context'] ?? 'mentions',
                        'confidence' => (float) ($link['confidence'] ?? 1.0),
                        'status'     => $entity->getStatus(),
                    ];
                }
            }
            
            // Sort: 'about' first, then alphabetically by name
            usort($detectedEntities, function ($a, $b) {
                if ($a['context'] === $b['context']) {
                    return strcmp($a['name'], $b['name']);
                }
                return $a['context'] === 'about' ? -1 : 1;
            });
        }

        $template = AEG_PLUGIN_PATH . 'templates/validator-report.php';
        if (file_exists($template)) {
            include $template;
            return;
        }
        echo '<div class="wrap"><h1>' . esc_html__('AEG Validator', 'aeg-ai-entity-graph') . '</h1>'
            . '<p>' . esc_html__('Template missing: templates/validator-report.php', 'aeg-ai-entity-graph') . '</p></div>';
    }

    /**
     * Processes the bulk-run POST before any admin output (admin_init).
     *
     * PRG pattern: run the bulk, then redirect. Hooked at admin_init
     * because wp_safe_redirect() fails with "headers already sent"
     * once the admin header is rendered (blank page + exit defect).
     *
     * @return void
     */
    public static function handlePostback(): void
    {
        if (! isset($_SERVER['REQUEST_METHOD']) || 'POST' !== $_SERVER['REQUEST_METHOD']) {
            return;
        }
        $start  = isset($_POST['aeg_run_bulk']);
        $cancel = isset($_POST['aeg_cancel_bulk']);
        if (! $start && ! $cancel) {
            return;
        }
        if (! current_user_can(AdminMenu::CAPABILITY)) {
            return;
        }
        check_admin_referer(self::NONCE_BULK);

        /*
         * alpha24: the button only creates the run; the screen then
         * validates the posts in short steps (ajaxStep), so a large site
         * no longer runs into the web server timeout (nginx 504).
         */
        if ($cancel) {
            BulkValidator::cancel();
            $state = 'cancelled';
        } else {
            BulkValidator::start();
            $state = 'running';
        }

        wp_safe_redirect(
            add_query_arg(
                [ 'page' => self::PAGE_SLUG, 'bulk' => $state ],
                admin_url('admin.php')
            )
        );
        exit;
    }

    /**
     * One step of the bulk run (admin-ajax action aeg_bulk_step): validates
     * the next posts and answers with the progress as JSON.
     *
     * @return void
     */
    public static function ajaxStep(): void
    {
        if (! current_user_can(AdminMenu::CAPABILITY)) {
            wp_send_json_error([ 'message' => 'forbidden' ], 403);
        }
        check_ajax_referer(self::NONCE_BULK_STEP, 'nonce');

        wp_send_json_success(BulkValidator::step());
    }

    /**
     * Settings of the progress box for the template: the run in progress
     * (or null) and what the page script needs to continue it.
     *
     * @return array{run: array{status: string, scanned: int, total: int}|null, nonce: string, ajax_url: string, done_url: string, autostart: bool}
     */
    public static function bulkProgress(): array
    {
        $run = BulkValidator::currentRun();

        return [
            'run'       => null === $run ? null : [
                'status'  => 'running',
                'scanned' => (int) ($run['scanned'] ?? 0),
                'total'   => max((int) ($run['scanned'] ?? 0), (int) ($run['total'] ?? 0)),
            ],
            'nonce'     => wp_create_nonce(self::NONCE_BULK_STEP),
            'ajax_url'  => admin_url('admin-ajax.php'),
            'done_url'  => add_query_arg([ 'page' => self::PAGE_SLUG, 'bulk' => 'done' ], admin_url('admin.php')),
            'autostart' => isset($_GET['bulk']) && 'running' === sanitize_key(wp_unslash($_GET['bulk'])),
        ];
    }

    /**
     * Nonce field renderer for the per-post report form.
     *
     * @return void
     */
    public static function nonceField(): void
    {
        wp_nonce_field(self::NONCE_ACTION);
    }

    /**
     * Nonce field renderer for the bulk run form.
     *
     * @return void
     */
    public static function bulkNonceField(): void
    {
        wp_nonce_field(self::NONCE_BULK);
    }

    /**
     * Nonce-protected per-post report URL (template action links).
     *
     * @param int $postId Post ID.
     *
     * @return string
     */
    public static function reportUrl(int $postId): string
    {
        return (string) add_query_arg(
            [
                'page'        => self::PAGE_SLUG,
                'report_post' => $postId,
                '_wpnonce'    => wp_create_nonce(self::NONCE_ACTION),
            ],
            admin_url('admin.php')
        );
    }
}