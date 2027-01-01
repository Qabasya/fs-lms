/**
 * Плеер курса (Эпик 14, D18) — точка входа бандла player.min.js.
 *
 * Полноэкранный SPA поверх шаблона lesson-player/player.php:
 * оболочка ЛК (сайдбар/топбар/тост) + лента шагов + рейка дерева курса.
 * Грузится только на маршруте плеера (/group/?gid&gl, ученик).
 */
import { initShell } from './shell.js';
import { initCore } from './core.js';
import { initRail } from './rail.js';
import { initStepWork } from './step-work.js';
import { initStepVideo } from './step-video.js';
import { initStepBroadcast } from './step-broadcast.js';
import { initLessonCountdown } from '../frontend/components/lesson-countdown.js';
import { initCodeBlocks } from '../frontend/components/code-block.js';
import { initScrollTop } from '../frontend/components/scroll-top.js';
import { installNonceRefresh } from '../common/nonce-refresh.js';
import { TooltipComponent } from '../common/components/tooltip.js';

// До любых запросов бандла: устаревший nonce обновляется и запрос повторяется сам.
installNonceRefresh();

document.addEventListener( 'DOMContentLoaded', () => {
	initShell();
	TooltipComponent.init();
	initScrollTop();

	// #3b: экран блокировки урока — плеер без реальных шагов (контент размыт +
	// оверлей). Инициализируем только сайдбар и таймер обратного отсчёта.
	const app = document.getElementById( 'fsPlayerApp' );
	if ( app && '1' === app.dataset.locked ) {
		initLessonCountdown();
		return;
	}

	initCore();
	initRail();
	initStepWork();
	initStepVideo();
	initStepBroadcast();
	initCodeBlocks();
} );
