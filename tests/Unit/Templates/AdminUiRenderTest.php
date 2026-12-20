<?php

declare( strict_types=1 );

namespace Unit\Templates;

use PHPUnit\Framework\TestCase;

final class AdminUiRenderTest extends TestCase {
	private function render( callable $renderer ): string {
		require_once __DIR__ . '/../../../templates/admin/components/UI/ui_renderers.php';
		ob_start();
		try {
			$renderer();
			return (string) ob_get_contents();
		} finally {
			ob_end_clean();
		}
	}

	public function test_legacy_filter_select_preserves_zero_and_empty_option(): void {
		$html = $this->render( static fn() => render_fs_select( [
			'name' => 'filter', 'all_label' => 'Все', 'options' => [ 0 => 'Ноль', 1 => 'Один' ], 'selected' => 0,
		] ) );
		self::assertStringContainsString( '<select name="filter">', $html );
		self::assertStringContainsString( '<option value="">Все</option>', $html );
		self::assertStringContainsString( '<option value="0" selected="selected">Ноль</option>', $html );
		self::assertStringNotContainsString( 'fs-field', $html );
	}

	public function test_select_field_keeps_native_semantics_and_describes_errors(): void {
		$html = $this->render( static fn() => render_fs_select( [
			'id' => 'subjects', 'name' => 'subjects[]', 'label' => 'Предметы', 'form' => 'edit-form',
			'options' => [ 'math' => 'Математика', 'inf' => 'Информатика' ], 'selected' => [ 'math', 'inf' ],
			'required' => true, 'disabled' => true, 'multiple' => true,
			'help' => 'Подсказка', 'error' => 'Ошибка',
			'attributes' => [ 'aria-describedby' => 'external', 'data-edit-readonly' => true, 'onclick' => 'bad()', 'style' => 'bad' ],
		] ) );
		self::assertStringContainsString( 'for="subjects"', $html );
		self::assertStringContainsString( 'name="subjects[]"', $html );
		self::assertStringContainsString( 'form="edit-form"', $html );
		self::assertStringContainsString( 'required disabled multiple', $html );
		self::assertSame( 2, substr_count( $html, 'selected="selected"' ) );
		self::assertStringContainsString( 'aria-describedby="external subjects-help subjects-error"', $html );
		self::assertStringContainsString( 'aria-invalid="true"', $html );
		self::assertStringContainsString( 'data-edit-readonly="true"', $html );
		self::assertStringNotContainsString( 'onclick=', $html );
		self::assertStringNotContainsString( 'style=', $html );
	}

	public function test_modal_numeric_field_keeps_zero_and_help(): void {
		$html = $this->render( static fn() => render_fs_input_field( [
			'id' => 'seats', 'label' => 'Мест', 'variant' => 'modal', 'type' => 'number', 'min' => 0, 'value' => 0, 'help' => 'Ноль допустим',
		] ) );
		self::assertStringContainsString( 'class="fs-form-group"', $html );
		self::assertStringContainsString( 'min="0"', $html );
		self::assertStringContainsString( 'value="0"', $html );
		self::assertStringContainsString( 'aria-describedby="seats-help"', $html );
	}

	public function test_table_uses_same_columns_for_body_header_and_empty_footer(): void {
		$args = [
			'columns' => [ 'name' => [ 'label' => 'Имя', 'width' => 'tw-30' ], 'count' => [ 'label' => 'Кол-во' ] ],
			'body_id' => 'unique-list', 'row_id' => static fn( array $row ): string => 'row-' . $row['id'],
			'footer' => static fn() => render_fs_add_button( 'js-add', 'Добавить' ),
		];
		$html = $this->render( static fn() => render_fs_table( $args + [ 'rows' => [ [ 'id' => 1, 'name' => 'А', 'count' => 0 ] ] ] ) );
		self::assertSame( 2, substr_count( $html, '<th scope="col"' ) );
		self::assertStringContainsString( 'id="unique-list"', $html );
		self::assertStringContainsString( 'class="fs-table-scroll" tabindex="0" role="region"', $html );
		self::assertStringNotContainsString( 'wp-list-table', $html );
		self::assertStringContainsString( 'id="row-1"', $html );
		self::assertStringContainsString( 'class="tw-30"', $html );
		self::assertStringContainsString( 'aria-label="Добавить"', $html );
		$empty = $this->render( static fn() => render_fs_table( $args ) );
		self::assertSame( 2, substr_count( $empty, 'colspan="2"' ) );
	}

	public function test_directory_pilots_render_unique_bodies_and_existing_action_hooks(): void {
		if ( ! defined( 'FS_LMS_PATH' ) ) {
			define( 'FS_LMS_PATH', dirname( __DIR__, 3 ) . '/' );
		}
		$html = $this->render( static function (): void {
			$academic_periods = [ [ 'id' => 'p1', 'name' => 'Период', 'is_current' => true, 'start_date' => '2026-09-01', 'end_date' => '2027-05-01', 'holidays' => [] ] ];
			$period_group_counts = [ 'p1' => 3 ];
			$rooms = [ new \Inc\DTO\Course\RoomDTO( 7, 'Кабинет', 12, [ 'inf' ], true ) ];
			$rooms_groups = [ 7 => [ [ 'name' => 'Группа', 'schedule' => 'Суббота 12:00' ] ] ];
			require FS_LMS_PATH . 'templates/admin/components/tabs/settings-tabs/settings-3-periods.php';
			require FS_LMS_PATH . 'templates/admin/components/tabs/settings-tabs/settings-9-rooms.php';
		} );
		self::assertSame( 1, substr_count( $html, 'id="fs-periods-list"' ) );
		self::assertSame( 1, substr_count( $html, 'id="fs-rooms-list"' ) );
		self::assertStringNotContainsString( 'id="the-list"', $html );
		self::assertStringContainsString( 'data-id="p1"', $html );
		self::assertStringContainsString( 'data-seats="12"', $html );
		self::assertStringContainsString( 'data-subjects="inf"', $html );
		self::assertStringContainsString( 'data-tooltip="Суббота 12:00"', $html );
		self::assertSame( 1, substr_count( $html, 'aria-sort="ascending"' ) );
		self::assertStringContainsString( 'js-delete-period', $html );
		self::assertStringContainsString( 'js-delete-room', $html );
	}

	public function test_badge_uses_known_color_and_preserves_class(): void {
		$html = $this->render( static fn() => render_fs_badge( 'Готово', 'purple', 'extra' ) );
		self::assertStringContainsString( 'class="fs-badge is-purple extra"', $html );
		$html = $this->render( static fn() => render_fs_badge( 'Готово', 'invalid' ) );
		self::assertStringContainsString( 'class="fs-badge is-gray"', $html );
	}

	public function test_empty_room_table_can_be_replaced_without_losing_add_control(): void {
		if ( ! defined( 'FS_LMS_PATH' ) ) {
			define( 'FS_LMS_PATH', dirname( __DIR__, 3 ) . '/' );
		}
		$html = $this->render( static function (): void {
			$rooms = array();
			require FS_LMS_PATH . 'templates/admin/components/tabs/settings-tabs/rooms-table.php';
		} );
		self::assertStringContainsString( 'id="fs-rooms-list"', $html );
		self::assertStringContainsString( 'colspan="4">Вы ещё не создали ни одного кабинета.', $html );
		self::assertStringContainsString( 'js-add-room', $html );
	}
}
