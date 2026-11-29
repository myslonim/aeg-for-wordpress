<?php
/**
 * AEG Kernel.
 *
 * Manages the platform lifecycle: component initialization,
 * service registration, and module coordination.
 *
 * @package AEG
 * @since   1.0.0-alpha1
 */

declare(strict_types=1);

namespace AEG;

use AEG\Support\Logger;

/**
 * Boots and coordinates the AEG platform.
 */
class Kernel
{
    /**
     * Boots the platform.
     *
     * @return void
     */
    public function boot(): void
    {
        Logger::info(
            'Kernel initialized',
            [
                'version' => AEG_VERSION,
            ]
        );
    }
} 