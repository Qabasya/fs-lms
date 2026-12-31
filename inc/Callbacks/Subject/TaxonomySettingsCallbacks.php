<?php

declare(strict_types=1);

namespace Inc\Callbacks\Subject;

use Inc\Contracts\LogEventDispatcherInterface;
use Inc\Core\BaseController;
use Inc\DTO\Log\Events\EntityChangedEvent;
use Inc\DTO\Subject\TaxonomyDataDTO;
use Inc\Enums\Access\Capability;
use Inc\Enums\Log\EntityType;
use Inc\Enums\Log\LogEvent;
use Inc\Enums\Wp\Nonce;
use Inc\Enums\Log\OperationType;
use Inc\Managers\Wp\PostManager;
use Inc\Managers\Wp\TermManager;
use Inc\Repositories\OptionsRepositories\TaxonomyRepository;
use Inc\Shared\Traits\Authorizer;
use Inc\Shared\Traits\Sanitizer;
use Inc\Shared\Traits\SlugGenerator;

/**
 * Class TaxonomySettingsCallbacks
 *
 * AJAX-обработчики для CRUD-операций с таксономиями.
 *
 * @package Inc\Callbacks
 *
 * ### Основные обязанности:
 *
 * 1. **Создание таксономии** — сохранение новой пользовательской таксономии для предмета.
 * 2. **Обновление таксономии** — изменение названия, типа отображения и флага обязательности.
 * 3. **Удаление таксономии** — удаление таксономии и всех её терминов каскадно.
 *
 * ### Архитектурная роль:
 *
 * Делегирует операции с БД репозиторию TaxonomyRepository, а удаление терминов — TermManager.
 */
class TaxonomySettingsCallbacks extends BaseController {

	use Authorizer;     // Трейт с методами authorize(), requireKey(), respond() и др.
	use Sanitizer;      // Трейт с методами sanitizeText(), sanitizeBool() и др.
	use SlugGenerator;  // Трейт с методом slugify() для генерации слага из названия

	/**
	 * Конструктор.
	 *
	 * @param TaxonomyRepository $taxonomies Репозиторий таксономий
	 * @param TermManager        $terms      Менеджер терминов для удаления
	 */
	public function __construct(
		private readonly TaxonomyRepository          $taxonomies,
		private readonly TermManager                 $terms,
		private readonly PostManager                 $posts,
		private readonly LogEventDispatcherInterface $logEvents,
	) {
		parent::__construct();
	}

	/**
	 * Создаёт новую таксономию для предмета.
	 *
	 * @return void
	 */
	public function ajaxStoreTaxonomy(): void {
		$this->authorize( Nonce::Subject, Capability::ManageSubjects );

		$subject_key  = $this->requireKey( 'subject_key' );
		$this->requireStaffSubject( $subject_key );
		$tax_name     = $this->requireText( 'tax_name', error: 'Название таксономии обязательно' );
		$display_type = $this->getValidatedDisplayType();
		$tax_slug     = "{$subject_key}_" . $this->slugify( $tax_name );

		$existing = $this->taxonomies->getBySubject( $subject_key );
		foreach ( $existing as $t ) {
			if ( mb_strtolower( trim( $t->name ), 'UTF-8' ) === mb_strtolower( trim( $tax_name ), 'UTF-8' ) ) {
				$this->error( 'Таксономия с таким названием уже существует.', array( 'error_code' => 'duplicate_name' ) );
			}
		}

		$dto    = new TaxonomyDataDTO(
			slug:            $tax_slug,
			name:            $tax_name,
			subject_key:     $subject_key,
			display_type:    $display_type,
			is_required:     $this->sanitizeBool( 'is_required' ),
			use_in_articles: $this->sanitizeBool( 'use_in_articles' ),
		);
		$result = $this->taxonomies->save( $dto );

		if ( $result ) {
			// flush_rewrite_rules() — перестраивает правила ЧПУ после регистрации новой таксономии
			flush_rewrite_rules();
			$this->logEvents->dispatch(
				LogEvent::TaxonomyCreated,
				new EntityChangedEvent( get_current_user_id(), OperationType::Create, EntityType::Taxonomy, $tax_slug, $tax_name )
			);
		}

		if ( $dto->is_required ) {
			$this->assignDefaultTermToExistingPosts( $dto );
		}

		$this->respond(
			$result,
			error_msg: 'Не удалось сохранить таксономию',
			success_msg: 'Таксономия создана'
		);
	}

	/**
	 * Обновляет существующую таксономию (название, тип отображения).
	 *
	 * @return void
	 */
	public function ajaxUpdateTaxonomy(): void {
		$this->authorize( Nonce::Subject, Capability::ManageSubjects );

		$subject_key = $this->requireKey( 'subject_key' );
		$this->requireStaffSubject( $subject_key );
		$tax_slug    = $this->requireKey( 'tax_slug' );
		$tax_name    = $this->requireText( 'tax_name', error: 'Название обязательно' );

		$existing = $this->taxonomies->getBySlug( $subject_key, $tax_slug );
		$oldLabel = $existing?->name;

		$dto    = new TaxonomyDataDTO(
			slug:            $tax_slug,
			name:            $tax_name,
			subject_key:     $subject_key,
			display_type:    $this->getValidatedDisplayType(),
			is_required:     $this->sanitizeBool( 'is_required' ),
			use_in_articles: $this->sanitizeBool( 'use_in_articles' ),
		);
		$result = $this->taxonomies->save( $dto );

		if ( $result ) {
			flush_rewrite_rules();
			$this->logEvents->dispatch(
				LogEvent::TaxonomyUpdated,
				new EntityChangedEvent( get_current_user_id(), OperationType::Update, EntityType::Taxonomy, $tax_slug, $oldLabel )
			);
		}

		if ( $dto->is_required ) {
			$this->assignDefaultTermToExistingPosts( $dto );
		}

		$this->respond(
			$result,
			error_msg: 'Ошибка при обновлении таксономии',
			success_msg: 'Таксономия обновлена'
		);
	}

	/**
	 * Удаляет таксономию предмета и все её термины из базы данных.
	 *
	 * @return void
	 */
	public function ajaxDeleteTaxonomy(): void {
		$this->authorize( Nonce::Subject, Capability::ManageSubjects );

		$subject_key = $this->requireKey( 'subject_key' );
		$this->requireStaffSubject( $subject_key );
		$tax_slug    = $this->requireKey( 'tax_slug' );

		$existing = $this->taxonomies->getBySlug( $subject_key, $tax_slug );
		$oldLabel = $existing?->name;

		// deleteAll() — удаляет все термины указанной таксономии из таблиц wp_terms
		$this->terms->deleteAll( $tax_slug );

		$result = $this->taxonomies->remove( $subject_key, $tax_slug );

		if ( $result ) {
			flush_rewrite_rules();
			$this->logEvents->dispatch(
				LogEvent::TaxonomyDeleted,
				new EntityChangedEvent( get_current_user_id(), OperationType::Delete, EntityType::Taxonomy, $tax_slug, $oldLabel )
			);
		}

		$this->respond(
			$result,
			error_msg: 'Ошибка при удалении таксономии',
			success_msg: 'Таксономия удалена'
		);
	}

	/**
	 * Назначает первый терм таксономии всем записям предмета, у которых он не выставлен.
	 *
	 * Обходит те же CPT, на которых таксономия зарегистрирована ({@see TaxonomyDataDTO::postTypes()}):
	 * задания всегда, статьи — при включённом флаге «Использовать в статьях». Без этого
	 * прохода по статьям существующие статьи остались бы без обязательного терма и
	 * перестали бы публиковаться.
	 *
	 * @param TaxonomyDataDTO $dto DTO таксономии
	 *
	 * @return void
	 */
	private function assignDefaultTermToExistingPosts( TaxonomyDataDTO $dto ): void {
		$terms = $this->terms->getAll( $dto->slug );
		if ( empty( $terms ) ) {
			return;
		}

		$first_term_id = (int) $terms[0]->term_id;

		foreach ( $dto->postTypes() as $post_type ) {
			foreach ( $this->posts->getIds( $post_type ) as $post_id ) {
				$existing = $this->terms->getPostTerms( (int) $post_id, $dto->slug );
				if ( empty( $existing ) ) {
					$this->terms->setPostTerms( (int) $post_id, array( $first_term_id ), $dto->slug );
				}
			}
		}
	}

	/**
	 * Валидация типа отображения таксономии.
	 *
	 * @return string
	 */
	private function getValidatedDisplayType(): string {
		$type = $this->sanitizeText( 'display_type' );
		// in_array() — проверяет, что значение входит в список допустимых
		return in_array( $type, array( 'select', 'radio', 'checkbox' ), true ) ? $type : 'select';
	}
}