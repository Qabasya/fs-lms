<?php

declare( strict_types=1 );

namespace Inc\Enums\Wp;

enum CronHook: string {
	case RankingSnapshotTick = 'fs_lms_ranking_snapshot_tick';
	/** Истечение заявок, не дождавшихся родителя (pending_parent с истёкшим expires_at) */
	case ExpireApplications = 'fs_lms_expire_applications';

	/** Retention-очистка: анонимизация persons, purge старых заявок и логов */
	case RetentionCleanup = 'fs_lms_retention_cleanup';

	/** Восстановление застрявших зачислений (статус Enrolling без изменений > N минут) */
	case RecoveryTick = 'fs_lms_recovery_tick';

	/** Просрочка попыток контрольных / экзаменов с истёкшим deadline_at */
	case ExpireAttempts = 'fs_lms_expire_attempts';

	/** Временны́е продюсеры in-app уведомлений: дедлайны, purge и события курса */
	case MissingTopicTick = 'fs_lms_missing_topic_tick';
	case NotificationsTick = 'fs_lms_notifications_tick';

	/** Автоистечение попыток экзамена с истёкшим deadline_at */
	case ExamAutoExpireTick = 'fs_lms_exam_auto_expire_tick';

	/** Освобождение истёкших бронь гостей и сверка платежей */
	case ExamHoldReleaseTick = 'fs_lms_exam_hold_release_tick';

	/** Worker событий экзамена: распределение уведомлений, синхронизация */
	case ExamOutboxTick = 'fs_lms_exam_outbox_tick';
}
