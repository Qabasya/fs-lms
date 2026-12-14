<?php

declare( strict_types=1 );

namespace Inc\MetaBoxes\Fields;

use Inc\Enums\Assessment\CriteriaMode;

/**
 * Class CriteriaField
 *
 * Независимые критерии суммируются. В режиме уровней выбирают один балл.
 * Старые задания без mode сохраняют суммирование.
 *
 * POST-структура: fs_lms_meta[task_criteria][criteria][N][label|max_points]
 *
 * @package Inc\MetaBoxes\Fields
 */
class CriteriaField extends BaseField {

	public function render( \WP_Post $post, string $id, string $label, mixed $value ): void {
		$data     = is_array( $value ) ? $value : array();
		$criteria = is_array( $data['criteria'] ?? null ) ? $data['criteria'] : array();

		$mode = CriteriaMode::fromValue( $data['mode'] ?? null );
		$base = esc_attr( $this->get_field_name( $id ) );
		?>
		<div class="fs-lms-field-group fs-task-criteria-field" data-field="task-criteria">
			<label class="fs-lms-label">
				<?php echo esc_html( $label ); ?>
				<?php echo self::tooltip( 'Сумма критериев: добавьте отдельную строку для каждого критерия и его максимальный балл (например, 2 + 3 = 5). При проверке баллы складываются. Один уровень баллов: добавьте по строке для каждого возможного балла, включая 0, без пропусков и повторов (например, 0, 1, 2). Для каждого уровня опишите условия его получения. При проверке выбирается один уровень. Без критериев — одно поле для итогового балла.' ); // phpcs:ignore WordPress.Security.EscapeOutput ?>
			</label>

			<select name="<?php echo $base; ?>[mode]" class="js-criteria-mode" aria-label="Способ оценивания">
				<option value="<?php echo esc_attr( CriteriaMode::Sum->value ); ?>" <?php selected( $mode->value, CriteriaMode::Sum->value ); ?>>Сумма критериев</option>
				<option value="<?php echo esc_attr( CriteriaMode::Levels->value ); ?>" <?php selected( $mode->value, CriteriaMode::Levels->value ); ?>>Один уровень баллов</option>
			</select>

			<ul class="fs-task-criteria__list">
				<?php foreach ( $criteria as $i => $criterion ) : ?>
					<li class="fs-task-criteria__item" data-index="<?php echo (int) $i; ?>">
						<?php $this->renderCriterionRow( $base, $i, is_array( $criterion ) ? $criterion : array(), $mode ); ?>
					</li>
				<?php endforeach; ?>
			</ul>

			<output class="js-criteria-summary" aria-live="polite"></output>
			<button type="button" class="button js-criteria-add">+ Добавить критерий</button>

			<script type="text/template" class="js-criteria-tpl">
				<?php $this->renderCriterionRow( $base, '__IDX__', array(), $mode ); ?>
			</script>
		</div>
		<?php
	}

	private function renderCriterionRow( string $base, int|string $i, array $criterion, CriteriaMode $mode ): void {
		$label     = is_string( $criterion['label'] ?? null ) ? $criterion['label'] : '';
		$maxPoints = is_scalar( $criterion['max_points'] ?? 1 ) ? ( $criterion['max_points'] ?? 1 ) : '';
		?>
		<div class="fs-task-criteria__row">
			<div class="fs-form-group">
				<textarea rows="3" required
					name="<?php echo $base; ?>[criteria][<?php echo $i; ?>][label]"
					class="widefat js-criterion-label"
					placeholder="Например: К1 — обоснованно получен верный ответ"><?php echo esc_textarea( $label ); ?></textarea>
			</div>
			<input type="number" required
				name="<?php echo $base; ?>[criteria][<?php echo $i; ?>][max_points]"
				value="<?php echo esc_attr( (string) $maxPoints ); ?>"
				class="small-text js-criterion-points"
				min="<?php echo CriteriaMode::Levels === $mode ? '0' : '1'; ?>" step="1"
				title="Максимум баллов по критерию">
			<button type="button" class="button-link js-criteria-remove">✕</button>
		</div>
		<?php
	}

	public function sanitize( mixed $value ): mixed {
		if ( ! is_array( $value ) ) {
			return array( 'criteria' => array() );
		}
		$mode = CriteriaMode::fromValue( $value['mode'] ?? null );
		$levels = CriteriaMode::Levels === $mode;
		$raw = $value['criteria'] ?? array();
		if ( ! is_array( $raw ) || ( $levels && ! $raw ) ) {
			throw new \InvalidArgumentException( 'Добавьте строки критериев оценивания.' );
		}
		$criteria = array();
		$seen = array();
		foreach ( array_values( $raw ) as $index => $criterion ) {
			$label = is_string( $criterion['label'] ?? null ) ? trim( $this->sanitizeMultilineTextValue( $criterion['label'] ) ) : '';
			if ( '' === $label ) {
				throw new \InvalidArgumentException( sprintf( 'Заполните описание критерия в строке %d.', $index + 1 ) );
			}
			$points = $criterion['max_points'] ?? null;
			if ( ! is_numeric( $points ) || ! is_finite( (float) $points ) || ( $levels
				? ( $points < 0 || floor( (float) $points ) !== (float) $points || $points >= count( $raw ) )
				: ( $points < 1 || floor( (float) $points ) !== (float) $points ) ) ) {
				throw new \InvalidArgumentException( sprintf( $levels ? 'Проверьте балл в строке %d. Уровни должны идти от 0 без пропусков.' : 'В строке %d укажите целый балл не меньше 1.', $index + 1 ) );
			}
			if ( $levels && isset( $seen[ (int) $points ] ) ) {
				throw new \InvalidArgumentException( sprintf( 'Уровень %d указан дважды.', $points ) );
			}
			$seen[ (int) $points ] = true;
			$criteria[] = array(
				'label'      => $label,
				'max_points' => $levels ? (int) $points : round( (float) $points, 2 ),
			);
		}

		return ( $levels ? array( 'mode' => $mode->value ) : array() ) + array( 'criteria' => $criteria );
	}

	public function editorType(): string {
		return 'criteria';
	}
}
