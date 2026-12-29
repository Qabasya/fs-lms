<?php

declare( strict_types=1 );

namespace Inc\Enums\Access;

/**
 * Enum UserRole
 *
 * Перечисление ролей пользователей, используемых в плагине.
 *
 * @package Inc\Enums
 *
 * ### Основные обязанности:
 *
 * 1. **Хранение идентификаторов ролей** — централизованное хранение названий ролей.
 * 2. **Отображение названий** — предоставление человекочитаемых меток для админки.
 *
 * ### Архитектурная роль:
 *
 * Используется в UserManager (создание ролей), UserRepository (фильтрация по роли)
 * и UserDTO (преобразование роли WordPress в enum).
 *
 */
enum UserRole: string {
	/** @return list<self> */
	public static function assignableStaff(): array {
		return array( self::FSOffice, self::FSMethodist, self::FSTeacher );
	}

	// === Защищённые роли (авторизация логин-пароль) ===

	/** Преподаватель с полным доступом к учебным материалам */
	case FSTeacher = 'lms_teacher';

	/** Ученик с доступом к учебным материалам */
	case FSStudent = 'lms_student';

	/** Родитель ученика (просмотр прогресса и управление детьми) */
	case FSParent = 'lms_parent';

	/** Администратор LMS (работа с заявками, зачисление, PII, все разделы плагина) */
	case FSOffice = 'lms_office';

	/** Методист: авторинг курсов, уроков, работ, контрольных, задач */
	case FSMethodist = 'lms_methodist';

	/**
	 * Возвращает «основную» роль из набора слагов по приоритету.
	 * Приоритет убывает: FSOffice → FSMethodist → FSTeacher → FSStudent → FSParent.
	 * Если ни один слаг не совпал — возвращает FSStudent (нет отдельной «безроли»).
	 *
	 * @param string[] $slugs Список слагов из $user->roles
	 */
	public static function primary( array $slugs ): self {
		foreach ( array( self::FSOffice, self::FSMethodist, self::FSTeacher,
						 self::FSStudent, self::FSParent ) as $role ) {
			if ( in_array( $role->value, $slugs, true ) ) {
				return $role;
			}
		}
		return self::FSStudent;
	}

	/**
	 * Основная роль для личного кабинета (T12.1, D-суперсет): чистый WP-администратор
	 * (нет ни одной LMS-роли в $slugs) получает {@see self::FSOffice} — суперсет доступа,
	 * офисная витрина со всеми группами (см. `ProfileViewResolver::jsConfig`). Дуал-роль
	 * admin+LMS (напр. admin+FSTeacher) резолвится обычным приоритетом {@see self::primary()}
	 * без изменений — эта ветка только для случая, когда LMS-ролей нет вообще.
	 *
	 * @param string[] $slugs
	 */
	public static function primaryForCabinet( array $slugs ): self {
		$hasLmsRole = array_filter( $slugs, static fn( string $s ): bool => null !== self::tryFrom( $s ) );
		if ( empty( $hasLmsRole ) && in_array( 'administrator', $slugs, true ) ) {
			return self::FSOffice;
		}
		return self::primary( $slugs );
	}

	/** Администратор WordPress считается обладателем всех ролей сотрудников в кабинете. */
	public static function hasMethodistRole( array $slugs ): bool {
		return in_array( self::FSMethodist->value, $slugs, true ) || in_array( 'administrator', $slugs, true );
	}

	/**
	 * То же, что primary(), но возвращает строку-слаг.
	 * Для пользователей без LMS-роли (например, administrator) — возвращает первый сырой слаг.
	 *
	 * @param string[] $slugs
	 */
	public static function primarySlug( array $slugs ): string {
		$hasKnown = array_filter( $slugs, static fn( $s ) => self::tryFrom( (string) $s ) !== null );
		if ( ! empty( $hasKnown ) ) {
			return self::primary( $slugs )->value;
		}
		return (string) ( reset( $slugs ) ?: '' );
	}

	/**
	 * Возвращает LMS-роли, для которых сброс пароля через wp-login.php запрещён.
	 *
	 * @return list<self>
	 */
	public static function lmsRoles(): array {
		return array( self::FSStudent, self::FSParent, self::FSTeacher );
	}

	/**
	 * Приоритет полноценной витрины сохраняется (Office → Teacher → Student → Parent).
	 * Методист без другой роли получает отдельный экран КТП для назначения курсов.
	 *
	 * @param string[] $slugs
	 */
	public static function primaryViewRole( array $slugs ): ?self {
		foreach ( array( self::FSOffice, self::FSTeacher, self::FSStudent, self::FSParent, self::FSMethodist ) as $role ) {
			if ( in_array( $role->value, $slugs, true ) ) {
				return $role;
			}
		}
		return null;
	}

	/**
	 * True, если набор ролей пользователя целиком состоит из фронт-кабинетных
	 * ролей ({@see frontCabinetRoles()}) и не содержит ни одной офисной
	 * (FSOffice/FSMethodist). Такой пользователь не имеет причин заходить в
	 * wp-admin — его выгоняет оттуда {@see \Inc\Managers\Person\UserBehaviorManager::restrictAdminAccess()}
	 * и прячет ему верхнюю панель. Дуал-роль (напр. методист+преподаватель)
	 * возвращает false: у неё есть легитимная причина работать в wp-admin
	 * (авторинг курсов методиста), поэтому доступ и панель сохраняются —
	 * при этом `/profile/` для такой роли всё равно открыт через
	 * {@see primaryViewRole()}, и никакого цикла редиректов не возникает,
	 * т.к. ни одна из сторон больше не выталкивает пользователя принудительно.
	 *
	 * @param string[] $slugs
	 */
	public static function isPureFrontCabinet( array $slugs ): bool {
		$hasFront = (bool) array_intersect(
			array_map( static fn( self $r ): string => $r->value, self::frontCabinetRoles() ),
			$slugs
		);
		$hasOffice = in_array( self::FSOffice->value, $slugs, true ) || in_array( self::FSMethodist->value, $slugs, true );

		return $hasFront && ! $hasOffice;
	}

	/**
	 * Роли, чей дом — фронт-кабинет `/profile/` (или публичная часть), а не wp-admin:
	 * преподаватель, ученик, родитель. Именно их
	 * {@see \Inc\Managers\Person\UserBehaviorManager::restrictAdminAccess()} не пускает
	 * в админку. У всех есть витрина ({@see \Inc\Services\Profile\ProfileViewResolver::viewFor()}),
	 * поэтому редирект на `/profile/` не создаёт петлю. Офисные роли
	 * (FSOffice/FSMethodist) в этот список НЕ входят — им админка доступна.
	 *
	 * @return list<self>
	 */
	public static function frontCabinetRoles(): array {
		return array( self::FSTeacher, self::FSStudent, self::FSParent );
	}

	/**
	 * Возвращает понятное название роли для отображения в админ-панели.
	 *
	 * @return string
	 */
	public function label(): string {
		return match ( $this ) {
			self::FSTeacher   => '🎓 LMS: Преподаватель',
			self::FSStudent   => '🎓 LMS: Ученик',
			self::FSParent    => '🎓 LMS: Родитель',
			self::FSOffice    => '🎓 LMS: Администратор платформы',
			self::FSMethodist => '🎓 LMS: Методист',
		};
	}

	/**
	 * Возвращает встроенные WordPress-возможности, передаваемые в add_role().
	 *
	 * @return array<string, bool>
	 */
	public function baseCapabilities(): array {
		return match ( $this ) {
			self::FSTeacher,
			self::FSMethodist => array( 'read' => true, 'edit_posts' => true, 'upload_files' => true ),
			self::FSStudent   => array( 'read' => true, 'upload_files' => true ),
			self::FSParent    => array( 'read' => true ),
			self::FSOffice    => array( 'read' => true ),
		};
	}

	/**
	 * Возвращает кастомные LMS-capabilities роли.
	 * Используется в RoleManager::syncCapabilities() для применения матрицы прав.
	 *
	 * @return array<string, bool>
	 */
	public function capabilities(): array {
		return match ( $this ) {
			self::FSOffice => array(
				Capability::ManageLmsPlatform->value    => true,
				Capability::ManageSubjects->value       => true,
				Capability::ViewLMSStats->value         => true,
				Capability::ExportPII->value            => true,
				Capability::AuthorLmsCourses->value     => true,
				Capability::ManageLmsArticles->value    => true,
				Capability::ManageLmsTeaching->value    => true,
				Capability::ManageApplications->value   => true,
				Capability::EnrollStudent->value        => true,
				Capability::ViewPII->value              => true,
				Capability::ManagePersons->value        => true,
				Capability::ManageSchedule->value       => true,
				Capability::ResolveExamPayments->value  => true,
				Capability::ManageExams->value          => true,
				Capability::ManageExamGuests->value     => true,
				Capability::ShareExamResults->value     => true,
			),
			self::FSMethodist => array(
				Capability::AuthorLmsCourses->value     => true,
				Capability::AssignGroupCourses->value   => true,
				Capability::ManageSubjects->value       => true,
				Capability::ViewExamStats->value        => true,
			),
			self::FSTeacher => array(
				Capability::ViewLMSStats->value         => true,
				Capability::ManageLmsTeaching->value    => true,
				Capability::ManageExams->value          => true,
				Capability::ManageExamGuests->value     => true,
				Capability::ShareExamResults->value     => true,
			),
			self::FSStudent, self::FSParent => array(),
		};
	}
}
