<?php

declare( strict_types=1 );

use Inc\Enums\Ui\Icon;

/**
 * Разбор работы: показатели, навигация по заданиям и карточки заданий (этапы 11b.3 и 12.3).
 *
 * Общий партиал страницы результата гостя и школьного отчёта: одна разметка — одни стили (`_exam-result.scss`).
 * Данные готовит {@see \Inc\Services\Exam\GuestResultViewService}. HTML условий приходит из банка заданий (авторский контент)
 * и пропускается через `wp_kses_post`; всё остальное экранируется.
 *
 * @package FS LMS
 *
 * @var list<array<string, mixed>> $units
 * @var array{correct: int, incorrect: int, unanswered: int, pending: int} $counts
 * @var list<array<string, mixed>> $tasks
 * @var string|null $duration_text Время, затраченное на работу («ЧЧ:ММ:СС»); пусто — не показывать.
 * @var string|null $answer_label Подпись ответа участника; по умолчанию «Ваш ответ:» (отчёт школе задаёт «Ответ ученика:»).
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

$answer_label = $answer_label ?? __( 'Ваш ответ:', 'fs-lms' );
?>
	<dl class="fs-exam-result__stats">
		<div class="fs-exam-result__stat is-correct"><dt><?php esc_html_e( 'Верно', 'fs-lms' ); ?></dt><dd><?php echo (int) $counts['correct']; ?></dd></div>
		<div class="fs-exam-result__stat is-incorrect"><dt><?php esc_html_e( 'Неверно', 'fs-lms' ); ?></dt><dd><?php echo (int) $counts['incorrect']; ?></dd></div>
		<div class="fs-exam-result__stat is-unanswered"><dt><?php esc_html_e( 'Не решено', 'fs-lms' ); ?></dt><dd><?php echo (int) $counts['unanswered']; ?></dd></div>
		<?php if ( '' !== (string) ( $duration_text ?? '' ) ) : ?>
			<div class="fs-exam-result__stat"><dt><?php esc_html_e( 'Затрачено времени', 'fs-lms' ); ?></dt><dd><?php echo esc_html( (string) $duration_text ); ?></dd></div>
		<?php endif; ?>
		<?php if ( $counts['pending'] > 0 ) : ?>
			<div class="fs-exam-result__stat is-pending"><dt><?php esc_html_e( 'Проверяется', 'fs-lms' ); ?></dt><dd><?php echo (int) $counts['pending']; ?></dd></div>
		<?php endif; ?>
	</dl>

	<nav class="fs-exam-result__nav" aria-label="<?php esc_attr_e( 'Задания', 'fs-lms' ); ?>">
		<?php foreach ( $units as $unit ) : ?>
			<a class="fs-exam-result__chip is-<?php echo esc_attr( (string) $unit['status'] ); ?>" href="#<?php echo esc_attr( (string) $unit['anchor'] ); ?>"><?php echo esc_html( '' !== (string) $unit['number'] ? (string) $unit['number'] : '·' ); ?></a>
		<?php endforeach; ?>
	</nav>

	<?php if ( ! empty( $variant ) ) : ?><p class="fs-exam-task__line"><?php echo esc_html( $variant ); ?></p><?php endif; ?>
	<div class="fs-exam-result__tasks">
		<?php foreach ( $tasks as $task ) : ?>
			<article class="fs-task-card fs-exam-task is-<?php echo esc_attr( (string) $task['verdict'] ); ?>" id="<?php echo esc_attr( (string) $task['anchor'] ); ?>">
				<div class="fs-task-card__body">
				<header class="fs-exam-task__head">
					<span class="fs-exam-task__n"><?php echo esc_html( sprintf( 'Задание %d', (int) $task['n'] ) ); ?></span>
					<span class="fs-exam-task__verdict"><?php echo esc_html( (string) $task['verdict_text'] ); ?></span>
					<?php if ( is_array( $task['answer_time'] ?? null ) ) : ?>
						<span class="fs-exam-task__time" title="<?php echo esc_attr( (string) $task['answer_time']['title'] ); ?>"><?php echo esc_html( (string) $task['answer_time']['text'] ); ?></span>
					<?php endif; ?>
					<?php if ( null !== $task['score'] ) : ?>
						<span class="fs-exam-task__score"><?php echo esc_html( rtrim( rtrim( number_format( (float) $task['score'], 1, '.', '' ), '0' ), '.' ) . ( null !== $task['max_score'] ? ' / ' . rtrim( rtrim( number_format( (float) $task['max_score'], 1, '.', '' ), '0' ), '.' ) : '' ) ); ?></span>
					<?php endif; ?>
				</header>

				<div class="fs-task-condition fs-exam-task__cond"><?php echo wp_kses_post( (string) $task['condition'] ); ?></div>

				<?php if ( 'pending' === $task['verdict'] ) : ?>
					<p class="fs-exam-task__note"><?php esc_html_e( 'Проверяется преподавателем.', 'fs-lms' ); ?></p>
				<?php endif; ?>

				<?php if ( empty( $task['paper_answer'] ) && ( '' !== (string) $task['answer'] || '' === (string) $task['code'] ) ) : ?>
					<p class="fs-exam-task__line"><span class="fs-exam-task__label"><?php echo esc_html( $answer_label ); ?></span> <?php echo '' !== (string) $task['answer'] ? esc_html( (string) $task['answer'] ) : '—'; ?></p>
				<?php endif; ?>

				<?php if ( '' !== (string) $task['code'] ) : ?>
					<pre class="fs-exam-task__code"><code><?php echo esc_html( (string) $task['code'] ); ?></code></pre>
				<?php endif; ?>

				<?php
				// Файлы задания (приложил автор) и файлы ученика — кнопки скачивания; файл чужого сайта открывается во вкладке.
				$file_groups = array(
					__( 'Файлы задания:', 'fs-lms' ) => (array) ( $task['task_files'] ?? array() ),
					__( 'Файлы ученика:', 'fs-lms' ) => (array) $task['files'],
				);
				foreach ( $file_groups as $files_label => $files ) :
					if ( array() === $files ) {
						continue;
					}
					?>
					<div class="fs-exam-task__files">
						<span class="fs-exam-task__label"><?php echo esc_html( $files_label ); ?></span>
						<div class="fs-exam-task__file-list">
							<?php foreach ( $files as $file ) : ?>
								<a class="fs-exam-task__file" href="<?php echo esc_url( (string) ( $file['url'] ?? '' ) ); ?>"
									<?php echo false === ( $file['download'] ?? true ) ? 'target="_blank" rel="noopener noreferrer"' : 'download="' . esc_attr( (string) ( $file['name'] ?? '' ) ) . '"'; ?>>
									<?php echo Icon::Download->svg(); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?>
									<span><?php echo esc_html( (string) ( $file['name'] ?? __( 'Файл', 'fs-lms' ) ) ); ?></span>
								</a>
							<?php endforeach; ?>
						</div>
					</div>
				<?php endforeach; ?>

				<?php if ( '' !== (string) $task['correct'] ) : ?>
					<p class="fs-exam-task__line is-correct"><span class="fs-exam-task__label"><?php esc_html_e( 'Правильный ответ:', 'fs-lms' ); ?></span> <?php echo esc_html( (string) $task['correct'] ); ?></p>
				<?php endif; ?>

				<?php if ( ! empty( $task['paper_answer'] ) ) : ?>
					<?php if ( ! empty( $task['not_started'] ) ) : ?>
						<p class="fs-exam-task__line"><span class="fs-exam-task__label">Не приступал</span></p>
					<?php elseif ( ! empty( $task['levels'] ) ) : ?>
						<p class="fs-exam-task__line"><?php echo nl2br( esc_html( (string) ( $task['levels'][ (int) $task['score'] ] ?? '' ) ) ); ?></p>
					<?php else : ?>
						<?php foreach ( $task['criteria'] ?? array() as $criterion ) : ?>
							<p class="fs-exam-task__line"><?php echo nl2br( esc_html( $criterion['label'] ) ); ?> — <?php echo esc_html( (string) ( $criterion['awarded'] ?? '—' ) . ' / ' . (string) $criterion['max_points'] ); ?></p>
						<?php endforeach; ?>
					<?php endif; ?>
					<?php if ( ! empty( $task['feedback'] ) ) : ?><p class="fs-exam-task__line"><?php echo nl2br( esc_html( $task['feedback'] ) ); ?></p><?php endif; ?>
				<?php endif; ?>
				</div>

				<?php
				// Решение — тот же блок вкладок, что и в тренажёре: кнопка в панели карточки, листинг кода
				// разворачивается в редактор с подсветкой (`code.js-code`, code-block.js). Идентификатор панели —
				// по якорю задания: на странице отчёта карточек много.
				if ( is_array( $task['solution'] ) ) :
					$panel_id = 'fs-exam-solution-' . (string) $task['anchor'];
					?>
					<div class="fs-task-tabs">
						<div class="fs-tabs-toolbar">
							<div class="fs-tabs-nav" role="tablist" aria-label="<?php esc_attr_e( 'Материалы задания', 'fs-lms' ); ?>">
								<button type="button" id="<?php echo esc_attr( $panel_id . '-btn' ); ?>" class="fs-tab-btn" role="tab" aria-selected="false" aria-controls="<?php echo esc_attr( $panel_id ); ?>" data-tab="<?php echo esc_attr( $panel_id ); ?>"><?php esc_html_e( 'Показать решение', 'fs-lms' ); ?></button>
							</div>
						</div>
						<div class="fs-tabs-content">
							<div id="<?php echo esc_attr( $panel_id ); ?>" class="fs-tab-panel" role="tabpanel" aria-labelledby="<?php echo esc_attr( $panel_id . '-btn' ); ?>" data-panel="<?php echo esc_attr( $panel_id ); ?>">
								<?php if ( '' !== trim( (string) ( $task['solution']['html'] ?? '' ) ) ) : ?>
									<?php echo wp_kses_post( (string) $task['solution']['html'] ); ?>
								<?php endif; ?>
								<?php if ( '' !== trim( (string) ( $task['solution']['code'] ?? '' ) ) ) : ?>
									<pre><code class="js-code" data-lang="Python"><?php echo esc_html( (string) $task['solution']['code'] ); ?></code></pre>
								<?php endif; ?>
							</div>
						</div>
					</div>
				<?php endif; ?>
			</article>
		<?php endforeach; ?>
	</div>

<?php if ( ! empty( $scan['open_url'] ) ) : ?>
	<section class="fs-exam-result__scan">
		<h3><?php esc_html_e( 'Скан экзаменационной работы', 'fs-lms' ); ?></h3>
		<p>
			<a href="<?php echo esc_url( $scan['open_url'] ); ?>" target="_blank" rel="noopener noreferrer"><?php echo esc_html( $scan['name'] ); ?></a>
			<span><?php echo esc_html( size_format( (int) $scan['size'], 2 ) ); ?></span>
		</p>
		<p><a href="<?php echo esc_url( $scan['open_url'] ); ?>" target="_blank" rel="noopener noreferrer"><?php esc_html_e( 'Открыть PDF', 'fs-lms' ); ?></a> · <a href="<?php echo esc_url( $scan['download_url'] ); ?>"><?php esc_html_e( 'Скачать', 'fs-lms' ); ?></a></p>
	</section>
<?php endif; ?>
