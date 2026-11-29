<?php
/**
 * AEG Repair Strategy Registry.
 *
 * Central registry for repair strategies. Maps rule IDs to their
 * corresponding repair strategy implementations.
 *
 * The registry follows the Strategy pattern: each repair class
 * (auto/assisted/manual) has its own strategy implementation.
 *
 * M10.4.3: HeadingHierarchyStrategy wired (TECH-011).
 *
 * @package AEG\Repair
 * @since   1.0.0-alpha14
 */

declare(strict_types=1);

namespace AEG\Repair;

use AEG\Repair\Strategies\LangAttributeStrategy;
use AEG\Repair\Strategies\SingleH1Strategy;
use AEG\Repair\Strategies\CanonicalUrlStrategy;
use AEG\Repair\Strategies\HeadingHierarchyStrategy;
use AEG\Repair\Strategies\ManualStrategy;

/**
 * Repair strategy registry.
 *
 * Resolves the appropriate strategy for a given rule ID.
 * Strategies are loaded lazily on first access.
 */
final class RepairStrategyRegistry
{
	/**
	 * Cached strategies array.
	 *
	 * @var RepairStrategyInterface[]|null
	 */
	private static ?array $strategies = null;

	/**
	 * Resolve a strategy for a given rule ID.
	 *
	 * Iterates through registered strategies and returns the first
	 * one that supports the given rule. Falls back to ManualStrategy
	 * if no specific strategy is found.
	 *
	 * @param string $ruleId Rule ID.
	 *
	 * @return RepairStrategyInterface Strategy instance.
	 */
	public static function resolve(string $ruleId): RepairStrategyInterface
	{
		self::boot();

		foreach (self::$strategies as $strategy) {
			if ($strategy->supports($ruleId)) {
				return $strategy;
			}
		}

		// Fallback to manual strategy for unknown rules.
		return new ManualStrategy();
	}

	/**
	 * Get all registered strategies.
	 *
	 * @return RepairStrategyInterface[] Array of strategy instances.
	 */
	public static function all(): array
	{
		self::boot();
		return self::$strategies;
	}

	/**
	 * Initialize the strategy registry.
	 *
	 * Loads all default strategies and applies the
	 * `aeg_repair_strategies` filter for extensibility.
	 *
	 * @return void
	 */
	private static function boot(): void
	{
		if (null !== self::$strategies) {
			return;
		}

		// Default strategies in priority order.
		$defaults = [
			new LangAttributeStrategy(),
			new SingleH1Strategy(),
			new CanonicalUrlStrategy(),
			new HeadingHierarchyStrategy(),
			new ManualStrategy(),
		];

		/**
		 * Filters the list of repair strategies.
		 *
		 * Allows plugins to add custom repair strategies or
		 * modify the default strategy list.
		 *
		 * @param RepairStrategyInterface[] $strategies Array of strategy instances.
		 *
		 * @since 1.0.0-alpha14
		 */
		self::$strategies = apply_filters('aeg_repair_strategies', $defaults);
	}
} 