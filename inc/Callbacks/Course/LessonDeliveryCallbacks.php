<?php

declare( strict_types=1 );

namespace Inc\Callbacks\Course;

use Inc\Core\BaseController;
use Inc\Enums\Access\Capability;
use Inc\Enums\Course\LessonStatus;
use Inc\Enums\Wp\Nonce;
use Inc\Repositories\WPDBRepositories\GroupLessonRepository;
use Inc\Services\Course\EffectiveWorksResolver;
use Inc\Services\Course\GroupAccessGuard;
use Inc\Services\Group\ProgramCompositionService;
use Inc\Shared\Traits\Authorizer;
use Inc\Shared\Traits\ProgramAccess;
use Inc\Shared\Traits\Sanitizer;

/**
 * Class LessonDeliveryCallbacks
 *
 * AJAX «доставки» занятия: набор работ и их дедлайны, ссылка на запись.
 *
 * @package Inc\Callbacks\Course
 *
 * Это НЕ структура программы: публикация КТП такие правки не блокирует
 * (T12.3, D13) — состав и даты живут в {@see ProgramCallbacks} и
 * {@see LessonScheduleCallbacks}.
 */
class LessonDeliveryCallbacks extends BaseController {

	use Authorizer;
	use ProgramAccess;
	use Sanitizer;

	/**
	 * @param EffectiveWorksResolver    $worksResolver Эффективный набор работ занятия
	 * @param GroupLessonRepository     $groupLessons  Строки программы
	 * @param ProgramCompositionService $program       Доступ к строке программы
	 * @param GroupAccessGuard          $guard         Доступ к группе
	 */
	public function __construct(
		private readonly EffectiveWorksResolver    $worksResolver,
		private readonly GroupLessonRepository     $groupLessons,
		private readonly ProgramCompositionService $program,
		private readonly GroupAccessGuard          $guard,
	) {
		parent::__construct();
	}

	protected function accessGuard(): GroupAccessGuard {
		return $this->guard;
	}

	protected function programService(): ProgramCompositionService {
		return $this->program;
	}

	/** Delivery setting, independent of course structure and KTP publication. */
	public function ajaxSetLessonBroadcast(): void {
		$this->authorize( Nonce::SaveSchedule, Capability::ManageLmsTeaching );
		$row = $this->requireProgramRow( $this->requireInt( 'group_lesson_id' ), teachingOnly: true );
		if ( ! $row->scheduledAt || LessonStatus::fromValueOrDefault( $row->status )->freesSlot() || ! $this->hasParam( 'broadcast_disabled' ) ) {
			$this->error( 'Выберите назначенное занятие и режим трансляции.' );
			return;
		}
		$disabled = $this->sanitizeBool( 'broadcast_disabled' );
		if ( ! $this->groupLessons->setBroadcastDisabled( $row, $disabled ) ) {
			$this->error( 'Не удалось изменить режим трансляции.' );
			return;
		}
		$this->success( array( 'broadcast_disabled' => $disabled ) );
	}

	public function ajaxSetLessonExtraWorks(): void {
		$this->authorize( Nonce::SaveSchedule, Capability::ManageLmsTeaching );
		$groupLessonId = $this->requireInt( 'group_lesson_id' );
		$workIds       = $this->sanitizeIntList( 'work_ids' );
		$userId        = get_current_user_id();

		$this->requireProgramRow( $groupLessonId, teachingOnly: true );

		$this->worksResolver->setExtraWorks( $groupLessonId, $workIds, $userId );
		$this->success();
	}

	/**
	 * Дедлайны работ занятия для поповера в КТП (T12.3, D13): эффективный набор
	 * работ занятия + текущий per-work дедлайн (только явный override — legacy
	 * `homeworkDueAt`-фолбэк здесь НЕ показываем, редактируется только per-work).
	 * Params: group_lesson_id.
	 */
	public function ajaxGetWorkDeadlines(): void {
		$this->authorize( Nonce::SaveSchedule, Capability::ManageLmsTeaching );
		$groupLessonId = $this->requireInt( 'group_lesson_id' );

		$row = $this->requireProgramRow( $groupLessonId, teachingOnly: true );

		$works = array();
		foreach ( $this->worksResolver->resolve( $row ) as $work ) {
			$works[] = array(
				'id'       => $work->id,
				'title'    => $work->title,
				'deadline' => $row->workDeadlines[ $work->id ] ?? null,
			);
		}

		$this->success( array( 'works' => $works ) );
	}

	/**
	 * Сохраняет per-work дедлайны занятия (T12.3, D13). Delivery, не структура —
	 * НЕ блокируется публикацией КТП (см. T1.8 `denyIfProgramLocked`).
	 * Params: group_lesson_id, deadlines (JSON {work_id:'Y-m-d H:i:s'|''}) — пустая
	 * строка снимает per-work override (эффективный дедлайн падает на legacy-фолбэк).
	 */
	public function ajaxSaveWorkDeadlines(): void {
		$this->authorize( Nonce::SaveSchedule, Capability::ManageLmsTeaching );
		$groupLessonId = $this->requireInt( 'group_lesson_id' );
		$rawDeadlines  = $this->sanitizeText( 'deadlines' );

		$this->requireProgramRow( $groupLessonId, teachingOnly: true );

		$decoded = json_decode( $rawDeadlines, true );
		if ( ! is_array( $decoded ) ) {
			$this->error( 'Неверный формат данных.' );
			return;
		}

		$sanitized = array();
		foreach ( $decoded as $workId => $deadline ) {
			if ( is_string( $deadline ) && '' !== $deadline ) {
				$sanitized[ (int) $workId ] = $deadline;
			}
		}

		$this->groupLessons->setWorkDeadlines( $groupLessonId, $sanitized );
		$this->success( array( 'saved' => true ) );
	}

	/**
	 * Ручная правка ссылки на запись занятия (попап камеры в КТП, З3). Нужна, когда
	 * авто-матч VideoLibrary не привязал запись: методист/офис (а для своей группы —
	 * преподаватель) вставляет ссылку руками. Ядро о модуле не знает — просто хранит
	 * и отдаёт строку-указатель (`https://…` или `s3://bucket/key`).
	 *
	 * Два независимых поля (передаётся то, что правится; пусто — снять):
	 * - `recording_url`  — указатель хранилища `s3://bucket/key`;
	 * - `recording_link` — внешняя ссылка на запись (облако), её же вставляет
	 *   преподаватель прямо в шаге «Трансляция» плеера.
	 * `http(s)://`, пришедший в `recording_url` (старый попап), считается ссылкой.
	 * Одно поле `recording` (КТП и плеер): тип определяется по значению — `https://` уходит во
	 * внешнюю ссылку, `s3://` в указатель хранилища, второе поле при этом снимается; пусто — снять обе.
	 *
	 * Отмена шага «Трансляция» (`recording_skipped` = 1): записи у занятия не будет — например, в один день
	 * проведено две темы, а запись одна. Ученик шаг не видит, напоминание «без записи» молчит; `0` возвращает шаг.
	 * Ссылка на запись при этом не трогается.
	 *
	 * Params: group_lesson_id, recording? | recording_url?, recording_link? | recording_skipped?
	 */
	public function ajaxSetRecordingUrl(): void {
		$this->authorize( Nonce::SaveSchedule, Capability::ManageLmsTeaching );
		$groupLessonId = $this->requireInt( 'group_lesson_id' );

		$row = $this->requireProgramRow( $groupLessonId, teachingOnly: true );

		// Дополнительное занятие для части группы — по строке на ученика: запись общая для всех его строк.
		$siblingIds = $this->groupLessons->extraSiblingIds( $row );
		if ( ! in_array( $groupLessonId, $siblingIds, true ) ) {
			$siblingIds[] = $groupLessonId;
		}

		if ( $this->hasParam( 'recording_skipped' ) ) {
			$skipped = $this->sanitizeBool( 'recording_skipped' );
			foreach ( $siblingIds as $id ) {
				$this->groupLessons->setRecordingSkipped( $id, $skipped );
			}
			$this->success( array( 'saved' => true, 'recording_skipped' => $skipped ) );
		}

		$pointer = $this->hasParam( 'recording_url' ) ? $this->sanitizeText( 'recording_url' ) : null;
		$link    = $this->hasParam( 'recording_link' ) ? $this->sanitizeText( 'recording_link' ) : null;

		if ( $this->hasParam( 'recording' ) ) {
			$value = $this->sanitizeText( 'recording' );
			if ( '' !== $value && ! preg_match( '#^(https?|s3)://#i', $value ) ) {
				$this->error( __( 'Запись указывается ссылкой на облако (https://…) или в хранилище (s3://бакет/ключ).', 'fs-lms' ) );
			}
			$isPointer = str_starts_with( strtolower( $value ), 's3://' );
			$pointer   = $isPointer ? $value : '';
			$link      = $isPointer ? '' : $value;
		}

		if ( null !== $pointer && preg_match( '#^https?://#i', $pointer ) ) {
			$link    = $pointer;
			$pointer = null;
		}

		if ( null !== $pointer && '' !== $pointer && ! str_starts_with( $pointer, 's3://' ) ) {
			$this->error( __( 'Запись в хранилище указывается как s3://бакет/ключ, ссылка на облако — как https://…', 'fs-lms' ) );
		}
		if ( null !== $link && '' !== $link ) {
			$link = esc_url_raw( $link, array( 'http', 'https' ) );
			if ( '' === $link ) {
				$this->error( __( 'Ссылка на запись должна начинаться с https://', 'fs-lms' ) );
			}
		}

		foreach ( $siblingIds as $id ) {
			if ( null !== $pointer ) {
				$this->groupLessons->setRecordingUrl( $id, '' !== $pointer ? $pointer : null );
			}
			if ( null !== $link ) {
				$this->groupLessons->setRecordingLink( $id, '' !== $link ? $link : null );
			}
			if ( '' !== (string) $pointer || '' !== (string) $link ) {
				do_action( 'fs_lms_recording_attached', $id );
			}
		}

		// В ответе — то, что сохранили (null — поле снято или не менялось).
		$this->success(
			array(
				'saved'          => true,
				'recording_url'  => '' !== (string) $pointer ? $pointer : null,
				'recording_link' => '' !== (string) $link ? $link : null,
			)
		);
	}
}
