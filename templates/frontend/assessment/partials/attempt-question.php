<?php
/**
 * Один блок задания попытки (.fs-attempt-question) — общий для одностраничного
 * списка (Control) и станции-навигатора (Ege, D16.7). Разметка идентична, чтобы
 * JS (autosave/файлы/сдача) работал одинаково в обоих режимах.
 *
 * @var int                                                     $taskId
 * @var int                                                     $i          Порядковый индекс (0-based).
 * @var array<int, array{template: string, materials: array, condition: string}> $taskViews
 */
declare( strict_types=1 );

use Inc\Enums\Subject\TaskTemplate;

$task = get_post( $taskId );
if ( ! $task ) {
	return;
}

$taskView     = $taskViews[ (int) $taskId ] ?? array( 'template' => '', 'materials' => array(), 'condition' => '', 'subparts' => array() );
$fs_template  = TaskTemplate::fromDatabase( (string) $taskView['template'] );
$isFileAnswer = $fs_template->isFileAnswerShape();
// «Задание Робо»: ответ — только код, проверяет преподаватель.
$isCodeAnswer = $fs_template->isCodeOnlyAnswer();
$subparts     = is_array( $taskView['subparts'] ?? null ) ? $taskView['subparts'] : array();
if ( ! isset( $fs_seq ) ) {
	$fs_seq = 0;
}
?>

<?php if ( ! empty( $subparts ) ) : ?>
	<?php /* Задача 3: составное задание (Triple) — 3 подпункта, одно сохранение (JSON на родительский task_id). */ ?>
	<div class="fs-attempt-question fs-attempt-question--triple"
		data-task-id="<?php echo esc_attr( (string) $taskId ); ?>"
		data-template="triple">
		<?php foreach ( $subparts as $sub ) : ?>
			<?php ++$fs_seq; ?>
			<div class="fs-attempt-subpart">
				<div class="fs-attempt-question-number">
					<?php echo esc_html( (string) $fs_seq ); ?>.
					<span class="fs-attempt-subpart-tag">задание <?php echo esc_html( (string) $sub['number'] ); ?></span>
				</div>
				<div class="fs-attempt-question-content wpc">
					<?php echo \Inc\Shared\SafeHtml::post( $sub['condition'] ); ?>
				</div>
				<div class="fs-form-group">
					<textarea
						class="fs-attempt-answer"
						data-sub="<?php echo esc_attr( (string) $sub['key'] ); ?>"
						rows="3"
						placeholder="Ваш ответ…"
					></textarea>
				</div>
			</div>
		<?php endforeach; ?>
	</div>
	<?php return; ?>
<?php endif; ?>

<?php ++$fs_seq; ?>
<div class="fs-attempt-question"
	data-task-id="<?php echo esc_attr( (string) $taskId ); ?>"
	<?php echo $isFileAnswer ? 'data-template="file_answer"' : ''; ?>>
	<div class="fs-attempt-question-number"><?php echo esc_html( (string) $fs_seq ); ?>.</div>
	<div class="fs-attempt-question-content wpc">
		<?php echo \Inc\Shared\SafeHtml::post( $taskView['condition'] ); ?>
	</div>

	<?php if ( $fs_template->hasTaskMaterials() && ! empty( $taskView['materials'] ) ) : ?>
		<div class="fs-attempt-materials">
			<div class="fs-attempt-materials__title">Материалы задания:</div>
			<?php foreach ( $taskView['materials'] as $material ) : ?>
				<a class="fs-attempt-materials__link"
					href="<?php echo esc_url( $material['url'] ); ?>"
					target="_blank" rel="noopener noreferrer">
					<?php echo esc_html( $material['name'] ); ?>
				</a>
			<?php endforeach; ?>
		</div>
	<?php endif; ?>

	<div class="fs-form-group">
		<?php if ( $isCodeAnswer ) : ?>
			<textarea
				class="fs-attempt-answer fs-attempt-answer--code"
				name="answer_<?php echo esc_attr( (string) $taskId ); ?>"
				rows="14"
				spellcheck="false"
				aria-label="Код программы"
				placeholder="Вставьте код программы — его проверит преподаватель"
			></textarea>
		<?php elseif ( ! $fs_template->isFileOnlyAnswer() ) : ?>
			<textarea
				class="fs-attempt-answer"
				name="answer_<?php echo esc_attr( (string) $taskId ); ?>"
				rows="<?php echo $isFileAnswer ? 5 : 3; ?>"
				placeholder="<?php echo $isFileAnswer ? 'Текст решения (необязательно, если прикладываете файл)…' : 'Ваш ответ…'; ?>"
			></textarea>
		<?php endif; ?>

		<?php if ( $isFileAnswer ) : ?>
			<div class="fs-attempt-files">
				<div class="fs-attempt-files__chips"></div>
				<div class="fs-attempt-files__controls">
					<input type="file" class="fs-attempt-files__input" hidden multiple
						accept=".jpg,.jpeg,.png,.gif,.webp,.heic,.pdf,.doc,.docx,.pptx,.xls,.xlsx,.ods,.odt,.odp,.kum,.txt,.py,.zip,.rar">
					<button type="button" class="fs-btn fs-btn--secondary fs-attempt-files__add">
						📎 Прикрепить файлы
					</button>
					<span class="fs-attempt-files__status" aria-live="polite"></span>
				</div>
				<p class="fs-attempt-files__hint">
					Проверяется преподавателем вручную. Фото/PDF/документ/презентация/.py/архив ZIP или RAR, до 20 МБ.
				</p>
			</div>
		<?php endif; ?>
	</div>
</div>
