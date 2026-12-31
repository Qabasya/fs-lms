<?php

declare( strict_types=1 );

namespace Inc\Services\Course;

use Inc\DTO\Subject\SubjectDTO;
use Inc\Enums\Access\Capability;
use Inc\Enums\Access\UserRole;
use Inc\Enums\Settings\OptionName;
use Inc\Enums\Wp\MetaKeys;
use Inc\Enums\Wp\PostMetaName;
use Inc\Repositories\OptionsRepositories\SubjectRepository;
use Inc\Repositories\WPDBRepositories\GroupsRepository;
use Inc\Services\Subject\PostTypeResolver;

/**
 * Class TeacherSubjectsService
 *
 * Хранит явные назначения предметов сотрудников. Прежний мягкий скоуп меню
 * сохраняется до завершения перехода всех серверных проверок на новые права.
 *
 * @package Inc\Services\Course
 */
class TeacherSubjectsService {

	public function __construct(
		private readonly GroupsRepository  $groups,
		private readonly SubjectRepository $subjects,
	) {}

	/** Null means not configured; an explicitly saved empty list is distinct. */
	public static function assignedSubjectKeys( int $userId ): ?array {
		$value = get_user_meta( $userId, MetaKeys::StaffSubjects->value, true );
		return is_array( $value ) ? array_values( array_filter( $value, 'is_string' ) ) : null;
	}

	public static function assignmentMode( array $roles ): string {
		if ( array_intersect( array( 'administrator', UserRole::FSOffice->value ), $roles ) ) {
			return 'all';
		}
		return array_intersect( array( UserRole::FSTeacher->value, UserRole::FSMethodist->value ), $roles ) ? 'edit' : 'none';
	}

	public function activeSubjectOptions(): array {
		return array_values( array_map( static fn( SubjectDTO $subject ): array => array( 'key' => $subject->key, 'name' => $subject->name ), $this->subjects->readActive() ) );
	}

	/** Strict predicate for the new policy, independent of course/group permissions. */
	public function permitsAssignedSubject( int $userId, string $subjectKey ): bool {
		return self::permits( $userId, $subjectKey, $this->subjects );
	}

	private static function permits( int $userId, string $subjectKey, SubjectRepository $subjects ): bool {
		if ( $userId <= 0 || ! function_exists( 'get_userdata' ) ) {
			return false;
		}
		$user = get_userdata( $userId );
		if ( ! $user ) {
			return false;
		}
		$mode = self::assignmentMode( (array) $user->roles );
		return 'all' === $mode || ( 'edit' === $mode
			&& '' !== $subjectKey
			&& in_array( $subjectKey, self::assignedSubjectKeys( $userId ) ?? array(), true )
			&& in_array( $subjectKey, array_column( $subjects->readActive(), 'key' ), true ) );
	}

	public static function enforcementEnabled(): bool {
		return '1' === (string) get_option( OptionName::StaffSubjectAccess->value, '0' );
	}

	/** Transitional additional guard. Existing object and role checks must still run. */
	public static function allowsSubject( int $userId, string $subjectKey ): bool {
		return ! self::enforcementEnabled() || self::permits( $userId, $subjectKey, new SubjectRepository() );
	}

	public static function filterKeys( int $userId, array $keys ): array {
		return array_values( array_filter( $keys, static fn( string $key ): bool => self::allowsSubject( $userId, $key ) ) );
	}

	/** Resolve the real subject, never a request parameter. Untagged private problems are not public. */
	public static function allowsPost( int $userId, \WP_Post $post ): bool {
		if ( ! self::enforcementEnabled() ) {
			return true;
		}
		return self::allowsPostType( $userId, $post->post_type, PostTypeResolver::isProblemPostType( $post->post_type ) ? (string) get_post_meta( $post->ID, PostMetaName::BankTaskSubject->value, true ) : '' );
	}

	public static function allowsPostType( int $userId, string $type, string $problemSubject = '' ): bool {
		if ( ! self::enforcementEnabled() ) {
			return true;
		}
		$subject = match ( true ) {
			PostTypeResolver::isProblemPostType( $type ) => $problemSubject,
			PostTypeResolver::isTaskPostType( $type ) => PostTypeResolver::subjectFromTaskPostType( $type ),
			PostTypeResolver::isLessonPostType( $type ) => PostTypeResolver::subjectFromLessonPostType( $type ),
			PostTypeResolver::isWorkPostType( $type ) => PostTypeResolver::subjectFromWorkPostType( $type ),
			PostTypeResolver::isAssessmentPostType( $type ) => PostTypeResolver::subjectFromAssessmentPostType( $type ),
			PostTypeResolver::isCoursePostType( $type ) => PostTypeResolver::subjectFromCoursePostType( $type ),
			PostTypeResolver::isArticlePostType( $type ) => PostTypeResolver::subjectFromArticlePostType( $type ),
			default => '',
		};
		return self::allowsSubject( $userId, $subject );
	}

	/** Save the complete explicit list; reject unknown keys without partial changes. */
	public function saveAssignedSubjects( int $userId, mixed $keys ): array {
		$target = get_userdata( $userId );
		if ( ! $target || 'edit' !== self::assignmentMode( (array) $target->roles ) ) {
			throw new \InvalidArgumentException( 'Предметы настраиваются только для преподавателя или методиста без роли администратора.' );
		}
		$active = array_column( $this->activeSubjectOptions(), 'key' );
		if ( ! is_array( $keys ) || ! array_is_list( $keys ) ) {
			throw new \InvalidArgumentException( 'Некорректный список предметов.' );
		}
		foreach ( $keys as $key ) {
			if ( ! is_string( $key ) || ! in_array( $key, $active, true ) ) {
				throw new \InvalidArgumentException( 'В списке есть недоступный предмет. Обновите настройки.' );
			}
		}
		$keys = array_values( array_intersect( $active, $keys ) );
		if ( $keys !== $this->assignedSubjectKeys( $userId ) && false === update_user_meta( $userId, MetaKeys::StaffSubjects->value, $keys ) && $keys !== $this->assignedSubjectKeys( $userId ) ) {
			throw new \RuntimeException( 'Не удалось сохранить предметы сотрудника.' );
		}
		return $keys;
	}

	/**
	 * Предметы, доступные пользователю для меню «Обучение».
	 *
	 * Администратор видит все предметы; преподаватель — только предметы своих групп.
	 * Если у преподавателя нет групп — возвращаются все предметы (фоллбэк, чтобы
	 * не оставлять меню пустым; чужое всё равно не прячем).
	 *
	 * @param int $userId WP user ID.
	 *
	 * @return SubjectDTO[]
	 */
	public function subjectsForUser( int $userId ): array {
		// readAll() возвращает массив, индексированный ключом предмета (ассоциативный);
		// приводим к list, чтобы потребители могли обращаться по [0].
		$all = array_values( $this->subjects->readActive() );
		if ( self::enforcementEnabled() ) {
			return array_values( array_filter( $all, fn( SubjectDTO $subject ): bool => $this->permitsAssignedSubject( $userId, $subject->key ) ) );
		}

		if ( user_can( $userId, Capability::Admin->value ) ) {
			return $all;
		}

		$keys = $this->subjectKeysForTeacher( $userId );
		if ( empty( $keys ) ) {
			return $all;
		}

		$result = array();
		foreach ( $all as $subject ) {
			if ( in_array( $subject->key, $keys, true ) ) {
				$result[] = $subject;
			}
		}

		return $result;
	}

	/**
	 * Ключ предмета активной вкладки по умолчанию.
	 *
	 * @param int $userId WP user ID.
	 *
	 * @return string Пустая строка, если предметов нет.
	 */
	public function defaultSubjectKey( int $userId ): string {
		$subjects = $this->subjectsForUser( $userId );
		$first    = $subjects[0] ?? null;

		return $first instanceof SubjectDTO ? $first->key : '';
	}

	/**
	 * Уникальные ключи предметов групп преподавателя.
	 *
	 * @param int $userId WP user ID.
	 *
	 * @return string[]
	 */
	private function subjectKeysForTeacher( int $userId ): array {
		$keys = array();
		foreach ( $this->groups->findAll() as $group ) {
			if ( (int) ( $group->teacher_id ?? 0 ) === $userId ) {
				$key = (string) ( $group->subject_key ?? '' );
				if ( '' !== $key ) {
					$keys[ $key ] = true;
				}
			}
		}

		return array_keys( $keys );
	}
}
