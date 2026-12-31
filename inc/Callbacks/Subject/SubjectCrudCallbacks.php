<?php

declare( strict_types=1 );

namespace Inc\Callbacks\Subject;

use Inc\Contracts\LogEventDispatcherInterface;
use Inc\Core\BaseController;
use Inc\DTO\Log\Events\EntityChangedEvent;
use Inc\DTO\Subject\SubjectDTO;
use Inc\Enums\Access\Capability;
use Inc\Enums\Log\EntityType;
use Inc\Enums\Log\LogEvent;
use Inc\Enums\Wp\Nonce;
use Inc\Enums\Log\OperationType;
use Inc\Repositories\OptionsRepositories\SubjectRepository;
use Inc\Repositories\WPDBRepositories\GroupsRepository;
use Inc\Services\Deletion\DeleteSubjectEvent;
use Inc\Services\Deletion\DeletionEventDispatcher;
use Inc\Services\Subject\SubjectArchiveGuard;
use Inc\Services\Subject\SubjectPagesService;
use Inc\Services\Exam\ExamVariantGuard;
use Inc\Shared\Traits\Authorizer;
use Inc\Shared\Traits\Sanitizer;
use Inc\Shared\Traits\TaxonomySeeder;

/**
 * Class SubjectCrudCallbacks
 *
 * AJAX-обработчики для CRUD-операций с предметами.
 *
 * @package Inc\Callbacks
 *
 * ### Основные обязанности:
 *
 * 1. **Создание предмета** — сохранение нового предмета и генерация таксономии номеров заданий.
 * 2. **Обновление предмета** — изменение названия существующего предмета.
 * 3. **Удаление предмета** — каскадное удаление предмета и всех связанных данных.
 *
 * ### Архитектурная роль:
 *
 * Делегирует операции с БД SubjectRepository, а каскадное удаление — SubjectDeletionService.
 */
class SubjectCrudCallbacks extends BaseController {
	use Authorizer;      // Трейт с методами authorize(), respond(), error()
	use Sanitizer;       // Трейт с методами sanitizeInt(), requireKey(), requireText()
	use TaxonomySeeder;  // Трейт с методом seedTaskNumbers() для генерации терминов

	/**
	 * Конструктор.
	 *
	 * @param SubjectRepository      $subjects         Репозиторий предметов
	 * @param SubjectDeletionService $deletion_service Сервис каскадного удаления
	 */
	public function __construct(
		private readonly SubjectRepository           $subjects,
		private readonly DeletionEventDispatcher     $dispatcher,
		private readonly LogEventDispatcherInterface $logEvents,
		private readonly GroupsRepository            $groups,
		private readonly SubjectArchiveGuard         $archiveGuard,
		private readonly SubjectPagesService         $pages,
		private readonly ExamVariantGuard            $variantGuard,
		private readonly \Inc\Services\Exam\SubjectExamProfileService $examProfiles = new \Inc\Services\Exam\SubjectExamProfileService(),
		private readonly ?\Inc\Managers\Assessment\AssessmentManager $assessments = null,
	) {
		parent::__construct();
	}

	/**
	 * Создаёт новый предмет и засевает таксономию номеров заданий.
	 *
	 * @return void
	 */
	public function ajaxStoreSubject(): void {
		// Проверка прав доступа и nonce
		$this->authorize( Nonce::Subject, Capability::ManageSubjects );

		// Валидация входных данных
		$key   = $this->requireKey( 'key', error: 'ID предмета обязателен' );
		$this->requireStaffSubject( $key );
		$name  = $this->requireText( 'name', error: 'Название предмета обязательно' );
		$count = $this->sanitizeInt( 'tasks_count' );

		if ( null !== $this->subjects->getByKey( $key ) ) {
			$this->error( 'Предмет с таким техническим ключом уже существует.', array( 'error_code' => 'duplicate_key' ) );
		}

		// Эпик 18: 0 — предмет без собственного банка заданий/статей (открытые курсы).
		// Флаг ставится один раз здесь и дальше не редактируется (D18.1).
		$hasBank = $count > 0;

		// Сохранение предмета через репозиторий
		$subject = new SubjectDTO( $key, $name, hasBank: $hasBank );
		$result  = $this->subjects->save( $subject );

		// seedTaskNumbers() — создаёт термины таксономии (1, 2, 3... $count); для безбанкового
		// предмета таксономии task_number не существует (SubjectController её не регистрирует).
		if ( $result && $hasBank ) {
			$this->seedTaskNumbers( "{$key}_task_number", $count, $key );
		}

		if ( $result ) {
			// Публичный лендинг предмета: страницы разделов заводятся сразу,
			// их состав зависит от наличия банка (SubjectPageType::forSubject).
			$this->pages->ensureForSubject( $subject );

			// flush_rewrite_rules() — перестраивает правила ЧПУ после регистрации новых CPT/таксономий
			flush_rewrite_rules();
			$this->logEvents->dispatch(
				LogEvent::SubjectCreated,
				new EntityChangedEvent( get_current_user_id(), OperationType::Create, EntityType::Subject, $key, $name )
			);
		}

		// Отправка ответа
		$this->respond(
			$result,
			error_msg: 'Ошибка при создании предмета',
			success_msg: "Предмет «{$name}» успешно создан!"
		);
	}

	/**
	 * Обновляет название существующего предмета.
	 *
	 * @return void
	 */
	public function ajaxUpdateSubject(): void {
		$this->authorize( Nonce::Subject, Capability::ManageSubjects );

		$key  = $this->requireKey( 'key', error: 'ID предмета обязателен' );
		$this->requireStaffSubject( $key );
		$name = $this->requireText( 'name', error: 'Название предмета обязательно' );

		// Проверка, что предмет существует
		$this->requireExists( $key );

		$oldSubject = $this->subjects->getByKey( $key );
		$oldLabel   = $oldSubject?->name;
		$profile = $oldSubject?->examProfile;
		// archived/hasBank переносим из текущей записи — это не форма переименования
		// этих флагов, их меняют отдельные действия (toggle-архив, только при создании).
		$subject = new SubjectDTO(
			key:      $key,
			name:     $name,
			archived: $oldSubject?->archived ?? false,
			hasBank:  $oldSubject?->hasBank ?? true,
			examProfile: $profile,
		);

		$result = $this->subjects->save( $subject );

		if ( $result ) {
			// Заголовки страниц лендинга следуют за названием; слаги неизменны.
			$this->pages->renameForSubject( $subject );

			$this->logEvents->dispatch(
				LogEvent::SubjectUpdated,
				new EntityChangedEvent( get_current_user_id(), OperationType::Update, EntityType::Subject, $key, $oldLabel )
			);
		}

		$this->respond(
			$result,
			error_msg: 'Ошибка при обновлении предмета',
			success_msg: "Предмет «{$name}» обновлён"
		);
	}

	public function ajaxSaveSubjectExam(): void {
		$this->authorize( Nonce::Subject, Capability::ManageSubjects );
		$key = $this->requireKey( 'key' );
		$this->requireStaffSubject( $key );
		$oldSubject = $this->subjects->getByKey( $key );
		if ( ! $oldSubject || ! $this->hasParam( 'exam_type' ) ) {
			$this->error( 'Предмет или формат не найден.' );
			return;
		}
		$profile = $oldSubject?->examProfile;
		$type = $this->sanitizeKey( 'exam_type' );
		try {
			$newProfile = $this->examProfiles->parse(
				$type, $this->sanitizeInt( 'exam_year' ),
				$this->sanitizeInt( 'exam_duration' ), in_array( $type, array( 'ege', 'oge' ), true ) ? $this->examProfiles->unitsFromRows( $key, $profile ?? $this->examProfiles->defaults( $key ), $this->unslashArray( 'exam_weights' ), $this->unslashArray( 'exam_modes' ) ) : '',
				$this->unslashRawString( 'exam_scale' ), $key, $this->sanitizeBool( 'exam_enabled' )
			);
			$previous = $profile ?? $this->examProfiles->defaults( $key );
			if ( ( $previous['kind'] ?? '' ) !== ( $newProfile['kind'] ?? '' ) ) {
				foreach ( $this->assessments?->getBankBySubject( $key ) ?? array() as $assessment ) {
					if ( $assessment->kind->isExam() ) {
						throw new \InvalidArgumentException( 'Нельзя менять тип предмета, пока существуют экзаменационные варианты.' );
					}
				}
			}
			if ( $this->examProfiles->form( $previous ) !== $this->examProfiles->form( $newProfile ) ) {
				$profile = $newProfile;
			}
		} catch ( \InvalidArgumentException $error ) {
			$this->error( $error->getMessage() );
			return;
		}

		if ( $profile !== $oldSubject->examProfile && ! $this->subjects->save( new SubjectDTO( $key, $oldSubject->name, $oldSubject->archived, $oldSubject->hasBank, $profile ) ) ) {
			$this->error( 'Не удалось сохранить настройки экзамена.' );
			return;
		}
		$this->success( array( 'message' => 'Настройки сохранены' ) );
	}

	/**
	 * Удаляет предмет из базы данных каскадно (все связанные данные).
	 *
	 * @return void
	 */
	public function ajaxDeleteSubject(): void {
		$this->authorize( Nonce::Subject, Capability::ManageSubjects );
		// Subject-wide deletion can affect courses belonging to other authors.
		$this->requireStaffSubject( '' );

		$key = $this->requireKey( 'key', error: 'ID предмета обязателен' );
		$this->requireStaffSubject( $key );

		$this->requireExists( $key );

		// Предмет с замороженным вариантом экзамена удалить нельзя: стёрлись бы задания сданных работ.
		$freezing = $this->variantGuard->eventsFreezingSubject( $key );
		if ( array() !== $freezing ) {
			$this->error( 'Нельзя удалить предмет: его варианты используются в экзаменах — ' . implode( ', ', array_map( static fn ( string $t ): string => '«' . $t . '»', $freezing ) ) . '.' );
		}

		// Защита от случайного удаления: предмет с группами без явного подтверждения удалять нельзя —
		// стёрлись бы когорты и история; предлагаем архив. С force=1 (после усиленного подтверждения
		// в UI) выполняем полный каскад: группы, ученики, контент, таксономии.
		$dbGroups = $this->groups->findBySubjectKey( $key );
		foreach ( $dbGroups as $group ) {
			if ( (int) ( $group->self_paced_course_id ?? 0 ) > 0 ) {
				$this->error( 'Нельзя удалить предмет: самостоятельные курсы содержат историю прохождения.' );
				return;
			}
		}
		$groupCount = count( $dbGroups );
		$force      = $this->sanitizeBool( 'force' );
		if ( $groupCount > 0 && ! $force ) {
			$this->error( sprintf(
				'Нельзя удалить предмет: к нему привязаны группы (%d). Архивируйте предмет либо подтвердите безвозвратное удаление.',
				$groupCount
			) );
		}

		try {
			$this->dispatcher->dispatch( new DeleteSubjectEvent( $key, get_current_user_id() ) );
		} catch ( \DomainException $error ) {
			$this->error( $error->getMessage() );
			return;
		}

		$this->success( array( 'message' => 'Предмет удалён' ) );
	}

	/**
	 * Архивирует / возвращает предмет из архива (тоггл).
	 * Архивный предмет скрыт из UI авторинга, но его CPT/данные/группы целы.
	 *
	 * @return void
	 */
	public function ajaxToggleSubjectArchive(): void {
		$this->authorize( Nonce::Subject, Capability::ManageSubjects );
		$this->requireStaffSubject( '' );

		$key     = $this->requireKey( 'key', error: 'ID предмета обязателен' );
		$this->requireStaffSubject( $key );
		$subject = $this->subjects->getByKey( $key );
		if ( null === $subject ) {
			$this->error( 'Предмет не найден в базе данных' );
		}

		$newState = $this->hasParam( 'archived' ) ? $this->sanitizeBool( 'archived' ) : ! $subject->archived;
		$message = $newState ? "Предмет «{$subject->name}» в архиве" : "Предмет «{$subject->name}» возвращён из архива";
		if ( $newState === $subject->archived ) {
			$this->success( array( 'archived' => $newState, 'message' => $message ) );
			return;
		}

		// Архивировать нельзя, пока у предмета есть активные группы (текущий период):
		// «корзина» предмета не должна прятать идущее обучение. Возврат из архива — без проверки.
		if ( $newState ) {
			$activeGroups = $this->archiveGuard->activeGroups( $key );
			if ( array() !== $activeGroups ) {
				$names = implode( ', ', array_map( static fn( object $g ): string => (string) $g->name, $activeGroups ) );
				$this->error( sprintf(
					'Нельзя архивировать предмет «%s»: есть активные группы в текущем периоде (%s). Завершите текущий период (или сделайте текущим другой), затем архивируйте — либо удалите предмет безвозвратно.',
					$subject->name,
					$names
				) );
			}
		}

		if ( ! $this->subjects->setArchived( $key, $newState ) ) {
			$this->error( 'Не удалось изменить статус предмета' );
		}

		$this->logEvents->dispatch(
			LogEvent::SubjectUpdated,
			new EntityChangedEvent( get_current_user_id(), OperationType::Update, EntityType::Subject, $key, $subject->name )
		);

		$this->success( array(
			'archived' => $newState,
			'message'  => $message,
		) );
	}

	/**
	 * Проверяет существование предмета в БД.
	 * При отсутствии отправляет JSON-ошибку и завершает выполнение.
	 *
	 * @param string $key Ключ предмета
	 *
	 * @return void
	 */
	private function requireExists( string $key ): void {
		if ( ! $this->subjects->getByKey( $key ) ) {
			$this->error( 'Предмет не найден в базе данных' );
		}
	}
}
