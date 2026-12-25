<?php

declare(strict_types=1);

use Inc\Controllers\Course\CourseMetaBoxController;
use Inc\Core\Container;
use Inc\Services\Course\CourseBuilderService;
use PHPUnit\Framework\TestCase;

final class CourseMetaBoxControllerDeferredTest extends TestCase {
	public function testOnlyActualCoursePublicationResolvesBuilder(): void {
		$builder = $this->createMock(CourseBuilderService::class);
		$builder->expects(self::once())->method('publishCourseLessons')->with(42);
		$container = new class($builder) extends Container {
			public array $requested = [];
			public function __construct(private object $builder) {}
			public function get(string $class): object {
				$this->requested[] = $class;
				return $this->builder;
			}
		};
		$controller = new CourseMetaBoxController($container);
		$GLOBALS['_fs_test_hook_registrations'] = [];
		try {
			$controller->register();
			$hooks = $GLOBALS['_fs_test_hook_registrations'];
			self::assertSame([
				['action', 'edit_form_after_title', 'renderCourseBuilder', 10, 1],
				['action', 'add_meta_boxes', 'tidyCourseScreen', 100, 1],
				['filter', 'admin_body_class', 'markCourseScreen', 10, 1],
				['action', 'transition_post_status', 'onCoursePublished', 10, 3],
			], array_map(static fn(array $hook): array => [$hook['type'], $hook['hook'], $hook['callback'][1], $hook['priority'], $hook['args']], $hooks));
			foreach ($hooks as $hook) {
				self::assertSame($controller, $hook['callback'][0]);
			}
			$publish = $hooks[3]['callback'];
			$course = new WP_Post(['ID' => 42, 'post_type' => 'inf_courses']);
			$other = new WP_Post(['ID' => 13, 'post_type' => 'post']);
			$publish('draft', 'publish', $course);
			$publish('publish', 'publish', $course);
			$publish('publish', 'draft', $other);
			$controller->renderCourseBuilder($other);
			$controller->tidyCourseScreen('post');
			self::assertSame([], $container->requested);
			$publish('publish', 'draft', $course);
			self::assertSame([CourseBuilderService::class], $container->requested);
		} finally {
			unset($GLOBALS['_fs_test_hook_registrations']);
		}
	}
}
