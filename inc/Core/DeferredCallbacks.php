<?php

declare(strict_types=1);

namespace Inc\Core;

use Closure;
use Inc\Enums\Wp\AjaxHook;

/** Resolves hook targets only on invocation, using the existing request-scoped DI container. */
final class DeferredCallbacks {
	public function __construct( private readonly Container $container ) {}

	/** @param class-string $class */
	public function callback( string $class, string $method ): Closure {
		// No hook registration or dependency lookup occurs here. The original handler
		// receives the original arguments and controls validation, authorization and return values.
		return function ( mixed ...$args ) use ( $class, $method ): mixed {
			return $this->container->get( $class )->$method( ...$args );
		};
	}

	/** @param class-string $class
	 * @return array{AjaxHook, Closure}
	 */
	public function ajax( AjaxHook $hook, string $class ): array {
		return array( $hook, $this->callback( $class, $hook->callbackMethod() ) );
	}

}
