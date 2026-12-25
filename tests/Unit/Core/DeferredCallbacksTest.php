<?php

declare(strict_types=1);

use Inc\Callbacks\System\AdminCallbacks;
use Inc\Controllers\Builders\SubjectsMenuBuilder;
use Inc\Controllers\Subject\SubjectController;
use Inc\Controllers\System\AdminController;
use Inc\Core\Assets\AdminAssets;
use Inc\Core\Assets\FrontendAssets;
use Inc\Core\Container;
use Inc\Core\DeferredCallbacks;
use Inc\Core\Enqueue;
use Inc\Contracts\LogEventDispatcherInterface;
use Inc\Enums\Wp\AjaxHook;
use Inc\Enums\Wp\Menu;
use Inc\Enums\Access\Capability;
use Inc\Registrars\MenuRegistrar;
use Inc\Registrars\SubjectContentRegistrar;
use Inc\Repositories\OptionsRepositories\SubjectRepository;
use Inc\Repositories\OptionsRepositories\TaxonomyRepository;
use PHPUnit\Framework\TestCase;

final class DeferredFixture {
	public int $calls = 0;
	public function value(string $input, int $number): string { ++$this->calls; return $input . $number; }
}

final class DeferredCallbacksTest extends TestCase {
	protected function setUp(): void { $GLOBALS['_fs_test_hook_registrations'] = []; }
	protected function tearDown(): void { unset($GLOBALS['_fs_test_hook_registrations']); }

	public function testSharedContainerAndOriginalArgumentsAndReturn(): void {
		$container = new Container();
		self::assertSame($container, $container->get(Container::class));
		$deferred = $container->get(DeferredCallbacks::class);
		$a = $deferred->callback(DeferredFixture::class, 'value');
		$b = $deferred->callback(DeferredFixture::class, 'value');
		$instances = new ReflectionProperty(Container::class, 'instances');
		self::assertArrayNotHasKey(DeferredFixture::class, $instances->getValue($container));
		self::assertSame('one1', $a('one', 1));
		self::assertSame('two2', $b('two', 2));
		self::assertSame(2, $container->get(DeferredFixture::class)->calls);
	}

	public function testEnqueueKeepsHookPrioritiesWithoutCreatingAssets(): void {
		$container = new Container();
		$container->get(Enqueue::class)->register();
		$hooks = $GLOBALS['_fs_test_hook_registrations'];
		self::assertSame(['admin_enqueue_scripts','wp_enqueue_scripts','wp_enqueue_scripts','RML/Scripts/Skip','wp_print_footer_scripts','template_redirect'], array_column($hooks, 'hook'));
		self::assertSame([10,10,1000,10,0,PHP_INT_MAX-1], array_column($hooks, 'priority'));
		$instances = (new ReflectionProperty(Container::class, 'instances'))->getValue($container);
		self::assertArrayNotHasKey(AdminAssets::class, $instances);
		self::assertArrayNotHasKey(FrontendAssets::class, $instances);
	}

	public function testAdminMenuDependenciesAreDeferredAndHooksPreserved(): void {
		$container = new Container();
		$container->get(AdminController::class)->register();
		$hooks = $GLOBALS['_fs_test_hook_registrations'];
		self::assertSame(['admin_menu','admin_menu','admin_init'], array_column($hooks, 'hook'));
		self::assertSame([10,999,10], array_column($hooks, 'priority'));
		$instances = (new ReflectionProperty(Container::class, 'instances'))->getValue($container);
		self::assertArrayNotHasKey(SubjectsMenuBuilder::class, $instances);
		self::assertArrayNotHasKey(MenuRegistrar::class, $instances);
	}

	public function testMenuBuildAtHookUsesOriginalCapabilitiesAndDeferredPageHandler(): void {
		$builder = $this->createMock(SubjectsMenuBuilder::class);
		$builder->expects(self::once())->method('buildPages')->willReturn([]);
		$builder->expects(self::once())->method('buildSubPages')->willReturn([]);
		$registrar = $this->createMock(MenuRegistrar::class);
		$pageCallback = null;
		$registrar->expects(self::once())->method('addPages')->with(self::callback(static function (array $pages) use (&$pageCallback): bool {
			self::assertSame(Menu::Main->value, $pages[0]['menu_slug']);
			self::assertSame(Capability::ManageLmsPlatform->value, $pages[0]['capability']);
			$pageCallback = $pages[0]['callback'];
			return true;
		}))->willReturnSelf();
		$registrar->expects(self::once())->method('addSubPages')->willReturnSelf();
		$registrar->expects(self::once())->method('register');
		$callback = $this->createMock(AdminCallbacks::class);
		$callback->expects(self::once())->method(Menu::Main->callback());
		$container = new class($builder, $registrar, $callback) extends Container {
			public array $requested = [];
			public function __construct(private SubjectsMenuBuilder $builder, private MenuRegistrar $registrar, private AdminCallbacks $callback) {}
			public function get(string $class): object {
				$this->requested[] = $class;
				return match($class) { SubjectsMenuBuilder::class => $this->builder, MenuRegistrar::class => $this->registrar, AdminCallbacks::class => $this->callback, default => parent::get($class) };
			}
		};
		$admin = new AdminController($container, new DeferredCallbacks($container));
		$admin->register();
		self::assertSame([], $container->requested);
		$GLOBALS['_fs_test_hook_registrations'][0]['callback']();
		self::assertNotContains(AdminCallbacks::class, $container->requested);
		self::assertIsCallable($pageCallback);
		$pageCallback();
		self::assertContains(AdminCallbacks::class, $container->requested);
	}

	public function testSubjectAjaxOnlyAuthenticatedAndSecurityFiltersRemainRegistered(): void {
		$subjects = $this->createMock(SubjectRepository::class);
		$subjects->expects(self::once())->method('readAll')->willReturn([]);
		$registrar = $this->createMock(SubjectContentRegistrar::class);
		$registrar->expects(self::once())->method('registerAll')->with([])->willReturn([]);
		$container = new Container();
		$controller = new SubjectController($subjects, $registrar, $this->createMock(TaxonomyRepository::class), $this->createMock(LogEventDispatcherInterface::class), $container->get(DeferredCallbacks::class));
		$controller->register();
		$hooks = $GLOBALS['_fs_test_hook_registrations'];
		$names = array_column($hooks, 'hook');
		$ajax = array_values(array_filter($names, static fn($name) => str_starts_with($name,'wp_ajax_')));
		$expected = [AjaxHook::StoreSubject,AjaxHook::SaveSubjectExam,AjaxHook::UpdateSubject,AjaxHook::DeleteSubject,AjaxHook::ToggleSubjectArchive,AjaxHook::GetPostsTable,AjaxHook::GetTasksByNumber,AjaxHook::GetRecentTasks,AjaxHook::GetRecentArticles,AjaxHook::ExportSubject,AjaxHook::ImportSubject,AjaxHook::PreviewSubjectImport,AjaxHook::ExportSubjectBundle,AjaxHook::PreviewSubjectBundle,AjaxHook::ImportSubjectBundle,AjaxHook::StoreTaxonomy,AjaxHook::UpdateTaxonomy,AjaxHook::DeleteTaxonomy,AjaxHook::UpdateTermTemplate];
		self::assertSame(array_map(static fn($h) => $h->action(), $expected), $ajax);
		foreach ($hooks as $registered) {
			if (str_starts_with($registered['hook'], 'wp_ajax_')) {
				$target = (new ReflectionFunction($registered['callback']))->getStaticVariables();
				self::assertTrue((new ReflectionMethod($target['class'], $target['method']))->isPublic());
			}
		}
		foreach (['wp_insert_post_data','pre_insert_term','wp_insert_term_data','edit_terms','map_meta_cap','pre_delete_term','save_post','delete_post','template_include','init','created_term','restrict_manage_posts'] as $hook) {
			self::assertContains($hook, $names);
		}
		$map = $hooks[array_search('map_meta_cap', $names, true)];
		self::assertSame(4, $map['args']);
		$instances = (new ReflectionProperty(Container::class, 'instances'))->getValue($container);
		self::assertSame([DeferredCallbacks::class], array_keys($instances));
	}
}
