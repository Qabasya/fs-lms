<?php
/**
 * Bare-шелл страницы прохождения контрольной/экзамена (Эпик 15, T15.1/T15.3) —
 * свой <html> без темы сайта, по образцу lesson-player/player.php. Переиспользует
 * токены и атомы плеера (assessment.min.css грузит те же компоненты, что и
 * player.min.css — см. src/scss/assessment/assessment.scss), но своим бандлом.
 *
 * @var \Inc\DTO\Assessment\AssessmentDTO $assessment
 * @var string                            $backUrl        Ссылка «Вернуться» (T15.7).
 * @var bool                              $examInProgress Идёт незавершённая попытка —
 *                                                        тогда кнопки выхода нет (выход
 *                                                        только через сдачу работы).
 *
 * @package FS LMS
 */

declare( strict_types=1 );

use Inc\Enums\Ui\Icon;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}
?>
<!DOCTYPE html>
<html <?php language_attributes(); ?>>
<head>
	<meta charset="<?php bloginfo( 'charset' ); ?>">
	<meta name="viewport" content="width=device-width, initial-scale=1">
	<title><?php echo esc_html( $assessment->title ); ?></title>
	<meta name="robots" content="noindex, nofollow">
	<?php wp_head(); ?>
</head>
<body class="fs-player-page<?php echo is_admin_bar_showing() ? ' admin-bar' : ''; ?>">
<div class="app" id="fsAssessmentApp">
	<div class="s-main">
		<header class="s-top<?php echo $assessment->kind->isHybridExam() ? ' fs-hybrid-top' : ''; ?>">
			<?php // Кнопки «Вернуться» в шапке нет вовсе: выход — только через страницу
			// результата («Вернуться к курсу»). Пока идёт попытка — индикатор-замок. ?>
			<?php if ( ! empty( $examInProgress ) ) : ?>
				<span class="s-locked" title="<?php esc_attr_e( 'Выйти можно только сдав работу', 'fs-lms' ); ?>">
					<?php echo Icon::Lock->svg( 15 ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?>
					<?php echo esc_html( $assessment->kind->isHybridExam() ? 'Идёт экзамен' : 'Идёт контрольная' ); ?>
				</span>
			<?php endif; ?>
			<div>
				<div class="s-crumb"><?php echo esc_html( $assessment->kind->label() ); ?></div>
				<div class="s-title"><?php echo esc_html( $assessment->title ); ?></div>
			</div>
			<?php if ( $assessment->kind->isHybridExam() && ( $previewMode || $examInProgress ) ) : ?>
				<?php
				$onlineTasks = array_filter( $taskViews, static fn( array $task ): bool => $task['online'] );
				$savedCount = count( array_filter( $onlineTasks, static fn( array $task ): bool => '' !== trim( $task['input'] ) ) );
				$onlineCount = count( $onlineTasks );
				?>
				<div class="s-right fs-hybrid-metrics">
					<div class="s-prog" title="Учитываются только сохранённые ответы на сайте; бумажные решения не учитываются">
						<span class="sp-txt" data-hybrid-progress-text aria-live="polite">Ответы: <?php echo esc_html( $savedCount . ' / ' . $onlineCount ); ?></span>
						<progress class="fs-hybrid-progress" data-hybrid-progress aria-label="Сохранённые ответы на сайте" max="<?php echo esc_attr( (string) max( 1, $onlineCount ) ); ?>" value="<?php echo esc_attr( (string) $savedCount ); ?>"></progress>
					</div>
					<span class="s-timer" id="fs-assessment-timer" title="<?php echo esc_attr( $previewMode ? 'Продолжительность экзамена (предпросмотр)' : 'Оставшееся время' ); ?>">
						<?php echo Icon::Clock->svg( 15 ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?>
						<span id="fs-timer-display"><?php echo esc_html( $previewMode && $previewDurationMinutes > 0 ? sprintf( '%02d:%02d:00', intdiv( $previewDurationMinutes, 60 ), $previewDurationMinutes % 60 ) : '—' ); ?></span>
					</span>
				</div>
			<?php elseif ( ! empty( $examInProgress ) && $assessment->timeLimit > 0 ) : ?>
				<?php /* Таймер в липкой шапке — всегда виден при скролле; заполняется assessment.min.js. */ ?>
				<span class="s-timer" id="fs-assessment-timer">
					<?php echo Icon::Clock->svg( 15 ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?>
					<span id="fs-timer-display">—</span>
				</span>
			<?php endif; ?>
		</header>

		<div class="player">
			<div class="content">
				<div class="cscroll">
					<div class="col">
