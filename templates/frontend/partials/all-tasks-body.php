<?php
/**
 * Тело страницы «Все задания» (тренажёр предмета).
 *
 * SSR-разметка текущей страницы + точки монтирования для AllTasksPage (JS):
 * динамические группы фильтров-таксономий, карточки заданий, поиск,
 * infinite-scroll. Данные — AllTasksPageDTO из AllTasksDataBuilder.
 *
 * Выводится разделом «Тренажёр» лендинга предмета (`subject/trainer.php`);
 * JS-зеркало карточки — `components/task-card.js`.
 *
 * @var \Inc\DTO\Task\AllTasksPageDTO $page_data
 *
 * @package FS LMS
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

use Inc\Controllers\Builders\AllTasksDataBuilder;
use Inc\Enums\Ui\Icon;

$subject_key = $page_data->subject_key;
$total       = $page_data->total;

// Пришли ли фильтры в URL (клик по тегу на странице задания): от этого зависит
// раскрытие секций сайдбара, бейджи и доступность кнопки «Сбросить».
$has_selected = (bool) array_sum( array_column( $page_data->filters, 'active' ) );
?>

<div class="fs-page-wrapper fs-all-tasks-page"
	data-subject-key="<?php echo esc_attr( $subject_key ); ?>"
	data-nonce="<?php echo esc_attr( $page_data->nonce ); ?>"
	data-ajax-url="<?php echo esc_url( admin_url( 'admin-ajax.php' ) ); ?>"
	data-per-page="<?php echo esc_attr( (string) $page_data->per_page ); ?>"
	data-next-offset="<?php echo esc_attr( (string) $page_data->next_offset ); ?>"
	data-page-param="<?php echo esc_attr( AllTasksDataBuilder::PAGE_PARAM ); ?>"
	data-total="<?php echo esc_attr( (string) $total ); ?>"
	data-has-more="<?php echo $page_data->has_more ? '1' : '0'; ?>">

	<!-- Крошки (общий партиал со страницей задания) и свёрнутый поиск в одной строке.
		Полоса липкая и лежит вне .shell — её фон тянется на всю ширину окна. -->
	<div class="crumbs-row">
		<div class="crumbs-row__inner">
			<?php
			$crumbs = $page_data->breadcrumbs;
			include __DIR__ . '/breadcrumbs.php';
			?>

			<div class="toolbar-search js-search">
				<button type="button" class="toolbar-search-toggle js-search-toggle" aria-expanded="false" aria-label="Поиск">
					<span class="toolbar-search-icon" aria-hidden="true">
						<?php echo Icon::Search->svg( 16 ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?>
					</span>
					<span class="toolbar-search-hint">Поиск</span>
				</button>
				<input class="toolbar-search-input js-search-input"
					type="search"
					placeholder="Номер или фрагмент условия…"
					aria-label="Поиск" />
				<button type="button" class="toolbar-search-clear js-search-clear" aria-label="Очистить поиск" hidden>
					<?php echo Icon::Cross->svg( 12 ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?>
				</button>
			</div>
		</div>
	</div>

	<div class="shell">
		<div class="layout">

			<!-- ===================== САЙДБАР / ФИЛЬТРЫ ===================== -->
			<aside class="sidebar js-scroll-sticky" aria-label="Фильтры">

				<?php
				$filters_groups   = $page_data->filters;
				$filters_selected = (bool) $has_selected;
				include __DIR__ . '/filters-side.php';
				?>

				<?php
				// Курсы предмета — общий со страницей задания партиал; нет курсов, нет блока.
				$sidebar_courses     = $page_data->courses;
				include __DIR__ . '/sidebar-courses.php';
				?>

				<?php
				// Статьи: без выбранного типа задания — случайные, с выбором — по нему
				// (добор свежими до лимита). Список перерисовывает JS при смене фильтров.
				$sidebar_articles     = $page_data->articles;
				$sidebar_articles_url = $page_data->articles_url;
				include __DIR__ . '/sidebar-articles.php';
				?>

			</aside>

			<!-- ===================== ОСНОВНОЙ КОНТЕНТ ===================== -->
			<main class="main" id="fs-tasks-main">

				<!-- Список карточек заданий -->
				<div class="task-cards js-task-cards">
					<?php foreach ( $page_data->tasks as $task ) : ?>
						<article class="task-card-row" data-task-id="<?php echo esc_attr( (string) $task->id ); ?>">
							<h2 class="tcr-title">
								<a class="tcr-title-link" href="<?php echo esc_url( $task->url ); ?>"><?php echo esc_html( $task->title ); ?></a>
							</h2>

							<header class="tcr-header">
								<div class="tcr-header-inner">
									<div class="tcr-meta">
										<?php if ( $task->task_number > 0 && $task->task_number_slug ) : ?>
											<?php // Ступень палитры чипа — по таксономии (TagPaletteService). ?>
											<button type="button" class="tcr-tag js-tag-filter<?php echo $task->task_number_color > 0 ? ' tcr-tag--c' . (int) $task->task_number_color : ''; ?>"
												data-filter="<?php echo esc_attr( $task->task_number_taxonomy ); ?>"
												data-value="<?php echo esc_attr( $task->task_number_slug ); ?>">
												Задание №<?php echo esc_html( (string) $task->task_number ); ?>
											</button>
										<?php endif; ?>
										<?php foreach ( $task->tags as $tag ) : ?>
											<button type="button" class="tcr-tag js-tag-filter<?php echo ! empty( $tag['color'] ) ? ' tcr-tag--c' . (int) $tag['color'] : ''; ?>"
												data-filter="<?php echo esc_attr( $tag['taxonomy'] ); ?>"
												data-value="<?php echo esc_attr( $tag['slug'] ); ?>">
												<?php echo esc_html( $tag['label'] ); ?>
											</button>
										<?php endforeach; ?>
									</div>
								</div>
							</header>

							<?php if ( $task->condition ) : ?>
								<div class="tcr-body js-condition">
									<?php // Кнопку раскрытия показывает task-condition.js — только тем условиям, что не влезли. ?>
									<div class="tcr-condition" id="tcr-cond-<?php echo esc_attr( (string) $task->id ); ?>"><?php echo \Inc\Shared\SafeHtml::post( $task->condition ); ?></div>
									<button type="button" class="tcr-condition-toggle js-condition-toggle"
										aria-expanded="false" aria-controls="tcr-cond-<?php echo esc_attr( (string) $task->id ); ?>" hidden>
										<span class="js-condition-toggle-label">Показать полностью</span>
										<span class="tcr-condition-toggle-ico" aria-hidden="true">
											<?php echo Icon::ChevronDown->svg( 14 ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?>
										</span>
									</button>
								</div>
							<?php endif; ?>

							<?php if ( ! empty( $task->files ) ) : ?>
								<div class="tcr-files">
									<?php foreach ( $task->files as $file ) : ?>
										<?php // То же поведение, что у чипа на странице задания. ?>
										<a class="tcr-file" href="<?php echo esc_url( $file['url'] ); ?>"
											<?php if ( ! empty( $file['download'] ) ) : ?>
												download="<?php echo esc_attr( $file['name'] ); ?>"
											<?php else : ?>
												target="_blank" rel="noopener"
											<?php endif; ?>
											>
											<span class="tcr-file-icon" aria-hidden="true">
												<?php echo Icon::File->svg( 17 ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?>
											</span>
											<span class="tcr-file-name"><?php echo esc_html( $file['name'] ); ?></span>
											<?php if ( ! empty( $file['size'] ) ) : ?>
												<span class="tcr-file-size"><?php echo esc_html( $file['size'] ); ?></span>
											<?php endif; ?>
											<span class="tcr-file-dl" aria-hidden="true">
												<?php echo Icon::Download->svg( 17 ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?>
											</span>
										</a>
									<?php endforeach; ?>
								</div>
							<?php endif; ?>

							<?php
							// Ответа нет у заданий с ручной проверкой — там приглашение
							// на консультацию (ConsultationNoticeService).
							$answer_block = '' !== $task->answer || null !== $task->consultation;
							?>
							<footer class="tcr-foot">
								<?php if ( $answer_block ) : ?>
									<button type="button" class="fs-answer-toggle js-answer-toggle" aria-expanded="false"
										aria-controls="fs-answer-<?php echo esc_attr( (string) $task->id ); ?>">Показать ответ</button>
								<?php endif; ?>
								<div class="tcr-actions">
									<a class="tcr-btn tcr-btn-primary" href="<?php echo esc_url( $task->url ); ?>">
										<span>Смотреть решение</span>
										<?php echo Icon::ArrowRight->svg( 14 ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?>
									</a>
								</div>
							</footer>

							<?php if ( $answer_block ) : ?>
								<div id="fs-answer-<?php echo esc_attr( (string) $task->id ); ?>" class="fs-answer js-answer-panel" hidden>
									<?php if ( '' !== $task->answer ) : ?>
										<div class="fs-answer-label">Правильный ответ:</div>
										<div class="fs-answer-value"><?php echo esc_html( $task->answer ); ?></div>
									<?php else : ?>
										<div class="fs-answer-note">
											<?php echo esc_html( $task->consultation['text'] ); ?>
											<a href="<?php echo esc_url( $task->consultation['url'] ); ?>">
												<?php echo esc_html( $task->consultation['label'] ); ?>
											</a>
										</div>
									<?php endif; ?>
								</div>
							<?php endif; ?>
						</article>
					<?php endforeach; ?>
				</div>

				<!-- Пустое состояние -->
				<div class="tasks-empty js-tasks-empty" <?php echo empty( $page_data->tasks ) ? '' : 'hidden'; ?>>
					<h3>Ничего не нашли</h3>
					<p>Попробуйте сбросить фильтры или поискать по другому ключу.</p>
					<button class="results-clear js-filters-clear">Сбросить</button>
				</div>

				<?php if ( '' !== $page_data->previous_url || '' !== $page_data->next_url ) : ?>
					<nav class="trainer-pagination js-trainer-pagination" aria-label="Страницы тренажёра">
						<?php if ( '' !== $page_data->previous_url ) : ?>
							<a rel="prev" href="<?php echo esc_url( $page_data->previous_url ); ?>">Предыдущая страница</a>
						<?php endif; ?>
						<?php if ( '' !== $page_data->next_url ) : ?>
							<a rel="next" href="<?php echo esc_url( $page_data->next_url ); ?>">Следующая страница</a>
						<?php endif; ?>
					</nav>
				<?php endif; ?>

				<!-- Infinite scroll -->
				<div class="js-infinite-sentinel" hidden>
					<div class="infinite-sentinel">
						<span class="infinite-spinner" aria-hidden="true"></span>
						<span>Прокрутите для загрузки ещё</span>
					</div>
				</div>

				<div class="infinite-end js-infinite-end" <?php echo $page_data->has_more ? 'hidden' : ''; ?>>
					Конец списка
				</div>

			</main>

		</div>
	</div>


	<?php // Кнопка «наверх» — показывает и прячет components/scroll-top.js. ?>
	<button type="button" class="fs-to-top js-to-top" aria-label="Наверх" hidden>
		<?php echo Icon::ChevronDown->svg( 18 ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?>
	</button>
</div>