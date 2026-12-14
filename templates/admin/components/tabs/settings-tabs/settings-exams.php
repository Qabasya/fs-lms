<?php
/** Настройки экзаменов для гостей в отдельной вкладке. */
declare( strict_types=1 );
defined( 'ABSPATH' ) || exit;
$exam      = $config['exams'] ?? array();
$exam_prod = $exam_products ?? array();
$exam_woo  = (bool) ( $exam_woo_active ?? false );
$exam_list = $exam_checklist ?? array();
$exam_num  = static function ( string $name, string $label, int $value, int $min, int $max, string $desc ): void {
	?>
	<div class="fs-field">
		<label for="fs-config-<?php echo esc_attr( $name ); ?>" class="fs-field__label"><?php echo esc_html( $label ); ?></label>
		<div class="fs-field__control">
			<input type="number" id="fs-config-<?php echo esc_attr( $name ); ?>" name="<?php echo esc_attr( $name ); ?>" data-exam-field class="small-text"
				min="<?php echo esc_attr( (string) $min ); ?>" max="<?php echo esc_attr( (string) $max ); ?>" value="<?php echo esc_attr( (string) $value ); ?>" />
		</div>
		<?php if ( '' !== $desc ) : ?><p class="fs-field__desc"><?php echo esc_html( $desc ); ?></p><?php endif; ?>
	</div>
	<?php
};
$exam_text = static function ( string $name, string $label, string $value, string $desc ): void {
	?>
	<div class="fs-field">
		<label for="fs-config-<?php echo esc_attr( $name ); ?>" class="fs-field__label"><?php echo esc_html( $label ); ?></label>
		<div class="fs-field__control">
			<input type="text" id="fs-config-<?php echo esc_attr( $name ); ?>" name="<?php echo esc_attr( $name ); ?>" data-exam-field class="regular-text" value="<?php echo esc_attr( $value ); ?>" />
		</div>
		<?php if ( '' !== $desc ) : ?><p class="fs-field__desc"><?php echo esc_html( $desc ); ?></p><?php endif; ?>
	</div>
	<?php
};
?>
<div id="tab-exams" class="tab-pane active">
<div class="fs-lms-config">
	<?php
	$profiles = array();
	foreach ( $subjects ?? array() as $item ) {
		if ( $item->archived ) {
			continue;
		}
		$profile = $item->examProfile ?? $examProfiles->defaults( $item->key );
		$profiles[$item->key] = array( $item, $profile, $examProfiles->form( $profile ) );
	}
	?>
	<section class="fs-card fs-card--flat">
		<div class="fs-card__header"><h2 class="fs-card__title">Экзамены по предметам</h2></div>
		<div class="fs-card__body">
			<p class="fs-card__desc">Контрольные доступны всегда. Для каждого каталога можно выбрать один формат экзамена. Год, задания и шкала настраиваются ниже.</p>
			<?php foreach ( $profiles as $key => [ $item, $profile, $fields ] ) : ?>
				<?php
				$options = array( '' => 'Без экзамена', 'ege' => 'ЕГЭ', 'oge' => 'ОГЭ' );
				$default = $examProfiles->defaults( $key );
				if ( 'computer' === $examProfiles->form( $default )['type'] ) {
					$options['computer'] = \Inc\Enums\Assessment\AssessmentKind::from( $default['kind'] )->publicLabel() . ' · компьютерный';
				}
				?>
				<div class="fs-exam-line fs-exam-subject-line">
					<label for="exam-trigger-<?php echo esc_attr( $key ); ?>"><?php echo esc_html( $item->name ); ?></label>
					<div class="fs-row-actions fs-exam-select">
						<select hidden id="exam-type-<?php echo esc_attr( $key ); ?>" name="exam_type" form="exam-form-<?php echo esc_attr( $key ); ?>" data-exam-target="exam-panel-<?php echo esc_attr( $key ); ?>">
							<?php foreach ( $options as $value => $label ) : ?>
								<option value="<?php echo esc_attr( $value ); ?>" <?php selected( $fields['type'], $value ); ?>><?php echo esc_html( $label ); ?></option>
							<?php endforeach; ?>
						</select>
						<button type="button" class="fs-exam-select__trigger" id="exam-trigger-<?php echo esc_attr( $key ); ?>" popovertarget="exam-menu-<?php echo esc_attr( $key ); ?>"><span data-exam-selected><?php echo esc_html( $options[$fields['type']] ?? '' ); ?></span><span class="fs-exam-select__arrow" aria-hidden="true"></span></button>
						<div id="exam-menu-<?php echo esc_attr( $key ); ?>" class="fs-row-menu" popover>
							<?php foreach ( $options as $value => $label ) : ?>
								<button type="button" data-exam-option="<?php echo esc_attr( $value ); ?>" aria-pressed="<?php echo $fields['type'] === $value ? 'true' : 'false'; ?>"><?php echo esc_html( $label ); ?></button>
							<?php endforeach; ?>
						</div>
					</div>
					<a class="button" href="#exam-panel-<?php echo esc_attr( $key ); ?>" data-exam-open>Настроить</a>
				</div>
			<?php endforeach; ?>
		</div>
	</section>
	<form id="fs-config-form" class="fs-config-form">
		<!-- ======== Даты экзаменов (плитка «До экзамена» у ученика) ======== -->
		<div class="fs-card fs-card--flat" id="fs-config-exam-dates">
			<div class="fs-card__header">
				<h2 class="fs-card__title">Даты экзаменов</h2>
			</div>
			<div class="fs-card__body">
				<p class="fs-card__desc">На главной ученика по предмету его группы показывается «До экзамена»: в днях, а в последнюю неделю — в часах (красным). Время — по часам сайта. Пустое поле — плитка по этому предмету не показывается.</p>
				<?php foreach ( (array) ( $subjects ?? array() ) as $exam_subject ) : ?>
					<?php $exam_when = (string) ( $exam['dates'][ $exam_subject->key ] ?? '' ); ?>
					<div class="fs-field" data-date-key="<?php echo esc_attr( $exam_subject->key ); ?>">
						<label for="fs-config-exam-date-<?php echo esc_attr( $exam_subject->key ); ?>" class="fs-field__label"><?php echo esc_html( $exam_subject->name ); ?></label>
						<div class="fs-field__control">
							<input type="datetime-local" id="fs-config-exam-date-<?php echo esc_attr( $exam_subject->key ); ?>" name="exam_date__<?php echo esc_attr( $exam_subject->key ); ?>" data-exam-field
								value="<?php echo esc_attr( str_replace( ' ', 'T', $exam_when ) ); ?>" />
						</div>
					</div>
				<?php endforeach; ?>
			</div>
			<div class="fs-card__footer">
				<button type="submit" class="button button-primary js-config-save">Сохранить</button>
				<span class="fs-config-status js-config-status"></span>
			</div>
		</div>

		<!-- ======== Экзамены для гостей ======== -->
		<div class="fs-card fs-card--flat" id="fs-config-exams">
			<div class="fs-card__header">
				<h2 class="fs-card__title">Экзамены для гостей</h2>
			</div>
			<div class="fs-card__body">
				<?php if ( ! $exam_woo ) : ?>
					<p class="fs-card__desc">WooCommerce не активен: гостевая оплата недоступна.</p>
				<?php else : ?>
					<?php foreach ( array( 9 => 'Товар экзамена для 9 класса (ОГЭ)', 11 => 'Товар экзамена для 11 класса (ЕГЭ)' ) as $grade => $label ) : ?>
						<div class="fs-field">
							<label for="fs-config-exam-product-<?php echo esc_attr( (string) $grade ); ?>" class="fs-field__label"><?php echo esc_html( $label ); ?></label>
							<div class="fs-field__control">
								<select id="fs-config-exam-product-<?php echo esc_attr( (string) $grade ); ?>" name="exam_product_<?php echo esc_attr( (string) $grade ); ?>" data-exam-field>
									<option value="0">— не выбран —</option>
									<?php foreach ( $exam_prod as $product ) : ?>
										<option value="<?php echo esc_attr( (string) $product['id'] ); ?>" <?php selected( (int) ( $exam[ 'product_' . $grade ] ?? 0 ), (int) $product['id'] ); ?>>
											<?php echo esc_html( sprintf( '%s · %s ₽ · %s', $product['name'], $product['price'], $product['purchasable'] ? 'доступен' : 'недоступен к покупке' ) ); ?>
										</option>
									<?php endforeach; ?>
								</select>
							</div>
						</div>
					<?php endforeach; ?>
					<p class="fs-field__desc">Один и тот же товар можно выбрать для обоих классов. Цена берётся из магазина.</p>
				<?php endif; ?>

				<?php
				$exam_num( 'exam_hold_minutes', 'Срок временной брони, мин', (int) ( $exam['hold_minutes'] ?? 20 ), 5, 120, 'От 5 до 120 минут. Место удерживается за гостем, пока он оплачивает.' );
				$exam_num( 'exam_ip_active_holds', 'Активных броней с одного IP', (int) ( $exam['ip_active_holds'] ?? 40 ), 1, 10000, 'За общим адресом школы бывает до 20 человек — запас вдвое.' );
				$exam_num( 'exam_ip_hourly', 'Броней в час с одного IP', (int) ( $exam['ip_hourly'] ?? 60 ), 1, 10000, '' );
				$exam_num( 'exam_source_active_holds', 'Активных броней на ссылку школы', (int) ( $exam['source_active_holds'] ?? 60 ), 1, 10000, '' );
				$exam_num( 'exam_guest_retention_days', 'Хранение данных гостей, дней', (int) ( $exam['guest_retention_days'] ?? 365 ), 1, 3650, 'Считается от завершения проведения.' );
				$exam_num( 'exam_unpaid_retention_days', 'Хранение неоплаченных заявок, дней', (int) ( $exam['unpaid_retention_days'] ?? 30 ), 1, 3650, '' );
				$contacts = $exam['contacts'] ?? array();
				$exam_text( 'center_phone', 'Телефон центра', (string) ( $contacts['phone'] ?? '' ), 'Запасное значение: тема подставляет свои контакты через фильтр.' );
				$exam_text( 'center_email', 'Почта центра', (string) ( $contacts['email'] ?? '' ), '' );
				$exam_text( 'center_hours', 'Часы работы', (string) ( $contacts['hours'] ?? '' ), '' );
				$exam_text( 'center_address', 'Адрес', (string) ( $contacts['address'] ?? '' ), 'Например: Калининград, ул. Черняховского, д. 6, каб. 316 — номер кабинета в публичный адрес не попадает.' );
				?>

				<div class="fs-field">
					<span class="fs-field__label">Готовность к запуску</span>
					<ul class="fs-config-checklist">
						<?php foreach ( $exam_list as $item ) : ?>
							<li class="fs-config-checklist__item <?php echo $item['ok'] ? 'is-ok' : 'is-fail'; ?>">
								<?php echo $item['ok'] ? '✔' : '✖'; ?>
								<?php echo esc_html( $item['label'] ); ?>
								<?php if ( ! $item['ok'] ) : ?>
									<span class="fs-field__desc"> — <?php echo esc_html( $item['hint'] ); ?></span>
								<?php endif; ?>
							</li>
						<?php endforeach; ?>
					</ul>
					<p class="fs-field__desc">Пока есть непройденный пункт, проведение с включённой «Записью гостей» опубликовать нельзя.</p>
				</div>
			</div>
			<div class="fs-card__footer">
				<button type="submit" class="button button-primary js-config-save">Сохранить</button>
				<span class="fs-config-status js-config-status"></span>
			</div>
		</div>

	</form>
	<?php foreach ( $profiles as $key => [ $item, $profile, $fields ] ) :
		$rows = $examProfiles->rows( $key, $profile );
		?>
		<details class="fs-card fs-card--flat fs-exam-panel" id="exam-panel-<?php echo esc_attr( $key ); ?>" <?php echo '' === $fields['type'] ? 'hidden' : ''; ?>>
			<summary class="fs-card__header"><strong><?php echo esc_html( $item->name ); ?></strong><span data-exam-summary></span></summary>
			<form class="fs-exam-profile" id="exam-form-<?php echo esc_attr( $key ); ?>">
				<input type="hidden" name="security" value="<?php echo esc_attr( \Inc\Enums\Wp\Nonce::Subject->create() ); ?>">
				<input type="hidden" name="key" value="<?php echo esc_attr( $key ); ?>">
				<div class="fs-card__body">
					<p data-fixed-format></p>
					<fieldset data-exam-structure>
						<div class="fs-exam-line">
							<label>Год <input name="exam_year" type="number" min="2000" max="2100" required value="<?php echo (int) $fields['year']; ?>"></label>
							<label>Время, мин <input name="exam_duration" type="number" min="1" max="600" required value="<?php echo (int) $fields['duration']; ?>"></label>
						</div>
						<h3>Структура варианта</h3>
						<p>Номера и шаблоны взяты из каталога. Для всех развёрнутых ответов нужен один общий PDF работы.</p>
						<?php if ( ! $rows ) : ?>
							<p>Сначала добавьте номера заданий в каталог предмета.</p>
						<?php else : ?>
						<table class="widefat striped"><thead><tr><th>№</th><th>Шаблон</th><th>Проверка</th><th>Баллы</th></tr></thead><tbody>
						<?php foreach ( $rows as $n => $row ) : ?>
							<tr><th scope="row"><?php echo (int) $n; ?></th><td><?php echo esc_html( $row['label'] ); ?></td>
								<td><?php if ( $row['paper'] ) : ?>Вручную · PDF<?php else : ?>
									<select name="exam_modes[<?php echo (int) $n; ?>]" aria-label="Ответ №<?php echo (int) $n; ?>">
										<option value="text">Текст</option>
										<option value="numeric" <?php selected( $row['mode'], 'numeric' ); ?>>Число или текст</option>
									</select>
								<?php endif; ?></td>
								<td><input class="small-text" aria-label="Баллы №<?php echo (int) $n; ?>" type="number" required min="1" max="300" name="exam_weights[<?php echo (int) $n; ?>]" value="<?php echo (int) $row['max']; ?>" data-weight></td>
							</tr>
						<?php endforeach; ?>
						</tbody></table>
						<?php endif; ?>
						<h3>Шкала перевода <button type="button" class="button-link fs-exam-help" aria-describedby="hint-<?php echo esc_attr( $key ); ?>" aria-label="Как заполнить шкалу">ⓘ<span role="tooltip" id="hint-<?php echo esc_attr( $key ); ?>">Первичный балл — сумма баллов за задания. Первое число задаёт результат за 0 баллов, второе за 1 и так далее. Например, для ЕГЭ с максимумом 2 шкала «0 60 100» переводит 1 балл в 60. Это условный пример.</span></button></h3>
						<p data-scale-hint aria-live="polite"></p>
						<textarea class="large-text" rows="3" name="exam_scale" aria-label="Шкала перевода"><?php echo esc_textarea( $fields['scale'] ); ?></textarea>
						<p><label><input type="checkbox" name="exam_enabled" value="1" <?php checked( $fields['enabled'] ); ?>> Шкала утверждена, разрешить проведение вне тестового окружения</label></p>
					</fieldset>
				</div>
				<div class="fs-card__footer"><button class="button button-primary" type="submit">Сохранить формат</button><span role="status"></span></div>
			</form>
		</details>
	<?php endforeach; ?>

</div>
</div>
