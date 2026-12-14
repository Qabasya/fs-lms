<?php

declare( strict_types=1 );

/** Official hybrid exam: never render answers or criteria from the catalog. */
?>
<div class="fs-page-wrapper">
	<div class="fs-assessment-page fs-hybrid-page">
		<?php if ( $previewMode ) : ?>
			<div class="fs-assessment-notice fs-hybrid-instructions">Предпросмотр экзамена. Попытка не создаётся, ответы не сохраняются.</div>
		<?php endif; ?>
		<?php if ( $activeAttempt || $previewMode ) : ?>
			<div id="fs-hybrid-form" data-hybrid-exam="1"<?php if ( $previewMode ) : ?> data-preview="1"<?php else : ?>
				data-attempt-id="<?php echo esc_attr( (string) $activeAttempt->id ); ?>"
				data-deadline="<?php echo esc_attr( $activeAttempt->deadlineAt ); ?>"
				data-now="<?php echo esc_attr( $now ); ?>"<?php endif; ?>>
				<p class="fs-assessment-notice fs-hybrid-instructions">Сохраните ответы на задания с полем ввода. Развёрнутые решения запишите на бумаге и сдайте преподавателю.</p>
				<form id="fs-hybrid-answers" class="wstack" novalidate>
					<?php foreach ( $taskViews as $task ) : ?>
						<?php $saved = $task['online'] && '' !== trim( $task['input'] ); ?>
						<section class="a-task" data-task-id="<?php echo esc_attr( (string) $task['task_id'] ); ?>">
							<div class="th">
								<span class="tkn"><?php echo esc_html( (string) $task['number'] ); ?></span>
								<b>Задание №<?php echo esc_html( (string) $task['number'] ); ?></b>
								<?php if ( isset( $task['max'] ) ) : ?>
									<span class="stc"><?php echo esc_html( \Inc\Services\Shared\Pluralizer::withNumber( (int) $task['max'], 'балл', 'балла', 'баллов' ) ); ?></span>
								<?php endif; ?>
								<span class="stc <?php echo $saved ? 'stc-saved' : 'stc-none'; ?>" data-hybrid-chip><?php echo esc_html( ! $task['online'] ? 'На бумаге' : ( $saved ? 'Ответ сохранён' : 'Нет ответа' ) ); ?></span>
							</div>
							<div class="q wpc"><?php echo wp_kses_post( $task['condition_html'] ); ?></div>
							<?php foreach ( $task['files'] ?? array() as $file ) : ?>
								<a class="fs-attempt-materials__link" href="<?php echo esc_url( (string) ( $file['url'] ?? '' ) ); ?>" target="_blank" rel="noopener noreferrer"><?php echo esc_html( (string) ( $file['name'] ?? 'Материалы задания' ) ); ?></a>
							<?php endforeach; ?>
							<?php if ( $task['online'] ) : ?>
								<div class="fs-hybrid-answer-row">
									<input type="text" class="fs-attempt-answer" aria-label="Ответ" placeholder="Введите ответ" inputmode="text" maxlength="128" autocomplete="off" value="<?php echo esc_attr( $task['input'] ); ?>" <?php if ( $saved ) : ?>readonly<?php endif; ?>>
									<button type="button" class="b <?php echo $saved ? '' : 'b-pri b-dis'; ?>" data-hybrid-save <?php disabled( ! $saved ); ?>><?php echo esc_html( $saved ? 'Изменить ответ' : 'Сохранить ответ' ); ?></button>
								</div>
								<p class="fs-save-status" aria-live="polite"></p>
							<?php else : ?>
								<p class="wnote">Для решения используйте Бланк ответов №2</p>
							<?php endif; ?>
						</section>
					<?php endforeach; ?>
					<?php if ( ! $previewMode ) : ?>
						<div class="fs-attempt-actions"><button type="submit" class="b b-pri fs-submit-attempt-btn">Завершить экзамен</button></div>
					<?php endif; ?>
				</form>
				<div id="fs-assessment-result" hidden><p class="fs-result-score" aria-live="polite"></p></div>
			</div>
		<?php elseif ( $lastAttempt ) : ?>
			<div class="a-task fs-hybrid-intro">
				<p>Экзамен завершён.<br> Сдайте все бланки преподавателю<br>Итог будет направлен вам после проверки.<br>Можете закрыть браузер и выключить компьютер</p>
				<a class="b b-pri" href="<?php echo esc_url( $backUrl ); ?>">Выйти на главную</a>
			</div>
		<?php else : ?>
			<div class="a-task fs-hybrid-intro">
				<p>При выполнении заданий с кратким ответом впишите в поле для ответа цифру, которая соответствует номеру правильного ответа, или число, слово, последовательность букв (слов) или цифр.<br>Ответ следует записывать без пробелов и каких-либо дополнительных символов. Дробную часть отделяйте от целой десятичной запятой. Единицы измерений писать не нужно.
                </p>
				<button type="button" class="b b-pri" id="fs-start-attempt-btn"
					data-assessment-id="<?php echo esc_attr( (string) $assessment->id ); ?>">Начать экзамен</button>
				<p class="fs-start-notice" id="fs-start-notice" aria-live="polite"></p>
			</div>
		<?php endif; ?>
	</div>
</div>
