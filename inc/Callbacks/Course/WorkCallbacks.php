<?php

declare( strict_types=1 );

namespace Inc\Callbacks\Course;

use Inc\Core\BaseController;
use Inc\DTO\Course\WorkDTO;
use Inc\Enums\Access\Capability;
use Inc\Enums\Course\WorkType;
use Inc\Enums\Wp\Nonce;
use Inc\Managers\Course\WorkManager;
use Inc\Services\Course\WorkAuthoringService;
use Inc\Shared\Traits\Authorizer;
use Inc\Shared\Traits\Sanitizer;

/**
 * Class WorkCallbacks
 *
 * Admin-AJAX обработчики конструктора работы.
 *
 * @package Inc\Callbacks\Course
 */
class WorkCallbacks extends BaseController {

	use Authorizer;
	use Sanitizer;

	public function __construct(
		private readonly WorkAuthoringService $authoringService,
		private readonly WorkManager          $workManager,
		private readonly \Inc\Services\Course\CourseMaterialAccessService $materialAccess,
	) {
		parent::__construct();
	}

	/**
	 * AJAX-автосейв степ-листа работы: упорядоченные `item_ids` (задания/задачи).
	 * Params: work_id, item_ids[]
	 */
	public function ajaxSaveWorkItems(): void {
		$this->authorize( Nonce::AuthorWork, Capability::AuthorLmsCourses );

		$work_id  = $this->requireInt( 'work_id' );
		if ( ! $this->materialAccess->canEditMaterial( $work_id, get_current_user_id() ) ) {
			$this->error( 'Работа недоступна для изменения.' );
			return;
		}
		$item_ids = $this->sanitizeIntList( 'item_ids' );

		// Тип работы ограничивает шаблоны заданий: опросные — только в «Опросе», в остальных типах их нет.
		$work = $this->workManager->get( $work_id );
		if ( null !== $work ) {
			// Проверяем только новые элементы: уже стоящие в работе не пересматриваем (старые работы
			// могут содержать то, что сегодняшние правила не пропустили бы — правка состава их не ломает).
			$added = array_values( array_diff( $item_ids, $work->itemIds ) );
			foreach ( $added as $id ) {
				if ( ! $this->materialAccess->canLinkMaterial( $id, $work_id, get_current_user_id() ) ) {
					$this->error( 'Задание недоступно по ссылке. Создайте копию.' );
					return;
				}
			}

			$bad = array() === $added ? array() : $this->authoringService->disallowedItemIds( $work->workType, $added );
			if ( array() !== $bad ) {
				$this->error( sprintf(
					'В работу типа «%s» нельзя добавить задания с этим шаблоном (ID: %s). Допустимы: %s.',
					$work->workType->label(),
					implode( ', ', $bad ),
					implode( ', ', array_map( static fn( $t ) => $t->label(), $work->workType->allowedTemplates() ) )
				) );
				return;
			}

			$bad = array() === $added
				? array()
				: array_values( array_diff( $added, $this->authoringService->validateItemIds( $work->subjectKey, $added ) ) );
			if ( array() !== $bad ) {
				$this->error( sprintf(
					'Эти элементы нельзя добавить в работу (ID: %s): это не задание или задание другого предмета не опубликовано.',
					implode( ', ', $bad )
				) );
				return;
			}
		}

		try {
			$points = $this->hasParam( 'task_points' ) ? $this->unslashArray( 'task_points' ) : null;
			$saved = null === $points
				? $this->workManager->setItemIds( $work_id, $item_ids )
				: $this->workManager->setItemIds( $work_id, $item_ids, $points );
		} catch ( \InvalidArgumentException $exception ) {
			$this->error( $exception->getMessage() );
			return;
		}
		if ( $saved ) {
			$this->success( array( 'count' => count( array_filter( $item_ids ) ) ) );
		} else {
			$this->error( 'Работа не найдена.' );
		}
	}

	/** Change the title without rewriting the task list or other work settings. */
	public function ajaxRenameWork(): void {
		$this->authorize( Nonce::AuthorWork, Capability::AuthorLmsCourses );
		$id = $this->requireInt( 'work_id' );
		$title = $this->sanitizeText( 'title' );
		$expected = $this->sanitizeText( 'expected_title' );
		if ( '' === $title || ! $this->materialAccess->canEditMaterial( $id, get_current_user_id() ) ) {
			$this->error( 'Укажите название доступной для изменения работы.' );
			return;
		}
		try {
			if ( ! $this->workManager->rename( $id, $title, $expected ) ) {
				$this->error( 'Не удалось сохранить название работы.' );
				return;
			}
		} catch ( \InvalidArgumentException $exception ) {
			$this->error( $exception->getMessage() );
			return;
		}
		$this->success( array( 'id' => $id, 'title' => $title ) );
	}

	/**
	 * Кандидаты-задания для работы (только {key}_tasks текущего предмета).
	 * Params: subject_key, task_type, collection, scope, search
	 */
	public function ajaxGetWorkTaskCandidates(): void {
		$this->authorize( Nonce::AuthorWork, Capability::AuthorLmsCourses );

		$subject_key = $this->requireKey( 'subject_key' );
		$this->requireStaffSubject( $subject_key );
		$task_type   = $this->sanitizeInt( 'task_type' );
		$collection  = $this->sanitizeInt( 'collection' );
		$scope       = $this->sanitizeKey( 'scope' );
		$search      = $this->sanitizeText( 'search' );

		if ( ! in_array( $scope, array( 'mine', 'subject' ), true ) ) {
			$scope = 'mine';
		}

		$this->success(
			$this->authoringService->getTaskCandidates( $subject_key, $task_type, $collection, $scope, $search )
		);
	}

	/**
	 * Кандидаты-элементы для работы: {key}_tasks + fs_lms_problems (unified).
	 * Params: subject_key, collection, scope, search, source (subject|all — банк
	 * в дропдауне по умолчанию не показываем, см. WorkAuthoringService::getItemCandidates),
	 * page (с 1; следующие страницы догружает окно массового добавления заданий),
	 * work_type? (значение WorkType; у «Опроса» список сужен до разрешённых шаблонов)
	 */
	public function ajaxGetWorkItemCandidates(): void {
		$this->authorize( Nonce::AuthorWork, Capability::AuthorLmsCourses );

		$subject_key = $this->requireKey( 'subject_key' );
		$this->requireStaffSubject( $subject_key );
		$collection  = $this->sanitizeInt( 'collection' );
		$scope       = $this->sanitizeKey( 'scope' );
		$search      = $this->sanitizeText( 'search' );
		$source      = $this->sanitizeKey( 'source' );
		$page        = max( 1, $this->sanitizeInt( 'page' ) );
		$work_type   = $this->sanitizeKey( 'work_type' );
		$target      = $this->sanitizeKey( 'target_subject' );
		if ( '' !== $target ) {
			$this->requireStaffSubject( $target );
		}

		if ( ! in_array( $scope, array( 'mine', 'subject' ), true ) ) {
			$scope = 'mine';
		}
		if ( ! in_array( $source, array( 'subject', 'all', 'public' ), true ) ) {
			$source = 'subject';
		}

		$this->success(
			$this->authoringService->getItemCandidates( $subject_key, $collection, $scope, $search, $source, $page, $work_type, $target )
		);
	}

	/**
	 * Коллекции заданий предмета для фильтра.
	 * Params: subject_key
	 */
	public function ajaxGetWorkCollections(): void {
		$this->authorize( Nonce::AuthorWork, Capability::AuthorLmsCourses );

		$subject_key = $this->requireKey( 'subject_key' );
		$this->requireStaffSubject( $subject_key );

		$raw    = $this->authoringService->getCollections( $subject_key );
		$result = array();
		foreach ( $raw as $id => $name ) {
			$result[] = array( 'id' => $id, 'name' => $name );
		}

		$this->success( $result );
	}

	/**
	 * Создаёт черновик работы из конструктора урока.
	 * Params: subject_key, title, work_type
	 */
	public function ajaxCreateWorkDraft(): void {
		$this->authorize( Nonce::AuthorWork, Capability::AuthorLmsCourses );

		$subject_key = $this->requireKey( 'subject_key' );
		$this->requireStaffSubject( $subject_key );
		$title       = $this->sanitizeText( 'title' ) ?: 'Новая работа';
		$work_type   = $this->sanitizeKey( 'work_type' );

		$dto = WorkDTO::fromArray( array(
			'id'           => 0,
			'subject_key'  => $subject_key,
			'title'        => $title,
			'work_type'    => $work_type,
			'item_ids'     => array(),
			'instructions' => '',
			'author_id'    => get_current_user_id(),
			'status'       => 'draft',
		) );

		try {
			$work_id = $this->workManager->create( $subject_key, $dto );
			$this->success( array( 'id' => $work_id, 'title' => $title ) );
		} catch ( \Throwable $e ) {
			$this->error( 'Не удалось создать работу: ' . $e->getMessage() );
		}
	}

	/**
	 * Создаёт черновик задачи (fs_lms_problems) из конструктора работы.
	 * Params: title
	 */
	public function ajaxCreateProblemDraft(): void {
		$this->authorize( Nonce::AuthorWork, Capability::AuthorLmsCourses );

		$title = $this->sanitizeText( 'title' ) ?: 'Новая задача';

		$subject = $this->sanitizeKey( 'subject_key' );
		$this->requireStaffSubject( $subject );
		try {
			$id = $this->authoringService->createProblemDraft( $title, $subject );
			$this->success( array( 'id' => $id, 'title' => $title ) );
		} catch ( \Throwable $e ) {
			$this->error( 'Не удалось создать задачу: ' . $e->getMessage() );
		}
	}
}
