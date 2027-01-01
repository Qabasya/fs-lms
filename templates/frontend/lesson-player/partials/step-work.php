<?php
/**
 * Работа-шаг плеера (D19, T14.10): воркбар с прогрессом и «Завершить работу»,
 * стек карточек задач с виджетами и чипами «сохранён/нет ответа».
 * Прохождение/результаты переключает step-work.js; сдача — SubmitBatchWork.
 *
 * @var array  $step       Шаг из LessonPlayerService::buildView.
 * @var array  $render     Render-данные шага (LessonPlayerService::renderWorkData).
 * @var bool   $is_preview Признак preview-плеера курса (Фаза 5) — блокирует «Завершить работу».
 * @var bool|null $is_teacher_view Режим преподавателя (не предпросмотр): только условия и «Показать решение».
 * @var bool|null $is_teacher Teacher-режим занятия (бейдж в топбаре). Эталон задачи работы
 *                           подключается по наличию tasks[].solution, а не по флагу.
 * @var string $edit_url   Ссылка «Редактировать» в конструктор (#15-E), пусто вне preview.
 *
 * @package FS LMS
 */

declare( strict_types=1 );

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

use Inc\Enums\Course\WorkType;
use Inc\Enums\Ui\Icon;
use Inc\Services\Shared\Pluralizer;

if ( empty( $render['work_found'] ) ) : ?>
	<div class="card16">
		<div class="kick">
			<?php if ( ! empty( $edit_url ) ) : ?>
				<a class="b b-gh b-sm pv-edit" href="<?php echo esc_url( $edit_url ); ?>" target="_blank" rel="noopener"><?php esc_html_e( 'Редактировать', 'fs-lms' ); ?></a>
			<?php endif; ?>
		</div>
		<h2><?php echo esc_html( $step['title'] ); ?></h2>
		<div class="gap16">
			<p class="step-muted"><?php esc_html_e( 'Работа недоступна. Обратитесь к преподавателю.', 'fs-lms' ); ?></p>
		</div>
	</div>
	<?php
	return;
endif;

$work_tasks     = is_array( $render['tasks'] ?? null ) ? $render['tasks'] : array();

// Режим преподавателя: условия и «Показать решение», без полей ответа и сдачи.
if ( ! empty( $is_teacher_view ) ) {
	$tw_type  = 'work';
	$tw_work_type = WorkType::fromValueOrDefault( (string) ( $render['work_type'] ?? '' ) )->value;
	$tw_title = (string) $render['title'];
	$tw_tasks = $work_tasks;
	$tw_meta  = sprintf(
		/* translators: 1: work type label, 2: task count, 3: total points */
		__( '%1$s · задач: %2$d · баллов: %3$d', 'fs-lms' ),
		$render['work_type_label'],
		(int) $render['task_count'],
		(int) $render['total_points']
	);
	include __DIR__ . '/teacher-work.php';
	return;
}

$practice = WorkType::Practice->value === ( $render['work_type'] ?? '' );
$work_has_sub   = ! $practice && ! empty( $render['submission'] );
// «Проверить ответ» — только в практике; в самостоятельной и домашней проверка идёт сдачей.
$work_check_allowed = WorkType::fromValueOrDefault( (string) ( $render['work_type'] ?? '' ) )->allowsInlineCheck();
$work_state     = array(
	'work_id'       => (int) $render['ref'],
	'practice'      => $practice,
	'draft_owner'   => get_current_user_id(),
	'resume_work'   => ! empty( $render['resume_work'] ),
	'submission'    => $render['submission'] ?? null,
	'task_results'  => $render['task_results'] ?? array(),
	'solutions'     => $render['solutions'] ?? array(),
	'past_due'      => (bool) ( $render['past_due'] ?? false ),
	// Лимит сдач (настройка работы, 0 — без ограничений): предупреждения и блок «Пройти заново».
	'attempts_used'   => (int) ( $render['attempts_used'] ?? 0 ),
	'max_attempts'    => (int) ( $render['max_attempts'] ?? 0 ),
	// Засчитанные задания: при пересдаче ответ остаётся, правка закрыта.
	'locked_task_ids' => array_map( 'intval', (array) ( $render['locked_task_ids'] ?? array() ) ),
	// Проверки ответа кнопкой в текущем раунде (чипы «Решено верно/неверно» после перезагрузки).
	'checks'          => (object) ( $render['checks'] ?? array() ),
	'checks_max'      => (int) ( $render['checks_max'] ?? 0 ),
);
$work_meta_line = sprintf(
	/* translators: 1: work type label, 2: task count, 3: total points */
	$practice ? __( '%1$s · задач: %2$d · баллов: %3$d', 'fs-lms' ) : __( '%1$s · задач: %2$d · баллов: %3$d · ответы можно менять до завершения', 'fs-lms' ),
	$render['work_type_label'],
	(int) $render['task_count'],
	(int) $render['total_points']
);
?>
<div class="work-root"
	data-work-type="<?php echo esc_attr( WorkType::fromValueOrDefault( (string) ( $render['work_type'] ?? '' ) )->value ); ?>"
	data-work-id="<?php echo esc_attr( (string) $render['ref'] ); ?>"
	data-state='<?php echo esc_attr( (string) wp_json_encode( $work_state ) ); ?>'>

	<div class="work-progress" data-work-progress-root <?php echo $work_has_sub ? 'hidden' : ''; ?>>
		<div class="a-workbar">
			<?php // «К курсу» внутри воркбара — видна, пока шапка плеера спрятана прокруткой (_step-work.scss). ?>
			<?php if ( ! empty( $back_url ) ) : ?>
				<a class="wb-back" href="<?php echo esc_url( $back_url ); ?>" data-tooltip-placement="anchor" data-tooltip="<?php esc_attr_e( 'Вернуться в кабинет', 'fs-lms' ); ?>" aria-label="<?php esc_attr_e( 'Вернуться в кабинет', 'fs-lms' ); ?>">
					<?php echo Icon::Back->svg(); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?>
				</a>
			<?php endif; ?>
			<div class="wb-t">
				<b><?php echo esc_html( (string) $render['title'] ); ?></b>
				<span><?php echo esc_html( $work_meta_line ); ?></span>
			</div>
			<span class="wb-sp"></span>
			<?php if ( ! empty( $edit_url ) ) : ?>
				<a class="b b-gh b-sm pv-edit" href="<?php echo esc_url( $edit_url ); ?>" target="_blank" rel="noopener"><?php esc_html_e( 'Редактировать', 'fs-lms' ); ?></a>
			<?php endif; ?>
			<span class="work-attempts-note" data-work-attempts hidden></span>
			<div class="a-prog">
				<span class="ap-txt" data-work-prog-txt></span>
				<span class="ap-bar"><span data-work-prog-bar></span></span>
			</div>
			<?php if ( ! $practice ) : ?>
			<button type="button" class="b b-pri" data-work-finish>
				<?php echo Icon::Flag->svg(); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?>
				<?php esc_html_e( 'Завершить работу', 'fs-lms' ); ?>
			</button>
			<?php endif; ?>
		</div>

		<?php if ( ! empty( $is_preview ) ) : ?>
			<p class="step-muted pv-note"><?php esc_html_e( 'Это предпросмотр — ответы не сохраняются.', 'fs-lms' ); ?></p>
		<?php endif; ?>

		<?php if ( ! empty( $render['instructions'] ) ) : ?>
			<div class="a-task work-instructions">
				<div class="wpc"><?php echo \Inc\Shared\SafeHtml::post( (string) $render['instructions'] ); ?></div>
			</div>
		<?php endif; ?>

		<?php if ( $practice ) : ?>
			<p class="wnote" data-practice-status role="status"></p>
			<button type="button" class="b" data-practice-reload hidden>Повторить загрузку</button>
		<?php endif; ?>
		<div class="wstack">
			<?php foreach ( $work_tasks as $work_i => $work_task ) : ?>
				<?php // «Проверить ответ» — у ученика и в предпросмотре (там dry-run, без лимита и записи).
				$work_task_checkable = $work_check_allowed && ! empty( $work_task['check_enabled'] ); ?>
				<div class="a-task"
					data-task-id="<?php echo esc_attr( (string) $work_task['task_id'] ); ?>"
					data-max-score="<?php echo esc_attr( (string) ( $work_task['max_score'] ?? 1 ) ); ?>"
					data-auto="<?php echo esc_attr( $work_task['auto_grade'] ? '1' : '0' ); ?>"
					data-title="<?php echo esc_attr( (string) $work_task['title'] ); ?>">
					<div class="th">
						<span class="tkn"><?php echo esc_html( (string) ( $work_i + 1 ) ); ?></span>
						<b><?php echo esc_html( (string) $work_task['title'] ); ?></b>
						<?php if ( $practice ) : ?>
							<span data-practice-badge class="stc" hidden></span>
						<?php endif; ?>
						<span class="stc" data-task-points><?php echo esc_html( Pluralizer::withNumber( (int) ( $work_task['max_score'] ?? 1 ), 'балл', 'балла', 'баллов' ) ); ?></span>
						<?php if ( ! $practice ) : ?>
						<span class="stc stc-none" data-task-chip><?php esc_html_e( 'Нет ответа', 'fs-lms' ); ?></span>
						<?php if ( $work_task_checkable ) : ?>
							<button type="button" class="b b-sm b-dis" data-task-check disabled><?php esc_html_e( 'Проверить ответ', 'fs-lms' ); ?></button>
						<?php endif; ?>
						<?php endif; ?>
					</div>

					<?php
					$cond_task  = $work_task;
					$cond_class = 'q wpc';
					include __DIR__ . '/task-condition.php';
					?>

					<?php foreach ( (array) ( $work_task['files'] ?? array() ) as $work_task_file ) : ?>
						<?php $attach_file = $work_task_file; include __DIR__ . '/attach-file.php'; ?>
					<?php endforeach; ?>

					<div class="tgap">
						<div class="fs-task-widget"
							data-template="<?php echo esc_attr( (string) $work_task['template'] ); ?>"
							data-widget='<?php echo esc_attr( (string) wp_json_encode( $work_task['widget_data'] ?? array() ) ); ?>'></div>
						<?php if ( $practice ) : ?>
							<div class="practice-task-actions">
								<button type="button" class="b b-pri" data-practice-submit disabled><?php echo esc_html( $work_task['auto_grade'] ? 'Проверить ответ' : 'Отправить на проверку' ); ?></button>
							</div>
							<p class="wnote" data-practice-note role="status"></p>
						<?php else : ?>
						<span class="wnote">
							<?php
							if ( $is_preview ) {
								esc_html_e( 'Пробный ответ не сохраняется.', 'fs-lms' );
							} elseif ( 'file_only' === ( $work_task['widget_data']['type'] ?? '' ) ) {
								esc_html_e( 'Файл отправится преподавателю при завершении работы.', 'fs-lms' );
							} elseif ( $work_task_checkable && (int) ( $render['checks_max'] ?? 0 ) > 0 ) {
								echo esc_html(
									sprintf(
										/* translators: %d: сколько раз можно проверить ответ на задачу */
										__( 'Ответ сохраняется автоматически · можно проверить до завершения (до %d раз)', 'fs-lms' ),
										(int) ( $render['checks_max'] ?? 0 )
									)
								);
							} elseif ( $work_task_checkable ) {
								esc_html_e( 'Ответ сохраняется автоматически · можно проверить до завершения', 'fs-lms' );
							} elseif ( $work_task['auto_grade'] ) {
								esc_html_e( 'Ответ сохраняется автоматически · правильность станет видна после завершения', 'fs-lms' );
							} else {
								esc_html_e( 'Развёрнутый ответ оценивает преподаватель после завершения работы', 'fs-lms' );
							}
							?>
						</span>
						<?php endif; ?>
						<?php
						// Эталон по задаче работы; кому он достаётся — решает сервер.
						if ( ! empty( $work_task['solution'] ) ) :
							$teacher_solution = $work_task['solution'];
							include __DIR__ . '/teacher-solution.php';
						endif;
						?>
					</div>
				</div>
			<?php endforeach; ?>
		</div>
	</div>

	<div class="work-results" data-work-results-root <?php echo $work_has_sub ? '' : 'hidden'; ?>>
		<!-- Наполняет step-work.js: сводка + карточки вердиктов (T14.11) -->
	</div>
</div>
